<?php

namespace Tests\Feature;

use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveAiQuotaLock;
use App\Models\AutomotiveAiRun;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveBranchCapability;
use App\Models\AutomotiveBranchMembership;
use App\Models\AutomotiveCatalogFile;
use App\Models\AutomotiveCatalogRow;
use App\Models\AutomotiveCatalogSheet;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveInventoryMovement;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\MeliAccount;
use App\Models\MeliAccountUserAccess;
use App\Models\User;
use App\Services\Autopartes\Ai\GroqAutomotiveAiProvider;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliCommercialValidator;
use App\Services\Autopartes\Meli\AutomotiveMeliMediaService;
use App\Services\Autopartes\Meli\ExternalImageSecurityService;
use App\Support\AutopartesConnectionGuard;
use App\Support\AutomotiveSourceSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutopartesMeliPhase3MediaAndHardeningTest extends TestCase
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

    private AutomotiveBranch $obr;

    private AutomotiveLocation $hmoLocation;

    private AutomotiveCatalogSheet $sheet;

    private User $operator;

    private User $accountOwner;

    private MeliAccount $delegatedAccount;

    private MeliAccount $otherAccount;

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
        config()->set('autopartes.meli.ai_enabled', true);
        config()->set('autopartes.meli.ai_kill_switch', false);
        config()->set('autopartes.meli.ai_groq_api_key', 'gsk_fake_test_key');
        config()->set('autopartes.meli.ai_groq_billing_verified_disabled', true);
        config()->set('autopartes.meli.ai_quota_scope_key', 'groq_shared_project');
        config()->set('autopartes.meli.media_manager_enabled', true);
        config()->set('autopartes.meli.media_external_fetch_enabled', true);
        config()->set('autopartes.meli.media_upload_enabled', true);
        config()->set('autopartes.meli.media_allowed_hosts', ['http2.mlstatic.com', 'cdn.fabricante-autorizado.com']);

        $this->hmo = AutomotiveBranch::where('code', 'HMO')->firstOrFail();
        $this->hmoLocation = AutomotiveLocation::where('code', 'HMO-REC-01')->firstOrFail();
        $this->obr = AutomotiveBranch::create(['code' => 'OBR', 'name' => 'OBREGON', 'is_active' => true]);

        $file = AutomotiveCatalogFile::create([
            'branch_id' => $this->hmo->id,
            'original_name' => 'pilotos_f3.xlsx',
            'disk' => 'local',
            'storage_path' => 'autopartes/pilotos_f3.xlsx',
            'sha256' => hash('sha256', 'pilotos_f3.xlsx'),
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

        $this->accountOwner = User::factory()->withoutTwoFactor()->create([
            'name' => 'Dueño Cuenta ML',
            'email' => 'owner-ml@test.local',
        ]);

        $this->operator = User::factory()->withoutTwoFactor()->create([
            'name' => 'Operador Fotos HMO',
            'email' => 'fotos-hmo@test.local',
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);

        $allCaps = [
            BranchCatalogAccess::MELI_VIEW,
            BranchCatalogAccess::MELI_EDIT,
            BranchCatalogAccess::MELI_AI_RUN,
            BranchCatalogAccess::MELI_APPROVE,
            BranchCatalogAccess::MELI_MEDIA_VIEW,
            BranchCatalogAccess::MELI_MEDIA_MANAGE,
            BranchCatalogAccess::MELI_MEDIA_APPROVE,
            BranchCatalogAccess::MELI_MEDIA_UPLOAD,
        ];
        $this->grantCapabilities($this->operator, $this->hmo, $allCaps);
        $this->grantCapabilities($this->operator, $this->obr, $allCaps);

        $this->delegatedAccount = MeliAccount::create([
            'user_id' => $this->accountOwner->id,
            'meli_user_id' => '555111222',
            'nickname' => 'CUENTA_HMO_1',
            'access_token' => 'fake-token-delegated',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);
        MeliAccountUserAccess::create([
            'meli_account_id' => $this->delegatedAccount->id,
            'user_id' => $this->operator->id,
            'active' => true,
            'can_claim_actions' => true,
        ]);

        $this->otherAccount = MeliAccount::create([
            'user_id' => $this->accountOwner->id,
            'meli_user_id' => '999444333',
            'nickname' => 'CUENTA_NO_AUTORIZADA',
            'access_token' => 'fake-token-other',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);

        $this->ph5536 = $this->createPilotPart('PH5536', 'PH5536', 'OIL FILTER', 'PROV_A', 2, '7501234567890');
        $this->ph5526 = $this->createPilotPart('PH5526', 'PH5526', 'OIL FILTER COMPACT', 'PROV_A', 3, null);
        $this->r836 = $this->createPilotPart('R-836', 'R-836', 'ENGINE ROCKER ARM', 'PROV_B', 4, null);
    }

    protected function tearDown(): void
    {
        DB::disconnect('autopartes');
        DB::disconnect('sqlite');
        DB::purge('autopartes');
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_p1_01_p1_02_p1_05_account_revocation_enriched_fields_contradictions_and_idempotency(): void
    {
        Http::fake();

        $draft = AutomotiveMeliDraft::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->delegatedAccount->id,
            'meli_account_scope' => $this->delegatedAccount->id,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_DRAFT,
            'ai_contradictions_json' => ['Conflicto de rosca entre catálogo y Excel'],
            'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
            'draft_version' => 1,
        ]);

        $proposal = AutomotiveAiProposal::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->delegatedAccount->id,
            'meli_account_scope' => $this->delegatedAccount->id,
            'source_type' => AutomotiveAiProposal::SOURCE_CHATGPT_IMPORT,
            'contract_version' => '2.0',
            'base_draft_version' => 1,
            'status' => AutomotiveAiProposal::STATUS_PENDING_REVIEW,
            'payload_json' => [
                'verified_brand' => 'MARCA_VERIFICADA_DEMO',
                'attributes_json' => [['id' => 'BRAND', 'value' => 'MARCA_VERIFICADA_DEMO']],
                'compatibilities_json' => [['vehicle' => 'Vehículo Demo 2020', 'source_url' => 'https://fabricante.example/spec']],
                'universal_code' => '009100553607',
            ],
            'diff_json' => [
                'verified_brand' => ['original' => null, 'current' => null, 'proposed' => 'MARCA_VERIFICADA_DEMO', 'source' => 'https://fabricante.example/spec'],
                'attributes_json' => ['original' => null, 'current' => null, 'proposed' => [['id' => 'BRAND', 'value' => 'MARCA_VERIFICADA_DEMO']], 'source' => 'chatgpt'],
                'universal_code' => ['original' => null, 'current' => null, 'proposed' => '009100553607', 'source' => 'chatgpt'],
            ],
        ]);

        // P1-01: Revocar acceso a la cuenta ML DESPUÉS de generar la propuesta -> debe bloquear con 403
        MeliAccountUserAccess::where('meli_account_id', $this->delegatedAccount->id)
            ->where('user_id', $this->operator->id)
            ->update(['active' => false]);

        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/propuestas/{$proposal->id}/revisar", [
                'approved_fields' => ['verified_brand'],
                'rejected_fields' => [],
            ])
            ->assertForbidden();

        // Restaurar acceso para probar P1-02 y P1-05
        MeliAccountUserAccess::where('meli_account_id', $this->delegatedAccount->id)
            ->where('user_id', $this->operator->id)
            ->update(['active' => true]);

        // P1-02: Intentar aplicar verified_brand con nivel solo 'candidate_source' -> rechazado 422
        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/propuestas/{$proposal->id}/revisar", [
                'approved_fields' => ['verified_brand'],
                'rejected_fields' => [],
                'field_evidences' => ['verified_brand' => ['level' => 'candidate_source']],
            ])
            ->assertStatus(422);

        // Simular edición concurrente (v1 -> v2) y comprobar P1-05: confirm_stale_override sin reviewed_draft_version exacta falla
        $draft->update(['draft_version' => 2]);

        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/propuestas/{$proposal->id}/revisar", [
                'approved_fields' => ['verified_brand'],
                'rejected_fields' => [],
                'confirm_stale_override' => true,
            ])
            ->assertStatus(422);

        // Regenerar diff y aplicar con reviewed_draft_version=2 + evidencia verificada -> éxito
        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/propuestas/{$proposal->id}/refrescar")
            ->assertOk()
            ->assertJsonPath('refresh.draft_version', 2);

        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/propuestas/{$proposal->id}/revisar", [
                'approved_fields' => ['verified_brand', 'attributes_json', 'universal_code'],
                'rejected_fields' => [],
                'confirm_stale_override' => true,
                'reviewed_draft_version' => 2,
                'field_evidences' => [
                    'verified_brand' => ['level' => 'verified_evidence', 'note' => 'Confirmado en ficha física'],
                    'universal_code' => ['level' => 'verified_evidence', 'note' => 'Código validado en empaque'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('applied_fields', ['verified_brand', 'attributes_json', 'universal_code']);

        // P1-05: Reenvío idempotente de propuesta ya aplicada
        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/propuestas/{$proposal->id}/revisar", [
                'approved_fields' => ['verified_brand'],
                'rejected_fields' => [],
            ])
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        // P1-02: Flujo auditado de resolución de contradicción
        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/contradicciones/resolver", [
                'meli_account_id' => $this->delegatedAccount->id,
                'contradiction_index' => 0,
                'resolution_note' => 'Se verificó físicamente la rosca contra el catálogo oficial.',
            ])
            ->assertOk()
            ->assertJsonCount(0, 'remaining_contradictions');

        $draft->refresh();
        $this->assertSame('MARCA_VERIFICADA_DEMO', $draft->verified_brand);
        $this->assertTrue($draft->gtin_verified);
        $this->assertCount(1, $draft->resolved_contradictions_json);
    }

    public function test_p1_03_strict_commercial_validator_blocks_candidate_brand_unconsulted_attrs_and_missing_gtin(): void
    {
        AutomotiveInventoryBalance::create([
            'branch_id' => $this->hmo->id,
            'automotive_part_id' => $this->ph5536->id,
            'automotive_location_id' => $this->hmoLocation->id,
            'physical_quantity' => 62,
            'reserved_quantity' => 0,
        ]);
        AutomotivePartBranchSetting::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'primary_location_id' => $this->hmoLocation->id,
            'is_sellable' => true,
            'sale_price_mxn' => '240.00',
            'price_status' => AutomotivePartBranchSetting::PRICE_STATUS_APPROVED,
            'sale_blocked' => false,
        ]);

        $draft = AutomotiveMeliDraft::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->delegatedAccount->id,
            'meli_account_scope' => $this->delegatedAccount->id,
            'commercial_title' => 'Filtro de Aceite PH5536',
            'candidate_brand' => 'Solo Candidata', // SIN verified_brand
            'commercial_mpn' => 'PH5536',
            'meli_category_id' => 'MLM165702',
            'category_validated_at' => null, // NO validada
            'attributes_consulted_at' => null, // NO consultados
            'gtin_required' => true,
            'gtin_verified' => false,
            'media_count' => 1,
            'media_status' => AutomotiveMeliDraft::MEDIA_READY,
            'approved_by' => $this->operator->id,
            'approved_at' => now(),
            'ai_needs_human_review' => false,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_IN_REVIEW,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
        ]);

        /** @var AutomotiveMeliCommercialValidator $validator */
        $validator = app(AutomotiveMeliCommercialValidator::class);
        $eval = $validator->evaluate($this->hmo, $this->ph5536, $draft, $this->delegatedAccount->id, $this->operator);

        $this->assertFalse($eval['is_publishable']);
        $joined = implode(' | ', $eval['blocking_reasons']);
        $this->assertStringContainsString('marca verificada', $joined);
        $this->assertStringContainsString('no ha sido validada', $joined);
        $this->assertStringContainsString('todavía no han sido consultados', $joined);
        $this->assertStringContainsString('GTIN', $joined);
    }

    public function test_p1_04_global_groq_quota_shared_across_branches_counts_retries_and_recovers_abandoned_runs(): void
    {
        config()->set('autopartes.meli.ai_daily_request_limit', 2);
        config()->set('autopartes.meli.ai_max_retries', 1);

        // 1. Reintento contabilizado: 1er intento 503, 2do intento 200 -> 2 http_attempts; 3er intento para recuperación de run abandonado
        Http::fake([
            GroqAutomotiveAiProvider::OFFICIAL_ENDPOINT => Http::sequence()
                ->push(['error' => 'temp_unavailable'], 503)
                ->push([
                    'choices' => [[
                        'message' => ['content' => json_encode(['commercial_title' => 'Filtro PH5536', 'needs_human_review' => true])],
                    ]],
                    'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150],
                ], 200, ['x-ratelimit-remaining-requests' => '50'])
                ->push([
                    'choices' => [['message' => ['content' => json_encode(['commercial_title' => 'Balancín R-836', 'needs_human_review' => true])]]],
                    'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 40, 'total_tokens' => 120],
                ], 200),
        ]);

        // Ejecutar desde HMO consume 2 intentos HTTP reales (1 + 1 reintento) -> agota límite diario global (2)
        $this->actingAs($this->operator)
            ->postJson('/autopartes/HMO/mercado-libre/ia/preparar', [
                'part_ids' => [$this->ph5536->id],
                'meli_account_id' => $this->delegatedAccount->id,
            ])
            ->assertOk()
            ->assertJsonPath('result.processed.0.status', 'completed');

        $run = AutomotiveAiRun::latest('id')->firstOrFail();
        $this->assertSame(2, $run->http_attempts);

        // Ejecutar desde OTRA sucursal (OBR) que comparte el mismo quota_scope -> bloqueada por cuota global
        $this->actingAs($this->operator)
            ->postJson('/autopartes/OBR/mercado-libre/ia/preparar', [
                'part_ids' => [$this->ph5526->id],
                'meli_account_id' => $this->delegatedAccount->id,
            ])
            ->assertOk()
            ->assertJsonPath('result.processed.0.status', AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED);

        // 2. Recuperación de ejecución abandonada: crear run 'running' con started_at expirado
        config()->set('autopartes.meli.ai_daily_request_limit', 50);
        $staleRun = AutomotiveAiRun::create([
            'automotive_part_id' => $this->r836->id,
            'branch_id' => $this->hmo->id,
            'meli_account_scope' => $this->delegatedAccount->id,
            'quota_scope' => 'groq_shared_project',
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'prompt_version' => '2026-12-09.v2',
            'input_hash' => hash('sha256', 'abandoned-run'),
            'status' => AutomotiveAiRun::STATUS_RUNNING,
            'started_at' => now()->subMinutes(10),
        ]);
        AutomotiveAiQuotaLock::where('quota_scope', 'groq_shared_project')->update([
            'active_run_id' => $staleRun->id,
            'locked_until' => now()->subMinutes(5),
        ]);

        $this->actingAs($this->operator)
            ->postJson('/autopartes/HMO/mercado-libre/ia/preparar', [
                'part_ids' => [$this->r836->id],
                'meli_account_id' => $this->delegatedAccount->id,
            ])
            ->assertOk()
            ->assertJsonPath('result.processed.0.status', 'completed');

        $this->assertSame(AutomotiveAiRun::STATUS_FAILED, $staleRun->fresh()->status);
    }

    public function test_ssrf_guard_blocks_http_localhost_private_ips_metadata_dns_rebinding_unsafe_redirects_and_fake_mime(): void
    {
        /** @var ExternalImageSecurityService $guard */
        $guard = app(ExternalImageSecurityService::class);

        $badUrls = [
            'http://cdn.fabricante-autorizado.com/img.jpg',
            'https://localhost/img.jpg',
            'https://127.0.0.1/img.jpg',
            'https://169.254.169.254/latest/meta-data/',
            'https://evil-unlisted-host.example/img.jpg',
            'https://user:pass@cdn.fabricante-autorizado.com/img.jpg',
        ];

        foreach ($badUrls as $bad) {
            try {
                $guard->validateExternalUrl($bad, static fn (): array => ['93.184.216.34']);
                $this->fail("Debió bloquear URL insegura: {$bad}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // DNS rebinding: host autorizado que resuelve a IP privada 10.0.0.5 -> bloqueado
        try {
            $guard->validateExternalUrl('https://cdn.fabricante-autorizado.com/img.jpg', static fn (): array => ['10.0.0.5']);
            $this->fail('Debió bloquear DNS rebinding a IP privada.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('DNS-rebinding', implode(' ', $e->validator->errors()->all()));
        }

        // Redirección insegura hacia host no autorizado / metadata -> bloqueada
        Http::fake([
            'https://cdn.fabricante-autorizado.com/redirect.jpg' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/',
            ]),
        ]);
        try {
            $guard->fetchAndValidateImage('https://cdn.fabricante-autorizado.com/redirect.jpg', static fn (): array => ['93.184.216.34']);
            $this->fail('Debió bloquear redirección insegura.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // MIME falso (HTML renombrado a .jpg) -> bloqueado
        try {
            $guard->inspectImageBytes('<html><body>not an image</body></html>');
            $this->fail('Debió rechazar HTML con MIME falso.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('MIME', implode(' ', $e->validator->errors()->all()));
        }

        // Imagen demasiado pequeña (100x100 < 500px) -> bloqueada
        $tinyJpg = $this->generateJpegBytes(100, 100);
        try {
            $guard->inspectImageBytes($tinyJpg);
            $this->fail('Debió rechazar imagen menor a 500px.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('demasiado pequeña', implode(' ', $e->validator->errors()->all()));
        }
    }

    public function test_media_catalog_exact_match_manufacturer_csv_mobile_lookup_upload_duplicates_primary_and_flags(): void
    {
        // Pre-configurar marca verificada en borrador para probar P1-03 (exige marca + MPN)
        AutomotiveMeliDraft::create([
            'automotive_part_id' => $this->ph5536->id,
            'branch_id' => $this->hmo->id,
            'meli_account_id' => $this->delegatedAccount->id,
            'meli_account_scope' => $this->delegatedAccount->id,
            'verified_brand' => 'MARCA_DEMO',
            'commercial_mpn' => 'PH5536',
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_DRAFT,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
        ]);

        // 1. Búsqueda catálogo ML: 1 coincidencia exacta (BRAND + PART_NUMBER) + 1 solo por título (identity_unconfirmed)
        Http::fake([
            'https://api.mercadolibre.com/products/search*' => Http::response([
                'results' => [
                    [
                        'id' => 'MLM_EXACT_1',
                        'name' => 'Filtro Aceite PH5536',
                        'attributes' => [
                            ['id' => 'BRAND', 'value_name' => 'MARCA_DEMO'],
                            ['id' => 'PART_NUMBER', 'value_name' => 'PH5536'],
                        ],
                        'pictures' => [['url' => 'https://http2.mlstatic.com/D_EXACT_PH5536.jpg']],
                    ],
                    [
                        'id' => 'MLM_TITLE_ONLY_2',
                        'name' => 'Filtro Aceite parecido',
                        'attributes' => [['id' => 'PART_NUMBER', 'value_name' => 'OTRO-999']],
                        'pictures' => [['url' => 'https://http2.mlstatic.com/D_OTHER_999.jpg']],
                    ],
                ],
            ], 200),
            'https://api.mercadolibre.com/pictures/items/upload' => Http::sequence()
                ->push(['id' => 'MLM-PIC-1001', 'variations' => [['secure_url' => 'https://http2.mlstatic.com/D_NQ_NP_1001.jpg']]], 200)
                ->push(['error' => 'rate_limit'], 429)
                ->push(['error' => 'server_error'], 500),
        ]);

        $this->actingAs($this->operator)
            ->postJson('/autopartes/HMO/mercado-libre/fotos/buscar', [
                'part_ids' => [$this->ph5536->id],
                'meli_account_id' => $this->delegatedAccount->id,
            ])
            ->assertOk()
            ->assertJsonPath('results.0.exact_matches', 1)
            ->assertJsonPath('results.0.unconfirmed_matches', 1);

        $this->assertSame(1, AutomotiveMeliMediaCandidate::where('approval_status', AutomotiveMeliMediaCandidate::APPROVAL_CANDIDATES_FOUND)->count());
        $this->assertSame(1, AutomotiveMeliMediaCandidate::where('approval_status', AutomotiveMeliMediaCandidate::APPROVAL_IDENTITY_UNCONFIRMED)->count());

        // 2. Flujo móvil: lookup por código de barras / MPN sin generar movimientos de inventario
        $this->actingAs($this->operator)
            ->postJson('/autopartes/HMO/mercado-libre/fotos/buscar-codigo', [
                'code' => '7501234567890',
                'meli_account_id' => $this->delegatedAccount->id,
            ])
            ->assertOk()
            ->assertJsonPath('ambiguous', false)
            ->assertJsonPath('matches.0.code', 'PH5536');
        $this->assertSame(0, AutomotiveInventoryMovement::count());

        // 3. Carga simulada desde cámara móvil (JPEG válido 600x600) -> persiste solo picture_id + metadatos, cero temporales huérfanos
        $validJpg = $this->generateJpegBytes(600, 600);
        $tmpBefore = count(glob(rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ap_meli_img_*') ?: []);

        $uploadRes = $this->actingAs($this->operator)
            ->post('/autopartes/HMO/mercado-libre/'.$this->ph5536->id.'/fotos/cargar', [
                'meli_account_id' => $this->delegatedAccount->id,
                'source_type' => AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE,
                'shot_type' => 'product',
                'file' => UploadedFile::fake()->createWithContent('ph5536.jpg', $validJpg),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('candidate.picture_id', 'MLM-PIC-1001')
            ->assertJsonPath('candidate.approval_status', AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED);

        $tmpAfter = count(glob(rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ap_meli_img_*') ?: []);
        $this->assertSame($tmpBefore, $tmpAfter);

        // P1-01 & P1-02: Subir NO aprueba automáticamente -> media_usable_count=0 hasta aprobar explícitamente
        $uploadedId = (int) $uploadRes->json('candidate.id');
        $draft = AutomotiveMeliDraft::where('automotive_part_id', $this->ph5536->id)
            ->where('meli_account_scope', $this->delegatedAccount->id)
            ->firstOrFail();
        $this->assertSame(0, $draft->media_usable_count);
        $this->assertSame(AutomotiveMeliDraft::MEDIA_PENDING, $draft->media_status);

        // Aprobar explícitamente la foto cargada -> ahora sí cuenta como utilizable (media_count=1, MEDIA_READY)
        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/fotos/{$uploadedId}/aprobar")
            ->assertOk();

        $draft->refresh();
        $this->assertSame(1, $draft->media_usable_count);
        $this->assertSame(1, $draft->media_count);
        $this->assertSame(AutomotiveMeliDraft::MEDIA_READY, $draft->media_status);

        // 4. Duplicado SHA-256 -> rechazado 422
        $this->actingAs($this->operator)
            ->post('/autopartes/HMO/mercado-libre/'.$this->ph5536->id.'/fotos/cargar', [
                'meli_account_id' => $this->delegatedAccount->id,
                'source_type' => AutomotiveMeliMediaCandidate::SOURCE_CLIPBOARD_PASTE,
                'file' => UploadedFile::fake()->createWithContent('ph5536_dup.jpg', $validJpg),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // 5. Selección de foto principal
        $this->actingAs($this->operator)
            ->postJson("/autopartes/HMO/mercado-libre/{$this->ph5536->id}/fotos/{$uploadedId}/principal")
            ->assertOk()
            ->assertJsonPath('candidate.is_primary', true);

        // 6. HTTP 429 y 500 simulados en carga con imagen distinta
        $secondJpg = $this->generateJpegBytes(610, 610);
        $this->actingAs($this->operator)
            ->post('/autopartes/HMO/mercado-libre/'.$this->ph5536->id.'/fotos/cargar', [
                'meli_account_id' => $this->delegatedAccount->id,
                'file' => UploadedFile::fake()->createWithContent('ph5536_2.jpg', $secondJpg),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->actingAs($this->operator)
            ->post('/autopartes/HMO/mercado-libre/'.$this->ph5536->id.'/fotos/cargar', [
                'meli_account_id' => $this->delegatedAccount->id,
                'file' => UploadedFile::fake()->createWithContent('ph5536_3.jpg', $secondJpg),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // 7. Aislamiento de cuenta no autorizada -> 403
        $this->actingAs($this->operator)
            ->post('/autopartes/HMO/mercado-libre/'.$this->ph5536->id.'/fotos/cargar', [
                'meli_account_id' => $this->otherAccount->id,
                'file' => UploadedFile::fake()->createWithContent('ph5536_4.jpg', $secondJpg),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        // 8. Feature flags desactivados -> 403 / 404
        config()->set('autopartes.meli.media_upload_enabled', false);
        $this->actingAs($this->operator)
            ->post('/autopartes/HMO/mercado-libre/'.$this->ph5536->id.'/fotos/cargar', [
                'meli_account_id' => $this->delegatedAccount->id,
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        config()->set('autopartes.meli.media_manager_enabled', false);
        $this->actingAs($this->operator)
            ->postJson('/autopartes/HMO/mercado-libre/fotos/buscar', ['part_ids' => [$this->ph5536->id]])
            ->assertNotFound();

        // 9. Importación CSV de fabricantes (con DNS inyectado en servicio)
        config()->set('autopartes.meli.media_manager_enabled', true);
        /** @var AutomotiveMeliMediaService $mediaService */
        $mediaService = app(AutomotiveMeliMediaService::class);
        $csv = "brand,mpn,url,source,authorization\n"
            ."FABRICANTE_A,PH5526,https://cdn.fabricante-autorizado.com/ph5526.jpg,Catalogo Oficial,authorized\n"
            ."MALICIOSO,R-836,http://127.0.0.1/evil.jpg,Inseguro,authorized\n";

        $importResult = $mediaService->importManufacturerReferencesCsv(
            $this->hmo,
            $this->delegatedAccount->id,
            $csv,
            $this->operator,
            static fn (): array => ['93.184.216.34']
        );
        $this->assertSame(1, $importResult['imported']);
        $this->assertCount(1, $importResult['rejected']);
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

    private function createPilotPart(
        string $code,
        string $mpn,
        string $description,
        string $vendor,
        int $rowNumber,
        ?string $verifiedBarcode,
    ): AutomotivePart {
        $values = [
            'Filters', 'Engine', $code, $mpn, $vendor, $description,
            '10', '10.00', '100.00', 'Active', '2015', '2018',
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
            'vendor_name' => $vendor,
            'description' => $description,
            'search_text' => mb_strtolower("{$code} {$mpn} {$vendor} {$description}"),
            'cells' => $cells,
        ]);

        return AutomotivePart::create([
            'code' => $code,
            'source_row_id' => $row->id,
            'identity_status' => AutomotivePart::STATUS_VERIFIED,
            'item_number' => $code,
            'manufacturer_part_number' => $mpn,
            'vendor_name' => $vendor,
            'category' => 'Filters',
            'subcategory' => 'Engine',
            'description' => $description,
            'verified_barcode' => $verifiedBarcode,
            'allow_receipt' => true,
            'is_active' => true,
        ]);
    }
}
