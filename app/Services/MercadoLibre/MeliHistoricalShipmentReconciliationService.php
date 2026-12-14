<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Services\MeliOrderRemoteFreshnessGuard;
use App\Services\Profitability\ProfitabilityCacheService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

/**
 * PASO 5.9.2-B — Reconciliación logística histórica acotada de estados de envío Mercado Libre.
 *
 * Garantías:
 * - Consulta únicamente GET /shipments/{shipping_id}, deduplicado por (meli_account_id, shipping_id).
 * - Modo --dry-run con 0 escrituras BD, 0 invalidación de caché y 0 renovaciones OAuth.
 * - Ejecución real actualiza exclusivamente columnas logísticas (shipping_status, shipping_substatus,
 *   shipping_mode, shipping_logistic_type, shipping_raw, updated_at) vía Query Builder bajo lockForUpdate(),
 *   evitando observadores Eloquent y efectos secundarios de inventario/SYSCOM/conciliación financiera.
 * - Reutiliza MeliOrderRemoteFreshnessGuard para impedir sobrescribir con evidencia más antigua o ambigua.
 * - Preserva metadatos históricos de shipping_raw (incluyendo seller_shipping_cost legado y status_history).
 * - Invalida de forma acotada la caché de Rentabilidad por cuenta afectada únicamente tras commit exitoso.
 * - Detiene inmediatamente ante HTTP 429, 401, 403 o respuestas inconsistentes.
 */
class MeliHistoricalShipmentReconciliationService
{
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_RATE_LIMITED = 'rate_limited';

    public const STATUS_AUTH_ERROR = 'auth_error';

    public const STATUS_INCONSISTENT_RESPONSE = 'inconsistent_response';

    public const STATUS_HTTP_ERROR = 'http_error';

    public const STATUS_BUDGET_REACHED = 'budget_reached';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_INVALID_OPTIONS = 'invalid_options';

    public const GLOBAL_LOCK_KEY = 'meli:reconcile-historical-shipments:lock:global';

