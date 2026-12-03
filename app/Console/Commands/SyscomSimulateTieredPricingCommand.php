<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FormulaEngine;
use App\Services\Syscom\SyscomMeliTariffQuoteService;
use App\Services\Syscom\SyscomReadOnlyStateReader;
use App\Services\Syscom\SyscomTieredPriceResolver;
use App\Services\Syscom\SyscomTieredProfitConfig;
use App\Support\SyscomPrecioExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyscomSimulateTieredPricingCommand extends Command
{
    protected $signature = 'syscom:simulate-tiered-pricing
                            {--account= : Filtrar por meli_account_id}
                            {--mlm=* : Filtrar por uno o mas MLM}
                            {--range= : Filtrar por rango de costo (hasta_50|50_a_100|100_a_250|250_a_500|500_a_1000|mas_de_1000)}
                            {--limit=50 : Maximo de publicaciones a simular (1..500)}
                            {--csv= : Ruta opcional para exportar CSV de forma atomica}
                            {--live-quotes : Consultar tarifas GET-only en vivo a Mercado Libre (sin renovar tokens)}';

    protected $description = 'Simulacion 100% de solo lectura de la proteccion escalonada de rentabilidad SYSCOM (sin escrituras en BD ni en ML)';

    public function handle(
        FormulaEngine $engine,
        SyscomTieredProfitConfig $config,
        SyscomReadOnlyStateReader $reader,
        SyscomMeliTariffQuoteService $quoter,
        SyscomTieredPriceResolver $resolver
    ): int {
        // Garantizar transaccion de solo lectura en MariaDB/MySQL (en SQLite :memory: de pruebas no aplica)
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION TRANSACTION READ ONLY');
        }

        // Validar rangos configurados antes de recorrer publicaciones
        $tiers = $config->validatedTiers();
        $validRangeKeys = array_column($tiers, 'key');
        $rangeFilter = trim((string) $this->option('range'));
        if ($rangeFilter !== '' && ! in_array($rangeFilter, $validRangeKeys, true)) {
            $this->error('Rango invalido. Opciones validas: ' . implode(', ', $validRangeKeys));

            return self::FAILURE;
        }

        $accountFilter = (int) ($this->option('account') ?: 0);
        $mlmFilters = array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            (array) $this->option('mlm')
        ), static fn (string $v): bool => $v !== ''));
        $limit = max(1, min(500, (int) ($this->option('limit') ?: 50)));
        $liveQuotes = (bool) $this->option('live-quotes');
        $csvPath = trim((string) ($this->option('csv') ?? ''));

        $tcInfo = $reader->readValidTipoCambio();
        $tc = $tcInfo['value'];
        $ivaPct = max(0.0, (float) config('syscom.iva_pct', 16));
        $costoMode = (string) config('syscom.costo_base', 'min');
        $feeCfg = (float) config('syscom.meli_recibes_estimate.fee_sale_pct', 0);
        $taxCfg = (float) config('syscom.meli_recibes_estimate.tax_retention_pct', 0);
        $shipCfg = (float) config('syscom.meli_recibes_estimate.shipping_absorb_mxn', 0);
        $finCfg = (float) config('syscom.meli_recibes_estimate.financing_max_mxn', 0);
        $minProfCfg = (float) config('syscom.meli_min_estimated_net_profit_mxn', 0);
        $netFracCfg = 1.0 - (($feeCfg + $taxCfg) / 100.0);

        // Leer price_rules estrictamente de solo lectura
        $rules = DB::table('price_rules')
            ->select(['scope', 'formula', 'active'])
            ->where('rule_set', 'syscom')
            ->get()
            ->keyBy('scope');

        // Detectar duplicados (user_id, mlm) en syscom_meli_queues
        $queueDupPairs = DB::table('syscom_meli_queues')
            ->select(['user_id', 'mlm'])
            ->whereNotNull('mlm')
            ->where('mlm', '!=', '')
            ->groupBy('user_id', 'mlm')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        $queueDupSet = [];
        foreach ($queueDupPairs as $d) {
            $queueDupSet[((int) $d->user_id) . '|' . trim((string) $d->mlm)] = true;
        }

        $query = DB::table('syscom_meli_queues')
            ->select(['id', 'user_id', 'syscom_product_id', 'syscom_producto_id', 'mlm', 'price_scope', 'price_mode', 'desired_price'])
            ->whereNotNull('mlm')
            ->where('mlm', '!=', '')
            ->orderBy('id');

        if ($mlmFilters !== []) {
            $query->whereIn('mlm', $mlmFilters);
        }

        $results = [];
        $taxCache = [];
        $accountCache = [];
        $quoter->resetCircuitBreaker();

        $query->chunkById(50, function ($queues) use (
            &$results,
            &$taxCache,
            &$accountCache,
            $limit,
            $accountFilter,
            $rangeFilter,
            $liveQuotes,
            $queueDupSet,
            $rules,
            $engine,
            $config,
            $reader,
            $quoter,
            $resolver,
            $tcInfo,
            $tc,
            $ivaPct,
            $costoMode,
            $minProfCfg,
            $shipCfg,
            $finCfg,
            $netFracCfg
        ) {
            if (count($results) >= $limit) {
                return false;
            }

            $batchPairs = [];
            foreach ($queues as $q) {
                $batchPairs[] = [(int) $q->user_id, trim((string) $q->mlm)];
            }

            $pubGroups = [];
            if ($batchPairs !== []) {
                $pubs = DB::table('meli_publications')
                    ->select(['id', 'user_id', 'meli_account_id', 'mlm', 'status', 'raw'])
                    ->where(static function ($w) use ($batchPairs) {
                        foreach ($batchPairs as [$uid, $mlm]) {
                            $w->orWhere(static fn ($s) => $s->where('user_id', $uid)->where('mlm', $mlm));
                        }
                    })
                    ->get();
                foreach ($pubs as $pub) {
                    $pubGroups[((int) $pub->user_id) . '|' . trim((string) $pub->mlm)][] = $pub;
                }
            }

            $pids = $queues->pluck('syscom_product_id')->filter()->unique()->values()->all();
            $products = DB::table('syscom_products')
                ->select(['id', 'syscom_producto_id', 'modelo', 'precio_lista', 'precio_especial', 'precio_descuento', 'raw_list', 'raw_detail'])
                ->whereIn('id', $pids)
                ->get()
                ->keyBy('id');

            foreach ($queues as $q) {
                if (count($results) >= $limit) {
                    break;
                }

                $mlm = trim((string) $q->mlm);
                $pairKey = ((int) $q->user_id) . '|' . $mlm;
                $matchedPubs = $pubGroups[$pairKey] ?? [];
                $identityUnique = ! isset($queueDupSet[$pairKey]) && count($matchedPubs) === 1 && (int) ($matchedPubs[0]->meli_account_id ?? 0) > 0;
                $pub = $matchedPubs[0] ?? null;
                $accId = $pub && $pub->meli_account_id ? (int) $pub->meli_account_id : 0;

                if ($accountFilter > 0 && $accId !== $accountFilter) {
                    continue;
                }

                $p = $products->get($q->syscom_product_id);
                if (! $p) {
                    continue;
                }

                $costoUnit = $this->resolveCostoUnitMx($p, $costoMode, $tc, $ivaPct);
                if ($costoUnit <= 0.0) {
                    continue;
                }

                $scope = (string) ($q->price_scope ?: 'llanta');
                $piezas = match ($scope) {
                    'par' => 2,
                    'juego4' => 4,
                    default => 1,
                };
                $costoTotal = round($costoUnit * $piezas, 4);
                $tier = $config->resolveTierForTotalCost($costoTotal);

                if ($rangeFilter !== '' && $tier['key'] !== $rangeFilter) {
                    continue;
                }

                $rule = $rules->get($scope);
                $formulaPrice = ($rule && $rule->active)
                    ? round($engine->evaluate((string) $rule->formula, ['costo' => $costoUnit, 'piezas' => (float) $piezas]), 2)
                    : round($costoTotal, 2);

                $legacyCostInput = $config->isFixMultiPieceCostFloorEnabled() ? $costoTotal : $costoUnit;
                $legacyFloor = ($minProfCfg > 0 && $netFracCfg > 0.001)
                    ? round(($legacyCostInput + $minProfCfg + $shipCfg + $finCfg) / $netFracCfg, 2)
                    : $formulaPrice;

                $raw = is_string($pub?->raw) ? (json_decode($pub->raw, true) ?: []) : [];
                $ship = is_array($raw['shipping'] ?? null) ? $raw['shipping'] : [];
                $currentPrice = isset($raw['price']) && is_numeric($raw['price']) ? round((float) $raw['price'], 2) : null;
                $currentFs = array_key_exists('free_shipping', $ship) ? (bool) $ship['free_shipping'] : true;
                $isManual = strtolower((string) ($q->price_mode ?? 'auto')) === 'manual';

                if (! array_key_exists($accId, $taxCache)) {
                    $taxCache[$accId] = $reader->readAccountTaxRule($accId);
                }
                if ($accId > 0 && ! array_key_exists($accId, $accountCache)) {
                    $accountCache[$accId] = \App\Models\MeliAccount::query()
                        ->select(['id', 'meli_user_id', 'access_token'])
                        ->find($accId);
                }
                $account = $accountCache[$accId] ?? null;

                $categoryId = (string) ($raw['category_id'] ?? '');
                $listingType = (string) ($raw['listing_type_id'] ?? '');
                $currencyId = (string) ($raw['currency_id'] ?? '');
                $shippingMode = isset($ship['mode']) ? (string) $ship['mode'] : null;
                $logisticType = isset($ship['logistic_type']) ? (string) $ship['logistic_type'] : null;

                $quoteProvider = static function (float $candPrice, bool $reqFs) use (
                    $liveQuotes,
                    $quoter,
                    $accId,
                    $account,
                    $mlm,
                    $categoryId,
                    $listingType,
                    $currencyId,
                    $shippingMode,
                    $logisticType
                ): array {
                    $cached = $quoter->readCachedVerifiedQuote(
                        $accId,
                        $mlm,
                        $candPrice,
                        $reqFs,
                        $categoryId,
                        $listingType,
                        (string) ($logisticType ?? ''),
                        (string) ($shippingMode ?? '')
                    );
                    if ($cached !== null) {
                        return $cached;
                    }

                    if (! $liveQuotes) {
                        return [
                            'verified' => false,
                            'verification_status' => 'UNVERIFIED',
                            'reasons' => ['no_cached_verified_quote'],
                        ];
                    }

                    return $quoter->quoteLiveReadOnly([
                        'meli_account_id' => $accId,
                        'meli_user_id' => (string) ($account?->meli_user_id ?? ''),
                        'access_token' => (string) ($account?->access_token ?? ''),
                        'mlm' => $mlm,
                        'category_id' => $categoryId,
                        'listing_type_id' => $listingType,
                        'currency_id' => $currencyId,
                        'shipping_mode' => $shippingMode,
                        'logistic_type' => $logisticType,
                    ], $candPrice, $reqFs);
                };

                $resolved = $resolver->resolve([
                    'costo_unitario_mxn' => $costoUnit,
                    'piezas' => $piezas,
                    'formula_price_mxn' => $formulaPrice,
                    'legacy_floor_mxn' => $legacyFloor,
                    'current_ml_price_mxn' => $currentPrice,
                    'current_free_shipping' => $currentFs,
                    'is_manual' => $isManual,
                    'manual_price_mxn' => is_numeric($q->desired_price) ? (float) $q->desired_price : null,
                    'identity_unique' => $identityUnique,
                    'ml_status' => (string) ($pub?->status ?? 'missing'),
                    'currency_id' => $currencyId,
                    'tc_valid' => $tcInfo['valid'],
                    'tax_rule' => $taxCache[$accId],
                ], $quoteProvider);

                $qData = is_array($resolved['quote']) ? $resolved['quote'] : [];

                $results[] = [
                    'mlm' => $mlm,
                    'meli_account_id' => $accId,
                    'syscom_id' => (int) $p->syscom_producto_id,
                    'scope' => $scope,
                    'range' => $resolved['tier_key'],
                    'costo_total_mxn' => $resolved['costo_total_mxn'],
                    'precio_actual_ml' => $currentPrice,
                    'precio_formula' => $formulaPrice,
                    'piso_anterior' => $legacyFloor,
                    'precio_candidato' => $resolved['recommended_price_mxn'],
                    'free_shipping_candidato' => $resolved['recommended_free_shipping'] ? 'true' : 'false',
                    'sale_fee' => $qData['sale_fee_amount'] ?? null,
                    'fixed_fee_info' => $qData['fixed_fee_info'] ?? null,
                    'shipping_cost' => $qData['shipping_cost'] ?? null,
                    'taxes_mxn' => $resolved['taxes_mxn'],
                    'recibes_mxn' => $resolved['recibes_mxn'],
                    'utilidad_estimada' => $resolved['net_profit_mxn'],
                    'decision' => $resolved['decision'],
                    'exclusion_reasons' => implode(';', $resolved['exclusion_reasons']),
                ];
            }

            unset($products, $pubGroups);
            gc_collect_cycles();
        });

        $this->line(sprintf(
            'SIMULACION SOLO LECTURA | tc=%.4f (%s) | evaluadas=%d | peak_mb=%.2f',
            $tc,
            $tcInfo['source'],
            count($results),
            memory_get_peak_usage(true) / 1048576
        ));

        if ($csvPath !== '') {
            $tmp = $csvPath . '.tmp.' . getmypid();
            $fh = @fopen($tmp, 'wb');
            if ($fh === false) {
                $this->error("No se pudo abrir archivo temporal CSV: {$tmp}");

                return self::FAILURE;
            }
            $cols = [
                'mlm', 'meli_account_id', 'syscom_id', 'scope', 'range', 'costo_total_mxn',
                'precio_actual_ml', 'precio_formula', 'piso_anterior', 'precio_candidato',
                'free_shipping_candidato', 'sale_fee', 'fixed_fee_info', 'shipping_cost',
                'taxes_mxn', 'recibes_mxn', 'utilidad_estimada', 'decision', 'exclusion_reasons',
            ];
            fputcsv($fh, $cols);
            foreach ($results as $r) {
                fputcsv($fh, array_map(static fn (string $k) => $r[$k] ?? '', $cols));
            }
            fclose($fh);
            @chmod($tmp, 0600);
            rename($tmp, $csvPath);
            @chmod($csvPath, 0600);
            $this->info("CSV exportado (0600): {$csvPath}");
        }

        if ($results !== []) {
            $this->table(
                ['MLM', 'Rango', 'CostoTot', 'ActualML', 'Formula', 'PisoAnt', 'NuevoCand', 'UtilEst', 'Decision', 'Exclusiones'],
                array_map(static fn (array $r): array => [
                    $r['mlm'],
                    $r['range'],
                    $r['costo_total_mxn'],
                    $r['precio_actual_ml'] ?? 'null',
                    $r['precio_formula'],
                    $r['piso_anterior'],
                    $r['precio_candidato'] ?? 'null',
                    $r['utilidad_estimada'] ?? 'null',
                    $r['decision'],
                    $r['exclusion_reasons'] ?: '-',
                ], array_slice($results, 0, 25))
            );
        }

        return self::SUCCESS;
    }

    private function resolveCostoUnitMx(object $p, string $costoMode, float $tc, float $ivaPct): float
    {
        $rawList = is_string($p->raw_list) ? (json_decode($p->raw_list, true) ?: []) : [];
        $rawDetail = is_string($p->raw_detail) ? (json_decode($p->raw_detail, true) ?: []) : [];
        $fromDb = [
            'precio_lista' => (float) ($p->precio_lista ?? 0),
            'precio_especial' => (float) ($p->precio_especial ?? 0),
            'precio_descuento' => (float) ($p->precio_descuento ?? 0),
        ];

        if ($rawList !== [] || $rawDetail !== []) {
            $fromRaw = SyscomPrecioExtractor::fromProductLike($rawList, $rawDetail);
            $pick = static function (float $a, float $b, string $s): float {
                $c = array_values(array_filter([$a, $b], static fn (float $v): bool => $v > 0));

                return $c === [] ? 0.0 : ($s === 'min' ? (float) min($c) : (float) max($c));
            };
            $res = [
                'precio_lista' => $pick($fromDb['precio_lista'], $fromRaw['precio_lista'], 'max'),
                'precio_especial' => $pick($fromDb['precio_especial'], $fromRaw['precio_especial'], 'max'),
                'precio_descuento' => $pick($fromDb['precio_descuento'], $fromRaw['precio_descuento'], 'min'),
            ];
        } else {
            $res = $fromDb;
        }

        $usd = $res['precio_descuento'];
        if ($usd <= 0.0) {
            $usd = match ($costoMode) {
                'lista' => $res['precio_lista'],
                'especial' => $res['precio_especial'] > 0 ? $res['precio_especial'] : ($res['precio_lista'] > 0 ? $res['precio_lista'] : $res['precio_descuento']),
                'descuento' => $res['precio_descuento'],
                default => (float) min(array_filter([$res['precio_lista'], $res['precio_especial'], $res['precio_descuento']], static fn (float $v): bool => $v > 0) ?: [0.0]),
            };
        }

        return $usd > 0.0 ? round($usd * $tc * (1.0 + ($ivaPct / 100.0)), 4) : 0.0;
    }
}
