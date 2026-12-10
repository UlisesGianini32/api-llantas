<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveMeliOrderSyncFailure;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Support\AutopartesConnectionGuard;
use Throwable;

/**
 * P0-07: Recuperación persistente, idempotente y acotada de pedidos HMO fallidos desde webhooks.
 */
class AutomotiveMeliOrderRecoveryService
{
    public function __construct(
        private readonly AutomotiveMeliOrderService $orderService,
        private readonly MeliAccountAccessService $accountAccess,
    ) {}

    public function recordFailure(MeliAccount $account, string $meliOrderId, string $errorMessage): AutomotiveMeliOrderSyncFailure
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        return AutopartesModel::transaction(function () use ($account, $meliOrderId, $errorMessage): AutomotiveMeliOrderSyncFailure {
            $existing = AutomotiveMeliOrderSyncFailure::query()
                ->where('meli_account_id', (int) $account->getKey())
                ->where('meli_order_id', trim($meliOrderId))
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $existing->attempts = (int) $existing->attempts + 1;
                $existing->last_error = mb_substr($errorMessage, 0, 2000);
                $existing->last_attempted_at = now();
                $existing->has_unreserved_paid_alert = true;
                $existing->status = $existing->attempts >= (int) $existing->max_attempts
                    ? AutomotiveMeliOrderSyncFailure::STATUS_EXHAUSTED
                    : AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY;
                $existing->save();

                return $existing->fresh();
            }

            return AutomotiveMeliOrderSyncFailure::create([
                'meli_account_id' => (int) $account->getKey(),
                'seller_id' => (string) $account->meli_user_id,
                'meli_order_id' => trim($meliOrderId),
                'status' => AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY,
                'attempts' => 1,
                'max_attempts' => 5,
                'last_error' => mb_substr($errorMessage, 0, 2000),
                'last_attempted_at' => now(),
                'has_unreserved_paid_alert' => true,
            ]);
        });
    }

    /**
     * Reintento manual o conciliación acotada de un fallo persistido.
     *
     * @return array{ok: bool, status: string, synced_orders: int, error: ?string}
     */
    public function retryFailure(AutomotiveMeliOrderSyncFailure $failure, ?User $actor = null): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $account = MeliAccount::query()->findOrFail($failure->meli_account_id);
        if ($actor !== null && ! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre de este pedido.');
        }

        try {
            $synced = $this->orderService->syncOrderFromMercadoLibre($account, $failure->meli_order_id);

            $failure->status = AutomotiveMeliOrderSyncFailure::STATUS_RECOVERED;
            $failure->recovered_at = now();
            $failure->recovered_by = $actor ? (int) $actor->getKey() : null;
            $failure->last_attempted_at = now();
            $failure->last_error = null;
            $failure->has_unreserved_paid_alert = false;
            $failure->save();

            return [
                'ok' => true,
                'status' => $failure->status,
                'synced_orders' => count($synced),
                'error' => null,
            ];
        } catch (Throwable $e) {
            $failure->attempts = (int) $failure->attempts + 1;
            $failure->last_attempted_at = now();
            $failure->last_error = mb_substr($e->getMessage(), 0, 2000);
            $failure->status = $failure->attempts >= (int) $failure->max_attempts
                ? AutomotiveMeliOrderSyncFailure::STATUS_EXHAUSTED
                : AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY;
            $failure->save();

            return [
                'ok' => false,
                'status' => $failure->status,
                'synced_orders' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @return array{checked: int, recovered: int, failed: int, dry_run: bool}
     */
    public function reconcilePendingFailures(int $limit = 20, bool $dryRun = true, ?User $actor = null): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $rows = AutomotiveMeliOrderSyncFailure::query()
            ->where('status', AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY)
            ->orderBy('last_attempted_at')
            ->limit(max(1, min($limit, 50)))
            ->get();

        if ($dryRun) {
            return [
                'checked' => $rows->count(),
                'recovered' => 0,
                'failed' => 0,
                'dry_run' => true,
            ];
        }

        $recovered = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $res = $this->retryFailure($row, $actor);
            if ($res['ok']) {
                $recovered++;
            } else {
                $failed++;
            }
        }

        return [
            'checked' => $rows->count(),
            'recovered' => $recovered,
            'failed' => $failed,
            'dry_run' => false,
        ];
    }
}
