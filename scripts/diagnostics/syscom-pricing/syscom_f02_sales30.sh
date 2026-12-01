#!/usr/bin/env bash
set -euo pipefail
umask 077

WEB_USER="mrpoolhmo.com_ht1jk7cwxsn"
PHP_BIN="/opt/plesk/php/8.4/bin/php"

TMP_FILE=$(sudo -u "$WEB_USER" bash -c 'umask 077 && mktemp /tmp/syscom_f02_sales30_tmp_XXXXXX.csv')
OUT_FILE=$(sudo -u "$WEB_USER" bash -c 'umask 077 && mktemp /tmp/syscom_f02_sales30_XXXXXX.csv')
trap 'sudo -u "$WEB_USER" rm -f "$TMP_FILE" 2>/dev/null || true' EXIT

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

    $tcKind     = trim((string) config('syscom.tc_kind', 'preferencial')) ?: 'preferencial';
    $tcCacheKey = "syscom.tc.{$tcKind}";
    $tcFallback = (float) config('syscom.tc_fallback', 17.5);
    $tcRes      = $readCacheReadOnly($tcCacheKey);
    $tcValid    = $tcRes['found'] && is_numeric($tcRes['value']) && (float) $tcRes['value'] > 0;
    $tc         = $tcValid ? (float) $tcRes['value'] : $tcFallback;
    $tcSource   = $tcValid ? 'cache' : 'fallback_WARN';
    $ivaPct     = max(0.0, (float) config('syscom.iva_pct', 16));

    // Consulta acotada desde SQL: maximo 30 ventas recientes de SYSCOM
    $orders = Illuminate\Support\Facades\DB::table('meli_orders')
        ->select(['id', 'order_id', 'display_id', 'meli_account_id', 'status', 'shipping_status', 'syscom_order_folio', 'syscom_order_raw', 'shipping_raw', 'raw', 'created_at'])
        ->where(static function ($q) {
            $q->whereNotNull('syscom_order_folio')
              ->orWhere('raw', 'like', '%SYSCOM-%');
        })
        ->whereNotIn('status', ['cancelled', 'invalid'])
        ->orderByDesc('id')
        ->limit(30)
        ->get();

    $accIds = $orders->pluck('meli_account_id')->filter()->unique()->values()->all();
    $taxProfiles = ($accIds !== [] && Illuminate\Support\Facades\Schema::hasTable('meli_account_tax_profiles'))
        ? Illuminate\Support\Facades\DB::table('meli_account_tax_profiles')->whereIn('meli_account_id', $accIds)->get()->keyBy('meli_account_id')
        : collect();

    echo "META: tc={$tc} tc_source={$tcSource} tc_cache_status={$tcRes['status']} cache_driver={$cacheMeta['driver']} cache_table={$cacheMeta['table']} tc_cache_key={$tcCacheKey} iva={$ivaPct}% orders_loaded=" . $orders->count() . " peak_mb=" . round(memory_get_peak_usage(true) / 1048576, 2) . "\n";
    echo "order_id,fecha,meli_account_id,sku,qty,precio_venta,costo_adq_mxn,costo_moneda,costo_src,comision_ml,comision_src,cargo_fijo_info,cargo_fijo_src,financiamiento_info,financiamiento_src,envio_vendedor,envio_src,retenciones_tot,retenciones_src,recibes_conciliado,utilidad_conciliada,utilidad_estimada\n";

    foreach ($orders as $o) {
        $raw     = is_string($o->raw) ? (json_decode($o->raw, true) ?: []) : [];
        $shipRaw = is_string($o->shipping_raw) ? (json_decode($o->shipping_raw, true) ?: []) : [];
        $sysRaw  = is_string($o->syscom_order_raw) ? (json_decode($o->syscom_order_raw, true) ?: []) : [];
        $items   = is_array($raw['order_items'] ?? null) ? $raw['order_items'] : [];
        $firstIt = $items[0] ?? [];
        $sku     = str_replace([',', "\r", "\n"], ' ', (string) (data_get($firstIt, 'item.seller_sku') ?? data_get($firstIt, 'item.seller_custom_field') ?? ''));
        $qty     = max(1, (int) (data_get($firstIt, 'quantity') ?? 1));
        $gross   = (float) (data_get($raw, 'total_amount') ?? ((float) data_get($firstIt, 'unit_price', 0) * $qty));

        // 1) Comision ML (distingue MISSING de CONFIRMED_ZERO)
        $fee = null;
        $feeSrc = 'MISSING';
        $sumItemFee = 0.0;
        $hasItemFeeField = false;
        foreach ($items as $it) {
            if (array_key_exists('sale_fee', $it) && is_numeric($it['sale_fee'])) {
                $sumItemFee += round(((float) $it['sale_fee']) * max(1, (int) ($it['quantity'] ?? 1)), 2);
                $hasItemFeeField = true;
            }
        }
        if ($hasItemFeeField) {
            $fee = round($sumItemFee, 2);
            $feeSrc = $fee == 0.0 ? 'CONFIRMED_ZERO_order_items' : 'CONFIRMED_order_items';
        } else {
            $mpFee = 0.0;
            $hasMpField = false;
            foreach ((array) ($raw['payments'] ?? []) as $pay) {
                if (is_array($pay) && array_key_exists('marketplace_fee', $pay) && is_numeric($pay['marketplace_fee'])) {
                    $mpFee += round((float) $pay['marketplace_fee'], 2);
                    $hasMpField = true;
                }
            }
            if ($hasMpField) {
                $fee = round($mpFee, 2);
                $feeSrc = $fee == 0.0 ? 'CONFIRMED_ZERO_payments' : 'CONFIRMED_payments';
            }
        }

        // 2) Cargo fijo y financiamiento: SOLO INFORMATIVOS (ya incluidos en sale_fee; NO se vuelven a restar)
        $fixedVal = data_get($firstIt, 'sale_fee_details.fixed_fee');
        if (is_numeric($fixedVal)) {
            $fixedInfo = round((float) $fixedVal, 2);
            $fixedSrc  = $fixedInfo == 0.0 ? 'CONFIRMED_ZERO_in_sale_fee' : 'CONFIRMED_in_sale_fee';
        } else {
            $fixedInfo = 'null';
            $fixedSrc  = 'MISSING';
        }

        $finInfo  = 'null';
        $finSrc   = 'MISSING';
        $finAddon = data_get($firstIt, 'sale_fee_details.financing_add_on_fee');
        if (is_numeric($finAddon)) {
            $finInfo = round((float) $finAddon, 2);
            $finSrc  = $finInfo == 0.0 ? 'CONFIRMED_ZERO_in_sale_fee' : 'CONFIRMED_in_sale_fee';
        } else {
            foreach ((array) ($raw['payments'] ?? []) as $pay) {
                $f = data_get($pay, 'financing_fee') ?? data_get($pay, 'fee_details.financing_fee');
                if (is_numeric($f)) {
                    $finInfo = round((float) $f, 2);
                    $finSrc  = $finInfo == 0.0 ? 'CONFIRMED_ZERO_payment_info' : 'CONFIRMED_payment_info_not_double_deducted';
                    break;
                }
            }
        }

        // 3) Envio absorbido por vendedor (solo local, distingue MISSING de CONFIRMED_ZERO)
        $ship = null;
        $shipSrc = 'MISSING';
        if (array_key_exists('seller_shipping_cost', $shipRaw) && is_numeric($shipRaw['seller_shipping_cost'])) {
            $ship = round(max(0.0, (float) $shipRaw['seller_shipping_cost']), 2);
            $shipSrc = $ship == 0.0 ? 'CONFIRMED_ZERO_cached_cost' : 'CONFIRMED_cached_cost';
        } else {
            foreach ([$shipRaw, (array) ($raw['shipping'] ?? [])] as $src) {
                foreach (['senders.0.cost', 'costs.senders.0.cost', 'costs.sender.cost', 'sender_cost'] as $k) {
                    $v = data_get($src, $k);
                    if (is_numeric($v)) {
                        $ship = round(max(0.0, (float) $v), 2);
                        $shipSrc = $ship == 0.0 ? 'CONFIRMED_ZERO_sender_cost' : 'CONFIRMED_sender_cost';
                        break 2;
                    }
                }
                foreach (['shipping_option', 'lead_time'] as $ok) {
                    $lc = data_get($src, "{$ok}.list_cost");
                    $bc = data_get($src, "{$ok}.cost");
                    if (is_numeric($lc)) {
                        $ship = round(max(0.0, (float) $lc - (is_numeric($bc) ? (float) $bc : 0.0)), 2);
                        $shipSrc = $ship == 0.0 ? 'CONFIRMED_ZERO_list_cost' : 'CONFIRMED_list_cost';
                        break 2;
                    }
                }
            }
        }

        // 4) Retenciones fiscales por cuenta via SELECT directo en cache + tabla perfil
        $taxTot = null;
        $taxSrc = 'MISSING';
        $exIva  = data_get($raw, 'taxes.iva_fee') ?? data_get($raw, 'taxes.iva');
        $exIsr  = data_get($raw, 'taxes.isr_fee') ?? data_get($raw, 'taxes.isr');
        if (is_numeric($exIva) && is_numeric($exIsr)) {
            $taxTot = round((float) $exIva + (float) $exIsr, 2);
            $taxSrc = $taxTot == 0.0 ? 'CONFIRMED_ZERO_raw_taxes' : 'CONFIRMED_raw_taxes';
        } elseif ($o->meli_account_id) {
            $accId   = (int) $o->meli_account_id;
            $histRes = $readCacheReadOnly("meli-price-manager:tax-rule:{$accId}");
            $hist    = $histRes['found'] ? $histRes['value'] : null;
            if (is_array($hist) && ($hist['available'] ?? false) === true && ($hist['confidence'] ?? null) === 'high') {
                $base   = $gross / (1 + ((float) $hist['vat_included_rate'] / 100.0));
                $taxTot = round(round($base * ((float) $hist['vat_withholding_rate'] / 100.0), 2) + round($base * ((float) $hist['income_tax_withholding_rate'] / 100.0), 2), 2);
                $taxSrc = 'ESTIMATED_hist_account';
            } elseif (($prof = $taxProfiles->get($accId)) && $prof->enabled) {
                $base   = $gross / (1 + ((float) $prof->vat_included_rate / 100.0));
                $taxTot = round(round($base * ((float) $prof->vat_withholding_rate / 100.0), 2) + round($base * ((float) $prof->income_tax_withholding_rate / 100.0), 2), 2);
                $taxSrc = 'ESTIMATED_profile_account';
            }
        }

        // 5) Costo de adquisicion SYSCOM con verificacion explicita de moneda (MXN vs USD)
        $cost    = null;
        $costCur = 'MISSING';
        $costSrc = 'MISSING';
        $sysTot  = data_get($sysRaw, 'resumen.total') ?? data_get($sysRaw, 'totales.total') ?? data_get($sysRaw, 'total');
        $sysCur  = strtoupper(trim((string) (data_get($sysRaw, 'resumen.moneda') ?? data_get($sysRaw, 'totales.moneda') ?? data_get($sysRaw, 'moneda') ?? '')));
        $sysTc   = data_get($sysRaw, 'resumen.tipo_cambio') ?? data_get($sysRaw, 'totales.tipo_cambio') ?? data_get($sysRaw, 'tipo_cambio');

        if (is_numeric($sysTot) && (float) $sysTot > 0) {
            if ($sysCur === 'MXN') {
                $cost    = round((float) $sysTot, 2);
                $costCur = 'MXN';
                $costSrc = 'CONFIRMED_syscom_order_MXN';
            } elseif ($sysCur === 'USD') {
                $costCur = 'USD';
                if (is_numeric($sysTc) && (float) $sysTc > 0) {
                    $cost    = round((float) $sysTot * (float) $sysTc, 2);
                    $costSrc = 'CONFIRMED_syscom_order_USD_order_tc';
                } else {
                    $cost    = round((float) $sysTot * $tc, 2);
                    $costSrc = 'ESTIMATED_syscom_order_USD_cache_tc';
                }
            } else {
                $costCur = 'UNSPECIFIED';
                $costSrc = 'UNVERIFIED_syscom_order_currency_missing';
            }
        } elseif (preg_match('/SYSCOM-(\d+)/i', $sku, $m)) {
            $sp = Illuminate\Support\Facades\DB::table('syscom_products')->select(['precio_descuento'])->where('syscom_producto_id', (int) $m[1])->first();
            if ($sp && (float) $sp->precio_descuento > 0) {
                $cost    = round((float) $sp->precio_descuento * $tc * (1 + $ivaPct / 100.0) * $qty, 2);
                $costCur = 'USD_TO_MXN';
                $costSrc = 'ESTIMATED_catalog';
            }
        }

        // 6) Separar estrictamente conciliado vs estimado
        $allDeductionsConfirmed = str_starts_with($feeSrc, 'CONFIRMED')
            && str_starts_with($shipSrc, 'CONFIRMED')
            && str_starts_with($taxSrc, 'CONFIRMED');
        $allCostConfirmed = str_starts_with($costSrc, 'CONFIRMED');

        $recibesConciliado = ($allDeductionsConfirmed && $fee !== null && $ship !== null && $taxTot !== null)
            ? round($gross - $fee - $ship - $taxTot, 2)
            : 'UNRECONCILED';

        $utilidadConciliada = ($allDeductionsConfirmed && $allCostConfirmed && is_numeric($recibesConciliado) && $cost !== null)
            ? round($recibesConciliado - $cost, 2)
            : 'UNRECONCILED';

        $utilidadEstimada = ($fee !== null && $ship !== null && $taxTot !== null && $cost !== null)
            ? round(($gross - $fee - $ship - $taxTot) - $cost, 2)
            : 'INCOMPLETE';

        echo implode(',', [
            $o->display_id ?: $o->order_id, substr((string) $o->created_at, 0, 10), $o->meli_account_id ?? 'null',
            $sku, $qty, round($gross, 2),
            $cost ?? 'null', $costCur, $costSrc,
            $fee ?? 'null', $feeSrc,
            $fixedInfo, $fixedSrc,
            $finInfo, $finSrc,
            $ship ?? 'null', $shipSrc,
            $taxTot ?? 'null', $taxSrc,
            $recibesConciliado, $utilidadConciliada, $utilidadEstimada
        ]) . "\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
}
PHP
then
    echo "ERROR: Bloque C fallo durante la ejecucion PHP. No se publico CSV." >&2
    sudo -u "$WEB_USER" rm -f "$OUT_FILE"
    exit 1
fi

LINE1=$(sudo -u "$WEB_USER" sed -n '1p' "$TMP_FILE")
LINE2=$(sudo -u "$WEB_USER" sed -n '2p' "$TMP_FILE")
TOTAL_LINES=$(sudo -u "$WEB_USER" wc -l < "$TMP_FILE")

if [[ "$LINE1" != META:* ]] || [[ "$LINE2" != order_id,fecha,meli_account_id,* ]] || [ "$TOTAL_LINES" -lt 2 ]; then
    echo "ERROR: CSV de Bloque C invalido (lines=$TOTAL_LINES). No se publico resultado." >&2
    sudo -u "$WEB_USER" rm -f "$OUT_FILE"
    exit 1
fi

sudo -u "$WEB_USER" mv -f "$TMP_FILE" "$OUT_FILE"
DATA_ROWS=$((TOTAL_LINES - 2))

echo "ARCHIVO_C=$OUT_FILE"
echo "DATA_ROWS=$DATA_ROWS"
sudo -u "$WEB_USER" cat "$OUT_FILE"
