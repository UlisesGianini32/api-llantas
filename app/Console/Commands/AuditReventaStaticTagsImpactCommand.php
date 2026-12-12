<?php

namespace App\Console\Commands;

use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Herramienta de diagnóstico de solo lectura (PASO 5.9.1-D / 5.9.1-D.1).
 * Reutiliza el pipeline canónico de ProfitabilityService (mismo prorrateo por packs,
 * pérdidas definitivas de devoluciones, recuperaciones, coberturas y preservación de NULL)
 * sin escrituras en BD, sin HTTP externo, sin modificar caché y sin imprimir datos personales.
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

    public function handle(ProfitabilityService $profitabilityService): int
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

        $report = $profitabilityService->auditStaticTagsImpact([
            'period' => 'custom',
            'from' => $startDate->toDateString(),
            'to' => $endDate->toDateString(),
            'account_id' => $accountId !== null ? (string) $accountId : 'all',
            'channel' => $channel,
            'status' => 'all',
            'fallback_fee_pct' => $fallbackFeePct,
        ]);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $fmtMoney = static fn (?float $val): string => $val !== null
            ? '$'.number_format($val, 2)
            : 'DESCONOCIDO';
        $fmtDelta = static fn (?float $val): string => $val !== null
            ? 'Δ $'.number_format($val, 2)
            : 'Δ NO COMPARABLE (NULL)';

        $bCov = $report['before']['coverage'];
        $aCov = $report['after']['coverage'];

        $this->info("Auditoría solo lectura static_tags.meli_resale ({$report['scope']['from']} a {$report['scope']['to']} | cuenta: ".($accountId ?? 'TODAS')." | canal: {$channel})");
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Pedidos auditados (universo único)', (string) $report['counts']['total_orders']],
                ['Pedidos con static_tags.meli_resale', (string) $report['counts']['with_static_tag_meli_resale']],
                ['Ya reconocidos Reventa confirmada', (string) $report['counts']['already_reventa_confirmed']],
                ['Confianza elevada Probable -> Confirmada (Reventa)', (string) $report['counts']['confidence_upgraded_probable_to_confirmed']],
                ['Reclasificados Convencional -> Reventa', (string) $report['counts']['reclassified_conventional_to_reventa']],
                ['Reclasificados Pendiente -> Reventa', (string) $report['counts']['reclassified_pending_to_reventa']],
                ['Reclasificados a Pendiente (contradictorios)', (string) $report['counts']['reclassified_to_pending_contradictory']],
                ['Transición utilidad desconocida -> calculable (no es ahorro)', (string) $report['counts']['transitioned_unknown_to_calculable_count']],
                ['Ingresos afectados (reclasificados / upgrade confianza)', $fmtMoney($report['amounts']['affected_revenue'])],
                ['Comisiones estimadas (Antes -> Después | Delta)', "{$fmtMoney($report['before']['meli_fees'])} -> {$fmtMoney($report['after']['meli_fees'])} ({$fmtDelta($report['deltas']['meli_fees'])})"],
                ['Costos de envío (Antes -> Después | Delta)', "{$fmtMoney($report['before']['shipping_fees'])} -> {$fmtMoney($report['after']['shipping_fees'])} ({$fmtDelta($report['deltas']['shipping_fees'])})"],
                ['Utilidad operativa calculable (Antes -> Después | Delta)', "{$fmtMoney($report['before']['operating_profit'])} -> {$fmtMoney($report['after']['operating_profit'])} ({$fmtDelta($report['deltas']['operating_profit'])})"],
                ['Cobertura utilidad operativa (Antes -> Después)', "{$bCov['operating_calculable_count']}/{$bCov['active_orders_count']} ({$bCov['operating_evaluation_status']}) -> {$aCov['operating_calculable_count']}/{$aCov['active_orders_count']} ({$aCov['operating_evaluation_status']})"],
                ['Delta utilidad solo subconjunto comparable ('.$report['counts']['comparable_both_calculable_count'].' ord.)', $fmtDelta($report['amounts']['comparable_operating_profit_delta'])],
                ['Base económica neta verificada (Antes -> Después | Delta)', "{$fmtMoney($report['before']['verified_economic_base'])} -> {$fmtMoney($report['after']['verified_economic_base'])} ({$fmtDelta($report['deltas']['verified_economic_base'])})"],
                ['Desglose base neta (Pos / Perd.Act / Perd.Dev / Recup.)', "{$fmtMoney($report['after']['verified_positive_profit'])} / -{$fmtMoney($report['after']['verified_active_losses'])} / -{$fmtMoney($report['after']['returns_definitive_losses'])} / {$fmtMoney($report['after']['confirmed_merchandise_recoveries'])}"],
                ['Separación: Cancelados / Disputados / Pend. entrega', "{$report['status_breakdown']['cancelled_count']} / {$report['status_breakdown']['disputed_count']} / {$report['status_breakdown']['pending_delivery_count']}"],
                ['Cargos reales Billing preservados (órdenes / monto)', "{$report['preserved_real_billing_charges']['orders_count']} / {$fmtMoney($report['preserved_real_billing_charges']['total_amount'])}"],
            ]
        );

        return self::SUCCESS;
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
