<?php

namespace App\Console\Commands;

use App\Models\SyscomProduct;
use App\Services\MeliSyncService;
use App\Services\SyscomApiService;
use App\Support\SyscomHermosilloStock;
use App\Support\SyscomPrecioExtractor;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyscomSyncStockFastCommand extends Command
{
    protected $signature = 'syscom:sync-stock-fast
                            {--user_id= : Restringir a publicaciones SYSCOM de un usuario}
                            {--all : Procesar todo syscom_products, no solo productos publicados}
                            {--chunk=300 : Productos por petición; máximo permitido por SYSCOM: 300}
                            {--ml-chunk=100 : Publicaciones por lote al sincronizar con Mercado Libre (1..250)}
                            {--no-sync-ml : Solo actualizar la base de datos}
                            {--sync-ml-only : Omitir consulta a SYSCOM y reconciliar directamente publicaciones SYSCOM en Mercado Libre}
                            {--force-sync-ml : Forzar sincronización de publicaciones SYSCOM hacia Mercado Libre aunque no haya cambios nuevos}
                            {--progress : Mostrar el resultado de cada producto}';

    protected $description = 'Actualiza stock y precios SYSCOM por lotes acotados en memoria (hasta 300 IDs) y alinea Mercado Libre con recuperación durable';

    public function handle(SyscomApiService $api, MeliSyncService $meliSync): int
    {
        $userId = (int) $this->option('user_id');
        $filterUserId = $userId > 0 ? $userId : null;
        $syncMlOnly = (bool) $this->option('sync-ml-only');
        $forceSyncMl = (bool) $this->option('force-sync-ml');
        $noSyncMl = (bool) $this->option('no-sync-ml');
        $all = (bool) $this->option('all');
        $mlChunkSize = max(1, min(250, (int) ($this->option('ml-chunk') ?: 100)));

        if ($syncMlOnly) {
            return $this->runMercadoLibreSyncPhase(
                $meliSync,
                $filterUserId,
                $mlChunkSize,
                onlyPending: false,
                failedBatches: 0,
            );
        }

        try {
            $token = $api->getAccessToken();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $branchName = trim((string) config('syscom.sucursal_nombre', 'hermosillo'));
        $branchCode = $api->resolveBranchCodeByName($token, $branchName);

        if (! $branchCode) {
            $this->error("No se encontró la sucursal SYSCOM configurada: {$branchName}");

            return self::FAILURE;
        }

        $baseQuery = $this->buildProductsQuery($all, $filterUserId);
        $totalProducts = (clone $baseQuery)->count();

        if ($totalProducts === 0) {
            $this->line(
                $all
                    ? 'No hay productos en syscom_products.'
                    : 'No hay publicaciones SYSCOM con MLM para actualizar.'
            );

            return self::SUCCESS;
        }

        $chunkSize = max(1, min(300, (int) $this->option('chunk')));
        $showProgress = (bool) $this->option('progress');

        $processed = 0;
        $changed = 0;
        $stockChanged = 0;
        $missing = 0;
        $failedBatches = 0;
        $batchNumber = 0;

        $this->info(sprintf(
            'Sincronización rápida SYSCOM: %d producto(s), lotes de %d, sucursal %s (%s).',
            $totalProducts,
            $chunkSize,
            $branchName,
            $branchCode
        ));

        $baseQuery->chunkById($chunkSize, function (Collection $chunk) use (
            $api,
            $token,
            $branchCode,
            $branchName,
            $showProgress,
            $all,
            $filterUserId,
            &$processed,
            &$changed,
            &$stockChanged,
            &$missing,
            &$failedBatches,
            &$batchNumber,
        ): void {
            $batchNumber++;

            $ids = [];
            foreach ($chunk as $product) {
                if (! $product instanceof SyscomProduct) {
                    continue;
                }
                $syscomId = (int) $product->syscom_producto_id;
                if ($syscomId > 0) {
                    $ids[$syscomId] = $syscomId;
                }
            }
            $ids = array_values($ids);

            if ($ids === []) {
                return;
            }

            try {
                $items = $api->getProductsByIds(
                    $token,
                    $ids,
                    true,
                    'usd'
                );
            } catch (\Throwable $e) {
                $failedBatches++;

                Log::warning('syscom fast stock batch failed', [
                    'batch' => $batchNumber,
                    'count' => count($ids),
                    'first_id' => $ids[0] ?? null,
                    'last_id' => $ids[count($ids) - 1] ?? null,
                    'error' => $e->getMessage(),
                ]);

                $this->warn(sprintf(
                    'Lote %d falló (%d productos): %s',
                    $batchNumber,
                    count($ids),
                    $e->getMessage()
                ));

                return;
            }

            $byId = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $itemId = (int) (
                    $item['producto_id']
                    ?? $item['id']
                    ?? 0
                );

                if ($itemId > 0) {
                    $byId[$itemId] = $item;
                }
            }
            unset($items);

            $changedProductIds = [];
            $priceChangedProductIds = [];
            $now = now();

            foreach ($chunk as $product) {
                if (! $product instanceof SyscomProduct) {
                    continue;
                }

                $productId = (int) $product->syscom_producto_id;
                $item = $byId[$productId] ?? null;

                if (! is_array($item)) {
                    $missing++;

                    Log::notice('syscom fast stock product missing from batch response', [
                        'syscom_producto_id' => $productId,
                    ]);

                    if ($showProgress) {
                        $this->line("  id={$productId} · sin respuesta; se conserva el stock anterior");
                    }

                    continue;
                }

                $processed++;

                $existencia = is_array($item['existencia'] ?? null)
                    ? $item['existencia']
                    : [];

                $newBranchStock = max(
                    0,
                    SyscomHermosilloStock::forBranch(
                        $existencia,
                        (string) $branchCode,
                        $branchName
                    )
                );

                $oldBranchStock = (int) ($product->stock_hermosillo ?? 0);
                $oldTotalStock = (int) ($product->total_existencia ?? 0);
                $newTotalStock = array_key_exists('total_existencia', $item)
                    ? max(0, (int) $item['total_existencia'])
                    : $oldTotalStock;

                $prices = SyscomPrecioExtractor::fromProductLike([], $item);

                $updateData = [
                    'stock_hermosillo' => $newBranchStock,
                    'total_existencia' => $newTotalStock,
                    'raw_detail' => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'last_synced_at' => $now,
                    'updated_at' => $now,
                ];

                $priceChanged = false;
                foreach (['precio_lista', 'precio_especial', 'precio_descuento'] as $priceKey) {
                    $candidate = (float) ($prices[$priceKey] ?? 0);
                    if ($candidate > 0) {
                        $oldPrice = (float) ($product->{$priceKey} ?? 0);
                        $newPrice = round($candidate, 2);
                        $updateData[$priceKey] = $newPrice;
                        if ((int) round($oldPrice * 100) !== (int) round($newPrice * 100)) {
                            $priceChanged = true;
                        }
                    }
                }

                $branchStockChanged = $oldBranchStock !== $newBranchStock;
                $totalStockChanged = $oldTotalStock !== $newTotalStock;
                $meaningfulChange = $branchStockChanged || $totalStockChanged || $priceChanged;

                DB::table('syscom_products')
                    ->where('id', $product->id)
                    ->update($updateData);

                if ($meaningfulChange) {
                    $changed++;
                    $changedProductIds[] = (int) $product->id;
                    if ($priceChanged) {
                        $priceChangedProductIds[] = (int) $product->id;
                    }
                }

                if ($branchStockChanged) {
                    $stockChanged++;
                }

                if ($showProgress) {
                    $this->line(sprintf(
                        '  id=%d  %-24s  Hermosillo %d → %d  total=%d  %s',
                        $productId,
                        mb_strimwidth((string) ($product->modelo ?: '—'), 0, 24, '…'),
                        $oldBranchStock,
                        $newBranchStock,
                        $newTotalStock,
                        $meaningfulChange ? '✓ actualizado' : '· sin cambios'
                    ));
                }

                // Liberar la referencia al payload procesado en cuanto se persiste.
                unset($byId[$productId], $item, $existencia, $updateData);
            }

            // Marcar de forma durable en syscom_meli_queues los productos que requieren alineación en ML.
            if (! $all && $changedProductIds !== []) {
                $this->markQueuesPendingMlSync($changedProductIds, $priceChangedProductIds, $filterUserId);
            }

            unset($byId, $ids, $changedProductIds, $priceChangedProductIds, $chunk);
            if ($batchNumber % 5 === 0) {
                gc_collect_cycles();
            }
        }, 'id');

        gc_collect_cycles();

        $this->newLine();
        $this->info(sprintf(
            'SYSCOM terminado: procesados=%d, modificados=%d, stock_cambió=%d, sin_respuesta=%d, lotes_fallidos=%d, pico_ram=%.1f MiB.',
            $processed,
            $changed,
            $stockChanged,
            $missing,
            $failedBatches,
            memory_get_peak_usage(true) / 1048576
        ));

        if ($noSyncMl) {
            return $failedBatches > 0 ? self::FAILURE : self::SUCCESS;
        }

        if ($all && ! $forceSyncMl) {
            $this->line('Con --all no se sincroniza Mercado Libre automáticamente.');

            return $failedBatches > 0 ? self::FAILURE : self::SUCCESS;
        }

        $pendingMlCount = $meliSync->countPendingSyscomPublications($filterUserId);

        if ($forceSyncMl) {
            return $this->runMercadoLibreSyncPhase(
                $meliSync,
                $filterUserId,
                $mlChunkSize,
                onlyPending: false,
                failedBatches: $failedBatches,
            );
        }

        if ($changed > 0 || $pendingMlCount > 0) {
            if ($changed === 0 && $pendingMlCount > 0) {
                $this->info("Detectadas {$pendingMlCount} publicación(es) SYSCOM pendientes de alinear en Mercado Libre (recuperación tras fallo parcial previo).");
            }

            return $this->runMercadoLibreSyncPhase(
                $meliSync,
                $filterUserId,
                $mlChunkSize,
                onlyPending: true,
                failedBatches: $failedBatches,
            );
        }

        $this->line('Mercado Libre no se ejecutó porque no hubo cambios nuevos ni publicaciones pendientes.');

        return $failedBatches > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function runMercadoLibreSyncPhase(
        MeliSyncService $meliSync,
        ?int $filterUserId,
        int $mlChunkSize,
        bool $onlyPending,
        int $failedBatches,
    ): int {
        try {
            $stats = $meliSync->syncSyscomPublicationsOnly(
                userId: $filterUserId,
                chunkSize: $mlChunkSize,
                onlyPending: $onlyPending,
            );

            $this->info(sprintf(
                'Mercado Libre: publicaciones SYSCOM evaluadas=%d, confirmadas=%d, omitidas_sin_cambio=%d, actualizadas=%d, fallidas=%d, pico_ram=%.1f MiB.',
                $stats['evaluated'] ?? 0,
                $stats['confirmed'] ?? 0,
                $stats['skipped_noop'] ?? 0,
                $stats['updated'] ?? 0,
                $stats['failed'] ?? 0,
                memory_get_peak_usage(true) / 1048576
            ));

            if (($stats['failed'] ?? 0) > 0) {
                $this->warn('Algunas publicaciones fallaron en Mercado Libre y quedaron marcadas como pendientes para reintentarse en la próxima corrida.');

                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            Log::warning('syscom fast stock: fallo sync ML SYSCOM', [
                'error' => $e->getMessage(),
            ]);

            $this->warn('La base SYSCOM sí se actualizó, pero Mercado Libre falló (los pendientes se reintentarán automáticamente): '.$e->getMessage());

            return self::FAILURE;
        }

        return $failedBatches > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Consulta acotada en columnas y deduplicada en SQL (1 fila por syscom_products.id).
     */
    private function buildProductsQuery(bool $all, ?int $filterUserId): Builder
    {
        $query = SyscomProduct::query()
            ->select([
                'id',
                'syscom_producto_id',
                'modelo',
                'stock_hermosillo',
                'total_existencia',
                'precio_lista',
                'precio_especial',
                'precio_descuento',
            ])
            ->whereNotNull('syscom_producto_id')
            ->where('syscom_producto_id', '>', 0);

        if ($all) {
            return $query;
        }

        return $query->whereExists(function ($sub) use ($filterUserId): void {
            $sub->select(DB::raw(1))
                ->from('syscom_meli_queues')
                ->whereColumn('syscom_meli_queues.syscom_product_id', 'syscom_products.id')
                ->whereNotNull('syscom_meli_queues.mlm')
                ->where('syscom_meli_queues.mlm', '!=', '');

            if ($filterUserId !== null && $filterUserId > 0) {
                $sub->where('syscom_meli_queues.user_id', $filterUserId);
            }
        });
    }

    /**
     * Marca en BD las publicaciones vinculadas como pendientes de sincronizar hacia ML.
     *
     * @param  list<int>  $changedProductIds
     * @param  list<int>  $priceChangedProductIds
     */
    private function markQueuesPendingMlSync(
        array $changedProductIds,
        array $priceChangedProductIds,
        ?int $filterUserId,
    ): void {
        $stockQuery = DB::table('syscom_meli_queues')
            ->whereIn('syscom_product_id', $changedProductIds)
            ->whereNotNull('mlm')
            ->where('mlm', '!=', '');

        if ($filterUserId !== null && $filterUserId > 0) {
            $stockQuery->where('user_id', $filterUserId);
        }

        $stockQuery->update([
            'last_stock_synced_at' => null,
            'updated_at' => now(),
        ]);

        if ($priceChangedProductIds !== []) {
            $priceQuery = DB::table('syscom_meli_queues')
                ->whereIn('syscom_product_id', $priceChangedProductIds)
                ->whereNotNull('mlm')
                ->where('mlm', '!=', '');

            if ($filterUserId !== null && $filterUserId > 0) {
                $priceQuery->where('user_id', $filterUserId);
            }

            $priceQuery->update([
                'last_price_synced_at' => null,
                'updated_at' => now(),
            ]);
        }
    }
}
