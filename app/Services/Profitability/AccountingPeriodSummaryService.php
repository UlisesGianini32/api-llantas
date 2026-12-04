<?php

namespace App\Services\Profitability;

use App\Models\FinancialSourceEvent;
use App\Models\MeliOrder;
use App\Models\ReturnCaseMovement;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class AccountingPeriodSummaryService
{
    /**
     * Consulta de solo lectura de movimientos por periodo contable (YYYY-MM) vs mes de venta.
     * Prepara la estructura base para futuros cierres mensuales sin habilitar cierres ni pagos todavía.
     *
     * @return array<string, mixed>
     */
    public function summarizePeriod(string $periodYm, ?int $accountId = null): array
    {
        $start = Carbon::createFromFormat('Y-m', $periodYm)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        // 1. Ventas originadas durante el mes
        $salesQuery = MeliOrder::query()
            ->whereBetween('created_at', [$start, $end]);
        if ($accountId !== null) {
            $salesQuery->where('meli_account_id', $accountId);
        }
        $originatedOrders = $salesQuery->get(['id', 'order_id', 'meli_account_id', 'raw', 'created_at']);
        $originatedGrossCents = 0;
        foreach ($originatedOrders as $o) {
            $raw = is_array($o->raw) ? $o->raw : [];
            $originatedGrossCents += (int) round(((float) ($raw['total_amount'] ?? 0.0)) * 100);
        }

        // 2. Ajustes contabilizados durante el mes (bonificaciones y reembolsos fiscales del ledger)
        $adjustmentsBookedCents = 0;
        $priorSalesBonusesCents = 0;
        $priorSalesBonusesCount = 0;
        $priorSalesBonusOrderIds = [];

        if (Schema::hasTable('financial_source_events')) {
            $eventsQuery = FinancialSourceEvent::query()
                ->with('order:id,order_id,created_at,raw')
                ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                ->where('event_role', FinancialSourceEvent::ROLE_AUTHORITATIVE)
                ->where('accounting_period', $periodYm)
                ->whereIn('movement_type', ['BONUS', 'TAX_REFUND']);

            if ($accountId !== null) {
                $eventsQuery->where('meli_account_id', $accountId);
            }

            foreach ($eventsQuery->get() as $ev) {
                $amt = (int) $ev->amount_cents;
                $adjustmentsBookedCents += $amt;

                $salePeriod = $this->resolveOrderSalePeriod($ev->order);
                if ($salePeriod !== null && $salePeriod < $periodYm) {
                    $priorSalesBonusesCents += $amt;
                    $priorSalesBonusesCount++;
                    if ($ev->order_id) {
                        $priorSalesBonusOrderIds[$ev->order_id] = true;
                    }
                }
            }
        }

        // 3. Recuperaciones posteriores de proveedores registradas durante el mes (para ventas anteriores)
        $subsequentProviderRecoveriesCents = 0;
        $subsequentProviderRecoveriesCount = 0;

        if (Schema::hasTable('return_case_movements')) {
            $movQuery = ReturnCaseMovement::query()
                ->with('returnCase.order:id,order_id,created_at,raw')
                ->whereIn('movement_type', [
                    ReturnCaseMovement::TYPE_PROVIDER_REFUND,
                    ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE,
                ])
                ->whereIn('settlement_status', [
                    ReturnCaseMovement::SETTLEMENT_APPLIED,
                    ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED,
                ])
                ->whereBetween('occurred_at', [$start, $end]);

            if ($accountId !== null) {
                $movQuery->where('meli_account_id', $accountId);
            }

            $groupedByRecovery = [];
            foreach ($movQuery->get() as $mov) {
                $order = $mov->returnCase?->order;
                $salePeriod = $this->resolveOrderSalePeriod($order);
                if ($salePeriod !== null && $salePeriod < $periodYm) {
                    $gKey = filled($mov->recovery_group_key)
                        ? ('grp:'.$mov->return_case_id.':'.trim((string) $mov->recovery_group_key))
                        : ('mov:'.$mov->id);
                    $groupedByRecovery[$gKey] = max($groupedByRecovery[$gKey] ?? 0, abs((int) $mov->amount_cents));
                }
            }

            foreach ($groupedByRecovery as $val) {
                $subsequentProviderRecoveriesCents += $val;
                $subsequentProviderRecoveriesCount++;
            }
        }

        return [
            'accounting_period' => $periodYm,
            'meli_account_id' => $accountId,
            'is_monthly_close_enabled' => false,
            'sales_originated_in_period' => [
                'orders_count' => $originatedOrders->count(),
                'gross_sales_cents' => $originatedGrossCents,
                'gross_sales' => round($originatedGrossCents / 100, 2),
            ],
            'adjustments_booked_in_period' => [
                'amount_cents' => $adjustmentsBookedCents,
                'amount' => round($adjustmentsBookedCents / 100, 2),
            ],
            'prior_sales_bonuses_in_period' => [
                'events_count' => $priorSalesBonusesCount,
                'order_ids' => array_map('strval', array_keys($priorSalesBonusOrderIds)),
                'amount_cents' => $priorSalesBonusesCents,
                'amount' => round($priorSalesBonusesCents / 100, 2),
            ],
            'subsequent_provider_recoveries_in_period' => [
                'recoveries_count' => $subsequentProviderRecoveriesCount,
                'amount_cents' => $subsequentProviderRecoveriesCents,
                'amount' => round($subsequentProviderRecoveriesCents / 100, 2),
            ],
        ];
    }

    private function resolveOrderSalePeriod(?MeliOrder $order): ?string
    {
        if ($order === null) {
            return null;
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $date = $raw['date_created'] ?? $order->created_at?->toIso8601String();
        if (! is_scalar($date) || trim((string) $date) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $date)->format('Y-m');
        } catch (\Throwable) {
            return null;
        }
    }
}
