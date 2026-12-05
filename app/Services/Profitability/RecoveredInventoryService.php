<?php

namespace App\Services\Profitability;

use App\Exceptions\ProfitabilityFeatureDisabledException;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\Llanta;
use App\Models\LlantaSkuAlias;
use App\Models\ProductoCompuesto;
use App\Models\RecoveredLotConsumption;
use App\Models\RecoveredMerchandiseLot;
use App\Models\ReturnCase;
use App\Models\ReturnCaseAudit;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseItemInspection;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class RecoveredInventoryService
{
    public function __construct(
        private readonly ReturnCaseEconomicsService $economicsService,
    ) {}

    /**
     * Previsualización estrictamente READ-ONLY (0 escrituras en BD, 0 llamadas HTTP, 0 jobs).
     * Evalúa elegibilidad física, valoración económica, resolución inequívoca de SKU y bloqueos.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function previewRestock(ReturnCase $case, ReturnCaseItem $item, array $data = []): array
    {
        if ((int) $item->return_case_id !== (int) $case->id) {
            throw new InvalidArgumentException('La partida no pertenece al expediente indicado.');
        }

        $case->loadMissing(['items.inspections', 'movements', 'order.financialReconciliation']);
        $item->loadMissing('inspections');

        $blockingReasons = [];
        $featureEnabled = (bool) config('profitability.return_restock_enabled', false);

        // 1. No reingresar mercancía aún en tránsito o sin recepción física
        if (in_array($case->status, [
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION,
            ReturnCase::STATUS_ETIQUETA_GENERADA,
            ReturnCase::STATUS_EN_TRANSITO,
        ], true)) {
            $blockingReasons[] = 'La mercancía aún está en tránsito o pendiente de recepción física.';
        }

        if ((int) $item->qty_received_physical <= 0) {
            $blockingReasons[] = 'No existen unidades físicas recibidas en almacén para esta partida.';
        }

        // 2. Reglas específicas de Syscom: mercancía en poder del proveedor o recuperación monetaria incompatible
        $econ = $this->economicsService->calculate($case);
        if ($case->channel === 'syscom') {
            $sysStatus = (string) ($case->syscom_request_status ?? '');
            if (in_array($sysStatus, ['requested', 'shipped_to_provider', 'pending_refund'], true)
                || in_array($case->status, [
                    ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
                    ReturnCase::STATUS_ENVIADO_PROVEEDOR,
                    ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
                ], true)) {
                $blockingReasons[] = 'Mercancía Syscom en poder del proveedor o pendiente de resolución RMA; prohibido reingresar.';
            }

            $appliedRec = (int) ($econ['provider_recovery_applied_cents'] ?? 0);
            $affectedCost = $econ['affected_acquisition_cost_cents'];
            if ($sysStatus === 'approved_full'
                || ($affectedCost !== null && $affectedCost > 0 && $appliedRec >= $affectedCost && ! ($data['independent_recovery_confirmed'] ?? false))) {
                $blockingReasons[] = 'Recuperación monetaria completa del proveedor incompatible con reingreso físico del mismo activo.';
            }
        }

        // 3. Determinar unidades físicas elegibles (excluye dañadas, no recuperables, no recibidas y pendientes de inspección)
        $eligibleInfo = $this->computeEligiblePhysicalUnits($item, isset($data['inspection_id']) ? (int) $data['inspection_id'] : null);
        $alreadyRestocked = Schema::hasTable('recovered_merchandise_lots')
            ? (int) RecoveredMerchandiseLot::query()
                ->where('return_case_item_id', $item->id)
                ->whereIn('status', [
                    RecoveredMerchandiseLot::STATUS_RESTOCKED,
                    RecoveredMerchandiseLot::STATUS_PARTIALLY_CONSUMED,
                    RecoveredMerchandiseLot::STATUS_CONSUMED,
                ])
                ->sum('quantity_restocked')
            : 0;

        $remainingEligible = max(0, $eligibleInfo['eligible_qty'] - $alreadyRestocked);
        $requestedQty = isset($data['quantity']) && is_numeric($data['quantity'])
            ? (int) $data['quantity']
            : $remainingEligible;

        if ($eligibleInfo['eligible_qty'] <= 0) {
            $blockingReasons[] = $eligibleInfo['reason'] ?? 'No existen unidades inspeccionadas aptas para reingreso vendible.';
        } elseif ($requestedQty <= 0 || $requestedQty > $remainingEligible) {
            $blockingReasons[] = "Cantidad solicitada ({$requestedQty}) excede el saldo físico apto pendiente de reingreso ({$remainingEligible}).";
        }

        // 4. Costo histórico y carrying value (valor en libros)
        $origUnitCents = $item->unit_acquisition_cost_cents;
        $carryingUnitCents = $eligibleInfo['carrying_unit_cents'];
        if ($origUnitCents === null) {
            $blockingReasons[] = 'Costo histórico unitario desconocido; no es posible calcular el valor en libros.';
        }
        if ($carryingUnitCents === null) {
            $blockingReasons[] = 'Valor recuperable aprobado no definido para las unidades solicitadas.';
        }

        $impairmentUnitCents = ($origUnitCents !== null && $carryingUnitCents !== null)
            ? max(0, $origUnitCents - $carryingUnitCents)
            : null;

        // 5. Resolución inequívoca del producto destino (NUNCA crear productos automáticamente)
        $target = $this->resolveInventoryTarget($case, $item);
        if ($target['status'] !== 'resolved') {
            $blockingReasons[] = $target['error'];
        }

        $disposition = (string) ($data['disposition'] ?? ($eligibleInfo['is_discounted']
            ? RecoveredMerchandiseLot::DISPOSITION_REINGRESO_CONDICIONADO
            : RecoveredMerchandiseLot::DISPOSITION_REINGRESO_VENDIBLE));

        if (! in_array($disposition, [
            RecoveredMerchandiseLot::DISPOSITION_REINGRESO_VENDIBLE,
            RecoveredMerchandiseLot::DISPOSITION_REINGRESO_CONDICIONADO,
        ], true)) {
            $blockingReasons[] = "La disposición '{$disposition}' no autoriza reingreso a existencias vendibles.";
        }

        return [
            'feature_enabled' => $featureEnabled,
            'can_restock' => $blockingReasons === [],
            'blocking_reasons' => $blockingReasons,
            'channel' => $case->channel,
            'sku' => $item->sku,
            'compound_type' => $item->compound_type,
            'physical_qty_sold' => (int) $item->physical_qty_sold,
            'qty_received_physical' => (int) $item->qty_received_physical,
            'eligible_physical_qty' => $eligibleInfo['eligible_qty'],
            'already_restocked_qty' => $alreadyRestocked,
            'remaining_eligible_qty' => $remainingEligible,
            'requested_qty' => $requestedQty,
            'disposition' => $disposition,
            'original_unit_cost_cents' => $origUnitCents,
            'carrying_value_unit_cents' => $carryingUnitCents,
            'impairment_unit_cents' => $impairmentUnitCents,
            'carrying_value_total_cents' => ($carryingUnitCents !== null && $requestedQty > 0) ? ($carryingUnitCents * $requestedQty) : null,
            'currency_id' => 'MXN',
            'target_source' => $target['source'],
            'target_llanta_id' => $target['llanta_id'],
            'target_inventory_product_id' => $target['inventory_product_id'],
            'target_sku' => $target['target_sku'],
            'will_mutate_master_cost' => false,
            'will_mutate_compound_stock_directly' => false,
            'will_sync_mercadolibre' => false,
        ];
    }

    /**
     * Acción explícita y autorizada para confirmar el reingreso físico de mercancía recuperada.
     * Deshabilitada por defecto mediante `config('profitability.return_restock_enabled')`.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirmRestock(ReturnCase $case, ReturnCaseItem $item, array $data, User $actor): RecoveredMerchandiseLot
    {
        $this->assertReturnRestockEnabled('El reingreso físico a inventario');

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Debe indicar un motivo auditable para confirmar el reingreso.');
        }

        $lock = Cache::lock("return-restock:case:{$case->id}:item:{$item->id}", 60);
        if (! $lock->get()) {
            throw new RuntimeException('Ya existe un proceso de reingreso en curso para esta partida.');
        }

        try {
            return DB::transaction(function () use ($case, $item, $data, $actor, $reason): RecoveredMerchandiseLot {
                /** @var ReturnCase $lockedCase */
                $lockedCase = ReturnCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();
                /** @var ReturnCaseItem $lockedItem */
                $lockedItem = ReturnCaseItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

                $explicitKey = trim((string) ($data['idempotency_key'] ?? ''));
                $inspectionId = isset($data['inspection_id']) && $data['inspection_id'] !== '' ? (int) $data['inspection_id'] : null;

                if ($explicitKey !== '') {
                    $preKey = hash('sha256', "lot:{$lockedCase->id}:{$lockedItem->id}:{$explicitKey}");
                    $existing = RecoveredMerchandiseLot::query()->where('lot_key', $preKey)->first();
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                $preview = $this->previewRestock($lockedCase, $lockedItem, $data);
                if (! $preview['can_restock']) {
                    throw new InvalidArgumentException(implode(' ', $preview['blocking_reasons']));
                }

                $qty = (int) $preview['requested_qty'];
                $lotKey = $explicitKey !== ''
                    ? hash('sha256', "lot:{$lockedCase->id}:{$lockedItem->id}:{$explicitKey}")
                    : hash('sha256', implode('|', [
                        'lot',
                        (string) $lockedCase->id,
                        (string) $lockedItem->id,
                        (string) ($inspectionId ?? 'item'),
                        (string) $preview['disposition'],
                        (string) $qty,
                        (string) $preview['carrying_value_unit_cents'],
                        (string) $preview['already_restocked_qty'],
                    ]));

                $existingLot = RecoveredMerchandiseLot::query()->where('lot_key', $lotKey)->first();
                if ($existingLot !== null) {
                    return $existingLot;
                }

                $inventoryMovementId = null;

                // Actualizar ÚNICAMENTE la fuente de verdad verificada (sin tocar costo maestro, compuestos, reservas ni ML)
                if ($preview['target_source'] === 'llantas' && $preview['target_llanta_id'] !== null) {
                    /** @var Llanta $llanta */
                    $llanta = Llanta::query()->whereKey($preview['target_llanta_id'])->lockForUpdate()->firstOrFail();
                    $llanta->forceFill(['stock' => ((int) $llanta->stock) + $qty])->save();
                } elseif ($preview['target_source'] === 'inventory_products' && $preview['target_inventory_product_id'] !== null) {
                    /** @var InventoryProduct $invProd */
                    $invProd = InventoryProduct::query()->whereKey($preview['target_inventory_product_id'])->lockForUpdate()->firstOrFail();
                    $locationId = $invProd->primary_location_id ?? InventoryLocation::query()->orderBy('id')->value('id');
                    if ($locationId === null) {
                        throw new InvalidArgumentException('No existe una ubicación de inventario configurada para registrar el movimiento de reingreso.');
                    }
                    $movement = InventoryMovement::query()->firstOrCreate(
                        ['external_key' => "recovered_lot:{$lotKey}"],
                        [
                            'inventory_product_id' => $invProd->id,
                            'inventory_location_id' => $locationId,
                            'type' => InventoryMovement::RETURN,
                            'quantity' => $qty,
                            'reference_type' => 'return_case',
                            'reference_id' => $lockedCase->id,
                            'reference' => "DEV-{$lockedCase->id}-ORD-{$lockedCase->order_id}",
                            'notes' => $reason,
                            'metadata' => [
                                'return_case_id' => $lockedCase->id,
                                'return_case_item_id' => $lockedItem->id,
                                'carrying_value_unit_cents' => $preview['carrying_value_unit_cents'],
                                'original_unit_cost_cents' => $preview['original_unit_cost_cents'],
                            ],
                            'created_by' => $actor->id,
                            'occurred_at' => Carbon::now(),
                        ]
                    );
                    $inventoryMovementId = $movement->id;
                }

                $lot = RecoveredMerchandiseLot::query()->create([
                    'lot_key' => $lotKey,
                    'meli_account_id' => $lockedCase->meli_account_id,
                    'return_case_id' => $lockedCase->id,
                    'return_case_item_id' => $lockedItem->id,
                    'return_case_item_inspection_id' => $inspectionId,
                    'channel' => $lockedCase->channel,
                    'sku' => $preview['target_sku'] ?? $lockedItem->sku,
                    'inventory_product_id' => $preview['target_inventory_product_id'],
                    'llanta_id' => $preview['target_llanta_id'],
                    'disposition' => $preview['disposition'],
                    'status' => RecoveredMerchandiseLot::STATUS_RESTOCKED,
                    'quantity_total' => $qty,
                    'quantity_restocked' => $qty,
                    'quantity_available' => $qty,
                    'quantity_consumed' => 0,
                    'original_unit_cost_cents' => (int) $preview['original_unit_cost_cents'],
                    'approved_recoverable_unit_cents' => (int) $preview['carrying_value_unit_cents'],
                    'impairment_unit_cents' => (int) $preview['impairment_unit_cents'],
                    'carrying_value_unit_cents' => (int) $preview['carrying_value_unit_cents'],
                    'currency_id' => 'MXN',
                    'valuation_source' => 'inspection_approved',
                    'inventory_movement_id' => $inventoryMovementId,
                    'user_id' => $actor->id,
                    'restocked_by_user_id' => $actor->id,
                    'restocked_at' => Carbon::now(),
                    'reason' => $reason,
                    'evidence' => $data['evidence'] ?? $lockedItem->inspection_evidence,
                    'meta' => [
                        'target_source' => $preview['target_source'],
                        'compound_type' => $lockedItem->compound_type,
                    ],
                ]);

                ReturnCaseAudit::query()->create([
                    'return_case_id' => $lockedCase->id,
                    'user_id' => $actor->id,
                    'action' => 'recovered_inventory_restocked',
                    'field' => "item:{$lockedItem->id}",
                    'old_values' => ['already_restocked_qty' => $preview['already_restocked_qty']],
                    'new_values' => [
                        'lot_id' => $lot->id,
                        'quantity_restocked' => $qty,
                        'carrying_value_unit_cents' => $lot->carrying_value_unit_cents,
                        'target_source' => $preview['target_source'],
                        'inventory_movement_id' => $inventoryMovementId,
                    ],
                    'reason' => $reason,
                    'created_at' => Carbon::now(),
                ]);

                return $lot;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Reversión auditada de un reingreso erróneo (sin borrar historia).
     */
    public function reverseRestock(RecoveredMerchandiseLot $lot, User $actor, string $reason): RecoveredMerchandiseLot
    {
        $this->assertReturnRestockEnabled('La reversión de reingresos de mercancía recuperada');

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Debe indicar un motivo para revertir el reingreso.');
        }

        return DB::transaction(function () use ($lot, $actor, $cleanReason): RecoveredMerchandiseLot {
            /** @var RecoveredMerchandiseLot $locked */
            $locked = RecoveredMerchandiseLot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === RecoveredMerchandiseLot::STATUS_REVERSED) {
                return $locked;
            }
            if ((int) $locked->quantity_consumed > 0) {
                throw new InvalidArgumentException('No es posible revertir un lote que ya tiene unidades consumidas en ventas posteriores.');
            }

            $qty = (int) $locked->quantity_restocked;
            $reversalMovementId = null;

            if ($locked->llanta_id !== null) {
                /** @var Llanta $llanta */
                $llanta = Llanta::query()->whereKey($locked->llanta_id)->lockForUpdate()->firstOrFail();
                $llanta->forceFill(['stock' => max(0, ((int) $llanta->stock) - $qty)])->save();
            } elseif ($locked->inventory_product_id !== null) {
                $invProd = InventoryProduct::query()->whereKey($locked->inventory_product_id)->lockForUpdate()->firstOrFail();
                $locationId = $invProd->primary_location_id ?? InventoryLocation::query()->orderBy('id')->value('id');
                $revMov = InventoryMovement::query()->firstOrCreate(
                    ['external_key' => "reverse_lot:{$locked->lot_key}"],
                    [
                        'inventory_product_id' => $invProd->id,
                        'inventory_location_id' => $locationId,
                        'type' => InventoryMovement::ADJUSTMENT_OUT,
                        'quantity' => $qty,
                        'reference_type' => 'return_case_reversal',
                        'reference_id' => $locked->return_case_id,
                        'reference' => "REV-LOT-{$locked->id}",
                        'notes' => $cleanReason,
                        'created_by' => $actor->id,
                        'occurred_at' => Carbon::now(),
                    ]
                );
                $reversalMovementId = $revMov->id;
            }

            $locked->forceFill([
                'status' => RecoveredMerchandiseLot::STATUS_REVERSED,
                'quantity_available' => 0,
                'reversal_movement_id' => $reversalMovementId,
                'reversed_by_user_id' => $actor->id,
                'reversed_at' => Carbon::now(),
            ])->save();

            ReturnCaseAudit::query()->create([
                'return_case_id' => $locked->return_case_id,
                'user_id' => $actor->id,
                'action' => 'recovered_inventory_reversed',
                'field' => "lot:{$locked->id}",
                'old_values' => ['status' => RecoveredMerchandiseLot::STATUS_RESTOCKED, 'quantity_available' => $qty],
                'new_values' => ['status' => RecoveredMerchandiseLot::STATUS_REVERSED, 'reversal_movement_id' => $reversalMovementId],
                'reason' => $cleanReason,
                'created_at' => Carbon::now(),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Registra la venta posterior (total o parcial) de unidades de un lote recuperado
     * usando su valor en libros (`carrying_value_unit_cents`) como costo de ventas,
     * evitando doble recuperación económica y doble consumo de las mismas unidades.
     */
    public function consumeLotForResale(
        RecoveredMerchandiseLot $lot,
        int $quantity,
        int $salePriceTotalCents,
        User $actor,
        string $externalSaleRef,
        ?int $meliOrderId = null,
        ?string $idempotencyKey = null,
        ?string $reason = null,
    ): RecoveredLotConsumption {
        $this->assertReturnRestockEnabled('El consumo de lotes recuperados para reventa');

        if ($quantity <= 0) {
            throw new InvalidArgumentException('La cantidad a consumir del lote recuperado debe ser mayor a cero.');
        }

        $idemKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? hash('sha256', "consume:{$lot->id}:".trim($idempotencyKey))
            : hash('sha256', "consume:{$lot->id}:{$externalSaleRef}:{$quantity}:{$salePriceTotalCents}");

        return DB::transaction(function () use ($lot, $quantity, $salePriceTotalCents, $actor, $externalSaleRef, $meliOrderId, $idemKey, $reason): RecoveredLotConsumption {
            /** @var RecoveredMerchandiseLot $locked */
            $locked = RecoveredMerchandiseLot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();

            $existing = RecoveredLotConsumption::query()->where('idempotency_key', $idemKey)->first();
            if ($existing !== null) {
                return $existing;
            }

            if (in_array($locked->status, [RecoveredMerchandiseLot::STATUS_REVERSED, RecoveredMerchandiseLot::STATUS_CONSUMED], true)) {
                throw new InvalidArgumentException('El lote recuperado no tiene unidades disponibles para venta posterior.');
            }

            if ($quantity > (int) $locked->quantity_available) {
                throw new InvalidArgumentException("No hay suficientes unidades disponibles en el lote ({$locked->quantity_available} disponibles, {$quantity} solicitadas).");
            }

            $carryingUnit = (int) $locked->carrying_value_unit_cents;
            $carryingTotal = $carryingUnit * $quantity;
            $grossProfit = $salePriceTotalCents - $carryingTotal;

            $consumption = RecoveredLotConsumption::query()->create([
                'recovered_merchandise_lot_id' => $locked->id,
                'meli_account_id' => $locked->meli_account_id,
                'meli_order_id' => $meliOrderId,
                'external_sale_ref' => $externalSaleRef,
                'idempotency_key' => $idemKey,
                'quantity_consumed' => $quantity,
                'carrying_cost_unit_cents' => $carryingUnit,
                'carrying_cost_total_cents' => $carryingTotal,
                'sale_price_total_cents' => $salePriceTotalCents,
                'gross_profit_cents' => $grossProfit,
                'currency_id' => $locked->currency_id,
                'user_id' => $actor->id,
                'consumed_at' => Carbon::now(),
                'reason' => $reason ?? "Venta posterior {$externalSaleRef} con costo en libros del lote #{$locked->id}",
            ]);

            $newConsumed = (int) $locked->quantity_consumed + $quantity;
            $newAvailable = (int) $locked->quantity_available - $quantity;

            $locked->forceFill([
                'quantity_consumed' => $newConsumed,
                'quantity_available' => $newAvailable,
                'status' => $newAvailable === 0
                    ? RecoveredMerchandiseLot::STATUS_CONSUMED
                    : RecoveredMerchandiseLot::STATUS_PARTIALLY_CONSUMED,
            ])->save();

            return $consumption;
        });
    }

    private function assertReturnRestockEnabled(string $operationLabel): void
    {
        if (! (bool) config('profitability.return_restock_enabled', false)) {
            throw new ProfitabilityFeatureDisabledException(
                "{$operationLabel} está deshabilitado por configuración (PROFITABILITY_RETURN_RESTOCK_ENABLED=false).",
                423,
            );
        }
    }

    /**
     * @return array{eligible_qty: int, carrying_unit_cents: ?int, is_discounted: bool, reason: ?string}
     */
    private function computeEligiblePhysicalUnits(ReturnCaseItem $item, ?int $inspectionId): array
    {
        $splits = $item->inspections;

        if ($splits->isNotEmpty()) {
            $targetSplits = $inspectionId !== null
                ? $splits->where('id', $inspectionId)
                : $splits->filter(fn (ReturnCaseItemInspection $s) => in_array($s->physical_condition, [
                    ReturnCaseItem::CONDITION_NUEVA_VENDIBLE,
                    ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO,
                ], true));

            if ($targetSplits->isEmpty()) {
                return ['eligible_qty' => 0, 'carrying_unit_cents' => null, 'is_discounted' => false, 'reason' => 'No existen piezas clasificadas como vendibles (las piezas dañadas/no recuperables no ingresan a stock vendible).'];
            }

            $qtySum = (int) $targetSplits->sum('quantity');
            $valSum = 0;
            $hasDiscounted = false;

            foreach ($targetSplits as $sp) {
                if ($sp->physical_condition === ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO) {
                    $hasDiscounted = true;
                }
                if ($sp->total_recoverable_value_cents !== null) {
                    $valSum += (int) $sp->total_recoverable_value_cents;
                } elseif ($sp->unit_recoverable_value_cents !== null) {
                    $valSum += ((int) $sp->unit_recoverable_value_cents) * (int) $sp->quantity;
                } elseif ($sp->physical_condition === ReturnCaseItem::CONDITION_NUEVA_VENDIBLE && $item->unit_acquisition_cost_cents !== null) {
                    $valSum += ((int) $item->unit_acquisition_cost_cents) * (int) $sp->quantity;
                } else {
                    return ['eligible_qty' => $qtySum, 'carrying_unit_cents' => null, 'is_discounted' => $hasDiscounted, 'reason' => 'Falta valor recuperable aprobado en la inspección.'];
                }
            }

            return [
                'eligible_qty' => $qtySum,
                'carrying_unit_cents' => $qtySum > 0 ? (int) round($valSum / $qtySum) : null,
                'is_discounted' => $hasDiscounted,
                'reason' => null,
            ];
        }

        // Inspección a nivel partida
        $cond = (string) $item->physical_condition;
        if (! in_array($cond, [ReturnCaseItem::CONDITION_NUEVA_VENDIBLE, ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO], true)) {
            return ['eligible_qty' => 0, 'carrying_unit_cents' => null, 'is_discounted' => false, 'reason' => "La condición física '{$cond}' no es apta para reingreso a stock vendible."];
        }

        $qty = (int) $item->qty_received_physical;
        $carryingUnit = null;
        if ($item->recoverable_value_cents !== null && $qty > 0) {
            $carryingUnit = (int) round(((int) $item->recoverable_value_cents) / $qty);
        } elseif ($cond === ReturnCaseItem::CONDITION_NUEVA_VENDIBLE) {
            $carryingUnit = $item->unit_acquisition_cost_cents;
        }

        return [
            'eligible_qty' => $qty,
            'carrying_unit_cents' => $carryingUnit,
            'is_discounted' => $cond === ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO,
            'reason' => null,
        ];
    }

    /**
     * Resuelve de forma inequívoca el producto maestro destino. Nunca crea productos automáticamente.
     *
     * @return array{status: string, source: ?string, llanta_id: ?int, inventory_product_id: ?int, target_sku: ?string, error: ?string}
     */
    private function resolveInventoryTarget(ReturnCase $case, ReturnCaseItem $item): array
    {
        $sku = trim((string) ($item->sku ?? ''));
        $mlm = trim((string) ($item->item_id ?? ''));

        if ($case->channel === 'llantas') {
            $candidates = collect();

            if ($mlm !== '' && Schema::hasTable('producto_compuestos')) {
                $comp = ProductoCompuesto::query()->where('MLM', $mlm)->with('llanta')->get();
                foreach ($comp as $c) {
                    if ($c->llanta) {
                        $candidates->put($c->llanta->id, $c->llanta);
                    }
                }
            }
            if ($candidates->isEmpty() && $sku !== '' && Schema::hasTable('producto_compuestos')) {
                $comp = ProductoCompuesto::query()->where('sku', $sku)->with('llanta')->get();
                foreach ($comp as $c) {
                    if ($c->llanta) {
                        $candidates->put($c->llanta->id, $c->llanta);
                    }
                }
            }
            if ($candidates->isEmpty() && $sku !== '' && Schema::hasTable('llantas')) {
                foreach (Llanta::query()->where('sku', $sku)->get() as $l) {
                    $candidates->put($l->id, $l);
                }
            }
            if ($candidates->isEmpty() && $sku !== '' && Schema::hasTable('llanta_sku_aliases')) {
                foreach (LlantaSkuAlias::query()->where('sku_alias', $sku)->with('llanta')->get() as $al) {
                    if ($al->llanta) {
                        $candidates->put($al->llanta->id, $al->llanta);
                    }
                }
            }

            if ($candidates->count() === 1) {
                /** @var Llanta $llanta */
                $llanta = $candidates->first();

                return ['status' => 'resolved', 'source' => 'llantas', 'llanta_id' => $llanta->id, 'inventory_product_id' => null, 'target_sku' => $llanta->sku, 'error' => null];
            }

            return [
                'status' => 'unresolved',
                'source' => 'llantas',
                'llanta_id' => null,
                'inventory_product_id' => null,
                'target_sku' => null,
                'error' => $candidates->count() > 1
                    ? "SKU '{$sku}' ambiguo en catálogo de llantas ({$candidates->count()} coincidencias); queda pendiente de revisión."
                    : "SKU '{$sku}' no encontrado en el inventario maestro de llantas; no se crean productos automáticamente.",
            ];
        }

        // Syscom / Otros -> únicamente InventoryProduct existente e inequívoco (NUNCA stock proveedor Syscom)
        if ($sku !== '' && Schema::hasTable('inventory_products')) {
            $matches = InventoryProduct::query()->where('sku', $sku)->get();
            if ($matches->count() === 1) {
                $prod = $matches->first();

                return ['status' => 'resolved', 'source' => 'inventory_products', 'llanta_id' => null, 'inventory_product_id' => $prod->id, 'target_sku' => $prod->sku, 'error' => null];
            }
            if ($matches->count() > 1) {
                return ['status' => 'unresolved', 'source' => 'inventory_products', 'llanta_id' => null, 'inventory_product_id' => null, 'target_sku' => null, 'error' => "SKU '{$sku}' ambiguo en InventoryProduct ({$matches->count()} coincidencias)."];
            }
        }

        return [
            'status' => 'unresolved',
            'source' => 'inventory_products',
            'llanta_id' => null,
            'inventory_product_id' => null,
            'target_sku' => null,
            'error' => "SKU '{$sku}' no existe en InventoryProduct propio; queda pendiente de revisión (no se confunde con stock del proveedor Syscom ni se crea automáticamente).",
        ];
    }
}
