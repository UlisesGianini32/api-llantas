<?php

namespace App\Services\Profitability;

use App\Models\FinancialReconciliationLink;
use App\Models\FinancialSourceEvent;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class MeliOrderReconciliationCalculator
{
    /**
     * Recalcula la vista de conciliación financiera para una orden a partir de sus eventos persistidos.
     *
     * @param  array<string, mixed>  $extraMeta
     * @return array{reconciliation: MeliOrderFinancialReconciliation, links_created: int}
     */
    public function recalculateForOrder(
        MeliOrder $order,
        bool $hasIncompleteSourceData = false,
        ?Carbon $syncedAt = null,
        array $extraMeta = [],
    ): array {
        $now = $syncedAt ?? Carbon::now();

        /** @var Collection<int, FinancialSourceEvent> $events */
        $events = FinancialSourceEvent::query()
            ->where('meli_account_id', $order->meli_account_id)
            ->where(function ($q) use ($order): void {
                $q->where('meli_order_id', $order->id)
                    ->orWhere('order_id', (string) $order->order_id);
            })
            ->where('reconciliation_status', '!=', 'superseded_by_repair')
            ->orderBy('id')
            ->get();

        $modalityInfo = (new MeliSaleModalityClassifier())->classify($order);
        $isReventa = $modalityInfo['modality'] === MeliSaleModalityClassifier::MODALITY_REVENTA;

        // Comisiones (CV / BV) — excluir cargos informativos absorbidos por ML en REVENTA
        $cvEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->event_role === FinancialSourceEvent::ROLE_AUTHORITATIVE
            && $e->reconciliation_status !== 'absorbed_by_ml_reventa'
            && $e->event_category === 'commission'
            && $e->movement_type === 'CHARGE');
        $bvEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->event_role === FinancialSourceEvent::ROLE_AUTHORITATIVE
            && $e->reconciliation_status !== 'absorbed_by_ml_reventa'
            && $e->event_category === 'commission'
            && $e->movement_type === 'BONUS');

        $absorbedReventaEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->reconciliation_status === 'absorbed_by_ml_reventa');

        // Billing vacío (results_count=0) NO equivale a liquidación confirmada en REVENTA.
        // Solo se considera confirmado por Billing cuando existen eventos reales de Billing (autoritativos o absorbed_by_ml_reventa).
        $reventaBillingConfirmed = $isReventa
            && ! $hasIncompleteSourceData
            && ($absorbedReventaEvents->isNotEmpty() || $events->contains(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING));

        $hasBillingCommission = $cvEvents->isNotEmpty() || $bvEvents->isNotEmpty();
        $commissionOriginalCents = $hasBillingCommission
            ? (int) $cvEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents))
            : ($reventaBillingConfirmed ? 0 : null);
        $commissionBonusCents = $hasBillingCommission
            ? (int) $bvEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents))
            : ($reventaBillingConfirmed ? 0 : null);
        $commissionNetCents = $hasBillingCommission
            ? ($commissionOriginalCents - $commissionBonusCents)
            : ($reventaBillingConfirmed ? 0 : null);

        // Envío de ida (authoritative CHARGE/CXD vs informative ml_shipment_costs)
        $cxdEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->event_role === FinancialSourceEvent::ROLE_AUTHORITATIVE
            && $e->reconciliation_status !== 'absorbed_by_ml_reventa'
            && $e->event_category === 'shipping_outbound'
            && $e->movement_type === 'CHARGE');
        $bxdEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->event_role === FinancialSourceEvent::ROLE_AUTHORITATIVE
            && $e->reconciliation_status !== 'absorbed_by_ml_reventa'
            && $e->event_category === 'shipping_bonus'
            && $e->movement_type === 'BONUS');
        $shipmentCostInformativeEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_SHIPMENT_COSTS
            && $e->event_role === FinancialSourceEvent::ROLE_INFORMATIVE);

        $linksCreated = 0;
        if ($cxdEvents->isNotEmpty() && $shipmentCostInformativeEvents->isNotEmpty()) {
            $primaryCxd = $cxdEvents->first();
            $cxdTotalCents = (int) $cxdEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents));

            foreach ($shipmentCostInformativeEvents as $infEvent) {
                $link = FinancialReconciliationLink::query()->firstOrCreate(
                    [
                        'informative_event_id' => $infEvent->id,
                        'authoritative_event_id' => $primaryCxd->id,
                        'link_type' => FinancialReconciliationLink::TYPE_OUTBOUND_SHIPPING_MATCH,
                    ],
                    [
                        'meli_account_id' => $order->meli_account_id,
                        'meli_order_id' => $order->id,
                        'reconciled_amount_cents' => $cxdTotalCents,
                        'notes' => 'ml_shipment_costs vinculado a Billing CHARGE/CXD para evitar doble conteo.',
                        'reconciled_at' => $now,
                    ]
                );

                if ($link->wasRecentlyCreated) {
                    $linksCreated++;
                }

                if ($infEvent->reconciliation_status !== 'superseded_by_billing') {
                    $infEvent->forceFill(['reconciliation_status' => 'superseded_by_billing'])->save();
                }
            }
        }

        $shippingOutboundSource = null;
        $shippingOutboundCents = null;
        if ($cxdEvents->isNotEmpty()) {
            $shippingOutboundCents = (int) $cxdEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents));
            $shippingOutboundSource = 'ml_billing_cxd_authoritative';
        } elseif ($reventaBillingConfirmed) {
            // En REVENTA el envío corre por cuenta de ML salvo que exista un CXD autoritativo a cargo del vendedor.
            $shippingOutboundCents = 0;
            $shippingOutboundSource = 'reventa_ml_borne_confirmed';
        } elseif ($shipmentCostInformativeEvents->isNotEmpty() && ! $isReventa) {
            // Usar la observación más reciente de shipments/{id}/costs (nunca sumar revisiones repetidas)
            $latestShipCost = $shipmentCostInformativeEvents->last();
            $shippingOutboundCents = abs((int) $latestShipCost->amount_cents);
            $shippingOutboundSource = 'ml_shipment_costs_informative';
        }

        $shippingBonusCents = $bxdEvents->isNotEmpty()
            ? (int) $bxdEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents))
            : (($cxdEvents->isNotEmpty() || $reventaBillingConfirmed) ? 0 : null);

        // Envío de devolución informado (return-cost) vs conciliado (solo Billing autoritativo de devolución)
        $returnCostEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_RETURN_COST);
        $shippingReturnInformedCents = $returnCostEvents->isNotEmpty()
            ? abs((int) $returnCostEvents->last()->amount_cents)
            : null;

        // Solo se considera envío de devolución conciliado si existe un evento autoritativo explícito de categoría shipping_return.
        // Nunca asumir que CHARGE/CXD o return-cost=0 prueban el costo definitivo de devolución.
        $authoritativeReturnShippingEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->event_category === 'shipping_return'
            && $e->event_role === FinancialSourceEvent::ROLE_AUTHORITATIVE);
        $shippingReturnReconciledCents = $authoritativeReturnShippingEvents->isNotEmpty()
            ? (int) $authoritativeReturnShippingEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents))
            : null;

        // Retenciones fiscales IVA / ISR (originales vs reembolsadas acumuladas por delta)
        $ivaOrigEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->event_category === 'tax_iva' && $e->movement_type === 'TAX_WITHHOLDING');
        $ivaRefEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->event_category === 'tax_iva' && $e->movement_type === 'TAX_REFUND');
        $hasIva = $ivaOrigEvents->isNotEmpty() || $ivaRefEvents->isNotEmpty();
        $taxIvaOriginalCents = $hasIva ? (int) $ivaOrigEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents)) : null;
        $taxIvaRefundedCents = $hasIva ? (int) $ivaRefEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents)) : null;

        $isrOrigEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->event_category === 'tax_isr' && $e->movement_type === 'TAX_WITHHOLDING');
        $isrRefEvents = $events->filter(fn (FinancialSourceEvent $e) => $e->event_category === 'tax_isr' && $e->movement_type === 'TAX_REFUND');
        $hasIsr = $isrOrigEvents->isNotEmpty() || $isrRefEvents->isNotEmpty();
        $taxIsrOriginalCents = $hasIsr ? (int) $isrOrigEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents)) : null;
        $taxIsrRefundedCents = $hasIsr ? (int) $isrRefEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents)) : null;

        // Eventos no clasificados
        $unclassifiedCount = $events->filter(fn (FinancialSourceEvent $e) => $e->event_category === 'unclassified'
            || $e->reconciliation_status === 'unclassified')->count();

        // Ajustes cross-month (bonificaciones o reembolsos fiscales en mes distinto a la venta)
        $salePeriod = $this->resolveOrderSalePeriod($order);
        $adjustmentPeriods = $events
            ->filter(fn (FinancialSourceEvent $e) => in_array($e->movement_type, ['BONUS', 'TAX_REFUND'], true)
                && filled($e->accounting_period))
            ->pluck('accounting_period')
            ->unique()
            ->values()
            ->all();

        $hasCrossMonthAdjustments = false;
        if ($salePeriod !== null) {
            foreach ($adjustmentPeriods as $period) {
                if ($period !== $salePeriod) {
                    $hasCrossMonthAdjustments = true;
                    break;
                }
            }
        }

        // Estado de reclamo, devolución y dinero
        [$returnStatus, $moneyStatus, $returnMeta] = $this->deriveReturnAndMoneyStatus($order, $events);

        // P0-05 (Caso D): detectar bonificaciones sin cargo original (comisión o envío)
        // para impedir que una comisión/envío neto negativo genere utilidad ficticia.
        $hasOrphanCommissionBonus = $bvEvents->isNotEmpty() && $cvEvents->isEmpty();
        $hasOrphanShippingBonus = $bxdEvents->isNotEmpty() && $cxdEvents->isEmpty();
        $hasOrphanBonusWithoutOriginal = $hasOrphanCommissionBonus || $hasOrphanShippingBonus;
        $effectiveIncompleteSourceData = $hasIncompleteSourceData || $hasOrphanBonusWithoutOriginal;

        // Estado general de conciliación
        $hasAuthoritativeBilling = $events->contains(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_BILLING
            && $e->event_role === FinancialSourceEvent::ROLE_AUTHORITATIVE)
            || $reventaBillingConfirmed;

        $reconciliationStatus = $this->deriveReconciliationStatus(
            unclassifiedCount: $unclassifiedCount,
            returnStatus: $returnStatus,
            moneyStatus: $moneyStatus,
            hasIncompleteSourceData: $effectiveIncompleteSourceData,
            hasAuthoritativeBilling: $hasAuthoritativeBilling,
        );

        $platformNetChargesZero = $hasAuthoritativeBilling
            && ($commissionNetCents ?? 0) === 0
            && (($shippingOutboundCents ?? 0) - ($shippingBonusCents ?? 0)) === 0;
        $platformNetTaxesZero = ($hasIva || $hasIsr)
            && (($taxIvaOriginalCents ?? 0) - ($taxIvaRefundedCents ?? 0)) === 0
            && (($taxIsrOriginalCents ?? 0) - ($taxIsrRefundedCents ?? 0)) === 0;

        $summaryMeta = array_merge([
            'sale_modality' => $modalityInfo['modality'],
            'sale_modality_confidence' => $modalityInfo['confidence'],
            'sale_modality_source' => $modalityInfo['source'],
            'reventa_charges_included_in_net' => $isReventa,
            'absorbed_ml_reventa_events_count' => $absorbedReventaEvents->count(),
            'shipping_outbound_source' => $shippingOutboundSource,
            'sale_period' => $salePeriod,
            'adjustment_periods' => $adjustmentPeriods,
            'events_total' => $events->count(),
            'has_authoritative_billing' => $hasAuthoritativeBilling,
            'platform_net_charges_zero' => $platformNetChargesZero,
            'platform_net_taxes_zero' => $platformNetTaxesZero,
            'has_orphan_bonus_without_original_charge' => $hasOrphanBonusWithoutOriginal,
            'orphan_commission_bonus' => $hasOrphanCommissionBonus,
            'orphan_shipping_bonus' => $hasOrphanShippingBonus,
            'physical_receipt_confirmed' => false,
            'return_cost_zero_is_informative_only' => $shippingReturnInformedCents === 0,
        ], $returnMeta, $extraMeta);

        $reconciliation = MeliOrderFinancialReconciliation::query()->updateOrCreate(
            ['meli_order_id' => $order->id],
            [
                'meli_account_id' => $order->meli_account_id,
                'order_id' => (string) $order->order_id,
                'reconciliation_status' => $reconciliationStatus,
                'return_status' => $returnStatus,
                'money_status' => $moneyStatus,
                'commission_original_cents' => $commissionOriginalCents,
                'commission_bonus_cents' => $commissionBonusCents,
                'commission_net_cents' => $commissionNetCents,
                'shipping_outbound_cents' => $shippingOutboundCents,
                'shipping_bonus_cents' => $shippingBonusCents,
                'shipping_return_informed_cents' => $shippingReturnInformedCents,
                'shipping_return_reconciled_cents' => $shippingReturnReconciledCents,
                'tax_iva_original_cents' => $taxIvaOriginalCents,
                'tax_iva_refunded_cents' => $taxIvaRefundedCents,
                'tax_isr_original_cents' => $taxIsrOriginalCents,
                'tax_isr_refunded_cents' => $taxIsrRefundedCents,
                'unclassified_events_count' => $unclassifiedCount,
                'has_cross_month_adjustments' => $hasCrossMonthAdjustments,
                'has_incomplete_source_data' => $effectiveIncompleteSourceData,
                'last_synced_at' => $now,
                'summary_meta' => $summaryMeta,
            ]
        );

        return [
            'reconciliation' => $reconciliation,
            'links_created' => $linksCreated,
        ];
    }

    private function resolveOrderSalePeriod(MeliOrder $order): ?string
    {
        $raw = is_array($order->raw) ? $order->raw : [];
        $dateCandidate = $raw['date_created'] ?? $order->created_at?->toIso8601String();
        if (! is_scalar($dateCandidate) || trim((string) $dateCandidate) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $dateCandidate)->format('Y-m');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  Collection<int, FinancialSourceEvent>  $events
     * @return array{0: string, 1: ?string, 2: array<string, mixed>}
     */
    private function deriveReturnAndMoneyStatus(MeliOrder $order, Collection $events): array
    {
        $latestClaimEvent = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_CLAIM)->last();
        $latestReturnEvent = $events->filter(fn (FinancialSourceEvent $e) => $e->source === FinancialSourceEvent::SOURCE_ML_RETURNS_V2)->last();

        $claimPayload = is_array($latestClaimEvent?->payload) ? $latestClaimEvent->payload : [];
        $returnPayload = is_array($latestReturnEvent?->payload) ? $latestReturnEvent->payload : [];

        $claimStatus = mb_strtolower(trim((string) ($claimPayload['status'] ?? '')));
        $claimStage = mb_strtolower(trim((string) ($claimPayload['stage'] ?? '')));
        $rawReturnStatus = mb_strtolower(trim((string) ($returnPayload['return_status'] ?? '')));
        $rawShipmentStatus = mb_strtolower(trim((string) ($returnPayload['shipment_status'] ?? '')));
        $moneyStatus = mb_strtolower(trim((string) ($returnPayload['status_money'] ?? '')));
        $moneyStatus = $moneyStatus !== '' ? $moneyStatus : null;

        $meta = array_filter([
            'claim_status' => $claimStatus !== '' ? $claimStatus : null,
            'claim_stage' => $claimStage !== '' ? $claimStage : null,
            'ml_return_status' => $rawReturnStatus !== '' ? $rawReturnStatus : null,
            'ml_return_shipment_status' => $rawShipmentStatus !== '' ? $rawShipmentStatus : null,
            'return_quantity_reported' => $returnPayload['return_quantity'] ?? null,
        ], static fn ($v) => $v !== null);

        if ($latestReturnEvent !== null) {
            if ($moneyStatus === 'refunded') {
                return ['refunded_pending_physical', $moneyStatus, $meta];
            }

            if (in_array($rawReturnStatus, ['label_generated', 'pending', 'ready_to_ship'], true)
                || in_array($rawShipmentStatus, ['ready_to_ship', 'pending', 'handling'], true)) {
                return ['label_generated', $moneyStatus, $meta];
            }

            if (in_array($rawReturnStatus, ['shipped', 'in_transit'], true)
                || in_array($rawShipmentStatus, ['shipped', 'in_transit'], true)) {
                return ['in_transit', $moneyStatus, $meta];
            }

            if (in_array($rawReturnStatus, ['delivered'], true)
                || in_array($rawShipmentStatus, ['delivered'], true)) {
                return ['delivered_pending_inspection', $moneyStatus, $meta];
            }

            if (in_array($rawReturnStatus, ['cancelled', 'expired', 'failed'], true)) {
                return ['return_cancelled', $moneyStatus, $meta];
            }

            return ['return_pending', $moneyStatus, $meta];
        }

        if ($latestClaimEvent !== null) {
            if (in_array($claimStatus, ['opened', 'open'], true) || in_array($claimStage, ['claim', 'dispute', 'mediation', 'mediations'], true)) {
                return ['claim_open', $moneyStatus, $meta];
            }

            if ($claimStatus === 'closed') {
                return ['claim_closed_no_return', $moneyStatus, $meta];
            }
        }

        // Respaldo con estado local de la orden si está cancelada/devuelta pero sin eventos de reclamo todavía
        $orderStatus = mb_strtolower(trim((string) $order->status));
        if (in_array($orderStatus, ['cancelled', 'canceled', 'refunded', 'partially_refunded'], true)) {
            return ['order_cancelled_pending_evidence', $moneyStatus, $meta];
        }

        return ['none', $moneyStatus, $meta];
    }

    private function deriveReconciliationStatus(
        int $unclassifiedCount,
        string $returnStatus,
        ?string $moneyStatus,
        bool $hasIncompleteSourceData,
        bool $hasAuthoritativeBilling,
    ): string {
        if ($unclassifiedCount > 0) {
            return 'unclassified_events';
        }

        if ($returnStatus === 'claim_open') {
            return 'disputed';
        }

        if (in_array($returnStatus, [
            'label_generated',
            'in_transit',
            'refunded_pending_physical',
            'delivered_pending_inspection',
            'return_pending',
            'order_cancelled_pending_evidence',
        ], true)) {
            return 'return_pending_physical';
        }

        if ($moneyStatus === 'retained') {
            return 'disputed';
        }

        if ($hasIncompleteSourceData) {
            return 'partial';
        }

        if ($hasAuthoritativeBilling) {
            return 'platform_reconciled';
        }

        return 'pending';
    }
}
