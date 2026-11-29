<?php

namespace App\Services\Profitability;

use App\Models\FinancialSourceEvent;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\ReturnCase;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseItemInspection;
use App\Models\ReturnCaseMovement;
use Illuminate\Support\Facades\Schema;

class ReturnCaseEconomicsService
{
    /** @var ?array<int, \Illuminate\Support\Collection<int, FinancialSourceEvent>> */
    private ?array $preloadedBuyerRefundEvents = null;

    /**
     * Precarga en bloque los eventos autoritativos de reembolso al comprador para eliminar consultas N+1.
     *
     * @param  list<int>  $orderIds
     */
    public function preloadBuyerRefundEvents(array $orderIds): void
    {
        $this->preloadedBuyerRefundEvents = [];
        if ($orderIds === [] || ! Schema::hasTable('financial_source_events')) {
            return;
        }

        $grouped = FinancialSourceEvent::query()
            ->whereIn('meli_order_id', $orderIds)
            ->where('event_role', FinancialSourceEvent::ROLE_AUTHORITATIVE)
            ->where('event_category', 'buyer_refund')
            ->get()
            ->groupBy('meli_order_id');

        foreach ($orderIds as $oid) {
            $this->preloadedBuyerRefundEvents[(int) $oid] = $grouped->get((int) $oid, collect());
        }
    }
    /**
     * Calcula el desglose económico completo de un expediente de devolución,
     * integrando el ledger financiero ML (PASO 3.1) en centavos enteros,
     * sin doble conteo de cargos en múltiples expedientes, sin doble conteo
     * entre nota de crédito y reembolso bancario, y sin ceros artificiales.
     *
     * @return array<string, mixed>
     */
    public function calculate(ReturnCase $case): array
    {
        $relations = ['items', 'movements', 'order.financialReconciliation', 'order.items'];
        if (Schema::hasTable('return_case_item_inspections')) {
            $relations[] = 'items.inspections';
        }
        $case->loadMissing($relations);

        $order = $case->order;
        $reconciliation = $order?->financialReconciliation;

        $originalSaleCents = $this->resolveOrderGrossSaleCents($order);
        $currencyId = $this->resolveCurrency($order);

        // Detectar si existen múltiples expedientes vinculados a la misma orden
        $siblingCasesCount = $order !== null
            ? ReturnCase::query()->where('meli_order_id', $order->id)->count()
            : 1;
        $hasSiblingCases = $siblingCasesCount > 1;

        // 1. Datos automáticos del ledger financiero ML (única fuente de verdad para cargos de plataforma)
        $ledger = $this->extractLedgerSection($order, $reconciliation, $originalSaleCents);

        // 2. Costos de adquisición, inspección por cantidades y valor recuperable (activo) de partidas
        $hasUnknownCost = false;
        $hasPendingInspection = false;
        $hasUnreceivedItems = false;
        $totalAffectedCostCents = 0;
        $rawRecoverableMerchandiseCents = 0;
        $totalImpairmentLossCents = 0;
        $hasImpairmentCalculable = true;
        $totalPhysicalSold = 0;
        $totalPhysicalAffected = 0;
        $totalPhysicalReceived = 0;
        $totalRecoverableUnits = 0;

        $itemsBreakdown = [];

        foreach ($case->items as $item) {
            $unitsPerQty = max(1, (int) $item->units_per_commercial_qty);
            $physicalSold = max(1, (int) $item->physical_qty_sold);
            $totalPhysicalSold += $physicalSold;

            $splits = ($item->relationLoaded('inspections') && $item->inspections->isNotEmpty())
                ? $item->inspections
                : collect();

            $claimedPhys = (int) $item->qty_claimed * $unitsPerQty;
            $authorizedPhys = (int) $item->qty_authorized * $unitsPerQty;
            $receivedPhys = (int) $item->qty_received_physical;
            $splitTotalQty = (int) $splits->sum('quantity');

            $affectedPhys = min($physicalSold, max($splitTotalQty, $receivedPhys, $authorizedPhys, $claimedPhys));
            if ($affectedPhys <= 0) {
                $affectedPhys = $physicalSold;
            }
            $totalPhysicalAffected += $affectedPhys;
            $totalPhysicalReceived += $receivedPhys;

            $unitCostCents = $item->unit_acquisition_cost_cents;
            $affectedCostCents = null;
            if ($unitCostCents === null) {
                $hasUnknownCost = true;
                $hasImpairmentCalculable = false;
            } else {
                $affectedCostCents = $unitCostCents * $affectedPhys;
                $totalAffectedCostCents += $affectedCostCents;
            }

            $itemRecoverableCents = null;
            $itemRecoverableUnits = 0;
            $itemPendingInspection = false;
            $splitsBreakdown = [];

            if ($splits->isNotEmpty()) {
                // Inspección granular por cantidades (ej. juego4: 2 nuevas, 1 dañada, 1 no recibida)
                $sumRecCents = 0;
                foreach ($splits as $sp) {
                    /** @var ReturnCaseItemInspection $sp */
                    $qty = (int) $sp->quantity;
                    $cond = (string) $sp->physical_condition;
                    $spRecCents = null;

                    if ($cond === ReturnCaseItem::CONDITION_PENDIENTE_INSPECCION) {
                        $itemPendingInspection = true;
                        $hasPendingInspection = true;
                    } elseif ($cond === ReturnCaseItem::CONDITION_NO_RECIBIDA) {
                        $hasUnreceivedItems = true;
                        $spRecCents = 0;
                    } elseif ($cond === ReturnCaseItem::CONDITION_NO_RECUPERABLE) {
                        $spRecCents = 0;
                    } elseif ($cond === ReturnCaseItem::CONDITION_NUEVA_VENDIBLE) {
                        if ($sp->total_recoverable_value_cents !== null) {
                            $spRecCents = max(0, (int) $sp->total_recoverable_value_cents);
                        } elseif ($sp->unit_recoverable_value_cents !== null) {
                            $spRecCents = max(0, (int) $sp->unit_recoverable_value_cents) * $qty;
                        } elseif ($unitCostCents !== null) {
                            $spRecCents = $unitCostCents * $qty;
                        }
                        $itemRecoverableUnits += $qty;
                    } elseif (in_array($cond, [ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO, ReturnCaseItem::CONDITION_DANADA], true)) {
                        if ($sp->total_recoverable_value_cents !== null) {
                            $spRecCents = max(0, (int) $sp->total_recoverable_value_cents);
                        } elseif ($sp->unit_recoverable_value_cents !== null) {
                            $spRecCents = max(0, (int) $sp->unit_recoverable_value_cents) * $qty;
                        } elseif ($cond === ReturnCaseItem::CONDITION_DANADA) {
                            $spRecCents = 0;
                        } else {
                            $itemPendingInspection = true;
                            $hasPendingInspection = true;
                        }
                        if ($spRecCents !== null && $spRecCents > 0) {
                            $itemRecoverableUnits += $qty;
                        }
                    }

                    if ($spRecCents !== null) {
                        $sumRecCents += $spRecCents;
                    }

                    $splitsBreakdown[] = [
                        'id' => $sp->id,
                        'quantity' => $qty,
                        'physical_condition' => $cond,
                        'unit_recoverable_value' => $this->centsToMxn($sp->unit_recoverable_value_cents),
                        'total_recoverable_value' => $this->centsToMxn($spRecCents),
                        'disposition' => $sp->disposition,
                        'inspection_evidence' => $sp->inspection_evidence,
                    ];
                }

                // Si las piezas inspeccionadas cubren menos que las afectadas, queda inspección pendiente
                if ($splitTotalQty < $affectedPhys) {
                    $itemPendingInspection = true;
                    $hasPendingInspection = true;
                }

                if (! $itemPendingInspection) {
                    $itemRecoverableCents = $sumRecCents;
                }
            } else {
                $condition = (string) $item->physical_condition;
                if ($condition === ReturnCaseItem::CONDITION_PENDIENTE_INSPECCION) {
                    $itemPendingInspection = true;
                    $hasPendingInspection = true;
                } elseif ($condition === ReturnCaseItem::CONDITION_NO_RECIBIDA) {
                    $hasUnreceivedItems = true;
                    $itemRecoverableCents = 0;
                } elseif ($condition === ReturnCaseItem::CONDITION_NO_RECUPERABLE) {
                    $itemRecoverableCents = 0;
                } elseif ($condition === ReturnCaseItem::CONDITION_NUEVA_VENDIBLE) {
                    if ($item->recoverable_value_cents !== null) {
                        $itemRecoverableCents = max(0, (int) $item->recoverable_value_cents);
                    } elseif ($unitCostCents !== null) {
                        $itemRecoverableCents = $unitCostCents * $receivedPhys;
                    }
                    $itemRecoverableUnits = $receivedPhys;
                } elseif (in_array($condition, [ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO, ReturnCaseItem::CONDITION_DANADA], true)) {
                    if ($item->recoverable_value_cents !== null) {
                        $itemRecoverableCents = max(0, (int) $item->recoverable_value_cents);
                    } elseif ($condition === ReturnCaseItem::CONDITION_DANADA) {
                        $itemRecoverableCents = 0;
                    } else {
                        $itemPendingInspection = true;
                        $hasPendingInspection = true;
                    }
                    if ($itemRecoverableCents !== null && $itemRecoverableCents > 0) {
                        $itemRecoverableUnits = $receivedPhys;
                    }
                }
            }

            if ($itemRecoverableCents !== null) {
                $rawRecoverableMerchandiseCents += $itemRecoverableCents;
            }
            $totalRecoverableUnits += $itemRecoverableUnits;

            $impairmentCents = ($affectedCostCents !== null && $itemRecoverableCents !== null)
                ? max(0, $affectedCostCents - $itemRecoverableCents)
                : null;
            if ($impairmentCents !== null) {
                $totalImpairmentLossCents += $impairmentCents;
            } else {
                $hasImpairmentCalculable = false;
            }

            $carryingValuePerUnitCents = ($itemRecoverableCents !== null && $itemRecoverableUnits > 0)
                ? (int) round($itemRecoverableCents / $itemRecoverableUnits)
                : null;

            $itemsBreakdown[] = [
                'id' => $item->id,
                'sku' => $item->sku,
                'title' => $item->title,
                'compound_type' => $item->compound_type,
                'units_per_commercial_qty' => $unitsPerQty,
                'commercial_qty_sold' => $item->commercial_qty_sold,
                'physical_qty_sold' => $physicalSold,
                'affected_physical_qty' => $affectedPhys,
                'qty_received_physical' => $receivedPhys,
                'unit_acquisition_cost' => $this->centsToMxn($unitCostCents),
                'affected_acquisition_cost' => $this->centsToMxn($affectedCostCents),
                'affected_acquisition_cost_cents' => $affectedCostCents,
                'cost_source' => $item->cost_source,
                'cost_has_historical_evidence' => (bool) $item->cost_has_historical_evidence,
                'physical_condition' => (string) $item->physical_condition,
                'recoverable_value' => $this->centsToMxn($itemRecoverableCents),
                'recoverable_value_cents' => $itemRecoverableCents,
                'recoverable_units' => $itemRecoverableUnits,
                'future_resale_cost_basis_per_unit' => $this->centsToMxn($carryingValuePerUnitCents),
                'future_resale_cost_basis_per_unit_cents' => $carryingValuePerUnitCents,
                'impairment_loss' => $this->centsToMxn($impairmentCents),
                'impairment_loss_cents' => $impairmentCents,
                'disposition' => $item->disposition,
                'inspections' => $splitsBreakdown,
            ];
        }

        // 3. Movimientos internos / proveedor (deduplicados por recovery_group_key para evitar doble conteo NC + Reembolso)
        $recoveryGroups = [];
        $providerPenaltiesEffectiveCents = 0;
        $providerPenaltiesInformativeCents = 0;
        $providerShippingCents = 0;
        $internalExpensesCents = 0;
        $manualAdjustmentsNetCents = 0;

        foreach ($case->movements as $mov) {
            $amt = (int) $mov->amount_cents;
            $status = (string) ($mov->settlement_status ?: ReturnCaseMovement::SETTLEMENT_APPLIED);

            if (in_array($mov->movement_type, [ReturnCaseMovement::TYPE_PROVIDER_REFUND, ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE], true)) {
                $groupKey = filled($mov->recovery_group_key)
                    ? ('grp:'.trim((string) $mov->recovery_group_key))
                    : ('mov:'.$mov->id);

                if (! isset($recoveryGroups[$groupKey])) {
                    $recoveryGroups[$groupKey] = [
                        'approved_cents' => 0,
                        'credit_note_issued_cents' => 0,
                        'applied_cents' => 0,
                        'cash_received_cents' => 0,
                    ];
                }

                $absAmt = abs($amt);
                $recoveryGroups[$groupKey]['approved_cents'] = max($recoveryGroups[$groupKey]['approved_cents'], $absAmt);

                if ($mov->movement_type === ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE) {
                    $recoveryGroups[$groupKey]['credit_note_issued_cents'] = max($recoveryGroups[$groupKey]['credit_note_issued_cents'], $absAmt);
                }

                if (in_array($status, [ReturnCaseMovement::SETTLEMENT_APPLIED, ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED], true)) {
                    $recoveryGroups[$groupKey]['applied_cents'] = max($recoveryGroups[$groupKey]['applied_cents'], $absAmt);
                }

                // Solo dinero efectivamente depositado (las notas de crédito pendientes de aplicación NO son efectivo recibido)
                if ($mov->movement_type === ReturnCaseMovement::TYPE_PROVIDER_REFUND
                    && $status === ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED) {
                    $recoveryGroups[$groupKey]['cash_received_cents'] = max($recoveryGroups[$groupKey]['cash_received_cents'], $absAmt);
                }

                continue;
            }

            switch ($mov->movement_type) {
                case ReturnCaseMovement::TYPE_PROVIDER_PENALTY:
                    if ($mov->included_in_net_refund) {
                        $providerPenaltiesInformativeCents += abs($amt);
                    } else {
                        $providerPenaltiesEffectiveCents += abs($amt);
                    }
                    break;
                case ReturnCaseMovement::TYPE_PROVIDER_SHIPPING:
                    $providerShippingCents += abs($amt);
                    break;
                case ReturnCaseMovement::TYPE_INTERNAL_EXPENSE:
                    $internalExpensesCents += abs($amt);
                    break;
                case ReturnCaseMovement::TYPE_MANUAL_ADJUSTMENT:
                case ReturnCaseMovement::TYPE_CORRECTION:
                    $manualAdjustmentsNetCents += $amt;
                    break;
            }
        }

        $providerApprovedCents = 0;
        $providerCreditNoteIssuedCents = 0;
        $providerAppliedCents = 0;
        $providerCashReceivedCents = 0;
        foreach ($recoveryGroups as $grp) {
            $providerApprovedCents += $grp['approved_cents'];
            $providerCreditNoteIssuedCents += $grp['credit_note_issued_cents'];
            $providerAppliedCents += $grp['applied_cents'];
            $providerCashReceivedCents += $grp['cash_received_cents'];
        }
        $providerPendingFromGroupsCents = max(0, $providerApprovedCents - $providerAppliedCents);

        // 4. Regla anti-doble-conteo de activo:
        // Si Syscom aprobó reembolso total y retuvo la mercancía, NO reconocer además valor recuperable de la misma mercancía.
        // En reembolso parcial, solo reconocer valor recuperable si hay mercancía efectivamente devuelta al almacén (rejected_recoverable o inspección parcial).
        $syscomStatus = (string) ($case->syscom_request_status ?? '');
        $providerKeptMerchandise = $case->channel === 'syscom'
            && in_array($syscomStatus, ['approved_full', 'shipped_to_provider'], true);

        $effectiveRecoverableMerchandiseCents = null;
        if ($providerKeptMerchandise) {
            $effectiveRecoverableMerchandiseCents = 0;
        } elseif ($case->channel === 'syscom' && $syscomStatus === 'approved_partial' && $hasPendingInspection) {
            // Reembolso parcial sin mercancía recuperable inspeccionada en almacén: proveedor retuvo la pieza
            $effectiveRecoverableMerchandiseCents = 0;
        } elseif (! $hasPendingInspection) {
            $effectiveRecoverableMerchandiseCents = $rawRecoverableMerchandiseCents;
        }

        $inspectionBlocks = $hasPendingInspection
            && ! in_array($syscomStatus, ['approved_full', 'approved_partial', 'rejected_non_recoverable'], true);

        // 5. Reembolsos pendientes del proveedor
        $awaitingProvider = $case->channel === 'syscom' && in_array($case->status, [
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
            ReturnCase::STATUS_ENVIADO_PROVEEDOR,
            ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
        ], true);

        $pendingProviderRefundCents = null;
        if ($awaitingProvider) {
            $pendingProviderRefundCents = $hasUnknownCost
                ? null
                : max($providerPendingFromGroupsCents, max(0, $totalAffectedCostCents - $providerAppliedCents));
        } else {
            $pendingProviderRefundCents = $providerPendingFromGroupsCents;
        }

        // 6. Costo logístico de devoluciones
        $mlOutboundNetCents = $hasSiblingCases ? null : $ledger['shipping_outbound_net_cents'];
        $mlReturnShipCents = $hasSiblingCases ? null : ($ledger['shipping_return_reconciled_cents'] ?? $ledger['shipping_return_informed_cents']);
        $returnLogisticCostCents = ($mlOutboundNetCents ?? 0) + ($mlReturnShipCents ?? 0) + $providerShippingCents;
        $hasAnyLogisticEvidence = $mlOutboundNetCents !== null || $mlReturnShipCents !== null || $providerShippingCents > 0;

        // 7. Verificar evidencia faltante (todos los motivos, no solo el primero)
        $missingEvidence = [];
        if ($hasUnknownCost) {
            $missingEvidence[] = 'Costo histórico de adquisición desconocido en una o más partidas.';
        }
        if ($inspectionBlocks) {
            $missingEvidence[] = 'Inspección física o valor recuperable pendiente de definir.';
        }
        if (in_array($case->status, [
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION,
            ReturnCase::STATUS_ETIQUETA_GENERADA,
            ReturnCase::STATUS_EN_TRANSITO,
        ], true)) {
            $missingEvidence[] = 'Mercancía aún no recibida físicamente en almacén.';
        }
        if ($awaitingProvider) {
            $missingEvidence[] = 'Resolución o reembolso del proveedor pendiente.';
        }
        if ($providerPendingFromGroupsCents > 0) {
            $missingEvidence[] = 'Recuperación de proveedor aprobada/nota de crédito pendiente de aplicación.';
        }
        if ($ledger['money_status'] === 'refunded' && $ledger['buyer_refund_confirmed_cents'] === null) {
            $missingEvidence[] = 'Reembolso al comprador reportado (refunded) sin importe monetario confirmado.';
        }
        if ($reconciliation !== null && $reconciliation->unclassified_events_count > 0) {
            $missingEvidence[] = 'Existen eventos financieros de Mercado Libre sin clasificar.';
        }
        if ($reconciliation !== null && $reconciliation->has_incomplete_source_data) {
            $missingEvidence[] = 'El ledger de Mercado Libre tiene datos incompletos.';
        }

        $isEvidenceComplete = $missingEvidence === [];

        // 8. Cargos de plataforma aplicables al expediente (0 si hay múltiples expedientes -> permanecen a nivel orden)
        $platformChargesForCaseCents = $hasSiblingCases ? 0 : ($ledger['platform_net_charges_cents'] ?? 0);

        $reconciledProfitCents = null;
        $definitiveLossCents = null;
        $committedCapitalCents = null;

        if (! $hasUnknownCost) {
            if ($isEvidenceComplete) {
                $committedCapitalCents = 0;
                $merchRecoverable = $effectiveRecoverableMerchandiseCents ?? 0;

                // Activo recuperable reduce la pérdida por costo de mercancía (NO se reconoce como efectivo)
                $netEconomicResultCents = $providerAppliedCents
                    + $merchRecoverable
                    + $manualAdjustmentsNetCents
                    - $totalAffectedCostCents
                    - $platformChargesForCaseCents
                    - $providerPenaltiesEffectiveCents
                    - $providerShippingCents
                    - $internalExpensesCents;

                $reconciledProfitCents = $netEconomicResultCents;
                $definitiveLossCents = $netEconomicResultCents < 0 ? abs($netEconomicResultCents) : 0;
            } else {
                $alreadyRecovered = $providerAppliedCents + ($effectiveRecoverableMerchandiseCents ?? 0);
                $committedCapitalCents = max(0, $totalAffectedCostCents - $alreadyRecovered);
            }
        }

        return [
            'currency_id' => $currencyId,
            'economic_status' => $isEvidenceComplete ? 'reconciled' : 'pending',
            'missing_evidence' => $missingEvidence,
            'has_unknown_cost' => $hasUnknownCost,
            'has_pending_inspection' => $inspectionBlocks,
            'has_unreceived_items' => $hasUnreceivedItems,
            'provider_kept_merchandise' => $providerKeptMerchandise,
            'sibling_cases_count' => $siblingCasesCount,
            'platform_charges_allocated_to_case' => ! $hasSiblingCases,

            // Separación estricta de conceptos económicos
            'estimated_profit' => null,
            'reconciled_profit' => $this->centsToMxn($reconciledProfitCents),
            'reconciled_profit_cents' => $reconciledProfitCents,
            'definitive_loss' => $this->centsToMxn($definitiveLossCents),
            'definitive_loss_cents' => $definitiveLossCents,
            'committed_capital' => $this->centsToMxn($committedCapitalCents),
            'committed_capital_cents' => $committedCapitalCents,
            'recoverable_merchandise_value' => $this->centsToMxn($effectiveRecoverableMerchandiseCents),
            'recoverable_merchandise_value_cents' => $effectiveRecoverableMerchandiseCents,
            'recoverable_units' => $totalRecoverableUnits,
            'impairment_loss' => $hasImpairmentCalculable ? $this->centsToMxn($totalImpairmentLossCents) : null,
            'impairment_loss_cents' => $hasImpairmentCalculable ? $totalImpairmentLossCents : null,

            // Recuperaciones de proveedor separadas (Sección 2.4)
            'provider_recovery_approved' => $this->centsToMxn($providerApprovedCents),
            'provider_recovery_approved_cents' => $providerApprovedCents,
            'provider_credit_note_issued' => $this->centsToMxn($providerCreditNoteIssuedCents),
            'provider_credit_note_issued_cents' => $providerCreditNoteIssuedCents,
            'provider_recovery_applied' => $this->centsToMxn($providerAppliedCents),
            'provider_recovery_applied_cents' => $providerAppliedCents,
            'provider_cash_received' => $this->centsToMxn($providerCashReceivedCents),
            'provider_cash_received_cents' => $providerCashReceivedCents,
            'pending_provider_refund' => $this->centsToMxn($pendingProviderRefundCents),
            'pending_provider_refund_cents' => $pendingProviderRefundCents,
            'received_provider_recoveries' => $this->centsToMxn($providerAppliedCents),
            'received_provider_recoveries_cents' => $providerAppliedCents,

            'return_logistic_cost' => $hasAnyLogisticEvidence ? $this->centsToMxn($returnLogisticCostCents) : null,
            'return_logistic_cost_cents' => $hasAnyLogisticEvidence ? $returnLogisticCostCents : null,

            // Componentes detallados
            'affected_acquisition_cost' => $hasUnknownCost ? null : $this->centsToMxn($totalAffectedCostCents),
            'affected_acquisition_cost_cents' => $hasUnknownCost ? null : $totalAffectedCostCents,
            'provider_penalties_effective' => $this->centsToMxn($providerPenaltiesEffectiveCents),
            'provider_penalties_effective_cents' => $providerPenaltiesEffectiveCents,
            'provider_penalties_included_in_net' => $this->centsToMxn($providerPenaltiesInformativeCents),
            'provider_shipping' => $this->centsToMxn($providerShippingCents),
            'provider_shipping_cents' => $providerShippingCents,
            'internal_expenses' => $this->centsToMxn($internalExpensesCents),
            'internal_expenses_cents' => $internalExpensesCents,
            'manual_adjustments_net' => $this->centsToMxn($manualAdjustmentsNetCents),
            'manual_adjustments_net_cents' => $manualAdjustmentsNetCents,

            // Cantidades agregadas
            'total_physical_sold' => $totalPhysicalSold,
            'total_physical_affected' => $totalPhysicalAffected,
            'total_physical_received' => $totalPhysicalReceived,

            // Datos automáticos del ledger ML
            'ledger' => $ledger,
            'items' => $itemsBreakdown,
        ];
    }

