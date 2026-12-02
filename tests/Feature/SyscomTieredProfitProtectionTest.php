<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PriceRule;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use App\Services\Syscom\SyscomMeliPriceTransitionService;
use App\Services\Syscom\SyscomMeliTariffQuoteService;
use App\Services\Syscom\SyscomReadOnlyStateReader;
use App\Services\Syscom\SyscomTieredPriceResolver;
use App\Services\Syscom\SyscomTieredProfitConfig;
use App\Services\SyscomApiService;
use App\Services\SyscomProductPricingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

class SyscomTieredProfitProtectionTest extends TestCase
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

        // Configuración exacta de producción (commit 730cb7c) + flags en false por defecto
        config()->set('syscom.tc_kind', 'preferencial');
        config()->set('syscom.tc_fallback', 17.5);
        config()->set('syscom.iva_pct', 16);
        config()->set('syscom.costo_base', 'especial');
        config()->set('syscom.meli_public_price_floor_mxn', 0);
        config()->set('syscom.meli_public_price_min_above_cost_mxn', 0);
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
        config()->set('syscom.meli_profit_protection.rate_limit_sleep_ms', 0);
        config()->set('syscom.meli_profit_protection.max_consecutive_http_errors', 3);

        $this->createTestSchema();
        $this->seedProductionFormulas();
    }

    protected function tearDown(): void
    {
        foreach ([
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

    public function test_feature_flags_default_disabled_and_preserve_production_behavior_and_three_formulas(): void
    {
        $cfg = app(SyscomTieredProfitConfig::class);
        $this->assertFalse($cfg->isTieredProfitEnabled());
        $this->assertFalse($cfg->isFixMultiPieceCostFloorEnabled());
        $this->assertFalse($cfg->isBuyerShippingUnderThresholdAllowed());

        $api = Mockery::mock(SyscomApiService::class);
        $api->shouldReceive('getTipoCambioMxn')->andReturn(19.70);
        $this->app->instance(SyscomApiService::class, $api);

        $pricing = app(SyscomProductPricingService::class);

        // Producto de costo alto donde domina la fórmula (llanta: costo * 1.50)
        $pHigh = SyscomProduct::create([
            'syscom_producto_id' => 1001,
            'modelo' => 'HIGH-1',
            'precio_descuento' => 100.00, // 100 * 19.70 * 1.16 = 2285.20 MXN
        ]);
        $this->assertSame(3427.80, $pricing->priceFor($pHigh, 'llanta'));
        $this->assertSame(6170.04, $pricing->priceFor($pHigh, 'par'));     // (2285.20 * 2) * 1.35
        $this->assertSame(11883.04, $pricing->priceFor($pHigh, 'juego4')); // (2285.20 * 4) * 1.30

        // Producto de costo $500.00 MXN (21.88 USD * 19.70 * 1.16 = 500.0018 MXN por cast decimal:2):
        // con flag OFF, par y juego4 conservan comportamiento productivo previo (piso de 1 pz)
        $pMid = SyscomProduct::create([
            'syscom_producto_id' => 1002,
            'modelo' => 'MID-500',
            'precio_descuento' => 21.88,
        ]);
        $this->assertSame(1350.00, $pricing->priceFor($pMid, 'par'));
        $this->assertSame(2600.01, $pricing->priceFor($pMid, 'juego4'));

        // Confirmar que price_rules no fueron alterados
        $this->assertSame('costo * 1.50', PriceRule::where('rule_set', 'syscom')->where('scope', 'llanta')->value('formula'));
        $this->assertSame('(costo * 2) * 1.35', PriceRule::where('rule_set', 'syscom')->where('scope', 'par')->value('formula'));
        $this->assertSame('(costo * 4) * 1.30', PriceRule::where('rule_set', 'syscom')->where('scope', 'juego4')->value('formula'));
    }

    public function test_multi_piece_cost_floor_flag_fixes_par_and_juego4_without_altering_formulas(): void
    {
        config()->set('syscom.meli_profit_protection.fix_multi_piece_cost_floor', true);

        $api = Mockery::mock(SyscomApiService::class);
        $api->shouldReceive('getTipoCambioMxn')->andReturn(19.70);
        $this->app->instance(SyscomApiService::class, $api);

        $pricing = app(SyscomProductPricingService::class);
        $pMid = SyscomProduct::create([
            'syscom_producto_id' => 1003,
            'modelo' => 'MID-500-FIX',
            'precio_descuento' => 21.88,
        ]);

        // par: costo total = 1000.0036 -> piso = (1000.0036 + 100 + 150) / 0.81587 = 1532.11
        $this->assertSame(1532.11, $pricing->priceFor($pMid, 'par'));
        // juego4: costo total = 2000.0072 -> piso = (2000.0072 + 100 + 150) / 0.81587 = 2757.80
        $this->assertSame(2757.80, $pricing->priceFor($pMid, 'juego4'));
    }

    public function test_manual_prices_are_always_preserved(): void
    {
        $api = Mockery::mock(SyscomApiService::class);
        $api->shouldReceive('getTipoCambioMxn')->andReturn(19.70);
        $this->app->instance(SyscomApiService::class, $api);

        $p = SyscomProduct::create(['syscom_producto_id' => 1004, 'modelo' => 'MAN-1', 'precio_descuento' => 5.0]);
        $q = new SyscomMeliQueue(['price_mode' => 'manual', 'desired_price' => 249.50]);

        $this->assertSame(249.50, app(SyscomProductPricingService::class)->priceFor($p, 'llanta', $q));

        $resolver = app(SyscomTieredPriceResolver::class);
        $res = $resolver->resolve($this->baseResolverCtx([
            'is_manual' => true,
            'manual_price_mxn' => 249.50,
            'current_ml_price_mxn' => 249.50,
        ]), static fn () => ['verified' => true]);

        $this->assertSame('MANUAL_PRESERVED', $res['decision']);
        $this->assertFalse($res['allowed_to_reduce']);
        $this->assertSame(249.50, $res['recommended_price_mxn']);
    }

    public function test_cost_tier_boundaries_have_no_gaps_and_invalid_config_is_rejected(): void
    {
        $cfg = app(SyscomTieredProfitConfig::class);

        $this->assertSame(25.0, $cfg->minNetProfitForTotalCost(50.00));
        $this->assertSame(35.0, $cfg->minNetProfitForTotalCost(50.0001));
        $this->assertSame(35.0, $cfg->minNetProfitForTotalCost(100.00));
        $this->assertSame(50.0, $cfg->minNetProfitForTotalCost(100.0001));
        $this->assertSame(50.0, $cfg->minNetProfitForTotalCost(250.00));
        $this->assertSame(70.0, $cfg->minNetProfitForTotalCost(250.0001));
        $this->assertSame(70.0, $cfg->minNetProfitForTotalCost(500.00));
        $this->assertSame(85.0, $cfg->minNetProfitForTotalCost(500.0001));
        $this->assertSame(85.0, $cfg->minNetProfitForTotalCost(1000.00));
        $this->assertSame(100.0, $cfg->minNetProfitForTotalCost(1000.0001));

        config()->set('syscom.meli_profit_protection.tiers_json', '[{"max_cost_mxn":100,"min_net_profit_mxn":20},{"max_cost_mxn":50,"min_net_profit_mxn":30}]');
        $this->expectException(InvalidArgumentException::class);
        $cfg->validatedTiers();
    }

    public function test_tariff_boundaries_post_max_revalidation_safe_rounding_and_no_double_counting(): void
    {
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', true);
        $resolver = app(SyscomTieredPriceResolver::class);

        // Simula tarifa real escalonada: <99 fijo $25, 99-148.99 fijo $30, 149-298.99 fijo $37 (incluidos en sale_fee_amount), >=299 envio $76 y fijo $0
        $quoteProvider = static function (float $price, bool $fs): array {
            $pct = 13.5;
            if ($price < 299.0 && ! $fs) {
                $fixed = $price < 99.0 ? 25.0 : ($price < 149.0 ? 30.0 : 37.0);
                $saleFee = round($price * ($pct / 100.0) + $fixed, 2);
                $ship = 0.0;
            } else {
                $fixed = 0.0;
                $saleFee = round($price * ($pct / 100.0), 2);
                $ship = 76.0;
            }

            return [
                'verified' => true,
                'verification_status' => 'VERIFIED',
                'reasons' => [],
                'candidate_price' => $price,
                'free_shipping' => $fs,
                'sale_fee_amount' => $saleFee,
                'percentage_fee' => $pct,
                'fixed_fee_info' => $fixed, // Ya incluido en sale_fee_amount -> NO debe restarse dos veces
                'financing_addon_info' => 0.0,
                'shipping_cost' => $ship,
                'billable_weight' => 500.0,
            ];
        };

        // Caso 1: económico $30 MXN (< $50 -> min_profit $25), redondeo seguro al centavo
        $r1 = $resolver->resolve($this->baseResolverCtx([
            'costo_unitario_mxn' => 30.0,
            'formula_price_mxn' => 45.0,
        ]), $quoteProvider);
        $this->assertSame('APPROVED', $r1['decision']);
        $this->assertFalse($r1['recommended_free_shipping']);
        $this->assertGreaterThanOrEqual(25.0, $r1['net_profit_mxn']);
        $this->assertLessThan(299.0, $r1['recommended_price_mxn']);

        // Caso 2: cruce de frontera $299 (costo $200, formula = $300 >= $299 -> entra envio $76 -> revalidacion post-max!)
        $r2 = $resolver->resolve($this->baseResolverCtx([
            'costo_unitario_mxn' => 200.0,
            'formula_price_mxn' => 300.0,
        ]), $quoteProvider);
        $this->assertSame('APPROVED', $r2['decision']);
        $this->assertTrue($r2['recommended_free_shipping']);
        $this->assertGreaterThanOrEqual(300.0, $r2['recommended_price_mxn']);
        $this->assertGreaterThanOrEqual(50.0, $r2['net_profit_mxn']);

        // Caso 3: verificar que fixed_fee_info NO se restó dos veces
        $expectedRecibes = round($r1['recommended_price_mxn'] - $r1['quote']['sale_fee_amount'] - $r1['quote']['shipping_cost'] - $r1['taxes_mxn'], 2);
        $this->assertSame($expectedRecibes, $r1['recibes_mxn']);
    }

    public function test_fail_closed_blocks_reduction_on_unverified_missing_tax_expired_tc_ambiguous_id(): void
    {
        $resolver = app(SyscomTieredPriceResolver::class);

        // 1) Perfil fiscal faltante
        $rTax = $resolver->resolve($this->baseResolverCtx([
            'tax_rule' => ['available' => false, 'vat_included_rate' => null, 'vat_withholding_rate' => null, 'income_tax_withholding_rate' => null],
        ]), static fn () => ['verified' => true]);
        $this->assertSame('BLOCKED_FREEZE_REDUCTION', $rTax['decision']);
        $this->assertContains('missing_account_tax_profile', $rTax['exclusion_reasons']);
        $this->assertSame(350.0, $rTax['recommended_price_mxn']); // congela precio actual

        // 2) TC caducado o fallback
        $rTc = $resolver->resolve($this->baseResolverCtx(['tc_valid' => false]), static fn () => ['verified' => true]);
        $this->assertSame('BLOCKED_FREEZE_REDUCTION', $rTc['decision']);
        $this->assertContains('expired_or_fallback_tc', $rTc['exclusion_reasons']);

        // 3) Identidad ambigua
        $rAmb = $resolver->resolve($this->baseResolverCtx(['identity_unique' => false]), static fn () => ['verified' => true]);
        $this->assertSame('BLOCKED_FREEZE_REDUCTION', $rAmb['decision']);
        $this->assertContains('ambiguous_publication_identity', $rAmb['exclusion_reasons']);

        // 4) Cotización UNVERIFIED
        $rUnv = $resolver->resolve($this->baseResolverCtx(), static fn () => [
            'verified' => false,
            'verification_status' => 'UNVERIFIED',
            'reasons' => ['billable_weight_invalid'],
        ]);
        $this->assertSame('BLOCKED_FREEZE_REDUCTION', $rUnv['decision']);
        $this->assertContains('billable_weight_invalid', $rUnv['exclusion_reasons']);
    }

    public function test_quoter_enforces_quantity_1_rejects_incomplete_200_and_handles_403_and_429(): void
    {
        $capturedUrls = [];
        Http::fake([
            'https://api.mercadolibre.com/users/12345/shipping_options/free*' => Http::sequence()
                // 1) HTTP 200 pero sin billable_weight -> debe ser UNVERIFIED (no confundir HTTP 200 con validacion)
                ->push(['coverage' => ['all_country' => ['currency_id' => 'MXN', 'list_cost' => 76.0]]], 200)
                // 2) HTTP 200 completo
                ->push(['coverage' => ['all_country' => ['currency_id' => 'MXN', 'list_cost' => 76.0, 'billable_weight' => 450]]], 200)
                // 3) HTTP 403
                ->push(['message' => 'forbidden'], 403)
                // 4) HTTP 429 repetido
                ->push(['message' => 'rate_limited'], 429, ['Retry-After' => '1'])
                ->push(['message' => 'rate_limited'], 429, ['Retry-After' => '1']),
            'https://api.mercadolibre.com/sites/MLM/listing_prices*' => function ($request) use (&$capturedUrls) {
                $capturedUrls[] = $request->url();

                return Http::response([
                    'listing_type_id' => 'gold_special',
                    'currency_id' => 'MXN',
                    'sale_fee_amount' => 40.50,
                    'sale_fee_details' => ['percentage_fee' => 13.5, 'fixed_fee' => 0.0, 'financing_add_on_fee' => 0.0],
                ], 200);
            },
        ]);

        $quoter = app(SyscomMeliTariffQuoteService::class);
        $pub = [
            'meli_account_id' => 1,
            'meli_user_id' => '12345',
            'access_token' => 'tok-test',
            'mlm' => 'MLM123456',
            'category_id' => 'MLM44571',
            'listing_type_id' => 'gold_special',
            'currency_id' => 'MXN',
            'shipping_mode' => 'me2',
            'logistic_type' => 'xd_drop_off',
        ];

        // 1) HTTP 200 incompleto (sin billable_weight) -> UNVERIFIED
        $q1 = $quoter->quoteLiveReadOnly($pub, 300.0, true);
        $this->assertFalse($q1['verified']);
        $this->assertSame('UNVERIFIED', $q1['verification_status']);
        $this->assertContains('billable_weight_invalid', $q1['reasons']);

        // 2) HTTP 200 completo -> VERIFIED y quantity=1 siempre
        $q2 = $quoter->quoteLiveReadOnly($pub, 300.0, true);
        $this->assertTrue($q2['verified']);
        $this->assertSame(76.0, $q2['shipping_cost']);
        $this->assertSame(40.5, $q2['sale_fee_amount']);
        $this->assertStringContainsString('quantity=1', $capturedUrls[1]);

        // 3) HTTP 403 -> UNVERIFIED sin renovar token
        $q3 = $quoter->quoteLiveReadOnly($pub, 300.0, true);
        $this->assertFalse($q3['verified']);
        $this->assertContains('ship_http_403', $q3['reasons']);

        // 4) HTTP 429 -> UNVERIFIED y abre circuit breaker tras 3 errores consecutivos
        $q4 = $quoter->quoteLiveReadOnly($pub, 300.0, true);
        $this->assertFalse($q4['verified']);
        $this->assertContains('ship_http_429', $q4['reasons']);
        $this->assertTrue($quoter->isCircuitOpen());
    }

    public function test_readonly_cache_reader_ignores_and_does_not_delete_expired_tc(): void
    {
        $expiredAt = time() - 600;
        DB::table('cache')->insert([
            'key' => 'laravel-cache-syscom.tc.preferencial',
            'value' => serialize(19.70),
            'expiration' => $expiredAt,
        ]);

        $reader = app(SyscomReadOnlyStateReader::class);
        $tc = $reader->readValidTipoCambio();

        $this->assertFalse($tc['valid']);
        $this->assertSame('fallback_WARN', $tc['source']);
        $this->assertSame('expired', $tc['status']);
        // Garantiza que NO se ejecutó DELETE sobre la tabla cache
        $this->assertSame(1, DB::table('cache')->where('key', 'laravel-cache-syscom.tc.preferencial')->count());
    }

    public function test_transition_joint_update_post_verification_rollback_and_concurrency_lock(): void
    {
        $svc = app(SyscomMeliPriceTransitionService::class);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM100' => Http::sequence()
                ->push(['id' => 'MLM100', 'status' => 'active', 'price' => 350.0, 'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off']], 200)
                ->push(['id' => 'MLM100', 'price' => 180.0, 'shipping' => ['free_shipping' => false]], 200)
                ->push(['id' => 'MLM100', 'status' => 'active', 'price' => 180.0, 'shipping' => ['free_shipping' => false]], 200),
            'https://api.mercadolibre.com/items/MLM200' => Http::sequence()
                ->push(['id' => 'MLM200', 'status' => 'active', 'price' => 350.0, 'shipping' => ['free_shipping' => true, 'mode' => 'me2', 'logistic_type' => 'xd_drop_off']], 200)
                ->push(['id' => 'MLM200', 'price' => 180.0, 'shipping' => ['free_shipping' => true]], 200) // PUT aceptado parcial
                ->push(['id' => 'MLM200', 'status' => 'active', 'price' => 180.0, 'shipping' => ['free_shipping' => true]], 200) // GET detecta inconsistencia
                ->push(['id' => 'MLM200', 'price' => 350.0, 'shipping' => ['free_shipping' => true]], 200) // PUT rollback
                ->push(['id' => 'MLM200', 'status' => 'active', 'price' => 350.0, 'shipping' => ['free_shipping' => true]], 200), // GET verifica rollback
        ]);

        // 1) Flags desactivados -> bloqueado sin llamar a ML
        $blocked = $svc->applyTransition(1, 'tok', 'MLM999', 180.0, false);
        $this->assertSame('BLOCKED', $blocked['status']);
        Http::assertNothingSent();

        // Activar flags para probar con mocks
        config()->set('syscom.meli_profit_protection.tiered_profit_enabled', true);
        config()->set('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', true);

        // 2) Transición exitosa conjunta + verificación GET posterior
        $ok = $svc->applyTransition(1, 'tok', 'MLM100', 180.0, false);
        $this->assertSame('APPLIED_VERIFIED', $ok['status']);
        $this->assertSame(350.0, $ok['backup']['original_price']);
        $this->assertTrue($ok['backup']['original_free_shipping']);
        $this->assertSame(180.0, $ok['verified_state']['price']);
        $this->assertFalse($ok['verified_state']['free_shipping']);

        // 3) Respuesta parcial/inconsistente (bajó precio < 299 pero dejó free_shipping=true) -> rollback automático inmediato
        $rb = $svc->applyTransition(1, 'tok', 'MLM200', 180.0, false);
        $this->assertSame('ROLLED_BACK', $rb['status']);
        $this->assertTrue($rb['rolled_back']);

        // 4) Protección de concurrencia: lock activo impide segunda transición simultánea
        $lock = Cache::lock('syscom:price-transition:1:MLM300', 60);
        $this->assertTrue($lock->get());
        try {
            $conc = $svc->applyTransition(1, 'tok', 'MLM300', 180.0, false);
            $this->assertSame('LOCKED_CONCURRENT', $conc['status']);
        } finally {
            $lock->release();
        }
    }

    public function test_simulation_command_has_zero_db_or_ml_writes_exports_csv_and_stays_under_memory_budget(): void
    {
        // Sembrar TC vigente, 1 cuenta con perfil fiscal, y 120 publicaciones para validar streaming/memoria
        DB::table('cache')->insert([
            'key' => 'laravel-cache-syscom.tc.preferencial',
            'value' => serialize(19.70),
            'expiration' => time() + 3600,
        ]);
        // Agregar una entrada caducada para confirmar que el comando NO la borra
        DB::table('cache')->insert([
            'key' => 'laravel-cache-expired.probe',
            'value' => serialize('old'),
            'expiration' => time() - 100,
        ]);

        DB::table('users')->insert(['id' => 1, 'name' => 'Op', 'email' => 'op@example.com', 'password' => 'x']);
        DB::table('meli_accounts')->insert(['id' => 10, 'user_id' => 1, 'meli_user_id' => '999', 'nickname' => 'CTA1', 'access_token' => 'tok']);
        DB::table('meli_account_tax_profiles')->insert([
            'meli_account_id' => 10,
            'enabled' => true,
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 2.5,
        ]);

        for ($i = 1; $i <= 120; $i++) {
            $pid = DB::table('syscom_products')->insertGetId([
                'syscom_producto_id' => 500000 + $i,
                'modelo' => "MOD-{$i}",
                'precio_descuento' => round(1.5 + ($i * 0.4), 2),
            ]);
            $mlm = "MLM900{$i}";
            DB::table('syscom_meli_queues')->insert([
                'user_id' => 1,
                'syscom_product_id' => $pid,
                'syscom_producto_id' => 500000 + $i,
                'mlm' => $mlm,
                'price_scope' => 'llanta',
                'price_mode' => $i === 1 ? 'manual' : 'auto',
                'desired_price' => $i === 1 ? 250.00 : null,
            ]);
            DB::table('meli_publications')->insert([
                'user_id' => 1,
                'meli_account_id' => 10,
                'mlm' => $mlm,
                'status' => 'active',
                'raw' => json_encode([
                    'price' => 350.00,
                    'currency_id' => 'MXN',
                    'category_id' => 'MLM44571',
                    'listing_type_id' => 'gold_special',
                    'shipping' => ['mode' => 'me2', 'logistic_type' => 'xd_drop_off', 'free_shipping' => true],
                ]),
            ]);
        }

        Http::fake();
        $csvPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'syscom_sim_test_' . uniqid('', true) . '.csv';

        try {
            $this->artisan('syscom:simulate-tiered-pricing', [
                '--account' => 10,
                '--limit' => 120,
                '--csv' => $csvPath,
            ])->assertExitCode(0);

            // Cero peticiones HTTP salientes sin --live-quotes (y nunca PUT/POST/DELETE)
            Http::assertNothingSent();
            // Entrada caducada en cache sigue intacta (cero DELETE)
            $this->assertSame(1, DB::table('cache')->where('key', 'laravel-cache-expired.probe')->count());
            // CSV exportado con encabezado + 120 filas
            $this->assertFileExists($csvPath);
            $lines = file($csvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->assertCount(121, $lines);
            $this->assertStringContainsString('MANUAL_PRESERVED', $lines[1]);
            // Pico de memoria bien por debajo de 128 MiB
            $this->assertLessThan(128.0, memory_get_peak_usage(true) / 1048576);
        } finally {
            @unlink($csvPath);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function baseResolverCtx(array $overrides = []): array
    {
        return array_merge([
            'costo_unitario_mxn' => 100.0,
            'piezas' => 1,
            'formula_price_mxn' => 150.0,
            'legacy_floor_mxn' => 428.99,
            'current_ml_price_mxn' => 350.0,
            'current_free_shipping' => true,
            'is_manual' => false,
            'manual_price_mxn' => null,
            'identity_unique' => true,
            'ml_status' => 'active',
            'currency_id' => 'MXN',
            'tc_valid' => true,
            'tax_rule' => [
                'available' => true,
                'vat_included_rate' => 16.0,
                'vat_withholding_rate' => 8.0,
                'income_tax_withholding_rate' => 2.5,
            ],
        ], $overrides);
    }

    private function createTestSchema(): void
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
    }

    private function seedProductionFormulas(): void
    {
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'llanta', 'formula' => 'costo * 1.50', 'active' => true]);
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'par', 'formula' => '(costo * 2) * 1.35', 'active' => true]);
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'juego4', 'formula' => '(costo * 4) * 1.30', 'active' => true]);
    }
}
