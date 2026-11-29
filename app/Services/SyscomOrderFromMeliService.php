<?php

namespace App\Services;

use App\Models\MeliOrder;
use App\Models\MeliPublication;
use App\Models\User;
use App\Support\SyscomCarritoPagoHelper;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyscomOrderFromMeliService
{
    public const AMBIGUOUS_ERROR_PREFIX = 'AMBIGUOUS_MANUAL_VERIFY:';

    public function hasAmbiguousError(MeliOrder $order): bool
    {
        return str_starts_with(trim((string) ($order->syscom_order_error ?? '')), self::AMBIGUOUS_ERROR_PREFIX);
    }

    public function resolveOrderCreatedAt(MeliOrder $order): ?CarbonImmutable
    {
        $rawDate = is_array($order->raw) ? data_get($order->raw, 'date_created') : null;
        if (is_string($rawDate) && trim($rawDate) !== '') {
            try {
                return CarbonImmutable::parse(trim($rawDate));
            } catch (\Throwable) {
                // Fall back to local created_at when raw date_created is unparseable.
            }
        }

        if ($order->created_at !== null) {
            return CarbonImmutable::instance($order->created_at);
        }

        return null;
    }

    public function configuredSyncAfter(?string $override = null): ?CarbonImmutable
    {
        $raw = trim((string) ($override ?? config('syscom.orders_from_meli.sync_after', '')));
        if ($raw === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function isWithinAutomaticWindow(
        MeliOrder $order,
        ?CarbonImmutable $syncAfterOverride = null,
        ?int $maxAgeHoursOverride = null,
    ): bool {
        $syncAfter = $syncAfterOverride ?? $this->configuredSyncAfter();
        $maxAgeHours = $maxAgeHoursOverride ?? max(0, (int) config('syscom.orders_from_meli.max_order_age_hours', 72));

        if ($syncAfter === null && $maxAgeHours <= 0) {
            return true;
        }

        $orderDate = $this->resolveOrderCreatedAt($order);
        if (! $orderDate) {
            return false;
        }

        if ($syncAfter !== null && $orderDate->lt($syncAfter)) {
            return false;
        }

        if ($maxAgeHours > 0 && $orderDate->lt(CarbonImmutable::now()->subHours($maxAgeHours))) {
            return false;
        }

        return true;
    }

    public function isAccountEligible(MeliOrder $order, ?int $accountFilter = null): bool
    {
        $accountId = (int) ($order->meli_account_id ?? 0);
        $requireAccount = (bool) config('syscom.orders_from_meli.require_meli_account', true);

        if ($requireAccount && $accountId <= 0) {
            return false;
        }

        if ($accountFilter !== null && $accountFilter > 0 && $accountId !== $accountFilter) {
            return false;
        }

        $allowedIds = array_values(array_filter(
            array_map('intval', (array) config('syscom.orders_from_meli.allowed_meli_account_ids', [])),
            static fn (int $id): bool => $id > 0,
        ));

        if ($allowedIds !== [] && ! in_array($accountId, $allowedIds, true)) {
            return false;
        }

        return true;
    }
    /**
     * Tras actualizar una orden ML: cancelar en SYSCOM si ya está cancelada en ML;
     * si no, intentar crear pedido cuando esté paid.
     */
    public function handleAfterMeliSync(User $user, MeliOrder $order): void
    {
        if ($this->isMeliOrderCancelled($order->status)) {
            $this->cancelIfEligible($user, $order);

            return;
        }

        $this->syncIfEligible($user, $order);
    }

    /**
     * Cancela en SYSCOM un pedido ya generado cuando ML cancela la venta.
     */
    public function cancelIfEligible(User $user, MeliOrder $order): void
    {
        if (! (bool) config('syscom.orders_from_meli.cancel_enabled', true)) {
            return;
        }

        if (! (bool) config('syscom.orders_from_meli.enabled', true)) {
            return;
        }

        $orderIdKey = trim((string) ($order->order_id ?? ''));
        if ($orderIdKey === '') {
            return;
        }

        if (! $this->isMeliOrderCancelled($order->status)) {
            return;
        }

        $folio = trim((string) ($order->syscom_order_folio ?? ''));
        if ($folio === '') {
            return;
        }

        if ($order->syscom_order_cancelled_at) {
            return;
        }

        $useLock = (bool) config('syscom.orders_from_meli.use_cancel_lock', true);
        $lock = null;
        if ($useLock) {
            $lock = Cache::lock('syscom:ml-order-cancel:' . $orderIdKey, 90);
            try {
                $lock->block(25);
            } catch (LockTimeoutException) {
                Log::info('ML->SYSCOM cancel: lock ocupado; se omite', [
                    'meli_order_id' => $orderIdKey,
                ]);

                return;
            }
        }

        try {
            $order = MeliOrder::query()->find($order->id);
            if (! $order) {
                return;
            }

            if (! $this->isMeliOrderCancelled($order->status)) {
                return;
            }

            $folio = trim((string) ($order->syscom_order_folio ?? ''));
            if ($folio === '' || $order->syscom_order_cancelled_at) {
                return;
            }

            $result = $this->requestSyscomCancel($folio, $orderIdKey);
            if ($result['ok']) {
                $order->syscom_order_cancelled_at = now();
                $order->syscom_order_cancel_error = null;
                $order->syscom_order_cancel_raw = $result['json'];
                $order->save();

                Log::info('ML->SYSCOM pedido cancelado', [
                    'meli_order_id' => $order->order_id,
                    'syscom_folio' => $folio,
                    'path' => $result['path'],
                ]);

                return;
            }

            $order->syscom_order_cancel_error = $result['error'];
            $order->save();

            Log::warning('ML->SYSCOM cancelar pedido falló', [
                'meli_order_id' => $order->order_id,
                'syscom_folio' => $folio,
                'error' => $result['error'],
            ]);
        } finally {
            $lock?->release();
        }
    }

    public function isMeliOrderCancelled(?string $status): bool
    {
        $s = mb_strtolower(trim((string) $status));

        return in_array($s, ['cancelled', 'canceled', 'invalid', 'expired'], true);
    }

    /**
     * @return array{ok:bool, error?:string, path?:string, json?:array<string,mixed>|null}
     */
    private function requestSyscomCancel(string $folio, string $meliOrderId): array
    {
        $token = app(SyscomApiService::class)->getAccessToken();
        $baseUrl = rtrim((string) config('services.syscom.base_url', 'https://developers.syscom.mx/api/v1'), '/');
        $method = strtoupper(trim((string) config('syscom.orders_from_meli.cancel_method', 'POST')));
        if (! in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
            $method = 'POST';
        }

        $paths = [];
        $configured = trim((string) config('syscom.orders_from_meli.cancel_path', ''));
        if ($configured !== '') {
            $paths[] = $configured;
        } else {
            $paths = (array) config('syscom.orders_from_meli.cancel_path_candidates', []);
        }

        if ($paths === []) {
            return [
                'ok' => false,
                'error' => 'SYSCOM_CANCEL_NO_PATH: Configure SYSCOM_ORDER_CANCEL_PATH (soporte SYSCOM).',
            ];
        }

        $payloads = [
            [
                'folio_pedido' => $folio,
                'folio' => $folio,
                'orden_compra' => 'ML-' . $meliOrderId,
            ],
            [
                'folio' => $folio,
                'orden_compra' => 'ML-' . $meliOrderId,
            ],
            [
                'folio_pedido' => $folio,
            ],
        ];

        $errors = [];
        foreach ($paths as $path) {
            $path = '/' . ltrim($path, '/');
            foreach ($payloads as $body) {
                try {
                    $http = Http::withToken($token)->acceptJson()->timeout(60);
                    $url = $baseUrl . $path;
                    $resp = match ($method) {
                        'DELETE' => $http->delete($url, $body),
                        'PUT' => $http->put($url, $body),
                        default => $http->post($url, $body),
                    };

                    if ($resp->status() === 404) {
                        $errors[] = $path . ' 404';

                        continue;
                    }

                    if ($resp->successful() && $this->syscomCancelResponseLooksSuccessful($resp->json())) {
                        $json = $resp->json();

                        return [
                            'ok' => true,
                            'path' => $path,
                            'json' => is_array($json) ? $json : null,
                        ];
                    }

                    $bodyText = (string) $resp->body();
                    $errors[] = $path . ' ' . $resp->status() . ' ' . mb_substr($bodyText, 0, 400);
                } catch (\Throwable $e) {
                    $errors[] = $path . ' EX: ' . $e->getMessage();
                }
            }
        }

        return [
            'ok' => false,
            'error' => 'SYSCOM cancelar pedido falló: ' . mb_substr(implode(' | ', $errors), 0, 1500),
        ];
    }

    /**
     * @param  mixed  $json
     */
    private function syscomCancelResponseLooksSuccessful(mixed $json): bool
    {
        if (! is_array($json)) {
            return true;
        }

        foreach (['error', 'errores', 'errors'] as $key) {
            $v = $json[$key] ?? null;
            if (is_string($v) && trim($v) !== '') {
                return false;
            }
            if (is_array($v) && $v !== []) {
                return false;
            }
        }

        $success = $json['success'] ?? $json['exito'] ?? $json['ok'] ?? null;
        if ($success === false || $success === 0 || $success === '0') {
            return false;
        }

        $estado = mb_strtolower(trim((string) ($json['estado'] ?? $json['status'] ?? '')));
        if (in_array($estado, ['error', 'fallo', 'failed', 'cancelado_error'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Valida que un candidato extraído sea un folio real de SYSCOM y no una referencia local
     * como `orden_compra` (`ML-<order_id>`) ni valores genéricos de estado.
     */
    public static function isValidSyscomFolioCandidate(
        string $candidate,
        ?string $expectedOrdenCompra = null,
        ?string $echoedOrdenCompra = null,
    ): bool {
        $trimmed = trim($candidate);
        if ($trimmed === '' || strlen($trimmed) < 4) {
            return false;
        }

        $lower = mb_strtolower($trimmed);
        if (in_array($lower, ['null', 'false', 'true', '0', 'undefined', 'ok', 'error', 'pending', 'guardado'], true)) {
            return false;
        }

        // Nunca confundir nuestra referencia `orden_compra` (ML-<order_id>) con un folio SYSCOM.
        if (str_starts_with($lower, 'ml-')) {
            return false;
        }

        if ($expectedOrdenCompra !== null && trim($expectedOrdenCompra) !== '' && strcasecmp($trimmed, trim($expectedOrdenCompra)) === 0) {
            return false;
        }

        if ($echoedOrdenCompra !== null && trim($echoedOrdenCompra) !== '' && strcasecmp($trimmed, trim($echoedOrdenCompra)) === 0) {
            return false;
        }

        return true;
    }

    /**
     * Extrae de forma inteligente y resiliente el folio del pedido desde cualquier estructura
     * devuelta por SYSCOM (resumen, raíz, datos, resultado o búsqueda recursiva por regex).
     *
     * Nunca acepta `orden_compra` ni valores `ML-*` como folio válido.
     */
    public static function extractFolioFromSyscomResponse(mixed $json, ?string $expectedOrdenCompra = null): ?string
    {
        if (! is_array($json)) {
            return null;
        }

        $echoedOrdenCompra = is_scalar($json['orden_compra'] ?? null)
            ? trim((string) $json['orden_compra'])
            : null;

        // 1. Candidatos directos conocidos por orden de prioridad (EXCLUYE orden_compra)
        $candidates = [
            data_get($json, 'resumen.folio_pedido'),
            data_get($json, 'resumen.folio'),
            data_get($json, 'resumen.pedido'),
            data_get($json, 'resumen.orden'),
            data_get($json, 'folio_pedido'),
            data_get($json, 'folio'),
            data_get($json, 'pedido'),
            data_get($json, 'orden'),
            data_get($json, 'datos.folio_pedido'),
            data_get($json, 'datos.folio'),
            data_get($json, 'data.folio_pedido'),
            data_get($json, 'data.folio'),
            data_get($json, 'data.resumen.folio_pedido'),
            data_get($json, 'data.resumen.folio'),
            data_get($json, 'resultado.folio_pedido'),
            data_get($json, 'resultado.folio'),
            data_get($json, 'pedidos.0.folio_pedido'),
            data_get($json, 'pedidos.0.folio'),
            data_get($json, 'pedidos.0.id'),
            data_get($json, 'pedido.folio_pedido'),
            data_get($json, 'pedido.folio'),
            data_get($json, 'numero_pedido'),
            data_get($json, 'numero_orden'),
        ];

        foreach ($candidates as $c) {
            if (is_scalar($c)) {
                $str = trim((string) $c);
                if (self::isValidSyscomFolioCandidate($str, $expectedOrdenCompra, $echoedOrdenCompra)) {
                    return $str;
                }
            }
        }

        // 2. Búsqueda recursiva por patrón oficial de folios SYSCOM (ej. "576-5934968/26-API", "576-5929910/26-API", o "576-5934968")
        $regex = '/\b(\d{2,4}-\d{5,10}(?:\/\d{2}-[A-Za-z0-9]+)?)\b/i';
        $foundByRegex = null;

        array_walk_recursive($json, function ($val, $key) use (&$foundByRegex, $regex, $expectedOrdenCompra, $echoedOrdenCompra) {
            if ($foundByRegex !== null) {
                return;
            }
            if (mb_strtolower((string) $key) === 'orden_compra') {
                return;
            }
            if (is_string($val) && preg_match($regex, $val, $matches)) {
                $candidate = trim($matches[1]);
                if (self::isValidSyscomFolioCandidate($candidate, $expectedOrdenCompra, $echoedOrdenCompra)) {
                    $foundByRegex = $candidate;
                }
            }
        });

        if ($foundByRegex !== null && $foundByRegex !== '') {
            return $foundByRegex;
        }

        // 3. Búsqueda recursiva por claves que contengan 'folio' o 'pedido' (nunca orden_compra)
        $foundByKey = null;
        $searchKeys = function ($arr) use (&$searchKeys, &$foundByKey, $expectedOrdenCompra, $echoedOrdenCompra) {
            if ($foundByKey !== null || ! is_array($arr)) {
                return;
            }
            foreach ($arr as $key => $val) {
                $keyStr = mb_strtolower((string) $key);
                if (in_array($keyStr, ['orden_compra', 'order_id', 'meli_order_id'], true)) {
                    continue;
                }
                if ((str_contains($keyStr, 'folio') || str_contains($keyStr, 'pedido')) && is_scalar($val)) {
                    $s = trim((string) $val);
                    if (self::isValidSyscomFolioCandidate($s, $expectedOrdenCompra, $echoedOrdenCompra)) {
                        $foundByKey = $s;

                        return;
                    }
                }
                if (is_array($val)) {
                    $searchKeys($val);
                }
            }
        };
        $searchKeys($json);

        return $foundByKey;
    }

    /**
     * Crea un pedido en SYSCOM a partir de una orden pagada de ML.
     *
     * Anti-duplicado por orden: si ya hay `syscom_order_synced_at` o `syscom_order_folio`, no vuelve a llamar
     * a SYSCOM. Tras tomar lock (opcional) se recarga la fila y se vuelve a comprobar por si otro proceso
     * terminó antes.
     *
     * Anti-duplicado por producto: varias líneas ML que resuelven al mismo id SYSCOM se suman en una sola
     * línea en el payload (`cantidad` total).
     */
    public function syncIfEligible(User $user, MeliOrder $order, bool $bypassTemporalWindow = false): void
    {
        if (! (bool) config('syscom.orders_from_meli.enabled', true)) {
            return;
        }

        $orderIdKey = trim((string) ($order->order_id ?? ''));
        if ($orderIdKey === '') {
            return;
        }

        if ($this->isMeliOrderCancelled($order->status)) {
            return;
        }

        $statusQuick = mb_strtolower(trim((string) ($order->status ?? '')));
        if ($statusQuick !== 'paid') {
            return;
        }

        if ($order->syscom_order_synced_at || trim((string) ($order->syscom_order_folio ?? '')) !== '') {
            return;
        }

        if ($this->hasAmbiguousError($order)) {
            Log::warning('ML->SYSCOM: orden bloqueada por respuesta ambigua previa; requiere verificación manual antes de reintentar', [
                'meli_order_id' => $orderIdKey,
                'meli_account_id' => $order->meli_account_id,
            ]);

            return;
        }

        if (! $bypassTemporalWindow && ! $this->isAccountEligible($order)) {
            Log::info('ML->SYSCOM: orden omitida por cuenta ML no elegible o sin cuenta asociada', [
                'meli_order_id' => $orderIdKey,
                'meli_account_id' => $order->meli_account_id,
            ]);

            return;
        }

        if (! $bypassTemporalWindow && ! $this->isWithinAutomaticWindow($order)) {
            Log::info('ML->SYSCOM: orden omitida por fuera de ventana temporal automática', [
                'meli_order_id' => $orderIdKey,
                'meli_account_id' => $order->meli_account_id,
                'order_date' => $this->resolveOrderCreatedAt($order)?->toIso8601String(),
            ]);

            return;
        }

        $useLock = (bool) config('syscom.orders_from_meli.use_sync_lock', true);
        $lock = null;
        if ($useLock) {
            $lock = Cache::lock('syscom:ml-order:' . $orderIdKey, 90);
            try {
                $lock->block(25);
            } catch (LockTimeoutException) {
                Log::info('ML->SYSCOM: lock ocupado o timeout; se omite (evita doble envío)', [
                    'meli_order_id' => $orderIdKey,
                ]);

                return;
            }
        }

        try {
            $order = MeliOrder::query()->find($order->id);
            if (! $order) {
                return;
            }

            if ($this->isMeliOrderCancelled($order->status)) {
                return;
            }

            $status = mb_strtolower(trim((string) ($order->status ?? '')));
            if ($status !== 'paid') {
                return;
            }

            if ($order->syscom_order_synced_at || trim((string) ($order->syscom_order_folio ?? '')) !== '') {
                return;
            }

            if ($this->hasAmbiguousError($order)) {
                return;
            }

            if (! $bypassTemporalWindow && (! $this->isAccountEligible($order) || ! $this->isWithinAutomaticWindow($order))) {
                return;
            }

            $productos = $this->aggregateProductosForSyscom($user, $order);

            if ($productos === []) {
                $order->syscom_order_error = 'SKIP_NO_SYSCOM_ITEMS: Sin items SYSCOM válidos (SKU SYSCOM-<id>) para generar pedido.';
                $order->save();

                return;
            }

            $token = app(SyscomApiService::class)->getAccessToken();
            $baseUrl = rtrim((string) config('services.syscom.base_url', 'https://developers.syscom.mx/api/v1'), '/');

            try {
                $payload = $this->buildPayload($token, $baseUrl, $user, $order, $productos);
            } catch (\Throwable $e) {
                $order->syscom_order_error = $e->getMessage();
                $order->save();
                Log::warning('ML->SYSCOM payload inválido', [
                    'meli_order_id' => $order->order_id,
                    'err' => $e->getMessage(),
                ]);

                return;
            }

            try {
                $resp = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(60)
                    ->post($baseUrl . '/carrito/generar', $payload);
            } catch (\Throwable $e) {
                $order->syscom_order_error = self::AMBIGUOUS_ERROR_PREFIX
                    . ' Error de red/timeout al crear pedido en SYSCOM (' . mb_substr($e->getMessage(), 0, 500) . '). '
                    . 'Verificar existencia remota de ML-' . $order->order_id . ' antes de reintentar.';
                $order->save();

                Log::warning('ML->SYSCOM respuesta ambigua por excepción de red/timeout; no se reintentará automáticamente', [
                    'meli_order_id' => $order->order_id,
                    'orden_compra' => 'ML-' . $order->order_id,
                    'manual_verification_required' => true,
                    'error' => $e->getMessage(),
                ]);

                return;
            }

            if (! $resp->successful()) {
                $body = (string) $resp->body();
                if ($resp->status() >= 500) {
                    $order->syscom_order_error = self::AMBIGUOUS_ERROR_PREFIX
                        . ' SYSCOM respondió HTTP ' . $resp->status()
                        . '. Verificar existencia remota de ML-' . $order->order_id . ' antes de reintentar. '
                        . mb_substr($body, 0, 800);
                    $order->save();

                    Log::warning('ML->SYSCOM respuesta ambigua 5xx; no se reintentará automáticamente', [
                        'meli_order_id' => $order->order_id,
                        'orden_compra' => 'ML-' . $order->order_id,
                        'status' => $resp->status(),
                        'manual_verification_required' => true,
                        'body' => mb_substr($body, 0, 1000),
                    ]);

                    return;
                }

                $order->syscom_order_error = 'SYSCOM carrito/generar falló: ' . $resp->status() . ' ' . mb_substr($body, 0, 1500);
                $order->save();

                Log::warning('ML->SYSCOM crear pedido falló', [
                    'meli_order_id' => $order->order_id,
                    'status' => $resp->status(),
                    'body' => $body,
                ]);

                return;
            }

            $json = $resp->json();
            $folio = self::extractFolioFromSyscomResponse($json, 'ML-' . $order->order_id);

            $order->syscom_order_folio = $folio;
            $order->syscom_order_synced_at = now();
            $order->syscom_order_raw = is_array($json) ? $json : null;

            if ($folio) {
                $order->syscom_order_error = null;
                Log::info('ML->SYSCOM pedido creado exitosamente con folio', [
                    'meli_order_id' => $order->order_id,
                    'syscom_folio' => $order->syscom_order_folio,
                    'items' => count($productos),
                    'syscom_forma_pago' => data_get($json, 'resumen.forma_pago'),
                    'syscom_codigo_pago' => data_get($json, 'resumen.codigo_pago'),
                ]);
            } else {
                $order->syscom_order_error = self::AMBIGUOUS_ERROR_PREFIX
                    . ' SYSCOM respondió pero no devolvió folio detectable en la respuesta. '
                    . 'Verifica existencia remota de ML-' . $order->order_id . ' en el portal SYSCOM o asigna el folio manualmente.';
                Log::warning('ML->SYSCOM pedido generado pero sin folio detectable', [
                    'meli_order_id' => $order->order_id,
                    'orden_compra' => 'ML-' . $order->order_id,
                    'manual_verification_required' => true,
                    'json_response' => $json,
                ]);
            }

            $order->save();
        } finally {
            $lock?->release();
        }
    }

    /**
     * Agrupa por id de producto SYSCOM: misma referencia en varias líneas ML → una sola línea con cantidad sumada.
     *
     * @return array<int, array{id:int, tipo:string, cantidad:int}>
     */
    private function aggregateProductosForSyscom(User $user, MeliOrder $order): array
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $qtyBySyscomId = [];
        foreach ($items as $row) {
            $syscomId = $this->resolveSyscomIdFromOrderItem($user->id, (string) ($row->sku ?? ''), (string) ($row->item_id ?? ''));
            $qty = max(0, (int) ($row->quantity ?? 0));
            if (! $syscomId || $qty <= 0) {
                continue;
            }
            $qtyBySyscomId[$syscomId] = ($qtyBySyscomId[$syscomId] ?? 0) + $qty;
        }

        $productos = [];
        foreach ($qtyBySyscomId as $id => $qty) {
            $productos[] = [
                'id' => (int) $id,
                'tipo' => 'nuevo',
                'cantidad' => (int) $qty,
            ];
        }

        return $productos;
    }

    /**
     * @param  array<int, array{id:int,tipo:string,cantidad:int}>  $productos
     * @return array<string,mixed>
     */
    private function buildPayload(string $token, string $baseUrl, User $user, MeliOrder $order, array $productos): array
    {
        $metodoPago = trim((string) config('syscom.orders_from_meli.metodo_pago_id', ''));
        $paymentLabel = '';
        $paymentCodigoSat = null;
        $usoCfdi = trim((string) config('syscom.orders_from_meli.uso_cfdi_id', ''));
        $fletera = trim((string) config('syscom.orders_from_meli.fletera_id', ''));
        $sucursalEntrega = trim((string) config('syscom.orders_from_meli.sucursal_codigo', ''));
        $atencionA = trim((string) config('syscom.orders_from_meli.atencion_a', 'sucursal'));

        if ($metodoPago === '') {
            $resolved = $this->resolvePaymentForOrder($token, $baseUrl . '/carrito/pago');
            $metodoPago = $resolved['metodo_pago'];
            $paymentLabel = $resolved['label'];
            $paymentCodigoSat = $resolved['codigo_sat'];
        }
        if ($usoCfdi === '') {
            $usoCfdi = $this->resolveFirstId($token, $baseUrl . '/carrito/cfdi');
        }

        $branchName = trim((string) config('syscom.sucursal_nombre', 'hermosillo'));

        if ($sucursalEntrega === '') {
            $sucursalEntrega = $this->resolveOrderBranchCode($token, $branchName);
        }

        if ($atencionA === '') {
            $atencionA = 'sucursal';
        }

        $payload = [
            'tipo_entrega' => 'sucursal',
            'direccion' => [
                'atencion_a' => $atencionA,
                'sucursal' => $sucursalEntrega,
                'codigo_sucursal' => $sucursalEntrega,
            ],
            'metodo_pago' => $metodoPago,
            'productos' => $productos,
            'moneda' => 'mxn',
            'uso_cfdi' => $usoCfdi !== '' ? $usoCfdi : 'G03',
            'tipo_pago' => (string) config('syscom.orders_from_meli.tipo_pago', 'pue'),
            'orden_compra' => 'ML-' . $order->order_id,
            'ordenar' => true,
            'forzar' => (bool) config('syscom.orders_from_meli.forzar', false),
            'testmode' => (bool) config('syscom.orders_from_meli.testmode', false),
            'directo_cliente' => (bool) config('syscom.orders_from_meli.directo_cliente', false),
        ];

        if (
            $fletera !== ''
            && (bool) config('syscom.orders_from_meli.send_fletera_with_sucursal', false)
        ) {
            $payload['fletera'] = $fletera;
        }

        $email = trim((string) ($user->email ?? ''));
        if ($email !== '') {
            $payload['email'] = $email;
        }

        if ($metodoPago === '') {
            throw new \RuntimeException(
                'SYSCOM: no se pudo resolver metodo_pago (ID forma.pue). Ejecutá php artisan syscom:order-pago-methods '.
                'y configurá SYSCOM_ORDER_METODO_PAGO_ID con el valor metodo_pago_si_pue de tarjeta en sucursal (no codigo_sat=04).'
            );
        }

        Log::info('ML->SYSCOM payload pago', [
            'metodo_pago' => $metodoPago,
            'tipo_pago' => $payload['tipo_pago'],
            'codigo_sat_esperado' => $paymentCodigoSat,
            'label' => $paymentLabel,
        ]);

        return $payload;
    }

    /**
     * Código de sucursal de surtido para el pedido. Resuelve el código numérico real de la
     * sucursal local (Hermosillo) vía GET /carrito/sucursales y lo cachea, igual que el catálogo.
     * Así el pedido apunta siempre a la misma sucursal y SYSCOM no usa su sucursal por defecto.
     * Si no se puede resolver (o está desactivado), cae al nombre como texto.
     */
    private function resolveOrderBranchCode(string $token, string $branchName): string
    {
        $branchName = trim($branchName) !== '' ? trim($branchName) : 'hermosillo';

        if (! (bool) config('syscom.orders_from_meli.resolve_branch_code', true)) {
            return $branchName;
        }

        $cacheKey = 'syscom:order-branch-code:' . mb_strtolower($branchName);

        $code = Cache::remember($cacheKey, now()->addHours(12), function () use ($token, $branchName) {
            try {
                return app(SyscomApiService::class)->resolveBranchCodeByName($token, $branchName);
            } catch (\Throwable $e) {
                Log::warning('ML->SYSCOM: no se pudo resolver código de sucursal', [
                    'sucursal' => $branchName,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }
        });

        $code = trim((string) $code);

        if ($code === '') {
            Cache::forget($cacheKey);

            return $branchName;
        }

        return $code;
    }

    /**
     * GET /carrito/pago → metodo_pago (forma.pue|ppd) + codigo_sat para el PDF.
     *
     * @return array{metodo_pago: string, codigo_sat: ?string, label: string}
     */
    private function resolvePaymentForOrder(string $token, string $url): array
    {
        $empty = ['metodo_pago' => '', 'codigo_sat' => null, 'label' => ''];

        try {
            $resp = Http::withToken($token)->acceptJson()->timeout(30)->get($url);
            if (! $resp->successful()) {
                return $empty;
            }
            $tipoPago = (string) config('syscom.orders_from_meli.tipo_pago', 'pue');
            $prefer = trim((string) config('syscom.orders_from_meli.metodo_pago_prefer', 'sucursal+tarjeta+credito'));

            return SyscomCarritoPagoHelper::resolvePaymentForOrder(
                $resp->json(),
                $tipoPago,
                $prefer !== '' ? $prefer : null
            );
        } catch (\Throwable) {
        }

        return $empty;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function flattenRowToSearchableLabel(array $row): string
    {
        $parts = [];
        foreach ($row as $k => $v) {
            if (in_array((string) $k, ['id', 'codigo', 'code'], true)) {
                continue;
            }
            if (is_string($v) && trim($v) !== '') {
                $parts[] = $v;
            } elseif (is_array($v)) {
                $parts[] = $this->flattenRowToSearchableLabel($v);
            }
        }

        $s = mb_strtolower(implode(' ', $parts), 'UTF-8');

        return str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'],
            ['a', 'e', 'i', 'o', 'u', 'u', 'n'],
            $s
        );
    }

    private function resolveFirstId(string $token, string $url): string
    {
        try {
            $resp = Http::withToken($token)->acceptJson()->timeout(30)->get($url);
            if (! $resp->successful()) {
                return '';
            }
            $json = $resp->json();
            if (! is_array($json)) {
                return '';
            }
            $rows = array_is_list($json) ? $json : array_values($json);
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach (['id', 'codigo', 'code'] as $k) {
                    $v = trim((string) ($row[$k] ?? ''));
                    if ($v !== '') {
                        return $v;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private function resolveSyscomIdFromOrderItem(int $userId, string $sku, string $itemId): ?int
    {
        $id = $this->extractSyscomIdFromSku($sku);
        if ($id) {
            return $id;
        }

        $itemId = trim($itemId);
        if ($itemId === '') {
            return null;
        }

        $pubSku = (string) (MeliPublication::query()
            ->where('user_id', $userId)
            ->where('mlm', $itemId)
            ->orderByDesc('id')
            ->value('sku') ?? '');

        return $this->extractSyscomIdFromSku($pubSku);
    }

    private function extractSyscomIdFromSku(string $sku): ?int
    {
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }

        $prefix = (string) config('syscom.sku_prefix', 'SYSCOM');
        // Acepta SKU base (SYSCOM-12345) y variantes compuestas (SYSCOM-12345-2 / -4).
        $pattern = '/^' . preg_quote($prefix, '/') . '-(\d+)(?:-(?:2|4))?$/i';
        if (preg_match($pattern, $sku, $m)) {
            return (int) $m[1];
        }

        return null;
    }
}

