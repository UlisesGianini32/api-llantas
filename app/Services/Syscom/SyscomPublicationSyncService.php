<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\SyscomProduct;
use App\Services\InventoryMeliStockOwnershipService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyscomPublicationSyncService
{
    private const MULTIGET_LIMIT = 20;

    private const MAX_REPORT_ROWS = 500;

    public function __construct(
        private readonly MeliAccountApiClient $api,
        private readonly InventoryMeliStockOwnershipService $stockOwnership,
    ) {}

    public static function publicationWriteLockKey(string $mlm): string
    {
        return 'syscom:meli:pub-write:'.strtoupper(trim($mlm));
    }

    public static function hasPendingColumn(?string $connection = null): bool
    {
        $conn = $connection ?: (string) config('database.default', 'mysql');

        try {
            return Schema::connection($conn)->hasColumn('meli_publications', 'syscom_sync_pending_at');
        } catch (Throwable) {
            return false;
        }
    }

    public static function hasSyncVersionColumn(?string $connection = null): bool
    {
        $conn = $connection ?: (string) config('database.default', 'mysql');

        try {
            return Schema::connection($conn)->hasColumn('meli_publications', 'syscom_sync_version');
        } catch (Throwable) {
            return false;
        }
    }

    public static function hasStockAppliedColumn(?string $connection = null): bool
    {
        $conn = $connection ?: (string) config('database.default', 'mysql');

        try {
            return Schema::connection($conn)->hasColumn('meli_publications', 'syscom_stock_applied_at');
        } catch (Throwable) {
            return false;
        }
    }

    public static function resetSchemaCache(): void
    {
        // Método mantenido por compatibilidad; las verificaciones de esquema se consultan en vivo.
    }

    public static function extractSyscomProductoIdFromSku(string $sku): ?int
    {
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }

        $prefix = (string) config('syscom.sku_prefix', 'SYSCOM');
        $pattern = '/^'.preg_quote($prefix, '/').'-(\d+)$/i';
        if (preg_match($pattern, $sku, $matches)) {
            $id = (int) $matches[1];

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /**
     * Clasifica el estado de confianza y vigencia del inventario local de un producto SYSCOM.
     *
     * @return array{
     *     status: 'product_not_found'|'stock_unknown'|'stock_stale'|'confirmed_zero'|'confirmed_positive',
     *     stock: ?int,
     *     age_hours: ?float
     * }
     */
    public static function classifyLocalStockState(?SyscomProduct $product, ?int $maxAgeHoursOverride = null): array
    {
        if ($product === null) {
            return [
                'status' => 'product_not_found',
                'stock' => null,
                'age_hours' => null,
            ];
        }

        if ($product->last_synced_at === null) {
            return [
                'status' => 'stock_unknown',
                'stock' => null,
                'age_hours' => null,
            ];
        }

        $maxAgeHours = max(1, (int) ($maxAgeHoursOverride ?? config('syscom.publications.max_stock_age_hours', 24)));
        $ageHours = round($product->last_synced_at->diffInMinutes(now()) / 60, 2);

        if ($product->last_synced_at->lt(now()->subHours($maxAgeHours))) {
            return [
                'status' => 'stock_stale',
                'stock' => max(0, (int) ($product->stock_hermosillo ?? 0)),
                'age_hours' => $ageHours,
            ];
        }

        $stock = max(0, (int) ($product->stock_hermosillo ?? 0));

        return [
            'status' => $stock > 0 ? 'confirmed_positive' : 'confirmed_zero',
            'stock' => $stock,
            'age_hours' => $ageHours,
        ];
    }

    /**
     * Calcula la asignación determinista de stock por publicación cuando un mismo SKU SYSCOM
     * tiene múltiples publicaciones elegibles (no moderadas, no Full/catálogo/variaciones).
     *
     * - `disabled` (default seguro): solo pausa si stock == 0; con stock > 0 no redistribuye
     *   automáticamente publicaciones compartidas (devuelve null para preservar control manual).
     * - `split`: distribuye `stock_hermosillo` en orden determinista (activas primero, luego id asc,
     *   desempate por mlm asc) garantizando que la suma expuesta <= `stock_hermosillo`.
     * - `full`: expone el stock completo en cada publicación.
     *
     * @param  list<array{mlm: string, remote_status: string, id: int}>  $eligiblePublications
     * @return array<string, int|null> mapa mlm => cantidad asignada (null = omitir redistribución)
     */
    public static function allocateSharedSkuStock(int $hermosilloStock, array $eligiblePublications, ?string $policy = null): array
    {
        $stock = max(0, $hermosilloStock);
        $count = count($eligiblePublications);
        if ($count === 0) {
            return [];
        }

        $mode = strtolower(trim((string) ($policy ?? config('syscom.publications.shared_sku_stock_policy', 'disabled'))));
        $allocation = [];

        if ($stock === 0) {
            foreach ($eligiblePublications as $pub) {
                $allocation[$pub['mlm']] = 0;
            }

            return $allocation;
        }

        if ($count === 1 || $mode === 'full') {
            foreach ($eligiblePublications as $pub) {
                $allocation[$pub['mlm']] = $stock;
            }

            return $allocation;
        }

        if ($mode !== 'split') {
            // Política 'disabled' / desconocida con >1 publicación y stock > 0: no redistribuir automáticamente.
            foreach ($eligiblePublications as $pub) {
                $allocation[$pub['mlm']] = null;
            }

            return $allocation;
        }

        // Orden determinista: activas primero, luego menor ID local, desempate por MLM ascendente.
        usort($eligiblePublications, static function (array $a, array $b): int {
            $aActive = strtolower($a['remote_status']) === 'active' ? 0 : 1;
            $bActive = strtolower($b['remote_status']) === 'active' ? 0 : 1;
            if ($aActive !== $bActive) {
                return $aActive <=> $bActive;
            }

            $idCmp = ((int) $a['id']) <=> ((int) $b['id']);
            if ($idCmp !== 0) {
                return $idCmp;
            }

            return strcmp((string) $a['mlm'], (string) $b['mlm']);
        });

        $base = intdiv($stock, $count);
        $remainder = $stock % $count;

        foreach ($eligiblePublications as $idx => $pub) {
            $allocation[$pub['mlm']] = $base + ($idx < $remainder ? 1 : 0);
        }

        return $allocation;
    }

    /**
     * Reconcilia publicaciones SYSCOM en Mercado Libre por cuenta y MLM.
     *
     * Por defecto opera en modo diagnóstico (dry-run): NO modifica BD local ni Mercado Libre.
     * - `apply_local => true`: actualiza estado local (`status`, `sub_status`, `raw`, `last_sync_at`)
     *   y asigna `meli_account_id` SOLO tras verificar `seller_id` remoto contra `meli_accounts`.
     *   Nunca limpia `syscom_sync_pending_at` por un GET (excepto moderadas donde PUT está prohibido).
     * - `apply_meli => true`: requiere feature flag `syscom.publications.reconcile_apply_meli_enabled`.
     *   Aplica PUT de stock/pausa en publicaciones elegibles con orden reducción-primero por SKU,
     *   locks por SKU y MLM, protección de moderadas/pausadas manualmente/Full/catálogo/variaciones,
     *   y limpieza CAS de `syscom_sync_pending_at`.
     *
     * @param  array{
     *     apply_local?: bool,
     *     apply_meli?: bool,
     *     skus?: list<string>,
     *     mlms?: list<string>,
     *     account?: ?string,
     *     limit?: int,
     *     after_id?: int,
     *     max_puts?: int,
     *     only_stale?: bool,
     *     only_zero_stock?: bool,
     *     only_pending?: bool,
     *     delay_ms?: int,
     *     max_requests?: int,
     *     stale_days?: int,
     *     max_stock_age_hours?: int,
     *     max_attempts?: int,
     *     max_retry_delay?: int,
     * }  $options
     * @return array<string, mixed>
     */
    public function reconcile(array $options = []): array
    {
        $applyLocal = (bool) ($options['apply_local'] ?? false);
        $applyMeli = (bool) ($options['apply_meli'] ?? false);

        if ($applyMeli && ! (bool) config('syscom.publications.reconcile_apply_meli_enabled', false)) {
            return [
                'ok' => false,
                'mode' => 'blocked',
                'message' => 'Escritura en Mercado Libre bloqueada por feature flag (SYSCOM_RECONCILE_APPLY_MELI_ENABLED=false). Habilita explícitamente la variable antes de ejecutar --apply-meli.',
                'stats' => $this->emptyStats(),
                'rows' => [],
                'issues' => [],
                'last_processed_id' => max(0, (int) ($options['after_id'] ?? 0)),
            ];
        }

        if ($applyMeli) {
            $applyLocal = true;
        }

        $skus = array_values(array_unique(array_filter(array_map(
            static fn ($s): string => strtoupper(trim((string) $s)),
            (array) ($options['skus'] ?? []),
        ))));
        $mlms = array_values(array_unique(array_filter(array_map(
            static fn ($m): string => strtoupper(trim((string) $m)),
            (array) ($options['mlms'] ?? []),
        ))));
        $pilotAllowlist = array_values(array_unique(array_filter(array_map(
            static fn ($m): string => strtoupper(trim((string) $m)),
            (array) config('syscom.publications.reconcile_pilot_mlms', []),
        ))));

        $accountFilter = isset($options['account']) && trim((string) $options['account']) !== ''
            ? trim((string) $options['account'])
            : null;
        $limit = max(1, (int) ($options['limit'] ?? 100));
        $afterId = max(0, (int) ($options['after_id'] ?? 0));
        $maxPuts = max(1, (int) ($options['max_puts'] ?? 50));
        $onlyStale = (bool) ($options['only_stale'] ?? false);
        $onlyZeroStock = (bool) ($options['only_zero_stock'] ?? false);
        $onlyPending = (bool) ($options['only_pending'] ?? false);
        $delayMs = max(0, min(10_000, (int) ($options['delay_ms'] ?? 0)));
        $maxRequests = max(1, (int) ($options['max_requests'] ?? 100));
        $staleDays = max(1, (int) ($options['stale_days'] ?? config('syscom.publications.stale_sync_days', 7)));
        $maxStockAgeHours = max(1, (int) ($options['max_stock_age_hours'] ?? config('syscom.publications.max_stock_age_hours', 24)));
        $maxAttempts = max(1, min(5, (int) ($options['max_attempts'] ?? 3)));
        $maxRetryDelay = max(0, min(15, (int) ($options['max_retry_delay'] ?? 5)));
        $autoReactivatePaused = (bool) config('syscom.publications.auto_reactivate_paused', false);

        $stats = $this->emptyStats();

        $accounts = MeliAccount::query()
            ->whereNotNull('access_token')
            ->where('access_token', '!=', '')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            return [
                'ok' => false,
                'mode' => $this->modeLabel($applyLocal, $applyMeli),
                'message' => 'No existen cuentas Mercado Libre con access_token configurado.',
                'stats' => $stats,
                'rows' => [],
                'issues' => [],
                'last_processed_id' => $afterId,
            ];
        }

        $accountsById = $accounts->keyBy('id');
        $accountsBySellerId = $accounts->keyBy(static fn (MeliAccount $a): string => trim((string) $a->meli_user_id));
        $defaultAccountByUser = $accounts->groupBy('user_id')->map(
            static fn (Collection $group): MeliAccount => $group->firstWhere('is_default', true) ?? $group->first()
        );
        $fallbackReadAccount = $accounts->firstWhere('is_default', true) ?? $accounts->first();

        $query = $this->buildPublicationsQuery(
            skus: $skus,
            mlms: $mlms,
            accountFilter: $accountFilter,
            accountsBySellerId: $accountsBySellerId,
            afterId: $afterId,
            onlyStale: $onlyStale,
            staleDays: $staleDays,
            onlyZeroStock: $onlyZeroStock,
            onlyPending: $onlyPending,
        );

        $publications = $query->orderBy('id')->limit($limit)->get();
        if ($publications->isEmpty()) {
            return [
                'ok' => true,
                'mode' => $this->modeLabel($applyLocal, $applyMeli),
                'message' => 'No se encontraron publicaciones SYSCOM que coincidan con los filtros.',
                'stats' => $stats,
                'rows' => [],
                'issues' => [],
                'last_processed_id' => $afterId,
            ];
        }

        $lastProcessedId = (int) $publications->last()->id;

        // Cargar productos SYSCOM correspondientes en una sola consulta acotada.
        $syscomProductoIds = [];
        foreach ($publications as $pub) {
            $pid = self::extractSyscomProductoIdFromSku((string) $pub->sku);
            if ($pid !== null) {
                $syscomProductoIds[$pid] = $pid;
            }
        }

        $productsByProductoId = $syscomProductoIds !== []
            ? SyscomProduct::query()
                ->select(['id', 'syscom_producto_id', 'modelo', 'stock_hermosillo', 'total_existencia', 'last_synced_at'])
                ->whereIn('syscom_producto_id', array_values($syscomProductoIds))
                ->get()
                ->keyBy('syscom_producto_id')
            : collect();

        $groups = [];
        foreach ($publications as $pub) {
            $readAccount = null;
            if ($pub->meli_account_id !== null && $accountsById->has((int) $pub->meli_account_id)) {
                $readAccount = $accountsById->get((int) $pub->meli_account_id);
            } elseif ($pub->user_id !== null && $defaultAccountByUser->has((int) $pub->user_id)) {
                $readAccount = $defaultAccountByUser->get((int) $pub->user_id);
            } else {
                $readAccount = $fallbackReadAccount;
            }

            $accId = (int) $readAccount->id;
            $groups[$accId]['account'] = $readAccount;
            $groups[$accId]['publications'][] = $pub;
        }

        $reportRows = [];
        $issues = [];
        $evaluatedEntries = [];
        $staleCutoff = now()->subDays($staleDays);
        $pauseAtOrBelow = (int) config('services.meli.pause_syscom_when_stock_at_or_below', 0);

        // ============================================================
        // FASE 1: Reconciliación remota de estado (GET /items?ids=...)
        // ============================================================
        foreach ($groups as $group) {
            /** @var MeliAccount $readAccount */
            $readAccount = $group['account'];
            /** @var list<MeliPublication> $groupPubs */
            $groupPubs = $group['publications'];

            foreach (array_chunk($groupPubs, self::MULTIGET_LIMIT) as $batchIndex => $batchPubs) {
                if ($stats['requests_used'] >= $maxRequests) {
                    $stats['stopped_reason'] = 'max_requests_reached';
                    break 2;
                }

                if ($delayMs > 0 && $batchIndex > 0) {
                    usleep($delayMs * 1000);
                }

                $batchMlms = array_values(array_unique(array_map(
                    static fn (MeliPublication $p): string => strtoupper(trim((string) $p->mlm)),
                    $batchPubs,
                )));

                $remoteByMlm = [];
                $batchError = null;

                try {
                    $this->api->ensureFreshAccessToken($readAccount);
                    $stats['requests_used']++;
                    $response = $this->api->request(
                        account: $readAccount,
                        method: 'get',
                        path: '/items',
                        payload: ['ids' => implode(',', $batchMlms)],
                        maxAttempts: $maxAttempts,
                        maxRetryDelaySeconds: $maxRetryDelay,
                    );

                    $decoded = $response->json();
                    if (is_array($decoded)) {
                        foreach ($decoded as $entry) {
                            if (! is_array($entry)) {
                                continue;
                            }
                            $code = (int) ($entry['code'] ?? 0);
                            $body = is_array($entry['body'] ?? null) ? $entry['body'] : null;
                            $id = strtoupper(trim((string) ($body['id'] ?? $entry['id'] ?? '')));
                            if ($id !== '') {
                                $remoteByMlm[$id] = [
                                    'code' => $code,
                                    'body' => $body,
                                ];
                            }
                        }
                    }
                } catch (MeliApiRequestException $e) {
                    $stats['http_errors']++;
                    if ($e->httpStatus() === 429) {
                        $stats['rate_limited_429']++;
                    }
                    $batchError = $this->api->sanitizeMessage($e->getMessage());
                    $issues[] = [
                        'type' => $e->httpStatus() === 429 ? 'http_429' : 'http_error',
                        'mlm' => implode(',', array_slice($batchMlms, 0, 5)),
                        'account_id' => $readAccount->id,
                        'message' => $batchError,
                    ];

                    if ($e->httpStatus() === 429) {
                        $this->markPublicationsPending($batchPubs, $applyLocal);
                        $stats['stopped_reason'] = 'rate_limited_429';
                        break 2;
                    }
                } catch (Throwable $e) {
                    $stats['http_errors']++;
                    $batchError = $this->api->sanitizeMessage($e->getMessage());
                    $issues[] = [
                        'type' => 'http_exception',
                        'mlm' => implode(',', array_slice($batchMlms, 0, 5)),
                        'account_id' => $readAccount->id,
                        'message' => $batchError,
                    ];
                }

                foreach ($batchPubs as $pub) {
                    $stats['evaluated']++;
                    $capturedPendingAt = $pub->syscom_sync_pending_at;
                    $capturedSyncVersion = (int) ($pub->syscom_sync_version ?? 0);
                    $mlm = strtoupper(trim((string) $pub->mlm));
                    $sku = strtoupper(trim((string) $pub->sku));
                    $syscomProductoId = self::extractSyscomProductoIdFromSku($sku);
                    /** @var SyscomProduct|null $product */
                    $product = $syscomProductoId !== null ? $productsByProductoId->get($syscomProductoId) : null;
                    $stockState = self::classifyLocalStockState($product, $maxStockAgeHours);
                    $syscomStock = $stockState['stock'];

                    if ($stockState['status'] === 'stock_unknown') {
                        $stats['stock_unknown']++;
                    } elseif ($stockState['status'] === 'stock_stale') {
                        $stats['stock_stale']++;
                    } elseif ($stockState['status'] === 'product_not_found') {
                        $stats['product_not_found']++;
                    }

                    $localItem = MeliPublication::itemArrayFromRaw($pub->raw);
                    $localStatus = strtolower(trim((string) ($pub->status ?? '')));
                    $localQty = array_key_exists('available_quantity', $localItem) ? (int) $localItem['available_quantity'] : null;
                    $isStale = $pub->last_sync_at === null || $pub->last_sync_at->lt($staleCutoff);
                    if ($isStale) {
                        $stats['stale']++;
                    }
                    if ($pub->meli_account_id === null) {
                        $stats['unassigned_account']++;
                    }

                    $remoteEntry = $remoteByMlm[$mlm] ?? null;
                    if ($remoteEntry === null || (int) $remoteEntry['code'] !== 200 || ! is_array($remoteEntry['body'])) {
                        $httpCode = $remoteEntry['code'] ?? 0;
                        if ($batchError === null) {
                            $stats['http_errors']++;
                        }
                        $issues[] = [
                            'type' => 'remote_fetch_failed',
                            'mlm' => $mlm,
                            'sku' => $sku,
                            'account_id' => $pub->meli_account_id,
                            'message' => $batchError ?? "GET /items devolvió HTTP {$httpCode} para {$mlm}",
                        ];
                        if (count($reportRows) < self::MAX_REPORT_ROWS) {
                            $reportRows[] = [
                                'id' => $pub->id,
                                'mlm' => $mlm,
                                'sku' => $sku,
                                'local_account_id' => $pub->meli_account_id,
                                'remote_seller_id' => null,
                                'matched_account_id' => null,
                                'local_status' => $localStatus,
                                'remote_status' => null,
                                'local_qty' => $localQty,
                                'remote_qty' => null,
                                'syscom_stock_hermosillo' => $syscomStock,
                                'stock_state' => $stockState['status'],
                                'flags' => ['http_error'],
                                'local_action' => 'error',
                                'meli_action' => 'none',
                            ];
                        }

                        continue;
                    }

                    $stats['remote_fetched']++;
                    $remoteItem = $remoteEntry['body'];
                    $remoteStatus = strtolower(trim((string) ($remoteItem['status'] ?? '')));
                    $remoteSubStatus = is_array($remoteItem['sub_status'] ?? null)
                        ? array_values(array_map('strval', $remoteItem['sub_status']))
                        : (is_string($remoteItem['sub_status'] ?? null) && trim($remoteItem['sub_status']) !== ''
                            ? [trim($remoteItem['sub_status'])]
                            : []);
                    $remoteQty = array_key_exists('available_quantity', $remoteItem)
                        ? max(0, (int) $remoteItem['available_quantity'])
                        : null;
                    $remoteSellerId = trim((string) ($remoteItem['seller_id'] ?? ''));

                    /** @var MeliAccount|null $matchedAccount */
                    $matchedAccount = $remoteSellerId !== '' ? $accountsBySellerId->get($remoteSellerId) : null;
                    $expectedAccount = $pub->meli_account_id !== null ? $accountsById->get((int) $pub->meli_account_id) : null;

                    $flags = [];
                    $sellerMismatch = false;
                    $ownerUnmatched = false;

                    if ($expectedAccount !== null) {
                        $expectedSellerId = trim((string) $expectedAccount->meli_user_id);
                        if ($remoteSellerId !== '' && $expectedSellerId !== '' && $remoteSellerId !== $expectedSellerId) {
                            $sellerMismatch = true;
                            $stats['seller_mismatch']++;
                            $flags[] = 'seller_mismatch';
                            $issues[] = [
                                'type' => 'seller_mismatch',
                                'mlm' => $mlm,
                                'sku' => $sku,
                                'account_id' => $pub->meli_account_id,
                                'message' => "Vendedor remoto ({$remoteSellerId}) distinto al esperado ({$expectedSellerId}) para cuenta #{$expectedAccount->id}.",
                            ];
                        }
                    } else {
                        $flags[] = 'unassigned_account';
                        if ($matchedAccount !== null) {
                            $stats['account_verified_match']++;
                        } else {
                            $ownerUnmatched = true;
                            $stats['owner_unmatched']++;
                            $flags[] = 'owner_unmatched';
                            $issues[] = [
                                'type' => 'owner_unmatched',
                                'mlm' => $mlm,
                                'sku' => $sku,
                                'account_id' => null,
                                'message' => "Vendedor remoto ({$remoteSellerId}) no coincide con ninguna cuenta local en meli_accounts.",
                            ];
                        }
                    }

                    $isModerated = MeliPublication::esEstadoRestringido($remoteStatus, $remoteSubStatus);
                    if ($isModerated) {
                        $stats['moderated']++;
                        $flags[] = 'moderated';
                    }

                    // Detectar publicación previamente moderada/restringida que volvió a estar activa en ML:
                    // debe re-entrar en reconciliación antes de exponer o incrementar stock.
                    $recoveredFromRestricted = MeliPublication::esEstadoRestringido($localStatus) && $remoteStatus === 'active';
                    if ($recoveredFromRestricted) {
                        $stats['recovered_from_restricted']++;
                        $flags[] = 'recovered_from_restricted';
                    }

                    $isFull = strtolower(trim((string) data_get($remoteItem, 'shipping.logistic_type', ''))) === 'fulfillment';
                    $isCatalog = (bool) ($remoteItem['catalog_listing'] ?? false);
                    $hasVariations = is_array($remoteItem['variations'] ?? null) && $remoteItem['variations'] !== [];

                    if ($isFull) {
                        $flags[] = 'full_stock_protected';
                    }
                    if ($isCatalog) {
                        $flags[] = 'catalog_listing_protected';
                    }
                    if ($hasVariations) {
                        $flags[] = 'variations_protected';
                    }

                    if (in_array($stockState['status'], ['stock_unknown', 'stock_stale', 'product_not_found'], true)) {
                        $flags[] = $stockState['status'];
                    }

                    $statusDrift = $localStatus !== $remoteStatus;
                    if ($statusDrift) {
                        $stats['status_drift']++;
                        $flags[] = 'status_drift';
                    }

                    $qtyDrift = $localQty !== null && $remoteQty !== null && $localQty !== $remoteQty;
                    if ($qtyDrift) {
                        $stats['qty_drift']++;
                        $flags[] = 'qty_drift';
                    }

                    if ($isStale) {
                        $flags[] = 'stale';
                    }

                    if ($remoteStatus === 'active' && $stockState['status'] === 'confirmed_zero') {
                        $stats['active_zero_stock']++;
                        $flags[] = 'active_zero_stock';
                    }

                    $needsAccountBackfill = $pub->meli_account_id === null && $matchedAccount !== null;
                    $needsLocalReconcile = ! $sellerMismatch && ($statusDrift || $qtyDrift || $isStale || $needsAccountBackfill || $recoveredFromRestricted);
                    if ($needsLocalReconcile) {
                        $stats['local_reconcile_candidates']++;
                    }

                    $localAction = 'noop';
                    if ($sellerMismatch) {
                        $localAction = 'blocked_seller_mismatch';
                    } elseif ($needsLocalReconcile) {
                        if ($applyLocal) {
                            // IMPORTANTE: GET reconciliation actualiza `last_sync_at`, NUNCA `syscom_stock_applied_at`,
                            // y NUNCA limpia `syscom_sync_pending_at` salvo en publicaciones moderadas/restringidas.
                            $this->persistLocalReconciliation(
                                pub: $pub,
                                remoteItem: $remoteItem,
                                remoteStatus: $remoteStatus,
                                remoteSubStatus: $remoteSubStatus,
                                verifiedAccount: $needsAccountBackfill ? $matchedAccount : null,
                                markStockApplied: false,
                                clearPendingVersion: $isModerated ? $capturedSyncVersion : null,
                                clearPendingIfNotNewerThan: $isModerated ? $capturedPendingAt : false,
                            );
                            if ($recoveredFromRestricted) {
                                $this->markPublicationsPending([$pub], true);
                                $pub->refresh();
                                $capturedPendingAt = $pub->syscom_sync_pending_at;
                                $capturedSyncVersion = (int) ($pub->syscom_sync_version ?? 0);
                            }
                            $stats['local_updated']++;
                            $localAction = 'updated_local';
                        } else {
                            $localAction = 'candidate_local';
                        }
                    }

                    $evaluatedEntries[] = [
                        'pub' => $pub,
                        'captured_pending_at' => $capturedPendingAt,
                        'captured_sync_version' => $capturedSyncVersion,
                        'mlm' => $mlm,
                        'sku' => $sku,
                        'product' => $product,
                        'stock_state' => $stockState,
                        'syscom_stock' => $syscomStock,
                        'remote_item' => $remoteItem,
                        'remote_status' => $remoteStatus,
                        'remote_sub_status' => $remoteSubStatus,
                        'remote_qty' => $remoteQty,
                        'remote_seller_id' => $remoteSellerId,
                        'matched_account' => $matchedAccount,
                        'seller_mismatch' => $sellerMismatch,
                        'owner_unmatched' => $ownerUnmatched,
                        'is_moderated' => $isModerated,
                        'is_full' => $isFull,
                        'is_catalog' => $isCatalog,
                        'has_variations' => $hasVariations,
                        'local_status' => $localStatus,
                        'local_qty' => $localQty,
                        'local_action' => $localAction,
                        'flags' => $flags,
                    ];
                }

                gc_collect_cycles();
            }
        }

        // ============================================================
        // FASE 2: Análisis de exposición compartida + Ejecución reducción-primero por SKU
        // ============================================================
        $entriesBySku = [];
        foreach ($evaluatedEntries as $idx => $entry) {
            $entriesBySku[$entry['sku']][] = $idx;
        }

        $meliActionsByIdx = [];

        foreach ($entriesBySku as $sku => $indexes) {
            $firstStockState = $evaluatedEntries[$indexes[0]]['stock_state'];
            $syscomStock = $firstStockState['stock'];
            $activeExposure = 0;
            $eligibleForAllocation = [];

            foreach ($indexes as $idx) {
                $e = $evaluatedEntries[$idx];
                if ($e['remote_status'] === 'active' && $e['remote_qty'] !== null) {
                    $activeExposure += $e['remote_qty'];
                }
                if (
                    ! $e['is_moderated']
                    && ! $e['seller_mismatch']
                    && ! $e['owner_unmatched']
                    && ! $e['is_full']
                    && ! $e['is_catalog']
                    && ! $e['has_variations']
                    && $e['matched_account'] !== null
                ) {
                    $eligibleForAllocation[] = [
                        'mlm' => $e['mlm'],
                        'remote_status' => $e['remote_status'],
                        'id' => (int) $e['pub']->id,
                    ];
                }
            }

            if ($syscomStock !== null && $activeExposure > $syscomStock && count($indexes) > 1) {
                $stats['shared_sku_overexposure']++;
                foreach ($indexes as $idx) {
                    $evaluatedEntries[$idx]['flags'][] = 'shared_sku_overexposure';
                }
                $issues[] = [
                    'type' => 'shared_sku_overexposure',
                    'sku' => $sku,
                    'mlm' => implode(',', array_map(static fn (int $i): string => $evaluatedEntries[$i]['mlm'], $indexes)),
                    'account_id' => null,
                    'message' => "Sobreexposición en SKU {$sku}: suma remota activa={$activeExposure} > stock_hermosillo={$syscomStock}.",
                ];
            }

            $allocatedByMlm = ($syscomStock !== null && $eligibleForAllocation !== [])
                ? self::allocateSharedSkuStock($syscomStock, $eligibleForAllocation)
                : [];

            // Planificar acciones y separar reducciones (fase 2A) de incrementos (fase 2B)
            $reductions = [];
            $increases = [];

            foreach ($indexes as $idx) {
                $entry = $evaluatedEntries[$idx];
                /** @var MeliPublication $pub */
                $pub = $entry['pub'];
                $mlm = $entry['mlm'];
                /** @var MeliAccount|null $targetAccount */
                $targetAccount = $entry['matched_account'];
                $stockStatus = $entry['stock_state']['status'];

                if ($entry['seller_mismatch'] || $entry['owner_unmatched'] || $targetAccount === null) {
                    $stats['meli_skipped_seller_mismatch']++;
                    $meliActionsByIdx[$idx] = 'blocked_owner';

                    continue;
                }

                if ($entry['is_moderated']) {
                    $stats['meli_skipped_moderated']++;
                    $meliActionsByIdx[$idx] = 'protected_moderated';

                    continue;
                }

                if ($entry['is_full'] || $entry['is_catalog'] || $entry['has_variations']) {
                    $stats['meli_skipped_inventory_model']++;
                    $meliActionsByIdx[$idx] = $entry['is_full']
                        ? 'protected_full'
                        : ($entry['is_catalog'] ? 'protected_catalog' : 'protected_variations');

                    continue;
                }

                if (in_array($stockStatus, ['product_not_found', 'stock_unknown', 'stock_stale'], true)) {
                    $stats['meli_skipped_unconfirmed_stock']++;
                    $meliActionsByIdx[$idx] = 'protected_'.$stockStatus;
                    $issues[] = [
                        'type' => $stockStatus,
                        'sku' => $sku,
                        'mlm' => $mlm,
                        'account_id' => $targetAccount->id,
                        'message' => "Stock local no confirmado ({$stockStatus}) para {$sku}/{$mlm}; se prohíben incrementos o reactivaciones.",
                    ];

                    continue;
                }

                if ($this->stockOwnership->shouldSkipLegacyListing((int) $targetAccount->id, $mlm)) {
                    $stats['meli_skipped_inventory_owned']++;
                    $meliActionsByIdx[$idx] = 'protected_inventory_owned';

                    continue;
                }

                if ($applyMeli && $pilotAllowlist !== [] && ! in_array($mlm, $pilotAllowlist, true)) {
                    $stats['meli_skipped_pilot_allowlist']++;
                    $meliActionsByIdx[$idx] = 'skipped_outside_pilot_allowlist';

                    continue;
                }

                $targetQty = array_key_exists($mlm, $allocatedByMlm)
                    ? $allocatedByMlm[$mlm]
                    : $syscomStock;

                if ($targetQty === null) {
                    $stats['meli_skipped_shared_policy_disabled']++;
                    $meliActionsByIdx[$idx] = 'skipped_shared_policy_disabled';

                    continue;
                }

                $payload = $this->buildMeliUpdatePayload(
                    remoteStatus: $entry['remote_status'],
                    remoteSubStatus: $entry['remote_sub_status'],
                    remoteQty: $entry['remote_qty'],
                    targetQty: (int) $targetQty,
                    pauseAtOrBelow: $pauseAtOrBelow,
                    autoReactivatePaused: $autoReactivatePaused,
                );

                if ($payload === null) {
                    $stats['meli_skipped_noop']++;
                    $meliActionsByIdx[$idx] = 'noop';
                    // Solo limpiar pending en --apply-meli (confirmación de que el estado deseado ya coincide),
                    // usando CAS por versión monotónica para no borrar un cambio concurrente más nuevo.
                    if ($applyMeli) {
                        $this->clearPendingCompareAndSwap($pub, $entry['captured_sync_version'], $entry['captured_pending_at'], true);
                    }

                    continue;
                }

                $stats['meli_update_candidates']++;
                if (! $applyMeli) {
                    $meliActionsByIdx[$idx] = 'candidate_put:'.json_encode($payload, JSON_UNESCAPED_UNICODE);

                    continue;
                }

                $isReduction = $this->isReductionPayload($entry['remote_status'], $entry['remote_qty'], $payload);
                $workItem = [
                    'idx' => $idx,
                    'account' => $targetAccount,
                    'pub' => $pub,
                    'captured_pending_at' => $entry['captured_pending_at'],
                    'captured_sync_version' => $entry['captured_sync_version'],
                    'mlm' => $mlm,
                    'payload' => $payload,
                ];

                if ($isReduction) {
                    $reductions[] = $workItem;
                } else {
                    $increases[] = $workItem;
                }
            }

            if (! $applyMeli || ($reductions === [] && $increases === [])) {
                continue;
            }

            // Lock a nivel SKU para evitar redistribuciones concurrentes o competencia entre motores.
            $skuLock = Cache::lock('syscom:meli:sku-sync:'.$sku, 90);
            if (! $skuLock->get()) {
                foreach (array_merge($reductions, $increases) as $work) {
                    $meliActionsByIdx[$work['idx']] = 'skipped_sku_locked';
                }

                continue;
            }

            try {
                $reductionFailed = false;

                // Fase 2A: Confirmar TODAS las reducciones / pausas primero.
                foreach ($reductions as $work) {
                    if ($stats['requests_used'] >= $maxRequests || $stats['meli_updated'] >= $maxPuts) {
                        $stats['stopped_reason'] = $stats['meli_updated'] >= $maxPuts ? 'max_puts_reached' : 'max_requests_reached';
                        $meliActionsByIdx[$work['idx']] = 'deferred_budget';
                        $reductionFailed = true;

                        continue;
                    }

                    $action = $this->applyMeliPutWithLock(
                        account: $work['account'],
                        pub: $work['pub'],
                        capturedSyncVersion: $work['captured_sync_version'],
                        capturedPendingAt: $work['captured_pending_at'],
                        mlm: $work['mlm'],
                        payload: $work['payload'],
                        maxAttempts: $maxAttempts,
                        maxRetryDelay: $maxRetryDelay,
                        delayMs: $delayMs,
                        stats: $stats,
                        issues: $issues,
                    );
                    $meliActionsByIdx[$work['idx']] = $action;

                    if ($action !== 'updated_meli') {
                        $reductionFailed = true;
                    }
                }

                // Fase 2B: Solo ejecutar incrementos si TODAS las reducciones del SKU fueron confirmadas.
                foreach ($increases as $work) {
                    if ($reductionFailed) {
                        $stats['meli_increases_blocked_by_reduction']++;
                        $meliActionsByIdx[$work['idx']] = 'blocked_failed_reduction';
                        $issues[] = [
                            'type' => 'increase_blocked_by_failed_reduction',
                            'sku' => $sku,
                            'mlm' => $work['mlm'],
                            'account_id' => $work['account']->id,
                            'message' => "Incremento bloqueado en {$work['mlm']} porque falló o se difirió una reducción previa en el mismo SKU {$sku}.",
                        ];

                        continue;
                    }

                    if ($stats['requests_used'] >= $maxRequests || $stats['meli_updated'] >= $maxPuts) {
                        $stats['stopped_reason'] = $stats['meli_updated'] >= $maxPuts ? 'max_puts_reached' : 'max_requests_reached';
                        $meliActionsByIdx[$work['idx']] = 'deferred_budget';

                        continue;
                    }

                    $meliActionsByIdx[$work['idx']] = $this->applyMeliPutWithLock(
                        account: $work['account'],
                        pub: $work['pub'],
                        capturedSyncVersion: $work['captured_sync_version'],
                        capturedPendingAt: $work['captured_pending_at'],
                        mlm: $work['mlm'],
                        payload: $work['payload'],
                        maxAttempts: $maxAttempts,
                        maxRetryDelay: $maxRetryDelay,
                        delayMs: $delayMs,
                        stats: $stats,
                        issues: $issues,
                    );
                }
            } finally {
                $skuLock->release();
            }
        }

        foreach ($evaluatedEntries as $idx => $entry) {
            if (count($reportRows) >= self::MAX_REPORT_ROWS) {
                break;
            }
            $reportRows[] = [
                'id' => $entry['pub']->id,
                'mlm' => $entry['mlm'],
                'sku' => $entry['sku'],
                'local_account_id' => $entry['pub']->meli_account_id,
                'remote_seller_id' => $entry['remote_seller_id'],
                'matched_account_id' => $entry['matched_account']?->id,
                'local_status' => $entry['local_status'],
                'remote_status' => $entry['remote_status'],
                'local_qty' => $entry['local_qty'],
                'remote_qty' => $entry['remote_qty'],
                'syscom_stock_hermosillo' => $entry['syscom_stock'],
                'stock_state' => $entry['stock_state']['status'],
                'flags' => array_values(array_unique($entry['flags'])),
                'local_action' => $entry['local_action'],
                'meli_action' => $meliActionsByIdx[$idx] ?? 'none',
            ];
        }

        return [
            'ok' => $stats['http_errors'] === 0 && $stats['meli_failed'] === 0,
            'mode' => $this->modeLabel($applyLocal, $applyMeli),
            'stats' => $stats,
            'rows' => $reportRows,
            'issues' => $issues,
            'last_processed_id' => $lastProcessedId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyStats(): array
    {
        return [
            'evaluated' => 0,
            'remote_fetched' => 0,
            'unassigned_account' => 0,
            'account_verified_match' => 0,
            'seller_mismatch' => 0,
            'owner_unmatched' => 0,
            'moderated' => 0,
            'recovered_from_restricted' => 0,
            'active_zero_stock' => 0,
            'status_drift' => 0,
            'qty_drift' => 0,
            'stale' => 0,
            'stock_unknown' => 0,
            'stock_stale' => 0,
            'product_not_found' => 0,
            'shared_sku_overexposure' => 0,
            'local_reconcile_candidates' => 0,
            'local_updated' => 0,
            'meli_update_candidates' => 0,
            'meli_updated' => 0,
            'meli_skipped_moderated' => 0,
            'meli_skipped_seller_mismatch' => 0,
            'meli_skipped_inventory_owned' => 0,
            'meli_skipped_inventory_model' => 0,
            'meli_skipped_unconfirmed_stock' => 0,
            'meli_skipped_pilot_allowlist' => 0,
            'meli_skipped_shared_policy_disabled' => 0,
            'meli_skipped_noop' => 0,
            'meli_increases_blocked_by_reduction' => 0,
            'meli_failed' => 0,
            'http_errors' => 0,
            'rate_limited_429' => 0,
            'requests_used' => 0,
            'stopped_reason' => null,
        ];
    }

    /**
     * @param  list<string>  $skus
     * @param  list<string>  $mlms
     * @param  Collection<string, MeliAccount>  $accountsBySellerId
     */
    private function buildPublicationsQuery(
        array $skus,
        array $mlms,
        ?string $accountFilter,
        Collection $accountsBySellerId,
        int $afterId,
        bool $onlyStale,
        int $staleDays,
        bool $onlyZeroStock,
        bool $onlyPending,
    ): Builder {
        $prefix = (string) config('syscom.sku_prefix', 'SYSCOM');

        $query = MeliPublication::query()
            ->where(function (Builder $q): void {
                $q->where('is_current', true)->orWhereNull('is_current');
            })
            ->whereNotNull('mlm')
            ->where('mlm', '!=', '')
            ->where('sku', 'like', $prefix.'-%');

        if ($afterId > 0) {
            $query->where('id', '>', $afterId);
        }

        if ($skus !== []) {
            $query->whereIn('sku', $skus);
        }

        if ($mlms !== []) {
            $query->whereIn('mlm', $mlms);
        }

        if ($accountFilter !== null) {
            if (strtolower($accountFilter) === 'unassigned' || strtolower($accountFilter) === 'null') {
                $query->whereNull('meli_account_id');
            } elseif (ctype_digit($accountFilter)) {
                $matchedBySeller = $accountsBySellerId->get($accountFilter);
                if ($matchedBySeller !== null) {
                    $query->where('meli_account_id', (int) $matchedBySeller->id);
                } else {
                    $query->where('meli_account_id', (int) $accountFilter);
                }
            }
        }

        if ($onlyStale) {
            $cutoff = now()->subDays($staleDays);
            $query->where(function (Builder $q) use ($cutoff): void {
                $q->whereNull('last_sync_at')
                    ->orWhere('last_sync_at', '<=', $cutoff);
            });
        }

        if ($onlyPending && self::hasPendingColumn()) {
            $query->whereNotNull('syscom_sync_pending_at');
        }

        if ($onlyZeroStock) {
            $zeroSkus = SyscomProduct::query()
                ->where('stock_hermosillo', '<=', 0)
                ->pluck('syscom_producto_id')
                ->map(static fn ($id): string => $prefix.'-'.((int) $id))
                ->all();

            if ($zeroSkus === []) {
                $query->whereRaw('0 = 1');
            } else {
                $query->whereIn('sku', $zeroSkus);
            }
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $remoteItem
     * @param  list<string>  $remoteSubStatus
     * @param  CarbonInterface|null|false  $clearPendingIfNotNewerThan  false = no tocar `syscom_sync_pending_at`
     */
    private function persistLocalReconciliation(
        MeliPublication $pub,
        array $remoteItem,
        string $remoteStatus,
        array $remoteSubStatus,
        ?MeliAccount $verifiedAccount,
        bool $markStockApplied,
        ?int $clearPendingVersion,
        CarbonInterface|null|false $clearPendingIfNotNewerThan,
    ): void {
        $oldRaw = is_array($pub->raw) ? $pub->raw : [];
        $metadata = [];
        foreach (['metrics', 'moderations', 'visits', 'conversion', 'deleted_from_panel_at'] as $metaKey) {
            if (array_key_exists($metaKey, $oldRaw)) {
                $metadata[$metaKey] = $oldRaw[$metaKey];
            }
        }

        $now = now();
        $updates = [
            'status' => $remoteStatus !== '' ? $remoteStatus : $pub->status,
            'sub_status' => $remoteSubStatus,
            'permalink' => $remoteItem['permalink'] ?? $pub->permalink,
            'last_sync_at' => $now,
            'raw' => [
                'item' => $remoteItem,
                ...$metadata,
                'syscom_reconcile' => [
                    'synced_at' => $now->toIso8601String(),
                    'seller_id' => (string) ($remoteItem['seller_id'] ?? ''),
                ],
            ],
        ];

        if ($verifiedAccount !== null && $pub->meli_account_id === null) {
            $updates['meli_account_id'] = (int) $verifiedAccount->id;
        }

        if ($markStockApplied && self::hasStockAppliedColumn($pub->getConnectionName())) {
            $updates['syscom_stock_applied_at'] = $now;
        }

        $pub->forceFill($updates)->save();

        if ($clearPendingIfNotNewerThan !== false) {
            $this->clearPendingCompareAndSwap($pub, $clearPendingVersion, $clearPendingIfNotNewerThan, false);
        }
    }

    /**
     * Limpia `syscom_sync_pending_at` usando Compare-And-Swap por generación monotónica (`syscom_sync_version`)
     * para garantizar seguridad incluso cuando dos actualizaciones ocurren dentro del mismo segundo.
     */
    private function clearPendingCompareAndSwap(
        MeliPublication $pub,
        ?int $capturedSyncVersion,
        ?CarbonInterface $capturedPendingAt,
        bool $alsoMarkStockApplied,
    ): void {
        $conn = $pub->getConnectionName();
        $hasPending = self::hasPendingColumn($conn);
        $hasVersion = self::hasSyncVersionColumn($conn);
        $hasApplied = $alsoMarkStockApplied && self::hasStockAppliedColumn($conn);

        if (! $hasPending && ! $hasApplied) {
            return;
        }

        $now = now();

        if ($hasPending) {
            $update = [
                'syscom_sync_pending_at' => null,
                'updated_at' => $now,
            ];
            if ($hasApplied) {
                $update['syscom_stock_applied_at'] = $now;
            }

            $q = DB::connection($conn)->table('meli_publications')->where('id', $pub->id);
            if ($hasVersion && $capturedSyncVersion !== null) {
                $q->whereRaw('COALESCE(syscom_sync_version, 0) = ?', [$capturedSyncVersion]);
            }
            if ($capturedPendingAt === null) {
                $q->whereNull('syscom_sync_pending_at');
            } else {
                $q->where(static function ($nested) use ($capturedPendingAt): void {
                    $nested->whereNull('syscom_sync_pending_at')
                        ->orWhere('syscom_sync_pending_at', '<=', $capturedPendingAt);
                });
            }
            $affected = $q->update($update);

            if ($affected === 0 && $hasApplied) {
                // Hubo una generación pendiente más reciente (incluso en el mismo segundo):
                // conservar `syscom_sync_pending_at` y solo registrar `syscom_stock_applied_at`.
                DB::connection($conn)->table('meli_publications')
                    ->where('id', $pub->id)
                    ->update(['syscom_stock_applied_at' => $now]);
            }

            return;
        }

        if ($hasApplied) {
            DB::connection($conn)->table('meli_publications')
                ->where('id', $pub->id)
                ->update(['syscom_stock_applied_at' => $now]);
        }
    }

    /**
     * @param  list<string>  $remoteSubStatus
     * @return array<string, mixed>|null
     */
    private function buildMeliUpdatePayload(
        string $remoteStatus,
        array $remoteSubStatus,
        ?int $remoteQty,
        int $targetQty,
        int $pauseAtOrBelow,
        bool $autoReactivatePaused,
    ): ?array {
        $targetQty = max(0, $targetQty);

        if ($pauseAtOrBelow >= 0 && $targetQty <= $pauseAtOrBelow) {
            if ($remoteStatus === 'paused' && ($remoteQty === null || $remoteQty === 0)) {
                return null;
            }

            return [
                'status' => 'paused',
                'available_quantity' => 0,
            ];
        }

        // Stock positivo disponible en Hermosillo:
        if ($remoteStatus === 'paused') {
            // Nunca reactivar publicaciones pausadas manualmente; solo si auto_reactivate_paused=true
            // y sub_status confirma explícitamente pausa automática por out_of_stock.
            $lowerSubs = array_map(static fn (string $s): string => strtolower(trim($s)), $remoteSubStatus);
            $isOutOfStockPause = in_array('out_of_stock', $lowerSubs, true);

            if (! $autoReactivatePaused || ! $isOutOfStockPause) {
                return null;
            }

            return [
                'status' => 'active',
                'available_quantity' => $targetQty,
            ];
        }

        if ($remoteStatus === 'active') {
            if ($remoteQty !== null && $remoteQty === $targetQty) {
                return null;
            }

            return [
                'available_quantity' => $targetQty,
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isReductionPayload(string $remoteStatus, ?int $remoteQty, array $payload): bool
    {
        if (strtolower((string) ($payload['status'] ?? '')) === 'paused') {
            return true;
        }

        if ($remoteStatus === 'paused' && strtolower((string) ($payload['status'] ?? '')) === 'active') {
            return false;
        }

        if (array_key_exists('available_quantity', $payload) && $remoteQty !== null) {
            return ((int) $payload['available_quantity']) < $remoteQty;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function applyMeliPutWithLock(
        MeliAccount $account,
        MeliPublication $pub,
        int $capturedSyncVersion,
        ?CarbonInterface $capturedPendingAt,
        string $mlm,
        array $payload,
        int $maxAttempts,
        int $maxRetryDelay,
        int $delayMs,
        array &$stats,
        array &$issues,
    ): string {
        $lock = Cache::lock(self::publicationWriteLockKey($mlm), 60);
        if (! $lock->get()) {
            return 'skipped_locked';
        }

        try {
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }

            $this->api->ensureFreshAccessToken($account);
            $stats['requests_used']++;

            $resp = $this->api->request(
                account: $account,
                method: 'put',
                path: "/items/{$mlm}",
                payload: $payload,
                maxAttempts: $maxAttempts,
                maxRetryDelaySeconds: $maxRetryDelay,
            );

            $updatedItem = $resp->json();
            if (is_array($updatedItem)) {
                $newStatus = strtolower(trim((string) ($updatedItem['status'] ?? $payload['status'] ?? $pub->status)));
                $newSubStatus = is_array($updatedItem['sub_status'] ?? null)
                    ? array_values(array_map('strval', $updatedItem['sub_status']))
                    : (is_array($pub->sub_status) ? $pub->sub_status : []);

                $this->persistLocalReconciliation(
                    pub: $pub,
                    remoteItem: $updatedItem,
                    remoteStatus: $newStatus,
                    remoteSubStatus: $newSubStatus,
                    verifiedAccount: $pub->meli_account_id === null ? $account : null,
                    markStockApplied: true,
                    clearPendingVersion: $capturedSyncVersion,
                    clearPendingIfNotNewerThan: $capturedPendingAt,
                );
            } else {
                $this->clearPendingCompareAndSwap($pub, $capturedSyncVersion, $capturedPendingAt, true);
            }

            DB::table('syscom_meli_queues')
                ->where('mlm', $mlm)
                ->update([
                    'last_stock_synced_at' => now(),
                    'updated_at' => now(),
                ]);

            $stats['meli_updated']++;

            Log::info('SYSCOM reconcile PUT aplicado en Mercado Libre', [
                'account_id' => $account->id,
                'mlm' => $mlm,
                'sku' => $pub->sku,
                'payload' => $payload,
            ]);

            return 'updated_meli';
        } catch (MeliApiRequestException $e) {
            $stats['meli_failed']++;
            $stats['http_errors']++;
            if ($e->httpStatus() === 429) {
                $stats['rate_limited_429']++;
            }
            $this->markPublicationsPending([$pub], true);
            $issues[] = [
                'type' => $e->httpStatus() === 429 ? 'put_429' : 'put_failed',
                'mlm' => $mlm,
                'sku' => $pub->sku,
                'account_id' => $account->id,
                'message' => $this->api->sanitizeMessage($e->getMessage()),
            ];

            return $e->httpStatus() === 429 ? 'failed_429' : 'failed_put';
        } catch (Throwable $e) {
            $stats['meli_failed']++;
            $this->markPublicationsPending([$pub], true);
            $issues[] = [
                'type' => 'put_exception',
                'mlm' => $mlm,
                'sku' => $pub->sku,
                'account_id' => $account->id,
                'message' => $this->api->sanitizeMessage($e->getMessage()),
            ];

            return 'failed_put';
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<MeliPublication>  $pubs
     */
    private function markPublicationsPending(array $pubs, bool $writeEnabled): void
    {
        if (! $writeEnabled || $pubs === [] || ! self::hasPendingColumn()) {
            return;
        }

        $ids = array_map(static fn (MeliPublication $p): int => (int) $p->id, $pubs);
        $update = [
            'syscom_sync_pending_at' => now(),
            'updated_at' => now(),
        ];
        if (self::hasSyncVersionColumn()) {
            $update['syscom_sync_version'] = DB::raw('COALESCE(syscom_sync_version, 0) + 1');
        }

        DB::table('meli_publications')
            ->whereIn('id', $ids)
            ->update($update);
    }

    private function modeLabel(bool $applyLocal, bool $applyMeli): string
    {
        if ($applyMeli) {
            return 'apply-meli';
        }
        if ($applyLocal) {
            return 'apply-local';
        }

        return 'dry-run';
    }
}
