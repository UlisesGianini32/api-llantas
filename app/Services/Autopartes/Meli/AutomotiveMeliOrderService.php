<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;

/**
 * PASO 4.7 + P0-05 + P1-01: Procesador dedicado, aislado e idempotente de pedidos de Autopartes ML.
 *
 * - Soporta órdenes con múltiples partidas mediante `order_item_key` (mlm_id:variation_id:line_index).
 * - Consulta la orden real en Mercado Libre vía MeliAccountApiClient (nunca confía en cantidades/estados
 *   enviados directamente en notificaciones webhook).
 * - Ignora limpiamente pedidos de SYSCOM, llantas o belleza que no estén vinculados en `automotive_meli_publications`.
 */
class AutomotiveMeliOrderService
{
    public function __construct(
        private readonly AutomotiveMeliReservationService $reservationService,
        private readonly MeliAccountApiClient $apiClient,
    ) {}

    /**
     * P0-05: Punto de entrada desde el flujo productivo real de webhooks/sync de Mercado Libre.
     * Consulta la orden oficial en ML y procesa cada partida perteneciente a Autopartes HMO.
     *
     * @return list<AutomotiveMeliOrder>
     */
    public function syncOrderFromMercadoLibre(MeliAccount $account, string $meliOrderId): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! (bool) config('autopartes.enabled', false)
            || ! (bool) config('autopartes.meli.enabled', false)
            || ! (bool) config('autopartes.meli.orders_processing_enabled', false)
            || (bool) config('autopartes.block_external_channels', false)) {
            return [];
        }

        $response = $this->apiClient->request(
            $account,
            'get',
            '/orders/'.urlencode(trim($meliOrderId)),
            [],
            true,
            [],
            2
        );

        $orderJson = $response->json();
        if (! is_array($orderJson) || empty($orderJson['order_items']) || ! is_array($orderJson['order_items'])) {
            return [];
        }

        $status = strtolower(trim((string) ($orderJson['status'] ?? '')));
        $event = match ($status) {
            'paid' => 'paid',
            'cancelled' => 'cancelled',
            default => 'received',
        };

        $processed = [];
        $seenSignatures = [];
        foreach (array_values($orderJson['order_items']) as $line) {
            if (! is_array($line) || ! is_array($line['item'] ?? null)) {
                continue;
            }
            $mlmId = trim((string) ($line['item']['id'] ?? ''));
            if ($mlmId === '') {
                continue;
            }
            $variationId = isset($line['item']['variation_id']) && $line['item']['variation_id'] !== null
                ? (string) $line['item']['variation_id']
                : null;
            $sellerSku = trim((string) ($line['item']['seller_sku'] ?? ($line['item']['seller_custom_field'] ?? '')));
            $qty = max(1, (int) ($line['quantity'] ?? 1));

            // P0-06: Identidad estable de partida independiente del orden en el array
            $remoteLineId = trim((string) ($line['id'] ?? ''));
            if ($remoteLineId !== '') {
                $itemKey = "{$mlmId}:id:{$remoteLineId}";
            } else {
                $baseSig = "{$mlmId}:".($variationId ?: '0').':sku:'.($sellerSku !== '' ? $sellerSku : 'none');
                $seenSignatures[$baseSig] = ($seenSignatures[$baseSig] ?? 0) + 1;
                $itemKey = $seenSignatures[$baseSig] === 1
                    ? $baseSig
                    : "{$baseSig}#{$seenSignatures[$baseSig]}";
            }

            $order = $this->processOrderEvent([
                'meli_account_id' => (int) $account->getKey(),
                'seller_id' => (string) $account->meli_user_id,
                'meli_order_id' => (string) ($orderJson['id'] ?? $meliOrderId),
                'order_item_key' => $itemKey,
                'mlm_id' => $mlmId,
                'variation_id' => $variationId,
                'quantity' => $qty,
                'event' => $event,
            ]);

            if ($order !== null) {
                $processed[] = $order;
            }
        }

        return $processed;
    }

    /**
     * Procesa un evento de partida de pedido de forma idempotente y segura ante eventos fuera de orden.
     *
     * @param  array{
     *     meli_account_id: int,
     *     seller_id: string,
     *     meli_order_id: string,
     *     order_item_key?: ?string,
     *     mlm_id: string,
     *     variation_id?: ?string,
     *     quantity: int,
     *     event: string,
     *     physical_dispatch_confirmed?: bool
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
        $variationId = isset($eventPayload['variation_id']) && $eventPayload['variation_id'] !== ''
            ? trim((string) $eventPayload['variation_id'])
            : null;
        $orderItemKey = trim((string) ($eventPayload['order_item_key'] ?? "{$mlmId}:".($variationId ?: '0').':line0'));
        $qty = max(1, (int) $eventPayload['quantity']);
        $event = strtolower(trim((string) $eventPayload['event']));

        $publication = AutomotiveMeliPublication::query()
            ->where('meli_account_id', $accountId)
            ->where('seller_id', $sellerId)
            ->where('mlm_id', $mlmId)
            ->when($variationId !== null, static fn ($q) => $q->where('variation_id', $variationId))
            ->first();

        if (! $publication) {
            return null;
        }

        $order = AutopartesModel::transaction(function () use ($publication, $accountId, $sellerId, $meliOrderId, $orderItemKey, $mlmId, $variationId, $qty): AutomotiveMeliOrder {
            return AutomotiveMeliOrder::query()->firstOrCreate(
                [
                    'meli_account_id' => $accountId,
                    'meli_order_id' => $meliOrderId,
                    'order_item_key' => $orderItemKey,
                ],
                [
                    'branch_id' => $publication->branch_id,
                    'seller_id' => $sellerId,
                    'publication_id' => $publication->getKey(),
                    'automotive_part_id' => $publication->automotive_part_id,
                    'mlm_id' => $mlmId,
                    'variation_id' => $variationId,
                    'quantity' => $qty,
                    'dispatched_quantity' => 0,
                    'returned_quantity' => 0,
                    'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
                    'reserved_from_quota' => false,
                ]
            );
        });

        // Manejo seguro de eventos fuera de orden
        if ($order->cancelled_at !== null && in_array($event, ['received', 'paid', 'reserved'], true)) {
            $order->appendEvent('ignored_out_of_order_'.$event, ['current_status' => $order->order_status]);
            $order->save();

            return $order->fresh();
        }

        return match ($event) {
            'received' => $order,
            'paid', 'reserved' => $this->handlePaidAndReserve($order),
            'dispatched' => $this->handleDispatch($order, $actor, (bool) ($eventPayload['physical_dispatch_confirmed'] ?? false)),
            'cancelled' => $this->reservationService->releaseOrderCommitment($order, false),
            'return_notified' => $this->handleReturnNotifiedWithoutRestock($order),
            default => throw ValidationException::withMessages(['event' => "Evento de pedido ML no soportado: [{$event}]."]),
        };
    }

    private function handlePaidAndReserve(AutomotiveMeliOrder $order): AutomotiveMeliOrder
    {
        return $this->reservationService->commitOrderPaymentAtomically($order);
    }

    private function handleDispatch(AutomotiveMeliOrder $order, ?User $actor, bool $physicalDispatchConfirmed): AutomotiveMeliOrder
    {
        if (! $actor) {
            throw ValidationException::withMessages(['dispatch' => 'El despacho físico requiere un operador autorizado (no un evento remoto anónimo).']);
        }

        return $this->reservationService->dispatchOrderPhysicalOut($order, $actor, $physicalDispatchConfirmed);
    }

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
