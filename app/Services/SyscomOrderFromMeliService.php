<?php

namespace App\Services;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliPublication;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Support\SyscomCarritoPagoHelper;
use App\Support\SyscomHermosilloStock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SyscomOrderFromMeliService
{
    public const AMBIGUOUS_ERROR_PREFIX = 'AMBIGUOUS_MANUAL_VERIFY:';

    public const OUT_OF_STOCK_ERROR_PREFIX = 'SYSCOM_OUT_OF_STOCK:';

    public const BUSINESS_REJECTED_ERROR_PREFIX = 'SYSCOM_BUSINESS_REJECTED:';

    public const HTTP_4XX_ERROR_PREFIX = 'SYSCOM_HTTP_4XX:';

    public const PAYLOAD_ERROR_PREFIX = 'SYSCOM_PAYLOAD_ERROR:';

    public const SKIP_NO_ITEMS_PREFIX = 'SKIP_NO_SYSCOM_ITEMS:';

    public const MANUAL_HOLD_ERROR_PREFIX = 'MANUAL_HOLD:';

    public const CODE_AMBIGUOUS = 'AMBIGUOUS_MANUAL_VERIFY';

    public const CODE_OUT_OF_STOCK = 'SYSCOM_OUT_OF_STOCK';

    public const CODE_BUSINESS_REJECTED = 'SYSCOM_BUSINESS_REJECTED';

    public const CODE_HTTP_4XX = 'SYSCOM_HTTP_4XX';

    public const CODE_PAYLOAD_ERROR = 'SYSCOM_PAYLOAD_ERROR';

    public const CODE_SKIP_NO_ITEMS = 'SKIP_NO_SYSCOM_ITEMS';

    public const CODE_MANUAL_HOLD = 'MANUAL_HOLD';

    private const MAX_ATTEMPT_HISTORY = 20;

    /** @var array<string, bool> */
    private static array $reliabilityColumnsCache = [];

    public function hasAmbiguousError(MeliOrder $order): bool
    {
        if (trim((string) ($order->syscom_order_error_code ?? '')) === self::CODE_AMBIGUOUS) {
            return true;
        }

        return str_starts_with(trim((string) ($order->syscom_order_error ?? '')), self::AMBIGUOUS_ERROR_PREFIX);
    }

    public function hasOutOfStockError(MeliOrder $order): bool
    {
        if (trim((string) ($order->syscom_order_error_code ?? '')) === self::CODE_OUT_OF_STOCK) {
            return true;
        }

        return str_starts_with(trim((string) ($order->syscom_order_error ?? '')), self::OUT_OF_STOCK_ERROR_PREFIX);
    }

    public function hasManualHold(MeliOrder $order): bool
    {
        if (trim((string) ($order->syscom_order_error_code ?? '')) === self::CODE_MANUAL_HOLD) {
            return true;
        }

        return str_starts_with(trim((string) ($order->syscom_order_error ?? '')), self::MANUAL_HOLD_ERROR_PREFIX);
    }

    /**
     * Aplica un bloqueo manual explícito (MANUAL_HOLD) sin falsificar contadores de intentos
     * y preservando `syscom_order_raw` y el historial real de intentos.
     */
    public function applyManualHold(MeliOrder $order, string $reason, ?int $actingUserId = null): void
    {
        $now = now();
        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Retención manual operativa.';
        $order->syscom_order_error = self::MANUAL_HOLD_ERROR_PREFIX.' '.$cleanReason;
        if ($this->hasReliabilityColumns($order)) {
            $order->syscom_order_error_code = self::CODE_MANUAL_HOLD;
            $order->syscom_order_next_retry_at = null;
            $history = is_array($order->syscom_order_attempts) ? $order->syscom_order_attempts : [];
            $history[] = [
                'attempt' => (int) ($order->syscom_order_attempt_count ?? 0),
                'at' => $now->toIso8601String(),
                'trigger' => 'manual_hold',
                'outcome' => 'manual_hold',
                'error_code' => self::CODE_MANUAL_HOLD,
                'http_status' => null,
                'folio' => null,
                'acting_user_id' => $actingUserId,
                'message' => mb_substr($cleanReason, 0, 600),
                'raw' => null,
            ];
            if (count($history) > self::MAX_ATTEMPT_HISTORY) {
                $history = array_slice($history, -self::MAX_ATTEMPT_HISTORY);
            }
            $order->syscom_order_attempts = $history;
        }
        $order->save();
    }

    public function hasConfirmedPurchase(MeliOrder $order): bool
    {
        if (trim((string) ($order->syscom_order_folio ?? '')) !== '') {
            return true;
        }

        return $order->syscom_order_synced_at !== null
            && ! $this->hasAmbiguousError($order)
            && trim((string) ($order->syscom_order_error ?? '')) === '';
    }

    public function canAutoRetry(MeliOrder $order): bool
    {
        if ($this->hasConfirmedPurchase($order) || $order->syscom_order_synced_at !== null) {
            return false;
        }

        if ($this->hasAmbiguousError($order) || $this->hasManualHold($order)) {
            return false;
        }

        $err = trim((string) ($order->syscom_order_error ?? ''));
        if (str_starts_with($err, self::SKIP_NO_ITEMS_PREFIX)) {
            return false;
        }

        if ($this->hasReliabilityColumns($order)) {
            $maxAttempts = max(1, (int) config('syscom.orders_from_meli.max_auto_attempts', 3));
            $attempts = max(0, (int) ($order->syscom_order_attempt_count ?? 0));
            if ($attempts >= $maxAttempts) {
                return false;
            }

            if ($order->syscom_order_next_retry_at !== null && $order->syscom_order_next_retry_at->isFuture()) {
                return false;
            }
        }

        return true;
    }

    public function canSafelyManualRetry(MeliOrder $order): bool
    {
        if ($this->hasConfirmedPurchase($order) || $order->syscom_order_synced_at !== null) {
            return false;
        }

        if ($this->hasAmbiguousError($order) || $this->hasManualHold($order)) {
            return false;
        }

        if ($this->isMeliOrderCancelled($order->status)) {
            return false;
        }

        return mb_strtolower(trim((string) ($order->status ?? ''))) === 'paid';
    }

    public function hasReliabilityColumns(?MeliOrder $order = null): bool
    {
        $connName = $order?->getConnectionName() ?: (string) config('database.default', 'mysql');

        try {
            return Schema::connection($connName)->hasColumns('meli_orders', [
                'syscom_order_error_code',
                'syscom_order_attempt_count',
                'syscom_order_last_attempt_at',
                'syscom_order_next_retry_at',
                'syscom_order_attempts',
            ]);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function resetSchemaCache(): void
    {
        self::$reliabilityColumnsCache = [];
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
     * Determina si la respuesta JSON de SYSCOM representa un rechazo explícito de negocio.
     */
    public static function isExplicitBusinessRejection(mixed $json): bool
    {
        if (! is_array($json)) {
            return false;
        }

        foreach (['error', 'errores', 'errors'] as $key) {
            if (! array_key_exists($key, $json)) {
                continue;
            }
            $value = $json[$key];
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
            if (is_array($value) && $value !== []) {
                return true;
            }
            if (is_bool($value) && $value === true) {
                return true;
            }
        }

        foreach (['success', 'exito', 'ok'] as $flag) {
            if (array_key_exists($flag, $json)) {
                $v = $json[$flag];
                if ($v === false || $v === 0 || $v === '0') {
                    return true;
                }
            }
        }

        $estado = mb_strtolower(trim((string) ($json['estado'] ?? $json['status'] ?? '')));
        if (in_array($estado, ['error', 'rechazado', 'rejected', 'failed', 'fallo', 'sin_existencia'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Extrae un mensaje legible de un payload de error de negocio de SYSCOM.
     */
    public static function extractBusinessErrorText(mixed $json): string
    {
        if (! is_array($json)) {
            return '';
        }

        $parts = [];
        foreach (['error', 'errores', 'errors', 'message', 'mensaje', 'detail', 'detalle'] as $key) {
            if (! array_key_exists($key, $json)) {
                continue;
            }
            $val = $json[$key];
            if (is_string($val) && trim($val) !== '') {
                $parts[] = trim($val);
            } elseif (is_array($val)) {
                $flat = [];
                array_walk_recursive($val, static function ($leaf) use (&$flat): void {
                    if (is_scalar($leaf) && trim((string) $leaf) !== '') {
                        $flat[] = trim((string) $leaf);
                    }
                });
                if ($flat !== []) {
                    $parts[] = implode('; ', array_unique($flat));
                }
            }
        }

        return mb_substr(implode(' | ', array_unique($parts)), 0, 1200);
    }

    public static function isOutOfStockMessage(string $text): bool
    {
        $normalized = mb_strtolower($text, 'UTF-8');
        $normalized = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'],
            ['a', 'e', 'i', 'o', 'u', 'u', 'n'],
            $normalized
        );

        foreach ([
            'sin existencia',
            'existencia: 0',
            'existencia 0',
            'existencia:0',
            'sin stock',
            'no hay existencia',
            'no cuenta con existencia',
            'existencia insuficiente',
            'insufficient stock',
            'out of stock',
            'agotado',
            'cantidad solicitada mayor',
        ] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clasifica cualquier respuesta HTTP de POST /carrito/generar distinguiendo explícitamente:
     * - created: folio SYSCOM válido confirmado
     * - out_of_stock: rechazo explícito por falta de existencias (incluso con HTTP 200)
     * - business_rejected: rechazo explícito de negocio sin creación remota
     * - http_4xx: error cliente 4xx sin evidencia de creación remota
     * - ambiguous: HTTP 5xx, respuesta 2xx sin folio ni rechazo explícito, o señal contradictoria
     *
     * @param  list<string>  $forbiddenValues
     * @return array{
     *     outcome: 'created'|'out_of_stock'|'business_rejected'|'http_4xx'|'ambiguous',
     *     code: ?string,
     *     folio: ?string,
     *     message: string,
     *     retryable: bool
     * }
     */
    public static function classifySyscomResponse(
        int $httpStatus,
        mixed $json,
        string $rawBody = '',
        ?string $expectedOrdenCompra = null,
        array $forbiddenValues = [],
    ): array {
        if ($httpStatus >= 500 || $httpStatus <= 0) {
            return [
                'outcome' => 'ambiguous',
                'code' => self::CODE_AMBIGUOUS,
                'folio' => null,
                'message' => self::AMBIGUOUS_ERROR_PREFIX
                    .' SYSCOM respondió HTTP '.$httpStatus
                    .'. Verificar existencia remota de '.($expectedOrdenCompra ?: 'la orden').' antes de reintentar. '
                    .mb_substr(trim($rawBody), 0, 800),
                'retryable' => false,
            ];
        }

        if ($httpStatus >= 400 && $httpStatus < 500) {
            $errText = self::extractBusinessErrorText($json);
            if ($errText === '') {
                $errText = mb_substr(trim($rawBody), 0, 1200);
            }

            if (self::isOutOfStockMessage($errText)) {
                return [
                    'outcome' => 'out_of_stock',
                    'code' => self::CODE_OUT_OF_STOCK,
                    'folio' => null,
                    'message' => self::OUT_OF_STOCK_ERROR_PREFIX.' '.$errText,
                    'retryable' => true,
                ];
            }

            return [
                'outcome' => 'http_4xx',
                'code' => self::CODE_HTTP_4XX,
                'folio' => null,
                'message' => self::HTTP_4XX_ERROR_PREFIX.' HTTP '.$httpStatus.' '.$errText,
                'retryable' => true,
            ];
        }

        // HTTP 2xx: evaluar primero si hay rechazo explícito de negocio.
        if (self::isExplicitBusinessRejection($json)) {
            // Comprobación conservadora: si a pesar del error viene un folio oficial inequívoco,
            // tratar como ambiguo para evitar duplicidad.
            $possibleFolio = self::extractStrictFolioUnchecked($json, $expectedOrdenCompra, $forbiddenValues);
            if ($possibleFolio !== null) {
                return [
                    'outcome' => 'ambiguous',
                    'code' => self::CODE_AMBIGUOUS,
                    'folio' => null,
                    'message' => self::AMBIGUOUS_ERROR_PREFIX
                        .' SYSCOM devolvió simultáneamente un error de negocio y un posible folio ('.$possibleFolio.'). '
                        .'Verificar existencia remota de '.($expectedOrdenCompra ?: 'la orden').' antes de reintentar.',
                    'retryable' => false,
                ];
            }

            $errText = self::extractBusinessErrorText($json);
            if ($errText === '') {
                $errText = mb_substr(trim($rawBody), 0, 1200) ?: 'Rechazo explícito de negocio por SYSCOM.';
            }

            if (self::isOutOfStockMessage($errText)) {
                return [
                    'outcome' => 'out_of_stock',
                    'code' => self::CODE_OUT_OF_STOCK,
                    'folio' => null,
                    'message' => self::OUT_OF_STOCK_ERROR_PREFIX.' '.$errText,
                    'retryable' => true,
                ];
            }

            return [
                'outcome' => 'business_rejected',
                'code' => self::CODE_BUSINESS_REJECTED,
                'folio' => null,
                'message' => self::BUSINESS_REJECTED_ERROR_PREFIX.' '.$errText,
                'retryable' => true,
            ];
        }

        $folio = self::extractFolioFromSyscomResponse($json, $expectedOrdenCompra, $forbiddenValues);
        if ($folio !== null) {
            return [
                'outcome' => 'created',
                'code' => null,
                'folio' => $folio,
                'message' => '',
                'retryable' => false,
            ];
        }

        return [
            'outcome' => 'ambiguous',
            'code' => self::CODE_AMBIGUOUS,
            'folio' => null,
            'message' => self::AMBIGUOUS_ERROR_PREFIX
                .' SYSCOM respondió HTTP '.$httpStatus.' sin rechazo explícito ni folio detectable. '
                .'Verifica existencia remota de '.($expectedOrdenCompra ?: 'la orden').' en el portal SYSCOM antes de reintentar o asigna el folio manualmente.',
            'retryable' => false,
        ];
    }

    /**
     * Valida que un candidato extraído sea un folio real de SYSCOM y no una referencia local
     * como `orden_compra` (`ML-<order_id>`), IDs de ML (`MLM*`, order_id, shipping_id), SKUs o estados.
     *
     * @param  list<string>  $forbiddenValues
     */
    public static function isValidSyscomFolioCandidate(
        string $candidate,
        ?string $expectedOrdenCompra = null,
        ?string $echoedOrdenCompra = null,
        array $forbiddenValues = [],
    ): bool {
        $trimmed = trim($candidate);
        if ($trimmed === '' || strlen($trimmed) < 4 || strlen($trimmed) > 64) {
            return false;
        }

        // Un folio real nunca contiene espacios ni saltos de línea.
        if (preg_match('/\s/', $trimmed)) {
            return false;
        }

        // Un folio real siempre contiene al menos un dígito.
        if (! preg_match('/\d/', $trimmed)) {
            return false;
        }

        // Solo caracteres válidos de identificadores de folio SYSCOM.
        if (! preg_match('/^[A-Za-z0-9\/._-]+$/', $trimmed)) {
            return false;
        }

        $lower = mb_strtolower($trimmed);
        if (in_array($lower, [
            'null', 'false', 'true', '0', 'undefined', 'ok', 'error', 'pending',
            'guardado', 'pendiente', 'rechazado', 'cancelado', 'cotizacion', 'sucursal',
            'nuevo', 'mxn', 'usd',
        ], true)) {
            return false;
        }

        // Nunca confundir nuestra referencia `orden_compra` (ML-*), MLMs ni SKUs con un folio SYSCOM.
        if (
            str_starts_with($lower, 'ml-')
            || str_starts_with($lower, 'mlm')
            || str_starts_with($lower, 'syscom-')
        ) {
            return false;
        }

        // Nunca confundir fechas ISO o DD/MM/YYYY con folios.
        if (
            preg_match('/^\d{4}-\d{2}-\d{2}(?:[T\s].*)?$/', $trimmed)
            || preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed)
        ) {
            return false;
        }

        if ($expectedOrdenCompra !== null && trim($expectedOrdenCompra) !== '' && strcasecmp($trimmed, trim($expectedOrdenCompra)) === 0) {
            return false;
        }

        if ($echoedOrdenCompra !== null && trim($echoedOrdenCompra) !== '' && strcasecmp($trimmed, trim($echoedOrdenCompra)) === 0) {
            return false;
        }

        foreach ($forbiddenValues as $forbidden) {
            $f = trim((string) $forbidden);
            if ($f !== '' && strcasecmp($trimmed, $f) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extrae de forma estricta y resiliente el folio del pedido desde la respuesta de SYSCOM.
     *
     * Nunca devuelve folio si la respuesta es un rechazo explícito de negocio, ni confunde
     * `orden_compra`, `ML-*`, `MLM*`, `SYSCOM-*`, fechas o mensajes de error con un folio válido.
     *
     * @param  list<string>  $forbiddenValues
     */
    public static function extractFolioFromSyscomResponse(
        mixed $json,
        ?string $expectedOrdenCompra = null,
        array $forbiddenValues = [],
    ): ?string {
        if (! is_array($json) || self::isExplicitBusinessRejection($json)) {
            return null;
        }

        return self::extractStrictFolioUnchecked($json, $expectedOrdenCompra, $forbiddenValues);
    }

    /**
     * @param  list<string>  $forbiddenValues
     */
    private static function extractStrictFolioUnchecked(
        mixed $json,
        ?string $expectedOrdenCompra = null,
        array $forbiddenValues = [],
    ): ?string {
        if (! is_array($json)) {
            return null;
        }

        $echoedOrdenCompra = is_scalar($json['orden_compra'] ?? null)
            ? trim((string) $json['orden_compra'])
            : null;

        // 1. Candidatos directos explícitos de folio (EXCLUYE orden_compra y campos ambiguos)
        $directFolioCandidates = [
            data_get($json, 'resumen.folio_pedido'),
            data_get($json, 'resumen.folio'),
            data_get($json, 'folio_pedido'),
            data_get($json, 'folio'),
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
            data_get($json, 'pedido.folio_pedido'),
            data_get($json, 'pedido.folio'),
            data_get($json, 'numero_pedido'),
            data_get($json, 'numero_orden'),
        ];

        foreach ($directFolioCandidates as $c) {
            if (is_scalar($c)) {
                $str = trim((string) $c);
                if (self::isValidSyscomFolioCandidate($str, $expectedOrdenCompra, $echoedOrdenCompra, $forbiddenValues)) {
                    return $str;
                }
            }
        }

        // 1b. Campos secundarios (`resumen.pedido`, `pedido`, `orden`, `resumen.orden`):
        // solo aceptar si cumplen explícitamente el formato oficial de folio SYSCOM (ej. 576-5934968/26-API).
        $officialFolioRegex = '/^\d{2,4}-\d{5,10}(?:\/\d{2}-[A-Za-z0-9]+)?$/i';
        foreach ([
            data_get($json, 'resumen.pedido'),
            data_get($json, 'resumen.orden'),
            data_get($json, 'pedido'),
            data_get($json, 'orden'),
        ] as $c) {
            if (is_scalar($c)) {
                $str = trim((string) $c);
                if (
                    preg_match($officialFolioRegex, $str)
                    && self::isValidSyscomFolioCandidate($str, $expectedOrdenCompra, $echoedOrdenCompra, $forbiddenValues)
                ) {
                    return $str;
                }
            }
        }

        // 2. Búsqueda recursiva por patrón oficial de folios SYSCOM (ej. "576-5934968/26-API" o "576-5934968")
        // Excluye claves de error, producto, modelo o identificadores ajenos.
        $regex = '/\b(\d{2,4}-\d{5,10}(?:\/\d{2}-[A-Za-z0-9]+)?)\b/i';
        $excludedRegexKeys = [
            'error', 'errores', 'errors', 'orden_compra', 'order_id', 'meli_order_id',
            'shipping_id', 'pack_id', 'modelo', 'sku', 'producto_id', 'id_producto',
            'telefono', 'phone', 'celular', 'codigo_postal', 'cp',
        ];
        $foundByRegex = null;

        array_walk_recursive($json, function ($val, $key) use (&$foundByRegex, $regex, $excludedRegexKeys, $expectedOrdenCompra, $echoedOrdenCompra, $forbiddenValues) {
            if ($foundByRegex !== null) {
                return;
            }
            if (in_array(mb_strtolower((string) $key), $excludedRegexKeys, true)) {
                return;
            }
            if (is_string($val) && preg_match($regex, $val, $matches)) {
                $candidate = trim($matches[1]);
                if (self::isValidSyscomFolioCandidate($candidate, $expectedOrdenCompra, $echoedOrdenCompra, $forbiddenValues)) {
                    $foundByRegex = $candidate;
                }
            }
        });

        if ($foundByRegex !== null && $foundByRegex !== '') {
            return $foundByRegex;
        }

        // 3. Búsqueda recursiva únicamente por claves explícitas de folio (nunca error_pedido, estado_pedido, etc.)
        $foundByKey = null;
        $searchKeys = function ($arr) use (&$searchKeys, &$foundByKey, $expectedOrdenCompra, $echoedOrdenCompra, $forbiddenValues) {
            if ($foundByKey !== null || ! is_array($arr)) {
                return;
            }
            foreach ($arr as $key => $val) {
                $keyStr = mb_strtolower((string) $key);
                if (
                    preg_match('/^(?:[a-z0-9_]+_)?(?:folio|folio_pedido|numero_pedido|num_pedido)$/i', $keyStr)
                    && is_scalar($val)
                ) {
                    $s = trim((string) $val);
                    if (self::isValidSyscomFolioCandidate($s, $expectedOrdenCompra, $echoedOrdenCompra, $forbiddenValues)) {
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
     * Anti-duplicado por orden: si ya hay `syscom_order_synced_at` o `syscom_order_folio`, o una
     * marca `AMBIGUOUS_MANUAL_VERIFY:`, no vuelve a llamar a SYSCOM. Tras tomar lock se recarga la
     * fila y se vuelve a comprobar por si otro proceso terminó antes.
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

        if ($this->hasAmbiguousError($order) || $this->hasManualHold($order)) {
            Log::warning('ML->SYSCOM: orden bloqueada por verificación manual o retención explícita', [
                'meli_order_id' => $orderIdKey,
                'meli_account_id' => $order->meli_account_id,
                'manual_hold' => $this->hasManualHold($order),
            ]);

            return;
        }

        if (! $bypassTemporalWindow && ! $this->canAutoRetry($order)) {
            Log::info('ML->SYSCOM: orden en espera de backoff o máximo de reintentos automáticos alcanzado', [
                'meli_order_id' => $orderIdKey,
                'attempt_count' => $order->syscom_order_attempt_count ?? 0,
                'next_retry_at' => $order->syscom_order_next_retry_at?->toIso8601String(),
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
            $order = MeliOrder::query()->with(['items', 'meliAccount.user'])->find($order->id);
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

            if ($this->hasAmbiguousError($order) || $this->hasManualHold($order)) {
                return;
            }

            if (! $bypassTemporalWindow && ! $this->canAutoRetry($order)) {
                return;
            }

            // Verificar siempre cuenta elegible (nunca omitir cuenta en reintentos).
            if (! $this->isAccountEligible($order)) {
                return;
            }

            if (! $bypassTemporalWindow && ! $this->isWithinAutomaticWindow($order)) {
                return;
            }

            $ownerUser = $this->resolveOwnerUserForOrder($order, $user);
            if (! $ownerUser) {
                Log::warning('ML->SYSCOM: orden omitida por ausencia de usuario propietario de la cuenta vendedora (sin fallback a otro usuario)', [
                    'meli_order_id' => $order->order_id,
                    'meli_account_id' => $order->meli_account_id,
                ]);

                return;
            }

            $productos = $this->aggregateProductosForSyscom($ownerUser, $order);

            if ($productos === []) {
                $order->syscom_order_error = self::SKIP_NO_ITEMS_PREFIX.' Sin items SYSCOM válidos (SKU SYSCOM-<id>) para generar pedido.';
                if ($this->hasReliabilityColumns($order)) {
                    $order->syscom_order_error_code = self::CODE_SKIP_NO_ITEMS;
                    $order->syscom_order_next_retry_at = null;
                }
                $order->save();

                return;
            }

            // P0-03 (Fail-Closed): Si es un reintento automático de una compra previamente rechazada,
            // exigir verificación remota de vigencia `paid` en ML (sin omitirla si falta cuenta o token)
            // y existencia confirmada en Hermosillo antes de emitir POST /carrito/generar.
            $isAutoRetry = $this->isRetryAttempt($order);
            if ($isAutoRetry) {
                $verifyRemoteMeli = (bool) config('syscom.orders_from_meli.verify_remote_meli_order_before_retry', true);
                if ($verifyRemoteMeli) {
                    $remoteCheck = $this->verifyRemoteMeliOrderPaid($order);
                    if (! $remoteCheck['ok']) {
                        Log::warning('ML->SYSCOM auto-retry abortado (fail-closed) por verificación remota de orden ML', [
                            'meli_order_id' => $order->order_id,
                            'meli_account_id' => $order->meli_account_id,
                            'code' => $remoteCheck['code'],
                            'message' => $remoteCheck['message'],
                        ]);

                        return;
                    }
                }

                $verifyStock = (bool) config('syscom.orders_from_meli.verify_stock_before_retry', true);
                if ($verifyStock) {
                    $stockCheck = $this->verifyHermosilloStockBeforeRetry($productos);
                    if (! $stockCheck['ok']) {
                        $code = $stockCheck['code'];
                        $errMsg = $stockCheck['message'];
                        $this->persistAttemptOutcome(
                            order: $order,
                            trigger: 'auto_retry_stock_check',
                            outcome: $code === self::CODE_OUT_OF_STOCK ? 'out_of_stock' : 'stock_check_failed',
                            errorCode: $code,
                            errorMessage: $errMsg,
                            folio: null,
                            httpStatus: $stockCheck['http_status'] ?? null,
                            rawResponse: $stockCheck['raw'] ?? null,
                            markSynced: false,
                            scheduleNextRetry: true,
                            actingUserId: (int) $user->id,
                            accountOwnerUserId: (int) $ownerUser->id,
                            incrementAttemptCount: true,
                        );

                        Log::info('ML->SYSCOM auto-retry detenido por pre-check de stock Hermosillo', [
                            'meli_order_id' => $order->order_id,
                            'code' => $code,
                        ]);

                        return;
                    }
                }
            }

            $this->executeSyscomOrderPost(
                user: $ownerUser,
                order: $order,
                productos: $productos,
                trigger: $isAutoRetry ? 'auto_retry' : ($bypassTemporalWindow ? 'targeted_sync' : 'auto_sync'),
                actingUserId: (int) $user->id,
            );
        } finally {
            $lock?->release();
        }
    }

    private function isRetryAttempt(MeliOrder $order): bool
    {
        if ((int) ($order->syscom_order_attempt_count ?? 0) > 0) {
            return true;
        }

        return trim((string) ($order->syscom_order_error ?? '')) !== '';
    }

    /**
     * Asigna un folio SYSCOM manual bajo lock concurrente y verificación DB lockForUpdate,
     * bloqueando la operación si existe una compra en curso para la orden.
     *
     * @return array{ok: bool, http_status: int, message: string, folio?: string}
     */
    public function assignManualFolioSafely(User $actingUser, MeliOrder $order, string $candidateFolio): array
    {
        $newFolio = trim($candidateFolio);
        $forbidden = array_values(array_filter([
            (string) ($order->order_id ?? ''),
            (string) ($order->shipping_id ?? ''),
            (string) ($order->pack_id ?? ''),
        ], static fn (string $v): bool => trim($v) !== ''));

        if (! self::isValidSyscomFolioCandidate($newFolio, 'ML-'.$order->order_id, null, $forbidden)) {
            return [
                'ok' => false,
                'http_status' => 422,
                'message' => 'El valor ingresado no corresponde a un folio SYSCOM válido (no puede ser ML-*, MLM*, SYSCOM-* ni un identificador ajeno).',
            ];
        }

        $orderIdKey = trim((string) ($order->order_id ?? ''));
        $useLock = (bool) config('syscom.orders_from_meli.use_sync_lock', true);
        $lock = null;

        if ($useLock && $orderIdKey !== '') {
            $lock = Cache::lock('syscom:ml-order:'.$orderIdKey, 90);
            if (! $lock->get()) {
                return [
                    'ok' => false,
                    'http_status' => 409,
                    'message' => 'Hay una solicitud de compra en curso para esta orden; espera a que finalice antes de asignar el folio manualmente.',
                ];
            }
        }

        try {
            return DB::transaction(function () use ($order, $newFolio, $actingUser): array {
                /** @var MeliOrder|null $fresh */
                $fresh = MeliOrder::query()->whereKey($order->id)->lockForUpdate()->first();
                if (! $fresh) {
                    return [
                        'ok' => false,
                        'http_status' => 404,
                        'message' => 'Orden no encontrada.',
                    ];
                }

                $fresh->syscom_order_folio = $newFolio;
                $fresh->syscom_order_synced_at = $fresh->syscom_order_synced_at ?? now();

                if (
                    $fresh->syscom_order_error
                    && (
                        str_contains($fresh->syscom_order_error, 'no devolvió folio')
                        || $this->hasAmbiguousError($fresh)
                        || $this->hasOutOfStockError($fresh)
                    )
                ) {
                    $fresh->syscom_order_error = null;
                }

                if ($this->hasReliabilityColumns($fresh)) {
                    $fresh->syscom_order_error_code = null;
                    $fresh->syscom_order_next_retry_at = null;

                    $history = is_array($fresh->syscom_order_attempts) ? $fresh->syscom_order_attempts : [];
                    $history[] = [
                        'attempt' => max(1, (int) ($fresh->syscom_order_attempt_count ?? 0)),
                        'at' => now()->toIso8601String(),
                        'trigger' => 'manual_folio_assign',
                        'outcome' => 'manual_assigned',
                        'error_code' => null,
                        'http_status' => null,
                        'folio' => $newFolio,
                        'acting_user_id' => (int) $actingUser->id,
                        'message' => 'Folio asignado manualmente tras verificación.',
                        'raw' => null,
                    ];
                    if (count($history) > self::MAX_ATTEMPT_HISTORY) {
                        $history = array_slice($history, -self::MAX_ATTEMPT_HISTORY);
                    }
                    $fresh->syscom_order_attempts = $history;
                }

                $fresh->save();

                return [
                    'ok' => true,
                    'http_status' => 200,
                    'message' => "Folio SYSCOM guardado exitosamente: {$newFolio}",
                    'folio' => $newFolio,
                ];
            });
        } finally {
            $lock?->release();
        }
    }

    /**
     * Reintento manual individual seguro de una orden rechazada explícitamente.
     *
     * Nunca elimina protecciones de ambigüedad (`AMBIGUOUS_MANUAL_VERIFY`) ni folios previos.
     * Verifica dentro del lock: ausencia de compra previa, vigencia de la orden (`paid`),
     * cuenta ML elegible con usuario asociado y existencia actual en Hermosillo.
     *
     * @return array{
     *     ok: bool,
     *     http_status: int,
     *     code: ?string,
     *     message: string,
     *     folio?: ?string,
     *     raw?: mixed
     * }
     */
    public function retryOrderSafely(User $actingUser, MeliOrder $order, ?bool $verifyStockOverride = null): array
    {
        if (! (bool) config('syscom.orders_from_meli.enabled', true)) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'DISABLED',
                'message' => 'La sincronización de pedidos ML -> SYSCOM está deshabilitada en configuración.',
            ];
        }

        $orderIdKey = trim((string) ($order->order_id ?? ''));
        if ($orderIdKey === '') {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'INVALID_ORDER',
                'message' => 'La orden no tiene order_id válido.',
            ];
        }

        $useLock = (bool) config('syscom.orders_from_meli.use_sync_lock', true);
        $lock = null;
        if ($useLock) {
            $lock = Cache::lock('syscom:ml-order:' . $orderIdKey, 90);
            try {
                $lock->block(15);
            } catch (LockTimeoutException) {
                return [
                    'ok' => false,
                    'http_status' => 409,
                    'code' => 'LOCKED',
                    'message' => 'Ya existe un proceso en curso para esta orden. Intenta nuevamente en unos segundos.',
                ];
            }
        }

        try {
            $fresh = MeliOrder::query()->with(['items', 'meliAccount.user'])->find($order->id);
            if (! $fresh) {
                return [
                    'ok' => false,
                    'http_status' => 404,
                    'code' => 'NOT_FOUND',
                    'message' => 'Orden no encontrada.',
                ];
            }

            if (trim((string) ($fresh->syscom_order_folio ?? '')) !== '') {
                return [
                    'ok' => false,
                    'http_status' => 409,
                    'code' => 'ALREADY_PURCHASED',
                    'message' => "La orden ya cuenta con folio SYSCOM asignado ({$fresh->syscom_order_folio}); se bloquea el reintento para evitar compras duplicadas.",
                    'folio' => (string) $fresh->syscom_order_folio,
                ];
            }

            if ($this->hasAmbiguousError($fresh)) {
                return [
                    'ok' => false,
                    'http_status' => 409,
                    'code' => self::CODE_AMBIGUOUS,
                    'message' => 'La orden está protegida por AMBIGUOUS_MANUAL_VERIFY. Verifica primero en el portal SYSCOM si existe ML-'.$fresh->order_id.' antes de asignar folio manualmente.',
                    'raw' => $fresh->syscom_order_raw,
                ];
            }

            if ($this->hasManualHold($fresh)) {
                return [
                    'ok' => false,
                    'http_status' => 409,
                    'code' => self::CODE_MANUAL_HOLD,
                    'message' => 'La orden está en retención manual explícita (MANUAL_HOLD). Confirma disponibilidad y libera la retención antes de reintentar.',
                    'raw' => $fresh->syscom_order_raw,
                ];
            }

            if ($fresh->syscom_order_synced_at !== null) {
                return [
                    'ok' => false,
                    'http_status' => 409,
                    'code' => 'ALREADY_SYNCED',
                    'message' => 'La orden ya tiene fecha de sincronización SYSCOM registrada; verifica en el portal antes de cualquier acción.',
                    'raw' => $fresh->syscom_order_raw,
                ];
            }

            if ($this->isMeliOrderCancelled($fresh->status) || mb_strtolower(trim((string) ($fresh->status ?? ''))) !== 'paid') {
                return [
                    'ok' => false,
                    'http_status' => 422,
                    'code' => 'ORDER_NOT_PAID',
                    'message' => 'Solo se puede reintentar una orden vigente en estado paid (estado actual: '.((string) ($fresh->status ?? 'desconocido')).').',
                ];
            }

            if (! $this->isAccountEligible($fresh)) {
                return [
                    'ok' => false,
                    'http_status' => 422,
                    'code' => 'ACCOUNT_NOT_ELIGIBLE',
                    'message' => 'La cuenta ML asociada a esta orden no es elegible o no está asignada.',
                ];
            }

            $resolvedUser = $this->resolveOwnerUserForRetry($fresh, $actingUser);
            if (! $resolvedUser) {
                return [
                    'ok' => false,
                    'http_status' => 422,
                    'code' => 'MISSING_ACCOUNT_USER',
                    'message' => 'No se encontró un usuario propietario válido para la cuenta ML de esta orden.',
                ];
            }

            // Verificar vigencia remota de la orden en Mercado Libre (fail-closed: nunca se omite por falta de cuenta o token).
            $verifyRemoteMeli = (bool) config('syscom.orders_from_meli.verify_remote_meli_order_before_retry', true);
            if ($verifyRemoteMeli) {
                $remoteOrderCheck = $this->verifyRemoteMeliOrderPaid($fresh);
                if (! $remoteOrderCheck['ok']) {
                    return [
                        'ok' => false,
                        'http_status' => $remoteOrderCheck['http_status'],
                        'code' => $remoteOrderCheck['code'],
                        'message' => $remoteOrderCheck['message'],
                    ];
                }
            }

            $productos = $this->aggregateProductosForSyscom($resolvedUser, $fresh);
            if ($productos === []) {
                return [
                    'ok' => false,
                    'http_status' => 422,
                    'code' => self::CODE_SKIP_NO_ITEMS,
                    'message' => 'La orden no contiene artículos con SKU SYSCOM válidos.',
                ];
            }

            $verifyStock = $verifyStockOverride ?? (bool) config('syscom.orders_from_meli.verify_stock_before_retry', true);
            if ($verifyStock) {
                $stockCheck = $this->verifyHermosilloStockBeforeRetry($productos);
                if (! $stockCheck['ok']) {
                    $code = $stockCheck['code'];
                    $errMsg = $stockCheck['message'];
                    $this->persistAttemptOutcome(
                        order: $fresh,
                        trigger: 'manual_retry_stock_check',
                        outcome: $code === self::CODE_OUT_OF_STOCK ? 'out_of_stock' : 'stock_check_failed',
                        errorCode: $code,
                        errorMessage: $errMsg,
                        folio: null,
                        httpStatus: $stockCheck['http_status'] ?? null,
                        rawResponse: $stockCheck['raw'] ?? null,
                        markSynced: false,
                        scheduleNextRetry: false,
                        actingUserId: (int) $actingUser->id,
                        accountOwnerUserId: (int) $resolvedUser->id,
                        incrementAttemptCount: true,
                    );

                    return [
                        'ok' => false,
                        'http_status' => $code === self::CODE_OUT_OF_STOCK ? 422 : 503,
                        'code' => $code,
                        'message' => $errMsg,
                        'raw' => $fresh->syscom_order_raw,
                    ];
                }
            }

            $result = $this->executeSyscomOrderPost(
                user: $resolvedUser,
                order: $fresh,
                productos: $productos,
                trigger: 'manual_retry',
                actingUserId: (int) $actingUser->id,
            );
            $fresh->refresh();

            if ($result['outcome'] === 'created' && ! empty($fresh->syscom_order_folio)) {
                return [
                    'ok' => true,
                    'http_status' => 200,
                    'code' => null,
                    'message' => "Pedido generado en SYSCOM con folio: {$fresh->syscom_order_folio}",
                    'folio' => (string) $fresh->syscom_order_folio,
                    'raw' => $fresh->syscom_order_raw,
                ];
            }

            return [
                'ok' => false,
                'http_status' => $result['outcome'] === 'ambiguous' ? 502 : ($result['code'] === 'ALREADY_CLAIMED' ? 409 : 422),
                'code' => $result['code'],
                'message' => (string) ($fresh->syscom_order_error ?: $result['message']),
                'folio' => null,
                'raw' => $fresh->syscom_order_raw,
            ];
        } finally {
            $lock?->release();
        }
    }

    private function resolveOwnerUserForOrder(MeliOrder $order, User $fallbackUser): ?User
    {
        if ($order->meli_account_id) {
            $account = $order->relationLoaded('meliAccount')
                ? $order->meliAccount
                : MeliAccount::query()->with('user')->find($order->meli_account_id);

            // Nunca sustituir con el usuario de otra cuenta si la cuenta de la orden no existe o no tiene propietario.
            return $account?->user;
        }

        if (! (bool) config('syscom.orders_from_meli.require_meli_account', true)) {
            return $fallbackUser;
        }

        return null;
    }

    /**
     * Consulta de solo lectura (fail-closed) a Mercado Libre para confirmar:
     * 1) Existencia y autenticación válida de la cuenta propietaria (con renovación vía MeliAccountApiClient).
     * 2) Respuesta HTTP 2xx válida.
     * 3) Coherencia de identidad de orden (`id`) y vendedor (`seller.id` vs `meli_account.meli_user_id`).
     * 4) Estado remoto estrictamente `paid` (nunca cancelada ni pendiente).
     *
     * @return array{ok: bool, http_status: int, code: ?string, message: string}
     */
    private function verifyRemoteMeliOrderPaid(MeliOrder $order): array
    {
        $account = $order->relationLoaded('meliAccount')
            ? $order->meliAccount
            : ($order->meli_account_id ? MeliAccount::query()->with('user')->find($order->meli_account_id) : null);

        if (! $account) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'ACCOUNT_NOT_FOUND',
                'message' => 'La orden no tiene una cuenta Mercado Libre válida asociada para verificar su estado remoto; reintento bloqueado (fail-closed).',
            ];
        }

        $expectedSellerId = trim((string) ($account->meli_user_id ?? ''));
        if ($expectedSellerId === '') {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'ACCOUNT_SELLER_UNVERIFIABLE',
                'message' => 'La cuenta Mercado Libre propietaria no tiene meli_user_id verificable; reintento bloqueado (fail-closed).',
            ];
        }

        $api = app(MeliAccountApiClient::class);

        try {
            $api->ensureFreshAccessToken($account);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'ACCOUNT_AUTH_UNAVAILABLE',
                'message' => 'No fue posible autenticar o renovar el token de la cuenta Mercado Libre propietaria; reintento bloqueado (fail-closed).',
            ];
        }

        if (! filled($account->access_token)) {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'ACCOUNT_AUTH_UNAVAILABLE',
                'message' => 'La cuenta Mercado Libre propietaria no dispone de access_token vigente tras intentar renovación; reintento bloqueado (fail-closed).',
            ];
        }

        try {
            $resp = $api->request(
                account: $account,
                method: 'get',
                path: '/orders/'.trim((string) $order->order_id),
                refreshAfterUnauthorized: true,
                maxAttempts: 2,
            );
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'REMOTE_ORDER_CHECK_UNAVAILABLE',
                'message' => 'No se pudo verificar el estado remoto de la orden en Mercado Libre; reintento bloqueado por seguridad.',
            ];
        }

        $data = $resp->json();
        if (! $resp->successful() || ! is_array($data)) {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'REMOTE_ORDER_CHECK_UNAVAILABLE',
                'message' => 'Mercado Libre no devolvió un payload de orden verificable; reintento bloqueado por seguridad.',
            ];
        }

        $rawRemoteOrderId = $data['id'] ?? null;
        $remoteOrderId = is_scalar($rawRemoteOrderId) ? trim((string) $rawRemoteOrderId) : '';
        $expectedOrderId = trim((string) $order->order_id);
        if ($remoteOrderId === '' || $expectedOrderId === '') {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'REMOTE_ORDER_ID_MISSING',
                'message' => 'La respuesta remota de Mercado Libre no incluyó un identificador de orden verificable; reintento bloqueado (fail-closed).',
            ];
        }
        if ($remoteOrderId !== $expectedOrderId) {
            return [
                'ok' => false,
                'http_status' => 409,
                'code' => 'REMOTE_ORDER_ID_MISMATCH',
                'message' => "La respuesta remota de Mercado Libre ({$remoteOrderId}) no coincide con la orden esperada ({$expectedOrderId}); reintento bloqueado.",
            ];
        }

        $rawRemoteSellerId = data_get($data, 'seller.id');
        $remoteSellerId = is_scalar($rawRemoteSellerId) ? trim((string) $rawRemoteSellerId) : '';
        if ($remoteSellerId === '') {
            return [
                'ok' => false,
                'http_status' => 503,
                'code' => 'REMOTE_SELLER_ID_MISSING',
                'message' => 'La respuesta remota de Mercado Libre no incluyó un identificador de vendedor verificable; reintento bloqueado (fail-closed).',
            ];
        }
        if ($remoteSellerId !== $expectedSellerId) {
            return [
                'ok' => false,
                'http_status' => 409,
                'code' => 'REMOTE_SELLER_MISMATCH',
                'message' => "El vendedor remoto ({$remoteSellerId}) no coincide con la cuenta propietaria ({$expectedSellerId}); reintento bloqueado.",
            ];
        }

        $remoteStatus = mb_strtolower(trim((string) ($data['status'] ?? '')));

        if ($this->isMeliOrderCancelled($remoteStatus)) {
            $order->status = $remoteStatus;
            $order->save();

            return [
                'ok' => false,
                'http_status' => 409,
                'code' => 'ORDER_CANCELLED_REMOTELY',
                'message' => "La orden ML-{$order->order_id} figura cancelada remotamente en Mercado Libre (status={$remoteStatus}); se canceló el reintento de compra.",
            ];
        }

        if ($remoteStatus !== 'paid') {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'ORDER_NOT_PAID_REMOTELY',
                'message' => "La orden ML-{$order->order_id} no está en estado paid remotamente en Mercado Libre (status={$remoteStatus}).",
            ];
        }

        return [
            'ok' => true,
            'http_status' => 200,
            'code' => null,
            'message' => '',
        ];
    }

    private function resolveOwnerUserForRetry(MeliOrder $order, User $actingUser): ?User
    {
        if ($order->meli_account_id) {
            $account = $order->relationLoaded('meliAccount')
                ? $order->meliAccount
                : MeliAccount::query()->with('user')->find($order->meli_account_id);

            return $account?->user;
        }

        if (! (bool) config('syscom.orders_from_meli.require_meli_account', true)) {
            return $actingUser;
        }

        return null;
    }

    /**
     * Consulta de solo lectura a SYSCOM para confirmar existencia en Hermosillo antes de reintentar compra.
     *
     * @param  array<int, array{id:int, tipo:string, cantidad:int}>  $productos
     * @return array{ok: bool, code: ?string, message: string, http_status?: ?int, raw?: mixed}
     */
    private function verifyHermosilloStockBeforeRetry(array $productos): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $p): int => (int) $p['id'], $productos)));
        if ($ids === []) {
            return [
                'ok' => false,
                'code' => self::CODE_SKIP_NO_ITEMS,
                'message' => 'No hay productos SYSCOM para verificar existencia.',
            ];
        }

        $scraper = app(SyscomPortalScraper::class);
        $scraperEnabled = $scraper->isEnabled();
        $branchName = trim((string) config('syscom.sucursal_nombre', 'hermosillo'));

        $shortages = [];
        $unknowns = [];
        $needApiFallback = [];

        foreach ($productos as $p) {
            $pid = (int) $p['id'];
            $needed = max(1, (int) $p['cantidad']);

            if ($scraperEnabled) {
                try {
                    $portalQty = $scraper->branchStockNuevo($pid, $branchName);
                    if ($portalQty !== null) {
                        if ($portalQty < $needed) {
                            $shortages[] = "ID {$pid} (portal Hermosillo), Solicitado: {$needed}, Existencia Hermosillo: {$portalQty}";
                        }

                        continue;
                    }
                } catch (\Throwable) {
                    // Fall through to API verification.
                }
            }

            $needApiFallback[] = $p;
        }

        if ($needApiFallback !== []) {
            $apiIds = array_values(array_unique(array_map(static fn (array $p): int => (int) $p['id'], $needApiFallback)));
            try {
                $api = app(SyscomApiService::class);
                $token = $api->getAccessToken();
                $branchCode = $this->resolveOrderBranchCode($token, $branchName);
                $items = $api->getProductsByIds($token, $apiIds, true, 'usd');
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'code' => 'STOCK_CHECK_UNAVAILABLE',
                    'message' => 'No se pudo verificar existencia en SYSCOM antes del reintento: '.mb_substr($e->getMessage(), 0, 400),
                ];
            }

            $byId = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $pid = (int) ($item['producto_id'] ?? $item['id'] ?? 0);
                if ($pid > 0) {
                    $byId[$pid] = $item;
                }
            }

            foreach ($needApiFallback as $p) {
                $pid = (int) $p['id'];
                $needed = max(1, (int) $p['cantidad']);
                $item = $byId[$pid] ?? null;

                if (! is_array($item)) {
                    return [
                        'ok' => false,
                        'code' => 'STOCK_CHECK_UNAVAILABLE',
                        'message' => "SYSCOM no devolvió información de existencia para producto {$pid}; se cancela el reintento por seguridad.",
                    ];
                }

                $existencia = is_array($item['existencia'] ?? null) ? $item['existencia'] : [];
                $totalExistencia = array_key_exists('total_existencia', $item) && is_numeric($item['total_existencia'])
                    ? max(0, (int) $item['total_existencia'])
                    : null;

                $confidence = SyscomHermosilloStock::resolveBranchStockWithConfidence(
                    $existencia,
                    $branchCode,
                    $branchName,
                    $totalExistencia,
                );

                $modelo = trim((string) ($item['modelo'] ?? $pid));
                if ($confidence['status'] === 'unknown') {
                    $unknowns[] = "Modelo: {$modelo} (ID {$pid}) sin desglose de sucursal Hermosillo en respuesta SYSCOM (total nacional={$totalExistencia})";

                    continue;
                }

                $hermosilloStock = (int) ($confidence['stock'] ?? 0);
                if ($hermosilloStock < $needed) {
                    $shortages[] = "Modelo: {$modelo} (ID {$pid}), Solicitado: {$needed}, Existencia Hermosillo: {$hermosilloStock}";
                }
            }
        }

        if ($unknowns !== []) {
            return [
                'ok' => false,
                'code' => 'SYSCOM_STOCK_UNKNOWN',
                'message' => 'No fue posible confirmar existencia local en Hermosillo (no se usa inventario nacional como sustituto): '.implode('; ', $unknowns),
                'http_status' => 503,
                'raw' => ['precheck_unknown_branch_stock' => $unknowns],
            ];
        }

        if ($shortages !== []) {
            return [
                'ok' => false,
                'code' => self::CODE_OUT_OF_STOCK,
                'message' => self::OUT_OF_STOCK_ERROR_PREFIX.' Sin existencia suficiente en Hermosillo al verificar antes de reintentar | '.implode('; ', $shortages),
                'http_status' => 200,
                'raw' => ['precheck_shortages' => $shortages],
            ];
        }

        return [
            'ok' => true,
            'code' => null,
            'message' => '',
        ];
    }

    /**
     * Reclamo durable previo a POST /carrito/generar (write-ahead guard).
     *
     * Persiste atómicamente en BD (bajo transacción + SELECT FOR UPDATE) una marca
     * `AMBIGUOUS_MANUAL_VERIFY` + entrada `in_flight` ANTES de emitir la petición HTTP.
     * De este modo:
     * - Si PHP cae, agota memoria o falla BD tras aceptar SYSCOM el POST, el registro queda
     *   bloqueado para cualquier reintento automático o manual hasta verificación humana.
     * - Si el lock de Cache expira durante una petición HTTP lenta, un segundo proceso
     *   recarga la fila desde BD, detecta la marca durable y NO envía un segundo POST.
     *
     * Nota técnica: como SYSCOM no ofrece idempotencia verificable por `orden_compra`,
     * este mecanismo previene reintentos duplicados desde SBS (fail-closed), no garantiza
     * semántica matemática exactly-once en el proveedor remoto.
     *
     * @return array{claimed: bool, token?: string, attempt?: int}
     */
    private function claimOrderForPostAtomically(
        MeliOrder $order,
        string $trigger,
        ?int $actingUserId,
        int $accountOwnerUserId,
    ): array {
        return DB::transaction(function () use ($order, $trigger, $actingUserId, $accountOwnerUserId): array {
            /** @var MeliOrder|null $fresh */
            $fresh = MeliOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if (! $fresh) {
                return ['claimed' => false];
            }

            if ($this->isMeliOrderCancelled($fresh->status) || mb_strtolower(trim((string) ($fresh->status ?? ''))) !== 'paid') {
                return ['claimed' => false];
            }

            if ($fresh->syscom_order_synced_at !== null || trim((string) ($fresh->syscom_order_folio ?? '')) !== '') {
                return ['claimed' => false];
            }

            if ($this->hasAmbiguousError($fresh)) {
                return ['claimed' => false];
            }

            $token = (string) Str::uuid();
            $now = now();
            $attemptCount = max(0, (int) ($fresh->syscom_order_attempt_count ?? 0)) + 1;

            $fresh->syscom_order_error = self::AMBIGUOUS_ERROR_PREFIX
                .' POST /carrito/generar en curso (intento #'.$attemptCount.', token='.$token.'). '
                .'Si quedó inconcluso por caída/timeout, verificar ML-'.$fresh->order_id.' en el portal SYSCOM antes de reintentar.';

            if ($this->hasReliabilityColumns($fresh)) {
                $fresh->syscom_order_error_code = self::CODE_AMBIGUOUS;
                $fresh->syscom_order_attempt_count = $attemptCount;
                $fresh->syscom_order_last_attempt_at = $now;
                $fresh->syscom_order_next_retry_at = null;

                $history = is_array($fresh->syscom_order_attempts) ? $fresh->syscom_order_attempts : [];
                $history[] = [
                    'attempt' => $attemptCount,
                    'token' => $token,
                    'at' => $now->toIso8601String(),
                    'trigger' => $trigger,
                    'outcome' => 'in_flight',
                    'error_code' => self::CODE_AMBIGUOUS,
                    'http_status' => null,
                    'folio' => null,
                    'acting_user_id' => $actingUserId,
                    'account_owner_user_id' => $accountOwnerUserId,
                    'message' => 'Intento durable registrado antes de POST /carrito/generar.',
                    'raw' => null,
                ];
                if (count($history) > self::MAX_ATTEMPT_HISTORY) {
                    $history = array_slice($history, -self::MAX_ATTEMPT_HISTORY);
                }
                $fresh->syscom_order_attempts = $history;
            }

            $fresh->save();
            $order->setRawAttributes($fresh->getAttributes(), true);

            return [
                'claimed' => true,
                'token' => $token,
                'attempt' => $attemptCount,
            ];
        });
    }

    /**
     * Ejecuta POST /carrito/generar con reclamo durable previo (write-ahead guard) y
     * persiste el resultado con clasificación estricta, respuesta original e historial.
     *
     * @param  array<int, array{id:int, tipo:string, cantidad:int}>  $productos
     * @return array{outcome: string, code: ?string, folio: ?string, message: string}
     */
    private function executeSyscomOrderPost(
        User $user,
        MeliOrder $order,
        array $productos,
        string $trigger,
        ?int $actingUserId = null,
    ): array {
        $accountOwnerUserId = (int) $user->id;

        try {
            $token = app(SyscomApiService::class)->getAccessToken();
        } catch (\Throwable $e) {
            $msg = self::PAYLOAD_ERROR_PREFIX.' No se pudo obtener token OAuth SYSCOM: '.mb_substr($e->getMessage(), 0, 500);
            $this->persistAttemptOutcome(
                order: $order,
                trigger: $trigger,
                outcome: 'payload_error',
                errorCode: self::CODE_PAYLOAD_ERROR,
                errorMessage: $msg,
                folio: null,
                httpStatus: null,
                rawResponse: null,
                markSynced: false,
                scheduleNextRetry: true,
                actingUserId: $actingUserId,
                accountOwnerUserId: $accountOwnerUserId,
                incrementAttemptCount: true,
            );

            return ['outcome' => 'payload_error', 'code' => self::CODE_PAYLOAD_ERROR, 'folio' => null, 'message' => $msg];
        }

        $baseUrl = rtrim((string) config('services.syscom.base_url', 'https://developers.syscom.mx/api/v1'), '/');

        try {
            $payload = $this->buildPayload($token, $baseUrl, $user, $order, $productos);
        } catch (\Throwable $e) {
            $msg = self::PAYLOAD_ERROR_PREFIX.' '.mb_substr($e->getMessage(), 0, 800);
            $this->persistAttemptOutcome(
                order: $order,
                trigger: $trigger,
                outcome: 'payload_error',
                errorCode: self::CODE_PAYLOAD_ERROR,
                errorMessage: $msg,
                folio: null,
                httpStatus: null,
                rawResponse: null,
                markSynced: false,
                scheduleNextRetry: true,
                actingUserId: $actingUserId,
                accountOwnerUserId: $accountOwnerUserId,
                incrementAttemptCount: true,
            );

            Log::warning('ML->SYSCOM payload inválido', [
                'meli_order_id' => $order->order_id,
                'err' => $e->getMessage(),
            ]);

            return ['outcome' => 'payload_error', 'code' => self::CODE_PAYLOAD_ERROR, 'folio' => null, 'message' => $msg];
        }

        // RECLAMO DURABLE PRE-POST: escribir AMBIGUOUS_MANUAL_VERIFY en BD antes de salir a red.
        $claim = $this->claimOrderForPostAtomically($order, $trigger, $actingUserId, $accountOwnerUserId);
        if (! $claim['claimed']) {
            Log::warning('ML->SYSCOM: reclamo durable pre-POST rechazado (orden ya procesada, ambigua o en curso por otro worker)', [
                'meli_order_id' => $order->order_id,
                'trigger' => $trigger,
            ]);

            return [
                'outcome' => 'blocked',
                'code' => 'ALREADY_CLAIMED',
                'folio' => null,
                'message' => 'La orden ya está en curso, protegida por verificación manual o sincronizada.',
            ];
        }

        $claimToken = (string) $claim['token'];
        $expectedOrdenCompra = 'ML-' . $order->order_id;
        $forbiddenValues = array_values(array_filter([
            (string) ($order->order_id ?? ''),
            (string) ($order->shipping_id ?? ''),
            (string) ($order->pack_id ?? ''),
        ], static fn (string $v): bool => trim($v) !== ''));

        try {
            $resp = Http::withToken($token)
                ->acceptJson()
                ->timeout(60)
                ->post($baseUrl . '/carrito/generar', $payload);
        } catch (\Throwable $e) {
            $msg = self::AMBIGUOUS_ERROR_PREFIX
                . ' Error de red/timeout al crear pedido en SYSCOM (' . mb_substr($e->getMessage(), 0, 500) . '). '
                . 'Verificar existencia remota de ' . $expectedOrdenCompra . ' antes de reintentar.';

            $this->persistAttemptOutcomeSafely(
                order: $order,
                trigger: $trigger,
                outcome: 'ambiguous',
                errorCode: self::CODE_AMBIGUOUS,
                errorMessage: $msg,
                folio: null,
                httpStatus: 0,
                rawResponse: ['exception' => mb_substr($e->getMessage(), 0, 500)],
                markSynced: false,
                scheduleNextRetry: false,
                actingUserId: $actingUserId,
                accountOwnerUserId: $accountOwnerUserId,
                claimToken: $claimToken,
            );

            Log::warning('ML->SYSCOM respuesta ambigua por excepción de red/timeout; no se reintentará automáticamente', [
                'meli_order_id' => $order->order_id,
                'orden_compra' => $expectedOrdenCompra,
                'manual_verification_required' => true,
                'error' => $e->getMessage(),
            ]);

            return ['outcome' => 'ambiguous', 'code' => self::CODE_AMBIGUOUS, 'folio' => null, 'message' => $msg];
        }

        $status = $resp->status();
        $rawBody = (string) $resp->body();
        $json = $resp->json();
        $rawToStore = is_array($json)
            ? $json
            : (trim($rawBody) !== '' ? ['_http_status' => $status, '_raw_body' => mb_substr($rawBody, 0, 2000)] : null);

        $classification = self::classifySyscomResponse(
            httpStatus: $status,
            json: $json,
            rawBody: $rawBody,
            expectedOrdenCompra: $expectedOrdenCompra,
            forbiddenValues: $forbiddenValues,
        );

        if ($classification['outcome'] === 'created') {
            $persisted = $this->persistAttemptOutcomeSafely(
                order: $order,
                trigger: $trigger,
                outcome: 'created',
                errorCode: null,
                errorMessage: null,
                folio: $classification['folio'],
                httpStatus: $status,
                rawResponse: $rawToStore,
                markSynced: true,
                scheduleNextRetry: false,
                actingUserId: $actingUserId,
                accountOwnerUserId: $accountOwnerUserId,
                claimToken: $claimToken,
            );

            if (! $persisted) {
                // La marca durable pre-POST (`AMBIGUOUS_MANUAL_VERIFY`) sigue en BD bloqueando duplicados.
                Log::critical('ML->SYSCOM CRITICAL: SYSCOM devolvió folio válido pero falló la persistencia en BD; la orden permanece bloqueada con AMBIGUOUS_MANUAL_VERIFY', [
                    'meli_order_id' => $order->order_id,
                    'orden_compra' => $expectedOrdenCompra,
                    'syscom_folio' => $classification['folio'],
                    'claim_token' => $claimToken,
                ]);

                return [
                    'outcome' => 'ambiguous',
                    'code' => self::CODE_AMBIGUOUS,
                    'folio' => $classification['folio'],
                    'message' => self::AMBIGUOUS_ERROR_PREFIX.' Folio recibido ('.$classification['folio'].') pero falló la persistencia en BD; asignar manualmente.',
                ];
            }

            Log::info('ML->SYSCOM pedido creado exitosamente con folio', [
                'meli_order_id' => $order->order_id,
                'syscom_folio' => $classification['folio'],
                'items' => count($productos),
                'trigger' => $trigger,
                'acting_user_id' => $actingUserId,
                'account_owner_user_id' => $accountOwnerUserId,
                'syscom_forma_pago' => is_array($json) ? data_get($json, 'resumen.forma_pago') : null,
                'syscom_codigo_pago' => is_array($json) ? data_get($json, 'resumen.codigo_pago') : null,
            ]);

            return $classification;
        }

        $this->persistAttemptOutcomeSafely(
            order: $order,
            trigger: $trigger,
            outcome: $classification['outcome'],
            errorCode: $classification['code'],
            errorMessage: $classification['message'],
            folio: null,
            httpStatus: $status,
            rawResponse: $rawToStore,
            markSynced: false,
            scheduleNextRetry: $classification['retryable'],
            actingUserId: $actingUserId,
            accountOwnerUserId: $accountOwnerUserId,
            claimToken: $claimToken,
        );

        Log::warning('ML->SYSCOM pedido no creado', [
            'meli_order_id' => $order->order_id,
            'orden_compra' => $expectedOrdenCompra,
            'outcome' => $classification['outcome'],
            'code' => $classification['code'],
            'http_status' => $status,
            'trigger' => $trigger,
            'manual_verification_required' => $classification['outcome'] === 'ambiguous',
            'error' => $classification['message'],
        ]);

        return $classification;
    }

    private function persistAttemptOutcomeSafely(
        MeliOrder $order,
        string $trigger,
        string $outcome,
        ?string $errorCode,
        ?string $errorMessage,
        ?string $folio,
        ?int $httpStatus,
        mixed $rawResponse,
        bool $markSynced,
        bool $scheduleNextRetry,
        ?int $actingUserId = null,
        ?int $accountOwnerUserId = null,
        ?string $claimToken = null,
    ): bool {
        try {
            $this->persistAttemptOutcome(
                order: $order,
                trigger: $trigger,
                outcome: $outcome,
                errorCode: $errorCode,
                errorMessage: $errorMessage,
                folio: $folio,
                httpStatus: $httpStatus,
                rawResponse: $rawResponse,
                markSynced: $markSynced,
                scheduleNextRetry: $scheduleNextRetry,
                actingUserId: $actingUserId,
                accountOwnerUserId: $accountOwnerUserId,
                incrementAttemptCount: $claimToken === null,
                claimToken: $claimToken,
            );

            return true;
        } catch (\Throwable $e) {
            Log::critical('ML->SYSCOM: error de BD al persistir resultado de intento (guardia pre-POST permanece activa)', [
                'meli_order_id' => $order->order_id,
                'outcome' => $outcome,
                'folio' => $folio,
                'claim_token' => $claimToken,
                'db_error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function persistAttemptOutcome(
        MeliOrder $order,
        string $trigger,
        string $outcome,
        ?string $errorCode,
        ?string $errorMessage,
        ?string $folio,
        ?int $httpStatus,
        mixed $rawResponse,
        bool $markSynced,
        bool $scheduleNextRetry,
        ?int $actingUserId = null,
        ?int $accountOwnerUserId = null,
        bool $incrementAttemptCount = true,
        ?string $claimToken = null,
    ): void {
        $now = now();

        if ($markSynced && $folio !== null && trim($folio) !== '') {
            $order->syscom_order_folio = trim($folio);
            $order->syscom_order_synced_at = $now;
            $order->syscom_order_error = null;
        } else {
            // Nunca marcar como sincronización exitosa un rechazo de negocio o error.
            $order->syscom_order_folio = null;
            $order->syscom_order_synced_at = null;
            $order->syscom_order_error = $errorMessage;
        }

        if ($rawResponse !== null) {
            $order->syscom_order_raw = is_array($rawResponse) ? $rawResponse : ['raw' => $rawResponse];
        }

        if ($this->hasReliabilityColumns($order)) {
            $currentCount = max(0, (int) ($order->syscom_order_attempt_count ?? 0));
            $attemptCount = $incrementAttemptCount ? ($currentCount + 1) : max(1, $currentCount);

            $order->syscom_order_error_code = $markSynced ? null : $errorCode;
            $order->syscom_order_attempt_count = $attemptCount;
            $order->syscom_order_last_attempt_at = $now;

            if ($markSynced || ! $scheduleNextRetry) {
                $order->syscom_order_next_retry_at = null;
            } else {
                $maxAttempts = max(1, (int) config('syscom.orders_from_meli.max_auto_attempts', 3));
                if ($attemptCount >= $maxAttempts) {
                    $order->syscom_order_next_retry_at = null;
                } else {
                    $backoffSchedule = (array) config('syscom.orders_from_meli.retry_backoff_minutes', [10, 30, 120]);
                    $delayMinutes = (int) ($backoffSchedule[min(count($backoffSchedule) - 1, max(0, $attemptCount - 1))] ?? 30);
                    $order->syscom_order_next_retry_at = $now->copy()->addMinutes(max(1, $delayMinutes));
                }
            }

            $history = is_array($order->syscom_order_attempts) ? $order->syscom_order_attempts : [];
            $entry = [
                'attempt' => $attemptCount,
                'token' => $claimToken,
                'at' => $now->toIso8601String(),
                'trigger' => $trigger,
                'outcome' => $outcome,
                'error_code' => $markSynced ? null : $errorCode,
                'http_status' => $httpStatus,
                'folio' => $markSynced ? $folio : null,
                'acting_user_id' => $actingUserId,
                'account_owner_user_id' => $accountOwnerUserId,
                'message' => $errorMessage ? mb_substr($errorMessage, 0, 600) : null,
                'raw' => $rawResponse,
            ];

            $updatedInPlace = false;
            if ($claimToken !== null && $history !== []) {
                $lastIdx = count($history) - 1;
                if (($history[$lastIdx]['token'] ?? null) === $claimToken && ($history[$lastIdx]['outcome'] ?? null) === 'in_flight') {
                    $history[$lastIdx] = $entry;
                    $updatedInPlace = true;
                }
            }

            if (! $updatedInPlace) {
                $history[] = $entry;
            }

            if (count($history) > self::MAX_ATTEMPT_HISTORY) {
                $history = array_slice($history, -self::MAX_ATTEMPT_HISTORY);
            }
            $order->syscom_order_attempts = $history;
        }

        $order->save();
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

