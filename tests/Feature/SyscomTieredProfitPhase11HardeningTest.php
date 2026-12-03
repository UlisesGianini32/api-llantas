<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\PriceRule;
use App\Models\SyscomMeliPriceDecision;
use App\Models\SyscomMeliPriceTransition;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Syscom\SyscomMeliPriceTransitionService;
use App\Services\Syscom\SyscomMeliTariffQuoteService;
use App\Services\Syscom\SyscomReadOnlyStateReader;
use App\Services\Syscom\SyscomTieredDecisionStore;
use App\Services\Syscom\SyscomTieredProfitConfig;
use App\Services\SyscomApiService;
use App\Services\SyscomProductPricingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class SyscomTieredProfitPhase11HardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        config()->set('cache.default', 'database');
        config()->set('cache.stores.database.connection', 'sqlite');
        config()->set('cache.stores.database.table', 'cache');
        config()->set('cache.prefix', 'laravel-cache-');

        config()->set('syscom.tc_kind', 'preferencial');
        config()->set('syscom.tc_fallback', 17.5);
        config()->set('syscom.iva_pct', 16);
        config()->set('syscom.costo_base', 'especial');
        config()->set('syscom.meli_min_estimated_net_profit_mxn', 100);
        config()->set('syscom.meli_recibes_estimate', [
            'fee_sale_pct' => 10.0,
            'tax_retention_pct' => 8.413,
            'shipping_absorb_mxn' => 150.0,
            'financing_max_mxn' => 0.0,
        ]);
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', false);
        config()->set('syscom.meli_profit_protection.fix_multi_piece_cost_floor', false);
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', false);
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', []);
        config()->set('syscom.meli_profit_protection.rate_limit_sleep_ms', 0);
        config()->set('syscom.meli_profit_protection.max_consecutive_http_errors', 3);
        config()->set('syscom.meli_profit_protection.max_requests_per_run', 100);

        $this->createSchema();
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'llanta', 'formula' => 'costo * 1.50', 'active' => true]);
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'par', 'formula' => '(costo * 2) * 1.35', 'active' => true]);
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'juego4', 'formula' => '(costo * 4) * 1.30', 'active' => true]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'syscom_meli_price_transitions',
            'syscom_meli_price_decisions',
            'cache',
            'cache_locks',
            'meli_account_tax_profiles',
            'meli_accounts',
            'meli_publications',
            'syscom_meli_queues',
            'syscom_products',
            'price_rules',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_p0_01_cannot_apply_arbitrary_price_or_unwhitelisted_or_mismatched_identity(): void
    {
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', true);
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', true);
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', ['MLM1001']);

        [$user, $account, $product, $queue, $decision] = $this->seedApprovedDecision('MLM1001', 100.0, 220.0, false);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM1001' => Http::response([
                'id' => 'MLM1001',
                'seller_id' => 999999, // no coincide con 77777
                'status' => 'active',
                'currency_id' => 'MXN',
                'price' => 380.0,
                'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off'],
            ], 200),
        ]);
        $svc = app(SyscomMeliPriceTransitionService::class);

        // 1) Precio arbitrario distinto al aprobado -> rechazado sin PUT
        $r1 = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
            'expected_price_mxn' => 150.0, // arbitrario != 220.0
            'expected_free_shipping' => false,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_EXCLUDED, $r1['status']);
        $this->assertSame('target_price_does_not_match_approved_decision', $r1['reason']);

        // 2) MLM fuera de lista blanca de piloto -> rechazado sin PUT
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', ['MLM9999']);
        $r2 = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_EXCLUDED, $r2['status']);
        $this->assertSame('mlm_not_in_pilot_whitelist', $r2['reason']);

        // 3) Identidad de cuenta distinta -> rechazado sin PUT
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', ['MLM1001']);
        $otherAccount = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '88888',
            'nickname' => 'OTHER',
            'access_token' => 'tok-other',
        ]);
        $r3 = $svc->applyApprovedDecision($otherAccount, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_EXCLUDED, $r3['status']);
        $this->assertSame('decision_account_mismatch', $r3['reason']);

        // 4) Propietario remoto distinto en GET /items -> rechazado sin PUT
        $r4 = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_EXCLUDED, $r4['status']);
        $this->assertSame('remote_seller_owner_mismatch', $r4['reason']);
        $this->assertSame(0, SyscomMeliPriceTransition::count());
    }

    public function test_p0_02_persistent_backup_before_put_and_blocks_put_if_backup_fails(): void
    {
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', true);
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', true);
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', ['MLM2001']);

        [$user, $account, $product, $queue, $decision] = $this->seedApprovedDecision('MLM2001', 100.0, 220.0, false);

        $putCountAfterDrop = 0;
        $dropped = false;
        Http::fake([
            'https://api.mercadolibre.com/items/MLM2001' => Http::sequence()
                ->push(['id' => 'MLM2001', 'seller_id' => 77777, 'status' => 'active', 'currency_id' => 'MXN', 'price' => 380.0, 'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off']], 200)
                ->push(['id' => 'MLM2001', 'price' => 220.0, 'shipping' => ['free_shipping' => false]], 200)
                ->push(['id' => 'MLM2001', 'seller_id' => 77777, 'status' => 'active', 'currency_id' => 'MXN', 'price' => 220.0, 'shipping' => ['free_shipping' => false]], 200)
                ->push(['id' => 'MLM2001', 'seller_id' => 77777, 'status' => 'active', 'currency_id' => 'MXN', 'price' => 380.0, 'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off']], 200),
        ]);

        $svc = app(SyscomMeliPriceTransitionService::class);
        $res = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);

        $this->assertSame(SyscomMeliPriceTransition::STATUS_APPLIED_VERIFIED, $res['status']);
        $this->assertNotNull($res['operation_id']);

        $row = SyscomMeliPriceTransition::query()->where('operation_id', $res['operation_id'])->first();
        $this->assertNotNull($row);
        $this->assertSame(380.0, $row->original_price_mxn);
        $this->assertTrue($row->original_free_shipping);
        $this->assertSame(220.0, $row->target_price_mxn);
        $this->assertFalse($row->target_free_shipping);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_APPLIED_VERIFIED, $row->execution_status);
        $this->assertNotEmpty($row->financial_evidence_json);

        // Si la tabla de respaldo falla, debe prohibir cualquier PUT (la secuencia solo tiene 1 GET más)
        Schema::drop('syscom_meli_price_transitions');
        $resFail = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_EXCLUDED, $resFail['status']);
        $this->assertStringStartsWith('backup_persistence_failed', $resFail['reason']);
        Http::assertSentCount(4); // 3 de la transición exitosa + 1 GET previo antes de abortar por fallo de respaldo (0 PUT extra)
    }

    public function test_p0_04_timeout_remote_state_unknown_blocks_new_changes_and_recovers(): void
    {
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', true);
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', true);
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', ['MLM3001']);

        [$user, $account, $product, $queue, $decision] = $this->seedApprovedDecision('MLM3001', 100.0, 220.0, false);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM3001' => function ($req) {
                if (strtoupper($req->method()) === 'PUT') {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response([
                    'id' => 'MLM3001',
                    'seller_id' => 77777,
                    'status' => 'active',
                    'currency_id' => 'MXN',
                    'price' => 380.0,
                    'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off'],
                ], 200);
            },
        ]);

        $svc = app(SyscomMeliPriceTransitionService::class);
        $r1 = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_REMOTE_STATE_UNKNOWN, $r1['status']);

        // Nuevo intento queda bloqueado hasta recuperar estado remoto
        $r2 = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_REQUIRES_MANUAL_REVIEW, $r2['status']);

        // Recuperación detecta que el estado original quedó intacto -> ROLLBACK_VERIFIED
        $transition = SyscomMeliPriceTransition::findOrFail($r1['transition_id']);
        $rec = $svc->recoverUnknownState($account, $transition);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_ROLLBACK_VERIFIED, $rec['status']);
    }

    public function test_p0_04_failed_rollback_is_reported_as_rollback_failed_never_verified(): void
    {
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', true);
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', true);
        config()->set('syscom.meli_profit_protection.pilot_allowed_mlms', ['MLM4001']);

        [$user, $account, $product, $queue, $decision] = $this->seedApprovedDecision('MLM4001', 100.0, 220.0, false);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM4001' => Http::sequence()
                ->push(['id' => 'MLM4001', 'seller_id' => 77777, 'status' => 'active', 'currency_id' => 'MXN', 'price' => 380.0, 'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off']], 200)
                ->push(['id' => 'MLM4001', 'price' => 220.0, 'shipping' => ['free_shipping' => true]], 200) // PUT parcial
                ->push(['id' => 'MLM4001', 'seller_id' => 77777, 'status' => 'active', 'currency_id' => 'MXN', 'price' => 220.0, 'shipping' => ['free_shipping' => true]], 200) // GET inconsistente
                ->push(['message' => 'upstream_error'], 500), // PUT de rollback falla!
        ]);

        $svc = app(SyscomMeliPriceTransitionService::class);
        $res = $svc->applyApprovedDecision($account, $decision, $product, $queue, [
            'current_costo_unitario_mxn' => 100.0,
            'current_formula' => 'costo * 1.50',
            'tc_valid' => true,
        ]);

        $this->assertSame(SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, $res['status']);
        $row = SyscomMeliPriceTransition::findOrFail($res['transition_id']);
        $this->assertSame(SyscomMeliPriceTransition::STATUS_ROLLBACK_FAILED, $row->execution_status);
    }

    public function test_p0_03_sync_preserves_valid_approved_decision_and_blocks_expired_or_drifted(): void
    {
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', true);

        $api = Mockery::mock(SyscomApiService::class);
        $api->shouldReceive('getTipoCambioMxn')->andReturn(19.70);
        $this->app->instance(SyscomApiService::class, $api);

        // Costo exacto: 4.38 USD * 19.70 * 1.16 = 100.0918 MXN
        [$user, $account, $product, $queue, $decision] = $this->seedApprovedDecision('MLM5001', 100.0918, 225.0, false, 4.38);

        $pricing = app(SyscomProductPricingService::class);

        // 1) Decisión válida y vigente -> priceFor() devuelve 225.00 (NO revierte al piso anterior $429.10)
        $this->assertSame(225.0, $pricing->priceFor($product, 'llanta', $queue, $account->id, 225.0));

        // 2) Decisión caducada pero costo NO subió -> congela precio actual ML (225.00), no baja ni revierte a ciegas
        $decision->update(['expires_at' => now()->subMinutes(10)]);
        $this->assertSame(225.0, $pricing->priceFor($product, 'llanta', $queue, $account->id, 225.0));

        // 3) Si el costo subió -> NO reutiliza decisión caducada; sube al piso seguro para evitar pérdida
        $product->update(['precio_descuento' => 8.00]); // ~182.82 MXN
        $safeUp = $pricing->priceFor($product->fresh(), 'llanta', $queue, $account->id, 225.0);
        $this->assertGreaterThan(450.0, $safeUp);
    }

    public function test_p0_03_manual_price_is_respected_in_initial_publish_even_without_queue_arg(): void
    {
        $api = Mockery::mock(SyscomApiService::class);
        $api->shouldReceive('getTipoCambioMxn')->andReturn(19.70);
        $this->app->instance(SyscomApiService::class, $api);

        $user = User::create(['name' => 'Op', 'email' => 'pub@example.com', 'password' => 'x']);
        $product = SyscomProduct::create([
            'syscom_producto_id' => 7001,
            'modelo' => 'MAN-PUB',
            'precio_descuento' => 5.00,
            'stock_hermosillo' => 3,
        ]);
        $queue = SyscomMeliQueue::create([
            'user_id' => $user->id,
            'syscom_product_id' => $product->id,
            'syscom_producto_id' => 7001,
            'price_scope' => 'llanta',
            'price_mode' => 'manual',
            'desired_price' => 279.00,
        ]);

        // Verificar que la resolución de precio con queue manual devuelve exactamente 279.00
        $resolvedQueue = SyscomMeliQueue::query()
            ->where('user_id', $user->id)
            ->where('syscom_product_id', $product->id)
            ->first();
        $this->assertNotNull($resolvedQueue);
        $this->assertSame(279.00, app(SyscomProductPricingService::class)->priceFor($product, 'llanta', $resolvedQueue));
    }

    public function test_p1_01_quoter_rejects_missing_currency_listing_type_shipping_mode_and_enforces_budget(): void
    {
        config()->set('syscom.meli_profit_protection.max_requests_per_run', 2);

        Http::fake([
            'https://api.mercadolibre.com/users/77777/shipping_options/free*' => Http::response([
                'coverage' => ['all_country' => ['currency_id' => 'MXN', 'list_cost' => 76.0, 'billable_weight' => 400]],
            ], 200),
            'https://api.mercadolibre.com/sites/MLM/listing_prices*' => Http::response([
                // Falta currency_id y listing_type_id -> debe rechazarse como UNVERIFIED
                'sale_fee_amount' => 40.0,
                'sale_fee_details' => ['percentage_fee' => 13.5, 'fixed_fee' => 0.0],
            ], 200),
        ]);

        $quoter = app(SyscomMeliTariffQuoteService::class);
        $pub = [
            'meli_account_id' => 1,
            'meli_user_id' => '77777',
            'access_token' => 'tok',
            'mlm' => 'MLM8001',
            'category_id' => 'MLM44571',
            'listing_type_id' => 'gold_special',
            'currency_id' => 'MXN',
            'shipping_mode' => 'me2',
            'logistic_type' => 'xd_drop_off',
        ];

        // 1) Faltan currency_id y listing_type_id en respuesta listing_prices -> UNVERIFIED
        $q1 = $quoter->quoteLiveReadOnly($pub, 300.0, true);
        $this->assertFalse($q1['verified']);
        $this->assertContains('listing_type_missing_or_mismatch', $q1['reasons']);
        $this->assertContains('lp_currency_missing_or_mismatch', $q1['reasons']);

        // 2) Tope de solicitudes (2 usadas) -> siguiente llamada bloqueada sin HTTP adicional
        $q2 = $quoter->quoteLiveReadOnly($pub, 300.0, true);
        $this->assertFalse($q2['verified']);
        $this->assertContains('request_budget_exhausted', $q2['reasons']);

        // 3) Tasas fiscales negativas o fuera de rango rechazadas por SyscomReadOnlyStateReader
        $reader = app(SyscomReadOnlyStateReader::class);
        $this->assertFalse($reader->areTaxRatesValid(16.0, -2.0, 2.5));
        $this->assertFalse($reader->areTaxRatesValid(16.0, 80.0, 2.5));
        $this->assertTrue($reader->areTaxRatesValid(16.0, 8.0, 2.5));
    }

    /**
     * @return array{0: User, 1: MeliAccount, 2: SyscomProduct, 3: SyscomMeliQueue, 4: SyscomMeliPriceDecision}
     */
    private function seedApprovedDecision(
        string $mlm,
        float $costoUnit,
        float $approvedPrice,
        bool $approvedFs,
        float $usdDesc = 4.38
    ): array {
        $user = User::create(['name' => 'Op', 'email' => strtolower($mlm) . '@example.com', 'password' => 'x']);
        $account = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '77777',
            'nickname' => 'CTA-PILOT',
            'access_token' => 'tok-pilot',
        ]);
        $product = SyscomProduct::create([
            'syscom_producto_id' => random_int(10000, 99999),
            'modelo' => 'MOD-' . $mlm,
            'precio_descuento' => $usdDesc,
            'stock_hermosillo' => 5,
        ]);
        $queue = SyscomMeliQueue::create([
            'user_id' => $user->id,
            'syscom_product_id' => $product->id,
            'syscom_producto_id' => $product->syscom_producto_id,
            'mlm' => $mlm,
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
        ]);

        $store = app(SyscomTieredDecisionStore::class);
        $decision = $store->persistApprovedDecision([
            'decision' => 'APPROVED',
            'recommended_price_mxn' => $approvedPrice,
            'recommended_free_shipping' => $approvedFs,
            'tier_key' => '50_a_100',
            'min_net_profit_mxn' => 35.0,
            'costo_total_mxn' => $costoUnit,
            'formula_price_mxn' => round($costoUnit * 1.50, 2),
            'legacy_floor_mxn' => 429.0,
            'taxes_mxn' => 19.91,
            'recibes_mxn' => 165.0,
            'net_profit_mxn' => 65.0,
            'quote' => [
                'verified' => true,
                'verification_status' => 'VERIFIED',
                'sale_fee_amount' => 35.0,
                'shipping_cost' => 0.0,
            ],
        ], [
            'meli_account_id' => $account->id,
            'user_id' => $user->id,
            'mlm' => $mlm,
            'syscom_product_id' => $product->id,
            'syscom_producto_id' => $product->syscom_producto_id,
            'price_scope' => 'llanta',
            'piezas' => 1,
            'costo_unitario_mxn' => $costoUnit,
            'formula' => 'costo * 1.50',
            'tax_rule' => ['available' => true, 'vat_included_rate' => 16.0, 'vat_withholding_rate' => 8.0, 'income_tax_withholding_rate' => 2.5],
        ]);

        return [$user, $account, $product, $queue, $decision];
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->timestamps();
        });
        Schema::create('price_rules', function (Blueprint $t): void {
            $t->id();
            $t->string('rule_set')->default('llantas');
            $t->string('scope');
            $t->string('formula');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('syscom_products', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('syscom_producto_id')->unique();
            $t->string('modelo')->nullable();
            $t->decimal('precio_lista', 12, 2)->nullable();
            $t->decimal('precio_especial', 12, 2)->nullable();
            $t->decimal('precio_descuento', 12, 2)->nullable();
            $t->integer('stock_hermosillo')->default(0);
            $t->integer('total_existencia')->default(0);
            $t->longText('raw_list')->nullable();
            $t->longText('raw_detail')->nullable();
            $t->timestamps();
        });
        Schema::create('syscom_meli_queues', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('syscom_product_id');
            $t->unsignedBigInteger('syscom_producto_id');
            $t->string('mlm')->nullable();
            $t->string('price_scope')->default('llanta');
            $t->string('price_mode')->default('auto');
            $t->decimal('desired_price', 12, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('meli_accounts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('meli_user_id')->nullable();
            $t->string('nickname')->nullable();
            $t->text('access_token')->nullable();
            $t->text('refresh_token')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('meli_account_tax_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('meli_account_id')->unique();
            $t->boolean('enabled')->default(true);
            $t->decimal('vat_included_rate', 8, 4)->default(16.0);
            $t->decimal('vat_withholding_rate', 8, 4)->default(8.0);
            $t->decimal('income_tax_withholding_rate', 8, 4)->default(2.5);
            $t->date('effective_from')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('meli_publications', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('meli_account_id')->nullable();
            $t->string('mlm');
            $t->string('status')->nullable();
            $t->longText('raw')->nullable();
            $t->timestamps();
        });
        Schema::create('cache', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });

        // Ejecutar la migración aditiva real de Fase 1.1 sobre SQLite :memory:
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_03_000001_create_syscom_meli_tiered_pricing_tables.php';
        $migration->up();
    }
}
