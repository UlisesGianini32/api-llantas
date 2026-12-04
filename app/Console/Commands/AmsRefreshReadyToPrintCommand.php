<?php

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Refresca contra MeLi (GET /shipments/{id}) todas las órdenes que en BD figuran
 * como "ready_to_print" (efectivo), agrupadas estrictamente por meli_account_id
 * y usando exclusivamente las credenciales de la cuenta propietaria.
 */
class AmsRefreshReadyToPrintCommand extends Command
{
    protected $signature = 'ams:refresh-ready-to-print
                            {--user_id= : ID del usuario dueño de las cuentas ML a refrescar (opcional)}
                            {--max=300 : Tope global de shipping_ids a refrescar por corrida}';

    protected $description = 'Refresca shipments ready_to_print contra ML agrupados por cuenta propietaria para que el panel AMS no muestre fantasmas.';

    public function handle(MeliOrderSyncService $sync, MeliAccountApiClient $apiClient): int
    {
        $rawUserId = $this->option('user_id');
        $allowedAccountIds = null;

        if ($rawUserId !== null && trim((string) $rawUserId) !== '') {
            $userId = (int) $rawUserId;

            if ($userId <= 0) {
                $this->error('El parámetro --user_id debe ser un entero positivo.');

                return self::FAILURE;
            }

            $allowedAccountIds = MeliAccount::query()
                ->where('user_id', $userId)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            if ($allowedAccountIds === []) {
                $this->error("No existen cuentas Mercado Libre vinculadas al usuario {$userId}.");

                return self::FAILURE;
            }
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        $jsonShippingRawStatus = $isSqlite
            ? "json_extract(meli_orders.shipping_raw, '$.status')"
            : "JSON_UNQUOTE(JSON_EXTRACT(meli_orders.shipping_raw, '$.status'))";
        $jsonRawShippingStatus = $isSqlite
            ? "json_extract(meli_orders.raw, '$.shipping.status')"
            : "JSON_UNQUOTE(JSON_EXTRACT(meli_orders.raw, '$.shipping.status'))";
        $jsonShippingRawSubstatus = $isSqlite
            ? "json_extract(meli_orders.shipping_raw, '$.substatus')"
            : "JSON_UNQUOTE(JSON_EXTRACT(meli_orders.shipping_raw, '$.substatus'))";
        $jsonRawShippingSubstatus = $isSqlite
            ? "json_extract(meli_orders.raw, '$.shipping.substatus')"
            : "JSON_UNQUOTE(JSON_EXTRACT(meli_orders.raw, '$.shipping.substatus'))";

        $effSt = "LOWER(TRIM(COALESCE(
            NULLIF(TRIM(COALESCE({$jsonShippingRawStatus}, '')), ''),
            NULLIF(TRIM(COALESCE({$jsonRawShippingStatus}, '')), ''),
            NULLIF(TRIM(COALESCE(meli_orders.shipping_status, '')), '')
        )))";

        $effSub = "LOWER(TRIM(COALESCE(
            NULLIF(TRIM(COALESCE({$jsonShippingRawSubstatus}, '')), ''),
            NULLIF(TRIM(COALESCE({$jsonRawShippingSubstatus}, '')), ''),
            NULLIF(TRIM(COALESCE(meli_orders.shipping_substatus, '')), '')
        )))";

        $max = max(1, (int) $this->option('max'));

        $query = DB::table('meli_orders')
            ->select(
                'meli_account_id',
                'shipping_id',
                DB::raw('MAX(created_at) as latest_created_at')
            )
            ->whereNotNull('shipping_id')
            ->where('shipping_id', '!=', '')
            ->whereRaw("LOWER(COALESCE(meli_orders.status, '')) = 'paid'")
            ->whereRaw("({$effSt}) = 'ready_to_ship'")
            ->whereRaw("({$effSub}) = 'ready_to_print'");

        if ($allowedAccountIds !== null) {
            $query->whereIn('meli_account_id', $allowedAccountIds);
        }

        $rows = $query
            ->groupBy('meli_account_id', 'shipping_id')
            ->orderByDesc('latest_created_at')
            ->limit($max)
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No hay shipments ready_to_print por refrescar.');

            return self::SUCCESS;
        }

        $grouped = [];
        $unassignedShippingIds = [];

        foreach ($rows as $row) {
            $shippingId = trim((string) ($row->shipping_id ?? ''));

            if ($shippingId === '') {
                continue;
            }

            $accountId = $row->meli_account_id !== null ? (int) $row->meli_account_id : 0;

            if ($accountId <= 0) {
                $unassignedShippingIds[$shippingId] = true;

                continue;
            }

            $grouped[$accountId][$shippingId] = true;
        }

        if ($unassignedShippingIds !== []) {
            $count = count($unassignedShippingIds);
            $this->warn("Omitidos {$count} shipping_ids sin meli_account_id (sin fallback a cuenta principal).");
            Log::warning('AMS refresh ready_to_print skipped unassigned shipments', [
                'skipped_count' => $count,
            ]);
        }

        if ($grouped === []) {
            $this->info('No hay shipments con cuenta ML asignada por refrescar.');

            return self::SUCCESS;
        }

        ksort($grouped);

        $accounts = MeliAccount::query()
            ->with('user')
            ->whereIn('id', array_keys($grouped))
            ->get()
            ->keyBy('id');

        $totalTouched = 0;
        $processedAccounts = 0;
        $skippedAccounts = 0;

        foreach ($grouped as $accountId => $shippingMap) {
            $shippingIds = array_keys($shippingMap);

            try {
                /** @var MeliAccount|null $account */
                $account = $accounts->get($accountId);

                if (! $account || ! $account->user) {
                    $skippedAccounts++;
                    $this->warn("Cuenta ML #{$accountId} omitida: cuenta o usuario propietario inexistente (".count($shippingIds).' shipments).');
                    Log::warning('AMS refresh ready_to_print skipped missing account', [
                        'meli_account_id' => $accountId,
                        'shipping_count' => count($shippingIds),
                    ]);

                    continue;
                }

                $hasAccessToken = filled($account->access_token);
                $hasRefreshToken = filled($account->refresh_token);

                if (! $hasAccessToken && ! $hasRefreshToken) {
                    $skippedAccounts++;
                    $this->warn("Cuenta ML #{$account->id} (meli_user_id={$account->meli_user_id}) omitida: sin credenciales vigentes.");
                    Log::warning('AMS refresh ready_to_print skipped account without credentials', [
                        'meli_account_id' => $account->id,
                        'meli_user_id' => (string) $account->meli_user_id,
                        'shipping_count' => count($shippingIds),
                    ]);

                    continue;
                }

                $needsRefresh = ! $hasAccessToken
                    || ($account->expires_at !== null && $account->expires_at->lessThanOrEqualTo(now()->addMinutes(5)));

                if ($needsRefresh && $hasRefreshToken) {
                    try {
                        $apiClient->ensureFreshAccessToken($account);
                    } catch (\Throwable $refreshException) {
                        if (! filled($account->access_token)) {
                            $skippedAccounts++;
                            $this->warn("Cuenta ML #{$account->id} omitida: no se pudo renovar su access_token.");
                            Log::warning('AMS refresh ready_to_print token refresh failed', [
                                'meli_account_id' => $account->id,
                                'meli_user_id' => (string) $account->meli_user_id,
                                'shipping_count' => count($shippingIds),
                                'error' => $apiClient->sanitizeMessage($refreshException->getMessage()),
                            ]);

                            continue;
                        }
                    }
                }

                if (! filled($account->access_token)) {
                    $skippedAccounts++;
                    $this->warn("Cuenta ML #{$account->id} omitida: access_token vacío.");

                    continue;
                }

                $apiUser = $sync->makeApiUserForAccount($account);

                if (! $apiUser) {
                    $skippedAccounts++;
                    $this->warn("Cuenta ML #{$account->id} omitida: no se pudo construir el usuario API.");

                    continue;
                }

                $this->info("Cuenta ML #{$account->id} (meli_user_id={$account->meli_user_id}): refrescando ".count($shippingIds).' shipping_ids...');
                $touched = $sync->refreshShipmentsByShippingIds($apiUser, $shippingIds, (int) $account->id);
                $totalTouched += $touched;
                $processedAccounts++;
                $this->info("Cuenta ML #{$account->id}: filas meli_orders tocadas: {$touched}");
            } catch (\Throwable $exception) {
                $skippedAccounts++;
                $this->error("Error procesando cuenta ML #{$accountId}: ".$apiClient->sanitizeMessage($exception->getMessage()));
                Log::warning('AMS refresh ready_to_print account execution failed', [
                    'meli_account_id' => $accountId,
                    'shipping_count' => count($shippingIds),
                    'error' => $apiClient->sanitizeMessage($exception->getMessage()),
                ]);
            }
        }

        $this->info("Resumen: cuentas procesadas={$processedAccounts}, omitidas/fallidas={$skippedAccounts}, filas meli_orders tocadas={$totalTouched}");

        return self::SUCCESS;
    }
}
