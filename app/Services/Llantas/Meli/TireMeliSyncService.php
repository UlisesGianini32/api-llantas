<?php

declare(strict_types=1);

namespace App\Services\Llantas\Meli;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class TireMeliSyncService
{
    private const MULTIGET_LIMIT = 20;

    private const SAMPLE_LIMIT = 50;

    public const LOCK_KEY = 'llantas:meli:sync:lock';

    private readonly TireMeliItemReader $itemReader;

    public function __construct(
        private readonly MeliAccountApiClient $api,
        private readonly TireMeliCatalogService $catalog,
        ?TireMeliItemReader $itemReader = null,
    ) {
        $this->itemReader = $itemReader ?? new TireMeliItemReader($this->api);
    }

    public static function publicationLockKey(int $accountId, string $mlm): string
    {
        return sprintf('llantas:meli:pub:%d:%s', $accountId, strtoupper(trim($mlm)));
    }

    public static function checkpointKey(int $accountId, string $scopeHash = 'default'): string
    {
        return sprintf('llantas:meli:sync:checkpoint:acc:%d:%s', $accountId, $scopeHash);
    }

    /**
     * Sincroniza stock y precio exclusivamente de llantas y productos compuestos hacia Mercado Libre.
     * - Dry-run por defecto: requiere `apply => true` para emitir PUT y actualizar BD/checkpoints.
     * - Checkpoints independientes por cuenta y alcance, con paginación round-robin estable por ID.
     * - Verifica respuesta de PUT, relectura fresca local contra concurrencia, y protege pausas manuales.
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
     *     confirm_reset_checkpoint?: bool,
     *     max_attempts?: int,
     *     max_retry_delay?: int,
     *     sql_chunk_size?: int,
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
        $confirmReset = (bool) ($options['confirm_reset_checkpoint'] ?? false);
        $maxAttempts = max(1, min(5, (int) ($options['max_attempts'] ?? 2)));
        $maxRetryDelay = max(0, min(15, (int) ($options['max_retry_delay'] ?? 5)));
        $sqlChunkSize = max(1, min(50, (int) ($options['sql_chunk_size'] ?? self::MULTIGET_LIMIT)));
        $lockTtl = max(60, (int) ($options['lock_ttl'] ?? max(120, $maxSeconds + 60)));

        // P1-02: --reset-checkpoint en dry-run requiere confirmación explícita.
        if ($resetCheckpoint && ! $apply && ! $confirmReset) {
            return [
                'ok' => false,
                'outcome' => 'invalid_options',
                'locked' => false,
                'apply' => false,
                'stopped_reason' => null,
                'partial_run' => false,
                'message' => 'En modo dry-run no se reinician checkpoints operativos. Use --apply o --confirm-reset-checkpoint para confirmar explícitamente.',
                'stats' => $this->emptyStats(),
                'actions' => [],
                'issues' => [],
            ];
        }

        $lock = Cache::lock(self::LOCK_KEY, $lockTtl);
        if (! $lock->get()) {
            return [
                'ok' => false,
                'outcome' => 'locked',
                'locked' => true,
                'apply' => $apply,
                'stopped_reason' => null,
                'partial_run' => false,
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
        $scopeHash = $this->scopeHash($onlyChanged, $accountFilter, $skuFilter, $mlmFilter);

        try {
            $accounts = $this->catalog->resolveAccounts($accountFilter);
            if ($accounts->isEmpty()) {
                return [
                    'ok' => false,
                    'outcome' => 'invalid_options',
                    'locked' => false,
                    'apply' => $apply,
                    'stopped_reason' => null,
                    'partial_run' => false,
                    'message' => 'No se encontraron cuentas de Mercado Libre con credenciales activas.',
                    'stats' => $stats,
                    'actions' => [],
                    'issues' => [],
                ];
            }

            if ($resetCheckpoint && ($apply || $confirmReset)) {
                foreach ($accounts as $account) {
                    Cache::forget(self::checkpointKey((int) $account->id, $scopeHash));
                }
            }

            $stats['accounts_checked'] = $accounts->count();

            $tireSkus = $this->loadTireCatalogSkus($skuFilter);
            if ($tireSkus === []) {
                return [
                    'ok' => true,
                    'outcome' => 'no_matches',
                    'locked' => false,
                    'apply' => $apply,
                    'stopped_reason' => null,
                    'partial_run' => false,
                    'message' => null,
                    'stats' => $stats,
                    'actions' => [],
                    'issues' => [],
                ];
            }

            $useCheckpoint = $resume && $skuFilter === [] && $mlmFilter === [];

            $budget = [
                'started_at' => $startedAt,
                'requests_used' => 0,
                'oauth_refreshes' => 0,
                'max_requests' => $maxRequests,
                'max_seconds' => $maxSeconds,
                'max_retry_delay' => $maxRetryDelay,
                'memory_limit_bytes' => $memoryLimitMb * 1024 * 1024,
                'evaluated' => 0,
                'max_items' => $maxItems,
                'stopped_reason' => null,
                'critical_failure_kind' => null,
            ];

            // Estado independiente por cuenta para round-robin justo (evita inanición de cuenta secundaria).
            $accountStates = [];
            foreach ($accounts as $account) {
                $accId = (int) $account->id;
                $cpKey = self::checkpointKey($accId, $scopeHash);
                $cursor = 0;
                if ($useCheckpoint) {
                    $saved = Cache::get($cpKey);
                    if (is_array($saved) && isset($saved['last_publication_id']) && is_int($saved['last_publication_id'])) {
                        $cursor = $saved['last_publication_id'];
                    }
                }
                $accountStates[$accId] = [
                    'account' => $account,
                    'cp_key' => $cpKey,
                    'cursor' => $cursor,
                    'exhausted' => false,
                    'completed_full_pass' => false,
                    'blocked' => false,
                    'token_checked' => false,
                ];
            }

            $round = 0;
            while (! $this->budgetExhausted($budget)) {
                $anyActive = false;
                $round++;

                foreach (array_keys($accountStates) as $accId) {
                    if ($accountStates[$accId]['exhausted'] || $accountStates[$accId]['blocked']) {
                        continue;
                    }

                    if ($this->budgetExhausted($budget)) {
                        break 2;
                    }

                    $anyActive = true;
                    /** @var MeliAccount $account */
                    $account = $accountStates[$accId]['account'];

