<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveInventoryMovement;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliChannelQuota;
use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliOrderReturnReceipt;
use App\Models\AutomotiveMeliOrderSyncFailure;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotiveMeliQuotaLocation;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\AutomotiveStockService;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * PASO 4.6 + P0-01, P0-02, P0-03, P0-06 & P0-07:
 * Servicio transaccional de cupos y reservas de Autopartes HMO con trazabilidad exacta por ubicación.
 *
 * Invariantes estrictos (nunca ocultados con max(0)):
 * - physical_quantity >= 0
 * - reserved_quantity >= 0
 * - reserved_quantity <= physical_quantity
 * - order_committed_quantity <= allocated_quantity
 * - SUM(meli_quota_locations.allocated_quantity en loc) <= balance.reserved_quantity en loc
 */
class AutomotiveMeliReservationService
{
    public function __construct(
        private readonly AutomotiveStockService $stockService,
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliAccountAccessService $accountAccess,
        private readonly BranchCatalogAccess $branchAccess,
    ) {}

    /**
     * @return array{
     *     physical_stock: int,
     *     total_reserved_stock: int,
     *     meli_allocated_quota: int,
     *     meli_order_committed: int,
     *     other_local_reservations: int,
     *     available_for_pos_and_other_channels: int,
     *     by_location: list<array<string, int>>
     * }
     */
    public function stockBreakdown(AutomotiveBranch $branch, AutomotivePart $part): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $summary = $this->stockService->stockSummaryForPartIds($branch, [(int) $part->getKey()]);
        $stock = $summary[(int) $part->getKey()] ?? ['physical' => 0, 'reserved' => 0, 'available' => 0];

        $locRows = AutomotiveMeliQuotaLocation::query()
            ->where('branch_id', $branch->getKey())
            ->where('automotive_part_id', $part->getKey())
            ->selectRaw('automotive_location_id, COALESCE(SUM(allocated_quantity), 0) as allocated, COALESCE(SUM(order_committed_quantity), 0) as committed')
            ->groupBy('automotive_location_id')
            ->get();

        $allocated = (int) $locRows->sum('allocated');
        $committed = (int) $locRows->sum('committed');

        if ($allocated > $stock['reserved']) {
            throw new RuntimeException("Invariante violado en {$branch->code} part={$part->getKey()}: reservas ML ({$allocated}) superan reservas totales ({$stock['reserved']}).");
        }

