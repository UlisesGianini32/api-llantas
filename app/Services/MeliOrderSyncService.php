<?php

namespace App\Services;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\Orders\MeliOrderDeliveryClassifier;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonException;

class MeliOrderSyncService
{
    /** @var array<string, ?string> */
    private array $itemShippingModeCache = [];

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
     * Sincroniza todas las órdenes de un día para la cuenta de Mercado Libre
     * representada por el User recibido.
     *
     * El User puede ser:
     * - El usuario principal real.
     * - Un clon temporal con el token y meli_id de una cuenta secundaria.
     */
    public function syncDay(User $user, string $date): array
    {
        $sellerId = $this->resolveSellerId($user);

        if (!$sellerId) {
            throw new \RuntimeException(
                'No se pudo resolver el seller_id del usuario.'
            );
        }

        $meliAccountId = $this->resolveMeliAccountId($user);

        if (!$meliAccountId) {
            throw new \RuntimeException(
                'No se pudo identificar la cuenta de Mercado Libre vinculada.'
            );
        }

        $dateObj = Carbon::parse($date)->startOfDay();

        $from = $dateObj->copy()->format('Y-m-d')
            . 'T00:00:00.000-00:00';

        $to = $dateObj->copy()->format('Y-m-d')
            . 'T23:59:59.999-00:00';

        $offset = 0;
        $limit = 50;
        $totalSynced = 0;
        $ordersCount = 0;
        $failedCount = 0;

        do {
            $response = Http::withToken($user->access_token)
                ->timeout(60)
                ->acceptJson()
                ->get(
                    'https://api.mercadolibre.com/orders/search',
                    [
                        'seller' => $sellerId,
                        'sort' => 'date_desc',
                        'offset' => $offset,
                        'limit' => $limit,
                        'order.date_created.from' => $from,
                        'order.date_created.to' => $to,
                    ]
                );

            if (!$response->successful()) {
                Log::error('ML orders search failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'seller_id' => $sellerId,
                    'meli_account_id' => $meliAccountId,
                    'date' => $date,
                    'offset' => $offset,
                ]);

                throw new \RuntimeException(
                    'Falló la consulta de órdenes a Mercado Libre: '
                    . $response->body()
                );
            }

            $data = $response->json();

            $results = is_array($data['results'] ?? null)
                ? $data['results']
                : [];

            $pagingTotal = (int) data_get(
                $data,
                'paging.total',
                0
            );

            foreach ($results as $orderData) {
                if (!is_array($orderData)) {
                    continue;
                }

                try {
                    $savedItems = $this->storeOrder(
                        $user,
                        $orderData
                    );

                    $ordersCount++;
                    $totalSynced += $savedItems;
                } catch (\Throwable $exception) {
                    $failedCount++;
                    Log::warning('ML order sync failed for one order', [
                        'order_id' => $orderData['id'] ?? null,
                        'meli_account_id' => $meliAccountId,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }

            $offset += $limit;
        } while ($offset < $pagingTotal);

        return [
            'orders' => $ordersCount,
            'items' => $totalSynced,
            'failed' => $failedCount,
            'seller_id' => $sellerId,
            'meli_account_id' => $meliAccountId,
            'date' => $date,
        ];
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

        $response = Http::withToken($user->access_token)
            ->timeout(60)
            ->acceptJson()
            ->get(
                "https://api.mercadolibre.com/orders/{$orderId}"
            );

        if ($response->successful()) {
            $orderData = $response->json();

            if (
                !is_array($orderData)
                || !isset($orderData['id'])
            ) {
                throw new \RuntimeException(
                    'Respuesta inválida al consultar la orden en Mercado Libre.'
                );
            }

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
                Log::error('ML get order/pack by id failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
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
                $orderResp = Http::withToken(
                    $user->access_token
                )
                    ->timeout(60)
                    ->acceptJson()
                    ->get(
                        "https://api.mercadolibre.com/orders/{$oid}"
                    );

                if (!$orderResp->successful()) {
                    Log::warning(
                        'ML get order from pack failed',
                        [
                            'pack_id' => $orderId,
                            'order_id' => $oid,
                            'status' => $orderResp->status(),
                            'body' => $orderResp->body(),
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
            $resp = Http::withToken($user->access_token)
                ->timeout(60)
                ->acceptJson()
                ->get($url);

            if (!$resp->successful()) {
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
        return DB::transaction(
            function () use ($user, $orderData) {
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

                if (!$meliAccountId) {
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

                $previousFingerprint = $existingOrder
                    ? $this->reconciliationFingerprint->forOrder($existingOrder)
                    : null;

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

        $response = Http::withToken($user->access_token)
            ->timeout(30)
            ->acceptJson()
            ->get("https://api.mercadolibre.com/items/{$itemId}");

        if (! $response->successful()) {
            Log::warning('ML item shipping mode lookup failed', [
                'item_id' => $itemId,
                'status' => $response->status(),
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
        $response = Http::withToken($user->access_token)
            ->timeout(30)
            ->acceptJson()
            ->get(
                'https://api.mercadolibre.com/users/me'
            );

        if (!$response->successful()) {
            Log::error('ML users/me failed', [
                'status' => $response->status(),
                'body' => $response->body(),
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
            $shipment = $this->fetchShipment(
                $user,
                $shippingId,
                $meliAccountId
            );

            if (!is_array($shipment)) {
                continue;
            }

            /*
             * Es importante filtrar por meli_account_id.
             * No se deben actualizar órdenes de otra cuenta usando este token.
             */
            $orders = MeliOrder::query()
                ->with('items')
                ->where(
                    'shipping_id',
                    $shippingId
                )
                ->where(
                    'meli_account_id',
                    $meliAccountId
                )
                ->get();

            if ($orders->isEmpty()) {
                continue;
            }

            $first = $orders->first();

            $orderData = $this->orderDataArrayFromModel(
                $first
            );

            $createdAt = $first->created_at
                ? Carbon::parse($first->created_at)
                : now();

            $attrs = $this->shippingAttributesFromShipment(
                $shipment,
                $orderData,
                $createdAt,
                $first->shipping_mode,
                $first->shipping_type
            );

            $row = $this->meliOrderShippingUpdateRow(
                $attrs
            );

            $n = DB::transaction(function () use ($shippingId, $meliAccountId, $shipment, $attrs, $row): int {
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
                $acceptedOrderIds = [];
                $previousSnapshots = [];
                $newShippingStatus = strtolower(trim((string) ($attrs['shipping_status'] ?? '')));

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

                    $acceptedOrderIds[] = (int) $existing->id;
                    $oldShippingStatus = strtolower(trim((string) ($existing->shipping_status ?? '')));
                    if ($oldShippingStatus !== $newShippingStatus) {
                        $previousSnapshots[(int) $existing->id] = $this->reconciliationFingerprint->forOrder($existing);
                    }
                }

                if ($acceptedOrderIds === []) {
                    return 0;
                }

                $updatedCount = MeliOrder::query()
                    ->where('meli_account_id', $meliAccountId)
                    ->where('shipping_id', $shippingId)
                    ->whereIn('id', $acceptedOrderIds)
                    ->update($row);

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

            $touched += $n;

            if ($delayUs > 0) {
                usleep($delayUs);
            }
        }

        return $touched;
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

        $response = Http::withToken($token)
            ->timeout(30)
            ->acceptJson()
            ->get(
                "https://api.mercadolibre.com/shipments/{$shippingId}"
            );

        if ($response->status() === 401 && $resolvedAccountId !== null) {
            $refreshedToken = $this->refreshAccountTokenOnce($user, $resolvedAccountId);

            if ($refreshedToken !== null) {
                $response = Http::withToken($refreshedToken)
                    ->timeout(30)
                    ->acceptJson()
                    ->get(
                        "https://api.mercadolibre.com/shipments/{$shippingId}"
                    );
            }
        }

        if (!$response->successful()) {
            $json = $response->json();
            $errorCode = is_array($json)
                ? (string) ($json['error'] ?? $json['code'] ?? $json['message'] ?? '')
                : '';

            Log::warning('ML shipment lookup failed', [
                'shipping_id' => $shippingId,
                'status' => $response->status(),
                'meli_error_code' => $this->sanitizeMeliErrorCode($errorCode),
                'content_type' => Str::limit(trim((string) $response->header('Content-Type', '')), 120, ''),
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