                    if (! $accountStates[$accId]['token_checked']) {
                        $accountStates[$accId]['token_checked'] = true;
                        if (! $this->ensureTokenWithinBudget($account, $budget, $stats, $issues)) {
                            $accountStates[$accId]['blocked'] = true;
                            continue;
                        }
                    }

                    // Fetch $sqlChunkSize + 1 para distinguir fin de lote vs fin real de tabla (P0-02).
                    $rows = $this->loadAccountPublicationsChunk(
                        $accId,
                        $tireSkus,
                        $mlmFilter,
                        $accountStates[$accId]['cursor'],
                        $sqlChunkSize + 1,
                    );

                    $hasMoreRows = $rows->count() > $sqlChunkSize;
                    $chunk = $hasMoreRows ? $rows->slice(0, $sqlChunkSize)->values() : $rows->values();

                    if ($chunk->isEmpty()) {
                        $accountStates[$accId]['exhausted'] = true;
                        $accountStates[$accId]['completed_full_pass'] = true;
                        continue;
                    }

                    $eligibleEntries = [];
                    // P0-02: Registrar resolución por ID y avanzar cursor SOLO sobre prefijo contiguo resuelto.
                    $resolvedInChunk = [];
                    $stoppedMidChunk = false;

                    foreach ($chunk as $pub) {
                        $pubId = (int) $pub->id;

                        if ($this->budgetExhausted($budget)) {
                            $stoppedMidChunk = true;
                            break;
                        }

                        if ($budget['max_items'] > 0 && ($budget['evaluated'] + count($eligibleEntries)) >= $budget['max_items']) {
                            $budget['stopped_reason'] = 'max_items_reached';
                            $stoppedMidChunk = true;
                            break;
                        }

                        $entity = $this->catalog->resolveTireEntityBySku((string) $pub->sku);
                        if ($entity['status'] === TireMeliCatalogService::MATCH_AMBIGUOUS) {
                            $stats['skipped_ambiguous']++;
                            $resolvedInChunk[$pubId] = true;
                            $this->recordIssue($issues, 'ambiguous_sku', $account, (string) $pub->mlm, (string) $pub->sku, (string) $entity['reason']);
                            continue;
                        }

                        if ($entity['status'] !== TireMeliCatalogService::MATCH_EXACT || $entity['model'] === null) {
                            $stats['skipped_unknown_sku']++;
                            $resolvedInChunk[$pubId] = true;
                            continue;
                        }

                        if ($onlyChanged && ! $this->hasPendingLocalChange($pub, $entity['model'], (string) $entity['kind'])) {
                            $stats['skipped_unchanged']++;
                            $resolvedInChunk[$pubId] = true;
                            continue;
                        }

                        $price = round((float) ($entity['model']->precio_ML ?? 0), 2);
                        if ($price <= 0) {
                            $stats['skipped_invalid_price']++;
                            $resolvedInChunk[$pubId] = true;
                            $this->recordIssue($issues, 'invalid_price', $account, (string) $pub->mlm, $entity['sku'], 'precio_ML <= 0.');
                            continue;
                        }

                        $eligibleEntries[] = [
                            'publication' => $pub,
                            'entity' => $entity,
                        ];
                    }

