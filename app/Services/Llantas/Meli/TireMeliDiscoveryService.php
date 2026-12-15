<?php

declare(strict_types=1);

namespace App\Services\Llantas\Meli;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class TireMeliDiscoveryService
{
    private const MULTIGET_LIMIT = 20;

    private const SCAN_LIMIT = 100;

    private const SAMPLE_LIMIT = 50;

    private const LOCK_KEY = 'llantas:meli:discover:lock';

    public const CHECKPOINT_KEY_SKU = 'llantas:meli:discover:checkpoint:sku';

    public const CHECKPOINT_KEY_SCAN = 'llantas:meli:discover:checkpoint:scan';

    public function __construct(
        private readonly MeliAccountApiClient $api,
        private readonly TireMeliCatalogService $catalog,
    ) {}

    /**
     * Ejecuta el descubrimiento y vinculación de publicaciones de llantas y compuestos.
     * Nunca realiza PUT ni modifica stock/precio en Mercado Libre.
     * Nunca marca publicaciones como obsoletas en recorridos parciales.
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
     *     max_attempts?: int,
     *     lock_ttl?: int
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
        $mode = strtolower(trim((string) ($options['mode'] ?? 'sku'))) === 'scan' ? 'scan' : 'sku';
        $resume = (bool) ($options['resume'] ?? false);
        $resetCheckpoint = (bool) ($options['reset_checkpoint'] ?? false);
        $maxAttempts = max(1, min(5, (int) ($options['max_attempts'] ?? 2)));
        $lockTtl = max(30, (int) ($options['lock_ttl'] ?? max(120, $maxSeconds + 60)));

        $checkpointKey = $mode === 'scan' ? self::CHECKPOINT_KEY_SCAN : self::CHECKPOINT_KEY_SKU;
        if ($resetCheckpoint) {
            Cache::forget($checkpointKey);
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
        $stoppedReason = null;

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

            $stats['accounts_checked'] = $accounts->count();

            $budget = [
                'started_at' => $startedAt,
                'requests_used' => 0,
                'max_requests' => $maxRequests,
                'max_seconds' => $maxSeconds,
                'memory_limit_bytes' => $memoryLimitMb * 1024 * 1024,
                'items_processed' => 0,
                'max_items' => $maxItems,
                'stopped_reason' => null,
            ];

            if ($mode === 'scan') {
                $this->runScanMode($accounts, $apply, $resume, $maxAttempts, $checkpointKey, $budget, $stats, $issues);
            } else {
                $this->runSkuMode($accounts, $skuFilter, $apply, $resume, $maxAttempts, $checkpointKey, $budget, $stats, $issues);
            }

            $stoppedReason = $budget['stopped_reason'];
            $stats['requests_used'] = $budget['requests_used'];
            $stats['elapsed_seconds'] = round(microtime(true) - $startedAt, 2);

            Log::info('LLANTAS MELI DISCOVER: resumen', [
                'apply' => $apply,
                'mode' => $mode,
                'stopped_reason' => $stoppedReason,
                'stats' => $stats,
            ]);

            return [
                'ok' => true,
                'locked' => false,
                'apply' => $apply,
                'mode' => $mode,
                'stopped_reason' => $stoppedReason,
                'partial_run' => $stoppedReason !== null,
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
     * @param  \Illuminate\Support\Collection<int, MeliAccount>  $accounts
     * @param  list<string>  $skuFilter
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function runSkuMode(
        \Illuminate\Support\Collection $accounts,
        array $skuFilter,
        bool $apply,
        bool $resume,
        int $maxAttempts,
        string $checkpointKey,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        $targets = $this->collectTireSkuTargets($skuFilter);
        if ($targets === []) {
            return;
        }

        $startIndex = 0;
        if ($resume && $skuFilter === []) {
            $saved = Cache::get($checkpointKey);
            if (is_array($saved) && isset($saved['next_index']) && is_int($saved['next_index'])) {
                $startIndex = $saved['next_index'] < count($targets) ? $saved['next_index'] : 0;
            }
        }

        $totalTargets = count($targets);
        $nextIndex = $startIndex;

        for ($i = $startIndex; $i < $totalTargets; $i++) {
            if ($this->budgetExhausted($budget)) {
                break;
            }

            if ($budget['max_items'] > 0 && $stats['skus_queried'] >= $budget['max_items']) {
                $budget['stopped_reason'] = 'max_items_reached';
                break;
            }

            $target = $targets[$i];
            $sku = $target['sku'];
            $stats['skus_queried']++;
            $nextIndex = $i + 1;

            foreach ($accounts as $account) {
                if ($this->budgetExhausted($budget)) {
                    $nextIndex = $i;
                    break 2;
                }

                try {
                    $this->api->ensureFreshAccessToken($account);
                } catch (Throwable $e) {
                    $stats['auth_errors']++;
                    $this->recordIssue($issues, 'auth_error', $account, null, $sku, $e->getMessage());
                    continue;
                }

                $discoveredIds = $this->searchItemIdsBySellerSku($account, $sku, $maxAttempts, $budget, $stats, $issues);
                if ($budget['stopped_reason'] !== null) {
                    $nextIndex = $i;
                    break 2;
                }

                if ($discoveredIds === []) {
                    continue;
                }

                $this->fetchAndProcessItemIds($account, $discoveredIds, $apply, $maxAttempts, $budget, $stats, $issues);
                if ($budget['stopped_reason'] !== null) {
                    $nextIndex = $i;
                    break 2;
                }
            }
        }

        if ($skuFilter === []) {
            if ($nextIndex >= $totalTargets && $budget['stopped_reason'] === null) {
                Cache::forget($checkpointKey);
            } else {
                Cache::put($checkpointKey, [
                    'next_index' => $nextIndex,
                    'updated_at' => now()->toIso8601String(),
                ], now()->addHours(24));
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, MeliAccount>  $accounts
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function runScanMode(
        \Illuminate\Support\Collection $accounts,
        bool $apply,
        bool $resume,
        int $maxAttempts,
        string $checkpointKey,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        $checkpoint = $resume ? (Cache::get($checkpointKey) ?: []) : [];
        $savedAccountId = is_array($checkpoint) ? ($checkpoint['account_id'] ?? null) : null;
        $savedScrollId = is_array($checkpoint) ? ($checkpoint['scroll_id'] ?? null) : null;
        $foundSavedAccount = $savedAccountId === null;

        foreach ($accounts as $account) {
            if (! $foundSavedAccount) {
                if ((int) $account->id === (int) $savedAccountId) {
                    $foundSavedAccount = true;
                } else {
                    continue;
                }
            }

            if ($this->budgetExhausted($budget)) {
                break;
            }

            try {
                $this->api->ensureFreshAccessToken($account);
            } catch (Throwable $e) {
                $stats['auth_errors']++;
                $this->recordIssue($issues, 'auth_error', $account, null, null, $e->getMessage());
                continue;
            }

            $scrollId = ((int) $account->id === (int) $savedAccountId) ? $savedScrollId : null;

            do {
                if ($this->budgetExhausted($budget)) {
                    Cache::put($checkpointKey, [
                        'account_id' => (int) $account->id,
                        'scroll_id' => $scrollId,
                        'updated_at' => now()->toIso8601String(),
                    ], now()->addHours(24));

                    return;
                }

                $params = [
                    'search_type' => 'scan',
                    'limit' => self::SCAN_LIMIT,
                ];
                if (filled($scrollId)) {
                    $params['scroll_id'] = $scrollId;
                }

                $budget['requests_used']++;
                try {
                    $response = $this->api->request(
                        $account,
                        'get',
                        "/users/{$account->meli_user_id}/items/search",
                        $params,
                        maxAttempts: $maxAttempts,
                    );
                } catch (MeliApiRequestException $e) {
                    $this->handleApiException($e, $account, null, null, $budget, $stats, $issues);
                    if ($budget['stopped_reason'] !== null) {
                        Cache::put($checkpointKey, [
                            'account_id' => (int) $account->id,
                            'scroll_id' => $scrollId,
                            'updated_at' => now()->toIso8601String(),
                        ], now()->addHours(24));

                        return;
                    }
                    break;
                }

                $batch = array_values(array_unique(array_filter(array_map(
                    static fn ($id): string => strtoupper(trim((string) $id)),
                    (array) $response->json('results', []),
                ))));

                $nextScrollId = $response->json('scroll_id');

                if ($batch !== []) {
                    $this->fetchAndProcessItemIds($account, $batch, $apply, $maxAttempts, $budget, $stats, $issues);
                }

                if ($budget['stopped_reason'] !== null) {
                    Cache::put($checkpointKey, [
                        'account_id' => (int) $account->id,
                        'scroll_id' => $nextScrollId,
                        'updated_at' => now()->toIso8601String(),
                    ], now()->addHours(24));

                    return;
                }

                $scrollId = $nextScrollId;
            } while ($batch !== [] && filled($scrollId));

            $savedScrollId = null;
        }

        if ($budget['stopped_reason'] === null) {
            Cache::forget($checkpointKey);
        }
    }

    /**
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @return list<string>
     */
    private function searchItemIdsBySellerSku(
        MeliAccount $account,
        string $sku,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): array {
        $budget['requests_used']++;

        try {
            $response = $this->api->request(
                $account,
                'get',
                "/users/{$account->meli_user_id}/items/search",
                ['seller_sku' => $sku],
                maxAttempts: $maxAttempts,
            );
        } catch (MeliApiRequestException $e) {
            $this->handleApiException($e, $account, null, $sku, $budget, $stats, $issues);

            return [];
        }

        $results = (array) $response->json('results', []);

        return array_values(array_unique(array_filter(array_map(
            static fn ($id): string => strtoupper(trim((string) $id)),
            $results,
        ))));
    }

