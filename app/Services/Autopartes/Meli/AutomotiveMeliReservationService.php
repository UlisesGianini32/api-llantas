<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveInventoryMovement;
use App\Models\AutomotiveMeliChannelQuota;
use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Services\Autopartes\AutomotiveStockService;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;

/**
 * PASO 4.6: Servicio transaccional de cupos exclusivos y reservas de Autopartes HMO para Mercado Libre.
 *
 * - Opera exclusivamente sobre la conexión dedicada `autopartes` y existencias físicas reales (nunca Qty del Excel).
 * - Separa stock físico, reservas locales, cupos asignados a Mercado Libre, compromisos de pedidos ML
 *   y stock disponible para POS / otras cuentas.
 * - Al convertir un cupo en compromiso de pedido ML, NO duplica el descuento en reserved_quantity.
 * - Registra salidas físicas y devoluciones confirmadas en el kardex inmutable `automotive_inventory_movements`.
 */
class AutomotiveMeliReservationService
{
    public function __construct(
        private readonly AutomotiveStockService $stockService,
    ) {}

    /**
     * Resumen completo de stock segregado por canal para una autoparte en la sucursal.
     *
     * @return array{
     *     physical_stock: int,
     *     total_reserved_stock: int,
     *     meli_allocated_quota: int,
     *     meli_order_committed: int,
     *     other_local_reservations: int,
     *     available_for_pos_and_other_channels: int
     * }
     */
    public function stockBreakdown(AutomotiveBranch $branch, AutomotivePart $part): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $summary = $this->stockService->stockSummaryForPartIds($branch, [(int) $part->getKey()]);
        $stock = $summary[(int) $part->getKey()] ?? ['physical' => 0, 'reserved' => 0, 'available' => 0];

        $quotaRow = AutomotiveMeliChannelQuota::query()
            ->where('branch_id', $branch->getKey())
            ->where('automotive_part_id', $part->getKey())
            ->where('status', AutomotiveMeliChannelQuota::STATUS_ACTIVE)
            ->selectRaw('COALESCE(SUM(allocated_quantity), 0) as allocated, COALESCE(SUM(order_committed_quantity), 0) as committed')
            ->first();

        $allocated = (int) ($quotaRow->allocated ?? 0);
        $committed = (int) ($quotaRow->committed ?? 0);
        $otherReserved = max(0, $stock['reserved'] - $allocated);

