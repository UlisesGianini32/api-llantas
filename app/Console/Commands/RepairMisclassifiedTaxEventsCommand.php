<?php

namespace App\Console\Commands;

use App\Models\FinancialSourceEvent;
use App\Models\MeliOrder;
use App\Services\Profitability\MeliBillingNormalizer;
use App\Services\Profitability\MeliOrderReconciliationCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairMisclassifiedTaxEventsCommand extends Command
{
    protected $signature = 'profitability:repair-misclassified-taxes
        {--account-id= : Limitar reparación a una cuenta ML interna específica}
        {--order-id= : Limitar reparación a un order_id de ML específico}
        {--limit=500 : Máximo de eventos históricos OTHER a revisar}
        {--dry-run : Simular sin realizar ninguna escritura en BD}';

    protected $description = 'Repara idempotentemente eventos fiscales históricos mal clasificados como OTHER sin borrar registros ni duplicar retenciones.';

    public function handle(
        MeliBillingNormalizer $normalizer,
        MeliOrderReconciliationCalculator $calculator,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $accountId = $this->option('account-id');
        $orderId = $this->option('order-id');
        $limit = max(1, min(5000, (int) ($this->option('limit') ?: 500)));

        $query = FinancialSourceEvent::query()
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->whereIn('movement_type', ['TAX_WITHHOLDING', 'TAX_REFUND'])
            ->where('event_category', 'unclassified')
            ->where('reconciliation_status', 'unclassified')
            ->orderBy('id')
            ->limit($limit);

        if ($accountId !== null && ctype_digit((string) $accountId)) {
            $query->where('meli_account_id', (int) $accountId);
        }
        if ($orderId !== null && trim((string) $orderId) !== '') {
            $query->where('order_id', trim((string) $orderId));
        }

        $candidates = $query->get();
        $now = Carbon::now();

        $stats = [
            'dry_run' => $dryRun,
            'scanned' => $candidates->count(),
            'reclassified' => 0,
            'superseded_duplicates' => 0,
            'unresolvable_needs_resync' => 0,
            'orders_recalculated' => 0,
        ];

        $touchedOrderIds = [];

        foreach ($candidates as $event) {
            $payload = is_array($event->payload) ? $event->payload : [];
            $evidence = is_array($payload['raw_tax_evidence'] ?? null) ? $payload['raw_tax_evidence'] : $payload;

            // 1. Verificar si ya existe un evento fiscal clasificado (IVA/ISR) equivalente por cuenta/orden/pago/tipo/importe
            $cleanMatch = FinancialSourceEvent::query()
                ->where('id', '!=', $event->id)
                ->where('meli_account_id', $event->meli_account_id)
                ->where('order_id', $event->order_id)
                ->where('payment_id', $event->payment_id)
                ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                ->where('movement_type', $event->movement_type)
                ->whereIn('event_category', ['tax_iva', 'tax_isr'])
                ->where('amount_cents', $event->amount_cents)
                ->where('reconciliation_status', '!=', 'superseded_by_repair')
                ->first();

            if ($cleanMatch !== null) {
                $stats['superseded_duplicates']++;
                if (! $dryRun) {
                    DB::transaction(function () use ($event, $cleanMatch, $payload, $now): void {
                        $locked = FinancialSourceEvent::query()->whereKey($event->id)->lockForUpdate()->first();
                        if ($locked === null || $locked->reconciliation_status === 'superseded_by_repair') {
                            return;
                        }
                        $locked->forceFill([
                            'reconciliation_status' => 'superseded_by_repair',
                            'payload' => array_merge($payload, [
                                'repaired_at' => $now->toIso8601String(),
                                'repair_action' => 'superseded_by_clean_tax_event',
                                'superseded_by_event_id' => $cleanMatch->id,
                                'superseded_by_category' => $cleanMatch->event_category,
                            ]),
                        ])->save();
                    });
                }
                if ($event->meli_order_id !== null) {
                    $touchedOrderIds[(int) $event->meli_order_id] = true;
                }

                continue;
            }

            // 2. Intentar reclasificar únicamente usando evidencia fiscal real (jamás por importe)
            $detectedConcept = $normalizer->normalizeTaxConcept($evidence);
            if (in_array($detectedConcept, ['iva', 'isr'], true)) {
                $newCategory = $detectedConcept === 'iva' ? 'tax_iva' : 'tax_isr';
                $stats['reclassified']++;

                if (! $dryRun) {
                    DB::transaction(function () use ($event, $detectedConcept, $newCategory, $payload, $now): void {
                        $locked = FinancialSourceEvent::query()->whereKey($event->id)->lockForUpdate()->first();
                        if ($locked === null || $locked->event_category !== 'unclassified') {
                            return;
                        }
                        $locked->forceFill([
                            'event_category' => $newCategory,
                            'movement_subtype' => strtoupper($detectedConcept),
                            'reconciliation_status' => 'reconciled',
                            'payload' => array_merge($payload, [
                                'concept' => $detectedConcept,
                                'repaired_from_other' => true,
                                'repaired_at' => $now->toIso8601String(),
                                'repair_action' => 'reclassified_from_evidence',
                            ]),
                        ])->save();
                    });
                }

                if ($event->meli_order_id !== null) {
                    $touchedOrderIds[(int) $event->meli_order_id] = true;
                }

                continue;
            }

            $stats['unresolvable_needs_resync']++;
        }

        if (! $dryRun && $touchedOrderIds !== []) {
            $orders = MeliOrder::query()->whereIn('id', array_keys($touchedOrderIds))->get();
            foreach ($orders as $order) {
                $calculator->recalculateForOrder($order, false, $now);
                $stats['orders_recalculated']++;
            }
        }

        $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
