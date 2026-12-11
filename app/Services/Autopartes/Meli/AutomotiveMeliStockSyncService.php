<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliChannelQuota;
use App\Models\AutomotiveMeliPublication;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PASO 4.8: Sincronización controlada de stock hacia Mercado Libre (lotes máx 5, concurrencia 1).
 *
 * - Nunca incrementa automáticamente el cupo asignado sin política comercial autorizada.
 * - Si el cupo libre del canal llega a 0, pausa la publicación en Mercado Libre.
 */
class AutomotiveMeliStockSyncService
{
    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliAccountAccessService $accountAccess,
    ) {}

    /**
     * @param  list<int>  $publicationIds
     * @return list<array<string, mixed>>
     */
    public function syncBatch(
        AutomotiveBranch $branch,
        MeliAccount $account,
        array $publicationIds,
        User $actor,
        bool $dryRun = false,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ((bool) config('autopartes.block_external_channels', false)) {
            abort(403, 'La sincronización externa de stock está bloqueada por AUTOPARTES_BLOCK_EXTERNAL_CHANNELS.');
        }
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        if (! $dryRun && (! (bool) config('autopartes.meli.meli_writes_enabled', false) || ! (bool) config('autopartes.meli.stock_sync_enabled', false))) {
            abort(403, 'La sincronización real de stock hacia Mercado Libre está deshabilitada por banderas de seguridad.');
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $publicationIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === [] || count($cleanIds) > 5) {
            throw ValidationException::withMessages(['publication_ids' => 'La sincronización permite entre 1 y 5 publicaciones por lote.']);
        }

        $publications = AutomotiveMeliPublication::query()
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_id', $account->getKey())
            ->whereIn('id', $cleanIds)
            ->get();

        $results = [];
        foreach ($publications as $pub) {
            if (blank($pub->mlm_id)) {
                $results[] = ['publication_id' => $pub->id, 'status' => 'skipped', 'reason' => 'Sin MLM ID'];

                continue;
            }

            $quota = AutomotiveMeliChannelQuota::query()
                ->where('publication_id', $pub->getKey())
                ->first();

            // P1-04: Estrategia conservadora frente a ventas concurrentes.
            // Bloquear incrementos automáticos remotos durante el piloto (allow_remote_increase=false).
            $localTarget = $quota ? $quota->availableInChannel() : 0;
            $allowIncrease = (bool) config('autopartes.meli.stock_sync_allow_remote_increase', false);
            $remoteCurrent = (int) $pub->published_quantity;

            if (! $allowIncrease && $localTarget > $remoteCurrent) {
                $targetAvailable = $remoteCurrent;
            } else {
                $targetAvailable = $localTarget;
            }

            $shouldPause = $targetAvailable <= 0;

            if ($dryRun) {
                $results[] = [
                    'publication_id' => $pub->id,
                    'mlm_id' => $pub->mlm_id,
                    'dry_run' => true,
                    'target_available_quantity' => $targetAvailable,
                    'increase_blocked' => ! $allowIncrease && $localTarget > $remoteCurrent,
                    'target_status' => $shouldPause ? 'paused' : 'active',
                ];

                continue;
            }

            $payload = $shouldPause
                ? ['status' => 'paused', 'available_quantity' => 0]
                : ['available_quantity' => $targetAvailable];

            try {
                $this->apiClient->request(
                    $account,
                    'put',
                    '/items/'.urlencode((string) $pub->mlm_id),
                    $payload,
                    true,
                    [],
                    2
                );

                $pub->published_quantity = $targetAvailable;
                if ($shouldPause) {
                    $pub->local_status = AutomotiveMeliPublication::STATUS_PAUSED;
                    $pub->remote_status = 'paused';
                }
                $pub->last_synced_at = now();
                $pub->last_error = null;
                $pub->appendAudit('stock_synced', (int) $actor->getKey(), $payload);
                $pub->save();

                $results[] = [
                    'publication_id' => $pub->id,
                    'mlm_id' => $pub->mlm_id,
                    'ok' => true,
                    'synced_quantity' => $targetAvailable,
                    'paused' => $shouldPause,
                ];
            } catch (Throwable $e) {
                $pub->last_error = $e->getMessage();
                $pub->appendAudit('stock_sync_error', (int) $actor->getKey(), ['error' => $e->getMessage()]);
                $pub->save();

                $results[] = [
                    'publication_id' => $pub->id,
                    'mlm_id' => $pub->mlm_id,
                    'ok' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }
}
