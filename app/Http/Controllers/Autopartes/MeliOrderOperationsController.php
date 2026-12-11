<?php

namespace App\Http\Controllers\Autopartes;

use App\Http\Controllers\Controller;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliOrderSyncFailure;
use App\Models\MeliAccount;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliOrderRecoveryService;
use App\Services\Autopartes\Meli\AutomotiveMeliReservationService;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * P0-07 & P0-08: Operaciones reales y auditadas de despacho físico, devoluciones parciales
 * idempotentes y recuperación de pedidos HMO fallidos.
 */
class MeliOrderOperationsController extends Controller
{
    public function __construct(
        private readonly BranchCatalogAccess $branchAccess,
        private readonly MeliAccountAccessService $accountAccess,
        private readonly AutomotiveMeliReservationService $reservationService,
        private readonly AutomotiveMeliOrderRecoveryService $recoveryService,
    ) {}

    public function index(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        $this->ensureEnabled();
        $user = $request->user();
        $this->branchAccess->authorize($user, $branch, BranchCatalogAccess::MELI_VIEW);

        $authorizedAccountIds = $this->accountAccess->authorizedAccountsFor($user)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $orders = AutomotiveMeliOrder::query()
            ->where('branch_id', $branch->getKey())
            ->whereIn('meli_account_id', $authorizedAccountIds ?: [-1])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $branchAccountIdsWithPubs = \App\Models\AutomotiveMeliPublication::query()
            ->where('branch_id', $branch->getKey())
            ->whereIn('meli_account_id', $authorizedAccountIds ?: [-1])
            ->distinct()
            ->pluck('meli_account_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $failures = AutomotiveMeliOrderSyncFailure::query()
            ->whereIn('meli_account_id', $branchAccountIdsWithPubs ?: [-1])
            ->whereIn('status', [
                AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY,
                AutomotiveMeliOrderSyncFailure::STATUS_EXHAUSTED,
            ])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'orders' => $orders,
            'pending_failures' => $failures,
            'unreserved_paid_alerts_count' => $failures->where('has_unreserved_paid_alert', true)->count(),
        ]);
    }

    public function confirmDispatch(Request $request, AutomotiveBranch $branch, int $orderId): JsonResponse
    {
        $this->ensureEnabled();
        $user = $request->user();
        $this->branchAccess->authorize($user, $branch, BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE);

        $validated = $request->validate([
            'physical_dispatch_confirmed' => ['required', 'boolean', 'accepted'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $order = AutomotiveMeliOrder::query()
            ->where('branch_id', $branch->getKey())
            ->findOrFail($orderId);

        if ((int) $validated['quantity'] !== (int) $order->quantity) {
            return response()->json([
                'message' => "La cantidad confirmada ({$validated['quantity']}) no coincide con la cantidad de la partida ({$order->quantity}).",
            ], 422);
        }

        $dispatched = $this->reservationService->dispatchOrderPhysicalOut($order, $user, true);

        return response()->json(['order' => $dispatched]);
    }

    public function confirmReturn(Request $request, AutomotiveBranch $branch, int $orderId): JsonResponse
    {
        $this->ensureEnabled();
        $user = $request->user();
        $this->branchAccess->authorize($user, $branch, BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE);

        $validated = $request->validate([
            'physically_received' => ['required', 'boolean'],
            'condition_ok' => ['required', 'boolean'],
            'returned_quantity' => ['required', 'integer', 'min:1'],
            'return_receipt_key' => ['required', 'string', 'max:120'],
            'return_case_id' => ['nullable', 'string', 'max:80'],
            'location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $order = AutomotiveMeliOrder::query()
            ->where('branch_id', $branch->getKey())
            ->findOrFail($orderId);

        $updated = $this->reservationService->confirmPhysicalReturnRestock(
            $order,
            (bool) $validated['physically_received'],
            (bool) $validated['condition_ok'],
            $user,
            (int) $validated['returned_quantity'],
            isset($validated['location_id']) ? (int) $validated['location_id'] : null,
            $validated['return_case_id'] ?? null,
            (string) $validated['return_receipt_key'],
        );

        return response()->json(['order' => $updated]);
    }

    public function retryFailure(Request $request, AutomotiveBranch $branch, int $failureId): JsonResponse
    {
        $this->ensureEnabled();
        $user = $request->user();
        $this->branchAccess->authorize($user, $branch, BranchCatalogAccess::MELI_RECONCILE);

        $failure = AutomotiveMeliOrderSyncFailure::query()->findOrFail($failureId);
        $account = MeliAccount::query()->findOrFail($failure->meli_account_id);
        if (! $this->accountAccess->hasAccess($user, $account)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre de este pedido.');
        }

        // 3.6: Aislamiento por sucursal: la cuenta debe tener actividad/publicaciones en esta sucursal
        $hasBranchPublication = \App\Models\AutomotiveMeliPublication::query()
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_id', $account->getKey())
            ->exists();
        if (! $hasBranchPublication) {
            abort(403, 'El fallo de recuperación no corresponde a una cuenta vinculada a esta sucursal.');
        }

        $result = $this->recoveryService->retryFailure($failure, $user);

        return response()->json(['result' => $result, 'failure' => $failure->fresh()]);
    }

    private function ensureEnabled(): void
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! (bool) config('autopartes.enabled', false)
            || ! (bool) config('autopartes.meli.enabled', false)
            || (bool) config('autopartes.block_external_channels', false)) {
            abort(404);
        }
    }
}