    /**
     * @param  list<string>  $itemIds
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function fetchAndProcessItemIds(
        MeliAccount $account,
        array $itemIds,
        bool $apply,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
    ): void {
        foreach (array_chunk($itemIds, self::MULTIGET_LIMIT) as $chunk) {
            if ($this->budgetExhausted($budget)) {
                return;
            }

            $budget['requests_used']++;
            try {
                $response = $this->api->request(
                    $account,
                    'get',
                    '/items',
                    ['ids' => implode(',', $chunk)],
                    maxAttempts: $maxAttempts,
                );
            } catch (MeliApiRequestException $e) {
                $this->handleApiException($e, $account, implode(',', $chunk), null, $budget, $stats, $issues);
                if ($budget['stopped_reason'] !== null) {
                    return;
                }
                continue;
            }

            $entries = $response->json();
            if (! is_array($entries)) {
                $stats['errors']++;
                continue;
            }

            foreach ($entries as $entry) {
                if ($budget['max_items'] > 0 && $budget['items_processed'] >= $budget['max_items']) {
                    $budget['stopped_reason'] = 'max_items_reached';

                    return;
                }

                $code = (int) ($entry['code'] ?? 0);
                $item = $entry['body'] ?? null;

                if ($code !== 200 || ! is_array($item) || empty($item['id'])) {
                    $stats['errors']++;
                    continue;
                }

                $budget['items_processed']++;
                $stats['items_inspected']++;

                $this->processDiscoveredItem($account, $item, $apply, $stats, $issues);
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

        // 4) Verificar aislamiento por cuenta en meli_publications.
        $existing = MeliPublication::query()
            ->where('user_id', $account->user_id)
            ->where('mlm', $mlm)
            ->first();

        if ($existing !== null && $existing->meli_account_id !== null && (int) $existing->meli_account_id !== (int) $account->id) {
            $stats['account_conflicts']++;
            $this->recordIssue(
                $issues,
                'account_conflict',
                $account,
                $mlm,
                $sku,
                sprintf(
                    'La publicación %s ya está asignada a meli_account_id=%d; se omite para cuenta #%d.',
                    $mlm,
                    (int) $existing->meli_account_id,
                    (int) $account->id,
                ),
            );

            return;
        }

        $isNew = $existing === null;
        if ($isNew) {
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

        // 5) Upsert idempotente y aislado por cuenta en meli_publications.
        // Preserva múltiples publicaciones del mismo SKU (nunca desactiva publicaciones hermanas).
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
            'last_sync_at' => now(),
            'raw' => $this->catalog->buildPublicationRaw($item, is_array($publication->raw) ? $publication->raw : null, 'llantas-meli-discover'),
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
            'rate_limited' => 0,
            'auth_errors' => 0,
            'server_errors' => 0,
            'errors' => 0,
            'requests_used' => 0,
            'elapsed_seconds' => 0.0,
        ];
    }
}
