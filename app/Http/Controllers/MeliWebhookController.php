<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessMeliMessageNotification;
use App\Jobs\ProcessMeliOrderNotification;
use App\Jobs\ProcessMeliQuestionNotification;
use App\Jobs\ProcessMeliShipmentNotification;
use App\Jobs\SyncMeliClaimJob;
use App\Models\MeliAccount;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class MeliWebhookController extends Controller
{
    public function handle(Request $request, MeliOrderSyncHealthStore $healthStore)
    {
        $payload = $request->all();

        $topic = (string) ($payload['topic'] ?? '');
        $resource = (string) ($payload['resource'] ?? '');
        $appId = trim((string) ($payload['application_id'] ?? ''));

        Log::info('MELI WEBHOOK: recibido', [
            'topic' => $topic,
            'resource' => $resource,
            'application_id' => $appId,
        ]);

        $configuredAppId = trim((string) (config('services.meli.app_id') ?? ''));
        $requireAppId = (bool) config('services.meli.webhook_require_app_id', true);

        if ($configuredAppId !== '' && (($requireAppId && $appId === '') || ($appId !== '' && $appId !== $configuredAppId))) {
            Log::warning('MELI WEBHOOK: application_id inválido o ausente', [
                'appId' => $appId !== '' ? $appId : null,
                'expected' => $configuredAppId,
                'topic' => $topic,
                'resource' => $resource,
            ]);

            return response()->json([
                'ok' => true,
                'ignored' => true,
                'reason' => $appId === '' ? 'application_id_missing' : 'application_id_mismatch',
            ], 200);
        }

        if ($topic === 'items') {
            if (! preg_match('#^/items/(MLM\d+)#', $resource, $matches)) {
                Log::warning('MELI WEBHOOK: items ignorado por resource inválido', [
                    'topic' => $topic,
                    'resource' => $resource,
                ]);

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'invalid_items_resource',
                ], 200);
            }

            if ((bool) config('services.meli.webhook_llantas_items_hint', false)) {
                $account = $this->resolveOwnerAccount($payload);
                if (! $account) {
                    return response()->json([
                        'ok' => true,
                        'ignored' => true,
                        'reason' => 'items_account_not_found',
                    ], 200);
                }

                \App\Services\Llantas\Meli\TireMeliDiscoveryService::recordWebhookItemHint((int) $account->id, $matches[1]);

                Log::info('MELI WEBHOOK: pista ligera registrada para descubrimiento de llantas', [
                    'mlm' => $matches[1],
                    'meli_account_id' => $account->id,
                ]);

                return response()->json([
                    'ok' => true,
                    'hint_recorded' => true,
                ], 200);
            }

            Log::info('MELI WEBHOOK: items recibido pero job desactivado', [
                'resource' => $resource,
            ]);

            // ProcessMeliItemNotification permanece desactivado (sobrescribía stock local).

            return response()->json([
                'ok' => true,
                'ignored' => true,
                'reason' => 'items_job_disabled',
            ], 200);
        }

        if ($topic === 'messages') {
            $messageId = trim((string) $resource);
            if (str_contains($messageId, '/')) {
                $messageId = basename($messageId);
            }
            if ($messageId === '') {
                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'empty_messages_resource',
                ], 200);
            }

            $payload['resource'] = $messageId;
            if (array_key_exists('user_id', $payload)) {
                $payload['user_id'] = (string) $payload['user_id'];
            }

            Log::info('MELI WEBHOOK: messages — cola menú posventa', [
                'resource' => $messageId,
            ]);

            ProcessMeliMessageNotification::dispatch($payload)->onQueue('meli');

            return response()->json(['ok' => true]);
        }

        if ($topic === 'questions') {
            if (! preg_match('#^/questions/\d+$#', $resource)) {
                Log::warning('MELI WEBHOOK: questions ignorado por resource inválido', [
                    'resource' => $resource,
                ]);

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'invalid_questions_resource',
                ], 200);
            }

            ProcessMeliQuestionNotification::dispatch($payload)->onQueue('meli');

            Log::info('MELI WEBHOOK: questions encolado', [
                'resource' => $resource,
                'user_id' => $payload['user_id'] ?? null,
            ]);

            return response()->json(['ok' => true]);
        }

        if ($topic === 'orders_v2') {
            $healthStore->recordWebhookEvent('received');

            if (! preg_match('#^/orders/(\d+)$#', $resource, $matches)) {
                Log::channel('meli_orders')->warning('MELI WEBHOOK: orders_v2 ignorado por resource inválido', [
                    'topic' => $topic,
                    'resource' => $resource,
                ]);

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'invalid_order_resource',
                ], 200);
            }

            if (! config('services.meli.webhook_dispatch_orders_v2', false)) {
                Log::channel('meli_orders')->info('MELI WEBHOOK: orders_v2 recibido y reconocido (flag desactivado; sync programada como respaldo)', [
                    'order_id' => $matches[1],
                ]);

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'orders_v2_dispatch_disabled',
                ], 200);
            }

            $orderId = $matches[1];
            $account = $this->resolveOwnerAccount($payload);
            if (! $account) {
                Log::channel('meli_orders')->warning('MELI WEBHOOK: orders_v2 ignorado por cuenta propietaria no encontrada', [
                    'order_id' => $orderId,
                    'meli_user_id' => trim((string) ($payload['user_id'] ?? '')),
                ]);

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'order_account_not_found',
                ], 200);
            }

            $dedupTtl = max(5, (int) config('services.meli.webhook_dedup_ttl_seconds', 30));
            $dedupKey = "meli:webhook:dedup:orders_v2:{$account->id}:{$orderId}";
            if (! Cache::add($dedupKey, 1, $dedupTtl)) {
                $healthStore->recordWebhookEvent('deduplicated');

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'duplicate_order_notification',
                ], 200);
            }

            $priorityQueue = $this->resolvePriorityOrdersQueue();
            if ($this->isPriorityQueueSaturated($priorityQueue)) {
                $healthStore->recordWebhookEvent('dropped_backpressure', "Cola {$priorityQueue} alcanzó tope pendiente.");
                Log::channel('meli_orders')->warning('MELI WEBHOOK: orders_v2 omitido por backpressure en cola prioritaria', [
                    'order_id' => $orderId,
                    'meli_account_id' => $account->id,
                    'queue' => $priorityQueue,
                ]);

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'priority_queue_backpressure',
                ], 200);
            }

            ProcessMeliOrderNotification::dispatch([
                'topic' => $topic,
                'resource' => $resource,
                'user_id' => (string) $account->meli_user_id,
                'application_id' => $appId,
            ])->onQueue($priorityQueue);

            $healthStore->recordWebhookEvent('enqueued');
            Log::channel('meli_orders')->info('MELI WEBHOOK: orders_v2 encolado en cola prioritaria', [
                'order_id' => $orderId,
                'meli_account_id' => $account->id,
                'queue' => $priorityQueue,
            ]);

            return response()->json(['ok' => true, 'queue' => $priorityQueue]);
        }

        if ($topic === 'shipments') {
            $healthStore->recordWebhookEvent('received');

            if (! preg_match('#^/shipments/(\d+)$#', $resource, $matches)) {
                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'invalid_shipment_resource',
                ], 200);
            }

            if (! config('services.meli.webhook_dispatch_shipments', false)) {
                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'shipments_dispatch_disabled',
                ], 200);
            }

            $shippingId = $matches[1];
            $account = $this->resolveOwnerAccount($payload);
            if (! $account) {
                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'shipment_account_not_found',
                ], 200);
            }

            $dedupTtl = max(5, (int) config('services.meli.webhook_dedup_ttl_seconds', 30));
            $dedupKey = "meli:webhook:dedup:shipments:{$account->id}:{$shippingId}";
            if (! Cache::add($dedupKey, 1, $dedupTtl)) {
                $healthStore->recordWebhookEvent('deduplicated');

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'duplicate_shipment_notification',
                ], 200);
            }

            $priorityQueue = $this->resolvePriorityOrdersQueue();
            if ($this->isPriorityQueueSaturated($priorityQueue)) {
                $healthStore->recordWebhookEvent('dropped_backpressure', "Cola {$priorityQueue} alcanzó tope pendiente.");

                return response()->json([
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'priority_queue_backpressure',
                ], 200);
            }

            ProcessMeliShipmentNotification::dispatch((int) $account->id, $shippingId)->onQueue($priorityQueue);
            $healthStore->recordWebhookEvent('enqueued');

            return response()->json(['ok' => true, 'queue' => $priorityQueue]);
        }

        if (in_array($topic, ['claims', 'claims_actions', 'post_purchase'], true)) {
            if ($topic === 'post_purchase') {
                $actions = array_values(array_filter(array_map(
                    static fn (mixed $action): string => trim((string) $action),
                    (array) ($payload['actions'] ?? []),
                )));
                if (array_intersect($actions, ['claims', 'claims_actions']) === []) {
                    return response()->json([
                        'ok' => true,
                        'ignored' => true,
                        'reason' => 'unsupported_post_purchase_action',
                    ]);
                }
            }

            if (! preg_match('#^/?post-purchase/v1/claims/(\d+)(?:/.*)?$#', $resource, $matches)) {
                return response()->json(['ok' => true, 'ignored' => true, 'reason' => 'invalid_claim_resource']);
            }

            $account = MeliAccount::query()
                ->where('meli_user_id', (string) ($payload['user_id'] ?? ''))
                ->first();
            if (! $account) {
                return response()->json(['ok' => true, 'ignored' => true, 'reason' => 'claim_account_not_found']);
            }

            SyncMeliClaimJob::dispatch((int) $account->id, $matches[1])->onQueue('meli');
            Log::info('MELI WEBHOOK: reclamo encolado', [
                'topic' => $topic, 'claim_id' => $matches[1], 'meli_account_id' => $account->id,
            ]);

            return response()->json(['ok' => true]);
        }

        Log::warning('MELI WEBHOOK: topic no soportado', [
            'topic' => $topic,
            'resource' => $resource,
        ]);

        return response()->json([
            'ok' => true,
            'ignored' => true,
            'reason' => 'unsupported_topic',
        ], 200);
    }

    /**
     * Resuelve la cuenta propietaria autorizada; nunca hace fallback a otra cuenta.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveOwnerAccount(array $payload): ?MeliAccount
    {
        $sellerId = trim((string) ($payload['user_id'] ?? ''));
        if ($sellerId === '') {
            return null;
        }

        return MeliAccount::query()
            ->where('meli_user_id', $sellerId)
            ->where(function ($query): void {
                $query->whereNotNull('access_token')
                    ->orWhereNotNull('refresh_token');
            })
            ->first();
    }

    /**
     * Garantiza que los webhooks prioritarios de órdenes/envíos JAMÁS usen la cola histórica `meli` ni `default`.
     */
    private function resolvePriorityOrdersQueue(): string
    {
        $configured = trim((string) config('services.meli.webhook_orders_queue', 'meli-orders-critical'));

        if ($configured === '' || in_array(strtolower($configured), ['meli', 'default'], true)) {
            return 'meli-orders-critical';
        }

        return $configured;
    }

    /**
     * Evita crecimiento ilimitado en la tabla `jobs` cuando el worker prioritario está detenido.
     */
    private function isPriorityQueueSaturated(string $queue): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }

        $maxPending = max(10, (int) config('services.meli.webhook_orders_max_pending', 500));
        $table = (string) config('queue.connections.database.table', 'jobs');

        try {
            if (! Schema::hasTable($table)) {
                return false;
            }

            $pending = DB::table($table)
                ->where('queue', $queue)
                ->count();

            return $pending >= $maxPending;
        } catch (\Throwable) {
            return false;
        }
    }
}
