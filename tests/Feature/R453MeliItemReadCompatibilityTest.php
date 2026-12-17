<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\User;
use App\Services\Llantas\Meli\TireMeliCatalogService;
use App\Services\Llantas\Meli\TireMeliDiscoveryService;
use App\Services\Llantas\Meli\TireMeliItemReader;
use App\Services\Llantas\Meli\TireMeliSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R453MeliItemReadCompatibilityTest extends TestCase
{
    private User $user;

    private MeliAccount $primaryAccount;

    private MeliAccount $secondaryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('cache.default', 'array');
        config()->set('services.meli.client_id', 'test-client');
        config()->set('services.meli.client_secret', 'test-secret');

        Cache::flush();
        Sleep::fake();

        $this->createMinimalSchema();

        $this->user = new User();
        $this->user->forceFill([
            'id' => 4,
            'name' => 'Admin R453',
            'email' => 'r453@example.test',
            'password' => bcrypt('secret'),
        ])->save();

        $this->primaryAccount = MeliAccount::query()->create([
            'id' => 1,
            'user_id' => $this->user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'PRINCIPAL',
            'access_token' => 'APP_USR-secret-primary-token',
            'refresh_token' => 'TG-secret-primary-refresh',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->secondaryAccount = MeliAccount::query()->create([
            'id' => 2,
            'user_id' => $this->user->id,
            'meli_user_id' => '3546871162',
            'nickname' => 'SECUNDARIA',
            'access_token' => 'APP_USR-secret-secondary-token',
            'refresh_token' => 'TG-secret-secondary-refresh',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);
    }

    private function createMinimalSchema(): void
    {
        foreach ([
            'inventory_channel_links',
            'meli_publications',
            'meli_accounts',
            'producto_compuestos',
            'llantas',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->text('meli_access_token')->nullable();
            $table->text('meli_refresh_token')->nullable();
            $table->timestamp('meli_token_expires_at')->nullable();
            $table->string('meli_user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('meli_user_id');
            $table->string('nickname')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('llantas', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->index();
            $table->string('MLM')->nullable();
            $table->string('marca')->nullable();
            $table->string('modelo')->nullable();
            $table->string('medida')->nullable();
            $table->integer('stock')->default(0);
            $table->decimal('costo', 12, 2)->default(0);
            $table->decimal('precio_ML', 12, 2)->default(0);
            $table->string('price_mode')->default('auto');
            $table->timestamps();
        });

        Schema::create('producto_compuestos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('llanta_id')->nullable();
            $table->string('tipo')->default('par');
            $table->string('sku')->index();
            $table->string('MLM')->nullable();
            $table->integer('stock')->default(0);
            $table->decimal('precio_ML', 12, 2)->default(0);
            $table->string('price_mode')->default('auto');
            $table->timestamps();
        });

        Schema::create('meli_publications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('meli_account_id')->nullable();
            $table->string('sku')->nullable()->index();
            $table->string('mlm')->index();
            $table->string('source_mlm')->nullable();
            $table->string('status')->nullable();
            $table->json('sub_status')->nullable();
            $table->string('permalink')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->json('raw')->nullable();
            $table->string('category_id')->nullable();
            $table->json('pictures')->nullable();
            $table->boolean('is_current')->default(true);
            $table->timestamps();
        });

        Schema::create('inventory_channel_links', function (Blueprint $table): void {
            $table->id();
            $table->string('channel')->default('mercado_libre');
            $table->string('account_key')->nullable();
            $table->string('external_listing_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('stock_sync_enabled')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Casos 1, 2, 13 y 14:
     * - Piloto real: SKU 2255017MLSAFYM06, Llanta 4867, MLM6755620016, account 1, user_product_id MLMU6259986665.
     * - Alcance de 1 solo MLM usa lectura individual GET /items/MLM6755620016 directamente (nunca /items?ids=).
     * - Apply de descubrimiento vincula sin emitir PUT y preserva stock, costo, precio_ML, price_mode y confirmaciones previas.
     * - Sync conserva la protección de stock User Products (NO envía available_quantity).
     */
    public function test_pilot_single_mlm_uses_individual_read_links_cleanly_and_protects_user_product_stock(): void
    {
        $llanta = new Llanta();
        $llanta->forceFill([
            'id' => 4867,
            'sku' => '2255017MLSAFYM06',
            'MLM' => null,
            'stock' => 20,
            'costo' => 1120.50,
            'precio_ML' => 1768.21,
            'price_mode' => 'manual',
        ])->save();

        $multigetCalls = 0;
        $individualCalls = 0;
        $putCalls = [];

        Http::fake(function (Request $request) use (&$multigetCalls, &$individualCalls, &$putCalls) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, '/users/139184271/items/search')) {
                return Http::response([
                    'results' => ['MLM6755620016'],
                    'paging' => ['total' => 1],
                ], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                $multigetCalls++;

                return Http::response([
                    'message' => 'Resource deprecated - client no longer allowed to consume this resource.',
                    'error' => 'forbidden',
                    'status' => 403,
                ], 403);
            }

            if ($request->method() === 'GET' && str_contains($url, '/items/MLM6755620016')) {
                $individualCalls++;

                return Http::response([
                    'id' => 'MLM6755620016',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'sub_status' => [],
                    'available_quantity' => 1,
                    'price' => 1768.21,
                    'seller_custom_field' => null,
                    'user_product_id' => 'MLMU6259986665',
                    'tags' => ['user_product_listing', 'immediate_payment'],
                    'attributes' => [
                        ['id' => 'SELLER_SKU', 'value_name' => '2255017MLSAFYM06'],
                    ],
                    'shipping' => ['logistic_type' => 'cross_docking'],
                    'variations' => [],
                ], 200);
            }

            if ($request->method() === 'PUT') {
                $putCalls[] = $request->data();

                return Http::response(['id' => 'MLM6755620016'], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        // 1) Dry-run vía Artisan con filtro exacto --account=1 --sku=2255017MLSAFYM06 --mlm=MLM6755620016
        $dryCode = Artisan::call('llantas:meli-discover', [
            '--account' => '1',
            '--sku' => '2255017MLSAFYM06',
            '--mlm' => 'MLM6755620016',
            '--json' => true,
        ]);
        $this->assertSame(0, $dryCode);
        $dryJson = json_decode(Artisan::output(), true);
        $this->assertTrue($dryJson['ok']);
        $this->assertSame('success', $dryJson['outcome']);
        $this->assertSame(1, $dryJson['stats']['items_inspected']);
        $this->assertSame(1, $dryJson['stats']['linked_new']);
        $this->assertSame(0, $multigetCalls, 'Con 1 solo MLM debe preferir GET /items/{MLM} sin tocar /items?ids=');
        $this->assertSame(1, $individualCalls);
        $this->assertSame(0, MeliPublication::query()->count(), 'Dry-run no debe escribir meli_publications');
        $this->assertNull($llanta->fresh()->MLM, 'Dry-run no debe modificar llantas.MLM');

        // 2) Apply vía Artisan con el mismo filtro exacto
        $applyCode = Artisan::call('llantas:meli-discover', [
            '--apply' => true,
            '--account' => '1',
            '--sku' => '2255017MLSAFYM06',
            '--mlm' => 'MLM6755620016',
            '--json' => true,
        ]);
        $this->assertSame(0, $applyCode);
        $applyJson = json_decode(Artisan::output(), true);
        $this->assertTrue($applyJson['ok']);
        $this->assertSame('success', $applyJson['outcome']);
        $this->assertSame(1, $applyJson['stats']['linked_new']);
        $this->assertSame(0, $multigetCalls);
        $this->assertSame([], $putCalls, 'Discover --apply jamás debe emitir PUT a Mercado Libre');

        $llanta->refresh();
        $this->assertSame('MLM6755620016', $llanta->MLM);
        $this->assertSame(20, (int) $llanta->stock);
        $this->assertSame(1120.50, (float) $llanta->costo);
        $this->assertSame(1768.21, (float) $llanta->precio_ML);
        $this->assertSame('manual', $llanta->price_mode);

        // 3) Sync dry-run sobre MLM6755620016: protege stock User Products (selling_address) y no planifica available_quantity
        $sync = app(TireMeliSyncService::class)->sync([
            'apply' => false,
            'account' => '1',
            'skus' => ['2255017MLSAFYM06'],
            'mlms' => ['MLM6755620016'],
        ]);
        $this->assertTrue($sync['ok']);
        $this->assertSame('success', $sync['outcome']);
        $this->assertSame(1, $sync['stats']['evaluated']);
        $this->assertSame(1, $sync['stats']['multi_warehouse_protected']);
        $this->assertSame(0, $sync['stats']['would_update'], 'Precio ya coincide y stock User Product está protegido');
        $this->assertSame([], $putCalls);
    }

    /**
     * Caso 1: Lote (>1 MLM) recibe HTTP 403 Resource deprecated en multiget ->
     * hace fallback inmediato a GET /items/{MLM}, NO cuenta como auth_error,
     * y recuerda la deprecación para no volver a llamar /items?ids=... en lotes siguientes.
     */
    public function test_multiget_http_403_deprecated_falls_back_to_individual_reads_and_is_not_repeated(): void
    {
        foreach (['TIRE-B1', 'TIRE-B2', 'TIRE-B3', 'TIRE-B4'] as $sku) {
            Llanta::query()->create(['sku' => $sku, 'stock' => 10, 'precio_ML' => 1500.00]);
        }

        $multigetCalls = 0;
        $individualCalls = [];

        Http::fake(function (Request $request) use (&$multigetCalls, &$individualCalls) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, '/users/139184271/items/search')) {
                if (str_contains($url, 'scroll_id=SCR-2')) {
                    return Http::response(['results' => ['MLMB3', 'MLMB4'], 'scroll_id' => null], 200);
                }

                return Http::response(['results' => ['MLMB1', 'MLMB2'], 'scroll_id' => 'SCR-2'], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                $multigetCalls++;

                return Http::response([
                    'message' => 'Resource deprecated - client no longer allowed to consume this resource.',
                    'error' => 'forbidden',
                    'status' => 403,
                ], 403);
            }

            if ($request->method() === 'GET' && preg_match('#/items/(MLMB[1-4])$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
                $id = $m[1];
                $individualCalls[] = $id;
                $n = substr($id, -1);

                return Http::response([
                    'id' => $id,
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 5,
                    'price' => 1500.00,
                    'seller_custom_field' => "TIRE-B{$n}",
                ], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'mode' => 'scan',
        ]);

        $this->assertTrue($discover['ok']);
        $this->assertSame('success', $discover['outcome']);
        $this->assertSame(1, $multigetCalls, 'Multiget solo debe intentarse UNA vez antes de recordar deprecación');
        $this->assertSame(['MLMB1', 'MLMB2', 'MLMB3', 'MLMB4'], $individualCalls);
        $this->assertSame(4, $discover['stats']['linked_new']);
        $this->assertSame(0, $discover['stats']['auth_errors'], '403 Resource deprecated NO debe contarse como auth_error');
        $this->assertSame(1, $discover['stats']['deprecated_endpoint_fallbacks']);
        $this->assertTrue(Cache::get(TireMeliItemReader::multigetDeprecatedCacheKey(1)));

        // En Sync posterior sobre la misma cuenta, NO vuelve a intentar /items?ids=
        $sync = app(TireMeliSyncService::class)->sync([
            'apply' => false,
            'account' => '1',
        ]);
        $this->assertTrue($sync['ok']);
        $this->assertSame(4, $sync['stats']['evaluated']);
        $this->assertSame(1, $multigetCalls, 'Sync reutiliza la marca de deprecación y va directo a GET /items/{MLM}');
    }

    /**
     * Casos 3, 4, 5, 6 y 17:
     * - Rechazo de seller_id incorrecto, SKU incorrecto, MLM distinto al autorizado y conflicto con otra cuenta.
     * - Idempotencia y preservación de confirmaciones previas al revincular.
     */
    public function test_strict_identity_filters_reject_mismatches_and_preserve_prior_confirmations(): void
    {
        $llanta = Llanta::query()->create([
            'sku' => 'SKU-TARGET-01',
            'stock' => 15,
            'precio_ML' => 1900.00,
            'price_mode' => 'manual',
        ]);

        // Publicación perteneciente a cuenta 2 que NO debe ser sobrescrita desde cuenta 1
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => 2,
            'sku' => 'SKU-TARGET-01',
            'mlm' => 'MLMOTHERACC',
            'status' => 'active',
            'is_current' => true,
        ]);

        Http::fake(function (Request $request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/items/search')) {
                return Http::response([
                    'results' => ['MLMWRONGSELLER', 'MLMWRONGSKU', 'MLMUNAUTHORIZED', 'MLMOTHERACC', 'MLMGOOD01'],
                ], 200);
            }
            if (str_contains($url, '/items/MLMWRONGSELLER')) {
                return Http::response([
                    'id' => 'MLMWRONGSELLER',
                    'seller_id' => 999999999,
                    'status' => 'active',
                    'seller_custom_field' => 'SKU-TARGET-01',
                ], 200);
            }
            if (str_contains($url, '/items/MLMWRONGSKU')) {
                return Http::response([
                    'id' => 'MLMWRONGSKU',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'seller_custom_field' => 'SKU-DISTINTO-99',
                ], 200);
            }
            if (str_contains($url, '/items/MLMOTHERACC')) {
                return Http::response([
                    'id' => 'MLMOTHERACC',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'seller_custom_field' => 'SKU-TARGET-01',
                ], 200);
            }
            if (str_contains($url, '/items/MLMGOOD01')) {
                return Http::response([
                    'id' => 'MLMGOOD01',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 15,
                    'price' => 1900.00,
                    'seller_custom_field' => 'SKU-TARGET-01',
                ], 200);
            }

            return Http::response([], 404);
        });

        // 1) Seller incorrecto -> rechazado, 0 escrituras
        $rSeller = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'skus' => ['SKU-TARGET-01'],
            'mlms' => ['MLMWRONGSELLER'],
        ]);
        $this->assertSame(1, $rSeller['stats']['seller_mismatch']);
        $this->assertSame(0, $rSeller['stats']['linked_new']);
        $this->assertDatabaseMissing('meli_publications', ['mlm' => 'MLMWRONGSELLER']);

        // 2) SKU remoto distinto al filtro --sku -> rechazado, 0 escrituras
        $rSku = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'skus' => ['SKU-TARGET-01'],
            'mlms' => ['MLMWRONGSKU'],
        ]);
        $this->assertSame(1, $rSku['stats']['filtered_out_sku']);
        $this->assertSame(0, $rSku['stats']['linked_new']);
        $this->assertDatabaseMissing('meli_publications', ['mlm' => 'MLMWRONGSKU']);

        // 3) Conflicto con otra cuenta -> NO sobrescribe meli_account_id=2
        $rConflict = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'skus' => ['SKU-TARGET-01'],
            'mlms' => ['MLMOTHERACC'],
        ]);
        $this->assertSame(1, $rConflict['stats']['account_conflicts']);
        $this->assertSame(2, (int) MeliPublication::query()->where('mlm', 'MLMOTHERACC')->value('meli_account_id'));

        // 4) Filtro exacto MLMGOOD01 -> vincula SOLO MLMGOOD01 (omite MLMUNAUTHORIZED)
        $rGood = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'skus' => ['SKU-TARGET-01'],
            'mlms' => ['MLMGOOD01'],
        ]);
        $this->assertTrue($rGood['ok']);
        $this->assertSame(1, $rGood['stats']['linked_new']);
        $this->assertGreaterThanOrEqual(1, $rGood['stats']['filtered_out_mlm']);
        $this->assertDatabaseHas('meli_publications', ['mlm' => 'MLMGOOD01', 'meli_account_id' => 1]);
        $this->assertDatabaseMissing('meli_publications', ['mlm' => 'MLMUNAUTHORIZED']);

        // 5) Confirmación previa preservada + idempotencia sin duplicados al redescubrir
        $pub = MeliPublication::query()->where('mlm', 'MLMGOOD01')->firstOrFail();
        $pub->forceFill([
            'raw' => [
                'item' => ['id' => 'MLMGOOD01'],
                'tire_sync' => [
                    'confirmation_state' => TireMeliCatalogService::CONFIRMATION_CONFIRMED,
                    'confirmed_at' => '2026-12-16 10:00:00',
                    'confirmed_price' => 1900.00,
                    'confirmed_stock' => 15,
                ],
            ],
        ])->save();

        $rIdem = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'skus' => ['SKU-TARGET-01'],
            'mlms' => ['MLMGOOD01'],
        ]);
        $this->assertSame(0, $rIdem['stats']['linked_new']);
        $this->assertSame(1, $rIdem['stats']['linked_existing']);
        $this->assertSame(1, MeliPublication::query()->where('mlm', 'MLMGOOD01')->count());
        $meta = $pub->fresh()->raw['tire_sync'] ?? [];
        $this->assertSame(TireMeliCatalogService::CONFIRMATION_CONFIRMED, $meta['confirmation_state']);
        $this->assertSame('2026-12-16 10:00:00', $meta['confirmed_at']);
    }

    /**
     * Caso 7 (P0-02): Error HTTP 403 real de autorización (NO obsoleto).
     * - Devuelve ok=false, outcome=auth_error, partial_run=true, auth_errors=1 y exit code CLI = 1.
     * - Diagnóstico sanitizado incluye endpoint, mlm y account_id, sin filtrar tokens.
     */
    public function test_real_http_403_authorization_error_returns_failure_and_sanitized_diagnostics(): void
    {
        Llanta::query()->create(['sku' => 'SKU-AUTH-403', 'stock' => 10, 'precio_ML' => 1200.00]);

        Http::fake(function (Request $request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/items/search')) {
                return Http::response(['results' => ['MLMAUTH403']], 200);
            }
            if (str_contains($url, '/items/MLMAUTH403')) {
                return Http::response([
                    'message' => 'Caller is not allowed to access item with Bearer APP_USR-secret-primary-token',
                    'error' => 'forbidden',
                    'status' => 403,
                ], 403);
            }

            return Http::response([], 500);
        });

        $exitCode = Artisan::call('llantas:meli-discover', [
            '--account' => '1',
            '--sku' => 'SKU-AUTH-403',
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode, 'Error crítico 403 real con 0 ítems inspeccionados debe devolver exit code 1');
        $json = json_decode(Artisan::output(), true);
        $this->assertFalse($json['ok']);
        $this->assertSame('auth_error', $json['outcome']);
        $this->assertTrue($json['partial_run']);
        $this->assertSame('auth_error', $json['stopped_reason']);
        $this->assertSame(0, $json['stats']['items_inspected']);
        $this->assertSame(1, $json['stats']['auth_errors']);
        $this->assertSame(0, $json['stats']['deprecated_endpoint_fallbacks']);

        $issue = $json['issues'][0] ?? [];
        $this->assertSame('/items/MLMAUTH403', $issue['endpoint'] ?? null);
        $this->assertSame('MLMAUTH403', $issue['mlm'] ?? null);
        $this->assertSame(1, $issue['account_id'] ?? null);
        $this->assertStringNotContainsString('APP_USR-secret-primary-token', (string) ($issue['message'] ?? ''));
    }

    /**
     * Casos 8, 9, 10 y 11 (P0-03):
     * - HTTP 429 con Retry-After, agotamiento de presupuesto en lectura individual y fallo 5xx
     *   NUNCA pierden pendientes en checkpoint; 404 definitivo se descarta para evitar bucles infinitos.
     * - Recuperación posterior (--resume) completa todos los pendientes sin duplicar ni omitir ninguno.
     */
    public function test_checkpoints_never_drop_pending_ids_on_5xx_429_or_budget_and_recover_cleanly(): void
    {
        foreach (['REC-1', 'REC-2', 'REC-3'] as $sku) {
            Llanta::query()->create(['sku' => $sku, 'stock' => 10, 'precio_ML' => 1400.00]);
        }

        // Registrar pistas webhook para comprobar que no se borran si fallan
        TireMeliDiscoveryService::recordWebhookItemHint(1, 'MLMREC1');
        TireMeliDiscoveryService::recordWebhookItemHint(1, 'MLMREC404');
        TireMeliDiscoveryService::recordWebhookItemHint(1, 'MLMREC2');
        TireMeliDiscoveryService::recordWebhookItemHint(1, 'MLMREC3');

        // Marcar multiget como deprecado para probar lectura individual bajo presupuesto/errores
        Cache::put(TireMeliItemReader::multigetDeprecatedCacheKey(1), true, now()->addHours(24));

        $phase = 1;
        Http::fake(function (Request $request) use (&$phase) {
            $url = urldecode($request->url());
            if (str_contains($url, '/items/search')) {
                return Http::response(['results' => [], 'paging' => ['total' => 0]], 200);
            }
            if (str_contains($url, '/items/MLMREC1')) {
                return Http::response([
                    'id' => 'MLMREC1',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'seller_custom_field' => 'REC-1',
                ], 200);
            }
            if (str_contains($url, '/items/MLMREC404')) {
                return Http::response(['message' => 'Item not found'], 404);
            }
            if (str_contains($url, '/items/MLMREC2')) {
                if ($phase === 1) {
                    return Http::response(['message' => 'Upstream 503'], 503);
                }
                if ($phase === 2) {
                    return Http::response(['message' => 'Rate limited'], 429, ['Retry-After' => '30']);
                }

                return Http::response([
                    'id' => 'MLMREC2',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'seller_custom_field' => 'REC-2',
                ], 200);
            }
            if (str_contains($url, '/items/MLMREC3')) {
                return Http::response([
                    'id' => 'MLMREC3',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'seller_custom_field' => 'REC-3',
                ], 200);
            }

            return Http::response([], 404);
        });

        // Corrida 1: MLMREC1=200 (vinculado), MLMREC404=404 (definitivo, retirado), MLMREC2=503 (transitorio -> conservado con MLMREC3)
        $r1 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'mode' => 'recent',
            'resume' => true,
            'max_attempts' => 1,
        ]);
        $this->assertTrue($r1['partial_run']);
        $this->assertSame(1, $r1['stats']['linked_new']);
        $this->assertSame(1, $r1['stats']['server_errors']);

        $cpKey = TireMeliDiscoveryService::checkpointKey('recent', 1, substr(hash('sha256', '1|'), 0, 12));
        $cp1 = Cache::get($cpKey);
        $this->assertSame(['MLMREC2', 'MLMREC3'], $cp1['pending_ids'], 'MLMREC2 y MLMREC3 NO deben perderse ante 503; MLMREC404 sí se retira para evitar bucle infinito');
        $hintsAfter1 = Cache::get(TireMeliDiscoveryService::webhookHintKey(1));
        $this->assertSame(['MLMREC2', 'MLMREC3'], $hintsAfter1, 'Pistas webhook de ítems no procesados deben conservarse');

        // Corrida 2: MLMREC2 recibe HTTP 429 con Retry-After=30 (> max_retry_delay=5) -> detiene sin dormir 30s ni perder pendientes
        $phase = 2;
        $r2 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'mode' => 'recent',
            'resume' => true,
            'max_attempts' => 2,
            'max_retry_delay' => 5,
        ]);
        $this->assertSame('rate_limited_429', $r2['stopped_reason']);
        $this->assertSame('rate_limited', $r2['outcome']);
        $cp2 = Cache::get($cpKey);
        $this->assertSame(['MLMREC2', 'MLMREC3'], $cp2['pending_ids']);

        // Corrida 3: Agotamiento de presupuesto en lectura individual (max_requests=3: 2 search + 1 item = MLMREC2 OK, MLMREC3 pendiente)
        $phase = 3;
        $r3 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'mode' => 'recent',
            'resume' => true,
            'max_requests' => 3,
            'max_attempts' => 1,
        ]);
        $this->assertSame('max_requests_reached', $r3['stopped_reason']);
        $this->assertSame('budget_exhausted', $r3['outcome']);
        $this->assertSame(1, $r3['stats']['linked_new']);
        $this->assertDatabaseHas('meli_publications', ['mlm' => 'MLMREC2']);
        $cp3 = Cache::get($cpKey);
        $this->assertSame(['MLMREC3'], $cp3['pending_ids']);

        // Corrida 4: Recuperación final completa MLMREC3 y limpia checkpoint + pistas webhook
        $r4 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'mode' => 'recent',
            'resume' => true,
            'max_attempts' => 1,
        ]);
        $this->assertTrue($r4['ok']);
        $this->assertSame('success', $r4['outcome']);
        $this->assertSame(1, $r4['stats']['linked_new']);
        $this->assertDatabaseHas('meli_publications', ['mlm' => 'MLMREC3']);
        $this->assertNull(Cache::get($cpKey));
        $this->assertNull(Cache::get(TireMeliDiscoveryService::webhookHintKey(1)));
    }
}
