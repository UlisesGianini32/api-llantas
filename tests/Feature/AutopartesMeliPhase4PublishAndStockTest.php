<?php

namespace Tests\Feature;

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
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\AutomotiveStockService;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliOrderService;
use App\Services\Autopartes\Meli\AutomotiveMeliReservationService;
use App\Services\Autopartes\Meli\ExternalImageSecurityService;
use App\Support\AutopartesConnectionGuard;
use App\Support\AutomotiveSourceSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutopartesMeliPhase4PublishAndStockTest extends TestCase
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

    private AutomotiveLocation $hmoLocation;

    private AutomotiveCatalogSheet $sheet;

    private User $publisher;

    private User $viewOnly;

    private MeliAccount $account1;

    private MeliAccount $foreignAccount;

    private AutomotivePart $ph5536;

    private AutomotivePart $ph5526;

    private AutomotivePart $r836;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpIsolatedDualDatabases();

        config()->set('autopartes.enabled', true);
        config()->set('autopartes.controllers_enabled', true);
        config()->set('autopartes.block_external_channels', false);
        config()->set('autopartes.meli.enabled', true);
        config()->set('autopartes.meli.media_manager_enabled', true);
        config()->set('autopartes.meli.media_external_fetch_enabled', true);
        config()->set('autopartes.meli.media_upload_enabled', true);
        config()->set('autopartes.meli.media_allowed_hosts', ['http2.mlstatic.com', 'cdn.fabricante-autorizado.com']);
        config()->set('autopartes.meli.publish_preview_enabled', true);
        config()->set('autopartes.meli.meli_writes_enabled', true);
        config()->set('autopartes.meli.publish_enabled', true);
        config()->set('autopartes.meli.bulk_publish_enabled', true);
        config()->set('autopartes.meli.stock_sync_enabled', true);
        config()->set('autopartes.meli.orders_processing_enabled', true);
        config()->set('services.meli.client_id', 'test-client-id');
        config()->set('services.meli.client_secret', 'test-client-secret');

        $this->hmo = AutomotiveBranch::where('code', 'HMO')->firstOrFail();
        $this->hmoLocation = AutomotiveLocation::where('code', 'HMO-REC-01')->firstOrFail();
        $this->obr = AutomotiveBranch::create(['code' => 'OBR', 'name' => 'OBREGON', 'is_active' => true]);

        $file = AutomotiveCatalogFile::create([
            'branch_id' => $this->hmo->id,
            'original_name' => 'pilotos_f4.xlsx',
            'disk' => 'local',
            'storage_path' => 'autopartes/pilotos_f4.xlsx',
            'sha256' => hash('sha256', 'pilotos_f4.xlsx'),
            'size_bytes' => 512,
        ]);

        $this->sheet = AutomotiveCatalogSheet::create([
            'file_id' => $file->id,
            'sheet_index' => 0,
            'name' => 'Hoja1',
            'header_row_number' => 1,
            'headers' => AutomotiveSourceSchema::HEADERS,
            'header_cells' => [],
            'data_row_count' => 3,
            'column_count' => 21,
        ]);

        $this->publisher = User::factory()->withoutTwoFactor()->create([
            'name' => 'Publicador HMO',
            'email' => 'pub-hmo@test.local',
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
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

        $this->viewOnly = User::factory()->withoutTwoFactor()->create([
            'name' => 'Solo Lectura F4',
            'email' => 'ro-f4@test.local',
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
        $this->grantCapabilities($this->viewOnly, $this->hmo, [BranchCatalogAccess::MELI_VIEW]);

        $foreignOwner = User::factory()->withoutTwoFactor()->create([
            'name' => 'Otra Cuenta',
            'email' => 'foreign-f4@test.local',
        ]);

        $this->account1 = MeliAccount::create([
            'user_id' => $this->publisher->id,
            'meli_user_id' => '7001001',
            'nickname' => 'HMO_OFICIAL',
            'access_token' => 'token-valid-1',
            'refresh_token' => 'refresh-token-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->foreignAccount = MeliAccount::create([
            'user_id' => $foreignOwner->id,
            'meli_user_id' => '9999000',
            'nickname' => 'CUENTA_AJENA',
            'access_token' => 'token-foreign',
            'expires_at' => now()->addHours(4),
        ]);

        // 3 productos piloto con existencias físicas reales (PH5536=62, PH5526=18, R-836=28)
        $this->ph5536 = $this->createPilotPart('PH5536', 'PH5536', 'OIL FILTER PH5536', 2);
        $this->ph5526 = $this->createPilotPart('PH5526', 'PH5526', 'OIL FILTER PH5526', 3);
        $this->r836 = $this->createPilotPart('R-836', 'R-836', 'ROCKER ARM R-836', 4);

        $this->setPhysicalStock($this->ph5536, 62);
        $this->setPhysicalStock($this->ph5526, 18);
        $this->setPhysicalStock($this->r836, 28);
    }

    protected function tearDown(): void
    {
        DB::disconnect('autopartes');
        DB::disconnect('sqlite');
        DB::purge('autopartes');
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_p0_01_p0_02_p1_01_p1_02_p1_04_p1_05_media_hardening_and_401_refresh(): void
    {
        // P0-01: Manipulación de candidate_id de otra sucursal/cuenta junto con archivo adjunto -> rechazado 404/403 antes de tocar archivo
        $otherBranchCandidate = AutomotiveMeliMediaCandidate::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->obr->id,
            'meli_account_scope' => $this->account1->id,
            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_MANUAL_URL,
            'review_status' => AutomotiveMeliMediaCandidate::STATUS_PENDING,
            'approval_status' => AutomotiveMeliMediaCandidate::APPROVAL_PENDING_REVIEW,
        ]);

        $validJpg = $this->generateJpegBytes(600, 600);
        config()->set('autopartes.meli.media_max_bytes', 262144); // 256KB

        Http::fake([
            'https://cdn.fabricante-autorizado.com/huge.jpg' => Http::response(str_repeat('A', 300000), 200, ['Content-Length' => '300000']),
            'https://api.mercadolibre.com/pictures/items/upload' => Http::sequence()
                ->push(['message' => 'invalid_token'], 401)
                ->push(['id' => 'MLM-PIC-REFRESHED', 'variations' => [['secure_url' => 'https://http2.mlstatic.com/refreshed.jpg']]], 200),
            'https://api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'token-refreshed-2',
                'refresh_token' => 'refresh-token-2',
                'expires_in' => 21600,
            ], 200),
        ]);

        $this->actingAs($this->publisher)
            ->post("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/fotos/cargar", [
                'meli_account_id' => $this->account1->id,
                'candidate_id' => $otherBranchCandidate->id,
                'file' => UploadedFile::fake()->createWithContent('hack.jpg', $validJpg),
            ], ['Accept' => 'application/json'])
            ->assertNotFound();

        Http::assertNothingSent();

        // P0-02: Representaciones alternativas de IP y DNS rebinding bloqueados
        /** @var ExternalImageSecurityService $guard */
        $guard = app(ExternalImageSecurityService::class);
        foreach (['https://0x7f000001/a.jpg', 'https://2130706433/a.jpg', 'https://[::ffff:127.0.0.1]/a.jpg'] as $altIp) {
            try {
                $guard->validateExternalUrl($altIp);
                $this->fail("Debió bloquear IP alternativa: {$altIp}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // P1-04: Descarga superior al límite Content-Length / streaming -> abortada
        try {
            $guard->fetchAndValidateImage('https://cdn.fabricante-autorizado.com/huge.jpg', static fn (): array => ['93.184.216.34']);
            $this->fail('Debió abortar descarga superior al límite permitido.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('límite máximo', implode(' ', $e->validator->errors()->all()));
        }

        // P1-05: Adaptador multipart con HTTP 401 -> refresh token -> 200; P1-01: clipboard_paste queda pending (no propiedad automática)

        $res = $this->actingAs($this->publisher)
            ->post("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/fotos/cargar", [
                'meli_account_id' => $this->account1->id,
                'source_type' => AutomotiveMeliMediaCandidate::SOURCE_CLIPBOARD_PASTE,
                'file' => UploadedFile::fake()->createWithContent('clip.jpg', $validJpg),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('candidate.picture_id', 'MLM-PIC-REFRESHED')
            ->assertJsonPath('candidate.authorization_status', AutomotiveMeliMediaCandidate::AUTH_PENDING)
            ->assertJsonPath('candidate.review_status', AutomotiveMeliMediaCandidate::STATUS_PENDING);

        $this->assertSame('token-refreshed-2', $this->account1->fresh()->access_token);

        // P1-02: Foto aprobada SIN picture_id NO hace publicable la ficha
        $noPicCandidate = AutomotiveMeliMediaCandidate::create([
            'automotive_part_id' => $this->ph5526->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'meli_account_scope' => $this->account1->id,
            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_MANUFACTURER_URL,
            'source_url' => 'https://cdn.fabricante-autorizado.com/ph5526.jpg',
            'authorization_status' => AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED,
            'review_status' => AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE,
            'approval_status' => AutomotiveMeliMediaCandidate::APPROVAL_APPROVED,
            'picture_id' => null,
        ]);
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5526->id}/fotos/{$noPicCandidate->id}/aprobar")
            ->assertOk();
        $draft5526 = AutomotiveMeliDraft::where('automotive_part_id', $this->ph5526->id)->firstOrFail();
        $this->assertSame(1, $draft5526->media_approved_count);
        $this->assertSame(0, $draft5526->media_usable_count);
        $this->assertSame(AutomotiveMeliDraft::MEDIA_PENDING, $draft5526->media_status);
    }

    public function test_single_publish_duplicate_prevention_timeout_reconciliation_partial_failure_and_pause(): void
    {
        $this->preparePublishablePart($this->ph5536, '289.00');
        $this->preparePublishablePart($this->ph5526, '310.00');
        $this->preparePublishablePart($this->r836, '450.00');

        Http::fake([
            'https://api.mercadolibre.com/items' => Http::sequence()
                ->push(['id' => 'MLM-ITEM-5536', 'status' => 'active', 'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-ITEM-5536'], 201)
                ->pushFailedConnection('cURL error 28: Timeout on POST /items')
                ->push(['id' => 'MLM-ITEM-R836', 'status' => 'active'], 201),
            'https://api.mercadolibre.com/items/MLM-ITEM-5536/description' => Http::response(['plain_text' => 'ok'], 201),
            'https://api.mercadolibre.com/items/MLM-ITEM-R836/description' => Http::response(['error' => 'desc_failed'], 500),
            'https://api.mercadolibre.com/items/MLM-ITEM-5536' => Http::response(['id' => 'MLM-ITEM-5536', 'status' => 'paused'], 200),
            'https://api.mercadolibre.com/users/7001001/items/search*' => Http::response(['results' => ['MLM-RECOVERED-5526']], 200),
            'https://api.mercadolibre.com/items/MLM-RECOVERED-5526' => Http::response(['id' => 'MLM-RECOVERED-5526', 'status' => 'active'], 200),
        ]);

        // 1. Vista previa sin escrituras (PH5536, cupo propuesto 2 -> POS queda con 60 sin modificar aún)
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/vista-previa", [
                'meli_account_id' => $this->account1->id,
                'quantity' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('preview.eligible', true)
            ->assertJsonPath('preview.stock.physical_stock', 62)
            ->assertJsonPath('preview.costs.status', 'pending_official_lookup');
        Http::assertNothingSent();

        // 2. Publicación individual simulada (PH5536, 2 unidades) + bloqueo de duplicado + pausa

        $pubRes = $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/publicar", [
                'meli_account_id' => $this->account1->id,
                'quantity' => 2,
                'idempotency_key' => 'idem-ph5536-1',
            ])
            ->assertOk()
            ->assertJsonPath('publication.local_status', AutomotiveMeliPublication::STATUS_PUBLISHED)
            ->assertJsonPath('publication.mlm_id', 'MLM-ITEM-5536');

        // Verificar cupo HMO: físico 62, cupo ML 2 -> disponible POS = 60
        /** @var AutomotiveStockService $stockSvc */
        $stockSvc = app(AutomotiveStockService::class);
        $this->assertSame(62, $stockSvc->branchPhysicalStock($this->ph5536, $this->hmo));
        $this->assertSame(2, $stockSvc->branchReservedStock($this->ph5536, $this->hmo));
        $this->assertSame(60, $stockSvc->branchAvailableStock($this->ph5536, $this->hmo));

        // Intento de publicación duplicada -> bloqueado 422
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/publicar", [
                'meli_account_id' => $this->account1->id,
                'quantity' => 2,
                'idempotency_key' => 'idem-ph5536-2',
            ])
            ->assertStatus(422);

        // Pausar publicación
        $pubId = (int) $pubRes->json('publication.id');
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/publicaciones/{$pubId}/pausar")
            ->assertOk()
            ->assertJsonPath('publication.local_status', AutomotiveMeliPublication::STATUS_PAUSED);

        // 3. Timeout en POST /items (PH5526) -> unknown_result -> reconciliación recupera MLM-RECOVERED-5526
        $timeoutRes = $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5526->id}/publicar", [
                'meli_account_id' => $this->account1->id,
                'quantity' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('publication.local_status', AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT);

        $timeoutPubId = (int) $timeoutRes->json('publication.id');
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/publicaciones/{$timeoutPubId}/reconciliar")
            ->assertOk()
            ->assertJsonPath('publication.local_status', AutomotiveMeliPublication::STATUS_PUBLISHED)
            ->assertJsonPath('publication.mlm_id', 'MLM-RECOVERED-5526');

        // 4. Fallo parcial en descripción (R-836) -> partially_published preservando MLM ID
        $this->actingAs($this->publisher)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->r836->id}/publicar", [
                'meli_account_id' => $this->account1->id,
                'quantity' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('publication.local_status', AutomotiveMeliPublication::STATUS_PARTIALLY_PUBLISHED)
            ->assertJsonPath('publication.mlm_id', 'MLM-ITEM-R836');
    }

    public function test_orders_quota_conversion_without_double_deduction_out_of_order_cancel_and_return_requires_physical_inspection(): void
    {
        $this->preparePublishablePart($this->ph5536, '289.00');

        // Crear publicación + asignar cupo ML = 2 (físico 62 -> reserved 2 -> POS disponible 60)
        $pub = AutomotiveMeliPublication::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'mlm_id' => 'MLM-ORD-TEST',
            'stable_sku' => 'HMO-PH5536',
            'published_price_mxn' => '289.00',
            'published_quantity' => 2,
            'allocated_quota' => 2,
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => 'idem-ord-1',
        ]);

        /** @var AutomotiveMeliReservationService $resSvc */
        $resSvc = app(AutomotiveMeliReservationService::class);
        $resSvc->allocateChannelQuota($this->hmo, $this->ph5536, $this->account1->id, 2, $this->publisher, $pub);

        /** @var AutomotiveStockService $stockSvc */
        $stockSvc = app(AutomotiveStockService::class);
        $this->assertSame(2, $stockSvc->branchReservedStock($this->ph5536, $this->hmo));
        $this->assertSame(60, $stockSvc->branchAvailableStock($this->ph5536, $this->hmo));

        /** @var AutomotiveMeliOrderService $orderSvc */
        $orderSvc = app(AutomotiveMeliOrderService::class);

        // 1. Pedido pagado (1 unidad) -> convierte cupo en compromiso SIN duplicar reserved_quantity (sigue en 2, NO 3!)
        $order1 = $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000111111',
            'mlm_id' => 'MLM-ORD-TEST',
            'quantity' => 1,
            'event' => 'paid',
        ]);
        $this->assertSame(AutomotiveMeliOrder::STATUS_RESERVED, $order1->order_status);
        $this->assertSame(2, $stockSvc->branchReservedStock($this->ph5536, $this->hmo)); // cero doble descuento

        // Pedido duplicado -> idempotente
        $order1Dup = $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000111111',
            'mlm_id' => 'MLM-ORD-TEST',
            'quantity' => 1,
            'event' => 'paid',
        ]);
        $this->assertSame($order1->id, $order1Dup->id);
        $this->assertSame(1, AutomotiveMeliChannelQuota::where('publication_id', $pub->id)->firstOrFail()->order_committed_quantity);

        // 2. Despacho físico -> físico baja 62->61, reserved baja 2->1, movimiento SALE registrado
        $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000111111',
            'mlm_id' => 'MLM-ORD-TEST',
            'quantity' => 1,
            'event' => 'dispatched',
            'physical_dispatch_confirmed' => true,
        ], $this->publisher);

        $this->assertSame(61, $stockSvc->branchPhysicalStock($this->ph5536, $this->hmo));
        $this->assertSame(1, $stockSvc->branchReservedStock($this->ph5536, $this->hmo));
        $this->assertSame(1, AutomotiveInventoryMovement::where('type', AutomotiveInventoryMovement::SALE)->count());

        // 3. Notificación de devolución SIN recepción física -> NO reintegra stock (sigue en 61)
        $retOrder = $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000111111',
            'mlm_id' => 'MLM-ORD-TEST',
            'quantity' => 1,
            'event' => 'return_notified',
        ]);
        $this->assertSame(AutomotiveMeliOrder::STATUS_RETURNED_PENDING_INSPECTION, $retOrder->order_status);
        $this->assertSame(61, $stockSvc->branchPhysicalStock($this->ph5536, $this->hmo));

        // Confirmación física + condición apta -> reintegra stock 61->62 con movimiento RETURN
        $restocked = $resSvc->confirmPhysicalReturnRestock($retOrder, true, true, $this->publisher);
        $this->assertSame(AutomotiveMeliOrder::STATUS_RETURNED_RESTOCKED, $restocked->order_status);
        $this->assertSame(62, $stockSvc->branchPhysicalStock($this->ph5536, $this->hmo));
        $this->assertSame(1, AutomotiveInventoryMovement::where('type', AutomotiveInventoryMovement::RETURN)->count());

        // 4. Evento fuera de orden: llega 'cancelled' ANTES de 'paid' -> luego llega 'paid' y es ignorado
        $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000222222',
            'mlm_id' => 'MLM-ORD-TEST',
            'quantity' => 1,
            'event' => 'cancelled',
        ]);
        $latePaid = $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000222222',
            'mlm_id' => 'MLM-ORD-TEST',
            'quantity' => 1,
            'event' => 'paid',
        ]);
        $this->assertSame(AutomotiveMeliOrder::STATUS_CANCELLED, $latePaid->order_status);
        $this->assertFalse($latePaid->reserved_from_quota);

        // 5. Pedido ajeno (de SYSCOM/llantas/belleza, MLM no vinculado en Autopartes) -> ignorado limpiamente (null)
        $ignored = $orderSvc->processOrderEvent([
            'meli_account_id' => $this->account1->id,
            'seller_id' => '7001001',
            'meli_order_id' => '20000999999',
            'mlm_id' => 'MLM-SYSCOM-OTHER',
            'quantity' => 1,
            'event' => 'paid',
        ]);
        $this->assertNull($ignored);
        $this->assertSame(0, DB::connection('sqlite')->table('inventory_products')->count());
    }

    public function test_bulk_publish_stock_sync_flags_permissions_and_dry_run_reconcile_command(): void
    {
        $this->preparePublishablePart($this->ph5536, '289.00');

        // Permisos: usuario solo lectura recibe 403 en todos los endpoints de Fase 4
        $this->actingAs($this->viewOnly)->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/vista-previa", ['meli_account_id' => $this->account1->id, 'quantity' => 1])->assertForbidden();
        $this->actingAs($this->viewOnly)->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/publicar", ['meli_account_id' => $this->account1->id, 'quantity' => 1])->assertForbidden();
        $this->actingAs($this->viewOnly)->postJson('/autopartes/HMO/mercado-libre/publicar-lote', ['meli_account_id' => $this->account1->id, 'confirmed' => true, 'items' => [['part_id' => $this->ph5536->id, 'quantity' => 1]]])->assertForbidden();

        // Publicación masiva sin confirmación explícita -> 422
        $this->actingAs($this->publisher)
            ->postJson('/autopartes/HMO/mercado-libre/publicar-lote', [
                'meli_account_id' => $this->account1->id,
                'confirmed' => false,
                'items' => [['part_id' => $this->ph5536->id, 'quantity' => 1]],
            ])
            ->assertStatus(422);

        // Publicación masiva simulada con confirmación explícita -> OK
        Http::fake([
            'https://api.mercadolibre.com/items' => Http::response(['id' => 'MLM-BULK-5536', 'status' => 'active'], 201),
            'https://api.mercadolibre.com/items/MLM-BULK-5536/description' => Http::response(['plain_text' => 'ok'], 201),
            'https://api.mercadolibre.com/items/MLM-BULK-5536' => Http::response(['id' => 'MLM-BULK-5536', 'status' => 'active'], 200),
        ]);

        $batchRes = $this->actingAs($this->publisher)
            ->postJson('/autopartes/HMO/mercado-libre/publicar-lote', [
                'meli_account_id' => $this->account1->id,
                'confirmed' => true,
                'items' => [['part_id' => $this->ph5536->id, 'quantity' => 2]],
            ])
            ->assertOk()
            ->assertJsonPath('batch.results.0.ok', true)
            ->assertJsonPath('batch.results.0.mlm_id', 'MLM-BULK-5536');

        // Sincronización de stock dry-run
        $pub = AutomotiveMeliPublication::where('mlm_id', 'MLM-BULK-5536')->firstOrFail();
        $this->actingAs($this->publisher)
            ->postJson('/autopartes/HMO/mercado-libre/stock/sincronizar', [
                'meli_account_id' => $this->account1->id,
                'publication_ids' => [$pub->id],
                'dry_run' => true,
            ])
            ->assertOk()
            ->assertJsonPath('results.0.dry_run', true)
            ->assertJsonPath('results.0.target_available_quantity', 2);

        // Feature flags deshabilitados -> 403 / 404
        config()->set('autopartes.meli.publish_enabled', false);
        $this->actingAs($this->publisher)->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/publicar", ['meli_account_id' => $this->account1->id, 'quantity' => 1])->assertForbidden();

        // Comando Artisan dry-run por defecto
        $this->artisan('autopartes:meli-reconcile', ['--branch' => 'HMO'])
            ->assertExitCode(0);
    }

    private function preparePublishablePart(AutomotivePart $part, string $channelPriceMxn): void
    {
        AutomotivePartBranchSetting::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $this->hmo->id,
            'primary_location_id' => $this->hmoLocation->id,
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

        AutomotiveMeliDraft::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->account1->id,
            'meli_account_scope' => $this->account1->id,
            'commercial_title' => 'Autoparte '.$part->code,
            'verified_brand' => 'MARCA_VERIFICADA',
            'commercial_mpn' => $part->manufacturer_part_number,
            'commercial_description' => 'Descripción técnica verificada de '.$part->code,
            'condition' => 'new',
            'condition_verified' => true,
            'condition_verified_by' => $this->publisher->id,
            'condition_verified_at' => now(),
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

    private function setPhysicalStock(AutomotivePart $part, int $physical): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $part->id,
            'automotive_location_id' => $this->hmoLocation->id,
            'physical_quantity' => $physical,
            'reserved_quantity' => 0,
        ]);
    }

    private function generateJpegBytes(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 240, 240, 240);
        imagefill($img, 0, 0, $bg);
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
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
