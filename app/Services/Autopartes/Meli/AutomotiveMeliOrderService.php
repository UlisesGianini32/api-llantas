<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;

/**
 * PASO 4.7: Procesador dedicado, aislado e idempotente de pedidos de Autopartes Mercado Libre.
 *
 * - No altera pedidos de SYSCOM, llantas ni belleza.
 * - Identifica pedidos únicamente mediante cuenta ML + seller_id + mlm_id (+ variación) + publicación vinculada.
 * - Maneja eventos duplicados y fuera de orden (ej. cancelación antes de pago).
 * - Nunca reintegra stock automáticamente por notificación de devolución: exige confirmación física y condición apta.
 */
class AutomotiveMeliOrderService
{
    public function __construct(
        private readonly AutomotiveMeliReservationService $reservationService,
    ) {}

    /**
     * Procesa un evento de pedido de forma idempotente y segura ante eventos fuera de orden.
     *
     * @param  array{
     *     meli_account_id: int,
     *     seller_id: string,
     *     meli_order_id: string,
     *     mlm_id: string,
     *     variation_id?: ?string,
     *     quantity: int,
     *     event: string
     * }  $eventPayload
     */
    public function processOrderEvent(array $eventPayload, ?User $actor = null): ?AutomotiveMeliOrder
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! (bool) config('autopartes.meli.orders_processing_enabled', false)) {
            abort(403, 'El procesamiento de pedidos de Autopartes Mercado Libre está deshabilitado.');
        }

        $accountId = (int) $eventPayload['meli_account_id'];
        $sellerId = trim((string) $eventPayload['seller_id']);
        $meliOrderId = trim((string) $eventPayload['meli_order_id']);
        $mlmId = trim((string) $eventPayload['mlm_id']);
        $variationId = isset($eventPayload['variation_id']) ? trim((string) $eventPayload['variation_id']) : null;
        $qty = max(1, (int) $eventPayload['quantity']);
        $event = strtolower(trim((string) $eventPayload['event']));

        // Identificación estricta de publicación vinculada de Autopartes (ignora pedidos de otros módulos)
        $publication = AutomotiveMeliPublication::query()
            ->where('meli_account_id', $accountId)
            ->where('seller_id', $sellerId)
            ->where('mlm_id', $mlmId)
            ->when($variationId !== null && $variationId !== '', static fn ($q) => $q->where('variation_id', $variationId))
            ->first();

        if (! $publication) {
            return null;
        }

        $order = AutopartesModel::transaction(function () use ($publication, $accountId, $sellerId, $meliOrderId, $mlmId, $variationId, $qty): AutomotiveMeliOrder {
            return AutomotiveMeliOrder::query()->firstOrCreate(
                [
                    'meli_account_id' => $accountId,
                    'meli_order_id' => $meliOrderId,
                ],
                [
                    'branch_id' => $publication->branch_id,
                    'seller_id' => $sellerId,
                    'publication_id' => $publication->getKey(),
                    'automotive_part_id' => $publication->automotive_part_id,
                    'mlm_id' => $mlmId,
                    'variation_id' => $variationId,
                    'quantity' => $qty,
                    'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
                    'reserved_from_quota' => false,
                ]
            );
        });

        // Manejo seguro de eventos fuera de orden: si ya está cancelado, un evento tardío 'paid' no reactiva ni reserva
        if ($order->cancelled_at !== null && in_array($event, ['received', 'paid', 'reserved'], true)) {
            $order->appendEvent('ignored_out_of_order_'.$event, ['current_status' => $order->order_status]);
            $order->save();

            return $order->fresh();
        }

        return match ($event) {
            'received' => $order,
            'paid', 'reserved' => $this->handlePaidAndReserve($order),
            'dispatched' => $this->reservationService->dispatchOrderPhysicalOut($order, $actor),
            'cancelled' => $this->reservationService->releaseOrderCommitment($order, false),
            'return_notified' => $this->handleReturnNotifiedWithoutRestock($order),
            default => throw ValidationException::withMessages(['event' => "Evento de pedido ML no soportado: [{$event}]."]),
        };
    }

    private function handlePaidAndReserve(AutomotiveMeliOrder $order): AutomotiveMeliOrder
    {
        if ($order->dispatched_at !== null || $order->reserved_from_quota) {
            return $order->fresh();
        }

        $this->reservationService->commitQuotaForOrder($order);
        $order->refresh();
        $order->paid_at = $order->paid_at ?? now();
        $order->order_status = AutomotiveMeliOrder::STATUS_RESERVED;
        $order->appendEvent('paid_and_reserved', ['quantity' => $order->quantity]);
        $order->save();

        return $order->fresh();
    }

    /**
     * Nunca reintegra stock automáticamente solo porque Mercado Libre notificó devolución.
     */
    private function handleReturnNotifiedWithoutRestock(AutomotiveMeliOrder $order): AutomotiveMeliOrder
    {
        if ($order->return_restocked_at !== null) {
            return $order->fresh();
        }

        $order->order_status = AutomotiveMeliOrder::STATUS_RETURNED_PENDING_INSPECTION;
        $order->appendEvent('return_notified_hold', ['note' => 'Pendiente de recepción física e inspección antes de reintegrar stock.']);
        $order->save();

        return $order->fresh();
    }
}
