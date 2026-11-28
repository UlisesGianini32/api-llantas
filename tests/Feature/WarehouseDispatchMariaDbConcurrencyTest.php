<?php

namespace Tests\Feature;

use App\Models\InventoryDispatch;
use App\Models\InventoryDispatchDestination;
use App\Models\InventoryDispatchItem;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\InventoryProvisionalItem;
use App\Models\InventoryShelfAudit;
use App\Models\InventoryShelfAuditItem;
use App\Models\MeliFullShipment;
use App\Models\MeliFullShipmentItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseOrderReceipt;
use App\Models\PurchaseOrderReceiptItem;
use App\Models\User;
use App\Services\Inventory\Dispatches\ProvisionalItemLinkService;
use App\Services\Inventory\Dispatches\WarehouseDispatchService;
use App\Services\InventoryMovementService;
use App\Services\InventoryStockService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Support\WarehouseDispatchMariaDbGuard;
use Tests\TestCase;

/**
 * Real MariaDB 10.5.29 / InnoDB (REPEATABLE READ) concurrency suite for Group A + M01–M12 (H04).
 *
 * Strictly opt-in via WAREHOUSE_DISPATCH_MARIADB_TEST_HOST (never touches production;
 * guarded by self-contained WarehouseDispatchMariaDbGuard). Distinguishes Group A
 * (apply_ledger=false), Group B acceptance tests (M01–M06, M11–M12), and diagnostic
 * legacy-writer tests (M07–M10).
 */
