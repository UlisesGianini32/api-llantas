<?php

namespace App\Services\Profitability;

use App\Models\Llanta;
use App\Models\LlantaSkuAlias;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\ProductoCompuesto;
use App\Models\ReturnCase;
use App\Models\ReturnCaseAudit;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseItemInspection;
use App\Models\ReturnCaseMovement;
use App\Models\SyscomProduct;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class ReturnCaseService
{
    public function __construct(
        private readonly ReturnCaseStateMachine $stateMachine,
        private readonly ReturnCaseEconomicsService $economics,
        private readonly ProfitabilityService $profitabilityService,
    ) {}

    /**
     * Crea o sincroniza idempotentemente un expediente de devolución a partir de una orden ML.
     * Soporta múltiples reclamos y devoluciones parciales de una misma orden sin duplicar expedientes.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function openOrSyncFromOrder(
        MeliOrder $order,
        ?string $claimId = null,
        ?string $returnId = null,
        ?User $actor = null,
        array $overrides = [],
    ): ReturnCase {
        if ($order->meli_account_id === null) {
            throw new InvalidArgumentException('La orden no tiene cuenta de Mercado Libre asociada.');
        }

        $order->loadMissing(['items', 'claims', 'financialReconciliation']);

        $cleanClaimId = trim((string) ($claimId ?? ''));
        $cleanReturnId = trim((string) ($returnId ?? ''));

        $caseKey = hash('sha256', implode('|', [
            'rc',
            (string) $order->meli_account_id,
            (string) $order->order_id,
            $cleanClaimId !== '' ? $cleanClaimId : 'no_claim',
            $cleanReturnId !== '' ? $cleanReturnId : 'no_return',
        ]));

        return DB::transaction(function () use ($order, $cleanClaimId, $cleanReturnId, $caseKey, $actor, $overrides): ReturnCase {
            $calc = $this->profitabilityService->calculateOrderProfitability($order);
            $channel = (string) ($overrides['channel'] ?? $calc['channel'] ?? 'otro');
            $rec = $order->financialReconciliation;

            $initialStatus = (string) ($overrides['status']
                ?? $this->stateMachine->mapInitialStatusFromLedger($rec?->return_status));

            $case = ReturnCase::query()->where('case_key', $caseKey)->lockForUpdate()->first();
            $created = false;
            $linkedReturnId = false;

            // Si inicialmente existía claim_id con return_id=null y ahora aparece return_id, vincular sin duplicar.
            if ($case === null && $cleanClaimId !== '' && $cleanReturnId !== '') {
                $pendingClaimCase = ReturnCase::query()
                    ->where('meli_account_id', $order->meli_account_id)
                    ->where('meli_order_id', $order->id)
                    ->where('claim_id', $cleanClaimId)
                    ->whereNull('return_id')
                    ->lockForUpdate()
                    ->first();

                if ($pendingClaimCase !== null) {
                    $pendingClaimCase->forceFill([
                        'return_id' => $cleanReturnId,
                        'case_key' => $caseKey,
                        'ml_financial_status' => $rec?->reconciliation_status ?? $pendingClaimCase->ml_financial_status,
                        'version' => $pendingClaimCase->version + 1,
                    ])->save();
                    $case = $pendingClaimCase;
                    $linkedReturnId = true;
                }
            }

            if ($case === null) {
                $case = ReturnCase::query()->create([
                    'case_key' => $caseKey,
                    'meli_account_id' => $order->meli_account_id,
                    'meli_order_id' => $order->id,
                    'order_id' => (string) $order->order_id,
                    'claim_id' => $cleanClaimId !== '' ? $cleanClaimId : null,
                    'return_id' => $cleanReturnId !== '' ? $cleanReturnId : null,
                    'channel' => $channel,
                    'status' => $initialStatus,
                    'ml_financial_status' => $rec?->reconciliation_status ?? 'pending',
                    'logistic_status' => $this->stateMachine->deriveLogisticStatus($initialStatus),
                    'inspection_status' => 'pending_inspection',
                    'responsible_user_id' => $actor?->id,
                    'internal_notes' => $overrides['internal_notes'] ?? null,
                    'version' => 1,
                ]);
                $created = true;
            } elseif (! $linkedReturnId) {
                // Sincronizar estado financiero ML sin sobrescribir ni forzar 'conciliado' el estado interno
                $case->forceFill([
                    'ml_financial_status' => $rec?->reconciliation_status ?? $case->ml_financial_status,
                ])->save();
            }

            // Crear/sincronizar partidas idempotentemente
            foreach ($order->items as $orderItem) {
                $this->syncItemFromOrderItem($case, $order, $orderItem, $channel, $overrides);
            }

            if ($created) {
                $this->audit($case, $actor, 'case_created', 'status', null, [
                    'status' => $case->status,
                    'channel' => $case->channel,
                    'claim_id' => $case->claim_id,
                    'return_id' => $case->return_id,
                ], 'Expediente de devolución abierto desde orden ML.');
            } elseif ($linkedReturnId) {
                $this->audit($case, $actor, 'return_id_linked', 'return_id', ['return_id' => null], [
                    'return_id' => $cleanReturnId,
                    'claim_id' => $cleanClaimId,
                ], 'Return ID vinculado al expediente existente sin duplicar.');
            }

            return $case->fresh(['items', 'movements', 'audits', 'meliAccount', 'order.financialReconciliation']);
        });
    }

    public function transitionStatus(
        ReturnCase $case,
        string $newStatus,
        User $actor,
        ?string $reason = null,
        ?int $expectedVersion = null,
    ): ReturnCase {
        return DB::transaction(function () use ($case, $newStatus, $actor, $reason, $expectedVersion): ReturnCase {
            /** @var ReturnCase $locked */
            $locked = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && (int) $locked->version !== $expectedVersion) {
                throw new RuntimeException('Conflicto de concurrencia: el expediente fue modificado por otro usuario.');
            }

            $oldStatus = $locked->status;
            $this->stateMachine->assertCanTransition($oldStatus, $newStatus);

            // Impedir marcar como conciliado un expediente con evidencia económica relevante pendiente (Sección 2.7)
            if ($newStatus === ReturnCase::STATUS_CONCILIADO) {
                $econCheck = $this->economics->calculate($locked);
                if ($econCheck['economic_status'] !== 'reconciled') {
                    $reasons = implode(' ', $econCheck['missing_evidence'] ?? []);
                    throw new InvalidArgumentException("No es posible conciliar el expediente con evidencia pendiente: {$reasons}");
                }
            }

            $updates = [
                'status' => $newStatus,
                'logistic_status' => $this->stateMachine->deriveLogisticStatus($newStatus),
                'version' => $locked->version + 1,
            ];

            if ($newStatus === ReturnCase::STATUS_RECIBIDO_ALMACEN && $locked->received_at === null) {
                $updates['received_at'] = Carbon::now();
            }
            if ($newStatus === ReturnCase::STATUS_CONCILIADO) {
                $updates['reconciled_at'] = Carbon::now();
            }

            $locked->forceFill($updates)->save();

            $this->audit($locked, $actor, 'status_transition', 'status', ['status' => $oldStatus], ['status' => $newStatus], $reason);

            return $locked->fresh(['items', 'movements', 'audits', 'meliAccount', 'order.financialReconciliation']);
        });
    }

    /**
     * Reabre de forma auditada un expediente conciliado cuando llegan bonificaciones,
     * reembolsos o ajustes posteriores.
     */
    public function reopenForAdjustment(ReturnCase $case, User $actor, string $reason): ReturnCase
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Debe indicar el motivo de reapertura por ajuste posterior.');
        }

        return DB::transaction(function () use ($case, $actor, $cleanReason): ReturnCase {
            /** @var ReturnCase $locked */
            $locked = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ReturnCase::STATUS_CONCILIADO) {
                throw new InvalidArgumentException('Solo se puede reabrir un expediente que ya estaba conciliado.');
            }

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $meta['reopened_for_adjustments'] = true;
            $meta['last_reopened_at'] = Carbon::now()->toIso8601String();
            $meta['last_reopened_reason'] = $cleanReason;

            $locked->forceFill([
                'status' => ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
                'logistic_status' => $this->stateMachine->deriveLogisticStatus(ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA),
                'meta' => $meta,
                'version' => $locked->version + 1,
            ])->save();

            $this->audit(
                $locked,
                $actor,
                'case_reopened_for_adjustment',
                'status',
                ['status' => ReturnCase::STATUS_CONCILIADO],
                ['status' => ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA],
                $cleanReason,
            );

            return $locked->fresh(['items', 'movements', 'audits', 'meliAccount', 'order.financialReconciliation']);
        });
    }

    /**
     * Registra inspecciones físicas desglosadas por cantidades para una misma partida
     * (ej. juego4: 2 nuevas vendibles, 1 dañada, 1 no recibida). No modifica stock ni ML.
     *
     * @param  list<array{quantity: int, physical_condition: string, unit_recoverable_value?: float|int|null, disposition?: string|null, inspection_evidence?: string|null}>  $splits
     */
    public function recordItemInspectionSplits(
        ReturnCase $case,
        ReturnCaseItem $item,
        array $splits,
        User $actor,
        ?string $reason = null,
    ): ReturnCaseItem {
        if ((int) $item->return_case_id !== (int) $case->id) {
            throw new InvalidArgumentException('La partida no pertenece al expediente indicado.');
        }

        if ($splits === []) {
            throw new InvalidArgumentException('Debe proporcionar al menos un desglose de inspección por cantidad.');
        }

        $totalQty = 0;
        foreach ($splits as $sp) {
            $qty = (int) ($sp['quantity'] ?? 0);
            $cond = (string) ($sp['physical_condition'] ?? '');
            if ($qty <= 0) {
                throw new InvalidArgumentException('Cada desglose de inspección debe tener cantidad mayor a cero.');
            }
            if (! in_array($cond, ReturnCaseItem::ALL_CONDITIONS, true)) {
                throw new InvalidArgumentException("Clasificación física inválida: '{$cond}'.");
            }
            $totalQty += $qty;
        }

        if ($totalQty > (int) $item->physical_qty_sold) {
            throw new InvalidArgumentException("La suma de piezas inspeccionadas ({$totalQty}) excede la cantidad física vendida ({$item->physical_qty_sold}).");
        }

        return DB::transaction(function () use ($case, $item, $splits, $actor, $reason): ReturnCaseItem {
            /** @var ReturnCase $lockedCase */
            $lockedCase = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();
            /** @var ReturnCaseItem $lockedItem */
            $lockedItem = ReturnCaseItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $oldSummary = $lockedItem->inspections()->get(['quantity', 'physical_condition', 'total_recoverable_value_cents'])->toArray();
            $lockedItem->inspections()->delete();

            $receivedPhys = 0;
            $conditionsSeen = [];
            $totalRecCents = 0;
            $hasUnknownRec = false;

            foreach ($splits as $sp) {
                $qty = (int) $sp['quantity'];
                $cond = (string) $sp['physical_condition'];
                $conditionsSeen[$cond] = true;

                if ($cond !== ReturnCaseItem::CONDITION_NO_RECIBIDA) {
                    $receivedPhys += $qty;
                }

                $unitRecCents = null;
                $rowTotalRecCents = null;
                if (array_key_exists('unit_recoverable_value', $sp) && $sp['unit_recoverable_value'] !== null && $sp['unit_recoverable_value'] !== '') {
                    $val = (float) $sp['unit_recoverable_value'];
                    if ($val < 0) {
                        throw new InvalidArgumentException('El valor recuperable unitario no puede ser negativo.');
                    }
                    $unitRecCents = (int) round($val * 100);
                    $rowTotalRecCents = $unitRecCents * $qty;
                } elseif (in_array($cond, [ReturnCaseItem::CONDITION_NO_RECUPERABLE, ReturnCaseItem::CONDITION_NO_RECIBIDA], true)) {
                    $unitRecCents = 0;
                    $rowTotalRecCents = 0;
                } elseif ($cond === ReturnCaseItem::CONDITION_NUEVA_VENDIBLE && $lockedItem->unit_acquisition_cost_cents !== null) {
                    $unitRecCents = $lockedItem->unit_acquisition_cost_cents;
                    $rowTotalRecCents = $unitRecCents * $qty;
                } else {
                    $hasUnknownRec = true;
                }

                if ($rowTotalRecCents !== null) {
                    $totalRecCents += $rowTotalRecCents;
                }

                ReturnCaseItemInspection::query()->create([
                    'return_case_id' => $lockedCase->id,
                    'return_case_item_id' => $lockedItem->id,
                    'quantity' => $qty,
                    'physical_condition' => $cond,
                    'unit_recoverable_value_cents' => $unitRecCents,
                    'total_recoverable_value_cents' => $rowTotalRecCents,
                    'disposition' => $sp['disposition'] ?? null,
                    'inspection_evidence' => $sp['inspection_evidence'] ?? null,
                    'user_id' => $actor->id,
                    'inspected_at' => Carbon::now(),
                ]);
            }

            $summaryCondition = count($conditionsSeen) === 1 ? array_key_first($conditionsSeen) : 'mixta';
            $lockedItem->forceFill([
                'qty_received_physical' => $receivedPhys,
                'physical_condition' => $summaryCondition,
                'recoverable_value_cents' => $hasUnknownRec ? null : $totalRecCents,
            ])->save();

            $anyPending = isset($conditionsSeen[ReturnCaseItem::CONDITION_PENDIENTE_INSPECCION]);
            $caseUpdates = [
                'inspection_status' => $anyPending ? 'pending_inspection' : 'inspected',
                'inspected_at' => $anyPending ? $lockedCase->inspected_at : Carbon::now(),
                'version' => $lockedCase->version + 1,
            ];
            if ($receivedPhys > 0 && $lockedCase->received_at === null) {
                $caseUpdates['received_at'] = Carbon::now();
            }
            if ($receivedPhys > 0 && in_array($lockedCase->status, [
                ReturnCase::STATUS_PENDIENTE_DEVOLUCION,
                ReturnCase::STATUS_ETIQUETA_GENERADA,
                ReturnCase::STATUS_EN_TRANSITO,
            ], true)) {
                $caseUpdates['status'] = ReturnCase::STATUS_RECIBIDO_ALMACEN;
                $caseUpdates['logistic_status'] = $this->stateMachine->deriveLogisticStatus(ReturnCase::STATUS_RECIBIDO_ALMACEN);
            }
            $lockedCase->forceFill($caseUpdates)->save();

            $this->audit($lockedCase, $actor, 'item_inspection_splits_updated', "item:{$lockedItem->id}", $oldSummary, $splits, $reason ?? 'Inspección granular por cantidades registrada.');

            return $lockedItem->fresh('inspections');
        });
    }

    /**
     * Registra recepción física por partida (soporta parciales de par / juego4 / múltiples partidas).
     * No modifica existencias ni publicaciones en Mercado Libre.
     *
     * @param  array<int, array{qty_received_physical: int, qty_shipped_back?: int}>  $itemsData
     */
    public function registerPhysicalReceipt(
        ReturnCase $case,
        array $itemsData,
        User $actor,
        ?string $notes = null,
        ?string $receivedAt = null,
    ): ReturnCase {
        return DB::transaction(function () use ($case, $itemsData, $actor, $notes, $receivedAt): ReturnCase {
            /** @var ReturnCase $locked */
            $locked = ReturnCase::query()->whereKey($case->id)->with('items')->lockForUpdate()->firstOrFail();
            $totalReceived = 0;
            $changes = [];

            foreach ($locked->items as $item) {
                if (! isset($itemsData[$item->id])) {
                    $totalReceived += (int) $item->qty_received_physical;

                    continue;
                }

                $row = $itemsData[$item->id];
                $qtyReceived = (int) ($row['qty_received_physical'] ?? 0);
                if ($qtyReceived < 0 || $qtyReceived > (int) $item->physical_qty_sold) {
                    throw new InvalidArgumentException("Cantidad física recibida inválida ({$qtyReceived}) para partida SKU {$item->sku} (máx {$item->physical_qty_sold}).");
                }

                $oldQty = (int) $item->qty_received_physical;
                $updates = ['qty_received_physical' => $qtyReceived];

                if (isset($row['qty_shipped_back'])) {
                    $updates['qty_shipped_back'] = max(0, min((int) $item->physical_qty_sold, (int) $row['qty_shipped_back']));
                }
                if ($qtyReceived === 0 && ($row['mark_not_received'] ?? false)) {
                    $updates['physical_condition'] = ReturnCaseItem::CONDITION_NO_RECIBIDA;
                    $updates['recoverable_value_cents'] = 0;
                    $updates['disposition'] = 'no_recibida';
                }

                $item->forceFill($updates)->save();
                $totalReceived += $qtyReceived;
                $changes[$item->id] = ['old_qty_received' => $oldQty, 'new_qty_received' => $qtyReceived];
            }

            $caseUpdates = ['version' => $locked->version + 1];
            if ($notes !== null) {
                $caseUpdates['internal_notes'] = $notes;
            }
            if ($totalReceived > 0) {
                $caseUpdates['received_at'] = $receivedAt ? Carbon::parse($receivedAt) : ($locked->received_at ?? Carbon::now());
                if (in_array($locked->status, [
                    ReturnCase::STATUS_PENDIENTE_DEVOLUCION,
                    ReturnCase::STATUS_ETIQUETA_GENERADA,
                    ReturnCase::STATUS_EN_TRANSITO,
                ], true)) {
                    $caseUpdates['status'] = ReturnCase::STATUS_RECIBIDO_ALMACEN;
                    $caseUpdates['logistic_status'] = $this->stateMachine->deriveLogisticStatus(ReturnCase::STATUS_RECIBIDO_ALMACEN);
                }
            }

            $locked->forceFill($caseUpdates)->save();
            $this->audit($locked, $actor, 'physical_receipt_registered', 'items', null, $changes, $notes ?? 'Recepción física registrada.');

            return $locked->fresh(['items', 'movements', 'audits', 'meliAccount', 'order.financialReconciliation']);
        });
    }

    /**
     * Actualiza la gestión específica RMA de Syscom.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSyscomRma(ReturnCase $case, array $data, User $actor): ReturnCase
    {
        return DB::transaction(function () use ($case, $data, $actor): ReturnCase {
            /** @var ReturnCase $locked */
            $locked = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();

            $old = $locked->only([
                'syscom_rma_folio',
                'syscom_request_status',
                'syscom_requested_at',
                'syscom_shipped_at',
                'syscom_resolved_at',
                'syscom_credit_note_folio',
                'status',
            ]);

            $reqStatus = isset($data['syscom_request_status']) ? trim((string) $data['syscom_request_status']) : $locked->syscom_request_status;
            $updates = [
                'syscom_rma_folio' => array_key_exists('syscom_rma_folio', $data) ? $data['syscom_rma_folio'] : $locked->syscom_rma_folio,
                'syscom_request_status' => $reqStatus,
                'syscom_requested_at' => ! empty($data['syscom_requested_at']) ? Carbon::parse($data['syscom_requested_at']) : $locked->syscom_requested_at,
                'syscom_shipped_at' => ! empty($data['syscom_shipped_at']) ? Carbon::parse($data['syscom_shipped_at']) : $locked->syscom_shipped_at,
                'syscom_resolved_at' => ! empty($data['syscom_resolved_at']) ? Carbon::parse($data['syscom_resolved_at']) : $locked->syscom_resolved_at,
                'syscom_credit_note_folio' => array_key_exists('syscom_credit_note_folio', $data) ? $data['syscom_credit_note_folio'] : $locked->syscom_credit_note_folio,
                'internal_notes' => array_key_exists('internal_notes', $data) ? $data['internal_notes'] : $locked->internal_notes,
                'version' => $locked->version + 1,
            ];

            $targetStatus = match ($reqStatus) {
                'requested' => ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
                'shipped_to_provider' => ReturnCase::STATUS_ENVIADO_PROVEEDOR,
                'pending_refund' => ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
                'approved_full' => ReturnCase::STATUS_REEMBOLSO_TOTAL,
                'approved_partial' => ReturnCase::STATUS_REEMBOLSO_PARCIAL,
                'rejected_recoverable' => ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
                'rejected_non_recoverable' => ReturnCase::STATUS_PERDIDA_DEFINITIVA,
                default => null,
            };

            if ($targetStatus !== null && $this->stateMachine->canTransition($locked->status, $targetStatus)) {
                $updates['status'] = $targetStatus;
                $updates['logistic_status'] = $this->stateMachine->deriveLogisticStatus($targetStatus);
            }

            $locked->forceFill($updates)->save();

            $this->audit($locked, $actor, 'syscom_rma_updated', 'syscom_rma', $old, $locked->only(array_keys($old)), $data['reason'] ?? 'Actualización RMA Syscom.');

            return $locked->fresh(['items', 'movements', 'audits', 'meliAccount', 'order.financialReconciliation']);
        });
    }

    /**
     * Registra la inspección física y clasificación económica de una partida (Llantas o Syscom rechazado).
     * No modifica existencias, reservas ni publicaciones de Mercado Libre.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateItemInspection(ReturnCase $case, ReturnCaseItem $item, array $data, User $actor): ReturnCaseItem
    {
        if ((int) $item->return_case_id !== (int) $case->id) {
            throw new InvalidArgumentException('La partida no pertenece al expediente indicado.');
        }

        $condition = (string) ($data['physical_condition'] ?? '');
        if (! in_array($condition, ReturnCaseItem::ALL_CONDITIONS, true)) {
            throw new InvalidArgumentException("Clasificación física inválida: '{$condition}'.");
        }

        return DB::transaction(function () use ($case, $item, $data, $condition, $actor): ReturnCaseItem {
            /** @var ReturnCase $lockedCase */
            $lockedCase = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();
            /** @var ReturnCaseItem $lockedItem */
            $lockedItem = ReturnCaseItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $old = $lockedItem->only(['physical_condition', 'recoverable_value_cents', 'inspection_evidence', 'disposition', 'qty_received_physical']);

            $recoverableCents = null;
            if (array_key_exists('recoverable_value', $data) && $data['recoverable_value'] !== null && $data['recoverable_value'] !== '') {
                $val = (float) $data['recoverable_value'];
                if ($val < 0) {
                    throw new InvalidArgumentException('El valor recuperable no puede ser negativo.');
                }
                $recoverableCents = (int) round($val * 100);
            } elseif (in_array($condition, [ReturnCaseItem::CONDITION_NO_RECUPERABLE, ReturnCaseItem::CONDITION_NO_RECIBIDA], true)) {
                $recoverableCents = 0;
            } elseif ($condition === ReturnCaseItem::CONDITION_NUEVA_VENDIBLE && $lockedItem->unit_acquisition_cost_cents !== null) {
                $qtyRec = isset($data['qty_received_physical']) ? (int) $data['qty_received_physical'] : (int) $lockedItem->qty_received_physical;
                $recoverableCents = $lockedItem->unit_acquisition_cost_cents * $qtyRec;
            }

            $updates = [
                'physical_condition' => $condition,
                'recoverable_value_cents' => $recoverableCents,
                'inspection_evidence' => array_key_exists('inspection_evidence', $data) ? $data['inspection_evidence'] : $lockedItem->inspection_evidence,
                'disposition' => array_key_exists('disposition', $data) ? $data['disposition'] : $lockedItem->disposition,
            ];

            if (array_key_exists('qty_received_physical', $data) && $data['qty_received_physical'] !== null) {
                $qtyRec = (int) $data['qty_received_physical'];
                if ($qtyRec < 0 || $qtyRec > (int) $lockedItem->physical_qty_sold) {
                    throw new InvalidArgumentException('Cantidad física recibida fuera de rango.');
                }
                $updates['qty_received_physical'] = $qtyRec;
            }

            $lockedItem->forceFill($updates)->save();

            // Recalcular estado de inspección del expediente
            $allItems = ReturnCaseItem::query()->where('return_case_id', $lockedCase->id)->get();
            $anyPending = $allItems->contains(fn (ReturnCaseItem $i) => $i->physical_condition === ReturnCaseItem::CONDITION_PENDIENTE_INSPECCION);
            $lockedCase->forceFill([
                'inspection_status' => $anyPending ? 'pending_inspection' : 'inspected',
                'inspected_at' => $anyPending ? $lockedCase->inspected_at : Carbon::now(),
                'version' => $lockedCase->version + 1,
            ])->save();

            $this->audit($lockedCase, $actor, 'item_inspection_updated', "item:{$lockedItem->id}", $old, $lockedItem->only(array_keys($old)), $data['reason'] ?? 'Inspección física actualizada.');

            return $lockedItem->fresh();
        });
    }

    /**
     * Registra un movimiento económico inmutable (reembolso, nota de crédito, penalización, transporte, gasto o corrección).
     * Protegido contra doble registro por idempotency_key y concurrencia.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordMovement(ReturnCase $case, array $data, User $actor): ReturnCaseMovement
    {
        $type = (string) ($data['movement_type'] ?? '');
        if (! in_array($type, ReturnCaseMovement::ALL_TYPES, true)) {
            throw new InvalidArgumentException("Tipo de movimiento inválido: '{$type}'.");
        }

        if (! isset($data['amount']) || ! is_numeric($data['amount'])) {
            throw new InvalidArgumentException('El importe del movimiento debe ser numérico.');
        }

        $rawAmount = (float) $data['amount'];
        if ($type !== ReturnCaseMovement::TYPE_CORRECTION && $type !== ReturnCaseMovement::TYPE_MANUAL_ADJUSTMENT && $rawAmount <= 0) {
            throw new InvalidArgumentException('El importe debe ser mayor a cero.');
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Debe especificar un motivo auditable para el movimiento económico.');
        }

        $currency = strtoupper(trim((string) ($data['currency_id'] ?? 'MXN')));
        if (! in_array($currency, ['MXN', 'USD'], true)) {
            throw new InvalidArgumentException("Moneda no soportada: '{$currency}'.");
        }

        $cents = (int) round($rawAmount * 100);
        [$direction, $signedCents] = match ($type) {
            ReturnCaseMovement::TYPE_PROVIDER_REFUND,
            ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE => ['inflow', abs($cents)],
            ReturnCaseMovement::TYPE_PROVIDER_PENALTY,
            ReturnCaseMovement::TYPE_PROVIDER_SHIPPING,
            ReturnCaseMovement::TYPE_INTERNAL_EXPENSE => ['outflow', -abs($cents)],
            default => [$cents >= 0 ? 'inflow' : 'outflow', $cents],
        };

        $occurredAt = ! empty($data['occurred_at']) ? Carbon::parse((string) $data['occurred_at']) : Carbon::now();
        $referenceFolio = isset($data['reference_folio']) && trim((string) $data['reference_folio']) !== ''
            ? trim((string) $data['reference_folio'])
            : null;
        $includedInNet = (bool) ($data['included_in_net_refund'] ?? false);
        $recoveryGroupKey = isset($data['recovery_group_key']) && trim((string) $data['recovery_group_key']) !== ''
            ? trim((string) $data['recovery_group_key'])
            : null;
        $settlementStatus = trim((string) ($data['settlement_status'] ?? ''));
        if ($settlementStatus === '') {
            $settlementStatus = $type === ReturnCaseMovement::TYPE_PROVIDER_REFUND
                ? ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED
                : ReturnCaseMovement::SETTLEMENT_APPLIED;
        }
        if (! in_array($settlementStatus, ReturnCaseMovement::ALL_SETTLEMENT_STATUSES, true)) {
            throw new InvalidArgumentException("Estado de liquidación inválido: '{$settlementStatus}'.");
        }
        $itemId = isset($data['return_case_item_id']) && $data['return_case_item_id'] !== '' ? (int) $data['return_case_item_id'] : null;

        $explicitKey = trim((string) ($data['idempotency_key'] ?? ''));
        $idempotencyKey = $explicitKey !== ''
            ? hash('sha256', "rcm:{$case->id}:{$explicitKey}")
            : hash('sha256', implode('|', [
                'rcm',
                (string) $case->id,
                (string) ($itemId ?? 'case'),
                $type,
                (string) $signedCents,
                $currency,
                (string) ($recoveryGroupKey ?? ''),
                $settlementStatus,
                (string) ($referenceFolio ?? ''),
                $occurredAt->format('Y-m-d H:i:s'),
                $reason,
            ]));

        return DB::transaction(function () use ($case, $itemId, $idempotencyKey, $type, $direction, $signedCents, $currency, $includedInNet, $recoveryGroupKey, $settlementStatus, $referenceFolio, $reason, $actor, $occurredAt, $data): ReturnCaseMovement {
            /** @var ReturnCase $locked */
            $locked = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();

            if ($itemId !== null) {
                $belongs = ReturnCaseItem::query()->where('id', $itemId)->where('return_case_id', $locked->id)->exists();
                if (! $belongs) {
                    throw new InvalidArgumentException('La partida seleccionada no pertenece al expediente.');
                }
            }

            $movement = ReturnCaseMovement::query()->firstOrCreate(
                ['idempotency_key' => $idempotencyKey],
                [
                    'return_case_id' => $locked->id,
                    'return_case_item_id' => $itemId,
                    'meli_account_id' => $locked->meli_account_id,
                    'movement_type' => $type,
                    'direction' => $direction,
                    'amount_cents' => $signedCents,
                    'currency_id' => $currency,
                    'included_in_net_refund' => $includedInNet,
                    'recovery_group_key' => $recoveryGroupKey,
                    'settlement_status' => $settlementStatus,
                    'reference_folio' => $referenceFolio,
                    'reason' => $reason,
                    'user_id' => $actor->id,
                    'occurred_at' => $occurredAt,
                    'meta' => is_array($data['meta'] ?? null) ? $data['meta'] : null,
                ]
            );

            if ($movement->wasRecentlyCreated) {
                $locked->forceFill(['version' => $locked->version + 1])->save();
                $this->audit($locked, $actor, 'movement_recorded', 'movements', null, [
                    'movement_id' => $movement->id,
                    'movement_type' => $type,
                    'amount_cents' => $signedCents,
                    'included_in_net_refund' => $includedInNet,
                    'reference_folio' => $referenceFolio,
                ], $reason);
            }

            return $movement;
        });
    }

    /**
     * Lista expedientes de devolución autorizados para el usuario con filtros e indicadores KPI.
     * Estrictamente de solo lectura (0 escrituras en BD, 0 llamadas HTTP).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listCasesForUser(User $user, array $filters = []): array
    {
        if (! Schema::hasTable('return_cases')) {
            return [
                'cases' => [],
                'kpis' => $this->emptyKpis(),
                'status_labels' => ReturnCaseStateMachine::LABELS,
            ];
        }

        $query = ReturnCase::query()
            ->with(['meliAccount:id,nickname', 'responsibleUser:id,name', 'items', 'movements', 'order.financialReconciliation', 'order.items']);

        // Aislamiento estricto por cuenta autorizada (admin ve todas; otros roles solo sus cuentas)
        if (! $user->isAdmin()) {
            $allowedAccountIds = MeliAccount::query()->where('user_id', $user->id)->pluck('id')->all();
            if ($allowedAccountIds === []) {
                return [
                    'cases' => [],
                    'kpis' => $this->emptyKpis(),
                    'status_labels' => ReturnCaseStateMachine::LABELS,
                ];
            }
            $query->whereIn('meli_account_id', $allowedAccountIds);
        }

        $accountFilter = trim((string) ($filters['account_id'] ?? 'all'));
        if ($accountFilter !== '' && $accountFilter !== 'all' && ctype_digit($accountFilter)) {
            $query->where('meli_account_id', (int) $accountFilter);
        }

        $channelFilter = trim((string) ($filters['channel'] ?? 'all'));
        if (in_array($channelFilter, ['syscom', 'llantas', 'otro'], true)) {
            $query->where('channel', $channelFilter);
        }

        $statusFilter = trim((string) ($filters['return_status'] ?? $filters['case_status'] ?? 'all'));
        if ($statusFilter !== '' && $statusFilter !== 'all' && in_array($statusFilter, ReturnCase::ALL_STATUSES, true)) {
            $query->where('status', $statusFilter);
        }

        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['to'])->endOfDay());
        }

        $search = trim((string) ($filters['return_search'] ?? $filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('order_id', 'like', "%{$search}%")
                    ->orWhere('claim_id', 'like', "%{$search}%")
                    ->orWhere('return_id', 'like', "%{$search}%")
                    ->orWhere('syscom_rma_folio', 'like', "%{$search}%")
                    ->orWhereHas('items', function (Builder $iq) use ($search): void {
                        $iq->where('sku', 'like', "%{$search}%")
                            ->orWhere('title', 'like', "%{$search}%");
                    });
            });
        }

        $cases = $query->orderByDesc('id')->limit(100)->get();

        $rows = [];
        $pendingCount = 0;
        $definitiveLossTotal = 0.0;
        $recoverableCapitalTotal = 0.0;
        $pendingProviderRefundsTotal = 0.0;
        $returnLogisticCostTotal = 0.0;
        $committedCapitalTotal = 0.0;

        foreach ($cases as $case) {
            $econ = $this->economics->calculate($case);
            if ($case->status !== ReturnCase::STATUS_CONCILIADO) {
                $pendingCount++;
            }
            if ($econ['definitive_loss'] !== null) {
                $definitiveLossTotal += (float) $econ['definitive_loss'];
            }
            if ($econ['recoverable_merchandise_value'] !== null) {
                $recoverableCapitalTotal += (float) $econ['recoverable_merchandise_value'];
            }
            if ($econ['pending_provider_refund'] !== null) {
                $pendingProviderRefundsTotal += (float) $econ['pending_provider_refund'];
            }
            if ($econ['return_logistic_cost'] !== null) {
                $returnLogisticCostTotal += (float) $econ['return_logistic_cost'];
            }
            if ($econ['committed_capital'] !== null) {
                $committedCapitalTotal += (float) $econ['committed_capital'];
            }

            $firstItem = $case->items->first();
            $rows[] = [
                'id' => $case->id,
                'meli_account_id' => $case->meli_account_id,
                'account_nickname' => $case->meliAccount?->nickname ?? ('Cuenta #'.$case->meli_account_id),
                'meli_order_id' => $case->meli_order_id,
                'order_id' => $case->order_id,
                'claim_id' => $case->claim_id,
                'return_id' => $case->return_id,
                'channel' => $case->channel,
                'channel_label' => match ($case->channel) {
                    'syscom' => 'SYSCOM',
                    'llantas' => 'Llantas',
                    default => 'Otro',
                },
                'status' => $case->status,
                'status_label' => $this->stateMachine->label($case->status),
                'ml_financial_status' => $case->ml_financial_status,
                'logistic_status' => $case->logistic_status,
                'inspection_status' => $case->inspection_status,
                'syscom_rma_folio' => $case->syscom_rma_folio,
                'syscom_request_status' => $case->syscom_request_status,
                'sku' => $firstItem?->sku ?? '—',
                'title' => $firstItem?->title ?? ('Orden #'.$case->order_id),
                'total_physical_sold' => $econ['total_physical_sold'],
                'total_physical_affected' => $econ['total_physical_affected'],
                'total_physical_received' => $econ['total_physical_received'],
                'responsible_name' => $case->responsibleUser?->name,
                'created_at' => $case->created_at?->format('d/m/Y H:i'),
                'economics' => $econ,
            ];
        }

        return [
            'cases' => $rows,
            'kpis' => [
                'total_cases' => count($rows),
                'pending_count' => $pendingCount,
                'definitive_loss_total' => round($definitiveLossTotal, 2),
                'recoverable_capital_total' => round($recoverableCapitalTotal, 2),
                'pending_provider_refunds_total' => round($pendingProviderRefundsTotal, 2),
                'return_logistic_cost_total' => round($returnLogisticCostTotal, 2),
                'committed_capital_total' => round($committedCapitalTotal, 2),
            ],
            'status_labels' => ReturnCaseStateMachine::LABELS,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function syncItemFromOrderItem(
        ReturnCase $case,
        MeliOrder $order,
        MeliOrderItem $orderItem,
        string $channel,
        array $overrides,
    ): void {
        $sku = trim((string) ($orderItem->sku ?? ''));
        $mlm = trim((string) ($orderItem->item_id ?? ''));
        $commercialQty = max(1, (int) ($orderItem->quantity ?? 1));

        [$compoundType, $unitsPerQty, $unitCostCents, $costSource, $hasHistorical] = $this->resolveItemCostAndUnits(
            $order,
            $sku,
            $mlm,
            $channel,
            $commercialQty,
        );

        $physicalQtySold = $commercialQty * $unitsPerQty;
        $itemKey = 'item:'.($orderItem->id ?: ($sku !== '' ? $sku : $mlm));

        $qtyClaimed = isset($overrides['qty_claimed']) ? (int) $overrides['qty_claimed'] : $commercialQty;
        $qtyAuthorized = isset($overrides['qty_authorized']) ? (int) $overrides['qty_authorized'] : 0;

        ReturnCaseItem::query()->firstOrCreate(
            [
                'return_case_id' => $case->id,
                'item_key' => $itemKey,
            ],
            [
                'meli_order_item_id' => $orderItem->id,
                'item_id' => $mlm !== '' ? $mlm : null,
                'sku' => $sku !== '' ? $sku : null,
                'title' => $orderItem->title,
                'compound_type' => $compoundType,
                'units_per_commercial_qty' => $unitsPerQty,
                'commercial_qty_sold' => $commercialQty,
                'physical_qty_sold' => $physicalQtySold,
                'qty_claimed' => max(0, min($commercialQty, $qtyClaimed)),
                'qty_authorized' => max(0, min($commercialQty, $qtyAuthorized)),
                'qty_shipped_back' => 0,
                'qty_received_physical' => 0,
                'unit_acquisition_cost_cents' => $unitCostCents,
                'total_acquisition_cost_cents' => $unitCostCents !== null ? ($unitCostCents * $physicalQtySold) : null,
                'cost_source' => $costSource,
                'cost_has_historical_evidence' => $hasHistorical,
                'physical_condition' => ReturnCaseItem::CONDITION_PENDIENTE_INSPECCION,
                'recoverable_value_cents' => null,
                'disposition' => 'pendiente',
            ]
        );
    }

    /**
     * @return array{0: string, 1: int, 2: ?int, 3: string, 4: bool}
     */
    private function resolveItemCostAndUnits(
        MeliOrder $order,
        string $sku,
        string $mlm,
        string $channel,
        int $commercialQty,
    ): array {
        if ($channel === 'syscom') {
            $syscomRaw = is_array($order->syscom_order_raw) ? $order->syscom_order_raw : [];
            $totalSyscom = data_get($syscomRaw, 'resumen.total');
            if (is_numeric($totalSyscom) && (float) $totalSyscom > 0) {
                $totalCents = (int) round((float) $totalSyscom * 100);
                $unitCents = (int) round($totalCents / max(1, $commercialQty));

                return ['individual', 1, $unitCents, 'syscom_order_raw_historical', true];
            }

            if ($sku !== '' && Schema::hasTable('syscom_products')) {
                $prod = SyscomProduct::query()->where('modelo', $sku)->first();
                if ($prod && is_numeric($prod->precio_especial ?? $prod->precio_lista ?? null)) {
                    $usd = (float) ($prod->precio_especial ?? $prod->precio_lista);
                    if ($usd > 0) {
                        $tc = (float) config('syscom.tc_fallback', 17.5);
                        $iva = 1 + ((float) config('syscom.iva_pct', 16) / 100);
                        $unitCents = (int) round($usd * $tc * $iva * 100);

                        return ['individual', 1, $unitCents, 'syscom_catalog_current', false];
                    }
                }
            }

            return ['individual', 1, null, 'unknown', false];
        }

        if ($channel === 'llantas') {
            $compuesto = null;
            if ($mlm !== '' && Schema::hasTable('producto_compuestos')) {
                $compuesto = ProductoCompuesto::query()->where('MLM', $mlm)->with('llanta')->first();
            }
            if (! $compuesto && $sku !== '' && Schema::hasTable('producto_compuestos')) {
                $compuesto = ProductoCompuesto::query()->where('sku', $sku)->with('llanta')->first();
            }

            $compoundType = 'individual';
            $unitsPerQty = 1;
            $llanta = null;

            if ($compuesto !== null) {
                $tipo = mb_strtolower(trim((string) ($compuesto->tipo ?? '')));
                if ($tipo === 'par') {
                    $compoundType = 'par';
                    $unitsPerQty = 2;
                } elseif ($tipo === 'juego4') {
                    $compoundType = 'juego4';
                    $unitsPerQty = 4;
                }
                $llanta = $compuesto->llanta;
            }

            if ($llanta === null && $sku !== '' && Schema::hasTable('llantas')) {
                $llanta = Llanta::query()->where('sku', $sku)->first();
            }
            if ($llanta === null && $sku !== '' && Schema::hasTable('llanta_sku_aliases')) {
                $llanta = LlantaSkuAlias::query()->where('sku_alias', $sku)->with('llanta')->first()?->llanta;
            }
            if ($llanta === null && $mlm !== '' && Schema::hasTable('llantas')) {
                $llanta = Llanta::query()->where('MLM', $mlm)->first();
            }

            if ($llanta !== null && is_numeric($llanta->costo) && (float) $llanta->costo > 0) {
                return [
                    $compoundType,
                    $unitsPerQty,
                    (int) round((float) $llanta->costo * 100),
                    'llanta_catalog_current',
                    false,
                ];
            }

            return [$compoundType, $unitsPerQty, null, 'unknown', false];
        }

        return ['individual', 1, null, 'unknown', false];
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function audit(
        ReturnCase $case,
        ?User $actor,
        string $action,
        ?string $field,
        ?array $oldValues,
        ?array $newValues,
        ?string $reason,
    ): void {
        ReturnCaseAudit::query()->create([
            'return_case_id' => $case->id,
            'user_id' => $actor?->id,
            'action' => $action,
            'field' => $field,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyKpis(): array
    {
        return [
            'total_cases' => 0,
            'pending_count' => 0,
            'definitive_loss_total' => 0.0,
            'recoverable_capital_total' => 0.0,
            'pending_provider_refunds_total' => 0.0,
            'return_logistic_cost_total' => 0.0,
            'committed_capital_total' => 0.0,
        ];
    }
}