        return [
            'physical_stock' => $stock['physical'],
            'total_reserved_stock' => $stock['reserved'],
            'meli_allocated_quota' => $allocated,
            'meli_order_committed' => $committed,
            'other_local_reservations' => $stock['reserved'] - $allocated,
            'available_for_pos_and_other_channels' => $stock['available'],
            'by_location' => $locRows->map(static fn ($r): array => [
                'automotive_location_id' => (int) $r->automotive_location_id,
                'allocated_quantity' => (int) $r->allocated,
                'order_committed_quantity' => (int) $r->committed,
            ])->values()->all(),
        ];
    }

    /**
     * P0-01, P0-06 & P0-07: Asigna o ajusta cupo exclusivo con trazabilidad exacta por ubicación.
     * Si la publicación está activa en Mercado Libre, bloquea reducciones locales directas
     * (exige reduceActivePublicationQuotaSafely() con confirmación remota previa).
     */
    public function allocateChannelQuota(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        int $meliAccountId,
        int $targetQuota,
        User $actor,
        ?AutomotiveMeliPublication $publication = null,
        bool $remoteReductionConfirmed = false,
    ): AutomotiveMeliChannelQuota {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        if ($targetQuota < 0) {
            throw ValidationException::withMessages(['quota' => 'El cupo asignado a Mercado Libre no puede ser negativo.']);
        }

        // P0-06: Validar pertenencia exacta de publication dentro del servicio
        if ($publication !== null) {
            $this->assertPublicationMatchesScope($branch, $part, $meliAccountId, $publication);
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $meliAccountId, $targetQuota, $actor, $publication, $remoteReductionConfirmed): AutomotiveMeliChannelQuota {
            $balances = AutomotiveInventoryBalance::query()
                ->where('branch_id', $branch->getKey())
                ->where('automotive_part_id', $part->getKey())
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('automotive_location_id');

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

            // P0-07: Prohibir reducción local directa de una publicación activa sin reducción/pausa remota confirmada
            if ($delta < 0 && $publication !== null && ! $remoteReductionConfirmed && in_array($publication->local_status, [
                AutomotiveMeliPublication::STATUS_PUBLISHED,
                AutomotiveMeliPublication::STATUS_PARTIALLY_PUBLISHED,
                AutomotiveMeliPublication::STATUS_PUBLISHING,
                AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT,
                AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED,
            ], true)) {
                throw ValidationException::withMessages([
                    'quota' => "No se puede liberar localmente el cupo de una publicación en estado [{$publication->local_status}]. Reduzca o pause primero en Mercado Libre.",
                ]);
            }

            if (! $quota) {
                $quota = AutomotiveMeliChannelQuota::create([
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_id' => $meliAccountId,
                    'publication_id' => $publication?->getKey(),
                    'allocated_quantity' => 0,
                    'order_committed_quantity' => 0,
                    'status' => AutomotiveMeliChannelQuota::STATUS_RELEASED,
                    'updated_by' => (int) $actor->getKey(),
                ]);
            }

            $quotaLocs = AutomotiveMeliQuotaLocation::query()
                ->where('quota_id', $quota->getKey())
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('automotive_location_id');

            if ($delta > 0) {
                $freeAvailable = $balances->sum(static fn (AutomotiveInventoryBalance $b): int => (int) $b->physical_quantity - (int) $b->reserved_quantity);
                if ($freeAvailable < $delta) {
                    throw ValidationException::withMessages([
                        'quota' => "Stock físico disponible insuficiente en {$branch->code}: se solicitaron {$delta} unidad(es) adicionales y solo hay {$freeAvailable} libre(s).",
                    ]);
                }

                $remaining = $delta;
                foreach ($balances as $locId => $balance) {
                    $balFree = (int) $balance->physical_quantity - (int) $balance->reserved_quantity;
                    if ($balFree <= 0 || $remaining <= 0) {
                        continue;
                    }
                    $take = min($balFree, $remaining);
                    $balance->reserved_quantity = (int) $balance->reserved_quantity + $take;
                    $balance->save();

                    $locAlloc = $quotaLocs->get($locId);
                    if (! $locAlloc) {
                        $locAlloc = AutomotiveMeliQuotaLocation::create([
                            'quota_id' => $quota->getKey(),
                            'branch_id' => $branch->getKey(),
                            'automotive_part_id' => $part->getKey(),
                            'automotive_location_id' => (int) $locId,
                            'meli_account_id' => $meliAccountId,
                            'publication_id' => $publication?->getKey(),
                            'allocated_quantity' => $take,
                            'order_committed_quantity' => 0,
                        ]);
                        $quotaLocs->put($locId, $locAlloc);
                    } else {
                        $locAlloc->allocated_quantity = (int) $locAlloc->allocated_quantity + $take;
                        $locAlloc->save();
                    }

                    $this->assertLocationInvariants($balance, $locAlloc);
                    $remaining -= $take;
                }
            } elseif ($delta < 0) {
                // P0-01: Liberar EXCLUSIVAMENTE unidades trazadas a ESTE cupo/publicación por ubicación (nunca de otros canales)
                $toRelease = abs($delta);
                foreach ($quotaLocs as $locId => $locAlloc) {
                    $releasableInLoc = (int) $locAlloc->allocated_quantity - (int) $locAlloc->order_committed_quantity;
                    if ($releasableInLoc <= 0 || $toRelease <= 0) {
                        continue;
                    }
                    $giveBack = min($releasableInLoc, $toRelease);
                    /** @var ?AutomotiveInventoryBalance $balance */
                    $balance = $balances->get($locId);
                    if (! $balance || (int) $balance->reserved_quantity < $giveBack) {
                        throw new RuntimeException("Inconsistencia de reserva en ubicación {$locId} al liberar cupo ML.");
                    }

                    $balance->reserved_quantity = (int) $balance->reserved_quantity - $giveBack;
                    $balance->save();

                    $locAlloc->allocated_quantity = (int) $locAlloc->allocated_quantity - $giveBack;
                    $locAlloc->save();

                    $this->assertLocationInvariants($balance, $locAlloc);
                    $toRelease -= $giveBack;
                }

                if ($toRelease !== 0) {
                    throw new RuntimeException("No se pudieron liberar {$toRelease} unidad(es) del cupo ML {$quota->getKey()} sin afectar reservas de otros canales.");
                }
            }

            $quota->allocated_quantity = $targetQuota;
            $quota->status = $targetQuota > 0 ? AutomotiveMeliChannelQuota::STATUS_ACTIVE : AutomotiveMeliChannelQuota::STATUS_RELEASED;
            $quota->updated_by = (int) $actor->getKey();
            $quota->save();

            if ($publication !== null) {
                $publication->allocated_quota = $targetQuota;
                $publication->save();
            }

            return $quota->fresh();
        });
    }

    /**
     * P0-07 + P0-09: Reducción segura de cupo de una publicación activa en Mercado Libre:
     * 1. Serializa operaciones por publicación (Cache::lock + lockForUpdate).
     * 2. Bloquea reducción si existen fallos de sincronización pendientes o ventas remotas sin conciliar.
     * 3. Reduce o pausa disponibilidad remota en ML y re-verifica compromisos locales antes de liberar.
     * 4. Ante timeout/error o incertidumbre, mantiene la reserva local y marca reconciliation_required.
     */
    public function reduceActivePublicationQuotaSafely(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliPublication $publication,
        MeliAccount $account,
        int $newTargetQuota,
        User $actor,
    ): AutomotiveMeliChannelQuota {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertPublicationMatchesScope($branch, $part, (int) $account->getKey(), $publication);
        $this->branchAccess->authorize($actor, $branch, BranchCatalogAccess::MELI_QUOTA_MANAGE);
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a esta cuenta de Mercado Libre.');
        }
        if ((bool) config('autopartes.block_external_channels', false)
            || ! (bool) config('autopartes.meli.meli_writes_enabled', false)
            || ! (bool) config('autopartes.meli.active_quota_reduction_enabled', false)) {
            abort(403, 'La reducción de cupos de publicaciones activas está deshabilitada por política de seguridad.');
        }
        if (blank($publication->mlm_id)) {
            throw ValidationException::withMessages(['publication' => 'La publicación no tiene MLM ID para reducir disponibilidad remota.']);
        }

        $lock = Cache::lock("autopartes:meli:pub-quota:{$publication->getKey()}", 30);
        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'quota' => 'Existe otra operación en curso sobre esta misma publicación. Espere a que concluya antes de modificar el cupo.',
            ]);
        }

        try {
            // P0-09: No liberar reservas mientras existan pedidos fallidos pendientes de recuperación en la cuenta
            $pendingFailures = AutomotiveMeliOrderSyncFailure::query()
                ->where('meli_account_id', (int) $account->getKey())
                ->where('status', AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY)
                ->exists();
            if ($pendingFailures) {
                throw ValidationException::withMessages([
                    'quota' => 'Existen pedidos de Mercado Libre pendientes de recuperación en esta cuenta. Concilie los pedidos antes de liberar cupo.',
                ]);
            }

            // P0-09: Reconciliar pedidos pagados remotos del item antes de liberar reservas locales
            if ((bool) config('autopartes.meli.orders_processing_enabled', false)) {
                try {
                    $searchResp = $this->apiClient->request(
                        $account,
                        'get',
                        '/orders/search',
                        [
                            'seller' => (string) $account->meli_user_id,
                            'item' => (string) $publication->mlm_id,
                            'order.status' => 'paid',
                            'limit' => 20,
                        ],
                        true,
                        [],
                        1
                    );
                    $remoteOrders = $searchResp->json('results');
                    if (is_array($remoteOrders) && $remoteOrders !== []) {
                        $knownOrderIds = AutomotiveMeliOrder::query()
                            ->where('meli_account_id', (int) $account->getKey())
                            ->where('publication_id', $publication->getKey())
                            ->pluck('meli_order_id')
                            ->all();
                        $knownSet = array_flip($knownOrderIds);
                        foreach ($remoteOrders as $ro) {
                            $roId = trim((string) ($ro['id'] ?? ''));
                            if ($roId !== '' && ! isset($knownSet[$roId])) {
                                $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
                                $publication->last_error = "Venta remota {$roId} aún no conciliada localmente; reducción bloqueada.";
                                $publication->appendAudit('quota_reduction_blocked_unreconciled_order', (int) $actor->getKey(), ['remote_order_id' => $roId]);
                                $publication->save();

                                throw ValidationException::withMessages([
                                    'quota' => "Se detectó el pedido pagado {$roId} pendiente de conciliar en Mercado Libre. La reserva local se conserva intacta.",
                                ]);
                            }
                        }
                    }
                } catch (ValidationException $ve) {
                    throw $ve;
                } catch (Throwable $reconcileErr) {
                    // 3.4: Ante cualquier fallo o incertidumbre en la conciliación remota, conservar siempre reservas
                    $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
                    $publication->last_error = 'No se pudo verificar ventas pendientes en ML antes de reducir cupo: '.$reconcileErr->getMessage();
                    $publication->save();

                    throw ValidationException::withMessages([
                        'quota' => 'No se pudo verificar si existen pedidos pendientes en Mercado Libre. La reserva local se mantiene intacta.',
                    ]);
                }
            }

            $quota = AutomotiveMeliChannelQuota::query()
                ->where('branch_id', $branch->getKey())
                ->where('automotive_part_id', $part->getKey())
                ->where('meli_account_id', (int) $account->getKey())
                ->where('publication_id', $publication->getKey())
                ->firstOrFail();

            $committed = (int) $quota->order_committed_quantity;
            if ($newTargetQuota < $committed) {
                throw ValidationException::withMessages([
                    'quota' => "No se puede reducir por debajo de las unidades comprometidas en pedidos activos ({$committed}).",
                ]);
            }

            $remoteAvailable = $newTargetQuota - $committed;
            $payload = $remoteAvailable <= 0
                ? ['status' => 'paused', 'available_quantity' => 0]
                : ['available_quantity' => $remoteAvailable];

            try {
                $this->apiClient->request(
                    $account,
                    'put',
                    '/items/'.urlencode((string) $publication->mlm_id),
                    $payload,
                    true,
                    [],
                    1
                );
            } catch (Throwable $e) {
                $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
                $publication->last_error = 'Error/timeout al reducir cupo remoto en ML; reserva local conservada: '.$e->getMessage();
                $publication->appendAudit('quota_reduction_remote_failed', (int) $actor->getKey(), ['target' => $newTargetQuota]);
                $publication->save();

                throw ValidationException::withMessages([
                    'quota' => 'No se pudo confirmar la reducción remota en Mercado Libre. La reserva local se mantiene intacta hasta reconciliar.',
                ]);
            }

            // Revalidar compromiso local tras la llamada HTTP por si entró un pedido concurrente durante el PUT
            $freshQuota = AutomotiveMeliChannelQuota::query()->findOrFail($quota->getKey());
            if ((int) $freshQuota->order_committed_quantity > $newTargetQuota) {
                $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
                $publication->last_error = 'Entró un pedido concurrente durante la reducción remota; reserva conservada.';
                $publication->save();

                throw ValidationException::withMessages([
                    'quota' => 'Ingresó un pedido concurrente durante la reducción remota. Se conserva la reserva local para evitar sobreventa.',
                ]);
            }

            $publication->published_quantity = $remoteAvailable;
            if ($remoteAvailable <= 0) {
                $publication->local_status = AutomotiveMeliPublication::STATUS_PAUSED;
                $publication->remote_status = 'paused';
            }
            $publication->last_synced_at = now();
            $publication->appendAudit('quota_reduced_remotely', (int) $actor->getKey(), ['new_quota' => $newTargetQuota]);
            $publication->save();

            return $this->allocateChannelQuota($branch, $part, (int) $account->getKey(), $newTargetQuota, $actor, $publication, true);
        } finally {
            $lock->release();
        }
    }

    /**
     * P0-06: Transición atómica de pago + compromiso de cupo en una sola transacción con locks.
     * Revalida cancelled_at bajo lock para impedir reactivar pedidos cancelados por eventos tardíos/concurrentes.
     */
    public function commitOrderPaymentAtomically(AutomotiveMeliOrder $order): AutomotiveMeliOrder
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutopartesModel::transaction(function () use ($order): AutomotiveMeliOrder {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($lockedOrder->cancelled_at !== null || $lockedOrder->order_status === AutomotiveMeliOrder::STATUS_CANCELLED) {
                $lockedOrder->appendEvent('ignored_out_of_order_paid', ['current_status' => $lockedOrder->order_status]);
                $lockedOrder->save();

                return $lockedOrder->fresh();
            }

            if ($lockedOrder->dispatched_at !== null || $lockedOrder->reserved_from_quota) {
                return $lockedOrder->fresh();
            }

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

            $qty = (int) $lockedOrder->quantity;
            if ($quota->availableInChannel() < $qty) {
                throw ValidationException::withMessages([
                    'quota' => "Cupo insuficiente en Mercado Libre para el pedido {$lockedOrder->meli_order_id} (requerido: {$qty}, disponible en cupo: {$quota->availableInChannel()}).",
                ]);
            }

            $quotaLocs = AutomotiveMeliQuotaLocation::query()
                ->where('quota_id', $quota->getKey())
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get();

            $remaining = $qty;
            foreach ($quotaLocs as $locAlloc) {
                $locFreeInQuota = (int) $locAlloc->allocated_quantity - (int) $locAlloc->order_committed_quantity;
                if ($locFreeInQuota <= 0 || $remaining <= 0) {
                    continue;
                }
                $commit = min($locFreeInQuota, $remaining);
                $locAlloc->order_committed_quantity = (int) $locAlloc->order_committed_quantity + $commit;
                $locAlloc->save();
                $remaining -= $commit;
            }

            if ($remaining !== 0) {
                throw new RuntimeException("Inconsistencia de cupo por ubicación al comprometer pedido {$lockedOrder->meli_order_id}.");
            }

            $quota->order_committed_quantity = (int) $quota->order_committed_quantity + $qty;
            $quota->save();

            $lockedOrder->reserved_from_quota = true;
            $lockedOrder->reserved_at = now();
            $lockedOrder->paid_at = $lockedOrder->paid_at ?? now();
            $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_RESERVED;
            $lockedOrder->appendEvent('paid_and_reserved', ['quantity' => $qty]);
            $lockedOrder->save();

            return $lockedOrder->fresh();
        });
    }

    /**
     * Convierte cupo exclusivo ML en compromiso de pedido ML por ubicación SIN duplicar reserved_quantity.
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

            if ($lockedOrder->reserved_from_quota) {
                return $quota;
            }

            $qty = (int) $lockedOrder->quantity;
            if ($quota->availableInChannel() < $qty) {
                throw ValidationException::withMessages([
                    'quota' => "Cupo insuficiente en Mercado Libre para el pedido {$lockedOrder->meli_order_id} (requerido: {$qty}, disponible en cupo: {$quota->availableInChannel()}).",
                ]);
            }

            $quotaLocs = AutomotiveMeliQuotaLocation::query()
                ->where('quota_id', $quota->getKey())
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get();

            $remaining = $qty;
            foreach ($quotaLocs as $locAlloc) {
                $locFreeInQuota = (int) $locAlloc->allocated_quantity - (int) $locAlloc->order_committed_quantity;
                if ($locFreeInQuota <= 0 || $remaining <= 0) {
                    continue;
                }
                $commit = min($locFreeInQuota, $remaining);
                $locAlloc->order_committed_quantity = (int) $locAlloc->order_committed_quantity + $commit;
                $locAlloc->save();
                $remaining -= $commit;
            }

            if ($remaining !== 0) {
                throw new RuntimeException("Inconsistencia de cupo por ubicación al comprometer pedido {$lockedOrder->meli_order_id}.");
            }

            $quota->order_committed_quantity = (int) $quota->order_committed_quantity + $qty;
            $quota->save();

            $lockedOrder->reserved_from_quota = true;
            $lockedOrder->reserved_at = now();
            $lockedOrder->save();

            return $quota->fresh();
        });
    }

    /**
     * P0-02 + P0-08: Despacho físico estricto de pedido ML.
     * Exige autorización por sucursal/permiso/cuenta ML, pago confirmado, reserva comprometida,
     * no cancelado y confirmación física explícita.
     */
    public function dispatchOrderPhysicalOut(
        AutomotiveMeliOrder $order,
        User $actor,
        bool $physicalDispatchConfirmed = false,
    ): AutomotiveMeliOrder {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->authorizeOrderOperator($order, $actor);

        if (! $physicalDispatchConfirmed) {
            throw ValidationException::withMessages([
                'dispatch' => 'El despacho físico requiere confirmación explícita de salida física en almacén (no basta un evento remoto).',
            ]);
        }

        return AutopartesModel::transaction(function () use ($order, $actor): AutomotiveMeliOrder {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($lockedOrder->dispatched_at !== null) {
                return $lockedOrder;
            }
            if ($lockedOrder->cancelled_at !== null || $lockedOrder->order_status === AutomotiveMeliOrder::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['dispatch' => "No se puede despachar el pedido {$lockedOrder->meli_order_id} porque está cancelado."]);
            }
            if ($lockedOrder->paid_at === null) {
                throw ValidationException::withMessages(['dispatch' => "No se puede despachar el pedido {$lockedOrder->meli_order_id} sin pago confirmado."]);
            }
            if (! $lockedOrder->reserved_from_quota || $lockedOrder->reserved_at === null) {
                throw ValidationException::withMessages(['dispatch' => "No se puede despachar el pedido {$lockedOrder->meli_order_id} sin reserva previamente comprometida."]);
            }

            $externalKey = "meli_dispatch:{$lockedOrder->meli_account_id}:{$lockedOrder->meli_order_id}:{$lockedOrder->order_item_key}";
            if (AutomotiveInventoryMovement::query()->where('external_key', $externalKey)->exists()) {
                return $lockedOrder;
            }

            $qty = (int) $lockedOrder->quantity;
            $quota = AutomotiveMeliChannelQuota::query()
                ->where('branch_id', $lockedOrder->branch_id)
                ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                ->where('meli_account_id', $lockedOrder->meli_account_id)
                ->where('publication_id', $lockedOrder->publication_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $quota->order_committed_quantity < $qty || (int) $quota->allocated_quantity < $qty) {
                throw new RuntimeException("Inconsistencia de cupo comprometido al despachar pedido {$lockedOrder->meli_order_id}.");
            }

            $quotaLocs = AutomotiveMeliQuotaLocation::query()
                ->where('quota_id', $quota->getKey())
                ->where('order_committed_quantity', '>', 0)
                ->orderBy('automotive_location_id')
                ->lockForUpdate()
                ->get();

            $remaining = $qty;
            foreach ($quotaLocs as $locAlloc) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min((int) $locAlloc->order_committed_quantity, $remaining);
                $balance = AutomotiveInventoryBalance::query()
                    ->where('branch_id', $lockedOrder->branch_id)
                    ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                    ->where('automotive_location_id', $locAlloc->automotive_location_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $balance->physical_quantity < $take || (int) $balance->reserved_quantity < $take) {
                    throw new RuntimeException("Invariante de balance violado en ubicación {$locAlloc->automotive_location_id} al despachar.");
                }

                $before = (int) $balance->physical_quantity;
                $after = $before - $take;
                $balance->physical_quantity = $after;
                $balance->reserved_quantity = (int) $balance->reserved_quantity - $take;
                $balance->save();

                $locAlloc->allocated_quantity = (int) $locAlloc->allocated_quantity - $take;
                $locAlloc->order_committed_quantity = (int) $locAlloc->order_committed_quantity - $take;
                $locAlloc->save();

                $this->assertLocationInvariants($balance, $locAlloc);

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
                    'notes' => "Salida física confirmada pedido ML {$lockedOrder->meli_order_id} ({$lockedOrder->mlm_id})",
                    'external_key' => $remaining === $take ? $externalKey : "{$externalKey}:loc{$balance->automotive_location_id}",
                    'created_by' => (int) $actor->getKey(),
                    'occurred_at' => now(),
                ]);

                $remaining -= $take;
            }

            if ($remaining !== 0) {
                throw new RuntimeException("No se pudo despachar la cantidad exacta ({$qty}) desde ubicaciones reservadas.");
            }

            $quota->allocated_quantity = (int) $quota->allocated_quantity - $qty;
            $quota->order_committed_quantity = (int) $quota->order_committed_quantity - $qty;
            $quota->save();

            $lockedOrder->dispatched_at = now();
            $lockedOrder->dispatched_quantity = $qty;
            $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_DISPATCHED;
            $lockedOrder->appendEvent('dispatched_physically', ['quantity' => $qty, 'by' => $actor->getKey()]);
            $lockedOrder->save();

            return $lockedOrder->fresh();
        });
    }

    /**
     * P0-01: Liberación de reserva por cancelación con trazabilidad por ubicación (sin afectar otros canales).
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
                    ->firstOrFail();

                $quotaLocs = AutomotiveMeliQuotaLocation::query()
                    ->where('quota_id', $quota->getKey())
                    ->where('order_committed_quantity', '>', 0)
                    ->orderBy('automotive_location_id')
                    ->lockForUpdate()
                    ->get();

                $remaining = $qty;
                foreach ($quotaLocs as $locAlloc) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $rel = min((int) $locAlloc->order_committed_quantity, $remaining);
                    $locAlloc->order_committed_quantity = (int) $locAlloc->order_committed_quantity - $rel;

                    if ($releaseBackToGeneralStock) {
                        $balance = AutomotiveInventoryBalance::query()
                            ->where('branch_id', $lockedOrder->branch_id)
                            ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                            ->where('automotive_location_id', $locAlloc->automotive_location_id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ((int) $balance->reserved_quantity < $rel) {
                            throw new RuntimeException("Inconsistencia de reserva en ubicación {$locAlloc->automotive_location_id} al cancelar.");
                        }
                        $balance->reserved_quantity = (int) $balance->reserved_quantity - $rel;
                        $balance->save();
                        $locAlloc->allocated_quantity = (int) $locAlloc->allocated_quantity - $rel;
                        $this->assertLocationInvariants($balance, $locAlloc);
                    }

                    $locAlloc->save();
                    $remaining -= $rel;
                }

                $quota->order_committed_quantity = (int) $quota->order_committed_quantity - $qty;
                if ($releaseBackToGeneralStock) {
                    $quota->allocated_quantity = (int) $quota->allocated_quantity - $qty;
                }
                $quota->save();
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
     * P0-03 + P0-05 + P0-08: Reincorporación física de devolución (soporta parciales con idempotencia estable).
     * - Valida autorización real del operador por sucursal y cuenta ML.
     * - Exige salida física previa comprobable y nunca reintegra más unidades de las despachadas.
     * - Usa clave estable `returnReceiptKey` registrada en `automotive_meli_order_return_receipts`
     *   para evitar que el reenvío de una misma devolución parcial duplique el reingreso.
     */
    public function confirmPhysicalReturnRestock(
        AutomotiveMeliOrder $order,
        bool $physicallyReceived,
        bool $conditionOk,
        User $actor,
        ?int $returnedQuantity = null,
        ?int $targetLocationId = null,
        ?string $returnCaseId = null,
        ?string $returnReceiptKey = null,
    ): AutomotiveMeliOrder {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->authorizeOrderOperator($order, $actor);

        return AutopartesModel::transaction(function () use ($order, $physicallyReceived, $conditionOk, $actor, $returnedQuantity, $targetLocationId, $returnCaseId, $returnReceiptKey): AutomotiveMeliOrder {
            $lockedOrder = AutomotiveMeliOrder::query()->lockForUpdate()->findOrFail($order->getKey());

            // P0-03: Exigir salida física previa comprobable
            if ($lockedOrder->dispatched_at === null || (int) $lockedOrder->dispatched_quantity <= 0) {
                throw ValidationException::withMessages([
                    'return' => "No se puede reintegrar inventario del pedido {$lockedOrder->meli_order_id} porque no tiene una salida física previa registrada.",
                ]);
            }

            $normalizedCaseId = $returnCaseId !== null && trim($returnCaseId) !== '' ? trim($returnCaseId) : null;
            $stableReceiptKey = $returnReceiptKey !== null && trim($returnReceiptKey) !== ''
                ? trim($returnReceiptKey)
                : ($normalizedCaseId !== null ? "case:{$normalizedCaseId}" : null);

            // P0-05: Idempotencia exacta por (cuenta, orden, partida, receipt_key) antes de sumar stock
            if ($stableReceiptKey !== null) {
                $existingReceipt = AutomotiveMeliOrderReturnReceipt::query()
                    ->where('meli_account_id', $lockedOrder->meli_account_id)
                    ->where('meli_order_id', $lockedOrder->meli_order_id)
                    ->where('order_item_key', $lockedOrder->order_item_key)
                    ->where('receipt_key', $stableReceiptKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingReceipt !== null) {
                    return $lockedOrder->fresh();
                }
            }

            $qtyToReturn = $returnedQuantity ?? ((int) $lockedOrder->dispatched_quantity - (int) $lockedOrder->returned_quantity);
            if ($qtyToReturn <= 0) {
                throw ValidationException::withMessages(['returned_quantity' => 'La cantidad a devolver debe ser mayor a 0.']);
            }

            $alreadyReturned = (int) $lockedOrder->returned_quantity;
            if (($alreadyReturned + $qtyToReturn) > (int) $lockedOrder->dispatched_quantity) {
                throw ValidationException::withMessages([
                    'returned_quantity' => "No se pueden reintegrar más unidades ({$alreadyReturned}+{$qtyToReturn}) de las despachadas ({$lockedOrder->dispatched_quantity}).",
                ]);
            }

            $lockedOrder->return_received_physically = $physicallyReceived;
            $lockedOrder->return_condition_ok = $conditionOk;
            if ($normalizedCaseId !== null) {
                $lockedOrder->return_case_id = $normalizedCaseId;
            }

            if (! $physicallyReceived || ! $conditionOk) {
                $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_RETURNED_PENDING_INSPECTION;
                $lockedOrder->appendEvent('return_inspection_hold', [
                    'physically_received' => $physicallyReceived,
                    'condition_ok' => $conditionOk,
                    'quantity' => $qtyToReturn,
                    'receipt_key' => $stableReceiptKey,
                ]);
                $lockedOrder->save();

                return $lockedOrder->fresh();
            }

            if ($stableReceiptKey === null) {
                $stableReceiptKey = "full:{$lockedOrder->meli_order_id}:{$lockedOrder->order_item_key}:{$qtyToReturn}";
                $existingAuto = AutomotiveMeliOrderReturnReceipt::query()
                    ->where('meli_account_id', $lockedOrder->meli_account_id)
                    ->where('meli_order_id', $lockedOrder->meli_order_id)
                    ->where('order_item_key', $lockedOrder->order_item_key)
                    ->where('receipt_key', $stableReceiptKey)
                    ->lockForUpdate()
                    ->first();
                if ($existingAuto !== null) {
                    return $lockedOrder->fresh();
                }
            }

            $branch = AutomotiveBranch::query()->findOrFail($lockedOrder->branch_id);
            $location = $targetLocationId !== null
                ? AutomotiveLocation::query()->whereKey($targetLocationId)->where('branch_id', $branch->getKey())->firstOrFail()
                : $branch->ensureDefaultReceptionLocation();

            $balance = AutomotiveInventoryBalance::query()
                ->where('branch_id', $lockedOrder->branch_id)
                ->where('automotive_part_id', $lockedOrder->automotive_part_id)
                ->where('automotive_location_id', $location->getKey())
                ->lockForUpdate()
                ->first();

            if (! $balance) {
                $balance = AutomotiveInventoryBalance::create([
                    'branch_id' => $lockedOrder->branch_id,
                    'automotive_part_id' => $lockedOrder->automotive_part_id,
                    'automotive_location_id' => $location->getKey(),
                    'physical_quantity' => 0,
                    'reserved_quantity' => 0,
                ]);
            }

            $before = (int) $balance->physical_quantity;
            $after = $before + $qtyToReturn;
            $balance->physical_quantity = $after;
            $balance->save();

            $newReturnedTotal = $alreadyReturned + $qtyToReturn;
            $movement = AutomotiveInventoryMovement::create([
                'branch_id' => $lockedOrder->branch_id,
                'automotive_part_id' => $lockedOrder->automotive_part_id,
                'automotive_location_id' => $location->getKey(),
                'type' => AutomotiveInventoryMovement::RETURN,
                'quantity' => $qtyToReturn,
                'stock_before' => $before,
                'stock_after' => $after,
                'reference_type' => 'meli_order_return',
                'reference_id' => $lockedOrder->getKey(),
                'reference' => $lockedOrder->meli_order_id,
                'notes' => "Reincorporación física aprobada devolución ML {$lockedOrder->meli_order_id} ({$qtyToReturn} u., recepción {$stableReceiptKey})",
                'external_key' => "meli_return:{$lockedOrder->meli_account_id}:{$lockedOrder->meli_order_id}:{$lockedOrder->order_item_key}:{$stableReceiptKey}",
                'created_by' => (int) $actor->getKey(),
                'occurred_at' => now(),
            ]);

            AutomotiveMeliOrderReturnReceipt::create([
                'order_id' => $lockedOrder->getKey(),
                'branch_id' => $lockedOrder->branch_id,
                'automotive_part_id' => $lockedOrder->automotive_part_id,
                'location_id' => $location->getKey(),
                'meli_account_id' => $lockedOrder->meli_account_id,
                'meli_order_id' => $lockedOrder->meli_order_id,
                'order_item_key' => $lockedOrder->order_item_key,
                'receipt_key' => $stableReceiptKey,
                'return_case_id' => $normalizedCaseId,
                'quantity' => $qtyToReturn,
                'movement_id' => $movement->getKey(),
                'received_by' => (int) $actor->getKey(),
                'received_at' => now(),
            ]);

            $lockedOrder->returned_quantity = $newReturnedTotal;
            $lockedOrder->return_restocked_at = now();
            $lockedOrder->order_status = AutomotiveMeliOrder::STATUS_RETURNED_RESTOCKED;
            $lockedOrder->appendEvent('return_restocked', [
                'quantity' => $qtyToReturn,
                'cumulative_returned' => $newReturnedTotal,
                'location_id' => $location->getKey(),
                'return_case_id' => $lockedOrder->return_case_id,
                'receipt_key' => $stableReceiptKey,
                'by' => $actor->getKey(),
            ]);
            $lockedOrder->save();

            return $lockedOrder->fresh();
        });
    }

    /**
     * P0-08: Valida permisos reales de sucursal y cuenta ML del operador (nunca basta recibir User $actor).
     */
    private function authorizeOrderOperator(AutomotiveMeliOrder $order, User $actor): void
    {
        $branch = AutomotiveBranch::query()->findOrFail($order->branch_id);
        $this->branchAccess->authorize($actor, $branch, BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE);

        $account = MeliAccount::query()->findOrFail($order->meli_account_id);
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'El operador no tiene acceso autorizado a la cuenta de Mercado Libre de este pedido.');
        }
    }

    private function assertPublicationMatchesScope(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        int $meliAccountId,
        AutomotiveMeliPublication $publication,
    ): void {
        if ((int) $publication->branch_id !== (int) $branch->getKey()
            || (int) $publication->automotive_part_id !== (int) $part->getKey()
            || (int) $publication->meli_account_id !== $meliAccountId) {
            abort(403, 'La publicación indicada no corresponde a la sucursal, autoparte o cuenta de Mercado Libre.');
        }
    }

    private function assertLocationInvariants(AutomotiveInventoryBalance $balance, AutomotiveMeliQuotaLocation $locAlloc): void
    {
        $phys = (int) $balance->physical_quantity;
        $res = (int) $balance->reserved_quantity;
        $alloc = (int) $locAlloc->allocated_quantity;
        $comm = (int) $locAlloc->order_committed_quantity;

        if ($phys < 0 || $res < 0 || $res > $phys || $alloc < 0 || $comm < 0 || $comm > $alloc || $alloc > $res) {
            throw new RuntimeException(
                "Invariante de inventario violado en ubicación {$balance->automotive_location_id}: phys={$phys}, res={$res}, alloc={$alloc}, comm={$comm}."
            );
        }
    }
}