    public const ACCOUNT_LOCK_PREFIX = 'meli:reconcile-historical-shipments:lock:account:';

    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliOrderRemoteFreshnessGuard $freshnessGuard,
        private readonly ProfitabilityService $profitabilityService,
        private readonly ProfitabilityCacheService $profitabilityCache,
    ) {}

    /**
     * @param  array{
     *     account_id?: int|string|null,
     *     channel?: string|null,
     *     from?: string|null,
     *     to?: string|null,
     *     order_ids?: list<string>|string|null,
     *     max?: int|null,
     *     max_http?: int|null,
     *     delay_ms?: int|null,
     *     dry_run?: bool,
     * }  $options
     * @param  null|callable(array<string, mixed>): void  $onProgress
     * @return array<string, mixed>
     */
    public function reconcile(array $options = [], ?callable $onProgress = null): array
    {
        $runId = (string) Str::uuid();
        $startedAt = microtime(true);

        $validated = $this->validateOptions($options);
        if (! $validated['ok']) {
            return $this->buildEmptyResult(
                runId: $runId,
                status: self::STATUS_INVALID_OPTIONS,
                dryRun: (bool) ($options['dry_run'] ?? false),
                error: (string) $validated['error'],
                startedAt: $startedAt,
            );
        }

        $accountId = $validated['account_id'];
        $channel = $validated['channel'];
        $from = $validated['from'];
        $to = $validated['to'];
        $orderIds = $validated['order_ids'];
        $maxShipments = $validated['max'];
        $maxHttp = $validated['max_http'];
        $delayMs = $validated['delay_ms'];
        $dryRun = $validated['dry_run'];

        // Validar existencia de cuenta cuando se especifica --account
        if ($accountId !== null && ! MeliAccount::query()->whereKey($accountId)->exists()) {
            return $this->buildEmptyResult(
                runId: $runId,
                status: self::STATUS_INVALID_OPTIONS,
                dryRun: $dryRun,
                error: "No existe la cuenta Mercado Libre #{$accountId}.",
                startedAt: $startedAt,
            );
        }

        // Exclusión mutua: impide superposición entre corrida global y corrida por cuenta
        $lockTtl = max(120, min(900, (int) ceil(($maxHttp * ($delayMs / 1000)) + ($maxHttp * 5) + 90)));
        $acquiredLocks = $this->acquireRunLocks($accountId, $lockTtl);
        if ($acquiredLocks === null) {
            return $this->buildEmptyResult(
                runId: $runId,
                status: self::STATUS_LOCKED,
                dryRun: $dryRun,
                error: 'Ya existe otra ejecución activa de reconciliación histórica de envíos en un alcance superpuesto.',
                startedAt: $startedAt,
            );
        }

        $stats = [
            'run_id' => $runId,
            'status' => self::STATUS_COMPLETED,
            'dry_run' => $dryRun,
            'filters' => [
                'account_id' => $accountId,
                'channel' => $channel,
                'from' => $from,
                'to' => $to,
                'order_ids_count' => count($orderIds),
                'max' => $maxShipments,
                'max_http' => $maxHttp,
                'delay_ms' => $delayMs,
            ],
            'orders_selected' => 0,
            'orders_missing_or_out_of_scope' => [],
            'orders_without_shipping_id' => 0,
            'shipments_deduplicated' => 0,
            'shipments_consulted' => 0,
            'http_requests' => 0,
            'orders_would_update' => 0,
            'orders_updated' => 0,
            'orders_unchanged' => 0,
            'orders_skipped_stale_or_ambiguous' => 0,
            'transitions' => [],
            'affected_account_ids' => [],
            'cache_invalidated_account_ids' => [],
            'halted' => false,
            'halt_reason' => null,
            'error' => null,
            'items' => [],
            'duration_ms' => 0,
        ];

        $affectedAccountMap = [];

        try {
            $selection = $this->selectCandidateOrders(
                accountId: $accountId,
                channel: $channel,
                from: $from,
                to: $to,
                orderIds: $orderIds,
            );

            $stats['orders_missing_or_out_of_scope'] = $selection['missing_order_ids'];
            $stats['orders_without_shipping_id'] = $selection['without_shipping_id'];

            /** @var Collection<int, MeliOrder> $orders */
            $orders = $selection['orders'];
            $stats['orders_selected'] = $orders->count();

            if ($orders->isEmpty()) {
                $stats['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

                return $stats;
            }

            // Agrupar y deduplicar estrictamente por (meli_account_id, shipping_id)
            $shipmentGroups = [];
            foreach ($orders as $order) {
                $accId = (int) $order->meli_account_id;
                $shipId = trim((string) $order->shipping_id);
                if ($accId <= 0 || $shipId === '') {
                    continue;
                }
                $groupKey = $accId.':'.$shipId;
                if (! isset($shipmentGroups[$groupKey])) {
                    $shipmentGroups[$groupKey] = [
                        'account_id' => $accId,
                        'shipping_id' => $shipId,
                        'orders' => [],
                    ];
                }
                $shipmentGroups[$groupKey]['orders'][] = $order;
            }

            // Aplicar tope --max de envíos únicos
            if (count($shipmentGroups) > $maxShipments) {
                $shipmentGroups = array_slice($shipmentGroups, 0, $maxShipments, true);
            }

            $stats['shipments_deduplicated'] = count($shipmentGroups);

            $accountIdsNeeded = array_values(array_unique(array_column($shipmentGroups, 'account_id')));
            $accounts = MeliAccount::query()
                ->with('user')
                ->whereIn('id', $accountIdsNeeded)
                ->get()
                ->keyBy('id');

            $totalGroups = count($shipmentGroups);
            $groupIndex = 0;

            foreach ($shipmentGroups as $group) {
                $groupIndex++;
                $accId = (int) $group['account_id'];
                $shippingId = (string) $group['shipping_id'];
                /** @var list<MeliOrder> $groupOrders */
                $groupOrders = $group['orders'];

                if ($stats['http_requests'] >= $maxHttp) {
                    $stats['halted'] = true;
                    $stats['halt_reason'] = 'max_http_budget_reached';
                    $stats['status'] = self::STATUS_BUDGET_REACHED;
                    break;
                }

                /** @var MeliAccount|null $account */
                $account = $accounts->get($accId);
                if (! $account) {
                    $stats['halted'] = true;
                    $stats['halt_reason'] = 'account_not_found';
                    $stats['status'] = self::STATUS_INCONSISTENT_RESPONSE;
                    $stats['error'] = "Cuenta ML #{$accId} no encontrada para shipping_id={$shippingId}.";
                    break;
                }

                if (! filled($account->access_token)) {
                    if ($dryRun || ! filled($account->refresh_token)) {
                        $stats['halted'] = true;
                        $stats['halt_reason'] = 'missing_access_token';
                        $stats['status'] = self::STATUS_AUTH_ERROR;
                        $stats['error'] = "Cuenta ML #{$accId} sin access_token disponible"
                            .($dryRun ? ' (dry-run no renueva tokens OAuth).' : '.');
                        break;
                    }

                    try {
                        $this->apiClient->ensureFreshAccessToken($account);
                    } catch (Throwable $e) {
                        $stats['halted'] = true;
                        $stats['halt_reason'] = 'oauth_refresh_failed';
                        $stats['status'] = self::STATUS_AUTH_ERROR;
                        $stats['error'] = $this->apiClient->sanitizeMessage($e->getMessage());
                        break;
                    }
                } elseif (! $dryRun
                    && $account->expires_at !== null
                    && $account->expires_at->lessThanOrEqualTo(now()->addMinutes(5))
                    && filled($account->refresh_token)) {
                    try {
                        $this->apiClient->ensureFreshAccessToken($account);
                    } catch (Throwable $e) {
                        $stats['halted'] = true;
                        $stats['halt_reason'] = 'oauth_refresh_failed';
                        $stats['status'] = self::STATUS_AUTH_ERROR;
                        $stats['error'] = $this->apiClient->sanitizeMessage($e->getMessage());
                        break;
                    }
                }

                if ($stats['http_requests'] > 0 && $delayMs > 0) {
                    usleep($delayMs * 1000);
                }

                // Consulta única acotada a GET /shipments/{shipping_id} sin reintentos ocultos ni auto-refresh
                $stats['http_requests']++;
                try {
                    $response = $this->apiClient->getReadOnly(
                        account: $account,
                        path: "shipments/{$shippingId}",
                        query: [],
                        maxAttempts: 1,
                    );
                } catch (MeliApiRequestException $apiException) {
                    $httpStatus = $apiException->httpStatus();
                    $stats['halted'] = true;
                    $stats['error'] = $this->apiClient->sanitizeMessage($apiException->getMessage());

                    if ($httpStatus === 429) {
                        $stats['halt_reason'] = 'http_429_rate_limited';
                        $stats['status'] = self::STATUS_RATE_LIMITED;
                    } elseif ($httpStatus === 401 || $httpStatus === 403) {
                        $stats['halt_reason'] = "http_{$httpStatus}_unauthorized";
                        $stats['status'] = self::STATUS_AUTH_ERROR;
                    } else {
                        $stats['halt_reason'] = "http_{$httpStatus}_error";
                        $stats['status'] = self::STATUS_HTTP_ERROR;
                    }

                    Log::channel('meli_orders')->warning('meli:reconcile-historical-shipments detenido por error HTTP', [
                        'run_id' => $runId,
                        'meli_account_id' => $accId,
                        'shipping_id' => $shippingId,
                        'http_status' => $httpStatus,
                        'status' => $stats['status'],
                        'error' => $stats['error'],
                    ]);
                    break;
                }

                $stats['shipments_consulted']++;
                $shipment = $response->json();

                // Validar consistencia estricta de la respuesta remota antes de cualquier acción
                $consistencyError = $this->validateShipmentPayloadConsistency(
                    shipment: $shipment,
                    expectedShippingId: $shippingId,
                    account: $account,
                    groupOrders: $groupOrders,
                );

                if ($consistencyError !== null) {
                    $stats['halted'] = true;
                    $stats['halt_reason'] = 'inconsistent_shipment_payload';
                    $stats['status'] = self::STATUS_INCONSISTENT_RESPONSE;
                    $stats['error'] = $consistencyError;

                    Log::channel('meli_orders')->warning('meli:reconcile-historical-shipments detenido por respuesta inconsistente', [
                        'run_id' => $runId,
                        'meli_account_id' => $accId,
                        'shipping_id' => $shippingId,
                        'error' => $consistencyError,
                    ]);
                    break;
                }

                /** @var array<string, mixed> $shipment */
                $groupResult = $this->processShipmentGroup(
                    accountId: $accId,
                    shippingId: $shippingId,
                    shipment: $shipment,
                    selectedOrderIds: array_map(static fn (MeliOrder $o): int => (int) $o->id, $groupOrders),
                    dryRun: $dryRun,
                );

                foreach ($groupResult['items'] as $item) {
                    $item['progress_index'] = $groupIndex;
                    $item['progress_total'] = $totalGroups;
                    $stats['items'][] = $item;

                    $transitionKey = ($item['local_status'] ?? 'null').' -> '.($item['remote_status'] ?? 'null');

                    match ($item['action']) {
                        'updated' => $this->recordTransition($stats, 'orders_updated', $transitionKey),
                        'would_update' => $this->recordTransition($stats, 'orders_would_update', $transitionKey),
                        'unchanged' => $stats['orders_unchanged']++,
                        'skipped_stale_or_ambiguous' => $stats['orders_skipped_stale_or_ambiguous']++,
                        default => null,
                    };

                    if ($onProgress !== null) {
                        $onProgress($item);
                    }
                }

                if ($groupResult['updated_rows'] > 0) {
                    $affectedAccountMap[$accId] = true;
                }
            }

            $stats['affected_account_ids'] = array_map('intval', array_keys($affectedAccountMap));

            // Invalidación acotada de caché de Rentabilidad únicamente tras commits reales
            if (! $dryRun && $stats['affected_account_ids'] !== []) {
                foreach ($stats['affected_account_ids'] as $affectedAccountId) {
                    $this->profitabilityCache->invalidate($affectedAccountId);
                    $stats['cache_invalidated_account_ids'][] = $affectedAccountId;
                }
            }

            $stats['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

            Log::channel('meli_orders')->info('meli:reconcile-historical-shipments resumen', [
                'run_id' => $runId,
                'status' => $stats['status'],
                'dry_run' => $dryRun,
                'orders_selected' => $stats['orders_selected'],
                'shipments_consulted' => $stats['shipments_consulted'],
                'http_requests' => $stats['http_requests'],
                'orders_updated' => $stats['orders_updated'],
                'orders_would_update' => $stats['orders_would_update'],
                'orders_unchanged' => $stats['orders_unchanged'],
                'orders_skipped_stale_or_ambiguous' => $stats['orders_skipped_stale_or_ambiguous'],
                'cache_invalidated_account_ids' => $stats['cache_invalidated_account_ids'],
                'duration_ms' => $stats['duration_ms'],
            ]);

            return $stats;
        } finally {
            $this->releaseRunLocks($acquiredLocks);
        }
    }

    /**
     * Evalúa y (si !$dryRun) persiste exclusivamente los campos logísticos de todas las órdenes
     * del mismo (meli_account_id, shipping_id) bajo lockForUpdate() sin disparar eventos Eloquent.
     *
     * @param  array<string, mixed>  $shipment
     * @param  list<int>  $selectedOrderIds
     * @return array{updated_rows: int, items: list<array<string, mixed>>}
     */
    private function processShipmentGroup(
        int $accountId,
        string $shippingId,
        array $shipment,
        array $selectedOrderIds,
        bool $dryRun,
    ): array {
        $incomingStatus = $this->stringOrNull(data_get($shipment, 'status'));
        $incomingSubstatus = $this->stringOrNull(data_get($shipment, 'substatus'));
        $incomingMode = $this->stringOrNull(data_get($shipment, 'mode'));
        $incomingLogisticType = $this->stringOrNull(
            data_get($shipment, 'logistic_type') ?? data_get($shipment, 'shipping_option.logistic_type')
        );
        $remoteShipmentId = trim((string) ($shipment['id'] ?? $shippingId));

        $evaluateOrder = function (MeliOrder $existing) use (
            $accountId,
            $shippingId,
            $shipment,
            $incomingStatus,
            $incomingSubstatus,
            $incomingMode,
            $incomingLogisticType,
            $remoteShipmentId,
            $dryRun,
        ): array {
            $localStatus = $this->stringOrNull($existing->shipping_status);
            $localSubstatus = $this->stringOrNull($existing->shipping_substatus);

            $freshness = $this->freshnessGuard->evaluateShipmentUpdate(
                existing: $existing,
                incomingShipment: $shipment,
                incomingShippingStatus: $incomingStatus,
                incomingShippingId: $remoteShipmentId,
                orderAuthorizesNewShippingId: false,
            );

            if (! $freshness['accept']) {
                return [
                    'updated' => false,
                    'item' => [
                        'meli_order_id' => (int) $existing->id,
                        'account_id' => $accountId,
                        'order_id' => (string) $existing->order_id,
                        'shipping_id' => $shippingId,
                        'pack_id' => $this->stringOrNull($existing->pack_id),
                        'local_status' => $localStatus,
                        'local_substatus' => $localSubstatus,
                        'remote_status' => $incomingStatus,
                        'remote_substatus' => $incomingSubstatus,
                        'action' => 'skipped_stale_or_ambiguous',
                        'reason' => $freshness['reason'],
                        'stored_timestamp_utc' => $freshness['stored_timestamp_utc'],
                        'incoming_timestamp_utc' => $freshness['incoming_timestamp_utc'],
                    ],
                ];
            }

            $mergedShippingRaw = $this->mergePreservingHistoricalShippingRaw($existing->shipping_raw, $shipment);

            $nextMode = $incomingMode ?? $this->stringOrNull($existing->shipping_mode);
            $nextLogisticType = $incomingLogisticType ?? $this->stringOrNull($existing->shipping_logistic_type);

            $changed = $this->hasLogisticChanges(
                existing: $existing,
                nextStatus: $incomingStatus,
                nextSubstatus: $incomingSubstatus,
                nextMode: $nextMode,
                nextLogisticType: $nextLogisticType,
                nextShippingRaw: $mergedShippingRaw,
            );

            if (! $changed) {
                return [
                    'updated' => false,
                    'item' => [
                        'meli_order_id' => (int) $existing->id,
                        'account_id' => $accountId,
                        'order_id' => (string) $existing->order_id,
                        'shipping_id' => $shippingId,
                        'pack_id' => $this->stringOrNull($existing->pack_id),
                        'local_status' => $localStatus,
                        'local_substatus' => $localSubstatus,
                        'remote_status' => $incomingStatus,
                        'remote_substatus' => $incomingSubstatus,
                        'action' => 'unchanged',
                        'reason' => 'already_up_to_date',
                        'stored_timestamp_utc' => $freshness['stored_timestamp_utc'],
                        'incoming_timestamp_utc' => $freshness['incoming_timestamp_utc'],
                    ],
                ];
            }

            if ($dryRun) {
                return [
                    'updated' => false,
                    'item' => [
                        'meli_order_id' => (int) $existing->id,
                        'account_id' => $accountId,
                        'order_id' => (string) $existing->order_id,
                        'shipping_id' => $shippingId,
                        'pack_id' => $this->stringOrNull($existing->pack_id),
                        'local_status' => $localStatus,
                        'local_substatus' => $localSubstatus,
                        'remote_status' => $incomingStatus,
                        'remote_substatus' => $incomingSubstatus,
                        'action' => 'would_update',
                        'reason' => $freshness['reason'],
                        'stored_timestamp_utc' => $freshness['stored_timestamp_utc'],
                        'incoming_timestamp_utc' => $freshness['incoming_timestamp_utc'],
                    ],
                ];
            }

            try {
                $encodedRaw = json_encode($mergedShippingRaw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $encodedRaw = null;
            }

            // Actualización quirúrgica exclusiva de campos logísticos vía Query Builder (0 observadores Eloquent)
            $updateRow = [
                'shipping_status' => $incomingStatus,
                'shipping_substatus' => $incomingSubstatus,
                'shipping_mode' => $nextMode,
                'shipping_logistic_type' => $nextLogisticType,
                'shipping_raw' => $encodedRaw,
                'updated_at' => Carbon::now(config('app.timezone', 'UTC')),
            ];

            $affected = DB::table('meli_orders')
                ->where('id', $existing->id)
                ->where('meli_account_id', $accountId)
                ->where('shipping_id', $shippingId)
                ->update($updateRow);

            return [
                'updated' => $affected > 0,
                'item' => [
                    'meli_order_id' => (int) $existing->id,
                    'account_id' => $accountId,
                    'order_id' => (string) $existing->order_id,
                    'shipping_id' => $shippingId,
                    'pack_id' => $this->stringOrNull($existing->pack_id),
                    'local_status' => $localStatus,
                    'local_substatus' => $localSubstatus,
                    'remote_status' => $incomingStatus,
                    'remote_substatus' => $incomingSubstatus,
                    'action' => $affected > 0 ? 'updated' : 'unchanged',
                    'reason' => $freshness['reason'],
                    'stored_timestamp_utc' => $freshness['stored_timestamp_utc'],
                    'incoming_timestamp_utc' => $freshness['incoming_timestamp_utc'],
                ],
            ];
        };

        if ($dryRun) {
            $orders = MeliOrder::query()
                ->where('meli_account_id', $accountId)
                ->where('shipping_id', $shippingId)
                ->when($selectedOrderIds !== [], fn (Builder $q) => $q->whereIn('id', $selectedOrderIds))
                ->orderBy('id')
                ->get();

            $items = [];
            foreach ($orders as $order) {
                $res = $evaluateOrder($order);
                $items[] = $res['item'];
            }

            return ['updated_rows' => 0, 'items' => $items];
        }

        return DB::transaction(function () use ($accountId, $shippingId, $selectedOrderIds, $evaluateOrder): array {
            $lockedOrders = MeliOrder::query()
                ->where('meli_account_id', $accountId)
                ->where('shipping_id', $shippingId)
                ->when($selectedOrderIds !== [], fn (Builder $q) => $q->whereIn('id', $selectedOrderIds))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $updatedRows = 0;
            $items = [];

            foreach ($lockedOrders as $existing) {
                $res = $evaluateOrder($existing);
                if ($res['updated']) {
                    $updatedRows++;
                }
                $items[] = $res['item'];
            }

            return ['updated_rows' => $updatedRows, 'items' => $items];
        });
    }

    /**
     * Valida la integridad de la respuesta GET /shipments/{id}:
     * - Debe ser arreglo JSON con `id` exacto al `shipping_id` solicitado.
     * - Debe incluir `status` no vacío.
     * - Si incluye `sender_id`, debe coincidir con `meli_accounts.meli_user_id`.
     * - Si es un envío de orden única sin `pack_id` e incluye `order_id`, debe coincidir con la orden local.
     *
     * @param  list<MeliOrder>  $groupOrders
     */
    private function validateShipmentPayloadConsistency(
        mixed $shipment,
        string $expectedShippingId,
        MeliAccount $account,
        array $groupOrders,
    ): ?string {
        if (! is_array($shipment)) {
            return "Respuesta JSON inválida para shipping_id={$expectedShippingId}.";
        }

        $remoteId = trim((string) ($shipment['id'] ?? ''));
        if ($remoteId === '' || $remoteId !== $expectedShippingId) {
            return "Inconsistencia de shipping_id: solicitado={$expectedShippingId}, recibido=".($remoteId !== '' ? $remoteId : '(vacío)').'.';
        }

        $remoteStatus = $this->stringOrNull($shipment['status'] ?? null);
        if ($remoteStatus === null) {
            return "Respuesta de /shipments/{$expectedShippingId} sin campo status válido.";
        }

        $remoteSenderId = trim((string) ($shipment['sender_id'] ?? ''));
        $accountMeliUserId = trim((string) ($account->meli_user_id ?? ''));
        if ($remoteSenderId !== '' && $accountMeliUserId !== '' && $remoteSenderId !== $accountMeliUserId) {
            return "Inconsistencia de cuenta en /shipments/{$expectedShippingId}: sender_id={$remoteSenderId} != cuenta meli_user_id={$accountMeliUserId}.";
        }

        $remoteOrderId = trim((string) ($shipment['order_id'] ?? ''));
        if ($remoteOrderId !== '' && count($groupOrders) === 1) {
            $onlyOrder = $groupOrders[0];
            $hasPack = trim((string) ($onlyOrder->pack_id ?? '')) !== ''
                || trim((string) data_get($onlyOrder->raw, 'pack_id', '')) !== '';
            if (! $hasPack && trim((string) $onlyOrder->order_id) !== $remoteOrderId) {
                return "Inconsistencia de order_id en /shipments/{$expectedShippingId}: local={$onlyOrder->order_id}, remoto={$remoteOrderId}.";
            }
        }

        return null;
    }

    /**
     * Conserva metadatos históricos de `shipping_raw` (como `seller_shipping_cost` legado,
     * claves históricas no presentes en la respuesta y hitos previos de `status_history`).
     *
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergePreservingHistoricalShippingRaw(mixed $existingRaw, array $incoming): array
    {
        $existing = is_array($existingRaw) ? $existingRaw : [];
        $merged = array_replace($existing, $incoming);

        // Combinar status_history preservando fechas históricas que pudieran haberse omitido
        if (isset($existing['status_history']) && is_array($existing['status_history'])) {
            $incomingHistory = isset($incoming['status_history']) && is_array($incoming['status_history'])
                ? $incoming['status_history']
                : [];
            $mergedHistory = $existing['status_history'];
            foreach ($incomingHistory as $k => $v) {
                if ($v !== null && $v !== '') {
                    $mergedHistory[$k] = $v;
                } elseif (! array_key_exists($k, $mergedHistory)) {
                    $mergedHistory[$k] = $v;
                }
            }
            $merged['status_history'] = $mergedHistory;
        }

        // Preservar seller_shipping_cost legado cuando la respuesta no trae uno numérico
        if (array_key_exists('seller_shipping_cost', $existing)
            && is_numeric($existing['seller_shipping_cost'])
            && (! array_key_exists('seller_shipping_cost', $incoming) || ! is_numeric($incoming['seller_shipping_cost']))) {
            $merged['seller_shipping_cost'] = round((float) $existing['seller_shipping_cost'], 2);
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $nextShippingRaw
     */
    private function hasLogisticChanges(
        MeliOrder $existing,
        ?string $nextStatus,
        ?string $nextSubstatus,
        ?string $nextMode,
        ?string $nextLogisticType,
        array $nextShippingRaw,
    ): bool {
        if ($this->stringOrNull($existing->shipping_status) !== $nextStatus) {
            return true;
        }
        if ($this->stringOrNull($existing->shipping_substatus) !== $nextSubstatus) {
            return true;
        }
        if ($this->stringOrNull($existing->shipping_mode) !== $nextMode) {
            return true;
        }
        if ($this->stringOrNull($existing->shipping_logistic_type) !== $nextLogisticType) {
            return true;
        }

        $currentRaw = is_array($existing->shipping_raw) ? $existing->shipping_raw : [];

        return $currentRaw != $nextShippingRaw;
    }

    /**
     * Selecciona órdenes candidatas respetando cuenta, canal canónico, rango de fechas en zona horaria
     * contable (America/Hermosillo) y lista explícita --order-ids.
     *
     * @param  list<string>  $orderIds
     * @return array{orders: Collection<int, MeliOrder>, missing_order_ids: list<string>, without_shipping_id: int}
     */
    private function selectCandidateOrders(
        ?int $accountId,
        string $channel,
        ?string $from,
        ?string $to,
        array $orderIds,
    ): array {
        $query = MeliOrder::query()
            ->with(['items'])
            ->whereNotNull('meli_account_id')
            ->whereNotNull('order_id');

        if ($accountId !== null) {
            $query->where('meli_account_id', $accountId);
        }

        if ($orderIds !== []) {
            $query->whereIn('order_id', $orderIds);
        } else {
            // Sin --order-ids explícitos: enfocarse en órdenes pagadas con estado logístico aún no final
            $query->whereIn('status', ['paid', 'PAID', 'Paid'])
                ->where(function (Builder $q): void {
                    $q->whereNull('shipping_status')
                        ->orWhere('shipping_status', '')
                        ->orWhereNotIn('shipping_status', ['delivered', 'DELIVERED', 'cancelled', 'CANCELLED']);
                });

            $tz = (string) config('profitability.accounting_timezone', 'America/Hermosillo');
            $appTz = (string) config('app.timezone', 'UTC');

            if ($from !== null) {
                $start = Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()->setTimezone($appTz);
                $query->where('created_at', '>=', $start);
            }
            if ($to !== null) {
                $end = Carbon::createFromFormat('Y-m-d', $to, $tz)->endOfDay()->setTimezone($appTz);
                $query->where('created_at', '<=', $end);
            }
        }

        $selected = collect();
        $foundOrderIds = [];
        $withoutShippingId = 0;

        $query->orderBy('meli_account_id')->orderBy('id')->chunk(200, function (Collection $chunk) use (
            $channel,
            &$selected,
            &$foundOrderIds,
            &$withoutShippingId,
        ): void {
            foreach ($chunk as $order) {
                if ($channel !== 'all' && $this->profitabilityService->resolveOrderChannel($order) !== $channel) {
                    continue;
                }

                $foundOrderIds[(string) $order->order_id] = true;

                if (trim((string) ($order->shipping_id ?? '')) === '') {
                    $withoutShippingId++;

                    continue;
                }

                $selected->push($order);
            }
        });

        // Si se pasaron --order-ids explícitos, también incluir hermanos de pack del mismo (account_id, shipping_id)
        // únicamente cuando no se especificó un conjunto restrictivo de order_ids, para respetar exclusiones explícitas.
        $missingOrderIds = [];
        if ($orderIds !== []) {
            foreach ($orderIds as $requestedOrderId) {
                if (! isset($foundOrderIds[$requestedOrderId])) {
                    $missingOrderIds[] = $requestedOrderId;
                }
            }
        }

        return [
            'orders' => $selected,
            'missing_order_ids' => $missingOrderIds,
            'without_shipping_id' => $withoutShippingId,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function validateOptions(array $options): array
    {
        $accountId = null;
        $rawAccount = $options['account_id'] ?? null;
        if ($rawAccount !== null && trim((string) $rawAccount) !== '') {
            if (! ctype_digit(trim((string) $rawAccount)) || (int) $rawAccount <= 0) {
                return ['ok' => false, 'error' => 'El parámetro --account debe ser un entero positivo.'];
            }
            $accountId = (int) $rawAccount;
        }

        $channel = strtolower(trim((string) ($options['channel'] ?? 'all')));
        if ($channel === '') {
            $channel = 'all';
        }
        if (! in_array($channel, ['all', 'syscom', 'llantas'], true)) {
            return ['ok' => false, 'error' => 'El parámetro --channel debe ser all, syscom o llantas.'];
        }

        $from = isset($options['from']) && trim((string) $options['from']) !== '' ? trim((string) $options['from']) : null;
        $to = isset($options['to']) && trim((string) $options['to']) !== '' ? trim((string) $options['to']) : null;

        if ($from !== null && ! $this->isValidIsoDate($from)) {
            return ['ok' => false, 'error' => 'El parámetro --from debe tener formato YYYY-MM-DD válido.'];
        }
        if ($to !== null && ! $this->isValidIsoDate($to)) {
            return ['ok' => false, 'error' => 'El parámetro --to debe tener formato YYYY-MM-DD válido.'];
        }
        if ($from !== null && $to !== null && $from > $to) {
            return ['ok' => false, 'error' => 'El parámetro --from no puede ser mayor que --to.'];
        }

        $orderIds = [];
        $rawOrderIds = $options['order_ids'] ?? null;
        if (is_string($rawOrderIds) && trim($rawOrderIds) !== '') {
            $parts = preg_split('/[\s,;]+/', trim($rawOrderIds)) ?: [];
            foreach ($parts as $part) {
                $clean = trim($part);
                if ($clean === '') {
                    continue;
                }
                if (! ctype_digit($clean)) {
                    return ['ok' => false, 'error' => "El order_id '{$clean}' en --order-ids no es numérico válido."];
                }
                $orderIds[$clean] = $clean;
            }
        } elseif (is_array($rawOrderIds)) {
            foreach ($rawOrderIds as $part) {
                $clean = trim((string) $part);
                if ($clean === '') {
                    continue;
                }
                if (! ctype_digit($clean)) {
                    return ['ok' => false, 'error' => "El order_id '{$clean}' en --order-ids no es numérico válido."];
                }
                $orderIds[$clean] = $clean;
            }
        }
        $orderIds = array_values($orderIds);

        $max = isset($options['max']) && $options['max'] !== '' ? (int) $options['max'] : 50;
        if ($max < 1 || $max > 500) {
            return ['ok' => false, 'error' => 'El parámetro --max debe estar entre 1 y 500.'];
        }

        $maxHttp = isset($options['max_http']) && $options['max_http'] !== '' ? (int) $options['max_http'] : $max;
        if ($maxHttp < 1 || $maxHttp > 500) {
            return ['ok' => false, 'error' => 'El parámetro --max-http debe estar entre 1 y 500.'];
        }

        $delayMs = isset($options['delay_ms']) && $options['delay_ms'] !== '' ? (int) $options['delay_ms'] : 250;
        if ($delayMs < 0 || $delayMs > 10000) {
            return ['ok' => false, 'error' => 'El parámetro --delay-ms debe estar entre 0 y 10000.'];
        }

        return [
            'ok' => true,
            'account_id' => $accountId,
            'channel' => $channel,
            'from' => $from,
            'to' => $to,
            'order_ids' => $orderIds,
            'max' => $max,
            'max_http' => $maxHttp,
            'delay_ms' => $delayMs,
            'dry_run' => (bool) ($options['dry_run'] ?? false),
        ];
    }

    private function isValidIsoDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Adquiere exclusión mutua coherente entre corridas globales y por cuenta.
     *
     * @return list<\Illuminate\Contracts\Cache\Lock>|null
     */
    private function acquireRunLocks(?int $accountId, int $ttlSeconds): ?array
    {
        $acquired = [];

        if ($accountId === null) {
            $globalLock = Cache::lock(self::GLOBAL_LOCK_KEY, $ttlSeconds);
            if (! $globalLock->get()) {
                return null;
            }
            $acquired[] = $globalLock;

            $accountIds = MeliAccount::query()->orderBy('id')->pluck('id')->all();
            foreach ($accountIds as $id) {
                $accLock = Cache::lock(self::ACCOUNT_LOCK_PREFIX.(int) $id, $ttlSeconds);
                if (! $accLock->get()) {
                    $this->releaseRunLocks($acquired);

                    return null;
                }
                $acquired[] = $accLock;
            }

            return $acquired;
        }

        // Si hay corrida global activa, rechazar corrida de cuenta individual
        $globalCheck = Cache::lock(self::GLOBAL_LOCK_KEY, 1);
        if (! $globalCheck->get()) {
            return null;
        }
        $globalCheck->release();

        $accountLock = Cache::lock(self::ACCOUNT_LOCK_PREFIX.$accountId, $ttlSeconds);
        if (! $accountLock->get()) {
            return null;
        }
        $acquired[] = $accountLock;

        return $acquired;
    }

    /**
     * @param  list<\Illuminate\Contracts\Cache\Lock>  $locks
     */
    private function releaseRunLocks(array $locks): void
    {
        foreach (array_reverse($locks) as $lock) {
            try {
                $lock->release();
            } catch (Throwable) {
                // Best-effort
            }
        }
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function recordTransition(array &$stats, string $counterKey, string $transitionKey): void
    {
        $stats[$counterKey]++;
        $stats['transitions'][$transitionKey] = ($stats['transitions'][$transitionKey] ?? 0) + 1;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEmptyResult(
        string $runId,
        string $status,
        bool $dryRun,
        string $error,
        float $startedAt,
    ): array {
        return [
            'run_id' => $runId,
            'status' => $status,
            'dry_run' => $dryRun,
            'orders_selected' => 0,
            'orders_missing_or_out_of_scope' => [],
            'orders_without_shipping_id' => 0,
            'shipments_deduplicated' => 0,
            'shipments_consulted' => 0,
            'http_requests' => 0,
            'orders_would_update' => 0,
            'orders_updated' => 0,
            'orders_unchanged' => 0,
            'orders_skipped_stale_or_ambiguous' => 0,
            'transitions' => [],
            'affected_account_ids' => [],
            'cache_invalidated_account_ids' => [],
            'halted' => true,
            'halt_reason' => $status,
            'error' => $error,
            'items' => [],
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ];
    }
}