    /**
     * Simula el resultado contable de una futura reventa de mercancía recuperada usando
     * su valor en libros (carrying value) como costo de ventas, evitando doble recuperación económica.
     *
     * @return array{carrying_cost_cents: int, resale_price_cents: int, resale_fees_cents: int, resale_operating_profit_cents: int}
     */
    public function calculateFutureResaleImpact(int $carryingCostCents, int $resalePriceCents, int $resaleFeesCents = 0): array
    {
        return [
            'carrying_cost_cents' => $carryingCostCents,
            'resale_price_cents' => $resalePriceCents,
            'resale_fees_cents' => $resaleFeesCents,
            'resale_operating_profit_cents' => $resalePriceCents - $carryingCostCents - $resaleFeesCents,
        ];
    }

    /**
     * Determina el importe monetario efectivamente confirmado como reembolsado al comprador.
     * NUNCA infiere el monto total desde gross_sale únicamente porque money_status === 'refunded'.
     *
     * @return array{amount_cents: ?int, source: string, payments_count: int}
     */
    public function resolveConfirmedBuyerRefund(?MeliOrder $order, ?MeliOrderFinancialReconciliation $rec): array
    {
        // 1) Evidencia explícita registrada en el ledger (ej. reporte oficial MP o evento autoritativo BUYER_REFUND)
        $meta = is_array($rec?->summary_meta) ? $rec->summary_meta : [];
        if (isset($meta['confirmed_buyer_refund_cents']) && is_numeric($meta['confirmed_buyer_refund_cents'])) {
            return [
                'amount_cents' => max(0, (int) $meta['confirmed_buyer_refund_cents']),
                'source' => (string) ($meta['confirmed_buyer_refund_source'] ?? 'ledger_confirmed'),
                'payments_count' => (int) ($meta['payments_count'] ?? 1),
            ];
        }

        if ($order !== null) {
            if ($this->preloadedBuyerRefundEvents !== null && array_key_exists((int) $order->id, $this->preloadedBuyerRefundEvents)) {
                $refundEvents = $this->preloadedBuyerRefundEvents[(int) $order->id];
            } elseif (Schema::hasTable('financial_source_events')) {
                $refundEvents = FinancialSourceEvent::query()
                    ->where('meli_order_id', $order->id)
                    ->where('event_role', FinancialSourceEvent::ROLE_AUTHORITATIVE)
                    ->where('event_category', 'buyer_refund')
                    ->get();
            } else {
                $refundEvents = collect();
            }

            if ($refundEvents->isNotEmpty()) {
                return [
                    'amount_cents' => (int) $refundEvents->sum(fn (FinancialSourceEvent $e) => abs((int) $e->amount_cents)),
                    'source' => 'financial_source_events_authoritative',
                    'payments_count' => $refundEvents->pluck('payment_id')->filter()->unique()->count() ?: 1,
                ];
            }
        }

        // 2) Evidencia monetaria explícita en raw.payments (soporta reembolsos parciales y múltiples pagos)
        $raw = is_array($order?->raw) ? $order->raw : [];
        $payments = is_array($raw['payments'] ?? null) ? $raw['payments'] : [];
        $refundedSumCents = 0;
        $hasExplicitRefundField = false;

        foreach ($payments as $p) {
            if (! is_array($p)) {
                continue;
            }
            if (array_key_exists('transaction_amount_refunded', $p) && is_numeric($p['transaction_amount_refunded'])) {
                $val = (float) $p['transaction_amount_refunded'];
                if ($val > 0) {
                    $refundedSumCents += (int) round($val * 100);
                    $hasExplicitRefundField = true;
                }
            } elseif (isset($p['status']) && in_array(strtolower((string) $p['status']), ['refunded', 'charged_back'], true)
                && isset($p['refunded_amount']) && is_numeric($p['refunded_amount']) && (float) $p['refunded_amount'] > 0) {
                $refundedSumCents += (int) round((float) $p['refunded_amount'] * 100);
                $hasExplicitRefundField = true;
            }
        }

        if ($hasExplicitRefundField) {
            return [
                'amount_cents' => $refundedSumCents,
                'source' => 'order_payments_explicit',
                'payments_count' => count($payments),
            ];
        }

        // Sin evidencia monetaria explícita -> devolver null (NUNCA inferir desde gross_sale)
        return [
            'amount_cents' => null,
            'source' => 'unconfirmed',
            'payments_count' => count($payments),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractLedgerSection(?MeliOrder $order, ?MeliOrderFinancialReconciliation $rec, int $originalSaleCents): array
    {
        $commOrig = $rec?->commission_original_cents;
        $commBonus = $rec?->commission_bonus_cents;
        $commNet = $rec?->commission_net_cents;

        $shipOut = $rec?->shipping_outbound_cents;
        $shipBonus = $rec?->shipping_bonus_cents;
        $shipOutNet = ($shipOut !== null) ? ($shipOut - ($shipBonus ?? 0)) : null;

        $shipRetInf = $rec?->shipping_return_informed_cents;
        $shipRetRec = $rec?->shipping_return_reconciled_cents;

        $ivaOrig = $rec?->tax_iva_original_cents;
        $ivaRef = $rec?->tax_iva_refunded_cents;
        $isrOrig = $rec?->tax_isr_original_cents;
        $isrRef = $rec?->tax_isr_refunded_cents;

        $refundInfo = $this->resolveConfirmedBuyerRefund($order, $rec);
        $buyerRefundCents = $refundInfo['amount_cents'];

        // Cargos netos de plataforma (sin retenciones fiscales acreditables)
        $platformNetChargesCents = null;
        if ($commNet !== null || $shipOutNet !== null || $shipRetRec !== null || ($shipRetInf !== null && $shipRetInf > 0)) {
            $platformNetChargesCents = ($commNet ?? 0)
                + ($shipOutNet ?? 0)
                + ($shipRetRec ?? ($shipRetInf ?? 0));
        }

        return [
            'has_ledger_data' => $rec !== null,
            'reconciliation_status' => $rec?->reconciliation_status ?? 'pending',
            'return_status' => $rec?->return_status ?? 'none',
            'money_status' => $rec?->money_status,
            'has_cross_month_adjustments' => (bool) ($rec?->has_cross_month_adjustments ?? false),
            'original_sale' => $this->centsToMxn($originalSaleCents),
            'original_sale_cents' => $originalSaleCents,
            'buyer_refund_status' => $rec?->money_status,
            'buyer_refund' => $this->centsToMxn($buyerRefundCents),
            'buyer_refund_confirmed_cents' => $buyerRefundCents,
            'buyer_refund_source' => $refundInfo['source'],
            'payments_count' => $refundInfo['payments_count'],
            'commission_original' => $this->centsToMxn($commOrig),
            'commission_bonus' => $this->centsToMxn($commBonus),
            'commission_net' => $this->centsToMxn($commNet),
            'commission_net_cents' => $commNet,
            'shipping_outbound' => $this->centsToMxn($shipOut),
            'shipping_bonus' => $this->centsToMxn($shipBonus),
            'shipping_outbound_net' => $this->centsToMxn($shipOutNet),
            'shipping_outbound_net_cents' => $shipOutNet,
            'shipping_return_informed' => $this->centsToMxn($shipRetInf),
            'shipping_return_informed_cents' => $shipRetInf,
            'shipping_return_reconciled' => $this->centsToMxn($shipRetRec),
            'shipping_return_reconciled_cents' => $shipRetRec,
            'tax_iva_original' => $this->centsToMxn($ivaOrig),
            'tax_iva_refunded' => $this->centsToMxn($ivaRef),
            'tax_isr_original' => $this->centsToMxn($isrOrig),
            'tax_isr_refunded' => $this->centsToMxn($isrRef),
            'platform_net_charges_cents' => $platformNetChargesCents,
            'platform_net_charges' => $this->centsToMxn($platformNetChargesCents),
            'last_synced_at' => $rec?->last_synced_at?->toIso8601String(),
        ];
    }

    private function resolveOrderGrossSaleCents(?MeliOrder $order): int
    {
        if ($order === null) {
            return 0;
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $gross = (float) data_get($raw, 'total_amount', 0);
        if ($gross <= 0 && $order->relationLoaded('items')) {
            $gross = (float) $order->items->sum(fn ($i) => ((float) $i->unit_price) * ((int) $i->quantity));
        }

        return (int) round(max(0.0, $gross) * 100);
    }

    private function resolveCurrency(?MeliOrder $order): string
    {
        $raw = is_array($order?->raw) ? $order->raw : [];
        $c = strtoupper(trim((string) ($raw['currency_id'] ?? 'MXN')));

        return $c !== '' ? $c : 'MXN';
    }

    private function centsToMxn(?int $cents): ?float
    {
        return $cents !== null ? round($cents / 100, 2) : null;
    }
}
