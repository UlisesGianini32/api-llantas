<?php

declare(strict_types=1);

/**
 * CI / Isolated MariaDB 10.5.29 Benchmark + EXPLAIN verifier for Profitability P0.
 * NEVER runs against production databases.
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Http\Controllers\ProfitabilityController;
use App\Models\MeliAccount;
use App\Models\MeliAccountTaxProfile;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$activeDb = (string) config('database.connections.'.config('database.default').'.database');
if (in_array($activeDb, ['api_llantas', 'autopartes_hmo', 'production'], true)) {
    fwrite(STDERR, "ABORT: Refusing to run benchmark on database '{$activeDb}'.\n");
    exit(1);
}

$driver = DB::connection()->getDriverName();
$dbVersion = in_array($driver, ['mysql', 'mariadb'], true)
    ? (string) (DB::selectOne('SELECT VERSION() AS v')->v ?? 'unknown')
    : 'sqlite';

$sizes = array_map('intval', explode(',', getenv('BENCH_SIZES') ?: '100,1000,5000'));
$results = [];
$explainReport = [];

$globalQueryCounter = 0;
DB::listen(static function () use (&$globalQueryCounter): void {
    $globalQueryCounter++;
});

$runMetric = static function (callable $fn) use (&$globalQueryCounter): array {
    $q0 = $globalQueryCounter;
    $t0 = microtime(true);
    $out = $fn();
    $elapsedMs = round((microtime(true) - $t0) * 1000, 2);
    $qCount = $globalQueryCounter - $q0;
    $peakMb = round(memory_get_peak_usage(true) / (1024 * 1024), 2);

    return [
        'ms' => $elapsedMs,
        'queries' => $qCount,
        'peak_mb' => $peakMb,
        'output' => $out,
    ];
};

foreach ($sizes as $size) {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Cache::flush();
    try {
        Cache::store('file')->flush();
    } catch (\Throwable) {
    }

    $user = User::query()->create([
        'name' => 'Bench Admin',
        'email' => "bench_{$size}@test.local",
        'password' => bcrypt('secret'),
    ]);
    $user->forceFill(['role' => User::ROLE_ADMIN])->save();

    $acc1 = MeliAccount::query()->create([
        'user_id' => $user->id,
        'meli_user_id' => '100001',
        'nickname' => 'Cuenta Principal',
        'is_default' => true,
    ]);
    $acc2 = MeliAccount::query()->create([
        'user_id' => $user->id,
        'meli_user_id' => '100002',
        'nickname' => 'Cuenta Secundaria',
        'is_default' => false,
    ]);

    foreach ([$acc1->id, $acc2->id] as $aid) {
        MeliAccountTaxProfile::query()->create([
            'meli_account_id' => $aid,
            'enabled' => true,
            'iva_rate_pct' => 8.0,
            'isr_rate_pct' => 2.5,
            'effective_from' => '2026-01-01',
        ]);
    }

    for ($p = 1; $p <= 20; $p++) {
        $sku = "SYS-{$p}";
        $mlm = 'MLM'.(900000000 + $p);
        SyscomProduct::query()->create([
            'syscom_producto_id' => (string) (50000 + $p),
            'modelo' => $sku,
            'titulo' => "Producto Syscom {$p}",
            'precio_lista' => 40.00 + $p,
            'precio_especial' => 30.00 + $p,
            'total_existencia' => 10,
        ]);
        foreach ([$acc1->id, $acc2->id] as $aid) {
            MeliPublication::query()->create([
                'meli_account_id' => $aid,
                'mlm' => $mlm,
                'sku' => $sku,
                'title' => "Pub {$sku}",
                'status' => 'active',
                'raw' => ['id' => $mlm, 'tags' => ['good_quality_picture']],
            ]);
        }
    }

    $monthStart = Carbon::now()->subMonth()->startOfMonth();
    $monthEnd = Carbon::now()->subMonth()->endOfMonth();
    $spanSeconds = max(1, (int) $monthStart->diffInSeconds($monthEnd));

    DB::beginTransaction();
    for ($i = 1; $i <= $size; $i++) {
        $accId = ($i % 2 === 0) ? $acc2->id : $acc1->id;
        $pIdx = (($i - 1) % 20) + 1;
        $sku = "SYS-{$pIdx}";
        $mlm = 'MLM'.(900000000 + $pIdx);
        $createdAt = $monthStart->copy()->addSeconds((int) (($i / max(1, $size)) * $spanSeconds));
        $isCancelled = ($i % 25 === 0);
        $gross = 1000.00 + (($i % 10) * 125.50);
        $saleFee = round($gross * 0.15, 2);
        $shippingId = ($i % 15 === 0) ? '450000'.(int) ($i / 15) : (string) (44000000000 + $i);

        $orderIdStr = (string) (2000050000000000 + $i);
        $order = MeliOrder::query()->create([
            'meli_account_id' => $accId,
            'order_id' => $orderIdStr,
            'shipping_id' => $shippingId,
            'status' => $isCancelled ? 'cancelled' : 'paid',
            'shipping_status' => $isCancelled ? 'cancelled' : 'delivered',
            'syscom_order_folio' => "F-{$i}",
            'syscom_order_raw' => ['resumen' => ['total' => round($gross * 0.55, 2), 'moneda' => 'MXN']],
            'seller_shipping_cost' => 95.00,
            'seller_shipping_cost_source' => 'api',
            'raw' => [
                'id' => $orderIdStr,
                'status' => $isCancelled ? 'cancelled' : 'paid',
                'date_created' => $createdAt->toIso8601String(),
                'total_amount' => $gross,
                'paid_amount' => $gross,
                'currency_id' => 'MXN',
                'tags' => ['paid', 'delivered'],
                'order_items' => [[
                    'item' => ['id' => $mlm, 'title' => "Producto Syscom {$pIdx}", 'seller_sku' => $sku],
                    'quantity' => 1,
                    'unit_price' => $gross,
                    'sale_fee' => $saleFee,
                ]],
                'shipping' => ['id' => $shippingId],
            ],
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => $mlm,
            'sku' => $sku,
            'title' => "Producto Syscom {$pIdx}",
            'quantity' => 1,
            'unit_price' => $gross,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        if ($i % 3 === 0) {
            MeliOrderFinancialReconciliation::query()->create([
                'meli_account_id' => $accId,
                'meli_order_id' => $order->id,
                'order_id' => $orderIdStr,
                'reconciliation_status' => $isCancelled ? 'return_pending_physical' : 'platform_reconciled',
                'return_status' => $isCancelled ? 'refunded_pending_physical' : 'none',
                'commission_original_cents' => (int) round($saleFee * 100),
                'commission_net_cents' => (int) round($saleFee * 100),
                'shipping_outbound_cents' => 9500,
                'tax_iva_original_cents' => (int) round($gross * 0.08 * 100),
                'tax_isr_original_cents' => (int) round($gross * 0.025 * 100),
                'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative'],
            ]);
        }
    }
    DB::commit();

    // Run EXPLAIN before/after on 1000-order dataset in MariaDB/MySQL
    if ($size === 1000 && in_array($driver, ['mysql', 'mariadb'], true)) {
        $migration = require __DIR__.'/../../database/migrations/2026_12_11_000001_add_profitability_performance_indexes_to_meli_orders_table.php';
        $from = $monthStart->toDateTimeString();
        $to = $monthEnd->toDateTimeString();

        $explainQueries = static function () use ($from, $to, $acc1): array {
            return [
                'date_range_all' => DB::select('EXPLAIN SELECT id, created_at FROM meli_orders WHERE created_at BETWEEN ? AND ? ORDER BY created_at DESC, id DESC LIMIT 250', [$from, $to]),
                'date_range_account' => DB::select('EXPLAIN SELECT id, created_at FROM meli_orders WHERE meli_account_id = ? AND created_at BETWEEN ? AND ? ORDER BY created_at DESC, id DESC LIMIT 250', [$acc1->id, $from, $to]),
                'shared_shipping' => DB::select("EXPLAIN SELECT shipping_id FROM meli_orders WHERE shipping_id IN ('4500001', '4500002') GROUP BY shipping_id HAVING COUNT(*) > 1"),
            ];
        };

        $migration->down();
        DB::statement('ANALYZE TABLE meli_orders');
        $explainReport['before_indexes'] = $explainQueries();

        $migration->up();
        DB::statement('ANALYZE TABLE meli_orders');
        $explainReport['after_indexes'] = $explainQueries();
    }

    /** @var ProfitabilityService $svc */
    $svc = app(ProfitabilityService::class);
    /** @var ProfitabilityController $ctrl */
    $ctrl = app(ProfitabilityController::class);

    $baseFilters = [
        'period' => 'mes_pasado',
        'account_id' => 'all',
        'channel' => 'all',
        'status' => 'all',
        'commission_pct' => 10,
        'commission_base' => 'profit',
        'page' => 1,
        'per_page' => 30,
    ];

    $makeReq = static function (array $params) use ($user): Request {
        $req = Request::create('/rentabilidad-comisiones', 'GET', $params);
        $req->setUserResolver(static fn () => $user);
        app()->instance('request', $req);

        return $req;
    };

    $mCold = $runMetric(static function () use ($svc, $baseFilters, $makeReq, $user) {
        $makeReq($baseFilters);

        return $svc->getSummary($baseFilters, $user);
    });
    $mHot = $runMetric(static function () use ($svc, $baseFilters, $makeReq, $user) {
        $makeReq($baseFilters);

        return $svc->getSummary($baseFilters, $user);
    });
    $p2Filters = array_merge($baseFilters, ['page' => 2]);
    $mPage2 = $runMetric(static function () use ($svc, $p2Filters, $makeReq, $user) {
        $makeReq($p2Filters);

        return $svc->getSummary($p2Filters, $user);
    });
    $commFilters = array_merge($baseFilters, ['commission_pct' => 15, 'commission_base' => 'sales']);
    $mComm = $runMetric(static function () use ($svc, $commFilters, $makeReq, $user) {
        $makeReq($commFilters);

        return $svc->getSummary($commFilters, $user);
    });
    $mCsv = $runMetric(static function () use ($ctrl, $baseFilters, $makeReq) {
        $req = $makeReq($baseFilters);
        $resp = $ctrl->exportCsv($req);
        ob_start();
        $resp->sendContent();
        $csv = ob_get_clean();

        return strlen((string) $csv);
    });

    $results[$size] = [
        'cold_p1' => ['ms' => $mCold['ms'], 'queries' => $mCold['queries'], 'peak_mb' => $mCold['peak_mb']],
        'hot_p1' => ['ms' => $mHot['ms'], 'queries' => $mHot['queries'], 'peak_mb' => $mHot['peak_mb']],
        'page_2' => ['ms' => $mPage2['ms'], 'queries' => $mPage2['queries'], 'peak_mb' => $mPage2['peak_mb']],
        'comm_change' => ['ms' => $mComm['ms'], 'queries' => $mComm['queries'], 'peak_mb' => $mComm['peak_mb']],
        'csv_export' => ['ms' => $mCsv['ms'], 'queries' => $mCsv['queries'], 'peak_mb' => $mCsv['peak_mb'], 'bytes' => $mCsv['output']],
    ];
}

echo json_encode([
    'driver' => $driver,
    'db_version' => $dbVersion,
    'php' => PHP_VERSION,
    'explain' => $explainReport,
    'benchmark' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
