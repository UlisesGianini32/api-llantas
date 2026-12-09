<?php

namespace App\Services;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliBusinessDayWindow;
use App\Services\MercadoLibre\Orders\MeliOrderDeliveryClassifier;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use JsonException;

class MeliOrderSyncService
{
    /** @var array<string, ?string> */
    private array $itemShippingModeCache = [];

    private int $httpRequestCounter = 0;

    private string $lastStoreOutcome = 'saved';

    private ?int $lastHttpStatus = null;

    private bool $lastBudgetExhausted = false;

    private ?int $activeBudgetCeiling = null;

    private ?float $activeDeadlineMonotonic = null;

    public function getHttpRequestCount(): int
    {
        return $this->httpRequestCounter;
    }

    public function wasLastBudgetExhausted(): bool
    {
        return $this->lastBudgetExhausted;
    }

    public function __construct(
        protected StockService $stockService,
        protected SyscomOrderFromMeliService $syscomOrderFromMeli,
        protected MeliOrderDeliveryClassifier $deliveryClassifier,
        protected InventoryMeliOrderReservationDispatcher $reservationDispatcher,
        protected ?InventoryMeliOrderReconciliationFingerprint $reconciliationFingerprint = null,
        protected ?MeliOrderRemoteFreshnessGuard $freshnessGuard = null,
        protected ?MeliAccountApiClient $meliAccountApiClient = null,
    ) {
        $this->reconciliationFingerprint ??= app(InventoryMeliOrderReconciliationFingerprint::class);
        $this->freshnessGuard ??= app(MeliOrderRemoteFreshnessGuard::class);
        $this->meliAccountApiClient ??= app(MeliAccountApiClient::class);
    }

    /**
     * Construye un usuario API clonado y aislado para una cuenta MeliAccount específica.
     */
    public function makeApiUserForAccount(MeliAccount $account): ?User
    {
        $owner = $account->relationLoaded('user')
            ? $account->user
            : User::query()->find($account->user_id);

        if (! $owner) {
            return null;
        }

        /** @var User $apiUser */
        $apiUser = clone $owner;

        $apiUser->forceFill([
            'meli_id' => $account->meli_user_id,
            'access_token' => $account->access_token,
            'refresh_token' => $account->refresh_token,
            'expires_at' => $account->expires_at,
            'official_store_id' => $account->official_store_id,
        ]);

        $apiUser->setAttribute('id', $owner->id);
        $apiUser->setAttribute('meli_account_id', (int) $account->id);

        return $apiUser;
    }

    /**
     * Sincroniza todas las órdenes de un día comercial (America/Hermosillo)
     * para la cuenta de Mercado Libre representada por el User recibido.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncDay(User $user, string $date, array $options = []): array
    {
        $window = MeliBusinessDayWindow::forBusinessDate($date);

        return $this->syncSearchWindow(
            user: $user,
            dateField: 'date_created',
            apiFrom: $window['api_from'],
            apiTo: $window['api_to'],
            labelDate: $window['business_date'],
            options: $options,
        );
    }

    /**
     * Reconciliación incremental de cambios recientes (order.date_last_updated)
     * para recuperar pedidos faltantes y transiciones de estado sin reescribir
     * órdenes sin cambios.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncRecentChanges(
        User $user,
        CarbonInterface $fromUtc,
        CarbonInterface $toUtc,
        array $options = []
    ): array {
        return $this->syncSearchWindow(
            user: $user,
            dateField: 'date_last_updated',
            apiFrom: MeliBusinessDayWindow::formatApiUtc($fromUtc),
            apiTo: MeliBusinessDayWindow::formatApiUtcEndExclusive($toUtc),
            labelDate: MeliBusinessDayWindow::todayBusinessDate($toUtc),
            options: $options,
        );
    }

    /**
     * Sincroniza órdenes creadas dentro de una ventana UTC explícita [fromUtc, toUtc).
     * Permite continuar corridas `--today` truncadas sin perder ventas nuevas ni interrumpidas.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncCreatedWindow(
        User $user,
        CarbonInterface $fromUtc,
        CarbonInterface $toUtc,
        string $labelDate,
        array $options = []
    ): array {
        return $this->syncSearchWindow(
            user: $user,
            dateField: 'date_created',
            apiFrom: MeliBusinessDayWindow::formatApiUtc($fromUtc),
            apiTo: MeliBusinessDayWindow::formatApiUtcEndExclusive($toUtc),
            labelDate: $labelDate,
            options: $options,
        );
    }

    /**
     * @param  'date_created'|'date_last_updated'  $dateField
     * @param  array<string, mixed>  $options
     */
    protected function syncSearchWindow(
        User $user,
        string $dateField,
        string $apiFrom,
        string $apiTo,
        string $labelDate,
        array $options = []
    ): array {
        $meliAccountId = $this->resolveMeliAccountId($user);

        if (! $meliAccountId) {
            throw new \RuntimeException(
                'No se pudo identificar la cuenta de Mercado Libre vinculada.'
            );
        }

        $configuredSellerId = trim((string) ($user->meli_id ?? ''));
        $sellerId = ($configuredSellerId !== '' && ctype_digit($configuredSellerId) && (int) $configuredSellerId > 0)
            ? (int) $configuredSellerId
            : $this->resolveSellerId($user);

        if (! $sellerId) {
            throw new \RuntimeException(
                'No se pudo resolver el seller_id del usuario.'
            );
        }

        $maxPages = max(1, (int) ($options['max_pages'] ?? config('services.meli.orders_sync_max_pages', 20)));
        $maxRequests = max(1, (int) ($options['max_requests'] ?? config('services.meli.orders_sync_max_requests', 150)));
        $maxSeconds = max(1, (int) ($options['max_seconds'] ?? config('services.meli.orders_sync_max_seconds', 120)));
        $skipUnchanged = (bool) ($options['skip_unchanged'] ?? true);
        $skipOrderIds = array_fill_keys(
            array_map(static fn (mixed $id): string => trim((string) $id), (array) ($options['skip_order_ids'] ?? [])),
            true
        );

        $startedAt = microtime(true);
        $deadline = $startedAt + $maxSeconds;
        $requestBaseline = $this->httpRequestCounter;
        $previousCeiling = $this->activeBudgetCeiling;
        $previousDeadline = $this->activeDeadlineMonotonic;
        $this->activeBudgetCeiling = $requestBaseline + $maxRequests;
        $this->activeDeadlineMonotonic = $deadline;

        $offset = 0;
        $limit = 50;
        $pages = 0;
        $foundCount = 0;
        $savedCount = 0;
        $skippedCount = 0;
        $totalSyncedItems = 0;
        $failedCount = 0;
        $failedOrderIds = [];
        $lastProcessedTimestampUtc = null;
        $processedIdsAtCursor = [];
        $truncated = false;

        $fromParam = "order.{$dateField}.from";
        $toParam = "order.{$dateField}.to";

        try {
            do {
                if ($pages >= $maxPages || $offset >= 10000) {
                    $truncated = true;
                    Log::channel('meli_orders')->warning('ML orders search alcanzado límite de paginación', [
                        'meli_account_id' => $meliAccountId,
                        'seller_id' => $sellerId,
                        'date' => $labelDate,
                        'date_field' => $dateField,
                        'pages' => $pages,
                        'offset' => $offset,
                        'max_pages' => $maxPages,
                    ]);
                    break;
                }

                $remainingHttp = $maxRequests - ($this->httpRequestCounter - $requestBaseline);
                if ($remainingHttp <= 0 || microtime(true) >= $deadline) {
                    $truncated = true;
                    Log::channel('meli_orders')->warning('ML orders search alcanzado presupuesto de ejecución', [
                        'meli_account_id' => $meliAccountId,
                        'seller_id' => $sellerId,
                        'date' => $labelDate,
                        'http_requests' => $this->httpRequestCounter - $requestBaseline,
                        'elapsed_seconds' => round(microtime(true) - $startedAt, 2),
                    ]);
                    break;
                }

                $response = $this->sendMeliGet(
                    user: $user,
                    url: 'https://api.mercadolibre.com/orders/search',
                    query: [
                        'seller' => $sellerId,
                        'sort' => 'date_desc',
                        'offset' => $offset,
                        'limit' => $limit,
                        $fromParam => $apiFrom,
                        $toParam => $apiTo,
                    ],
                    meliAccountId: $meliAccountId,
                    timeout: 45,
                    throwOnConnectionError: true,
                    remainingHttpBudget: $remainingHttp,
                    deadlineMonotonic: $deadline,
                );

                if (! $response || ! $response->successful()) {
                    if ($this->lastBudgetExhausted && $pages > 0) {
                        $truncated = true;
                        break;
                    }

                    $status = $response?->status() ?? 0;
                    $errorCode = $this->extractSanitizedResponseError($response);

                    Log::channel('meli_orders')->error('ML orders search failed', [
                        'status' => $status,
                        'meli_error_code' => $errorCode,
                        'seller_id' => $sellerId,
                        'meli_account_id' => $meliAccountId,
                        'date' => $labelDate,
                        'date_field' => $dateField,
                        'offset' => $offset,
                    ]);

                    throw new \RuntimeException(
                        "Falló la consulta de órdenes a Mercado Libre (HTTP {$status}): {$errorCode}"
                    );
                }

                $pages++;
                $data = $response->json();

                $results = is_array($data['results'] ?? null)
                    ? $data['results']
                    : [];

                $pagingTotal = (int) data_get($data, 'paging.total', 0);

                if ($results === []) {
                    break;
                }

                foreach ($results as $orderData) {
                    if (! is_array($orderData)) {
                        continue;
                    }

                    $foundCount++;
                    $currentOrderId = trim((string) ($orderData['id'] ?? ''));

                    if ($currentOrderId !== '' && isset($skipOrderIds[$currentOrderId])) {
                        $skippedCount++;
                        $orderTs = $this->extractOrderCursorTimestampUtc($orderData, $dateField);
                        if ($orderTs !== null) {
                            if ($orderTs !== $lastProcessedTimestampUtc) {
                                $lastProcessedTimestampUtc = $orderTs;
                                $processedIdsAtCursor = [$currentOrderId];
                            } elseif (count($processedIdsAtCursor) < 200) {
                                $processedIdsAtCursor[] = $currentOrderId;
                            }
                        }

                        continue;
                    }

                    if (($this->httpRequestCounter - $requestBaseline) >= $maxRequests
                        || microtime(true) >= $deadline) {
                        $truncated = true;
                        break;
                    }

                    if ($skipUnchanged && $this->isUnchangedOrderNoOp($orderData, $meliAccountId)) {
                        $skippedCount++;
                        $orderTs = $this->extractOrderCursorTimestampUtc($orderData, $dateField);
                        if ($orderTs !== null) {
                            if ($orderTs !== $lastProcessedTimestampUtc) {
                                $lastProcessedTimestampUtc = $orderTs;
                                $processedIdsAtCursor = $currentOrderId !== '' ? [$currentOrderId] : [];
                            } elseif ($currentOrderId !== '' && count($processedIdsAtCursor) < 200) {
                                $processedIdsAtCursor[] = $currentOrderId;
                            }
                        }

                        continue;
                    }

                    try {
                        $this->lastStoreOutcome = 'saved';
                        $savedItems = $this->storeOrder($user, $orderData);

                        if ($this->lastStoreOutcome === 'skipped') {
                            $skippedCount++;
                        } else {
                            $savedCount++;
                            $totalSyncedItems += $savedItems;
                        }
                        $orderTs = $this->extractOrderCursorTimestampUtc($orderData, $dateField);
                        if ($orderTs !== null) {
                            if ($orderTs !== $lastProcessedTimestampUtc) {
                                $lastProcessedTimestampUtc = $orderTs;
                                $processedIdsAtCursor = $currentOrderId !== '' ? [$currentOrderId] : [];
                            } elseif ($currentOrderId !== '' && count($processedIdsAtCursor) < 200) {
                                $processedIdsAtCursor[] = $currentOrderId;
                            }
                        }
                    } catch (\Throwable $exception) {
                        $failedCount++;
                        if ($currentOrderId !== '' && ctype_digit($currentOrderId)) {
                            $failedOrderIds[] = $currentOrderId;
                        }
                        $orderTs = $this->extractOrderCursorTimestampUtc($orderData, $dateField);
                        if ($orderTs !== null) {
                            if ($orderTs !== $lastProcessedTimestampUtc) {
                                $lastProcessedTimestampUtc = $orderTs;
                                $processedIdsAtCursor = $currentOrderId !== '' ? [$currentOrderId] : [];
                            } elseif ($currentOrderId !== '' && count($processedIdsAtCursor) < 200) {
                                $processedIdsAtCursor[] = $currentOrderId;
                            }
                        }
                        Log::channel('meli_orders')->warning('ML order sync failed for one order', [
                            'order_id' => $orderData['id'] ?? null,
                            'meli_account_id' => $meliAccountId,
                            'error' => $this->sanitizeMeliErrorCode($exception->getMessage()),
                        ]);
                    }
                }

                if ($truncated) {
                    break;
                }

                $offset += $limit;
            } while ($offset < $pagingTotal);
        } finally {
            $this->activeBudgetCeiling = $previousCeiling;
            $this->activeDeadlineMonotonic = $previousDeadline;
        }

        return [
            'found' => $foundCount,
            'orders' => $savedCount,
            'saved' => $savedCount,
            'skipped' => $skippedCount,
            'items' => $totalSyncedItems,
            'failed' => $failedCount,
            'failed_order_ids' => array_values(array_unique($failedOrderIds)),
            'last_processed_timestamp_utc' => $lastProcessedTimestampUtc,
            'processed_ids_at_cursor' => array_values(array_unique($processedIdsAtCursor)),
            'pages' => $pages,
            'http_requests' => $this->httpRequestCounter - $requestBaseline,
            'truncated' => $truncated,
            'seller_id' => $sellerId,
            'meli_account_id' => $meliAccountId,
            'date' => $labelDate,
        ];
    }

