#!/usr/bin/env bash
set -euo pipefail
umask 077

WEB_USER="mrpoolhmo.com_ht1jk7cwxsn"
PHP_BIN="/opt/plesk/php/8.4/bin/php"

TMP_FILE=$(sudo -u "$WEB_USER" bash -c 'umask 077 && mktemp /tmp/syscom_f02_sample_tmp_XXXXXX.csv')
OUT_FILE=$(sudo -u "$WEB_USER" bash -c 'umask 077 && mktemp /tmp/syscom_f02_sample_XXXXXX.csv')
trap 'sudo -u "$WEB_USER" rm -f "$TMP_FILE" 2>/dev/null || true' EXIT

# stdout -> TMP_FILE; stderr permanece separado en STDERR (no contamina el CSV)
if ! sudo -u "$WEB_USER" "$PHP_BIN" -d memory_limit=128M <<'PHP' | sudo -u "$WEB_USER" tee "$TMP_FILE" > /dev/null
<?php
declare(strict_types=1);

try {
    chdir('/var/www/vhosts/mrpoolhmo.com/httpdocs');
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION READ ONLY');

    // Lector de cache SOLO LECTURA mediante SELECT directo (nunca invoca Cache::get ni borra expirados)
    $resolveCacheStore = static function (): array {
        $storeName = (string) config('cache.default', 'database');
        $storeCfg  = (array) config("cache.stores.{$storeName}", []);
        $driver    = (string) ($storeCfg['driver'] ?? '');
        if ($driver === 'failover') {
            foreach ((array) ($storeCfg['stores'] ?? []) as $subName) {
                $subCfg = (array) config("cache.stores.{$subName}", []);
                if (($subCfg['driver'] ?? '') === 'database') {
                    $storeName = (string) $subName;
                    $storeCfg  = $subCfg;
                    $driver    = 'database';
                    break;
                }
            }
        }
        return [
            'store'      => $storeName,
            'driver'     => $driver,
            'connection' => $storeCfg['connection'] ?? null,
            'table'      => (string) ($storeCfg['table'] ?? 'cache'),
            'prefix'     => (string) ($storeCfg['prefix'] ?? config('cache.prefix', '')),
        ];
    };

    $cacheMeta = $resolveCacheStore();
    $cacheConn = null;
    if ($cacheMeta['driver'] === 'database') {
        $cacheConn = $cacheMeta['connection']
            ? Illuminate\Support\Facades\DB::connection($cacheMeta['connection'])
            : Illuminate\Support\Facades\DB::connection();
        if ($cacheMeta['connection'] && $cacheMeta['connection'] !== config('database.default')) {
            $cacheConn->statement('SET SESSION TRANSACTION READ ONLY');
        }
    }

    $readCacheReadOnly = static function (string $key) use ($cacheMeta, $cacheConn): array {
        if ($cacheMeta['driver'] !== 'database' || $cacheConn === null) {
            return ['found' => false, 'status' => 'unsupported_driver_' . $cacheMeta['driver'], 'value' => null];
        }
        $fullKey = $cacheMeta['prefix'] . $key;
        $row = $cacheConn->table($cacheMeta['table'])
            ->select(['value', 'expiration'])
            ->where('key', $fullKey)
            ->first();
        if (!$row) {
            return ['found' => false, 'status' => 'miss', 'value' => null];
        }
        if ((int) $row->expiration <= time()) {
            return ['found' => false, 'status' => 'expired', 'value' => null];
        }
        $rawVal = (string) $row->value;
        if (
            ($cacheConn instanceof Illuminate\Database\PostgresConnection
                || $cacheConn instanceof Illuminate\Database\SQLiteConnection)
            && !str_contains($rawVal, ':')
            && !str_contains($rawVal, ';')
        ) {
            $decoded = base64_decode($rawVal, true);
            if ($decoded !== false) {
                $rawVal = $decoded;
            }
        }
        $val = @unserialize($rawVal, ['allowed_classes' => false]);
        if ($val === false && $rawVal !== 'b:0;') {
            return ['found' => false, 'status' => 'unserialize_error', 'value' => null];
        }
        return ['found' => true, 'status' => 'hit', 'value' => $val];
    };

    $engine = app(App\Services\FormulaEngine::class);

    // 1) Tipo de cambio vigente via SELECT directo en cache (nunca usa entradas caducadas)
    $tcKind     = trim((string) config('syscom.tc_kind', 'preferencial')) ?: 'preferencial';
    $tcCacheKey = "syscom.tc.{$tcKind}";
    $tcFallback = (float) config('syscom.tc_fallback', 17.5);
    $tcRes      = $readCacheReadOnly($tcCacheKey);
    $tcValid    = $tcRes['found'] && is_numeric($tcRes['value']) && (float) $tcRes['value'] > 0;
    $tc         = $tcValid ? (float) $tcRes['value'] : $tcFallback;
    $tcSource   = $tcValid ? 'cache' : 'fallback_WARN';
    $tcEligible = $tcValid ? 'YES' : 'NO_TC_FALLBACK';

    $ivaPct    = max(0.0, (float) config('syscom.iva_pct', 16));
    $costoMode = (string) config('syscom.costo_base', 'min');
    $feePct    = (float) config('syscom.meli_recibes_estimate.fee_sale_pct', 0);
    $taxPct    = (float) config('syscom.meli_recibes_estimate.tax_retention_pct', 0);
    $shipCfg   = (float) config('syscom.meli_recibes_estimate.shipping_absorb_mxn', 0);
    $finCfg    = (float) config('syscom.meli_recibes_estimate.financing_max_mxn', 0);
    $minProf   = (float) config('syscom.meli_min_estimated_net_profit_mxn', 0);
    $netFrac   = 1.0 - (($feePct + $taxPct) / 100.0);

    // 2) Leer price_rules SOLO LECTURA
    $rules = Illuminate\Support\Facades\DB::table('price_rules')
        ->select(['scope', 'formula', 'active'])
        ->where('rule_set', 'syscom')
        ->get()
        ->keyBy('scope');

    $pickUsd = static function (float $db, float $raw, string $strategy): float {
        $c = array_values(array_filter([$db, $raw], static fn (float $v): bool => $v > 0));
        if ($c === []) {
            return 0.0;
        }
        return $strategy === 'min' ? (float) min($c) : (float) max($c);
    };

    $minReasonable = static function (float $l, float $e, float $d): float {
        $p = array_values(array_filter([$l, $e, $d], static fn (float $x): bool => $x > 0));
        if ($p === []) {
            return 0.0;
        }
        sort($p);
        while (count($p) >= 2 && $p[0] > 0.0 && ($p[count($p) - 1] / $p[0]) > 10.0 && $p[0] < 5000.0) {
            array_shift($p);
        }
        return (float) min($p);
    };

    $resolveCostoUnitMx = static function ($p) use ($pickUsd, $minReasonable, $costoMode, $tc, $ivaPct): array {
        $rawList   = is_string($p->raw_list) ? (json_decode($p->raw_list, true) ?: []) : [];
        $rawDetail = is_string($p->raw_detail) ? (json_decode($p->raw_detail, true) ?: []) : [];
        $fromDb = [
            'precio_lista'     => (float) ($p->precio_lista ?? 0),
            'precio_especial'  => (float) ($p->precio_especial ?? 0),
            'precio_descuento' => (float) ($p->precio_descuento ?? 0),
        ];
        if ($rawList !== [] || $rawDetail !== []) {
            $fromRaw = App\Support\SyscomPrecioExtractor::fromProductLike($rawList, $rawDetail);
            $res = [
                'precio_lista'     => $pickUsd($fromDb['precio_lista'], $fromRaw['precio_lista'], 'max'),
                'precio_especial'  => $pickUsd($fromDb['precio_especial'], $fromRaw['precio_especial'], 'max'),
                'precio_descuento' => $pickUsd($fromDb['precio_descuento'], $fromRaw['precio_descuento'], 'min'),
            ];
        } else {
            $res = $fromDb;
        }
        $usd = $res['precio_descuento'];
        if ($usd <= 0) {
            $usd = match ($costoMode) {
                'lista'     => $res['precio_lista'],
                'especial'  => $res['precio_especial'] > 0 ? $res['precio_especial'] : ($res['precio_lista'] > 0 ? $res['precio_lista'] : $res['precio_descuento']),
                'descuento' => $res['precio_descuento'],
                default     => $minReasonable($res['precio_lista'], $res['precio_especial'], $res['precio_descuento']),
            };
        }
        $mxn = $usd > 0 ? round($usd * $tc * (1 + $ivaPct / 100.0), 4) : 0.0;
        return [$usd, $mxn];
    };

    // 3) Detectar duplicados de (user_id, mlm) en syscom_meli_queues
    $queueDupPairs = Illuminate\Support\Facades\DB::table('syscom_meli_queues')
        ->select(['user_id', 'mlm', Illuminate\Support\Facades\DB::raw('COUNT(*) as cnt')])
        ->whereNotNull('mlm')
        ->where('mlm', '!=', '')
        ->groupBy('user_id', 'mlm')
        ->havingRaw('COUNT(*) > 1')
        ->get();
    $queueDupSet = [];
    foreach ($queueDupPairs as $d) {
        $queueDupSet[$d->user_id . '|' . trim((string) $d->mlm)] = (int) $d->cnt;
    }

    // 4) Rangos contiguos sin huecos por redondeo sobre $costoTotal exacto
    $buckets = [
        '01_hasta_50'    => ['hi' => 50.0,   'mp' => 25.0,  'rows' => []],
        '02_50_a_100'    => ['hi' => 100.0,  'mp' => 35.0,  'rows' => []],
        '03_100_a_250'   => ['hi' => 250.0,  'mp' => 50.0,  'rows' => []],
        '04_250_a_500'   => ['hi' => 500.0,  'mp' => 70.0,  'rows' => []],
        '05_500_a_1000'  => ['hi' => 1000.0, 'mp' => 85.0,  'rows' => []],
        '06_mas_de_1000' => ['hi' => INF,    'mp' => 100.0, 'rows' => []],
    ];
    $targetPerBucket     = 10;
    $skippedQueueDup     = 0;
    $skippedPubAmbiguous = 0;
    $skippedPubMissing   = 0;

    Illuminate\Support\Facades\DB::table('syscom_meli_queues')
        ->select(['id', 'user_id', 'syscom_product_id', 'syscom_producto_id', 'mlm', 'price_scope', 'price_mode', 'desired_price'])
        ->whereNotNull('mlm')
        ->where('mlm', '!=', '')
        ->where(static function ($q) {
            $q->whereNull('price_mode')->orWhere('price_mode', 'auto');
        })
        ->orderBy('id')
        ->chunkById(50, static function ($queues) use (
            &$buckets,
            &$skippedQueueDup,
            &$skippedPubAmbiguous,
            &$skippedPubMissing,
            $targetPerBucket,
            $queueDupSet,
            $resolveCostoUnitMx,
            $engine,
            $rules,
            $netFrac,
            $minProf,
            $shipCfg,
            $finCfg
        ) {
            $allFull = true;
            foreach ($buckets as $b) {
                if (count($b['rows']) < $targetPerBucket) {
                    $allFull = false;
                    break;
                }
            }
            if ($allFull) {
                return false;
            }

            $batchPairs = [];
            foreach ($queues as $q) {
                $batchPairs[] = [(int) $q->user_id, trim((string) $q->mlm)];
            }
            $pubGroups = [];
            if ($batchPairs !== []) {
                $pubs = Illuminate\Support\Facades\DB::table('meli_publications')
                    ->select(['id', 'user_id', 'meli_account_id', 'mlm', 'status', 'raw'])
                    ->where(static function ($w) use ($batchPairs) {
                        foreach ($batchPairs as [$uid, $mlm]) {
                            $w->orWhere(static fn ($s) => $s->where('user_id', $uid)->where('mlm', $mlm));
                        }
                    })
                    ->get();
                foreach ($pubs as $pub) {
                    $k = $pub->user_id . '|' . trim((string) $pub->mlm);
                    $pubGroups[$k][] = $pub;
                }
            }

            $pids = $queues->pluck('syscom_product_id')->filter()->unique()->values()->all();
            $products = Illuminate\Support\Facades\DB::table('syscom_products')
                ->select(['id', 'syscom_producto_id', 'modelo', 'precio_lista', 'precio_especial', 'precio_descuento', 'raw_list', 'raw_detail'])
                ->whereIn('id', $pids)
                ->get()
                ->keyBy('id');

            foreach ($queues as $q) {
                $mlm     = trim((string) $q->mlm);
                $pairKey = ((int) $q->user_id) . '|' . $mlm;

                if (isset($queueDupSet[$pairKey])) {
                    $skippedQueueDup++;
                    continue;
                }

                $matchedPubs = $pubGroups[$pairKey] ?? [];
                if (count($matchedPubs) === 0) {
                    $skippedPubMissing++;
                    continue;
                }
                if (count($matchedPubs) > 1) {
                    $skippedPubAmbiguous++;
                    continue;
                }
                $pub = $matchedPubs[0];
                if (!$pub->meli_account_id) {
                    $skippedPubAmbiguous++;
                    continue;
                }

                $p = $products->get($q->syscom_product_id);
                if (!$p) {
                    continue;
                }

                [$usd, $costoUnit] = $resolveCostoUnitMx($p);
                if ($costoUnit <= 0) {
                    continue;
                }

                $scope      = (string) ($q->price_scope ?: 'llanta');
                $piezas     = match ($scope) { 'par' => 2, 'juego4' => 4, default => 1 };
                $costoTotal = $costoUnit * $piezas;

                $bKey = '06_mas_de_1000';
                foreach ($buckets as $k => $cfg) {
                    if ($costoTotal <= $cfg['hi']) {
                        $bKey = $k;
                        break;
                    }
                }
                if (count($buckets[$bKey]['rows']) >= $targetPerBucket) {
                    continue;
                }

                $rule = $rules->get($scope);
                $precioFormula = ($rule && $rule->active)
                    ? round($engine->evaluate($rule->formula, ['costo' => $costoUnit, 'piezas' => (float) $piezas]), 2)
                    : round($costoTotal, 2);

                $pisoProd = round(($costoUnit + $minProf + $shipCfg + $finCfg) / $netFrac, 2);
                $raw      = is_string($pub->raw) ? (json_decode($pub->raw, true) ?: []) : [];
                $ship     = is_array($raw['shipping'] ?? null) ? $raw['shipping'] : [];
                $fs       = array_key_exists('free_shipping', $ship) ? ($ship['free_shipping'] ? 'true' : 'false') : 'null';

                $buckets[$bKey]['rows'][] = [
                    'rango'           => $bKey,
                    'user_id'         => (int) $q->user_id,
                    'meli_account_id' => (int) $pub->meli_account_id,
                    'pub_id'          => (int) $pub->id,
                    'pub_match'       => 'UNIQUE',
                    'syscom_id'       => (int) $p->syscom_producto_id,
                    'modelo'          => str_replace([',', "\r", "\n"], ' ', (string) $p->modelo),
                    'mlm'             => $mlm,
                    'scope'           => $scope,
                    'piezas'          => $piezas,
                    'ml_status'       => (string) ($pub->status ?? 'MISSING'),
                    'listing_type'    => (string) ($raw['listing_type_id'] ?? 'MISSING'),
                    'category_id'     => (string) ($raw['category_id'] ?? 'MISSING'),
                    'currency_id'     => (string) ($raw['currency_id'] ?? 'MISSING'),
                    'shipping_mode'   => (string) ($ship['mode'] ?? 'MISSING'),
                    'logistic_type'   => (string) ($ship['logistic_type'] ?? 'MISSING'),
                    'free_shipping'   => $fs,
                    'ml_price'        => isset($raw['price']) && is_numeric($raw['price']) ? (string) $raw['price'] : 'MISSING',
                    'usd_desc'        => $usd,
                    'costo_unit_mxn'  => round($costoUnit, 2),
                    'costo_total_mxn' => round($costoTotal, 2),
                    'formula_mxn'     => $precioFormula,
                    'piso_prod'       => $pisoProd,
                    'precio_prod_est' => max($precioFormula, $pisoProd),
                    'min_profit_prop' => $buckets[$bKey]['mp'],
                ];
            }

            unset($products, $pubGroups);
            gc_collect_cycles();
        });

    $accountIds = [];
    foreach ($buckets as $b) {
        foreach ($b['rows'] as $r) {
            $accountIds[] = $r['meli_account_id'];
        }
    }
    $accountIds = array_values(array_unique($accountIds));
    $accounts = $accountIds !== []
        ? Illuminate\Support\Facades\DB::table('meli_accounts')->select(['id', 'user_id', 'meli_user_id', 'nickname'])->whereIn('id', $accountIds)->get()->keyBy('id')
        : collect();
    $taxProfiles = ($accountIds !== [] && Illuminate\Support\Facades\Schema::hasTable('meli_account_tax_profiles'))
        ? Illuminate\Support\Facades\DB::table('meli_account_tax_profiles')->whereIn('meli_account_id', $accountIds)->get()->keyBy('meli_account_id')
        : collect();

    echo "META: tc={$tc} tc_source={$tcSource} tc_cache_status={$tcRes['status']} tc_price_reduction_eligible={$tcEligible} cache_driver={$cacheMeta['driver']} cache_table={$cacheMeta['table']} tc_cache_key={$tcCacheKey} iva={$ivaPct}% fee_cfg={$feePct}% tax_cfg={$taxPct}% ship_cfg={$shipCfg} min_prof_cfg={$minProf} queue_dup_pairs=" . count($queueDupSet) . " skipped_queue_dup={$skippedQueueDup} skipped_pub_ambiguous={$skippedPubAmbiguous} skipped_pub_missing={$skippedPubMissing} peak_mb=" . round(memory_get_peak_usage(true) / 1048576, 2) . "\n";
    echo "rango,pub_match,tc_price_reduction_eligible,user_id,meli_account_id,meli_user_id,account_nick,pub_id,tax_rule_source,tax_iva_ret,tax_isr_ret,syscom_id,modelo,mlm,scope,piezas,ml_status,listing_type,category_id,currency_id,shipping_mode,logistic_type,free_shipping,ml_price,usd_desc,costo_unit_mxn,costo_total_mxn,formula_mxn,piso_prod,precio_prod_est,min_profit_prop\n";

    foreach ($buckets as $b) {
        foreach ($b['rows'] as $r) {
            $accId = $r['meli_account_id'];
            $acc   = $accounts->get($accId);

            $taxSrc  = 'MISSING';
            $taxIva  = 'null';
            $taxIsr  = 'null';
            $histRes = $readCacheReadOnly("meli-price-manager:tax-rule:{$accId}");
            $hist    = $histRes['found'] ? $histRes['value'] : null;
            if (is_array($hist) && ($hist['available'] ?? false) === true && ($hist['confidence'] ?? null) === 'high') {
                $taxSrc = 'hist_cache';
                $taxIva = (string) ($hist['vat_withholding_rate'] ?? 'null');
                $taxIsr = (string) ($hist['income_tax_withholding_rate'] ?? 'null');
            } elseif ($prof = $taxProfiles->get($accId)) {
                $taxSrc = $prof->enabled ? 'profile_enabled' : 'profile_disabled';
                $taxIva = (string) $prof->vat_withholding_rate;
                $taxIsr = (string) $prof->income_tax_withholding_rate;
            }

            echo implode(',', [
                $r['rango'], $r['pub_match'], $tcEligible, $r['user_id'], $accId,
                $acc->meli_user_id ?? 'MISSING',
                str_replace(',', ' ', (string) ($acc->nickname ?? 'MISSING')),
                $r['pub_id'], $taxSrc, $taxIva, $taxIsr,
                $r['syscom_id'], $r['modelo'], $r['mlm'], $r['scope'], $r['piezas'],
                $r['ml_status'], $r['listing_type'], $r['category_id'], $r['currency_id'],
                $r['shipping_mode'], $r['logistic_type'], $r['free_shipping'], $r['ml_price'],
                $r['usd_desc'], $r['costo_unit_mxn'], $r['costo_total_mxn'],
                $r['formula_mxn'], $r['piso_prod'], $r['precio_prod_est'], $r['min_profit_prop']
            ]) . "\n";
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
}
PHP
then
    echo "ERROR: Bloque A fallo durante la ejecucion PHP. No se publico CSV." >&2
    sudo -u "$WEB_USER" rm -f "$OUT_FILE"
    exit 1
fi

# Validar encabezados y cantidad de filas antes de publicar OUT_FILE
LINE1=$(sudo -u "$WEB_USER" sed -n '1p' "$TMP_FILE")
LINE2=$(sudo -u "$WEB_USER" sed -n '2p' "$TMP_FILE")
TOTAL_LINES=$(sudo -u "$WEB_USER" wc -l < "$TMP_FILE")

if [[ "$LINE1" != META:* ]] || [[ "$LINE2" != rango,pub_match,tc_price_reduction_eligible,* ]] || [ "$TOTAL_LINES" -lt 3 ]; then
    echo "ERROR: CSV invalido o vacio (lines=$TOTAL_LINES). No se publico resultado." >&2
    sudo -u "$WEB_USER" rm -f "$OUT_FILE"
    exit 1
fi

sudo -u "$WEB_USER" mv -f "$TMP_FILE" "$OUT_FILE"
DATA_ROWS=$((TOTAL_LINES - 2))

echo "ARCHIVO_A=$OUT_FILE"
echo "DATA_ROWS=$DATA_ROWS"
sudo -u "$WEB_USER" head -n 12 "$OUT_FILE"
