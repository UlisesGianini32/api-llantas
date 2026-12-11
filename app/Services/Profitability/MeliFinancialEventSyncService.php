<?php

namespace App\Services\Profitability;

use App\Models\FinancialSourceEvent;
use App\Models\FinancialSyncRun;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

class MeliFinancialEventSyncService
{
    public const MODE_BATCH = 'batch';

    public const MODE_INDIVIDUAL = 'individual';

    public const MODE_PERIOD = 'period';

    public const MAX_ML_BATCH_SIZE = 60;

    public const DEFAULT_BATCH_SIZE = 10;

    public const DEFAULT_PERIOD_LIMIT = 100;

    public const MAX_PERIOD_LIMIT = 1000;

    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliBillingNormalizer $normalizer,
        private readonly MeliOrderReconciliationCalculator $calculator,
        private readonly ?ProfitabilityService $profitabilityService = null,
    ) {}

    /**
     * Ejecuta sincronización controlada de eventos financieros ML en modo agrupado,
     * individual o por periodo contable, con detección de 429 encapsulado y checkpoints.
     *
     * @param  array{
     *   account?: int|null,
     *   order_id?: string|null,
     *   mode?: string|null,
     *   batch_size?: int|null,
     *   channel?: string|null,
     *   period?: string|null,
     *   from?: string|null,
     *   to?: string|null,
     *   reconciliation_status?: string|null,
     *   period_key?: string|null,
     *   document_types?: list<string>|null,
     *   period_limit?: int|null,
     *   resume_run_id?: int|null,
     *   skip_shipping_costs?: bool,
     *   days?: int,
     *   max?: int,
     *   delay_ms?: int,
     *   max_http_requests?: int|null,
     *   dry_run?: bool
     * }  $options
     * @return array<string, mixed>
     */
    public function sync(array $options = []): array
    {
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $hasLedgerTables = Schema::hasTable('financial_source_events')
            && Schema::hasTable('meli_order_financial_reconciliations')
            && Schema::hasTable('financial_sync_runs');

        $resumeRunId = isset($options['resume_run_id']) && $options['resume_run_id'] !== null && (int) $options['resume_run_id'] > 0
            ? (int) $options['resume_run_id']
            : null;

        $resumeCheckpoint = null;
        $resumeBaseOptions = [];
        $previousRun = null;

        if ($resumeRunId !== null) {
            if (! Schema::hasTable('financial_sync_runs')) {
                return $this->earlyErrorResult(
                    status: 'schema_missing',
                    mode: self::MODE_BATCH,
                    dryRun: $dryRun,
                    message: 'Las tablas del ledger financiero aún no existen.',
                    note: 'No es posible reanudar sin tabla financial_sync_runs.',
                );
            }

            $previousRun = FinancialSyncRun::query()->find($resumeRunId);
            if ($previousRun === null || ! is_array($previousRun->options)) {
                return $this->earlyErrorResult(
                    status: 'invalid_options',
                    mode: self::MODE_BATCH,
                    dryRun: $dryRun,
                    message: "No existe la corrida #{$resumeRunId} o no contiene opciones válidas para reanudar.",
                    note: "Corrida #{$resumeRunId} inexistente o sin metadatos.",
                );
            }

            $resumeBaseOptions = $previousRun->options;
            $resumeCheckpoint = is_array($resumeBaseOptions['checkpoint'] ?? null)
                ? $resumeBaseOptions['checkpoint']
                : null;
            $prevMode = (string) ($resumeBaseOptions['mode'] ?? self::MODE_BATCH);

            if ($previousRun->status === 'completed' || $resumeCheckpoint === null || ($resumeCheckpoint['completed'] ?? false) === true) {
                return $this->earlyErrorResult(
                    status: 'invalid_options',
                    mode: $prevMode,
                    dryRun: $dryRun,
                    message: "La corrida #{$resumeRunId} ya se encuentra completada o sin checkpoint reanudable.",
                    note: "Checkpoint de corrida #{$resumeRunId} completado o inexistente.",
                );
            }

            // Validar compatibilidad de opciones explícitas al reanudar (evitar ampliar alcance accidentalmente)
            $incompatibility = $this->validateResumeCompatibility($options, $resumeBaseOptions);
            if ($incompatibility !== null) {
                return $this->earlyErrorResult(
                    status: 'invalid_options',
                    mode: $prevMode,
                    dryRun: $dryRun,
                    message: $incompatibility,
                    note: $incompatibility,
                );
            }

            // Validar que el checkpoint realmente tenga trabajo pendiente
            if (! $this->checkpointHasPendingWork($prevMode, $resumeCheckpoint)) {
                return $this->earlyErrorResult(
                    status: 'invalid_options',
                    mode: $prevMode,
                    dryRun: $dryRun,
                    message: "El checkpoint de la corrida #{$resumeRunId} no tiene elementos pendientes por procesar.",
                    note: "Checkpoint vacío en corrida #{$resumeRunId}; se rechaza para evitar una selección nueva inesperada.",
                );
            }

            // Respetar Retry-After antes de emitir nuevas solicitudes
            $retryAfterUntilRaw = $resumeCheckpoint['retry_after_until'] ?? null;
            if (is_string($retryAfterUntilRaw) && trim($retryAfterUntilRaw) !== '') {
                $retryAfterUntil = $this->parseDate($retryAfterUntilRaw);
                if ($retryAfterUntil !== null && $retryAfterUntil->isFuture()) {
                    $remainingWait = max(1, (int) Carbon::now()->diffInSeconds($retryAfterUntil, false));
                    $res = $this->earlyErrorResult(
                        status: 'rate_limited',
                        mode: $prevMode,
                        dryRun: $dryRun,
                        message: "Retry-After activo para la corrida #{$resumeRunId}: espere {$remainingWait}s antes de reanudar.",
                        note: "Reanudación diferida por Retry-After vigente ({$remainingWait}s restantes).",
                        errorsCount: 0,
                    );
                    $res['retry_after_seconds'] = $remainingWait;
                    $res['checkpoint'] = $resumeCheckpoint;

                    return $res;
                }
            }
        }

        $accountId = $resumeRunId !== null
            ? (isset($resumeBaseOptions['account']) && $resumeBaseOptions['account'] !== null ? (int) $resumeBaseOptions['account'] : null)
            : (array_key_exists('account', $options) && $options['account'] !== null && $options['account'] !== '' ? (int) $options['account'] : null);
        $orderId = $resumeRunId !== null
            ? (isset($resumeBaseOptions['order_id']) && trim((string) $resumeBaseOptions['order_id']) !== '' ? trim((string) $resumeBaseOptions['order_id']) : null)
            : (isset($options['order_id']) && trim((string) $options['order_id']) !== '' ? trim((string) $options['order_id']) : null);
        $periodKey = $resumeRunId !== null
            ? (isset($resumeBaseOptions['period_key']) && trim((string) $resumeBaseOptions['period_key']) !== '' ? trim((string) $resumeBaseOptions['period_key']) : null)
            : (isset($options['period_key']) && trim((string) $options['period_key']) !== '' ? trim((string) $options['period_key']) : null);

        $rawMode = strtolower(trim((string) ($resumeRunId !== null ? ($resumeBaseOptions['mode'] ?? '') : ($options['mode'] ?? ''))));
        $mode = match (true) {
            $rawMode === self::MODE_PERIOD || $periodKey !== null => self::MODE_PERIOD,
            $rawMode === self::MODE_INDIVIDUAL || $orderId !== null => self::MODE_INDIVIDUAL,
            default => self::MODE_BATCH,
        };

        $batchSizeSource = $resumeRunId !== null
            ? ($resumeBaseOptions['batch_size'] ?? self::DEFAULT_BATCH_SIZE)
            : ($options['batch_size'] ?? self::DEFAULT_BATCH_SIZE);
        $batchSize = $mode === self::MODE_INDIVIDUAL
            ? 1
            : max(1, min(self::MAX_ML_BATCH_SIZE, (int) $batchSizeSource));

        $channel = strtolower(trim((string) ($resumeRunId !== null ? ($resumeBaseOptions['channel'] ?? 'all') : ($options['channel'] ?? 'all'))));
        if (! in_array($channel, ['all', 'syscom', 'llantas'], true)) {
            $channel = 'all';
        }

        $period = $resumeRunId !== null
            ? (isset($resumeBaseOptions['period']) && trim((string) $resumeBaseOptions['period']) !== '' ? trim((string) $resumeBaseOptions['period']) : null)
            : (isset($options['period']) && trim((string) $options['period']) !== '' ? trim((string) $options['period']) : null);
        $from = $resumeRunId !== null
            ? (isset($resumeBaseOptions['from']) && trim((string) $resumeBaseOptions['from']) !== '' ? trim((string) $resumeBaseOptions['from']) : null)
            : (isset($options['from']) && trim((string) $options['from']) !== '' ? trim((string) $options['from']) : null);
        $to = $resumeRunId !== null
            ? (isset($resumeBaseOptions['to']) && trim((string) $resumeBaseOptions['to']) !== '' ? trim((string) $resumeBaseOptions['to']) : null)
            : (isset($options['to']) && trim((string) $options['to']) !== '' ? trim((string) $options['to']) : null);

        $reconciliationStatus = strtolower(trim((string) ($resumeRunId !== null ? ($resumeBaseOptions['reconciliation_status'] ?? 'all') : ($options['reconciliation_status'] ?? 'all'))));
        if (! in_array($reconciliationStatus, ['all', 'pending', 'partial', 'pending_or_partial'], true)) {
            $reconciliationStatus = 'all';
        }

        $documentTypesRaw = $resumeRunId !== null
            ? ($resumeBaseOptions['document_types'] ?? ['BILL', 'CREDIT_NOTE'])
            : ($options['document_types'] ?? ['BILL', 'CREDIT_NOTE']);
        $documentTypes = array_values(array_unique(array_filter(array_map(
            static fn ($v) => strtoupper(trim((string) $v)),
            is_array($documentTypesRaw) ? $documentTypesRaw : explode(',', (string) $documentTypesRaw),
        ), static fn (string $v) => in_array($v, ['BILL', 'CREDIT_NOTE'], true))));
        if ($documentTypes === []) {
            $documentTypes = ['BILL', 'CREDIT_NOTE'];
        }

        $periodLimit = max(1, min(self::MAX_PERIOD_LIMIT, (int) ($resumeRunId !== null ? ($resumeBaseOptions['period_limit'] ?? self::DEFAULT_PERIOD_LIMIT) : ($options['period_limit'] ?? self::DEFAULT_PERIOD_LIMIT))));
        $skipShippingCosts = (bool) ($resumeRunId !== null ? ($resumeBaseOptions['skip_shipping_costs'] ?? false) : ($options['skip_shipping_costs'] ?? false));
        $days = max(1, min(365, (int) ($resumeRunId !== null ? ($resumeBaseOptions['days'] ?? 30) : ($options['days'] ?? 30))));
        $maxOrders = max(1, min(500, (int) ($resumeRunId !== null ? ($resumeBaseOptions['max'] ?? 20) : ($options['max'] ?? 20))));
        // Al reanudar, permitir ajustar explícitamente delay_ms y max_http_requests si el operador los pasa
        $delayMs = max(0, min(15000, (int) (array_key_exists('delay_ms', $options) && $options['delay_ms'] !== null ? $options['delay_ms'] : ($resumeBaseOptions['delay_ms'] ?? 250))));
        $maxHttpRequests = array_key_exists('max_http_requests', $options) && $options['max_http_requests'] !== null
            ? max(1, min(600, (int) $options['max_http_requests']))
            : (isset($resumeBaseOptions['max_http_requests']) && $resumeBaseOptions['max_http_requests'] !== null
                ? max(1, min(600, (int) $resumeBaseOptions['max_http_requests']))
                : max(30, min(600, $maxOrders * 6)));

        if (! $dryRun && ! $hasLedgerTables) {
            return $this->earlyErrorResult(
                status: 'schema_missing',
                mode: $mode,
                dryRun: false,
                message: 'Las tablas del ledger financiero aún no existen. Ejecute las migraciones primero.',
                note: 'Tablas del ledger no migradas.',
            );
        }

        if ($mode === self::MODE_PERIOD && $periodKey === null) {
            return $this->earlyErrorResult(
                status: 'invalid_options',
                mode: $mode,
                dryRun: $dryRun,
                message: 'El modo period requiere --period-key (ej. 2026-11-01).',
                note: 'Falta period_key para sincronización por periodo.',
            );
        }

        // En dry-run NO adquirir Cache::lock para garantizar 0 escrituras en BD incluso con CACHE_STORE=database.
        // P0-04: TTL dinámico basado en presupuesto y pausas + exclusión mutua entre alcance global y cuenta individual.
        $acquiredLocks = [];
        if (! $dryRun) {
            $lockTtlSeconds = $this->calculateLockTtlSeconds($maxHttpRequests, $delayMs);
            $locks = $this->acquireSyncLocks($accountId, $lockTtlSeconds);
            if ($locks === null) {
                return $this->earlyErrorResult(
                    status: 'locked',
                    mode: $mode,
                    dryRun: false,
                    message: 'Ya existe una sincronización financiera en ejecución que se superpone con este alcance.',
                    note: 'Corrida bloqueada por exclusión concurrente (global/cuenta).',
                    errorsCount: 0,
                );
            }
            $acquiredLocks = $locks;
        }

        $startedAt = Carbon::now();
        $run = null;

        $runOptions = [
            'mode' => $mode,
            'account' => $accountId,
            'order_id' => $orderId,
            'batch_size' => $batchSize,
            'channel' => $channel,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'reconciliation_status' => $reconciliationStatus,
            'period_key' => $periodKey,
            'document_types' => $documentTypes,
            'period_limit' => $periodLimit,
            'resume_run_id' => $resumeRunId,
            'skip_shipping_costs' => $skipShippingCosts,
            'days' => $days,
            'max' => $maxOrders,
            'delay_ms' => $delayMs,
            'max_http_requests' => $maxHttpRequests,
            'checkpoint' => $resumeCheckpoint,
        ];

        $stats = [
            'status' => 'completed',
            'mode' => $mode,
            'dry_run' => $dryRun,
            'orders_selected' => 0,
            'orders_processed' => 0,
            'orders_excluded_ambiguous_tax' => 0,
            'events_created' => 0,
            'events_skipped_idempotent' => 0,
            'links_created' => 0,
            'http_requests_count' => 0,
            'http_206_count' => 0,
            'http_429_count' => 0,
            'retry_after_seconds' => null,
            'batches_requested' => 0,
            'period_pages_fetched' => 0,
            'shipping_costs_skipped' => 0,
            'unmatched_order_rows' => 0,
            'unattributed_rows' => 0,
            'errors_count' => 0,
            'notes' => [],
            'checkpoint' => $resumeCheckpoint,
            'run_id' => null,
        ];

        try {
            if (! $dryRun) {
                $run = FinancialSyncRun::query()->create([
                    'meli_account_id' => $accountId,
                    'status' => 'running',
                    'dry_run' => false,
                    'options' => $runOptions,
                    'started_at' => $startedAt,
                ]);
                $stats['run_id'] = $run->id;
            }

            $blockedAccounts = [];
            $budgetReached = false;
            $rateLimited = false;
            $checkpoint = $resumeCheckpoint ?? [];

            if ($mode === self::MODE_PERIOD) {
                $this->syncByPeriod(
                    accountId: $accountId,
                    periodKey: (string) $periodKey,
                    documentTypes: $documentTypes,
                    periodLimit: $periodLimit,
                    channel: $channel,
                    dryRun: $dryRun,
                    hasLedgerTables: $hasLedgerTables,
                    delayMs: $delayMs,
                    maxHttpRequests: $maxHttpRequests,
                    run: $run,
                    runOptions: $runOptions,
                    checkpoint: $checkpoint,
                    stats: $stats,
                    blockedAccounts: $blockedAccounts,
                    rateLimited: $rateLimited,
                    budgetReached: $budgetReached,
                );
            } else {
                $orders = $this->selectCandidateOrders(
                    accountId: $accountId,
                    orderId: $orderId,
                    channel: $channel,
                    period: $period,
                    from: $from,
                    to: $to,
                    days: $days,
                    reconciliationStatus: $reconciliationStatus,
                    maxOrders: $maxOrders,
                    resumeCheckpoint: $resumeCheckpoint,
                    isResume: $resumeRunId !== null,
                    hasLedgerTables: $hasLedgerTables,
                    stats: $stats,
                );

                $stats['orders_selected'] = $orders->count();

                $this->syncOrdersGroupedByAccount(
                    orders: $orders,
                    batchSize: $batchSize,
                    skipShippingCosts: $skipShippingCosts,
                    dryRun: $dryRun,
                    hasLedgerTables: $hasLedgerTables,
                    delayMs: $delayMs,
                    maxHttpRequests: $maxHttpRequests,
                    run: $run,
                    runOptions: $runOptions,
                    checkpoint: $checkpoint,
                    stats: $stats,
                    blockedAccounts: $blockedAccounts,
                    rateLimited: $rateLimited,
                    budgetReached: $budgetReached,
                );
            }

            if ($rateLimited) {
                $stats['status'] = 'rate_limited';
            } elseif ($budgetReached) {
                $stats['status'] = 'budget_reached';
            } elseif ($stats['errors_count'] > 0) {
                $stats['status'] = 'completed_with_errors';
            }

            if ($checkpoint !== []) {
                $checkpoint['status'] = $stats['status'];
                $checkpoint['retry_after_seconds'] = $stats['retry_after_seconds'];
                if ($rateLimited && $stats['retry_after_seconds'] !== null && (int) $stats['retry_after_seconds'] > 0) {
                    $checkpoint['retry_after_until'] = Carbon::now()->addSeconds((int) $stats['retry_after_seconds'])->toIso8601String();
                } else {
                    unset($checkpoint['retry_after_until']);
                }
                $checkpoint['updated_at'] = Carbon::now()->toIso8601String();
                $stats['checkpoint'] = $checkpoint;
                $runOptions['checkpoint'] = $checkpoint;
            }

            if ($run !== null) {
                $run->forceFill([
                    'status' => $stats['status'],
                    'options' => $runOptions,
                    'orders_selected' => $stats['orders_selected'],
                    'orders_processed' => $stats['orders_processed'],
                    'events_created' => $stats['events_created'],
                    'events_skipped_idempotent' => $stats['events_skipped_idempotent'],
                    'links_created' => $stats['links_created'],
                    'http_requests_count' => $stats['http_requests_count'],
                    'http_206_count' => $stats['http_206_count'],
                    'http_429_count' => $stats['http_429_count'],
                    'errors_count' => $stats['errors_count'],
                    'notes' => array_slice($stats['notes'], 0, 50),
                    'finished_at' => Carbon::now(),
                ])->save();
            }

            return $stats;
        } finally {
            $this->releaseSyncLocks($acquiredLocks);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function earlyErrorResult(
        string $status,
        string $mode,
        bool $dryRun,
        string $message,
        string $note,
        int $errorsCount = 1,
    ): array {
        return [
            'status' => $status,
            'mode' => $mode,
            'dry_run' => $dryRun,
            'message' => $message,
            'orders_selected' => 0,
            'orders_processed' => 0,
            'orders_excluded_ambiguous_tax' => 0,
            'events_created' => 0,
            'events_skipped_idempotent' => 0,
            'links_created' => 0,
            'http_requests_count' => 0,
            'http_206_count' => 0,
            'http_429_count' => 0,
            'retry_after_seconds' => null,
            'batches_requested' => 0,
            'period_pages_fetched' => 0,
            'shipping_costs_skipped' => 0,
            'unmatched_order_rows' => 0,
            'unattributed_rows' => 0,
            'errors_count' => $errorsCount,
            'notes' => [$note],
            'checkpoint' => null,
            'run_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $resumeBaseOptions
     */
    private function validateResumeCompatibility(array $options, array $resumeBaseOptions): ?string
    {
        if (array_key_exists('account', $options)) {
            $reqAcc = $options['account'] !== null && $options['account'] !== '' ? (int) $options['account'] : null;
            $baseAcc = isset($resumeBaseOptions['account']) && $resumeBaseOptions['account'] !== null ? (int) $resumeBaseOptions['account'] : null;
            if ($reqAcc !== $baseAcc) {
                return 'La opción --account no coincide con la corrida que se intenta reanudar.';
            }
        }

        if (array_key_exists('mode', $options) && trim((string) $options['mode']) !== '') {
            $reqMode = strtolower(trim((string) $options['mode']));
            $baseMode = strtolower(trim((string) ($resumeBaseOptions['mode'] ?? self::MODE_BATCH)));
            if ($reqMode !== $baseMode) {
                return "La opción --mode ({$reqMode}) es incompatible con la corrida original ({$baseMode}).";
            }
        }

        if (array_key_exists('channel', $options) && trim((string) $options['channel']) !== '') {
            $reqChannel = strtolower(trim((string) $options['channel']));
            $baseChannel = strtolower(trim((string) ($resumeBaseOptions['channel'] ?? 'all')));
            if ($reqChannel !== $baseChannel) {
                return "La opción --channel ({$reqChannel}) es incompatible con la corrida original ({$baseChannel}).";
            }
        }

        if (array_key_exists('period_key', $options) && trim((string) $options['period_key']) !== '') {
            $reqKey = trim((string) $options['period_key']);
            $baseKey = trim((string) ($resumeBaseOptions['period_key'] ?? ''));
            if ($reqKey !== $baseKey) {
                return "La opción --period-key ({$reqKey}) es incompatible con la corrida original ({$baseKey}).";
            }
        }

        if (array_key_exists('order_id', $options) && trim((string) $options['order_id']) !== '') {
            $reqOrder = trim((string) $options['order_id']);
            $baseOrder = trim((string) ($resumeBaseOptions['order_id'] ?? ''));
            if ($reqOrder !== $baseOrder) {
                return 'La opción --order-id es incompatible con la corrida que se intenta reanudar.';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     */
    private function checkpointHasPendingWork(string $mode, array $checkpoint): bool
    {
        if (($checkpoint['completed'] ?? false) === true) {
            return false;
        }

        if ($mode === self::MODE_PERIOD) {
            $cursors = is_array($checkpoint['cursors'] ?? null) ? $checkpoint['cursors'] : [];
            $pendingAccountDocs = is_array($checkpoint['pending_account_documents'] ?? null) ? $checkpoint['pending_account_documents'] : [];

            return $cursors !== [] || $pendingAccountDocs !== [];
        }

        $targets = is_array($checkpoint['remaining_order_targets'] ?? null) ? $checkpoint['remaining_order_targets'] : [];
        $legacyIds = is_array($checkpoint['remaining_order_ids'] ?? null) ? $checkpoint['remaining_order_ids'] : [];

        return $targets !== [] || $legacyIds !== [];
    }

    private function calculateLockTtlSeconds(int $maxHttpRequests, int $delayMs): int
    {
        $estimated = (int) ceil(($maxHttpRequests * (max(1000, $delayMs) / 1000)) + ($maxHttpRequests * 15) + 120);

        return max(600, min(3600, $estimated));
    }

    /**
     * Adquiere locks de exclusión mutua entre alcance global y cuenta individual (P0-04).
     *
     * @return list<\Illuminate\Contracts\Cache\Lock>|null
     */
    private function acquireSyncLocks(?int $accountId, int $ttlSeconds): ?array
    {
        $prefix = 'profitability:sync-financial-events:';
        $globalKey = $prefix.'global';
        $acquired = [];

        if ($accountId === null) {
            $globalLock = Cache::lock($globalKey, $ttlSeconds);
            if (! $globalLock->get()) {
                return null;
            }
            $acquired[] = $globalLock;

            $accountIds = Schema::hasTable('meli_accounts')
                ? MeliAccount::query()->orderBy('id')->pluck('id')->all()
                : [];

            foreach ($accountIds as $accId) {
                $accLock = Cache::lock($prefix."account:{$accId}", $ttlSeconds);
                if (! $accLock->get()) {
                    $this->releaseSyncLocks($acquired);

                    return null;
                }
                $acquired[] = $accLock;
            }

            return $acquired;
        }

        $accountLock = Cache::lock($prefix."account:{$accountId}", $ttlSeconds);
        if (! $accountLock->get()) {
            return null;
        }
        $acquired[] = $accountLock;

        // Verificar que no exista una corrida global activa
        $probeGlobalLock = Cache::lock($globalKey, 5);
        if (! $probeGlobalLock->get()) {
            $this->releaseSyncLocks($acquired);

            return null;
        }
        $probeGlobalLock->release();

        return $acquired;
    }

    /**
     * @param  list<\Illuminate\Contracts\Cache\Lock>  $locks
     */
    private function releaseSyncLocks(array $locks): void
    {
        foreach (array_reverse($locks) as $lock) {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Ignorar fallos de liberación al finalizar
            }
        }
    }

    private function resolveOrderChannel(MeliOrder $order): string
    {
        $service = $this->profitabilityService ?? app(ProfitabilityService::class);

        return $service->resolveOrderChannel($order);
    }

    /**
     * Devuelve el mapa de `meli_order_id` que poseen eventos fiscales históricos ambiguos
     * (`TAX_WITHHOLDING`/`TAX_REFUND` con `OTHER` o `unclassified`) no reemplazados (P0-03).
     *
     * @param  Collection<int, MeliOrder>  $orders
     * @return array<int, true>
     */
    private function findOrderIdsWithAmbiguousHistoricalTaxEvents(Collection $orders, bool $hasLedgerTables): array
    {
        if (! $hasLedgerTables || $orders->isEmpty()) {
            return [];
        }

        if ((bool) config('profitability.tax_repair_enabled', false)) {
            return [];
        }

        $ids = $orders->pluck('id')->filter()->values()->all();
        if ($ids === []) {
            return [];
        }

        $ambiguousIds = FinancialSourceEvent::query()
            ->whereIn('meli_order_id', $ids)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->whereIn('movement_type', ['TAX_WITHHOLDING', 'TAX_REFUND'])
            ->where('reconciliation_status', '!=', 'superseded_by_repair')
            ->where(static function (Builder $q): void {
                $q->where('movement_subtype', 'OTHER')
                    ->orWhere('event_category', 'unclassified')
                    ->orWhere('reconciliation_status', 'unclassified');
            })
            ->distinct()
            ->pluck('meli_order_id')
            ->all();

        $map = [];
        foreach ($ambiguousIds as $id) {
            $map[(int) $id] = true;
        }

        return $map;
    }

    /**
     * Selecciona órdenes candidatas aplicando clasificación real de canal (P0-01),
     * exclusión segura de eventos fiscales históricos ambiguos (P0-03),
     * o reanudación estricta por (account_id, order_id) desde checkpoint (P0-02).
     *
     * @param  array<string, mixed>|null  $resumeCheckpoint
     * @param  array<string, mixed>  $stats
     * @return Collection<int, MeliOrder>
     */
    private function selectCandidateOrders(
        ?int $accountId,
        ?string $orderId,
        string $channel,
        ?string $period,
        ?string $from,
        ?string $to,
        int $days,
        string $reconciliationStatus,
        int $maxOrders,
        ?array $resumeCheckpoint,
        bool $isResume,
        bool $hasLedgerTables,
        array &$stats,
    ): Collection {
        $ordersQuery = MeliOrder::query()
            ->with(['meliAccount', 'claims', 'items'])
            ->whereNotNull('meli_account_id')
            ->whereNotNull('order_id');

        if ($accountId !== null) {
            $ordersQuery->where('meli_account_id', $accountId);
        }

        if ($orderId !== null) {
            $ordersQuery->where('order_id', $orderId);
        } elseif ($isResume) {
            $targets = is_array($resumeCheckpoint['remaining_order_targets'] ?? null)
                ? $resumeCheckpoint['remaining_order_targets']
                : [];
            $legacyIds = is_array($resumeCheckpoint['remaining_order_ids'] ?? null)
                ? array_values(array_filter(array_map('strval', $resumeCheckpoint['remaining_order_ids']), static fn (string $id) => $id !== ''))
                : [];

            if ($targets !== []) {
                $ordersQuery->where(static function (Builder $sub) use ($targets): void {
                    foreach ($targets as $target) {
                        if (! is_array($target)) {
                            continue;
                        }
                        $tAcc = isset($target['account_id']) ? (int) $target['account_id'] : 0;
                        $tOrd = trim((string) ($target['order_id'] ?? ''));
                        if ($tAcc > 0 && $tOrd !== '') {
                            $sub->orWhere(static function (Builder $pair) use ($tAcc, $tOrd): void {
                                $pair->where('meli_account_id', $tAcc)->where('order_id', $tOrd);
                            });
                        }
                    }
                });
            } elseif ($legacyIds !== []) {
                $ordersQuery->whereIn('order_id', $legacyIds);
            } else {
                return collect();
            }
        } else {
            $this->applyDateRangeFilter($ordersQuery, $period, $from, $to, $days);
            $this->applyReconciliationStatusFilter($ordersQuery, $reconciliationStatus);
        }

        $selected = collect();
        $excludeAmbiguousTax = $orderId === null;

        $ordersQuery->orderByDesc('id')->chunk(200, function (Collection $chunk) use (
            &$selected,
            $channel,
            $maxOrders,
            $excludeAmbiguousTax,
            $hasLedgerTables,
            &$stats,
        ): bool {
            $ambiguousTaxMap = $excludeAmbiguousTax
                ? $this->findOrderIdsWithAmbiguousHistoricalTaxEvents($chunk, $hasLedgerTables)
                : [];

            foreach ($chunk as $order) {
                if ($channel !== 'all' && $this->resolveOrderChannel($order) !== $channel) {
                    continue;
                }

                if ($excludeAmbiguousTax && isset($ambiguousTaxMap[(int) $order->id])) {
                    $stats['orders_excluded_ambiguous_tax']++;

                    continue;
                }

                $selected->push($order);
                if ($selected->count() >= $maxOrders) {
                    return false;
                }
            }

            return true;
        });

        if ($stats['orders_excluded_ambiguous_tax'] > 0) {
            $stats['notes'][] = "Se excluyeron {$stats['orders_excluded_ambiguous_tax']} orden(es) con eventos fiscales históricos ambiguos (PROFITABILITY_TAX_REPAIR_ENABLED=false).";
        }

        return $selected;
    }

    /**
     * @param  Builder<MeliOrder>  $query
     */
    private function applyDateRangeFilter(Builder $query, ?string $period, ?string $from, ?string $to, int $days): void
    {
        if ($period !== null && preg_match('/^\d{4}-\d{2}$/', $period) === 1) {
            $start = Carbon::createFromFormat('Y-m', $period)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $query->whereBetween('created_at', [$start, $end]);

            return;
        }

        if ($from !== null || $to !== null) {
            if ($from !== null) {
                $parsedFrom = $this->parseDate($from);
                if ($parsedFrom !== null) {
                    $query->where('created_at', '>=', $parsedFrom->startOfDay());
                }
            }
            if ($to !== null) {
                $parsedTo = $this->parseDate($to);
                if ($parsedTo !== null) {
                    $query->where('created_at', '<=', $parsedTo->endOfDay());
                }
            }

            return;
        }

        $query->where('created_at', '>=', Carbon::now()->subDays($days));
    }

    /**
     * @param  Builder<MeliOrder>  $query
     */
    private function applyReconciliationStatusFilter(Builder $query, string $reconciliationStatus): void
    {
        if ($reconciliationStatus === 'all' || ! Schema::hasTable('meli_order_financial_reconciliations')) {
            return;
        }

        if ($reconciliationStatus === 'pending') {
            $query->where(static function (Builder $sub): void {
                $sub->whereDoesntHave('financialReconciliation')
                    ->orWhereHas('financialReconciliation', static function (Builder $rec): void {
                        $rec->whereIn('reconciliation_status', ['pending', 'unreconciled']);
                    });
            });
        } elseif ($reconciliationStatus === 'partial') {
            $query->whereHas('financialReconciliation', static function (Builder $rec): void {
                $rec->where('reconciliation_status', 'partial')
                    ->orWhere('has_incomplete_source_data', true);
            });
        } elseif ($reconciliationStatus === 'pending_or_partial') {
            $query->where(static function (Builder $sub): void {
                $sub->whereDoesntHave('financialReconciliation')
                    ->orWhereHas('financialReconciliation', static function (Builder $rec): void {
                        $rec->whereIn('reconciliation_status', ['pending', 'partial', 'unreconciled'])
                            ->orWhere('has_incomplete_source_data', true);
                    });
            });
        }
    }

    /**
     * Sincroniza órdenes agrupándolas estrictamente por cuenta ML en lotes de `batch_size` (1..60)
     * mediante `GET /billing/integration/group/ML/order/details?order_ids=...`.
     *
     * @param  Collection<int, MeliOrder>  $orders
     * @param  array<string, mixed>  $runOptions
     * @param  array<string, mixed>  $checkpoint
     * @param  array<string, mixed>  $stats
     * @param  array<int, bool>  $blockedAccounts
     */
    private function syncOrdersGroupedByAccount(
        Collection $orders,
        int $batchSize,
        bool $skipShippingCosts,
        bool $dryRun,
        bool $hasLedgerTables,
        int $delayMs,
        int $maxHttpRequests,
        ?FinancialSyncRun $run,
        array &$runOptions,
        array &$checkpoint,
        array &$stats,
        array &$blockedAccounts,
        bool &$rateLimited,
        bool &$budgetReached,
    ): void {
        $allTargets = $orders->map(static fn (MeliOrder $o): array => [
            'account_id' => (int) $o->meli_account_id,
            'order_id' => (string) $o->order_id,
        ])->values()->all();
        $processedTargetKeys = [];

        /** @var Collection<int, Collection<int, MeliOrder>> $ordersByAccount */
        $ordersByAccount = $orders->groupBy(static fn (MeliOrder $o): int => (int) $o->meli_account_id);

        foreach ($ordersByAccount as $accountOrders) {
            if ($rateLimited || $budgetReached) {
                break;
            }

            /** @var MeliOrder|null $firstOrder */
            $firstOrder = $accountOrders->first();
            $account = $firstOrder?->meliAccount;

            if (! $account instanceof MeliAccount) {
                foreach ($accountOrders as $missingAccOrder) {
                    $stats['errors_count']++;
                    $stats['notes'][] = "Orden {$missingAccOrder->order_id}: sin cuenta MeliAccount asociada.";
                }

                continue;
            }

            if (isset($blockedAccounts[$account->id])) {
                $stats['notes'][] = "Cuenta {$account->id}: omitida por error de autenticación previo.";

                continue;
            }

            if (! filled($account->access_token)) {
                $blockedAccounts[$account->id] = true;
                $stats['errors_count']++;
                $stats['notes'][] = "Cuenta {$account->id}: sin access_token configurado.";

                continue;
            }

            // En dry-run jamás renovar tokens OAuth ni escribir en BD.
            if (! $dryRun) {
                try {
                    $this->apiClient->ensureFreshAccessToken($account);
                } catch (\Throwable $e) {
                    $blockedAccounts[$account->id] = true;
                    $stats['errors_count']++;
                    $stats['notes'][] = "Cuenta {$account->id}: error al validar token ({$e->getMessage()}).";

                    continue;
                }
            }

            foreach ($accountOrders->chunk($batchSize) as $chunk) {
                if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                    break;
                }

                $chunkOrderIds = $chunk->map(static fn (MeliOrder $o): string => (string) $o->order_id)->values()->all();
                $observedAt = Carbon::now();
                $stats['batches_requested']++;

                // 1) GET /billing/integration/group/ML/order/details?order_ids=id1,id2,...
                $billingRes = $this->controlledGet(
                    account: $account,
                    path: '/billing/integration/group/ML/order/details',
                    query: ['order_ids' => implode(',', $chunkOrderIds)],
                    dryRun: $dryRun,
                    delayMs: $delayMs,
                    maxHttpRequests: $maxHttpRequests,
                    stats: $stats,
                    blockedAccounts: $blockedAccounts,
                    rateLimited: $rateLimited,
                    budgetReached: $budgetReached,
                );

                // Si hubo 429 (directo o encapsulado en 400) o presupuesto agotado, detener sin marcar el lote como procesado.
                if ($rateLimited || $budgetReached) {
                    break;
                }

                $groupedRows = [];
                $batchStatus = (int) $billingRes['status'];
                if ($batchStatus === 200 || $batchStatus === 206) {
                    $billingData = is_array($billingRes['json']) ? $billingRes['json'] : [];
                    $grouped = $this->normalizer->groupRowsByOrderId($billingData);
                    $groupedRows = $grouped['by_order'];
                    $stats['unattributed_rows'] += count($grouped['unattributed']);
                }

                foreach ($chunk as $order) {
                    if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                        break;
                    }

                    $orderIncomplete = false;
                    $orderMeta = [
                        'sync_mode' => $batchSize > 1 ? self::MODE_BATCH : self::MODE_INDIVIDUAL,
                        'batch_size' => count($chunkOrderIds),
                    ];
                    $plannedEvents = [];

                    if ($batchStatus === 200 || $batchStatus === 206) {
                        if ($batchStatus === 206) {
                            $orderIncomplete = true;
                            $orderMeta['billing_http_206'] = true;
                        }

                        $orderRows = $groupedRows[(string) $order->order_id] ?? [];
                        $existingTaxState = $this->loadExistingTaxRefundState($account->id, (string) $order->order_id);
                        $billingEvents = $orderRows !== []
                            ? $this->normalizer->normalizeOrderDetails(
                                account: $account,
                                order: $order,
                                responsePayload: ['results' => $orderRows],
                                observedAt: $observedAt,
                                existingTaxRefundState: $existingTaxState,
                            )
                            : [];

                        if ($billingEvents === []) {
                            $orderMeta['billing_empty'] = true;
                        }

                        foreach ($billingEvents as $ev) {
                            $plannedEvents[] = $ev;
                        }
                    } else {
                        $orderIncomplete = true;
                        $orderMeta['billing_http_status'] = $batchStatus;
                    }

                    // 2) GET /shipments/{shipping_id}/costs:
                    //    En modo agrupado (batch) o con --skip-shipping-costs, omitir cuando Billing ya entregó
                    //    evidencia autoritativa de envío de ida (CXD). En modo individual (--order-id) sin
                    //    --skip-shipping-costs, conservar consulta para auditoría y vínculo informativo↔CXD.
                    $shippingId = $this->resolveShippingId($order);
                    $hasAuthoritativeBillingShipping = $this->hasAuthoritativeBillingShipping(
                        accountId: $account->id,
                        orderId: (string) $order->order_id,
                        plannedEvents: $plannedEvents,
                        hasLedgerTables: $hasLedgerTables,
                    );
                    $shouldSkipShippingCosts = $skipShippingCosts
                        || ($batchSize > 1 && $hasAuthoritativeBillingShipping);

                    if ($shippingId !== null && $shouldSkipShippingCosts) {
                        $stats['shipping_costs_skipped']++;
                        $orderMeta['shipping_costs_skipped_reason'] = $hasAuthoritativeBillingShipping
                            ? 'authoritative_billing_cxd_present'
                            : 'skip_option';
                    } elseif ($shippingId !== null && ! $rateLimited && ! $budgetReached && ! isset($blockedAccounts[$account->id])) {
                        $shipRes = $this->controlledGet(
                            account: $account,
                            path: "/shipments/{$shippingId}/costs",
                            query: [],
                            dryRun: $dryRun,
                            delayMs: $delayMs,
                            maxHttpRequests: $maxHttpRequests,
                            stats: $stats,
                            blockedAccounts: $blockedAccounts,
                            rateLimited: $rateLimited,
                            budgetReached: $budgetReached,
                        );

                        if ($rateLimited || $budgetReached) {
                            $orderIncomplete = true;
                            $orderMeta['interrupted_during_shipping_costs'] = true;
                        } elseif ($shipRes['status'] === 200 || $shipRes['status'] === 206) {
                            if ($shipRes['status'] === 206) {
                                $orderIncomplete = true;
                                $orderMeta['shipment_costs_http_206'] = true;
                            }

                            $shipEvent = $this->buildShipmentCostsEvent(
                                account: $account,
                                order: $order,
                                shippingId: $shippingId,
                                payload: is_array($shipRes['json']) ? $shipRes['json'] : [],
                                observedAt: $observedAt,
                            );
                            if ($shipEvent !== null) {
                                $plannedEvents[] = $shipEvent;
                            }
                        } else {
                            $orderIncomplete = true;
                            $orderMeta['shipment_costs_http_status'] = $shipRes['status'];
                        }
                    }

                    // 3) Reclamos y devoluciones (post-purchase v1/v2)
                    $claimIds = $this->extractClaimIds($order);
                    foreach ($claimIds as $claimId) {
                        if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                            $orderIncomplete = true;
                            break;
                        }

                        // 3a) GET /post-purchase/v1/claims/{claim_id}
                        $claimRes = $this->controlledGet(
                            account: $account,
                            path: "/post-purchase/v1/claims/{$claimId}",
                            query: [],
                            dryRun: $dryRun,
                            delayMs: $delayMs,
                            maxHttpRequests: $maxHttpRequests,
                            stats: $stats,
                            blockedAccounts: $blockedAccounts,
                            rateLimited: $rateLimited,
                            budgetReached: $budgetReached,
                        );

                        if ($rateLimited || $budgetReached) {
                            $orderIncomplete = true;
                            break;
                        }

                        if ($claimRes['status'] === 200 || $claimRes['status'] === 206) {
                            if ($claimRes['status'] === 206) {
                                $orderIncomplete = true;
                            }
                            $claimEvent = $this->buildClaimEvent(
                                account: $account,
                                order: $order,
                                claimId: $claimId,
                                payload: is_array($claimRes['json']) ? $claimRes['json'] : [],
                                observedAt: $observedAt,
                            );
                            if ($claimEvent !== null) {
                                $plannedEvents[] = $claimEvent;
                            }
                        } elseif ($claimRes['status'] !== 404) {
                            $orderIncomplete = true;
                        }

                        if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                            $orderIncomplete = true;
                            break;
                        }

                        // 3b) GET /post-purchase/v1/claims/{claim_id}/charges/return-cost
                        $retCostRes = $this->controlledGet(
                            account: $account,
                            path: "/post-purchase/v1/claims/{$claimId}/charges/return-cost",
                            query: [],
                            dryRun: $dryRun,
                            delayMs: $delayMs,
                            maxHttpRequests: $maxHttpRequests,
                            stats: $stats,
                            blockedAccounts: $blockedAccounts,
                            rateLimited: $rateLimited,
                            budgetReached: $budgetReached,
                        );

                        if ($rateLimited || $budgetReached) {
                            $orderIncomplete = true;
                            break;
                        }

                        if ($retCostRes['status'] === 200 || $retCostRes['status'] === 206) {
                            if ($retCostRes['status'] === 206) {
                                $orderIncomplete = true;
                            }
                            $retCostEvent = $this->buildReturnCostEvent(
                                account: $account,
                                order: $order,
                                claimId: $claimId,
                                payload: is_array($retCostRes['json']) ? $retCostRes['json'] : [],
                                observedAt: $observedAt,
                            );
                            if ($retCostEvent !== null) {
                                $plannedEvents[] = $retCostEvent;
                            }
                        } elseif ($retCostRes['status'] === 404) {
                            $orderMeta['return_cost_404'] = true;
                        } else {
                            $orderIncomplete = true;
                        }

                        if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                            $orderIncomplete = true;
                            break;
                        }

                        // 3c) GET /post-purchase/v2/claims/{claim_id}/returns
                        $returnsRes = $this->controlledGet(
                            account: $account,
                            path: "/post-purchase/v2/claims/{$claimId}/returns",
                            query: [],
                            dryRun: $dryRun,
                            delayMs: $delayMs,
                            maxHttpRequests: $maxHttpRequests,
                            stats: $stats,
                            blockedAccounts: $blockedAccounts,
                            rateLimited: $rateLimited,
                            budgetReached: $budgetReached,
                        );

                        if ($rateLimited || $budgetReached) {
                            $orderIncomplete = true;
                            break;
                        }

                        if ($returnsRes['status'] === 200 || $returnsRes['status'] === 206) {
                            if ($returnsRes['status'] === 206) {
                                $orderIncomplete = true;
                            }
                            $returnsEvent = $this->buildReturnsV2Event(
                                account: $account,
                                order: $order,
                                claimId: $claimId,
                                payload: is_array($returnsRes['json']) ? $returnsRes['json'] : [],
                                observedAt: $observedAt,
                            );
                            if ($returnsEvent !== null) {
                                $plannedEvents[] = $returnsEvent;
                            }
                        } elseif ($returnsRes['status'] === 404) {
                            // Normal en reclamos abiertos sin devolución creada (Caso A).
                            $orderMeta['returns_v2_404'] = true;
                        } else {
                            $orderIncomplete = true;
                        }
                    }

                    // Persistir eventos de forma atómica por orden (solo si NO es dry-run)
                    $this->persistOrCountOrderEvents(
                        order: $order,
                        plannedEvents: $plannedEvents,
                        orderIncomplete: $orderIncomplete,
                        observedAt: $observedAt,
                        orderMeta: $orderMeta,
                        dryRun: $dryRun,
                        hasLedgerTables: $hasLedgerTables,
                        stats: $stats,
                    );

                    $stats['orders_processed']++;
                    if (! $orderIncomplete) {
                        $processedTargetKeys["{$order->meli_account_id}:{$order->order_id}"] = true;
                    }
                }

                // Actualizar checkpoint persistente tras cada lote completado (identificado por cuenta + order_id)
                $checkpoint = $this->buildOrderCheckpoint(
                    batchSize: $batchSize,
                    allTargets: $allTargets,
                    processedTargetKeys: $processedTargetKeys,
                    rateLimited: $rateLimited,
                    budgetReached: $budgetReached,
                );
                $this->persistCheckpoint($run, $runOptions, $checkpoint);
            }
        }

        // Asegurar checkpoint actualizado incluso si el primer lote sufrió 429 antes de concluir
        $checkpoint = $this->buildOrderCheckpoint(
            batchSize: $batchSize,
            allTargets: $allTargets,
            processedTargetKeys: $processedTargetKeys,
            rateLimited: $rateLimited,
            budgetReached: $budgetReached,
        );
    }

    /**
     * @param  list<array{account_id: int, order_id: string}>  $allTargets
     * @param  array<string, true>  $processedTargetKeys
     * @return array<string, mixed>
     */
    private function buildOrderCheckpoint(
        int $batchSize,
        array $allTargets,
        array $processedTargetKeys,
        bool $rateLimited,
        bool $budgetReached,
    ): array {
        $remainingTargets = array_values(array_filter(
            $allTargets,
            static fn (array $t): bool => ! isset($processedTargetKeys["{$t['account_id']}:{$t['order_id']}"]),
        ));
        $remainingOrderIds = array_values(array_map(
            static fn (array $t): string => $t['order_id'],
            $remainingTargets,
        ));
        $lastKey = $processedTargetKeys !== [] ? (string) array_key_last($processedTargetKeys) : null;
        $lastOrderId = $lastKey !== null && str_contains($lastKey, ':') ? explode(':', $lastKey, 2)[1] : $lastKey;

        return [
            'mode' => $batchSize > 1 ? self::MODE_BATCH : self::MODE_INDIVIDUAL,
            'last_processed_order_id' => $lastOrderId,
            'remaining_order_targets' => $remainingTargets,
            'remaining_order_ids' => $remainingOrderIds,
            'processed_count' => count($processedTargetKeys),
            'remaining_count' => count($remainingTargets),
            'completed' => $remainingTargets === [] && ! $rateLimited && ! $budgetReached,
        ];
    }

    /**
     * Sincroniza detalles de facturación por periodo contable mediante
     * `GET /billing/integration/periods/key/{KEY}/group/ML/details` con `document_type`
     * (`BILL` y `CREDIT_NOTE`) y paginación `from_id` + `limit`.
     *
     * No asume que el periodo contable coincida con el mes de creación del pedido.
     *
     * @param  list<string>  $documentTypes
     * @param  array<string, mixed>  $runOptions
     * @param  array<string, mixed>  $checkpoint
     * @param  array<string, mixed>  $stats
     * @param  array<int, bool>  $blockedAccounts
     */
    private function syncByPeriod(
        ?int $accountId,
        string $periodKey,
        array $documentTypes,
        int $periodLimit,
        string $channel,
        bool $dryRun,
        bool $hasLedgerTables,
        int $delayMs,
        int $maxHttpRequests,
        ?FinancialSyncRun $run,
        array &$runOptions,
        array &$checkpoint,
        array &$stats,
        array &$blockedAccounts,
        bool &$rateLimited,
        bool &$budgetReached,
    ): void {
        $accountsQuery = MeliAccount::query()->whereNotNull('access_token')->where('access_token', '!=', '');
        if ($accountId !== null) {
            $accountsQuery->where('id', $accountId);
        }
        $accounts = $accountsQuery->orderBy('id')->get();

        $completedKeys = is_array($checkpoint['completed_account_documents'] ?? null)
            ? array_fill_keys(array_map('strval', $checkpoint['completed_account_documents']), true)
            : [];
        $cursors = is_array($checkpoint['cursors'] ?? null) ? $checkpoint['cursors'] : [];

        $allExpectedAccountDocs = [];
        foreach ($accounts as $acc) {
            foreach ($documentTypes as $dt) {
                $allExpectedAccountDocs[] = "{$acc->id}:{$dt}";
            }
        }
        $hasBothDocumentTypes = in_array('BILL', $documentTypes, true) && in_array('CREDIT_NOTE', $documentTypes, true);

        foreach ($accounts as $account) {
            if ($rateLimited || $budgetReached) {
                break;
            }

            if (isset($blockedAccounts[$account->id])) {
                continue;
            }

            if (! $dryRun) {
                try {
                    $this->apiClient->ensureFreshAccessToken($account);
                } catch (\Throwable $e) {
                    $blockedAccounts[$account->id] = true;
                    $stats['errors_count']++;
                    $stats['notes'][] = "Cuenta {$account->id}: error al validar token ({$e->getMessage()}).";

                    continue;
                }
            }

            $observedAt = Carbon::now();
            /** @var array<int, MeliOrder> $touchedOrders */
            $touchedOrders = [];
            // Si no se consultan AMBOS tipos (BILL y CREDIT_NOTE), nunca marcar como periodo completo
            $accountPeriodIncomplete = ! $hasBothDocumentTypes;

            foreach ($documentTypes as $docType) {
                $cursorKey = "{$account->id}:{$docType}";
                if (isset($completedKeys[$cursorKey])) {
                    continue;
                }

                $fromId = isset($cursors[$cursorKey]) && is_scalar($cursors[$cursorKey]) && trim((string) $cursors[$cursorKey]) !== ''
                    ? trim((string) $cursors[$cursorKey])
                    : null;

                while (true) {
                    if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                        $accountPeriodIncomplete = true;
                        break;
                    }

                    $query = [
                        'document_type' => $docType,
                        'limit' => $periodLimit,
                    ];
                    if ($fromId !== null) {
                        $query['from_id'] = $fromId;
                    }

                    $res = $this->controlledGet(
                        account: $account,
                        path: "/billing/integration/periods/key/{$periodKey}/group/ML/details",
                        query: $query,
                        dryRun: $dryRun,
                        delayMs: $delayMs,
                        maxHttpRequests: $maxHttpRequests,
                        stats: $stats,
                        blockedAccounts: $blockedAccounts,
                        rateLimited: $rateLimited,
                        budgetReached: $budgetReached,
                    );

                    if ($rateLimited || $budgetReached) {
                        $accountPeriodIncomplete = true;
                        break;
                    }

                    $status = (int) $res['status'];
                    if ($status !== 200 && $status !== 206) {
                        $accountPeriodIncomplete = true;
                        break;
                    }

                    if ($status === 206) {
                        $accountPeriodIncomplete = true;
                    }

                    $stats['period_pages_fetched']++;
                    $payload = is_array($res['json']) ? $res['json'] : [];
                    $grouped = $this->normalizer->groupRowsByOrderId($payload);
                    $stats['unattributed_rows'] += count($grouped['unattributed']);

                    $orderIdsInPage = array_keys($grouped['by_order']);
                    if ($orderIdsInPage !== []) {
                        $matchedCollection = MeliOrder::query()
                            ->with(['meliAccount', 'claims', 'items'])
                            ->where('meli_account_id', $account->id)
                            ->whereIn('order_id', $orderIdsInPage)
                            ->get();

                        $ambiguousTaxMap = $this->findOrderIdsWithAmbiguousHistoricalTaxEvents($matchedCollection, $hasLedgerTables);
                        $matchedOrders = $matchedCollection->keyBy(static fn (MeliOrder $o): string => (string) $o->order_id);

                        foreach ($grouped['by_order'] as $rowOrderId => $rowsForOrder) {
                            /** @var MeliOrder|null $matchedOrder */
                            $matchedOrder = $matchedOrders->get((string) $rowOrderId);
                            if (! $matchedOrder instanceof MeliOrder) {
                                $stats['unmatched_order_rows'] += count($rowsForOrder);

                                continue;
                            }

                            if ($channel !== 'all' && $this->resolveOrderChannel($matchedOrder) !== $channel) {
                                continue;
                            }

                            if (isset($ambiguousTaxMap[(int) $matchedOrder->id])) {
                                $stats['orders_excluded_ambiguous_tax']++;

                                continue;
                            }

                            $rowsWithDocType = array_map(static function (array $row) use ($docType): array {
                                if (! isset($row['document_type'])) {
                                    $row['document_type'] = $docType;
                                }

                                return $row;
                            }, $rowsForOrder);

                            $existingTaxState = $this->loadExistingTaxRefundState($account->id, (string) $matchedOrder->order_id);
                            $plannedEvents = $this->normalizer->normalizeOrderDetails(
                                account: $account,
                                order: $matchedOrder,
                                responsePayload: ['results' => $rowsWithDocType],
                                observedAt: $observedAt,
                                existingTaxRefundState: $existingTaxState,
                            );

                            $this->persistOrCountEventsOnly(
                                plannedEvents: $plannedEvents,
                                dryRun: $dryRun,
                                hasLedgerTables: $hasLedgerTables,
                                stats: $stats,
                            );

                            $touchedOrders[$matchedOrder->id] = $matchedOrder;
                        }
                    }

                    $previousFromId = $fromId;
                    $nextCursor = $this->normalizer->extractPeriodPaginationCursor($payload);
                    if ($nextCursor !== null) {
                        $cursors[$cursorKey] = $nextCursor;
                    }

                    $pendingAccountDocs = array_values(array_filter(
                        $allExpectedAccountDocs,
                        static fn (string $k): bool => ! isset($completedKeys[$k]),
                    ));
                    $checkpoint = [
                        'mode' => self::MODE_PERIOD,
                        'period_key' => $periodKey,
                        'completed_account_documents' => array_keys($completedKeys),
                        'pending_account_documents' => $pendingAccountDocs,
                        'cursors' => $cursors,
                        'completed' => false,
                    ];
                    $this->persistCheckpoint($run, $runOptions, $checkpoint);

                    if (
                        $grouped['total_rows'] === 0
                        || $grouped['total_rows'] < $periodLimit
                        || $nextCursor === null
                        || $nextCursor === $previousFromId
                    ) {
                        $completedKeys[$cursorKey] = true;
                        unset($cursors[$cursorKey]);
                        $pendingAccountDocs = array_values(array_filter(
                            $allExpectedAccountDocs,
                            static fn (string $k): bool => ! isset($completedKeys[$k]),
                        ));
                        $checkpoint = [
                            'mode' => self::MODE_PERIOD,
                            'period_key' => $periodKey,
                            'completed_account_documents' => array_keys($completedKeys),
                            'pending_account_documents' => $pendingAccountDocs,
                            'cursors' => $cursors,
                            'completed' => $pendingAccountDocs === [] && $cursors === [] && ! $rateLimited && ! $budgetReached,
                        ];
                        $this->persistCheckpoint($run, $runOptions, $checkpoint);
                        break;
                    }

                    $fromId = $nextCursor;
                }
            }

            $stats['orders_selected'] += count($touchedOrders);

            foreach ($touchedOrders as $order) {
                if (! $dryRun) {
                    $calc = $this->calculator->recalculateForOrder(
                        order: $order,
                        hasIncompleteSourceData: $accountPeriodIncomplete,
                        syncedAt: $observedAt,
                        extraMeta: [
                            'sync_mode' => self::MODE_PERIOD,
                            'period_key' => $periodKey,
                            'period_incomplete' => $accountPeriodIncomplete,
                        ],
                    );
                    $stats['links_created'] += $calc['links_created'];
                }

                $stats['orders_processed']++;
            }
        }

        $pendingAccountDocs = array_values(array_filter(
            $allExpectedAccountDocs,
            static fn (string $k): bool => ! isset($completedKeys[$k]),
        ));
        $checkpoint = [
            'mode' => self::MODE_PERIOD,
            'period_key' => $periodKey,
            'completed_account_documents' => array_keys($completedKeys),
            'pending_account_documents' => $pendingAccountDocs,
            'cursors' => $cursors,
            'completed' => $pendingAccountDocs === [] && $cursors === [] && ! $rateLimited && ! $budgetReached,
        ];
    }

    /**
     * Verifica si ya existe evidencia autoritativa de envío de ida (`shipping_outbound`, ej. `CHARGE/CXD`)
     * en los eventos recién normalizados de Billing o previamente almacenados en el ledger local.
     *
     * @param  list<array<string, mixed>>  $plannedEvents
     */
    private function hasAuthoritativeBillingShipping(
        int $accountId,
        string $orderId,
        array $plannedEvents,
        bool $hasLedgerTables,
    ): bool {
        foreach ($plannedEvents as $event) {
            if (
                ($event['source'] ?? null) === FinancialSourceEvent::SOURCE_ML_BILLING
                && ($event['event_role'] ?? null) === FinancialSourceEvent::ROLE_AUTHORITATIVE
                && ($event['event_category'] ?? null) === 'shipping_outbound'
            ) {
                return true;
            }
        }

        if (! $hasLedgerTables) {
            return false;
        }

        return FinancialSourceEvent::query()
            ->where('meli_account_id', $accountId)
            ->where('order_id', $orderId)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->where('event_role', FinancialSourceEvent::ROLE_AUTHORITATIVE)
            ->where('event_category', 'shipping_outbound')
            ->exists();
    }

    /**
     * @param  list<array<string, mixed>>  $plannedEvents
     * @param  array<string, mixed>  $orderMeta
     * @param  array<string, mixed>  $stats
     */
    private function persistOrCountOrderEvents(
        MeliOrder $order,
        array $plannedEvents,
        bool $orderIncomplete,
        Carbon $observedAt,
        array $orderMeta,
        bool $dryRun,
        bool $hasLedgerTables,
        array &$stats,
    ): void {
        if (! $dryRun) {
            $txResult = DB::transaction(function () use ($plannedEvents, $order, $orderIncomplete, $observedAt, $orderMeta): array {
                $created = 0;
                $skipped = 0;

                foreach ($plannedEvents as $eventData) {
                    $event = FinancialSourceEvent::query()->firstOrCreate(
                        ['idempotency_key' => $eventData['idempotency_key']],
                        $eventData,
                    );

                    if ($event->wasRecentlyCreated) {
                        $created++;
                    } else {
                        $skipped++;
                    }
                }

                $calc = $this->calculator->recalculateForOrder(
                    order: $order,
                    hasIncompleteSourceData: $orderIncomplete,
                    syncedAt: $observedAt,
                    extraMeta: $orderMeta,
                );

                return [
                    'created' => $created,
                    'skipped' => $skipped,
                    'links_created' => $calc['links_created'],
                ];
            });

            $stats['events_created'] += $txResult['created'];
            $stats['events_skipped_idempotent'] += $txResult['skipped'];
            $stats['links_created'] += $txResult['links_created'];

            return;
        }

        $this->persistOrCountEventsOnly($plannedEvents, true, $hasLedgerTables, $stats);
    }

    /**
     * @param  list<array<string, mixed>>  $plannedEvents
     * @param  array<string, mixed>  $stats
     */
    private function persistOrCountEventsOnly(
        array $plannedEvents,
        bool $dryRun,
        bool $hasLedgerTables,
        array &$stats,
    ): void {
        if (! $dryRun) {
            foreach ($plannedEvents as $eventData) {
                $event = FinancialSourceEvent::query()->firstOrCreate(
                    ['idempotency_key' => $eventData['idempotency_key']],
                    $eventData,
                );

                if ($event->wasRecentlyCreated) {
                    $stats['events_created']++;
                } else {
                    $stats['events_skipped_idempotent']++;
                }
            }

            return;
        }

        foreach ($plannedEvents as $eventData) {
            $exists = $hasLedgerTables && FinancialSourceEvent::query()
                ->where('idempotency_key', $eventData['idempotency_key'])
                ->exists();
            if ($exists) {
                $stats['events_skipped_idempotent']++;
            } else {
                $stats['events_created']++;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $runOptions
     * @param  array<string, mixed>  $checkpoint
     */
    private function persistCheckpoint(?FinancialSyncRun $run, array &$runOptions, array $checkpoint): void
    {
        if ($run === null) {
            return;
        }

        $runOptions['checkpoint'] = $checkpoint;
        $run->forceFill(['options' => $runOptions])->save();
    }

    private function isRateLimitedException(MeliApiRequestException $e): bool
    {
        $status = $e->httpStatus();
        if ($status === 429) {
            return true;
        }

        if ($status === 400) {
            $haystack = strtolower($e->getMessage().' '.(string) $e->responseBody());
            if (
                str_contains($haystack, '[429]')
                || str_contains($haystack, 'too_many_requests')
                || str_contains($haystack, 'too many requests')
                || str_contains($haystack, 'rate_limit')
                || str_contains($haystack, 'rate limit')
                || preg_match('/"status"\s*:\s*429\b/', $haystack) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ejecuta un GET acotado respetando presupuesto HTTP, delay, 429 y modo dry-run sin refresh.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $stats
     * @param  array<int, bool>  $blockedAccounts
     * @return array{status: int, json: mixed}
     */
    private function controlledGet(
        MeliAccount $account,
        string $path,
        array $query,
        bool $dryRun,
        int $delayMs,
        int $maxHttpRequests,
        array &$stats,
        array &$blockedAccounts,
        bool &$rateLimited,
        bool &$budgetReached,
    ): array {
        if ($stats['http_requests_count'] >= $maxHttpRequests) {
            $budgetReached = true;
            $stats['notes'][] = "Presupuesto máximo de solicitudes HTTP alcanzado ({$maxHttpRequests}).";

            return ['status' => 0, 'json' => null];
        }

        if ($stats['http_requests_count'] > 0 && $delayMs > 0) {
            Sleep::usleep($delayMs * 1000);
        }

        $stats['http_requests_count']++;

        try {
            /** @var Response $response */
            $response = $dryRun
                ? $this->apiClient->getReadOnly($account, $path, $query, maxAttempts: 1)
                : $this->apiClient->request(
                    account: $account,
                    method: 'get',
                    path: $path,
                    payload: $query,
                    refreshAfterUnauthorized: true,
                    maxAttempts: 1,
                );

            $status = $response->status();
            if ($status === 206) {
                $stats['http_206_count']++;
            }

            return [
                'status' => $status,
                'json' => $response->json(),
            ];
        } catch (MeliApiRequestException $e) {
            $status = $e->httpStatus();

            if ($this->isRateLimitedException($e)) {
                $stats['http_429_count']++;
                $stats['errors_count']++;
                $rateLimited = true;
                $retryAfter = $e->retryAfterSeconds();
                if ($retryAfter !== null) {
                    $stats['retry_after_seconds'] = $retryAfter;
                }
                $retryLabel = $retryAfter !== null ? " (Retry-After: {$retryAfter}s)" : '';
                $stats['notes'][] = "Rate limit detectado (HTTP {$status}) en {$path}{$retryLabel}: ejecución detenida de forma segura.";
            } elseif ($status === 401 || $status === 403) {
                $stats['errors_count']++;
                $blockedAccounts[$account->id] = true;
                $stats['notes'][] = "HTTP {$status} en {$path} para cuenta {$account->id}: cuenta pausada en esta corrida.";
            } elseif ($status !== 404) {
                $stats['errors_count']++;
                $stats['notes'][] = "HTTP {$status} en {$path}: ".$this->apiClient->sanitizeMessage($e->getMessage());
            }

            return ['status' => $status, 'json' => null];
        } catch (\Throwable $e) {
            $stats['errors_count']++;
            $stats['notes'][] = "Error en {$path}: ".$this->apiClient->sanitizeMessage($e->getMessage());

            return ['status' => 0, 'json' => null];
        }
    }

    /**
     * Carga el estado acumulado de reembolsos fiscales previos para calcular deltas incrementales.
     *
     * @return array<string, array{refunded_cents: int, max_revision: int}>
     */
    private function loadExistingTaxRefundState(int $accountId, string $orderId): array
    {
        if (! Schema::hasTable('financial_source_events')) {
            return [];
        }

        $rows = FinancialSourceEvent::query()
            ->where('meli_account_id', $accountId)
            ->where('order_id', $orderId)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->where('movement_type', 'TAX_REFUND')
            ->where('reconciliation_status', '!=', 'superseded_by_repair')
            ->get(['amount_cents', 'revision_number', 'payload']);

        $state = [];
        foreach ($rows as $row) {
            $payload = is_array($row->payload) ? $row->payload : [];
            $baseId = (string) ($payload['tax_base_identity'] ?? '');
            if ($baseId === '') {
                continue;
            }

            if (! isset($state[$baseId])) {
                $state[$baseId] = ['refunded_cents' => 0, 'max_revision' => 0];
            }

            $state[$baseId]['refunded_cents'] += abs((int) $row->amount_cents);
            $state[$baseId]['max_revision'] = max($state[$baseId]['max_revision'], (int) $row->revision_number);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildShipmentCostsEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $shippingId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $senders = is_array($payload['senders'] ?? null) ? $payload['senders'] : [];
        $sellerCost = 0.0;
        $hasSenderCost = false;

        foreach ($senders as $sender) {
            if (is_array($sender) && isset($sender['cost']) && is_numeric($sender['cost'])) {
                $sellerCost += (float) $sender['cost'];
                $hasSenderCost = true;
            }
        }

        if (! $hasSenderCost && isset($payload['gross_amount']) && is_numeric($payload['gross_amount'])) {
            $sellerCost = (float) $payload['gross_amount'];
            $hasSenderCost = true;
        }

        if (! $hasSenderCost) {
            return null;
        }

        $cents = (int) round($sellerCost * 100);
        [$currencyId, $currencySource] = $this->normalizer->resolveCurrency(
            is_scalar($payload['currency_id'] ?? null) ? (string) $payload['currency_id'] : null,
            $order,
            $account,
        );

        $externalEventId = "shipment_costs:{$shippingId}:{$cents}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_SHIPMENT_COSTS,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $shippingId,
            'claim_id' => null,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_SHIPMENT_COSTS,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'shipping_outbound_informed',
            'movement_type' => 'SHIPMENT_COST',
            'movement_subtype' => 'SENDER_COST',
            'amount_cents' => -abs($cents),
            'raw_amount_cents' => $cents,
            'currency_id' => $currencyId,
            'currency_source' => $currencySource,
            'event_date' => $observedAt,
            'accounting_period' => $observedAt->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => [
                'shipping_id' => $shippingId,
                'sender_cost' => round($sellerCost, 2),
                'gross_amount' => isset($payload['gross_amount']) && is_numeric($payload['gross_amount'])
                    ? round((float) $payload['gross_amount'], 2)
                    : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildClaimEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $claimId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $status = strtolower(trim((string) ($payload['status'] ?? 'unknown')));
        $stage = strtolower(trim((string) ($payload['stage'] ?? 'unknown')));
        $type = strtolower(trim((string) ($payload['type'] ?? 'unknown')));
        $reasonId = trim((string) ($payload['reason_id'] ?? ''));

        $externalEventId = "claim:{$claimId}:{$status}:{$stage}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_CLAIM,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        $eventDate = $this->parseDate($payload['last_updated'] ?? $payload['date_created'] ?? null) ?? $observedAt;

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $this->resolveShippingId($order),
            'claim_id' => $claimId,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_CLAIM,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'claim_state',
            'movement_type' => 'CLAIM_SNAPSHOT',
            'movement_subtype' => strtoupper($status),
            'amount_cents' => 0,
            'raw_amount_cents' => 0,
            'currency_id' => null,
            'currency_source' => null,
            'event_date' => $eventDate,
            'accounting_period' => $eventDate->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => array_filter([
                'claim_id' => $claimId,
                'status' => $status,
                'stage' => $stage,
                'type' => $type,
                'reason_id' => $reasonId !== '' ? $reasonId : null,
                'quantity' => isset($payload['quantity']) && is_numeric($payload['quantity']) ? (int) $payload['quantity'] : null,
            ], static fn ($v) => $v !== null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildReturnCostEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $claimId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $amount = $payload['amount'] ?? $payload['amount_usd'] ?? null;
        if (! is_numeric($amount)) {
            return null;
        }

        $cents = (int) round((float) $amount * 100);
        [$currencyId, $currencySource] = $this->normalizer->resolveCurrency(
            is_scalar($payload['currency_id'] ?? null) ? (string) $payload['currency_id'] : null,
            $order,
            $account,
        );

        $externalEventId = "return_cost:{$claimId}:{$cents}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_RETURN_COST,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $this->resolveShippingId($order),
            'claim_id' => $claimId,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_RETURN_COST,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'shipping_return_informed',
            'movement_type' => 'RETURN_COST_INFORMED',
            'movement_subtype' => $cents === 0 ? 'ZERO_INFORMED' : 'POSITIVE_INFORMED',
            'amount_cents' => -abs($cents),
            'raw_amount_cents' => $cents,
            'currency_id' => $currencyId,
            'currency_source' => $currencySource,
            'event_date' => $observedAt,
            'accounting_period' => $observedAt->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => [
                'claim_id' => $claimId,
                'amount' => round((float) $amount, 2),
                'currency_id' => $currencyId,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildReturnsV2Event(
        MeliAccount $account,
        MeliOrder $order,
        string $claimId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $returnStatus = strtolower(trim((string) ($payload['status'] ?? 'unknown')));
        $statusMoney = strtolower(trim((string) ($payload['status_money'] ?? '')));

        $shipmentStatus = '';
        $returnShippingId = null;
        $shipments = is_array($payload['shipments'] ?? null) ? $payload['shipments'] : [];
        if ($shipments !== []) {
            $firstShip = is_array($shipments[0] ?? null) ? $shipments[0] : (is_array($shipments) ? $shipments : []);
            $shipmentStatus = strtolower(trim((string) ($firstShip['status'] ?? '')));
            if (isset($firstShip['shipment_id']) && is_scalar($firstShip['shipment_id'])) {
                $returnShippingId = (string) $firstShip['shipment_id'];
            }
        }

        $returnQuantity = null;
        $ordersNode = is_array($payload['orders'] ?? null) ? $payload['orders'] : [];
        foreach ($ordersNode as $ordNode) {
            if (is_array($ordNode) && isset($ordNode['return_quantity']) && is_numeric($ordNode['return_quantity'])) {
                $returnQuantity = ($returnQuantity ?? 0) + (int) $ordNode['return_quantity'];
            }
        }
        if ($returnQuantity === null && isset($payload['return_quantity']) && is_numeric($payload['return_quantity'])) {
            $returnQuantity = (int) $payload['return_quantity'];
        }

        $externalEventId = "returns_v2:{$claimId}:{$returnStatus}:{$shipmentStatus}:{$statusMoney}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_RETURNS_V2,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        $eventDate = $this->parseDate($payload['last_updated'] ?? $payload['date_created'] ?? null) ?? $observedAt;

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $returnShippingId ?? $this->resolveShippingId($order),
            'claim_id' => $claimId,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_RETURNS_V2,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'return_state',
            'movement_type' => 'RETURN_SNAPSHOT',
            'movement_subtype' => strtoupper($returnStatus),
            'amount_cents' => 0,
            'raw_amount_cents' => 0,
            'currency_id' => null,
            'currency_source' => null,
            'event_date' => $eventDate,
            'accounting_period' => $eventDate->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => array_filter([
                'claim_id' => $claimId,
                'return_id' => isset($payload['id']) && is_scalar($payload['id']) ? (string) $payload['id'] : null,
                'return_status' => $returnStatus,
                'shipment_status' => $shipmentStatus !== '' ? $shipmentStatus : null,
                'status_money' => $statusMoney !== '' ? $statusMoney : null,
                'return_quantity' => $returnQuantity,
                'return_shipping_id' => $returnShippingId,
            ], static fn ($v) => $v !== null),
        ];
    }

    private function resolveShippingId(MeliOrder $order): ?string
    {
        if (filled($order->shipping_id)) {
            return trim((string) $order->shipping_id);
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $candidate = $raw['shipping']['id'] ?? null;

        return is_scalar($candidate) && trim((string) $candidate) !== '' ? trim((string) $candidate) : null;
    }

    /**
     * @return list<string>
     */
    private function extractClaimIds(MeliOrder $order): array
    {
        $ids = [];

        if ($order->relationLoaded('claims')) {
            foreach ($order->claims as $claim) {
                $cid = trim((string) ($claim->claim_id ?? ''));
                if ($cid !== '') {
                    $ids[$cid] = true;
                }
            }
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $mediations = is_array($raw['mediations'] ?? null) ? $raw['mediations'] : [];
        foreach ($mediations as $med) {
            $cid = is_array($med) ? trim((string) ($med['id'] ?? '')) : trim((string) $med);
            if ($cid !== '') {
                $ids[$cid] = true;
            }
        }

        return array_keys($ids);
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