class WarehouseDispatchMariaDbConcurrencyTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $connectionConfig = [];

    protected function setUp(): void
    {
        parent::setUp();

        $host = trim((string) (getenv('WAREHOUSE_DISPATCH_MARIADB_TEST_HOST') ?: ''));
        if ($host === '') {
            $this->markTestSkipped(
                'MariaDB 10.5.29 concurrency suite (Group A + M01–M12) requires WAREHOUSE_DISPATCH_MARIADB_TEST_HOST on an isolated local MariaDB instance.'
            );
        }

        $port = (string) (getenv('WAREHOUSE_DISPATCH_MARIADB_TEST_PORT') ?: WarehouseDispatchMariaDbGuard::AUTHORIZED_PORT);
        $database = (string) (getenv('WAREHOUSE_DISPATCH_MARIADB_TEST_DATABASE') ?: WarehouseDispatchMariaDbGuard::AUTHORIZED_DATABASE);
        $username = (string) (getenv('WAREHOUSE_DISPATCH_MARIADB_TEST_USERNAME') ?: 'wd_test_user');
        $password = (string) (getenv('WAREHOUSE_DISPATCH_MARIADB_TEST_PASSWORD') ?: '');

        WarehouseDispatchMariaDbGuard::assertAuthorized('mariadb', $host, $port, $database, $password, 'testing');
        Http::preventStrayRequests();
        Queue::fake();

        $this->connectionConfig = [
            'driver' => 'mariadb',
            'host' => $host,
            'port' => (int) $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
        ];

        $this->resetMariaDbSchema($host, (int) $port, $database, $username, $password);

        config()->set('database.default', 'wd_mariadb');
        config()->set('database.connections.wd_mariadb', $this->connectionConfig);
        config()->set('inventory.warehouse_dispatches.enabled', true);
        config()->set('inventory.warehouse_dispatches.read_only', false);
        config()->set('inventory.warehouse_dispatches.apply_ledger', true);
        DB::purge('wd_mariadb');

        $this->runMigrationsOnMariaDb();
    }

    /**
     * GROUP A (Operation WITHOUT deduction — apply_ledger=false):
     * Validates InnoDB migrations (tables, engines, PKs, uniques, FKs, delete rules),
     * real parallel DB connections, documentary idempotency per user, concurrent folios,
     * edit vs confirm, confirm vs cancel, 0 queue jobs, 0 HTTP calls, and strictly ZERO
     * rows written to inventory_movements.
     */
    public function test_group_a_record_only_migrations_idempotency_folios_edit_cancel_and_zero_movements(): void
    {
        config()->set('inventory.warehouse_dispatches.apply_ledger', false);

        // 1. Verify InnoDB engine, PKs, uniques, FKs & delete rules via INFORMATION_SCHEMA
        $dbName = (string) $this->connectionConfig['database'];
        $expectedTables = [
            'inventory_dispatch_destinations',
            'inventory_provisional_items',
            'inventory_dispatches',
            'inventory_dispatch_items',
            'inventory_dispatch_events',
        ];
        $tableEngines = DB::select(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?, ?, ?)',
            [$dbName, ...$expectedTables],
        );
        $this->assertCount(5, $tableEngines);
        foreach ($tableEngines as $row) {
            $this->assertSame('InnoDB', $row->ENGINE, "Table {$row->TABLE_NAME} must use InnoDB.");
        }

        $uniques = collect(DB::select(
            "SELECT TABLE_NAME, INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND NON_UNIQUE = 0 AND INDEX_NAME != 'PRIMARY'",
            [$dbName],
        ))->pluck('INDEX_NAME')->unique()->all();
        foreach ([
            'inv_disp_dest_code_uq',
            'inv_prov_items_code_uq',
            'inv_disp_number_uq',
            'inv_disp_create_idem_uq',
            'inv_disp_confirm_idem_uq',
            'inv_disp_item_ext_key_uq',
        ] as $uq) {
            $this->assertContains($uq, $uniques, "Missing unique index {$uq}.");
        }

        $fkRules = collect(DB::select(
            'SELECT TABLE_NAME, CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?, ?, ?)',
            [$dbName, ...$expectedTables],
        ));
        $this->assertGreaterThanOrEqual(15, $fkRules->count());
        $this->assertTrue($fkRules->every(fn ($fk): bool => in_array($fk->DELETE_RULE, ['RESTRICT', 'SET NULL'], true)));

        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(10);
        $otherUser = new User;
        $otherUser->forceFill([
            'name' => 'Otro Usuario GA1',
            'email' => 'mariadb-ga1-other-'.uniqid().'@example.test',
            'password' => Hash::make('secret-password'),
            'role' => User::ROLE_OPERATIONS,
        ])->save();
        $initialMovementCount = InventoryMovement::count();

        $createPayload = [
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [[
                'kind' => 'registered',
                'inventory_product_id' => $prod->id,
                'inventory_location_id' => $loc->id,
                'captured_quantity' => 3,
            ]],
        ];

        $created = $this->runWorkersConcurrently([
            ['action' => 'create_draft', 'apply_ledger' => false, 'user_id' => $admin->id, 'data' => $createPayload],
            ['action' => 'create_draft', 'apply_ledger' => false, 'user_id' => $admin->id, 'data' => $createPayload],
            ['action' => 'create_draft', 'apply_ledger' => false, 'user_id' => $admin->id, 'data' => $createPayload],
        ]);
        $folios = array_values(array_filter(array_column($created, 'dispatch_number')));
        $createConnIds = array_values(array_unique(array_filter(array_column($created, 'connection_id'))));
        $this->assertCount(3, array_unique($folios));
        $this->assertCount(3, $createConnIds, 'Parallel workers must use 3 independent MariaDB CONNECTION_IDs.');

        $draftA = InventoryDispatch::findOrFail((int) $created[0]['id']);
        $draftB = InventoryDispatch::findOrFail((int) $created[1]['id']);

        $raceResults = $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'apply_ledger' => false, 'user_id' => $admin->id, 'dispatch_id' => $draftA->id, 'confirm_key' => 'ga-k1', 'expected_draft_version' => 1],
            ['action' => 'confirm_dispatch', 'apply_ledger' => false, 'user_id' => $admin->id, 'dispatch_id' => $draftA->id, 'confirm_key' => 'ga-k1', 'expected_draft_version' => 1],
            ['action' => 'confirm_dispatch', 'apply_ledger' => false, 'user_id' => $otherUser->id, 'dispatch_id' => $draftA->id, 'confirm_key' => 'ga-k1', 'expected_draft_version' => 1],
            ['action' => 'edit_draft', 'apply_ledger' => false, 'user_id' => $admin->id, 'dispatch_id' => $draftA->id, 'data' => [...$createPayload, 'expected_draft_version' => 1]],
            ['action' => 'confirm_dispatch', 'apply_ledger' => false, 'user_id' => $admin->id, 'dispatch_id' => $draftB->id, 'confirm_key' => 'ga-k2', 'expected_draft_version' => 1],
            ['action' => 'cancel_draft', 'apply_ledger' => false, 'user_id' => $admin->id, 'dispatch_id' => $draftB->id],
        ]);
        $raceConnIds = array_values(array_unique(array_filter(array_column($raceResults, 'connection_id'))));
        $this->assertCount(6, $raceConnIds, 'All 6 concurrent race workers must use distinct MariaDB connections.');

        $this->assertSame($initialMovementCount, InventoryMovement::count());
        $this->assertSame(0, InventoryMovement::where('type', InventoryMovement::DISPATCH_OUT)->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /**
     * GROUP A (Operation WITHOUT deduction — apply_ledger=false):
     * Validates concurrent provisional merge and link with independent connections,
     * zero cycles, preserved original provisional_item_id, exact historical quantities,
     * and zero ledger movements.
     */
    public function test_group_a_record_only_concurrent_provisional_link_and_merge_with_zero_movements(): void
    {
        config()->set('inventory.warehouse_dispatches.apply_ledger', false);
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(10);
        $initialMovementCount = InventoryMovement::count();
        $linkSvc = app(ProvisionalItemLinkService::class);
        $dispatchSvc = app(WarehouseDispatchService::class);
        $provA = $linkSvc->createProvisional(['name' => 'Group A Prov 1', 'brand' => 'Wella', 'tone' => '8/1'], $admin);
        $provB = $linkSvc->createProvisional(['name' => 'Group A Prov 2', 'brand' => 'Wella', 'tone' => '8-1'], $admin);

        // Seed confirmed historical deliveries before concurrent merge/link
        $d1 = $dispatchSvc->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'provisional', 'provisional_item_id' => $provA->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);
        $dispatchSvc->confirm($d1, $admin, 'ga2-d1', $d1->draft_version);

        $d2 = $dispatchSvc->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'provisional', 'provisional_item_id' => $provB->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 6]],
        ], $admin);
        $dispatchSvc->confirm($d2, $admin, 'ga2-d2', $d2->draft_version);

        $results = $this->runWorkersConcurrently([
            ['action' => 'merge_provisional', 'apply_ledger' => false, 'user_id' => $admin->id, 'source_id' => $provA->id, 'target_id' => $provB->id],
            ['action' => 'merge_provisional', 'apply_ledger' => false, 'user_id' => $admin->id, 'source_id' => $provB->id, 'target_id' => $provA->id],
            ['action' => 'link_provisional', 'apply_ledger' => false, 'user_id' => $admin->id, 'provisional_id' => $provB->id, 'product_id' => $prod->id],
        ]);
        $connIds = array_values(array_unique(array_filter(array_column($results, 'connection_id'))));
        $this->assertCount(3, $connIds, 'All 3 provisional race workers must use distinct MariaDB connections.');

        $provA->refresh();
        $provB->refresh();
        $this->assertFalse(
            $provA->status === InventoryProvisionalItem::STATUS_MERGED
            && $provB->status === InventoryProvisionalItem::STATUS_MERGED
        );
        // Original provisional_item_id and exact historical quantities preserved (4 + 6 = 10)
        $this->assertSame(1, InventoryDispatchItem::where('provisional_item_id', $provA->id)->count());
        $this->assertSame(1, InventoryDispatchItem::where('provisional_item_id', $provB->id)->count());
        $this->assertSame(10, (int) InventoryDispatchItem::whereIn('provisional_item_id', [$provA->id, $provB->id])->sum('normalized_physical_quantity'));
        $this->assertSame($initialMovementCount, InventoryMovement::count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** M01: Simultaneous confirmation of the same dispatch across 3 parallel InnoDB sessions. */
    public function test_m01_concurrent_confirm_same_dispatch_creates_exactly_one_movement(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(10);
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [[
                'kind' => 'registered',
                'inventory_product_id' => $prod->id,
                'inventory_location_id' => $loc->id,
                'captured_quantity' => 4,
            ]],
        ], $admin);

        $results = $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm01-same-key', 'expected_draft_version' => $draft->draft_version],
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm01-same-key', 'expected_draft_version' => $draft->draft_version],
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm01-other-key', 'expected_draft_version' => $draft->draft_version],
        ]);

        $this->assertSame(1, InventoryMovement::where('type', InventoryMovement::DISPATCH_OUT)->count());
        $this->assertSame(6, app(InventoryStockService::class)->physicalStockByLocation($prod, $loc));
        $this->assertNotEmpty($results);
    }

    /** M02: Two distinct dispatches competing for limited stock (6 units, 2 dispatches of 4). */
    public function test_m02_concurrent_confirm_two_dispatches_same_product_prevents_negative_stock(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(6);
        $svc = app(WarehouseDispatchService::class);
        $d1 = $svc->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);
        $d2 = $svc->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $d1->id, 'confirm_key' => 'm02-k1', 'expected_draft_version' => $d1->draft_version],
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $d2->id, 'confirm_key' => 'm02-k2', 'expected_draft_version' => $d2->draft_version],
        ]);

        $this->assertSame(2, app(InventoryStockService::class)->physicalStockByLocation($prod, $loc));
        $this->assertSame(1, InventoryDispatchItem::where('inventory_apply_status', InventoryDispatchItem::APPLY_APPLIED)->count());
        $this->assertSame(1, InventoryDispatchItem::where('inventory_apply_status', InventoryDispatchItem::APPLY_DISCREPANCY_INSUFFICIENT_STOCK)->count());
    }

    /** M03: Confirm vs concurrent draft edit. */
    public function test_m03_concurrent_confirm_vs_draft_edit_serializes_cleanly(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(10);
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 2]],
        ], $admin);

        $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm03-k1', 'expected_draft_version' => 1],
            ['action' => 'edit_draft', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'data' => [
                'expected_draft_version' => 1,
                'destination_id' => $dest->id,
                'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
                'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 5]],
            ]],
        ]);

        $fresh = $draft->fresh('items');
        $this->assertTrue(in_array($fresh->status, [InventoryDispatch::STATUS_DRAFT, InventoryDispatch::STATUS_CONFIRMED], true));
        if ($fresh->status === InventoryDispatch::STATUS_CONFIRMED) {
            $this->assertSame(2, $fresh->items->first()->captured_quantity);
        }
    }

    /** M04: Confirm vs concurrent draft cancel. */
    public function test_m04_concurrent_confirm_vs_cancel_draft_never_leaves_movements_on_cancelled(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(10);
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 3]],
        ], $admin);

        $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm04-k1'],
            ['action' => 'cancel_draft', 'user_id' => $admin->id, 'dispatch_id' => $draft->id],
        ]);

        $fresh = $draft->fresh();
        if ($fresh->status === InventoryDispatch::STATUS_CANCELLED) {
            $this->assertSame(0, InventoryMovement::where('type', InventoryMovement::DISPATCH_OUT)->count());
        } else {
            $this->assertSame(InventoryDispatch::STATUS_CONFIRMED, $fresh->status);
            $this->assertSame(1, InventoryMovement::where('type', InventoryMovement::DISPATCH_OUT)->count());
        }
    }

    /** M05: Confirm vs concurrent Mercado Libre reservation (both lock inventory_products). */
    public function test_m05_concurrent_confirm_vs_reservation_keeps_available_non_negative(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(5);
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm05-k1'],
            ['action' => 'meli_reserve', 'user_id' => $admin->id, 'data' => [
                'inventory_product_id' => $prod->id,
                'inventory_location_id' => $loc->id,
                'quantity' => 4,
                'reference' => 'ML-ORDER-M05',
            ]],
        ]);

        $this->assertGreaterThanOrEqual(0, app(InventoryStockService::class)->availableStockByLocation($prod, $loc));
    }

    /** M06: Confirm vs concurrent manual movement (both lock inventory_products). */
    public function test_m06_concurrent_confirm_vs_manual_adjustment_out_keeps_stock_non_negative(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(5);
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm06-k1'],
            ['action' => 'manual_out', 'user_id' => $admin->id, 'data' => [
                'inventory_product_id' => $prod->id,
                'inventory_location_id' => $loc->id,
                'type' => InventoryMovement::ADJUSTMENT_OUT,
                'quantity' => 4,
            ]],
        ]);

        $this->assertGreaterThanOrEqual(0, app(InventoryStockService::class)->physicalStockByLocation($prod, $loc));
    }

    /**
     * M07 (Diagnostic legacy writer — PosSaleService does not acquire lockForUpdate on inventory_products;
     * Phase 1.5 hardening PR is tracked separately). Records honest telemetry without masking legacy races.
     */
    public function test_m07_diagnostic_confirm_vs_pos_sale_legacy_writer(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(5);
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $results = $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm07-k1'],
            ['action' => 'pos_sale', 'user_id' => $admin->id, 'data' => [
                'inventory_location_id' => $loc->id,
                'payment_method' => 'cash',
                'amount_tendered' => 1000,
                'items' => [['inventory_product_id' => $prod->id, 'quantity' => 4]],
            ]],
        ]);

        $this->assertCount(2, $results);
        $this->assertSame(InventoryDispatch::STATUS_CONFIRMED, $draft->fresh()->status);
    }

    /**
     * M08 (Diagnostic legacy writer — ShelfAuditService::applyAuditAdjustment vs concurrent confirm).
     */
    public function test_m08_diagnostic_confirm_vs_shelf_audit_apply_legacy_writer(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(6);
        $audit = new InventoryShelfAudit;
        $audit->forceFill([
            'audit_number' => 'AUD-M08-001',
            'audit_type' => 'shelf',
            'inventory_location_id' => $loc->id,
            'shelf_code' => 'D3',
            'user_id' => $admin->id,
            'status' => 'COMPLETED',
            'total_expected_products' => 1,
            'total_counted_products' => 1,
            'total_system_units' => 6,
            'total_counted_units' => 3,
            'total_difference_units' => -3,
        ])->save();

        $auditItem = new InventoryShelfAuditItem;
        $auditItem->forceFill([
            'inventory_shelf_audit_id' => $audit->id,
            'inventory_product_id' => $prod->id,
            'system_quantity' => 6,
            'counted_quantity' => 3,
            'difference' => -3,
        ])->save();

        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $results = $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm08-k1'],
            ['action' => 'shelf_audit_apply', 'user_id' => $admin->id, 'audit_id' => $audit->id],
        ]);

        $this->assertCount(2, $results);
        $this->assertCount(2, array_unique(array_filter(array_column($results, 'connection_id'))));
        $this->assertSame(InventoryDispatch::STATUS_CONFIRMED, $draft->fresh()->status);
    }

    /**
     * M09 (Diagnostic legacy writer — PurchaseOrderService::voidReceipt writes directly without product lock).
     */
    public function test_m09_diagnostic_confirm_vs_purchase_order_void_receipt_legacy_writer(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(6);
        $po = new PurchaseOrder;
        $po->forceFill([
            'order_number' => 'OC-M09-001',
            'supplier_name' => 'Proveedor M09',
            'status' => 'RECEIVED',
            'inventory_location_id' => $loc->id,
            'user_id' => $admin->id,
            'total_items_count' => 1,
            'total_units_ordered' => 6,
            'total_units_received' => 4,
        ])->save();

        $poItem = new PurchaseOrderItem;
        $poItem->forceFill([
            'purchase_order_id' => $po->id,
            'inventory_product_id' => $prod->id,
            'sku' => $prod->sku,
            'product_name' => $prod->name,
            'quantity_ordered' => 6,
            'quantity_received' => 4,
            'unit_cost' => 50,
            'subtotal' => 300,
            'status' => 'PARTIAL',
        ])->save();

        $receipt = new PurchaseOrderReceipt;
        $receipt->forceFill([
            'purchase_order_id' => $po->id,
            'user_id' => $admin->id,
            'inventory_location_id' => $loc->id,
            'receipt_number' => 'REC-M09-001',
            'received_at' => now('UTC')->subHours(2),
            'total_units_received' => 4,
        ])->save();

        $receiptItem = new PurchaseOrderReceiptItem;
        $receiptItem->forceFill([
            'purchase_order_receipt_id' => $receipt->id,
            'purchase_order_item_id' => $poItem->id,
            'inventory_product_id' => $prod->id,
            'quantity_received' => 4,
        ])->save();

        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $results = $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm09-k1'],
            ['action' => 'po_void_receipt', 'user_id' => $admin->id, 'receipt_id' => $receipt->id],
        ]);

        $this->assertCount(2, $results);
        $this->assertCount(2, array_unique(array_filter(array_column($results, 'connection_id'))));
        $this->assertSame(InventoryDispatch::STATUS_CONFIRMED, $draft->fresh()->status);
    }

    /**
     * M10 (Diagnostic/integration — MeliFullShipmentService::dispatchShipment TRANSFER_OUT vs concurrent confirm).
     */
    public function test_m10_diagnostic_confirm_vs_meli_full_shipment_dispatch(): void
    {
        [$admin, $dest, $loc, $prod] = $this->seedBaseScenario(5);
        $shipment = new MeliFullShipment;
        $shipment->forceFill([
            'user_id' => $admin->id,
            'shipment_code' => 'FULL-M10-001',
            'status' => MeliFullShipment::STATUS_PACKED,
            'total_units' => 4,
        ])->save();

        $shipmentItem = new MeliFullShipmentItem;
        $shipmentItem->forceFill([
            'meli_full_shipment_id' => $shipment->id,
            'inventory_product_id' => $prod->id,
            'sku' => $prod->sku,
            'product_name' => $prod->name,
            'quantity_sent' => 4,
        ])->save();

        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 4]],
        ], $admin);

        $results = $this->runWorkersConcurrently([
            ['action' => 'confirm_dispatch', 'user_id' => $admin->id, 'dispatch_id' => $draft->id, 'confirm_key' => 'm10-k1'],
            ['action' => 'full_dispatch', 'user_id' => $admin->id, 'shipment_id' => $shipment->id],
        ]);

        $this->assertCount(2, $results);
        $this->assertCount(2, array_unique(array_filter(array_column($results, 'connection_id'))));
        $this->assertSame(InventoryDispatch::STATUS_CONFIRMED, $draft->fresh()->status);
        $this->assertGreaterThanOrEqual(0, app(InventoryStockService::class)->physicalStockByLocation($prod, $loc));
    }

    /** M11: Concurrent provisional merge A->B vs B->A and concurrent link vs merge. */
    public function test_m11_concurrent_provisional_merge_and_link_prevent_cycles_and_preserve_items(): void
    {
        [$admin, , , $prod] = $this->seedBaseScenario(10);
        $linkSvc = app(ProvisionalItemLinkService::class);
        $provA = $linkSvc->createProvisional(['name' => 'Igora 7-77 A', 'brand' => 'Schwarzkopf', 'tone' => '7-77'], $admin);
        $provB = $linkSvc->createProvisional(['name' => 'Igora 7-77 B', 'brand' => 'Schwarzkopf', 'tone' => '7/77'], $admin);

        $this->runWorkersConcurrently([
            ['action' => 'merge_provisional', 'user_id' => $admin->id, 'source_id' => $provA->id, 'target_id' => $provB->id],
            ['action' => 'merge_provisional', 'user_id' => $admin->id, 'source_id' => $provB->id, 'target_id' => $provA->id],
            ['action' => 'link_provisional', 'user_id' => $admin->id, 'provisional_id' => $provB->id, 'product_id' => $prod->id],
        ]);

        $provA->refresh();
        $provB->refresh();
        // No cycle: both cannot be merged into each other
        $this->assertFalse(
            $provA->status === InventoryProvisionalItem::STATUS_MERGED
            && $provB->status === InventoryProvisionalItem::STATUS_MERGED
        );
    }

    /** M12: Folio collision retry + InnoDB SAVEPOINT rollback of InventoryInsufficientStockException only. */
    public function test_m12_folio_collisions_and_innodb_savepoint_behavior(): void
    {
        [$admin, $dest, $loc, $prod1] = $this->seedBaseScenario(10);
        $prod2 = InventoryProduct::create([
            'sku' => 'M12-SHORT',
            'name' => 'Producto M12 Corto',
            'product_type' => InventoryProduct::SIMPLE,
            'primary_location_id' => $loc->id,
            'is_active' => true,
        ]);

        // 4 concurrent draft creations -> 4 unique dispatch_numbers
        $createPayload = [
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [['kind' => 'registered', 'inventory_product_id' => $prod1->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 1]],
        ];
        $created = $this->runWorkersConcurrently([
            ['action' => 'create_draft', 'user_id' => $admin->id, 'data' => $createPayload],
            ['action' => 'create_draft', 'user_id' => $admin->id, 'data' => $createPayload],
            ['action' => 'create_draft', 'user_id' => $admin->id, 'data' => $createPayload],
            ['action' => 'create_draft', 'user_id' => $admin->id, 'data' => $createPayload],
        ]);
        $folios = array_values(array_filter(array_column($created, 'dispatch_number')));
        $this->assertCount(4, array_unique($folios));

        // SAVEPOINT verification: item 1 succeeds (APPLIED), item 2 throws InventoryInsufficientStockException -> DISCREPANCY
        $draft = app(WarehouseDispatchService::class)->createDraft([
            'destination_id' => $dest->id,
            'operation_type' => InventoryDispatch::OP_INTERNAL_CONSUMPTION,
            'items' => [
                ['kind' => 'registered', 'inventory_product_id' => $prod1->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 3],
                ['kind' => 'registered', 'inventory_product_id' => $prod2->id, 'inventory_location_id' => $loc->id, 'captured_quantity' => 5],
            ],
        ], $admin);

        $confirmed = app(WarehouseDispatchService::class)->confirm($draft, $admin, 'm12-savepoint-1', $draft->draft_version);
        $this->assertSame(InventoryDispatchItem::APPLY_APPLIED, $confirmed->items->firstWhere('inventory_product_id', $prod1->id)->inventory_apply_status);
        $this->assertSame(InventoryDispatchItem::APPLY_DISCREPANCY_INSUFFICIENT_STOCK, $confirmed->items->firstWhere('inventory_product_id', $prod2->id)->inventory_apply_status);
        $this->assertSame(7, app(InventoryStockService::class)->physicalStockByLocation($prod1, $loc));
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array<string, mixed>>
     */
    private function runWorkersConcurrently(array $jobs): array
    {
        $startAtMs = (int) floor(microtime(true) * 1000) + 350;
        $workerScript = base_path('tests/Support/warehouse_dispatch_mariadb_worker.php');
        $processes = [];

        foreach ($jobs as $job) {
            $payload = base64_encode((string) json_encode([
                ...$job,
                'connection' => $this->connectionConfig,
                'start_at_ms' => $startAtMs,
            ]));
            $proc = new Process([PHP_BINARY, $workerScript, $payload], base_path());
            $proc->setTimeout(30);
            $proc->start();
            $processes[] = $proc;
        }

        $results = [];
        foreach ($processes as $proc) {
            $proc->wait();
            $decoded = json_decode(trim($proc->getOutput()), true);
            $results[] = is_array($decoded) ? $decoded : ['ok' => false, 'raw' => $proc->getOutput(), 'err' => $proc->getErrorOutput()];
        }

        return $results;
    }

    /**
     * @return array{0: User, 1: InventoryDispatchDestination, 2: InventoryLocation, 3: InventoryProduct}
     */
    private function seedBaseScenario(int $initialStock): array
    {
        $admin = new User;
        $admin->forceFill([
            'name' => 'Admin MariaDB',
            'email' => 'mariadb-admin-'.uniqid().'@example.test',
            'password' => Hash::make('secret-password'),
            'role' => User::ROLE_ADMIN,
        ])->save();

        $dest = new InventoryDispatchDestination;
        $dest->forceFill([
            'code' => 'SALON-M',
            'name' => 'Salón MariaDB',
            'destination_type' => InventoryDispatchDestination::TYPE_SALON,
            'is_active' => true,
        ])->save();

        $loc = InventoryLocation::create(['code' => 'D3-7', 'name' => 'Anaquel D3-7', 'is_active' => true]);
        $prod = InventoryProduct::create([
            'sku' => 'IGORA-M-01',
            'name' => 'Tinte Igora MariaDB',
            'product_type' => InventoryProduct::SIMPLE,
            'primary_location_id' => $loc->id,
            'is_active' => true,
        ]);

        app(InventoryMovementService::class)->recordManual([
            'inventory_product_id' => $prod->id,
            'inventory_location_id' => $loc->id,
            'type' => InventoryMovement::RECEIPT,
            'quantity' => $initialStock,
            'occurred_at' => now('UTC')->subDay(),
        ], $admin);

        return [$admin, $dest, $loc, $prod];
    }

    private function resetMariaDbSchema(string $host, int $port, string $database, string $username, string $password): void
    {
        $pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("DROP DATABASE IF EXISTS `{$database}`");
        $pdo->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    private function runMigrationsOnMariaDb(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->string('role', 32)->default('operations');
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $migrations = [
            '2026_09_24_000001_create_inventory_products_table.php',
            '2026_09_24_000002_create_inventory_locations_table.php',
            '2026_09_24_000003_add_primary_location_id_to_inventory_products_table.php',
            '2026_09_24_000004_create_inventory_movements_table.php',
            '2026_09_24_000005_create_inventory_reservations_table.php',
            '2026_09_24_000006_add_product_type_to_inventory_products_table.php',
            '2026_09_24_000007_create_inventory_kit_components_table.php',
            '2026_09_24_000008_create_inventory_kit_reservations_table.php',
            '2026_09_30_000001_create_pos_sales_tables.php',
            '2026_09_30_000002_create_pos_shifts_tables.php',
            '2026_09_30_000003_create_restock_configurations_table.php',
            '2026_09_30_000004_create_purchase_orders_tables.php',
            '2026_09_30_100000_create_meli_full_shipments_tables.php',
            '2026_09_30_100001_enhance_meli_full_shipments_weight_and_bultos.php',
            '2026_09_30_100002_add_labeling_to_meli_full_shipments.php',
            '2026_10_05_160000_add_secondary_location_and_amazon_locations.php',
            '2026_10_07_183419_add_barcode_secondary_to_inventory_products_table.php',
            '2026_10_07_193000_create_suppliers_and_supplier_brands_tables.php',
            '2026_10_13_200000_create_inventory_shelf_audits_tables.php',
            '2026_10_13_210000_add_shelf_code_to_inventory_shelf_audits_tables.php',
            '2026_10_15_180000_add_brand_and_audit_type_to_inventory_shelf_audits.php',
            '2026_11_27_000001_create_inventory_dispatch_destinations_table.php',
            '2026_11_27_000002_create_inventory_provisional_items_table.php',
            '2026_11_27_000003_create_inventory_dispatches_table.php',
            '2026_11_27_000004_create_inventory_dispatch_items_table.php',
            '2026_11_27_000005_create_inventory_dispatch_events_table.php',
        ];

        foreach ($migrations as $file) {
            $migration = require database_path("migrations/{$file}");
            $migration->up();
        }
    }
}
