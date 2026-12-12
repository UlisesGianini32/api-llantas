<?php

namespace App\Console\Commands;

use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Services\Profitability\MeliSaleModalityClassifier;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Herramienta de diagnóstico de solo lectura (PASO 5.9.1-D / P0-03).
 * Compara la clasificación anterior (sin raw.static_tags) contra la corregida (con raw.static_tags)
 * sobre el mismo universo exacto de pedidos, sin escrituras en BD, sin HTTP externo y sin datos personales.
 */
class AuditReventaStaticTagsImpactCommand extends Command
{
    protected $signature = 'profitability:audit-reventa-static-tags
        {--account= : ID de meli_accounts a auditar (omitir para todas)}
        {--channel=all : Filtro de canal: all, syscom o llantas}
        {--period= : Mes contable (YYYY-MM)}
        {--from= : Fecha inicial (YYYY-MM-DD)}
        {--to= : Fecha final (YYYY-MM-DD)}
        {--fallback-fee-pct=15 : Porcentaje de hipótesis usado en modo convencional sin sale_fee}
        {--json : Emitir salida estructurada en JSON (sin datos personales)}';

    protected $description = 'Auditoría de solo lectura del impacto de reconocer static_tags.meli_resale en Rentabilidad.';

    public function handle(ProfitabilityService $profitabilityService, MeliSaleModalityClassifier $classifier): int
    {
        $accountOpt = $this->option('account');
        $accountId = ($accountOpt !== null && $accountOpt !== '') ? (int) $accountOpt : null;
        $channel = strtolower(trim((string) ($this->option('channel') ?? 'all')));
        if (! in_array($channel, ['all', 'syscom', 'llantas'], true)) {
            $channel = 'all';
        }
        $fallbackFeePct = max(0.0, (float) ($this->option('fallback-fee-pct') ?? 15.0));

        [$startDate, $endDate] = $this->resolveRange(
            period: $this->option('period') ? (string) $this->option('period') : null,
            from: $this->option('from') ? (string) $this->option('from') : null,
            to: $this->option('to') ? (string) $this->option('to') : null,
        );

        $report = $this->runAudit(
            profitabilityService: $profitabilityService,
            classifier: $classifier,
            accountId: $accountId,
            channel: $channel,
            startDate: $startDate,
            endDate: $endDate,
            fallbackFeePct: $fallbackFeePct,
        );

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info("Auditoría solo lectura static_tags.meli_resale ({$report['scope']['from']} a {$report['scope']['to']} | cuenta: ".($accountId ?? 'TODAS')." | canal: {$channel})");
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Pedidos auditados (universo único)', (string) $report['counts']['total_orders']],
                ['Pedidos con static_tags.meli_resale', (string) $report['counts']['with_static_tag_meli_resale']],
                ['Ya reconocidos como Reventa (antes y después)', (string) $report['counts']['already_reventa']],
                ['Reclasificados Convencional -> Reventa', (string) $report['counts']['reclassified_conventional_to_reventa']],
                ['Reclasificados Pendiente -> Reventa', (string) $report['counts']['reclassified_pending_to_reventa']],
                ['Reclasificados a Pendiente (contradictorios)', (string) $report['counts']['reclassified_to_pending_contradictory']],
                ['Ingresos afectados (reclasificados)', '$'.number_format($report['amounts']['affected_revenue'], 2)],
                ['Comisiones estimadas (Antes -> Después | Delta)', '$'.number_format($report['before']['meli_fees'], 2).' -> $'.number_format($report['after']['meli_fees'], 2).' (Δ $'.number_format($report['deltas']['meli_fees'], 2).')'],
                ['Costos de envío (Antes -> Después | Delta)', '$'.number_format($report['before']['shipping_fees'], 2).' -> $'.number_format($report['after']['shipping_fees'], 2).' (Δ $'.number_format($report['deltas']['shipping_fees'], 2).')'],
                ['Utilidad operativa calculable (Antes -> Después | Delta)', '$'.number_format($report['before']['operating_profit'], 2).' -> $'.number_format($report['after']['operating_profit'], 2).' (Δ $'.number_format($report['deltas']['operating_profit'], 2).')'],
                ['Base económica verificada (Antes -> Después | Delta)', '$'.number_format($report['before']['verified_economic_base'], 2).' -> $'.number_format($report['after']['verified_economic_base'], 2).' (Δ $'.number_format($report['deltas']['verified_economic_base'], 2).')'],
                ['Separación: Cancelados / Disputados / Pend. entrega', "{$report['status_breakdown']['cancelled_count']} / {$report['status_breakdown']['disputed_count']} / {$report['status_breakdown']['pending_delivery_count']}"],
                ['Cargos reales Billing preservados (órdenes / monto)', "{$report['preserved_real_billing_charges']['orders_count']} / \$".number_format($report['preserved_real_billing_charges']['total_amount'], 2)],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    public function runAudit(
        ProfitabilityService $profitabilityService,
        MeliSaleModalityClassifier $classifier,
        ?int $accountId,
        string $channel,
        Carbon $startDate,
        Carbon $endDate,
        float $fallbackFeePct = 15.0,
    ): array {
        $hasRecTable = Schema::hasTable('meli_order_financial_reconciliations');

        $seenOrderIds = [];
        $counts = [
            'total_orders' => 0,
            'with_static_tag_meli_resale' => 0,
            'already_reventa' => 0,
            'reclassified_conventional_to_reventa' => 0,
            'reclassified_pending_to_reventa' => 0,
            'reclassified_to_pending_contradictory' => 0,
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
        $preservedBillingOrders = 0;
        $preservedBillingCents = 0;

        $beforeCents = [
            'meli_fees' => 0,
            'shipping_fees' => 0,
            'operating_profit' => 0,
            'verified_economic_base' => 0,
        ];
        $afterCents = [
            'meli_fees' => 0,
            'shipping_fees' => 0,
            'operating_profit' => 0,
            'verified_economic_base' => 0,
        ];

        $query = MeliOrder::query()
            ->with(['items:id,meli_order_id,item_id,sku,title,quantity,unit_price', 'claims:id,meli_order_id,type,stage,status'])
            ->whereBetween('created_at', [$startDate, $endDate])
            ->orderBy('id');

        if ($accountId !== null) {
            $query->where('meli_account_id', $accountId);
        }

        $query->chunkById(200, function (Collection $chunk) use (
            $profitabilityService,
            $classifier,
            $channel,
            $fallbackFeePct,
            $hasRecTable,
            &$seenOrderIds,
            &$counts,
            &$statusBreakdown,
            &$affectedRevenueCents,
            &$preservedBillingOrders,
            &$preservedBillingCents,
            &$beforeCents,
            &$afterCents,
        ): void {
            $orderIds = $chunk->pluck('id')->all();
            $recsByOrder = $hasRecTable
                ? MeliOrderFinancialReconciliation::query()->whereIn('meli_order_id', $orderIds)->get()->keyBy('meli_order_id')
                : collect();

            foreach ($chunk as $order) {
                // Evitar duplicados por packs/consultas repetidas
                if (isset($seenOrderIds[(int) $order->id])) {
                    continue;
                }
                $seenOrderIds[(int) $order->id] = true;

                $orderChannel = $profitabilityService->resolveOrderChannel($order);
                if ($channel !== 'all' && $orderChannel !== $channel) {
                    continue;
                }

                $counts['total_orders']++;

                /** @var MeliOrderFinancialReconciliation|null $rec */
                $rec = $recsByOrder->get($order->id);
                $raw = is_array($order->raw) ? $order->raw : [];
                $staticTags = is_array($raw['static_tags'] ?? null)
                    ? array_map(static fn ($v) => is_scalar($v) ? mb_strtolower(trim((string) $v)) : '', $raw['static_tags'])
                    : [];
                $hasStaticMeliResale = in_array('meli_resale', $staticTags, true);
                if ($hasStaticMeliResale) {
                    $counts['with_static_tag_meli_resale']++;
                }

                $afterRow = $profitabilityService->calculateOrderProfitability($order, $fallbackFeePct);

                // Evaluar clasificación ANTERIOR (sin raw.static_tags) sobre el mismo pedido
                $oldClass = $classifier->classify($order, $rec, (float) $afterRow['gross_sale'], null, allowStaticTags: false);
                $newClass = $classifier->classify($order, $rec, (float) $afterRow['gross_sale'], null, allowStaticTags: true);

                $oldMod = $oldClass['modality'];
                $newMod = $newClass['modality'];
                $revCents = (int) round(((float) $afterRow['gross_sale']) * 100);

                if ($hasStaticMeliResale) {
                    if ($oldMod === MeliSaleModalityClassifier::MODALITY_REVENTA && $newMod === MeliSaleModalityClassifier::MODALITY_REVENTA) {
                        $counts['already_reventa']++;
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

                // Separación de cancelados, disputados y pendientes de entrega
                $isCancelled = (bool) ($afterRow['is_cancelled_or_returned'] ?? false);
                $recStatus = (string) ($afterRow['reconciliation_status'] ?? 'pending');
                $shipStatus = mb_strtolower(trim((string) ($order->shipping_status ?? '')));
                if ($isCancelled) {
                    $statusBreakdown['cancelled_count']++;
                    $statusBreakdown['cancelled_revenue_cents'] += $revCents;
                } elseif ($recStatus === 'disputed') {
                    $statusBreakdown['disputed_count']++;
                    $statusBreakdown['disputed_revenue_cents'] += $revCents;
                } elseif (! in_array($shipStatus, ['delivered', ''], true)) {
                    $statusBreakdown['pending_delivery_count']++;
                    $statusBreakdown['pending_delivery_revenue_cents'] += $revCents;
                }

                // Cargos reales de Billing preservados en pedidos Reventa
                if ($newMod === MeliSaleModalityClassifier::MODALITY_REVENTA && $rec !== null) {
                    $realCommCents = max(0, (int) ($rec->commission_net_cents ?? 0));
                    $recMeta = is_array($rec->summary_meta) ? $rec->summary_meta : [];
                    $realShipCents = (($recMeta['shipping_outbound_source'] ?? null) === 'ml_billing_cxd_authoritative')
                        ? max(0, (int) ($rec->shipping_outbound_cents ?? 0) - (int) ($rec->shipping_bonus_cents ?? 0))
                        : 0;
                    if ($realCommCents > 0 || $realShipCents > 0) {
                        $preservedBillingOrders++;
                        $preservedBillingCents += $realCommCents + $realShipCents;
                    }
                }

                // Calcular impacto financiero antes vs después para pedidos activos (mismo universo)
                if (! $isCancelled) {
                    $afterFeeCents = (int) round(((float) ($afterRow['meli_fee'] ?? 0.0)) * 100);
                    $afterShipCents = ($afterRow['shipping_fee'] ?? null) !== null ? (int) round(((float) $afterRow['shipping_fee']) * 100) : 0;
                    $afterOpCents = ($afterRow['operating_profit_estimated'] ?? null) !== null ? (int) round(((float) $afterRow['operating_profit_estimated']) * 100) : 0;

                    $afterCents['meli_fees'] += $afterFeeCents;
                    $afterCents['shipping_fees'] += $afterShipCents;
                    $afterCents['operating_profit'] += $afterOpCents;
                    if ((bool) ($afterRow['is_verified_operating'] ?? false)) {
                        $afterCents['verified_economic_base'] += $afterOpCents;
                    }

                    if ($oldMod === $newMod) {
                        $beforeCents['meli_fees'] += $afterFeeCents;
                        $beforeCents['shipping_fees'] += $afterShipCents;
                        $beforeCents['operating_profit'] += $afterOpCents;
                        if ((bool) ($afterRow['is_verified_operating'] ?? false)) {
                            $beforeCents['verified_economic_base'] += $afterOpCents;
                        }
                    } else {
                        // Evaluar fila equivalente con el modelo clonado sin static_tags (en memoria, 0 escrituras BD)
                        $legacyOrder = clone $order;
                        $legacyRaw = $raw;
                        unset($legacyRaw['static_tags']);
                        $legacyOrder->raw = $legacyRaw;
                        $legacyOrder->setRelation('items', $order->items);
                        $legacyOrder->setRelation('claims', $order->claims);
                        $beforeRow = $profitabilityService->calculateOrderProfitability($legacyOrder, $fallbackFeePct);

                        $bFee = (int) round(((float) ($beforeRow['meli_fee'] ?? 0.0)) * 100);
                        $bShip = ($beforeRow['shipping_fee'] ?? null) !== null ? (int) round(((float) $beforeRow['shipping_fee']) * 100) : 0;
                        $bOp = ($beforeRow['operating_profit_estimated'] ?? null) !== null ? (int) round(((float) $beforeRow['operating_profit_estimated']) * 100) : 0;

                        $beforeCents['meli_fees'] += $bFee;
                        $beforeCents['shipping_fees'] += $bShip;
                        $beforeCents['operating_profit'] += $bOp;
                        if ((bool) ($beforeRow['is_verified_operating'] ?? false)) {
                            $beforeCents['verified_economic_base'] += $bOp;
                        }
                    }
                }
            }
        });

        $toMxn = static fn (int $c): float => round($c / 100, 2);

        return [
            'scope' => [
                'account_id' => $accountId,
                'channel' => $channel,
                'from' => $startDate->toDateString(),
                'to' => $endDate->toDateString(),
            ],
            'counts' => $counts,
            'amounts' => [
                'affected_revenue' => $toMxn($affectedRevenueCents),
            ],
            'before' => [
                'meli_fees' => $toMxn($beforeCents['meli_fees']),
                'shipping_fees' => $toMxn($beforeCents['shipping_fees']),
                'operating_profit' => $toMxn($beforeCents['operating_profit']),
                'verified_economic_base' => $toMxn($beforeCents['verified_economic_base']),
            ],
            'after' => [
                'meli_fees' => $toMxn($afterCents['meli_fees']),
                'shipping_fees' => $toMxn($afterCents['shipping_fees']),
                'operating_profit' => $toMxn($afterCents['operating_profit']),
                'verified_economic_base' => $toMxn($afterCents['verified_economic_base']),
            ],
            'deltas' => [
                'meli_fees' => $toMxn($afterCents['meli_fees'] - $beforeCents['meli_fees']),
                'shipping_fees' => $toMxn($afterCents['shipping_fees'] - $beforeCents['shipping_fees']),
                'operating_profit' => $toMxn($afterCents['operating_profit'] - $beforeCents['operating_profit']),
                'verified_economic_base' => $toMxn($afterCents['verified_economic_base'] - $beforeCents['verified_economic_base']),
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
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveRange(?string $period, ?string $from, ?string $to): array
    {
        if ($period !== null && preg_match('/^\d{4}-\d{2}$/', trim($period)) === 1) {
            $start = Carbon::createFromFormat('Y-m', trim($period))->startOfMonth();

            return [$start, $start->copy()->endOfMonth()];
        }

        $start = $from !== null && trim($from) !== '' ? Carbon::parse($from)->startOfDay() : Carbon::now()->startOfMonth();
        $end = $to !== null && trim($to) !== '' ? Carbon::parse($to)->endOfDay() : Carbon::now()->endOfMonth();

        return [$start, $end];
    }
}
