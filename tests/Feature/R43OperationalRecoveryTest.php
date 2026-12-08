<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PushMeliSharedStockGroupJob;
use App\Jobs\ReconcileInventoryMeliOrderReservationsJob;
use App\Jobs\SyncInventoryMeliStockLinkJob;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\InventoryReservation;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\InventoryMeliOrderReconciliationCoordinator;
use App\Services\InventoryMeliOrderReservationService;
use App\Services\InventoryStockService;
use App\Services\MeliOrderStoreService;
use App\Services\MeliSharedStockOrderService;
use App\Services\StockService;
use App\Services\SyscomApiService;
use App\Services\SyscomOrderFromMeliService;
use App\Support\SchedulerGlobalLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class R43OperationalRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        // Estado operativo R4.3: inventario automático suspendido
        config()->set('inventory.meli_order_reservations.automatic', false);
        config()->set('inventory.meli_order_reservations.automatic_after', null);

        // Protección SYSCOM
        config()->set('syscom.orders_from_meli.enabled', true);
        config()->set('syscom.orders_from_meli.use_sync_lock', false);
        config()->set('syscom.orders_from_meli.metodo_pago_id', '5');
        config()->set('syscom.orders_from_meli.uso_cfdi_id', 'G03');
        config()->set('syscom.orders_from_meli.sucursal_codigo', '26');
        config()->set('syscom.orders_from_meli.resolve_branch_code', false);
        config()->set('syscom.orders_from_meli.sync_after', '');
        config()->set('syscom.orders_from_meli.max_order_age_hours', 72);
        config()->set('syscom.orders_from_meli.require_meli_account', true);
        config()->set('syscom.orders_from_meli.allowed_meli_account_ids', []);

        $this->createTestSchema();
    }

    protected function tearDown(): void
    {
        foreach ([
            'inventory_meli_order_reconciliations',
            'inventory_channel_order_allocations',
            'meli_shared_stock_movements',
            'meli_shared_stock_members',
            'meli_shared_stock_groups',
            'meli_order_items',
            'meli_orders',
            'meli_publications',
            'products',
            'inventory_channel_stock_syncs',
            'inventory_channel_links',
            'inventory_kit_reservations',
            'inventory_kit_components',
            'inventory_reservations',
            'inventory_movements',
            'inventory_products',
            'inventory_locations',
            'llantas',
            'meli_accounts',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_order_reception_works_while_automatic_inventory_is_suspended_and_dispatches_no_reconciliation_jobs(): void
    {
        Bus::fake();

        $payload = [
            'id' => 2000019851365388,
            'status' => 'paid',
            'date_created' => now()->toIso8601String(),
            'last_updated' => now()->toIso8601String(),
            'order_items' => [
                [
                    'item' => [
                        'id' => 'MLM123456789',
                        'seller_sku' => 'SYSCOM-241827',
                    ],
                    'quantity' => 1,
                    'unit_price' => 1500.00,
                ],
            ],
        ];

        $order = app(MeliOrderStoreService::class)->storeFromOrderApiResponse($payload);

        $this->assertDatabaseHas('meli_orders', [
            'id' => $order->id,
            'order_id' => 2000019851365388,
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('meli_order_items', [
            'meli_order_id' => $order->id,
            'item_id' => 'MLM123456789',
            'sku' => 'SYSCOM-241827',
            'quantity' => 1,
        ]);

        Bus::assertNotDispatched(ReconcileInventoryMeliOrderReservationsJob::class);
        Bus::assertNotDispatched(SyncInventoryMeliStockLinkJob::class);

        // El sweeper/outbox tampoco debe encolar jobs mientras esté suspendido
        $coordinator = app(InventoryMeliOrderReconciliationCoordinator::class);
        $this->assertSame(['scanned' => 0, 'recovered' => 0, 'skipped' => 0], $coordinator->recoverUnconfirmedOutboxDispatches());
        $stuck = $coordinator->recoverStuckReconciliations();
        $this->assertSame(0, $stuck['scanned']);
        Bus::assertNotDispatched(ReconcileInventoryMeliOrderReservationsJob::class);
    }

    public function test_historical_reconciliation_job_does_not_mutate_inventory_or_dispatch_stock_sync_when_suspended(): void
    {
        Bus::fake();

        $order = MeliOrder::create([
            'meli_account_id' => 1,
            'order_id' => 2000019000000001,
            'status' => 'paid',
            'raw' => ['id' => 2000019000000001, 'date_created' => now()->toIso8601String()],
        ]);

        $reservationService = Mockery::mock(InventoryMeliOrderReservationService::class);
        $reservationService->shouldNotReceive('apply');

        // Simula job histórico pre-R3 (targetRevision = null)
        $historicalJob = new ReconcileInventoryMeliOrderReservationsJob($order->id, null);
        $historicalJob->handle($reservationService);

        Bus::assertNotDispatched(SyncInventoryMeliStockLinkJob::class);
        Bus::assertNotDispatched(ReconcileInventoryMeliOrderReservationsJob::class);
        $this->assertSame(0, InventoryMovement::count());
        $this->assertSame(0, InventoryReservation::count());
    }

    public function test_automatic_stock_deductions_and_shared_stock_reconciliation_are_blocked_when_suspended(): void
    {
        Bus::fake();

        $account = MeliAccount::create([
            'meli_user_id' => '999999',
            'nickname' => 'SECONDARY',
            'is_default' => false,
        ]);

        DB::table('products')->insert([
            'sku' => 'SKU-LOCAL-1',
            'stock' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $order = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => 2000019000000002,
            'status' => 'paid',
            'raw' => [
                'id' => 2000019000000002,
                'date_created' => now()->toIso8601String(),
                'order_items' => [
                    [
                        'item' => ['id' => 'MLM999', 'seller_sku' => 'SKU-LOCAL-1'],
                        'quantity' => 2,
                    ],
                ],
            ],
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM999',
            'sku' => 'SKU-LOCAL-1',
            'quantity' => 2,
        ]);

        app(StockService::class)->applyStockFromMeliOrderIfNeeded($order);
        app(MeliSharedStockOrderService::class)->reconcile($order);

        $order->refresh();
        $this->assertNull($order->stock_applied_at);
        $this->assertSame(10, (int) DB::table('products')->where('sku', 'SKU-LOCAL-1')->value('stock'));
        $this->assertSame(0, DB::table('meli_shared_stock_movements')->count());
        Bus::assertNotDispatched(PushMeliSharedStockGroupJob::class);
    }

    public function test_automatic_fulfillment_command_is_blocked_while_suspended_and_preserves_existing_reservations(): void
    {
        $location = InventoryLocation::create(['code' => 'LOC-1', 'name' => 'Almacén Principal', 'is_active' => true]);
        $product = InventoryProduct::create([
            'sku' => 'PROD-SUSP-1',
            'name' => 'Producto Test',
            'is_active' => true,
            'primary_location_id' => $location->id,
        ]);
        InventoryMovement::create([
            'inventory_product_id' => $product->id,
            'inventory_location_id' => $location->id,
            'type' => InventoryMovement::INITIAL,
            'quantity' => 10,
            'notes' => 'Stock inicial',
            'occurred_at' => now(),
        ]);

        $order = MeliOrder::create([
            'meli_account_id' => 1,
            'order_id' => 2000019000000003,
            'status' => 'paid',
            'shipping_status' => 'shipped',
            'raw' => ['id' => 2000019000000003, 'date_created' => now()->toIso8601String()],
        ]);

        $reservation = InventoryReservation::create([
            'inventory_product_id' => $product->id,
            'inventory_location_id' => $location->id,
            'quantity' => 2,
            'status' => InventoryReservation::ACTIVE,
            'source_type' => 'meli_order',
            'source_id' => $order->id,
        ]);

        $this->artisan('inventory:meli-fulfill-shipped')
            ->assertSuccessful()
            ->expectsOutputToContain('suspendido');

        // La reserva existente NO fue eliminada ni cumplida automáticamente
        $reservation->refresh();
        $this->assertSame(InventoryReservation::ACTIVE, $reservation->status);
        $this->assertSame(10, app(InventoryStockService::class)->physicalStock($product));
        $this->assertSame(1, InventoryMovement::count());
    }

    public function test_manual_warehouse_movements_continue_working_while_automatic_inventory_is_suspended(): void
    {
        $location = InventoryLocation::create(['code' => 'LOC-MAN', 'name' => 'Almacén Manual', 'is_active' => true]);
        $product = InventoryProduct::create([
            'sku' => 'PROD-MAN-1',
            'name' => 'Producto Manual',
            'is_active' => true,
            'primary_location_id' => $location->id,
        ]);

        InventoryMovement::create([
            'inventory_product_id' => $product->id,
            'inventory_location_id' => $location->id,
            'type' => InventoryMovement::ADJUSTMENT_IN,
            'quantity' => 15,
            'notes' => 'Entrada manual de inventario físico',
            'occurred_at' => now(),
        ]);
        InventoryMovement::create([
            'inventory_product_id' => $product->id,
            'inventory_location_id' => $location->id,
            'type' => InventoryMovement::ADJUSTMENT_OUT,
            'quantity' => -4,
            'notes' => 'Salida manual de almacén',
            'occurred_at' => now(),
        ]);

        $stock = app(InventoryStockService::class);
        $this->assertSame(11, $stock->physicalStock($product));
        $this->assertSame(11, $stock->availableStock($product));
    }

    public function test_syscom_order_generation_succeeds_with_mocks_while_inventory_is_suspended_and_prevents_duplicates(): void
    {
        $user = $this->createUserWithToken('seller@example.com');
        $account = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MRPOOLHMO',
            'is_default' => true,
        ]);

        $order = $this->createSyscomMeliOrder(
            accountId: $account->id,
            remoteOrderId: 2000019851365388,
            sku: 'SYSCOM-241827',
            dateCreated: now()->subHour()->toIso8601String(),
        );

        $this->mockSyscomToken();
        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => Http::response([
                'resumen' => [
                    'folio_pedido' => '576-8262787/26-API',
                    'forma_pago' => 'Tarjeta de crédito',
                    'codigo_pago' => '04',
                ],
            ], 200),
        ]);

        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful()
            ->expectsOutputToContain('576-8262787/26-API');

        $order->refresh();
        $this->assertSame('576-8262787/26-API', $order->syscom_order_folio);
        $this->assertNotNull($order->syscom_order_synced_at);
        $this->assertNull($order->syscom_order_error);

        // Segunda corrida NO debe duplicar llamada a SYSCOM
        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_syscom_protection_skips_old_orders_and_unassociated_or_disallowed_accounts(): void
    {
        $user = $this->createUserWithToken('seller2@example.com');
        $allowedAccount = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'CTA-1',
            'is_default' => true,
        ]);
        $otherAccount = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '999888777',
            'nickname' => 'CTA-2',
            'is_default' => false,
        ]);

        config()->set('syscom.orders_from_meli.sync_after', now()->subHours(12)->toIso8601String());
        config()->set('syscom.orders_from_meli.max_order_age_hours', 24);
        config()->set('syscom.orders_from_meli.allowed_meli_account_ids', [$allowedAccount->id]);

        // 1. Orden antigua (48h atrás) — NO debe enviarse
        $oldOrder = $this->createSyscomMeliOrder(
            accountId: $allowedAccount->id,
            remoteOrderId: 2000010000000001,
            sku: 'SYSCOM-111111',
            dateCreated: now()->subHours(48)->toIso8601String(),
        );

        // 2. Orden reciente pero sin cuenta asociada — NO debe enviarse
        $noAccountOrder = $this->createSyscomMeliOrder(
            accountId: null,
            remoteOrderId: 2000010000000002,
            sku: 'SYSCOM-222222',
            dateCreated: now()->subHour()->toIso8601String(),
        );

        // 3. Orden reciente de otra cuenta no autorizada — NO debe enviarse
        $otherAccountOrder = $this->createSyscomMeliOrder(
            accountId: $otherAccount->id,
            remoteOrderId: 2000010000000003,
            sku: 'SYSCOM-333333',
            dateCreated: now()->subHour()->toIso8601String(),
        );

        $this->mockSyscomToken();
        Http::fake();

        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 50])
            ->assertSuccessful();

        // También si se invoca directamente el servicio (ej. desde MeliOrderSyncService)
        $service = app(SyscomOrderFromMeliService::class);
        $service->syncIfEligible($user, $oldOrder);
        $service->syncIfEligible($user, $noAccountOrder);
        $service->syncIfEligible($user, $otherAccountOrder);

        Http::assertNothingSent();
        $this->assertNull($oldOrder->fresh()->syscom_order_synced_at);
        $this->assertNull($noAccountOrder->fresh()->syscom_order_synced_at);
        $this->assertNull($otherAccountOrder->fresh()->syscom_order_synced_at);
    }

    public function test_syscom_ambiguous_5xx_and_network_errors_are_not_retried_automatically(): void
    {
        $user = $this->createUserWithToken('seller3@example.com');
        $account = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MRPOOLHMO',
            'is_default' => true,
        ]);

        $order502 = $this->createSyscomMeliOrder(
            accountId: $account->id,
            remoteOrderId: 2000019999000502,
            sku: 'SYSCOM-502000',
            dateCreated: now()->subMinutes(20)->toIso8601String(),
        );

        $orderTimeout = $this->createSyscomMeliOrder(
            accountId: $account->id,
            remoteOrderId: 2000019999000504,
            sku: 'SYSCOM-504000',
            dateCreated: now()->subMinutes(10)->toIso8601String(),
        );

        $this->mockSyscomToken();
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            $attempts++;
            $ordenCompra = (string) ($request['orden_compra'] ?? '');
            if ($ordenCompra === 'ML-2000019999000502') {
                return Http::response('Bad Gateway', 502);
            }

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        // Primera corrida: marca ambas como AMBIGUOUS_MANUAL_VERIFY
        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful();

        $this->assertSame(2, $attempts);
        $this->assertStringStartsWith(
            SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX,
            (string) $order502->fresh()->syscom_order_error,
        );
        $this->assertStringStartsWith(
            SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX,
            (string) $orderTimeout->fresh()->syscom_order_error,
        );

        // Segunda corrida automática (tanto comando como servicio directo): CERO reintentos HTTP
        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful();
        $service = app(SyscomOrderFromMeliService::class);
        $service->syncIfEligible($user, $order502->fresh());
        $service->syncIfEligible($user, $orderTimeout->fresh());

        $this->assertSame(2, $attempts);
    }

    public function test_scheduler_operational_recovery_mode_keeps_only_essential_tasks_without_background_concurrency(): void
    {
        config()->set('services.meli.sync_orders_user_id', 4);
        config()->set('services.meli.photo_index_reconcile_enabled', true);
        config()->set('meli_price_manager.beauty_scheduled_prices.enabled', true);
        config()->set('meli_price_manager.beauty_scheduled_prices.promotional_prices_enabled', true);
        config()->set('meli_price_manager.beauty_scheduled_prices.scheduler_enabled', true);

        config()->set('scheduler.operational_recovery_mode', true);
        config()->set('scheduler.allow_background_processes', false);
        config()->set('scheduler.syscom_orders_max', 50);
        config()->set('scheduler.tasks', [
            'stock_sync' => false,
            'full_stock_sync' => false,
            'historical_orders_sync' => false,
            'syscom_stock_fast' => false,
            'price_manager_sync' => false,
            'beauty_scheduled_prices' => false,
            'photo_index_reconcile' => false,
        ]);

        // Re-evaluar routes/console.php sobre una instancia limpia de Schedule
        $freshSchedule = new Schedule($this->app);
        $this->app->instance(Schedule::class, $freshSchedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = $freshSchedule->events();
        $commands = array_map(static fn ($event): string => (string) $event->command, $events);
        $joined = implode("\n", $commands);

        // Tareas esenciales PRESENTES (preguntas, reclamos, etiquetas, pedidos recientes, tokens, SYSCOM, heartbeat)
        foreach ([
            'meli:refresh-token',
            'meli:sync-questions --pages=4',
            'meli:sync-claims --status=opened --days=0',
            'meli:sync-orders --all-accounts --today',
            'syscom:sync-orders-from-ml --max=50',
            'syscom:cancel-orders-from-ml --max=50',
            'ams:refresh-ready-to-print --max=150',
            'system:heartbeat',
        ] as $essential) {
            $this->assertStringContainsString($essential, $joined, "Falta tarea esencial: {$essential}");
        }

        // Tareas pesadas / escritoras de stock o precios / históricos AUSENTES
        foreach ([
            'meli:sync-stock',
            'meli:sync-full-stock',
            'meli:sync-orders --all-accounts --days=14',
            'meli:sync-orders --all-accounts --days=60',
            'syscom:sync-stock-fast',
            'meli-price-manager:sync-categories',
            'meli:beauty-scheduled-prices',
            'purchasing:sync-meli-photo-sku-index',
        ] as $excluded) {
            $this->assertStringNotContainsString($excluded, $joined, "No debe programarse en modo recuperación: {$excluded}");
        }

        // Sin solapamiento y sin procesos en segundo plano concurrentes
        foreach ($events as $event) {
            $this->assertTrue($event->withoutOverlapping, "Tarea sin withoutOverlapping: {$event->command}");
            $this->assertFalse($event->runInBackground, "Tarea en background durante modo recuperación: {$event->command}");
        }
    }

    public function test_syscom_response_with_only_orden_compra_is_treated_as_ambiguous_and_never_as_valid_folio(): void
    {
        $user = $this->createUserWithToken('seller4@example.com');
        $account = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MRPOOLHMO',
            'is_default' => true,
        ]);

        // Prueba directa del extractor
        $this->assertNull(SyscomOrderFromMeliService::extractFolioFromSyscomResponse([
            'orden_compra' => 'ML-2000019851365388',
            'status' => 'ok',
        ], 'ML-2000019851365388'));
        $this->assertNull(SyscomOrderFromMeliService::extractFolioFromSyscomResponse([
            'pedido' => 'ML-2000019851365388',
        ], 'ML-2000019851365388'));
        $this->assertSame(
            '576-8262787/26-API',
            SyscomOrderFromMeliService::extractFolioFromSyscomResponse([
                'orden_compra' => 'ML-2000019851365388',
                'resumen' => ['folio_pedido' => '576-8262787/26-API'],
            ], 'ML-2000019851365388')
        );

        // Flujo completo: HTTP 200 solo con orden_compra debe marcarse como ambiguo y no reintentarse
        $order = $this->createSyscomMeliOrder(
            accountId: $account->id,
            remoteOrderId: 2000019851365999,
            sku: 'SYSCOM-241827',
            dateCreated: now()->subMinutes(15)->toIso8601String(),
        );

        $this->mockSyscomToken();
        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => Http::response([
                'orden_compra' => 'ML-2000019851365999',
                'status' => 'ok',
            ], 200),
        ]);

        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful();

        $order->refresh();
        $this->assertNull($order->syscom_order_folio);
        $this->assertStringStartsWith(
            SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX,
            (string) $order->syscom_order_error,
        );

        // Segunda corrida no debe reintentar
        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_syscom_command_never_silently_falls_back_to_unrelated_user_when_account_lacks_user(): void
    {
        // Existe otro usuario con token en BD, pero la cuenta de la orden no tiene user_id vinculado
        $this->createUserWithToken('unrelated-user@example.com');

        $orphanAccount = MeliAccount::create([
            'user_id' => null,
            'meli_user_id' => '555444333',
            'nickname' => 'ORPHAN_ACCOUNT',
            'is_default' => false,
        ]);

        $order = $this->createSyscomMeliOrder(
            accountId: $orphanAccount->id,
            remoteOrderId: 2000019851365777,
            sku: 'SYSCOM-241827',
            dateCreated: now()->subMinutes(10)->toIso8601String(),
        );

        $this->mockSyscomToken();
        Http::fake();

        $this->artisan('syscom:sync-orders-from-ml', ['--max' => 10])
            ->assertSuccessful()
            ->expectsOutputToContain('sin usuario asociado');

        Http::assertNothingSent();
        $this->assertNull($order->fresh()->syscom_order_synced_at);
    }

    public function test_scheduler_global_lock_prevents_concurrent_different_heavy_tasks_and_allows_syscom_stock_fast_independently(): void
    {
        SchedulerGlobalLock::reset();

        // Dos tareas distintas no pueden ejecutarse simultáneamente mientras el lock global esté tomado
        $this->assertTrue(SchedulerGlobalLock::acquire('meli:sync-orders-today', 300));
        $this->assertFalse(SchedulerGlobalLock::acquire('meli:sync-questions', 300));
        $this->assertFalse(SchedulerGlobalLock::acquire('syscom:sync-orders-from-ml', 300));

        // Tras liberar la primera tarea, la siguiente sí puede adquirirse
        SchedulerGlobalLock::release('meli:sync-orders-today');
        $this->assertTrue(SchedulerGlobalLock::acquire('meli:sync-questions', 300));
        SchedulerGlobalLock::release('meli:sync-questions');

        // syscom:sync-stock-fast puede habilitarse independientemente mientras el inventario interno sigue suspendido
        config()->set('inventory.meli_order_reservations.automatic', false);
        config()->set('scheduler.operational_recovery_mode', true);
        config()->set('scheduler.global_serialization_lock', true);
        config()->set('scheduler.allow_background_processes', false);
        config()->set('scheduler.tasks', [
            'stock_sync' => false,
            'full_stock_sync' => false,
            'historical_orders_sync' => false,
            'syscom_stock_fast' => true,
            'price_manager_sync' => false,
            'beauty_scheduled_prices' => false,
            'photo_index_reconcile' => false,
        ]);

        $freshSchedule = new Schedule($this->app);
        $this->app->instance(Schedule::class, $freshSchedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $joined = implode("\n", array_map(static fn ($e): string => (string) $e->command, $freshSchedule->events()));
        $this->assertStringContainsString('syscom:sync-stock-fast', $joined);
        $this->assertStringNotContainsString('meli:sync-stock', $joined);
        $this->assertStringNotContainsString('meli:sync-full-stock', $joined);
    }

    private function createUserWithToken(string $email): User
    {
        return User::create([
            'name' => 'Operador Test',
            'email' => $email,
            'password' => bcrypt('secret-test-only'),
            'access_token' => 'fake-ml-token-for-unit-test',
        ]);
    }

    private function createSyscomMeliOrder(?int $accountId, int $remoteOrderId, string $sku, string $dateCreated): MeliOrder
    {
        $order = MeliOrder::create([
            'meli_account_id' => $accountId,
            'order_id' => $remoteOrderId,
            'status' => 'paid',
            'raw' => [
                'id' => $remoteOrderId,
                'status' => 'paid',
                'date_created' => $dateCreated,
            ],
        ]);

        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM' . substr((string) $remoteOrderId, -6),
            'sku' => $sku,
            'quantity' => 1,
            'unit_price' => 1200.00,
        ]);

        return $order->load('items');
    }

    private function mockSyscomToken(): void
    {
        $apiMock = Mockery::mock(SyscomApiService::class);
        $apiMock->shouldReceive('getAccessToken')->andReturn('fake-syscom-token');
        $this->app->instance(SyscomApiService::class, $apiMock);
    }

    private function createTestSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->text('access_token')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('meli_user_id');
            $table->string('nickname')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('llantas', fn (Blueprint $table) => $table->id());

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->integer('stock')->default(0);
            $table->timestamps();
        });

        Schema::create('meli_publications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('mlm')->nullable();
            $table->string('sku')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_09_24_000001_create_inventory_products_table.php',
            '2026_09_24_000002_create_inventory_locations_table.php',
            '2026_09_24_000003_add_primary_location_id_to_inventory_products_table.php',
            '2026_09_24_000004_create_inventory_movements_table.php',
            '2026_09_24_000005_create_inventory_reservations_table.php',
            '2026_09_24_000006_add_product_type_to_inventory_products_table.php',
            '2026_09_24_000007_create_inventory_kit_components_table.php',
            '2026_09_24_000008_create_inventory_kit_reservations_table.php',
            '2026_09_25_000001_create_inventory_channel_links_table.php',
            '2026_09_25_000002_add_stock_sync_enabled_to_inventory_channel_links.php',
            '2026_09_25_000003_create_inventory_channel_stock_syncs_table.php',
            '2026_09_26_000001_add_remote_user_product_id_to_inventory_channel_links.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }

        Schema::create('meli_orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('meli_account_id')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->string('topic')->nullable();
            $table->string('resource')->nullable();
            $table->string('status')->nullable();
            $table->string('shipping_status')->nullable();
            $table->json('shipping_raw')->nullable();
            $table->json('raw')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('stock_applied_at')->nullable();
            $table->string('syscom_order_folio')->nullable();
            $table->timestamp('syscom_order_synced_at')->nullable();
            $table->text('syscom_order_error')->nullable();
            $table->json('syscom_order_raw')->nullable();
            $table->timestamp('syscom_order_cancelled_at')->nullable();
            $table->text('syscom_order_cancel_error')->nullable();
            $table->json('syscom_order_cancel_raw')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meli_order_id')->constrained('meli_orders')->cascadeOnDelete();
            $table->string('item_id', 30);
            $table->string('variation_id')->nullable();
            $table->string('remote_line_key')->nullable();
            $table->string('sku')->nullable();
            $table->integer('quantity')->default(0);
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('meli_shared_stock_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        Schema::create('meli_shared_stock_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('meli_account_id');
            $table->string('item_id');
            $table->timestamps();
        });
        Schema::create('meli_shared_stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('meli_account_id');
            $table->string('order_id');
            $table->string('type');
            $table->timestamps();
        });

        (require database_path('migrations/2026_09_27_000001_add_order_reservation_identity.php'))->up();
        (require database_path('migrations/2026_11_25_000001_create_inventory_meli_order_reconciliations_table.php'))->up();
    }
}