        return [
            'physical_stock' => $stock['physical'],
            'total_reserved_stock' => $stock['reserved'],
            'meli_allocated_quota' => $allocated,
            'meli_order_committed' => $committed,
            'other_local_reservations' => $otherReserved,
            'available_for_pos_and_other_channels' => $stock['available'],
        ];
    }

    /**
     * Asigna o ajusta de forma atómica el cupo exclusivo de Mercado Libre para una autoparte/cuenta/publicación.
     * Ejemplo: físico=62, cupo ML=2 -> reserved_quantity=2 -> disponible POS=60.
     */
    public function allocateChannelQuota(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        int $meliAccountId,
        int $targetQuota,
        User $actor,
        ?AutomotiveMeliPublication $publication = null,
    ): AutomotiveMeliChannelQuota {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        if ($targetQuota < 0) {
            throw ValidationException::withMessages(['quota' => 'El cupo asignado a Mercado Libre no puede ser negativo.']);
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $meliAccountId, $targetQuota, $actor, $publication): AutomotiveMeliChannelQuota {
            $balances = AutomotiveInventoryBalance::query()
                ->where('branch_id', $branch->getKey())
                ->where('automotive_part_id', $part->getKey())
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get();

            $quota = AutomotiveMeliChannelQuota::query()
                ->where('branch_id', $branch->getKey())
                ->where('automotive_part_id', $part->getKey())
                ->where('meli_account_id', $meliAccountId)
                ->where('publication_id', $publication?->getKey())
                ->lockForUpdate()
                ->first();

            $currentAllocated = (int) ($quota?->allocated_quantity ?? 0);
            $currentCommitted = (int) ($quota?->order_committed_quantity ?? 0);

            if ($targetQuota < $currentCommitted) {
                throw ValidationException::withMessages([
                    'quota' => "No se puede reducir el cupo por debajo de las unidades comprometidas en pedidos activos ({$currentCommitted}).",
                ]);
            }

            $delta = $targetQuota - $currentAllocated;

            if ($delta > 0) {
                $freeAvailable = $balances->sum(static fn (AutomotiveInventoryBalance $b): int => max(0, (int) $b->physical_quantity - (int) $b->reserved_quantity));
                if ($freeAvailable < $delta) {
                    throw ValidationException::withMessages([
                        'quota' => "Stock físico disponible insuficiente en {$branch->code}: se solicitaron {$delta} unidad(es) adicionales y solo hay {$freeAvailable} libre(s).",
                    ]);
                }

                $remaining = $delta;
                foreach ($balances as $balance) {
                    $balFree = max(0, (int) $balance->physical_quantity - (int) $balance->reserved_quantity);
                    if ($balFree <= 0 || $remaining <= 0) {
                        continue;
                    }
                    $take = min($balFree, $remaining);
                    $balance->reserved_quantity = (int) $balance->reserved_quantity + $take;
                    $balance->save();
                    $remaining -= $take;
                }
            } elseif ($delta < 0) {
                $toRelease = abs($delta);
                foreach ($balances as $balance) {
                    $balRes = (int) $balance->reserved_quantity;
                    if ($balRes <= 0 || $toRelease <= 0) {
                        continue;
                    }
                    $giveBack = min($balRes, $toRelease);
                    $balance->reserved_quantity = $balRes - $giveBack;
                    $balance->save();
                    $toRelease -= $giveBack;
                }
            }

            if (! $quota) {
                $quota = AutomotiveMeliChannelQuota::create([
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_id' => $meliAccountId,
                    'publication_id' => $publication?->getKey(),
                    'allocated_quantity' => $targetQuota,
                    'order_committed_quantity' => 0,
                    'status' => $targetQuota > 0 ? AutomotiveMeliChannelQuota::STATUS_ACTIVE : AutomotiveMeliChannelQuota::STATUS_RELEASED,
                    'updated_by' => (int) $actor->getKey(),
                ]);
            } else {
                $quota->allocated_quantity = $targetQuota;
                $quota->status = $targetQuota > 0 ? AutomotiveMeliChannelQuota::STATUS_ACTIVE : AutomotiveMeliChannelQuota::STATUS_RELEASED;
                $quota->updated_by = (int) $actor->getKey();
                $quota->save();
            }

            if ($publication !== null) {
                $publication->allocated_quota = $targetQuota;
                $publication->save();
            }

            return $quota->fresh();
        });
    }

    /**
     * Convierte cupo exclusivo ML en compromiso de pedido ML SIN duplicar el descuento en reserved_quantity.
     */
    public function commitQuotaForOrder(AutomotiveMeliOrder $order): AutomotiveMeliChannelQuota
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutopartesModel::transaction(function () use ($order): AutomotiveMeliChannelQuota {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());

            $quota = AutomotiveMeliChannelQuota::query()
                ->where('branch_id', $lockedOrder->branch_id)
                ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                ->where('meli_account_id', $lockedOrder->meli_account_id)
                ->where('publication_id', $lockedOrder->publication_id)
                ->lockForUpdate()
                ->first();

            if (! $quota) {
                throw ValidationException::withMessages(['quota' => 'No existe un cupo activo de Mercado Libre para esta publicación.']);
            }

            // Idempotencia: si ya fue reservado desde cupo, no volver a comprometer
            if ($lockedOrder->reserved_from_quota) {
                return $quota;
            }

            $qty = (int) $lockedOrder->quantity;
            if ($quota->availableInChannel() < $qty) {
                throw ValidationException::withMessages([
                    'quota' => "Cupo insuficiente en Mercado Libre para el pedido {$lockedOrder->meli_order_id} (requerido: {$qty}, disponible en cupo: {$quota->availableInChannel()}).",
                ]);
            }

            // Conversión pura: NO incrementa reserved_quantity en automotive_inventory_balances porque el cupo ya estaba reservado.
            $quota->order_committed_quantity = (int) $quota->order_committed_quantity + $qty;
            $quota->save();

            $lockedOrder->reserved_from_quota = true;
            $lockedOrder->reserved_at = now();
            $lockedOrder->save();

            return $quota->fresh();
        });
    }

    /**
     * Despacho físico de pedido ML: descuenta physical_quantity y reserved_quantity + registra salida en kardex.
     */
    public function dispatchOrderPhysicalOut(AutomotiveMeliOrder $order, ?User $actor = null): AutomotiveMeliOrder
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutopartesModel::transaction(function () use ($order, $actor): AutomotiveMeliOrder {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());
            if ($lockedOrder->dispatched_at !== null) {
                return $lockedOrder;
            }

            $externalKey = "meli_dispatch:{$lockedOrder->meli_account_id}:{$lockedOrder->meli_order_id}";
            if (AutomotiveInventoryMovement::query()->where('external_key', $externalKey)->exists()) {
                return $lockedOrder;
            }

            $qty = (int) $lockedOrder->quantity;
            $balances = AutomotiveInventoryBalance::query()
                ->where('branch_id', $lockedOrder->branch_id)
                ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get();

            $totalPhysical = (int) $balances->sum('physical_quantity');
            if ($totalPhysical < $qty) {
                throw ValidationException::withMessages(['stock' => "Existencia física insuficiente para despachar pedido {$lockedOrder->meli_order_id}."]);
            }

            $remaining = $qty;
            foreach ($balances as $balance) {
                if ($remaining <= 0 || (int) $balance->physical_quantity <= 0) {
                    continue;
                }
                $take = min((int) $balance->physical_quantity, $remaining);
                $before = (int) $balance->physical_quantity;
                $after = $before - $take;
                $balance->physical_quantity = $after;
                $balance->reserved_quantity = max(0, (int) $balance->reserved_quantity - $take);
                $balance->save();

                AutomotiveInventoryMovement::create([
                    'branch_id' => $lockedOrder->branch_id,
                    'automotive_part_id' => $lockedOrder->automotive_part_id,
                    'automotive_location_id' => $balance->automotive_location_id,
                    'type' => AutomotiveInventoryMovement::SALE,
                    'quantity' => -$take,
                    'stock_before' => $before,
                    'stock_after' => $after,
                    'reference_type' => 'meli_order',
                    'reference_id' => $lockedOrder->getKey(),
                    'reference' => $lockedOrder->meli_order_id,
                    'notes' => "Salida física por pedido Mercado Libre {$lockedOrder->meli_order_id} ({$lockedOrder->mlm_id})",
                    'external_key' => $remaining === $take ? $externalKey : "{$externalKey}:loc{$balance->automotive_location_id}",
                    'created_by' => $actor?->getKey(),
                    'occurred_at' => now(),
                ]);

                $remaining -= $take;
            }

            $quota = AutomotiveMeliChannelQuota::query()
                ->where('branch_id', $lockedOrder->branch_id)
                ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                ->where('meli_account_id', $lockedOrder->meli_account_id)
                ->where('publication_id', $lockedOrder->publication_id)
                ->lockForUpdate()
                ->first();

            if ($quota) {
                $quota->allocated_quantity = max(0, (int) $quota->allocated_quantity - $qty);
                $quota->order_committed_quantity = max(0, (int) $quota->order_committed_quantity - $qty);
                $quota->save();
            }

            $lockedOrder->dispatched_at = now();
            $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_DISPATCHED;
            $lockedOrder->appendEvent('dispatched', ['quantity' => $qty]);
            $lockedOrder->save();

            return $lockedOrder->fresh();
        });
    }

    /**
     * Liberación de reserva por cancelación (idempotente).
     */
    public function releaseOrderCommitment(AutomotiveMeliOrder $order, bool $releaseBackToGeneralStock = false): AutomotiveMeliOrder
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutopartesModel::transaction(function () use ($order, $releaseBackToGeneralStock): AutomotiveMeliOrder {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());
            if ($lockedOrder->cancelled_at !== null) {
                return $lockedOrder;
            }

            $qty = (int) $lockedOrder->quantity;
            if ($lockedOrder->reserved_from_quota && $lockedOrder->dispatched_at === null) {
                $quota = AutomotiveMeliChannelQuota::query()
                    ->where('branch_id', $lockedOrder->branch_id)
                    ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                    ->where('meli_account_id', $lockedOrder->meli_account_id)
                    ->where('publication_id', $lockedOrder->publication_id)
                    ->lockForUpdate()
                    ->first();

                if ($quota) {
                    $quota->order_committed_quantity = max(0, (int) $quota->order_committed_quantity - $qty);
                    if ($releaseBackToGeneralStock) {
                        $quota->allocated_quantity = max(0, (int) $quota->allocated_quantity - $qty);
                        $balance = AutomotiveInventoryBalance::query()
                            ->where('branch_id', $lockedOrder->branch_id)
                            ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                            ->where('reserved_quantity', '>', 0)
                            ->lockForUpdate()
                            ->first();
                        if ($balance) {
                            $balance->reserved_quantity = max(0, (int) $balance->reserved_quantity - $qty);
                            $balance->save();
                        }
                    }
                    $quota->save();
                }

                $lockedOrder->reserved_from_quota = false;
            }

            $lockedOrder->cancelled_at = now();
            $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_CANCELLED;
            $lockedOrder->appendEvent('cancelled', ['released_to_general_stock' => $releaseBackToGeneralStock]);
            $lockedOrder->save();

            return $lockedOrder->fresh();
        });
    }

    /**
     * PASO 4.7: Reincorporación física de devolución SOLO tras confirmación física y condición apta.
     */
    public function confirmPhysicalReturnRestock(
        AutomotiveMeliOrder $order,
        bool $physicallyReceived,
        bool $conditionOk,
        User $actor,
    ): AutomotiveMeliOrder {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutopartesModel::transaction(function () use ($order, $physicallyReceived, $conditionOk, $actor): AutomotiveMeliOrder {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());
            if ($lockedOrder->return_restocked_at !== null) {
                return $lockedOrder;
            }

            $lockedOrder->return_received_physically = $physicallyReceived;
            $lockedOrder->return_condition_ok = $conditionOk;

            if (! $physicallyReceived || ! $conditionOk) {
                $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_RETURNED_PENDING_INSPECTION;
                $lockedOrder->appendEvent('return_inspection_hold', [
                    'physically_received' => $physicallyReceived,
                    'condition_ok' => $conditionOk,
                ]);
                $lockedOrder->save();

                return $lockedOrder->fresh();
            }

            $branch = AutomotiveBranch::query()->findOrFail($lockedOrder->branch_id);
            $defaultLoc = $branch->ensureDefaultReceptionLocation();
            $balance = AutomotiveInventoryBalance::query()
                ->where('branch_id', $lockedOrder->branch_id)
                ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                ->where('automotive_location_id', $defaultLoc->getKey())
                ->lockForUpdate()
                ->first();

            if (! $balance) {
                $balance = AutomotiveInventoryBalance::create([
                    'branch_id' => $lockedOrder->branch_id,
                    'automotive_part_id' => $lockedOrder->automotive_part_id,
                    'automotive_location_id' => $defaultLoc->getKey(),
                    'physical_quantity' => 0,
                    'reserved_quantity' => 0,
                ]);
            }

            $qty = (int) $lockedOrder->quantity;
            $before = (int) $balance->physical_quantity;
            $after = $before + $qty;
            $balance->physical_quantity = $after;
            $balance->save();

            AutomotiveInventoryMovement::create([
                'branch_id' => $lockedOrder->branch_id,
                'automotive_part_id' => $lockedOrder->automotive_part_id,
                'automotive_location_id' => $defaultLoc->getKey(),
                'type' => AutomotiveInventoryMovement::RETURN,
                'quantity' => $qty,
                'stock_before' => $before,
                'stock_after' => $after,
                'reference_type' => 'meli_order_return',
                'reference_id' => $lockedOrder->getKey(),
                'reference' => $lockedOrder->meli_order_id,
                'notes' => "Reincorporación física aprobada por devolución ML {$lockedOrder->meli_order_id}",
                'external_key' => "meli_return:{$lockedOrder->meli_account_id}:{$lockedOrder->meli_order_id}",
                'created_by' => (int) $actor->getKey(),
                'occurred_at' => now(),
            ]);

            $lockedOrder->return_restocked_at = now();
            $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_RETURNED_RESTOCKED;
            $lockedOrder->appendEvent('return_restocked', ['quantity' => $qty, 'by' => $actor->getKey()]);
            $lockedOrder->save();

            return $lockedOrder->fresh();
        });
    }
}
