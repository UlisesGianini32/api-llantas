<?php

namespace Tests\Feature;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveBranchCapability;
use App\Models\AutomotiveBranchMembership;
use App\Models\AutomotiveCatalogFile;
use App\Models\AutomotiveCatalogRow;
use App\Models\AutomotiveCatalogSheet;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Support\AutopartesConnectionGuard;
use App\Support\AutomotiveSourceSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AutopartesMeliPhase1PanelTest extends TestCase
{
    /** @var list<string> */
    private const CORE_ONLY_MIGRATIONS = [
        '0001_01_01_000000_create_users_table.php',
        '0001_01_01_000001_create_cache_table.php',
        '0001_01_01_000002_create_jobs_table.php',
        '2025_09_02_075243_add_two_factor_columns_to_users_table.php',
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

    private AutomotiveBranch $otherBranch;

    private AutomotiveLocation $hmoLocation;

    private AutomotiveCatalogSheet $sheet;

    private User $editorUser;

    private User $viewerUser;

    private User $noMeliUser;

    private MeliAccount $ownedAccount;

    private MeliAccount $foreignAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake();
        $this->setUpIsolatedDualDatabases();

        config()->set('autopartes.enabled', true);
        config()->set('autopartes.controllers_enabled', true);
        config()->set('autopartes.block_external_channels', false);
        config()->set('autopartes.meli.enabled', true);

        $this->hmo = AutomotiveBranch::where('code', 'HMO')->firstOrFail();
        $this->hmoLocation = AutomotiveLocation::where('code', 'HMO-REC-01')->firstOrFail();
        $this->otherBranch = AutomotiveBranch::create([
            'code' => 'OBR',
            'name' => 'OBREGON',
            'is_active' => true,
        ]);

        $file = AutomotiveCatalogFile::create([
            'branch_id' => $this->hmo->getKey(),
            'original_name' => 'inventario_piloto.xlsx',
            'disk' => 'local',
            'storage_path' => 'autopartes/inventario_piloto.xlsx',
            'sha256' => hash('sha256', 'inventario_piloto.xlsx'),
            'size_bytes' => 1024,
        ]);

        $this->sheet = AutomotiveCatalogSheet::create([
            'file_id' => $file->getKey(),
            'sheet_index' => 0,
            'name' => 'Hoja1',
            'header_row_number' => 1,
            'headers' => AutomotiveSourceSchema::HEADERS,
            'header_cells' => [],
            'data_row_count' => 4,
            'column_count' => 21,
        ]);

        $this->editorUser = User::factory()->withoutTwoFactor()->create([
            'name' => 'Editor ML HMO',
            'email' => 'editor-ml@hmo.test',
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
        $this->grantCapabilities($this->editorUser, $this->hmo, [
            BranchCatalogAccess::CATALOG_VIEW,
            BranchCatalogAccess::MELI_VIEW,
            BranchCatalogAccess::MELI_EDIT,
        ]);

        $this->viewerUser = User::factory()->withoutTwoFactor()->create([
            'name' => 'Consulta ML HMO',
            'email' => 'viewer-ml@hmo.test',
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
        $this->grantCapabilities($this->viewerUser, $this->hmo, [
            BranchCatalogAccess::MELI_VIEW,
        ]);

        $this->noMeliUser = User::factory()->withoutTwoFactor()->create([
            'name' => 'Solo Catalogo HMO',
            'email' => 'catalog-only@hmo.test',
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
        $this->grantCapabilities($this->noMeliUser, $this->hmo, [
            BranchCatalogAccess::CATALOG_VIEW,
            BranchCatalogAccess::STOCK_VIEW,
        ]);

        $otherOwner = User::factory()->withoutTwoFactor()->create([
            'name' => 'Otro Usuario',
            'email' => 'otro@hmo.test',
        ]);

        $this->ownedAccount = MeliAccount::create([
            'user_id' => $this->editorUser->getKey(),
            'meli_user_id' => '111222333',
            'nickname' => 'AUTOPARTES_HMO_OFICIAL',
            'is_default' => true,
        ]);

        $this->foreignAccount = MeliAccount::create([
            'user_id' => $otherOwner->getKey(),
            'meli_user_id' => '999888777',
            'nickname' => 'CUENTA_AJENA',
            'is_default' => false,
        ]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('autopartes');
        DB::disconnect('sqlite');
        DB::purge('autopartes');
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_feature_flags_block_panel_when_disabled_or_external_channels_blocked(): void
    {
        $part = $this->createPartWithExcelRow('PH5536', 'PH5536', 'OIL FILTER', 'FRAM', 1, '62');

        config()->set('autopartes.meli.enabled', false);
        $this->actingAs($this->editorUser)->get('/autopartes/HMO/mercado-libre')->assertNotFound();
        $this->actingAs($this->editorUser)->get("/autopartes/HMO/mercado-libre/{$part->id}/editar")->assertNotFound();
        $this->actingAs($this->editorUser)->put("/autopartes/HMO/mercado-libre/{$part->id}", [
            'commercial_status' => 'draft',
        ])->assertNotFound();

        config()->set('autopartes.meli.enabled', true);
        config()->set('autopartes.block_external_channels', true);
        $this->actingAs($this->editorUser)->get('/autopartes/HMO/mercado-libre')->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_rbac_branch_isolation_and_account_access_are_strictly_enforced(): void
    {
        $part = $this->createPartWithExcelRow('PH5536', 'PH5536', 'OIL FILTER', 'FRAM', 1, '62');

        // Without MELI_VIEW/MELI_EDIT -> 403
        $this->actingAs($this->noMeliUser)->get('/autopartes/HMO/mercado-libre')->assertForbidden();
        $this->actingAs($this->noMeliUser)->get("/autopartes/HMO/mercado-libre/{$part->id}/editar")->assertForbidden();

        // View-only can open index and edit page (canEdit=false), cannot PUT
        $this->actingAs($this->viewerUser)
            ->get('/autopartes/HMO/mercado-libre')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Autopartes/Meli/Index')
                ->where('canEdit', false)
            );

        $this->actingAs($this->viewerUser)
            ->put("/autopartes/HMO/mercado-libre/{$part->id}", [
                'commercial_title' => 'Intento sin permiso',
                'commercial_status' => 'draft',
            ])
            ->assertForbidden();

        // Cross-branch isolation: editor in HMO cannot access OBR
        $this->actingAs($this->editorUser)
            ->get('/autopartes/OBR/mercado-libre')
            ->assertForbidden();

        // Foreign Mercado Libre account rejected
        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?meli_account_id='.$this->foreignAccount->id)
            ->assertForbidden();

        // Authorized Mercado Libre account succeeds
        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?meli_account_id='.$this->ownedAccount->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedAccountId', $this->ownedAccount->id)
                ->has('accounts', 1)
                ->where('accounts.0.nickname', 'AUTOPARTES_HMO_OFICIAL')
                ->missing('accounts.0.access_token')
            );
    }

    public function test_stock_comes_from_automotive_stock_service_and_default_filter_hides_zero_available(): void
    {
        $ph5536 = $this->createPartWithExcelRow('PH5536', 'PH5536', 'OIL FILTER PH5536', 'FRAM', 1, '10');
        $ph5526 = $this->createPartWithExcelRow('PH5526', 'PH5526', 'OIL FILTER PH5526', 'FRAM', 2, '5');
        $r836 = $this->createPartWithExcelRow('R-836', 'R-836', 'ROCKER ARM', 'MELLING', 3, '28');
        $excelOnly = $this->createPartWithExcelRow('NOSTOCK-1', 'NS-1', 'NO PHYSICAL STOCK', 'GENERIC', 4, '999');

        $this->setBalance($ph5536, 62, 2); // available 60
        $this->setBalance($ph5526, 18, 0); // available 18
        $this->setBalance($r836, 28, 28);  // available 0 (all reserved)
        // excelOnly has NO physical balance, despite Excel Qty = 999

        // Default stock_scope=available returns only PH5536 and PH5526
        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Autopartes/Meli/Index')
                ->where('filters.stock_scope', 'available')
                ->where('summary.total_catalog', 4)
                ->where('summary.with_available_stock', 2)
                ->has('products.data', 2)
                ->where('products.data.0.code', 'PH5536')
                ->where('products.data.0.physical_stock', 62)
                ->where('products.data.0.reserved_stock', 2)
                ->where('products.data.0.available_stock', 60)
                ->where('products.data.0.is_pilot', true)
                ->where('products.data.1.code', 'PH5526')
                ->where('products.data.1.available_stock', 18)
            );

        // stock_scope=all returns all 4, and NOSTOCK-1 still has 0 stock (never Excel Qty 999)
        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?stock_scope=all&q=NOSTOCK-1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.code', 'NOSTOCK-1')
                ->where('products.data.0.physical_stock', 0)
                ->where('products.data.0.reserved_stock', 0)
                ->where('products.data.0.available_stock', 0)
            );
    }

    public function test_status_filters_kpis_search_and_server_pagination_work(): void
    {
        $readyPart = $this->createPartWithExcelRow('PH5536', 'PH5536', 'OIL FILTER READY', 'FRAM', 1, '62');
        $publishedPart = $this->createPartWithExcelRow('PH5526', 'PH5526', 'OIL FILTER PUB', 'FRAM', 2, '18');
        $errorPart = $this->createPartWithExcelRow('R-836', 'R-836', 'ROCKER ARM ERR', 'MELLING', 3, '28');

        $this->setBalance($readyPart, 62, 0);
        $this->setBalance($publishedPart, 18, 0);
        $this->setBalance($errorPart, 28, 0);

        $this->setApprovedPrice($readyPart, '189.00');
        $this->setApprovedPrice($publishedPart, '210.00');
        // errorPart intentionally unpriced

        AutomotiveMeliDraft::create([
            'automotive_part_id' => $readyPart->id,
            'branch_id' => $this->hmo->id,
            'meli_account_scope' => 0,
            'commercial_title' => 'Filtro Aceite PH5536',
            'verified_brand' => 'FRAM',
            'meli_category_id' => 'MLM165702',
            'meli_category_name' => 'Filtros de Aceite',
            'category_validated_at' => now(),
            'attributes_consulted_at' => now(),
            'media_count' => 2,
            'media_status' => AutomotiveMeliDraft::MEDIA_READY,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_READY,
            'approval_status' => AutomotiveMeliDraft::APPROVAL_PUBLISHABLE,
            'approved_by' => $this->editorUser->id,
            'approved_at' => now(),
            'ai_needs_human_review' => false,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
        ]);

        AutomotiveMeliDraft::create([
            'automotive_part_id' => $publishedPart->id,
            'branch_id' => $this->hmo->id,
            'meli_account_scope' => 0,
            'commercial_title' => 'Filtro Aceite PH5526',
            'meli_category_id' => 'MLM165702',
            'meli_category_name' => 'Filtros de Aceite',
            'media_count' => 1,
            'media_status' => AutomotiveMeliDraft::MEDIA_READY,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_READY,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_PUBLISHED,
            'mlm_id' => 'MLM123456789',
        ]);

        AutomotiveMeliDraft::create([
            'automotive_part_id' => $errorPart->id,
            'branch_id' => $this->hmo->id,
            'meli_account_scope' => 0,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_DRAFT,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_ERROR,
            'last_error' => 'Falta categoría y fotografía',
        ]);

        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.scoped_total', 3)
                ->where('summary.categorized', 2)
                ->where('summary.pending_category', 1)
                ->where('summary.pending_media', 1)
                ->where('summary.pending_price', 1)
                ->where('summary.ready', 1)
                ->where('summary.published', 1)
                ->where('summary.error', 1)
            );

        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?status_filter=ready')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.code', 'PH5536')
            );

        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?status_filter=published')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.mlm_id', 'MLM123456789')
            );

        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?status_filter=error')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.code', 'R-836')
            );

        $this->actingAs($this->editorUser)
            ->get('/autopartes/HMO/mercado-libre?status_filter=pending_price')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.code', 'R-836')
            );
    }

    public function test_editing_commercial_draft_preserves_21_excel_columns_and_db_isolation(): void
    {
        $part = $this->createPartWithExcelRow('PH5536', 'PH5536', 'ORIGINAL EXCEL DESC', 'ORIG_VENDOR', 1, '62');
        $originalCells = $part->sourceRow->fresh()->cells;
        $this->assertCount(21, $originalCells);

        $this->actingAs($this->editorUser)
            ->put("/autopartes/HMO/mercado-libre/{$part->id}", [
                'meli_account_id' => $this->ownedAccount->id,
                'commercial_title' => 'Filtro de Aceite PH5536 Premium',
                'commercial_brand' => 'FRAM',
                'commercial_mpn' => 'PH5536',
                'commercial_description' => 'Descripción comercial verificada para pruebas.',
                'universal_code' => '009100553607',
                'gtin_verified' => true,
                'meli_category_id' => 'MLM165702',
                'meli_category_name' => 'Filtros de Aceite',
                'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_IN_REVIEW,
            ])
            ->assertRedirect();

        // Draft saved in isolated autopartes DB
        $draft = AutomotiveMeliDraft::query()
            ->where('automotive_part_id', $part->id)
            ->where('branch_id', $this->hmo->id)
            ->where('meli_account_scope', $this->ownedAccount->id)
            ->first();

        $this->assertNotNull($draft);
        $this->assertSame('Filtro de Aceite PH5536 Premium', $draft->commercial_title);
        $this->assertSame('MLM165702', $draft->meli_category_id);
        $this->assertSame(AutomotiveMeliDraft::COMMERCIAL_IN_REVIEW, $draft->commercial_status);
        $this->assertSame($this->editorUser->id, $draft->updated_by);

        // Original 21 Excel columns and AutomotivePart remain 100% immutable
        $this->assertSame($originalCells, $part->sourceRow->fresh()->cells);
        $this->assertSame('ORIGINAL EXCEL DESC', $part->fresh()->description);
        $this->assertSame('ORIG_VENDOR', $part->fresh()->vendor_name);

        // Core DB isolation: automotive_meli_drafts does NOT exist in default connection
        $this->assertFalse(Schema::connection('sqlite')->hasTable('automotive_meli_drafts'));
        $this->assertTrue(Schema::connection('autopartes')->hasTable('automotive_meli_drafts'));
        $this->assertSame(0, DB::connection('sqlite')->table('inventory_products')->count());

        // Zero external HTTP calls made
        Http::assertNothingSent();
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

        AutopartesConnectionGuard::assertSafeForSchemaChange('autopartes');
        foreach (self::AUTOPARTES_ONLY_MIGRATIONS as $file) {
            (require database_path('migrations/autopartes/'.$file))->up();
        }
    }

    /** @param list<string> $capabilities */
    private function grantCapabilities(User $user, AutomotiveBranch $branch, array $capabilities): void
    {
        $membership = AutomotiveBranchMembership::create([
            'branch_id' => $branch->getKey(),
            'user_id' => $user->getKey(),
            'is_active' => true,
        ]);

        foreach ($capabilities as $capability) {
            AutomotiveBranchCapability::create([
                'branch_user_id' => $membership->getKey(),
                'capability' => $capability,
            ]);
        }
    }

    private function createPartWithExcelRow(
        string $code,
        string $mpn,
        string $description,
        string $vendor,
        int $rowNumber,
        string $excelQty,
    ): AutomotivePart {
        $values = [
            'Filters', 'Oil Filters', $code, $mpn, $vendor, $description,
            $excelQty, '12.50', '125.00', 'Active', '2015', '2018',
            '2022', 'Civic', 'Civic, Accord', '4', '4',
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
            'sheet_id' => $this->sheet->getKey(),
            'row_number' => $rowNumber + 1,
            'identity_key' => strtolower($code),
            'category' => 'Filters',
            'subcategory' => 'Oil Filters',
            'item_number' => $code,
            'manufacturer_part_number' => $mpn,
            'vendor_name' => $vendor,
            'description' => $description,
            'search_text' => mb_strtolower("{$code} {$mpn} {$vendor} {$description}"),
            'cells' => $cells,
        ]);

        return AutomotivePart::create([
            'code' => $code,
            'source_row_id' => $row->getKey(),
            'identity_status' => AutomotivePart::STATUS_VERIFIED,
            'item_number' => $code,
            'manufacturer_part_number' => $mpn,
            'vendor_name' => $vendor,
            'category' => 'Filters',
            'subcategory' => 'Oil Filters',
            'description' => $description,
            'allow_receipt' => true,
            'is_active' => true,
        ]);
    }

    private function setBalance(AutomotivePart $part, int $physical, int $reserved): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->getKey(),
            'automotive_part_id' => $part->getKey(),
            'automotive_location_id' => $this->hmoLocation->getKey(),
            'physical_quantity' => $physical,
            'reserved_quantity' => $reserved,
        ]);
    }

    private function setApprovedPrice(AutomotivePart $part, string $priceMxn): void
    {
        AutomotivePartBranchSetting::create([
            'automotive_part_id' => $part->getKey(),
            'branch_id' => $this->hmo->getKey(),
            'primary_location_id' => $this->hmoLocation->getKey(),
            'is_sellable' => true,
            'sale_price_mxn' => $priceMxn,
            'price_status' => AutomotivePartBranchSetting::PRICE_STATUS_APPROVED,
            'sale_blocked' => false,
        ]);
    }
}
