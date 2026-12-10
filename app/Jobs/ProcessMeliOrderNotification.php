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

class ProcessMeliOrderNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(public array $payload) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    public function handle(
        MeliOrderSyncService $orders,
        MeliOrderSyncHealthStore $healthStore
    ): void {
        $resource = (string) ($this->payload['resource'] ?? '');
        preg_match('#/orders/(\d+)#', $resource, $m);
        $orderId = $m[1] ?? null;

        if ($orderId === null) {
            return;
        }

        $sellerId = trim((string) ($this->payload['user_id'] ?? ''));
        if ($sellerId === '') {
            Log::channel('meli_orders')->warning('MELI WEBHOOK: orders_v2 sin user_id', [
                'order_id' => $orderId,
            ]);

            return;
        }

        $account = MeliAccount::query()
            ->with('user')
            ->where('meli_user_id', $sellerId)
            ->where(function ($query): void {
                $query->whereNotNull('access_token')
                    ->orWhereNotNull('refresh_token');
            })
            ->first();

        if (! $account || ! $account->user) {
            Log::channel('meli_orders')->warning('MELI WEBHOOK: cuenta no encontrada para orders_v2', [
                'order_id' => $orderId,
                'meli_user_id' => $sellerId,
            ]);

            return;
        }

        $apiUser = $orders->makeApiUserForAccount($account);
        if (! $apiUser) {
            return;
        }

        $lock = Cache::lock("meli:order-sync:{$orderId}", 60);
        if (! $lock->get()) {
            // Otra ejecución (scheduler o webhook concurrente) ya procesa esta orden; reintento corto seguro.
            $this->release(15);

            return;
        }

        try {
            $orders->syncOrderById($apiUser, $orderId);
            $healthStore->recordWebhookEvent('processed');

            // P0-05: Hook mínimo y aislado para pedidos de Autopartes HMO (protegido por feature flags;
            // nunca altera ni interrumpe el procesamiento de SYSCOM, llantas o belleza).
            if (
                config('autopartes.enabled', false)
                && config('autopartes.meli.enabled', false)
                && config('autopartes.meli.orders_processing_enabled', false)
                && ! config('autopartes.block_external_channels', false)
            ) {
                try {
                    app(\App\Services\Autopartes\Meli\AutomotiveMeliOrderService::class)
                        ->syncOrderFromMercadoLibre($account, $orderId);
                } catch (\Throwable $autopartesException) {
                    $sanitizedAutoErr = $healthStore->sanitize($autopartesException->getMessage());
                    Log::channel('meli_orders')->warning('MELI WEBHOOK: fallo aislado en hook de Autopartes HMO', [
                        'order_id' => $orderId,
                        'meli_account_id' => $account->id,
                        'error' => $sanitizedAutoErr,
                    ]);
                    // P0-07: Persistir fallo para recuperación idempotente y alertas sin afectar otros módulos
                    try {
                        app(\App\Services\Autopartes\Meli\AutomotiveMeliOrderRecoveryService::class)
                            ->recordFailure($account, (string) $orderId, $sanitizedAutoErr);
                    } catch (\Throwable $persistErr) {
                        Log::channel('meli_orders')->error('MELI WEBHOOK: no se pudo persistir fallo HMO para recuperación', [
                            'order_id' => $orderId,
                            'error' => $healthStore->sanitize($persistErr->getMessage()),
                        ]);
                    }
                }
            }

            Log::channel('meli_orders')->info('MELI WEBHOOK: orders_v2 procesado', [
                'order_id' => $orderId,
                'meli_account_id' => $account->id,
                'meli_user_id' => $sellerId,
            ]);
        } catch (\Throwable $exception) {
            $sanitized = $healthStore->sanitize($exception->getMessage());
            $healthStore->recordWebhookEvent('failed', $sanitized);
            Log::channel('meli_orders')->warning('MELI WEBHOOK: error procesando orders_v2', [
                'order_id' => $orderId,
                'meli_account_id' => $account->id,
                'attempt' => $this->attempts(),
                'error' => $sanitized,
            ]);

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
