<?php

namespace Tests\Feature;

use App\Jobs\ProcessMeliOrderNotification;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveBranchCapability;
use App\Models\AutomotiveBranchMembership;
use App\Models\AutomotiveCatalogFile;
use App\Models\AutomotiveCatalogRow;
use App\Models\AutomotiveCatalogSheet;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveInventoryMovement;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliChannelQuota;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliOrderReturnReceipt;
use App\Models\AutomotiveMeliOrderSyncFailure;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotiveMeliQuotaLocation;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\AutomotiveStockService;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliOrderService;
use App\Services\Autopartes\Meli\AutomotiveMeliPublishService;
use App\Services\Autopartes\Meli\AutomotiveMeliReservationService;
use App\Services\Autopartes\Meli\AutomotiveMeliStockSyncService;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use App\Support\AutopartesConnectionGuard;
use App\Support\AutomotiveSourceSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AutopartesMeliPhase5StabilizationTest extends TestCase
{
    /** @var list<string> */
    private const CORE_ONLY_MIGRATIONS = [
        '0001_01_01_000000_create_users_table.php',
        '0001_01_01_000001_create_cache_table.php',
        '0001_01_01_000002_create_jobs_table.php',
        '2025_09_02_075243_add_two_factor_columns_to_users_table.php',
        '2026_02_27_231549_add_official_store_id_to_users_table.php',
        '2026_04_09_234121_create_meli_accounts_table.php',
        '2026_09_04_000001_add_role_to_users_table.php',
        '2026_09_18_000003_create_meli_account_user_accesses_table.php',
        '2026_09_24_000001_create_inventory_products_table.php',
    ];

    /** @var list<string> */
    private const AUTOPARTES_ONLY_MIGRATIONS = [
        '2026_11_11_000001_create_automotive_branches_and_permissions_tables.php',
        '2026_11_11_000002_create_automotive_catalog_and_source_tables.php',
        '2026_11_11_000003_create_automotive_inventory_ledger_tables.php',
        '2026_11_11_000004_create_automotive_receipts_and_adjustments_tables.php',
        '2026_11_11_000005_create_automotive_pos_tables.php',
        '2026_11_12_000006_create_automotive_queue_tables.php',
        '2026_12_08_000007_create_automotive_meli_drafts_table.php',
        '2026_12_09_000008_add_phase2_ai_and_commercial_validation_tables.php',
        '2026_12_09_000009_add_phase3_media_and_global_quota_tables.php',
        '2026_12_09_000010_add_phase4_publications_quotas_and_orders_tables.php',
        '2026_12_09_000011_add_phase5_location_reservations_and_order_items_tables.php',
        '2026_12_09_000012_add_phase5_1_return_receipts_and_order_recovery_tables.php',
    ];

    private AutomotiveBranch $hmo;

    private AutomotiveBranch $obr;

    private AutomotiveLocation $loc1;

    private AutomotiveLocation $loc2;

    private AutomotiveCatalogSheet $sheet;

    private User $publisher;

    private MeliAccount $account1;

    private MeliAccount $account2;

    private AutomotivePart $ph5536;

    private AutomotivePart $ph5526;

    private AutomotivePart $r836;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedDualDatabases();

        config()->set('autopartes.enabled', true);
        config()->set('autopartes.controllers_enabled', true);
        config()->set('autopartes.block_external_channels', false);
        config()->set('autopartes.meli.enabled', true);
        config()->set('autopartes.meli.panel_enabled', true);
        config()->set('autopartes.meli.meli_writes_enabled', true);
        config()->set('autopartes.meli.publish_preview_enabled', true);
        config()->set('autopartes.meli.publish_enabled', true);
        config()->set('autopartes.meli.orders_processing_enabled', true);
        config()->set('autopartes.meli.stock_sync_enabled', true);
        config()->set('autopartes.meli.stock_sync_allow_remote_increase', false);
        config()->set('autopartes.meli.active_quota_reduction_enabled', true);
        config()->set('autopartes.meli.reconciliation_window_minutes', 15);
        config()->set('autopartes.meli.reconciliation_max_attempts', 5);

        $this->hmo = AutomotiveBranch::query()->firstOrCreate(
            ['code' => 'HMO'],
            ['name' => 'Autopartes Hermosillo', 'is_active' => true]
        );
        $this->obr = AutomotiveBranch::query()->firstOrCreate(
            ['code' => 'OBR'],
            ['name' => 'Autopartes Obregón', 'is_active' => true]
        );

        $this->loc1 = AutomotiveLocation::query()->firstOrCreate(
            ['branch_id' => $this->hmo->id, 'code' => 'HMO-REC-01'],
            ['name' => 'Recepción 1', 'type' => 'reception', 'is_active' => true]
        );
        $this->loc2 = AutomotiveLocation::query()->firstOrCreate(
            ['branch_id' => $this->hmo->id, 'code' => 'HMO-ANA-02'],
            ['name' => 'Anaquel 2', 'type' => 'shelf', 'is_active' => true]
        );

        $file = AutomotiveCatalogFile::create([
            'branch_id' => $this->hmo->id,
            'original_name' => 'autopartes_hmo.xlsx',
            'disk' => 'local',
            'storage_path' => 'autopartes/autopartes_hmo.xlsx',
            'sha256' => hash('sha256', 'fase5-test'),
            'size_bytes' => 512,
        ]);
        $this->sheet = AutomotiveCatalogSheet::create([
            'file_id' => $file->id,
            'sheet_index' => 0,
            'name' => 'Catalog',
            'header_row_number' => 1,
            'headers' => AutomotiveSourceSchema::HEADERS,
            'header_cells' => [],
            'data_row_count' => 3,
            'column_count' => 21,
        ]);

        $this->publisher = User::factory()->withoutTwoFactor()->create(['role' => User::ROLE_BRANCH_RESTRICTED, 'name' => 'Operador HMO']);
        $this->grantCapabilities($this->publisher, $this->hmo, [
            BranchCatalogAccess::MELI_VIEW,
            BranchCatalogAccess::MELI_EDIT,
            BranchCatalogAccess::MELI_APPROVE,
            BranchCatalogAccess::MELI_MEDIA_VIEW,
            BranchCatalogAccess::MELI_MEDIA_MANAGE,
            BranchCatalogAccess::MELI_MEDIA_APPROVE,
            BranchCatalogAccess::MELI_MEDIA_UPLOAD,
            BranchCatalogAccess::MELI_PREVIEW,
            BranchCatalogAccess::MELI_VALIDATE,
            BranchCatalogAccess::MELI_PUBLISH,
            BranchCatalogAccess::MELI_PUBLISH_BULK,
            BranchCatalogAccess::MELI_PAUSE,
            BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE,
            BranchCatalogAccess::MELI_RECONCILE,
            BranchCatalogAccess::MELI_QUOTA_MANAGE,
        ]);

        $this->account1 = MeliAccount::create([
            'user_id' => $this->publisher->id,
            'meli_user_id' => '7001001',
            'nickname' => 'HMO_CUENTA_1',
            'access_token' => 'token-1',
            'refresh_token' => 'refresh-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);
        $this->account2 = MeliAccount::create([
            'user_id' => $this->publisher->id,
            'meli_user_id' => '7002002',
            'nickname' => 'HMO_CUENTA_2',
            'access_token' => 'token-2',
            'refresh_token' => 'refresh-2',
            'expires_at' => now()->addHours(4),
        ]);

        $this->ph5536 = $this->createPilotPart('PH5536', 'PH5536', 'OIL FILTER PH5536', 2);
        $this->ph5526 = $this->createPilotPart('PH5526', 'PH5526', 'OIL FILTER PH5526', 3);
        $this->r836 = $this->createPilotPart('R-836', 'R-836', 'ROCKER ARM R-836', 4);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        DB::disconnect('autopartes');
        DB::disconnect('sqlite');
        DB::purge('autopartes');
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_p0_01_location_level_reservation_traceability_never_touches_other_channels(): void
    {
        // Loc1 tiene 5 físicos y 3 ya reservados por POS/otro canal (solo 2 libres)
        // Loc2 tiene 4 físicos y 0 reservados (4 libres)
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 5,
            'reserved_quantity' => 3,
        ]);
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc2->id,
            'physical_quantity' => 4,
            'reserved_quantity' => 0,
        ]);

        $pub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'stable_sku' => 'HMO-PH5536',
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => 'idem-loc-1',
        ]);

        /** @var AutomotiveMeliReservationService $resSvc */
        $resSvc = app(AutomotiveMeliReservationService::class);
        $quota = $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 5, $this->publisher, $pub);

        // Debe tomar 4 de loc2 y 1 de loc1 (llevando loc1.reserved=4: 3 de POS + 1 de ML)
        $locRows = AutomotiveMeliQuotaLocation::where('quota_id', $quota->id)
            ->orderBy('automotive_location_id')
            ->get()
            ->keyBy('automotive_location_id');

        $this->assertSame(2, (int) $locRows[$this->loc1->id]->allocated_quantity);
        $this->assertSame(3, (int) $locRows[$this->loc2->id]->allocated_quantity);

        // Al liberar el cupo completo (5 -> 0), las 3 reservas previas de POS en loc1 permanecen INTACTAS
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 0, $this->publisher, $pub);

        $bal1 = AutomotiveInventoryBalance::where('automotive_location_id', $this->loc1->id)->firstOrFail();
        $bal2 = AutomotiveInventoryBalance::where('automotive_location_id', $this->loc2->id)->firstOrFail();
        $this->assertSame(3, (int) $bal1->reserved_quantity, 'Reservas de POS/otro canal nunca deben liberarse.');
        $this->assertSame(0, (int) $bal2->reserved_quantity);
    }

    public function test_p0_02_and_p0_03_dispatch_and_partial_return_guards(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 10,
            'reserved_quantity' => 0,
        ]);

        $pub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'mlm_id' => 'MLM-P002-1',
            'stable_sku' => 'HMO-PH5536',
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => 'idem-p002-1',
        ]);

        /** @var AutomotiveMeliReservationService $resSvc */
        $resSvc = app(AutomotiveMeliReservationService::class);
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 3, $this->publisher, $pub);

        /** @var AutomotiveMeliOrderService $orderSvc */
        $orderSvc = app(AutomotiveMeliOrderService::class);

        // 1. P0-02: Despacho SIN confirmación física explícita o SIN pago -> bloqueado
        $unpaidOrder = AutomotiveMeliOrder::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'publication_id' => $pub->id,
            'meli_order_id' => 'ORD-UNPAID',
            'mlm_id' => 'MLM-P002-1',
            'order_item_key' => 'MLM-P002-1:0',
            'quantity' => 1,
            'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
            'reserved_from_quota' => false,
        ]);

        try {
            $resSvc->dispatchOrderPhysicalOut($unpaidOrder, $this->publisher, true);
            $this->fail('Debió bloquear despacho de pedido sin pago ni reserva.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Pedido pagado por 3 unidades
        $paidOrder = $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => 'ORD-PAID-3',
            'mlm_id' => 'MLM-P002-1',
            'quantity' => 3,
            'event' => 'paid',
        ]);

        // Despacho remoto sin confirmación física ($physicalDispatchConfirmed=false) -> bloqueado
        try {
            $resSvc->dispatchOrderPhysicalOut($paidOrder, $this->publisher, false);
            $this->fail('Debió bloquear despacho sin confirmación física explícita.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // P0-03: Devolución ANTES de despachar físicamente -> bloqueada
        try {
            $resSvc->confirmPhysicalReturnRestock($paidOrder, true, true, $this->publisher, 1);
            $this->fail('Debió bloquear reingreso de pedido nunca despachado.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Despacho confirmado con operador -> descuenta 3 unidades físicas (10 -> 7)
        $dispatched = $resSvc->dispatchOrderPhysicalOut($paidOrder, $this->publisher, true);
        $this->assertSame(3, $dispatched->dispatched_quantity);
        $this->assertSame(7, app(AutomotiveStockService::class)->branchPhysicalStock($this->ph5536, $this->hmo));

        // P0-03: Devolución parcial de 2 unidades -> stock sube 7 -> 9
        $partial1 = $resSvc->confirmPhysicalReturnRestock($dispatched->fresh(), true, true, $this->publisher, 2, null, 'CASE-001');
        $this->assertSame(2, $partial1->returned_quantity);
        $this->assertSame(AutomotiveMeliOrder::STATUS_RETURNED_RESTOCKED, $partial1->order_status);
        $this->assertSame(9, app(AutomotiveStockService::class)->branchPhysicalStock($this->ph5536, $this->hmo));

        // Intento de devolver 2 más (total 4 > 3 despachadas) -> bloqueado
        try {
            $resSvc->confirmPhysicalReturnRestock($partial1->fresh(), true, true, $this->publisher, 2, null, 'CASE-002');
            $this->fail('Debió bloquear reingreso superior a lo despachado.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Devolver la última unidad restante (1) -> stock sube 9 -> 10 y cierra estado
        $partial2 = $resSvc->confirmPhysicalReturnRestock($partial1->fresh(), true, true, $this->publisher, 1, null, 'CASE-003');
        $this->assertSame(3, $partial2->returned_quantity);
        $this->assertSame(AutomotiveMeliOrder::STATUS_RETURNED_RESTOCKED, $partial2->order_status);
        $this->assertSame(10, app(AutomotiveStockService::class)->branchPhysicalStock($this->ph5536, $this->hmo));
    }

    public function test_p0_04_reconciliation_retains_quota_on_empty_search_inside_window(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5526->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 18,
            'reserved_quantity' => 0,
        ]);
        $this->preparePublishablePart($this->ph5526, '310.00');

        Http::fake([
            'https://api.mercadolibre.com/users/7001001/items/search*' => Http::response(['results' => []], 200),
        ]);

        // Crear publicación en unknown_result con cupo 2 y ventana vigente
        $pub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5526->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'stable_sku' => 'HMO-PH5526',
            'published_price_mxn' => '310.00',
            'published_quantity' => 2,
            'allocated_quota' => 2,
            'local_status' => AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT,
            'reconciliation_window_until' => now()->addMinutes(15),
            'idempotency_key' => 'idem-p004-empty',
        ]);
        app(AutomotiveMeliReservationService::class)
            ->allocateChannelQuota($this->hmo, $this->ph5526, $this->account1->id, 2, $this->publisher, $pub);

        /** @var AutomotiveMeliPublishService $pubSvc */
        $pubSvc = app(AutomotiveMeliPublishService::class);

        // Reconciliación con 0 resultados DENTRO de la ventana -> NO libera cupo, pasa a reconciliation_required
        $rec1 = $pubSvc->reconcilePublication($this->hmo, $pub, $this->account1, $this->publisher, false);
        $this->assertSame(AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED, $rec1->local_status);
        $this->assertSame(2, app(AutomotiveStockService::class)->branchReservedStock($this->ph5526, $this->hmo));

        // Cuando expira la ventana Y un humano confirma liberación explícita -> libera cupo de forma segura
        $rec1->update(['reconciliation_window_until' => now()->subMinute()]);
        $rec2 = $pubSvc->reconcilePublication($this->hmo, $rec1->fresh(), $this->account1, $this->publisher, true);
        $this->assertSame(AutomotiveMeliPublication::STATUS_ERROR, $rec2->local_status);
        $this->assertSame(0, app(AutomotiveStockService::class)->branchReservedStock($this->ph5526, $this->hmo));
    }

    public function test_p0_05_and_p1_01_real_webhook_job_processes_multi_item_hmo_order_and_isolates_syscom(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 62,
            'reserved_quantity' => 0,
        ]);
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5526->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 18,
            'reserved_quantity' => 0,
        ]);

        $pub1 = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'mlm_id' => 'MLM-HMO-5536',
            'stable_sku' => 'HMO-PH5536',
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => 'idem-wh-1',
        ]);
        $pub2 = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5526->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'mlm_id' => 'MLM-HMO-5526',
            'stable_sku' => 'HMO-PH5526',
            'published_price_mxn' => '310.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => 'idem-wh-2',
        ]);

        $resSvc = app(AutomotiveMeliReservationService::class);
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 2, $this->publisher, $pub1);
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5526, $this->account1->id, 2, $this->publisher, $pub2);

        Http::fake([
            'https://api.mercadolibre.com/orders/20000888001' => Http::response([
                'id' => 20000888001,
                'status' => 'paid',
                'pack_id' => 9001001,
                'order_items' => [
                    ['item' => ['id' => 'MLM-HMO-5536', 'variation_id' => null, 'seller_sku' => 'HMO-PH5536'], 'quantity' => 1],
                    ['item' => ['id' => 'MLM-HMO-5526', 'variation_id' => null, 'seller_sku' => 'HMO-PH5526'], 'quantity' => 2],
                ],
            ], 200),
            'https://api.mercadolibre.com/orders/20000999002' => Http::response([
                'id' => 20000999002,
                'status' => 'paid',
                'order_items' => [
                    ['item' => ['id' => 'MLM-SYSCOM-999999', 'seller_sku' => 'SYSCOM-12345'], 'quantity' => 3],
                ],
            ], 200),
        ]);

        $ordersMock = Mockery::mock(MeliOrderSyncService::class);
        $ordersMock->shouldReceive('makeApiUserForAccount')->twice()->andReturn($this->publisher);
        $ordersMock->shouldReceive('syncOrderById')->twice();

        $healthMock = Mockery::mock(MeliOrderSyncHealthStore::class);
        $healthMock->shouldReceive('recordWebhookEvent')->with('processed')->twice();

        // 1. Webhook real de orden con 2 partidas distintas de Autopartes HMO (P0-05 + P1-01)
        $jobHmo = new ProcessMeliOrderNotification([
            'resource' => '/orders/20000888001',
            'user_id' => '7001001',
            'topic' => 'orders_v2',
        ]);
        $jobHmo->handle($ordersMock, $healthMock);

        $hmoOrders = AutomotiveMeliOrder::where('meli_order_id', '20000888001')->orderBy('id')->get();
        $this->assertCount(2, $hmoOrders, 'Debe crear 2 partidas independientes para una orden multi-item.');
        $this->assertSame(1, $hmoOrders[0]->quantity);
        $this->assertSame(2, $hmoOrders[1]->quantity);
        $this->assertSame(1, AutomotiveMeliChannelQuota::where('publication_id', $pub1->id)->firstOrFail()->order_committed_quantity);
        $this->assertSame(2, AutomotiveMeliChannelQuota::where('publication_id', $pub2->id)->firstOrFail()->order_committed_quantity);

        // 2. Webhook real de orden SYSCOM/llantas/belleza -> procesada normalmente por core, ignorada en Autopartes
        $jobSyscom = new ProcessMeliOrderNotification([
            'resource' => '/orders/20000999002',
            'user_id' => '7001001',
            'topic' => 'orders_v2',
        ]);
        $jobSyscom->handle($ordersMock, $healthMock);

        $this->assertSame(0, AutomotiveMeliOrder::where('meli_order_id', '20000999002')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('inventory_products')->count());
    }

    public function test_p0_06_and_p0_07_publication_id_manipulation_and_safe_active_quota_reduction(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 10,
            'reserved_quantity' => 0,
        ]);

        // Publicación perteneciente a OTRA sucursal (OBR)
        $foreignBranchPub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->obr->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'stable_sku' => 'OBR-PH5536',
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => 'idem-obr-1',
        ]);

        /** @var AutomotiveMeliReservationService $resSvc */
        $resSvc = app(AutomotiveMeliReservationService::class);

        // P0-06: Manipulación de publication_id de otra sucursal -> rechazada dentro del servicio
        try {
            $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 1, $this->publisher, $foreignBranchPub);
            $this->fail('Debió rechazar publication_id de otra sucursal dentro del servicio.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertStringContainsString('sucursal', $e->getMessage());
        }

        // P0-07: Reducción de cupo en publicación ACTIVA bloqueada localmente; exige sincronizar con ML primero
        $activePub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'mlm_id' => 'MLM-ACTIVE-07',
            'stable_sku' => 'HMO-PH5536-A',
            'published_price_mxn' => '289.00',
            'published_quantity' => 3,
            'allocated_quota' => 3,
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => 'idem-active-07',
        ]);
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 3, $this->publisher, $activePub);

        // Intento de reducir localmente 3 -> 1 sin bajar primero en ML -> bloqueado
        try {
            $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 1, $this->publisher, $activePub);
            $this->fail('Debió bloquear reducción local directa de publicación activa.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertStringContainsString('published', $e->getMessage());
        }

        // Timeout remoto durante reduceActivePublicationQuotaSafely -> conserva reserva local intacta (sigue en 3)
        Http::fake([
            'https://api.mercadolibre.com/orders/search*' => Http::response(['results' => []], 200),
            'https://api.mercadolibre.com/items/MLM-ACTIVE-07' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Timeout on PUT /items')
                ->push(['id' => 'MLM-ACTIVE-07', 'available_quantity' => 1, 'status' => 'active'], 200),
        ]);

        try {
            $resSvc->reduceActivePublicationQuotaSafely($this->hmo, $this->ph5536, $activePub, $this->account1, 1, $this->publisher);
            $this->fail('Debió fallar y conservar reserva ante timeout remoto.');
        } catch (ValidationException|RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        $this->assertSame(3, app(AutomotiveStockService::class)->branchReservedStock($this->ph5536, $this->hmo));

        // Segundo intento exitoso: ML confirma available_quantity=1 -> libera localmente 3 -> 1
        $resSvc->reduceActivePublicationQuotaSafely($this->hmo, $this->ph5536, $activePub->fresh(), $this->account1, 1, $this->publisher);
        $this->assertSame(1, app(AutomotiveStockService::class)->branchReservedStock($this->ph5536, $this->hmo));
    }

    public function test_p1_02_p1_03_p1_04_p1_05_p1_06_condition_retry_stock_sync_costs_and_payload_hardening(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->r836->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 28,
            'reserved_quantity' => 0,
        ]);
        $draft = $this->preparePublishablePart($this->r836, '450.00', conditionVerified: false);

        /** @var AutomotiveMeliPublishService $pubSvc */
        $pubSvc = app(AutomotiveMeliPublishService::class);

        // P1-02: Sin condición verificada explícitamente -> preview bloqueado
        $previewUnverified = $pubSvc->buildPreview($this->hmo, $this->r836, $this->account1, 1, $this->publisher);
        $this->assertFalse($previewUnverified['eligible']);
        $this->assertTrue(
            collect($previewUnverified['blocking_reasons'])->contains(fn ($r) => str_contains($r, 'condición física'))
        );

        // Verificar condición + dimensiones + atributo SELLER_SKU previo en draft para comprobar no duplicación (P1-06)
        $draft->update([
            'condition' => 'new',
            'condition_verified' => true,
            'condition_verified_by' => $this->publisher->id,
            'condition_verified_at' => now(),
            'package_weight_grams' => 350,
            'package_length_cm' => 15.0,
            'package_width_cm' => 10.0,
            'package_height_cm' => 8.0,
            'attributes_json' => [
                ['id' => 'SELLER_SKU', 'value_name' => 'OLD-SKU'],
                ['id' => 'BRAND', 'value_name' => 'MARCA_VERIFICADA'],
            ],
        ]);

        $previewOk = $pubSvc->buildPreview($this->hmo, $this->r836, $this->account1, 1, $this->publisher);
        $this->assertTrue($previewOk['eligible']);
        // P1-05: Costos pendientes de consulta oficial (cero tasas fijas 13.5%/17.5%/$110)
        $this->assertSame('pending_official_lookup', $previewOk['costs']['status']);
        $this->assertNull($previewOk['costs']['commission_mxn']);
        $this->assertNull($previewOk['costs']['shipping_mxn']);
        // P1-06: Solo 1 atributo SELLER_SKU + atributos de dimensiones/peso presentes + validation_mode local
        $sellerSkuAttrs = array_filter($previewOk['payload']['attributes'], fn ($a) => ($a['id'] ?? null) === 'SELLER_SKU');
        $this->assertCount(1, $sellerSkuAttrs);
        $attrIds = array_column($previewOk['payload']['attributes'], 'id');
        $this->assertContains('PACKAGE_WEIGHT', $attrIds);
        $this->assertContains('PACKAGE_LENGTH', $attrIds);
        $this->assertSame('local_preview_only', $previewOk['validation_mode']);

        // P1-03: Registro previo en estado ERROR es reutilizado en reintento legítimo sin violar UNIQUE(sku)
        $failedPub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->r836->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'stable_sku' => $previewOk['stable_sku'],
            'published_price_mxn' => '450.00',
            'local_status' => AutomotiveMeliPublication::STATUS_ERROR,
            'last_error' => 'Error transitorio previo',
            'idempotency_key' => 'idem-old-err',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items' => Http::response(['id' => 'MLM-RETRY-OK', 'status' => 'active'], 201),
            'https://api.mercadolibre.com/items/MLM-RETRY-OK/description' => Http::response(['plain_text' => 'ok'], 201),
            'https://api.mercadolibre.com/items/MLM-RETRY-OK' => Http::response(['id' => 'MLM-RETRY-OK', 'available_quantity' => 1, 'status' => 'active'], 200),
        ]);

        $retriedPub = $pubSvc->publishSingle($this->hmo, $this->r836, $this->account1, 1, $this->publisher, 'idem-retry-2');
        $this->assertSame($failedPub->id, $retriedPub->id, 'Debe reutilizar el registro en error preservando historial.');
        $this->assertSame(AutomotiveMeliPublication::STATUS_PUBLISHED, $retriedPub->local_status);
        $this->assertSame('MLM-RETRY-OK', $retriedPub->mlm_id);
        $this->assertNotNull($retriedPub->approved_pictures_hash);

        // P1-04: Stock sync bloquea incrementos remotos automáticos cuando stock_sync_allow_remote_increase=false
        $retriedPub->update(['published_quantity' => 1, 'allocated_quota' => 2]);
        AutomotiveMeliChannelQuota::where('publication_id', $retriedPub->id)->update(['allocated_quantity' => 2]);

        /** @var AutomotiveMeliStockSyncService $syncSvc */
        $syncSvc = app(AutomotiveMeliStockSyncService::class);
        $dryBatch = $syncSvc->syncBatch($this->hmo, $this->account1, [$retriedPub->id], $this->publisher, true);
        $this->assertTrue($dryBatch[0]['increase_blocked'] ?? false);
        $this->assertSame(1, $dryBatch[0]['target_available_quantity'] ?? null);

        $liveBatch = $syncSvc->syncBatch($this->hmo, $this->account1, [$retriedPub->id], $this->publisher, false);
        $this->assertTrue($liveBatch[0]['ok'] ?? false);
        $this->assertSame(1, $liveBatch[0]['synced_quantity'] ?? null, 'Nunca debe incrementar remotamente a 2 con política conservadora.');
    }

    public function test_p0_05_p0_07_p0_08_p0_09_partial_return_idempotency_recovery_rbac_endpoints_and_safe_reduction(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 10,
            'reserved_quantity' => 0,
        ]);

        $pub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'mlm_id' => 'MLM-F51-OP',
            'stable_sku' => 'HMO-PH5536-F51',
            'published_price_mxn' => '289.00',
            'published_quantity' => 4,
            'allocated_quota' => 4,
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => 'idem-f51-op',
        ]);

        /** @var AutomotiveMeliReservationService $resSvc */
        $resSvc = app(AutomotiveMeliReservationService::class);
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 4, $this->publisher, $pub);

        // P0-07: Webhook HMO falla tras agotar reintentos HTTP -> persiste en automotive_meli_order_sync_failures
        Http::fake([
            'https://api.mercadolibre.com/orders/20000510001' => Http::sequence()
                ->push(['error' => 'upstream_503'], 503)
                ->push(['error' => 'upstream_503'], 503)
                ->push(['error' => 'upstream_503'], 503)
                ->push([
                    'id' => 20000510001,
                    'status' => 'paid',
                    'order_items' => [
                        ['id' => 'item-line-99', 'item' => ['id' => 'MLM-F51-OP', 'seller_sku' => 'HMO-PH5536-F51'], 'quantity' => 3],
                    ],
                ], 200),
            'https://api.mercadolibre.com/orders/search*' => Http::response([
                'results' => [['id' => 20000519999]],
            ], 200),
        ]);

        $ordersMock = Mockery::mock(MeliOrderSyncService::class);
        $ordersMock->shouldReceive('makeApiUserForAccount')->once()->andReturn($this->publisher);
        $ordersMock->shouldReceive('syncOrderById')->once();
        $healthMock = Mockery::mock(MeliOrderSyncHealthStore::class);
        $healthMock->shouldReceive('recordWebhookEvent')->with('processed')->once();
        $healthMock->shouldReceive('sanitize')->andReturnUsing(fn ($m) => (string) $m);

        (new ProcessMeliOrderNotification([
            'resource' => '/orders/20000510001',
            'user_id' => '7001001',
            'topic' => 'orders_v2',
        ]))->handle($ordersMock, $healthMock);

        $failure = AutomotiveMeliOrderSyncFailure::where('meli_order_id', '20000510001')->firstOrFail();
        $this->assertSame(AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY, $failure->status);
        $this->assertTrue($failure->has_unreserved_paid_alert);

        // P0-09: Con fallo pendiente de recuperación, la reducción de cupo se BLOQUEA y conserva reserva
        try {
            $resSvc->reduceActivePublicationQuotaSafely($this->hmo, $this->ph5536, $pub, $this->account1, 1, $this->publisher);
            $this->fail('Debió bloquear reducción mientras existe un fallo de sincronización pendiente.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('pendientes de recuperación', $e->getMessage());
        }

        // Comando dry-run reporta 1 fallo pendiente sin modificarlo
        $this->artisan('autopartes:meli-recover-orders')->assertExitCode(0);
        $this->assertSame(AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY, $failure->fresh()->status);

        // P0-07 + P0-08: Reintento manual por endpoint operativo autorizado
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/pedidos/recuperar/{$failure->id}")
            ->assertOk()
            ->assertJsonPath('result.ok', true)
            ->assertJsonPath('failure.status', AutomotiveMeliOrderSyncFailure::STATUS_RECOVERED);

        $order = AutomotiveMeliOrder::where('meli_order_id', '20000510001')->firstOrFail();
        $this->assertSame('MLM-F51-OP:id:item-line-99', $order->order_item_key);

        // P0-09: Aunque ya no haya fallos locales, si ML reporta venta remota no conciliada (20000519999), bloquea reducción
        try {
            $resSvc->reduceActivePublicationQuotaSafely($this->hmo, $this->ph5536, $pub->fresh(), $this->account1, 3, $this->publisher);
            $this->fail('Debió bloquear reducción ante venta remota no conciliada.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('20000519999', $e->getMessage());
        }

        // P0-08: Usuario SIN permiso recibe 403 en endpoint real de despacho
        $unauthorized = User::factory()->withoutTwoFactor()->create(['role' => User::ROLE_BRANCH_RESTRICTED, 'name' => 'Sin Permiso']);
        $this->grantCapabilities($unauthorized, $this->hmo, [BranchCatalogAccess::MELI_VIEW]);
        $this->actingAs($unauthorized)
            ->postJson("/autopartes/HMO/mercado-libre/pedidos/{$order->id}/despachar", [
                'physical_dispatch_confirmed' => true,
                'quantity' => 3,
            ])
            ->assertForbidden();

        // Operador autorizado despacha físicamente (10 -> 7)
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/pedidos/{$order->id}/despachar", [
                'physical_dispatch_confirmed' => true,
                'quantity' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('order.dispatched_quantity', 3);
        $this->assertSame(7, app(AutomotiveStockService::class)->branchPhysicalStock($this->ph5536, $this->hmo));

        // P0-05: Devolución parcial de 1 unidad con receipt_key='REC-A' (7 -> 8)
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/pedidos/{$order->id}/devolucion", [
                'physically_received' => true,
                'condition_ok' => true,
                'returned_quantity' => 1,
                'return_receipt_key' => 'REC-A',
                'return_case_id' => 'CASE-F51',
            ])
            ->assertOk()
            ->assertJsonPath('order.returned_quantity', 1);
        $this->assertSame(8, app(AutomotiveStockService::class)->branchPhysicalStock($this->ph5536, $this->hmo));

        // Reenvío exacto de 'REC-A' cuando aún faltan 2 unidades por devolver -> IDEMPOTENTE (sigue en 8, NO sube a 9!)
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/pedidos/{$order->id}/devolucion", [
                'physically_received' => true,
                'condition_ok' => true,
                'returned_quantity' => 1,
                'return_receipt_key' => 'REC-A',
                'return_case_id' => 'CASE-F51',
            ])
            ->assertOk()
            ->assertJsonPath('order.returned_quantity', 1);
        $this->assertSame(8, app(AutomotiveStockService::class)->branchPhysicalStock($this->ph5536, $this->hmo));
        $this->assertSame(1, AutomotiveMeliOrderReturnReceipt::where('order_id', $order->id)->count());

        // Nueva recepción legítima distinta 'REC-B' -> sube 8 -> 9
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/pedidos/{$order->id}/devolucion", [
                'physically_received' => true,
                'condition_ok' => true,
                'returned_quantity' => 1,
                'return_receipt_key' => 'REC-B',
                'return_case_id' => 'CASE-F51',
            ])
            ->assertOk()
            ->assertJsonPath('order.returned_quantity', 2);
        // 3.1: Preparación local funciona con block_external_channels=true + allow_local_prep_when_external_blocked=true,
        // mientras TODA escritura/consulta externa queda bloqueada
        config()->set('autopartes.block_external_channels', true);
        config()->set('autopartes.meli.allow_local_prep_when_external_blocked', true);
        config()->set('autopartes.meli.chatgpt_bridge_enabled', true);
        config()->set('autopartes.meli.media_manager_enabled', true);
        config()->set('autopartes.meli.publish_preview_enabled', true);

        $catalogSvc = app(\App\Services\Autopartes\Meli\AutomotiveMeliCatalogService::class);
        $flags = $catalogSvc->featureFlags();
        $this->assertTrue($flags['enabled']);
        $this->assertTrue($flags['chatgpt_bridge_enabled']);
        $this->assertTrue($flags['media_manager_enabled']);
        $this->assertTrue($flags['publish_preview_enabled']);
        $this->assertFalse($flags['external_channel_allowed']);
        $this->assertFalse($flags['ai_enabled']);
        $this->assertFalse($flags['media_external_fetch_enabled']);
        $this->assertFalse($flags['media_upload_enabled']);
        $this->assertFalse($flags['meli_writes_enabled']);
        $this->assertFalse($flags['publish_enabled']);
        $this->assertFalse($flags['stock_sync_enabled']);
        $this->assertFalse($flags['orders_processing_enabled']);
        $this->assertFalse($flags['active_quota_reduction_enabled']);
    }

    public function test_p1_01_and_p1_02_local_prep_and_chatgpt_bridge_work_with_zero_external_http(): void
    {
        // Configuración exacta del lanzamiento inicial local (Fase 6A)
        config()->set('autopartes.block_external_channels', true);
        config()->set('autopartes.meli.enabled', true);
        config()->set('autopartes.meli.allow_local_prep_when_external_blocked', true);
        config()->set('autopartes.meli.chatgpt_bridge_enabled', true);
        config()->set('autopartes.meli.media_manager_enabled', true);
        config()->set('autopartes.meli.publish_preview_enabled', true);
        config()->set('autopartes.meli.ai_enabled', false);
        config()->set('autopartes.meli.ai_kill_switch', true);
        config()->set('autopartes.meli.categories_enabled', false);
        config()->set('autopartes.meli.media_external_fetch_enabled', false);
        config()->set('autopartes.meli.media_upload_enabled', false);
        config()->set('autopartes.meli.meli_writes_enabled', false);
        config()->set('autopartes.meli.publish_enabled', false);
        config()->set('autopartes.meli.stock_sync_enabled', false);
        config()->set('autopartes.meli.orders_processing_enabled', false);

        // CERO solicitudes HTTP externas permitidas en todo este flujo
        Http::fake();
        Http::preventStrayRequests();

        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->loc1->id,
            'physical_quantity' => 62,
            'reserved_quantity' => 0,
        ]);

        // P1-01: Operador con permisos mínimos de preparación local (incluyendo MELI_AI_RUN, SIN publish/quota/approve)
        $localPrepUser = User::factory()->withoutTwoFactor()->create([
            'role' => User::ROLE_BRANCH_RESTRICTED,
            'name' => 'Operador Prep Local',
        ]);
        $this->grantCapabilities($localPrepUser, $this->hmo, [
            BranchCatalogAccess::MELI_VIEW,
            BranchCatalogAccess::MELI_EDIT,
            BranchCatalogAccess::MELI_AI_RUN,
            BranchCatalogAccess::MELI_MEDIA_VIEW,
            BranchCatalogAccess::MELI_MEDIA_MANAGE,
            BranchCatalogAccess::MELI_PREVIEW,
        ]);

        $localAccount = MeliAccount::create([
            'user_id' => $localPrepUser->id,
            'meli_user_id' => '7009999',
            'nickname' => 'HMO_PREP_LOCAL',
            'access_token' => 'token-local',
            'expires_at' => now()->addHours(4),
        ]);

        // 1. P1-01: Exportar e importar mediante ChatGPT Bridge funciona CON Groq deshabilitado y SIN HTTP
        $exportRes = $this->actingAs($localPrepUser)
            ->postJson('/autopartes/HMO/mercado-libre/chatgpt/exportar', [
                'part_ids' => [$this->ph5536->id],
                'meli_account_id' => $localAccount->id,
            ])
            ->assertOk();

        $batchToken = (string) $exportRes->json('export.batch_token');
        $this->assertNotEmpty($batchToken);

        $importPayload = [
            'contract_version' => '2.0',
            'batch_token' => $batchToken,
            'branch_code' => 'HMO',
            'items' => [[
                'automotive_part_id' => $this->ph5536->id,
                'code' => 'PH5536',
                'commercial_title' => 'Filtro de Aceite PH5536 Propuesto',
                'commercial_description' => 'Descripción técnica de investigación ChatGPT Plus',
                'candidate_brand' => 'MARCA_CANDIDATA',
                'needs_human_review' => true,
            ]],
        ];

        $this->actingAs($localPrepUser)
            ->postJson('/autopartes/HMO/mercado-libre/chatgpt/importar', [
                'meli_account_id' => $localAccount->id,
                'format' => 'json',
                'payload' => json_encode($importPayload),
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // 2. P1-02: Búsqueda de candidatos de fotografías omite GET externo a ML y devuelve enlaces asistidos
        $this->actingAs($localPrepUser)
            ->postJson('/autopartes/HMO/mercado-libre/fotos/buscar', [
                'part_ids' => [$this->ph5536->id],
                'meli_account_id' => $localAccount->id,
            ])
            ->assertOk()
            ->assertJsonPath('results.0.exact_matches', 0)
            ->assertJsonStructure(['results' => [['assisted_search_links']]]);

        // 3. Vista previa local funciona sin HTTP
        $this->actingAs($localPrepUser)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/vista-previa", [
                'meli_account_id' => $localAccount->id,
                'quantity' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('preview.validation_mode', 'local_preview_only');

        // 4. Endpoints externos (Groq, categorías ML, publicación, aprobación comercial sin permiso) siguen BLOQUEADOS
        $this->actingAs($localPrepUser)
            ->postJson('/autopartes/HMO/mercado-libre/ia/preparar', [
                'part_ids' => [$this->ph5536->id],
                'meli_account_id' => $localAccount->id,
            ])
            ->assertNotFound();

        $this->actingAs($localPrepUser)
            ->postJson('/autopartes/HMO/mercado-libre/categorias/predecir', [
                'part_ids' => [$this->ph5536->id],
                'meli_account_id' => $localAccount->id,
            ])
            ->assertNotFound();

        $this->actingAs($localPrepUser)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/aprobar", [
                'meli_account_id' => $localAccount->id,
            ])
            ->assertForbidden();

        // Comprobación final irrefutable: CERO solicitudes HTTP externas enviadas
        Http::assertNothingSent();
    }

    private function preparePublishablePart(AutomotivePart $part, string $channelPriceMxn, bool $conditionVerified = true): AutomotiveMeliDraft
    {
        AutomotivePartBranchSetting::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $this->hmo->id,
            'primary_location_id' => $this->loc1->id,
            'is_sellable' => true,
            'sale_price_mxn' => $channelPriceMxn,
            'price_status' => AutomotivePartBranchSetting::PRICE_STATUS_APPROVED,
            'sale_blocked' => false,
        ]);

        AutomotiveMeliMediaCandidate::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'meli_account_scope' => $this->account1->id,
            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE,
            'picture_id' => 'MLM-PIC-'.$part->code,
            'secure_url' => 'https://http2.mlstatic.com/'.$part->code.'.jpg',
            'authorization_status' => AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED,
            'review_status' => AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE,
            'approval_status' => AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED,
            'is_primary' => true,
        ]);

        return AutomotiveMeliDraft::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'meli_account_scope' => $this->account1->id,
            'commercial_title' => 'Autoparte '.$part->code,
            'verified_brand' => 'MARCA_VERIFICADA',
            'commercial_mpn' => $part->manufacturer_part_number,
            'commercial_description' => 'Descripción técnica verificada de '.$part->code,
            'condition' => 'new',
            'condition_verified' => $conditionVerified,
            'condition_verified_by' => $conditionVerified ? $this->publisher->id : null,
            'condition_verified_at' => $conditionVerified ? now() : null,
            'channel_price_mxn' => $channelPriceMxn,
            'channel_price_approved_by' => $this->publisher->id,
            'channel_price_approved_at' => now(),
            'meli_category_id' => 'MLM165702',
            'meli_category_name' => 'Filtros de Aceite',
            'category_validated_at' => now(),
            'attributes_consulted_at' => now(),
            'missing_attributes_json' => [],
            'media_count' => 1,
            'media_approved_count' => 1,
            'media_usable_count' => 1,
            'media_status' => AutomotiveMeliDraft::MEDIA_READY,
            'approved_by' => $this->publisher->id,
            'approved_at' => now(),
            'ai_needs_human_review' => false,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_READY,
            'approval_status' => AutomotiveMeliDraft::APPROVAL_PUBLISHABLE,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
        ]);
    }

    private function setUpIsolatedDualDatabases(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'url' => null,
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        config()->set('autopartes.database_connection', 'autopartes');
        config()->set('database.connections.autopartes', [
            'driver' => 'sqlite',
            'url' => null,
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge('sqlite');
        DB::purge('autopartes');

        foreach (self::CORE_ONLY_MIGRATIONS as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        if (! \Illuminate\Support\Facades\Schema::connection('sqlite')->hasColumn('users', 'meli_id')) {
            \Illuminate\Support\Facades\Schema::connection('sqlite')->table('users', function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->string('meli_id')->nullable();
                $table->text('access_token')->nullable();
                $table->text('refresh_token')->nullable();
                $table->timestamp('expires_at')->nullable();
            });
        }

        AutopartesConnectionGuard::assertSafeForSchemaChange('autopartes');
        foreach (self::AUTOPARTES_ONLY_MIGRATIONS as $file) {
            (require database_path('migrations/autopartes/'.$file))->up();
        }
    }

    /** @param list<string> $capabilities */
    private function grantCapabilities(User $user, AutomotiveBranch $branch, array $capabilities): void
    {
        $membership = AutomotiveBranchMembership::create([
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
        foreach ($capabilities as $cap) {
            AutomotiveBranchCapability::create([
                'branch_user_id' => $membership->id,
                'capability' => $cap,
            ]);
        }
    }

    private function createPilotPart(string $code, string $mpn, string $description, int $rowNumber): AutomotivePart
    {
        $values = [
            'Filters', 'Engine', $code, $mpn, 'PROV_A', $description,
            '999', '10.00', '100.00', 'Active', '2015', '2018',
            '2022', 'Universal', 'Documental Models', '4', '4',
            '5', '80', '0.8', '8.0',
        ];
        $cells = [];
        foreach ($values as $idx => $val) {
            $isNumeric = in_array($idx, [6, 7, 8, 10, 11, 12, 15, 16, 17, 18, 19, 20], true);
            $cells[] = [
                'column' => chr(65 + $idx),
                'present' => true,
                'type' => $isNumeric ? 'n' : 's',
                'value' => $val,
                'display' => $val,
            ];
        }

        $row = AutomotiveCatalogRow::create([
            'sheet_id' => $this->sheet->id,
            'row_number' => $rowNumber,
            'identity_key' => strtolower($code),
            'category' => 'Filters',
            'subcategory' => 'Engine',
            'item_number' => $code,
            'manufacturer_part_number' => $mpn,
            'vendor_name' => 'PROV_A',
            'description' => $description,
            'search_text' => mb_strtolower("{$code} {$mpn} {$description}"),
            'cells' => $cells,
        ]);

        return AutomotivePart::create([
            'code' => $code,
            'source_row_id' => $row->id,
            'identity_status' => AutomotivePart::STATUS_VERIFIED,
            'item_number' => $code,
            'manufacturer_part_number' => $mpn,
            'vendor_name' => 'PROV_A',
            'category' => 'Filters',
            'subcategory' => 'Engine',
            'description' => $description,
            'allow_receipt' => true,
            'is_active' => true,
        ]);
    }
}
