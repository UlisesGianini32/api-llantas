<?php

namespace App\Services\Profitability;

use App\Models\FinancialSourceEvent;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\ReturnCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class OrderConsolidatedEconomicsService
{
    public const QUALITY_ESTIMADA = 'estimada';

    public const QUALITY_PENDIENTE_CLASIFICACION = 'pendiente_clasificacion';

    public const QUALITY_PENDIENTE_DATOS_ML = 'pendiente_datos_ml';

    public const QUALITY_PENDIENTE_DEVOLUCION = 'pendiente_devolucion';

    public const QUALITY_PENDIENTE_INSPECCION = 'pendiente_inspeccion';

    public const QUALITY_PENDIENTE_PROVEEDOR = 'pendiente_proveedor';

    public const QUALITY_PENDIENTE_EVIDENCIA_COSTO = 'pendiente_evidencia_costo';

    public const QUALITY_PENDIENTE_CONCILIACION_EFECTIVO = 'pendiente_conciliacion_efectivo';

    public const QUALITY_CONCILIADA = 'conciliada';

    public const QUALITY_REABIERTA_AJUSTES = 'reabierta_ajustes';

    /** @var array<string, string> */
    public const QUALITY_LABELS = [
        self::QUALITY_ESTIMADA => 'Estimada',
        self::QUALITY_PENDIENTE_CLASIFICACION => 'Pendiente de clasificación de modalidad',
        self::QUALITY_PENDIENTE_DATOS_ML => 'Pendiente de datos financieros de ML',
        self::QUALITY_PENDIENTE_DEVOLUCION => 'Pendiente de devolución',
        self::QUALITY_PENDIENTE_INSPECCION => 'Pendiente de inspección',
        self::QUALITY_PENDIENTE_PROVEEDOR => 'Pendiente de proveedor',
        self::QUALITY_PENDIENTE_EVIDENCIA_COSTO => 'Pendiente de evidencia histórica de costo',
        self::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO => 'Pendiente de conciliación de efectivo',
        self::QUALITY_CONCILIADA => 'Conciliada',
        self::QUALITY_REABIERTA_AJUSTES => 'Reabierta por ajustes posteriores',
    ];

    /** @var ?array<int, Collection<int, FinancialSourceEvent>> */
    private ?array $preloadedMpCashEventsByOrder = null;

    /** @var ?bool */
    private ?bool $hasFinancialSourceEventsTable = null;

    public function __construct(
        private readonly ReturnCaseEconomicsService $returnCaseEconomics,
    ) {}

    /**
     * Precarga en bloque evidencia de liquidación de efectivo y eventos de reembolso para eliminar N+1.
     *
     * @param  list<int>  $orderIds
     */
    public function preloadForOrders(array $orderIds): void
    {
        $this->returnCaseEconomics->preloadBuyerRefundEvents($orderIds);
        $this->preloadedMpCashEventsByOrder = [];

        if ($orderIds === [] || ! $this->hasFinancialSourceEventsTable()) {
            return;
        }

        $grouped = FinancialSourceEvent::query()
            ->whereIn('meli_order_id', $orderIds)
            ->whereIn('source', ['mp_release_report', 'mp_settlement_report'])
            ->whereIn('event_category', ['cash_release', 'cash_settlement', 'buyer_refund', 'funds_retained', 'funds_unblocked', 'chargeback'])
            ->get(['id', 'meli_order_id', 'source', 'event_category', 'amount_cents'])
            ->groupBy('meli_order_id');

        foreach ($orderIds as $oid) {
            $oidInt = (int) $oid;
            $this->preloadedMpCashEventsByOrder[$oidInt] = $grouped->get($oidInt, collect());
        }
    }

    /**
     * Proyección económica consolidada de una orden (única fuente de cálculo en centavos enteros).
     * Integra: datos base de orden + ledger financiero ML (PASO 3.1) + todos los expedientes de devolución (PASO 3.2)
     * sin duplicar cargos de plataforma cuando existen múltiples expedientes en la misma orden.
     *
     * @param  array<string, mixed>  $baseOrderData
     * @param  Collection<int, ReturnCase>  $orderReturnCases
     * @return array<string, mixed>
     */
    public function consolidateOrder(
        MeliOrder $order,
        array $baseOrderData,
        ?MeliOrderFinancialReconciliation $reconciliation,
        Collection $orderReturnCases,
    ): array {
        $currencyId = $this->resolveCurrency($order);
        $saleModality = (string) ($baseOrderData['sale_modality'] ?? MeliSaleModalityClassifier::MODALITY_CONVENTIONAL);
        $saleModalityLabel = (string) ($baseOrderData['sale_modality_label'] ?? 'Convencional');
        $revenueBasis = (string) ($baseOrderData['revenue_basis'] ?? 'gross_sale');
        $listingPriceCents = is_numeric($baseOrderData['listing_price'] ?? null)
            ? (int) round(((float) $baseOrderData['listing_price']) * 100)
            : null;
        $buyerPaidAmountCents = is_numeric($baseOrderData['buyer_paid_amount'] ?? null)
            ? (int) round(((float) $baseOrderData['buyer_paid_amount']) * 100)
            : null;
        $sellerRevenueCents = (int) round(((float) ($baseOrderData['seller_revenue'] ?? $baseOrderData['gross_sale'] ?? 0.0)) * 100);
        $originalSaleCents = $sellerRevenueCents;
        $isCancelledOrReturned = (bool) ($baseOrderData['is_cancelled_or_returned'] ?? false);
        $hasReturnCases = $orderReturnCases->isNotEmpty();

        // 1. Reembolso confirmado al comprador (NUNCA inferido desde gross_sale sin evidencia monetaria;
        // Hallazgo H3: jamás sobrescribir con 0 un reembolso parcial confirmado aunque la orden esté pagada sin expediente local).
        $refundInfo = $this->returnCaseEconomics->resolveConfirmedBuyerRefund($order, $reconciliation);
        $buyerRefundConfirmedCents = $refundInfo['amount_cents'];
        if ($buyerRefundConfirmedCents === null && ! $isCancelledOrReturned && ! $hasReturnCases && ($reconciliation?->money_status !== 'refunded')) {
            $buyerRefundConfirmedCents = 0;
        }

        $netSaleRevenueCents = $buyerRefundConfirmedCents !== null
            ? ($originalSaleCents - $buyerRefundConfirmedCents)
            : null;

        // 2. Costo histórico de adquisición (Corrección B: preserva costo original incluso si Syscom fue cancelado)
        $productCostFloat = $baseOrderData['product_cost'] ?? null;
        $historicalCostCents = is_numeric($productCostFloat) ? (int) round(((float) $productCostFloat) * 100) : null;
        $hasHistoricalCostEvidence = (bool) ($baseOrderData['cost_has_historical_evidence'] ?? false);
        $isSyscomCancelled = (bool) ($baseOrderData['syscom_order_cancelled'] ?? ($order->syscom_order_cancelled_at !== null));
        $originalCostFloat = $baseOrderData['syscom_original_cost'] ?? $productCostFloat;
        $originalAcquisitionCostCents = is_numeric($originalCostFloat) ? (int) round(((float) $originalCostFloat) * 100) : $historicalCostCents;

        // 3. Cargos de Mercado Libre a nivel ORDEN (contabilizados UNA SOLA VEZ aunque existan múltiples expedientes)
        $mlCommissionNetCents = $reconciliation?->commission_net_cents;
        if ($mlCommissionNetCents === null && ($baseOrderData['meli_fee_is_exact'] ?? false)) {
            $mlCommissionNetCents = (int) round(((float) ($baseOrderData['meli_fee'] ?? 0.0)) * 100);
        }

        $shippingFeeFloat = $baseOrderData['shipping_fee'] ?? null;
        $shippingStatus = (string) ($baseOrderData['shipping_cost_status'] ?? 'unknown');
        $mlOutboundNetCents = null;
        if (is_numeric($shippingFeeFloat) && in_array($shippingStatus, ['confirmed_billing', 'confirmed_api', 'confirmed_payload', 'confirmed_zero', 'reventa_ml_borne_confirmed'], true)) {
            $mlOutboundNetCents = (int) round(((float) $shippingFeeFloat) * 100);
        } elseif ($reconciliation !== null && $reconciliation->shipping_outbound_cents !== null) {
            $mlOutboundNetCents = $reconciliation->shipping_outbound_cents - ($reconciliation->shipping_bonus_cents ?? 0);
        }

        $mlReturnReconciledCents = $reconciliation?->shipping_return_reconciled_cents;
        $mlReturnInformedCents = $reconciliation?->shipping_return_informed_cents;

        $mlLogisticNetCents = null;
        if ($mlOutboundNetCents !== null) {
            $mlLogisticNetCents = $mlOutboundNetCents + ($mlReturnReconciledCents ?? 0);
        }

        // 4. Retenciones fiscales netas (separadas de utilidad operativa)
        $taxWithholdingsNetCents = null;
        if ($reconciliation !== null && ($reconciliation->tax_iva_original_cents !== null || $reconciliation->tax_isr_original_cents !== null)) {
            $ivaNet = ($reconciliation->tax_iva_original_cents ?? 0) - ($reconciliation->tax_iva_refunded_cents ?? 0);
            $isrNet = ($reconciliation->tax_isr_original_cents ?? 0) - ($reconciliation->tax_isr_refunded_cents ?? 0);
            $taxWithholdingsNetCents = $ivaNet + $isrNet;
        } elseif (is_numeric($baseOrderData['taxes_fee'] ?? null) && ($baseOrderData['tax_status'] ?? '') === 'real') {
            $taxWithholdingsNetCents = (int) round(((float) $baseOrderData['taxes_fee']) * 100);
        }

        // 5. Consolidación de expedientes de devolución de esta orden (sin duplicar cargos de plataforma)
        $providerAppliedCents = 0;
        $providerCashReceivedCents = 0;
        $providerPendingCents = 0;
        $providerPendingUnknown = false;
        $recoverableAssetCents = 0;
        $recoverableAssetUnknown = false;
        $internalExpensesCents = 0;
        $impairmentLossCents = 0;
        $impairmentUnknown = false;
        $committedCapitalCents = 0;
        $committedCapitalUnknown = false;

        $anyCaseReopened = false;
        $anyCasePendingReturn = false;
        $anyCasePendingInspection = false;
        $anyCasePendingProvider = false;
        $anyCaseUnknownCost = false;

        foreach ($orderReturnCases as $rc) {
            $rcEcon = $this->returnCaseEconomics->calculate($rc);
            $providerAppliedCents += (int) ($rcEcon['provider_recovery_applied_cents'] ?? 0);
            $providerCashReceivedCents += (int) ($rcEcon['provider_cash_received_cents'] ?? 0);

            if ($rcEcon['pending_provider_refund_cents'] === null) {
                $providerPendingUnknown = true;
            } else {
                $providerPendingCents += (int) $rcEcon['pending_provider_refund_cents'];
            }

            if ($rcEcon['recoverable_merchandise_value_cents'] === null) {
                $recoverableAssetUnknown = true;
            } else {
                $recoverableAssetCents += (int) $rcEcon['recoverable_merchandise_value_cents'];
            }

            $internalExpensesCents += (int) ($rcEcon['provider_penalties_effective_cents'] ?? 0)
                + (int) ($rcEcon['provider_shipping_cents'] ?? 0)
                + (int) ($rcEcon['internal_expenses_cents'] ?? 0)
                - (int) ($rcEcon['manual_adjustments_net_cents'] ?? 0);

            if ($rcEcon['impairment_loss_cents'] === null) {
                $impairmentUnknown = true;
            } else {
                $impairmentLossCents += (int) $rcEcon['impairment_loss_cents'];
            }

            if ($rcEcon['committed_capital_cents'] === null) {
                $committedCapitalUnknown = true;
            } else {
                $committedCapitalCents += (int) $rcEcon['committed_capital_cents'];
            }

            if ((bool) ($rc->meta['reopened_for_adjustments'] ?? false)) {
                $anyCaseReopened = true;
            }
            if (in_array($rc->status, [
                ReturnCase::STATUS_PENDIENTE_DEVOLUCION,
                ReturnCase::STATUS_ETIQUETA_GENERADA,
                ReturnCase::STATUS_EN_TRANSITO,
            ], true)) {
                $anyCasePendingReturn = true;
            }
            if ((bool) ($rcEcon['has_pending_inspection'] ?? false)) {
                $anyCasePendingInspection = true;
            }
            if (in_array($rc->status, [
                ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
                ReturnCase::STATUS_ENVIADO_PROVEEDOR,
                ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
            ], true) || ($rcEcon['pending_provider_refund_cents'] ?? 0) > 0) {
                $anyCasePendingProvider = true;
            }
            if ((bool) ($rcEcon['has_unknown_cost'] ?? false)) {
                $anyCaseUnknownCost = true;
            }
        }

        // 6. Determinar TODOS los motivos pendientes (Sección 5 — no solo el primero)
        $pendingReasons = [];

        if ($anyCaseReopened) {
            $pendingReasons[] = self::QUALITY_REABIERTA_AJUSTES;
        }
        if ($saleModality === MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_CLASIFICACION;
        }
        if ($reconciliation === null
            || $reconciliation->unclassified_events_count > 0
            || $reconciliation->has_incomplete_source_data
            || $mlCommissionNetCents === null
            || $mlLogisticNetCents === null) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_DATOS_ML;
        }
        if (($isCancelledOrReturned && ! $hasReturnCases) || $anyCasePendingReturn) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_DEVOLUCION;
        }
        if ($anyCasePendingInspection) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_INSPECCION;
        }
        if ($anyCasePendingProvider) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_PROVEEDOR;
        }
        // Corrección B (PASO 5.3): si el pedido Syscom fue cancelado, no asumir reembolso automático ni costo $0.
        // Mantener bloqueada la utilidad conciliada hasta tener evidencia explícita en expediente de devolución/proveedor.
        if ($isSyscomCancelled && (! $hasReturnCases || $anyCasePendingProvider)) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_PROVEEDOR;
        }
        if ($historicalCostCents === null || ! $hasHistoricalCostEvidence || $anyCaseUnknownCost) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_EVIDENCIA_COSTO;
        }

        // Conciliación de efectivo (Hallazgo H3): exigir cobertura monetaria completa respaldada
        // sin fondos retenidos ni contracargos abiertos. Un reembolso aislado o liberación parcial NO confirman conciliación.
        $expectedMlNetCashCents = (
            $netSaleRevenueCents !== null
            && $mlCommissionNetCents !== null
            && $mlLogisticNetCents !== null
            && $taxWithholdingsNetCents !== null
        )
            ? ($netSaleRevenueCents - $mlCommissionNetCents - $mlLogisticNetCents - $taxWithholdingsNetCents)
            : null;

        $hasCashSettlementEvidence = $this->hasCashSettlementEvidence(
            order: $order,
            reconciliation: $reconciliation,
            expectedMlNetCashCents: $expectedMlNetCashCents,
            buyerRefundConfirmedCents: $buyerRefundConfirmedCents,
            originalSaleCents: $originalSaleCents,
        );
        $hasUnconfirmedBuyerRefund = ($isCancelledOrReturned || $hasReturnCases || $reconciliation?->money_status === 'refunded')
            && $buyerRefundConfirmedCents === null;
        $hasUnsettledProviderCredit = $providerAppliedCents > $providerCashReceivedCents;
        $hasUnreconciledCash = ! $hasCashSettlementEvidence
            || $hasUnconfirmedBuyerRefund
            || $taxWithholdingsNetCents === null
            || ($mlReturnInformedCents !== null && $mlReturnInformedCents > 0 && $mlReturnReconciledCents === null);

        if ($hasUnreconciledCash) {
            $pendingReasons[] = self::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO;
        }

        $pendingReasons = array_values(array_unique($pendingReasons));

        // 7. Estado principal de calidad económica
        $qualityState = $this->derivePrimaryQualityState(
            pendingReasons: $pendingReasons,
            hasLedger: $reconciliation !== null,
            hasReturnCases: $hasReturnCases,
            isCancelledOrReturned: $isCancelledOrReturned,
        );

        // 8. Utilidad operativa conciliada y pérdida definitiva (solo con evidencia económica completa)
        $economicBlockers = array_intersect($pendingReasons, [
            self::QUALITY_PENDIENTE_CLASIFICACION,
            self::QUALITY_PENDIENTE_DATOS_ML,
            self::QUALITY_PENDIENTE_DEVOLUCION,
            self::QUALITY_PENDIENTE_INSPECCION,
            self::QUALITY_PENDIENTE_PROVEEDOR,
            self::QUALITY_PENDIENTE_EVIDENCIA_COSTO,
            self::QUALITY_REABIERTA_AJUSTES,
        ]);

        $canComputeReconciledOperating = $economicBlockers === []
            && ! $hasUnconfirmedBuyerRefund
            && $netSaleRevenueCents !== null
            && $historicalCostCents !== null
            && $mlCommissionNetCents !== null
            && $mlLogisticNetCents !== null
            && ! $recoverableAssetUnknown;

        $operatingProfitReconciledCents = null;
        $definitiveLossCents = null;
        if ($canComputeReconciledOperating) {
            $operatingProfitReconciledCents = $netSaleRevenueCents
                - $historicalCostCents
                - $mlCommissionNetCents
                - $mlLogisticNetCents
                + $providerAppliedCents
                + $recoverableAssetCents
                - $internalExpensesCents;

            $definitiveLossCents = $operatingProfitReconciledCents < 0 ? abs($operatingProfitReconciledCents) : 0;
        }

        // 9. Flujo de efectivo conciliado vs estimado (EXCLUYE mercancía recuperable y notas de crédito no depositadas en efectivo)
        $estimatedCashflowCents = null;
        if ($canComputeReconciledOperating && $taxWithholdingsNetCents !== null) {
            $estimatedCashflowCents = $netSaleRevenueCents
                - $historicalCostCents
                - $mlCommissionNetCents
                - $mlLogisticNetCents
                - $taxWithholdingsNetCents
                + $providerCashReceivedCents
                - $internalExpensesCents;
        }

        $reconciledCashflowCents = null;
        if ($estimatedCashflowCents !== null && $hasCashSettlementEvidence && ! $hasUnreconciledCash && ! $hasUnsettledProviderCredit) {
            $reconciledCashflowCents = $estimatedCashflowCents;
        }

        $finalCommittedCapitalCents = null;
        if ($hasReturnCases) {
            $finalCommittedCapitalCents = $committedCapitalUnknown ? null : $committedCapitalCents;
        } elseif ($isCancelledOrReturned) {
            $finalCommittedCapitalCents = $historicalCostCents;
        } else {
            $finalCommittedCapitalCents = 0;
        }

        $syscomCostDisposition = 'incurred';
        if ($isSyscomCancelled) {
            if ($historicalCostCents !== null && $providerCashReceivedCents >= $historicalCostCents && $historicalCostCents > 0) {
                $syscomCostDisposition = 'refunded_cash';
            } elseif ($historicalCostCents !== null && $providerAppliedCents >= $historicalCostCents && $historicalCostCents > 0) {
                $syscomCostDisposition = 'credit_note_applied';
            } elseif ($providerAppliedCents > 0) {
                $syscomCostDisposition = 'partial_recovery';
            } else {
                $syscomCostDisposition = 'cancelled_pending_provider_evidence';
            }
        }

        return [
            'order_id' => (string) $order->order_id,
            'meli_order_id' => $order->id,
            'meli_account_id' => $order->meli_account_id,
            'channel' => (string) ($baseOrderData['channel'] ?? 'otro'),
            'sale_modality' => $saleModality,
            'sale_modality_label' => $saleModalityLabel,
            'revenue_basis' => $revenueBasis,
            'listing_price_cents' => $listingPriceCents,
            'buyer_paid_amount_cents' => $buyerPaidAmountCents,
            'seller_revenue_cents' => $sellerRevenueCents,
            'currency_id' => $currencyId,
            'quality_state' => $qualityState,
            'quality_label' => self::QUALITY_LABELS[$qualityState] ?? $qualityState,
            'pending_reasons' => $pendingReasons,
            'pending_reason_labels' => array_map(
                static fn (string $code): string => self::QUALITY_LABELS[$code] ?? $code,
                $pendingReasons
            ),
            'return_cases_count' => $orderReturnCases->count(),
            'syscom_order_cancelled' => $isSyscomCancelled,
            'syscom_cost_disposition' => $syscomCostDisposition,

            // Desglose económico en centavos enteros
            'original_sale_cents' => $originalSaleCents,
            'buyer_refund_confirmed_cents' => $buyerRefundConfirmedCents,
            'net_sale_revenue_cents' => $netSaleRevenueCents,
            'original_acquisition_cost_cents' => $originalAcquisitionCostCents,
            'historical_acquisition_cost_cents' => $historicalCostCents,
            'ml_commission_net_cents' => $mlCommissionNetCents,
            'ml_logistic_net_cents' => $mlLogisticNetCents,
            'ml_return_shipping_reconciled_cents' => $mlReturnReconciledCents,
            'provider_monetary_recoveries_cents' => $providerAppliedCents,
            'provider_cash_received_cents' => $providerCashReceivedCents,
            'provider_pending_recoveries_cents' => $providerPendingUnknown ? null : $providerPendingCents,
            'recoverable_merchandise_asset_cents' => $recoverableAssetUnknown ? null : $recoverableAssetCents,
            'internal_expenses_cents' => $internalExpensesCents,
            'impairment_loss_cents' => $impairmentUnknown ? null : $impairmentLossCents,
            'operating_profit_reconciled_cents' => $operatingProfitReconciledCents,
            'definitive_loss_cents' => $definitiveLossCents,
            'committed_capital_cents' => $finalCommittedCapitalCents,
            'tax_withholdings_net_cents' => $taxWithholdingsNetCents,
            'estimated_cashflow_cents' => $estimatedCashflowCents,
            'reconciled_cashflow_cents' => $reconciledCashflowCents,
            'has_cash_settlement_evidence' => $hasCashSettlementEvidence,

            // Vistas MXN derivadas de centavos
            'original_sale' => $this->centsToMxn($originalSaleCents),
            'buyer_refund_confirmed' => $this->centsToMxn($buyerRefundConfirmedCents),
            'net_sale_revenue' => $this->centsToMxn($netSaleRevenueCents),
            'original_acquisition_cost' => $this->centsToMxn($originalAcquisitionCostCents),
            'historical_acquisition_cost' => $this->centsToMxn($historicalCostCents),
            'ml_commission_net' => $this->centsToMxn($mlCommissionNetCents),
            'ml_logistic_net' => $this->centsToMxn($mlLogisticNetCents),
            'ml_return_shipping_reconciled' => $this->centsToMxn($mlReturnReconciledCents),
            'provider_monetary_recoveries' => $this->centsToMxn($providerAppliedCents),
            'provider_cash_received' => $this->centsToMxn($providerCashReceivedCents),
            'provider_pending_recoveries' => $providerPendingUnknown ? null : $this->centsToMxn($providerPendingCents),
            'recoverable_merchandise_asset' => $recoverableAssetUnknown ? null : $this->centsToMxn($recoverableAssetCents),
            'internal_expenses' => $this->centsToMxn($internalExpensesCents),
            'impairment_loss' => $impairmentUnknown ? null : $this->centsToMxn($impairmentLossCents),
            'operating_profit_reconciled' => $this->centsToMxn($operatingProfitReconciledCents),
            'definitive_loss' => $this->centsToMxn($definitiveLossCents),
            'committed_capital' => $this->centsToMxn($finalCommittedCapitalCents),
            'tax_withholdings_net' => $this->centsToMxn($taxWithholdingsNetCents),
            'estimated_cashflow' => $this->centsToMxn($estimatedCashflowCents),
            'reconciled_cashflow' => $this->centsToMxn($reconciledCashflowCents),
        ];
    }

    private function hasCashSettlementEvidence(
        MeliOrder $order,
        ?MeliOrderFinancialReconciliation $reconciliation,
        ?int $expectedMlNetCashCents,
        ?int $buyerRefundConfirmedCents,
        int $originalSaleCents,
    ): bool {
        $events = $this->resolveMpCashEventsForOrder($order);

        return $this->evaluateCashSettlementEvidence(
            events: $events,
            reconciliation: $reconciliation,
            expectedMlNetCashCents: $expectedMlNetCashCents,
            buyerRefundConfirmedCents: $buyerRefundConfirmedCents,
            originalSaleCents: $originalSaleCents,
        );
    }

    /**
     * @return Collection<int, FinancialSourceEvent>
     */
    private function resolveMpCashEventsForOrder(MeliOrder $order): Collection
    {
        if ($this->preloadedMpCashEventsByOrder !== null && array_key_exists((int) $order->id, $this->preloadedMpCashEventsByOrder)) {
            return $this->preloadedMpCashEventsByOrder[(int) $order->id];
        }

        if (! $this->hasFinancialSourceEventsTable()) {
            return collect();
        }

        return FinancialSourceEvent::query()
            ->where('meli_order_id', $order->id)
            ->whereIn('source', ['mp_release_report', 'mp_settlement_report'])
            ->whereIn('event_category', ['cash_release', 'cash_settlement', 'buyer_refund', 'funds_retained', 'funds_unblocked', 'chargeback'])
            ->get(['id', 'meli_order_id', 'source', 'event_category', 'amount_cents']);
    }

    /**
     * Criterio conservador de cobertura monetaria (Hallazgo H3 — idéntico en precarga y consulta individual):
     * - Fondos retenidos sin desbloquear o contracargos -> false.
     * - Reembolso aislado sin liquidación de la venta -> false.
     * - Liberación parcial inferior al neto esperado de ML -> false.
     * - Cobertura completa respaldada por eventos MP (o confirmación explícita sin conflictos) -> true.
     *
     * @param  Collection<int, FinancialSourceEvent>  $events
     */
    private function evaluateCashSettlementEvidence(
        Collection $events,
        ?MeliOrderFinancialReconciliation $reconciliation,
        ?int $expectedMlNetCashCents,
        ?int $buyerRefundConfirmedCents,
        int $originalSaleCents,
    ): bool {
        // 1. Fondos retenidos o contracargo bloquean siempre la conciliación de efectivo
        $retainedCents = 0;
        $unblockedCents = 0;
        $releasedCents = 0;
        $refundCashCents = 0;

        foreach ($events as $ev) {
            $cat = (string) $ev->event_category;
            $amt = (int) $ev->amount_cents;

            if ($cat === 'chargeback') {
                return false;
            }
            if ($cat === 'funds_retained') {
                $retainedCents += abs($amt);
            } elseif ($cat === 'funds_unblocked') {
                $unblockedCents += abs($amt);
            } elseif (in_array($cat, ['cash_release', 'cash_settlement'], true)) {
                $releasedCents += $amt;
            } elseif ($cat === 'buyer_refund') {
                $refundCashCents += abs($amt);
            }
        }

        if ($retainedCents > $unblockedCents) {
            return false;
        }

        // 2. Si existen eventos de MP, verificar cobertura monetaria completa (no basta la mera existencia de 1 evento)
        if ($events->isNotEmpty()) {
            if ($expectedMlNetCashCents === null) {
                return false;
            }

            if ($expectedMlNetCashCents > 0) {
                // Venta con entrada neta esperada en ML: exige liberación total (>= neto esperado).
                // Un reembolso aislado (releasedCents <= 0) o liberación parcial (< expectedMlNetCashCents) NO concilia.
                return $releasedCents >= $expectedMlNetCashCents;
            }

            // Orden con reembolso total / neto esperado <= 0: exige evidencia explícita de reembolso o liquidación completa
            if ($buyerRefundConfirmedCents !== null && $buyerRefundConfirmedCents >= $originalSaleCents && $originalSaleCents > 0) {
                return $refundCashCents >= $buyerRefundConfirmedCents;
            }

            return false;
        }

        // 3. Sin eventos MP: solo aceptar si existe confirmación explícita verificada en summary_meta
        $meta = is_array($reconciliation?->summary_meta) ? $reconciliation->summary_meta : [];

        return (bool) ($meta['cash_settlement_confirmed'] ?? false);
    }

    /**
     * Agrega indicadores consolidados a nivel global o por canal con cobertura explícita
     * y referencias de órdenes para consulta de detalle (drilldown).
     *
     * @param  Collection<int, array<string, mixed>>  $consolidatedOrders
     * @return array<string, mixed>
     */
    public function aggregateConsolidated(Collection $consolidatedOrders): array
    {
        $totalOrders = $consolidatedOrders->count();
        $reconciledOrders = $consolidatedOrders->filter(fn (array $o) => $o['quality_state'] === self::QUALITY_CONCILIADA);
        $pendingOrders = $consolidatedOrders->filter(fn (array $o) => $o['quality_state'] !== self::QUALITY_CONCILIADA);

        $originalSalesCents = (int) $consolidatedOrders->sum('original_sale_cents');
        $confirmedRefundsKnown = $consolidatedOrders->filter(fn (array $o) => $o['buyer_refund_confirmed_cents'] !== null);
        $confirmedRefundsCents = $confirmedRefundsKnown->isNotEmpty() ? (int) $confirmedRefundsKnown->sum('buyer_refund_confirmed_cents') : ($totalOrders === 0 ? 0 : null);

        $reconciledProfitKnown = $consolidatedOrders->filter(fn (array $o) => $o['operating_profit_reconciled_cents'] !== null);
        $reconciledProfitCents = $reconciledProfitKnown->isNotEmpty() ? (int) $reconciledProfitKnown->sum('operating_profit_reconciled_cents') : ($totalOrders === 0 ? 0 : null);

        $definitiveLossKnown = $consolidatedOrders->filter(fn (array $o) => $o['definitive_loss_cents'] !== null && (int) $o['definitive_loss_cents'] > 0);
        $definitiveLossCents = (int) $definitiveLossKnown->sum('definitive_loss_cents');

        $committedCapKnown = $consolidatedOrders->filter(fn (array $o) => $o['committed_capital_cents'] !== null);
        $committedCapCents = $committedCapKnown->isNotEmpty() ? (int) $committedCapKnown->sum('committed_capital_cents') : ($totalOrders === 0 ? 0 : null);

        $recoverableAssetKnown = $consolidatedOrders->filter(fn (array $o) => $o['recoverable_merchandise_asset_cents'] !== null);
        $recoverableAssetCents = $recoverableAssetKnown->isNotEmpty() ? (int) $recoverableAssetKnown->sum('recoverable_merchandise_asset_cents') : ($totalOrders === 0 ? 0 : null);

        $providerPendingKnown = $consolidatedOrders->filter(fn (array $o) => $o['provider_pending_recoveries_cents'] !== null);
        $providerPendingCents = $providerPendingKnown->isNotEmpty() ? (int) $providerPendingKnown->sum('provider_pending_recoveries_cents') : ($totalOrders === 0 ? 0 : null);

        $providerAppliedCents = (int) $consolidatedOrders->sum('provider_monetary_recoveries_cents');

        $cashflowKnown = $consolidatedOrders->filter(fn (array $o) => $o['reconciled_cashflow_cents'] !== null);
        $cashflowCents = $cashflowKnown->isNotEmpty() ? (int) $cashflowKnown->sum('reconciled_cashflow_cents') : ($totalOrders === 0 ? 0 : null);

        return [
            'total_orders_count' => $totalOrders,
            'reconciled_orders_count' => $reconciledOrders->count(),
            'pending_orders_count' => $pendingOrders->count(),
            'coverage_pct' => $totalOrders > 0 ? round(($reconciledOrders->count() / $totalOrders) * 100, 1) : 0.0,
            'has_incomplete_orders' => $pendingOrders->isNotEmpty(),

            'original_sales' => $this->centsToMxn($originalSalesCents),
            'confirmed_refunds' => $this->centsToMxn($confirmedRefundsCents),
            'confirmed_refunds_coverage' => $confirmedRefundsKnown->count(),
            'reconciled_profit' => $this->centsToMxn($reconciledProfitCents),
            'reconciled_profit_coverage' => $reconciledProfitKnown->count(),
            'definitive_losses' => $this->centsToMxn($definitiveLossCents),
            'definitive_losses_count' => $definitiveLossKnown->count(),
            'committed_capital' => $this->centsToMxn($committedCapCents),
            'recoverable_merchandise_value' => $this->centsToMxn($recoverableAssetCents),
            'provider_recoveries_pending' => $this->centsToMxn($providerPendingCents),
            'provider_recoveries_applied' => $this->centsToMxn($providerAppliedCents),
            'reconciled_cashflow' => $this->centsToMxn($cashflowCents),
            'reconciled_cashflow_coverage' => $cashflowKnown->count(),

            // Referencias de órdenes por indicador para drilldown en dashboard
            'drilldown_order_ids' => [
                'reconciled' => $reconciledOrders->pluck('order_id')->values()->all(),
                'pending' => $pendingOrders->pluck('order_id')->values()->all(),
                'definitive_losses' => $definitiveLossKnown->pluck('order_id')->values()->all(),
            ],
        ];
    }

    /**
     * @param  list<string>  $pendingReasons
     */
    private function derivePrimaryQualityState(
        array $pendingReasons,
        bool $hasLedger,
        bool $hasReturnCases,
        bool $isCancelledOrReturned,
    ): string {
        if ($pendingReasons === []) {
            return self::QUALITY_CONCILIADA;
        }

        if (in_array(self::QUALITY_REABIERTA_AJUSTES, $pendingReasons, true)) {
            return self::QUALITY_REABIERTA_AJUSTES;
        }
        if (in_array(self::QUALITY_PENDIENTE_CLASIFICACION, $pendingReasons, true)) {
            return self::QUALITY_PENDIENTE_CLASIFICACION;
        }
        if (in_array(self::QUALITY_PENDIENTE_DEVOLUCION, $pendingReasons, true)) {
            return self::QUALITY_PENDIENTE_DEVOLUCION;
        }
        if (in_array(self::QUALITY_PENDIENTE_INSPECCION, $pendingReasons, true)) {
            return self::QUALITY_PENDIENTE_INSPECCION;
        }
        if (in_array(self::QUALITY_PENDIENTE_PROVEEDOR, $pendingReasons, true)) {
            return self::QUALITY_PENDIENTE_PROVEEDOR;
        }
        if (in_array(self::QUALITY_PENDIENTE_EVIDENCIA_COSTO, $pendingReasons, true)) {
            return self::QUALITY_PENDIENTE_EVIDENCIA_COSTO;
        }
        if (in_array(self::QUALITY_PENDIENTE_DATOS_ML, $pendingReasons, true)) {
            return (! $hasLedger && ! $hasReturnCases && ! $isCancelledOrReturned)
                ? self::QUALITY_ESTIMADA
                : self::QUALITY_PENDIENTE_DATOS_ML;
        }
        if (in_array(self::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO, $pendingReasons, true)) {
            return self::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO;
        }

        return self::QUALITY_ESTIMADA;
    }

    private function resolveCurrency(MeliOrder $order): string
    {
        $raw = is_array($order->raw) ? $order->raw : [];
        $c = strtoupper(trim((string) ($raw['currency_id'] ?? 'MXN')));

        return $c !== '' ? $c : 'MXN';
    }

    private function hasFinancialSourceEventsTable(): bool
    {
        if ($this->hasFinancialSourceEventsTable === null) {
            $this->hasFinancialSourceEventsTable = Schema::hasTable('financial_source_events');
        }

        return $this->hasFinancialSourceEventsTable;
    }

    private function centsToMxn(?int $cents): ?float
    {
        return $cents !== null ? round($cents / 100, 2) : null;
    }
}
