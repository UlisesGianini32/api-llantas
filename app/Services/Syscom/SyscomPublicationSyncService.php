<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\SyscomProduct;
use App\Services\InventoryMeliStockOwnershipService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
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

    /** @var array<string, bool> */
    private static array $pendingColumnCache = [];

    public function __construct(
        private readonly MeliAccountApiClient $api,
        private readonly InventoryMeliStockOwnershipService $stockOwnership,
    ) {}

    public static function hasPendingColumn(?string $connection = null): bool
    {
        $conn = $connection ?: (string) config('database.default', 'mysql');

        try {
            return Schema::connection($conn)->hasColumn('meli_publications', 'syscom_sync_pending_at');
        } catch (Throwable) {
            return false;
        }
    }

    public static function resetSchemaCache(): void
    {
        self::$pendingColumnCache = [];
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
     * Calcula la asignación segura de stock por publicación cuando un mismo SKU SYSCOM
     * tiene múltiples publicaciones elegibles (no moderadas) para evitar sobreventas.
     *
     * @param  list<array{mlm: string, remote_status: string, id: int}>  $eligiblePublications
     * @return array<string, int> mapa mlm => cantidad asignada
     */
    public static function allocateSharedSkuStock(int $hermosilloStock, array $eligiblePublications, ?string $policy = null): array
    {
        $stock = max(0, $hermosilloStock);
        $count = count($eligiblePublications);
        if ($count === 0) {
            return [];
        }

        $mode = strtolower(trim((string) ($policy ?? config('syscom.publications.shared_sku_stock_policy', 'split'))));
        $allocation = [];

        if ($stock === 0) {
            foreach ($eligiblePublications as $pub) {
                $allocation[$pub['mlm']] = 0;
            }

            return $allocation;
        }

        if ($mode === 'full' || $count === 1) {
            foreach ($eligiblePublications as $pub) {
                $allocation[$pub['mlm']] = $stock;
            }

            return $allocation;
        }

        // Orden determinístico: activas primero, luego menor ID local (publicación primaria primero).
        usort($eligiblePublications, static function (array $a, array $b): int {
            $aActive = strtolower($a['remote_status']) === 'active' ? 0 : 1;
            $bActive = strtolower($b['remote_status']) === 'active' ? 0 : 1;
            if ($aActive !== $bActive) {
                return $aActive <=> $bActive;
            }

            return ((int) $a['id']) <=> ((int) $b['id']);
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
     * - `apply_meli => true`: además aplica PUT de stock/pausa en publicaciones elegibles (nunca moderadas).
     *
     * @param  array{
     *     apply_local?: bool,
     *     apply_meli?: bool,
     *     skus?: list<string>,
     *     mlms?: list<string>,
     *     account?: ?string,
     *     limit?: int,
     *     only_stale?: bool,
     *     only_zero_stock?: bool,
     *     only_pending?: bool,
     *     delay_ms?: int,
     *     max_requests?: int,
     *     stale_days?: int,
     *     max_attempts?: int,
     *     max_retry_delay?: int,
     * }  $options
     * @return array<string, mixed>
     */
    public function reconcile(array $options = []): array
    {
        $applyLocal = (bool) ($options['apply_local'] ?? false);
        $applyMeli = (bool) ($options['apply_meli'] ?? false);
        if ($applyMeli) {
            // Cualquier escritura en ML reconcilia también el snapshot local para mantener consistencia.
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
        $accountFilter = isset($options['account']) && trim((string) $options['account']) !== ''
            ? trim((string) $options['account'])
            : null;
        $limit = max(1, (int) ($options['limit'] ?? 100));
        $onlyStale = (bool) ($options['only_stale'] ?? false);
        $onlyZeroStock = (bool) ($options['only_zero_stock'] ?? false);
        $onlyPending = (bool) ($options['only_pending'] ?? false);
        $delayMs = max(0, min(10_000, (int) ($options['delay_ms'] ?? 0)));
        $maxRequests = max(1, (int) ($options['max_requests'] ?? 100));
        $staleDays = max(1, (int) ($options['stale_days'] ?? config('syscom.publications.stale_sync_days', 7)));
        $maxAttempts = max(1, min(5, (int) ($options['max_attempts'] ?? 3)));
        $maxRetryDelay = max(0, min(15, (int) ($options['max_retry_delay'] ?? 5)));

        $stats = [
            'evaluated' => 0,
            'remote_fetched' => 0,
            'unassigned_account' => 0,
            'account_verified_match' => 0,
            'seller_mismatch' => 0,
            'owner_unmatched' => 0,
            'moderated' => 0,
            'active_zero_stock' => 0,
            'status_drift' => 0,
            'qty_drift' => 0,
            'stale' => 0,
            'shared_sku_overexposure' => 0,
            'local_reconcile_candidates' => 0,
            'local_updated' => 0,
            'meli_update_candidates' => 0,
            'meli_updated' => 0,
            'meli_skipped_moderated' => 0,
            'meli_skipped_seller_mismatch' => 0,
            'meli_skipped_inventory_owned' => 0,
            'meli_skipped_noop' => 0,
            'meli_failed' => 0,
            'http_errors' => 0,
            'rate_limited_429' => 0,
            'requests_used' => 0,
            'stopped_reason' => null,
        ];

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
            ];
        }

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

        // Agrupar publicaciones por la cuenta con la que se hará el GET (respetando account_id cuando existe).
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
                    $batchError = $e->getMessage();
                    $issues[] = [
                        'type' => $e->httpStatus() === 429 ? 'http_429' : 'http_error',
                        'mlm' => implode(',', array_slice($batchMlms, 0, 5)),
                        'account_id' => $readAccount->id,
                        'message' => $batchError,
                    ];

                    if ($e->httpStatus() === 429) {
                        // Conservar pendientes y detener limpiamente para recuperación posterior.
                        $this->markPublicationsPending($batchPubs, $applyLocal);
                        $stats['stopped_reason'] = 'rate_limited_429';
                        break 2;
                    }
                } catch (Throwable $e) {
                    $stats['http_errors']++;
                    $batchError = $e->getMessage();
                    $issues[] = [
                        'type' => 'http_exception',
                        'mlm' => implode(',', array_slice($batchMlms, 0, 5)),
                        'account_id' => $readAccount->id,
                        'message' => $batchError,
                    ];
                }

                foreach ($batchPubs as $pub) {
                    $stats['evaluated']++;
                    $mlm = strtoupper(trim((string) $pub->mlm));
                    $sku = strtoupper(trim((string) $pub->sku));
                    $syscomProductoId = self::extractSyscomProductoIdFromSku($sku);
                    /** @var SyscomProduct|null $product */
                    $product = $syscomProductoId !== null ? $productsByProductoId->get($syscomProductoId) : null;
                    $syscomStock = $product !== null ? max(0, (int) ($product->stock_hermosillo ?? 0)) : null;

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

                    if ($remoteStatus === 'active' && $syscomStock === 0) {
                        $stats['active_zero_stock']++;
                        $flags[] = 'active_zero_stock';
                    }

                    $needsAccountBackfill = $pub->meli_account_id === null && $matchedAccount !== null;
                    $needsLocalReconcile = ! $sellerMismatch && ($statusDrift || $qtyDrift || $isStale || $needsAccountBackfill);
                    if ($needsLocalReconcile) {
                        $stats['local_reconcile_candidates']++;
                    }

                    $localAction = 'noop';
                    if ($sellerMismatch) {
                        $localAction = 'blocked_seller_mismatch';
                    } elseif ($needsLocalReconcile) {
                        if ($applyLocal) {
                            $this->persistLocalReconciliation(
                                pub: $pub,
                                remoteItem: $remoteItem,
                                remoteStatus: $remoteStatus,
                                remoteSubStatus: $remoteSubStatus,
                                verifiedAccount: $needsAccountBackfill ? $matchedAccount : null,
                                clearPending: $isModerated,
                            );
                            $stats['local_updated']++;
                            $localAction = 'updated_local';
                        } else {
                            $localAction = 'candidate_local';
                        }
                    }

                    $evaluatedEntries[] = [
                        'pub' => $pub,
                        'mlm' => $mlm,
                        'sku' => $sku,
                        'product' => $product,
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
        // FASE 2: Análisis de exposición compartida + Modificación ML (solo si --apply-meli)
        // ============================================================
        $entriesBySku = [];
        foreach ($evaluatedEntries as $idx => $entry) {
            $entriesBySku[$entry['sku']][] = $idx;
        }

        $plannedStockByMlm = [];
        foreach ($entriesBySku as $sku => $indexes) {
            $syscomStock = $evaluatedEntries[$indexes[0]]['syscom_stock'];
            $activeExposure = 0;
            $eligibleForAllocation = [];

            foreach ($indexes as $idx) {
                $e = $evaluatedEntries[$idx];
                if ($e['remote_status'] === 'active' && $e['remote_qty'] !== null) {
                    $activeExposure += $e['remote_qty'];
                }
                if (! $e['is_moderated'] && ! $e['seller_mismatch'] && ! $e['owner_unmatched'] && $e['matched_account'] !== null) {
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

            if ($syscomStock !== null && $eligibleForAllocation !== []) {
                $allocated = self::allocateSharedSkuStock($syscomStock, $eligibleForAllocation);
                foreach ($allocated as $mlmKey => $qty) {
                    $plannedStockByMlm[$mlmKey] = $qty;
                }
            }
        }

        foreach ($evaluatedEntries as $entry) {
            /** @var MeliPublication $pub */
            $pub = $entry['pub'];
            $mlm = $entry['mlm'];
            $sku = $entry['sku'];
            $remoteStatus = $entry['remote_status'];
            $remoteQty = $entry['remote_qty'];
            $syscomStock = $entry['syscom_stock'];
            /** @var MeliAccount|null $targetAccount */
            $targetAccount = $entry['matched_account'];
            $meliAction = 'none';

            if ($entry['seller_mismatch'] || $entry['owner_unmatched'] || $targetAccount === null) {
                $stats['meli_skipped_seller_mismatch']++;
                $meliAction = 'blocked_owner';
            } elseif ($entry['is_moderated']) {
                // PROHIBIDO modificar o reactivar publicaciones moderadas / restringidas.
                $stats['meli_skipped_moderated']++;
                $meliAction = 'protected_moderated';
            } elseif ($syscomStock === null) {
                $meliAction = 'skipped_unknown_stock';
            } elseif ($this->stockOwnership->shouldSkipLegacyListing((int) $targetAccount->id, $mlm)) {
                $stats['meli_skipped_inventory_owned']++;
                $meliAction = 'protected_inventory_owned';
            } else {
                $targetQty = $plannedStockByMlm[$mlm] ?? $syscomStock;
                $payload = $this->buildMeliUpdatePayload($remoteStatus, $remoteQty, $targetQty, $pauseAtOrBelow);

                if ($payload === null) {
                    $stats['meli_skipped_noop']++;
                    $meliAction = 'noop';
                    if ($applyLocal) {
                        $this->clearPendingForPublication($pub);
                    }
                } else {
                    $stats['meli_update_candidates']++;
                    if (! $applyMeli) {
                        $meliAction = 'candidate_put:'.json_encode($payload, JSON_UNESCAPED_UNICODE);
                    } elseif ($stats['requests_used'] >= $maxRequests) {
                        $stats['stopped_reason'] = 'max_requests_reached';
                        $meliAction = 'deferred_budget';
                    } else {
                        $meliAction = $this->applyMeliPutWithLock(
                            account: $targetAccount,
                            pub: $pub,
                            mlm: $mlm,
                            payload: $payload,
                            maxAttempts: $maxAttempts,
                            maxRetryDelay: $maxRetryDelay,
                            delayMs: $delayMs,
                            stats: $stats,
                            issues: $issues,
                        );
                    }
                }
            }

            if (count($reportRows) < self::MAX_REPORT_ROWS) {
                $reportRows[] = [
                    'id' => $pub->id,
                    'mlm' => $mlm,
                    'sku' => $sku,
                    'local_account_id' => $pub->meli_account_id,
                    'remote_seller_id' => $entry['remote_seller_id'],
                    'matched_account_id' => $targetAccount?->id,
                    'local_status' => $entry['local_status'],
                    'remote_status' => $remoteStatus,
                    'local_qty' => $entry['local_qty'],
                    'remote_qty' => $remoteQty,
                    'syscom_stock_hermosillo' => $syscomStock,
                    'flags' => array_values(array_unique($entry['flags'])),
                    'local_action' => $entry['local_action'],
                    'meli_action' => $meliAction,
                ];
            }
        }

        return [
            'ok' => $stats['http_errors'] === 0 && $stats['meli_failed'] === 0,
            'mode' => $this->modeLabel($applyLocal, $applyMeli),
            'stats' => $stats,
            'rows' => $reportRows,
            'issues' => $issues,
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
     */
    private function persistLocalReconciliation(
        MeliPublication $pub,
        array $remoteItem,
        string $remoteStatus,
        array $remoteSubStatus,
        ?MeliAccount $verifiedAccount,
        bool $clearPending,
    ): void {
        $oldRaw = is_array($pub->raw) ? $pub->raw : [];
        $metadata = [];
        foreach (['metrics', 'moderations', 'visits', 'conversion', 'deleted_from_panel_at'] as $metaKey) {
            if (array_key_exists($metaKey, $oldRaw)) {
                $metadata[$metaKey] = $oldRaw[$metaKey];
            }
        }

        $updates = [
            'status' => $remoteStatus !== '' ? $remoteStatus : $pub->status,
            'sub_status' => $remoteSubStatus,
            'permalink' => $remoteItem['permalink'] ?? $pub->permalink,
            'last_sync_at' => now(),
            'raw' => [
                'item' => $remoteItem,
                ...$metadata,
                'syscom_reconcile' => [
                    'synced_at' => now()->toIso8601String(),
                    'seller_id' => (string) ($remoteItem['seller_id'] ?? ''),
                ],
            ],
        ];

        if ($verifiedAccount !== null && $pub->meli_account_id === null) {
            $updates['meli_account_id'] = (int) $verifiedAccount->id;
        }

        if ($clearPending && self::hasPendingColumn($pub->getConnectionName())) {
            $updates['syscom_sync_pending_at'] = null;
        }

        $pub->forceFill($updates)->save();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildMeliUpdatePayload(
        string $remoteStatus,
        ?int $remoteQty,
        int $targetQty,
        int $pauseAtOrBelow,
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
     * @param  array<string, mixed>  $stats
     * @param  list<array<string, mixed>>  $issues
     */
    private function applyMeliPutWithLock(
        MeliAccount $account,
        MeliPublication $pub,
        string $mlm,
        array $payload,
        int $maxAttempts,
        int $maxRetryDelay,
        int $delayMs,
        array &$stats,
        array &$issues,
    ): string {
        $lock = Cache::lock(sprintf('syscom:meli:pub:%d:%s', $account->id, $mlm), 60);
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
                    clearPending: true,
                );
            } else {
                $this->clearPendingForPublication($pub);
            }

            // Alinear también syscom_meli_queues si existe una fila para este MLM.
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
                'message' => $e->getMessage(),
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
                'message' => $e->getMessage(),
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
        DB::table('meli_publications')
            ->whereIn('id', $ids)
            ->update([
                'syscom_sync_pending_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function clearPendingForPublication(MeliPublication $pub): void
    {
        if (! self::hasPendingColumn($pub->getConnectionName())) {
            return;
        }

        if ($pub->syscom_sync_pending_at !== null) {
            $pub->forceFill(['syscom_sync_pending_at' => null])->save();
        }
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
