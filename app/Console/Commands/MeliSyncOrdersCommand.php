<?php

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliBusinessDayWindow;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MeliSyncOrdersCommand extends Command
{
    public const RUN_LOCK_KEY = 'meli:orders-sync:run';

    protected $signature = 'meli:sync-orders
                            {--user_id= : ID del usuario}
                            {--email= : Email del usuario}
                            {--account_id= : ID de una cuenta Mercado Libre}
                            {--all-accounts : Sincroniza todas las cuentas registradas}
                            {--date= : Fecha comercial YYYY-MM-DD (America/Hermosillo)}
                            {--from= : Fecha comercial inicial YYYY-MM-DD (America/Hermosillo)}
                            {--to= : Fecha comercial final YYYY-MM-DD (America/Hermosillo)}
                            {--days= : Cantidad de días comerciales hacia atrás, incluyendo hoy}
                            {--today : Sincroniza hoy (zona America/Hermosillo)}
                            {--recovery : Reconciliación incremental de cambios recientes (ayer + hoy con solapamiento)}
                            {--overlap-minutes= : Minutos de solapamiento adicionales para --recovery}
                            {--no-lock : Omite el lock exclusivo (solo uso diagnóstico)}';

    protected $description = 'Sincroniza órdenes de Mercado Libre con aislamiento por cuenta, zona comercial Hermosillo y telemetría operativa';

    public function handle(
        MeliOrderSyncService $service,
        MeliOrderSyncHealthStore $healthStore
    ): int {
        $userId = $this->option('user_id');
        $email = $this->option('email');
        $accountId = $this->option('account_id');
        $allAccounts = (bool) $this->option('all-accounts');
        $isRecovery = (bool) $this->option('recovery');

        if ($allAccounts && ($accountId || $userId || $email)) {
            $this->error('--all-accounts no se combina con --account_id, --user_id o --email.');

            return self::FAILURE;
        }

        if ($accountId && ($userId || $email)) {
            $this->error('--account_id no se combina con --user_id o --email.');

            return self::FAILURE;
        }

        $lock = null;
        if (! (bool) $this->option('no-lock')) {
            $lockTtl = max(60, (int) config('services.meli.orders_sync_max_seconds', 120) + 60);
            $lock = Cache::lock(self::RUN_LOCK_KEY, $lockTtl);

            if (! $lock->get()) {
                $this->warn('Ya existe una ejecución activa de meli:sync-orders; se omite para evitar solapamiento.');
                Log::channel('meli_orders')->info('meli:sync-orders omitido por lock activo', [
                    'lock_key' => self::RUN_LOCK_KEY,
                    'mode' => $isRecovery ? 'recovery' : ($this->option('today') ? 'today' : 'manual'),
                ]);

                return self::SUCCESS;
            }
        }

        $runId = (string) Str::uuid();
        $runStartedAt = microtime(true);

        try {
            $targets = $this->resolveTargets($allAccounts, $accountId, $userId, $email);

            if ($targets->isEmpty()) {
                $this->error('No se encontraron cuentas. Usa --all-accounts, --account_id, --user_id o --email.');

                return self::FAILURE;
            }

            try {
                $dates = $this->resolveDatesToSync(
                    $this->option('date'),
                    $this->option('from'),
                    $this->option('to'),
                    $this->option('days'),
                    (bool) $this->option('today'),
                    $isRecovery,
                );
            } catch (\InvalidArgumentException $argumentException) {
                $this->error($argumentException->getMessage());

                return self::FAILURE;
            }

            $mode = $isRecovery ? 'recovery' : ((bool) $this->option('today') ? 'today' : 'manual');
            $overlapMinutes = max(
                5,
                (int) ($this->option('overlap-minutes') ?: config('services.meli.orders_sync_overlap_minutes', 30))
            );

            $totalFound = 0;
            $totalSaved = 0;
            $totalSkipped = 0;
            $totalItems = 0;
            $totalFailedOrders = 0;
            $totalHttpRequests = 0;
            $accountsSuccess = 0;
            $accountsPartial = 0;
            $accountsFailed = 0;
            $lastSellerId = null;

            foreach ($targets as $target) {
                /** @var MeliAccount|null $account */
                $account = $target['account'];
                /** @var User|null $apiUser */
                $apiUser = $target['api_user'];
                $targetAccountId = $account ? (int) $account->id : 0;
                $targetSellerId = $account ? (string) ($account->meli_user_id ?? '') : (string) ($apiUser?->meli_id ?? '');
                $targetNickname = $account ? (string) ($account->nickname ?? '') : null;

                $accountStartedAt = microtime(true);
                $accountFound = 0;
                $accountSaved = 0;
                $accountSkipped = 0;
                $accountItems = 0;
                $accountFailedOrders = 0;
                $accountHttpRequests = 0;
                $accountTruncated = false;
                $windowSucceeded = 0;
                $windowFailed = 0;
                $accountError = null;

                if (! $apiUser || (empty($apiUser->access_token) && empty($apiUser->refresh_token))) {
                    $accountsFailed++;
                    $accountError = 'La cuenta no tiene credenciales vigentes (access_token/refresh_token).';
                    $this->warn("Cuenta #{$targetAccountId} omitida: {$accountError}");

                    if ($targetAccountId > 0) {
                        $healthStore->recordAccountSync([
                            'meli_account_id' => $targetAccountId,
                            'meli_user_id' => $targetSellerId,
                            'nickname' => $targetNickname,
                            'status' => MeliOrderSyncHealthStore::STATUS_FAILED,
                            'mode' => $mode,
                            'duration_ms' => (int) round((microtime(true) - $accountStartedAt) * 1000),
                            'error' => $accountError,
                        ]);
                    }

                    Log::channel('meli_orders')->warning('meli:sync-orders cuenta omitida sin credenciales', [
                        'run_id' => $runId,
                        'meli_account_id' => $targetAccountId,
                        'meli_user_id' => $targetSellerId,
                        'mode' => $mode,
                    ]);

                    continue;
                }

                if ($isRecovery) {
                    $windowCount = count($dates);
                    $oldestDate = end($dates) ?: MeliBusinessDayWindow::todayBusinessDate();
                    $newestDate = reset($dates) ?: MeliBusinessDayWindow::todayBusinessDate();
                    $fromWindow = MeliBusinessDayWindow::forBusinessDate($oldestDate);
                    $toWindow = MeliBusinessDayWindow::forBusinessDate($newestDate);
                    $fromUtc = $fromWindow['start_utc']->subMinutes($overlapMinutes);
                    $toUtc = CarbonImmutable::now('UTC')->min($toWindow['end_exclusive_utc']);

                    try {
                        $result = $service->syncRecentChanges($apiUser, $fromUtc, $toUtc);
                        $windowSucceeded++;
                        $lastSellerId = $result['seller_id'];
                        $accountFound += (int) ($result['found'] ?? 0);
                        $accountSaved += (int) ($result['saved'] ?? $result['orders'] ?? 0);
                        $accountSkipped += (int) ($result['skipped'] ?? 0);
                        $accountItems += (int) ($result['items'] ?? 0);
                        $accountFailedOrders += (int) ($result['failed'] ?? 0);
                        $accountHttpRequests += (int) ($result['http_requests'] ?? 0);
                        $accountTruncated = $accountTruncated || (bool) ($result['truncated'] ?? false);

                        $this->line(sprintf(
                            'Cuenta %d · recovery (%d días + %d min): %d encontradas, %d guardadas, %d omitidas, %d items, %d errores.',
                            $result['meli_account_id'],
                            $windowCount,
                            $overlapMinutes,
                            $result['found'] ?? 0,
                            $result['saved'] ?? $result['orders'] ?? 0,
                            $result['skipped'] ?? 0,
                            $result['items'] ?? 0,
                            $result['failed'] ?? 0,
                        ));
                    } catch (\Throwable $exception) {
                        $windowFailed++;
                        $accountError = $healthStore->sanitize($exception->getMessage());
                        $this->error("Cuenta #{$targetAccountId} · recovery falló: {$accountError}");
                        Log::channel('meli_orders')->error('meli:sync-orders fallo aislado en recovery', [
                            'run_id' => $runId,
                            'meli_account_id' => $targetAccountId,
                            'meli_user_id' => $targetSellerId,
                            'mode' => $mode,
                            'error' => $accountError,
                        ]);
                    }
                } else {
                    foreach ($dates as $syncDate) {
                        try {
                            $result = $service->syncDay($apiUser, $syncDate);
                            $windowSucceeded++;
                            $lastSellerId = $result['seller_id'];
                            $accountFound += (int) ($result['found'] ?? 0);
                            $accountSaved += (int) ($result['saved'] ?? $result['orders'] ?? 0);
                            $accountSkipped += (int) ($result['skipped'] ?? 0);
                            $accountItems += (int) ($result['items'] ?? 0);
                            $accountFailedOrders += (int) ($result['failed'] ?? 0);
                            $accountHttpRequests += (int) ($result['http_requests'] ?? 0);
                            $accountTruncated = $accountTruncated || (bool) ($result['truncated'] ?? false);

                            $this->line(sprintf(
                                'Cuenta %d · %s: %d encontradas, %d guardadas, %d omitidas, %d items, %d errores.',
                                $result['meli_account_id'],
                                $result['date'],
                                $result['found'] ?? 0,
                                $result['saved'] ?? $result['orders'] ?? 0,
                                $result['skipped'] ?? 0,
                                $result['items'] ?? 0,
                                $result['failed'] ?? 0,
                            ));
                        } catch (\Throwable $exception) {
                            $windowFailed++;
                            $accountError = $healthStore->sanitize($exception->getMessage());
                            $this->error("Cuenta #{$targetAccountId} · {$syncDate} falló: {$accountError}");
                            Log::channel('meli_orders')->error('meli:sync-orders fallo aislado por cuenta/fecha', [
                                'run_id' => $runId,
                                'meli_account_id' => $targetAccountId,
                                'meli_user_id' => $targetSellerId,
                                'date' => $syncDate,
                                'mode' => $mode,
                                'error' => $accountError,
                            ]);
                        }
                    }
                }

                $accountDurationMs = (int) round((microtime(true) - $accountStartedAt) * 1000);

                if ($windowSucceeded > 0 && $windowFailed === 0 && $accountFailedOrders === 0 && ! $accountTruncated) {
                    $accountStatus = MeliOrderSyncHealthStore::STATUS_SUCCESS;
                    $accountsSuccess++;
                } elseif ($windowSucceeded > 0) {
                    $accountStatus = MeliOrderSyncHealthStore::STATUS_PARTIAL;
                    $accountsPartial++;
                    if ($accountError === null && $accountFailedOrders > 0) {
                        $accountError = "{$accountFailedOrders} orden(es) con error aislado.";
                    } elseif ($accountError === null && $accountTruncated) {
                        $accountError = 'Paginación o presupuesto truncado en esta ejecución.';
                    }
                } else {
                    $accountStatus = MeliOrderSyncHealthStore::STATUS_FAILED;
                    $accountsFailed++;
                }

                if ($targetAccountId > 0) {
                    $healthStore->recordAccountSync([
                        'meli_account_id' => $targetAccountId,
                        'meli_user_id' => $targetSellerId,
                        'nickname' => $targetNickname,
                        'status' => $accountStatus,
                        'mode' => $mode,
                        'orders_found' => $accountFound,
                        'orders_saved' => $accountSaved,
                        'orders_skipped' => $accountSkipped,
                        'orders_failed' => $accountFailedOrders,
                        'items_saved' => $accountItems,
                        'http_requests' => $accountHttpRequests,
                        'duration_ms' => $accountDurationMs,
                        'error' => $accountError,
                    ]);
                }

                Log::channel('meli_orders')->info('meli:sync-orders resultado por cuenta', [
                    'run_id' => $runId,
                    'meli_account_id' => $targetAccountId,
                    'meli_user_id' => $targetSellerId,
                    'mode' => $mode,
                    'status' => $accountStatus,
                    'found' => $accountFound,
                    'saved' => $accountSaved,
                    'skipped' => $accountSkipped,
                    'items' => $accountItems,
                    'failed' => $accountFailedOrders,
                    'http_requests' => $accountHttpRequests,
                    'truncated' => $accountTruncated,
                    'duration_ms' => $accountDurationMs,
                ]);

                $totalFound += $accountFound;
                $totalSaved += $accountSaved;
                $totalSkipped += $accountSkipped;
                $totalItems += $accountItems;
                $totalFailedOrders += $accountFailedOrders;
                $totalHttpRequests += $accountHttpRequests;
            }

            $runDurationMs = (int) round((microtime(true) - $runStartedAt) * 1000);
            $overallStatus = match (true) {
                $accountsFailed === 0 && $accountsPartial === 0 => MeliOrderSyncHealthStore::STATUS_SUCCESS,
                $accountsSuccess > 0 || $accountsPartial > 0 => MeliOrderSyncHealthStore::STATUS_PARTIAL,
                default => MeliOrderSyncHealthStore::STATUS_FAILED,
            };

            Log::channel('meli_orders')->info('meli:sync-orders resumen de corrida', [
                'run_id' => $runId,
                'mode' => $mode,
                'status' => $overallStatus,
                'accounts_total' => $targets->count(),
                'accounts_success' => $accountsSuccess,
                'accounts_partial' => $accountsPartial,
                'accounts_failed' => $accountsFailed,
                'found' => $totalFound,
                'saved' => $totalSaved,
                'skipped' => $totalSkipped,
                'items' => $totalItems,
                'failed_orders' => $totalFailedOrders,
                'http_requests' => $totalHttpRequests,
                'duration_ms' => $runDurationMs,
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ]);

            $this->info('Sincronización finalizada. Estado: '.$overallStatus);
            $this->line('Cuentas procesadas: '.$targets->count()." (ok={$accountsSuccess}, parcial={$accountsPartial}, fallo={$accountsFailed})");
            $this->line('Fechas comerciales (America/Hermosillo): '.implode(', ', $dates));
            $this->line('Último seller ID: '.($lastSellerId ?? '—'));
            $this->line("Órdenes: encontradas={$totalFound}, guardadas={$totalSaved}, omitidas={$totalSkipped}, fallidas={$totalFailedOrders}");
            $this->line("Items guardados: {$totalItems} · HTTP requests: {$totalHttpRequests} · Duración: {$runDurationMs} ms");

            return $overallStatus === MeliOrderSyncHealthStore::STATUS_SUCCESS
                ? self::SUCCESS
                : self::FAILURE;
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // Best-effort release.
            }
        }
    }

    /**
     * @return Collection<int, array{account: ?MeliAccount, api_user: ?User}>
     */
    private function resolveTargets(bool $allAccounts, mixed $accountId, mixed $userId, mixed $email): Collection
    {
        if ($allAccounts || $accountId) {
            return MeliAccount::query()
                ->with('user')
                ->when($accountId, fn ($query) => $query->whereKey((int) $accountId))
                ->orderBy('id')
                ->get()
                ->filter(fn (MeliAccount $account): bool => $account->user !== null)
                ->map(fn (MeliAccount $account): array => [
                    'account' => $account,
                    'api_user' => $this->apiUser($account),
                ])
                ->values();
        }

        $user = $userId
            ? User::find($userId)
            : ($email ? User::where('email', $email)->first() : null);

        if (! $user) {
            return collect();
        }

        $account = MeliAccount::query()
            ->where('user_id', $user->id)
            ->when(filled($user->meli_id), fn ($query) => $query->where('meli_user_id', (string) $user->meli_id))
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        return collect([[
            'account' => $account,
            'api_user' => $account ? $this->apiUser($account) : $user,
        ]]);
    }

    /** @return list<string> */
    private function resolveDatesToSync(
        mixed $date,
        mixed $from,
        mixed $to,
        mixed $days,
        bool $today,
        bool $isRecovery
    ): array {
        if ($date && ($from || $to || $days)) {
            throw new \InvalidArgumentException('Usa sólo --date o un rango (--from/--to/--days), no ambos.');
        }

        $tz = MeliBusinessDayWindow::timezone();

        if ($days !== null && $days !== '') {
            $daysInt = (int) $days;
            if ($daysInt < 1) {
                throw new \InvalidArgumentException('--days debe ser mayor a 0.');
            }

            $end = CarbonImmutable::now($tz)->startOfDay();
            $start = $end->subDays($daysInt - 1);

            return $this->dateRangeDescending($start, $end);
        }

        if ($from || $to) {
            $start = CarbonImmutable::parse((string) ($from ?: $to), $tz)->startOfDay();
            $end = CarbonImmutable::parse((string) ($to ?: $from), $tz)->startOfDay();

            if ($start->greaterThan($end)) {
                throw new \InvalidArgumentException('--from no puede ser mayor que --to.');
            }

            return $this->dateRangeDescending($start, $end);
        }

        if ($isRecovery && ! $date && ! $today) {
            $end = CarbonImmutable::now($tz)->startOfDay();

            return $this->dateRangeDescending($end->subDay(), $end);
        }

        $singleDate = $date
            ? CarbonImmutable::parse((string) $date, $tz)->toDateString()
            : MeliBusinessDayWindow::todayBusinessDate();

        return [$singleDate];
    }

    /** @return list<string> */
    private function dateRangeDescending(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dates = [];
        for ($cursor = $end; $cursor->greaterThanOrEqualTo($start); $cursor = $cursor->subDay()) {
            $dates[] = $cursor->toDateString();
        }

        return $dates;
    }

    private function apiUser(MeliAccount $account): User
    {
        $owner = $account->user;
        /** @var User $user */
        $user = clone $owner;
        $user->forceFill([
            'meli_id' => $account->meli_user_id,
            'access_token' => $account->access_token,
            'refresh_token' => $account->refresh_token,
            'expires_at' => $account->expires_at,
            'official_store_id' => $account->official_store_id,
        ]);
        $user->setAttribute('id', $owner->id);
        $user->setAttribute('meli_account_id', (int) $account->id);
        $user->exists = true;

        return $user;
    }
}
