<?php

namespace App\Services;

use App\Models\Llanta;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Syscom\SyscomPublicationSyncService;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Pool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MeliSyncService
{
    protected $user;

    protected $client;

    protected $meliId;

    protected $accessToken;

    public function __construct(
        protected MeliOAuthService $meliOAuth,
        protected InventoryMeliStockOwnershipService $stockOwnership,
    ) {
        $this->user = User::whereNotNull('meli_id')
            ->whereNotNull('access_token')
            ->first();

        if (! $this->user) {
            throw new \Exception('No hay usuario con cuenta de MercadoLibre vinculada.');
        }

        $this->meliId = $this->user->meli_id;
        $this->accessToken = $this->user->access_token;

        $this->buildClient();
    }

    protected function buildClient(): void
    {
        $this->client = new Client([
            'headers' => [
                'Authorization' => 'Bearer '.$this->accessToken,
                'Content-Type' => 'application/json',
            ],
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function syncConcurrency(): int
    {
        return max(1, min(25, (int) config('services.meli.sync_concurrency', 8)));
    }

    protected function noopSkipPutEnabled(): bool
    {
        return (bool) config('services.meli.sync_skip_noop_puts', true);
    }

    /**
     * Cuerpo de ítem tal como viene en nuestra tabla (PUT devuelve el ítem plano o anidado bajo item).
     */
    protected function itemPayloadFromPublication(?MeliPublication $pub): ?array
    {
        if (! $pub || ! is_array($pub->raw)) {
            return null;
        }

        $r = $pub->raw;
        if (isset($r['item']) && is_array($r['item'])) {
            return $r['item'];
        }

        return $r;
    }

    protected function pricesRoughlyEqual(float $a, float $b): bool
    {
        return (int) round($a * 100 + 1e-9) === (int) round($b * 100 + 1e-9);
    }

    /**
     * ¿El último estado guardado ya coincide con lo que enviaríamos en PUT?
     */
    protected function rowMatchesPublication(array $row, ?MeliPublication $pub, bool $includeStock = true): bool
    {
        $item = $this->itemPayloadFromPublication($pub);
        if ($item === null) {
            return false;
        }

        if ($includeStock) {
            $targetQty = (int) $row['stock'];
            $curQty = (int) ($item['available_quantity'] ?? PHP_INT_MIN);
            if ($curQty !== $targetQty) {
                return false;
            }
        }

        if (! isset($item['price'])) {
            return false;
        }

        $curPrice = (float) $item['price'];
        if (! $this->pricesRoughlyEqual($curPrice, (float) $row['price'])) {
            return false;
        }

        if (isset($row['status']) && trim((string) $row['status']) !== '') {
            $want = mb_strtolower(trim((string) $row['status']));
            $have = mb_strtolower(trim((string) ($item['status'] ?? '')));
            if ($have === '') {
                $have = mb_strtolower(trim((string) ($pub->status ?? '')));
            }

            return $want === $have;
        }

        return true;
    }

    /**
     * Sincroniza stock, precio y publicaciones
     */
    public function syncStock()
    {
        Log::info('MELI SYNC: Iniciando sincronización');
        $this->ensureFreshToken();

        $this->syncLlantas();
        $this->syncProductosCompuestos();
        $this->syncSyscomPublications();

        Log::info('MELI SYNC: Sincronización completada');
        Log::info('==============================');
    }

    /**
     * Cuenta publicaciones SYSCOM con cambios locales pendientes de reflejar en Mercado Libre
     * (stock o precio pendiente). No depende de syscom_products.last_synced_at para evitar
     * barridos completos en corridas horarias sin cambios.
     */
    public function countPendingSyscomPublications(?int $userId = null): int
    {
        return (int) SyscomMeliQueue::query()
            ->whereNotNull('syscom_meli_queues.mlm')
            ->where('syscom_meli_queues.mlm', '!=', '')
            ->when($userId !== null && $userId > 0, static fn ($q) => $q->where('syscom_meli_queues.user_id', $userId))
            ->where(function ($q): void {
                $q->whereNull('syscom_meli_queues.last_stock_synced_at')
                    ->orWhereNull('syscom_meli_queues.last_price_synced_at');
            })
            ->count();
    }

    /**
     * Solo publicaciones SYSCOM (stock Hermosillo + pausa si no hay existencia local).
     *
     * @return array{
     *     evaluated:int,
     *     confirmed:int,
     *     skipped_noop:int,
     *     updated:int,
     *     failed:int,
     *     skipped_missing_user:int,
     *     skipped_missing_product:int,
     *     skipped_invalid_price:int
     * }
     */
    public function syncSyscomPublicationsOnly(
        ?int $userId = null,
        int $chunkSize = 100,
        bool $onlyPending = false,
        bool $forcePut = false,
    ): array {
        $this->ensureFreshToken();

        return $this->syncSyscomPublications($userId, $chunkSize, $onlyPending, $forcePut);
    }

    protected function syncLlantas()
    {
        $llantas = Llanta::all();
        Log::info("MELI SYNC: Sincronizando {$llantas->count()} llantas");

        foreach ($llantas as $llanta) {
            try {
                Log::debug("MELI SYNC: [LLANTA] Procesando SKU {$llanta->sku} | stock={$llanta->stock} | precio={$llanta->precio_ML}");

                $mlms = $this->findItemsBySku($llanta->sku);

                if (! empty($mlms)) {

                    // (Opcional) mantener columna MLM principal
                    $mlmPrincipal = $mlms[0];
                    if ($llanta->MLM !== $mlmPrincipal) {
                        $llanta->MLM = $mlmPrincipal;
                        $llanta->save();
                        Log::info("MELI SYNC: MLM principal actualizado -> {$llanta->sku} -> {$mlmPrincipal}");
                    }

                    $pauseAt = max(0, (int) config('services.meli.pause_llantas_when_stock_equals', 1));

                    $pubsByMlm = MeliPublication::query()
                        ->where('user_id', $this->user->id)
                        ->whereIn('mlm', $mlms)
                        ->get()
                        ->keyBy('mlm');

                    $rows = [];
                    foreach ($mlms as $mlm) {
                        $stock = (int) $llanta->stock;
                        $price = (float) $llanta->precio_ML;

                        $pub = $pubsByMlm->get($mlm);
                        $mlStatus = mb_strtolower((string) ($pub->status ?? ''));

                        $row = ['sku' => $llanta->sku, 'mlm' => $mlm, 'stock' => $stock, 'price' => $price];

                        if ($pauseAt > 0 && $stock === $pauseAt) {
                            $row['stock'] = max(1, $stock);
                            $row['status'] = 'paused';
                            $rows[] = $row;
                            Log::info("MELI SYNC: [LLANTA] SKU {$llanta->sku} stock={$stock} -> pausada en ML ({$mlm})");

                            continue;
                        }

                        $resume = ($pauseAt > 0 && $stock > $pauseAt && $mlStatus === 'paused');
                        if ($resume) {
                            $row['status'] = 'active';
                        }

                        $rows[] = $row;
                    }

                    $this->applyItemUpdatesConcurrent($rows, $pubsByMlm);

                    Log::info("MELI SYNC: [LLANTA] OK -> SKU {$llanta->sku} | MLMs=".implode(',', $mlms));

                } else {
                    Log::warning("MELI SYNC: [LLANTA] NO encontrado en ML -> SKU {$llanta->sku}");
                }

            } catch (\Throwable $e) {
                Log::error("MELI SYNC: Error llanta {$llanta->sku}: ".$e->getMessage());
            }
        }
    }

    protected function syncProductosCompuestos()
    {
        $productos = ProductoCompuesto::all();
        Log::info("MELI SYNC: Sincronizando {$productos->count()} compuestos");

        foreach ($productos as $producto) {
            try {
                Log::debug("MELI SYNC: [COMP] Procesando SKU {$producto->sku} | tipo={$producto->tipo} | stock={$producto->stock} | precio={$producto->precio_ML}");

                $mlms = $this->findItemsBySku($producto->sku);

                if (! empty($mlms)) {

                    $mlmPrincipal = $mlms[0];
                    if ($producto->MLM !== $mlmPrincipal) {
                        $producto->MLM = $mlmPrincipal;
                        $producto->save();
                        Log::info("MELI SYNC: MLM principal actualizado -> {$producto->sku} -> {$mlmPrincipal}");
                    }

                    $rows = [];
                    foreach ($mlms as $mlm) {
                        $rows[] = [
                            'sku' => $producto->sku,
                            'mlm' => $mlm,
                            'stock' => (int) $producto->stock,
                            'price' => (float) $producto->precio_ML,
                        ];
                    }

                    $this->applyItemUpdatesConcurrent($rows);

                    Log::info("MELI SYNC: [COMP] OK -> SKU {$producto->sku} | MLMs=".implode(',', $mlms));

                } else {
                    Log::warning("MELI SYNC: [COMP] NO encontrado en ML -> SKU {$producto->sku} ({$producto->tipo})");
                }

            } catch (\Throwable $e) {
                Log::error("MELI SYNC: Error compuesto {$producto->sku}: ".$e->getMessage());
            }
        }
    }

    /**
     * Sincroniza publicaciones SYSCOM en lotes acotados (sin cargar colecciones completas en RAM).
     *
     * @return array{
     *     evaluated:int,
     *     confirmed:int,
     *     skipped_noop:int,
     *     updated:int,
     *     failed:int,
     *     skipped_missing_user:int,
     *     skipped_missing_product:int,
     *     skipped_invalid_price:int
     * }
     */
    protected function syncSyscomPublications(
        ?int $onlyUserId = null,
        int $chunkSize = 100,
        bool $onlyPending = false,
        bool $forcePut = false,
    ): array {
        $chunkSize = max(1, min(250, $chunkSize));
        $pricing = app(SyscomProductPricingService::class);
        $publisher = app(SyscomMeliPublishService::class);

        $stats = [
            'evaluated' => 0,
            'confirmed' => 0,
            'skipped_noop' => 0,
            'updated' => 0,
            'failed' => 0,
            'skipped_missing_user' => 0,
            'skipped_missing_product' => 0,
            'skipped_invalid_price' => 0,
        ];

        // Exclusión explícita entre escritores SYSCOM (V02):
        // - Si legacy_queue_sync_enabled=false -> apagar escritor legacy globalmente.
        // - Si reconcile_apply_meli_enabled=true SIN pilot_mlms -> cutover completo, apagar escritor legacy globalmente.
        // - Si reconcile_apply_meli_enabled=true CON pilot_mlms -> modo piloto: omitir SOLO los MLMs del piloto
        //   para no dejar el resto del catálogo sin sincronización.
        $reconcileEnabled = (bool) config('syscom.publications.reconcile_apply_meli_enabled', false);
        $pilotMlms = array_values(array_unique(array_filter(array_map(
            static fn ($m): string => strtoupper(trim((string) $m)),
            (array) config('syscom.publications.reconcile_pilot_mlms', []),
        ))));

        if (! (bool) config('syscom.publications.legacy_queue_sync_enabled', true)) {
            Log::info('MELI SYNC: [SYSCOM] escritor legacy deshabilitado explícitamente (SYSCOM_LEGACY_QUEUE_SYNC_ENABLED=false)');

            return $stats;
        }

        if ($reconcileEnabled && $pilotMlms === []) {
            Log::info('MELI SYNC: [SYSCOM] escritor legacy omitido por cutover completo a reconciliador R4.5.3');

            return $stats;
        }

        $pilotMlmSet = ($reconcileEnabled && $pilotMlms !== []) ? array_fill_keys($pilotMlms, true) : [];

        $pendingScope = static function ($query) use ($onlyPending): void {
            if ($onlyPending) {
                $query->where(function ($q): void {
                    $q->whereNull('syscom_meli_queues.last_stock_synced_at')
                        ->orWhereNull('syscom_meli_queues.last_price_synced_at');
                });
            }
        };

        // Contabilizar publicaciones con user_id nulo o <= 0 para no ocultar registros sin procesar.
        $orphanUserCount = (int) SyscomMeliQueue::query()
            ->whereNotNull('syscom_meli_queues.mlm')
            ->where('syscom_meli_queues.mlm', '!=', '')
            ->when($onlyUserId !== null && $onlyUserId > 0, static fn ($q) => $q->whereRaw('0 = 1'))
            ->where(function ($q): void {
                $q->whereNull('syscom_meli_queues.user_id')
                    ->orWhere('syscom_meli_queues.user_id', '<=', 0);
            })
            ->tap($pendingScope)
            ->count();

        if ($orphanUserCount > 0) {
            $stats['skipped_missing_user'] += $orphanUserCount;
            Log::warning('MELI SYNC: [SYSCOM] publicaciones omitidas por user_id nulo o inválido', [
                'count' => $orphanUserCount,
            ]);
        }

        $userIds = SyscomMeliQueue::query()
            ->whereNotNull('syscom_meli_queues.mlm')
            ->where('syscom_meli_queues.mlm', '!=', '')
            ->whereNotNull('syscom_meli_queues.user_id')
            ->where('syscom_meli_queues.user_id', '>', 0)
            ->when($onlyUserId !== null && $onlyUserId > 0, static fn ($q) => $q->where('syscom_meli_queues.user_id', $onlyUserId))
            ->tap($pendingScope)
            ->distinct()
            ->orderBy('syscom_meli_queues.user_id')
            ->pluck('syscom_meli_queues.user_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        if ($userIds === []) {
            return $stats;
        }

        $pauseAtOrBelow = (int) config('services.meli.pause_syscom_when_stock_at_or_below', 0);

        foreach ($userIds as $userId) {
            $mlUser = User::query()
                ->where('id', $userId)
                ->whereNotNull('access_token')
                ->where('access_token', '!=', '')
                ->whereNotNull('meli_id')
                ->where('meli_id', '!=', '')
                ->first();

            if (! $mlUser) {
                $missingUserRows = (int) SyscomMeliQueue::query()
                    ->where('syscom_meli_queues.user_id', $userId)
                    ->whereNotNull('syscom_meli_queues.mlm')
                    ->where('syscom_meli_queues.mlm', '!=', '')
                    ->tap($pendingScope)
                    ->count();

                $stats['skipped_missing_user'] += $missingUserRows;
                Log::warning('MELI SYNC: [SYSCOM] publicaciones omitidas por usuario inexistente o sin token/meli_id', [
                    'user_id' => $userId,
                    'count' => $missingUserRows,
                ]);

                continue;
            }

            $this->runWithMeliUser($mlUser, function () use (
                $mlUser,
                $pricing,
                $publisher,
                $pauseAtOrBelow,
                $chunkSize,
                $pendingScope,
                $forcePut,
                $pilotMlmSet,
                &$stats,
            ): void {
                $queueQuery = SyscomMeliQueue::query()
                    ->select([
                        'syscom_meli_queues.id',
                        'syscom_meli_queues.user_id',
                        'syscom_meli_queues.syscom_product_id',
                        'syscom_meli_queues.syscom_producto_id',
                        'syscom_meli_queues.price_scope',
                        'syscom_meli_queues.price_mode',
                        'syscom_meli_queues.desired_price',
                        'syscom_meli_queues.mlm',
                        'syscom_meli_queues.last_stock_synced_at',
                        'syscom_meli_queues.last_price_synced_at',
                    ])
                    ->where('syscom_meli_queues.user_id', $mlUser->id)
                    ->whereNotNull('syscom_meli_queues.mlm')
                    ->where('syscom_meli_queues.mlm', '!=', '')
                    ->tap($pendingScope);

                $batchNumber = 0;
                $queueQuery->chunkById($chunkSize, function (Collection $chunk) use (
                    $mlUser,
                    $pricing,
                    $publisher,
                    $pauseAtOrBelow,
                    $forcePut,
                    $pilotMlmSet,
                    &$stats,
                    &$batchNumber,
                ): void {
                    $batchNumber++;

                    $productIds = $chunk
                        ->pluck('syscom_product_id')
                        ->map(static fn ($id): int => (int) $id)
                        ->filter(static fn (int $id): bool => $id > 0)
                        ->unique()
                        ->values()
                        ->all();

                    $productsById = $productIds !== []
                        ? SyscomProduct::query()
                            ->select([
                                'id',
                                'syscom_producto_id',
                                'stock_hermosillo',
                                'precio_lista',
                                'precio_especial',
                                'precio_descuento',
                            ])
                            ->whereIn('id', $productIds)
                            ->get()
                            ->keyBy('id')
                        : collect();

                    $mlms = $chunk
                        ->pluck('mlm')
                        ->filter()
                        ->map(static fn ($m): string => (string) $m)
                        ->unique()
                        ->values()
                        ->all();

                    $pubsByMlm = MeliPublication::query()
                        ->select(['id', 'user_id', 'mlm', 'sku', 'status', 'sub_status', 'raw'])
                        ->where('user_id', $mlUser->id)
                        ->whereIn('mlm', $mlms)
                        ->get()
                        ->keyBy('mlm');

                    $rows = [];
                    $rowBuildFailedMlms = [];
                    foreach ($chunk as $q) {
                        $p = $productsById->get($q->syscom_product_id);
                        if (! $p instanceof SyscomProduct) {
                            $stats['skipped_missing_product']++;
                            Log::warning('MELI SYNC: [SYSCOM] publicación omitida por producto SYSCOM inexistente', [
                                'user_id' => $mlUser->id,
                                'mlm' => $q->mlm,
                                'syscom_product_id' => $q->syscom_product_id,
                            ]);

                            continue;
                        }

                        try {
                            $isManual = strtolower((string) ($q->price_mode ?? 'auto')) === 'manual';
                            // Fallback puntual solo si las 3 columnas numéricas de precio están en 0.
                            if (
                                ! $isManual
                                && (float) ($p->precio_lista ?? 0) <= 0
                                && (float) ($p->precio_especial ?? 0) <= 0
                                && (float) ($p->precio_descuento ?? 0) <= 0
                            ) {
                                $rawFallback = SyscomProduct::query()
                                    ->select(['id', 'raw_list', 'raw_detail'])
                                    ->find($p->id);
                                if ($rawFallback) {
                                    $p->raw_list = $rawFallback->raw_list;
                                    $p->raw_detail = $rawFallback->raw_detail;
                                }
                            }

                            $scope = (string) ($q->price_scope ?: 'llanta');
                            $price = (float) $pricing->priceFor($p, $scope, $q);
                            $stock = (int) ($p->stock_hermosillo ?? 0);

                            if ($price <= 0) {
                                $stats['skipped_invalid_price']++;
                                Log::warning("MELI SYNC: [SYSCOM] precio 0, omite -> {$q->mlm}");

                                continue;
                            }

                            $sku = $publisher->makeSku((int) $p->syscom_producto_id);
                            if ($isManual) {
                                Log::debug("MELI SYNC: [SYSCOM] precio MANUAL \${$price} -> {$q->mlm}");
                            }

                            $mlm = (string) $q->mlm;
                            if ($pilotMlmSet !== [] && isset($pilotMlmSet[strtoupper(trim($mlm))])) {
                                Log::info("MELI SYNC: [SYSCOM] MLM {$mlm} asignado a piloto reconciliador R4.5.3 -> omitido en escritor legacy");

                                continue;
                            }
                            $row = [
                                'sku' => $sku,
                                'mlm' => $mlm,
                                'stock' => $stock,
                                'price' => $price,
                            ];

                            $pub = $pubsByMlm->get($mlm);
                            $mlStatus = mb_strtolower((string) ($pub->status ?? ''));

                            // Proteger publicaciones moderadas o restringidas: nunca enviar PUT ni reactivar.
                            if ($pub !== null && MeliPublication::esEstadoRestringido($pub->status, $pub->sub_status)) {
                                Log::info("MELI SYNC: [SYSCOM] publicación protegida por estado restringido ({$mlStatus}) -> se omite PUT ({$mlm})");

                                continue;
                            }

                            $autoReactivatePaused = (bool) config('syscom.publications.auto_reactivate_paused', false);
                            $subStatuses = is_array($pub?->sub_status)
                                ? array_map(static fn ($s): string => mb_strtolower(trim((string) $s)), $pub->sub_status)
                                : [];
                            $isOutOfStockPause = in_array('out_of_stock', $subStatuses, true);

                            if ($pauseAtOrBelow >= 0 && $stock <= $pauseAtOrBelow) {
                                $row['status'] = 'paused';
                                Log::info("MELI SYNC: [SYSCOM] stock={$stock} (Hermosillo) -> pausada en ML ({$mlm})");
                            } elseif ($mlStatus === 'paused' && $stock > $pauseAtOrBelow) {
                                if ($autoReactivatePaused && $isOutOfStockPause) {
                                    $row['status'] = 'active';
                                    Log::info("MELI SYNC: [SYSCOM] stock={$stock} (Hermosillo) -> reactivada en ML ({$mlm}) [out_of_stock]");
                                } else {
                                    Log::info("MELI SYNC: [SYSCOM] pausa preservada en ML ({$mlm}); auto_reactivate_paused="
                                        .($autoReactivatePaused ? 'true' : 'false')
                                        .', out_of_stock='.($isOutOfStockPause ? 'true' : 'false'));
                                }
                            }

                            $rows[] = $row;
                        } catch (\Throwable $e) {
                            $stats['failed']++;
                            $rowBuildFailedMlms[] = (string) $q->mlm;
                            Log::error("MELI SYNC: [SYSCOM] error armando fila {$q->mlm}: ".$e->getMessage());
                        }
                    }

                    $stats['evaluated'] += count($rows);

                    // Adquirir lock compartido por MLM (V02) para evitar carreras contra otros escritores SYSCOM.
                    $acquiredLocks = [];
                    $unlockedRows = [];
                    foreach ($rows as $row) {
                        $mlmKey = (string) $row['mlm'];
                        $lock = Cache::lock(SyscomPublicationSyncService::publicationWriteLockKey($mlmKey), 60);
                        if ($lock->get()) {
                            $acquiredLocks[$mlmKey] = $lock;
                            $unlockedRows[] = $row;
                        } else {
                            $rowBuildFailedMlms[] = $mlmKey;
                            $stats['failed']++;
                            Log::info('MELI SYNC: [SYSCOM] publicación bloqueada por otro escritor concurrente', ['mlm' => $mlmKey]);
                        }
                    }

                    try {
                        $batchResult = $this->applyItemUpdatesConcurrent($unlockedRows, $pubsByMlm, $forcePut);
                    } finally {
                        foreach ($acquiredLocks as $lock) {
                            $lock->release();
                        }
                    }
                    $confirmedMlms = $batchResult['confirmed_mlms'];
                    $failedMlms = array_values(array_unique(array_merge(
                        $rowBuildFailedMlms,
                        $batchResult['failed_mlms'],
                    )));

                    $stats['confirmed'] += count($confirmedMlms);
                    $stats['skipped_noop'] += $batchResult['skipped_noop'];
                    $stats['updated'] += $batchResult['updated'];
                    $stats['failed'] += $batchResult['failed'];

                    $now = now();
                    if ($confirmedMlms !== []) {
                        DB::table('syscom_meli_queues')
                            ->where('user_id', $mlUser->id)
                            ->whereIn('mlm', $confirmedMlms)
                            ->update([
                                'last_stock_synced_at' => $now,
                                'last_price_synced_at' => $now,
                                'updated_at' => $now,
                            ]);
                    }

                    // Cualquier publicación fallida (incluso en --sync-ml-only o --force-sync-ml)
                    // se marca explícitamente pendiente limpiando ambos timestamps.
                    if ($failedMlms !== []) {
                        DB::table('syscom_meli_queues')
                            ->where('user_id', $mlUser->id)
                            ->whereIn('mlm', $failedMlms)
                            ->update([
                                'last_stock_synced_at' => null,
                                'last_price_synced_at' => null,
                                'updated_at' => $now,
                            ]);
                    }

                    unset($rows, $pubsByMlm, $productsById, $mlms, $productIds, $confirmedMlms, $failedMlms, $rowBuildFailedMlms, $batchResult, $chunk);
                    if ($batchNumber % 5 === 0) {
                        gc_collect_cycles();
                    }
                }, 'syscom_meli_queues.id', 'id');
            });
        }

        Log::info('MELI SYNC: Sincronización SYSCOM completada', $stats);

        return $stats;
    }

    protected function runWithMeliUser(User $user, \Closure $fn): void
    {
        $backup = [
            'user' => $this->user,
            'meliId' => $this->meliId,
            'accessToken' => $this->accessToken,
        ];
        $this->user = $user;
        $this->meliId = (int) $user->meli_id;
        $this->accessToken = (string) $user->access_token;
        $this->buildClient();
        $this->ensureFreshToken();
        try {
            $fn();
        } finally {
            $this->user = $backup['user'];
            $this->meliId = $backup['meliId'];
            $this->accessToken = $backup['accessToken'];
            $this->buildClient();
        }
    }

    /**
     * Busca TODOS los items por seller_sku
     * ✅ Si recibe 401, refresca token y reintenta 1 vez.
     */
    protected function findItemsBySku(string $sku): array
    {
        $url = "https://api.mercadolibre.com/users/{$this->meliId}/items/search?seller_sku={$sku}";

        $response = $this->client->get($url);
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status === 401) {
            Log::warning("MELI SYNC: findItemsBySku HTTP 401 | SKU {$sku} | body={$body}");
            $this->refreshTokenNow();
            $response = $this->client->get($url);

            $status = $response->getStatusCode();
            $body = (string) $response->getBody();
        }

        if ($status !== 200) {
            Log::warning("MELI SYNC: findItemsBySku HTTP {$status} | SKU {$sku} | body={$body}");

            return [];
        }

        $data = json_decode($body, true);
        $results = $data['results'] ?? [];

        return array_values(array_filter($results, fn ($x) => is_string($x) && $x !== ''));
    }

    /**
     * Trae detalle del item para saber status/sub_status/permalink
     * ✅ Si recibe 401, refresca token y reintenta 1 vez.
     */
    protected function getItemDetail(string $itemId): ?array
    {
        $url = "https://api.mercadolibre.com/items/{$itemId}";

        $response = $this->client->get($url);
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status === 401) {
            Log::warning("MELI SYNC: getItemDetail HTTP 401 | item {$itemId} | body={$body}");
            $this->refreshTokenNow();
            $response = $this->client->get($url);

            $status = $response->getStatusCode();
            $body = (string) $response->getBody();
        }

        if ($status !== 200) {
            Log::warning("MELI SYNC: getItemDetail HTTP {$status} | item {$itemId} | body={$body}");

            return null;
        }

        $data = json_decode($body, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Normaliza sub_status del JSON de ML para guardar en meli_publications.
     */
    protected function normalizeSubStatusForPublication(array $item): ?array
    {
        $subStatus = $item['sub_status'] ?? null;
        if (is_string($subStatus) && $subStatus !== '') {
            return [$subStatus];
        }

        return is_array($subStatus) ? $subStatus : null;
    }

    protected function upsertPublicationFromItemPayload(string $sku, string $mlm, array $item): void
    {
        $attributes = [
            'sku' => $sku,
            'status' => $item['status'] ?? null,
            'sub_status' => $this->normalizeSubStatusForPublication($item),
            'permalink' => $item['permalink'] ?? null,
            'last_sync_at' => now(),
            'raw' => $item,
        ];

        if (\App\Services\Syscom\SyscomPublicationSyncService::hasPendingColumn()) {
            $attributes['syscom_sync_pending_at'] = null;
        }

        MeliPublication::updateOrCreate(
            [
                'user_id' => $this->user->id,
                'mlm' => $mlm,
            ],
            $attributes
        );
    }

    /**
     * Varios PUT /items/{id} en paralelo y persiste desde la respuesta (sin GET previo).
     * Procesa en sublotes acotados para evitar picos de RAM si recibe cientos/miles de filas.
     *
     * @param  array<int, array{sku: string, mlm: string, stock: int, price: float, status?: ?string}>  $rows
     * @param  Collection<string, MeliPublication>|null  $pubScopeByMlm  colección ya cargada (evita segundo SELECT)
     * @param  bool  $forcePut  cuando es true ignora el skip no-op basado en snapshot local
     * @return array{confirmed_mlms: list<string>, failed_mlms: list<string>, skipped_noop: int, updated: int, failed: int}
     */
    protected function applyItemUpdatesConcurrent(array $rows, ?Collection $pubScopeByMlm = null, bool $forcePut = false): array
    {
        $result = [
            'confirmed_mlms' => [],
            'failed_mlms' => [],
            'skipped_noop' => 0,
            'updated' => 0,
            'failed' => 0,
        ];

        $rows = array_values($rows);
        if ($rows === []) {
            return $result;
        }

        $legacyAccountId = $this->stockOwnership->legacyAccountIdForUser(
            (int) $this->user->id,
            (string) $this->meliId,
        );
        $concurrency = $this->syncConcurrency();
        $confirmedMap = [];
        $failedMap = [];

        foreach (array_chunk($rows, 100) as $slice) {
            $inventoryOwnsStock = [];
            foreach ($slice as $row) {
                $mlm = (string) ($row['mlm'] ?? '');
                $inventoryOwnsStock[$mlm] = $this->stockOwnership->shouldSkipLegacyListing($legacyAccountId, $mlm);
                if ($inventoryOwnsStock[$mlm]) {
                    Log::warning('MELI SYNC: Inventory owns stock; legacy available_quantity omitted', [
                        'account_id' => $legacyAccountId,
                        'mlm' => $row['mlm'] ?? null,
                        'sku' => $row['sku'] ?? null,
                    ]);
                }
            }

            $shouldPutRows = [];
            $skippedMlms = [];

            if (! $forcePut && $this->noopSkipPutEnabled()) {
                $pubMap = $pubScopeByMlm;
                if ($pubMap === null) {
                    $mlms = array_values(array_unique(array_map(static fn (array $r) => $r['mlm'], $slice)));
                    $pubMap = MeliPublication::query()
                        ->select(['id', 'user_id', 'mlm', 'sku', 'status', 'raw'])
                        ->where('user_id', $this->user->id)
                        ->whereIn('mlm', $mlms)
                        ->get()
                        ->keyBy('mlm');
                }

                foreach ($slice as $row) {
                    $pub = $pubMap->get($row['mlm']);
                    $includeStock = ! ($inventoryOwnsStock[(string) $row['mlm']] ?? false);
                    if ($this->rowMatchesPublication($row, $pub, $includeStock)) {
                        $skippedMlms[] = (string) $row['mlm'];

                        continue;
                    }
                    $shouldPutRows[] = $row;
                }

                if ($skippedMlms !== []) {
                    $uniqueSkipped = array_values(array_unique($skippedMlms));
                    MeliPublication::query()
                        ->where('user_id', $this->user->id)
                        ->whereIn('mlm', $uniqueSkipped)
                        ->update(['last_sync_at' => now()]);
                    foreach ($uniqueSkipped as $skippedMlm) {
                        $confirmedMap[$skippedMlm] = true;
                    }
                    $result['skipped_noop'] += count($uniqueSkipped);
                    Log::debug('MELI SYNC: PUT omitidos (sin cambios vs raw) '.count($uniqueSkipped).' ítems');
                }
            } else {
                $shouldPutRows = $slice;
            }

            $putRows = array_values($shouldPutRows);
            if ($putRows === []) {
                continue;
            }

            $indexes401 = [];

            $requests = function () use ($putRows, $inventoryOwnsStock) {
                foreach ($putRows as $row) {
                    yield function () use ($row, $inventoryOwnsStock) {
                        $body = ['price' => $row['price']];
                        if (! ($inventoryOwnsStock[(string) $row['mlm']] ?? false)) {
                            $body['available_quantity'] = $row['stock'];
                        }
                        if (isset($row['status']) && $row['status'] !== null && $row['status'] !== '') {
                            $body['status'] = $row['status'];
                        }

                        return $this->client->putAsync(
                            'https://api.mercadolibre.com/items/'.$row['mlm'],
                            ['json' => $body]
                        );
                    };
                }
            };

            $pool = new Pool($this->client, $requests(), [
                'concurrency' => $concurrency,
                'fulfilled' => function ($response, $index) use ($putRows, &$indexes401, &$confirmedMap, &$failedMap, &$result) {
                    $row = $putRows[$index];
                    $mlm = (string) $row['mlm'];
                    $http = $response->getStatusCode();
                    $respBody = (string) $response->getBody();

                    if ($http === 401) {
                        $indexes401[] = $index;
                        Log::warning("MELI SYNC: updateItem (pool) HTTP 401 | item {$mlm} | body={$respBody}");

                        return;
                    }

                    if ($http !== 200) {
                        $result['failed']++;
                        $failedMap[$mlm] = true;
                        Log::error("MELI SYNC: Error actualizando item {$mlm} (HTTP {$http}) | body={$respBody}");

                        return;
                    }

                    $data = json_decode($respBody, true);
                    if (is_array($data)) {
                        $this->upsertPublicationFromItemPayload($row['sku'], $mlm, $data);
                    }
                    $confirmedMap[$mlm] = true;
                    $result['updated']++;
                },
                'rejected' => function ($reason, $index) use ($putRows, &$failedMap, &$result) {
                    $result['failed']++;
                    $mlm = (string) ($putRows[$index]['mlm'] ?? '');
                    if ($mlm !== '') {
                        $failedMap[$mlm] = true;
                    }
                    $msg = $reason instanceof TransferException ? $reason->getMessage() : (string) $reason;
                    Log::error("MELI SYNC: fallo pool PUT item {$mlm}: {$msg}");
                },
            ]);

            $pool->promise()->wait();

            if ($indexes401 !== []) {
                $this->refreshTokenNow();
                foreach ($indexes401 as $index) {
                    $row = $putRows[$index];
                    $mlm = (string) $row['mlm'];
                    $wantStatus = (isset($row['status']) && $row['status'] !== '')
                        ? (string) $row['status']
                        : null;
                    $payload = $this->updateItem(
                        $mlm,
                        (int) $row['stock'],
                        (float) $row['price'],
                        $wantStatus,
                        ! ($inventoryOwnsStock[$mlm] ?? false),
                    );
                    if (is_array($payload)) {
                        $this->upsertPublicationFromItemPayload($row['sku'], $mlm, $payload);
                        $confirmedMap[$mlm] = true;
                        $result['updated']++;
                    } else {
                        $failedMap[$mlm] = true;
                        $result['failed']++;
                    }
                }
            }
        }

        $result['confirmed_mlms'] = array_keys($confirmedMap);
        $result['failed_mlms'] = array_keys($failedMap);

        return $result;
    }

    /**
     * Actualiza stock y precio; opcionalmente status ML. Devuelve el JSON del ítem cuando HTTP 200.
     * ✅ Si recibe 401, refresca token y reintenta 1 vez.
     */
    protected function updateItem(string $itemId, int $stock, float $price, ?string $status = null, bool $includeStock = true): ?array
    {
        $url = "https://api.mercadolibre.com/items/{$itemId}";

        $body = ['price' => $price];
        if ($includeStock) {
            $body['available_quantity'] = $stock;
        }
        if ($status !== null && $status !== '') {
            $body['status'] = $status;
        }

        $response = $this->client->put($url, ['json' => $body]);
        $http = $response->getStatusCode();
        $respBody = (string) $response->getBody();

        if ($http === 401) {
            Log::warning("MELI SYNC: updateItem HTTP 401 | item {$itemId} | body={$respBody}");
            $this->refreshTokenNow();

            $response = $this->client->put($url, ['json' => $body]);
            $http = $response->getStatusCode();
            $respBody = (string) $response->getBody();
        }

        if ($http !== 200) {
            Log::error("MELI SYNC: Error actualizando item {$itemId} (HTTP {$http}) | body={$respBody}");

            return null;
        }

        $data = json_decode($respBody, true);

        return is_array($data) ? $data : null;
    }

    /**
     * ✅ Si expira pronto, refresca antes de empezar
     */
    protected function ensureFreshToken(): void
    {
        if (! $this->user->expires_at) {
            return;
        }

        if ($this->user->expires_at->lte(now()->addMinutes(10))) {
            Log::info("MELI SYNC: Token por expirar ({$this->user->expires_at}), refrescando...");
            $this->refreshTokenNow();
        }
    }

    /**
     * ✅ Refresca token en caliente y reconstruye client
     */
    protected function refreshTokenNow(): void
    {
        $clientId = (string) config('services.meli.client_id', '');
        $clientSecret = (string) config('services.meli.client_secret', '');

        if ($clientId === '' || $clientSecret === '' || ! $this->user->refresh_token) {
            Log::error('MELI SYNC: No se puede refrescar token (faltan credenciales o refresh_token)');

            return;
        }

        try {
            $data = $this->meliOAuth->refreshAccessToken(
                $clientId,
                $clientSecret,
                (string) $this->user->refresh_token,
            );
        } catch (\Throwable $e) {
            Log::error('MELI SYNC: refreshTokenNow falló | '.$e->getMessage());

            return;
        }

        $this->user->update([
            'access_token' => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? $this->user->refresh_token,
            'expires_at' => Carbon::now()->addSeconds((int) ($data['expires_in'] ?? 0))->subMinutes(2),
        ]);

        $this->accessToken = $this->user->access_token;
        $this->buildClient();

        Log::info("MELI SYNC: Token refrescado OK | expira {$this->user->expires_at}");
    }
}
