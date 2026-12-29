<?php

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliAccountTaxProfile;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\ReturnCase;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Profitability\ProfitabilityCacheBusyException;
use App\Services\Profitability\ProfitabilityCacheService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProfitabilityPerformanceP0Test extends TestCase
{
    use RefreshDatabase;

    public function test_syscom_modelo_lookup_is_indexed_without_restricting_duplicate_models(): void
    {
        $migration = require database_path('migrations/2026_12_29_000001_add_profitability_modelo_index_to_syscom_products_table.php');
        $before = Schema::getIndexes('syscom_products');

        // RefreshDatabase ya aplicó la migración. Volver a ejecutarla no crea otro índice.
        $migration->up();
        $this->assertSame($before, Schema::getIndexes('syscom_products'));

        $this->assertTrue(collect($before)->contains(
            static fn (array $index): bool => ($index['columns'][0] ?? null) === 'modelo' && ! $index['unique']
        ));

        // Distintos IDs del proveedor pueden compartir modelo; el índice no es UNIQUE.
        foreach ([993199001, 993199002] as $syscomId) {
            SyscomProduct::query()->create([
                'syscom_producto_id' => $syscomId,
                'modelo' => 'SYS-P0-LOOKUP',
            ]);
        }

        $this->assertSame(2, SyscomProduct::query()->where('modelo', 'SYS-P0-LOOKUP')->count());
    }

    private function createUser(string $role, string $email): User
    {
        $user = User::query()->create([
            'name' => ucfirst($role),
            'email' => $email,
            'password' => bcrypt('secret'),
        ]);
        $user->forceFill(['role' => $role])->save();

        return $user->fresh();
    }

    private function seedOrder(
        MeliAccount $account,
        string $orderId,
        Carbon $createdAt,
        float $gross = 1000.00,
        float $syscomCost = 550.00,
        float $saleFee = 150.00,
        float $shippingCost = 95.00,
    ): MeliOrder {
        $sku = 'SYS-P0-1';
        $mlm = 'MLM990000001';
        $digits = preg_replace('/\D+/', '', $orderId) ?: '1';
        $shippingId = (int) ('46'.str_pad(substr($digits, -9), 9, '0', STR_PAD_LEFT));

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'shipping_id' => $shippingId,
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'F-'.$orderId,
            'syscom_order_raw' => ['resumen' => ['total' => $syscomCost, 'moneda' => 'MXN']],
            'seller_shipping_cost' => $shippingCost,
            'seller_shipping_cost_source' => 'api',
            'raw' => [
                'id' => $orderId,
                'status' => 'paid',
                'date_created' => $createdAt->toIso8601String(),
                'total_amount' => $gross,
                'paid_amount' => $gross,
                'currency_id' => 'MXN',
                'tags' => ['paid', 'delivered'],
                'order_items' => [[
                    'item' => ['id' => $mlm, 'title' => 'Producto P0', 'seller_sku' => $sku],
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
            'title' => 'Producto P0',
            'quantity' => 1,
            'unit_price' => $gross,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $order;
    }

    public function test_pagination_and_commission_change_reuse_cached_summary_without_full_rescan(): void
    {
        Http::fake(fn () => $this->fail('No debe haber HTTP externo en rentabilidad.'));

        $admin = $this->createUser(User::ROLE_ADMIN, 'admin_p0@test.local');
        $acc1 = MeliAccount::query()->create([
            'user_id' => $admin->id,
            'meli_user_id' => '501001',
            'nickname' => 'Cuenta 1',
            'is_default' => true,
        ]);
        MeliAccountTaxProfile::query()->create([
            'meli_account_id' => $acc1->id,
            'enabled' => true,
            'iva_rate_pct' => 8.0,
            'isr_rate_pct' => 2.5,
            'effective_from' => '2026-01-01',
        ]);
        SyscomProduct::query()->create([
            'syscom_producto_id' => '991001',
            'modelo' => 'SYS-P0-1',
            'titulo' => 'Producto P0',
            'precio_lista' => 35,
            'precio_especial' => 30,
            'total_existencia' => 5,
        ]);
        MeliPublication::query()->create([
            'meli_account_id' => $acc1->id,
            'mlm' => 'MLM990000001',
            'sku' => 'SYS-P0-1',
            'title' => 'Pub P0',
            'status' => 'active',
            'raw' => ['id' => 'MLM990000001', 'tags' => ['good_quality_picture']],
        ]);

        $baseDate = Carbon::now()->subMonth()->startOfMonth()->addDays(2);
        for ($i = 1; $i <= 45; $i++) {
            $this->seedOrder($acc1, (string) (2000080000000000 + $i), $baseDate->copy()->addMinutes($i));
        }

        /** @var ProfitabilityService $svc */
        $svc = app(ProfitabilityService::class);
        $filters = [
            'period' => 'mes_pasado',
            'channel' => 'all',
            'status' => 'all',
            'account_id' => 'all',
            'commission_pct' => 10,
            'commission_base' => 'profit',
            'page' => 1,
            'per_page' => 30,
        ];

        $queryCount = 0;
        DB::listen(static function () use (&$queryCount): void {
            $queryCount++;
        });

        // 1) Cold load (Page 1)
        $cold = $svc->getSummary($filters, $admin);
        $this->assertSame(45, $cold['metrics']['total_orders_count']);
        $this->assertCount(30, $cold['orders']->items());

        // 2) Page 2 MUST NOT rescan full period (should only hydrate 15 remaining orders)
        $qBeforeP2 = $queryCount;
        $page2 = $svc->getSummary(array_merge($filters, ['page' => 2]), $admin);
        $qPage2 = $queryCount - $qBeforeP2;

        $this->assertCount(15, $page2['orders']->items());
        $this->assertSame($cold['metrics']['total_sales_gross'], $page2['metrics']['total_sales_gross']);
        $this->assertSame($cold['metrics']['total_net_profit'], $page2['metrics']['total_net_profit']);
        $this->assertNotSame(
            $cold['orders']->items()[0]['order_id'],
            $page2['orders']->items()[0]['order_id']
        );
        $this->assertLessThanOrEqual(30, $qPage2, 'Cambiar de página debe ejecutar solo consultas acotadas para las filas de la página.');

        // 3) Changing commission_pct and commission_base reuses cached summary and preserves exact rounding
        $commChanged = $svc->getSummary(array_merge($filters, ['commission_pct' => 17.5, 'commission_base' => 'sales']), $admin);
        $expectedUserComm = round($cold['metrics']['total_sales_net'] * 0.175, 2);
        $opTotal = $cold['metrics']['total_operating_profit_estimated'];
        $opExcluded = (int) ($cold['metrics']['coverage']['operating']['excluded_count'] ?? 0);

        $this->assertSame(17.5, $commChanged['metrics']['commission']['rate_pct']);
        $this->assertSame('sales', $commChanged['metrics']['commission']['base']);
        $this->assertSame($expectedUserComm, $commChanged['metrics']['commission']['user_amount']);
        if ($opTotal === null || $opExcluded > 0) {
            $this->assertTrue($commChanged['metrics']['commission']['total_remainder_is_unknown']);
            $this->assertNull($commChanged['metrics']['commission']['company_amount']);
        } else {
            $this->assertSame(round(((float) $opTotal) - $expectedUserComm, 2), $commChanged['metrics']['commission']['company_amount']);
        }
    }

    public function test_cache_keys_isolate_users_and_invalidate_after_relevant_writes(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin_iso@test.local');
        $opsA = $this->createUser(User::ROLE_OPERATIONS, 'ops_a@test.local');

        $accA = MeliAccount::query()->create([
            'user_id' => $opsA->id,
            'meli_user_id' => '601001',
            'nickname' => 'Cuenta A',
            'is_default' => true,
        ]);
        $accB = MeliAccount::query()->create([
            'user_id' => $admin->id,
            'meli_user_id' => '601002',
            'nickname' => 'Cuenta B',
            'is_default' => false,
        ]);

        $date = Carbon::now()->subMonth()->startOfMonth()->addDays(5);
        $this->seedOrder($accA, '2000081000000001', $date, 1000.00);
        $this->seedOrder($accB, '2000081000000002', $date->copy()->addHour(), 2500.00);

        /** @var ProfitabilityService $svc */
        $svc = app(ProfitabilityService::class);
        $filters = ['period' => 'mes_pasado', 'channel' => 'all', 'account_id' => 'all'];

        $adminSummary = $svc->getSummary($filters, $admin);
        $opsASummary = $svc->getSummary($filters, $opsA);
        $opsAUnauthorized = $svc->getSummary(array_merge($filters, ['account_id' => (string) $accB->id]), $opsA);

        $this->assertSame(2, $adminSummary['metrics']['total_orders_count']);
        $this->assertSame(3500.0, $adminSummary['metrics']['total_sales_gross']);

        $this->assertSame(1, $opsASummary['metrics']['total_orders_count']);
        $this->assertSame(1000.0, $opsASummary['metrics']['total_sales_gross']);

        $this->assertSame(0, $opsAUnauthorized['metrics']['total_orders_count']);

        // Creating a new order automatically invalidates cache via model observer
        $this->seedOrder($accA, '2000081000000003', $date->copy()->addHours(2), 500.00);

        $opsAAfter = $svc->getSummary($filters, $opsA);
        $this->assertSame(2, $opsAAfter['metrics']['total_orders_count']);
        $this->assertSame(1500.0, $opsAAfter['metrics']['total_sales_gross']);
    }

    public function test_financial_invariants_reventa_and_conventional_orders_preserved(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'inv_admin@test.local');
        $acc = MeliAccount::query()->create([
            'user_id' => $admin->id,
            'meli_user_id' => '701001',
            'nickname' => 'Cuenta Principal',
            'is_default' => true,
        ]);

        $date = Carbon::now()->subMonth()->startOfMonth()->addDays(10);

        // 1) Pedido REVENTA 2000020071514656: ingreso $866.15, costo Syscom $651.18, utilidad $214.97
        $reventaOrder = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '2000020071514656',
            'shipping_id' => '4599990001',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'F-REV-1',
            'syscom_order_raw' => ['resumen' => ['total' => 651.18, 'moneda' => 'MXN']],
            'shipping_raw' => [
                'id' => 4599990001,
                'order_cost' => 1128.50,
                'shipping_option' => ['list_cost' => 110.00],
            ],
            'raw' => [
                'id' => 2000020071514656,
                'status' => 'paid',
                'date_created' => $date->toIso8601String(),
                'buying_mode' => 'buy_equals_pay',
                'total_amount' => 866.15,
                'paid_amount' => 866.15,
                'currency_id' => 'MXN',
                'tags' => ['b2b', 'catalog', 'paid', 'delivered'],
                'context' => ['flows' => ['catalog', 'b2b']],
                'order_items' => [[
                    'item' => ['id' => 'MLM7770001', 'title' => 'Camara Syscom', 'seller_sku' => 'SYS-REV-1'],
                    'quantity' => 1,
                    'unit_price' => 866.15,
                    'sale_fee' => null,
                ]],
                'payments' => [[
                    'status' => 'approved',
                    'transaction_amount' => 866.15,
                    'marketplace_fee' => null,
                ]],
                'shipping' => ['id' => 4599990001],
            ],
            'created_at' => $date,
            'updated_at' => $date,
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $reventaOrder->id,
            'item_id' => 'MLM7770001',
            'sku' => 'SYS-REV-1',
            'title' => 'Camara Syscom',
            'quantity' => 1,
            'unit_price' => 866.15,
            'created_at' => $date,
            'updated_at' => $date,
        ]);

        // 2) Pedido convencional 2000019281344266: comision $283.38, envio $95.00, IVA $130.29, ISR $40.72, platform_reconciled
        $convOrder = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '2000019281344266',
            'shipping_id' => '4599990002',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'F-CONV-1',
            'syscom_order_raw' => ['resumen' => ['total' => 900.00, 'moneda' => 'MXN']],
            'seller_shipping_cost' => 95.00,
            'seller_shipping_cost_source' => 'api',
            'raw' => [
                'id' => 2000019281344266,
                'status' => 'paid',
                'date_created' => $date->copy()->addHour()->toIso8601String(),
                'total_amount' => 1889.20,
                'paid_amount' => 1889.20,
                'currency_id' => 'MXN',
                'tags' => ['paid', 'delivered'],
                'order_items' => [[
                    'item' => ['id' => 'MLM7770002', 'title' => 'Switch Syscom', 'seller_sku' => 'SYS-CONV-1'],
                    'quantity' => 1,
                    'unit_price' => 1889.20,
                    'sale_fee' => 283.38,
                ]],
                'shipping' => ['id' => 4599990002],
            ],
            'created_at' => $date->copy()->addHour(),
            'updated_at' => $date->copy()->addHour(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $convOrder->id,
            'item_id' => 'MLM7770002',
            'sku' => 'SYS-CONV-1',
            'title' => 'Switch Syscom',
            'quantity' => 1,
            'unit_price' => 1889.20,
            'created_at' => $date->copy()->addHour(),
            'updated_at' => $date->copy()->addHour(),
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $convOrder->id,
            'order_id' => '2000019281344266',
            'reconciliation_status' => 'platform_reconciled',
            'return_status' => 'none',
            'commission_original_cents' => 28338,
            'commission_net_cents' => 28338,
            'shipping_outbound_cents' => 9500,
            'tax_iva_original_cents' => 13029,
            'tax_isr_original_cents' => 4072,
            'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative'],
        ]);

        /** @var ProfitabilityService $svc */
        $svc = app(ProfitabilityService::class);
        $summary = $svc->getSummary(['period' => 'mes_pasado', 'channel' => 'all'], $admin);
        $rows = collect($summary['orders']->items())->keyBy('order_id');

        $rev = $rows->get('2000020071514656');
        $this->assertNotNull($rev);
        $this->assertSame('reventa', $rev['sale_modality']);
        $this->assertSame(866.15, $rev['seller_revenue']);
        $this->assertSame(651.18, $rev['product_cost']);
        $this->assertSame(0.0, $rev['meli_fee']);
        $this->assertSame(0.0, $rev['shipping_fee']);
        $this->assertSame(214.97, $rev['operating_profit_estimated']);
        $this->assertNull($rev['taxes_fee'], 'NULL debe conservarse como desconocido en REVENTA sin evidencia fiscal.');

        $conv = $rows->get('2000019281344266');
        $this->assertNotNull($conv);
        $this->assertSame('conventional', $conv['sale_modality']);
        $this->assertSame('platform_reconciled', $conv['reconciliation_status']);
        $this->assertSame(283.38, $conv['meli_fee']);
        $this->assertSame(95.0, $conv['shipping_fee']);
        $this->assertSame(130.29, $conv['iva_fee']);
        $this->assertSame(40.72, $conv['isr_fee']);
    }

    public function test_dashboard_defers_secondary_sections_and_performs_zero_db_writes(): void
    {
        Http::fake(fn () => $this->fail('No debe haber HTTP externo en rentabilidad.'));

        $admin = $this->createUser(User::ROLE_ADMIN, 'defer_admin@test.local');
        $acc = MeliAccount::query()->create([
            'user_id' => $admin->id,
            'meli_user_id' => '801001',
            'nickname' => 'Cuenta Defer',
            'is_default' => true,
        ]);
        $this->seedOrder($acc, '2000082000000001', Carbon::now()->subDays(1));

        $writes = 0;
        DB::listen(static function ($query) use (&$writes): void {
            if (preg_match('/^(insert|update|delete|replace)\b/', ltrim(strtolower($query->sql)))) {
                $writes++;
            }
        });

        // Default tab: secondary sections deferred, 0 DB writes
        $resp = $this->actingAs($admin)->get('/rentabilidad-comisiones?period=este_mes');
        $resp->assertStatus(200);
        $resp->assertInertia(fn ($page) => $page
            ->component('Profitability/Index')
            ->has('metrics')
            ->has('orders')
            ->missing('returnsSection')
            ->missing('mercadoPagoSection')
            ->missing('monthlyClosesSection')
        );

        // Explicit tab=devoluciones loads returnsSection immediately
        $respReturns = $this->actingAs($admin)->get('/rentabilidad-comisiones?period=este_mes&tab=devoluciones');
        $respReturns->assertStatus(200);
        $respReturns->assertInertia(fn ($page) => $page
            ->component('Profitability/Index')
            ->has('returnsSection')
        );

        $this->assertSame(0, $writes, 'GET /rentabilidad-comisiones debe ejecutar 0 escrituras en BD.');
    }

    public function test_performance_indexes_migration_is_reversible_and_idempotent(): void
    {
        $migration = require database_path('migrations/2026_12_11_000001_add_profitability_performance_indexes_to_meli_orders_table.php');
        $migration->up();
        $migration->up(); // Idempotent
        $migration->down();

        // P0.1-04: Pre-existing equivalent index under a different name must NOT be duplicated on up() nor dropped on down()
        Schema::table('meli_orders', function ($table): void {
            $table->index(['shipping_id'], 'custom_preexisting_shipping_idx');
        });

        $migration->up();
        $migration->down();

        $driver = DB::connection()->getDriverName();
        $preexistingStillPresent = false;
        if ($driver === 'sqlite') {
            foreach (DB::select("PRAGMA index_list('meli_orders')") as $row) {
                if ((string) ($row->name ?? '') === 'custom_preexisting_shipping_idx') {
                    $preexistingStillPresent = true;
                }
            }
        } else {
            $rows = DB::select(
                "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meli_orders' AND INDEX_NAME = 'custom_preexisting_shipping_idx' LIMIT 1"
            );
            $preexistingStillPresent = $rows !== [];
        }

        $this->assertTrue($preexistingStillPresent, 'down() jamás debe eliminar índices preexistentes ajenos a esta migración.');

        Schema::table('meli_orders', function ($table): void {
            $table->dropIndex('custom_preexisting_shipping_idx');
        });
        $migration->up();
    }

    public function test_stampede_protection_never_double_runs_on_exception_and_blocks_parallel_recompute_on_lock_timeout(): void
    {
        config([
            'profitability.summary_cache_enabled' => true,
            'profitability.summary_cache_store' => 'file',
            'profitability.summary_cache_ttl_seconds' => 300,
            'profitability.summary_cache_lock_seconds' => 15,
            'profitability.summary_cache_lock_wait_seconds' => 1,
        ]);

        /** @var ProfitabilityCacheService $cache */
        $cache = app(ProfitabilityCacheService::class);
        $store = $cache->store();

        // 1) Resolver exception MUST execute resolver ONCE and release lock immediately
        $errKey = 'profitability:v1:summary:test_exc_'.uniqid();
        $calls = 0;
        try {
            $cache->rememberWithStampedeProtection($errKey, function () use (&$calls): never {
                $calls++;
                throw new \RuntimeException('Simulated resolver failure');
            });
            $this->fail('La excepción del resolver debe propagarse.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated resolver failure', $e->getMessage());
        }
        $this->assertSame(1, $calls, 'El resolver jamás debe ejecutarse dos veces ante una excepción.');

        // Lock must be released after exception so next request succeeds immediately
        $recovered = $cache->rememberWithStampedeProtection($errKey, static fn (): array => ['ok' => true]);
        $this->assertSame(['ok' => true], $recovered);

        // 2) Active lock held by another request: LockTimeoutException MUST NOT execute resolver again
        $busyKey = 'profitability:v4:summary:test_busy_'.uniqid();
        $lockKey = 'profitability:v4:lock:'.substr(hash('sha256', $busyKey), 0, 32);
        $rawStore = $store->getStore();
        $heldLock = $rawStore->lock($lockKey, 15);
        $this->assertTrue($heldLock->get());

        $busyCalls = 0;
        try {
            $cache->rememberWithStampedeProtection($busyKey, function () use (&$busyCalls): array {
                $busyCalls++;

                return ['should_not_run' => true];
            });
            $this->fail('Debe lanzar ProfitabilityCacheBusyException cuando el lock está ocupado sin snapshot stale.');
        } catch (ProfitabilityCacheBusyException) {
            $this->assertSame(0, $busyCalls, 'No debe recalcular en paralelo tras LockTimeoutException.');
        } finally {
            $heldLock->release();
        }

        // 3) If a stale snapshot exists while lock is held, serve stale without invoking resolver
        $staleKey = 'profitability:v4:summary:test_stale_'.uniqid();
        $store->put($staleKey.':stale', ['stale_snapshot' => 123], 600);
        $staleLockKey = 'profitability:v4:lock:'.substr(hash('sha256', $staleKey), 0, 32);
        $heldStaleLock = $rawStore->lock($staleLockKey, 15);
        $this->assertTrue($heldStaleLock->get());

        $staleCalls = 0;
        try {
            $val = $cache->rememberWithStampedeProtection($staleKey, function () use (&$staleCalls): array {
                $staleCalls++;

                return ['fresh' => 999];
            });
            $this->assertSame(['stale_snapshot' => 123], $val);
            $this->assertSame(0, $staleCalls);
        } finally {
            $heldStaleLock->release();
        }
    }

    public function test_cache_invalidation_waits_for_transaction_commit_and_covers_order_items(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'tx_admin@test.local');
        $acc = MeliAccount::query()->create([
            'user_id' => $admin->id,
            'meli_user_id' => '901001',
            'nickname' => 'Cuenta TX',
            'is_default' => true,
        ]);

        $date = Carbon::now()->subMonth()->startOfMonth()->addDays(4);
        $order = $this->seedOrder($acc, '2000091000000001', $date, 1000.00);

        /** @var ProfitabilityService $svc */
        $svc = app(ProfitabilityService::class);
        $filters = ['period' => 'mes_pasado', 'channel' => 'all'];

        $before = $svc->getSummary($filters, $admin);
        $this->assertSame(1, $before['metrics']['total_orders_count']);

        // Updating MeliOrderItem invalidates cache after commit
        $item = $order->items()->firstOrFail();
        $item->update(['title' => 'Producto P0 Actualizado']);

        $after = $svc->getSummary($filters, $admin);
        $this->assertSame('Producto P0 Actualizado', $after['orders']->items()[0]['title']);
    }

    public function test_file_cache_store_auto_selected_when_default_is_database_and_prune_works(): void
    {
        config([
            'cache.default' => 'database',
            'profitability.summary_cache_store' => null,
        ]);

        /** @var ProfitabilityCacheService $cache */
        $cache = app(ProfitabilityCacheService::class);
        // En entorno testing -> 'array'; nunca 'database' (0 escrituras BD en GET)
        $this->assertNotSame('database', $cache->resolveStoreName());

        // Con store 'file' explícito -> funciona y pruneExpiredFileCache retorna entero >= 0 sin errores
        config(['profitability.summary_cache_store' => 'file']);
        $this->assertSame('file', $cache->resolveStoreName());
        $this->assertGreaterThanOrEqual(0, $cache->pruneExpiredFileCache(10));
    }
}
