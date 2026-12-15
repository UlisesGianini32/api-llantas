<?php

namespace App\Services\Profitability;

use App\Models\InventoryChannelLink;
use App\Models\InventoryProduct;
use App\Models\Llanta;
use App\Models\LlantaSkuAlias;
use App\Models\MeliAccount;
use App\Models\MeliAccountTaxProfile;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Models\ReturnCase;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\SyscomProductPricingService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProfitabilityService
{
    /** @var array<string, ?Llanta> */
    protected array $llantaCache = [];

    /** @var array<string, ?ProductoCompuesto> */
    protected array $compuestoCache = [];

    /** @var array<string, ?SyscomProduct> */
    protected array $syscomProductCache = [];

    /** @var array<string, string> */
    protected array $orderChannelCache = [];

    /** @var array<string, mixed> */
    protected array $preloadedData = [];

    /** @var ?float */
    protected ?float $cachedExchangeRate = null;

    /** @var array<string, mixed> */
    protected array $schemaCache = [];

    /** @var array{linked_originals: array<string, array<string, mixed>>, linked_successors: array<string, array<string, mixed>>, rejected_relations: list<array<string, mixed>>}|null */
    protected ?array $splitPackLinkMap = null;

    public function __construct(
        protected SyscomProductPricingService $syscomPricing,
        protected ?OrderConsolidatedEconomicsService $consolidatedEconomics = null,
        protected ?AccountingPeriodSummaryService $accountingPeriodSummary = null,
        protected ?MeliSaleModalityClassifier $modalityClassifier = null,
        protected ?ProfitabilityCacheService $profitabilityCache = null,
        protected ?SplitPackReconciliationService $splitPackService = null,
    ) {}

    /**
     * Resumen general y cálculos estimados de rentabilidad y simulador referencial de comisiones.
     * Estrictamente de solo lectura: NO ejecuta consultas HTTP externas ni escrituras en BD.
     *
     * Separa métricas globales (cacheadas con protección anti-stampede) de la paginación:
     * cambiar de página o de commission_pct/commission_base NO recalcula todo el periodo.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getSummary(array $filters = [], ?User $user = null): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 30)));
        $offset = ($page - 1) * $perPage;

        $commissionPct = max(0, (float) ($filters['commission_pct'] ?? 10.0));
        $commissionBase = in_array($filters['commission_base'] ?? '', ['operating_profit', 'profit', 'sales'], true)
            ? $filters['commission_base']
            : 'operating_profit';

        $cached = $this->resolveCachedSummaryPayload($filters, $user);

        $filteredIds = $cached['filtered_order_ids'];
        $filteredCount = count($filteredIds);
        $pageIds = array_slice($filteredIds, $offset, $perPage);
        $fallbackFeePct = (float) ($cached['meta']['fallback_fee_pct'] ?? 15.0);

        // Hidratar y calcular ÚNICAMENTE las filas de la página solicitada (máx per_page = 30)
        $pageRows = $pageIds !== []
            ? $this->processOrdersByIds($pageIds, $fallbackFeePct)
            : [];

        $metrics = $this->applyCommissionSimulation($cached['metrics'], $commissionPct, $commissionBase);

        $paginatedOrders = new LengthAwarePaginator(
            collect($pageRows),
            $filteredCount,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return [
            'metrics' => $metrics,
            'timeline' => $cached['timeline'],
            'orders' => $paginatedOrders,
            'accounts' => $this->listAvailableAccounts($user),
            'filters' => [
                'period' => $filters['period'] ?? 'este_mes',
                'from' => $cached['meta']['from'],
                'to' => $cached['meta']['to'],
                'channel' => $cached['meta']['channel'],
                'status' => $cached['meta']['status'],
                'account_id' => $cached['meta']['account_id'],
                'search' => $cached['meta']['search'],
                'commission_pct' => $commissionPct,
                'commission_base' => $commissionBase,
                'fallback_fee_pct' => $fallbackFeePct,
                'period_label' => $cached['meta']['period_label'],
            ],
        ];
    }

    /**
     * Obtiene únicamente las métricas globales y filtros resueltos (sin hidratar filas paginadas),
     * reutilizando la caché de resumen. Ideal para cabecera de exportación CSV sin doble recorrido.
     *
     * @param  array<string, mixed>  $filters
     * @return array{metrics: array<string, mixed>, timeline: array<int, array<string, mixed>>, filters: array<string, mixed>, filtered_order_ids: list<int>}
     */
    public function getSummaryMetricsOnly(array $filters = [], ?User $user = null): array
    {
        $commissionPct = max(0, (float) ($filters['commission_pct'] ?? 10.0));
        $commissionBase = in_array($filters['commission_base'] ?? '', ['operating_profit', 'profit', 'sales'], true)
            ? $filters['commission_base']
            : 'operating_profit';

        $cached = $this->resolveCachedSummaryPayload($filters, $user);
        $metrics = $this->applyCommissionSimulation($cached['metrics'], $commissionPct, $commissionBase);

        return [
            'metrics' => $metrics,
            'timeline' => $cached['timeline'],
            'filtered_order_ids' => $cached['filtered_order_ids'],
            'filters' => [
                'period' => $filters['period'] ?? 'este_mes',
                'from' => $cached['meta']['from'],
                'to' => $cached['meta']['to'],
                'channel' => $cached['meta']['channel'],
                'status' => $cached['meta']['status'],
                'account_id' => $cached['meta']['account_id'],
                'search' => $cached['meta']['search'],
                'commission_pct' => $commissionPct,
                'commission_base' => $commissionBase,
                'fallback_fee_pct' => (float) ($cached['meta']['fallback_fee_pct'] ?? 15.0),
                'period_label' => $cached['meta']['period_label'],
            ],
        ];
    }

    /**
     * Resuelve el payload cacheable de métricas + timeline + IDs filtrados ordenados.
     *
     * @param  array<string, mixed>  $filters
     * @return array{metrics: array<string, mixed>, timeline: array<int, array<string, mixed>>, filtered_order_ids: list<int>, meta: array<string, mixed>}
     */
    protected function resolveCachedSummaryPayload(array $filters, ?User $user = null): array
    {
        [$startDate, $endDate, $periodLabel] = $this->resolveDateRange($filters);
        $channelFilter = trim((string) ($filters['channel'] ?? 'all'));
        $statusFilter = trim((string) ($filters['status'] ?? 'all'));
        $accountFilter = $this->normalizeAccountFilter($filters['account_id'] ?? 'all');
        $search = trim((string) ($filters['search'] ?? ''));
        $fallbackFeePct = max(0, (float) ($filters['fallback_fee_pct'] ?? 15.0));

        $cacheService = $this->profitabilityCache ?? app(ProfitabilityCacheService::class);
        $userScope = $cacheService->resolveUserScope($user);
        $accessibleIds = $userScope['accessible_account_ids'];

        $singleAccountId = ($accountFilter !== 'all' && ctype_digit($accountFilter)) ? (int) $accountFilter : null;

        // Validar que usuario no-admin no consulte cuentas ajenas
        $unauthorizedAccount = $accessibleIds !== null
            && $singleAccountId !== null
            && ! in_array($singleAccountId, $accessibleIds, true);

        $normalizedParams = [
            'from' => $startDate->toDateString(),
            'to' => $endDate->toDateString(),
            'channel' => $channelFilter,
            'status' => $statusFilter,
            'account_id' => $accountFilter,
            'search' => $search,
            'fallback_fee_pct' => $fallbackFeePct,
        ];

        $cacheKey = $cacheService->buildSummaryKey($userScope['scope_key'], $normalizedParams, $singleAccountId);

        return $cacheService->rememberWithStampedeProtection($cacheKey, function () use (
            $filters,
            $startDate,
            $endDate,
            $periodLabel,
            $channelFilter,
            $statusFilter,
            $accountFilter,
            $search,
            $fallbackFeePct,
            $accessibleIds,
            $unauthorizedAccount,
        ): array {
            if ($unauthorizedAccount || ($accessibleIds !== null && $accessibleIds === [])) {
                $emptyMetrics = $this->aggregateMetrics(collect(), 10.0, 'operating_profit');
                $emptyMetrics['syscom'] = $this->aggregateChannelMetrics(collect());
                $emptyMetrics['llantas'] = $this->aggregateChannelMetrics(collect());
                $econService = $this->consolidatedEconomics ?? app(OrderConsolidatedEconomicsService::class);
                $emptyMetrics['consolidated'] = [
                    'all' => $econService->aggregateConsolidated(collect()),
                    'syscom' => $econService->aggregateConsolidated(collect()),
                    'llantas' => $econService->aggregateConsolidated(collect()),
                ];
                $emptyMetrics['period_accounting'] = null;
                $emptyMetrics['channel_counts'] = ['all' => 0, 'syscom' => 0, 'llantas' => 0, 'otro' => 0, 'todo' => 0];
                $emptyMetrics['scenarios'] = $this->calculateCommissionScenarios(0.0, 0.0);

                return [
                    'metrics' => $emptyMetrics,
                    'timeline' => $this->buildTimeline(collect(), $startDate, $endDate),
                    'filtered_order_ids' => [],
                    'meta' => [
                        'from' => $startDate->toDateString(),
                        'to' => $endDate->toDateString(),
                        'period_label' => $periodLabel,
                        'channel' => $channelFilter,
                        'status' => $statusFilter,
                        'account_id' => $accountFilter,
                        'search' => $search,
                        'fallback_fee_pct' => $fallbackFeePct,
                    ],
                ];
            }

            $scopedFilters = $filters;
            if ($accessibleIds !== null) {
                $scopedFilters['_accessible_account_ids'] = $accessibleIds;
            }

            return $this->computeSummaryPayload($scopedFilters);
        });
    }

    /**
     * Ejecuta el cálculo completo del periodo una sola vez y devuelve el payload compacto cacheable.
     *
     * @param  array<string, mixed>  $filters
     * @return array{metrics: array<string, mixed>, timeline: array<int, array<string, mixed>>, filtered_order_ids: list<int>, meta: array<string, mixed>}
     */
    protected function computeSummaryPayload(array $filters): array
    {
        $filteredOrderIds = [];
        $compactFiltered = [];
        $compactSyscom = [];
        $compactLlantas = [];

        $compactRow = static function (array $row): array {
            $cons = is_array($row['consolidated'] ?? null) ? $row['consolidated'] : null;

            return [
                'order_id' => $row['order_id'],
                'date_raw' => $row['date_raw'],
                'channel' => $row['channel'],
                'sale_modality' => $row['sale_modality'] ?? MeliSaleModalityClassifier::MODALITY_CONVENTIONAL,
                'sale_modality_confidence' => $row['sale_modality_confidence'] ?? MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED,
                'sale_modality_label' => $row['sale_modality_label'] ?? 'Convencional',
                'revenue_basis' => $row['revenue_basis'] ?? 'gross_sale',
                'listing_price' => $row['listing_price'] ?? null,
                'order_paid_amount' => $row['order_paid_amount'] ?? null,
                'buyer_paid_amount' => $row['buyer_paid_amount'] ?? null,
                'seller_revenue' => $row['seller_revenue'] ?? $row['gross_sale'],
                'is_cancelled_or_returned' => $row['is_cancelled_or_returned'],
                'gross_sale' => $row['gross_sale'],
                'product_cost' => $row['product_cost'],
                'cost_status' => $row['cost_status'],
                'cost_has_historical_evidence' => $row['cost_has_historical_evidence'],
                'meli_fee' => $row['meli_fee'],
                'meli_fee_is_hypothesis' => $row['meli_fee_is_hypothesis'] ?? false,
                'shipping_fee' => $row['shipping_fee'],
                'shipping_cost_status' => $row['shipping_cost_status'],
                'isr_fee' => $row['isr_fee'],
                'iva_fee' => $row['iva_fee'],
                'taxes_fee' => $row['taxes_fee'],
                'tax_status' => $row['tax_status'],
                'meli_net_received' => $row['meli_net_received'],
                'operating_profit_estimated' => $row['operating_profit_estimated'],
                'net_profit' => $row['net_profit'],
                'is_pending_reconciliation' => $row['is_pending_reconciliation'],
                'commission_original' => $row['commission_original'],
                'commission_bonus' => $row['commission_bonus'],
                'commission_net' => $row['commission_net'],
                'shipping_outbound' => $row['shipping_outbound'],
                'shipping_bonus' => $row['shipping_bonus'],
                'shipping_return_informed' => $row['shipping_return_informed'],
                'shipping_return_reconciled' => $row['shipping_return_reconciled'],
                'tax_iva_original' => $row['tax_iva_original'],
                'tax_iva_refunded' => $row['tax_iva_refunded'],
                'tax_isr_original' => $row['tax_isr_original'],
                'tax_isr_refunded' => $row['tax_isr_refunded'],
                'reconciliation_status' => $row['reconciliation_status'],
                'return_status' => $row['return_status'] ?? 'none',
                'has_cross_month_adjustments' => $row['has_cross_month_adjustments'],
                'unclassified_events_count' => $row['unclassified_events_count'],
                'has_incomplete_source_data' => (bool) ($row['has_incomplete_source_data'] ?? false),
                'has_orphan_bonus_without_original_charge' => (bool) ($row['has_orphan_bonus_without_original_charge'] ?? false),
                'meli_fee_is_exact' => (bool) ($row['meli_fee_is_exact'] ?? false),
                'blocks_definitive_profit' => (bool) ($row['blocks_definitive_profit'] ?? false),
                'is_verified_operating' => (bool) ($row['is_verified_operating'] ?? false),
                'is_commission_eligible' => (bool) ($row['is_commission_eligible'] ?? false),
                'commission_exclusion_reasons' => $row['commission_exclusion_reasons'] ?? [],
                'has_syscom_folio' => filled($row['syscom_order_folio'] ?? null),
                'cancel_detail_code' => $row['cancel_detail_code'] ?? null,
                'is_pack_splitted' => (bool) ($row['is_pack_splitted'] ?? false),
                'split_pack_role' => $row['split_pack_role'] ?? 'none',
                'economic_cancellation_type' => $row['economic_cancellation_type'] ?? null,
                'acquisition_evidence_status' => $row['acquisition_evidence_status'] ?? null,
                'estimated_catalog_cost' => $row['estimated_catalog_cost'] ?? null,
                'incurred_acquisition_cost' => $row['incurred_acquisition_cost'] ?? null,
                'split_pack_possible_duplicate_purchase' => (bool) ($row['split_pack_possible_duplicate_purchase'] ?? false),
                'split_pack_additional_purchase_status' => $row['split_pack_additional_purchase_status'] ?? null,
                'split_pack_cost_difference_cents' => $row['split_pack_cost_difference_cents'] ?? null,
                'consolidated' => $cons ? [
                    'order_id' => $cons['order_id'],
                    'quality_state' => $cons['quality_state'],
                    'pending_reasons' => $cons['pending_reasons'] ?? [],
                    'original_sale_cents' => $cons['original_sale_cents'],
                    'buyer_refund_confirmed_cents' => $cons['buyer_refund_confirmed_cents'],
                    'operating_profit_reconciled_cents' => $cons['operating_profit_reconciled_cents'],
                    'definitive_loss_cents' => $cons['definitive_loss_cents'],
                    'committed_capital_cents' => $cons['committed_capital_cents'],
                    'recoverable_merchandise_asset_cents' => $cons['recoverable_merchandise_asset_cents'],
                    'provider_pending_recoveries_cents' => $cons['provider_pending_recoveries_cents'],
                    'provider_monetary_recoveries_cents' => $cons['provider_monetary_recoveries_cents'],
                    'reconciled_cashflow_cents' => $cons['reconciled_cashflow_cents'],
                ] : null,
            ];
        };

        $meta = $this->forEachProcessedOrderChunk($filters, function (
            Collection $chunkAll,
            Collection $chunkFiltered,
        ) use (&$filteredOrderIds, &$compactFiltered, &$compactSyscom, &$compactLlantas, $compactRow): void {
            foreach ($chunkAll as $row) {
                if ($row['channel'] === 'syscom') {
                    $compactSyscom[] = $compactRow($row);
                } elseif ($row['channel'] === 'llantas') {
                    $compactLlantas[] = $compactRow($row);
                }
            }

            foreach ($chunkFiltered as $row) {
                $filteredOrderIds[] = (int) $row['id'];
                $compactFiltered[] = $compactRow($row);
            }
        });

        $processedOrders = collect($compactFiltered);
        $periodSyscomOrders = collect($compactSyscom);
        $periodLlantasOrders = collect($compactLlantas);
        $startDate = $meta['startDate'];
        $endDate = $meta['endDate'];
        $accountFilter = $meta['accountFilter'];

        $metrics = $this->aggregateMetrics($processedOrders, 10.0, 'operating_profit');
        $metrics['syscom'] = $this->aggregateChannelMetrics($periodSyscomOrders);
        $metrics['llantas'] = $this->aggregateChannelMetrics($periodLlantasOrders);

        $econService = $this->consolidatedEconomics ?? app(OrderConsolidatedEconomicsService::class);
        $metrics['consolidated'] = [
            'all' => $econService->aggregateConsolidated($processedOrders->pluck('consolidated')->filter()->values()),
            'syscom' => $econService->aggregateConsolidated($periodSyscomOrders->pluck('consolidated')->filter()->values()),
            'llantas' => $econService->aggregateConsolidated($periodLlantasOrders->pluck('consolidated')->filter()->values()),
        ];

        $periodService = $this->accountingPeriodSummary ?? app(AccountingPeriodSummaryService::class);
        $accountIdForPeriod = ($accountFilter !== 'all' && ctype_digit($accountFilter)) ? (int) $accountFilter : null;
        $metrics['period_accounting'] = $periodService->summarizePeriod($startDate->format('Y-m'), $accountIdForPeriod);
        $metrics['channel_counts'] = $meta['channelCounts'];

        $metrics['scenarios'] = $this->calculateCommissionScenarios(
            (float) ($metrics['total_net_profit'] ?? 0.0),
            (float) ($metrics['total_sales_net'] ?? 0.0),
            (float) ($metrics['total_operating_profit_estimated'] ?? 0.0)
        );

        $timeline = $this->buildTimeline($processedOrders, $startDate, $endDate);

        return [
            'metrics' => $metrics,
            'timeline' => $timeline,
            'filtered_order_ids' => $filteredOrderIds,
            'meta' => [
                'from' => $startDate->toDateString(),
                'to' => $endDate->toDateString(),
                'period_label' => $meta['periodLabel'],
                'channel' => $meta['channelFilter'],
                'status' => $meta['statusFilter'],
                'account_id' => $accountFilter,
                'search' => $meta['search'],
                'fallback_fee_pct' => $meta['fallbackFeePct'],
            ],
        ];
    }

    /**
     * Recalcula en O(1) únicamente la simulación de comisión referencial sin volver a recorrer órdenes.
     * Soporta las 3 bases: operating_profit (predeterminada), profit (flujo neto) y sales (ventas netas).
     *
     * Reglas PASO 5.8.2:
     * - Sin umbral arbitrario del 50%.
     * - Mientras PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED=false, toda simulación es estrictamente referencial.
     * - Preserva NULL como desconocido (nunca convierte base desconocida en $0.00).
     * - En ventas netas, si existen órdenes sin utilidad operativa calculable, el remanente total es NULL
     *   (desconocido) y se expone por separado el remanente del subconjunto comparable.
     * - No trunca remanentes negativos ni genera comisiones positivas sobre base neta <= 0.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    protected function applyCommissionSimulation(array $metrics, float $commissionPct, string $commissionBase): array
    {
        $normalizedBase = in_array($commissionBase, ['operating_profit', 'profit', 'sales'], true)
            ? $commissionBase
            : 'operating_profit';

        $officialSettlementAuthorized = (bool) config('profitability.official_settlements_enabled', false);
        $totalActiveOrders = (int) ($metrics['delivered_orders_count'] ?? 0);
        $netSalesTotal = (float) ($metrics['total_sales_net'] ?? 0.0);
        $operatingTotal = array_key_exists('total_operating_profit_estimated', $metrics)
            ? ($metrics['total_operating_profit_estimated'] !== null ? (float) $metrics['total_operating_profit_estimated'] : null)
            : null;
        $netProfitTotal = array_key_exists('total_net_profit', $metrics)
            ? ($metrics['total_net_profit'] !== null ? (float) $metrics['total_net_profit'] : null)
            : null;

        $breakdown = is_array($metrics['profit_breakdown'] ?? null) ? $metrics['profit_breakdown'] : [];
        $eligibleInfo = is_array($breakdown['commission_eligible'] ?? null) ? $breakdown['commission_eligible'] : [];
        $econBase = is_array($breakdown['economic_base_breakdown'] ?? null) ? $breakdown['economic_base_breakdown'] : [];

        $hasVerifiedBase = (bool) ($eligibleInfo['has_verified_base'] ?? false);
        $eligibleBaseAmount = array_key_exists('base_amount', $eligibleInfo) && $eligibleInfo['base_amount'] !== null
            ? (float) $eligibleInfo['base_amount']
            : null;
        $eligibleOrdersCount = (int) ($eligibleInfo['orders_count'] ?? 0);
        $periodCompleteness = (string) ($eligibleInfo['period_completeness'] ?? 'none_verified');
        $hasPendingReturnsOrLosses = (bool) ($eligibleInfo['has_pending_returns_or_losses'] ?? false);

        $coverage = is_array($metrics['coverage'] ?? null) ? $metrics['coverage'] : [];
        $opCoverage = is_array($coverage['operating'] ?? null) ? $coverage['operating'] : [];
        $cfCoverage = is_array($coverage['cashflow'] ?? null) ? $coverage['cashflow'] : [];
        $opExcludedCount = (int) ($opCoverage['excluded_count'] ?? 0);
        $opIncludedCount = (int) ($opCoverage['included_count'] ?? 0);
        $opSalesIncluded = (float) ($opCoverage['sales_included'] ?? 0.0);

        $isPartialUniverse = false;
        $totalRemainderIsUnknown = false;
        $comparableSubsetRemainder = null;
        $warning = null;

        if ($normalizedBase === 'operating_profit') {
            if ($hasVerifiedBase && $eligibleBaseAmount !== null) {
                $baseAmount = $eligibleBaseAmount;
                $universeOperatingProfit = $eligibleBaseAmount;
                $universeOrdersCount = $eligibleOrdersCount;
                $isPartialUniverse = $periodCompleteness !== 'complete';
                $baseLabel = $periodCompleteness === 'complete'
                    ? 'Base Económica Neta Verificada (referencial)'
                    : "Base Económica Neta Verificada Parcial ({$eligibleOrdersCount}/{$totalActiveOrders} activas)";

                if ($baseAmount <= 0) {
                    $warning = 'La base económica neta verificada (descontando pérdidas definitivas) es cero o negativa; no corresponde comisión positiva.';
                } elseif ($periodCompleteness !== 'complete') {
                    $warning = $hasPendingReturnsOrLosses
                        ? "Base verificada parcial ({$eligibleOrdersCount} de {$totalActiveOrders} ventas activas) con devoluciones/pérdidas pendientes; solo referencial, no apta para liquidación definitiva."
                        : "Base verificada parcial ({$eligibleOrdersCount} de {$totalActiveOrders} ventas activas); solo referencial, no apta para liquidación definitiva.";
                }
            } elseif ($operatingTotal !== null) {
                $baseAmount = $operatingTotal;
                $universeOperatingProfit = $operatingTotal;
                $universeOrdersCount = $opIncludedCount;
                $isPartialUniverse = $opExcludedCount > 0 || $hasPendingReturnsOrLosses;
                $baseLabel = 'Utilidad Operativa Estimada (sin base verificada · referencial)';
                $warning = 'No existe base económica verificada en el periodo; se muestra simulación referencial sobre utilidad operativa estimada.';
            } else {
                $baseAmount = null;
                $universeOperatingProfit = null;
                $universeOrdersCount = 0;
                $isPartialUniverse = $totalActiveOrders > 0;
                $baseLabel = 'Utilidad Operativa (desconocida)';
                $warning = $totalActiveOrders > 0
                    ? 'Ninguna venta activa cuenta con utilidad operativa calculable; la base y comisión son desconocidas.'
                    : null;
            }

            if ($baseAmount !== null && $universeOperatingProfit !== null) {
                $userCommissionCents = $baseAmount > 0
                    ? (int) round(((int) round($baseAmount * 100)) * ($commissionPct / 100))
                    : 0;
                $userCommission = round($userCommissionCents / 100, 2);
                $companyProfit = round((((int) round($universeOperatingProfit * 100)) - $userCommissionCents) / 100, 2);
                $operatingRemainder = $companyProfit;
                $comparableSubsetRemainder = $companyProfit;
                $shareDenominator = $universeOperatingProfit;
            } else {
                $userCommission = null;
                $companyProfit = null;
                $operatingRemainder = null;
                $comparableSubsetRemainder = null;
                $shareDenominator = null;
            }
        } elseif ($normalizedBase === 'sales') {
            $baseAmount = $netSalesTotal;
            $universeOrdersCount = $totalActiveOrders;
            $baseLabel = 'Ventas Netas Activas';
            $userCommissionCents = $baseAmount > 0
                ? (int) round(((int) round($baseAmount * 100)) * ($commissionPct / 100))
                : 0;
            $userCommission = round($userCommissionCents / 100, 2);

            if ($totalActiveOrders === 0) {
                $companyProfit = 0.0;
                $operatingRemainder = 0.0;
                $comparableSubsetRemainder = 0.0;
                $shareDenominator = 0.0;
            } elseif ($opExcludedCount === 0 && $operatingTotal !== null) {
                // Mismo universo exacto (100% de ventas activas tienen utilidad operativa calculable)
                $companyProfit = round((((int) round($operatingTotal * 100)) - $userCommissionCents) / 100, 2);
                $operatingRemainder = $companyProfit;
                $comparableSubsetRemainder = $companyProfit;
                $shareDenominator = $operatingTotal;
                if ($companyProfit < 0) {
                    $warning = 'La comisión simulada sobre ventas netas supera la utilidad operativa del periodo (remanente negativo).';
                }
            } else {
                // P0-03: La comisión abarca todas las ventas activas, pero faltan órdenes con utilidad calculable.
                // NO presentar un remanente parcial como si fuera el remanente total del periodo.
                $isPartialUniverse = true;
                $totalRemainderIsUnknown = true;
                $companyProfit = null;
                $operatingRemainder = null;
                $shareDenominator = null;

                if ($operatingTotal !== null && $opIncludedCount > 0) {
                    $subsetCommCents = $opSalesIncluded > 0
                        ? (int) round(((int) round($opSalesIncluded * 100)) * ($commissionPct / 100))
                        : 0;
                    $comparableSubsetRemainder = round((((int) round($operatingTotal * 100)) - $subsetCommCents) / 100, 2);
                    $warning = "La comisión abarca las {$totalActiveOrders} ventas activas, pero solo {$opIncludedCount} tienen utilidad operativa calculable. El remanente total del periodo es desconocido (remanente del subconjunto comparable: \$".number_format($comparableSubsetRemainder, 2).').';
                } else {
                    $comparableSubsetRemainder = null;
                    $warning = "La comisión abarca las {$totalActiveOrders} ventas activas, pero ninguna tiene utilidad operativa calculable. El remanente total del periodo es desconocido.";
                }
            }
        } else {
            // 'profit' -> Flujo Neto Estimado (únicamente subconjunto con información fiscal suficiente)
            $cfIncluded = (int) ($cfCoverage['included_count'] ?? 0);
            $cfOperatingSubset = array_key_exists('operating_profit_subset', $cfCoverage) && $cfCoverage['operating_profit_subset'] !== null
                ? (float) $cfCoverage['operating_profit_subset']
                : null;
            $isPartialUniverse = (bool) ($cfCoverage['is_partial'] ?? false);
            $universeOrdersCount = $cfIncluded;

            if ($netProfitTotal === null) {
                $baseAmount = null;
                $userCommission = null;
                $companyProfit = null;
                $operatingRemainder = null;
                $comparableSubsetRemainder = null;
                $shareDenominator = null;
                $baseLabel = 'Flujo Neto Estimado (sin pedidos con información fiscal)';
                $warning = $totalActiveOrders > 0
                    ? "Ninguna de las {$totalActiveOrders} ventas activas cuenta con información fiscal disponible; el flujo neto y la comisión son desconocidos."
                    : null;
            } else {
                $baseAmount = $netProfitTotal;
                $baseLabel = $isPartialUniverse
                    ? "Flujo Neto Estimado (subconjunto fiscal: {$cfIncluded}/{$totalActiveOrders} pedidos)"
                    : 'Flujo Neto Estimado (sin conciliar)';
                $userCommissionCents = $baseAmount > 0
                    ? (int) round(((int) round($baseAmount * 100)) * ($commissionPct / 100))
                    : 0;
                $userCommission = round($userCommissionCents / 100, 2);
                $companyProfit = round((((int) round($netProfitTotal * 100)) - $userCommissionCents) / 100, 2);
                $operatingRemainder = $cfOperatingSubset !== null
                    ? round((((int) round($cfOperatingSubset * 100)) - $userCommissionCents) / 100, 2)
                    : null;
                $comparableSubsetRemainder = $companyProfit;
                $shareDenominator = $netProfitTotal;

                if ($isPartialUniverse) {
                    $warning = "El flujo neto cubre únicamente {$cfIncluded} de {$totalActiveOrders} ventas activas con información fiscal disponible. No representa el flujo total mensual.";
                }
            }
        }

        // Mientras los cierres oficiales estén deshabilitados, TODA simulación es estrictamente referencial.
        $isReferentialOnly = ! $officialSettlementAuthorized || $periodCompleteness !== 'complete';

        $companySharePct = ($companyProfit !== null && $shareDenominator !== null)
            ? ($shareDenominator > 0 ? round(($companyProfit / $shareDenominator) * 100, 2) : ($companyProfit < 0 ? 0.0 : 100.0))
            : null;

        $metrics['commission'] = [
            'rate_pct' => $commissionPct,
            'base' => $normalizedBase,
            'base_label' => $baseLabel,
            'base_amount' => $baseAmount !== null ? round($baseAmount, 2) : null,
            'user_amount' => $userCommission,
            'company_amount' => $companyProfit,
            'operating_remainder_amount' => $operatingRemainder,
            'comparable_subset_remainder' => $comparableSubsetRemainder,
            'total_remainder_is_unknown' => $totalRemainderIsUnknown,
            'company_share_pct' => $companySharePct,
            'is_referential_only' => $isReferentialOnly,
            'official_settlement_authorized' => $officialSettlementAuthorized,
            'is_partial_universe' => $isPartialUniverse,
            'period_completeness' => $periodCompleteness,
            'universe_orders_count' => $universeOrdersCount,
            'universe_total_active_count' => $totalActiveOrders,
            'operating_detail' => [
                'estimated_operating_profit' => $operatingTotal,
                'verified_operating_profit' => $breakdown['operating_profit_verified']['amount'] ?? null,
                'net_verified_economic_base' => $econBase['net_verified_economic_base'] ?? null,
                'orders_coverage_pct' => $eligibleInfo['orders_coverage_pct'] ?? null,
                'sales_coverage_pct' => $eligibleInfo['sales_coverage_pct'] ?? null,
            ],
            'warning' => $warning,
        ];

        return $metrics;
    }

    /**
     * Hidrata y calcula rentabilidad únicamente para un subconjunto puntual de IDs (p. ej. 30 filas de una página),
     * preservando exactamente el orden de $orderIds.
     *
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    protected function processOrdersByIds(array $orderIds, float $fallbackFeePct = 15.0): array
    {
        if ($orderIds === []) {
            return [];
        }

        $this->resetRuntimeCaches();
        $selectCols = $this->resolveSelectColumnsForMeliOrders();

        $orders = MeliOrder::query()
            ->select($selectCols)
            ->with([
                'items:id,meli_order_id,item_id,sku,title,quantity,unit_price',
                'claims:id,meli_order_id,type,stage,status',
            ])
            ->whereIn('id', $orderIds)
            ->get()
            ->keyBy('id');

        $orderedModels = collect();
        foreach ($orderIds as $id) {
            $model = $orders->get($id);
            if ($model !== null) {
                $orderedModels->push($model);
            }
        }

        if ($orderedModels->isEmpty()) {
            return [];
        }

        if ($this->consolidatedEconomics === null) {
            $this->consolidatedEconomics = app(OrderConsolidatedEconomicsService::class);
        }

        $this->preloadRelationsForOrders($orderedModels);
        $this->consolidatedEconomics->preloadForOrders(
            $orderedModels->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
        );

        $rows = [];
        foreach ($orderedModels as $order) {
            try {
                $rows[] = $this->calculateOrderProfitability($order, $fallbackFeePct);
            } catch (\Throwable $e) {
                Log::warning("Error calculando rentabilidad para orden #{$order->order_id}: ".$e->getMessage());
                $rows[] = $this->fallbackOrderProfitability($order, $fallbackFeePct);
            }
        }

        $this->preloadedData = [];
        $this->orderChannelCache = [];

        return $rows;
    }

    /**
     * Consulta y procesa órdenes en lotes acotados (Hallazgo H5) para evitar cargar miles de modelos
     * Eloquent con payloads JSON simultáneamente en memoria. Estrictamente READ-ONLY.
     *
     * @param  array<string, mixed>  $filters
     * @param  callable(Collection<int, array<string, mixed>>, Collection<int, array<string, mixed>>): void  $callback
     * @return array<string, mixed>
     */
    public function forEachProcessedOrderChunk(array $filters, callable $callback, int $chunkSize = 250): array
    {
        $this->resetRuntimeCaches();

        [$startDate, $endDate, $periodLabel] = $this->resolveDateRange($filters);
        $channelFilter = trim((string) ($filters['channel'] ?? 'all'));
        $statusFilter = trim((string) ($filters['status'] ?? 'all'));
        $accountFilter = $this->normalizeAccountFilter($filters['account_id'] ?? 'all');
        $search = trim((string) ($filters['search'] ?? ''));
        $commissionPct = max(0, (float) ($filters['commission_pct'] ?? 10.0));
        $commissionBase = in_array($filters['commission_base'] ?? '', ['profit', 'sales'], true)
            ? $filters['commission_base']
            : 'profit';
        $fallbackFeePct = max(0, (float) ($filters['fallback_fee_pct'] ?? 15.0));

        $existingCols = $this->getMeliOrderColumnsCached();
        $selectCols = $this->resolveSelectColumnsForMeliOrders();

        $query = MeliOrder::query()
            ->select($selectCols)
            ->with([
                'items:id,meli_order_id,item_id,sku,title,quantity,unit_price',
                'claims:id,meli_order_id,type,stage,status',
            ])
            ->whereBetween('created_at', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()]);

        $accessibleIds = is_array($filters['_accessible_account_ids'] ?? null)
            ? array_values(array_map('intval', $filters['_accessible_account_ids']))
            : null;
        if ($accessibleIds !== null && (empty($existingCols) || isset($existingCols['meli_account_id']))) {
            if ($accessibleIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('meli_account_id', $accessibleIds);
            }
        }

        if ($accountFilter !== 'all' && ctype_digit($accountFilter) && (empty($existingCols) || isset($existingCols['meli_account_id']))) {
            $query->where('meli_account_id', (int) $accountFilter);
        }

        if ($search !== '') {
            $query->where(function (Builder $q) use ($search, $existingCols) {
                $q->where('order_id', 'like', "%{$search}%")
                    ->orWhere('syscom_order_folio', 'like', "%{$search}%");

                foreach (['pack_id', 'display_id', 'shipping_id'] as $optCol) {
                    if (empty($existingCols) || isset($existingCols[$optCol])) {
                        $q->orWhere($optCol, 'like', "%{$search}%");
                    }
                }

                if (empty($existingCols) || isset($existingCols['raw'])) {
                    $q->orWhere('raw', 'like', "%{$search}%");
                }

                $q->orWhereHas('items', function (Builder $itemQuery) use ($search) {
                    $itemQuery->where('sku', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('item_id', 'like', "%{$search}%");
                });
            });
        }

        if ($this->consolidatedEconomics === null) {
            $this->consolidatedEconomics = app(OrderConsolidatedEconomicsService::class);
        }

        $channelCounts = [
            'all' => 0,
            'syscom' => 0,
            'llantas' => 0,
            'otro' => 0,
            'todo' => 0,
        ];

        $batchSize = max(50, $chunkSize);
        $lastCreatedAt = null;
        $lastId = null;

        while (true) {
            $chunkQuery = clone $query;
            if ($lastCreatedAt !== null && $lastId !== null) {
                $chunkQuery->where(function (Builder $q) use ($lastCreatedAt, $lastId): void {
                    $q->where('created_at', '<', $lastCreatedAt)
                        ->orWhere(function (Builder $q2) use ($lastCreatedAt, $lastId): void {
                            $q2->where('created_at', '=', $lastCreatedAt)
                                ->where('id', '<', $lastId);
                        });
                });
            }

            $chunk = $chunkQuery
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($batchSize)
                ->get();

            if ($chunk->isEmpty()) {
                break;
            }

            $lastOrder = $chunk->last();
            $lastCreatedAt = $lastOrder?->getRawOriginal('created_at');
            $lastId = $lastOrder ? (int) $lastOrder->id : null;

            $this->preloadRelationsForOrders($chunk);
            $this->consolidatedEconomics->preloadForOrders(
                $chunk->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
            );

            $chunkProcessed = $chunk->map(function (MeliOrder $order) use ($fallbackFeePct): array {
                try {
                    return $this->calculateOrderProfitability($order, $fallbackFeePct);
                } catch (\Throwable $e) {
                    Log::warning("Error calculando rentabilidad para orden #{$order->order_id}: ".$e->getMessage());

                    return $this->fallbackOrderProfitability($order, $fallbackFeePct);
                }
            });

            $syscomChunk = $chunkProcessed->filter(fn (array $o) => $o['channel'] === 'syscom');
            $llantasChunk = $chunkProcessed->filter(fn (array $o) => $o['channel'] === 'llantas');
            $bothChunk = $chunkProcessed->filter(fn (array $o) => in_array($o['channel'], ['syscom', 'llantas'], true));
            $otrosChunk = $chunkProcessed->filter(fn (array $o) => $o['channel'] === 'otro');

            $channelCounts['syscom'] += $syscomChunk->count();
            $channelCounts['llantas'] += $llantasChunk->count();
            $channelCounts['all'] += $bothChunk->count();
            $channelCounts['otro'] += $otrosChunk->count();
            $channelCounts['todo'] += $chunkProcessed->count();

            $filtered = match ($channelFilter) {
                'syscom' => $syscomChunk,
                'llantas' => $llantasChunk,
                'otro' => $otrosChunk,
                'todo' => $chunkProcessed,
                default => $bothChunk,
            };

            if ($statusFilter === 'ok') {
                $filtered = $filtered->filter(fn (array $o) => ! $o['is_cancelled_or_returned']);
            } elseif ($statusFilter === 'cancelled_returned') {
                $filtered = $filtered->filter(fn (array $o) => $o['is_cancelled_or_returned']);
            }

            $callback($chunkProcessed->values(), $filtered->values());

            // Liberar cachés del lote actual antes del siguiente chunk para acotar memoria pico
            $this->preloadedData = [];
            $this->orderChannelCache = [];

            if ($chunk->count() < $batchSize || $lastCreatedAt === null || $lastId === null) {
                break;
            }
        }

        return [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'periodLabel' => $periodLabel,
            'channelFilter' => $channelFilter,
            'statusFilter' => $statusFilter,
            'accountFilter' => $accountFilter,
            'search' => $search,
            'commissionPct' => $commissionPct,
            'commissionBase' => $commissionBase,
            'fallbackFeePct' => $fallbackFeePct,
            'channelCounts' => $channelCounts,
        ];
    }

    /**
     * Consulta y procesa todas las órdenes que coinciden con los filtros (sin paginar),
     * ejecutando la lectura por lotes para mantener memoria acotada.
     * Estrictamente de solo lectura: NO ejecuta HTTP externo ni escrituras en BD.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getProcessedOrders(array $filters = []): array
    {
        $filteredAll = [];
        $syscomAll = [];
        $llantasAll = [];

        $meta = $this->forEachProcessedOrderChunk($filters, function (
            Collection $chunkAll,
            Collection $chunkFiltered,
        ) use (&$filteredAll, &$syscomAll, &$llantasAll): void {
            foreach ($chunkAll as $row) {
                if ($row['channel'] === 'syscom') {
                    $syscomAll[] = $row;
                } elseif ($row['channel'] === 'llantas') {
                    $llantasAll[] = $row;
                }
            }
            foreach ($chunkFiltered as $row) {
                $filteredAll[] = $row;
            }
        });

        return array_merge($meta, [
            'orders' => collect($filteredAll),
            'periodSyscomOrders' => collect($syscomAll),
            'periodLlantasOrders' => collect($llantasAll),
        ]);
    }

    /**
     * Calcula los datos financieros estimados de una orden de Mercado Libre.
     * Estrictamente de solo lectura (sin llamadas HTTP externas ni escrituras en BD).
     *
     * @return array<string, mixed>
     */
    public function calculateOrderProfitability(MeliOrder $order, float $fallbackFeePct = 15.0): array
    {
        if (! $order->relationLoaded('items')) {
            $order->load('items:id,meli_order_id,item_id,sku,title,quantity,unit_price');
        }
        if (! $order->relationLoaded('claims')) {
            $order->load('claims:id,meli_order_id,type,stage,status');
        }

        $channel = $this->resolveOrderChannel($order);
        $isCancelledOrReturned = $this->isCancelledOrReturned($order);

        // 1. Venta Bruta / Ingreso del vendedor y clasificación de modalidad (Convencional vs REVENTA vs Pendiente)
        $raw = is_array($order->raw) ? $order->raw : [];
        $grossSale = $this->resolveOrderGrossSale($order);
        $reconciliation = $this->resolveFinancialReconciliation($order);

        $classifier = $this->modalityClassifier ??= new MeliSaleModalityClassifier();
        $localPubMeta = $this->resolvePreloadedPublicationMetaForOrder($order);
        $modalityInfo = $classifier->classify($order, $reconciliation, $grossSale, $localPubMeta);
        $saleModality = $modalityInfo['modality'];
        $isReventa = $saleModality === MeliSaleModalityClassifier::MODALITY_REVENTA;
        $isPendingClassification = $saleModality === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION;

        // 2. Cargo por venta (sale_fee) de Mercado Libre — diferenciando fuente exacta vs hipótesis 15% vs REVENTA
        $meliFee = 0.0;
        $rawItems = data_get($raw, 'order_items', []);
        $exactFeeFound = false;
        $meliFeeSource = 'unknown';

        if ($isReventa) {
            // En REVENTA el importe del vendedor ya viene neto de la comisión a cargo de ML:
            // JAMÁS aplicar hipótesis del 15%. Solo se descontarán cargos adicionales reales de Billing.
            $meliFee = 0.0;
            $exactFeeFound = false;
            $meliFeeSource = 'reventa_included';
        } elseif ($isPendingClassification) {
            // Modalidad ambigua: no inventar hipótesis del 15% ni asumir $0 confirmado.
            $meliFee = 0.0;
            $exactFeeFound = false;
            $meliFeeSource = 'pending_classification';
        } else {
            if (is_array($rawItems) && ! empty($rawItems)) {
                foreach ($rawItems as $rItem) {
                    $fee = data_get($rItem, 'sale_fee');
                    if (is_numeric($fee) && (float) $fee > 0) {
                        $itemQty = max(1, (int) (data_get($rItem, 'quantity') ?? 1));
                        $meliFee += round(((float) $fee) * $itemQty, 2);
                        $exactFeeFound = true;
                        $meliFeeSource = 'order_sale_fee';
                    }
                }
            }

            if (! $exactFeeFound) {
                $payments = data_get($raw, 'payments', []);
                if (is_array($payments)) {
                    foreach ($payments as $p) {
                        $mpFee = data_get($p, 'marketplace_fee');
                        if (is_numeric($mpFee) && (float) $mpFee > 0) {
                            $meliFee += round((float) $mpFee, 2);
                            $exactFeeFound = true;
                            $meliFeeSource = 'order_sale_fee';
                        }
                    }
                }
            }

            if (! $exactFeeFound && $grossSale > 0) {
                $meliFee = round($grossSale * ($fallbackFeePct / 100), 2);
                $meliFeeSource = 'hypothesis_15pct';
            }
        }
        $meliFee = round($meliFee, 2);
        $meliFeePct = $grossSale > 0 ? round(($meliFee / $grossSale) * 100, 2) : 0.0;

        // 3. Costo de envío a cargo del vendedor (sin HTTP externo; soporta packs con shipping_id compartido)
        if ($isReventa) {
            // En REVENTA el envío corre a cargo de ML salvo cargo autoritativo real en Billing (CXD).
            $shippingFee = 0.0;
            $shippingStatus = 'reventa_ml_borne';
            $shippingTotalShipmentCost = 0.0;
            $shippingSharedCount = 1;
            $shippingIsProrated = false;
        } elseif ($isPendingClassification) {
            $shippingFee = null;
            $shippingStatus = 'pending_classification';
            $shippingTotalShipmentCost = null;
            $shippingSharedCount = 1;
            $shippingIsProrated = false;
        } else {
            $shippingResolution = $this->resolveSellerShippingFeeDetail($order, $grossSale);
            $shippingFee = $shippingResolution['amount']; // ?float
            $shippingStatus = $shippingResolution['status']; // confirmed_api | confirmed_payload | confirmed_zero | estimated | unknown
            $shippingTotalShipmentCost = $shippingResolution['shipment_total'];
            $shippingSharedCount = $shippingResolution['shared_orders_count'];
            $shippingIsProrated = $shippingResolution['is_prorated'];
        }

        // 4. Retenciones fiscales (prioriza datos reales documentados -> perfil fiscal SOLO en convencional -> pendiente en REVENTA)
        $taxes = $this->resolveOrderTaxes($order, $grossSale, $saleModality);
        $isrFee = $taxes['isr_fee']; // ?float
        $ivaFee = $taxes['iva_fee']; // ?float
        $taxesFee = $taxes['taxes_fee']; // ?float
        $taxStatus = $taxes['status']; // real | estimated_profile | confirmed_zero_profile | reventa_pending_tax_evidence | pending_classification | unknown
        $taxSource = $taxes['source'];

        // 5. Costo de adquisición (sin inferir desconocidos como reales; corrige par=2, juego4=4 y MLM)
        $costResolution = $this->resolveOrderCostDetail($order, $channel);
        $productCost = $costResolution['amount']; // ?float
        $costStatus = $costResolution['status']; // confirmed | estimated | unknown
        $costSource = $costResolution['source'];
        $costObservedAt = $costResolution['observed_at'] ?? null;
        $costHasHistoricalEvidence = $costResolution['has_historical_evidence'];
        $physicalUnits = $costResolution['physical_units'];

        // 5.1 PASO 5.10.4 — Paquetes divididos (pack_splitted) y cancelaciones sin compra confirmada
        $splitSvc = $this->splitPackService ??= new SplitPackReconciliationService();
        $cancelDetailCode = $splitSvc->extractCancelDetailCode($order);
        $isPackSplitted = $cancelDetailCode === SplitPackReconciliationService::CANCEL_CODE_PACK_SPLITTED;
        $splitPackMap = $this->resolveApprovedSplitPackLinkMap();
        $orderAccountKey = ((int) ($order->meli_account_id ?? 0)).':'.trim((string) $order->order_id);
        $linkedOriginalInfo = $splitPackMap['linked_originals'][$orderAccountKey] ?? null;
        $linkedSuccessorInfo = $splitPackMap['linked_successors'][$orderAccountKey] ?? null;

        $splitPackRole = match (true) {
            $isPackSplitted && $linkedOriginalInfo !== null => 'original_linked',
            $isPackSplitted => 'original_pending_link',
            ! $isCancelledOrReturned && $linkedSuccessorInfo !== null => 'successor_linked',
            $isCancelledOrReturned && $linkedSuccessorInfo !== null => 'successor_linked_with_return',
            default => 'none',
        };

        $splitPackPossibleDuplicatePurchase = false;
        $splitPackAdditionalPurchaseStatus = null;
        $splitPackAdditionalPurchaseReference = null;
        $splitPackCostDifferenceCents = null;
        $splitPackLocalRegisteredCost = null;
        $splitPackInvoiceVerified = null;
        $splitPackBlocksCommission = false;
        $splitPackExclusionReasons = [];

        if (in_array($splitPackRole, ['successor_linked', 'successor_linked_with_return'], true) && is_array($linkedSuccessorInfo)) {
            $allocatedCents = (int) $linkedSuccessorInfo['allocated_cost_cents'];
            $localRegCents = $linkedSuccessorInfo['local_registered_cost_cents'];
            $splitPackLocalRegisteredCost = $localRegCents !== null ? round($localRegCents / 100, 2) : null;
            $splitPackCostDifferenceCents = $linkedSuccessorInfo['cost_difference_cents'];
            $splitPackPossibleDuplicatePurchase = (bool) ($linkedSuccessorInfo['possible_duplicate_purchase'] ?? false);
            $splitPackAdditionalPurchaseStatus = $linkedSuccessorInfo['additional_purchase_status'] ?? SplitPackReconciliationService::ADDITIONAL_PURCHASE_PENDING;
            $splitPackAdditionalPurchaseReference = $linkedSuccessorInfo['additional_purchase_reference'] ?? null;
            $splitPackInvoiceVerified = (bool) ($linkedSuccessorInfo['invoice_verified'] ?? false);
            $isAdditionalPurchaseConfirmed = (bool) ($linkedSuccessorInfo['additional_purchase_confirmed'] ?? false);

            if ($isAdditionalPurchaseConfirmed && $localRegCents !== null) {
                // P1-02: Hubo compra adicional real -> conservar su costo propio y mantener tratamiento económico pendiente
                $productCost = round($localRegCents / 100, 2);
                $costStatus = 'estimated';
                $costSource = 'split_pack_additional_purchase_confirmed_pending';
                $costHasHistoricalEvidence = false;
                $splitPackBlocksCommission = true;
                $splitPackExclusionReasons[] = 'split_pack_additional_purchase_pending_resolution';
            } else {
                // Reconciliar exclusivamente el costo histórico original distribuido en centavos exactos
                $productCost = round($allocatedCents / 100, 2);
                $costStatus = $splitPackInvoiceVerified ? 'confirmed' : 'estimated';
                $costSource = $splitPackInvoiceVerified
                    ? 'split_pack_allocated_verified'
                    : 'split_pack_allocated_pending_invoice';
                $costHasHistoricalEvidence = $splitPackInvoiceVerified;
            }

            if (! $splitPackInvoiceVerified) {
                $splitPackBlocksCommission = true;
                $splitPackExclusionReasons[] = 'split_pack_invoice_pending_verification';
            }
            if ($splitPackAdditionalPurchaseStatus === SplitPackReconciliationService::ADDITIONAL_PURCHASE_PENDING) {
                $splitPackBlocksCommission = true;
                $splitPackExclusionReasons[] = 'split_pack_duplicate_purchase_pending_verification';
            }
        }

        // Separar costo estimado de catálogo vs costo efectivamente incurrido en cancelaciones sin compra automática
        $hasNoAutomaticPurchaseEvidence = $isCancelledOrReturned
            && ! $isPackSplitted
            && $splitSvc->hasNoAutomaticPurchaseEvidence($order, $channel);
        $estimatedCatalogCost = $costStatus === 'estimated' ? $productCost : null;
        $incurredAcquisitionCost = ($costStatus === 'confirmed' && $costHasHistoricalEvidence) ? $productCost : null;
        $acquisitionEvidenceStatus = match (true) {
            $splitPackRole === 'original_linked' => 'transferred_to_split_pack_successors',
            $splitPackRole === 'original_pending_link' => 'split_pack_pending_link',
            $hasNoAutomaticPurchaseEvidence => 'no_automatic_purchase_evidence',
            $costStatus === 'confirmed' && $costHasHistoricalEvidence => 'confirmed_historical_purchase',
            $costStatus === 'estimated' => 'catalog_estimate_only',
            default => 'unknown',
        };
        if ($hasNoAutomaticPurchaseEvidence) {
            // No asumir costo incurrido $0 ni pérdida confirmada; separar referencia de catálogo de costo real desconocido
            $incurredAcquisitionCost = null;
        }

        // 5.5 Conciliación financiera del ledger local (estrictamente solo lectura)
        $centsToMxn = static fn (?int $cents): ?float => $cents !== null ? round($cents / 100, 2) : null;

        $commissionOriginal = $centsToMxn($reconciliation?->commission_original_cents);
        $commissionBonus = $centsToMxn($reconciliation?->commission_bonus_cents);
        $commissionNet = $centsToMxn($reconciliation?->commission_net_cents);

        $shippingOutbound = $centsToMxn($reconciliation?->shipping_outbound_cents);
        $shippingBonus = $centsToMxn($reconciliation?->shipping_bonus_cents);
        $shippingReturnInformed = $centsToMxn($reconciliation?->shipping_return_informed_cents);
        $shippingReturnReconciled = $centsToMxn($reconciliation?->shipping_return_reconciled_cents);

        $taxIvaOriginal = $centsToMxn($reconciliation?->tax_iva_original_cents);
        $taxIvaRefunded = $centsToMxn($reconciliation?->tax_iva_refunded_cents);
        $taxIsrOriginal = $centsToMxn($reconciliation?->tax_isr_original_cents);
        $taxIsrRefunded = $centsToMxn($reconciliation?->tax_isr_refunded_cents);

        $returnStatus = $reconciliation?->return_status ?? ($isCancelledOrReturned ? 'order_cancelled_pending_evidence' : 'none');
        $moneyStatus = $reconciliation?->money_status;
        $reconciliationStatus = $reconciliation?->reconciliation_status ?? 'pending';
        $hasCrossMonthAdjustments = (bool) ($reconciliation?->has_cross_month_adjustments ?? false);
        $unclassifiedEventsCount = (int) ($reconciliation?->unclassified_events_count ?? 0);
        $hasIncompleteSourceData = (bool) ($reconciliation?->has_incomplete_source_data ?? false);
        $reconciliationMeta = is_array($reconciliation?->summary_meta) ? $reconciliation->summary_meta : [];
        $shippingOutboundSource = $reconciliationMeta['shipping_outbound_source'] ?? null;

        // Priorizar ledger autoritativo de Billing sin doble conteo con shipments/{id}/costs
        if ($commissionNet !== null) {
            $meliFee = $commissionNet;
            $meliFeePct = $grossSale > 0 ? round(($meliFee / $grossSale) * 100, 2) : 0.0;
            $exactFeeFound = true;
            $meliFeeSource = ($isReventa && $commissionNet == 0.0) ? 'reventa_included_confirmed' : 'ml_billing';
        }

        $meliFeeIsHypothesis = ($meliFeeSource === 'hypothesis_15pct');
        $meliFeeLabel = match ($meliFeeSource) {
            'ml_billing' => 'Billing ML',
            'reventa_included_confirmed' => 'Incluida en REVENTA (Billing confirmado)',
            'reventa_included' => 'Incluida en neto REVENTA (a cargo de ML)',
            'order_sale_fee' => 'sale_fee informado',
            'documented_rule' => 'Regla estimada documentada',
            'hypothesis_15pct' => 'Hipótesis '.round($fallbackFeePct, 2).'% (sin evidencia ML)',
            'pending_classification' => 'Pendiente clasificación de modalidad',
            default => 'Comisión desconocida',
        };

        if ($shippingOutboundSource === 'ml_billing_cxd_authoritative' && $shippingOutbound !== null) {
            $shippingFee = round($shippingOutbound - ($shippingBonus ?? 0.0), 2);
            $shippingStatus = 'confirmed_billing';
            $shippingTotalShipmentCost = $shippingOutbound;
            $shippingIsProrated = false;
        } elseif ($shippingOutboundSource === 'reventa_ml_borne_confirmed' && $isReventa) {
            $shippingFee = 0.0;
            $shippingStatus = 'reventa_ml_borne_confirmed';
            $shippingTotalShipmentCost = 0.0;
            $shippingIsProrated = false;
        } elseif ($shippingOutboundSource === 'ml_shipment_costs_informative' && $shippingOutbound !== null && $shippingStatus === 'unknown' && ! $isReventa && ! $isPendingClassification) {
            $sidForProrate = trim((string) ($order->shipping_id ?: data_get($raw, 'shipping.id') ?: ''));
            $sharedOrders = $this->sharedOrdersForShippingId($sidForProrate);
            $sharedCount = count($sharedOrders);
            if ($sharedCount > 1 && $shippingOutbound > 0) {
                $shippingFee = $this->allocateSharedShipmentCost($shippingOutbound, $sharedOrders, (string) $order->order_id);
                $shippingIsProrated = true;
            } else {
                $shippingFee = $shippingOutbound;
                $shippingIsProrated = false;
            }
            $shippingStatus = $shippingOutbound > 0 ? 'confirmed_api' : 'confirmed_zero';
            $shippingTotalShipmentCost = $shippingOutbound;
            $shippingSharedCount = max(1, $sharedCount);
        }

        if ($taxIvaOriginal !== null || $taxIsrOriginal !== null) {
            $ivaFee = round(($taxIvaOriginal ?? 0.0) - ($taxIvaRefunded ?? 0.0), 2);
            $isrFee = round(($taxIsrOriginal ?? 0.0) - ($taxIsrRefunded ?? 0.0), 2);
            $taxesFee = round($ivaFee + $isrFee, 2);
            $taxStatus = 'real';
            $taxSource = 'ml_billing_ledger';
        }

        // 6. Separar flujo de efectivo (después de retenciones) vs utilidad económica operativa (antes de retenciones acreditables)
        $meliNetReceived = null;
        $meliNetReceivedPct = null;
        $operatingProfitEstimated = null;
        $operatingMarginPct = null;
        $netProfit = null;
        $profitMarginPct = null;
        $totalDeductions = null;
        $netSale = 0.0;
        $returnFinancialStatus = null;

        $hasOrphanBonusWithoutOriginal = (bool) ($reconciliationMeta['has_orphan_bonus_without_original_charge'] ?? false)
            || ($commissionNet !== null && $commissionNet < 0 && ($commissionOriginal === null || $commissionOriginal <= 0.0))
            || ($shippingBonus !== null && $shippingBonus > 0.0 && ($shippingOutbound === null || $shippingOutbound <= 0.0));

        $blocksDefinitiveProfit = $isCancelledOrReturned
            || $isPendingClassification
            || $hasOrphanBonusWithoutOriginal
            || in_array($reconciliationStatus, ['disputed', 'return_pending_physical', 'unclassified_events'], true);

        if ($blocksDefinitiveProfit) {
            // Nunca presentar una devolución/cancelación/disputa/evento no clasificado/bonificación huérfana/modalidad ambigua como utilidad confirmada.
            $netSale = $isCancelledOrReturned ? 0.0 : $grossSale;
            $returnFinancialStatus = $isCancelledOrReturned || $hasOrphanBonusWithoutOriginal || in_array($reconciliationStatus, ['disputed', 'return_pending_physical'], true)
                ? 'pending_reconciliation'
                : ($isPendingClassification ? 'pending_classification' : null);
        } else {
            $netSale = $grossSale;

            $grossCents = (int) round($grossSale * 100);
            $meliFeeCents = (int) round($meliFee * 100);

            if ($shippingFee !== null && $productCost !== null) {
                $shipCents = (int) round($shippingFee * 100);
                $costCents = (int) round($productCost * 100);
                $opCents = $grossCents - $meliFeeCents - $shipCents - $costCents;
                $operatingProfitEstimated = round($opCents / 100, 2);
                $operatingMarginPct = $grossSale > 0 ? round(($operatingProfitEstimated / $grossSale) * 100, 2) : 0.0;
            }

            if ($shippingFee !== null && $taxesFee !== null) {
                $shipCents = (int) round($shippingFee * 100);
                $taxCents = (int) round($taxesFee * 100);
                $meliNetCents = $grossCents - $meliFeeCents - $shipCents - $taxCents;
                $meliNetReceived = round($meliNetCents / 100, 2);
                $meliNetReceivedPct = $grossSale > 0 ? round(($meliNetReceived / $grossSale) * 100, 2) : 0.0;
            }

            if ($meliNetReceived !== null && $productCost !== null) {
                $meliNetCents = (int) round($meliNetReceived * 100);
                $costCents = (int) round($productCost * 100);
                $netProfit = round(($meliNetCents - $costCents) / 100, 2);
                $profitMarginPct = $grossSale > 0 ? round(($netProfit / $grossSale) * 100, 2) : 0.0;
                $totalDeductions = round((((int) round($meliFee * 100)) + ((int) round($shippingFee * 100)) + ((int) round($taxesFee * 100)) + $costCents) / 100, 2);
            }
        }

        $isPendingReconciliation = $blocksDefinitiveProfit
            || $costStatus !== 'confirmed'
            || ! $costHasHistoricalEvidence
            || in_array($shippingStatus, ['estimated', 'unknown', 'reventa_ml_borne', 'pending_classification'], true)
            || $taxStatus !== 'real'
            || ! $exactFeeFound
            || $unclassifiedEventsCount > 0
            || $hasIncompleteSourceData;

        // P0-04: Validación estricta de utilidad verificada vs estimada y elegibilidad de comisiones
        // (platform_reconciled por sí solo NO basta; se validan todos los criterios operativos y de evidencia).
        $hasConfirmedShipping = in_array($shippingStatus, ['confirmed_billing', 'confirmed_api', 'confirmed_payload', 'confirmed_zero', 'reventa_ml_borne_confirmed'], true);
        $hasRealCommission = $exactFeeFound && ! $meliFeeIsHypothesis && ! $hasOrphanBonusWithoutOriginal;
        $hasConfirmedHistoricalCost = $costStatus === 'confirmed' && $costHasHistoricalEvidence && $productCost !== null;
        $hasNoOpenReturn = ! $isCancelledOrReturned && in_array($returnStatus, ['none', 'return_cancelled', 'claim_closed_no_return'], true);

        $commissionExclusionReasons = [];
        if ($isCancelledOrReturned) {
            $commissionExclusionReasons[] = 'cancelled_or_returned';
        }
        if ($isPendingClassification) {
            $commissionExclusionReasons[] = 'pending_modality_classification';
        }
        if ($hasOrphanBonusWithoutOriginal) {
            $commissionExclusionReasons[] = 'orphan_bonus_without_original_charge';
        }
        if (! $hasNoOpenReturn && ! $isCancelledOrReturned) {
            $commissionExclusionReasons[] = 'open_return_or_claim';
        }
        if (in_array($reconciliationStatus, ['disputed', 'return_pending_physical', 'unclassified_events'], true)) {
            $commissionExclusionReasons[] = 'reconciliation_'.$reconciliationStatus;
        }
        if ($unclassifiedEventsCount > 0) {
            $commissionExclusionReasons[] = 'ambiguous_financial_events';
        }
        if ($hasIncompleteSourceData) {
            $commissionExclusionReasons[] = 'incomplete_source_data';
        }
        if (! $hasConfirmedHistoricalCost) {
            $commissionExclusionReasons[] = $productCost === null ? 'missing_acquisition_cost' : 'unconfirmed_acquisition_cost';
        }
        if (! $hasRealCommission) {
            $commissionExclusionReasons[] = 'estimated_or_unconfirmed_commission';
        }
        if (! $hasConfirmedShipping) {
            $commissionExclusionReasons[] = 'unconfirmed_shipping_cost';
        }
        foreach ($splitPackExclusionReasons as $spReason) {
            $commissionExclusionReasons[] = $spReason;
        }
        $commissionExclusionReasons = array_values(array_unique($commissionExclusionReasons));

        $isVerifiedOperating = ! $blocksDefinitiveProfit
            && ! $splitPackBlocksCommission
            && $operatingProfitEstimated !== null
            && $hasConfirmedHistoricalCost
            && $hasRealCommission
            && $hasConfirmedShipping
            && $hasNoOpenReturn
            && $unclassifiedEventsCount === 0
            && ! $hasIncompleteSourceData;

        $isCommissionEligible = $isVerifiedOperating && $commissionExclusionReasons === [];

        // Clasificación económica explícita para cancelaciones/devoluciones (PASO 5.10.4)
        $economicCancellationType = null;
        if ($isCancelledOrReturned) {
            $hasPhysicalReturnSignal = in_array($returnStatus, ['label_generated', 'in_transit', 'refunded_pending_physical', 'delivered_pending_inspection', 'return_pending'], true)
                || in_array(mb_strtolower(trim((string) ($order->shipping_status ?? ''))), ['returned', 'returning_to_sender'], true)
                || $reconciliationStatus === 'return_pending_physical';
            if ($splitPackRole === 'original_linked') {
                $economicCancellationType = SplitPackReconciliationService::TYPE_ADMIN_SPLIT_LINKED;
            } elseif ($splitPackRole === 'original_pending_link') {
                $economicCancellationType = SplitPackReconciliationService::TYPE_ADMIN_SPLIT_PENDING;
            } elseif ($hasPhysicalReturnSignal) {
                $economicCancellationType = SplitPackReconciliationService::TYPE_PHYSICAL_RETURN_PENDING;
            } elseif ($hasNoAutomaticPurchaseEvidence) {
                $economicCancellationType = SplitPackReconciliationService::TYPE_CANCELLATION_NO_PURCHASE;
            }
        }
        $economicCancellationLabel = $splitSvc->labelForEconomicCancellationType($economicCancellationType);

        $firstItem = $order->items->first();
        $title = $firstItem?->title ?? 'Pedido #'.$order->order_id;
        $sku = $firstItem?->sku ?? '—';
        $quantity = (int) $order->items->sum('quantity');

        $packId = trim((string) ($order->pack_id ?: data_get($raw, 'pack_id') ?: ''));
        $displayId = trim((string) ($order->display_id ?: $packId ?: $order->order_id));
        $shippingId = trim((string) ($order->shipping_id ?: data_get($raw, 'shipping.id') ?: ''));

        $accountNickname = $this->resolveAccountNickname($order);

        $row = [
            'id' => $order->id,
            'meli_account_id' => $order->meli_account_id !== null ? (int) $order->meli_account_id : null,
            'account_nickname' => $accountNickname,
            'order_id' => (string) $order->order_id,
            'pack_id' => $packId !== '' ? $packId : null,
            'display_id' => $displayId !== '' ? $displayId : (string) $order->order_id,
            'shipping_id' => $shippingId !== '' ? $shippingId : null,
            'created_at' => $order->created_at?->format('d/m/Y H:i'),
            'date_raw' => $order->created_at?->toDateString(),
            'channel' => $channel,
            'channel_label' => match ($channel) {
                'syscom' => 'SYSCOM',
                'llantas' => 'Llantas',
                default => 'Otro',
            },
            'sale_modality' => $saleModality,
            'sale_modality_confidence' => $modalityInfo['confidence'],
            'sale_modality_label' => $modalityInfo['label'],
            'sale_modality_source' => $modalityInfo['source'],
            'sale_modality_signals' => $modalityInfo['signals'],
            'revenue_basis' => $modalityInfo['revenue_basis'],
            'revenue_basis_label' => $modalityInfo['revenue_basis_label'],
            'listing_price' => $modalityInfo['listing_price'],
            'order_paid_amount' => $modalityInfo['order_paid_amount'],
            'buyer_paid_amount' => $modalityInfo['buyer_paid_amount'],
            'seller_revenue' => $modalityInfo['seller_revenue'],
            'ml_borne_commission' => $modalityInfo['ml_borne_commission'],
            'ml_borne_shipping' => $modalityInfo['ml_borne_shipping'],
            'status' => $order->status,
            'shipping_status' => $order->shipping_status ?? '—',
            'is_cancelled_or_returned' => $isCancelledOrReturned,
            'cancel_detail_code' => $cancelDetailCode,
            'is_pack_splitted' => $isPackSplitted,
            'split_pack_role' => $splitPackRole,
            'split_pack_info' => $linkedOriginalInfo ?? $linkedSuccessorInfo,
            'split_pack_possible_duplicate_purchase' => $splitPackPossibleDuplicatePurchase,
            'split_pack_additional_purchase_status' => $splitPackAdditionalPurchaseStatus,
            'split_pack_additional_purchase_reference' => $splitPackAdditionalPurchaseReference,
            'split_pack_local_registered_cost' => $splitPackLocalRegisteredCost,
            'split_pack_cost_difference_cents' => $splitPackCostDifferenceCents,
            'split_pack_cost_difference' => $splitPackCostDifferenceCents !== null ? round($splitPackCostDifferenceCents / 100, 2) : null,
            'split_pack_invoice_verified' => $splitPackInvoiceVerified,
            'economic_cancellation_type' => $economicCancellationType,
            'economic_cancellation_label' => $economicCancellationLabel,
            'acquisition_evidence_status' => $acquisitionEvidenceStatus,
            'estimated_catalog_cost' => $estimatedCatalogCost,
            'incurred_acquisition_cost' => $incurredAcquisitionCost,
            'return_financial_status' => $returnFinancialStatus,
            'cancellation_reason' => $this->resolveCancellationReason($order),
            'syscom_order_folio' => $order->syscom_order_folio,
            'title' => $title,
            'sku' => $sku,
            'quantity' => max(1, $quantity),
            'physical_units' => max(1, $physicalUnits),
            'gross_sale' => $grossSale,
            'product_cost' => $productCost,
            'cost_status' => $costStatus,
            'cost_source' => $costSource,
            'cost_observed_at' => $costObservedAt,
            'cost_has_historical_evidence' => $costHasHistoricalEvidence,
            'syscom_order_cancelled' => (bool) ($costResolution['syscom_order_cancelled'] ?? ($order->syscom_order_cancelled_at !== null)),
            'syscom_original_cost' => $costResolution['original_cost'] ?? null,
            'meli_fee' => $meliFee,
            'meli_fee_pct' => $meliFeePct,
            'meli_fee_is_exact' => $exactFeeFound,
            'meli_fee_source' => $meliFeeSource,
            'meli_fee_is_hypothesis' => $meliFeeIsHypothesis,
            'meli_fee_label' => $meliFeeLabel,
            'shipping_fee' => $shippingFee,
            'shipping_cost_status' => $shippingStatus,
            'shipping_total_shipment_cost' => $shippingTotalShipmentCost,
            'shipping_shared_orders_count' => $shippingSharedCount,
            'shipping_is_prorated' => $shippingIsProrated,
            'isr_fee' => $isrFee,
            'iva_fee' => $ivaFee,
            'taxes_fee' => $taxesFee,
            'tax_status' => $taxStatus,
            'tax_source' => $taxSource,
            'meli_net_received' => $meliNetReceived,
            'meli_net_received_pct' => $meliNetReceivedPct,
            'operating_profit_estimated' => $operatingProfitEstimated,
            'operating_profit_estimated_cents' => $operatingProfitEstimated !== null ? (int) round($operatingProfitEstimated * 100) : null,
            'operating_margin_pct' => $operatingMarginPct,
            'total_deductions' => $totalDeductions,
            'net_sale' => $netSale,
            'net_profit' => $netProfit,
            'net_profit_cents' => $netProfit !== null ? (int) round($netProfit * 100) : null,
            'profit_margin_pct' => $profitMarginPct,
            'is_pending_reconciliation' => $isPendingReconciliation,
            'has_syscom_raw' => ! empty($order->syscom_order_raw),
            // Desglose separado del ledger financiero ML
            'commission_original' => $commissionOriginal,
            'commission_bonus' => $commissionBonus,
            'commission_net' => $commissionNet,
            'shipping_outbound' => $shippingOutbound,
            'shipping_bonus' => $shippingBonus,
            'shipping_return_informed' => $shippingReturnInformed,
            'shipping_return_reconciled' => $shippingReturnReconciled,
            'tax_iva_original' => $taxIvaOriginal,
            'tax_iva_refunded' => $taxIvaRefunded,
            'tax_isr_original' => $taxIsrOriginal,
            'tax_isr_refunded' => $taxIsrRefunded,
            'return_status' => $returnStatus,
            'money_status' => $moneyStatus,
            'reconciliation_status' => $reconciliationStatus,
            'has_cross_month_adjustments' => $hasCrossMonthAdjustments,
            'unclassified_events_count' => $unclassifiedEventsCount,
            'has_incomplete_source_data' => $hasIncompleteSourceData,
            'has_orphan_bonus_without_original_charge' => $hasOrphanBonusWithoutOriginal,
            'blocks_definitive_profit' => $blocksDefinitiveProfit,
            'is_verified_operating' => $isVerifiedOperating,
            'is_commission_eligible' => $isCommissionEligible,
            'commission_exclusion_reasons' => $commissionExclusionReasons,
        ];

        $econService = $this->consolidatedEconomics ?? app(OrderConsolidatedEconomicsService::class);
        $row['consolidated'] = $econService->consolidateOrder(
            order: $order,
            baseOrderData: $row,
            reconciliation: $reconciliation,
            orderReturnCases: $this->resolveReturnCasesForOrder($order),
        );

        return $row;
    }

    /**
     * Resuelve el costo de envío absorbido por el vendedor sin realizar llamadas HTTP ni escrituras.
     * Contempla prorrateo determinístico cuando varias órdenes comparten el mismo shipping_id.
     *
     * @return array{amount:?float,status:string,shipment_total:?float,shared_orders_count:int,is_prorated:bool}
     */
    protected function resolveSellerShippingFeeDetail(MeliOrder $order, float $grossSale): array
    {
        $shippingRaw = is_array($order->shipping_raw) ? $order->shipping_raw : [];
        $raw = is_array($order->raw) ? $order->raw : [];
        $rawShipping = is_array($raw['shipping'] ?? null) ? $raw['shipping'] : [];
        $shippingId = trim((string) ($order->shipping_id ?: data_get($raw, 'shipping.id') ?: ''));
        $isAgreedDelivery = ($order->delivery_type === 'agreed_delivery') || ($order->shipping_mode === 'custom');

        $shipmentTotal = null;
        $status = 'unknown';

        // 1. Columnas dedicadas persistidas por el comando de sincronización independiente
        $persistedSource = trim((string) ($order->seller_shipping_cost_source ?? ''));
        $persistedCost = $order->seller_shipping_cost;

        if ($persistedSource === MeliOrderShippingCostSyncService::SOURCE_API_COSTS && is_numeric($persistedCost)) {
            $val = round(max(0.0, (float) $persistedCost), 2);
            $shipmentTotal = $val;
            $status = $val > 0 ? 'confirmed_api' : 'confirmed_zero';
        } elseif ($persistedSource === MeliOrderShippingCostSyncService::SOURCE_API_COSTS_ZERO) {
            $shipmentTotal = 0.0;
            $status = 'confirmed_zero';
        } elseif ($persistedSource === MeliOrderShippingCostSyncService::SOURCE_AGREED_DELIVERY) {
            $shipmentTotal = 0.0;
            $status = 'confirmed_zero';
        } elseif ($persistedSource === MeliOrderShippingCostSyncService::SOURCE_API_ERROR) {
            // Nunca interpretar una petición fallida como costo de envío cero
            return [
                'amount' => null,
                'status' => 'unknown',
                'shipment_total' => null,
                'shared_orders_count' => $this->sharedOrdersCountForShippingId($shippingId),
                'is_prorated' => false,
            ];
        }

        // 2. Fallback a seller_shipping_cost legado preservado dentro de shipping_raw
        if ($status === 'unknown' && array_key_exists('seller_shipping_cost', $shippingRaw) && is_numeric($shippingRaw['seller_shipping_cost'])) {
            $val = round(max(0.0, (float) $shippingRaw['seller_shipping_cost']), 2);
            $shipmentTotal = $val;
            $status = $val > 0 ? 'confirmed_api' : 'confirmed_zero';
        }

        // 3. Payload de envío guardado (shipping_raw o raw.shipping)
        if ($status === 'unknown') {
            foreach ([$shippingRaw, $rawShipping] as $source) {
                if ($source === []) {
                    continue;
                }

                foreach (['senders.0.cost', 'costs.senders.0.cost', 'costs.sender.cost', 'sender_cost', 'cost_components.sender_cost'] as $senderKey) {
                    $val = data_get($source, $senderKey);
                    if (is_numeric($val)) {
                        $num = round(max(0.0, (float) $val), 2);
                        $shipmentTotal = $num;
                        $status = $num > 0 ? 'confirmed_payload' : 'confirmed_zero';
                        break 2;
                    }
                }

                foreach (['shipping_option', 'lead_time'] as $optKey) {
                    $listCost = data_get($source, "{$optKey}.list_cost");
                    $buyerCost = data_get($source, "{$optKey}.cost");
                    if (is_numeric($listCost) && (float) $listCost > 0) {
                        $buyerPaid = is_numeric($buyerCost) && (float) $buyerCost > 0 ? (float) $buyerCost : 0.0;
                        $sellerAbsorbed = round(max(0.0, (float) $listCost - $buyerPaid), 2);
                        $shipmentTotal = $sellerAbsorbed;
                        $status = $sellerAbsorbed > 0 ? 'confirmed_payload' : 'confirmed_zero';
                        break 2;
                    }
                }

                foreach (['base_cost', 'cost', 'shipping_option.cost', 'lead_time.cost'] as $fallbackKey) {
                    $val = data_get($source, $fallbackKey);
                    if (is_numeric($val) && (float) $val > 0) {
                        $shipmentTotal = round((float) $val, 2);
                        $status = 'confirmed_payload';
                        break 2;
                    }
                }
            }
        }

        // 4. Entrega acordada o sin envío gestionado por ML
        if ($status === 'unknown' && ($isAgreedDelivery || $shippingId === '')) {
            $shipmentTotal = 0.0;
            $status = 'confirmed_zero';
        }

        // 5. Envío con shipping_id pero sin costo sincronizado aún
        if ($status === 'unknown' && $shippingId !== '') {
            $configuredEstimate = (float) config('syscom.meli_recibes_estimate.shipping_absorb_mxn', 0);
            if ($configuredEstimate > 0 && $grossSale >= 299.0) {
                $shipmentTotal = round($configuredEstimate, 2);
                $status = 'estimated';
            } else {
                return [
                    'amount' => null,
                    'status' => 'unknown',
                    'shipment_total' => null,
                    'shared_orders_count' => $this->sharedOrdersCountForShippingId($shippingId),
                    'is_prorated' => false,
                ];
            }
        }

        // 6. Prorrateo exacto por centavos cuando múltiples órdenes comparten shipping_id
        $sharedOrders = $this->sharedOrdersForShippingId($shippingId);
        $sharedCount = count($sharedOrders);

        if ($shipmentTotal !== null && $sharedCount > 1 && $shipmentTotal > 0) {
            $allocated = $this->allocateSharedShipmentCost($shipmentTotal, $sharedOrders, (string) $order->order_id);

            return [
                'amount' => $allocated,
                'status' => $status,
                'shipment_total' => $shipmentTotal,
                'shared_orders_count' => $sharedCount,
                'is_prorated' => true,
            ];
        }

        return [
            'amount' => $shipmentTotal,
            'status' => $status,
            'shipment_total' => $shipmentTotal,
            'shared_orders_count' => max(1, $sharedCount),
            'is_prorated' => false,
        ];
    }

    /**
     * Prorratea el costo total de un envío compartido entre las órdenes del pack sin perder ni duplicar centavos.
     *
     * @param  list<array{order_id:string,gross_sale:float}>  $sharedOrders
     */
    protected function allocateSharedShipmentCost(float $shipmentTotal, array $sharedOrders, string $targetOrderId): float
    {
        usort($sharedOrders, fn (array $a, array $b): int => strcmp($a['order_id'], $b['order_id']));

        $totalCents = (int) round($shipmentTotal * 100);
        $count = count($sharedOrders);
        if ($count <= 1 || $totalCents <= 0) {
            return round($shipmentTotal, 2);
        }

        $totalGross = array_sum(array_map(fn (array $row): float => max(0.0, $row['gross_sale']), $sharedOrders));
        $allocatedCents = [];
        $sumAllocated = 0;

        foreach ($sharedOrders as $idx => $row) {
            if ($idx === $count - 1) {
                $cents = $totalCents - $sumAllocated;
            } elseif ($totalGross > 0) {
                $cents = (int) round($totalCents * (max(0.0, $row['gross_sale']) / $totalGross));
                $sumAllocated += $cents;
            } else {
                $cents = (int) intdiv($totalCents, $count);
                $sumAllocated += $cents;
            }

            $allocatedCents[$row['order_id']] = max(0, $cents);
        }

        return round(($allocatedCents[$targetOrderId] ?? 0) / 100, 2);
    }

    /**
     * Resuelve las retenciones fiscales priorizando:
     * 1) Retenciones reales documentadas en la orden (raw.taxes / billing_tax_details).
     * 2) Perfil fiscal configurado para la cuenta (meli_account_tax_profiles) vigente en la fecha de venta.
     * 3) Desconocido (jamás asume retención cero ni aplica porcentajes hardcodeados).
     *
     * @return array{isr_fee:?float,iva_fee:?float,taxes_fee:?float,status:string,source:string}
     */
    protected function resolveOrderTaxes(
        MeliOrder $order,
        float $grossSale,
        string $saleModality = MeliSaleModalityClassifier::MODALITY_CONVENTIONAL,
    ): array {
        if ($grossSale <= 0) {
            return [
                'isr_fee' => 0.0,
                'iva_fee' => 0.0,
                'taxes_fee' => 0.0,
                'status' => 'real',
                'source' => 'zero_sale',
            ];
        }

        $raw = is_array($order->raw) ? $order->raw : [];

        // 1. Retenciones reales explícitas en payload o billing normalizado
        $explicitIva = data_get($raw, 'taxes.iva_fee') ?? data_get($raw, 'taxes.iva');
        $explicitIsr = data_get($raw, 'taxes.isr_fee') ?? data_get($raw, 'taxes.isr');

        if (is_numeric($explicitIva) && is_numeric($explicitIsr)) {
            $ivaFee = round(max(0.0, (float) $explicitIva), 2);
            $isrFee = round(max(0.0, (float) $explicitIsr), 2);

            return [
                'isr_fee' => $isrFee,
                'iva_fee' => $ivaFee,
                'taxes_fee' => round($isrFee + $ivaFee, 2),
                'status' => 'real',
                'source' => 'order_raw_taxes',
            ];
        }

        // En REVENTA, si la API o el detalle de reventa reporta explícitamente impuestos = 0.00 al vendedor,
        // preservarlo como evidencia real sin asumir que todas las reventas son $0 cuando el campo no existe.
        if ($saleModality === MeliSaleModalityClassifier::MODALITY_REVENTA) {
            $explicitReventaTaxes = data_get($raw, 'resale_details.seller_taxes')
                ?? data_get($raw, 'reventa_details.seller_taxes')
                ?? data_get($raw, 'taxes.amount');
            if (is_numeric($explicitReventaTaxes) && (float) $explicitReventaTaxes >= 0) {
                $totalTax = round((float) $explicitReventaTaxes, 2);

                return [
                    'isr_fee' => 0.0,
                    'iva_fee' => $totalTax,
                    'taxes_fee' => $totalTax,
                    'status' => 'real',
                    'source' => 'order_raw_reventa_taxes',
                ];
            }
        }

        $billingTaxDetails = data_get($raw, 'billing_tax_details');
        if (is_array($billingTaxDetails) && $billingTaxDetails !== []) {
            $parsedBilling = $this->extractRealTaxesFromBillingDetails($billingTaxDetails);
            if ($parsedBilling !== null) {
                return [
                    'isr_fee' => $parsedBilling['isr_fee'],
                    'iva_fee' => $parsedBilling['iva_fee'],
                    'taxes_fee' => $parsedBilling['taxes_fee'],
                    'status' => 'real',
                    'source' => 'mercadolibre_billing',
                ];
            }
        }

        // En REVENTA o modalidad pendiente de clasificación, JAMÁS aplicar automáticamente
        // el perfil fiscal estimado de ventas convencionales ni asumir $0 sin evidencia.
        if ($saleModality === MeliSaleModalityClassifier::MODALITY_REVENTA) {
            return [
                'isr_fee' => null,
                'iva_fee' => null,
                'taxes_fee' => null,
                'status' => 'reventa_pending_tax_evidence',
                'source' => 'reventa_no_conventional_profile',
            ];
        }

        if ($saleModality === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION) {
            return [
                'isr_fee' => null,
                'iva_fee' => null,
                'taxes_fee' => null,
                'status' => 'pending_classification',
                'source' => 'pending_classification',
            ];
        }

        // 2. Perfil fiscal de la cuenta (meli_account_tax_profiles) vigente en la fecha de venta (solo convencional)
        $profile = $this->resolveTaxProfileForOrder($order);
        if ($profile !== null && $profile->enabled) {
            $orderDate = $order->created_at?->copy()->startOfDay() ?? now()->startOfDay();
            $effectiveFrom = $profile->effective_from?->copy()->startOfDay();

            $isEffective = $effectiveFrom === null || $orderDate->greaterThanOrEqualTo($effectiveFrom);
            if (
                $isEffective
                && is_numeric($profile->vat_included_rate)
                && is_numeric($profile->vat_withholding_rate)
                && is_numeric($profile->income_tax_withholding_rate)
            ) {
                $vatIncluded = (float) $profile->vat_included_rate;
                $vatWithholding = (float) $profile->vat_withholding_rate;
                $incomeTaxWithholding = (float) $profile->income_tax_withholding_rate;
                $denominator = 1 + ($vatIncluded / 100);

                if ($denominator > 0) {
                    $taxableBase = $grossSale / $denominator;
                    $isrFee = round($taxableBase * ($incomeTaxWithholding / 100), 2);
                    $ivaFee = round($taxableBase * ($vatWithholding / 100), 2);
                    $total = round($isrFee + $ivaFee, 2);

                    return [
                        'isr_fee' => $isrFee,
                        'iva_fee' => $ivaFee,
                        'taxes_fee' => $total,
                        'status' => ($vatWithholding == 0.0 && $incomeTaxWithholding == 0.0)
                            ? 'confirmed_zero_profile'
                            : 'estimated_profile',
                        'source' => 'account_tax_profile',
                    ];
                }
            }
        }

        // 3. Sin perfil fiscal vigente ni datos reales: NO asumir 0 ni aplicar porcentajes hardcodeados
        return [
            'isr_fee' => null,
            'iva_fee' => null,
            'taxes_fee' => null,
            'status' => 'unknown',
            'source' => 'missing_tax_profile',
        ];
    }

    /**
     * Extrae retenciones netas de IVA e ISR desde detalles normalizados de Billing ML.
     *
     * @param  array<int, mixed>  $taxDetails
     * @return array{isr_fee:float,iva_fee:float,taxes_fee:float}|null
     */
    protected function extractRealTaxesFromBillingDetails(array $taxDetails): ?array
    {
        $isr = 0.0;
        $iva = 0.0;
        $matched = false;

        foreach ($taxDetails as $detail) {
            if (! is_array($detail)) {
                continue;
            }
            $original = is_numeric($detail['original_amount'] ?? null) ? (float) $detail['original_amount'] : null;
            $refunded = is_numeric($detail['refunded_amount'] ?? null) ? (float) $detail['refunded_amount'] : 0.0;
            if ($original === null) {
                continue;
            }
            $netAmount = max(0.0, round($original - $refunded, 2));
            $label = mb_strtolower(trim((string) ($detail['mov_detail'] ?? '').' '.(string) ($detail['mov_financial_entity'] ?? '')));

            if (str_contains($label, 'isr')) {
                $isr += $netAmount;
                $matched = true;
            } elseif (str_contains($label, 'iva') || str_contains($label, 'vat')) {
                $iva += $netAmount;
                $matched = true;
            }
        }

        if (! $matched) {
            return null;
        }

        $isr = round($isr, 2);
        $iva = round($iva, 2);

        return [
            'isr_fee' => $isr,
            'iva_fee' => $iva,
            'taxes_fee' => round($isr + $iva, 2),
        ];
    }

    /**
     * Resuelve el costo de adquisición y su metadato de calidad para la orden.
     * Nunca infiere costos desconocidos como costos reales ni duplica el costo de compuestos.
     *
     * @return array{amount:?float,status:string,source:string,has_historical_evidence:bool,physical_units:int}
     */
    protected function resolveOrderCostDetail(MeliOrder $order, string $channel): array
    {
        // 1. Canal SYSCOM
        if ($channel === 'syscom') {
            $physicalUnits = 0;
            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->quantity);
                $kitPieces = $this->extractSyscomKitPiecesFromSku(trim((string) $item->sku));
                $physicalUnits += ($kitPieces * $qty);
            }
            $physicalUnits = max(1, $physicalUnits);

            $isSyscomCancelled = $order->syscom_order_cancelled_at !== null;
            $wrapSyscomResult = static function (array $res) use ($order, $isSyscomCancelled): array {
                if (! $isSyscomCancelled) {
                    return $res;
                }

                // Corrección B (PASO 5.3): preservar costo histórico original incluso tras cancelación del proveedor.
                // El costo original NO implica desembolso efectivo ni reembolso confirmado; la utilidad conciliada permanece bloqueada.
                $origAmount = $res['amount'] ?? null;

                return [
                    'amount' => $origAmount,
                    'original_cost' => $origAmount,
                    'status' => $origAmount !== null ? 'cancelled_with_original_cost' : 'unknown',
                    'source' => $origAmount !== null ? (($res['source'] ?? 'syscom_order_raw').'_cancelled') : 'syscom_order_cancelled',
                    'has_historical_evidence' => (bool) ($res['has_historical_evidence'] ?? false) && $origAmount !== null,
                    'physical_units' => (int) ($res['physical_units'] ?? 1),
                    'observed_at' => $res['observed_at'] ?? $order->syscom_order_cancelled_at?->toIso8601String(),
                    'syscom_order_cancelled' => true,
                    'syscom_order_cancelled_at' => $order->syscom_order_cancelled_at?->toIso8601String(),
                ];
            };

            // Evidencia histórica exacta: estructura real de producción `totales` + `resumen.moneda/tipo_cambio/iva_aplicado`
            if (! empty($order->syscom_order_raw) && is_array($order->syscom_order_raw)) {
                $rawSys = $order->syscom_order_raw;
                $observedAt = is_string(data_get($rawSys, 'resumen.fecha_creacion')) && trim((string) data_get($rawSys, 'resumen.fecha_creacion')) !== ''
                    ? trim((string) data_get($rawSys, 'resumen.fecha_creacion'))
                    : $order->syscom_order_synced_at?->toIso8601String();

                $monedaRaw = strtoupper(trim((string) (data_get($rawSys, 'resumen.moneda') ?? data_get($rawSys, 'moneda') ?? '')));
                $tipoCambioRaw = data_get($rawSys, 'resumen.tipo_cambio') ?? data_get($rawSys, 'tipo_cambio');
                $tipoCambio = (is_numeric($tipoCambioRaw) && (float) $tipoCambioRaw > 0) ? (float) $tipoCambioRaw : null;

                $totales = data_get($rawSys, 'totales');
                if (is_array($totales) && ! empty($totales)) {
                    $rawTotal = null;
                    if (isset($totales['total']) && is_numeric($totales['total']) && (float) $totales['total'] > 0) {
                        $rawTotal = (float) $totales['total'];
                    } elseif (isset($totales['subtotal']) && is_numeric($totales['subtotal']) && (float) $totales['subtotal'] > 0
                        && isset($totales['iva']) && is_numeric($totales['iva'])) {
                        $flete = (isset($totales['flete']) && is_numeric($totales['flete'])) ? (float) $totales['flete'] : 0.0;
                        $descuento = (isset($totales['descuento']) && is_numeric($totales['descuento'])) ? (float) $totales['descuento'] : 0.0;
                        $rawTotal = (float) $totales['subtotal'] + $flete + (float) $totales['iva'] - $descuento;
                    }

                    if ($rawTotal !== null && $rawTotal > 0) {
                        // MXN (o sin moneda explícita): ya está en MXN con IVA incluido; no reconvertir ni duplicar IVA
                        if ($monedaRaw === '' || in_array($monedaRaw, ['MXN', 'MN', 'PESOS'], true)) {
                            return $wrapSyscomResult([
                                'amount' => round($rawTotal, 2),
                                'original_cost' => round($rawTotal, 2),
                                'status' => 'confirmed',
                                'source' => 'syscom_order_raw_totales_mxn',
                                'has_historical_evidence' => true,
                                'physical_units' => $physicalUnits,
                                'observed_at' => $observedAt,
                            ]);
                        }

                        // USD: exige tipo de cambio histórico verificable; convierte una sola vez sin duplicar IVA
                        if ($monedaRaw === 'USD') {
                            if ($tipoCambio === null) {
                                return $wrapSyscomResult([
                                    'amount' => null,
                                    'status' => 'unknown',
                                    'source' => 'syscom_order_raw_usd_missing_fx',
                                    'has_historical_evidence' => false,
                                    'physical_units' => $physicalUnits,
                                    'observed_at' => $observedAt,
                                ]);
                            }

                            return $wrapSyscomResult([
                                'amount' => round($rawTotal * $tipoCambio, 2),
                                'original_cost' => round($rawTotal * $tipoCambio, 2),
                                'status' => 'confirmed',
                                'source' => 'syscom_order_raw_totales_usd_fx',
                                'has_historical_evidence' => true,
                                'physical_units' => $physicalUnits,
                                'observed_at' => $observedAt,
                            ]);
                        }

                        return $wrapSyscomResult([
                            'amount' => null,
                            'status' => 'unknown',
                            'source' => 'syscom_order_raw_unknown_currency',
                            'has_historical_evidence' => false,
                            'physical_units' => $physicalUnits,
                            'observed_at' => $observedAt,
                        ]);
                    }
                }

                // Compatibilidad con formatos históricos previos (`resumen.total` / `total`)
                $rawCost = data_get($rawSys, 'resumen.total')
                    ?? data_get($rawSys, 'total');
                if (is_numeric($rawCost) && (float) $rawCost > 0) {
                    if ($monedaRaw === 'USD') {
                        if ($tipoCambio === null) {
                            return $wrapSyscomResult([
                                'amount' => null,
                                'status' => 'unknown',
                                'source' => 'syscom_order_raw_usd_missing_fx',
                                'has_historical_evidence' => false,
                                'physical_units' => $physicalUnits,
                                'observed_at' => $observedAt,
                            ]);
                        }

                        return $wrapSyscomResult([
                            'amount' => round(((float) $rawCost) * $tipoCambio, 2),
                            'original_cost' => round(((float) $rawCost) * $tipoCambio, 2),
                            'status' => 'confirmed',
                            'source' => 'syscom_order_raw_usd_fx',
                            'has_historical_evidence' => true,
                            'physical_units' => $physicalUnits,
                            'observed_at' => $observedAt,
                        ]);
                    }

                    return $wrapSyscomResult([
                        'amount' => round((float) $rawCost, 2),
                        'original_cost' => round((float) $rawCost, 2),
                        'status' => 'confirmed',
                        'source' => 'syscom_order_raw',
                        'has_historical_evidence' => true,
                        'physical_units' => $physicalUnits,
                        'observed_at' => $observedAt,
                    ]);
                }

                $syscomProds = data_get($rawSys, 'productos', []);
                if (is_array($syscomProds) && ! empty($syscomProds)) {
                    $sum = 0.0;
                    foreach ($syscomProds as $sp) {
                        $p = data_get($sp, 'precio') ?? data_get($sp, 'precio_unitario');
                        $cant = max(1, (int) (data_get($sp, 'cantidad') ?? 1));
                        if (is_numeric($p) && (float) $p > 0) {
                            $sum += ((float) $p) * $cant;
                        }
                    }
                    if ($sum > 0) {
                        if ($monedaRaw === 'USD') {
                            if ($tipoCambio === null) {
                                return $wrapSyscomResult([
                                    'amount' => null,
                                    'status' => 'unknown',
                                    'source' => 'syscom_order_raw_items_usd_missing_fx',
                                    'has_historical_evidence' => false,
                                    'physical_units' => $physicalUnits,
                                    'observed_at' => $observedAt,
                                ]);
                            }
                            $sum = $sum * $tipoCambio;
                        }

                        return $wrapSyscomResult([
                            'amount' => round($sum, 2),
                            'original_cost' => round($sum, 2),
                            'status' => 'confirmed',
                            'source' => 'syscom_order_raw_items',
                            'has_historical_evidence' => true,
                            'physical_units' => $physicalUnits,
                            'observed_at' => $observedAt,
                        ]);
                    }
                }
            }

            if ($isSyscomCancelled) {
                return $wrapSyscomResult([
                    'amount' => null,
                    'status' => 'unknown',
                    'source' => 'syscom_order_cancelled',
                    'has_historical_evidence' => false,
                    'physical_units' => $physicalUnits,
                ]);
            }

            // Fallback a catálogo actual de Syscom (estimado, sin snapshot histórico)
            $totalCost = 0.0;
            $hasUnknownItem = false;

            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->quantity);
                $sku = trim((string) $item->sku);
                $kitPieces = $this->extractSyscomKitPiecesFromSku($sku);
                $syscomProd = $this->findSyscomProduct($sku, (string) $item->item_id);

                if ($syscomProd) {
                    try {
                        $baseUsd = $this->syscomPricing->baseCosto($syscomProd);
                        if ($baseUsd > 0) {
                            $costMxn = $this->safeUsdToMxnWithIva($baseUsd);
                            $totalCost += round($costMxn * $kitPieces * $qty, 2);
                        } else {
                            $hasUnknownItem = true;
                        }
                    } catch (\Throwable) {
                        $hasUnknownItem = true;
                    }
                } else {
                    $hasUnknownItem = true;
                }
            }

            if ($hasUnknownItem || $order->items->isEmpty()) {
                return [
                    'amount' => null,
                    'status' => 'unknown',
                    'source' => 'syscom_unknown',
                    'has_historical_evidence' => false,
                    'physical_units' => $physicalUnits,
                ];
            }

            return [
                'amount' => round($totalCost, 2),
                'status' => 'estimated',
                'source' => 'syscom_catalog_usd',
                'has_historical_evidence' => false,
                'physical_units' => $physicalUnits,
            ];
        }

        // 2. Canal LLANTAS (Corrección A PASO 5.3: SKU, alias, MLM, meli_publications por cuenta + detección de conflictos/ambigüedad)
        if ($channel === 'llantas') {
            $totalCost = 0.0;
            $physicalUnits = 0;
            $hasUnknownItem = false;
            $unknownSource = 'llanta_unknown';
            $sourcesUsed = [];

            foreach ($order->items as $item) {
                $qty = max(1, (int) $item->quantity);
                $sku = trim((string) $item->sku);
                $mlm = trim((string) $item->item_id);

                $resolved = $this->resolveTireEntityStrictly($order, $sku, $mlm);

                if ($resolved['status'] === 'conflict' || $resolved['status'] === 'ambiguous') {
                    $hasUnknownItem = true;
                    $unknownSource = $resolved['source'];
                    $physicalUnits += $qty;

                    continue;
                }

                if ($resolved['entity_type'] === 'compuesto' && $resolved['compuesto'] instanceof ProductoCompuesto) {
                    $compuesto = $resolved['compuesto'];
                    $pieces = $this->resolveCompuestoPieces($compuesto);
                    $physicalUnits += ($pieces * $qty);

                    // CompuestoService almacena en producto_compuestos.costo el importe TOTAL del compuesto ($llanta->costo * $piezas).
                    // Nunca volver a multiplicar producto_compuestos.costo por $pieces.
                    if (is_numeric($compuesto->costo) && (float) $compuesto->costo > 0) {
                        $totalCost += round(((float) $compuesto->costo) * $qty, 2);
                        $sourcesUsed['llanta_compound_total'] = true;
                    } elseif ($compuesto->llanta && is_numeric($compuesto->llanta->costo) && (float) $compuesto->llanta->costo > 0) {
                        $totalCost += round(((float) $compuesto->llanta->costo) * $pieces * $qty, 2);
                        $sourcesUsed['llanta_compound_from_unit'] = true;
                    } else {
                        $hasUnknownItem = true;
                    }

                    continue;
                }

                if ($resolved['entity_type'] === 'llanta' && $resolved['llanta'] instanceof Llanta) {
                    $llanta = $resolved['llanta'];
                    $physicalUnits += $qty;

                    if (is_numeric($llanta->costo) && (float) $llanta->costo > 0) {
                        $totalCost += round(((float) $llanta->costo) * $qty, 2);
                        $sourcesUsed[$resolved['source']] = true;
                    } else {
                        $hasUnknownItem = true;
                    }

                    continue;
                }

                $physicalUnits += $qty;
                $hasUnknownItem = true;
            }

            if ($hasUnknownItem || $order->items->isEmpty()) {
                return [
                    'amount' => null,
                    'status' => 'unknown',
                    'source' => $unknownSource,
                    'has_historical_evidence' => false,
                    'physical_units' => max(1, $physicalUnits),
                ];
            }

            return [
                'amount' => round($totalCost, 2),
                'status' => 'confirmed',
                'source' => implode('+', array_keys($sourcesUsed)),
                // El costo proviene del catálogo actual de llantas (estimación), no de un snapshot histórico al día de venta.
                'has_historical_evidence' => false,
                'physical_units' => max(1, $physicalUnits),
            ];
        }

        // 3. Canal otro: no inventar 70% como costo real
        $qty = max(1, (int) $order->items->sum('quantity'));

        return [
            'amount' => null,
            'status' => 'unknown',
            'source' => 'other_channel_unknown',
            'has_historical_evidence' => false,
            'physical_units' => $qty,
        ];
    }

    /**
     * Devuelve el número real de piezas físicas de un ProductoCompuesto sin usar la columna inexistente `cantidad`.
     */
    protected function resolveCompuestoPieces(ProductoCompuesto $compuesto): int
    {
        $tipo = mb_strtolower(trim((string) ($compuesto->tipo ?? '')));

        if ($tipo === 'par') {
            return 2;
        }

        if ($tipo === 'juego4') {
            return 4;
        }

        $stockPieces = (int) ($compuesto->stock ?? 0);
        if (in_array($stockPieces, [2, 4], true)) {
            return $stockPieces;
        }

        return 1;
    }

    /**
     * Determina el canal de la orden (syscom, llantas u otro).
     */
    public function resolveOrderChannel(MeliOrder $order): string
    {
        $orderId = (string) $order->id;
        if (isset($this->orderChannelCache[$orderId])) {
            return $this->orderChannelCache[$orderId];
        }

        if (filled($order->syscom_order_folio) || $order->syscom_order_synced_at !== null || ! empty($order->syscom_order_raw)) {
            $this->orderChannelCache[$orderId] = 'syscom';

            return 'syscom';
        }

        foreach ($order->items as $item) {
            $mlm = trim((string) $item->item_id);
            $sku = trim((string) $item->sku);

            if (isset($this->preloadedData['queuesByMlm'][$mlm]) || ($mlm !== '' && SyscomMeliQueue::query()->where('mlm', $mlm)->exists())) {
                $this->orderChannelCache[$orderId] = 'syscom';

                return 'syscom';
            }

            if ($this->findSyscomProduct($sku, $mlm) !== null) {
                $this->orderChannelCache[$orderId] = 'syscom';

                return 'syscom';
            }

            if ($this->findProductoCompuesto($sku, $mlm) !== null) {
                $this->orderChannelCache[$orderId] = 'llantas';

                return 'llantas';
            }

            if ($this->findLlanta($sku, $mlm) !== null) {
                $this->orderChannelCache[$orderId] = 'llantas';

                return 'llantas';
            }

            if ($this->hasAccountScopedLlantaPublication($order, $mlm)) {
                $this->orderChannelCache[$orderId] = 'llantas';

                return 'llantas';
            }

            if (
                ($sku !== '' && isset($this->preloadedData['inventorySkus'][$sku])) ||
                ($mlm !== '' && isset($this->preloadedData['inventoryMlms'][$mlm]))
            ) {
                $this->orderChannelCache[$orderId] = 'otro';

                return 'otro';
            }
        }

        foreach ($order->items as $item) {
            $title = mb_strtolower((string) $item->title);
            $sku = mb_strtolower((string) $item->sku);

            if ($this->isBeautyOrSalonItem($title, $sku)) {
                $this->orderChannelCache[$orderId] = 'otro';

                return 'otro';
            }

            if (
                str_contains($title, 'llanta') ||
                str_contains($title, 'llantas') ||
                str_starts_with($sku, 'llanta') ||
                str_starts_with($sku, 'll-') ||
                preg_match('/\b\d{2,3}\/\d{2}\s*[zZ]?[rR]\s*\d{2}\b/', $title)
            ) {
                $this->orderChannelCache[$orderId] = 'llantas';

                return 'llantas';
            }

            if (
                str_contains($title, 'syscom') ||
                str_contains($title, 'hikvision') ||
                str_contains($title, 'epcom') ||
                str_contains($title, 'ezviz') ||
                str_contains($title, 'ubiquiti') ||
                str_contains($title, 'hilook') ||
                str_contains($title, 'zkteco') ||
                str_contains($title, 'cámara de seguridad') ||
                str_contains($title, 'camara de seguridad') ||
                str_contains($title, 'videovigilancia') ||
                str_contains($title, 'intercom') ||
                str_contains($title, 'torniquete') ||
                str_contains($title, 'control de acceso') ||
                str_starts_with($sku, 'syscom-') ||
                str_starts_with($sku, 'sys-')
            ) {
                $this->orderChannelCache[$orderId] = 'syscom';

                return 'syscom';
            }
        }

        $this->orderChannelCache[$orderId] = 'otro';

        return 'otro';
    }

    /**
     * Detecta si el título o SKU corresponde a un producto de belleza, estética, peluquería o barbería (SBS).
     */
    protected function isBeautyOrSalonItem(string $title, string $sku): bool
    {
        $beautyKeywords = [
            'cepillo', 'termix', 'raqueta', 'peine', 'peineta', 'secadora', 'plancha',
            'alaciadora', 'rizadora', 'tenaza', 'ferro', 'tinte', 'shampoo', 'champú',
            'champu', 'acondicionador', 'mascarilla', 'ampolleta', 'capilar', 'cabello',
            'pelo', 'barba', 'barber', 'barbería', 'barberia', 'estética', 'estetica',
            'salón', 'estilista', 'wahl', 'babyliss', 'andis', 'oster', 'jrl',
            'stylecraft', 'wella', 'koleston', 'igora', 'schwarzkopf', 'loreal',
            "l'oreal", "l'oréal", 'revlon', 'salerm', 'alfaparf', 'pravana', 'olaplex',
            'hidracolor', 'kuul', 'annonce', 'kokoro', 'moroccanoil', 'redken', 'matrix',
            'biolage', 'joico', 'paul mitchell', 'nioxin', 'fanola', 'framesi', 'tec italy',
            'avivah', 'nutrapel', 'reelance', 'manicure', 'pedicure', 'uñas', 'esmalte',
            'acrílico', 'acrilico', 'gelish', 'polygel', 'monómero', 'monomero',
            'pestañas', 'cejas', 'depilación', 'depilacion', 'oxidante', 'peróxido',
            'peroxido', 'decolorante', 'matizador', 'keratina', 'queratina', 'alaciado',
            'loción', 'locion', 'tónico', 'tonico', 'serum', 'sérum', 'fijador', 'pomada',
            'tijera', 'navaja', 'atomizador', 'rociador', 'cerdas', 'jabalí', 'jabali',
            'difusor', 'maquillaje', 'facial', 'corporal', 'exfoliante',
        ];

        foreach ($beautyKeywords as $kw) {
            if (str_contains($title, $kw)) {
                return true;
            }
        }

        if (str_starts_with($sku, 'txp') || str_starts_with($sku, 'wella')) {
            return true;
        }

        return false;
    }

    protected function isCancelledOrReturned(MeliOrder $order): bool
    {
        $status = mb_strtolower(trim((string) $order->status));
        if (in_array($status, ['cancelled', 'canceled', 'invalid', 'expired'], true)) {
            return true;
        }

        if ($order->syscom_order_cancelled_at !== null) {
            return true;
        }

        $shipStatus = mb_strtolower(trim((string) ($order->shipping_status ?? '')));
        if (in_array($shipStatus, ['cancelled', 'canceled', 'returned', 'returning_to_sender'], true)) {
            return true;
        }

        if ($order->relationLoaded('claims') && $order->claims->isNotEmpty()) {
            foreach ($order->claims as $claim) {
                $type = mb_strtolower((string) ($claim->type ?? ''));
                $claimStage = mb_strtolower((string) ($claim->stage ?? ''));
                if (str_contains($type, 'return') || str_contains($claimStage, 'return') || str_contains($type, 'devolucion')) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function resolveCancellationReason(MeliOrder $order): ?string
    {
        $splitSvc = $this->splitPackService ??= new SplitPackReconciliationService();
        $cancelCode = $splitSvc->extractCancelDetailCode($order);
        if ($cancelCode === SplitPackReconciliationService::CANCEL_CODE_PACK_SPLITTED) {
            return 'Cancelación administrativa por división de paquete (pack_splitted)';
        }

        if ($order->syscom_order_cancelled_at !== null) {
            return 'Cancelado en SYSCOM ('.$order->syscom_order_cancelled_at->format('d/m/Y').')';
        }

        $status = mb_strtolower(trim((string) $order->status));
        if (in_array($status, ['cancelled', 'canceled'], true)) {
            if ($cancelCode !== null) {
                return "Cancelado en Mercado Libre ({$cancelCode})";
            }

            return 'Cancelado en Mercado Libre';
        }

        $shipStatus = mb_strtolower(trim((string) ($order->shipping_status ?? '')));
        if (in_array($shipStatus, ['returned', 'returning_to_sender'], true)) {
            return 'Paquete devuelto por paquetería';
        }

        if ($order->relationLoaded('claims') && $order->claims->isNotEmpty()) {
            foreach ($order->claims as $claim) {
                $type = mb_strtolower((string) ($claim->type ?? ''));
                $claimStage = mb_strtolower((string) ($claim->stage ?? ''));
                if (str_contains($type, 'return') || str_contains($claimStage, 'return') || str_contains($type, 'devolucion')) {
                    return 'Reclamo / Devolución en Mercado Libre';
                }
            }
        }

        return null;
    }

    /**
     * Precarga masiva en memoria de catálogos, cuentas, perfiles fiscales y envíos compartidos.
     *
     * @param  Collection<int, MeliOrder>  $orders
     */
    protected function preloadRelationsForOrders(Collection $orders): void
    {
        $allSkus = [];
        $allMlms = [];
        $allSyscomIds = [];
        $allAccountIds = [];
        $allShippingIds = [];

        foreach ($orders as $order) {
            if ($order->meli_account_id) {
                $allAccountIds[(int) $order->meli_account_id] = true;
            }

            $shipId = trim((string) ($order->shipping_id ?: data_get($order->raw, 'shipping.id') ?: ''));
            if ($shipId !== '') {
                $allShippingIds[$shipId] = true;
            }

            if (! $order->relationLoaded('items')) {
                continue;
            }

            foreach ($order->items as $item) {
                $sku = trim((string) $item->sku);
                $mlm = trim((string) $item->item_id);
                if ($sku !== '') {
                    $allSkus[$sku] = true;
                    $syscomId = $this->extractSyscomIdFromSku($sku);
                    if ($syscomId !== null) {
                        $allSyscomIds[$syscomId] = true;
                    }
                }
                if ($mlm !== '') {
                    $allMlms[$mlm] = true;
                }
            }
        }

        $uniqueSkus = array_keys($allSkus);
        $uniqueMlms = array_keys($allMlms);
        $uniqueSyscomIds = array_keys($allSyscomIds);
        $uniqueAccountIds = array_keys($allAccountIds);
        $uniqueShippingIds = array_keys($allShippingIds);

        $queues = ! empty($uniqueMlms)
            ? SyscomMeliQueue::query()
                ->whereIn('mlm', $uniqueMlms)
                ->select(['id', 'mlm', 'syscom_product_id'])
                ->get()
            : collect();

        $this->preloadedData['queuesByMlm'] = $queues->keyBy('mlm');

        $queueProdIds = $queues->pluck('syscom_product_id')->filter()->unique()->values()->all();

        $this->preloadedData['syscomProductsByModel'] = ! empty($uniqueSkus)
            ? SyscomProduct::query()->whereIn('modelo', $uniqueSkus)->get()->keyBy('modelo')
            : collect();

        try {
            $this->preloadedData['syscomProductsBySyscomId'] = ! empty($uniqueSyscomIds)
                ? SyscomProduct::query()
                    ->whereIn('syscom_producto_id', $uniqueSyscomIds)
                    ->get()
                    ->keyBy(fn (SyscomProduct $p) => (string) $p->syscom_producto_id)
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['syscomProductsBySyscomId'] = collect();
        }

        $this->preloadedData['syscomProductsById'] = ! empty($queueProdIds)
            ? SyscomProduct::query()->whereIn('id', $queueProdIds)->get()->keyBy('id')
            : collect();

        $this->preloadedData['llantasBySku'] = ! empty($uniqueSkus)
            ? Llanta::query()->whereIn('sku', $uniqueSkus)->get()->groupBy(fn (Llanta $l) => mb_strtoupper(trim((string) $l->sku)))
            : collect();

        $this->preloadedData['llantasByMlm'] = ! empty($uniqueMlms)
            ? Llanta::query()->whereIn('MLM', $uniqueMlms)->get()->groupBy(fn (Llanta $l) => mb_strtoupper(trim((string) $l->MLM)))
            : collect();

        // Corregido: la columna en producto_compuestos es `MLM` (mayúsculas)
        $this->preloadedData['compuestosByMlm'] = ! empty($uniqueMlms)
            ? ProductoCompuesto::query()
                ->whereIn('MLM', $uniqueMlms)
                ->with('llanta')
                ->get()
                ->groupBy(fn (ProductoCompuesto $c) => mb_strtoupper(trim((string) $c->MLM)))
            : collect();

        try {
            $this->preloadedData['compuestosBySku'] = ! empty($uniqueSkus)
                ? ProductoCompuesto::query()
                    ->whereIn('sku', $uniqueSkus)
                    ->with('llanta')
                    ->get()
                    ->groupBy(fn (ProductoCompuesto $c) => mb_strtoupper(trim((string) $c->sku)))
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['compuestosBySku'] = collect();
        }

        try {
            $this->preloadedData['llantaAliasBySku'] = ! empty($uniqueSkus)
                ? LlantaSkuAlias::query()
                    ->whereIn('sku_alias', $uniqueSkus)
                    ->with('llanta')
                    ->get()
                    ->groupBy(fn (LlantaSkuAlias $a) => mb_strtoupper(trim((string) $a->sku_alias)))
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['llantaAliasBySku'] = collect();
        }

        try {
            $pubCols = $this->hasColumnCached('meli_publications', 'raw')
                ? ['id', 'meli_account_id', 'mlm', 'llanta_id', 'raw']
                : ['id', 'meli_account_id', 'mlm', 'llanta_id'];

            $this->preloadedData['meliPubsByAccountAndMlm'] = (! empty($uniqueMlms) && ! empty($uniqueAccountIds) && $this->hasTableCached('meli_publications'))
                ? MeliPublication::query()
                    ->select($pubCols)
                    ->whereIn('meli_account_id', $uniqueAccountIds)
                    ->whereIn('mlm', $uniqueMlms)
                    ->with('llanta')
                    ->get()
                    ->groupBy(fn (MeliPublication $p) => ((int) $p->meli_account_id).'|'.mb_strtoupper(trim((string) $p->mlm)))
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['meliPubsByAccountAndMlm'] = collect();
        }

        try {
            $this->preloadedData['inventorySkus'] = (! empty($uniqueSkus) && $this->hasTableCached('inventory_products'))
                ? InventoryProduct::query()->whereIn('sku', $uniqueSkus)->pluck('sku')->flip()->all()
                : [];
        } catch (\Throwable) {
            $this->preloadedData['inventorySkus'] = [];
        }

        try {
            $listingCol = $this->hasColumnCached('inventory_channel_links', 'external_listing_id')
                ? 'external_listing_id'
                : ($this->hasColumnCached('inventory_channel_links', 'remote_listing_id') ? 'remote_listing_id' : null);

            $this->preloadedData['inventoryMlms'] = (! empty($uniqueMlms) && $listingCol !== null)
                ? InventoryChannelLink::query()->whereIn($listingCol, $uniqueMlms)->pluck($listingCol)->flip()->all()
                : [];
        } catch (\Throwable) {
            $this->preloadedData['inventoryMlms'] = [];
        }

        try {
            $this->preloadedData['meliAccountsById'] = (! empty($uniqueAccountIds) && $this->hasTableCached('meli_accounts'))
                ? MeliAccount::query()->whereIn('id', $uniqueAccountIds)->get(['id', 'nickname', 'meli_user_id', 'is_default'])->keyBy('id')
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['meliAccountsById'] = collect();
        }

        try {
            $this->preloadedData['taxProfilesByAccountId'] = (! empty($uniqueAccountIds) && $this->hasTableCached('meli_account_tax_profiles'))
                ? MeliAccountTaxProfile::query()->whereIn('meli_account_id', $uniqueAccountIds)->get()->keyBy('meli_account_id')
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['taxProfilesByAccountId'] = collect();
        }

        // Precargar únicamente órdenes hermanas para shipping_id que REALMENTE aparecen >1 vez en BD
        // (evita hidratar nuevamente 250 payloads raw JSON por cada chunk para envíos individuales)
        $sharedByShipping = [];
        if (! empty($uniqueShippingIds) && $this->hasColumnCached('meli_orders', 'shipping_id')) {
            try {
                $multiShippingIds = DB::table('meli_orders')
                    ->select('shipping_id')
                    ->whereIn('shipping_id', $uniqueShippingIds)
                    ->groupBy('shipping_id')
                    ->havingRaw('COUNT(*) > 1')
                    ->pluck('shipping_id')
                    ->map(static fn ($s): string => trim((string) $s))
                    ->filter(static fn (string $s): bool => $s !== '')
                    ->values()
                    ->all();

                if ($multiShippingIds !== []) {
                    $siblingOrders = MeliOrder::query()
                        ->whereIn('shipping_id', $multiShippingIds)
                        ->with('items:id,meli_order_id,quantity,unit_price')
                        ->get(['id', 'order_id', 'shipping_id', 'raw']);

                    foreach ($siblingOrders as $sib) {
                        $sid = trim((string) ($sib->shipping_id ?? ''));
                        if ($sid === '') {
                            continue;
                        }
                        $sharedByShipping[$sid][(string) $sib->order_id] = [
                            'order_id' => (string) $sib->order_id,
                            'gross_sale' => $this->resolveOrderGrossSale($sib),
                        ];
                    }
                }
            } catch (\Throwable) {
                $sharedByShipping = [];
            }
        }

        foreach ($orders as $order) {
            $sid = trim((string) ($order->shipping_id ?: data_get($order->raw, 'shipping.id') ?: ''));
            if ($sid !== '') {
                $sharedByShipping[$sid][(string) $order->order_id] = [
                    'order_id' => (string) $order->order_id,
                    'gross_sale' => $this->resolveOrderGrossSale($order),
                ];
            }
        }

        $this->preloadedData['sharedOrdersByShippingId'] = array_map(
            static fn (array $map): array => array_values($map),
            $sharedByShipping
        );

        try {
            $orderIds = $orders->pluck('id')->filter()->values()->all();
            $this->preloadedData['reconciliationsByOrderId'] = (! empty($orderIds) && $this->hasTableCached('meli_order_financial_reconciliations'))
                ? MeliOrderFinancialReconciliation::query()->whereIn('meli_order_id', $orderIds)->get()->keyBy('meli_order_id')
                : collect();
        } catch (\Throwable) {
            $this->preloadedData['reconciliationsByOrderId'] = collect();
        }

        try {
            $orderIds = $orders->pluck('id')->filter()->values()->all();
            if (! empty($orderIds) && $this->hasTableCached('return_cases')) {
                $rcRelations = ['items', 'movements'];
                if ($this->hasTableCached('return_case_item_inspections')) {
                    $rcRelations[] = 'items.inspections';
                }
                $this->preloadedData['returnCasesByOrderId'] = ReturnCase::query()
                    ->whereIn('meli_order_id', $orderIds)
                    ->with($rcRelations)
                    ->get()
                    ->groupBy('meli_order_id');
            } else {
                $this->preloadedData['returnCasesByOrderId'] = collect();
            }
        } catch (\Throwable) {
            $this->preloadedData['returnCasesByOrderId'] = collect();
        }
    }

    /**
     * @return Collection<int, ReturnCase>
     */
    protected function resolveReturnCasesForOrder(MeliOrder $order): Collection
    {
        if (isset($this->preloadedData['returnCasesByOrderId'])) {
            return $this->preloadedData['returnCasesByOrderId']->get($order->id, collect());
        }

        if (! Schema::hasTable('return_cases')) {
            return collect();
        }

        $relations = ['items', 'movements'];
        if (Schema::hasTable('return_case_item_inspections')) {
            $relations[] = 'items.inspections';
        }

        return ReturnCase::query()->where('meli_order_id', $order->id)->with($relations)->get();
    }

    protected function resolveFinancialReconciliation(MeliOrder $order): ?MeliOrderFinancialReconciliation
    {
        if (isset($this->preloadedData['reconciliationsByOrderId'])) {
            return $this->preloadedData['reconciliationsByOrderId']->get($order->id);
        }

        if (! Schema::hasTable('meli_order_financial_reconciliations')) {
            return null;
        }

        return MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->first();
    }

    protected function resolveOrderGrossSale(MeliOrder $order): float
    {
        $raw = is_array($order->raw) ? $order->raw : [];
        $grossSale = (float) data_get($raw, 'total_amount', 0);
        if ($grossSale <= 0 && $order->relationLoaded('items') && $order->items->isNotEmpty()) {
            $grossSale = (float) $order->items->sum(fn (MeliOrderItem $i) => ((float) $i->unit_price) * ((int) $i->quantity));
        }

        return round(max(0.0, $grossSale), 2);
    }

    /**
     * @return list<array{order_id:string,gross_sale:float}>
     */
    protected function sharedOrdersForShippingId(string $shippingId): array
    {
        if ($shippingId === '') {
            return [];
        }

        if (isset($this->preloadedData['sharedOrdersByShippingId'][$shippingId])) {
            return $this->preloadedData['sharedOrdersByShippingId'][$shippingId];
        }

        if (! Schema::hasColumn('meli_orders', 'shipping_id')) {
            return [];
        }

        $siblings = MeliOrder::query()
            ->where('shipping_id', $shippingId)
            ->with('items:id,meli_order_id,quantity,unit_price')
            ->get(['id', 'order_id', 'shipping_id', 'raw']);

        $result = [];
        foreach ($siblings as $sib) {
            $result[] = [
                'order_id' => (string) $sib->order_id,
                'gross_sale' => $this->resolveOrderGrossSale($sib),
            ];
        }

        return $result;
    }

    protected function sharedOrdersCountForShippingId(string $shippingId): int
    {
        $count = count($this->sharedOrdersForShippingId($shippingId));

        return max(1, $count);
    }

    protected function resolveTaxProfileForOrder(MeliOrder $order): ?MeliAccountTaxProfile
    {
        $accountId = (int) ($order->meli_account_id ?? 0);
        if ($accountId <= 0) {
            return null;
        }

        if (isset($this->preloadedData['taxProfilesByAccountId'])) {
            return $this->preloadedData['taxProfilesByAccountId']->get($accountId);
        }

        if (! Schema::hasTable('meli_account_tax_profiles')) {
            return null;
        }

        return MeliAccountTaxProfile::query()->where('meli_account_id', $accountId)->first();
    }

    protected function resolveAccountNickname(MeliOrder $order): ?string
    {
        $accountId = (int) ($order->meli_account_id ?? 0);
        if ($accountId <= 0) {
            return null;
        }

        if (isset($this->preloadedData['meliAccountsById'])) {
            $acc = $this->preloadedData['meliAccountsById']->get($accountId);
            if ($acc) {
                return $acc->nickname ?: ('Cuenta #'.$acc->id);
            }
        }

        $acc = MeliAccount::query()->find($accountId, ['id', 'nickname']);

        return $acc ? ($acc->nickname ?: ('Cuenta #'.$acc->id)) : null;
    }

    /**
     * @return list<array{id:int,nickname:string,meli_user_id:string,is_default:bool,has_tax_profile:bool}>
     */
    public function listAvailableAccounts(?User $user = null): array
    {
        if (! $this->hasTableCached('meli_accounts')) {
            return [];
        }

        $hasTaxTable = $this->hasTableCached('meli_account_tax_profiles');
        $query = MeliAccount::query()->orderByDesc('is_default')->orderBy('nickname')->orderBy('id');
        if ($user !== null && ! $user->isAdmin()) {
            $query->where('user_id', $user->id);
        }
        if ($hasTaxTable) {
            $query->with('taxProfile');
        }

        return $query->get()->map(function (MeliAccount $acc) use ($hasTaxTable): array {
            $profile = $hasTaxTable ? $acc->taxProfile : null;

            return [
                'id' => (int) $acc->id,
                'nickname' => (string) ($acc->nickname ?: ('Cuenta #'.$acc->id)),
                'meli_user_id' => (string) ($acc->meli_user_id ?? ''),
                'is_default' => (bool) $acc->is_default,
                'has_tax_profile' => (bool) ($profile && $profile->enabled),
            ];
        })->values()->all();
    }

    /**
     * Extrae tags de publicaciones precargadas para la orden (evita N+1 en MeliSaleModalityClassifier).
     *
     * @return array{tags: list<string>}|null
     */
    protected function resolvePreloadedPublicationMetaForOrder(MeliOrder $order): ?array
    {
        if (! isset($this->preloadedData['meliPubsByAccountAndMlm'])) {
            return null;
        }

        $tags = [];
        $accountId = (int) ($order->meli_account_id ?? 0);
        if ($accountId > 0 && $order->relationLoaded('items')) {
            foreach ($order->items as $it) {
                $mlm = mb_strtoupper(trim((string) $it->item_id));
                if ($mlm === '') {
                    continue;
                }
                $pubs = $this->preloadedData['meliPubsByAccountAndMlm']->get($accountId.'|'.$mlm, collect());
                foreach ($pubs as $pub) {
                    $pRaw = is_array($pub->raw) ? $pub->raw : [];
                    foreach ((array) ($pRaw['tags'] ?? []) as $t) {
                        if (is_scalar($t) && trim((string) $t) !== '') {
                            $tags[] = (string) $t;
                        }
                    }
                }
            }
        }

        return ['tags' => array_values(array_unique($tags))];
    }

    protected function hasTableCached(string $table): bool
    {
        $key = 'table:'.$table;
        if (! array_key_exists($key, $this->schemaCache)) {
            $this->schemaCache[$key] = Schema::hasTable($table);
        }

        return (bool) $this->schemaCache[$key];
    }

    protected function hasColumnCached(string $table, string $column): bool
    {
        $key = 'col:'.$table.':'.$column;
        if (! array_key_exists($key, $this->schemaCache)) {
            $this->schemaCache[$key] = $this->hasTableCached($table) && Schema::hasColumn($table, $column);
        }

        return (bool) $this->schemaCache[$key];
    }

    /**
     * @return array<string, int>
     */
    protected function getMeliOrderColumnsCached(): array
    {
        $key = 'cols:meli_orders';
        if (! array_key_exists($key, $this->schemaCache)) {
            try {
                $this->schemaCache[$key] = array_flip(Schema::getColumnListing('meli_orders'));
            } catch (\Throwable) {
                $this->schemaCache[$key] = [];
            }
        }

        return $this->schemaCache[$key];
    }

    /**
     * @return list<string>
     */
    protected function resolveSelectColumnsForMeliOrders(): array
    {
        $existingCols = $this->getMeliOrderColumnsCached();
        $desiredCols = [
            'id',
            'meli_account_id',
            'order_id',
            'pack_id',
            'display_id',
            'shipping_id',
            'status',
            'shipping_status',
            'shipping_mode',
            'delivery_type',
            'syscom_order_folio',
            'syscom_order_synced_at',
            'syscom_order_cancelled_at',
            'syscom_order_raw',
            'shipping_raw',
            'seller_shipping_cost',
            'seller_shipping_cost_source',
            'seller_shipping_cost_synced_at',
            'raw',
            'created_at',
        ];

        return ! empty($existingCols)
            ? array_values(array_filter($desiredCols, fn (string $c) => isset($existingCols[$c])))
            : ['id', 'order_id', 'status', 'shipping_status', 'syscom_order_folio', 'syscom_order_synced_at', 'syscom_order_cancelled_at', 'syscom_order_raw', 'raw', 'created_at'];
    }

    protected function extractSyscomIdFromSku(string $sku): ?string
    {
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }

        $prefix = (string) config('syscom.sku_prefix', 'SYSCOM');
        $pattern = '/^'.preg_quote($prefix, '/').'-(\d+)(?:-(?:2|4))?$/i';
        if (preg_match($pattern, $sku, $m)) {
            return (string) $m[1];
        }

        return null;
    }

    protected function extractSyscomKitPiecesFromSku(string $sku): int
    {
        $sku = trim($sku);
        $prefix = (string) config('syscom.sku_prefix', 'SYSCOM');
        $pattern = '/^'.preg_quote($prefix, '/').'-\d+-(2|4)$/i';
        if (preg_match($pattern, $sku, $m)) {
            return (int) $m[1];
        }

        return 1;
    }

    /**
     * Resuelve el tipo de cambio USD/MXN exclusivamente desde caché o fallback configurado (sin HTTP externo).
     */
    protected function resolveExchangeRate(): float
    {
        if ($this->cachedExchangeRate !== null) {
            return $this->cachedExchangeRate;
        }

        try {
            $cached = Cache::get('syscom_tipo_cambio');
            if (is_numeric($cached) && (float) $cached > 0) {
                $this->cachedExchangeRate = (float) $cached;

                return $this->cachedExchangeRate;
            }
        } catch (\Throwable $e) {
            Log::warning('SYSCOM tipo_cambio cache fallback en ProfitabilityService: '.$e->getMessage());
        }

        $this->cachedExchangeRate = (float) config('syscom.tc_fallback', config('syscom.tipo_cambio_fallback', 17.5));

        return $this->cachedExchangeRate;
    }

    protected function safeUsdToMxnWithIva(float $usd): float
    {
        if ($usd <= 0) {
            return 0.0;
        }

        $tc = $this->resolveExchangeRate();
        $iva = max(0.0, (float) config('syscom.iva_pct', 16));

        return round($usd * $tc * (1 + $iva / 100), 4);
    }

    /**
     * @return array<string, mixed>
     */
    protected function fallbackOrderProfitability(MeliOrder $order, float $fallbackFeePct = 15.0): array
    {
        $grossSale = $this->resolveOrderGrossSale($order);
        $meliFee = round($grossSale * ($fallbackFeePct / 100), 2);

        return [
            'id' => $order->id,
            'meli_account_id' => $order->meli_account_id !== null ? (int) $order->meli_account_id : null,
            'account_nickname' => $this->resolveAccountNickname($order),
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ?: null,
            'display_id' => $order->display_id ?: (string) $order->order_id,
            'shipping_id' => $order->shipping_id ?: null,
            'created_at' => $order->created_at?->format('d/m/Y H:i'),
            'date_raw' => $order->created_at?->toDateString(),
            'channel' => 'otro',
            'channel_label' => 'Estimado',
            'sale_modality' => MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION,
            'sale_modality_confidence' => MeliSaleModalityClassifier::CONFIDENCE_AMBIGUOUS,
            'sale_modality_label' => 'Pendiente clasificación',
            'sale_modality_source' => 'fallback_error',
            'sale_modality_signals' => [],
            'revenue_basis' => 'unclassified',
            'revenue_basis_label' => 'Pendiente clasificación',
            'listing_price' => null,
            'order_paid_amount' => null,
            'buyer_paid_amount' => null,
            'seller_revenue' => $grossSale,
            'ml_borne_commission' => null,
            'ml_borne_shipping' => null,
            'status' => $order->status ?? 'closed',
            'shipping_status' => $order->shipping_status ?? '—',
            'is_cancelled_or_returned' => false,
            'return_financial_status' => null,
            'cancellation_reason' => null,
            'syscom_order_folio' => $order->syscom_order_folio,
            'title' => $order->items->first()?->title ?? 'Pedido #'.$order->order_id,
            'sku' => $order->items->first()?->sku ?? '—',
            'quantity' => 1,
            'physical_units' => 1,
            'gross_sale' => $grossSale,
            'product_cost' => null,
            'cost_status' => 'unknown',
            'cost_source' => 'fallback_error',
            'cost_has_historical_evidence' => false,
            'syscom_order_cancelled' => $order->syscom_order_cancelled_at !== null,
            'syscom_original_cost' => null,
            'meli_fee' => $meliFee,
            'meli_fee_pct' => $grossSale > 0 ? round(($meliFee / $grossSale) * 100, 2) : 0.0,
            'meli_fee_is_exact' => false,
            'meli_fee_source' => $grossSale > 0 ? 'hypothesis_15pct' : 'unknown',
            'meli_fee_is_hypothesis' => $grossSale > 0,
            'meli_fee_label' => $grossSale > 0 ? ('Hipótesis '.round($fallbackFeePct, 2).'% (sin evidencia ML)') : 'Comisión desconocida',
            'shipping_fee' => null,
            'shipping_cost_status' => 'unknown',
            'shipping_total_shipment_cost' => null,
            'shipping_shared_orders_count' => 1,
            'shipping_is_prorated' => false,
            'isr_fee' => null,
            'iva_fee' => null,
            'taxes_fee' => null,
            'tax_status' => 'unknown',
            'tax_source' => 'fallback_error',
            'meli_net_received' => null,
            'meli_net_received_pct' => null,
            'operating_profit_estimated' => null,
            'operating_margin_pct' => null,
            'total_deductions' => null,
            'net_sale' => $grossSale,
            'net_profit' => null,
            'profit_margin_pct' => null,
            'is_pending_reconciliation' => true,
            'has_syscom_raw' => false,
            'commission_original' => null,
            'commission_bonus' => null,
            'commission_net' => null,
            'shipping_outbound' => null,
            'shipping_bonus' => null,
            'shipping_return_informed' => null,
            'shipping_return_reconciled' => null,
            'tax_iva_original' => null,
            'tax_iva_refunded' => null,
            'tax_isr_original' => null,
            'tax_isr_refunded' => null,
            'return_status' => 'none',
            'money_status' => null,
            'reconciliation_status' => 'pending',
            'has_cross_month_adjustments' => false,
            'unclassified_events_count' => 0,
            'has_incomplete_source_data' => true,
        ];
    }

    protected function findSyscomProduct(string $sku, string $mlm): ?SyscomProduct
    {
        $syscomId = $this->extractSyscomIdFromSku($sku);

        if ($syscomId !== null && isset($this->preloadedData['syscomProductsBySyscomId'])) {
            $p = $this->preloadedData['syscomProductsBySyscomId']->get($syscomId);
            if ($p) {
                return $p;
            }
        }

        if ($sku !== '' && isset($this->preloadedData['syscomProductsByModel'])) {
            $p = $this->preloadedData['syscomProductsByModel']->get($sku);
            if ($p) {
                return $p;
            }
        }

        if ($mlm !== '' && isset($this->preloadedData['queuesByMlm'])) {
            $queue = $this->preloadedData['queuesByMlm']->get($mlm);
            if ($queue && $queue->syscom_product_id && isset($this->preloadedData['syscomProductsById'])) {
                $p = $this->preloadedData['syscomProductsById']->get($queue->syscom_product_id);
                if ($p) {
                    return $p;
                }
            }
        }

        $cacheKey = "syscom:{$sku}:{$mlm}";
        if (array_key_exists($cacheKey, $this->syscomProductCache)) {
            return $this->syscomProductCache[$cacheKey];
        }

        $prod = null;
        if ($syscomId !== null) {
            try {
                $prod = SyscomProduct::query()->where('syscom_producto_id', $syscomId)->first();
            } catch (\Throwable) {
                $prod = null;
            }
        }

        if (! $prod && $sku !== '') {
            $prod = SyscomProduct::query()->where('modelo', $sku)->first();
        }

        if (! $prod && $mlm !== '') {
            $queue = SyscomMeliQueue::query()->where('mlm', $mlm)->with('product')->first();
            $prod = $queue?->product;
        }

        $this->syscomProductCache[$cacheKey] = $prod;

        return $prod;
    }

    protected function findProductoCompuesto(string $sku, string $mlm): ?ProductoCompuesto
    {
        $skuKey = mb_strtoupper(trim($sku));
        $mlmKey = mb_strtoupper(trim($mlm));

        if ($mlmKey !== '' && isset($this->preloadedData['compuestosByMlm'])) {
            $matches = $this->preloadedData['compuestosByMlm']->get($mlmKey);
            if ($matches instanceof Collection && $matches->isNotEmpty()) {
                return $matches->first();
            }
        }

        if ($skuKey !== '' && isset($this->preloadedData['compuestosBySku'])) {
            $matches = $this->preloadedData['compuestosBySku']->get($skuKey);
            if ($matches instanceof Collection && $matches->isNotEmpty()) {
                return $matches->first();
            }
        }

        $cacheKey = "compuesto:{$skuKey}:{$mlmKey}";
        if (array_key_exists($cacheKey, $this->compuestoCache)) {
            return $this->compuestoCache[$cacheKey];
        }

        $compuesto = null;
        if ($mlm !== '') {
            $compuesto = ProductoCompuesto::query()->where('MLM', $mlm)->with('llanta')->first();
        }

        if (! $compuesto && $sku !== '') {
            $compuesto = ProductoCompuesto::query()->where('sku', $sku)->with('llanta')->first();
        }

        $this->compuestoCache[$cacheKey] = $compuesto;

        return $compuesto;
    }

    protected function findLlanta(string $sku, string $mlm): ?Llanta
    {
        $skuKey = mb_strtoupper(trim($sku));
        $mlmKey = mb_strtoupper(trim($mlm));

        if ($skuKey !== '' && isset($this->preloadedData['llantasBySku'])) {
            $matches = $this->preloadedData['llantasBySku']->get($skuKey);
            if ($matches instanceof Collection && $matches->isNotEmpty()) {
                return $matches->first();
            }
        }

        if ($skuKey !== '' && isset($this->preloadedData['llantaAliasBySku'])) {
            $matches = $this->preloadedData['llantaAliasBySku']->get($skuKey);
            if ($matches instanceof Collection && $matches->isNotEmpty()) {
                $first = $matches->first(fn (LlantaSkuAlias $a) => $a->llanta !== null);
                if ($first?->llanta) {
                    return $first->llanta;
                }
            }
        }

        if ($mlmKey !== '' && isset($this->preloadedData['llantasByMlm'])) {
            $matches = $this->preloadedData['llantasByMlm']->get($mlmKey);
            if ($matches instanceof Collection && $matches->isNotEmpty()) {
                return $matches->first();
            }
        }

        $cacheKey = "llanta:{$skuKey}:{$mlmKey}";
        if (array_key_exists($cacheKey, $this->llantaCache)) {
            return $this->llantaCache[$cacheKey];
        }

        $llanta = null;
        if ($sku !== '') {
            $llanta = Llanta::query()->where('sku', $sku)->first();
        }

        if (! $llanta && $sku !== '') {
            $alias = LlantaSkuAlias::query()->where('sku_alias', $sku)->with('llanta')->first();
            $llanta = $alias?->llanta;
        }

        if (! $llanta && $mlm !== '') {
            $llanta = Llanta::query()->where('MLM', $mlm)->first();
        }

        $this->llantaCache[$cacheKey] = $llanta;

        return $llanta;
    }

    protected function hasAccountScopedLlantaPublication(MeliOrder $order, string $mlm): bool
    {
        $accountId = (int) ($order->meli_account_id ?? 0);
        $mlmNorm = mb_strtoupper(trim($mlm));
        if ($accountId <= 0 || $mlmNorm === '') {
            return false;
        }

        if (isset($this->preloadedData['meliPubsByAccountAndMlm'])) {
            $pubs = $this->preloadedData['meliPubsByAccountAndMlm']->get($accountId.'|'.$mlmNorm);

            return $pubs instanceof Collection && $pubs->contains(fn (MeliPublication $p) => $p->llanta !== null);
        }

        return MeliPublication::query()
            ->where('meli_account_id', $accountId)
            ->where('mlm', $mlm)
            ->whereHas('llanta')
            ->exists();
    }

    /**
     * Corrección A (PASO 5.3): Resolución estricta de entidad de llanta (compuesto o individual)
     * por SKU, alias, MLM y meli_publications acotado por meli_account_id, con detección de
     * conflictos entre identificadores y ambigüedad múltiple.
     *
     * @return array{
     *   status: 'resolved'|'conflict'|'ambiguous'|'not_found',
     *   entity_type: 'compuesto'|'llanta'|null,
     *   compuesto: ?ProductoCompuesto,
     *   llanta: ?Llanta,
     *   source: string
     * }
     */
    protected function resolveTireEntityStrictly(MeliOrder $order, string $sku, string $mlm): array
    {
        $skuTrim = trim($sku);
        $mlmTrim = trim($mlm);
        $skuKey = mb_strtoupper($skuTrim);
        $mlmKey = mb_strtoupper($mlmTrim);
        $accountId = (int) ($order->meli_account_id ?? 0);

        // 1. Recolectar candidatos de ProductoCompuesto (MLM y SKU)
        $compuestosByMlm = collect();
        if ($mlmKey !== '') {
            $compuestosByMlm = isset($this->preloadedData['compuestosByMlm'])
                ? ($this->preloadedData['compuestosByMlm']->get($mlmKey) ?? collect())
                : ProductoCompuesto::query()->where('MLM', $mlmTrim)->with('llanta')->get();
        }

        $compuestosBySku = collect();
        if ($skuKey !== '') {
            $compuestosBySku = isset($this->preloadedData['compuestosBySku'])
                ? ($this->preloadedData['compuestosBySku']->get($skuKey) ?? collect())
                : ProductoCompuesto::query()->where('sku', $skuTrim)->with('llanta')->get();
        }

        $compMlmIds = $compuestosByMlm->pluck('id')->unique()->values();
        $compSkuIds = $compuestosBySku->pluck('id')->unique()->values();

        if ($compMlmIds->count() > 1 || $compSkuIds->count() > 1) {
            return [
                'status' => 'ambiguous',
                'entity_type' => null,
                'compuesto' => null,
                'llanta' => null,
                'source' => 'llanta_compuesto_ambiguous',
            ];
        }

        $matchedCompMlm = $compuestosByMlm->first();
        $matchedCompSku = $compuestosBySku->first();
        if ($matchedCompMlm && $matchedCompSku && (int) $matchedCompMlm->id !== (int) $matchedCompSku->id) {
            return [
                'status' => 'conflict',
                'entity_type' => null,
                'compuesto' => null,
                'llanta' => null,
                'source' => 'llanta_compuesto_sku_mlm_conflict',
            ];
        }
        $matchedCompuesto = $matchedCompMlm ?? $matchedCompSku;

        // 2. Recolectar candidatos de Llanta (SKU, alias, MLM y meli_publications acotado por cuenta)
        $llantasBySku = collect();
        if ($skuKey !== '') {
            $llantasBySku = isset($this->preloadedData['llantasBySku'])
                ? ($this->preloadedData['llantasBySku']->get($skuKey) ?? collect())
                : Llanta::query()->where('sku', $skuTrim)->get();
        }

        $aliasesBySku = collect();
        if ($skuKey !== '') {
            $aliasesBySku = isset($this->preloadedData['llantaAliasBySku'])
                ? ($this->preloadedData['llantaAliasBySku']->get($skuKey) ?? collect())
                : LlantaSkuAlias::query()->where('sku_alias', $skuTrim)->with('llanta')->get();
        }
        $llantasByAlias = $aliasesBySku->map(fn (LlantaSkuAlias $a) => $a->llanta)->filter()->unique('id')->values();

        $llantasByMlm = collect();
        if ($mlmKey !== '') {
            $llantasByMlm = isset($this->preloadedData['llantasByMlm'])
                ? ($this->preloadedData['llantasByMlm']->get($mlmKey) ?? collect())
                : Llanta::query()->where('MLM', $mlmTrim)->get();
        }

        $llantasByPub = collect();
        if ($mlmKey !== '' && $accountId > 0) {
            $pubs = isset($this->preloadedData['meliPubsByAccountAndMlm'])
                ? ($this->preloadedData['meliPubsByAccountAndMlm']->get($accountId.'|'.$mlmKey) ?? collect())
                : MeliPublication::query()
                    ->where('meli_account_id', $accountId)
                    ->where('mlm', $mlmTrim)
                    ->with('llanta')
                    ->get();
            $llantasByPub = $pubs->map(fn (MeliPublication $p) => $p->llanta)->filter()->unique('id')->values();
        }

        // 3. Verificar ambigüedad dentro de cada señal individual
        if ($llantasBySku->pluck('id')->unique()->count() > 1) {
            return ['status' => 'ambiguous', 'entity_type' => null, 'compuesto' => null, 'llanta' => null, 'source' => 'llanta_sku_ambiguous'];
        }
        if ($llantasByAlias->count() > 1) {
            return ['status' => 'ambiguous', 'entity_type' => null, 'compuesto' => null, 'llanta' => null, 'source' => 'llanta_alias_ambiguous'];
        }
        if ($llantasByMlm->pluck('id')->unique()->count() > 1) {
            return ['status' => 'ambiguous', 'entity_type' => null, 'compuesto' => null, 'llanta' => null, 'source' => 'llanta_mlm_ambiguous'];
        }
        if ($llantasByPub->count() > 1) {
            return ['status' => 'ambiguous', 'entity_type' => null, 'compuesto' => null, 'llanta' => null, 'source' => 'llanta_publication_ambiguous'];
        }

        $lSku = $llantasBySku->first();
        $lAlias = $llantasByAlias->first();
        $lMlm = $llantasByMlm->first();
        $lPub = $llantasByPub->first();

        $llantaCandidates = collect([$lSku, $lAlias, $lMlm, $lPub])->filter()->unique('id')->values();

        // 4. Conflicto compuesto vs llanta individual
        if ($matchedCompuesto !== null && $llantaCandidates->isNotEmpty()) {
            return [
                'status' => 'conflict',
                'entity_type' => null,
                'compuesto' => null,
                'llanta' => null,
                'source' => 'llanta_individual_vs_compuesto_conflict',
            ];
        }

        if ($matchedCompuesto !== null) {
            return [
                'status' => 'resolved',
                'entity_type' => 'compuesto',
                'compuesto' => $matchedCompuesto,
                'llanta' => null,
                'source' => $matchedCompMlm ? 'llanta_compuesto_mlm' : 'llanta_compuesto_sku',
            ];
        }

        // 5. Conflicto entre señales de llanta individual (ej. SKU apunta a Llanta A y MLM/publicación a Llanta B)
        if ($llantaCandidates->count() > 1) {
            return [
                'status' => 'conflict',
                'entity_type' => null,
                'compuesto' => null,
                'llanta' => null,
                'source' => 'llanta_sku_mlm_conflict',
            ];
        }

        if ($llantaCandidates->count() === 1) {
            $llanta = $llantaCandidates->first();
            $source = match (true) {
                $lSku !== null => 'llanta_catalog_sku',
                $lAlias !== null => 'llanta_catalog_alias',
                $lMlm !== null => 'llanta_catalog_mlm',
                default => 'llanta_meli_publication_account',
            };

            return [
                'status' => 'resolved',
                'entity_type' => 'llanta',
                'compuesto' => null,
                'llanta' => $llanta,
                'source' => $source,
            ];
        }

        return [
            'status' => 'not_found',
            'entity_type' => null,
            'compuesto' => null,
            'llanta' => null,
            'source' => 'llanta_unknown',
        ];
    }

    /**
     * Suma una métrica nullable en centavos exactos sobre órdenes activas sin presentar desconocidos como $0.00.
     * Si existen órdenes activas y ninguna tiene dato conocido, devuelve null.
     *
     * @param  Collection<int, array<string, mixed>>  $orders
     */
    protected function sumNullableMetricCents(Collection $orders, string $field): ?int
    {
        if ($orders->isEmpty()) {
            return 0;
        }

        $hasKnown = false;
        $totalCents = 0;
        foreach ($orders as $o) {
            if (($o[$field] ?? null) !== null) {
                $hasKnown = true;
                $totalCents += (int) round(((float) $o[$field]) * 100);
            }
        }

        return $hasKnown ? $totalCents : null;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     */
    protected function sumMetricCents(Collection $orders, string $field): int
    {
        $totalCents = 0;
        foreach ($orders as $o) {
            $totalCents += (int) round(((float) ($o[$field] ?? 0.0)) * 100);
        }

        return $totalCents;
    }

    /**
     * Suma una métrica nullable sobre órdenes activas sin presentar desconocidos como $0.00.
     * Si existen órdenes activas y ninguna tiene dato conocido, devuelve null.
     *
     * @param  Collection<int, array<string, mixed>>  $orders
     */
    protected function sumNullableMetric(Collection $orders, string $field): ?float
    {
        $cents = $this->sumNullableMetricCents($orders, $field);

        return $cents !== null ? round($cents / 100, 2) : null;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array<string, mixed>
     */
    protected function aggregateMetrics(Collection $orders, float $commissionPct, string $commissionBase): array
    {
        $totalOrders = $orders->count();
        $cancelledOrders = $orders->filter(fn (array $o) => (bool) ($o['is_cancelled_or_returned'] ?? false));
        $deliveredOrders = $orders->filter(fn (array $o) => ! (bool) ($o['is_cancelled_or_returned'] ?? false));
        $deliveredCount = $deliveredOrders->count();

        // PASO 5.10.4: Las divisiones administrativas vinculadas (pack_splitted) no duplican venta bruta ni exposición de devoluciones
        $nonAdminSplitCancelledOrders = $cancelledOrders->filter(
            fn (array $o): bool => ($o['economic_cancellation_type'] ?? null) !== SplitPackReconciliationService::TYPE_ADMIN_SPLIT_LINKED
        );
        $nonAdminSplitOrders = $orders->filter(
            fn (array $o): bool => ($o['economic_cancellation_type'] ?? null) !== SplitPackReconciliationService::TYPE_ADMIN_SPLIT_LINKED
        );

        $centsToFloat = static fn (?int $cents): ?float => $cents !== null ? round($cents / 100, 2) : null;

        $grossSalesCents = $this->sumMetricCents($nonAdminSplitOrders, 'gross_sale');
        $returnsAmountCents = $this->sumMetricCents($nonAdminSplitCancelledOrders, 'gross_sale');
        $netSalesCents = $this->sumMetricCents($deliveredOrders, 'gross_sale');

        $productCostCents = $this->sumNullableMetricCents($deliveredOrders, 'product_cost');
        $meliFeesCents = $this->sumMetricCents($deliveredOrders, 'meli_fee');
        $shippingFeesCents = $this->sumNullableMetricCents($deliveredOrders, 'shipping_fee');
        $isrFeesCents = $this->sumNullableMetricCents($deliveredOrders, 'isr_fee');
        $ivaFeesCents = $this->sumNullableMetricCents($deliveredOrders, 'iva_fee');
        $taxesFeesCents = $this->sumNullableMetricCents($deliveredOrders, 'taxes_fee');
        $meliNetReceivedCents = $this->sumNullableMetricCents($deliveredOrders, 'meli_net_received');

        $grossSalesTotal = round($grossSalesCents / 100, 2);
        $returnsAmountTotal = round($returnsAmountCents / 100, 2);
        $netSalesTotal = round($netSalesCents / 100, 2);
        $productCostTotal = $centsToFloat($productCostCents);
        $meliFeesTotal = round($meliFeesCents / 100, 2);
        $shippingFeesTotal = $centsToFloat($shippingFeesCents);
        $isrFeesTotal = $centsToFloat($isrFeesCents);
        $ivaFeesTotal = $centsToFloat($ivaFeesCents);
        $taxesFeesTotal = $centsToFloat($taxesFeesCents);
        $meliNetReceivedTotal = $centsToFloat($meliNetReceivedCents);

        $knownMeliNetOrders = $deliveredOrders->filter(fn (array $o): bool => ($o['meli_net_received'] ?? null) !== null);
        $knownMeliNetSales = round($this->sumMetricCents($knownMeliNetOrders, 'gross_sale') / 100, 2);
        $meliNetReceivedPct = ($meliNetReceivedTotal !== null && $knownMeliNetSales > 0)
            ? round(($meliNetReceivedTotal / $knownMeliNetSales) * 100, 2)
            : null;

        // P0-01: Cuadre exacto en centavos del universo con utilidad operativa calculable vs ventas activas totales
        $operatingCalculableOrders = $deliveredOrders->filter(fn (array $o): bool => ($o['operating_profit_estimated'] ?? null) !== null);
        $operatingExcludedOrders = $deliveredOrders->filter(fn (array $o): bool => ($o['operating_profit_estimated'] ?? null) === null);

        $opCalcSalesCents = $this->sumMetricCents($operatingCalculableOrders, 'gross_sale');
        $opCalcCostCents = $this->sumMetricCents($operatingCalculableOrders, 'product_cost');
        $opCalcMeliFeesCents = $this->sumMetricCents($operatingCalculableOrders, 'meli_fee');
        $opCalcShippingCents = $this->sumMetricCents($operatingCalculableOrders, 'shipping_fee');
        $operatingProfitCents = $this->sumNullableMetricCents($deliveredOrders, 'operating_profit_estimated');
        $operatingProfitTotal = $centsToFloat($operatingProfitCents);

        // Identidad verificada en centavos sobre el subconjunto calculable:
        // opCalcSales - opCalcCost - opCalcMeliFees - opCalcShipping === operatingProfitCents
        // P1-03: si existen ventas activas pero ninguna tiene utilidad calculable, marcar explícitamente como no evaluable (null, NO 0).
        $opIsEvaluable = $operatingCalculableOrders->isNotEmpty();
        $opCalcFormulaCents = $opIsEvaluable
            ? ($opCalcSalesCents - $opCalcCostCents - $opCalcMeliFeesCents - $opCalcShippingCents)
            : ($deliveredCount === 0 ? 0 : null);
        $opFormulaDeltaCents = ($operatingProfitCents !== null && $opCalcFormulaCents !== null)
            ? ($operatingProfitCents - $opCalcFormulaCents)
            : ($deliveredCount === 0 ? 0 : null);
        $opEvaluationStatus = match (true) {
            $deliveredCount === 0 => 'no_applicable_orders',
            ! $opIsEvaluable => 'not_evaluable',
            $opFormulaDeltaCents === 0 => 'exact_match',
            default => 'delta_detected',
        };

        // Puente explícito frente a la resta de totales globales de las ventas activas
        $opExclSalesCents = $this->sumMetricCents($operatingExcludedOrders, 'gross_sale');
        $opExclCostCents = $this->sumNullableMetricCents($operatingExcludedOrders, 'product_cost');
        $opExclMeliFeesCents = $this->sumMetricCents($operatingExcludedOrders, 'meli_fee');
        $opExclShippingCents = $this->sumNullableMetricCents($operatingExcludedOrders, 'shipping_fee');
        $activeArithmeticCents = ($productCostCents !== null && $shippingFeesCents !== null)
            ? ($netSalesCents - $productCostCents - $meliFeesCents - $shippingFeesCents)
            : null;
        $bridgeCents = ($operatingProfitCents !== null && $activeArithmeticCents !== null)
            ? ($operatingProfitCents - $activeArithmeticCents)
            : ($deliveredCount === 0 ? 0 : null);

        $opExclusionReasons = [];
        foreach ($operatingExcludedOrders as $excl) {
            $reason = match (true) {
                (bool) ($excl['has_orphan_bonus_without_original_charge'] ?? false) => 'orphan_bonus_without_original_charge',
                in_array($excl['reconciliation_status'] ?? '', ['unclassified_events', 'disputed', 'return_pending_physical'], true) => 'reconciliation_'.($excl['reconciliation_status'] ?? 'pending'),
                ($excl['sale_modality'] ?? '') === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION => 'pending_modality_classification',
                ($excl['product_cost'] ?? null) === null => 'missing_acquisition_cost',
                ($excl['shipping_fee'] ?? null) === null => 'missing_shipping_cost',
                default => 'blocked_definitive_profit',
            };
            if (! isset($opExclusionReasons[$reason])) {
                $opExclusionReasons[$reason] = ['count' => 0, 'sales_cents' => 0];
            }
            $opExclusionReasons[$reason]['count']++;
            $opExclusionReasons[$reason]['sales_cents'] += (int) round(((float) ($excl['gross_sale'] ?? 0.0)) * 100);
        }
        $opExclusionReasonsFormatted = [];
        foreach ($opExclusionReasons as $k => $v) {
            $opExclusionReasonsFormatted[$k] = [
                'count' => $v['count'],
                'sales_amount' => round($v['sales_cents'] / 100, 2),
            ];
        }

        $knownOperatingSales = round($opCalcSalesCents / 100, 2);
        $operatingMarginPct = ($operatingProfitTotal !== null && $knownOperatingSales > 0)
            ? round(($operatingProfitTotal / $knownOperatingSales) * 100, 2)
            : null;

        $totalDeductions = ($productCostCents !== null && $shippingFeesCents !== null && $taxesFeesCents !== null)
            ? round(($productCostCents + $meliFeesCents + $shippingFeesCents + $taxesFeesCents) / 100, 2)
            : null;

        // P0-02: Separación explícita de cobertura del subconjunto de Flujo Neto (con información fiscal disponible)
        $cashflowCalculableOrders = $deliveredOrders->filter(fn (array $o): bool => ($o['net_profit'] ?? null) !== null);
        $cashflowExcludedOrders = $deliveredOrders->filter(fn (array $o): bool => ($o['net_profit'] ?? null) === null);
        $netProfitCents = $this->sumNullableMetricCents($deliveredOrders, 'net_profit');
        $netProfitTotal = $centsToFloat($netProfitCents);

        $cfSalesCents = $this->sumMetricCents($cashflowCalculableOrders, 'gross_sale');
        $cfOperatingSubsetCents = $cashflowCalculableOrders->isEmpty()
            ? ($deliveredCount === 0 ? 0 : null)
            : $this->sumMetricCents($cashflowCalculableOrders, 'operating_profit_estimated');
        $cfTaxesSubsetCents = $cashflowCalculableOrders->isEmpty()
            ? ($deliveredCount === 0 ? 0 : null)
            : $this->sumMetricCents($cashflowCalculableOrders, 'taxes_fee');
        $cfIvaSubsetCents = $cashflowCalculableOrders->isEmpty()
            ? ($deliveredCount === 0 ? 0 : null)
            : $this->sumMetricCents($cashflowCalculableOrders, 'iva_fee');
        $cfIsrSubsetCents = $cashflowCalculableOrders->isEmpty()
            ? ($deliveredCount === 0 ? 0 : null)
            : $this->sumMetricCents($cashflowCalculableOrders, 'isr_fee');

        $knownProfitSales = round($cfSalesCents / 100, 2);
        $overallMarginPct = ($netProfitTotal !== null && $knownProfitSales > 0)
            ? round(($netProfitTotal / $knownProfitSales) * 100, 2)
            : null;

        $opOrdersCoveragePct = $deliveredCount > 0 ? round(($operatingCalculableOrders->count() / $deliveredCount) * 100, 2) : 100.0;
        $opSalesCoveragePct = $netSalesCents > 0 ? round(($opCalcSalesCents / $netSalesCents) * 100, 2) : 100.0;

        $cfIncludedCount = $cashflowCalculableOrders->count();
        $cfExcludedCount = $cashflowExcludedOrders->count();
        $cfOrdersCoveragePct = $deliveredCount > 0 ? round(($cfIncludedCount / $deliveredCount) * 100, 2) : 100.0;
        $cfSalesCoveragePct = $netSalesCents > 0 ? round(($cfSalesCents / $netSalesCents) * 100, 2) : 100.0;
        $cfIsPartial = $deliveredCount > 0 && $cfExcludedCount > 0;
        $cfWarning = $cfIsPartial
            ? "Flujo neto parcial: solo {$cfIncludedCount} de {$deliveredCount} ventas activas ({$cfOrdersCoveragePct}%) cuentan con retenciones fiscales disponibles. Las {$cfExcludedCount} órdenes restantes no se extrapolan ni se asumen en $0."
            : null;

        $operatingReconciliation = [
            'active_orders_count' => $deliveredCount,
            'calculable_orders_count' => $operatingCalculableOrders->count(),
            'excluded_orders_count' => $operatingExcludedOrders->count(),
            'is_evaluable' => $opIsEvaluable || $deliveredCount === 0,
            'evaluation_status' => $opEvaluationStatus,
            'calculable_sales_net' => round($opCalcSalesCents / 100, 2),
            'calculable_product_cost' => round($opCalcCostCents / 100, 2),
            'calculable_meli_fees' => round($opCalcMeliFeesCents / 100, 2),
            'calculable_shipping_fees' => round($opCalcShippingCents / 100, 2),
            'calculable_operating_profit' => $operatingProfitTotal,
            'formula_delta_cents' => $opFormulaDeltaCents,
            'active_arithmetic_operating_profit' => $centsToFloat($activeArithmeticCents),
            'excluded_sales_net' => round($opExclSalesCents / 100, 2),
            'excluded_product_cost' => $centsToFloat($opExclCostCents),
            'excluded_meli_fees' => round($opExclMeliFeesCents / 100, 2),
            'excluded_shipping_fees' => $centsToFloat($opExclShippingCents),
            'bridge_cents' => $bridgeCents,
            'bridge_amount' => $centsToFloat($bridgeCents),
            'has_bridge_difference' => ($bridgeCents !== null && $bridgeCents !== 0) || $operatingExcludedOrders->isNotEmpty(),
            'exclusion_reasons' => $opExclusionReasonsFormatted,
        ];

        $coverage = [
            'operating' => [
                'included_count' => $operatingCalculableOrders->count(),
                'excluded_count' => $operatingExcludedOrders->count(),
                'total_active_count' => $deliveredCount,
                'orders_coverage_pct' => $opOrdersCoveragePct,
                'sales_included' => $knownOperatingSales,
                'sales_total_active' => $netSalesTotal,
                'sales_coverage_pct' => $opSalesCoveragePct,
                'operating_profit_total' => $operatingProfitTotal,
                'margin_pct' => $operatingMarginPct,
                'is_partial' => $deliveredCount > 0 && $operatingExcludedOrders->isNotEmpty(),
            ],
            'cashflow' => [
                'included_count' => $cfIncludedCount,
                'excluded_count' => $cfExcludedCount,
                'total_active_count' => $deliveredCount,
                'orders_coverage_pct' => $cfOrdersCoveragePct,
                'sales_included' => $knownProfitSales,
                'sales_total_active' => $netSalesTotal,
                'sales_coverage_pct' => $cfSalesCoveragePct,
                'operating_profit_subset' => $centsToFloat($cfOperatingSubsetCents),
                'taxes_subset' => $centsToFloat($cfTaxesSubsetCents),
                'iva_subset' => $centsToFloat($cfIvaSubsetCents),
                'isr_subset' => $centsToFloat($cfIsrSubsetCents),
                'net_cashflow_subset' => $netProfitTotal,
                'margin_pct' => $overallMarginPct,
                'is_partial' => $cfIsPartial,
                'warning' => $cfWarning,
            ],
        ];

        // P0-01, P0-02, P0-04, P1-01, P1-03:
        // Desglose compacto y disjunto de ganancias verificadas vs estimadas, pérdidas definitivas en base económica,
        // clasificación disjunta de devoluciones y preservación estricta de valores desconocidos (sin umbral arbitrario 50%).
        $verifiedOpOrders = $operatingCalculableOrders->filter(fn (array $o): bool => (bool) ($o['is_verified_operating'] ?? false));
        $estimatedOnlyOpOrders = $operatingCalculableOrders->filter(fn (array $o): bool => ! (bool) ($o['is_verified_operating'] ?? false));

        $verifiedOpCents = $this->sumMetricCents($verifiedOpOrders, 'operating_profit_estimated');
        $estimatedOnlyOpCents = $this->sumMetricCents($estimatedOnlyOpOrders, 'operating_profit_estimated');

        // P0-02: separar utilidades positivas verificadas vs pérdidas verificadas en ventas activas
        $verifiedPositiveProfitCents = 0;
        $verifiedPositiveProfitCount = 0;
        $verifiedActiveLossesCents = 0;
        $verifiedActiveLossesCount = 0;
        foreach ($verifiedOpOrders as $vo) {
            $opC = (int) round(((float) $vo['operating_profit_estimated']) * 100);
            if ($opC >= 0) {
                $verifiedPositiveProfitCents += $opC;
                $verifiedPositiveProfitCount++;
            } else {
                $verifiedActiveLossesCents += abs($opC);
                $verifiedActiveLossesCount++;
            }
        }

        // P0-02: pérdidas definitivas adicionales provenientes de cancelaciones/devoluciones (sin duplicar ventas activas verificadas)
        // y recuperaciones confirmadas de mercancía / proveedor (solo cuando existe evidencia confirmada en consolidado)
        $returnsDefinitiveLossCents = 0;
        $returnsDefinitiveLossCount = 0;
        $confirmedMerchandiseRecoveryCents = 0;
        foreach ($orders as $ord) {
            $cons = is_array($ord['consolidated'] ?? null) ? $ord['consolidated'] : null;
            if ($cons === null) {
                continue;
            }
            if (! (bool) ($ord['is_verified_operating'] ?? false)) {
                $defLoss = $cons['definitive_loss_cents'] ?? null;
                if (is_int($defLoss) && $defLoss > 0) {
                    $returnsDefinitiveLossCents += $defLoss;
                    $returnsDefinitiveLossCount++;
                }
            }
            $recAsset = $cons['recoverable_merchandise_asset_cents'] ?? null;
            if (is_int($recAsset) && $recAsset > 0) {
                $confirmedMerchandiseRecoveryCents += $recAsset;
            }
            $provRec = $cons['provider_monetary_recoveries_cents'] ?? null;
            if (is_int($provRec) && $provRec > 0) {
                $confirmedMerchandiseRecoveryCents += $provRec;
            }
        }

        $confirmedLossCents = $verifiedActiveLossesCents + $returnsDefinitiveLossCents;
        $confirmedLossCount = $verifiedActiveLossesCount + $returnsDefinitiveLossCount;

        $estimatedLossCents = 0;
        $estimatedLossCount = 0;
        foreach ($estimatedOnlyOpOrders as $eo) {
            $opC = (int) round(((float) $eo['operating_profit_estimated']) * 100);
            if ($opC < 0) {
                $estimatedLossCents += abs($opC);
                $estimatedLossCount++;
            }
        }

        // P1-01 + PASO 5.10.4: Clasificación real de cancelaciones/devoluciones en 8 conjuntos estrictamente DISJUNTOS (0 doble conteo)
        $returnsClassification = [
            'administrative_split_pack_linked' => ['orders_count' => 0, 'gross_amount_cents' => 0],
            'administrative_split_pack_pending_link' => ['orders_count' => 0, 'gross_amount_cents' => 0],
            'cancellations_without_confirmed_purchase' => ['orders_count' => 0, 'gross_amount_cents' => 0, 'estimated_catalog_cost_cents' => 0],
            'cancellations_without_proven_loss' => ['orders_count' => 0, 'gross_amount_cents' => 0],
            'pending_physical_recovery' => ['orders_count' => 0, 'gross_amount_cents' => 0, 'also_pending_financial_count' => 0],
            'pending_financial_resolution' => ['orders_count' => 0, 'gross_amount_cents' => 0],
            'resolved_with_definitive_loss' => ['orders_count' => 0, 'gross_amount_cents' => 0, 'definitive_loss_cents' => 0],
            'resolved_without_loss' => ['orders_count' => 0, 'gross_amount_cents' => 0],
        ];
        $economicBlockerStates = [
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_CLASIFICACION,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_DATOS_ML,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_DEVOLUCION,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_INSPECCION,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_PROVEEDOR,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_EVIDENCIA_COSTO,
            OrderConsolidatedEconomicsService::QUALITY_REABIERTA_AJUSTES,
        ];
        $physicalPendingStates = [
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_DEVOLUCION,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_INSPECCION,
        ];
        $financialPendingStates = [
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_PROVEEDOR,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_DATOS_ML,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_EVIDENCIA_COSTO,
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO,
            OrderConsolidatedEconomicsService::QUALITY_REABIERTA_AJUSTES,
        ];

        foreach ($cancelledOrders as $cOrd) {
            $grossC = (int) round(((float) ($cOrd['gross_sale'] ?? 0.0)) * 100);
            $econCancelType = $cOrd['economic_cancellation_type'] ?? null;

            // 1) Divisiones administrativas por paquete dividido (pack_splitted) -> nunca son devolución física automática
            if ($econCancelType === SplitPackReconciliationService::TYPE_ADMIN_SPLIT_LINKED) {
                $returnsClassification['administrative_split_pack_linked']['orders_count']++;
                $returnsClassification['administrative_split_pack_linked']['gross_amount_cents'] += $grossC;

                continue;
            }
            if ($econCancelType === SplitPackReconciliationService::TYPE_ADMIN_SPLIT_PENDING) {
                $returnsClassification['administrative_split_pack_pending_link']['orders_count']++;
                $returnsClassification['administrative_split_pack_pending_link']['gross_amount_cents'] += $grossC;

                continue;
            }

            $cons = is_array($cOrd['consolidated'] ?? null) ? $cOrd['consolidated'] : null;
            $pendingReasons = is_array($cons['pending_reasons'] ?? null) ? $cons['pending_reasons'] : [];
            $hasEconomicBlockers = array_intersect($pendingReasons, $economicBlockerStates) !== [];
            $opReconciled = $cons['operating_profit_reconciled_cents'] ?? null;
            $defLoss = $cons['definitive_loss_cents'] ?? null;
            $retStatus = (string) ($cOrd['return_status'] ?? 'none');
            $recStatus = (string) ($cOrd['reconciliation_status'] ?? 'pending');

            if ($cons !== null && $opReconciled !== null && ! $hasEconomicBlockers) {
                if (is_int($defLoss) && $defLoss > 0) {
                    $returnsClassification['resolved_with_definitive_loss']['orders_count']++;
                    $returnsClassification['resolved_with_definitive_loss']['gross_amount_cents'] += $grossC;
                    $returnsClassification['resolved_with_definitive_loss']['definitive_loss_cents'] += $defLoss;
                } else {
                    $returnsClassification['resolved_without_loss']['orders_count']++;
                    $returnsClassification['resolved_without_loss']['gross_amount_cents'] += $grossC;
                }

                continue;
            }

            $isPhysicalPending = $econCancelType === SplitPackReconciliationService::TYPE_PHYSICAL_RETURN_PENDING
                || array_intersect($pendingReasons, $physicalPendingStates) !== []
                || in_array($retStatus, ['label_generated', 'in_transit', 'refunded_pending_physical', 'delivered_pending_inspection', 'return_pending'], true);
            $isFinancialPending = array_intersect($pendingReasons, $financialPendingStates) !== []
                || $recStatus === 'disputed';

            if ($econCancelType === SplitPackReconciliationService::TYPE_CANCELLATION_NO_PURCHASE) {
                $returnsClassification['cancellations_without_confirmed_purchase']['orders_count']++;
                $returnsClassification['cancellations_without_confirmed_purchase']['gross_amount_cents'] += $grossC;
                if (($cOrd['estimated_catalog_cost'] ?? null) !== null) {
                    $returnsClassification['cancellations_without_confirmed_purchase']['estimated_catalog_cost_cents'] += (int) round(((float) $cOrd['estimated_catalog_cost']) * 100);
                }
            } elseif ($isPhysicalPending) {
                $returnsClassification['pending_physical_recovery']['orders_count']++;
                $returnsClassification['pending_physical_recovery']['gross_amount_cents'] += $grossC;
                if ($isFinancialPending) {
                    $returnsClassification['pending_physical_recovery']['also_pending_financial_count']++;
                }
            } elseif ($isFinancialPending) {
                $returnsClassification['pending_financial_resolution']['orders_count']++;
                $returnsClassification['pending_financial_resolution']['gross_amount_cents'] += $grossC;
            } else {
                $returnsClassification['cancellations_without_proven_loss']['orders_count']++;
                $returnsClassification['cancellations_without_proven_loss']['gross_amount_cents'] += $grossC;
            }
        }

        // Las divisiones administrativas ya vinculadas NO cuentan como devolución/cancelación pendiente
        $pendingReturnsCount = $returnsClassification['administrative_split_pack_pending_link']['orders_count']
            + $returnsClassification['cancellations_without_confirmed_purchase']['orders_count']
            + $returnsClassification['cancellations_without_proven_loss']['orders_count']
            + $returnsClassification['pending_physical_recovery']['orders_count']
            + $returnsClassification['pending_financial_resolution']['orders_count'];
        $pendingReturnsGrossCents = $returnsClassification['administrative_split_pack_pending_link']['gross_amount_cents']
            + $returnsClassification['cancellations_without_confirmed_purchase']['gross_amount_cents']
            + $returnsClassification['cancellations_without_proven_loss']['gross_amount_cents']
            + $returnsClassification['pending_physical_recovery']['gross_amount_cents']
            + $returnsClassification['pending_financial_resolution']['gross_amount_cents'];

        $returnsClassificationFormatted = [
            'administrative_split_pack_linked' => [
                'orders_count' => $returnsClassification['administrative_split_pack_linked']['orders_count'],
                'gross_amount' => round($returnsClassification['administrative_split_pack_linked']['gross_amount_cents'] / 100, 2),
            ],
            'administrative_split_pack_pending_link' => [
                'orders_count' => $returnsClassification['administrative_split_pack_pending_link']['orders_count'],
                'gross_amount' => round($returnsClassification['administrative_split_pack_pending_link']['gross_amount_cents'] / 100, 2),
            ],
            'cancellations_without_confirmed_purchase' => [
                'orders_count' => $returnsClassification['cancellations_without_confirmed_purchase']['orders_count'],
                'gross_amount' => round($returnsClassification['cancellations_without_confirmed_purchase']['gross_amount_cents'] / 100, 2),
                'estimated_catalog_cost' => round($returnsClassification['cancellations_without_confirmed_purchase']['estimated_catalog_cost_cents'] / 100, 2),
                'incurred_cost' => null,
            ],
            'cancellations_without_proven_loss' => [
                'orders_count' => $returnsClassification['cancellations_without_proven_loss']['orders_count'],
                'gross_amount' => round($returnsClassification['cancellations_without_proven_loss']['gross_amount_cents'] / 100, 2),
            ],
            'pending_physical_recovery' => [
                'orders_count' => $returnsClassification['pending_physical_recovery']['orders_count'],
                'gross_amount' => round($returnsClassification['pending_physical_recovery']['gross_amount_cents'] / 100, 2),
                'also_pending_financial_count' => $returnsClassification['pending_physical_recovery']['also_pending_financial_count'],
            ],
            'pending_financial_resolution' => [
                'orders_count' => $returnsClassification['pending_financial_resolution']['orders_count'],
                'gross_amount' => round($returnsClassification['pending_financial_resolution']['gross_amount_cents'] / 100, 2),
            ],
            'resolved_with_definitive_loss' => [
                'orders_count' => $returnsClassification['resolved_with_definitive_loss']['orders_count'],
                'gross_amount' => round($returnsClassification['resolved_with_definitive_loss']['gross_amount_cents'] / 100, 2),
                'definitive_loss_amount' => round($returnsClassification['resolved_with_definitive_loss']['definitive_loss_cents'] / 100, 2),
            ],
            'resolved_without_loss' => [
                'orders_count' => $returnsClassification['resolved_without_loss']['orders_count'],
                'gross_amount' => round($returnsClassification['resolved_without_loss']['gross_amount_cents'] / 100, 2),
            ],
            'total_cancelled_or_returned_count' => $cancelledOrders->count(),
            'total_pending_determination_count' => $pendingReturnsCount,
            'total_pending_determination_gross' => round($pendingReturnsGrossCents / 100, 2),
        ];

        $linkedSuccessorsInSet = $orders->filter(fn (array $o): bool => in_array($o['split_pack_role'] ?? 'none', ['successor_linked', 'successor_linked_with_return'], true));
        $linkedSuccessorsWithReturnCount = $orders->filter(fn (array $o): bool => ($o['split_pack_role'] ?? 'none') === 'successor_linked_with_return')->count();
        $possibleDuplicatePurchasesCount = $linkedSuccessorsInSet->filter(fn (array $o): bool => (bool) ($o['split_pack_possible_duplicate_purchase'] ?? false))->count();
        $additionalPurchaseConfirmedCount = $linkedSuccessorsInSet->filter(fn (array $o): bool => ($o['split_pack_additional_purchase_status'] ?? null) === SplitPackReconciliationService::ADDITIONAL_PURCHASE_CONFIRMED)->count();
        $totalSplitCostDiffCents = 0;
        $hasAnySplitCostDiff = false;
        foreach ($linkedSuccessorsInSet as $ls) {
            if (($ls['split_pack_cost_difference_cents'] ?? null) !== null) {
                $hasAnySplitCostDiff = true;
                $totalSplitCostDiffCents += (int) $ls['split_pack_cost_difference_cents'];
            }
        }
        $rejectedSplitRelations = $this->resolveApprovedSplitPackLinkMap()['rejected_relations'] ?? [];
        $splitPackSummary = [
            'total_split_pack_orders_count' => $returnsClassification['administrative_split_pack_linked']['orders_count']
                + $returnsClassification['administrative_split_pack_pending_link']['orders_count'],
            'linked_original_orders_count' => $returnsClassification['administrative_split_pack_linked']['orders_count'],
            'pending_link_orders_count' => $returnsClassification['administrative_split_pack_pending_link']['orders_count'],
            'linked_successor_orders_count' => $linkedSuccessorsInSet->count(),
            'linked_successors_with_return_count' => $linkedSuccessorsWithReturnCount,
            'possible_duplicate_purchases_count' => $possibleDuplicatePurchasesCount,
            'additional_purchase_confirmed_count' => $additionalPurchaseConfirmedCount,
            'rejected_relations_count' => count($rejectedSplitRelations),
            'rejected_relations' => $rejectedSplitRelations,
            'total_cost_difference_cents' => $hasAnySplitCostDiff ? $totalSplitCostDiffCents : null,
            'total_cost_difference' => $hasAnySplitCostDiff ? round($totalSplitCostDiffCents / 100, 2) : null,
            'cancellations_without_confirmed_purchase_count' => $returnsClassification['cancellations_without_confirmed_purchase']['orders_count'],
            'cancellations_without_confirmed_purchase_estimated_cost' => round($returnsClassification['cancellations_without_confirmed_purchase']['estimated_catalog_cost_cents'] / 100, 2),
        ];

        $eligibleOrders = $orders->filter(fn (array $o): bool => (bool) ($o['is_commission_eligible'] ?? false));
        $ineligibleOrders = $orders->filter(fn (array $o): bool => ! (bool) ($o['is_commission_eligible'] ?? false));
        $eligibleSalesCents = $this->sumMetricCents($eligibleOrders, 'gross_sale');
        $ineligibleSalesCents = $this->sumMetricCents($ineligibleOrders, 'gross_sale');

        // P0-02: Base económica neta verificada = positivas verificadas - pérdidas verificadas activas - pérdidas definitivas de devoluciones
        $hasVerifiedBase = $eligibleOrders->isNotEmpty() || $returnsDefinitiveLossCount > 0;
        $netVerifiedEconomicBaseCents = $hasVerifiedBase
            ? ($verifiedPositiveProfitCents - $verifiedActiveLossesCents - $returnsDefinitiveLossCents)
            : ($totalOrders === 0 ? 0 : null);

        $commissionExclusionSummary = [];
        foreach ($ineligibleOrders as $inOrd) {
            $reasons = is_array($inOrd['commission_exclusion_reasons'] ?? null) && $inOrd['commission_exclusion_reasons'] !== []
                ? $inOrd['commission_exclusion_reasons']
                : ['not_eligible'];
            $primaryReason = (string) $reasons[0];
            if (! isset($commissionExclusionSummary[$primaryReason])) {
                $commissionExclusionSummary[$primaryReason] = ['count' => 0, 'sales_cents' => 0];
            }
            $commissionExclusionSummary[$primaryReason]['count']++;
            $commissionExclusionSummary[$primaryReason]['sales_cents'] += (int) round(((float) ($inOrd['gross_sale'] ?? 0.0)) * 100);
        }
        $commissionExclusionFormatted = [];
        foreach ($commissionExclusionSummary as $reasonKey => $info) {
            $commissionExclusionFormatted[$reasonKey] = [
                'count' => $info['count'],
                'sales_amount' => round($info['sales_cents'] / 100, 2),
            ];
        }

        // P0-01: Eliminado el umbral arbitrario del 50%. Se separan cobertura, devoluciones pendientes, completitud y autorización oficial.
        $hasPendingReturnsOrLosses = $pendingReturnsCount > 0 || $operatingExcludedOrders->isNotEmpty();
        $eligibleOrdersCoveragePct = $deliveredCount > 0 ? round(($eligibleOrders->count() / $deliveredCount) * 100, 2) : null;
        $eligibleSalesCoveragePct = $netSalesCents > 0 ? round(($eligibleSalesCents / $netSalesCents) * 100, 2) : null;
        $periodCompleteness = match (true) {
            $totalOrders === 0 => 'empty',
            $deliveredCount > 0 && $eligibleOrders->count() === $deliveredCount && ! $hasPendingReturnsOrLosses => 'complete',
            $hasVerifiedBase => 'partial',
            default => 'none_verified',
        };
        $officialSettlementAuthorized = (bool) config('profitability.official_settlements_enabled', false);

        $profitBreakdown = [
            'operating_profit_verified' => [
                'amount' => $verifiedOpOrders->isNotEmpty() ? round($verifiedOpCents / 100, 2) : ($deliveredCount === 0 ? 0.0 : null),
                'orders_count' => $verifiedOpOrders->count(),
            ],
            'operating_profit_estimated_only' => [
                'amount' => $estimatedOnlyOpOrders->isNotEmpty() ? round($estimatedOnlyOpCents / 100, 2) : ($deliveredCount === 0 ? 0.0 : null),
                'orders_count' => $estimatedOnlyOpOrders->count(),
            ],
            'operating_profit_total' => [
                'amount' => $operatingProfitTotal,
                'orders_count' => $operatingCalculableOrders->count(),
            ],
            'economic_base_breakdown' => [
                'verified_positive_profit' => round($verifiedPositiveProfitCents / 100, 2),
                'verified_positive_orders_count' => $verifiedPositiveProfitCount,
                'verified_active_losses' => round($verifiedActiveLossesCents / 100, 2),
                'verified_active_losses_count' => $verifiedActiveLossesCount,
                'returns_definitive_losses' => round($returnsDefinitiveLossCents / 100, 2),
                'returns_definitive_losses_count' => $returnsDefinitiveLossCount,
                'confirmed_merchandise_recoveries' => round($confirmedMerchandiseRecoveryCents / 100, 2),
                'net_verified_economic_base' => $centsToFloat($netVerifiedEconomicBaseCents),
                'pending_unquantifiable_exposure_count' => $pendingReturnsCount,
                'pending_unquantifiable_exposure_gross' => round($pendingReturnsGrossCents / 100, 2),
            ],
            'confirmed_losses' => [
                'amount' => round($confirmedLossCents / 100, 2),
                'orders_count' => $confirmedLossCount,
            ],
            'estimated_losses' => [
                'amount' => round($estimatedLossCents / 100, 2),
                'orders_count' => $estimatedLossCount,
            ],
            'returns_pending_determination' => [
                'orders_count' => $pendingReturnsCount,
                'gross_amount' => round($pendingReturnsGrossCents / 100, 2),
            ],
            'returns_classification' => $returnsClassificationFormatted,
            'split_pack_summary' => $splitPackSummary,
            'commission_eligible' => [
                'base_amount' => $centsToFloat($netVerifiedEconomicBaseCents),
                'orders_count' => $eligibleOrders->count(),
                'has_verified_base' => $hasVerifiedBase,
                'orders_coverage_pct' => $eligibleOrdersCoveragePct,
                'sales_coverage_pct' => $eligibleSalesCoveragePct,
                'has_pending_returns_or_losses' => $hasPendingReturnsOrLosses,
                'period_completeness' => $periodCompleteness,
                'official_settlement_authorized' => $officialSettlementAuthorized,
                'excluded_orders_count' => $ineligibleOrders->count(),
                'excluded_sales_amount' => round($ineligibleSalesCents / 100, 2),
                'exclusion_reasons' => $commissionExclusionFormatted,
            ],
        ];

        $costUnknownCount = $deliveredOrders->filter(fn (array $o) => $o['cost_status'] === 'unknown')->count();
        $shippingUnknownCount = $deliveredOrders->filter(fn (array $o) => in_array($o['shipping_cost_status'], ['unknown', 'pending_classification'], true))->count();
        $taxesUnknownCount = $deliveredOrders->filter(fn (array $o) => in_array($o['tax_status'], ['unknown', 'reventa_pending_tax_evidence', 'pending_classification'], true))->count();

        $syscomOrdersInSet = $orders->filter(fn (array $o) => ($o['channel'] ?? '') === 'syscom');
        $syscomWithFolioCount = $syscomOrdersInSet->filter(fn (array $o) => (bool) ($o['has_syscom_folio'] ?? filled($o['syscom_order_folio'] ?? null)))->count();
        $syscomWithoutFolioCount = $syscomOrdersInSet->count() - $syscomWithFolioCount;

        $dataQuality = [
            'cost_confirmed_count' => $deliveredOrders->filter(fn (array $o) => $o['cost_status'] === 'confirmed')->count(),
            'cost_estimated_count' => $deliveredOrders->filter(fn (array $o) => $o['cost_status'] === 'estimated')->count(),
            'cost_unknown_count' => $costUnknownCount,
            'shipping_confirmed_count' => $deliveredOrders->filter(fn (array $o) => in_array($o['shipping_cost_status'], ['confirmed_billing', 'confirmed_api', 'confirmed_payload', 'confirmed_zero', 'reventa_ml_borne_confirmed'], true))->count(),
            'shipping_estimated_count' => $deliveredOrders->filter(fn (array $o) => $o['shipping_cost_status'] === 'estimated')->count(),
            'shipping_unknown_count' => $shippingUnknownCount,
            'taxes_real_count' => $deliveredOrders->filter(fn (array $o) => $o['tax_status'] === 'real')->count(),
            'taxes_estimated_count' => $deliveredOrders->filter(fn (array $o) => in_array($o['tax_status'], ['estimated_profile', 'confirmed_zero_profile'], true))->count(),
            'taxes_unknown_count' => $taxesUnknownCount,
            'conventional_orders_count' => $orders->filter(fn (array $o) => ($o['sale_modality'] ?? 'conventional') === MeliSaleModalityClassifier::MODALITY_CONVENTIONAL)->count(),
            'reventa_orders_count' => $orders->filter(fn (array $o) => ($o['sale_modality'] ?? '') === MeliSaleModalityClassifier::MODALITY_REVENTA)->count(),
            'pending_classification_orders_count' => $orders->filter(fn (array $o) => ($o['sale_modality'] ?? '') === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION)->count(),
            'pending_reconciliation_count' => $orders->filter(fn (array $o) => $o['is_pending_reconciliation'])->count(),
            'cancelled_returned_pending_count' => $cancelledOrders->count(),
            'missing_historical_cost_snapshot_count' => $deliveredOrders->filter(fn (array $o) => ! $o['cost_has_historical_evidence'])->count(),
            'hypothesis_fee_orders_count' => $orders->filter(fn (array $o) => (bool) ($o['meli_fee_is_hypothesis'] ?? false))->count(),
            'ledger_reconciled_count' => $orders->filter(fn (array $o) => ($o['reconciliation_status'] ?? 'pending') === 'platform_reconciled')->count(),
            'ledger_unclassified_events_orders_count' => $orders->filter(fn (array $o) => (int) ($o['unclassified_events_count'] ?? 0) > 0)->count(),
            'ledger_cross_month_orders_count' => $orders->filter(fn (array $o) => (bool) ($o['has_cross_month_adjustments'] ?? false))->count(),
            'ledger_return_pending_physical_count' => $orders->filter(fn (array $o) => ($o['reconciliation_status'] ?? 'pending') === 'return_pending_physical')->count(),
            'ledger_disputed_count' => $orders->filter(fn (array $o) => ($o['reconciliation_status'] ?? 'pending') === 'disputed')->count(),
            'orphan_bonus_orders_count' => $orders->filter(fn (array $o) => (bool) ($o['has_orphan_bonus_without_original_charge'] ?? false))->count(),
            'syscom_with_folio_count' => $syscomWithFolioCount,
            'syscom_without_folio_count' => $syscomWithoutFolioCount,
            'total_product_cost_is_partial' => $deliveredCount > 0 && $costUnknownCount > 0,
            'total_shipping_fees_is_partial' => $deliveredCount > 0 && $shippingUnknownCount > 0,
            'total_taxes_fees_is_partial' => $deliveredCount > 0 && $taxesUnknownCount > 0,
            'total_net_profit_is_partial' => $cfIsPartial,
        ];

        $ledgerTotals = [
            'commission_original' => $this->sumNullableMetric($orders, 'commission_original'),
            'commission_bonus' => $this->sumNullableMetric($orders, 'commission_bonus'),
            'commission_net' => $this->sumNullableMetric($orders, 'commission_net'),
            'shipping_outbound' => $this->sumNullableMetric($orders, 'shipping_outbound'),
            'shipping_bonus' => $this->sumNullableMetric($orders, 'shipping_bonus'),
            'shipping_return_informed' => $this->sumNullableMetric($orders, 'shipping_return_informed'),
            'shipping_return_reconciled' => $this->sumNullableMetric($orders, 'shipping_return_reconciled'),
            'tax_iva_original' => $this->sumNullableMetric($orders, 'tax_iva_original'),
            'tax_iva_refunded' => $this->sumNullableMetric($orders, 'tax_iva_refunded'),
            'tax_isr_original' => $this->sumNullableMetric($orders, 'tax_isr_original'),
            'tax_isr_refunded' => $this->sumNullableMetric($orders, 'tax_isr_refunded'),
        ];

        $baseMetrics = [
            'is_estimated_mode' => true,
            'total_orders_count' => $totalOrders,
            'delivered_orders_count' => $deliveredCount,
            'cancelled_returned_count' => $cancelledOrders->count(),
            'total_sales_gross' => $grossSalesTotal,
            'total_returns_amount' => $returnsAmountTotal,
            'total_sales_net' => $netSalesTotal,
            'total_product_cost' => $productCostTotal,
            'total_meli_fees' => $meliFeesTotal,
            'total_shipping_fees' => $shippingFeesTotal,
            'total_isr_fees' => $isrFeesTotal,
            'total_iva_fees' => $ivaFeesTotal,
            'total_taxes_fees' => $taxesFeesTotal,
            'total_meli_net_received' => $meliNetReceivedTotal,
            'meli_net_received_pct' => $meliNetReceivedPct,
            'total_operating_profit_estimated' => $operatingProfitTotal,
            'operating_margin_pct' => $operatingMarginPct,
            'total_deductions' => $totalDeductions,
            'total_net_profit' => $netProfitTotal,
            'profit_margin_pct' => $overallMarginPct,
            'operating_reconciliation' => $operatingReconciliation,
            'coverage' => $coverage,
            'profit_breakdown' => $profitBreakdown,
            'data_quality' => $dataQuality,
            'ledger' => $ledgerTotals,
        ];

        return $this->applyCommissionSimulation($baseMetrics, $commissionPct, $commissionBase);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array<string, mixed>
     */
    protected function aggregateChannelMetrics(Collection $orders): array
    {
        $total = $orders->count();
        $cancelled = $orders->filter(fn (array $o) => (bool) ($o['is_cancelled_or_returned'] ?? false));
        $active = $orders->filter(fn (array $o) => ! (bool) ($o['is_cancelled_or_returned'] ?? false));

        $gross = round($this->sumMetricCents($orders, 'gross_sale') / 100, 2);
        $returns = round($this->sumMetricCents($cancelled, 'gross_sale') / 100, 2);
        $netSales = round($this->sumMetricCents($active, 'gross_sale') / 100, 2);
        $cost = $this->sumNullableMetric($active, 'product_cost');
        $shippingCents = $this->sumNullableMetricCents($active, 'shipping_fee');
        $meliFeesCents = $this->sumMetricCents($active, 'meli_fee');
        $fees = $shippingCents !== null ? round(($meliFeesCents + $shippingCents) / 100, 2) : null;
        $taxes = $this->sumNullableMetric($active, 'taxes_fee');
        $meliReceived = $this->sumNullableMetric($active, 'meli_net_received');
        $operatingProfit = $this->sumNullableMetric($active, 'operating_profit_estimated');
        $profit = $this->sumNullableMetric($active, 'net_profit');
        $knownProfitSales = round($this->sumMetricCents($active->filter(fn (array $o): bool => ($o['net_profit'] ?? null) !== null), 'gross_sale') / 100, 2);
        $margin = ($profit !== null && $knownProfitSales > 0) ? round(($profit / $knownProfitSales) * 100, 2) : null;

        return [
            'total_orders' => $total,
            'active_orders' => $active->count(),
            'cancelled_orders' => $cancelled->count(),
            'gross_sales' => $gross,
            'returns_amount' => $returns,
            'net_sales' => $netSales,
            'product_cost' => $cost,
            'fees_and_shipping' => $fees,
            'taxes_fees' => $taxes,
            'meli_net_received' => $meliReceived,
            'operating_profit_estimated' => $operatingProfit,
            'net_profit' => $profit,
            'margin_pct' => $margin,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function calculateCommissionScenarios(float $netProfit, float $netSales, float $operatingProfit = 0.0): array
    {
        $rates = [3, 5, 8, 10, 12, 15, 20];
        $scenarios = [];

        foreach ($rates as $rate) {
            $userOnOperating = round(max(0, $operatingProfit) * ($rate / 100), 2);
            $companyOnOperating = round($operatingProfit - $userOnOperating, 2);

            $userOnProfit = round(max(0, $netProfit) * ($rate / 100), 2);
            $companyOnProfit = round($netProfit - $userOnProfit, 2);

            $userOnSales = round(max(0, $netSales) * ($rate / 100), 2);
            $companyOnSales = round($operatingProfit - $userOnSales, 2);

            $scenarios[] = [
                'rate_pct' => $rate,
                'on_operating_profit' => [
                    'user_commission' => $userOnOperating,
                    'company_net' => $companyOnOperating,
                ],
                'on_profit' => [
                    'user_commission' => $userOnProfit,
                    'company_net' => $companyOnProfit,
                ],
                'on_sales' => [
                    'user_commission' => $userOnSales,
                    'company_net' => $companyOnSales,
                ],
            ];
        }

        return $scenarios;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array<int, array<string, mixed>>
     */
    protected function buildTimeline(Collection $orders, Carbon $start, Carbon $end): array
    {
        $grouped = $orders->groupBy('date_raw');
        $timeline = [];

        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $dateKey = $cursor->toDateString();
            $dayOrders = $grouped->get($dateKey, collect());

            $dayDelivered = $dayOrders->filter(fn (array $o) => ! $o['is_cancelled_or_returned']);
            $dayCancelled = $dayOrders->filter(fn (array $o) => $o['is_cancelled_or_returned']);

            $timeline[] = [
                'date' => $cursor->format('d/m'),
                'date_full' => $dateKey,
                'sales' => round((float) $dayDelivered->sum('gross_sale'), 2),
                'returns' => round((float) $dayCancelled->sum('gross_sale'), 2),
                'cost' => round((float) $dayDelivered->sum(fn (array $o) => (float) ($o['product_cost'] ?? 0)), 2),
                'profit' => round((float) $dayDelivered->sum(fn (array $o) => (float) ($o['net_profit'] ?? 0)), 2),
                'orders_count' => $dayOrders->count(),
            ];

            $cursor->addDay();
        }

        return $timeline;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    protected function resolveDateRange(array $filters): array
    {
        $period = trim((string) ($filters['period'] ?? 'este_mes'));

        return match ($period) {
            'hoy' => [
                now()->startOfDay(),
                now()->endOfDay(),
                'Hoy ('.now()->format('d/m/Y').')',
            ],
            'esta_semana' => [
                now()->startOfWeek(),
                now()->endOfWeek(),
                'Esta semana ('.now()->startOfWeek()->format('d/m').' - '.now()->endOfWeek()->format('d/m').')',
            ],
            'mes_pasado' => [
                now()->subMonth()->startOfMonth(),
                now()->subMonth()->endOfMonth(),
                'Mes pasado ('.now()->subMonth()->translatedFormat('F Y').')',
            ],
            'ultimos_30' => [
                now()->subDays(29)->startOfDay(),
                now()->endOfDay(),
                'Últimos 30 días',
            ],
            'ultimos_90' => [
                now()->subDays(89)->startOfDay(),
                now()->endOfDay(),
                'Últimos 90 días',
            ],
            'anio_actual' => [
                now()->startOfYear(),
                now()->endOfYear(),
                'Año '.now()->year,
            ],
            'custom' => [
                ! empty($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : now()->startOfMonth(),
                ! empty($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : now()->endOfDay(),
                'Periodo personalizado',
            ],
            default => [
                now()->startOfMonth(),
                now()->endOfMonth(),
                'Este mes ('.now()->translatedFormat('F Y').')',
            ],
        };
    }

    protected function normalizeAccountFilter(mixed $value): string
    {
        $trimmed = trim((string) ($value ?? 'all'));
        if ($trimmed === '' || $trimmed === 'all') {
            return 'all';
        }

        return ctype_digit($trimmed) && (int) $trimmed > 0 ? $trimmed : 'all';
    }

    protected function resetRuntimeCaches(): void
    {
        $this->llantaCache = [];
        $this->compuestoCache = [];
        $this->syscomProductCache = [];
        $this->orderChannelCache = [];
        $this->preloadedData = [];
        $this->cachedExchangeRate = null;
        $this->splitPackLinkMap = null;
    }

    /**
     * Resuelve el mapa de relaciones explícitas y aprobadas de paquetes divididos (PASO 5.10.4).
     * Cuando `config('profitability.approved_split_pack_relations')` está vacío, ejecuta 0 consultas SQL.
     *
     * @return array{
     *     linked_originals: array<string, array<string, mixed>>,
     *     linked_successors: array<string, array<string, mixed>>,
     *     rejected_relations: list<array<string, mixed>>
     * }
     */
    protected function resolveApprovedSplitPackLinkMap(): array
    {
        if ($this->splitPackLinkMap !== null) {
            return $this->splitPackLinkMap;
        }

        $relations = config('profitability.approved_split_pack_relations', []);
        if (! is_array($relations) || $relations === []) {
            $this->splitPackLinkMap = [
                'linked_originals' => [],
                'linked_successors' => [],
                'rejected_relations' => [],
            ];

            return $this->splitPackLinkMap;
        }

        $orderIdsToLoad = [];
        foreach ($relations as $rel) {
            if (! is_array($rel)) {
                continue;
            }
            $orig = trim((string) ($rel['original_order_id'] ?? ''));
            if ($orig !== '') {
                $orderIdsToLoad[$orig] = $orig;
            }
            if (is_array($rel['successors'] ?? null)) {
                foreach ($rel['successors'] as $s) {
                    $sid = trim((string) ($s['order_id'] ?? ''));
                    if ($sid !== '') {
                        $orderIdsToLoad[$sid] = $sid;
                    }
                }
            }
        }

        if ($orderIdsToLoad === []) {
            $this->splitPackLinkMap = [
                'linked_originals' => [],
                'linked_successors' => [],
                'rejected_relations' => [],
            ];

            return $this->splitPackLinkMap;
        }

        $orders = MeliOrder::query()
            ->with(['items:id,meli_order_id,item_id,sku,title,quantity,unit_price'])
            ->whereIn('order_id', array_values($orderIdsToLoad))
            ->get();

        $splitSvc = $this->splitPackService ??= new SplitPackReconciliationService();
        $this->splitPackLinkMap = $splitSvc->buildApprovedLinkMap(
            orders: $orders,
            resolveHistoricalCostCents: function (MeliOrder $ord): ?int {
                $ch = $this->resolveOrderChannel($ord);
                $res = $this->resolveOrderCostDetail($ord, $ch);
                if (! ($res['has_historical_evidence'] ?? false) || ($res['amount'] ?? null) === null) {
                    return null;
                }

                return (int) round(((float) $res['amount']) * 100);
            },
            approvedRelationsOverride: $relations,
        );

        return $this->splitPackLinkMap;
    }

    /**
     * Devuelve el detalle auditable por pedido de las órdenes activas excluidas de la utilidad operativa
     * (evidencia del puente contable P1-02) sin almacenar listados masivos en la caché de indicadores.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function getOperatingBridgeAuditRows(array $filters = [], ?User $user = null): array
    {
        $cacheService = $this->profitabilityCache ?? app(ProfitabilityCacheService::class);
        $userScope = $cacheService->resolveUserScope($user);
        $scopedFilters = $filters;
        if ($userScope['accessible_account_ids'] !== null) {
            $scopedFilters['_accessible_account_ids'] = $userScope['accessible_account_ids'];
        }

        $auditRows = [];
        $this->forEachProcessedOrderChunk($scopedFilters, function (Collection $chunkAll, Collection $chunkFiltered) use (&$auditRows): void {
            foreach ($chunkFiltered as $row) {
                if ((bool) ($row['is_cancelled_or_returned'] ?? false)) {
                    continue;
                }
                if (($row['operating_profit_estimated'] ?? null) !== null) {
                    continue;
                }

                $auditRows[] = self::buildBridgeAuditRow($row);
            }
        });

        return $auditRows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function buildBridgeAuditRow(array $row): array
    {
        $reason = match (true) {
            (bool) ($row['has_orphan_bonus_without_original_charge'] ?? false) => 'orphan_bonus_without_original_charge',
            in_array($row['reconciliation_status'] ?? '', ['unclassified_events', 'disputed', 'return_pending_physical'], true) => 'reconciliation_'.($row['reconciliation_status'] ?? 'pending'),
            ($row['sale_modality'] ?? '') === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION => 'pending_modality_classification',
            ($row['product_cost'] ?? null) === null => 'missing_acquisition_cost',
            ($row['shipping_fee'] ?? null) === null => 'missing_shipping_cost',
            default => 'blocked_definitive_profit',
        };

        $gross = (float) ($row['gross_sale'] ?? 0.0);
        $cost = $row['product_cost'] ?? null;
        $fee = (float) ($row['meli_fee'] ?? 0.0);
        $ship = $row['shipping_fee'] ?? null;

        $arithmeticContribution = ($cost !== null && $ship !== null)
            ? round((
                ((int) round($gross * 100))
                - ((int) round(((float) $cost) * 100))
                - ((int) round($fee * 100))
                - ((int) round(((float) $ship) * 100))
            ) / 100, 2)
            : null;

        return [
            'order_id' => (string) ($row['order_id'] ?? ''),
            'account_nickname' => (string) ($row['account_nickname'] ?? '—'),
            'channel' => (string) ($row['channel_label'] ?? $row['channel'] ?? '—'),
            'exclusion_reason' => $reason,
            'gross_sale' => $gross,
            'product_cost' => $cost !== null ? (float) $cost : null,
            'meli_fee' => $fee,
            'shipping_fee' => $ship !== null ? (float) $ship : null,
            'bridge_arithmetic_contribution' => $arithmeticContribution,
        ];
    }

    /**
     * Ejecuta una auditoría de solo lectura comparando la clasificación anterior (sin raw.static_tags)
     * frente a la corregida (con raw.static_tags) reutilizando EXACTAMENTE el pipeline canónico
     * (prorrateo de envíos por packs, consolidado de devoluciones, pérdidas definitivas, recuperaciones,
     * coberturas y valores nullables) sin escribir en BD ni en caché.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function auditStaticTagsImpact(array $filters = []): array
    {
        $originalClassifier = $this->modalityClassifier;

        $collectWithClassifier = function (bool $allowStaticTags) use ($filters): array {
            $this->modalityClassifier = new MeliSaleModalityClassifier(allowStaticTagsDefault: $allowStaticTags);
            $this->resetRuntimeCaches();

            $rowsById = [];
            $meta = $this->forEachProcessedOrderChunk($filters, function (
                Collection $chunkAll,
                Collection $chunkFiltered,
            ) use (&$rowsById): void {
                foreach ($chunkFiltered as $row) {
                    $rowsById[(int) $row['id']] = $row;
                }
            });

            $payload = $this->computeSummaryPayload($filters);

            return [
                'metrics' => $payload['metrics'],
                'rows' => $rowsById,
                'meta' => $meta,
            ];
        };

        try {
            $before = $collectWithClassifier(false);
            $after = $collectWithClassifier(true);
        } finally {
            $this->modalityClassifier = $originalClassifier;
            $this->resetRuntimeCaches();
        }

        $beforeRows = $before['rows'];
        $afterRows = $after['rows'];
        $mBefore = $before['metrics'];
        $mAfter = $after['metrics'];

        $counts = [
            'total_orders' => count($afterRows),
            'with_static_tag_meli_resale' => 0,
            'already_reventa_confirmed' => 0,
            'already_reventa' => 0,
            'confidence_upgraded_probable_to_confirmed' => 0,
            'reclassified_conventional_to_reventa' => 0,
            'reclassified_pending_to_reventa' => 0,
            'reclassified_to_pending_contradictory' => 0,
            'transitioned_unknown_to_calculable_count' => 0,
            'comparable_both_calculable_count' => 0,
        ];

        $statusBreakdown = [
            'cancelled_count' => 0,
            'cancelled_revenue_cents' => 0,
            'disputed_count' => 0,
            'disputed_revenue_cents' => 0,
            'pending_delivery_count' => 0,
            'pending_delivery_revenue_cents' => 0,
        ];

        $affectedRevenueCents = 0;
        $comparableBeforeOpCents = 0;
        $comparableAfterOpCents = 0;
        $preservedBillingOrders = 0;
        $preservedBillingCents = 0;

        foreach ($afterRows as $id => $afterRow) {
            $beforeRow = $beforeRows[$id] ?? $afterRow;

            $afterSignals = is_array($afterRow['sale_modality_signals'] ?? null) ? $afterRow['sale_modality_signals'] : [];
            $hasStaticMeliResale = in_array('order_static_tag:meli_resale', $afterSignals, true);
            if ($hasStaticMeliResale) {
                $counts['with_static_tag_meli_resale']++;
            }

            $oldMod = (string) ($beforeRow['sale_modality'] ?? MeliSaleModalityClassifier::MODALITY_CONVENTIONAL);
            $newMod = (string) ($afterRow['sale_modality'] ?? MeliSaleModalityClassifier::MODALITY_CONVENTIONAL);
            $oldConf = (string) ($beforeRow['sale_modality_confidence'] ?? MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED);
            $newConf = (string) ($afterRow['sale_modality_confidence'] ?? MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED);
            $revCents = (int) round(((float) ($afterRow['gross_sale'] ?? 0.0)) * 100);

            if ($hasStaticMeliResale) {
                if ($oldMod === MeliSaleModalityClassifier::MODALITY_REVENTA && $newMod === MeliSaleModalityClassifier::MODALITY_REVENTA) {
                    $counts['already_reventa']++;
                    if ($oldConf === MeliSaleModalityClassifier::CONFIDENCE_PROBABLE && $newConf === MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED) {
                        $counts['confidence_upgraded_probable_to_confirmed']++;
                        $affectedRevenueCents += $revCents;
                    } else {
                        $counts['already_reventa_confirmed']++;
                    }
                } elseif ($oldMod === MeliSaleModalityClassifier::MODALITY_CONVENTIONAL && $newMod === MeliSaleModalityClassifier::MODALITY_REVENTA) {
                    $counts['reclassified_conventional_to_reventa']++;
                    $affectedRevenueCents += $revCents;
                } elseif ($oldMod === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION && $newMod === MeliSaleModalityClassifier::MODALITY_REVENTA) {
                    $counts['reclassified_pending_to_reventa']++;
                    $affectedRevenueCents += $revCents;
                } elseif ($newMod === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION && $oldMod !== $newMod) {
                    $counts['reclassified_to_pending_contradictory']++;
                    $affectedRevenueCents += $revCents;
                }
            }

            $isCancelled = (bool) ($afterRow['is_cancelled_or_returned'] ?? false);
            $recStatus = (string) ($afterRow['reconciliation_status'] ?? 'pending');
            $shipStatus = mb_strtolower(trim((string) ($afterRow['shipping_status'] ?? '')));

            if ($isCancelled) {
                $statusBreakdown['cancelled_count']++;
                $statusBreakdown['cancelled_revenue_cents'] += $revCents;
            } elseif ($recStatus === 'disputed') {
                $statusBreakdown['disputed_count']++;
                $statusBreakdown['disputed_revenue_cents'] += $revCents;
            } elseif (! in_array($shipStatus, ['delivered', '—', ''], true)) {
                $statusBreakdown['pending_delivery_count']++;
                $statusBreakdown['pending_delivery_revenue_cents'] += $revCents;
            }

            if (! $isCancelled) {
                $bOp = $beforeRow['operating_profit_estimated'] ?? null;
                $aOp = $afterRow['operating_profit_estimated'] ?? null;
                if ($bOp === null && $aOp !== null) {
                    $counts['transitioned_unknown_to_calculable_count']++;
                } elseif ($bOp !== null && $aOp !== null) {
                    $counts['comparable_both_calculable_count']++;
                    $comparableBeforeOpCents += (int) round(((float) $bOp) * 100);
                    $comparableAfterOpCents += (int) round(((float) $aOp) * 100);
                }
            }

            // Cargos reales de Billing preservados en pedidos Reventa
            if ($newMod === MeliSaleModalityClassifier::MODALITY_REVENTA) {
                $realComm = ($afterRow['meli_fee_source'] ?? '') === 'ml_billing' ? max(0.0, (float) ($afterRow['meli_fee'] ?? 0.0)) : 0.0;
                $realShip = ($afterRow['shipping_cost_status'] ?? '') === 'confirmed_billing' ? max(0.0, (float) ($afterRow['shipping_fee'] ?? 0.0)) : 0.0;
                $realCents = (int) round(($realComm + $realShip) * 100);
                if ($realCents > 0) {
                    $preservedBillingOrders++;
                    $preservedBillingCents += $realCents;
                }
            }
        }

        $extractSnapshot = static function (array $m): array {
            $econ = is_array($m['profit_breakdown']['economic_base_breakdown'] ?? null)
                ? $m['profit_breakdown']['economic_base_breakdown']
                : [];
            $elig = is_array($m['profit_breakdown']['commission_eligible'] ?? null)
                ? $m['profit_breakdown']['commission_eligible']
                : [];
            $opCov = is_array($m['coverage']['operating'] ?? null) ? $m['coverage']['operating'] : [];
            $opRec = is_array($m['operating_reconciliation'] ?? null) ? $m['operating_reconciliation'] : [];

            return [
                'meli_fees' => (float) ($m['total_meli_fees'] ?? 0.0),
                'shipping_fees' => $m['total_shipping_fees'] ?? null,
                'operating_profit' => $m['total_operating_profit_estimated'] ?? null,
                'verified_positive_profit' => (float) ($econ['verified_positive_profit'] ?? 0.0),
                'verified_active_losses' => (float) ($econ['verified_active_losses'] ?? 0.0),
                'returns_definitive_losses' => (float) ($econ['returns_definitive_losses'] ?? 0.0),
                'confirmed_merchandise_recoveries' => (float) ($econ['confirmed_merchandise_recoveries'] ?? 0.0),
                'verified_economic_base' => $econ['net_verified_economic_base'] ?? null,
                'coverage' => [
                    'active_orders_count' => (int) ($opCov['total_active_count'] ?? 0),
                    'operating_calculable_count' => (int) ($opCov['included_count'] ?? 0),
                    'operating_excluded_count' => (int) ($opCov['excluded_count'] ?? 0),
                    'operating_orders_coverage_pct' => $opCov['orders_coverage_pct'] ?? null,
                    'operating_evaluation_status' => $opRec['evaluation_status'] ?? 'no_applicable_orders',
                    'shipping_unknown_count' => (int) ($m['data_quality']['shipping_unknown_count'] ?? 0),
                    'eligible_orders_count' => (int) ($elig['orders_count'] ?? 0),
                    'has_verified_base' => (bool) ($elig['has_verified_base'] ?? false),
                    'period_completeness' => (string) ($elig['period_completeness'] ?? 'empty'),
                ],
            ];
        };

        $snapBefore = $extractSnapshot($mBefore);
        $snapAfter = $extractSnapshot($mAfter);

        $nullableDelta = static function (?float $afterVal, ?float $beforeVal): ?float {
            if ($afterVal === null || $beforeVal === null) {
                return null;
            }

            return round((((int) round($afterVal * 100)) - ((int) round($beforeVal * 100))) / 100, 2);
        };

        $toMxn = static fn (int $c): float => round($c / 100, 2);

        return [
            'scope' => [
                'account_id' => $after['meta']['accountFilter'] !== 'all' ? (int) $after['meta']['accountFilter'] : null,
                'channel' => (string) ($after['meta']['channelFilter'] ?? 'all'),
                'from' => $after['meta']['startDate']->toDateString(),
                'to' => $after['meta']['endDate']->toDateString(),
            ],
            'counts' => $counts,
            'amounts' => [
                'affected_revenue' => $toMxn($affectedRevenueCents),
                'comparable_operating_profit_before' => $counts['comparable_both_calculable_count'] > 0 ? $toMxn($comparableBeforeOpCents) : null,
                'comparable_operating_profit_after' => $counts['comparable_both_calculable_count'] > 0 ? $toMxn($comparableAfterOpCents) : null,
                'comparable_operating_profit_delta' => $counts['comparable_both_calculable_count'] > 0 ? $toMxn($comparableAfterOpCents - $comparableBeforeOpCents) : null,
            ],
            'before' => $snapBefore,
            'after' => $snapAfter,
            'deltas' => [
                'meli_fees' => $nullableDelta($snapAfter['meli_fees'], $snapBefore['meli_fees']),
                'shipping_fees' => $nullableDelta($snapAfter['shipping_fees'], $snapBefore['shipping_fees']),
                'operating_profit' => $nullableDelta($snapAfter['operating_profit'], $snapBefore['operating_profit']),
                'verified_economic_base' => $nullableDelta($snapAfter['verified_economic_base'], $snapBefore['verified_economic_base']),
            ],
            'status_breakdown' => [
                'cancelled_count' => $statusBreakdown['cancelled_count'],
                'cancelled_revenue' => $toMxn($statusBreakdown['cancelled_revenue_cents']),
                'disputed_count' => $statusBreakdown['disputed_count'],
                'disputed_revenue' => $toMxn($statusBreakdown['disputed_revenue_cents']),
                'pending_delivery_count' => $statusBreakdown['pending_delivery_count'],
                'pending_delivery_revenue' => $toMxn($statusBreakdown['pending_delivery_revenue_cents']),
            ],
            'preserved_real_billing_charges' => [
                'orders_count' => $preservedBillingOrders,
                'total_amount' => $toMxn($preservedBillingCents),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getEmptySummary(array $filters = [], string $errorMessage = ''): array
    {
        [$startDate, $endDate, $periodLabel] = $this->resolveDateRange($filters);

        return [
            'metrics' => [
                'is_estimated_mode' => true,
                'total_orders_count' => 0,
                'delivered_orders_count' => 0,
                'cancelled_returned_count' => 0,
                'total_sales_gross' => 0.0,
                'total_returns_amount' => 0.0,
                'total_sales_net' => 0.0,
                'total_product_cost' => 0.0,
                'total_meli_fees' => 0.0,
                'total_shipping_fees' => 0.0,
                'total_isr_fees' => 0.0,
                'total_iva_fees' => 0.0,
                'total_taxes_fees' => 0.0,
                'total_meli_net_received' => 0.0,
                'meli_net_received_pct' => 0.0,
                'total_operating_profit_estimated' => 0.0,
                'operating_margin_pct' => 0.0,
                'total_deductions' => 0.0,
                'total_net_profit' => 0.0,
                'profit_margin_pct' => 0.0,
                'data_quality' => [
                    'cost_confirmed_count' => 0,
                    'cost_estimated_count' => 0,
                    'cost_unknown_count' => 0,
                    'shipping_confirmed_count' => 0,
                    'shipping_estimated_count' => 0,
                    'shipping_unknown_count' => 0,
                    'taxes_real_count' => 0,
                    'taxes_estimated_count' => 0,
                    'taxes_unknown_count' => 0,
                    'pending_reconciliation_count' => 0,
                    'cancelled_returned_pending_count' => 0,
                    'missing_historical_cost_snapshot_count' => 0,
                    'hypothesis_fee_orders_count' => 0,
                    'ledger_reconciled_count' => 0,
                    'ledger_unclassified_events_orders_count' => 0,
                    'ledger_cross_month_orders_count' => 0,
                    'ledger_return_pending_physical_count' => 0,
                    'ledger_disputed_count' => 0,
                ],
                'ledger' => [
                    'commission_original' => null,
                    'commission_bonus' => null,
                    'commission_net' => null,
                    'shipping_outbound' => null,
                    'shipping_bonus' => null,
                    'shipping_return_informed' => null,
                    'shipping_return_reconciled' => null,
                    'tax_iva_original' => null,
                    'tax_iva_refunded' => null,
                    'tax_isr_original' => null,
                    'tax_isr_refunded' => null,
                ],
                'commission' => [
                    'rate_pct' => (float) ($filters['commission_pct'] ?? 10.0),
                    'base' => $filters['commission_base'] ?? 'operating_profit',
                    'base_label' => 'Utilidad Operativa Elegible',
                    'base_amount' => 0.0,
                    'user_amount' => 0.0,
                    'company_amount' => 0.0,
                    'operating_remainder_amount' => 0.0,
                    'company_share_pct' => 100.0,
                    'is_referential_only' => true,
                    'is_partial_universe' => false,
                    'universe_orders_count' => 0,
                    'universe_total_active_count' => 0,
                    'warning' => null,
                ],
                'operating_reconciliation' => [
                    'active_orders_count' => 0,
                    'calculable_orders_count' => 0,
                    'excluded_orders_count' => 0,
                    'calculable_sales_net' => 0.0,
                    'calculable_product_cost' => 0.0,
                    'calculable_meli_fees' => 0.0,
                    'calculable_shipping_fees' => 0.0,
                    'calculable_operating_profit' => 0.0,
                    'formula_delta_cents' => 0,
                    'active_arithmetic_operating_profit' => 0.0,
                    'excluded_sales_net' => 0.0,
                    'excluded_product_cost' => 0.0,
                    'excluded_meli_fees' => 0.0,
                    'excluded_shipping_fees' => 0.0,
                    'bridge_cents' => 0,
                    'bridge_amount' => 0.0,
                    'has_bridge_difference' => false,
                    'exclusion_reasons' => [],
                ],
                'coverage' => [
                    'operating' => [
                        'included_count' => 0,
                        'excluded_count' => 0,
                        'total_active_count' => 0,
                        'orders_coverage_pct' => 100.0,
                        'sales_included' => 0.0,
                        'sales_total_active' => 0.0,
                        'sales_coverage_pct' => 100.0,
                        'operating_profit_total' => 0.0,
                        'margin_pct' => 0.0,
                        'is_partial' => false,
                    ],
                    'cashflow' => [
                        'included_count' => 0,
                        'excluded_count' => 0,
                        'total_active_count' => 0,
                        'orders_coverage_pct' => 100.0,
                        'sales_included' => 0.0,
                        'sales_total_active' => 0.0,
                        'sales_coverage_pct' => 100.0,
                        'operating_profit_subset' => 0.0,
                        'taxes_subset' => 0.0,
                        'iva_subset' => 0.0,
                        'isr_subset' => 0.0,
                        'net_cashflow_subset' => 0.0,
                        'margin_pct' => 0.0,
                        'is_partial' => false,
                        'warning' => null,
                    ],
                ],
                'profit_breakdown' => [
                    'operating_profit_verified' => ['amount' => 0.0, 'orders_count' => 0],
                    'operating_profit_estimated_only' => ['amount' => 0.0, 'orders_count' => 0],
                    'operating_profit_total' => ['amount' => 0.0, 'orders_count' => 0],
                    'confirmed_losses' => ['amount' => 0.0, 'orders_count' => 0],
                    'estimated_losses' => ['amount' => 0.0, 'orders_count' => 0],
                    'returns_pending_determination' => ['orders_count' => 0, 'gross_amount' => 0.0],
                    'commission_eligible' => [
                        'base_amount' => 0.0,
                        'orders_count' => 0,
                        'is_sufficient' => false,
                        'excluded_orders_count' => 0,
                        'excluded_sales_amount' => 0.0,
                        'exclusion_reasons' => [],
                    ],
                ],
                'syscom' => [
                    'total_orders' => 0,
                    'active_orders' => 0,
                    'cancelled_orders' => 0,
                    'gross_sales' => 0.0,
                    'returns_amount' => 0.0,
                    'net_sales' => 0.0,
                    'product_cost' => 0.0,
                    'fees_and_shipping' => 0.0,
                    'taxes_fees' => 0.0,
                    'meli_net_received' => 0.0,
                    'operating_profit_estimated' => 0.0,
                    'net_profit' => 0.0,
                    'margin_pct' => 0.0,
                ],
                'llantas' => [
                    'total_orders' => 0,
                    'active_orders' => 0,
                    'cancelled_orders' => 0,
                    'gross_sales' => 0.0,
                    'returns_amount' => 0.0,
                    'net_sales' => 0.0,
                    'product_cost' => 0.0,
                    'fees_and_shipping' => 0.0,
                    'taxes_fees' => 0.0,
                    'meli_net_received' => 0.0,
                    'operating_profit_estimated' => 0.0,
                    'net_profit' => 0.0,
                    'margin_pct' => 0.0,
                ],
                'channel_counts' => [
                    'all' => 0,
                    'syscom' => 0,
                    'llantas' => 0,
                    'otro' => 0,
                    'todo' => 0,
                ],
                'scenarios' => $this->calculateCommissionScenarios(0.0, 0.0),
            ],
            'timeline' => [],
            'orders' => new LengthAwarePaginator([], 0, 30),
            'accounts' => $this->listAvailableAccounts(),
            'filters' => [
                'period' => $filters['period'] ?? 'este_mes',
                'from' => $startDate->toDateString(),
                'to' => $endDate->toDateString(),
                'channel' => $filters['channel'] ?? 'all',
                'status' => $filters['status'] ?? 'all',
                'account_id' => $this->normalizeAccountFilter($filters['account_id'] ?? 'all'),
                'search' => $filters['search'] ?? '',
                'commission_pct' => (float) ($filters['commission_pct'] ?? 10.0),
                'commission_base' => $filters['commission_base'] ?? 'operating_profit',
                'fallback_fee_pct' => (float) ($filters['fallback_fee_pct'] ?? 15.0),
                'period_label' => $periodLabel,
            ],
            'error' => $errorMessage !== '' ? $errorMessage : null,
        ];
    }
}
