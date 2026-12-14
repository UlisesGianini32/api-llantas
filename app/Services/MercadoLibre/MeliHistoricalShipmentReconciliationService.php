<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Services\MeliOrderRemoteFreshnessGuard;
use App\Services\Profitability\ProfitabilityCacheService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

/**
 * PASO 5.9.2-B / 5.9.2-B.1 — Reconciliación logística histórica acotada de estados de envío ML.
 *
 * Garantías:
 * - Usa exclusivamente el token vigente vía MeliAccountApiClient::getReadOnly() tanto en dry-run
 *   como en ejecución real (0 renovaciones OAuth, 0 mutación de credenciales).
 * - Exclusión mutua en store seguro fuera de BD (file/array) incluso con CACHE_STORE=database.
 * - Filtros acumulativos: --account, --channel, --from, --to y --order-ids se aplican conjuntamente.
 * - Selección realmente acotada por --max de envíos únicos (chunkById con corte temprano, sin N+1).
 * - Restricción opcional --only-target-status (ej. delivered) verificada antes y bajo lockForUpdate().
 * - Preservación recursiva de shipping_raw histórico; ante JsonException aborta sin sobrescribir NULL.
 * - Actualización quirúrgica vía Query Builder (0 observadores Eloquent / 0 efectos secundarios).
 * - Invalidación acotada de caché de Rentabilidad en finally para toda cuenta ya confirmada en BD.
 * - Nunca declara completed si faltaron órdenes solicitadas, se agotó presupuesto o hubo interrupción.
 */
class MeliHistoricalShipmentReconciliationService
{
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIAL = 'partial';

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
     * Resuelve un store de caché seguro para locks que nunca escriba en tablas BD (compatible con Plesk).
     */
    public function resolveLockStoreName(): string
    {
        $default = (string) config('cache.default', 'file');
        if ($default === 'database') {
            return 'file';
        }

        return $default;
    }

    public function lockStore(): CacheRepository
    {
        return Cache::store($this->resolveLockStoreName());
    }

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
     *     only_target_status?: string|null,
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
        $onlyTargetStatus = $validated['only_target_status'];
        $dryRun = $validated['dry_run'];

        if ($accountId !== null && ! MeliAccount::query()->whereKey($accountId)->exists()) {
            return $this->buildEmptyResult(
                runId: $runId,
                status: self::STATUS_INVALID_OPTIONS,
                dryRun: $dryRun,
                error: "No existe la cuenta Mercado Libre #{$accountId}.",
                startedAt: $startedAt,
            );
        }

        // P0-02: Exclusión mutua en store fuera de BD (file/array), compatible con Plesk incluso con CACHE_STORE=database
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
            'partial' => false,
            'dry_run' => $dryRun,
            'lock_store' => $this->resolveLockStoreName(),
            'filters' => [
                'account_id' => $accountId,
                'channel' => $channel,
                'from' => $from,
                'to' => $to,
                'order_ids_count' => count($orderIds),
                'max' => $maxShipments,
                'max_http' => $maxHttp,
                'delay_ms' => $delayMs,
                'only_target_status' => $onlyTargetStatus,
            ],
            'orders_selected' => 0,
            'orders_missing_or_out_of_scope' => [],
            'orders_without_shipping_id' => 0,
            'has_more_candidates' => false,
            'shipments_deduplicated' => 0,
            'shipments_consulted' => 0,
            'http_requests' => 0,
            'orders_would_update' => 0,
            'orders_updated' => 0,
            'orders_unchanged' => 0,
            'orders_skipped_stale_or_ambiguous' => 0,
            'orders_skipped_target_status_mismatch' => 0,
            'orders_skipped_serialization_error' => 0,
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
        $cachesFinalized = false;

