<?php

namespace App\Jobs;

use App\Models\MeliAccount;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessMeliShipmentNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 45;

    public function __construct(
        public int $meliAccountId,
        public string $shippingId
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(
        MeliOrderSyncService $orders,
        MeliOrderSyncHealthStore $healthStore
    ): void {
        $shippingId = trim($this->shippingId);
        if ($shippingId === '' || ! ctype_digit($shippingId)) {
            return;
        }

        $account = MeliAccount::query()
            ->with('user')
            ->whereKey($this->meliAccountId)
            ->first();

        if (! $account || ! $account->user) {
            return;
        }

        $apiUser = $orders->makeApiUserForAccount($account);
        if (! $apiUser) {
            return;
        }

        $lock = Cache::lock("meli:shipment-sync:{$shippingId}", 45);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }

        try {
            $touched = $orders->refreshShipmentsByShippingIds($apiUser, [$shippingId], (int) $account->id);
            $healthStore->recordWebhookEvent('processed');

            Log::channel('meli_orders')->info('MELI WEBHOOK: shipment procesado', [
                'shipping_id' => $shippingId,
                'meli_account_id' => $account->id,
                'touched_rows' => $touched,
            ]);
        } catch (\Throwable $exception) {
            $sanitized = $healthStore->sanitize($exception->getMessage());
            $healthStore->recordWebhookEvent('failed', $sanitized);

            throw $exception;
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Best-effort.
            }
        }
    }
}
