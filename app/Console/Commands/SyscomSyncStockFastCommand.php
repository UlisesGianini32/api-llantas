<?php

namespace App\Console\Commands;

use App\Models\SyscomProduct;
use App\Services\MeliSyncService;
use App\Services\Syscom\SyscomPublicationSyncService;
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
                            {--force-put : Ignorar caché local de meli_publications.raw y forzar PUT hacia Mercado Libre}
                            {--progress : Mostrar el resultado de cada producto}';

    protected $description = 'Actualiza stock y precios SYSCOM por lotes acotados en memoria (hasta 300 IDs) y alinea Mercado Libre con recuperación durable';

    public function handle(SyscomApiService $api, MeliSyncService $meliSync): int
    {
        $userId = (int) $this->option('user_id');
        $filterUserId = $userId > 0 ? $userId : null;
        $syncMlOnly = (bool) $this->option('sync-ml-only');
        $forceSyncMl = (bool) $this->option('force-sync-ml');
        $forcePut = (bool) $this->option('force-put');
        $noSyncMl = (bool) $this->option('no-sync-ml');
        $all = (bool) $this->option('all');
        $mlChunkSize = max(1, min(250, (int) ($this->option('ml-chunk') ?: 100)));

        if ($syncMlOnly) {
            return $this->runMercadoLibreSyncPhase(
                $meliSync,
                $filterUserId,
                $mlChunkSize,
                onlyPending: false,
                forcePut: $forcePut,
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

                $hasExistenciaBlock = array_key_exists('existencia', $item) && is_array($item['existencia']);
                $hasTotalExistencia = array_key_exists('total_existencia', $item) && is_numeric($item['total_existencia']);
                $rawTotalExistencia = $hasTotalExistencia ? max(0, (int) $item['total_existencia']) : null;

                $oldBranchStock = (int) ($product->stock_hermosillo ?? 0);
                $oldTotalStock = (int) ($product->total_existencia ?? 0);

                // Distinguir stock confirmado (positivo o cero) vs stock desconocido (sin desglose de Hermosillo).
                $existencia = $hasExistenciaBlock ? $item['existencia'] : [];
                $confidence = SyscomHermosilloStock::resolveBranchStockWithConfidence(
                    $existencia,
                    (string) $branchCode,
                    $branchName,
                    $rawTotalExistencia,
                );

                if ($confidence['status'] === 'unknown') {
                    $newBranchStock = $oldBranchStock;
                    Log::warning('syscom fast stock response lacks Hermosillo breakdown; preserving previous stock', [
                        'syscom_producto_id' => $productId,
                        'total_existencia' => $rawTotalExistencia,
                    ]);
                } else {
                    $newBranchStock = max(0, (int) ($confidence['stock'] ?? 0));
                }

                $newTotalStock = $rawTotalExistencia ?? $oldTotalStock;

                $prices = $this->extractPricesWithOnDemandRawListFallback($product, $item);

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
                $stockFieldChanged = $branchStockChanged || $totalStockChanged;
                $meaningfulChange = $stockFieldChanged || $priceChanged;

                // Actualización atómica: la modificación local y el marcado durable de pendientes
                // ocurren en la misma transacción (incluyendo TODAS las cuentas que comparten este producto).
                $this->persistProductUpdateAtomically(
                    (int) $product->id,
                    $updateData,
                    $stockFieldChanged,
                    $priceChanged,
                    $now,
                    $productId,
                );

                if ($meaningfulChange) {
                    $changed++;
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

                unset($byId[$productId], $item, $existencia, $updateData);
            }

            unset($byId, $ids, $chunk);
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
                forcePut: $forcePut,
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
                forcePut: $forcePut,
                failedBatches: $failedBatches,
            );
        }

        $this->line('Mercado Libre no se ejecutó porque no hubo cambios nuevos ni publicaciones pendientes.');

        return $failedBatches > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * Extrae precios USD desde la respuesta de SYSCOM y solo consulta `raw_list` bajo demanda
     * si algún campo quedó en 0 tanto en la respuesta nueva como en la columna actual de BD.
     *
     * @param  array<string, mixed>  $item
     * @return array{precio_lista: float, precio_especial: float, precio_descuento: float}
     */
    protected function extractPricesWithOnDemandRawListFallback(SyscomProduct $product, array $item): array
    {
        $prices = SyscomPrecioExtractor::fromProductLike([], $item);

        $needsRawListFallback = false;
        foreach (['precio_lista', 'precio_especial', 'precio_descuento'] as $priceKey) {
            if ((float) ($prices[$priceKey] ?? 0) <= 0 && (float) ($product->{$priceKey} ?? 0) <= 0) {
                $needsRawListFallback = true;
                break;
            }
        }

        if (! $needsRawListFallback) {
            return $prices;
        }

        $rawListJson = DB::table('syscom_products')
            ->where('id', $product->id)
            ->value('raw_list');

        if (! is_string($rawListJson) || trim($rawListJson) === '') {
            return $prices;
        }

        $decoded = json_decode($rawListJson, true);
        if (! is_array($decoded) || $decoded === []) {
            return $prices;
        }

        return SyscomPrecioExtractor::fromProductLike($decoded, $item);
    }

    /**
     * Persiste la actualización del producto y marca sus publicaciones vinculadas (de TODAS las cuentas)
     * como pendientes de sincronizar hacia Mercado Libre en la misma transacción.
     *
     * @param  array<string, mixed>  $updateData
     */
    protected function persistProductUpdateAtomically(
        int $productId,
        array $updateData,
        bool $stockFieldChanged,
        bool $priceChanged,
        \DateTimeInterface $now,
        ?int $syscomProductoId = null,
    ): void {
        DB::transaction(function () use ($productId, $updateData, $stockFieldChanged, $priceChanged, $now, $syscomProductoId): void {
            DB::table('syscom_products')
                ->where('id', $productId)
                ->update($updateData);

            if ($stockFieldChanged || $priceChanged) {
                $this->markProductQueuesPendingMlSync($productId, $stockFieldChanged, $priceChanged, $now, $syscomProductoId);
            }
        });
    }

    /**
     * Marca en BD TODAS las publicaciones vinculadas al producto (en syscom_meli_queues y en
     * meli_publications para todas las cuentas/réplicas) para garantizar trabajo durable.
     */
    protected function markProductQueuesPendingMlSync(
        int $productId,
        bool $stockFieldChanged,
        bool $priceChanged,
        \DateTimeInterface $now,
        ?int $syscomProductoId = null,
    ): void {
        $payload = ['updated_at' => $now];
        if ($stockFieldChanged) {
            $payload['last_stock_synced_at'] = null;
        }
        if ($priceChanged) {
            $payload['last_price_synced_at'] = null;
        }

        DB::table('syscom_meli_queues')
            ->where('syscom_product_id', $productId)
            ->whereNotNull('mlm')
            ->where('mlm', '!=', '')
            ->update($payload);

        if ($syscomProductoId !== null && $syscomProductoId > 0 && SyscomPublicationSyncService::hasPendingColumn()) {
            $sku = strtoupper((string) config('syscom.sku_prefix', 'SYSCOM')).'-'.$syscomProductoId;
            $pubUpdate = [
                'syscom_sync_pending_at' => $now,
                'updated_at' => $now,
            ];
            if (SyscomPublicationSyncService::hasSyncVersionColumn()) {
                $pubUpdate['syscom_sync_version'] = DB::raw('COALESCE(syscom_sync_version, 0) + 1');
            }
            DB::table('meli_publications')
                ->where('sku', $sku)
                ->whereNotNull('mlm')
                ->where('mlm', '!=', '')
                ->update($pubUpdate);
        }
    }

    private function runMercadoLibreSyncPhase(
        MeliSyncService $meliSync,
        ?int $filterUserId,
        int $mlChunkSize,
        bool $onlyPending,
        bool $forcePut,
        int $failedBatches,
    ): int {
        try {
            $stats = $meliSync->syncSyscomPublicationsOnly(
                userId: $filterUserId,
                chunkSize: $mlChunkSize,
                onlyPending: $onlyPending,
                forcePut: $forcePut,
            );

            $skippedMissingUser = (int) ($stats['skipped_missing_user'] ?? 0);
            $skippedMissingProduct = (int) ($stats['skipped_missing_product'] ?? 0);
            $skippedInvalidPrice = (int) ($stats['skipped_invalid_price'] ?? 0);
            $unprocessed = $skippedMissingUser + $skippedMissingProduct + $skippedInvalidPrice;
            $failed = (int) ($stats['failed'] ?? 0);

            $this->info(sprintf(
                'Mercado Libre: evaluadas=%d, confirmadas=%d, omitidas_sin_cambio=%d, actualizadas=%d, fallidas=%d, omitidas_sin_usuario=%d, omitidas_sin_producto=%d, omitidas_precio_invalido=%d, pico_ram=%.1f MiB.',
                $stats['evaluated'] ?? 0,
                $stats['confirmed'] ?? 0,
                $stats['skipped_noop'] ?? 0,
                $stats['updated'] ?? 0,
                $failed,
                $skippedMissingUser,
                $skippedMissingProduct,
                $skippedInvalidPrice,
                memory_get_peak_usage(true) / 1048576
            ));

            if ($failed > 0 || $unprocessed > 0) {
                $this->warn(sprintf(
                    'Recuperación ML INCOMPLETA: fallidas=%d, no_procesadas=%d (sin_usuario=%d, sin_producto=%d, precio_invalido=%d). Las fallidas quedaron marcadas como pendientes.',
                    $failed,
                    $unprocessed,
                    $skippedMissingUser,
                    $skippedMissingProduct,
                    $skippedInvalidPrice,
                ));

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

        $prefix = strtoupper((string) config('syscom.sku_prefix', 'SYSCOM'));
        $extraProductoIds = [];
        try {
            $pubQuery = DB::table('meli_publications')
                ->select('sku')
                ->whereNotNull('mlm')
                ->where('mlm', '!=', '')
                ->where('sku', 'like', $prefix.'-%')
                ->distinct();

            if ($filterUserId !== null && $filterUserId > 0) {
                $pubQuery->where('user_id', $filterUserId);
            }

            foreach ($pubQuery->cursor() as $row) {
                $pid = SyscomPublicationSyncService::extractSyscomProductoIdFromSku((string) ($row->sku ?? ''));
                if ($pid !== null) {
                    $extraProductoIds[$pid] = $pid;
                }
            }
        } catch (\Throwable) {
            $extraProductoIds = [];
        }

        $extraIdsList = array_values($extraProductoIds);

        return $query->where(function (Builder $scope) use ($filterUserId, $extraIdsList): void {
            $scope->whereExists(function ($sub) use ($filterUserId): void {
                $sub->select(DB::raw(1))
                    ->from('syscom_meli_queues')
                    ->whereColumn('syscom_meli_queues.syscom_product_id', 'syscom_products.id')
                    ->whereNotNull('syscom_meli_queues.mlm')
                    ->where('syscom_meli_queues.mlm', '!=', '');

                if ($filterUserId !== null && $filterUserId > 0) {
                    $sub->where('syscom_meli_queues.user_id', $filterUserId);
                }
            });

            if ($extraIdsList !== []) {
                foreach (array_chunk($extraIdsList, 500) as $idChunk) {
                    $scope->orWhereIn('syscom_products.syscom_producto_id', $idChunk);
                }
            }
        });
    }
}