    protected function extractOrderCursorTimestampUtc(array $orderData, string $dateField): ?string
    {
        $rawTs = $dateField === 'date_last_updated'
            ? ($orderData['last_updated'] ?? $orderData['date_last_updated'] ?? $orderData['date_created'] ?? null)
            : ($orderData['date_created'] ?? $orderData['last_updated'] ?? null);

        if (! is_string($rawTs) || trim($rawTs) === '') {
            return null;
        }

        try {
            return Carbon::parse($rawTs)->setTimezone('UTC')->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Determina si una orden entrante de /orders/search no presenta cambios materiales
     * respecto al snapshot ya guardado en BD, evitando llamadas redundantes a /shipments
     * y escrituras innecesarias.
     */
    protected function isUnchangedOrderNoOp(array $orderData, int $meliAccountId): bool
    {
        $orderId = trim((string) ($orderData['id'] ?? ''));
        if ($orderId === '') {
            return false;
        }

        $remoteUpdated = $this->stringOrNull(
            $orderData['last_updated'] ?? ($orderData['date_last_updated'] ?? null)
        );
        if ($remoteUpdated === null) {
            return false;
        }

        $existing = MeliOrder::query()
            ->where('order_id', $orderId)
            ->first();

        if (! $existing || (int) $existing->meli_account_id !== $meliAccountId) {
            return false;
        }

        if (! $existing->delivery_classified_at || $existing->needs_shipping_review) {
            return false;
        }

        $remoteStatus = trim((string) ($orderData['status'] ?? ''));
        if ($remoteStatus !== '' && strtolower($remoteStatus) !== strtolower(trim((string) ($existing->status ?? '')))) {
            return false;
        }

        $storedRaw = $this->orderDataArrayFromModel($existing);
        $storedUpdated = $this->stringOrNull(
            data_get($storedRaw, 'last_updated') ?? data_get($storedRaw, 'date_last_updated')
        );
        if ($storedUpdated === null || $storedUpdated !== $remoteUpdated) {
            return false;
        }

        $remoteShippingId = $this->stringOrNull(
            isset($orderData['shipping']['id']) ? (string) $orderData['shipping']['id'] : null
        );
        $storedShippingId = $this->stringOrNull($existing->shipping_id);
        if ($remoteShippingId !== $storedShippingId) {
            return false;
        }

        $remoteShipStatus = $this->stringOrNull(data_get($orderData, 'shipping.status'));
        if ($remoteShipStatus !== null
            && strtolower($remoteShipStatus) !== strtolower(trim((string) ($existing->shipping_status ?? '')))) {
            return false;
        }

        $remoteShipSubstatus = $this->stringOrNull(data_get($orderData, 'shipping.substatus'));
        if ($remoteShipSubstatus !== null
            && strtolower($remoteShipSubstatus) !== strtolower(trim((string) ($existing->shipping_substatus ?? '')))) {
            return false;
        }

        $remoteItems = is_array($orderData['order_items'] ?? null) ? $orderData['order_items'] : [];
        if ($remoteItems !== [] && ! $existing->items()->exists()) {
            return false;
        }

        return true;
    }

    /**
     * Sincroniza una orden específica o intenta resolver el valor recibido
     * como pack de Mercado Libre.
     */
    public function syncOrderById(
        User $user,
        string $orderId
    ): array {
        $orderId = trim($orderId);

        if ($orderId === '' || !ctype_digit($orderId)) {
            throw new \RuntimeException('order_id inválido.');
        }

        $meliAccountId = $this->resolveMeliAccountId($user);

        if (!$meliAccountId) {
            throw new \RuntimeException(
                'No se pudo identificar la cuenta de Mercado Libre vinculada.'
            );
        }

        $savedItems = 0;
        $storedOrderIds = [];

        $response = $this->sendMeliGet(
            user: $user,
            url: "https://api.mercadolibre.com/orders/{$orderId}",
            meliAccountId: $meliAccountId,
            timeout: 45,
            throwOnConnectionError: true,
        );

        if ($response && $response->successful()) {
            $orderData = $response->json();

            if (
                !is_array($orderData)
                || !isset($orderData['id'])
            ) {
                throw new \RuntimeException(
                    'Respuesta inválida al consultar la orden en Mercado Libre.'
                );
            }

            $this->assertOrderBelongsToAccount($user, $meliAccountId, $orderData, $orderId);

            $savedItems += $this->storeOrder(
                $user,
                $orderData
            );

            $storedOrderIds[] = (string) (
                $orderData['id'] ?? $orderId
            );
        } else {
            /*
             * Si /orders/{id} falla, intentar resolver como PACK.
             * En AMS a veces se utiliza el número PACK en lugar de la orden.
             */
            $packOrderIds = $this->resolveOrderIdsFromPackId(
                $user,
                $orderId
            );

            if ($packOrderIds === []) {
                Log::channel('meli_orders')->error('ML get order/pack by id failed', [
                    'status' => $response?->status() ?? 0,
                    'meli_error_code' => $this->extractSanitizedResponseError($response),
                    'input_id' => $orderId,
                    'user_id' => $user->id,
                    'meli_account_id' => $meliAccountId,
                    'meli_user_id' => $user->meli_id,
                ]);

                throw new \RuntimeException(
                    'No se encontró como orden ni como pack en Mercado Libre: '
                    . $orderId
                );
            }

            foreach ($packOrderIds as $oid) {
                $orderResp = $this->sendMeliGet(
                    user: $user,
                    url: "https://api.mercadolibre.com/orders/{$oid}",
                    meliAccountId: $meliAccountId,
                    timeout: 45,
                );

                if (! $orderResp || ! $orderResp->successful()) {
                    Log::channel('meli_orders')->warning(
                        'ML get order from pack failed',
                        [
                            'pack_id' => $orderId,
                            'order_id' => $oid,
                            'status' => $orderResp?->status() ?? 0,
                            'meli_error_code' => $this->extractSanitizedResponseError($orderResp),
                            'meli_account_id' => $meliAccountId,
                        ]
                    );

                    continue;
                }

                $orderData = $orderResp->json();

                if (
                    !is_array($orderData)
                    || !isset($orderData['id'])
                ) {
                    continue;
                }

                $savedItems += $this->storeOrder(
                    $user,
                    $orderData
                );

                $storedOrderIds[] = (string) (
                    $orderData['id'] ?? $oid
                );
            }

            if ($storedOrderIds === []) {
                throw new \RuntimeException(
                    'Se encontró el pack, pero no se pudieron sincronizar '
                    . 'órdenes del pack: '
                    . $orderId
                );
            }
        }

        return [
            'order_id' => implode(
                ',',
                array_values(
                    array_unique($storedOrderIds)
                )
            ),
            'items' => $savedItems,
            'seller_id' => $this->resolveSellerId($user),
            'meli_account_id' => $meliAccountId,
        ];
    }

    /**
     * Intenta obtener los IDs de órdenes que pertenecen a un pack.
     *
     * @return list<string>
     */
    protected function resolveOrderIdsFromPackId(
        User $user,
        string $packId
    ): array {
        $packId = trim($packId);

        if ($packId === '' || !ctype_digit($packId)) {
            return [];
        }

        $ids = [];

        $endpoints = [
            "https://api.mercadolibre.com/packs/{$packId}",
            "https://api.mercadolibre.com/marketplace/orders/pack/{$packId}",
        ];

        foreach ($endpoints as $url) {
            $resp = $this->sendMeliGet(
                user: $user,
                url: $url,
                timeout: 30,
            );

            if (! $resp || ! $resp->successful()) {
                continue;
            }

            $data = $resp->json();

            if (!is_array($data)) {
                continue;
            }

            $rows = $data['orders']
                ?? $data['results']
                ?? [];

            foreach ((array) $rows as $row) {
                $rawId = is_array($row)
                    ? ($row['id'] ?? null)
                    : $row;

                $id = trim((string) $rawId);

                if ($id !== '' && ctype_digit($id)) {
                    $ids[$id] = true;
                }
            }

            /*
             * En algunos casos /packs/{id} devuelve una sola orden
             * con estructura similar a /orders/{id}.
             */
            if (
                $ids === []
                && isset($data['id'])
                && isset($data['order_items'])
            ) {
                $single = trim((string) $data['id']);

                if (
                    $single !== ''
                    && ctype_digit($single)
                ) {
                    $ids[$single] = true;
                }
            }
        }

        return array_values(array_keys($ids));
    }

    /**
     * Guarda la orden y sus artículos en la base de datos.
     *
     * La cuenta se identifica utilizando:
     * - user.id: dueño local de las cuentas.
     * - user.meli_id: seller_id de la cuenta usada para la API.
     */
    protected function storeOrder(
        User $user,
        array $orderData
    ): int {
        $orderId = trim(
            (string) ($orderData['id'] ?? '')
        );

        if ($orderId === '') {
            throw new \RuntimeException(
                'La orden no trae id válido.'
            );
        }

        $meliAccountId = $this->resolveMeliAccountId(
            $user
        );

        if (! $meliAccountId) {
            throw new \RuntimeException(
                'No se pudo identificar la cuenta de Mercado Libre '
                . 'para guardar la orden '
                . $orderId
                . '.'
            );
        }

        $status = (string) (
            $orderData['status'] ?? ''
        );

        $resource = '/orders/' . $orderId;

        $dateCreated = $orderData['date_created']
            ?? null;

        $dateUpdated = $orderData['last_updated']
            ?? (
                $orderData['date_last_updated']
                ?? null
            );

        $createdAt = $dateCreated
            ? Carbon::parse($dateCreated)
                ->timezone(config('app.timezone'))
            : now();

        $updatedAt = $dateUpdated
            ? Carbon::parse($dateUpdated)
                ->timezone(config('app.timezone'))
            : now();

        /*
         * Consultas HTTP externas (/shipments/{id}, /items/{id}) se ejecutan FUERA
         * de la transacción SQL para no retener conexiones/locks durante latencia de red.
         */
        $shipping = $this->resolveShippingData(
            $user,
            $orderData,
            $createdAt
        );

        $packId = $this->stringOrNull(
            data_get($orderData, 'pack_id')
        );

        $existingOrder = MeliOrder::query()
            ->with('items')
            ->where('order_id', $orderId)
            ->first();

        // Prevent transient /shipments/{id} failures from clobbering a known
        // fulfilled shipping_status back to null (which could otherwise trigger re-reservation).
        if ($shipping['shipping_status'] === null
            && $existingOrder
            && in_array(strtolower(trim((string) ($existingOrder->shipping_status ?? ''))), ['shipped', 'delivered', 'in_transit'], true)) {
            $shipping['shipping_status'] = $existingOrder->shipping_status;
            $shipping['shipping_substatus'] ??= $existingOrder->shipping_substatus;
            $shipping['shipping_raw'] ??= $existingOrder->shipping_raw;
        }

        $itemShippingModes = $this->resolveItemShippingModes(
            $user,
            $orderData,
            $shipping['shipping_id'],
            $existingOrder
        );

        $delivery = $this->deliveryClassifier->classify(
            $orderData,
            $shipping['shipping_id'],
            $itemShippingModes
        );

        if ($delivery['shipping_mode'] !== null) {
            $shipping['shipping_mode'] = $delivery['shipping_mode'];
        }

        $displayId = $this->resolveDisplayId(
            $orderData,
            $shipping
        );

        return DB::transaction(
            function () use (
                $user,
                $orderData,
                $orderId,
                $meliAccountId,
                $status,
                $resource,
                $createdAt,
                $updatedAt,
                $shipping,
                $packId,
                $delivery,
                $displayId
            ) {
                $previousFingerprint = null;

                /*
                 * Serializa actualizaciones concurrentes del mismo pedido bajo bloqueo de fila
                 * (orden global: meli_orders -> inventory_meli_order_reconciliations -> jobs)
                 * después de concluir las llamadas HTTP a Mercado Libre.
                 */
                $lockedExistingOrder = MeliOrder::query()
                    ->where('order_id', $orderId)
                    ->lockForUpdate()
                    ->first();

                $payloadClassification = $this->freshnessGuard->classifyOrderPayload($orderData);
                $acceptOrderUpdate = $payloadClassification['valid'];
                $acceptShipmentUpdate = true;
                $replaceItems = $payloadClassification['kind'] === MeliOrderRemoteFreshnessGuard::PAYLOAD_COMPLETE;
                $advanceFullRaw = $payloadClassification['kind'] !== MeliOrderRemoteFreshnessGuard::PAYLOAD_PARTIAL;
                $orderFreshness = null;

                if (! $payloadClassification['valid'] && ! $lockedExistingOrder) {
                    $this->lastStoreOutcome = 'skipped';
                    Log::warning('ML sync storeOrder descartó payload nuevo inválido', [
                        'order_id' => $orderId,
                        'reason' => $payloadClassification['reason'],
                    ]);

                    return 0;
                }

                if ($lockedExistingOrder) {
                    $lockedExistingOrder->load('items');
                    $previousFingerprint = $this->reconciliationFingerprint->forOrder($lockedExistingOrder);

                    $orderFreshness = $this->freshnessGuard->evaluateOrderUpdate(
                        $lockedExistingOrder,
                        $orderData,
                        $meliAccountId,
                    );
                    $acceptOrderUpdate = $orderFreshness['accept'];
                    $replaceItems = $orderFreshness['replace_items'];
                    $advanceFullRaw = $orderFreshness['advance_full_raw_timestamp'];

                    $incomingShipmentRaw = is_array($shipping['shipping_raw'] ?? null)
                        ? $shipping['shipping_raw']
                        : (is_array($orderData['shipping'] ?? null) ? $orderData['shipping'] : null);
                    $shipmentFreshness = $this->freshnessGuard->evaluateShipmentUpdate(
                        $lockedExistingOrder,
                        $incomingShipmentRaw,
                        $shipping['shipping_status'] ?? null,
                        $shipping['shipping_id'] ?? null,
                        orderAuthorizesNewShippingId: $acceptOrderUpdate,
                    );
                    $acceptShipmentUpdate = $shipmentFreshness['accept'];

                    if (! $acceptOrderUpdate && ! $acceptShipmentUpdate) {
                        $this->lastStoreOutcome = 'skipped';
                        Log::warning('ML sync storeOrder descartado por control temporal o integridad', [
                            'meli_order_id' => $lockedExistingOrder->id,
                            'order_id' => $orderId,
                            'order_reason' => $orderFreshness['reason'],
                            'order_payload_kind' => $orderFreshness['payload_kind'],
                            'order_stored_ts_utc' => $orderFreshness['stored_timestamp_utc'],
                            'order_incoming_ts_utc' => $orderFreshness['incoming_timestamp_utc'],
                            'shipment_reason' => $shipmentFreshness['reason'],
                            'shipment_stored_ts_utc' => $shipmentFreshness['stored_timestamp_utc'],
                            'shipment_incoming_ts_utc' => $shipmentFreshness['incoming_timestamp_utc'],
                        ]);

                        return 0;
                    }

                    if (! $acceptShipmentUpdate) {
                        Log::warning('ML sync storeOrder preservó envío local más reciente', [
                            'meli_order_id' => $lockedExistingOrder->id,
                            'order_id' => $orderId,
                            'shipment_reason' => $shipmentFreshness['reason'],
                            'shipment_stored_ts_utc' => $shipmentFreshness['stored_timestamp_utc'],
                            'shipment_incoming_ts_utc' => $shipmentFreshness['incoming_timestamp_utc'],
                        ]);

                        $shipping['shipping_id'] = $lockedExistingOrder->shipping_id ?? $shipping['shipping_id'];
                        $shipping['shipping_mode'] = $lockedExistingOrder->shipping_mode ?? $shipping['shipping_mode'];
                        $shipping['shipping_type'] = $lockedExistingOrder->shipping_type ?? $shipping['shipping_type'];
                        $shipping['shipping_status'] = $lockedExistingOrder->shipping_status;
                        $shipping['shipping_substatus'] = $lockedExistingOrder->shipping_substatus;
                        $shipping['shipping_logistic_type'] = $lockedExistingOrder->shipping_logistic_type ?? $shipping['shipping_logistic_type'];
                        $shipping['shipping_process_date'] = $lockedExistingOrder->shipping_process_date ?? $shipping['shipping_process_date'];
                        $shipping['shipping_raw'] = $lockedExistingOrder->shipping_raw;
                    }
                }

                if ($lockedExistingOrder && ! $acceptOrderUpdate && $acceptShipmentUpdate) {
                    Log::warning('ML sync storeOrder preservó pedido local más reciente y aplicó únicamente envío más reciente', [
                        'meli_order_id' => $lockedExistingOrder->id,
                        'order_id' => $orderId,
                        'order_reason' => $orderFreshness['reason'] ?? 'stale_remote_order',
                    ]);

                    $lockedExistingOrder->forceFill([
                        'shipping_id' => $shipping['shipping_id'] ?? $lockedExistingOrder->shipping_id,
                        'shipping_mode' => $shipping['shipping_mode'] ?? $lockedExistingOrder->shipping_mode,
                        'shipping_type' => $shipping['shipping_type'] ?? $lockedExistingOrder->shipping_type,
                        'shipping_status' => $shipping['shipping_status'],
                        'shipping_substatus' => $shipping['shipping_substatus'],
                        'shipping_logistic_type' => $shipping['shipping_logistic_type'] ?? $lockedExistingOrder->shipping_logistic_type,
                        'shipping_process_date' => $shipping['shipping_process_date'] ?? $lockedExistingOrder->shipping_process_date,
                        'shipping_raw' => $this->preserveLegacySellerShippingCost(
                            $shipping['shipping_raw'] ?? $lockedExistingOrder->shipping_raw,
                            $lockedExistingOrder->shipping_raw,
                        ),
                    ])->save();
                    $lockedExistingOrder->load('items');

                    $this->reservationDispatcher->dispatchAfterCommit($lockedExistingOrder, $previousFingerprint);

                    return 0;
                }

                if ($shipping['shipping_status'] === null
                    && $lockedExistingOrder
                    && in_array(strtolower(trim((string) ($lockedExistingOrder->shipping_status ?? ''))), ['shipped', 'delivered', 'in_transit'], true)) {
                    $shipping['shipping_status'] = $lockedExistingOrder->shipping_status;
                    $shipping['shipping_substatus'] ??= $lockedExistingOrder->shipping_substatus;
                    $shipping['shipping_raw'] ??= $lockedExistingOrder->shipping_raw;
                }

                $effectiveStatus = array_key_exists('status', $orderData) && $orderData['status'] !== null
                    ? $status
                    : ($lockedExistingOrder?->status ?? $status);

                $effectiveRaw = ($lockedExistingOrder && ! $advanceFullRaw)
                    ? $this->freshnessGuard->mergePartialOrderRaw(
                        is_array($lockedExistingOrder->raw) ? $lockedExistingOrder->raw : [],
                        $orderData,
                    )
                    : $orderData;

                $shippingRawToStore = $this->preserveLegacySellerShippingCost(
                    $shipping['shipping_raw'] ?? null,
                    $lockedExistingOrder?->shipping_raw,
                );

                /*
                 * order_id es único en Mercado Libre.
                 *
                 * Cuando una orden antigua ya existe sin meli_account_id,
                 * esta actualización le asignará la cuenta correcta.
                 * Los campos dedicados seller_shipping_cost* no se sobrescriben aquí.
                 */
                $order = MeliOrder::updateOrCreate(
                    [
                        'order_id' => $orderId,
                    ],
                    [
                        'meli_account_id' => $meliAccountId,
                        'topic' => 'orders_v2',
                        'resource' => $resource,
                        'status' => $effectiveStatus,
                        'raw' => $effectiveRaw,

                        'shipping_id' => $shipping['shipping_id'],
                        'pack_id' => $packId,
                        'shipping_mode' => $shipping['shipping_mode'],
                        'shipping_type' => $shipping['shipping_type'],
                        'shipping_status' => $shipping['shipping_status'],
                        'shipping_substatus' => $shipping['shipping_substatus'],
                        'shipping_logistic_type' => $shipping[
                            'shipping_logistic_type'
                        ],
                        'delivery_type' => $delivery['delivery_type'],
                        'delivery_classification_reason' => $delivery['reason'],
                        'delivery_classified_at' => now(),
                        'needs_shipping_review' => $delivery['needs_review'],
                        'shipping_process_date' => $shipping[
                            'shipping_process_date'
                        ],
                        'shipping_raw' => $shippingRawToStore,

                        'display_id' => $displayId,

                        'created_at' => $createdAt,
                        'updated_at' => $updatedAt,
                    ]
                );

                /*
                 * Reemplazamos los artículos SOLO cuando el payload contiene `order_items`
                 * completos y válidos; jamás borramos líneas existentes ante payloads parciales.
                 */
                $savedItems = 0;
                if ($replaceItems) {
                    MeliOrderItem::where(
                        'meli_order_id',
                        $order->id
                    )->delete();

                    $items = is_array(
                        $orderData['order_items'] ?? null
                    )
                        ? $orderData['order_items']
                        : [];

                    $storesLineIdentity = Schema::hasColumn('meli_order_items', 'variation_id')
                        && Schema::hasColumn('meli_order_items', 'remote_line_key');

                    foreach ($items as $item) {
                        if (!is_array($item)) {
                            continue;
                        }

                        $itemInfo = is_array(
                            $item['item'] ?? null
                        )
                            ? $item['item']
                            : [];

                        $variationId = data_get($itemInfo, 'variation_id') ?? data_get($item, 'variation_id');
                        $listingId = trim((string) ($itemInfo['id'] ?? ''));
                        $lineKey = $listingId !== '' ? $listingId.':'.(string) ($variationId ?? '') : null;

                        $variationText = $this->buildVariationText(
                            $itemInfo,
                            $item
                        );

                        MeliOrderItem::create([
                            'meli_order_id' => $order->id,
                            'item_id' => $listingId,
                            ...($storesLineIdentity ? [
                                'variation_id' => ($variationId !== null && trim((string) $variationId) !== '') ? trim((string) $variationId) : null,
                                'remote_line_key' => $lineKey,
                            ] : []),
                            'sku' => (string) (
                                $itemInfo['seller_sku']
                                ?? $itemInfo['seller_custom_field']
                                ?? ''
                            ),
                            'title' => (string) (
                                $itemInfo['title'] ?? ''
                            ),
                            'variation_text' => $variationText,
                            'quantity' => (int) (
                                $item['quantity'] ?? 0
                            ),
                            'unit_price' => (float) (
                                $item['unit_price'] ?? 0
                            ),
                            'created_at' => $createdAt,
                            'updated_at' => $updatedAt,
                        ]);

                        $savedItems++;
                    }
                }

                $order->load('items');

                /*
                 * Mantiene el comportamiento actual:
                 * descuenta el inventario según SKU vendido.
                 */
                $this->stockService
                    ->applyStockFromMeliOrderIfNeeded($order);

                /*
                 * Concilia la venta/cancelación contra el stock compartido
                 * de las cuentas 1 y 2. Los errores no detienen el sync normal.
                 */
                try {
                    app(\App\Services\MeliSharedStockOrderService::class)->reconcile($order);
                } catch (\Throwable $sharedStockException) {
                    report($sharedStockException);
                    \Illuminate\Support\Facades\Log::warning(
                        'MELI SHARED STOCK: no se pudo conciliar la orden',
                        [
                            'meli_order_id' => $order->id ?? null,
                            'order_id' => $order->order_id ?? null,
                            'meli_account_id' => $order->meli_account_id ?? null,
                            'error' => $sharedStockException->getMessage(),
                        ]
                    );
                }

                /*
                 * Mantiene la creación/sincronización de pedidos SYSCOM.
                 *
                 * El User recibido incluye el token y meli_id de la cuenta
                 * que originó la venta.
                 */
                $this->syscomOrderFromMeli
                    ->handleAfterMeliSync($user, $order);

                $this->reservationDispatcher->dispatchAfterCommit($order, $previousFingerprint);

                return $savedItems;
            }
        );
    }

    /**
     * Obtiene el modo de envío de cada artículo. Las respuestas se reutilizan
     * durante toda la corrida y el snapshot persistido evita consultas cuando
     * Mercado Libre no cambió la orden.
     *
     * @return list<?string>
     */
    protected function resolveItemShippingModes(
        User $user,
        array $orderData,
        ?string $shippingId,
        ?MeliOrder $existingOrder
    ): array {
        if ($shippingId !== null && trim($shippingId) !== '') {
            return [];
        }

        $items = is_array($orderData['order_items'] ?? null)
            ? $orderData['order_items']
            : [];

        if ($items === []) {
            return [];
        }

        $reuseStoredMode = $this->canReuseStoredShippingMode($existingOrder, $orderData);
        $modes = [];

        foreach ($items as $orderItem) {
            if (! is_array($orderItem)) {
                $modes[] = null;

                continue;
            }

            $mode = $this->stringOrNull(
                data_get($orderItem, 'item.shipping.mode')
                ?? data_get($orderItem, 'shipping.mode')
            );

            if ($mode === null && $reuseStoredMode) {
                $mode = $this->stringOrNull($existingOrder?->shipping_mode);
            }

            if ($mode === null) {
                $itemId = $this->stringOrNull(data_get($orderItem, 'item.id'));
                $mode = $itemId !== null
                    ? $this->fetchItemShippingMode($user, $itemId)
                    : null;
            }

            $modes[] = $mode;
        }

        return $modes;
    }

    protected function canReuseStoredShippingMode(?MeliOrder $order, array $remote): bool
    {
        if (! $order || $order->needs_shipping_review || ! $order->delivery_classified_at || ! $order->shipping_mode) {
            return false;
        }

        $storedRaw = $this->orderDataArrayFromModel($order);
        $storedUpdated = $this->stringOrNull(
            data_get($storedRaw, 'last_updated') ?? data_get($storedRaw, 'date_last_updated')
        );
        $remoteUpdated = $this->stringOrNull(
            data_get($remote, 'last_updated') ?? data_get($remote, 'date_last_updated')
        );

        return $storedUpdated !== null && $storedUpdated === $remoteUpdated;
    }

    protected function fetchItemShippingMode(User $user, string $itemId): ?string
    {
        $cacheKey = implode(':', [
            (string) ($this->resolveMeliAccountId($user) ?? $user->id),
            $itemId,
        ]);

        if (array_key_exists($cacheKey, $this->itemShippingModeCache)) {
            return $this->itemShippingModeCache[$cacheKey];
        }

        $response = $this->sendMeliGet(
            user: $user,
            url: "https://api.mercadolibre.com/items/{$itemId}",
            timeout: 20,
            maxAttempts: 2,
        );

        if (! $response || ! $response->successful()) {
            Log::warning('ML item shipping mode lookup failed', [
                'item_id' => $itemId,
                'status' => $response?->status() ?? 0,
                'meli_account_id' => $this->resolveMeliAccountId($user),
            ]);

            return $this->itemShippingModeCache[$cacheKey] = null;
        }

        return $this->itemShippingModeCache[$cacheKey] = $this->stringOrNull(
            data_get($response->json(), 'shipping.mode')
        );
    }

    /**
     * Busca la fila de meli_accounts que corresponde al User/API User.
     *
     * Para una cuenta secundaria, el controlador crea un clon del usuario
     * principal y reemplaza meli_id y los tokens con los de MeliAccount.
     */
    protected function resolveMeliAccountId(
        User $user
    ): ?int {
        $ownerUserId = (int) ($user->id ?? 0);

        if ($ownerUserId <= 0) {
            return null;
        }

        $meliUserId = trim(
            (string) ($user->meli_id ?? '')
        );

        $explicitAccountId = (int) ($user->getAttribute('meli_account_id') ?? 0);

        if ($explicitAccountId > 0) {
            $query = MeliAccount::query()
                ->whereKey($explicitAccountId)
                ->where('user_id', $ownerUserId);

            if ($meliUserId !== '') {
                $query->where('meli_user_id', $meliUserId);
            }

            $matchedId = $query->value('id');

            return $matchedId ? (int) $matchedId : null;
        }

        if ($meliUserId === '') {
            return null;
        }

        $accountId = MeliAccount::query()
            ->where('user_id', $ownerUserId)
            ->where(
                'meli_user_id',
                $meliUserId
            )
            ->value('id');

        if ($accountId) {
            return (int) $accountId;
        }

        /*
         * Nunca hacer fallback a la cuenta default cuando el usuario trae un
         * meli_id que pertenece a otra cuenta o no coincide con la cuenta default.
         * Solo se permite el fallback legacy si la cuenta default no tiene
         * meli_user_id registrado todavía.
         */
        $legacyDefault = MeliAccount::query()
            ->where('user_id', $ownerUserId)
            ->where('is_default', true)
            ->where(function ($query) {
                $query->whereNull('meli_user_id')
                    ->orWhere('meli_user_id', '');
            })
            ->value('id');

        return $legacyDefault
            ? (int) $legacyDefault
            : null;
    }

    /**
     * Resuelve el modelo MeliAccount exacto correspondiente al User/API User.
     */
    protected function resolveMeliAccount(User $user): ?MeliAccount
    {
        $accountId = $this->resolveMeliAccountId($user);

        if (! $accountId) {
            return null;
        }

        return MeliAccount::query()
            ->whereKey($accountId)
            ->where('user_id', (int) $user->id)
            ->first();
    }

    /**
     * Consulta /users/me para comprobar a qué vendedor pertenece el token.
     */
    protected function resolveSellerId(
        User $user
    ): ?int {
        $response = $this->sendMeliGet(
            user: $user,
            url: 'https://api.mercadolibre.com/users/me',
            timeout: 30,
        );

        if (! $response || ! $response->successful()) {
            Log::channel('meli_orders')->error('ML users/me failed', [
                'status' => $response?->status() ?? 0,
                'meli_error_code' => $this->extractSanitizedResponseError($response),
                'user_id' => $user->id,
                'configured_meli_id' => $user->meli_id,
            ]);

            return null;
        }

        $sellerId = (int) (
            $response->json('id') ?? 0
        );

        if (
            $sellerId > 0
            && trim((string) $user->meli_id) !== ''
            && (string) $sellerId
                !== trim((string) $user->meli_id)
        ) {
            Log::warning(
                'ML token seller_id differs from configured meli_id',
                [
                    'user_id' => $user->id,
                    'token_seller_id' => $sellerId,
                    'configured_meli_id' => $user->meli_id,
                ]
            );
        }

        return $sellerId > 0
            ? $sellerId
            : null;
    }

    /**
     * Obtiene y normaliza la información de envío de una orden.
     */
    protected function resolveShippingData(
        User $user,
        array $orderData,
        Carbon $createdAt
    ): array {
        $orderShipping = is_array(
            $orderData['shipping'] ?? null
        )
            ? $orderData['shipping']
            : [];

        $shippingId = data_get(
            $orderData,
            'shipping.id'
        ) ?? data_get(
            $orderShipping,
            'id'
        );

        $fulfilled = data_get(
            $orderData,
            'fulfilled'
        );

        $fallbackMode = $this->normalizeShippingModeFromOrder(
            $orderData,
            $orderShipping
        );

        $fallbackType = $this->resolveShippingTypeFromOrder(
            $orderData,
            $orderShipping
        );

        $data = [
            'shipping_id' => $shippingId
                ? (string) $shippingId
                : null,

            'shipping_mode' => $fallbackMode,
            'shipping_type' => $fallbackType,

            'shipping_status' => $this->stringOrNull(
                data_get(
                    $orderShipping,
                    'status'
                )
            ),

            'shipping_substatus' => $this->stringOrNull(
                data_get(
                    $orderShipping,
                    'substatus'
                )
            ),

            'shipping_logistic_type' => $this->stringOrNull(
                data_get(
                    $orderShipping,
                    'logistic_type'
                )
            ),

            'shipping_process_date' => null,
            'shipping_raw' => null,
        ];

        if ($fulfilled === true) {
            $data['shipping_mode'] = 'fulfillment';
        }

        if ($shippingId) {
            $shipment = $this->fetchShipment(
                $user,
                (string) $shippingId
            );

            if (is_array($shipment)) {
                $data = array_merge(
                    $data,
                    $this->shippingAttributesFromShipment(
                        $shipment,
                        $orderData,
                        $createdAt,
                        $data['shipping_mode'],
                        $data['shipping_type']
                    )
                );
            }
        }

        if (empty($data['shipping_process_date'])) {
            $data['shipping_process_date'] =
                $this->resolveShippingProcessDateFromOrder(
                    $orderData,
                    $createdAt,
                    $data['shipping_mode']
                );
        }

        return $data;
    }

    /**
     * Actualiza en BD los estados de envíos obtenidos desde:
     *
     * GET /shipments/{id}
     *
     * Solo actualiza órdenes pertenecientes a la cuenta cuyo token se usó.
     *
     * @return int Cantidad de filas actualizadas.
     */
    public function refreshShipmentsByShippingIds(
        User $user,
        array $shippingIds,
        ?int $expectedMeliAccountId = null
    ): int {
        $ids = [];

        foreach ($shippingIds as $id) {
            $id = trim((string) $id);

            if ($id !== '') {
                $ids[$id] = true;
            }
        }

        $ids = array_keys($ids);

        if ($ids === []) {
            return 0;
        }

        $meliAccountId = $this->resolveMeliAccountId(
            $user
        );

        if (
            ! $meliAccountId
            || ($expectedMeliAccountId !== null && $meliAccountId !== $expectedMeliAccountId)
        ) {
            Log::warning(
                'ML refresh shipments skipped: account not resolved or mismatched',
                [
                    'user_id' => $user->id,
                    'meli_user_id' => $user->meli_id,
                    'resolved_meli_account_id' => $meliAccountId,
                    'expected_meli_account_id' => $expectedMeliAccountId,
                    'shipping_ids_count' => count($ids),
                ]
            );

            return 0;
        }

        $token = trim((string) ($user->access_token ?? ''));

        if ($token === '') {
            Log::warning(
                'ML refresh shipments skipped: missing access token',
                [
                    'user_id' => $user->id,
                    'meli_user_id' => $user->meli_id,
                    'meli_account_id' => $meliAccountId,
                    'shipping_ids_count' => count($ids),
                ]
            );

            return 0;
        }

        /*
         * Garantizar aislamiento antes de consultar la API de Mercado Libre:
         * solo se consultan shipping_ids que pertenecen realmente a esta cuenta.
         */
        $ownedIds = MeliOrder::query()
            ->where('meli_account_id', $meliAccountId)
            ->whereIn('shipping_id', $ids)
            ->distinct()
            ->pluck('shipping_id')
            ->map(static fn ($id): string => trim((string) $id))
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();

        if ($ownedIds === []) {
            return 0;
        }

        $delayUs = max(
            0,
            (int) config(
                'ams_colecta.refresh_shipments_delay_micros',
                80000
            )
        );

        $touched = 0;

        foreach ($ownedIds as $shippingId) {
            $report = $this->refreshSingleShipmentWithReport(
                user: $user,
                shippingId: $shippingId,
                expectedMeliAccountId: $meliAccountId,
            );

            $touched += $report['touched_rows'];

            if ($delayUs > 0) {
                usleep($delayUs);
            }
        }

        return $touched;
    }

    /**
     * Consulta un único envío en GET /shipments/{id} para una cuenta propietaria verificada,
     * persiste columnas normalizadas y `shipping_raw` bajo `lockForUpdate()`, y devuelve
     * reporte detallado (estado HTTP, rate limiting, filas tocadas y transición a ready_to_print).
     *
     * @return array{
     *     ok: bool,
     *     http_status: int,
     *     rate_limited: bool,
     *     touched_rows: int,
     *     transitioned_to_ready_to_print: bool,
     *     new_status: ?string,
     *     new_substatus: ?string,
     *     http_requests: int,
     *     error: ?string
     * }
     */
    public function refreshSingleShipmentWithReport(
        User $user,
        string $shippingId,
        int $expectedMeliAccountId,
        ?int $maxAttempts = null,
        ?int $remainingHttpBudget = null,
        ?float $deadlineMonotonic = null
    ): array {
        $shippingId = trim($shippingId);
        $requestBaseline = $this->httpRequestCounter;
        $this->lastHttpStatus = null;
        $this->lastBudgetExhausted = false;

        if ($shippingId === '') {
            return [
                'ok' => false,
                'http_status' => 0,
                'rate_limited' => false,
                'budget_exhausted' => false,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => 0,
                'error' => 'shipping_id vacío',
            ];
        }

        if ($remainingHttpBudget !== null && $remainingHttpBudget <= 0) {
            return [
                'ok' => false,
                'http_status' => 0,
                'rate_limited' => false,
                'budget_exhausted' => true,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => 0,
                'error' => 'Presupuesto HTTP agotado',
            ];
        }

        $meliAccountId = $this->resolveMeliAccountId($user);
        if (! $meliAccountId || $meliAccountId !== $expectedMeliAccountId) {
            return [
                'ok' => false,
                'http_status' => 0,
                'rate_limited' => false,
                'budget_exhausted' => false,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => 0,
                'error' => 'Cuenta propietaria no coincide',
            ];
        }

        $hasOwnedOrders = MeliOrder::query()
            ->where('shipping_id', $shippingId)
            ->where('meli_account_id', $meliAccountId)
            ->exists();

        if (! $hasOwnedOrders) {
            return [
                'ok' => false,
                'http_status' => 0,
                'rate_limited' => false,
                'budget_exhausted' => false,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => 0,
                'error' => 'El envío no pertenece a la cuenta seleccionada',
            ];
        }

        $response = $this->sendMeliGet(
            user: $user,
            url: "https://api.mercadolibre.com/shipments/{$shippingId}",
            meliAccountId: $meliAccountId,
            timeout: 30,
            maxAttempts: $maxAttempts,
            remainingHttpBudget: $remainingHttpBudget,
            deadlineMonotonic: $deadlineMonotonic,
        );

        $httpUsed = $this->httpRequestCounter - $requestBaseline;
        $httpStatus = $response?->status() ?? ($this->lastHttpStatus ?? 0);

        if (! $response || ! $response->successful()) {
            $errorCode = $this->lastBudgetExhausted && ! $response
                ? 'budget_exhausted'
                : $this->extractSanitizedResponseError($response);

            Log::channel('meli_orders')->warning('ML shipment lookup failed', [
                'shipping_id' => $shippingId,
                'status' => $httpStatus,
                'meli_error_code' => $errorCode,
                'budget_exhausted' => $this->lastBudgetExhausted,
                'meli_account_id' => $meliAccountId,
                'meli_user_id' => $user->meli_id,
            ]);

            return [
                'ok' => false,
                'http_status' => $httpStatus,
                'rate_limited' => $httpStatus === 429,
                'budget_exhausted' => $this->lastBudgetExhausted,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => $httpUsed,
                'error' => $errorCode,
            ];
        }

        $shipment = $response->json();
        if (! is_array($shipment)) {
            return [
                'ok' => false,
                'http_status' => $httpStatus,
                'rate_limited' => false,
                'budget_exhausted' => false,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => $httpUsed,
                'error' => 'Respuesta JSON inválida de /shipments',
            ];
        }

        // P1-05: validar que la respuesta de Mercado Libre corresponda exactamente al shipping_id solicitado.
        $remoteShipmentId = trim((string) ($shipment['id'] ?? ''));
        if ($remoteShipmentId !== '' && $remoteShipmentId !== $shippingId) {
            Log::channel('meli_orders')->warning('ML shipment response id mismatch', [
                'requested_shipping_id' => $shippingId,
                'remote_shipping_id' => $remoteShipmentId,
                'meli_account_id' => $meliAccountId,
            ]);

            return [
                'ok' => false,
                'http_status' => $httpStatus,
                'rate_limited' => false,
                'budget_exhausted' => false,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => null,
                'new_substatus' => null,
                'http_requests' => $httpUsed,
                'error' => 'Respuesta de /shipments no corresponde al shipping_id solicitado',
            ];
        }

        $orders = MeliOrder::query()
            ->with('items')
            ->where('shipping_id', $shippingId)
            ->where('meli_account_id', $meliAccountId)
            ->get();

        if ($orders->isEmpty()) {
            return [
                'ok' => true,
                'http_status' => $httpStatus,
                'rate_limited' => false,
                'touched_rows' => 0,
                'transitioned_to_ready_to_print' => false,
                'new_status' => $this->stringOrNull(data_get($shipment, 'status')),
                'new_substatus' => $this->stringOrNull(data_get($shipment, 'substatus')),
                'http_requests' => $httpUsed,
                'error' => null,
            ];
        }

        $first = $orders->first();
        $orderData = $this->orderDataArrayFromModel($first);
        $createdAt = $first->created_at ? Carbon::parse($first->created_at) : now();

        $attrs = $this->shippingAttributesFromShipment(
            $shipment,
            $orderData,
            $createdAt,
            $first->shipping_mode,
            $first->shipping_type
        );

        $wasReadyToPrint = strtolower(trim((string) ($first->shipping_status ?? ''))) === 'ready_to_ship'
            && strtolower(trim((string) ($first->shipping_substatus ?? ''))) === 'ready_to_print';
        $isNowReadyToPrint = strtolower(trim((string) ($attrs['shipping_status'] ?? ''))) === 'ready_to_ship'
            && strtolower(trim((string) ($attrs['shipping_substatus'] ?? ''))) === 'ready_to_print';

        $touched = DB::transaction(function () use ($shippingId, $meliAccountId, $shipment, $attrs): int {
            $lockedOrders = MeliOrder::query()
                ->where('shipping_id', $shippingId)
                ->where('meli_account_id', $meliAccountId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedOrders->isEmpty()) {
                return 0;
            }

            $lockedOrders->load('items');
            $previousSnapshots = [];
            $newShippingStatus = strtolower(trim((string) ($attrs['shipping_status'] ?? '')));
            $updatedCount = 0;

            foreach ($lockedOrders as $existing) {
                $incomingShipId = filled($shipment['id'] ?? null) ? (string) $shipment['id'] : (string) $shippingId;
                $freshness = $this->freshnessGuard->evaluateShipmentUpdate(
                    $existing,
                    $shipment,
                    $attrs['shipping_status'] ?? null,
                    $incomingShipId,
                    orderAuthorizesNewShippingId: false,
                );

                if (! $freshness['accept']) {
                    Log::warning('ML refreshShipments descartó actualización de envío obsoleta o ambigua', [
                        'meli_order_id' => $existing->id,
                        'order_id' => $existing->order_id,
                        'meli_account_id' => $meliAccountId,
                        'shipping_id' => $shippingId,
                        'reason' => $freshness['reason'],
                        'stored_timestamp_utc' => $freshness['stored_timestamp_utc'],
                        'incoming_timestamp_utc' => $freshness['incoming_timestamp_utc'],
                    ]);

                    continue;
                }

                $oldShippingStatus = strtolower(trim((string) ($existing->shipping_status ?? '')));
                if ($oldShippingStatus !== $newShippingStatus) {
                    $previousSnapshots[(int) $existing->id] = $this->reconciliationFingerprint->forOrder($existing);
                }

                $perOrderAttrs = $attrs;
                $perOrderAttrs['shipping_raw'] = $this->preserveLegacySellerShippingCost(
                    $attrs['shipping_raw'] ?? null,
                    $existing->shipping_raw,
                );

                $row = $this->meliOrderShippingUpdateRow($perOrderAttrs);
                $updatedCount += MeliOrder::query()
                    ->whereKey($existing->id)
                    ->where('meli_account_id', $meliAccountId)
                    ->where('shipping_id', $shippingId)
                    ->update($row);
            }

            if ($previousSnapshots !== []) {
                $updatedOrders = MeliOrder::query()
                    ->with('items')
                    ->where('meli_account_id', $meliAccountId)
                    ->whereIn('id', array_keys($previousSnapshots))
                    ->orderBy('id')
                    ->get();

                foreach ($updatedOrders as $updatedOrder) {
                    $this->reservationDispatcher->dispatchAfterCommit(
                        $updatedOrder,
                        $previousSnapshots[(int) $updatedOrder->id] ?? null,
                    );
                }
            }

            return $updatedCount;
        });

        return [
            'ok' => true,
            'http_status' => $httpStatus,
            'rate_limited' => false,
            'budget_exhausted' => $this->lastBudgetExhausted,
            'touched_rows' => $touched,
            'transitioned_to_ready_to_print' => $touched > 0 && ! $wasReadyToPrint && $isNowReadyToPrint,
            'new_status' => $attrs['shipping_status'] ?? null,
            'new_substatus' => $attrs['shipping_substatus'] ?? null,
            'http_requests' => $httpUsed,
            'error' => null,
        ];
    }

    /**
     * Verifica que una orden consultada individualmente pertenezca a la cuenta seleccionada.
     */
    protected function assertOrderBelongsToAccount(
        User $user,
        int $meliAccountId,
        array $orderData,
        string $orderId
    ): void {
        $expectedSellerId = trim((string) ($user->meli_id ?? ''));
        $remoteSellerId = trim((string) data_get($orderData, 'seller.id', ''));

        if ($expectedSellerId !== '' && $remoteSellerId !== '' && $remoteSellerId !== $expectedSellerId) {
            throw new \RuntimeException(
                "La orden {$orderId} no pertenece a la cuenta seleccionada (vendedor remoto {$remoteSellerId} != {$expectedSellerId})."
            );
        }

        $existingAccountId = MeliOrder::query()
            ->where('order_id', $orderId)
            ->value('meli_account_id');

        if ($existingAccountId !== null && (int) $existingAccountId !== $meliAccountId) {
            throw new \RuntimeException(
                "La orden {$orderId} ya pertenece localmente a otra cuenta (meli_account_id={$existingAccountId})."
            );
        }
    }

    /**
     * Prepara los campos de envío para una actualización SQL.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    protected function meliOrderShippingUpdateRow(
        array $attrs
    ): array {
        $raw = $attrs['shipping_raw'] ?? null;

        if (is_array($raw)) {
            try {
                $attrs['shipping_raw'] = json_encode(
                    $raw,
                    JSON_UNESCAPED_UNICODE
                    | JSON_THROW_ON_ERROR
                );
            } catch (JsonException) {
                $attrs['shipping_raw'] = null;
            }
        }

        $attrs['updated_at'] = now();

        return $attrs;
    }

    /**
     * Devuelve el contenido raw de la orden como arreglo.
     */
    protected function orderDataArrayFromModel(
        MeliOrder $order
    ): array {
        $raw = $order->raw;

        if (is_array($raw)) {
            return $raw;
        }

        if (
            is_string($raw)
            && $raw !== ''
        ) {
            try {
                $decoded = json_decode(
                    $raw,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                return is_array($decoded)
                    ? $decoded
                    : [];
            } catch (JsonException) {
                return [];
            }
        }

        return [];
    }

    /**
     * Convierte el JSON de /shipments/{id} en columnas persistibles.
     *
     * @return array{
     *     shipping_raw: array,
     *     shipping_mode: ?string,
     *     shipping_type: ?string,
     *     shipping_status: ?string,
     *     shipping_substatus: ?string,
     *     shipping_logistic_type: ?string,
     *     shipping_process_date: string
     * }
     */
    protected function shippingAttributesFromShipment(
        array $shipment,
        array $orderData,
        Carbon $createdAt,
        ?string $fallbackMode,
        ?string $fallbackType
    ): array {
        $mode = $this->normalizeShipmentMode(
            $shipment,
            $orderData,
            $fallbackMode
        );

        return [
            'shipping_raw' => $shipment,

            'shipping_mode' => $mode,

            'shipping_type' => $this->resolveShipmentType(
                $shipment,
                $fallbackType
            ),

            'shipping_status' => $this->stringOrNull(
                data_get(
                    $shipment,
                    'status'
                )
            ),

            'shipping_substatus' => $this->stringOrNull(
                data_get(
                    $shipment,
                    'substatus'
                )
            ),

            'shipping_logistic_type' => $this->stringOrNull(
                data_get(
                    $shipment,
                    'logistic_type'
                )
                ?? data_get(
                    $shipment,
                    'shipping_option.logistic_type'
                )
            ),

            'shipping_process_date' =>
                $this->resolveShippingProcessDateFromShipment(
                    $shipment,
                    $orderData,
                    $createdAt,
                    $mode
                ),
        ];
    }

    /**
     * Consulta el detalle de un envío utilizando el token de la cuenta.
     */
    protected function fetchShipment(
        User $user,
        string $shippingId,
        ?int $meliAccountId = null
    ): ?array {
        $resolvedAccountId = $meliAccountId ?? $this->resolveMeliAccountId($user);
        $token = trim((string) ($user->access_token ?? ''));

        if ($token === '') {
            Log::warning('ML shipment lookup skipped: missing access token', [
                'shipping_id' => $shippingId,
                'user_id' => $user->id,
                'meli_user_id' => $user->meli_id,
                'meli_account_id' => $resolvedAccountId,
            ]);

            return null;
        }

        $response = $this->sendMeliGet(
            user: $user,
            url: "https://api.mercadolibre.com/shipments/{$shippingId}",
            meliAccountId: $resolvedAccountId,
            timeout: 30,
        );

        if (! $response || ! $response->successful()) {
            Log::warning('ML shipment lookup failed', [
                'shipping_id' => $shippingId,
                'status' => $response?->status() ?? 0,
                'meli_error_code' => $this->extractSanitizedResponseError($response),
                'content_type' => $response ? Str::limit(trim((string) $response->header('Content-Type', '')), 120, '') : '',
                'user_id' => $user->id,
                'meli_user_id' => $user->meli_id,
                'meli_account_id' => $resolvedAccountId,
            ]);

            return null;
        }

        $json = $response->json();

        return is_array($json)
            ? $json
            : null;
    }

    /**
     * Ejecuta GET contra la API de Mercado Libre con:
     * - Renovación proactiva de token próximo a vencer (solo cuenta propietaria)
     * - Reintento único tras HTTP 401 con refresh de la cuenta propietaria
     * - Reintentos acotados con Retry-After (429) y backoff exponencial (5xx / timeouts)
     *
     * @param  array<string, mixed>  $query
     */
    protected function sendMeliGet(
        User $user,
        string $url,
        array $query = [],
        ?int $meliAccountId = null,
        int $timeout = 30,
        ?int $maxAttempts = null,
        bool $throwOnConnectionError = false,
        ?int $remainingHttpBudget = null,
        ?float $deadlineMonotonic = null
    ): ?Response {
        $this->lastBudgetExhausted = false;
        $resolvedAccountId = $meliAccountId ?? $this->resolveMeliAccountId($user);
        $maxAttempts = max(1, min(5, $maxAttempts ?? (int) config('services.meli.orders_sync_max_attempts', 3)));

        $effectiveCeiling = $this->activeBudgetCeiling;
        if ($remainingHttpBudget !== null) {
            $callCeiling = $this->httpRequestCounter + max(0, $remainingHttpBudget);
            $effectiveCeiling = $effectiveCeiling !== null ? min($effectiveCeiling, $callCeiling) : $callCeiling;
        }

        $effectiveDeadline = $this->activeDeadlineMonotonic;
        if ($deadlineMonotonic !== null) {
            $effectiveDeadline = $effectiveDeadline !== null ? min($effectiveDeadline, $deadlineMonotonic) : $deadlineMonotonic;
        }

        $hasBudget = function (int $needed = 1) use ($effectiveCeiling, $effectiveDeadline): bool {
            if ($effectiveCeiling !== null && ($this->httpRequestCounter + $needed) > $effectiveCeiling) {
                $this->lastBudgetExhausted = true;

                return false;
            }
            if ($effectiveDeadline !== null && microtime(true) >= $effectiveDeadline) {
                $this->lastBudgetExhausted = true;

                return false;
            }

            return true;
        };

        // Renovación proactiva si el token ya venció o vence en <= 5 min (contabilizada en el presupuesto HTTP).
        if ($resolvedAccountId !== null
            && filled($user->refresh_token)
            && $user->expires_at !== null
            && Carbon::parse($user->expires_at)->lessThanOrEqualTo(now()->addMinutes(5))) {
            if (! $hasBudget(1)) {
                return null;
            }
            $this->refreshAccountTokenOnce($user, $resolvedAccountId);
            if (! $hasBudget(1)) {
                return null;
            }
        }

        $token = trim((string) ($user->access_token ?? ''));
        if ($token === '') {
            return null;
        }

        $refreshedAfterUnauthorized = false;
        $lastResponse = null;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if (! $hasBudget(1)) {
                return $lastResponse;
            }

            $this->httpRequestCounter++;
            $effectiveTimeout = $timeout;
            if ($effectiveDeadline !== null) {
                $remainingSecs = max(1, (int) floor($effectiveDeadline - microtime(true)));
                $effectiveTimeout = min($timeout, $remainingSecs);
            }

            try {
                $response = Http::withToken($token)
                    ->timeout($effectiveTimeout)
                    ->acceptJson()
                    ->get($url, $query);

                $lastResponse = $response;
                $this->lastHttpStatus = $response->status();
                $lastException = null;
            } catch (ConnectionException $exception) {
                $lastException = $exception;

                if ($attempt < $maxAttempts && $hasBudget(1)) {
                    $delay = min(8, 2 ** ($attempt - 1));
                    if ($effectiveDeadline !== null && (microtime(true) + $delay) >= $effectiveDeadline) {
                        $this->lastBudgetExhausted = true;
                        break;
                    }
                    Sleep::sleep($delay);

                    continue;
                }

                if ($throwOnConnectionError) {
                    throw new \RuntimeException(
                        'Error de conexión o timeout al consultar Mercado Libre.',
                        0,
                        $exception
                    );
                }

                return null;
            }

            if ($response->successful()) {
                return $response;
            }

            if ($response->status() === 401 && ! $refreshedAfterUnauthorized && $resolvedAccountId !== null) {
                $refreshedAfterUnauthorized = true;
                // Contabiliza el POST /oauth/token; si no hay presupuesto para refresh, no reintentar.
                if (! $hasBudget(1)) {
                    return $response;
                }

                $newToken = $this->refreshAccountTokenOnce($user, $resolvedAccountId);

                if ($newToken !== null && $hasBudget(1)) {
                    $token = $newToken;
                    $attempt--;

                    continue;
                }

                return $response;
            }

            if (($response->status() === 429 || $response->serverError()) && $attempt < $maxAttempts) {
                if (! $hasBudget(1)) {
                    return $response;
                }

                $delay = $this->retryDelaySeconds($response, $attempt);
                if ($effectiveDeadline !== null && (microtime(true) + $delay) >= $effectiveDeadline) {
                    $this->lastBudgetExhausted = true;

                    return $response;
                }

                Sleep::sleep($delay);

                continue;
            }

            return $response;
        }

        if ($lastResponse === null && $throwOnConnectionError && $lastException !== null) {
            throw new \RuntimeException(
                'Error de conexión o timeout al consultar Mercado Libre.',
                0,
                $lastException
            );
        }

        return $lastResponse;
    }

    protected function retryDelaySeconds(Response $response, int $attempt): int
    {
        if ($response->status() === 429) {
            $retryAfter = trim((string) $response->header('Retry-After'));

            if (ctype_digit($retryAfter)) {
                return min(30, max(0, (int) $retryAfter));
            }

            $retryAt = $retryAfter !== '' ? strtotime($retryAfter) : false;
            if ($retryAt !== false) {
                return min(30, max(0, $retryAt - time()));
            }
        }

        return min(8, 2 ** max(0, $attempt - 1));
    }

    protected function extractSanitizedResponseError(?Response $response): string
    {
        if (! $response) {
            return 'connection_error';
        }

        $json = $response->json();
        $raw = is_array($json)
            ? (string) ($json['error'] ?? $json['code'] ?? $json['message'] ?? '')
            : '';

        if ($raw === '') {
            $raw = 'http_'.$response->status();
        }

        return $this->sanitizeMeliErrorCode($raw);
    }

    /**
     * Renueva únicamente el token de la cuenta propietaria resuelta ante HTTP 401.
     * Nunca persiste sobre una cuenta distinta ni hace fallback a la cuenta principal.
     */
    protected function refreshAccountTokenOnce(User $user, int $meliAccountId): ?string
    {
        $ownerUserId = (int) ($user->id ?? 0);

        if ($ownerUserId <= 0) {
            return null;
        }

        $account = MeliAccount::query()
            ->whereKey($meliAccountId)
            ->where('user_id', $ownerUserId)
            ->first();

        if (! $account || ! filled($account->refresh_token)) {
            return null;
        }

        $userMeliId = trim((string) ($user->meli_id ?? ''));
        $accountMeliId = trim((string) ($account->meli_user_id ?? ''));

        if ($userMeliId !== '' && $accountMeliId !== '' && $userMeliId !== $accountMeliId) {
            return null;
        }

        try {
            $this->httpRequestCounter++;
            $this->meliAccountApiClient->ensureFreshAccessToken($account, true);
        } catch (\Throwable $exception) {
            Log::warning('ML shipment token refresh failed', [
                'user_id' => $ownerUserId,
                'meli_account_id' => $account->id,
                'meli_user_id' => $account->meli_user_id,
                'error' => $this->sanitizeMeliErrorCode($exception->getMessage()),
            ]);

            return null;
        }

        $newToken = trim((string) ($account->access_token ?? ''));

        if ($newToken === '') {
            return null;
        }

        $user->forceFill([
            'access_token' => $account->access_token,
            'refresh_token' => $account->refresh_token,
            'expires_at' => $account->expires_at,
        ]);

        return $newToken;
    }

    protected function sanitizeMeliErrorCode(string $raw): string
    {
        $sanitized = $this->meliAccountApiClient->sanitizeMessage(trim($raw));
        $sanitized = preg_replace('/\s+/', ' ', $sanitized) ?? $sanitized;

        return Str::limit(trim($sanitized), 160, '...');
    }

    /**
     * Determina el modo logístico usando los datos de la orden.
     */
    protected function normalizeShippingModeFromOrder(
        array $orderData,
        array $shipping
    ): ?string {
        $fulfilled = data_get(
            $orderData,
            'fulfilled'
        );

        if ($fulfilled === true) {
            return 'fulfillment';
        }

        $mode = data_get(
            $shipping,
            'mode'
        ) ?? data_get(
            $orderData,
            'shipping.mode'
        );

        if (
            is_string($mode)
            && trim($mode) !== ''
        ) {
            return trim($mode);
        }

        $logisticType = data_get(
            $shipping,
            'logistic_type'
        ) ?? data_get(
            $orderData,
            'shipping.logistic_type'
        );

        if (
            is_string($logisticType)
            && trim($logisticType) !== ''
        ) {
            return trim($logisticType);
        }

        return null;
    }

    /**
     * Determina el modo logístico usando la respuesta de shipments.
     */
    protected function normalizeShipmentMode(
        array $shipment,
        array $orderData,
        ?string $fallback
    ): ?string {
        $fulfilled = data_get(
            $orderData,
            'fulfilled'
        );

        if ($fulfilled === true) {
            return 'fulfillment';
        }

        $mode = data_get(
            $shipment,
            'mode'
        );

        if (
            is_string($mode)
            && trim($mode) !== ''
        ) {
            return trim($mode);
        }

        $logisticType = data_get(
            $shipment,
            'logistic_type'
        ) ?? data_get(
            $shipment,
            'shipping_option.logistic_type'
        );

        if (
            is_string($logisticType)
            && trim($logisticType) !== ''
        ) {
            return trim($logisticType);
        }

        return $fallback;
    }

    /**
     * Obtiene una descripción legible del tipo de envío desde la orden.
     */
    protected function resolveShippingTypeFromOrder(
        array $orderData,
        array $shipping
    ): ?string {
        $shippingType = data_get(
            $shipping,
            'shipping_option.name'
        )
            ?? data_get(
                $shipping,
                'shipping_option.shipping_method_name'
            )
            ?? data_get(
                $shipping,
                'shipping_type'
            )
            ?? data_get(
                $orderData,
                'shipping.shipping_option.name'
            );

        return $this->stringOrNull($shippingType);
    }

    /**
     * Obtiene una descripción legible del tipo de envío desde shipments.
     */
    protected function resolveShipmentType(
        array $shipment,
        ?string $fallback
    ): ?string {
        $shippingType = data_get(
            $shipment,
            'shipping_option.name'
        )
            ?? data_get(
                $shipment,
                'shipping_option.shipping_method_name'
            )
            ?? data_get(
                $shipment,
                'shipping_option.delivery_type'
            )
            ?? data_get(
                $shipment,
                'shipping_option.type'
            )
            ?? data_get(
                $shipment,
                'shipping_type'
            );

        return $this->stringOrNull($shippingType)
            ?? $fallback;
    }

    /**
     * Define el identificador visible en AMS.
     */
    protected function resolveDisplayId(
        array $orderData,
        array $shipping
    ): string {
        $packId = data_get(
            $orderData,
            'pack_id'
        );

        $shippingId = $shipping['shipping_id']
            ?? data_get(
                $orderData,
                'shipping.id'
            );

        $orderId = data_get(
            $orderData,
            'id'
        );

        if (!empty($packId)) {
            return 'PACK-' . $packId;
        }

        if (!empty($shippingId)) {
            return 'SHIP-' . $shippingId;
        }

        return (string) $orderId;
    }

    /**
     * Resuelve la fecha de procesamiento usando la respuesta del envío.
     */
    protected function resolveShippingProcessDateFromShipment(
        array $shipment,
        array $orderData,
        Carbon $createdAt,
        ?string $shippingMode
    ): string {
        $fulfilled = data_get(
            $orderData,
            'fulfilled'
        );

        if (
            $fulfilled === true
            || $shippingMode === 'fulfillment'
        ) {
            return $createdAt
                ->copy()
                ->toDateString();
        }

        $candidates = [
            data_get(
                $shipment,
                'shipping_option.estimated_schedule.limit_date'
            ),
            data_get(
                $shipment,
                'shipping_option.estimated_delivery_limit.date'
            ),
            data_get(
                $shipment,
                'shipping_option.estimated_delivery_time.date'
            ),
            data_get(
                $shipment,
                'lead_time.estimated_delivery_time.date'
            ),
            data_get(
                $shipment,
                'lead_time.estimated_schedule.limit_date'
            ),
            data_get(
                $shipment,
                'estimated_delivery_time.date'
            ),
            data_get(
                $shipment,
                'estimated_handling_limit.date'
            ),
        ];

        foreach ($candidates as $candidate) {
            if (
                is_string($candidate)
                && trim($candidate) !== ''
            ) {
                try {
                    return Carbon::parse($candidate)
                        ->timezone(config('app.timezone'))
                        ->toDateString();
                } catch (\Throwable) {
                    // Continuar al siguiente candidato.
                }
            }
        }

        return $this->resolveShippingProcessDateFromOrder(
            $orderData,
            $createdAt,
            $shippingMode
        );
    }

    /**
     * Resuelve la fecha de procesamiento usando únicamente la orden.
     */
    protected function resolveShippingProcessDateFromOrder(
        array $orderData,
        Carbon $createdAt,
        ?string $shippingMode
    ): string {
        $fulfilled = data_get(
            $orderData,
            'fulfilled'
        );

        if (
            $fulfilled === true
            || $shippingMode === 'fulfillment'
        ) {
            return $createdAt
                ->copy()
                ->toDateString();
        }

        $candidates = [
            data_get(
                $orderData,
                'shipping.shipping_option.estimated_delivery_time.date'
            ),
            data_get(
                $orderData,
                'shipping.shipping_option.estimated_schedule_limit.date'
            ),
            data_get(
                $orderData,
                'shipping.estimated_delivery_time.date'
            ),
            data_get(
                $orderData,
                'shipping.estimated_schedule_limit.date'
            ),
            data_get(
                $orderData,
                'shipping.receiver_address.delivery_preference.date'
            ),
        ];

        foreach ($candidates as $candidate) {
            if (
                is_string($candidate)
                && trim($candidate) !== ''
            ) {
                try {
                    return Carbon::parse($candidate)
                        ->timezone(config('app.timezone'))
                        ->toDateString();
                } catch (\Throwable) {
                    // Continuar con el fallback.
                }
            }
        }

        $hour = (int) $createdAt->format('H');

        if ($hour >= 15) {
            return $createdAt
                ->copy()
                ->addDay()
                ->toDateString();
        }

        return $createdAt
            ->copy()
            ->toDateString();
    }

    /**
     * Construye el texto de variación visible en AMS.
     */
    protected function buildVariationText(
        array $itemInfo,
        array $item
    ): ?string {
        $attrs = $itemInfo['variation_attributes']
            ?? [];

        if (
            !is_array($attrs)
            || empty($attrs)
        ) {
            $attrs = $item['variation_attributes']
                ?? [];
        }

        if (
            !is_array($attrs)
            || empty($attrs)
        ) {
            return null;
        }

        $parts = [];

        foreach ($attrs as $attr) {
            if (!is_array($attr)) {
                continue;
            }

            $name = trim(
                (string) ($attr['name'] ?? '')
            );

            $value = trim(
                (string) ($attr['value_name'] ?? '')
            );

            if ($value === '') {
                $value = trim(
                    (string) (
                        $attr['value_struct']['name']
                        ?? ''
                    )
                );
            }

            if ($value === '') {
                continue;
            }

            if (
                $name !== ''
                && str_contains(
                    mb_strtolower($name),
                    'tono'
                )
            ) {
                $parts[] = $value;

                continue;
            }

            $parts[] = $name !== ''
                ? "{$name}: {$value}"
                : $value;
        }

        if (empty($parts)) {
            return null;
        }

        return implode(
            ' | ',
            array_unique($parts)
        );
    }

    /**
     * Devuelve un string limpio o null.
     */
    protected function stringOrNull(
        mixed $value
    ): ?string {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== ''
            ? $value
            : null;
    }

    /**
     * Preserva el costo legado `shipping_raw.seller_shipping_cost` bajo el estado bloqueado
     * cuando una actualización entrante no aporta un costo nuevo.
     */
    protected function preserveLegacySellerShippingCost(mixed $incomingRaw, mixed $lockedExistingRaw): mixed
    {
        if (
            is_array($lockedExistingRaw)
            && array_key_exists('seller_shipping_cost', $lockedExistingRaw)
            && is_numeric($lockedExistingRaw['seller_shipping_cost'])
        ) {
            if (is_array($incomingRaw)) {
                if (! array_key_exists('seller_shipping_cost', $incomingRaw)) {
                    $incomingRaw['seller_shipping_cost'] = round((float) $lockedExistingRaw['seller_shipping_cost'], 2);
                }

                return $incomingRaw;
            }

            return $lockedExistingRaw;
        }

        return $incomingRaw;
    }
}
