<?php

declare(strict_types=1);

namespace App\Services\Llantas\Meli;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class TireMeliDiscoveryService
{
    private const MULTIGET_LIMIT = 20;

    private const SCAN_LIMIT = 100;

    private const SKU_SEARCH_LIMIT = 50;

    private const SKU_SEARCH_MAX_OFFSET = 950;

    private const RECENT_LIMIT = 50;

    private const SAMPLE_LIMIT = 50;

    public const LOCK_KEY = 'llantas:meli:discover:lock';

    public const WEBHOOK_HINT_PREFIX = 'llantas:meli:webhook:dirty_items:';

    public const RECENT_ROTATION_KEY = 'llantas:meli:discover:recent:rotation';

    public function __construct(
        private readonly MeliAccountApiClient $api,
        private readonly TireMeliCatalogService $catalog,
    ) {}

    public static function checkpointKey(string $mode, int $accountId, string $scopeHash = 'default'): string
    {
        return sprintf('llantas:meli:discover:checkpoint:%s:acc:%d:%s', $mode, $accountId, $scopeHash);
    }

    public static function webhookHintKey(int $accountId): string
    {
        return self::WEBHOOK_HINT_PREFIX.$accountId;
    }

    public static function webhookHintLockKey(int $accountId): string
    {
        return self::WEBHOOK_HINT_PREFIX.'lock:'.$accountId;
    }