                    if ($eligibleEntries !== []) {
                        // Soportar chunks SQL > 20 dividiendo los multiget GET /items?ids=... en sublotes de 20.
                        foreach (array_chunk($eligibleEntries, self::MULTIGET_LIMIT) as $entryBatch) {
                            if ($this->budgetExhausted($budget) || $accountStates[$accId]['blocked']) {
                                $stoppedMidChunk = true;
                                break;
                            }

                            $mlms = array_values(array_unique(array_map(
                                static fn (array $entry): string => strtoupper(trim((string) $entry['publication']->mlm)),
                                $entryBatch,
                            )));

                            $fetch = $this->fetchFreshRemoteItems($account, $mlms, $apply, $maxAttempts, $budget, $stats, $issues, $accountStates[$accId]);
                            $remoteByMlm = $fetch['items'];
                            $definitiveErrorSet = array_flip($fetch['definitive_error_ids']);
                            $unprocessedSet = array_flip($fetch['unprocessed_ids']);

                            // P1-02: En --apply, si la cuenta quedó bloqueada por autorización o error crítico durante la lectura del lote,
                            // NO emitir ningún PUT para esta cuenta (ni siquiera sobre ítems ya descargados) y conservar checkpoints.
                            $criticalBatchBlock = $accountStates[$accId]['blocked']
                                || $fetch['account_blocked']
                                || in_array($fetch['failure_kind'], ['auth_error', 'deprecated_endpoint', 'identity_mismatch'], true);

                            if ($apply && $criticalBatchBlock) {
                                $accountStates[$accId]['blocked'] = true;
                                $stoppedMidChunk = true;
                                break;
                            }

                            if ($remoteByMlm === [] && $definitiveErrorSet === [] && ($accountStates[$accId]['blocked'] || $budget['stopped_reason'] !== null || $fetch['failure_kind'] !== null)) {
                                // Error global/auth/429/budget/transitorio en GET sin ningún ítem resuelto: NO avanzar cursor.
                                $stoppedMidChunk = true;
                                break;
                            }

                            foreach ($entryBatch as $entry) {
                                /** @var MeliPublication $pub */
                                $pub = $entry['publication'];
                                $pubId = (int) $pub->id;
                                $entity = $entry['entity'];
                                $mlm = strtoupper(trim((string) $pub->mlm));

                                if (isset($unprocessedSet[$mlm])) {
                                    // Ítem no consultado por 429/auth/5xx/presupuesto/mismatch: detener aquí sin avanzar cursor.
                                    $stoppedMidChunk = true;
                                    break 2;
                                }

                                if ($apply && ($this->budgetExhausted($budget) || $accountStates[$accId]['blocked'])) {
                                    $stoppedMidChunk = true;
                                    break 2;
                                }

                                if (! $apply && ($this->budgetExhausted($budget) || $accountStates[$accId]['blocked'])) {
                                    // En dry-run permitimos previsualizar ítems ya descargados, pero jamás avanzar sobre no descargados.
                                    if (! isset($remoteByMlm[$mlm]) && ! isset($definitiveErrorSet[$mlm])) {
                                        $stoppedMidChunk = true;
                                        break 2;
                                    }
                                }

                                if ($budget['max_items'] > 0 && $budget['evaluated'] >= $budget['max_items']) {
                                    $budget['stopped_reason'] = 'max_items_reached';
                                    $stoppedMidChunk = true;
                                    break 2;
                                }

                                if (isset($definitiveErrorSet[$mlm])) {
                                    // Error definitivo (404/400): avanzar sobre este ítem para evitar bucle infinito.
                                    $budget['evaluated']++;
                                    $stats['evaluated']++;
                                    $resolvedInChunk[$pubId] = true;
                                    continue;
                                }

                                $remoteItem = $remoteByMlm[$mlm] ?? null;
                                if (! is_array($remoteItem)) {
                                    // Sin detalle remoto y sin error definitivo -> conservar pendiente y pausar esta cuenta en la corrida actual.
                                    $accountStates[$accId]['blocked'] = true;
                                    $stoppedMidChunk = true;
                                    break 2;
                                }

                                $budget['evaluated']++;
                                $stats['evaluated']++;

                                $shouldMarkResolved = $this->evaluateAndSyncItem(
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
                                    $accountStates[$accId],
                                );

                                if ($shouldMarkResolved) {
                                    $resolvedInChunk[$pubId] = true;
                                } else {
                                    $stoppedMidChunk = true;
                                    break 2;
                                }
                            }

                            if ($fetch['failure_kind'] !== null || $accountStates[$accId]['blocked'] || $budget['stopped_reason'] !== null) {
                                $stoppedMidChunk = true;
                                break;
                            }
                        }
                    }

                    // P0-02: Avanzar cursor monotónicamente SOLO sobre el prefijo contiguo resuelto del chunk.
                    $allChunkResolved = true;
                    foreach ($chunk as $pub) {
                        $pubId = (int) $pub->id;
                        if (! ($resolvedInChunk[$pubId] ?? false)) {
                            $allChunkResolved = false;
                            break;
                        }
                        $accountStates[$accId]['cursor'] = $pubId;
                    }

                    if ($allChunkResolved && ! $stoppedMidChunk && ! $hasMoreRows) {
                        $accountStates[$accId]['exhausted'] = true;
                        $accountStates[$accId]['completed_full_pass'] = true;
                    }

