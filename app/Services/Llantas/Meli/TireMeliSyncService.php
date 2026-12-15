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

class TireMeliSyncService
{
    private const MULTIGET_LIMIT = 20;

    private const SAMPLE_LIMIT = 50;

    public const LOCK_KEY = 'llantas:meli:sync:lock';

    public const CHECKPOINT_KEY = 'llantas:meli:sync:checkpoint';

    public function __construct(
        private readonly MeliAccountApiClient $api,
        private readonly TireMeliCatalogService $catalog,
    ) {}

    public static function publicationLockKey(int $accountId, string $mlm): string
    {
        return sprintf('llantas:meli:pub:%d:%s', $accountId, strtoupper(trim($mlm)));
    }

    /**
     * Sincroniza stock y precio exclusivamente de llantas y productos compuestos hacia Mercado Libre.
     * Dry-run por defecto: requiere `apply => true` para emitir PUT a Mercado Libre.
     *
     * @param  array{
     *     apply?: bool,
     *     account?: ?string,
     *     skus?: list<string>,
     *     mlms?: list<string>,
     *     only_changed?: bool,
     *     max?: int,
     *     max_requests?: int,
     *     max_seconds?: int,
     *     memory_limit_mb?: int,
     *     resume?: bool,
     *     reset_checkpoint?: bool,
     *     max_attempts?: int,
     *     lock_ttl?: int
     * }  $options
     * @return array<string, mixed>
     */
    public function sync(array $options = []): array
    {
        $apply = (bool) ($options['apply'] ?? false);
        $accountFilter = isset($options['account']) ? trim((string) $options['account']) : null;
        $skuFilter = array_values(array_unique(array_filter(array_map(
            fn ($s): string => $this->catalog->normalizeSku((string) $s),
            (array) ($options['skus'] ?? []),
        ))));
        $mlmFilter = array_values(array_unique(array_filter(array_map(
            static fn ($m): string => strtoupper(trim((string) $m)),
            (array) ($options['mlms'] ?? []),
        ))));
        $onlyChanged = (bool) ($options['only_changed'] ?? false);
        $maxItems = max(0, (int) ($options['max'] ?? 50));
        $maxRequests = max(1, (int) ($options['max_requests'] ?? 120));
        $maxSeconds = max(5, (int) ($options['max_seconds'] ?? 120));
        $memoryLimitMb = max(64, (int) ($options['memory_limit_mb'] ?? (int) config('scheduler.llantas_meli_memory_limit_mb', 256)));
        $resume = (bool) ($options['resume'] ?? false);
        $resetCheckpoint = (bool) ($options['reset_checkpoint'] ?? false);
        $maxAttempts = max(1, min(5, (int) ($options['max_attempts'] ?? 2)));
        $lockTtl = max(30, (int) ($options['lock_ttl'] ?? max(120, $maxSeconds + 60)));

        if ($resetCheckpoint) {
            Cache::forget(self::CHECKPOINT_KEY);
        }

        $lock = Cache::lock(self::LOCK_KEY, $lockTtl);
        if (! $lock->get()) {
            return [
                'ok' => false,
                'locked' => true,
                'apply' => $apply,
                'message' => 'Ya existe una ejecución activa de llantas:meli-sync.',
                'stats' => $this->emptyStats(),
                'actions' => [],
                'issues' => [],
            ];
        }

        $startedAt = microtime(true);
        $stats = $this->emptyStats();
        $actions = [];
        $issues = [];

        try {
            $accounts = $this->catalog->resolveAccounts($accountFilter);
            if ($accounts->isEmpty()) {
                return [
                    'ok' => false,
                    'locked' => false,
                    'apply' => $apply,
                    'message' => 'No se encontraron cuentas de Mercado Libre con credenciales activas.',
                    'stats' => $stats,
                    'actions' => [],
                    'issues' => [],
                ];
            }

            $accountsById = $accounts->keyBy('id');
            $stats['accounts_checked'] = $accounts->count();

            $tireSkus = $this->loadTireCatalogSkus($skuFilter);
            if ($tireSkus === []) {
                return [
                    'ok' => true,
                    'locked' => false,
                    'apply' => $apply,
                    'stopped_reason' => null,
                    'partial_run' => false,
                    'stats' => $stats,
                    'actions' => [],
                    'issues' => [],
                ];
            }

            $lastPublicationId = 0;
            $useCheckpoint = $resume && $skuFilter === [] && $mlmFilter === [];
            if ($useCheckpoint) {
                $saved = Cache::get(self::CHECKPOINT_KEY);
                if (is_array($saved) && isset($saved['last_publication_id']) && is_int($saved['last_publication_id'])) {
                    $lastPublicationId = $saved['last_publication_id'];
                }
            }

            $publications = $this->loadCandidatePublications(
                $accountsById->keys()->map(static fn ($id): int => (int) $id)->all(),
                $tireSkus,
                $mlmFilter,
                $lastPublicationId,
                $maxItems > 0 ? $maxItems * 2 : 500,
            );

            // Si con checkpoint no quedaron filas al final, reiniciamos para el siguiente ciclo.
            if ($publications->isEmpty() && $useCheckpoint && $lastPublicationId > 0) {
                Cache::forget(self::CHECKPOINT_KEY);
                $lastPublicationId = 0;
            }

            $budget = [
                'started_at' => $startedAt,
                'requests_used' => 0,
                'max_requests' => $maxRequests,
                'max_seconds' => $maxSeconds,
                'memory_limit_bytes' => $memoryLimitMb * 1024 * 1024,
                'evaluated' => 0,
                'max_items' => $maxItems,
                'stopped_reason' => null,
            ];

            $cursorId = $lastPublicationId;
            $blockedAccountIds = [];

            // Agrupar por cuenta para consultas multiget GET /items?ids=... de hasta 20 ítems.
            foreach ($publications->groupBy('meli_account_id') as $accountId => $accountPublications) {
                /** @var MeliAccount|null $account */
                $account = $accountsById->get((int) $accountId);
                if (! $account) {
                    continue;
                }

                if (isset($blockedAccountIds[(int) $account->id])) {
                    continue;
                }

                if ($this->budgetExhausted($budget)) {
                    break;
                }

                try {
                    $this->api->ensureFreshAccessToken($account);
                } catch (Throwable $e) {
                    $stats['auth_errors']++;
                    $blockedAccountIds[(int) $account->id] = true;
                    $this->recordIssue($issues, 'auth_error', $account, null, null, $e->getMessage());
                    continue;
                }

                foreach ($accountPublications->chunk(self::MULTIGET_LIMIT) as $chunk) {
                    if ($this->budgetExhausted($budget) || isset($blockedAccountIds[(int) $account->id])) {
                        break;
                    }

                    // Pre-filtrar publicaciones locales válidas antes de consultar ML.
                    $eligibleChunk = [];
                    foreach ($chunk as $pub) {
                        if ($budget['max_items'] > 0 && $budget['evaluated'] >= $budget['max_items']) {
                            $budget['stopped_reason'] = 'max_items_reached';
                            break 2;
                        }

                        $entity = $this->catalog->resolveTireEntityBySku((string) $pub->sku);
                        if ($entity['status'] === TireMeliCatalogService::MATCH_AMBIGUOUS) {
                            $stats['skipped_ambiguous']++;
                            $cursorId = max($cursorId, (int) $pub->id);
                            $this->recordIssue($issues, 'ambiguous_sku', $account, (string) $pub->mlm, (string) $pub->sku, (string) $entity['reason']);
                            continue;
                        }

                        if ($entity['status'] !== TireMeliCatalogService::MATCH_EXACT || $entity['model'] === null) {
                            $stats['skipped_unknown_sku']++;
                            $cursorId = max($cursorId, (int) $pub->id);
                            continue;
                        }

                        if ($onlyChanged && ! $this->hasPendingLocalChange($pub, $entity['model'])) {
                            $stats['skipped_unchanged']++;
                            $cursorId = max($cursorId, (int) $pub->id);
                            continue;
                        }

                        $price = round((float) ($entity['model']->precio_ML ?? 0), 2);
                        if ($price <= 0) {
                            $stats['skipped_invalid_price']++;
                            $cursorId = max($cursorId, (int) $pub->id);
                            $this->recordIssue($issues, 'invalid_price', $account, (string) $pub->mlm, $entity['sku'], 'precio_ML <= 0.');
                            continue;
                        }

                        $eligibleChunk[] = [
                            'publication' => $pub,
                            'entity' => $entity,
                        ];
                    }

                    if ($eligibleChunk === []) {
                        continue;
                    }

                    $mlms = array_values(array_unique(array_map(
                        static fn (array $entry): string => strtoupper(trim((string) $entry['publication']->mlm)),
                        $eligibleChunk,
                    )));

                    $remoteByMlm = $this->fetchFreshRemoteItems($account, $mlms, $maxAttempts, $budget, $stats, $issues, $blockedAccountIds);
                    if ($budget['stopped_reason'] !== null || isset($blockedAccountIds[(int) $account->id])) {
                        break;
                    }

                    foreach ($eligibleChunk as $entry) {
                        if ($this->budgetExhausted($budget) || isset($blockedAccountIds[(int) $account->id])) {
                            break 2;
                        }

                        if ($budget['max_items'] > 0 && $budget['evaluated'] >= $budget['max_items']) {
                            $budget['stopped_reason'] = 'max_items_reached';
                            break 2;
                        }

                        /** @var MeliPublication $pub */
                        $pub = $entry['publication'];
                        $entity = $entry['entity'];
                        $mlm = strtoupper(trim((string) $pub->mlm));

                        $budget['evaluated']++;
                        $stats['evaluated']++;

                        $remoteItem = $remoteByMlm[$mlm] ?? null;
                        if (! is_array($remoteItem)) {
                            $stats['errors']++;
                            $this->recordIssue($issues, 'remote_fetch_missing', $account, $mlm, $entity['sku'], 'No se obtuvo detalle remoto actualizado para el ítem.');
                            continue;
                        }

                        $this->evaluateAndSyncItem(
                            $account,
                            $pub,
                            $entity,
                            $remoteItem,
                            $apply,
                            $maxAttempts,
                            $budget,
                            $stats,
                            $actions,
                            $issues,
                            $blockedAccountIds,
                        );

                        if ($budget['stopped_reason'] === null) {
                            $cursorId = max($cursorId, (int) $pub->id);
                        }
                    }
                }
            }

            if ($useCheckpoint) {
                if ($budget['stopped_reason'] === null) {
                    Cache::forget(self::CHECKPOINT_KEY);
                } elseif ($cursorId > 0) {
                    Cache::put(self::CHECKPOINT_KEY, [
                        'last_publication_id' => $cursorId,
                        'updated_at' => now()->toIso8601String(),
                    ], now()->addHours(24));
                }
            }

            $stats['requests_used'] = $budget['requests_used'];
            $stats['elapsed_seconds'] = round(microtime(true) - $startedAt, 2);

            Log::info('LLANTAS MELI SYNC: resumen', [
                'apply' => $apply,
                'only_changed' => $onlyChanged,
                'stopped_reason' => $budget['stopped_reason'],
                'stats' => $stats,
            ]);

            return [
                'ok' => true,
                'locked' => false,
                'apply' => $apply,
                'stopped_reason' => $budget['stopped_reason'],
                'partial_run' => $budget['stopped_reason'] !== null,
                'stats' => $stats,
                'actions' => $actions,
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
     * Evalúa una publicación contra su estado remoto fresco y emite PUT solo si hay diferencias válidas.
     *
     * @param  array{status:string,kind:?string,tipo:?string,sku:string,model:Llanta|ProductoCompuesto|null,reason:?string}  $entity
     * @param  array<string, mixed>  $remoteItem
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $actions
     * @param  list<array<string, mixed>>  $issues
     * @param  array<int, bool>  $blockedAccountIds
     */
    private function evaluateAndSyncItem(
        MeliAccount $account,
        MeliPublication $pub,
        array $entity,
        array $remoteItem,
        bool $apply,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$actions,
        array &$issues,
        array &$blockedAccountIds,
    ): void {
        $mlm = strtoupper(trim((string) $pub->mlm));
        $sku = $entity['sku'];
        /** @var Llanta|ProductoCompuesto $model */
        $model = $entity['model'];

        // 1) Validar seller_id contra la cuenta propietaria.
        if (! $this->catalog->sellerMatchesAccount($remoteItem, $account)) {
            $stats['skipped_seller_mismatch']++;
            $this->recordIssue($issues, 'seller_mismatch', $account, $mlm, $sku, 'seller_id remoto no coincide con la cuenta propietaria.');

            return;
        }

        // 2) Validar SKU remoto sin conflictos ni ambigüedad.
        $skuAnalysis = $this->catalog->analyzeItemSku($remoteItem);
        if (in_array($skuAnalysis['status'], [TireMeliCatalogService::SKU_CONFLICT, TireMeliCatalogService::SKU_VARIATION_CONFLICT], true)) {
            $stats['skipped_ambiguous']++;
            $this->recordIssue($issues, $skuAnalysis['status'], $account, $mlm, $sku, (string) $skuAnalysis['reason']);

            return;
        }

        if ($skuAnalysis['status'] === TireMeliCatalogService::SKU_OK
            && $this->catalog->canonicalSku($skuAnalysis['sku']) !== $this->catalog->canonicalSku($sku)) {
            $stats['skipped_ambiguous']++;
            $this->recordIssue(
                $issues,
                'remote_sku_mismatch',
                $account,
                $mlm,
                $sku,
                sprintf('SKU remoto (%s) difiere del SKU local vinculado (%s).', (string) $skuAnalysis['sku'], $sku),
            );

            return;
        }

        // 3) Inspeccionar restricciones remotas: estado, variaciones, FULL, multialmacén y ownership de Inventory.
        $restrictions = $this->catalog->inspectRemoteRestrictions($remoteItem, $account, $mlm);

        if (! $restrictions['allows_put']) {
            $stats['skipped_status']++;
            $this->recordIssue($issues, 'status_not_writable', $account, $mlm, $sku, implode(' ', $restrictions['reasons']));

            return;
        }

        if ($restrictions['has_variations']) {
            $stats['skipped_variations']++;
            $this->recordIssue($issues, 'has_variations', $account, $mlm, $sku, implode(' ', $restrictions['reasons']));

            return;
        }

        if ($restrictions['is_full']) {
            $stats['full_stock_protected']++;
        }
        if ($restrictions['is_multi_warehouse']) {
            $stats['multi_warehouse_protected']++;
        }
        if ($restrictions['inventory_owns_stock']) {
            $stats['inventory_owned_stock_protected']++;
        }

        // 4) Calcular estado deseado respetando reglas existentes de precio manual, compuestos y pausa/reactivación.
        // Nunca interpretamos remote available_quantity=1 como prueba del stock físico local.
        $targetPrice = round((float) $model->precio_ML, 2);
        $localStock = max(0, (int) $model->stock);
        $remoteStatus = $restrictions['status'];
        $remoteQty = is_numeric($remoteItem['available_quantity'] ?? null) ? (int) $remoteItem['available_quantity'] : null;
        $remotePrice = is_numeric($remoteItem['price'] ?? null) ? round((float) $remoteItem['price'], 2) : null;

        $targetStock = $localStock;
        $targetStatus = null;

        if ($entity['kind'] === TireMeliCatalogService::KIND_LLANTA && $restrictions['can_write_stock']) {
            $pauseAt = max(0, (int) config('services.meli.pause_llantas_when_stock_equals', 1));
            if ($pauseAt > 0 && $localStock === $pauseAt) {
                $targetStock = max(1, $localStock);
                $targetStatus = 'paused';
            } elseif ($pauseAt > 0 && $localStock > $pauseAt && $remoteStatus === 'paused') {
                $targetStatus = 'active';
            }
        }

        // 5) Construir payload mínimo únicamente con los campos que realmente cambian respecto al estado remoto fresco.
        $payload = [];

        if ($restrictions['can_write_price'] && ($remotePrice === null || ! $this->catalog->pricesEqual($remotePrice, $targetPrice))) {
            $payload['price'] = $targetPrice;
        }

        if ($restrictions['can_write_stock'] && ($remoteQty === null || $remoteQty !== $targetStock)) {
            $payload['available_quantity'] = $targetStock;
        }

        if ($targetStatus !== null && $targetStatus !== $remoteStatus) {
            $payload['status'] = $targetStatus;
        }

        // Si no hay diferencias reales, omitir PUT.
        if ($payload === []) {
            $stats['skipped_noop']++;
            if ($apply) {
                $this->refreshLocalPublicationSnapshot($account, $pub, $remoteItem, 'llantas-meli-sync-noop');
            }

            return;
        }

        $actionRecord = [
            'account_id' => (int) $account->id,
            'seller_id' => (string) $account->meli_user_id,
            'mlm' => $mlm,
            'sku' => $sku,
            'kind' => $entity['kind'],
            'tipo' => $entity['tipo'],
            'price_mode' => (string) ($model->price_mode ?? 'auto'),
            'remote' => [
                'status' => $remoteStatus,
                'available_quantity' => $remoteQty,
                'price' => $remotePrice,
            ],
            'payload' => $payload,
            'applied' => false,
        ];

        // Dry-run por defecto: jamás emitir PUT ni modificar BD.
        if (! $apply) {
            $stats['would_update']++;
            $this->recordAction($actions, $actionRecord);

            return;
        }

        // 6) Protección contra escrituras concurrentes por publicación.
        $pubLock = Cache::lock(self::publicationLockKey((int) $account->id, $mlm), 60);
        if (! $pubLock->get()) {
            $stats['skipped_locked']++;
            $this->recordIssue($issues, 'publication_locked', $account, $mlm, $sku, 'Otra corrida está escribiendo esta publicación.');

            return;
        }

        try {
            $budget['requests_used']++;
            $response = $this->api->request(
                $account,
                'put',
                '/items/'.rawurlencode($mlm),
                $payload,
                maxAttempts: $maxAttempts,
            );

            $updatedItem = $response->json();
            if (is_array($updatedItem) && ! empty($updatedItem['id'])) {
                $this->refreshLocalPublicationSnapshot($account, $pub, $updatedItem, 'llantas-meli-sync-put');
            } else {
                $pub->forceFill(['last_sync_at' => now()])->save();
            }

            $stats['updated']++;
            $actionRecord['applied'] = true;
            $actionRecord['http_status'] = $response->status();
            $this->recordAction($actions, $actionRecord);
        } catch (MeliApiRequestException $e) {
            $this->handleApiException($e, $account, $mlm, $sku, $budget, $stats, $issues, $blockedAccountIds);
        } finally {
            try {
                $pubLock->release();
            } catch (Throwable) {
                // Best-effort release.
            }
        }
    }

    /**
     * @param  list<string>  $mlms
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @param  array<int, bool>  $blockedAccountIds
     * @return array<string, array<string, mixed>>
     */
    private function fetchFreshRemoteItems(
        MeliAccount $account,
        array $mlms,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
        array &$blockedAccountIds,
    ): array {
        if ($mlms === []) {
            return [];
        }

        $budget['requests_used']++;

        try {
            $response = $this->api->request(
                $account,
                'get',
                '/items',
                ['ids' => implode(',', $mlms)],
                maxAttempts: $maxAttempts,
            );
        } catch (MeliApiRequestException $e) {
            $this->handleApiException($e, $account, implode(',', $mlms), null, $budget, $stats, $issues, $blockedAccountIds);

            return [];
        }

        $entries = $response->json();
        if (! is_array($entries)) {
            $stats['errors']++;

            return [];
        }

        $items = [];
        foreach ($entries as $entry) {
            $code = (int) ($entry['code'] ?? 0);
            $body = $entry['body'] ?? null;
            if ($code === 200 && is_array($body) && ! empty($body['id'])) {
                $id = strtoupper(trim((string) $body['id']));
                $items[$id] = $body;
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function refreshLocalPublicationSnapshot(
        MeliAccount $account,
        MeliPublication $pub,
        array $item,
        string $source,
    ): void {
        $pub->forceFill([
            'meli_account_id' => $account->id,
            'status' => strtolower(trim((string) ($item['status'] ?? $pub->status ?? ''))),
            'sub_status' => $this->catalog->normalizeSubStatus($item),
            'permalink' => $item['permalink'] ?? $pub->permalink,
            'last_sync_at' => now(),
            'raw' => $this->catalog->buildPublicationRaw($item, is_array($pub->raw) ? $pub->raw : null, $source),
            'category_id' => $item['category_id'] ?? $pub->category_id,
            'pictures' => $item['pictures'] ?? $pub->pictures,
            'is_current' => true,
        ])->save();
    }

    private function hasPendingLocalChange(MeliPublication $pub, Llanta|ProductoCompuesto $model): bool
    {
        if ($pub->last_sync_at === null) {
            return true;
        }

        if ($model->updated_at !== null && $model->updated_at->greaterThan($pub->last_sync_at)) {
            return true;
        }

        return false;
    }

    /**
     * Carga el conjunto de SKUs pertenecientes exclusivamente a llantas y compuestos.
     * Garantiza aislamiento total frente a SYSCOM, Beauty y Autopartes.
     *
     * @param  list<string>  $skuFilter
     * @return list<string>
     */
    private function loadTireCatalogSkus(array $skuFilter): array
    {
        if ($skuFilter !== []) {
            return $skuFilter;
        }

        $llantaSkus = Llanta::query()
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->pluck('sku')
            ->map(fn ($s): string => $this->catalog->normalizeSku((string) $s))
            ->filter()
            ->all();

        $compuestoSkus = ProductoCompuesto::query()
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->pluck('sku')
            ->map(fn ($s): string => $this->catalog->normalizeSku((string) $s))
            ->filter()
            ->all();

        return array_values(array_unique(array_merge($llantaSkus, $compuestoSkus)));
    }

    /**
     * @param  list<int>  $accountIds
     * @param  list<string>  $tireSkus
     * @param  list<string>  $mlmFilter
     * @return Collection<int, MeliPublication>
     */
    private function loadCandidatePublications(
        array $accountIds,
        array $tireSkus,
        array $mlmFilter,
        int $afterId,
        int $limit,
    ): Collection {
        if ($accountIds === [] || $tireSkus === []) {
            return collect();
        }

        return MeliPublication::query()
            ->whereIn('meli_account_id', $accountIds)
            ->where('is_current', true)
            ->whereIn('sku', $tireSkus)
            ->when($mlmFilter !== [], static fn ($q) => $q->whereIn('mlm', $mlmFilter))
            ->when($afterId > 0, static fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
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
     * @param  array<int, bool>  $blockedAccountIds
     */
    private function handleApiException(
        MeliApiRequestException $e,
        MeliAccount $account,
        ?string $mlm,
        ?string $sku,
        array &$budget,
        array &$stats,
        array &$issues,
        array &$blockedAccountIds,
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
            $blockedAccountIds[(int) $account->id] = true;
            $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $e->getMessage());

            return;
        }

        if ($httpStatus >= 500) {
            $stats['server_errors']++;
            $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $e->getMessage());

            return;
        }

        $stats['failed']++;
        $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $e->getMessage());
    }

    /**
     * @param  list<array<string, mixed>>  $actions
     * @param  array<string, mixed>  $record
     */
    private function recordAction(array &$actions, array $record): void
    {
        if (count($actions) >= self::SAMPLE_LIMIT) {
            return;
        }

        $actions[] = $record;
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
            'evaluated' => 0,
            'would_update' => 0,
            'updated' => 0,
            'skipped_noop' => 0,
            'skipped_unchanged' => 0,
            'skipped_status' => 0,
            'skipped_variations' => 0,
            'skipped_ambiguous' => 0,
            'skipped_unknown_sku' => 0,
            'skipped_seller_mismatch' => 0,
            'skipped_invalid_price' => 0,
            'skipped_locked' => 0,
            'full_stock_protected' => 0,
            'multi_warehouse_protected' => 0,
            'inventory_owned_stock_protected' => 0,
            'rate_limited' => 0,
            'auth_errors' => 0,
            'server_errors' => 0,
            'failed' => 0,
            'errors' => 0,
            'requests_used' => 0,
            'elapsed_seconds' => 0.0,
        ];
    }
}