    /**
     * Registra un MLM como pista ligera desde webhook (solo lectura posterior, sin tocar stock local).
     * Protegido con lock corto en Cache para evitar pérdida de pistas ante escrituras concurrentes.
     */
    public static function recordWebhookItemHint(int $accountId, string $mlm): void
    {
        $mlm = strtoupper(trim($mlm));
        if ($accountId <= 0 || $mlm === '') {
            return;
        }

        $lock = Cache::lock(self::webhookHintLockKey($accountId), 5);
        $acquired = false;
        try {
            $acquired = $lock->block(2);
        } catch (Throwable) {
            $acquired = false;
        }

        try {
            $key = self::webhookHintKey($accountId);
            $existing = Cache::get($key, []);
            $list = is_array($existing) ? array_values(array_unique(array_map('strval', $existing))) : [];
            if (! in_array($mlm, $list, true)) {
                $list[] = $mlm;
            }
            if (count($list) > 200) {
                $list = array_slice($list, -200);
            }

            Cache::put($key, $list, now()->addHours(2));
        } finally {
            if ($acquired) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // Best-effort release.
                }
            }
        }
    }

    /**
     * Remueve únicamente los MLMs confirmados como procesados de la cola de pistas webhook,
     * protegiendo la modificación concurrente en Cache (P0-01).
     *
     * @param  list<string>  $processedMlms
     */
    public static function removeProcessedWebhookHints(int $accountId, array $processedMlms): void
    {
        if ($accountId <= 0 || $processedMlms === []) {
            return;
        }

        $processedSet = array_flip(array_map(static fn (string $m): string => strtoupper(trim($m)), $processedMlms));
        $lock = Cache::lock(self::webhookHintLockKey($accountId), 5);
        $acquired = false;
        try {
            $acquired = $lock->block(2);
        } catch (Throwable) {
            $acquired = false;
        }

        try {
            $key = self::webhookHintKey($accountId);
            $existing = Cache::get($key, []);
            if (! is_array($existing) || $existing === []) {
                return;
            }

            $remaining = array_values(array_filter(
                array_map(static fn ($m): string => strtoupper(trim((string) $m)), $existing),
                static fn (string $m): bool => $m !== '' && ! isset($processedSet[$m]),
            ));

            if ($remaining === []) {
                Cache::forget($key);
            } else {
                Cache::put($key, $remaining, now()->addHours(2));
            }
        } finally {
            if ($acquired) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // Best-effort release.
                }
            }
        }
    }

    /**
     * Ejecuta el descubrimiento y vinculación de publicaciones de llantas y compuestos.
     * - Nunca realiza PUT ni modifica stock/precio en Mercado Libre.
     * - Nunca marca publicaciones como obsoletas en recorridos parciales.
     * - En dry-run (apply=false) jamás modifica BD ni checkpoints operativos.
     * - Nota OAuth: si el access_token expiró o está por expirar, MeliAccountApiClient
     *   puede renovarlo vía refresh_token para ejecutar los GET; ese intento cuenta en el presupuesto real.
     *
     * @param  array{
     *     apply?: bool,
     *     account?: ?string,
     *     skus?: list<string>,
     *     max?: int,
     *     max_requests?: int,
     *     max_seconds?: int,
     *     memory_limit_mb?: int,
     *     mode?: string,
     *     resume?: bool,
     *     reset_checkpoint?: bool,
     *     confirm_reset_checkpoint?: bool,
     *     max_attempts?: int,
     *     max_retry_delay?: int,
     *     lock_ttl?: int,
     *     recent_pages?: int
     * }  $options
     * @return array<string, mixed>
     */
    public function discover(array $options = []): array
    {
        $apply = (bool) ($options['apply'] ?? false);
        $accountFilter = isset($options['account']) ? trim((string) $options['account']) : null;
        $skuFilter = array_values(array_unique(array_filter(array_map(
            fn ($s): string => $this->catalog->normalizeSku((string) $s),
            (array) ($options['skus'] ?? []),
        ))));
        $maxItems = max(0, (int) ($options['max'] ?? 0));
        $maxRequests = max(1, (int) ($options['max_requests'] ?? 150));
        $maxSeconds = max(5, (int) ($options['max_seconds'] ?? 120));
        $memoryLimitMb = max(64, (int) ($options['memory_limit_mb'] ?? (int) config('scheduler.llantas_meli_memory_limit_mb', 256)));
        $rawMode = strtolower(trim((string) ($options['mode'] ?? 'sku')));
        $mode = in_array($rawMode, ['sku', 'scan', 'recent'], true) ? $rawMode : 'sku';
        $resume = (bool) ($options['resume'] ?? false);
        $resetCheckpoint = (bool) ($options['reset_checkpoint'] ?? false);
        $confirmReset = (bool) ($options['confirm_reset_checkpoint'] ?? false);
        $maxAttempts = max(1, min(5, (int) ($options['max_attempts'] ?? 2)));
        $maxRetryDelay = max(0, min(15, (int) ($options['max_retry_delay'] ?? 5)));
        $lockTtl = max(60, (int) ($options['lock_ttl'] ?? max(120, $maxSeconds + 60)));
        $recentPages = max(1, min(5, (int) ($options['recent_pages'] ?? 1)));

        // P1-02: --reset-checkpoint en dry-run requiere confirmación explícita para no alterar progreso operativo.
        if ($resetCheckpoint && ! $apply && ! $confirmReset) {
            return [
                'ok' => false,
                'locked' => false,
                'apply' => false,
                'mode' => $mode,
                'message' => 'En modo dry-run no se reinician checkpoints operativos. Use --apply o --confirm-reset-checkpoint para confirmar explícitamente.',
                'stats' => $this->emptyStats(),
                'issues' => [],
            ];
        }

        $lock = Cache::lock(self::LOCK_KEY, $lockTtl);
        if (! $lock->get()) {
            return [
                'ok' => false,
                'locked' => true,
                'apply' => $apply,
                'mode' => $mode,
                'message' => 'Ya existe una ejecución activa de llantas:meli-discover.',
                'stats' => $this->emptyStats(),
                'issues' => [],
            ];
        }

        $startedAt = microtime(true);
        $stats = $this->emptyStats();
        $issues = [];
        $scopeHash = $this->scopeHash($accountFilter, $skuFilter);

        try {
            $accounts = $this->catalog->resolveAccounts($accountFilter);
            if ($accounts->isEmpty()) {
                return [
                    'ok' => false,
                    'locked' => false,
                    'apply' => $apply,
                    'mode' => $mode,
                    'message' => 'No se encontraron cuentas de Mercado Libre con credenciales activas.',
                    'stats' => $stats,
                    'issues' => [],
                ];
            }

            if ($resetCheckpoint && ($apply || $confirmReset)) {
                foreach ($accounts as $account) {
                    Cache::forget(self::checkpointKey($mode, (int) $account->id, $scopeHash));
                }
            }

            $stats['accounts_checked'] = $accounts->count();

            $budget = [
                'started_at' => $startedAt,
                'requests_used' => 0,
                'oauth_refreshes' => 0,
                'max_requests' => $maxRequests,
                'max_seconds' => $maxSeconds,
                'max_retry_delay' => $maxRetryDelay,
                'memory_limit_bytes' => $memoryLimitMb * 1024 * 1024,
                'items_processed' => 0,
                'max_items' => $maxItems,
                'stopped_reason' => null,
            ];

            if ($mode === 'recent') {
                $this->runRecentMode($accounts, $apply, $resume, $scopeHash, $recentPages, $maxAttempts, $budget, $stats, $issues);
            } elseif ($mode === 'scan') {
                $this->runScanMode($accounts, $apply, $resume, $scopeHash, $maxAttempts, $budget, $stats, $issues);
            } else {
                $this->runSkuMode($accounts, $skuFilter, $apply, $resume, $scopeHash, $maxAttempts, $budget, $stats, $issues);
            }

            $stats['requests_used'] = $budget['requests_used'];
            $stats['oauth_refreshes'] = $budget['oauth_refreshes'];
            $stats['elapsed_seconds'] = round(microtime(true) - $startedAt, 2);

            Log::info('LLANTAS MELI DISCOVER: resumen', [
                'apply' => $apply,
                'mode' => $mode,
                'stopped_reason' => $budget['stopped_reason'],
                'stats' => $stats,
            ]);

            return [
                'ok' => true,
                'locked' => false,
                'apply' => $apply,
                'mode' => $mode,
                'stopped_reason' => $budget['stopped_reason'],
                'partial_run' => $budget['stopped_reason'] !== null,
                'stats' => $stats,
                'issues' => $issues,
            ];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Best-effort release.
            }
        }
    }

    /**
     * Modo incremental justo entre cuentas (P0-01 / P1-04):
     * - Rota la cuenta inicial entre corridas para evitar inanición.
     * - Distribuye equitativamente el presupuesto en rondas round-robin.
     * - Persiste `pending_ids` por cuenta y solo remueve pistas webhook después de procesarlas.
     * - Prioriza publicaciones verdaderamente nuevas (no existentes en meli_publications) antes que ya conocidas.
     *
     * @param  Collection<int, MeliAccount>  $accounts
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function runRecentMode(
        Collection $accounts,
        bool $apply,
        bool $resume,
        string $scopeHash,
        int $recentPages,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        $accountList = $accounts->values()->all();
        $accountCount = count($accountList);
        if ($accountCount === 0) {
            return;
        }

        // Rotar cuenta inicial entre ejecuciones (solo avanzar rotación en --apply para respetar P1-02).
        $rotationOffset = $accountCount > 1 ? ((int) Cache::get(self::RECENT_ROTATION_KEY, 0)) % $accountCount : 0;
        if ($rotationOffset > 0) {
            $accountList = array_merge(
                array_slice($accountList, $rotationOffset),
                array_slice($accountList, 0, $rotationOffset),
            );
        }
        if ($apply && $accountCount > 1) {
            Cache::put(self::RECENT_ROTATION_KEY, ($rotationOffset + 1) % $accountCount, now()->addHours(24));
        }

        $accountStates = [];
        foreach ($accountList as $account) {
            $accId = (int) $account->id;
            $cpKey = self::checkpointKey('recent', $accId, $scopeHash);
            $saved = $resume ? (Cache::get($cpKey) ?: []) : [];
            $pendingIds = is_array($saved) && is_array($saved['pending_ids'] ?? null)
                ? array_values(array_unique(array_filter(array_map('strval', $saved['pending_ids']))))
                : [];

            // Leer pistas webhook SIN borrarlas todavía (se borran solo al confirmarse procesadas).
            $hints = Cache::get(self::webhookHintKey($accId), []);
            $hintIds = is_array($hints)
                ? array_values(array_unique(array_filter(array_map(static fn ($m): string => strtoupper(trim((string) $m)), $hints))))
                : [];

            $mergedPending = array_values(array_unique(array_merge($hintIds, $pendingIds)));

            $accountStates[$accId] = [
                'account' => $account,
                'cp_key' => $cpKey,
                'pending_ids' => $mergedPending,
                'fetched_remote_list' => false,
                'processed_ids' => [],
                'blocked' => false,
            ];
        }

        // Fase 1: Recolectar candidatos recientes de TODAS las cuentas que no tengan backlog pendiente (o con cuota equitativa).
        foreach (array_keys($accountStates) as $accId) {
            if ($this->budgetExhausted($budget)) {
                break;
            }

            /** @var MeliAccount $account */
            $account = $accountStates[$accId]['account'];
            if (! $this->ensureTokenWithinBudget($account, $budget, $stats, $issues)) {
                $accountStates[$accId]['blocked'] = true;
                continue;
            }

            // Si ya hay suficiente backlog pendiente en esta cuenta, primero drenamos antes de pedir más páginas.
            if (count($accountStates[$accId]['pending_ids']) >= self::RECENT_LIMIT) {
                continue;
            }

            $discovered = [];
            foreach (['start_time_desc', 'last_updated_desc'] as $order) {
                for ($page = 0; $page < $recentPages; $page++) {
                    if ($this->budgetExhausted($budget)) {
                        break 2;
                    }

                    $offset = $page * self::RECENT_LIMIT;
                    $response = $this->performGet(
                        $account,
                        "/users/{$account->meli_user_id}/items/search",
                        [
                            'orders' => $order,
                            'limit' => self::RECENT_LIMIT,
                            'offset' => $offset,
                        ],
                        $maxAttempts,
                        $budget,
                        $stats,
                        $issues,
                    );

                    if ($response === null) {
                        if ($budget['stopped_reason'] !== null) {
                            break 2;
                        }
                        break;
                    }

                    $batch = $this->extractIdsFromSearchResponse($response->json('results', []));
                    foreach ($batch as $id) {
                        $discovered[$id] = $id;
                    }

                    $total = (int) $response->json('paging.total', 0);
                    if (count($batch) < self::RECENT_LIMIT || ($offset + count($batch)) >= $total) {
                        break;
                    }
                }
            }

            if ($discovered !== []) {
                $allIds = array_values(array_unique(array_merge($accountStates[$accId]['pending_ids'], array_values($discovered))));
                // Priorizar publicaciones verdaderamente nuevas (no registradas aún en meli_publications para esta cuenta).
                $existingKnown = MeliPublication::query()
                    ->where('meli_account_id', $accId)
                    ->whereIn('mlm', $allIds)
                    ->pluck('mlm')
                    ->map(static fn ($m): string => strtoupper(trim((string) $m)))
                    ->all();
                $knownSet = array_flip($existingKnown);

                $newFirst = [];
                $existingLater = [];
                foreach ($allIds as $id) {
                    if (! isset($knownSet[$id])) {
                        $newFirst[] = $id;
                    } else {
                        $existingLater[] = $id;
                    }
                }
                $accountStates[$accId]['pending_ids'] = array_merge($newFirst, $existingLater);
            }
        }

        // Fase 2: Procesar candidatos en rondas round-robin equitativas entre todas las cuentas.
        $perTurnChunk = $budget['max_items'] > 0
            ? max(1, min(self::MULTIGET_LIMIT, (int) floor($budget['max_items'] / max(1, $accountCount))))
            : self::MULTIGET_LIMIT;

        while (! $this->budgetExhausted($budget)) {
            $progressed = false;

            foreach (array_keys($accountStates) as $accId) {
                if ($accountStates[$accId]['blocked'] || $accountStates[$accId]['pending_ids'] === []) {
                    continue;
                }

                if ($this->budgetExhausted($budget)) {
                    break 2;
                }

                if ($budget['max_items'] > 0 && $budget['items_processed'] >= $budget['max_items']) {
                    $budget['stopped_reason'] = 'max_items_reached';
                    break 2;
                }

                $progressed = true;
                /** @var MeliAccount $account */
                $account = $accountStates[$accId]['account'];
                $processedBatch = $this->processOneMultigetSlice(
                    $account,
                    $accountStates[$accId]['pending_ids'],
                    $perTurnChunk,
                    $apply,
                    $maxAttempts,
                    $budget,
                    $stats,
                    $issues,
                );

                if ($processedBatch !== []) {
                    $accountStates[$accId]['processed_ids'] = array_merge($accountStates[$accId]['processed_ids'], $processedBatch);
                }

                if ($budget['stopped_reason'] !== null) {
                    break 2;
                }
            }

            if (! $progressed) {
                break;
            }
        }

        // Fase 3: Solo en --apply, confirmar remoción de pistas webhook procesadas y guardar pendientes por cuenta.
        if ($apply) {
            foreach ($accountStates as $accId => $state) {
                if ($state['processed_ids'] !== []) {
                    self::removeProcessedWebhookHints((int) $accId, $state['processed_ids']);
                }

                if ($state['pending_ids'] !== []) {
                    $this->saveCheckpoint($state['cp_key'], [
                        'pending_ids' => array_slice($state['pending_ids'], 0, 500),
                    ]);
                } else {
                    Cache::forget($state['cp_key']);
                }
            }
        }
    }

    /**
     * Modo por catálogo SKU con checkpoint independiente por cuenta y paginación completa de seller_sku.
     *
     * @param  Collection<int, MeliAccount>  $accounts
     * @param  list<string>  $skuFilter
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function runSkuMode(
        Collection $accounts,
        array $skuFilter,
        bool $apply,
        bool $resume,
        string $scopeHash,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        $targets = $this->collectTireSkuTargets($skuFilter);
        if ($targets === []) {
            return;
        }

        $totalTargets = count($targets);

        foreach ($accounts as $account) {
            if ($this->budgetExhausted($budget)) {
                break;
            }

            if (! $this->ensureTokenWithinBudget($account, $budget, $stats, $issues)) {
                continue;
            }

            $cpKey = self::checkpointKey('sku', (int) $account->id, $scopeHash);
            $saved = ($resume && $skuFilter === []) ? (Cache::get($cpKey) ?: []) : [];
            $startIndex = is_array($saved) && isset($saved['next_index']) && is_int($saved['next_index'])
                ? ($saved['next_index'] < $totalTargets ? $saved['next_index'] : 0)
                : 0;
            $pendingIds = is_array($saved) && is_array($saved['pending_ids'] ?? null)
                ? array_values(array_filter(array_map('strval', $saved['pending_ids'])))
                : [];

            // 1) Completar primero cualquier MLM pendiente del lote interrumpido previo.
            if ($pendingIds !== []) {
                $this->processPendingIdsWithMultiget($account, $pendingIds, $apply, $maxAttempts, $budget, $stats, $issues);
                if ($budget['stopped_reason'] !== null || $pendingIds !== []) {
                    if ($apply && $skuFilter === []) {
                        $this->saveCheckpoint($cpKey, [
                            'next_index' => $startIndex,
                            'pending_ids' => $pendingIds,
                        ]);
                    }

                    return;
                }
            }

            $nextIndex = $startIndex;

            for ($i = $startIndex; $i < $totalTargets; $i++) {
                if ($this->budgetExhausted($budget)) {
                    break;
                }

                if ($budget['max_items'] > 0 && $stats['skus_queried'] >= $budget['max_items']) {
                    $budget['stopped_reason'] = 'max_items_reached';
                    break;
                }

                $sku = $targets[$i]['sku'];
                $stats['skus_queried']++;

                $discoveredIds = $this->searchAllItemIdsBySellerSku($account, $sku, $maxAttempts, $budget, $stats, $issues);
                if ($budget['stopped_reason'] !== null) {
                    $nextIndex = $i;
                    break;
                }

                $nextIndex = $i + 1;

                if ($discoveredIds !== []) {
                    $pendingIds = $discoveredIds;
                    $this->processPendingIdsWithMultiget($account, $pendingIds, $apply, $maxAttempts, $budget, $stats, $issues);
                    if ($budget['stopped_reason'] !== null || $pendingIds !== []) {
                        break;
                    }
                }
            }

            if ($apply && $skuFilter === []) {
                if ($nextIndex >= $totalTargets && $pendingIds === [] && $budget['stopped_reason'] === null) {
                    Cache::forget($cpKey);
                } else {
                    $this->saveCheckpoint($cpKey, [
                        'next_index' => $nextIndex,
                        'pending_ids' => $pendingIds,
                    ]);
                }
            }

            if ($budget['stopped_reason'] !== null) {
                break;
            }
        }
    }

    /**
     * Modo scan (P1-01): checkpoint independiente por cuenta con `pending_ids` persistidos
     * para completar cada lote antes de avanzar `scroll_id`, y recuperación segura ante `scroll_id` expirado.
     *
     * @param  Collection<int, MeliAccount>  $accounts
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function runScanMode(
        Collection $accounts,
        bool $apply,
        bool $resume,
        string $scopeHash,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        foreach ($accounts as $account) {
            if ($this->budgetExhausted($budget)) {
                break;
            }

            if (! $this->ensureTokenWithinBudget($account, $budget, $stats, $issues)) {
                continue;
            }

            $cpKey = self::checkpointKey('scan', (int) $account->id, $scopeHash);
            $saved = $resume ? (Cache::get($cpKey) ?: []) : [];
            $scrollId = is_array($saved) && filled($saved['scroll_id'] ?? null) ? (string) $saved['scroll_id'] : null;
            $pendingIds = is_array($saved) && is_array($saved['pending_ids'] ?? null)
                ? array_values(array_filter(array_map('strval', $saved['pending_ids'])))
                : [];
            $completedAccountScan = false;

            // 1) Completar primero el lote pendiente antes de solicitar otra página de scroll_id.
            if ($pendingIds !== []) {
                $this->processPendingIdsWithMultiget($account, $pendingIds, $apply, $maxAttempts, $budget, $stats, $issues);
                if ($budget['stopped_reason'] !== null || $pendingIds !== []) {
                    if ($apply) {
                        $this->saveCheckpoint($cpKey, [
                            'scroll_id' => $scrollId,
                            'pending_ids' => $pendingIds,
                        ]);
                    }

                    return;
                }
            }

            // 2) Recorrer páginas scan de esta cuenta.
            while (true) {
                if ($this->budgetExhausted($budget)) {
                    if ($apply) {
                        $this->saveCheckpoint($cpKey, [
                            'scroll_id' => $scrollId,
                            'pending_ids' => [],
                        ]);
                    }

                    return;
                }

                $params = [
                    'search_type' => 'scan',
                    'limit' => self::SCAN_LIMIT,
                ];
                $usedScrollId = false;
                if (filled($scrollId)) {
                    $params['scroll_id'] = $scrollId;
                    $usedScrollId = true;
                }

                try {
                    $response = $this->requestWithBudget(
                        $account,
                        'get',
                        "/users/{$account->meli_user_id}/items/search",
                        $params,
                        $maxAttempts,
                        $budget,
                    );
                } catch (MeliApiRequestException $e) {
                    // Recuperación segura ante scroll_id expirado (HTTP 400/404 con scroll_id activo).
                    if ($usedScrollId && in_array($e->httpStatus(), [400, 404], true)) {
                        $stats['scroll_expired_recoveries']++;
                        $this->recordIssue(
                            $issues,
                            'scroll_id_expired',
                            $account,
                            null,
                            null,
                            'scroll_id expirado; se reinicia el cursor scan de la cuenta sin perder vínculos existentes.',
                        );
                        $scrollId = null;
                        if ($apply) {
                            Cache::forget($cpKey);
                        }
                        continue;
                    }

                    $this->handleApiException($e, $account, null, null, $budget, $stats, $issues);
                    if ($apply && $budget['stopped_reason'] !== null) {
                        $this->saveCheckpoint($cpKey, [
                            'scroll_id' => $scrollId,
                            'pending_ids' => [],
                        ]);
                    }

                    return;
                }

                $batch = $this->extractIdsFromSearchResponse($response->json('results', []));
                $nextScrollId = $response->json('scroll_id');
                $nextScrollId = filled($nextScrollId) ? (string) $nextScrollId : null;

                if ($batch === []) {
                    $completedAccountScan = true;
                    break;
                }

                // Procesar lote completo antes de avanzar scrollId.
                $pendingIds = $batch;
                $this->processPendingIdsWithMultiget($account, $pendingIds, $apply, $maxAttempts, $budget, $stats, $issues);

                if ($budget['stopped_reason'] !== null || $pendingIds !== []) {
                    // Guardar los MLM restantes del lote actual + el nextScrollId para continuar después de terminar el lote.
                    if ($apply) {
                        $this->saveCheckpoint($cpKey, [
                            'scroll_id' => $nextScrollId,
                            'pending_ids' => $pendingIds,
                        ]);
                    }

                    return;
                }

                // Lote 100% procesado -> avanzar al siguiente scroll_id.
                $scrollId = $nextScrollId;
                if (! filled($scrollId)) {
                    $completedAccountScan = true;
                    break;
                }
            }

            if ($apply && $completedAccountScan && $budget['stopped_reason'] === null) {
                Cache::forget($cpKey);
            }
        }
    }

    /**
     * Busca todos los ítems por seller_sku paginando offset/limit cuando hay múltiples resultados.
     *
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return list<string>
     */
    private function searchAllItemIdsBySellerSku(
        MeliAccount $account,
        string $sku,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        $collected = [];
        $offset = 0;

        while ($offset <= self::SKU_SEARCH_MAX_OFFSET) {
            if ($this->budgetExhausted($budget)) {
                break;
            }

            $params = [
                'seller_sku' => $sku,
                'limit' => self::SKU_SEARCH_LIMIT,
            ];
            if ($offset > 0) {
                $params['offset'] = $offset;
            }

            $response = $this->performGet(
                $account,
                "/users/{$account->meli_user_id}/items/search",
                $params,
                $maxAttempts,
                $budget,
                $stats,
                $issues,
                $sku,
            );

            if ($response === null) {
                break;
            }

            $batch = $this->extractIdsFromSearchResponse($response->json('results', []));
            foreach ($batch as $id) {
                $collected[$id] = $id;
            }

            $total = (int) $response->json('paging.total', count($batch));
            $offset += self::SKU_SEARCH_LIMIT;

            if (count($batch) < self::SKU_SEARCH_LIMIT || $offset >= $total) {
                break;
            }
        }

        return array_values($collected);
    }

    /**
     * Procesa un único sublote multiget (hasta $sliceLimit ítems) de $pendingIds y devuelve los IDs procesados.
     *
     * @param  list<string>  $pendingIds
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return list<string>
     */
    private function processOneMultigetSlice(
        MeliAccount $account,
        array &$pendingIds,
        int $sliceLimit,
        bool $apply,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        if ($pendingIds === [] || $this->budgetExhausted($budget)) {
            return [];
        }

        if ($budget['max_items'] > 0 && $budget['items_processed'] >= $budget['max_items']) {
            $budget['stopped_reason'] = 'max_items_reached';

            return [];
        }

        $take = max(1, min(self::MULTIGET_LIMIT, $sliceLimit));
        if ($budget['max_items'] > 0) {
            $remainingAllowance = max(1, $budget['max_items'] - $budget['items_processed']);
            $take = min($take, $remainingAllowance);
        }

        $chunk = array_slice($pendingIds, 0, $take);
        $response = $this->performGet(
            $account,
            '/items',
            ['ids' => implode(',', $chunk)],
            $maxAttempts,
            $budget,
            $stats,
            $issues,
            null,
            implode(',', $chunk),
        );

        if ($response === null) {
            if ($budget['stopped_reason'] !== null) {
                return [];
            }
            $pendingIds = array_slice($pendingIds, count($chunk));

            return $chunk;
        }

        $entries = $response->json();
        if (! is_array($entries)) {
            $stats['errors']++;
            $pendingIds = array_slice($pendingIds, count($chunk));

            return $chunk;
        }

        $processedIds = [];
        $processedInChunk = 0;
        foreach ($entries as $entry) {
            if ($budget['max_items'] > 0 && $budget['items_processed'] >= $budget['max_items']) {
                $budget['stopped_reason'] = 'max_items_reached';
                break;
            }

            $processedInChunk++;
            $code = (int) ($entry['code'] ?? 0);
            $item = $entry['body'] ?? null;

            if ($code !== 200 || ! is_array($item) || empty($item['id'])) {
                $stats['errors']++;
                continue;
            }

            $budget['items_processed']++;
            $stats['items_inspected']++;
            $processedIds[] = strtoupper(trim((string) $item['id']));

            $this->processDiscoveredItem($account, $item, $apply, $stats, $issues);
        }

        $consumed = $processedInChunk > 0 ? min(count($chunk), $processedInChunk) : count($chunk);
        $pendingIds = array_slice($pendingIds, $consumed);

        return $processedIds !== [] ? $processedIds : array_slice($chunk, 0, $consumed);
    }

    /**
     * Procesa una lista de MLM pendientes en sublotes multiget de hasta 20 ítems,
     * removiendo únicamente los ítems realmente inspeccionados para no perder pendientes al interrumpir.
     *
     * @param  list<string>  $pendingIds
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function processPendingIdsWithMultiget(
        MeliAccount $account,
        array &$pendingIds,
        bool $apply,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        while ($pendingIds !== []) {
            if ($this->budgetExhausted($budget)) {
                return;
            }

            if ($budget['max_items'] > 0 && $budget['items_processed'] >= $budget['max_items']) {
                $budget['stopped_reason'] = 'max_items_reached';

                return;
            }

            $this->processOneMultigetSlice($account, $pendingIds, self::MULTIGET_LIMIT, $apply, $maxAttempts, $budget, $stats, $issues);

            if ($budget['stopped_reason'] !== null) {
                return;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function processDiscoveredItem(
        MeliAccount $account,
        array $item,
        bool $apply,
        array &$stats,
        array &$issues,
    ): void {
        $mlm = strtoupper(trim((string) ($item['id'] ?? '')));
        if ($mlm === '') {
            $stats['errors']++;

            return;
        }

        // 1) Validar seller_id contra la cuenta propietaria.
        if (! $this->catalog->sellerMatchesAccount($item, $account)) {
            $stats['seller_mismatch']++;
            $this->recordIssue(
                $issues,
                'seller_mismatch',
                $account,
                $mlm,
                null,
                sprintf(
                    'seller_id remoto (%s) no coincide con cuenta #%d (%s).',
                    (string) ($item['seller_id'] ?? 'null'),
                    $account->id,
                    (string) $account->meli_user_id,
                ),
            );

            return;
        }

        // 2) Resolver seller_custom_field y SELLER_SKU, detectando conflictos en variaciones.
        $skuAnalysis = $this->catalog->analyzeItemSku($item);
        if ($skuAnalysis['status'] === TireMeliCatalogService::SKU_MISSING) {
            $stats['missing_sku']++;
            $this->recordIssue($issues, 'missing_sku', $account, $mlm, null, (string) $skuAnalysis['reason']);

            return;
        }

        if ($skuAnalysis['status'] !== TireMeliCatalogService::SKU_OK || ! is_string($skuAnalysis['sku'])) {
            $stats['sku_conflicts']++;
            $this->recordIssue($issues, $skuAnalysis['status'], $account, $mlm, null, (string) $skuAnalysis['reason']);

            return;
        }

        $sku = $skuAnalysis['sku'];

        // 3) Resolver contra el catálogo exclusivo de llantas y compuestos (sin SYSCOM/Beauty/Autopartes).
        $entity = $this->catalog->resolveTireEntityBySku($sku);

        if ($entity['status'] === TireMeliCatalogService::MATCH_UNKNOWN) {
            $stats['unknown_sku']++;
            $this->recordIssue($issues, 'unknown_sku', $account, $mlm, $sku, (string) $entity['reason']);

            return;
        }

        if ($entity['status'] === TireMeliCatalogService::MATCH_AMBIGUOUS || $entity['model'] === null) {
            $stats['ambiguous_sku']++;
            $this->recordIssue($issues, 'ambiguous_sku', $account, $mlm, $sku, (string) $entity['reason']);

            return;
        }

        // 4) P1-05: Verificar duplicados y conflictos con otras cuentas en toda la tabla meli_publications.
        $allForMlm = MeliPublication::query()
            ->where('mlm', $mlm)
            ->orderBy('id')
            ->get();

        $conflictAccount = $allForMlm->first(
            static fn (MeliPublication $row): bool => $row->meli_account_id !== null && (int) $row->meli_account_id !== (int) $account->id,
        );

        if ($conflictAccount !== null) {
            $stats['account_conflicts']++;
            $this->recordIssue(
                $issues,
                'account_conflict',
                $account,
                $mlm,
                $sku,
                sprintf(
                    'La publicación %s ya pertenece a meli_account_id=%d; se omite para cuenta #%d.',
                    $mlm,
                    (int) $conflictAccount->meli_account_id,
                    (int) $account->id,
                ),
            );

            return;
        }

        $sameUserRows = $allForMlm->where('user_id', $account->user_id)->values();
        if ($sameUserRows->count() > 1) {
            $stats['duplicate_publications']++;
            $this->recordIssue(
                $issues,
                'duplicate_publication',
                $account,
                $mlm,
                $sku,
                sprintf('Existen %d registros duplicados para %s en user_id=%d; se omite vinculación.', $sameUserRows->count(), $mlm, (int) $account->user_id),
            );

            return;
        }

        /** @var MeliPublication|null $existing */
        $existing = $sameUserRows->first();

        if ($existing === null) {
            $stats['linked_new']++;
        } else {
            $stats['linked_existing']++;
        }

        if ($entity['kind'] === TireMeliCatalogService::KIND_LLANTA) {
            $stats['matched_llantas']++;
        } else {
            $stats['matched_compuestos']++;
        }

        if (! $apply) {
            return;
        }

        // 5) P0-01: Upsert idempotente separando observación remota de confirmación de stock/precio.
        // NO tocamos last_sync_at (conserva su valor previo o null si es nueva) para no ocultar cambios pendientes.
        $publication = $existing ?? new MeliPublication();
        $publication->forceFill([
            'user_id' => $account->user_id,
            'meli_account_id' => $account->id,
            'sku' => $entity['sku'],
            'mlm' => $mlm,
            'source_mlm' => $publication->source_mlm,
            'status' => strtolower(trim((string) ($item['status'] ?? ''))),
            'sub_status' => $this->catalog->normalizeSubStatus($item),
            'permalink' => $item['permalink'] ?? $publication->permalink,
            'raw' => $this->catalog->buildDiscoveryRaw($item, is_array($publication->raw) ? $publication->raw : null, 'llantas-meli-discover'),
            'category_id' => $item['category_id'] ?? $publication->category_id,
            'pictures' => $item['pictures'] ?? $publication->pictures,
            'is_current' => true,
        ]);
        $publication->save();

        // 6) Compatibilidad con campo legacy MLM sin sobrescribir si ya apunta a otro MLM.
        $model = $entity['model'];
        if (blank($model->MLM)) {
            $model->MLM = $mlm;
            $model->save();
            $stats['legacy_mlm_populated']++;
        }
    }

    /**
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function ensureTokenWithinBudget(
        MeliAccount $account,
        array &$budget,
        array &$stats,
        array &$issues,
    ): bool {
        try {
            $remainingRequests = max(1, (int) $budget['max_requests'] - (int) $budget['requests_used']);
            $remainingSeconds = max(0, (int) floor((float) $budget['max_seconds'] - (microtime(true) - (float) $budget['started_at'])));
            $maxRetryDelay = min((int) $budget['max_retry_delay'], max(0, $remainingSeconds - 3));

            $this->api->ensureFreshAccessToken(
                $account,
                false,
                $this->makeBeforeAttemptCallback($budget),
                min(2, $remainingRequests),
                $maxRetryDelay,
            );

            return true;
        } catch (MeliApiRequestException $e) {
            if ($budget['stopped_reason'] !== null) {
                return false;
            }
            $stats['auth_errors']++;
            $this->recordIssue($issues, 'auth_error', $account, null, null, $this->api->sanitizeMessage($e->getMessage()));

            return false;
        } catch (Throwable $e) {
            $stats['auth_errors']++;
            $this->recordIssue($issues, 'auth_error', $account, null, null, $this->api->sanitizeMessage($e->getMessage()));

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function performGet(
        MeliAccount $account,
        string $path,
        array $params,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
        ?string $sku = null,
        ?string $mlm = null,
    ): ?\Illuminate\Http\Client\Response {
        try {
            return $this->requestWithBudget($account, 'get', $path, $params, $maxAttempts, $budget);
        } catch (MeliApiRequestException $e) {
            if ($budget['stopped_reason'] !== null && in_array($budget['stopped_reason'], ['max_requests_reached', 'max_seconds_reached', 'memory_limit_reached'], true)) {
                return null;
            }
            $this->handleApiException($e, $account, $mlm, $sku, $budget, $stats, $issues);

            return null;
        }
    }

    /**
     * Ejecuta una petición HTTP acotada al presupuesto real de intentos, tiempo dinámico por intento y Retry-After (P1-01).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $budget
     */
    private function requestWithBudget(
        MeliAccount $account,
        string $method,
        string $path,
        array $payload,
        int $maxAttempts,
        array &$budget,
    ): \Illuminate\Http\Client\Response {
        $remainingRequests = max(0, (int) $budget['max_requests'] - (int) $budget['requests_used']);
        if ($remainingRequests <= 0) {
            $budget['stopped_reason'] = 'max_requests_reached';
            throw new MeliApiRequestException('Presupuesto de peticiones HTTP agotado.', 0);
        }

        $effectiveAttempts = min($maxAttempts, $remainingRequests);
        $remainingSeconds = max(0, (int) floor((float) $budget['max_seconds'] - (microtime(true) - (float) $budget['started_at'])));
        if ($remainingSeconds <= 0) {
            $budget['stopped_reason'] = 'max_seconds_reached';
            throw new MeliApiRequestException('Presupuesto de tiempo agotado.', 0);
        }

        $timeoutSeconds = max(3, min(30, $remainingSeconds));
        $maxRetryDelay = min((int) $budget['max_retry_delay'], max(0, $remainingSeconds - 3));

        return $this->api->request(
            $account,
            $method,
            $path,
            $payload,
            maxAttempts: $effectiveAttempts,
            timeoutSeconds: $timeoutSeconds,
            maxRetryDelaySeconds: $maxRetryDelay,
            onHttpAttempt: $this->makeBeforeAttemptCallback($budget),
        );
    }

    /**
     * Valida presupuesto y recalcula timeout dinámico antes de CADA intento HTTP/OAuth (P1-01).
     *
     * @param  array<string, mixed>  $budget
     * @return callable(string): int
     */
    private function makeBeforeAttemptCallback(array &$budget): callable
    {
        return static function (string $kind) use (&$budget): int {
            if ($budget['requests_used'] >= $budget['max_requests']) {
                $budget['stopped_reason'] = 'max_requests_reached';
                throw new MeliApiRequestException('Presupuesto de peticiones HTTP agotado antes de intento '.$kind.'.', 0);
            }

            $remaining = (float) $budget['max_seconds'] - (microtime(true) - (float) $budget['started_at']);
            if ($remaining <= 0.0) {
                $budget['stopped_reason'] = 'max_seconds_reached';
                throw new MeliApiRequestException('Presupuesto de tiempo agotado antes de intento '.$kind.'.', 0);
            }

            $budget['requests_used']++;
            if ($kind === 'oauth_refresh') {
                $budget['oauth_refreshes']++;
            }

            return max(3, min(30, (int) floor($remaining)));
        };
    }

    /**
     * @param  mixed  $rawResults
     * @return list<string>
     */
    private function extractIdsFromSearchResponse(mixed $rawResults): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($id): string => strtoupper(trim((string) $id)),
            is_array($rawResults) ? $rawResults : [],
        ))));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveCheckpoint(string $key, array $payload): void
    {
        Cache::put($key, [
            ...$payload,
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(24));
    }

    /**
     * @param  list<string>  $skuFilter
     */
    private function scopeHash(?string $accountFilter, array $skuFilter): string
    {
        $cleanAccount = trim((string) $accountFilter);
        if ($cleanAccount === '' && $skuFilter === []) {
            return 'default';
        }

        sort($skuFilter);

        return substr(hash('sha256', $cleanAccount.'|'.implode(',', $skuFilter)), 0, 12);
    }

    /**
     * @param  list<string>  $skuFilter
     * @return list<array{kind: string, sku: string}>
     */
    private function collectTireSkuTargets(array $skuFilter): array
    {
        if ($skuFilter !== []) {
            $targets = [];
            foreach ($skuFilter as $sku) {
                $targets[] = ['kind' => 'filter', 'sku' => $sku];
            }

            return $targets;
        }

        $seen = [];
        $targets = [];

        Llanta::query()
            ->select(['id', 'sku'])
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$seen, &$targets): void {
                foreach ($rows as $row) {
                    $sku = $this->catalog->normalizeSku($row->sku);
                    $key = $this->catalog->canonicalSku($sku);
                    if ($key !== '' && ! isset($seen[$key])) {
                        $seen[$key] = true;
                        $targets[] = ['kind' => TireMeliCatalogService::KIND_LLANTA, 'sku' => $sku];
                    }
                }
            });

        ProductoCompuesto::query()
            ->select(['id', 'sku'])
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$seen, &$targets): void {
                foreach ($rows as $row) {
                    $sku = $this->catalog->normalizeSku($row->sku);
                    $key = $this->catalog->canonicalSku($sku);
                    if ($key !== '' && ! isset($seen[$key])) {
                        $seen[$key] = true;
                        $targets[] = ['kind' => TireMeliCatalogService::KIND_COMPUESTO, 'sku' => $sku];
                    }
                }
            });

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $budget
     */
    private function budgetExhausted(array &$budget): bool
    {
        if ($budget['stopped_reason'] !== null) {
            return true;
        }

        if ($budget['requests_used'] >= $budget['max_requests']) {
            $budget['stopped_reason'] = 'max_requests_reached';

            return true;
        }

        if ((microtime(true) - $budget['started_at']) >= $budget['max_seconds']) {
            $budget['stopped_reason'] = 'max_seconds_reached';

            return true;
        }

        if (memory_get_usage(true) >= $budget['memory_limit_bytes']) {
            $budget['stopped_reason'] = 'memory_limit_reached';

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function handleApiException(
        MeliApiRequestException $e,
        MeliAccount $account,
        ?string $mlm,
        ?string $sku,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        $httpStatus = $e->httpStatus();

        if ($httpStatus === 429) {
            $stats['rate_limited']++;
            $budget['stopped_reason'] = 'rate_limited_429';
            $this->recordIssue($issues, 'http_429', $account, $mlm, $sku, $e->getMessage());

            return;
        }

        if (in_array($httpStatus, [401, 403], true)) {
            $stats['auth_errors']++;
            $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $e->getMessage());

            return;
        }

        if ($httpStatus >= 500) {
            $stats['server_errors']++;
            $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $e->getMessage());

            return;
        }

        $stats['errors']++;
        $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $e->getMessage());
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     */
    private function recordIssue(
        array &$issues,
        string $type,
        MeliAccount $account,
        ?string $mlm,
        ?string $sku,
        string $message,
    ): void {
        if (count($issues) >= self::SAMPLE_LIMIT) {
            return;
        }

        $issues[] = [
            'type' => $type,
            'account_id' => (int) $account->id,
            'seller_id' => (string) $account->meli_user_id,
            'mlm' => $mlm,
            'sku' => $sku,
            'message' => $message,
        ];
    }

    /**
     * @return array<string, int|float>
     */
    private function emptyStats(): array
    {
        return [
            'accounts_checked' => 0,
            'skus_queried' => 0,
            'items_inspected' => 0,
            'linked_new' => 0,
            'linked_existing' => 0,
            'matched_llantas' => 0,
            'matched_compuestos' => 0,
            'legacy_mlm_populated' => 0,
            'unknown_sku' => 0,
            'ambiguous_sku' => 0,
            'missing_sku' => 0,
            'sku_conflicts' => 0,
            'seller_mismatch' => 0,
            'account_conflicts' => 0,
            'duplicate_publications' => 0,
            'scroll_expired_recoveries' => 0,
            'rate_limited' => 0,
            'auth_errors' => 0,
            'server_errors' => 0,
            'errors' => 0,
            'oauth_refreshes' => 0,
            'requests_used' => 0,
            'elapsed_seconds' => 0.0,
        ];
    }
}