                    unset($rows, $chunk, $eligibleEntries);
                }

                if (! $anyActive) {
                    break;
                }

                if ($round % 5 === 0) {
                    gc_collect_cycles();
                }
            }

            // P0-02 y P1-02: Persistir checkpoints independientes por cuenta SOLO en --apply.
            if ($apply && $useCheckpoint) {
                foreach ($accountStates as $state) {
                    if ($state['completed_full_pass'] && ! $state['blocked']) {
                        Cache::forget($state['cp_key']);
                    } elseif ($state['cursor'] > 0) {
                        Cache::put($state['cp_key'], [
                            'last_publication_id' => (int) $state['cursor'],
                            'updated_at' => now()->toIso8601String(),
                        ], now()->addHours(24));
                    }
                }
            }

            $stats['requests_used'] = $budget['requests_used'];
            $stats['oauth_refreshes'] = $budget['oauth_refreshes'];
            $stats['elapsed_seconds'] = round(microtime(true) - $startedAt, 2);

            $resolution = $this->resolveRunOutcome($budget, $stats);

            Log::info('LLANTAS MELI SYNC: resumen', [
                'apply' => $apply,
                'only_changed' => $onlyChanged,
                'ok' => $resolution['ok'],
                'outcome' => $resolution['outcome'],
                'stopped_reason' => $resolution['stopped_reason'],
                'stats' => $stats,
            ]);

            return [
                'ok' => $resolution['ok'],
                'outcome' => $resolution['outcome'],
                'locked' => false,
                'apply' => $apply,
                'stopped_reason' => $resolution['stopped_reason'],
                'partial_run' => $resolution['partial_run'],
                'message' => $resolution['message'],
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
     * Retorna `true` si el cursor puede avanzar de forma segura más allá de esta publicación,
     * o `false` si se detuvo por rate-limit/auth/lock y debe retomarse en la siguiente corrida.
     *
     * @param  array{status:string,kind:?string,tipo:?string,sku:string,model:Llanta|ProductoCompuesto|null,reason:?string}  $entity
     * @param  array<string, mixed>  $remoteItem
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $actions
     * @param  list<array<string, mixed>>  $issues
     * @param  array<string, mixed>  $accountState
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
        array &$accountState,
    ): bool {
        $mlm = strtoupper(trim((string) $pub->mlm));
        $sku = $entity['sku'];
        /** @var Llanta|ProductoCompuesto $model */
        $model = $entity['model'];

        // 0) P0-01 (defensa adicional): exigir igualdad exacta entre MLM local y body.id remoto antes de evaluar o escribir.
        $remoteId = strtoupper(trim((string) ($remoteItem['id'] ?? '')));
        if ($remoteId === '' || $remoteId !== $mlm) {
            $stats['identity_mismatches']++;
            $stats['errors']++;
            $accountState['blocked'] = true;
            $budget['critical_failure_kind'] ??= 'identity_mismatch';
            $this->recordIssue(
                $issues,
                'remote_item_id_mismatch',
                $account,
                $mlm,
                $sku,
                sprintf('Identidad remota inconsistente en sync: esperado=%s recibido=%s; se aborta evaluación sin PUT.', $mlm, $remoteId !== '' ? $remoteId : 'null'),
                '/items/'.rawurlencode($mlm),
            );

            return false;
        }

        // 1) Validar duplicados activos en meli_publications para el mismo MLM (P1-05).
        $activeDuplicates = MeliPublication::query()
            ->where('mlm', $mlm)
            ->where('is_current', true)
            ->count();
        if ($activeDuplicates > 1) {
            $stats['skipped_ambiguous']++;
            $this->recordIssue($issues, 'duplicate_publication', $account, $mlm, $sku, 'Existen múltiples registros is_current=true para el mismo MLM.');

            return true;
        }

        // 2) Validar seller_id contra la cuenta propietaria.
        if (! $this->catalog->sellerMatchesAccount($remoteItem, $account)) {
            $stats['skipped_seller_mismatch']++;
            $this->recordIssue($issues, 'seller_mismatch', $account, $mlm, $sku, 'seller_id remoto no coincide con la cuenta propietaria.');

            return true;
        }

        // 3) P1-05: Exigir SKU remoto presente, sin conflictos y coincidente con el vínculo local.
        $skuAnalysis = $this->catalog->analyzeItemSku($remoteItem);
        if ($skuAnalysis['status'] !== TireMeliCatalogService::SKU_OK || ! is_string($skuAnalysis['sku'])) {
            $stats['skipped_ambiguous']++;
            $this->recordIssue($issues, $skuAnalysis['status'], $account, $mlm, $sku, (string) $skuAnalysis['reason']);

            return true;
        }

        if ($this->catalog->canonicalSku($skuAnalysis['sku']) !== $this->catalog->canonicalSku($sku)) {
            $stats['skipped_ambiguous']++;
            $this->recordIssue(
                $issues,
                'remote_sku_mismatch',
                $account,
                $mlm,
                $sku,
                sprintf('SKU remoto (%s) difiere del SKU local vinculado (%s).', $skuAnalysis['sku'], $sku),
            );

            return true;
        }

        // 4) Inspeccionar restricciones remotas: estado, variaciones, FULL, multialmacén, User Product y ownership Inventory.
        $restrictions = $this->catalog->inspectRemoteRestrictions($remoteItem, $account, $mlm);

        if (! $restrictions['allows_put']) {
            $stats['skipped_status']++;
            $this->recordIssue($issues, 'status_not_writable', $account, $mlm, $sku, implode(' ', $restrictions['reasons']));

            return true;
        }

        if ($restrictions['has_variations']) {
            $stats['skipped_variations']++;
            $this->recordIssue($issues, 'has_variations', $account, $mlm, $sku, implode(' ', $restrictions['reasons']));

            return true;
        }

        if ($restrictions['is_full']) {
            $stats['full_stock_protected']++;
        }
        if ($restrictions['is_multi_warehouse'] || $restrictions['is_user_product_managed']) {
            $stats['multi_warehouse_protected']++;
        }
        if ($restrictions['inventory_owns_stock']) {
            $stats['inventory_owned_stock_protected']++;
        }

        // 5) Calcular estado deseado respetando precio manual, compuestos y pausa/reactivación (P0-03: protección estricta de pausas manuales).
        $tireSyncMeta = $this->catalog->extractTireSyncMeta(is_array($pub->raw) ? $pub->raw : null);
        $targetPrice = round((float) $model->precio_ML, 2);
        $localStock = max(0, (int) $model->stock);
        $remoteStatus = $restrictions['status'];
        $remoteQty = $restrictions['stock_comparable'] ? (int) $remoteItem['available_quantity'] : null;
        $remotePrice = is_numeric($remoteItem['price'] ?? null) ? round((float) $remoteItem['price'], 2) : null;

        $targetStock = $localStock;
        $targetStatus = null;
        $wasPausedBySync = (bool) ($tireSyncMeta['paused_by_sync'] ?? false);
        // Por defecto conservamos el origen previo; SOLO cambia a true tras confirmar PUT active -> paused.
        $pausedBySyncFlag = $wasPausedBySync;
        $willTransitionToPaused = false;

        if ($entity['kind'] === TireMeliCatalogService::KIND_LLANTA && $restrictions['stock_comparable']) {
            $pauseAt = max(0, (int) config('services.meli.pause_llantas_when_stock_equals', 1));
            if ($pauseAt > 0 && $localStock === $pauseAt) {
                $targetStock = max(1, $localStock);
                if ($remoteStatus === 'active') {
                    // Transición automática legítima active -> paused; paused_by_sync se confirmará solo tras PUT verificado.
                    $targetStatus = 'paused';
                    $willTransitionToPaused = true;
                } else {
                    // Ya estaba pausada (posiblemente manual): conservar su origen previo sin marcar paused_by_sync=true.
                    $pausedBySyncFlag = $wasPausedBySync;
                }
            } elseif ($pauseAt > 0 && $localStock > $pauseAt && $remoteStatus === 'paused') {
                // P0-03: Proteger pausas manuales; solo reactivar si fue pausada por nuestro sync o por out_of_stock.
                if ($this->catalog->isAutoReactivatablePause($remoteItem, $tireSyncMeta)) {
                    $targetStatus = 'active';
                    $pausedBySyncFlag = false;
                } else {
                    $stats['manual_pauses_protected']++;
                    $pausedBySyncFlag = false;
                    $this->recordIssue($issues, 'manual_pause_protected', $account, $mlm, $sku, 'Publicación pausada manualmente; se omite reactivación automática.');
                }
            } elseif ($remoteStatus === 'active') {
                $pausedBySyncFlag = false;
            }
        }

        // 6) Construir payload mínimo únicamente con los campos que cambian respecto al estado remoto fresco.
        // P1-01: Nunca enviar available_quantity si el stock no es provadamente editable y comparable.
        $payload = [];

        if ($restrictions['can_write_price'] && ($remotePrice === null || ! $this->catalog->pricesEqual($remotePrice, $targetPrice))) {
            $payload['price'] = $targetPrice;
        }

        if ($restrictions['stock_comparable'] && $remoteQty !== $targetStock) {
            $payload['available_quantity'] = $targetStock;
        }

        if ($targetStatus !== null && $targetStatus !== $remoteStatus) {
            $payload['status'] = $targetStatus;
        }

        $confirmationFields = [
            'confirmed_price' => $targetPrice,
            'confirmed_stock' => $restrictions['stock_comparable'] ? $targetStock : null,
            'confirmed_status' => $targetStatus ?? $remoteStatus,
            'confirmed_local_updated_at' => $model->updated_at?->toDateTimeString(),
            'paused_by_sync' => $pausedBySyncFlag,
        ];

        // Sin diferencias reales -> omitir PUT y confirmar estado en --apply.
        if ($payload === []) {
            $stats['skipped_noop']++;
            if ($apply) {
                $this->persistConfirmedSnapshot($account, $pub, $remoteItem, 'llantas-meli-sync-noop', $confirmationFields);
            }

            return true;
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

        // Dry-run por defecto: cero PUTs, cero escrituras BD, cero mutación de checkpoints.
        if (! $apply) {
            $stats['would_update']++;
            $this->recordAction($actions, $actionRecord);

            return true;
        }

        // P1-02 (defensa adicional): jamás emitir PUT si la cuenta fue bloqueada o el presupuesto se agotó.
        if (($accountState['blocked'] ?? false) === true || $this->budgetExhausted($budget)) {
            return false;
        }

        // 7) Lock por publicación con TTL suficiente para la duración del PUT (P1-03 / P1-05).
        $pubLockTtl = max(60, min(180, (int) $budget['max_seconds'] + 30));
        $pubLock = Cache::lock(self::publicationLockKey((int) $account->id, $mlm), $pubLockTtl);
        if (! $pubLock->get()) {
            $stats['skipped_locked']++;
            $accountState['blocked'] = true;
            $this->recordIssue($issues, 'publication_locked', $account, $mlm, $sku, 'Otra corrida está escribiendo esta publicación.');

            return false;
        }

        try {
            // P1-05: Relectura fresca local justo antes del PUT para evitar enviar stock/precio obsoleto si corrió una importación o venta.
            $freshModel = $model->fresh();
            if (! $freshModel
                || max(0, (int) $freshModel->stock) !== $localStock
                || ! $this->catalog->pricesEqual(round((float) $freshModel->precio_ML, 2), $targetPrice)) {
                $stats['skipped_stale_local']++;
                $this->recordIssue($issues, 'stale_local_state', $account, $mlm, $sku, 'El stock o precio local cambió durante la evaluación; se aborta PUT para reintentar con valor fresco.');
                $this->persistFailedSnapshot($account, $pub, $remoteItem, 'llantas-meli-sync-stale', TireMeliCatalogService::CONFIRMATION_PENDING, 'Cambio local concurrente detectado antes de PUT.');

                return true;
            }

            // P1-01: Nunca reintentar ciegamente PUT ante 5xx/429/ConnectionException (solo permite 1 refresh+reintento seguro si 401).
            $response = $this->requestWithBudget(
                $account,
                'put',
                '/items/'.rawurlencode($mlm),
                $payload,
                2,
                $budget,
                false,
            );

            $updatedItem = $response->json();
            if (! is_array($updatedItem) || empty($updatedItem['id'])) {
                $stats['unverified_puts']++;
                $this->recordIssue($issues, 'put_unverified', $account, $mlm, $sku, 'PUT devolvió HTTP 200 sin cuerpo de ítem verificable.');
                $this->persistFailedSnapshot($account, $pub, $remoteItem, 'llantas-meli-sync-unverified', TireMeliCatalogService::CONFIRMATION_UNVERIFIED, 'Respuesta PUT sin payload verificable.');

                return true;
            }

            // P1-01 / P1-05: Verificar identidad del ítem, seller_id/SKU y campos enviados antes de confirmar.
            $verification = $this->catalog->verifyPutResponse($payload, $updatedItem, $mlm, $account, $sku);
            if (! $verification['verified']) {
                $msg = 'Respuesta PUT no coincide con lo enviado: '.implode('; ', $verification['mismatches']);
                $stats['unverified_puts']++;
                $this->recordIssue($issues, 'put_unverified', $account, $mlm, $sku, $msg);
                $this->persistFailedSnapshot($account, $pub, $updatedItem, 'llantas-meli-sync-unverified', TireMeliCatalogService::CONFIRMATION_UNVERIFIED, $msg);

                return true;
            }

            // P0-03: Solo marcar paused_by_sync=true cuando una transición active -> paused fue efectivamente aplicada y verificada.
            if ($willTransitionToPaused) {
                $confirmationFields['paused_by_sync'] = true;
            }
            $confirmationFields['confirmed_local_updated_at'] = $freshModel->updated_at?->toDateTimeString();
            $this->persistConfirmedSnapshot($account, $pub, $updatedItem, 'llantas-meli-sync-put', $confirmationFields);

            $stats['updated']++;
            $actionRecord['applied'] = true;
            $actionRecord['http_status'] = $response->status();
            $this->recordAction($actions, $actionRecord);

            return true;
        } catch (MeliApiRequestException $e) {
            if (in_array($budget['stopped_reason'], ['max_requests_reached', 'max_seconds_reached', 'memory_limit_reached'], true)) {
                return false;
            }

            $this->handleApiException($e, $account, $mlm, $sku, $budget, $stats, $issues, $accountState, '/items/'.rawurlencode($mlm));

            // Marcar retry_pending para errores transitorios (429 / 5xx) sin perder evidencia.
            if ($e->httpStatus() === 429 || $e->httpStatus() >= 500 || $e->httpStatus() === 0) {
                $this->persistFailedSnapshot($account, $pub, $remoteItem, 'llantas-meli-sync-error', TireMeliCatalogService::CONFIRMATION_FAILED, $e->getMessage());
            }

            // Si nos detuvimos por 429 o 401/403, no avanzar el cursor más allá de este ítem.
            if ($budget['stopped_reason'] !== null || $accountState['blocked']) {
                return false;
            }

            return true;
        } finally {
            try {
                $pubLock->release();
            } catch (Throwable) {
                // Best-effort release.
            }
        }
    }

    /**
     * Determina si una publicación tiene cambios pendientes respecto a su última CONFIRMACIÓN efectiva
     * (P0-01). No depende de `last_sync_at` genérico: redescubrir una publicación nunca borra un cambio pendiente.
     */
    public function hasPendingLocalChange(MeliPublication $pub, Llanta|ProductoCompuesto $model, string $entityKind): bool
    {
        $raw = is_array($pub->raw) ? $pub->raw : [];
        $meta = $this->catalog->extractTireSyncMeta($raw);

        if (($meta['confirmation_state'] ?? null) !== TireMeliCatalogService::CONFIRMATION_CONFIRMED) {
            return true;
        }

        if (empty($meta['confirmed_at']) || ($meta['retry_pending'] ?? false) === true) {
            return true;
        }

        $targetPrice = round((float) $model->precio_ML, 2);
        if (! is_numeric($meta['confirmed_price'] ?? null)
            || ! $this->catalog->pricesEqual((float) $meta['confirmed_price'], $targetPrice)) {
            return true;
        }

        $localStock = max(0, (int) $model->stock);
        $desiredStock = $localStock;
        if ($entityKind === TireMeliCatalogService::KIND_LLANTA) {
            $pauseAt = max(0, (int) config('services.meli.pause_llantas_when_stock_equals', 1));
            if ($pauseAt > 0 && $localStock === $pauseAt) {
                $desiredStock = max(1, $localStock);
            }
        }

        if (array_key_exists('confirmed_stock', $meta) && $meta['confirmed_stock'] !== null) {
            if ((int) $meta['confirmed_stock'] !== $desiredStock) {
                return true;
            }
        }

        if (! empty($meta['confirmed_local_updated_at']) && $model->updated_at !== null) {
            try {
                if ($model->updated_at->greaterThan(Carbon::parse((string) $meta['confirmed_local_updated_at']))) {
                    return true;
                }
            } catch (Throwable) {
                return true;
            }
        }

        // Si una observación remota posterior (discover/reconcile) ya detectó discrepancia visible en raw['item'].
        $observedItem = MeliPublication::itemArrayFromRaw($raw);
        if ($observedItem !== []) {
            if (is_numeric($observedItem['price'] ?? null)
                && ! $this->catalog->pricesEqual((float) $observedItem['price'], $targetPrice)) {
                return true;
            }
            if (array_key_exists('confirmed_stock', $meta)
                && $meta['confirmed_stock'] !== null
                && is_numeric($observedItem['available_quantity'] ?? null)
                && (int) $observedItem['available_quantity'] !== $desiredStock) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lee estado remoto fresco mediante TireMeliItemReader (GET /items/{MLM} o multiget con fallback controlado).
     *
     * @param  list<string>  $mlms
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @param  array<string, mixed>  $accountState
     * @return array{
     *     items: array<string, array<string, mixed>>,
     *     resolved_ids: list<string>,
     *     unprocessed_ids: list<string>,
     *     definitive_error_ids: list<string>,
     *     used_individual_read: bool,
     *     deprecated_fallback_triggered: bool,
     *     failure_kind: ?string,
     *     account_blocked: bool
     * }
     */
    private function fetchFreshRemoteItems(
        MeliAccount $account,
        array $mlms,
        bool $apply,
        int $maxAttempts,
        array &$budget,
        array &$stats,
        array &$issues,
        array &$accountState,
    ): array {
        $result = $this->itemReader->fetchItems(
            $account,
            $mlms,
            $maxAttempts,
            $apply,
            function (string $path, array $query, int $attempts) use ($account, &$budget) {
                return $this->requestWithBudget($account, 'get', $path, $query, $attempts, $budget);
            },
            function () use (&$budget): bool {
                return $this->budgetExhausted($budget);
            },
            $budget,
            $stats,
            $issues,
        );

        if ($result['account_blocked'] || in_array($result['failure_kind'], ['transient_error', 'identity_mismatch'], true)) {
            $accountState['blocked'] = true;
        }

        if ($result['failure_kind'] !== null && in_array($result['failure_kind'], ['auth_error', 'deprecated_endpoint', 'identity_mismatch', 'transient_error', 'not_found', 'invalid_request'], true)) {
            $budget['critical_failure_kind'] ??= $result['failure_kind'];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $confirmationFields
     */
    private function persistConfirmedSnapshot(
        MeliAccount $account,
        MeliPublication $pub,
        array $item,
        string $source,
        array $confirmationFields,
    ): void {
        $pub->forceFill([
            'meli_account_id' => $account->id,
            'status' => strtolower(trim((string) ($item['status'] ?? $pub->status ?? ''))),
            'sub_status' => $this->catalog->normalizeSubStatus($item),
            'permalink' => $item['permalink'] ?? $pub->permalink,
            'last_sync_at' => now(),
            'raw' => $this->catalog->buildConfirmedSyncRaw($item, is_array($pub->raw) ? $pub->raw : null, $source, $confirmationFields),
            'category_id' => $item['category_id'] ?? $pub->category_id,
            'is_current' => true,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function persistFailedSnapshot(
        MeliAccount $account,
        MeliPublication $pub,
        array $item,
        string $source,
        string $state,
        string $errorMessage,
    ): void {
        $pub->forceFill([
            'meli_account_id' => $account->id,
            'raw' => $this->catalog->buildFailedSyncRaw($item, is_array($pub->raw) ? $pub->raw : null, $source, $state, $errorMessage),
        ])->save();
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
            $budget['critical_failure_kind'] ??= 'auth_error';
            $this->recordIssue($issues, 'auth_error', $account, null, null, $this->api->sanitizeMessage($e->getMessage()), '/oauth/token', $e->httpStatus());

            return false;
        } catch (Throwable $e) {
            $stats['auth_errors']++;
            $budget['critical_failure_kind'] ??= 'auth_error';
            $this->recordIssue($issues, 'auth_error', $account, null, null, $this->api->sanitizeMessage($e->getMessage()), '/oauth/token');

            return false;
        }
    }

    /**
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
        bool $retryOnServerOrConnectionError = true,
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
            retryOnServerOrConnectionError: $retryOnServerOrConnectionError,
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
     * Consulta acotada en columnas (sin `pictures`) y ordenada por ID para una cuenta específica (P0-02, P1-03).
     *
     * @param  list<string>  $tireSkus
     * @param  list<string>  $mlmFilter
     * @return Collection<int, MeliPublication>
     */
    private function loadAccountPublicationsChunk(
        int $accountId,
        array $tireSkus,
        array $mlmFilter,
        int $afterId,
        int $limit,
    ): Collection {
        if ($tireSkus === []) {
            return collect();
        }

        return MeliPublication::query()
            ->select(['id', 'user_id', 'meli_account_id', 'sku', 'mlm', 'status', 'sub_status', 'permalink', 'category_id', 'last_sync_at', 'is_current', 'raw'])
            ->where('meli_account_id', $accountId)
            ->where('is_current', true)
            ->whereIn('sku', $tireSkus)
            ->when($mlmFilter !== [], static fn ($q) => $q->whereIn('mlm', $mlmFilter))
            ->when($afterId > 0, static fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @param  list<string>  $skuFilter
     * @param  list<string>  $mlmFilter
     */
    private function scopeHash(bool $onlyChanged, ?string $accountFilter, array $skuFilter, array $mlmFilter): string
    {
        $cleanAccount = trim((string) $accountFilter);
        if (! $onlyChanged && $cleanAccount === '' && $skuFilter === [] && $mlmFilter === []) {
            return 'full';
        }
        if ($onlyChanged && $cleanAccount === '' && $skuFilter === [] && $mlmFilter === []) {
            return 'changed';
        }

        sort($skuFilter);
        sort($mlmFilter);

        return substr(hash('sha256', ($onlyChanged ? '1' : '0').'|'.$cleanAccount.'|'.implode(',', $skuFilter).'|'.implode(',', $mlmFilter)), 0, 12);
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
     * @param  array<string, mixed>  $accountState
     */
    private function handleApiException(
        MeliApiRequestException $e,
        MeliAccount $account,
        ?string $mlm,
        ?string $sku,
        array &$budget,
        array &$stats,
        array &$issues,
        array &$accountState,
        ?string $endpoint = null,
    ): void {
        $httpStatus = $e->httpStatus();
        $msg = $this->api->sanitizeMessage($e->getMessage());

        if ($httpStatus === 429) {
            $stats['rate_limited']++;
            $budget['stopped_reason'] = 'rate_limited_429';
            $this->recordIssue($issues, 'http_429', $account, $mlm, $sku, $msg, $endpoint, 429);

            return;
        }

        if ($e->isDeprecatedResourceError()) {
            $stats['deprecated_endpoint_fallbacks']++;
            $accountState['blocked'] = true;
            $budget['critical_failure_kind'] ??= 'deprecated_endpoint';
            $this->recordIssue($issues, 'deprecated_endpoint', $account, $mlm, $sku, $msg, $endpoint, 403);

            return;
        }

        if (in_array($httpStatus, [401, 403], true)) {
            $stats['auth_errors']++;
            $accountState['blocked'] = true;
            $budget['critical_failure_kind'] ??= 'auth_error';
            $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $msg, $endpoint, $httpStatus);

            return;
        }

        if ($httpStatus >= 500 || $httpStatus === 0) {
            $stats['server_errors']++;
            $budget['critical_failure_kind'] ??= 'transient_error';
            $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $msg, $endpoint, $httpStatus);

            return;
        }

        if ($httpStatus === 404) {
            $stats['not_found_errors']++;
        } elseif ($httpStatus === 400) {
            $stats['bad_request_errors']++;
        }
        $stats['failed']++;
        $this->recordIssue($issues, "http_{$httpStatus}", $account, $mlm, $sku, $msg, $endpoint, $httpStatus);
    }

    /**
     * P1-01 (R4.5.3.1): Resuelve el estado confiable de sincronización diferenciando:
     * - success: corrida completa sin errores de lectura, conflictos de identidad ni fallos/no-verificados de PUT.
     * - no_matches: ausencia legítima de publicaciones elegibles sin errores.
     * - write_failed: uno o más PUT fallaron o no pudieron verificarse (nunca se reporta como success).
     * - partial: corrida con avance parcial junto a errores/cortes.
     * - rate_limited / budget_exhausted: corte operativo controlado con checkpoint preservado.
     * - auth_error / deprecated_endpoint / identity_mismatch / not_found / invalid_request / transient_error / error:
     *   fallo crítico (ok=false, partial_run=true, CLI exit code=1).
     *
     * @param  array<string, mixed>  $budget
     * @param  array<string, int|float>  $stats
     * @return array{ok: bool, outcome: string, partial_run: bool, stopped_reason: ?string, message: ?string}
     */
    private function resolveRunOutcome(array $budget, array $stats): array
    {
        $stoppedReason = is_string($budget['stopped_reason'] ?? null) ? $budget['stopped_reason'] : null;
        $criticalFailure = is_string($budget['critical_failure_kind'] ?? null) ? $budget['critical_failure_kind'] : null;
        $evaluated = (int) ($stats['evaluated'] ?? 0);
        $updated = (int) ($stats['updated'] ?? 0);
        $authErrors = (int) ($stats['auth_errors'] ?? 0);
        $serverErrors = (int) ($stats['server_errors'] ?? 0);
        $notFoundErrors = (int) ($stats['not_found_errors'] ?? 0);
        $badRequestErrors = (int) ($stats['bad_request_errors'] ?? 0);
        $identityMismatches = (int) ($stats['identity_mismatches'] ?? 0);
        $failedPuts = (int) ($stats['failed'] ?? 0);
        $unverifiedPuts = (int) ($stats['unverified_puts'] ?? 0);
        $generalErrors = (int) ($stats['errors'] ?? 0);

        $hasReadOrCriticalError = $authErrors > 0
            || $serverErrors > 0
            || $notFoundErrors > 0
            || $badRequestErrors > 0
            || $identityMismatches > 0
            || $generalErrors > 0
            || $criticalFailure !== null;

        $hasWriteFailure = $failedPuts > 0 || $unverifiedPuts > 0;

        if ($evaluated === 0 && $hasReadOrCriticalError) {
            $kind = match (true) {
                $authErrors > 0 || $criticalFailure === 'auth_error' => 'auth_error',
                $criticalFailure === 'deprecated_endpoint' => 'deprecated_endpoint',
                $identityMismatches > 0 || $criticalFailure === 'identity_mismatch' => 'identity_mismatch',
                $notFoundErrors > 0 || $criticalFailure === 'not_found' => 'not_found',
                $badRequestErrors > 0 || $criticalFailure === 'invalid_request' => 'invalid_request',
                $serverErrors > 0 || $criticalFailure === 'transient_error' => 'transient_error',
                default => 'error',
            };

            return [
                'ok' => false,
                'outcome' => $kind,
                'partial_run' => true,
                'stopped_reason' => $stoppedReason ?? $kind,
                'message' => sprintf('Sincronización interrumpida sin publicaciones evaluadas (%s).', $kind),
            ];
        }

        if ($stoppedReason === 'rate_limited_429') {
            return [
                'ok' => true,
                'outcome' => 'rate_limited',
                'partial_run' => true,
                'stopped_reason' => $stoppedReason,
                'message' => null,
            ];
        }

        if (in_array($stoppedReason, ['max_requests_reached', 'max_seconds_reached', 'memory_limit_reached'], true)) {
            return [
                'ok' => true,
                'outcome' => 'budget_exhausted',
                'partial_run' => true,
                'stopped_reason' => $stoppedReason,
                'message' => null,
            ];
        }

        if ($hasWriteFailure) {
            $allWritesFailed = $updated === 0;

            return [
                'ok' => ! $allWritesFailed,
                'outcome' => 'write_failed',
                'partial_run' => true,
                'stopped_reason' => $stoppedReason ?? ($unverifiedPuts > 0 ? 'put_unverified' : 'put_failed'),
                'message' => sprintf(
                    'Sincronización con fallos de escritura (failed=%d, unverified_puts=%d).',
                    $failedPuts,
                    $unverifiedPuts,
                ),
            ];
        }

        if ($stoppedReason !== null || $hasReadOrCriticalError) {
            $reason = $stoppedReason ?? match (true) {
                $authErrors > 0 => 'auth_error',
                $identityMismatches > 0 => 'identity_mismatch',
                $notFoundErrors > 0 => 'not_found',
                $badRequestErrors > 0 => 'invalid_request',
                $serverErrors > 0 => 'transient_error',
                default => 'errors_detected',
            };

            $hardFailure = $updated === 0 && ($stats['skipped_noop'] ?? 0) === 0 && ($stats['would_update'] ?? 0) === 0
                && ($authErrors > 0 || $identityMismatches > 0 || $notFoundErrors > 0 || $badRequestErrors > 0 || $serverErrors > 0);

            return [
                'ok' => ! $hardFailure,
                'outcome' => $hardFailure ? $reason : 'partial',
                'partial_run' => true,
                'stopped_reason' => $reason,
                'message' => $hardFailure ? sprintf('Sincronización con error crítico (%s).', $reason) : null,
            ];
        }

        if ($evaluated === 0) {
            return [
                'ok' => true,
                'outcome' => 'no_matches',
                'partial_run' => false,
                'stopped_reason' => null,
                'message' => null,
            ];
        }

        return [
            'ok' => true,
            'outcome' => 'success',
            'partial_run' => false,
            'stopped_reason' => null,
            'message' => null,
        ];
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
        ?string $endpoint = null,
        ?int $httpStatus = null,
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
            'endpoint' => $endpoint,
            'http_status' => $httpStatus,
            'message' => $this->api->sanitizeMessage($message),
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
            'unverified_puts' => 0,
            'skipped_noop' => 0,
            'skipped_unchanged' => 0,
            'skipped_status' => 0,
            'skipped_variations' => 0,
            'skipped_ambiguous' => 0,
            'skipped_unknown_sku' => 0,
            'skipped_seller_mismatch' => 0,
            'skipped_invalid_price' => 0,
            'skipped_locked' => 0,
            'skipped_stale_local' => 0,
            'manual_pauses_protected' => 0,
            'full_stock_protected' => 0,
            'multi_warehouse_protected' => 0,
            'inventory_owned_stock_protected' => 0,
            'deprecated_endpoint_fallbacks' => 0,
            'identity_mismatches' => 0,
            'not_found_errors' => 0,
            'bad_request_errors' => 0,
            'rate_limited' => 0,
            'auth_errors' => 0,
            'server_errors' => 0,
            'failed' => 0,
            'errors' => 0,
            'oauth_refreshes' => 0,
            'requests_used' => 0,
            'elapsed_seconds' => 0.0,
        ];
    }
}
