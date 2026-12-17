<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\InventoryChannelLink;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Models\User;
use App\Services\Llantas\Meli\TireMeliDiscoveryService;
use App\Services\Llantas\Meli\TireMeliSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R45TireMeliSyncTest extends TestCase
{
    private User $user;

    private MeliAccount $primaryAccount;

    private MeliAccount $secondaryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Cache::flush();

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('services.meli.pause_llantas_when_stock_equals', 1);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('meli_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('role')->default('admin');
            $table->timestamps();
        });

        Schema::create('meli_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('meli_user_id');
            $table->string('nickname')->nullable();
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('llantas', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->index();
            $table->string('marca')->nullable();
            $table->string('medida')->nullable();
            $table->text('descripcion')->nullable();
            $table->decimal('costo', 12, 2)->default(0);
            $table->decimal('precio_ML', 12, 2)->default(0);
            $table->string('title_familyname')->nullable();
            $table->string('MLM')->nullable();
            $table->integer('stock')->default(0);
            $table->string('price_mode')->default('auto');
            $table->timestamp('last_import_at')->nullable();
            $table->timestamp('price_locked_at')->nullable();
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->timestamps();
        });

        Schema::create('producto_compuestos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('llanta_id');
            $table->string('sku')->index();
            $table->string('tipo'); // par | juego4
            $table->integer('stock')->default(0);
            $table->text('descripcion')->nullable();
            $table->string('title_familyname')->nullable();
            $table->decimal('costo', 12, 2)->default(0);
            $table->decimal('precio_ML', 12, 2)->default(0);
            $table->string('MLM')->nullable();
            $table->string('price_mode')->default('auto');
            $table->timestamps();
        });

        Schema::create('meli_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('meli_account_id')->nullable();
            $table->string('sku')->index();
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

            $table->unique(['user_id', 'mlm']);
        });

        Schema::create('inventory_channel_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_product_id');
            $table->string('channel');
            $table->string('account_key')->nullable();
            $table->string('external_listing_id')->nullable();
            $table->string('external_variant_id')->nullable();
            $table->string('remote_user_product_id')->nullable();
            $table->string('identity_key');
            $table->boolean('is_active')->default(true);
            $table->boolean('stock_sync_enabled')->default(false);
            $table->timestamps();
        });

        $this->user = User::query()->create([
            'id' => 4,
            'name' => 'Operación Llantas',
            'email' => 'llantas@example.test',
            'password' => 'secret',
            'meli_id' => '139184271',
            'access_token' => 'token-primary',
            'expires_at' => now()->addHours(4),
        ]);

        $this->primaryAccount = MeliAccount::query()->create([
            'id' => 1,
            'user_id' => $this->user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'CUENTA_PRINCIPAL',
            'access_token' => 'token-primary',
            'refresh_token' => 'refresh-primary',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->secondaryAccount = MeliAccount::query()->create([
            'id' => 2,
            'user_id' => $this->user->id,
            'meli_user_id' => '3546871162',
            'nickname' => 'CUENTA_SECUNDARIA',
            'access_token' => 'token-secondary',
            'refresh_token' => 'refresh-secondary',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'inventory_channel_links',
            'meli_publications',
            'producto_compuestos',
            'llantas',
            'meli_accounts',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        DB::purge('sqlite');
        parent::tearDown();
    }

    /**
     * Caso 1 y 14: Reproducción exacta del caso real MLM6755620016 (SELLER_SKU con MLM local nulo,
     * cuenta principal 1 coincidencia, cuenta secundaria 0 coincidencias, available_quantity=1 vs stock=20).
     */
    public function test_reproduces_real_case_mlm6755620016_discover_and_sync(): void
    {
        $llanta = new Llanta();
        $llanta->id = 4867;
        $llanta->sku = '2255017MLSAFYM06';
        $llanta->stock = 20;
        $llanta->precio_ML = 1768.21;
        $llanta->MLM = null;
        $llanta->price_mode = 'auto';
        $llanta->save();

        $remoteItem = [
            'id' => 'MLM6755620016',
            'seller_id' => 139184271,
            'status' => 'active',
            'sub_status' => [],
            'available_quantity' => 1,
            'price' => 1768.21,
            'seller_custom_field' => null,
            'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-6755620016',
            'category_id' => 'MLM1234',
            'attributes' => [
                ['id' => 'SELLER_SKU', 'value_name' => '2255017MLSAFYM06'],
            ],
            'shipping' => ['logistic_type' => 'cross_docking'],
            'variations' => [],
        ];

        $putPayloads = [];

        Http::fake(function (Request $request) use ($remoteItem, &$putPayloads) {
            $url = $request->url();

            if ($request->method() === 'GET' && str_contains($url, '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLM6755620016']], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, '/users/3546871162/items/search')) {
                return Http::response(['results' => []], 200);
            }

            if ($request->method() === 'GET' && (str_contains($url, '/items/MLM6755620016') || str_contains($url, '/items?ids=MLM6755620016'))) {
                return Http::response(str_contains($url, '/items?ids=') ? [['code' => 200, 'body' => $remoteItem]] : $remoteItem, 200);
            }

            if ($request->method() === 'PUT' && str_contains($url, '/items/MLM6755620016')) {
                $putPayloads[] = $request->data();

                return Http::response(array_merge($remoteItem, $request->data()), 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        // 1) Discover con --apply
        $discover = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'skus' => ['2255017MLSAFYM06'],
        ]);

        $this->assertTrue($discover['ok']);
        $this->assertSame(1, $discover['stats']['linked_new']);
        $this->assertSame(1, $discover['stats']['legacy_mlm_populated']);
        $this->assertSame([], $putPayloads, 'discover nunca debe emitir PUT');

        $llanta->refresh();
        $this->assertSame('MLM6755620016', $llanta->MLM);
        $this->assertSame(20, (int) $llanta->stock, 'available_quantity=1 remoto no debe sobreescribir stock local');

        $pub = MeliPublication::query()->where('mlm', 'MLM6755620016')->first();
        $this->assertNotNull($pub);
        $this->assertSame(1, (int) $pub->meli_account_id);
        $this->assertSame('2255017MLSAFYM06', $pub->sku);

        // 2) Sync con --apply: debe enviar solo available_quantity=20 (precio 1768.21 ya coincide)
        $sync = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'skus' => ['2255017MLSAFYM06'],
        ]);

        $this->assertTrue($sync['ok']);
        $this->assertSame(1, $sync['stats']['updated']);
        $this->assertCount(1, $putPayloads);
        $this->assertSame(['available_quantity' => 20], $putPayloads[0]);
    }

    /**
     * Caso 2 y 3: Publicaciones aisladas en cuenta principal y cuenta secundaria.
     */
    public function test_supports_primary_and_secondary_accounts_independently(): void
    {
        Llanta::query()->create([
            'sku' => 'TIRE-MAIN-01',
            'stock' => 12,
            'precio_ML' => 1500.00,
        ]);
        Llanta::query()->create([
            'sku' => 'TIRE-SEC-02',
            'stock' => 8,
            'precio_ML' => 2100.50,
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/users/139184271/items/search')) {
                if (str_contains($url, 'TIRE-MAIN-01')) {
                    return Http::response(['results' => ['MLM100001']], 200);
                }

                return Http::response(['results' => []], 200);
            }

            if (str_contains($url, '/users/3546871162/items/search')) {
                if (str_contains($url, 'TIRE-SEC-02')) {
                    return Http::response(['results' => ['MLM200002']], 200);
                }

                return Http::response(['results' => []], 200);
            }

            if ($request->method() === 'GET' && (str_contains($url, '/items/MLM100001') || str_contains($url, '/items?ids=MLM100001'))) {
                $body = [
                    'id' => 'MLM100001',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 5,
                    'price' => 1500.00,
                    'seller_custom_field' => 'TIRE-MAIN-01',
                ];

                return Http::response(str_contains($url, '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }

            if ($request->method() === 'GET' && (str_contains($url, '/items/MLM200002') || str_contains($url, '/items?ids=MLM200002'))) {
                $body = [
                    'id' => 'MLM200002',
                    'seller_id' => 3546871162,
                    'status' => 'active',
                    'available_quantity' => 2,
                    'price' => 2000.00,
                    'attributes' => [['id' => 'SELLER_SKU', 'value_name' => 'TIRE-SEC-02']],
                ];

                return Http::response(str_contains($url, '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }

            if ($request->method() === 'PUT' && str_contains($url, '/items/MLM200002')) {
                return Http::response([
                    'id' => 'MLM200002',
                    'seller_id' => 3546871162,
                    'status' => 'active',
                    'available_quantity' => 8,
                    'price' => 2100.50,
                ], 200);
            }

            return Http::response(['results' => []], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover(['apply' => true]);
        $this->assertSame(2, $discover['stats']['linked_new']);

        $pubPrimary = MeliPublication::query()->where('mlm', 'MLM100001')->firstOrFail();
        $pubSecondary = MeliPublication::query()->where('mlm', 'MLM200002')->firstOrFail();

        $this->assertSame($this->primaryAccount->id, (int) $pubPrimary->meli_account_id);
        $this->assertSame($this->secondaryAccount->id, (int) $pubSecondary->meli_account_id);

        // Sincronizar solo cuenta secundaria (--account=2)
        $sync = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'account' => '2',
        ]);

        $this->assertSame(1, $sync['stats']['accounts_checked']);
        $this->assertSame(1, $sync['stats']['updated']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && str_contains($r->url(), '/items/MLM200002')
            && $r->hasHeader('Authorization', 'Bearer token-secondary')
            && $r->data() === ['price' => 2100.5, 'available_quantity' => 8]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), '/items/MLM100001'));
    }

    /**
     * Caso 4: Mismo SKU en múltiples publicaciones (misma cuenta o ambas cuentas) preservadas sin colisión.
     */
    public function test_preserves_multiple_publications_for_same_sku(): void
    {
        $llanta = Llanta::query()->create([
            'sku' => 'TIRE-MULTI-01',
            'stock' => 10,
            'precio_ML' => 1800.00,
            'MLM' => 'MLM300001',
        ]);

        Http::fake(function (Request $request) {
            $url = urldecode($request->url());

            if (str_contains($url, '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLM300001', 'MLM300002']], 200);
            }
            if (str_contains($url, '/users/3546871162/items/search')) {
                return Http::response(['results' => ['MLM300003']], 200);
            }
            if (str_contains($url, '/items?ids=MLM300001,MLM300002')) {
                return Http::response([
                    ['code' => 200, 'body' => ['id' => 'MLM300001', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'TIRE-MULTI-01']],
                    ['code' => 200, 'body' => ['id' => 'MLM300002', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'TIRE-MULTI-01']],
                ], 200);
            }
            if ($request->method() === 'GET' && (str_contains($url, '/items/MLM300003') || str_contains($url, '/items?ids=MLM300003'))) {
                $body = ['id' => 'MLM300003', 'seller_id' => 3546871162, 'status' => 'active', 'seller_custom_field' => 'TIRE-MULTI-01'];

                return Http::response(str_contains($url, '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }

            return Http::response([], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover(['apply' => true]);
        $this->assertSame(3, $discover['stats']['linked_new']);

        $pubs = MeliPublication::query()->where('sku', 'TIRE-MULTI-01')->where('is_current', true)->orderBy('mlm')->get();
        $this->assertCount(3, $pubs);
        $this->assertSame(['MLM300001', 'MLM300002', 'MLM300003'], $pubs->pluck('mlm')->all());

        // Legacy MLM se preserva sin sobreescribir
        $llanta->refresh();
        $this->assertSame('MLM300001', $llanta->MLM);
    }

    /**
     * Caso 5: Llantas individuales, pares (-2) y juegos de cuatro (-4) sin confusión.
     */
    public function test_distinguishes_individual_tires_pairs_and_sets_of_four(): void
    {
        $llanta = Llanta::query()->create([
            'sku' => '2055516TEST',
            'stock' => 12,
            'precio_ML' => 1200.00,
        ]);
        $par = ProductoCompuesto::query()->create([
            'llanta_id' => $llanta->id,
            'sku' => '2055516TEST-2',
            'tipo' => 'par',
            'stock' => 6,
            'precio_ML' => 2350.00,
        ]);
        $juego4 = ProductoCompuesto::query()->create([
            'llanta_id' => $llanta->id,
            'sku' => '2055516TEST-4',
            'tipo' => 'juego4',
            'stock' => 3,
            'precio_ML' => 4600.00,
            'price_mode' => 'manual',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/users/139184271/items/search')) {
                if (str_contains($url, 'seller_sku=2055516TEST-2')) {
                    return Http::response(['results' => ['MLM400002']], 200);
                }
                if (str_contains($url, 'seller_sku=2055516TEST-4')) {
                    return Http::response(['results' => ['MLM400004']], 200);
                }
                if (str_contains($url, 'seller_sku=2055516TEST')) {
                    return Http::response(['results' => ['MLM400001']], 200);
                }
            }
            if (str_contains($url, '/users/3546871162/items/search')) {
                return Http::response(['results' => []], 200);
            }

            if ($request->method() === 'GET' && (preg_match('#/items/(MLM[0-9]+)$#', (string) parse_url($url, PHP_URL_PATH), $m) || str_contains($url, '/items?ids='))) {
                $map = [
                    'MLM400001' => ['id' => 'MLM400001', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 5, 'price' => 1200.00, 'seller_custom_field' => '2055516TEST'],
                    'MLM400002' => ['id' => 'MLM400002', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 2350.00, 'seller_custom_field' => '2055516TEST-2'],
                    'MLM400004' => ['id' => 'MLM400004', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 1, 'price' => 4500.00, 'seller_custom_field' => '2055516TEST-4'],
                ];
                if (! str_contains($url, '/items?ids=')) {
                    $id = $m[1];

                    return isset($map[$id]) ? Http::response($map[$id], 200) : Http::response(['message' => 'Not Found'], 404);
                }
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $ids = explode(',', (string) ($q['ids'] ?? ''));
                $out = [];
                foreach ($ids as $id) {
                    if (isset($map[$id])) {
                        $out[] = ['code' => 200, 'body' => $map[$id]];
                    }
                }

                return Http::response($out, 200);
            }

            if ($request->method() === 'PUT') {
                return Http::response(array_merge([
                    'id' => basename((string) parse_url($url, PHP_URL_PATH)),
                    'status' => 'active',
                ], $request->data()), 200);
            }

            return Http::response([], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover(['apply' => true]);
        $this->assertSame(1, $discover['stats']['matched_llantas']);
        $this->assertSame(2, $discover['stats']['matched_compuestos']);
        $this->assertSame('MLM400001', $llanta->fresh()->MLM);
        $this->assertSame('MLM400002', $par->fresh()->MLM);
        $this->assertSame('MLM400004', $juego4->fresh()->MLM);

        $sync = app(TireMeliSyncService::class)->sync(['apply' => true]);
        $this->assertSame(3, $sync['stats']['updated']);

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), '/items/MLM400001') && $r->data() === ['available_quantity' => 12]);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), '/items/MLM400002') && $r->data() === ['available_quantity' => 6]);
        // Precio manual 4600.00 respetado intacto para juego4
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), '/items/MLM400004') && $r->data() === ['price' => 4600.0, 'available_quantity' => 3]);
    }

    /**
     * Caso 6: SKU ambiguo, inexistente, publicación sin SKU y conflicto entre SKU de producto y variación.
     */
    public function test_reports_ambiguous_unknown_missing_and_variation_conflict_skus_without_linking_or_writing(): void
    {
        $llanta = Llanta::query()->create(['sku' => 'AMBIG-01', 'stock' => 5, 'precio_ML' => 1000]);
        ProductoCompuesto::query()->create(['llanta_id' => $llanta->id, 'sku' => 'AMBIG-01', 'tipo' => 'par', 'stock' => 2, 'precio_ML' => 2000]);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/users/139184271/items/search')) {
                return Http::response([
                    'results' => ['MLM500001', 'MLM500002', 'MLM500003', 'MLM500004'],
                    'scroll_id' => null,
                ], 200);
            }
            if (str_contains($url, '/users/3546871162/items/search')) {
                return Http::response(['results' => [], 'scroll_id' => null], 200);
            }
            if (str_contains($url, '/items?ids=')) {
                return Http::response([
                    ['code' => 200, 'body' => ['id' => 'MLM500001', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'AMBIG-01']],
                    ['code' => 200, 'body' => ['id' => 'MLM500002', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'NO-EXISTE-99']],
                    ['code' => 200, 'body' => ['id' => 'MLM500003', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => null, 'attributes' => []]],
                    ['code' => 200, 'body' => [
                        'id' => 'MLM500004',
                        'seller_id' => 139184271,
                        'status' => 'active',
                        'seller_custom_field' => 'AMBIG-01',
                        'variations' => [
                            ['id' => 11, 'seller_custom_field' => 'OTRO-SKU-VAR'],
                        ],
                    ]],
                ], 200);
            }

            return Http::response([], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'scan',
        ]);

        $this->assertSame(0, $discover['stats']['linked_new']);
        $this->assertSame(1, $discover['stats']['ambiguous_sku']);
        $this->assertSame(1, $discover['stats']['unknown_sku']);
        $this->assertSame(1, $discover['stats']['missing_sku']);
        $this->assertSame(1, $discover['stats']['sku_conflicts']);
        $this->assertSame(0, MeliPublication::query()->count());
    }

    /**
     * Caso 7: Error HTTP 429 controlado limpiamente sin perder vínculos ni colapsar.
     */
    public function test_handles_http_429_gracefully_with_checkpoint(): void
    {
        Llanta::query()->create(['sku' => 'TIRE-429-A', 'stock' => 10, 'precio_ML' => 1500]);
        Llanta::query()->create(['sku' => 'TIRE-429-B', 'stock' => 10, 'precio_ML' => 1600]);

        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-429-A',
            'mlm' => 'MLM600001',
            'status' => 'active',
            'is_current' => true,
        ]);

        Http::fake(function () {
            return Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '0']);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'max_attempts' => 1,
        ]);
        $this->assertTrue($discover['ok']);
        $this->assertSame('rate_limited_429', $discover['stopped_reason']);
        $this->assertSame(1, $discover['stats']['rate_limited']);
        $this->assertNotNull(Cache::get(TireMeliDiscoveryService::checkpointKey('sku', 1, 'default')));
        $this->assertTrue((bool) MeliPublication::query()->where('mlm', 'MLM600001')->value('is_current'));

        $sync = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'max_attempts' => 1,
            'resume' => true,
        ]);
        $this->assertTrue($sync['ok']);
        $this->assertSame('rate_limited_429', $sync['stopped_reason']);
        $this->assertSame(1, $sync['stats']['rate_limited']);
    }

    /**
     * Caso 8: Publicaciones FULL (protege stock, permite precio) y variaciones (omite PUT top-level).
     */
    public function test_protects_full_stock_and_skips_variations(): void
    {
        Llanta::query()->create(['sku' => 'TIRE-FULL-01', 'stock' => 15, 'precio_ML' => 2500.00]);
        Llanta::query()->create(['sku' => 'TIRE-VAR-01', 'stock' => 9, 'precio_ML' => 1900.00]);

        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-FULL-01',
            'mlm' => 'MLM700001',
            'status' => 'active',
            'is_current' => true,
        ]);
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-VAR-01',
            'mlm' => 'MLM700002',
            'status' => 'active',
            'is_current' => true,
        ]);

        $puts = [];

        Http::fake(function (Request $request) use (&$puts) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/items?ids=')) {
                return Http::response([
                    [
                        'code' => 200,
                        'body' => [
                            'id' => 'MLM700001',
                            'seller_id' => 139184271,
                            'status' => 'active',
                            'available_quantity' => 3,
                            'price' => 2400.00,
                            'inventory_id' => 'INV-FULL-1',
                            'shipping' => ['logistic_type' => 'fulfillment'],
                            'seller_custom_field' => 'TIRE-FULL-01',
                            'variations' => [],
                        ],
                    ],
                    [
                        'code' => 200,
                        'body' => [
                            'id' => 'MLM700002',
                            'seller_id' => 139184271,
                            'status' => 'active',
                            'available_quantity' => 2,
                            'price' => 1800.00,
                            'seller_custom_field' => 'TIRE-VAR-01',
                            'variations' => [
                                ['id' => 101, 'available_quantity' => 2, 'price' => 1800.00, 'seller_custom_field' => 'TIRE-VAR-01'],
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($request->method() === 'PUT') {
                $puts[$request->url()] = $request->data();

                return Http::response(['id' => 'MLM700001', 'status' => 'active', 'price' => 2500.00], 200);
            }

            return Http::response([], 200);
        });

        $sync = app(TireMeliSyncService::class)->sync(['apply' => true]);

        $this->assertSame(1, $sync['stats']['full_stock_protected']);
        $this->assertSame(1, $sync['stats']['skipped_variations']);
        $this->assertSame(1, $sync['stats']['updated']);

        // Para FULL solo se envió price, NUNCA available_quantity
        $this->assertCount(1, $puts);
        $fullPut = array_values($puts)[0];
        $this->assertSame(['price' => 2500.0], $fullPut);
        $this->assertArrayNotHasKey('available_quantity', $fullPut);
    }

    /**
     * Caso 9: Idempotencia en discover y sync (sin duplicados y omitiendo PUTs no-op).
     */
    public function test_discover_and_sync_are_idempotent(): void
    {
        Llanta::query()->create(['sku' => 'TIRE-IDEM-01', 'stock' => 7, 'precio_ML' => 1450.00]);

        $remoteItem = [
            'id' => 'MLM800001',
            'seller_id' => 139184271,
            'status' => 'active',
            'available_quantity' => 7,
            'price' => 1450.00,
            'seller_custom_field' => 'TIRE-IDEM-01',
            'variations' => [],
        ];

        Http::fake(function (Request $request) use ($remoteItem) {
            if (str_contains($request->url(), '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLM800001']], 200);
            }
            if (str_contains($request->url(), '/users/3546871162/items/search')) {
                return Http::response(['results' => []], 200);
            }
            if (str_contains($request->url(), '/items/MLM800001') || str_contains($request->url(), '/items?ids=MLM800001')) {
                return Http::response(str_contains($request->url(), '/items?ids=') ? [['code' => 200, 'body' => $remoteItem]] : $remoteItem, 200);
            }

            return Http::response([], 200);
        });

        $d1 = app(TireMeliDiscoveryService::class)->discover(['apply' => true]);
        $d2 = app(TireMeliDiscoveryService::class)->discover(['apply' => true]);

        $this->assertSame(1, $d1['stats']['linked_new']);
        $this->assertSame(0, $d2['stats']['linked_new']);
        $this->assertSame(1, $d2['stats']['linked_existing']);
        $this->assertSame(1, MeliPublication::query()->where('mlm', 'MLM800001')->count());

        $s1 = app(TireMeliSyncService::class)->sync(['apply' => true]);
        $this->assertSame(0, $s1['stats']['updated']);
        $this->assertSame(1, $s1['stats']['skipped_noop']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    /**
     * Caso 10: Dry-run por defecto sin escrituras en BD ni PUTs a Mercado Libre.
     */
    public function test_dry_run_makes_zero_writes_for_discover_and_sync(): void
    {
        $llanta = Llanta::query()->create(['sku' => 'TIRE-DRY-01', 'stock' => 14, 'precio_ML' => 1999.00, 'MLM' => null]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLM900001']], 200);
            }
            if (str_contains($request->url(), '/users/3546871162/items/search')) {
                return Http::response(['results' => []], 200);
            }
            if (str_contains($request->url(), '/items/MLM900001') || str_contains($request->url(), '/items?ids=MLM900001')) {
                $body = [
                    'id' => 'MLM900001',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 3,
                    'price' => 1800.00,
                    'seller_custom_field' => 'TIRE-DRY-01',
                ];

                return Http::response(str_contains($request->url(), '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }

            return Http::response([], 200);
        });

        // Discover dry-run por defecto vía Artisan
        $exitDiscover = Artisan::call('llantas:meli-discover', ['--sku' => 'TIRE-DRY-01']);
        $this->assertSame(0, $exitDiscover);
        $this->assertSame(0, MeliPublication::query()->count());
        $this->assertNull($llanta->fresh()->MLM);

        // Creamos el vínculo para probar sync dry-run
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-DRY-01',
            'mlm' => 'MLM900001',
            'status' => 'active',
            'is_current' => true,
        ]);

        $sync = app(TireMeliSyncService::class)->sync(['skus' => ['TIRE-DRY-01']]); // apply omitido => dry-run
        $this->assertFalse($sync['apply']);
        $this->assertSame(1, $sync['stats']['would_update']);
        $this->assertSame(0, $sync['stats']['updated']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    /**
     * Caso 11: Aislamiento total respecto a SYSCOM, Beauty y Autopartes.
     */
    public function test_isolated_from_syscom_beauty_and_autopartes(): void
    {
        Llanta::query()->create(['sku' => 'TIRE-ONLY-01', 'stock' => 10, 'precio_ML' => 1200.00]);

        // Publicaciones de otros módulos ya existentes en meli_publications
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'SYSCOM-12345',
            'mlm' => 'MLMSYS001',
            'status' => 'active',
            'is_current' => true,
        ]);
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'IGORA-7-1',
            'mlm' => 'MLMBEA001',
            'status' => 'active',
            'is_current' => true,
        ]);
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'AUTO-HMO-99',
            'mlm' => 'MLMAUT001',
            'status' => 'active',
            'is_current' => true,
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLMSYS001', 'MLMBEA001', 'MLMAUT001']], 200);
            }
            if (str_contains($request->url(), '/users/3546871162/items/search')) {
                return Http::response(['results' => []], 200);
            }
            if (str_contains($request->url(), '/items?ids=')) {
                return Http::response([
                    ['code' => 200, 'body' => ['id' => 'MLMSYS001', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'SYSCOM-12345']],
                    ['code' => 200, 'body' => ['id' => 'MLMBEA001', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'IGORA-7-1']],
                    ['code' => 200, 'body' => ['id' => 'MLMAUT001', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'AUTO-HMO-99']],
                ], 200);
            }

            return Http::response([], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover(['apply' => true, 'mode' => 'scan']);
        $this->assertSame(0, $discover['stats']['linked_new']);
        $this->assertSame(0, $discover['stats']['linked_existing']);
        $this->assertSame(3, $discover['stats']['unknown_sku']);

        $sync = app(TireMeliSyncService::class)->sync(['apply' => true]);
        $this->assertSame(0, $sync['stats']['evaluated']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    /**
     * Caso 12: Recorridos parciales (--max / --max-requests) no pierden vínculos ni marcan publicaciones como obsoletas.
     */
    public function test_partial_runs_never_mark_existing_publications_not_current(): void
    {
        Llanta::query()->create(['sku' => 'TIRE-PART-1', 'stock' => 10, 'precio_ML' => 1000]);
        Llanta::query()->create(['sku' => 'TIRE-PART-2', 'stock' => 10, 'precio_ML' => 1100]);

        $existingPub = MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-PART-2',
            'mlm' => 'MLMPART002',
            'status' => 'active',
            'is_current' => true,
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLMPART001']], 200);
            }
            if (str_contains($request->url(), '/users/3546871162/items/search')) {
                return Http::response(['results' => []], 200);
            }
            if (str_contains($request->url(), '/items/MLMPART001') || str_contains($request->url(), '/items?ids=MLMPART001')) {
                $body = ['id' => 'MLMPART001', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'TIRE-PART-1'];

                return Http::response(str_contains($request->url(), '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }

            return Http::response([], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'max' => 1,
        ]);

        $this->assertTrue($discover['partial_run']);
        $this->assertSame('max_items_reached', $discover['stopped_reason']);
        $this->assertTrue((bool) $existingPub->fresh()->is_current, 'El vínculo existente no visitado debe permanecer is_current=true');
    }

    /**
     * Caso 13: Protección contra escrituras concurrentes (lock global y lock por publicación).
     */
    public function test_prevents_concurrent_writes_with_locks(): void
    {
        Llanta::query()->create(['sku' => 'TIRE-LOCK-01', 'stock' => 10, 'precio_ML' => 1200]);
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-LOCK-01',
            'mlm' => 'MLMLOCK001',
            'status' => 'active',
            'is_current' => true,
        ]);

        // 1) Lock global activo bloquea una segunda corrida simultánea
        $globalLock = Cache::lock(TireMeliSyncService::LOCK_KEY, 60);
        $this->assertTrue($globalLock->get());
        try {
            $blocked = app(TireMeliSyncService::class)->sync(['apply' => true]);
            $this->assertFalse($blocked['ok']);
            $this->assertTrue($blocked['locked']);
        } finally {
            $globalLock->release();
        }

        // 2) Lock a nivel publicación impide PUT concurrente
        Http::fake([
            'https://api.mercadolibre.com/items/MLMLOCK001' => Http::response([
                'id' => 'MLMLOCK001',
                'seller_id' => 139184271,
                'status' => 'active',
                'available_quantity' => 2,
                'price' => 1200.00,
                'seller_custom_field' => 'TIRE-LOCK-01',
            ], 200),
            'https://api.mercadolibre.com/items*' => Http::response([[
                'code' => 200,
                'body' => [
                    'id' => 'MLMLOCK001',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 2,
                    'price' => 1200.00,
                    'seller_custom_field' => 'TIRE-LOCK-01',
                ],
            ]], 200),
        ]);

        $pubLock = Cache::lock(TireMeliSyncService::publicationLockKey($this->primaryAccount->id, 'MLMLOCK001'), 60);
        $this->assertTrue($pubLock->get());
        try {
            $res = app(TireMeliSyncService::class)->sync(['apply' => true]);
            $this->assertTrue($res['ok']);
            $this->assertSame(1, $res['stats']['skipped_locked']);
            $this->assertSame(0, $res['stats']['updated']);
            Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
        } finally {
            $pubLock->release();
        }
    }

    /**
     * Validación extra: Reglas de pausa/reactivación de llantas, ownership de Inventory y toggles del scheduler deshabilitados por defecto.
     */
    public function test_pause_resume_inventory_ownership_and_scheduler_defaults(): void
    {
        // Scheduler defaults: todas las tareas nuevas deshabilitadas por defecto
        $schedulerConfig = require base_path('config/scheduler.php');
        $this->assertFalse($schedulerConfig['tasks']['llantas_meli_discover']);
        $this->assertFalse($schedulerConfig['tasks']['llantas_meli_sync']);
        $this->assertFalse($schedulerConfig['tasks']['llantas_meli_reconcile']);

        // Llanta con stock=1 debe pausarse; llanta propiedad de Inventory omite stock pero actualiza precio
        Llanta::query()->create(['sku' => 'TIRE-PAUSE-01', 'stock' => 1, 'precio_ML' => 1500.00]);
        Llanta::query()->create(['sku' => 'TIRE-OWNED-01', 'stock' => 9, 'precio_ML' => 1750.00]);

        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-PAUSE-01',
            'mlm' => 'MLMPAUSE01',
            'status' => 'active',
            'is_current' => true,
        ]);
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => $this->primaryAccount->id,
            'sku' => 'TIRE-OWNED-01',
            'mlm' => 'MLMOWNED01',
            'status' => 'active',
            'is_current' => true,
        ]);

        InventoryChannelLink::query()->create([
            'inventory_product_id' => 999,
            'channel' => InventoryChannelLink::MERCADO_LIBRE,
            'account_key' => (string) $this->primaryAccount->id,
            'external_listing_id' => 'MLMOWNED01',
            'identity_key' => 'ml:1:MLMOWNED01',
            'is_active' => true,
            'stock_sync_enabled' => true,
        ]);

        $puts = [];
        Http::fake(function (Request $request) use (&$puts) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/items?ids=')) {
                return Http::response([
                    ['code' => 200, 'body' => ['id' => 'MLMPAUSE01', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 5, 'price' => 1500.00, 'seller_custom_field' => 'TIRE-PAUSE-01']],
                    ['code' => 200, 'body' => ['id' => 'MLMOWNED01', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1600.00, 'seller_custom_field' => 'TIRE-OWNED-01']],
                ], 200);
            }
            if ($request->method() === 'PUT') {
                $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
                $puts[$id] = $request->data();

                return Http::response(array_merge([
                    'id' => $id,
                    'status' => $request->data()['status'] ?? 'active',
                ], $request->data()), 200);
            }

            return Http::response([], 200);
        });

        $sync = app(TireMeliSyncService::class)->sync(['apply' => true]);

        $this->assertSame(2, $sync['stats']['updated']);
        $this->assertSame(1, $sync['stats']['inventory_owned_stock_protected']);
        $this->assertSame(['available_quantity' => 1, 'status' => 'paused'], $puts['MLMPAUSE01']);
        $this->assertSame(['price' => 1750.0], $puts['MLMOWNED01']);
    }
}