        $finalizeCachesAndMetrics = function () use (&$stats, &$affectedAccountMap, &$cachesFinalized, $dryRun, $startedAt, $runId): void {
            if ($cachesFinalized) {
                return;
            }
            $cachesFinalized = true;

            $stats['affected_account_ids'] = array_map('intval', array_keys($affectedAccountMap));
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
                'partial' => $stats['partial'],
                'halt_reason' => $stats['halt_reason'],
                'dry_run' => $dryRun,
                'orders_selected' => $stats['orders_selected'],
                'shipments_consulted' => $stats['shipments_consulted'],
                'http_requests' => $stats['http_requests'],
                'orders_updated' => $stats['orders_updated'],
                'orders_would_update' => $stats['orders_would_update'],
                'orders_unchanged' => $stats['orders_unchanged'],
                'orders_skipped_stale_or_ambiguous' => $stats['orders_skipped_stale_or_ambiguous'],
                'orders_skipped_target_status_mismatch' => $stats['orders_skipped_target_status_mismatch'],
                'orders_skipped_serialization_error' => $stats['orders_skipped_serialization_error'],
                'cache_invalidated_account_ids' => $stats['cache_invalidated_account_ids'],
                'duration_ms' => $stats['duration_ms'],
            ]);
        };

        try {
            // P1-01 + P1-02: Selección acumulativa y realmente acotada por --max de envíos únicos
            $selection = $this->selectBoundedShipmentGroups(
                accountId: $accountId,
                channel: $channel,
                from: $from,
                to: $to,
                orderIds: $orderIds,
                maxShipments: $maxShipments,
            );

            $shipmentGroups = $selection['groups'];
            $stats['orders_selected'] = $selection['orders_selected'];
            $stats['orders_missing_or_out_of_scope'] = $selection['missing_order_ids'];
            $stats['orders_without_shipping_id'] = $selection['without_shipping_id'];
            $stats['has_more_candidates'] = $selection['has_more_candidates'];
            $stats['shipments_deduplicated'] = count($shipmentGroups);

            if ($shipmentGroups === []) {
                if ($stats['orders_missing_or_out_of_scope'] !== []) {
                    $stats['status'] = self::STATUS_PARTIAL;
                    $stats['partial'] = true;
                    $stats['halt_reason'] = 'missing_or_out_of_scope_orders';
                }
                $finalizeCachesAndMetrics();

                return $stats;
            }

            $accountIdsNeeded = array_values(array_unique(array_column($shipmentGroups, 'account_id')));
            $accounts = MeliAccount::query()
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
                    $stats['partial'] = true;
                    $stats['halt_reason'] = 'max_http_budget_reached';
                    $stats['status'] = self::STATUS_BUDGET_REACHED;
                    break;
                }

                /** @var MeliAccount|null $account */
                $account = $accounts->get($accId);
                if (! $account) {
                    $stats['halted'] = true;
                    $stats['partial'] = $stats['orders_updated'] > 0;
                    $stats['halt_reason'] = 'account_not_found';
                    $stats['status'] = self::STATUS_INCONSISTENT_RESPONSE;
                    $stats['error'] = "Cuenta ML #{$accId} no encontrada para shipping_id={$shippingId}.";
                    break;
                }

                // P0-01: JAMÁS renovar OAuth (ni en dry-run ni en ejecución real). Detener ante token ausente o expirado.
                if (! filled($account->access_token)) {
                    $stats['halted'] = true;
                    $stats['partial'] = $stats['orders_updated'] > 0;
                    $stats['halt_reason'] = 'missing_access_token';
                    $stats['status'] = self::STATUS_AUTH_ERROR;
                    $stats['error'] = "Cuenta ML #{$accId} sin access_token disponible (este comando no renueva credenciales OAuth).";
                    break;
                }

                if ($account->expires_at !== null && $account->expires_at->lessThanOrEqualTo(now())) {
                    $stats['halted'] = true;
                    $stats['partial'] = $stats['orders_updated'] > 0;
                    $stats['halt_reason'] = 'expired_access_token';
                    $stats['status'] = self::STATUS_AUTH_ERROR;
                    $stats['error'] = "Cuenta ML #{$accId} tiene access_token expirado ({$account->expires_at->toIso8601String()}); se detiene sin renovar OAuth.";
                    break;
                }

                if ($stats['http_requests'] > 0 && $delayMs > 0) {
                    usleep($delayMs * 1000);
                }

                // P0-01: Consulta exclusiva vía getReadOnly() con maxAttempts=1 (1 solicitud HTTP real, 0 refresh OAuth)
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
                    $stats['partial'] = $stats['orders_updated'] > 0;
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
                        'orders_updated_before_halt' => $stats['orders_updated'],
                        'error' => $stats['error'],
                    ]);
                    break;
                } catch (Throwable $unexpectedHttpException) {
                    $stats['halted'] = true;
                    $stats['partial'] = $stats['orders_updated'] > 0;
                    $stats['halt_reason'] = 'unexpected_http_exception';
                    $stats['status'] = self::STATUS_HTTP_ERROR;
                    $stats['error'] = $this->apiClient->sanitizeMessage($unexpectedHttpException->getMessage());
                    break;
                }

                $stats['shipments_consulted']++;
                $shipment = $response->json();

                $consistencyError = $this->validateShipmentPayloadConsistency(
                    shipment: $shipment,
                    expectedShippingId: $shippingId,
                    account: $account,
                    groupOrders: $groupOrders,
                );

                if ($consistencyError !== null) {
                    $stats['halted'] = true;
                    $stats['partial'] = $stats['orders_updated'] > 0;
                    $stats['halt_reason'] = 'inconsistent_shipment_payload';
                    $stats['status'] = self::STATUS_INCONSISTENT_RESPONSE;
                    $stats['error'] = $consistencyError;

                    Log::channel('meli_orders')->warning('meli:reconcile-historical-shipments detenido por respuesta inconsistente', [
                        'run_id' => $runId,
                        'meli_account_id' => $accId,
                        'shipping_id' => $shippingId,
                        'orders_updated_before_halt' => $stats['orders_updated'],
                        'error' => $consistencyError,
                    ]);
                    break;
                }

                /** @var array<string, mixed> $shipment */
                try {
                    $groupResult = $this->processShipmentGroup(
                        accountId: $accId,
                        shippingId: $shippingId,
                        shipment: $shipment,
                        selectedOrderIds: array_map(static fn (MeliOrder $o): int => (int) $o->id, $groupOrders),
                        onlyTargetStatus: $onlyTargetStatus,
                        dryRun: $dryRun,
                    );
                } catch (Throwable $processingException) {
                    $stats['halted'] = true;
                    $stats['partial'] = $stats['orders_updated'] > 0;
                    $stats['halt_reason'] = 'processing_exception';
                    $stats['status'] = self::STATUS_PARTIAL;
                    $stats['error'] = $this->apiClient->sanitizeMessage($processingException->getMessage());
                    break;
                }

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
                        'skipped_target_status_mismatch' => $stats['orders_skipped_target_status_mismatch']++,
                        'skipped_serialization_error' => $stats['orders_skipped_serialization_error']++,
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

            // P1-03: Nunca declarar completed si faltaron órdenes solicitadas, se truncó por --max o hubo errores de serialización
            if ($stats['status'] === self::STATUS_COMPLETED) {
                if ($stats['orders_missing_or_out_of_scope'] !== []) {
                    $stats['status'] = self::STATUS_PARTIAL;
                    $stats['partial'] = true;
                    $stats['halt_reason'] = 'missing_or_out_of_scope_orders';
                } elseif ($stats['has_more_candidates']) {
                    $stats['status'] = self::STATUS_PARTIAL;
                    $stats['partial'] = true;
                    $stats['halt_reason'] = 'max_shipments_limit_reached';
                } elseif ($stats['orders_skipped_serialization_error'] > 0) {
                    $stats['status'] = self::STATUS_PARTIAL;
                    $stats['partial'] = true;
                    $stats['halt_reason'] = 'serialization_error_skipped';
                }
            }

            $finalizeCachesAndMetrics();

            return $stats;
        } finally {
            // P1-03: Garantizar invalidación de cuentas ya confirmadas incluso ante excepciones no capturadas
            $finalizeCachesAndMetrics();
            $this->releaseRunLocks($acquiredLocks);
        }
    }

    /**
     * Evalúa y (si !$dryRun) persiste exclusivamente los campos logísticos de las órdenes seleccionadas
     * bajo lockForUpdate() sin disparar observadores Eloquent.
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
        ?string $onlyTargetStatus,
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
            $onlyTargetStatus,
            $dryRun,
        ): array {
            $localStatus = $this->stringOrNull($existing->shipping_status);
            $localSubstatus = $this->stringOrNull($existing->shipping_substatus);

            // Re-verificar identidad bajo lockForUpdate
            if ((int) $existing->meli_account_id !== $accountId || trim((string) $existing->shipping_id) !== $shippingId) {
                return [
                    'updated' => false,
                    'item' => $this->buildItemReport(
                        $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                        $incomingStatus, $incomingSubstatus, 'skipped_stale_or_ambiguous', 'locked_identity_mismatch', null, null
                    ),
                ];
            }

            // P0-04: Si se especificó --only-target-status, validar coincidencia exacta del estado remoto antes de cualquier escritura
            if ($onlyTargetStatus !== null && strtolower((string) $incomingStatus) !== $onlyTargetStatus) {
                return [
                    'updated' => false,
                    'item' => $this->buildItemReport(
                        $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                        $incomingStatus, $incomingSubstatus, 'skipped_target_status_mismatch',
                        "remote_status_not_matching_target:{$onlyTargetStatus}", null, null
                    ),
                ];
            }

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
                    'item' => $this->buildItemReport(
                        $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                        $incomingStatus, $incomingSubstatus, 'skipped_stale_or_ambiguous',
                        $freshness['reason'], $freshness['stored_timestamp_utc'], $freshness['incoming_timestamp_utc']
                    ),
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
                    'item' => $this->buildItemReport(
                        $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                        $incomingStatus, $incomingSubstatus, 'unchanged',
                        'already_up_to_date', $freshness['stored_timestamp_utc'], $freshness['incoming_timestamp_utc']
                    ),
                ];
            }

            // P0-03: Serializar y validar ANTES de escribir; ante JsonException abortar actualización sin escribir NULL
            try {
                $encodedRaw = $this->encodeShippingRaw($mergedShippingRaw);
            } catch (JsonException $jsonException) {
                Log::channel('meli_orders')->error('meli:reconcile-historical-shipments abortó actualización por JsonException en shipping_raw', [
                    'meli_order_id' => $existing->id,
                    'order_id' => $existing->order_id,
                    'meli_account_id' => $accountId,
                    'shipping_id' => $shippingId,
                    'error' => $jsonException->getMessage(),
                ]);

                return [
                    'updated' => false,
                    'item' => $this->buildItemReport(
                        $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                        $incomingStatus, $incomingSubstatus, 'skipped_serialization_error',
                        'shipping_raw_json_encode_failed', $freshness['stored_timestamp_utc'], $freshness['incoming_timestamp_utc']
                    ),
                ];
            }

            if ($dryRun) {
                return [
                    'updated' => false,
                    'item' => $this->buildItemReport(
                        $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                        $incomingStatus, $incomingSubstatus, 'would_update',
                        $freshness['reason'], $freshness['stored_timestamp_utc'], $freshness['incoming_timestamp_utc']
                    ),
                ];
            }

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
                'item' => $this->buildItemReport(
                    $existing, $accountId, $shippingId, $localStatus, $localSubstatus,
                    $incomingStatus, $incomingSubstatus, $affected > 0 ? 'updated' : 'unchanged',
                    $freshness['reason'], $freshness['stored_timestamp_utc'], $freshness['incoming_timestamp_utc']
                ),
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
                $items[] = $evaluateOrder($order)['item'];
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
     * @param  array<string, mixed>  $payload
     *
     * @throws JsonException
     */
    protected function encodeShippingRaw(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildItemReport(
        MeliOrder $existing,
        int $accountId,
        string $shippingId,
        ?string $localStatus,
        ?string $localSubstatus,
        ?string $remoteStatus,
        ?string $remoteSubstatus,
        string $action,
        string $reason,
        ?string $storedTs,
        ?string $incomingTs,
    ): array {
        return [
            'meli_order_id' => (int) $existing->id,
            'account_id' => $accountId,
            'order_id' => (string) $existing->order_id,
            'shipping_id' => $shippingId,
            'pack_id' => $this->stringOrNull($existing->pack_id),
            'local_status' => $localStatus,
            'local_substatus' => $localSubstatus,
            'remote_status' => $remoteStatus,
            'remote_substatus' => $remoteSubstatus,
            'action' => $action,
            'reason' => $reason,
            'stored_timestamp_utc' => $storedTs,
            'incoming_timestamp_utc' => $incomingTs,
        ];
    }

    /**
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
     * P0-03: Conserva metadatos históricos financieros y logísticos de `shipping_raw`, incluyendo
     * objetos anidados (status_history, shipping_option, cost_components, etc.) cuando la respuesta
     * entrante es parcial, y preserva `seller_shipping_cost` legado.
     *
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergePreservingHistoricalShippingRaw(mixed $existingRaw, array $incoming): array
    {
        $existing = is_array($existingRaw) ? $existingRaw : [];
        $merged = $this->mergeAssociativePreservingHistorical($existing, $incoming);

        if (array_key_exists('seller_shipping_cost', $existing)
            && is_numeric($existing['seller_shipping_cost'])
            && (! array_key_exists('seller_shipping_cost', $incoming) || ! is_numeric($incoming['seller_shipping_cost']))) {
            $merged['seller_shipping_cost'] = round((float) $existing['seller_shipping_cost'], 2);
        }

        return $merged;
    }

    /**
     * @param  array<mixed>  $existing
     * @param  array<mixed>  $incoming
     * @return array<mixed>
     */
    private function mergeAssociativePreservingHistorical(array $existing, array $incoming): array
    {
        $merged = $existing;

        foreach ($incoming as $key => $value) {
            if (is_array($value) && isset($merged[$key]) && is_array($merged[$key])
                && ! array_is_list($value) && ! array_is_list($merged[$key])) {
                $merged[$key] = $this->mergeAssociativePreservingHistorical($merged[$key], $value);
            } elseif ($value === null && array_key_exists($key, $merged) && $key !== 'substatus') {
                // Conservar valores históricos anidados no nulos si una respuesta parcial trae null (salvo substatus, que ML pone en null al entregar)
                continue;
            } else {
                $merged[$key] = $value;
            }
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
     * P1-01 + P1-02: Selección acumulativa (account + channel + from + to + order_ids)
     * y realmente acotada mediante chunkById con corte temprano al alcanzar $maxShipments envíos únicos.
     * Sin cargar miles de modelos en memoria y sin consultas N+1.
     *
     * @param  list<string>  $orderIds
     * @return array{
     *     groups: array<string, array{account_id: int, shipping_id: string, orders: list<MeliOrder>}>,
     *     orders_selected: int,
     *     missing_order_ids: list<string>,
     *     without_shipping_id: int,
     *     has_more_candidates: bool
     * }
     */
    private function selectBoundedShipmentGroups(
        ?int $accountId,
        string $channel,
        ?string $from,
        ?string $to,
        array $orderIds,
        int $maxShipments,
    ): array {
        $baseQuery = MeliOrder::query()
            ->with(['items'])
            ->whereNotNull('meli_account_id')
            ->whereNotNull('order_id');

        if ($accountId !== null) {
            $baseQuery->where('meli_account_id', $accountId);
        }

        // P1-01: Aplicar --from y --to SIEMPRE cuando estén presentes (acumulativos incluso con --order-ids)
        $tz = (string) config('profitability.accounting_timezone', 'America/Hermosillo');
        $appTz = (string) config('app.timezone', 'UTC');

        if ($from !== null) {
            $start = Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()->setTimezone($appTz);
            $baseQuery->where('created_at', '>=', $start);
        }
        if ($to !== null) {
            $end = Carbon::createFromFormat('Y-m-d', $to, $tz)->endOfDay()->setTimezone($appTz);
            $baseQuery->where('created_at', '<=', $end);
        }

        if ($orderIds !== []) {
            $baseQuery->whereIn('order_id', $orderIds);
        } else {
            $baseQuery->whereIn('status', ['paid', 'PAID', 'Paid'])
                ->where(function (Builder $q): void {
                    $q->whereNull('shipping_status')
                        ->orWhere('shipping_status', '')
                        ->orWhereNotIn('shipping_status', ['delivered', 'DELIVERED', 'cancelled', 'CANCELLED']);
                });
        }

        $groups = [];
        $foundOrderIds = [];
        $selectedOrderRowIds = [];
        $withoutShippingId = 0;
        $hasMoreCandidates = false;
        $chunkSize = max(25, min(100, $maxShipments * 2));

        $baseQuery->chunkById($chunkSize, function (Collection $chunk) use (
            $channel,
            $maxShipments,
            &$groups,
            &$foundOrderIds,
            &$selectedOrderRowIds,
            &$withoutShippingId,
            &$hasMoreCandidates,
        ): bool {
            foreach ($chunk as $order) {
                if ($channel !== 'all' && $this->profitabilityService->resolveOrderChannel($order) !== $channel) {
                    continue;
                }

                $accId = (int) $order->meli_account_id;
                $shipId = trim((string) ($order->shipping_id ?? ''));

                if ($shipId === '') {
                    $foundOrderIds[(string) $order->order_id] = true;
                    $withoutShippingId++;

                    continue;
                }

                $groupKey = $accId.':'.$shipId;
                if (! isset($groups[$groupKey])) {
                    if (count($groups) >= $maxShipments) {
                        $hasMoreCandidates = true;

                        return false;
                    }
                    $groups[$groupKey] = [
                        'account_id' => $accId,
                        'shipping_id' => $shipId,
                        'orders' => [],
                    ];
                }

                $groups[$groupKey]['orders'][] = $order;
                $foundOrderIds[(string) $order->order_id] = true;
                $selectedOrderRowIds[(int) $order->id] = true;
            }

            return true;
        });

        // Si hubo corte temprano por --max, completar en 1 sola consulta acotada cualquier hermano de pack
        // perteneciente a los grupos YA aceptados y dentro del mismo alcance autorizado (sin N+1).
        if ($hasMoreCandidates && $groups !== [] && $orderIds === []) {
            $siblingsQuery = MeliOrder::query()
                ->with(['items'])
                ->whereNotNull('meli_account_id')
                ->whereIn('status', ['paid', 'PAID', 'Paid'])
                ->where(function (Builder $sub) use ($groups): void {
                    foreach ($groups as $g) {
                        $sub->orWhere(static function (Builder $pair) use ($g): void {
                            $pair->where('meli_account_id', $g['account_id'])
                                ->where('shipping_id', $g['shipping_id']);
                        });
                    }
                });

            if ($from !== null) {
                $start = Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()->setTimezone($appTz);
                $siblingsQuery->where('created_at', '>=', $start);
            }
            if ($to !== null) {
                $end = Carbon::createFromFormat('Y-m-d', $to, $tz)->endOfDay()->setTimezone($appTz);
                $siblingsQuery->where('created_at', '<=', $end);
            }

            foreach ($siblingsQuery->orderBy('id')->get() as $sibling) {
                if (isset($selectedOrderRowIds[(int) $sibling->id])) {
                    continue;
                }
                if ($channel !== 'all' && $this->profitabilityService->resolveOrderChannel($sibling) !== $channel) {
                    continue;
                }
                $key = (int) $sibling->meli_account_id.':'.trim((string) $sibling->shipping_id);
                if (isset($groups[$key])) {
                    $groups[$key]['orders'][] = $sibling;
                    $selectedOrderRowIds[(int) $sibling->id] = true;
                }
            }
        }

        $missingOrderIds = [];
        if ($orderIds !== []) {
            foreach ($orderIds as $requestedOrderId) {
                if (! isset($foundOrderIds[$requestedOrderId])) {
                    $missingOrderIds[] = $requestedOrderId;
                }
            }
        }

        return [
            'groups' => $groups,
            'orders_selected' => count($selectedOrderRowIds),
            'missing_order_ids' => $missingOrderIds,
            'without_shipping_id' => $withoutShippingId,
            'has_more_candidates' => $hasMoreCandidates,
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

        $onlyTargetStatus = null;
        $rawTarget = $options['only_target_status'] ?? null;
        if ($rawTarget !== null && trim((string) $rawTarget) !== '') {
            $normalizedTarget = strtolower(trim((string) $rawTarget));
            if (preg_match('/^[a-z0-9_]+$/', $normalizedTarget) !== 1) {
                return ['ok' => false, 'error' => 'El parámetro --only-target-status debe ser un estado logístico válido (ej. delivered).'];
            }
            $onlyTargetStatus = $normalizedTarget;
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
            'only_target_status' => $onlyTargetStatus,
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
     * P0-02: Adquiere exclusión mutua en store fuera de BD (file/array) sin tocar cache_locks.
     *
     * @return list<Lock>|null
     */
    private function acquireRunLocks(?int $accountId, int $ttlSeconds): ?array
    {
        $rawStore = $this->lockStore()->getStore();
        if (! ($rawStore instanceof LockProvider)) {
            $rawStore = Cache::store('file')->getStore();
        }
        if (! ($rawStore instanceof LockProvider)) {
            return [];
        }

        $acquired = [];

        if ($accountId === null) {
            $globalLock = $rawStore->lock(self::GLOBAL_LOCK_KEY, $ttlSeconds);
            if (! $globalLock->get()) {
                return null;
            }
            $acquired[] = $globalLock;

            $accountIds = MeliAccount::query()->orderBy('id')->pluck('id')->all();
            foreach ($accountIds as $id) {
                $accLock = $rawStore->lock(self::ACCOUNT_LOCK_PREFIX.(int) $id, $ttlSeconds);
                if (! $accLock->get()) {
                    $this->releaseRunLocks($acquired);

                    return null;
                }
                $acquired[] = $accLock;
            }

            return $acquired;
        }

        $globalCheck = $rawStore->lock(self::GLOBAL_LOCK_KEY, 1);
        if (! $globalCheck->get()) {
            return null;
        }
        $globalCheck->release();

        $accountLock = $rawStore->lock(self::ACCOUNT_LOCK_PREFIX.$accountId, $ttlSeconds);
        if (! $accountLock->get()) {
            return null;
        }
        $acquired[] = $accountLock;

        return $acquired;
    }

    /**
     * @param  list<Lock>  $locks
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
            'partial' => false,
            'dry_run' => $dryRun,
            'lock_store' => $this->resolveLockStoreName(),
            'orders_selected' => 0,
            'orders_missing_or_out_of_scope' => [],
            'orders_without_shipping_id' => 0,
            'has_more_candidates' => false,
            'shipments_deduplicated' => 0,
            'shipments_consulted' => 0,
            'http_requests' => 0,
            'orders_would_update' => 0,
            'orders_updated' => 0,
            'orders_unchanged' => 0,
            'orders_skipped_stale_or_ambiguous' => 0,
            'orders_skipped_target_status_mismatch' => 0,
            'orders_skipped_serialization_error' => 0,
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
