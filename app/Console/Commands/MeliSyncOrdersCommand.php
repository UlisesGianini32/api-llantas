<?php

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliBusinessDayWindow;
use App\Services\MercadoLibre\MeliOrderSyncCheckpointStore;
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

    protected $description = 'Sincroniza órdenes de Mercado Libre con aislamiento por cuenta, continuidad ante truncamiento, zona comercial Hermosillo y telemetría operativa';

    public function handle(
        MeliOrderSyncService $service,
        MeliOrderSyncHealthStore $healthStore,
        MeliOrderSyncCheckpointStore $checkpointStore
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

            $isToday = (bool) $this->option('today') && ! $isRecovery && count($dates) === 1;
            $mode = $isRecovery ? 'recovery' : ($isToday ? 'today' : 'manual');
            $overlapMinutes = max(
                5,
                (int) ($this->option('overlap-minutes') ?: config('services.meli.orders_sync_overlap_minutes', 30))
            );
            $maxRequestsBudget = max(1, (int) config('services.meli.orders_sync_max_requests', 150));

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
                $accountHasPendingContinuation = false;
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
                    $oldestDate = end($dates) ?: MeliBusinessDayWindow::todayBusinessDate();
                    $newestDate = reset($dates) ?: MeliBusinessDayWindow::todayBusinessDate();
                    $checkpoint = $targetAccountId > 0 ? $checkpointStore->get($targetAccountId, 'recovery') : null;
                    $accountHttpBaseline = $service->getHttpRequestCount();
                    $maxSecondsBudget = max(15, (int) config('services.meli.orders_sync_max_seconds', 120));
                    $accountDeadline = $accountStartedAt + $maxSecondsBudget;
                    $stillFailedIds = [];

                    if ($checkpoint !== null && $checkpointStore->isInBackoff($checkpoint)) {
                        $accountHasPendingContinuation = true;
                        $accountError = 'Checkpoint de recuperación en backoff por estancamiento; progreso preservado.';
                        $this->warn("Cuenta #{$targetAccountId} · recovery en backoff hasta {$checkpoint['backoff_until']}.");
                    } else {
                        if ($checkpoint !== null && ! empty($checkpoint['failed_order_ids'])) {
                            $remainingBeforeRetry = max(0, $maxRequestsBudget - ($service->getHttpRequestCount() - $accountHttpBaseline));
                            $retryOutcome = $this->retryFailedOrderIds(
                                $service,
                                $apiUser,
                                $checkpoint['failed_order_ids'],
                                $remainingBeforeRetry,
                            );
                            $accountSaved += $retryOutcome['saved'];
                            $accountItems += $retryOutcome['items'];
                            $accountFailedOrders += count($retryOutcome['still_failed']);
                            $accountHttpRequests += $retryOutcome['http_requests'];
                            $stillFailedIds = $retryOutcome['still_failed'];
                        }

                        if ($checkpoint !== null) {
                            $windowFromUtc = CarbonImmutable::parse($checkpoint['window_from_utc'], 'UTC');
                            $windowToUtc = CarbonImmutable::parse($checkpoint['window_to_utc'], 'UTC');
                            $effectiveToUtc = CarbonImmutable::parse($checkpoint['resume_to_utc'], 'UTC');
                            $previousCycles = (int) ($checkpoint['cycles'] ?? 0);
                            $skipOrderIds = (array) ($checkpoint['processed_ids_at_cursor'] ?? []);
                            $previousOverflow = (int) ($checkpoint['failed_order_overflow_count'] ?? 0);
                        } else {
                            $fromWindow = MeliBusinessDayWindow::forBusinessDate($oldestDate);
                            $toWindow = MeliBusinessDayWindow::forBusinessDate($newestDate);
                            $windowFromUtc = $fromWindow['start_utc']->subMinutes($overlapMinutes);
                            $windowToUtc = CarbonImmutable::now('UTC')->min($toWindow['end_exclusive_utc']);
                            $effectiveToUtc = $windowToUtc;
                            $previousCycles = 0;
                            $skipOrderIds = [];
                            $previousOverflow = 0;
                        }

                        $remainingBudget = max(0, $maxRequestsBudget - ($service->getHttpRequestCount() - $accountHttpBaseline));
                        $remainingSeconds = max(1, (int) floor($accountDeadline - microtime(true)));

                        if ($remainingBudget <= 0) {
                            $accountTruncated = true;
                            $accountHasPendingContinuation = true;
                            if ($targetAccountId > 0) {
                                $checkpointStore->savePending(
                                    accountId: $targetAccountId,
                                    mode: 'recovery',
                                    businessDate: $newestDate,
                                    windowFromUtc: $windowFromUtc->toIso8601String(),
                                    windowToUtc: $windowToUtc->toIso8601String(),
                                    resumeToUtc: $effectiveToUtc->toIso8601String(),
                                    failedOrderIds: $stillFailedIds,
                                    previousCycles: $previousCycles,
                                    processedIdsAtCursor: $skipOrderIds,
                                    previousOverflowCount: $previousOverflow,
                                );
                            }
                        } else {
                            try {
                                $result = $service->syncRecentChanges(
                                    $apiUser,
                                    $windowFromUtc,
                                    $effectiveToUtc,
                                    [
                                        'max_requests' => $remainingBudget,
                                        'max_seconds' => $remainingSeconds,
                                        'skip_order_ids' => $skipOrderIds,
                                    ]
                                );
                                $windowSucceeded++;
                                $lastSellerId = $result['seller_id'];
                                $accountFound += (int) ($result['found'] ?? 0);
                                $accountSaved += (int) ($result['saved'] ?? $result['orders'] ?? 0);
                                $accountSkipped += (int) ($result['skipped'] ?? 0);
                                $accountItems += (int) ($result['items'] ?? 0);
                                $accountFailedOrders += (int) ($result['failed'] ?? 0);
                                $accountHttpRequests = $service->getHttpRequestCount() - $accountHttpBaseline;
                                $isResultTruncated = (bool) ($result['truncated'] ?? false);
                                $accountTruncated = $accountTruncated || $isResultTruncated;
                                $combinedFailedIds = array_values(array_unique(array_merge(
                                    $stillFailedIds,
                                    (array) ($result['failed_order_ids'] ?? [])
                                )));

                                if ($targetAccountId > 0) {
                                    if ($isResultTruncated || $combinedFailedIds !== []) {
                                        $lastTs = ! empty($result['last_processed_timestamp_utc'])
                                            ? CarbonImmutable::parse((string) $result['last_processed_timestamp_utc'], 'UTC')
                                            : null;
                                        $resumeAnchor = $lastTs !== null
                                            ? $lastTs->addSecond()->min($effectiveToUtc)
                                            : $effectiveToUtc;
                                        $mergedCursorIds = ($lastTs !== null && $lastTs->addSecond()->toIso8601String() === $effectiveToUtc->toIso8601String())
                                            ? array_values(array_unique(array_merge($skipOrderIds, (array) ($result['processed_ids_at_cursor'] ?? []))))
                                            : (array) ($result['processed_ids_at_cursor'] ?? []);

                                        $checkpointStore->savePending(
                                            accountId: $targetAccountId,
                                            mode: 'recovery',
                                            businessDate: $newestDate,
                                            windowFromUtc: $windowFromUtc->toIso8601String(),
                                            windowToUtc: $windowToUtc->toIso8601String(),
                                            resumeToUtc: $resumeAnchor->toIso8601String(),
                                            failedOrderIds: $combinedFailedIds,
                                            previousCycles: $previousCycles,
                                            processedIdsAtCursor: $mergedCursorIds,
                                            previousOverflowCount: $previousOverflow,
                                        );
                                        $accountHasPendingContinuation = $checkpointStore->hasPending($targetAccountId, 'recovery');
                                    } else {
                                        $checkpointStore->clear($targetAccountId, 'recovery');
                                    }
                                }

                                $this->line(sprintf(
                                    'Cuenta %d · recovery (%s): %d encontradas, %d guardadas, %d omitidas, %d items, %d errores%s.',
                                    $result['meli_account_id'],
                                    $checkpoint !== null ? 'continuación' : count($dates).' días + '.$overlapMinutes.' min',
                                    $result['found'] ?? 0,
                                    $result['saved'] ?? $result['orders'] ?? 0,
                                    $result['skipped'] ?? 0,
                                    $result['items'] ?? 0,
                                    $result['failed'] ?? 0,
                                    $accountHasPendingContinuation ? ' [pendiente continuación]' : ''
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
                        }
                    }
                } elseif ($isToday) {
                    $syncDate = $dates[0];
                    $dayWindow = MeliBusinessDayWindow::forBusinessDate($syncDate);
                    $checkpoint = $targetAccountId > 0 ? $checkpointStore->get($targetAccountId, 'today') : null;
                    if ($checkpoint !== null && ($checkpoint['business_date'] ?? '') !== $syncDate) {
                        // P1-02: Al cambiar el día comercial, promover el progreso pendiente hacia `recovery` en lugar de descartarlo.
                        $checkpointStore->promoteTodayToRecovery($targetAccountId);
                        $checkpoint = null;
                    }

                    $accountHttpBaseline = $service->getHttpRequestCount();
                    $maxSecondsBudget = max(15, (int) config('services.meli.orders_sync_max_seconds', 120));
                    $accountDeadline = $accountStartedAt + $maxSecondsBudget;
                    $stillFailedIds = [];

                    if ($checkpoint !== null && ! empty($checkpoint['failed_order_ids'])) {
                        $remainingBeforeRetry = max(0, $maxRequestsBudget - ($service->getHttpRequestCount() - $accountHttpBaseline));
                        $retryOutcome = $this->retryFailedOrderIds(
                            $service,
                            $apiUser,
                            $checkpoint['failed_order_ids'],
                            $remainingBeforeRetry,
                        );
                        $accountSaved += $retryOutcome['saved'];
                        $accountItems += $retryOutcome['items'];
                        $accountFailedOrders += count($retryOutcome['still_failed']);
                        $accountHttpRequests = $service->getHttpRequestCount() - $accountHttpBaseline;
                        $stillFailedIds = $retryOutcome['still_failed'];
                    }

                    try {
                        if ($checkpoint !== null) {
                            $nowUtc = CarbonImmutable::now('UTC')->min($dayWindow['end_exclusive_utc']);
                            $headFromUtc = CarbonImmutable::parse($checkpoint['window_to_utc'], 'UTC')
                                ->subMinutes(2)
                                ->max($dayWindow['start_utc']);

                            $headTruncated = false;
                            $combinedFailedIds = $stillFailedIds;

                            // 1) Sincronizar ventas nuevas del frente del día respetando presupuesto unificado.
                            $remainingBudget = max(0, $maxRequestsBudget - ($service->getHttpRequestCount() - $accountHttpBaseline));
                            $remainingSeconds = max(1, (int) floor($accountDeadline - microtime(true)));
                            if ($nowUtc->greaterThan($headFromUtc) && $remainingBudget > 0) {
                                $headResult = $service->syncCreatedWindow(
                                    $apiUser,
                                    $headFromUtc,
                                    $nowUtc,
                                    $syncDate,
                                    [
                                        'max_requests' => $remainingBudget,
                                        'max_seconds' => $remainingSeconds,
                                    ]
                                );
                                $windowSucceeded++;
                                $lastSellerId = $headResult['seller_id'];
                                $accountFound += (int) ($headResult['found'] ?? 0);
                                $accountSaved += (int) ($headResult['saved'] ?? $headResult['orders'] ?? 0);
                                $accountSkipped += (int) ($headResult['skipped'] ?? 0);
                                $accountItems += (int) ($headResult['items'] ?? 0);
                                $accountFailedOrders += (int) ($headResult['failed'] ?? 0);
                                $accountHttpRequests = $service->getHttpRequestCount() - $accountHttpBaseline;
                                $headTruncated = (bool) ($headResult['truncated'] ?? false);
                                $combinedFailedIds = array_values(array_unique(array_merge(
                                    $combinedFailedIds,
                                    (array) ($headResult['failed_order_ids'] ?? [])
                                )));
                            }

                            // 2) Continuar el segmento pendiente anterior con el presupuesto restante (salvo backoff activo).
                            $tailFromUtc = CarbonImmutable::parse($checkpoint['window_from_utc'], 'UTC');
                            $tailToUtc = CarbonImmutable::parse($checkpoint['resume_to_utc'], 'UTC');
                            $skipOrderIds = (array) ($checkpoint['processed_ids_at_cursor'] ?? []);
                            $previousOverflow = (int) ($checkpoint['failed_order_overflow_count'] ?? 0);
                            $tailTruncated = true;
                            $tailLastTs = null;
                            $tailCursorIds = $skipOrderIds;

                            $remainingBudget = max(0, $maxRequestsBudget - ($service->getHttpRequestCount() - $accountHttpBaseline));
                            $remainingSeconds = max(1, (int) floor($accountDeadline - microtime(true)));

                            if (! $checkpointStore->isInBackoff($checkpoint) && $remainingBudget > 0) {
                                $tailResult = $service->syncCreatedWindow(
                                    $apiUser,
                                    $tailFromUtc,
                                    $tailToUtc,
                                    $syncDate,
                                    [
                                        'max_requests' => $remainingBudget,
                                        'max_seconds' => $remainingSeconds,
                                        'skip_order_ids' => $skipOrderIds,
                                    ]
                                );
                                $windowSucceeded++;
                                $lastSellerId = $tailResult['seller_id'];
                                $accountFound += (int) ($tailResult['found'] ?? 0);
                                $accountSaved += (int) ($tailResult['saved'] ?? $tailResult['orders'] ?? 0);
                                $accountSkipped += (int) ($tailResult['skipped'] ?? 0);
                                $accountItems += (int) ($tailResult['items'] ?? 0);
                                $accountFailedOrders += (int) ($tailResult['failed'] ?? 0);
                                $accountHttpRequests = $service->getHttpRequestCount() - $accountHttpBaseline;
                                $tailTruncated = (bool) ($tailResult['truncated'] ?? false);
                                $tailLastTs = $tailResult['last_processed_timestamp_utc'] ?? null;
                                $tailCursorIds = (array) ($tailResult['processed_ids_at_cursor'] ?? []);
                                $combinedFailedIds = array_values(array_unique(array_merge(
                                    $combinedFailedIds,
                                    (array) ($tailResult['failed_order_ids'] ?? [])
                                )));
                            }

                            $accountTruncated = $headTruncated || $tailTruncated;

                            if ($targetAccountId > 0) {
                                if ($accountTruncated || $combinedFailedIds !== []) {
                                    $nextResumeTo = ! empty($tailLastTs)
                                        ? CarbonImmutable::parse((string) $tailLastTs, 'UTC')->addSecond()->min($tailToUtc)
                                        : $tailToUtc;
                                    $mergedCursorIds = ($nextResumeTo->toIso8601String() === $tailToUtc->toIso8601String())
                                        ? array_values(array_unique(array_merge($skipOrderIds, $tailCursorIds)))
                                        : $tailCursorIds;

                                    $checkpointStore->savePending(
                                        accountId: $targetAccountId,
                                        mode: 'today',
                                        businessDate: $syncDate,
                                        windowFromUtc: $dayWindow['start_utc']->toIso8601String(),
                                        windowToUtc: $nowUtc->toIso8601String(),
                                        resumeToUtc: $nextResumeTo->toIso8601String(),
                                        failedOrderIds: $combinedFailedIds,
                                        previousCycles: (int) ($checkpoint['cycles'] ?? 0),
                                        processedIdsAtCursor: $mergedCursorIds,
                                        previousOverflowCount: $previousOverflow,
                                    );
                                    $accountHasPendingContinuation = $checkpointStore->hasPending($targetAccountId, 'today');
                                } else {
                                    $checkpointStore->clear($targetAccountId, 'today');
                                }
                            }
                        } else {
                            $nowUtc = CarbonImmutable::now('UTC')->min($dayWindow['end_exclusive_utc']);
                            $remainingBudget = max(1, $maxRequestsBudget - ($service->getHttpRequestCount() - $accountHttpBaseline));
                            $result = $service->syncDay($apiUser, $syncDate, [
                                'max_requests' => $remainingBudget,
                                'max_seconds' => $maxSecondsBudget,
                            ]);
                            $windowSucceeded++;
                            $lastSellerId = $result['seller_id'];
                            $accountFound += (int) ($result['found'] ?? 0);
                            $accountSaved += (int) ($result['saved'] ?? $result['orders'] ?? 0);
                            $accountSkipped += (int) ($result['skipped'] ?? 0);
                            $accountItems += (int) ($result['items'] ?? 0);
                            $accountFailedOrders += (int) ($result['failed'] ?? 0);
                            $accountHttpRequests = $service->getHttpRequestCount() - $accountHttpBaseline;
                            $isResultTruncated = (bool) ($result['truncated'] ?? false);
                            $accountTruncated = $accountTruncated || $isResultTruncated;
                            $combinedFailedIds = array_values(array_unique((array) ($result['failed_order_ids'] ?? [])));

                            if ($targetAccountId > 0 && ($isResultTruncated || $combinedFailedIds !== [])) {
                                $nextResumeTo = ! empty($result['last_processed_timestamp_utc'])
                                    ? CarbonImmutable::parse((string) $result['last_processed_timestamp_utc'], 'UTC')
                                        ->addSecond()
                                        ->min($dayWindow['end_exclusive_utc'])
                                    : $nowUtc;

                                $checkpointStore->savePending(
                                    accountId: $targetAccountId,
                                    mode: 'today',
                                    businessDate: $syncDate,
                                    windowFromUtc: $dayWindow['start_utc']->toIso8601String(),
                                    windowToUtc: $nowUtc->toIso8601String(),
                                    resumeToUtc: $nextResumeTo->toIso8601String(),
                                    failedOrderIds: $combinedFailedIds,
                                    previousCycles: 0,
                                    processedIdsAtCursor: (array) ($result['processed_ids_at_cursor'] ?? []),
                                );
                                $accountHasPendingContinuation = $checkpointStore->hasPending($targetAccountId, 'today');
                            }
                        }

                        $this->line(sprintf(
                            'Cuenta %d · %s: %d encontradas, %d guardadas, %d omitidas, %d items, %d errores%s.',
                            $targetAccountId,
                            $syncDate,
                            $accountFound,
                            $accountSaved,
                            $accountSkipped,
                            $accountItems,
                            $accountFailedOrders,
                            $accountHasPendingContinuation ? ' [pendiente continuación]' : ''
                        ));
                    } catch (\Throwable $exception) {
                        $windowFailed++;
                        $accountError = $healthStore->sanitize($exception->getMessage());
                        $this->error("Cuenta #{$targetAccountId} · {$syncDate} falló: {$accountError}");
                        Log::channel('meli_orders')->error('meli:sync-orders fallo aislado en --today', [
                            'run_id' => $runId,
                            'meli_account_id' => $targetAccountId,
                            'meli_user_id' => $targetSellerId,
                            'date' => $syncDate,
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

                if ($windowSucceeded > 0 && $windowFailed === 0 && $accountFailedOrders === 0 && ! $accountTruncated && ! $accountHasPendingContinuation) {
                    $accountStatus = MeliOrderSyncHealthStore::STATUS_SUCCESS;
                    $accountsSuccess++;
                } elseif ($windowSucceeded > 0) {
                    $accountStatus = MeliOrderSyncHealthStore::STATUS_PARTIAL;
                    $accountsPartial++;
                    if ($accountError === null && $accountFailedOrders > 0) {
                        $accountError = "{$accountFailedOrders} orden(es) con error aislado.";
                    } elseif ($accountError === null && ($accountTruncated || $accountHasPendingContinuation)) {
                        $accountError = 'Paginación o presupuesto truncado; continuación pendiente en siguiente ciclo.';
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
                        'pending_continuation' => $accountHasPendingContinuation,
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
                    'pending_continuation' => $accountHasPendingContinuation,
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
     * Reintenta de forma acotada los `order_id` fallidos en la ejecución anterior sin superar el presupuesto HTTP.
     *
     * @param  list<string>  $orderIds
     * @return array{saved: int, items: int, http_requests: int, still_failed: list<string>}
     */
    private function retryFailedOrderIds(
        MeliOrderSyncService $service,
        User $apiUser,
        array $orderIds,
        int $maxBudget
    ): array {
        $saved = 0;
        $items = 0;
        $stillFailed = [];
        $baseline = $service->getHttpRequestCount();

        foreach ($orderIds as $orderId) {
            if (($service->getHttpRequestCount() - $baseline) >= max(2, (int) floor($maxBudget * 0.25))) {
                $stillFailed[] = $orderId;

                continue;
            }

            try {
                $res = $service->syncOrderById($apiUser, $orderId);
                $saved++;
                $items += (int) ($res['items'] ?? 0);
            } catch (\Throwable) {
                $stillFailed[] = $orderId;
            }
        }

        return [
            'saved' => $saved,
            'items' => $items,
            'http_requests' => $service->getHttpRequestCount() - $baseline,
            'still_failed' => $stillFailed,
        ];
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
