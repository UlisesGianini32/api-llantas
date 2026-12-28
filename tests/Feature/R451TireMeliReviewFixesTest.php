<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\User;
use App\Services\Llantas\Meli\TireMeliCatalogService;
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

class R451TireMeliReviewFixesTest extends TestCase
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
        config()->set('services.meli.client_id', 'test-client');
        config()->set('services.meli.client_secret', 'test-secret');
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
            $table->unsignedBigInteger('official_store_id')->nullable();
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
            $table->string('tipo');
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
            'email' => 'llantas-r451@example.test',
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
     * P0-01 (obligatoria 1 & 2) + secuencia exacta del scheduler:
     * discover --apply --resume seguido de sync --apply --only-changed --resume
     * para SKU 2255017MLSAFYM06 / MLM6755620016 (stock local 20, remoto 1, precio 1768.21),
     * y repetición con cambio local previo a un redescubrimiento.
     */
    public function test_p0_01_scheduler_sequence_detects_discrepancy_and_preserves_pending_after_rediscovery(): void
    {
        $llanta = new Llanta();
        $llanta->id = 4867;
        $llanta->sku = '2255017MLSAFYM06';
        $llanta->stock = 20;
        $llanta->precio_ML = 1768.21;
        $llanta->MLM = null;
        $llanta->price_mode = 'auto';
        $llanta->save();

        $remoteQty = 1;
        $putPayloads = [];

        Http::fake(function (Request $request) use (&$remoteQty, &$putPayloads) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, '/users/139184271/items/search')) {
                return Http::response(['results' => ['MLM6755620016'], 'paging' => ['total' => 1]], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/users/3546871162/items/search')) {
                return Http::response(['results' => [], 'paging' => ['total' => 0]], 200);
            }
            if ($request->method() === 'GET' && (str_contains($url, '/items/MLM6755620016') || str_contains($url, '/items?ids=MLM6755620016'))) {
                $body = [
                    'id' => 'MLM6755620016',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'sub_status' => [],
                    'available_quantity' => $remoteQty,
                    'price' => 1768.21,
                    'seller_custom_field' => null,
                    'attributes' => [['id' => 'SELLER_SKU', 'value_name' => '2255017MLSAFYM06']],
                    'shipping' => ['logistic_type' => 'cross_docking'],
                    'variations' => [],
                ];

                return Http::response(str_contains($url, '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }
            if ($request->method() === 'PUT' && str_contains($url, '/items/MLM6755620016')) {
                $putPayloads[] = $request->data();
                if (isset($request->data()['available_quantity'])) {
                    $remoteQty = (int) $request->data()['available_quantity'];
                }

                return Http::response([
                    'id' => 'MLM6755620016',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => $remoteQty,
                    'price' => 1768.21,
                ], 200);
            }

            return Http::response([], 200);
        });

        // Secuencia exacta del scheduler: discover --mode=recent --apply --resume -> sync --apply --only-changed --resume
        $this->assertSame(0, Artisan::call('llantas:meli-discover', [
            '--mode' => 'recent',
            '--apply' => true,
            '--resume' => true,
        ]));

        $pub = MeliPublication::query()->where('mlm', 'MLM6755620016')->firstOrFail();
        $this->assertNull($pub->last_sync_at, 'El descubrimiento no debe escribir last_sync_at como si hubiera confirmado stock/precio');
        $this->assertSame(TireMeliCatalogService::CONFIRMATION_PENDING, data_get($pub->raw, 'tire_sync.confirmation_state'));

        $this->assertSame(0, Artisan::call('llantas:meli-sync', [
            '--apply' => true,
            '--only-changed' => true,
            '--resume' => true,
        ]));

        $this->assertCount(1, $putPayloads);
        $this->assertSame(['available_quantity' => 20], $putPayloads[0]);

        $pub->refresh();
        $this->assertSame(TireMeliCatalogService::CONFIRMATION_CONFIRMED, data_get($pub->raw, 'tire_sync.confirmation_state'));
        $this->assertSame(20, data_get($pub->raw, 'tire_sync.confirmed_stock'));

        // Segunda parte P0-01: cambio local (stock -> 14) ANTES de un redescubrimiento
        $llanta->stock = 14;
        $llanta->save();

        // Redescubrimiento no debe borrar el cambio pendiente ni invalidar la detección
        $this->assertSame(0, Artisan::call('llantas:meli-discover', [
            '--mode' => 'recent',
            '--apply' => true,
            '--resume' => true,
        ]));

        $this->assertSame(0, Artisan::call('llantas:meli-sync', [
            '--apply' => true,
            '--only-changed' => true,
            '--resume' => true,
        ]));

        $this->assertCount(2, $putPayloads);
        $this->assertSame(['available_quantity' => 14], $putPayloads[1]);
    }

    /**
     * P0-02: Continuidad con más publicaciones que el límite SQL, IDs intercalados entre ambas cuentas,
     * omisiones no-op y error parcial transitorio (500) con reintento posterior.
     */
    public function test_p0_02_per_account_round_robin_continuity_with_interleaved_ids_and_partial_errors(): void
    {
        // Creamos 6 publicaciones intercaladas entre cuenta 1 (IDs impares) y cuenta 2 (IDs pares)
        $specs = [
            ['acc' => 1, 'sku' => 'SKU-A1', 'mlm' => 'MLMA1', 'local' => 10, 'remote' => 10], // no-op
            ['acc' => 2, 'sku' => 'SKU-B1', 'mlm' => 'MLMB1', 'local' => 8, 'remote' => 2],   // update
            ['acc' => 1, 'sku' => 'SKU-A2', 'mlm' => 'MLMA2', 'local' => 12, 'remote' => 4],  // transient 500 first time
            ['acc' => 2, 'sku' => 'SKU-B2', 'mlm' => 'MLMB2', 'local' => 9, 'remote' => 9],   // no-op
            ['acc' => 1, 'sku' => 'SKU-A3', 'mlm' => 'MLMA3', 'local' => 15, 'remote' => 5],  // update
            ['acc' => 2, 'sku' => 'SKU-B3', 'mlm' => 'MLMB3', 'local' => 7, 'remote' => 3],   // update
        ];

        foreach ($specs as $spec) {
            Llanta::query()->create(['sku' => $spec['sku'], 'stock' => $spec['local'], 'precio_ML' => 1500.00]);
            MeliPublication::query()->create([
                'user_id' => $this->user->id,
                'meli_account_id' => $spec['acc'],
                'sku' => $spec['sku'],
                'mlm' => $spec['mlm'],
                'status' => 'active',
                'is_current' => true,
            ]);
        }

        $remoteByMlm = [];
        foreach ($specs as $spec) {
            $remoteByMlm[$spec['mlm']] = [
                'id' => $spec['mlm'],
                'seller_id' => $spec['acc'] === 1 ? 139184271 : 3546871162,
                'status' => 'active',
                'available_quantity' => $spec['remote'],
                'price' => 1500.00,
                'seller_custom_field' => $spec['sku'],
                'variations' => [],
            ];
        }

        $failA2Once = true;
        $updatedMlms = [];

        Http::fake(function (Request $request) use (&$remoteByMlm, &$failA2Once, &$updatedMlms) {
            $url = urldecode($request->url());
            if ($request->method() === 'GET' && preg_match('#/items/(MLM[A-Z0-9]+)$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
                $id = $m[1];

                return isset($remoteByMlm[$id]) ? Http::response($remoteByMlm[$id], 200) : Http::response(['message' => 'Not Found'], 404);
            }
            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $ids = explode(',', (string) ($q['ids'] ?? ''));
                $out = [];
                foreach ($ids as $id) {
                    if (isset($remoteByMlm[$id])) {
                        $out[] = ['code' => 200, 'body' => $remoteByMlm[$id]];
                    }
                }

                return Http::response($out, 200);
            }
            if ($request->method() === 'PUT') {
                $mlm = basename((string) parse_url($url, PHP_URL_PATH));
                if ($mlm === 'MLMA2' && $failA2Once) {
                    $failA2Once = false;

                    return Http::response(['message' => 'Internal Error'], 500);
                }
                $remoteByMlm[$mlm]['available_quantity'] = (int) $request->data()['available_quantity'];
                $updatedMlms[] = $mlm;

                return Http::response($remoteByMlm[$mlm], 200);
            }

            return Http::response([], 200);
        });

        // Corrida 1: sql_chunk_size=1 y max=2 -> evalúa 1 de cuenta 1 (MLMA1) y 1 de cuenta 2 (MLMB1) sin inanición
        $r1 = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 1,
            'max' => 2,
            'max_attempts' => 1,
        ]);
        $this->assertSame(2, $r1['stats']['evaluated']);
        $this->assertSame(['MLMB1'], $updatedMlms);

        // Corrida 2: continúa con MLMA2 (falla 500 -> retry_pending=true) y MLMB2 (no-op)
        $r2 = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 1,
            'max' => 2,
            'max_attempts' => 1,
        ]);
        $this->assertSame(1, $r2['stats']['server_errors']);
        $this->assertTrue((bool) data_get(MeliPublication::query()->where('mlm', 'MLMA2')->value('raw'), 'tire_sync.retry_pending'));

        // Corrida 3: continúa con MLMA3 y MLMB3 y termina el recorrido limpiando checkpoints
        $r3 = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 1,
            'max' => 4,
            'max_attempts' => 1,
        ]);
        $this->assertContains('MLMA3', $updatedMlms);
        $this->assertContains('MLMB3', $updatedMlms);

        // Corrida 4 (nuevo ciclo): solo MLMA2 quedó pendiente por error transitorio -> se reintenta y confirma
        $r4 = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 2,
            'max' => 10,
            'max_attempts' => 1,
        ]);
        $this->assertSame(1, $r4['stats']['evaluated']);
        $this->assertSame(1, $r4['stats']['updated']);
        $this->assertContains('MLMA2', $updatedMlms);
    }

    /**
     * P1-01: Interrupción a mitad de lote en modo scan persiste pending_ids y los completa antes de avanzar scroll_id;
     * recuperación segura ante scroll_id expirado sin perder vínculos existentes.
     */
    public function test_p1_01_scan_persists_pending_ids_mid_batch_and_recovers_from_expired_scroll(): void
    {
        foreach (['S-1', 'S-2', 'S-3', 'S-4'] as $sku) {
            Llanta::query()->create(['sku' => $sku, 'stock' => 5, 'precio_ML' => 1000]);
        }

        $scrollCalls = 0;

        Http::fake(function (Request $request) use (&$scrollCalls) {
            $url = urldecode($request->url());

            if (str_contains($url, '/users/139184271/items/search')) {
                $scrollCalls++;
                if (str_contains($url, 'scroll_id=SCR-EXPIRED')) {
                    return Http::response(['message' => 'scroll_id expired'], 400);
                }
                if (! str_contains($url, 'scroll_id=')) {
                    return Http::response([
                        'results' => ['MLMS1', 'MLMS2', 'MLMS3'],
                        'scroll_id' => 'SCR-2',
                    ], 200);
                }
                if (str_contains($url, 'scroll_id=SCR-2')) {
                    return Http::response([
                        'results' => ['MLMS4'],
                        'scroll_id' => null,
                    ], 200);
                }
            }

            if ($request->method() === 'GET' && (preg_match('#/items/(MLMS[0-9]+)$#', (string) parse_url($url, PHP_URL_PATH), $m) || str_contains($url, '/items?ids='))) {
                $map = [
                    'MLMS1' => ['id' => 'MLMS1', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'S-1'],
                    'MLMS2' => ['id' => 'MLMS2', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'S-2'],
                    'MLMS3' => ['id' => 'MLMS3', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'S-3'],
                    'MLMS4' => ['id' => 'MLMS4', 'seller_id' => 139184271, 'status' => 'active', 'seller_custom_field' => 'S-4'],
                ];
                if (! str_contains($url, '/items?ids=')) {
                    $id = $m[1];

                    return isset($map[$id]) ? Http::response($map[$id], 200) : Http::response(['message' => 'Not Found'], 404);
                }
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $out = [];
                foreach (explode(',', (string) ($q['ids'] ?? '')) as $id) {
                    if (isset($map[$id])) {
                        $out[] = ['code' => 200, 'body' => $map[$id]];
                    }
                }

                return Http::response($out, 200);
            }

            return Http::response([], 200);
        });

        // Corrida 1: se interrumpe a mitad del lote de 3 ítems (max=2) -> MLMS3 debe quedar en pending_ids
        $d1 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'scan',
            'account' => '1',
            'max' => 2,
            'resume' => true,
        ]);
        $this->assertSame(2, $d1['stats']['linked_new']);
        $this->assertSame(1, $scrollCalls);

        $cpKey = TireMeliDiscoveryService::checkpointKey('scan', 1, substr(hash('sha256', '1|'), 0, 12));
        $savedCp = Cache::get($cpKey);
        $this->assertSame(['MLMS3'], $savedCp['pending_ids']);
        $this->assertSame('SCR-2', $savedCp['scroll_id']);

        // Corrida 2: --resume completa MLMS3 primero y luego avanza a SCR-2 para MLMS4
        $d2 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'scan',
            'account' => '1',
            'max' => 10,
            'resume' => true,
        ]);
        $this->assertSame(2, $d2['stats']['linked_new']);
        $this->assertSame(4, MeliPublication::query()->count());
        $this->assertNull(Cache::get($cpKey));

        // Simular scroll_id expirado -> debe recuperarse sin perder vínculos existentes
        Cache::put($cpKey, ['scroll_id' => 'SCR-EXPIRED', 'pending_ids' => []], now()->addHour());
        $d3 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'scan',
            'account' => '1',
            'max' => 10,
            'resume' => true,
        ]);
        $this->assertSame(1, $d3['stats']['scroll_expired_recoveries']);
        $this->assertSame(4, MeliPublication::query()->where('is_current', true)->count());
    }

    /**
     * P1-02: Dry-run no altera checkpoints operativos y --reset-checkpoint en dry-run exige confirmación explícita.
     */
    public function test_p1_02_dry_run_never_mutates_checkpoints_and_reset_requires_confirmation(): void
    {
        $cpKey = TireMeliSyncService::checkpointKey(1, 'changed');
        Cache::put($cpKey, ['last_publication_id' => 999], now()->addHour());

        // --reset-checkpoint sin --apply ni --confirm-reset-checkpoint debe rechazarse
        $rejected = app(TireMeliSyncService::class)->sync([
            'apply' => false,
            'only_changed' => true,
            'reset_checkpoint' => true,
        ]);
        $this->assertFalse($rejected['ok']);
        $this->assertSame(999, Cache::get($cpKey)['last_publication_id']);

        // Dry-run normal con --resume no debe borrar ni sobrescribir el checkpoint operativo
        Llanta::query()->create(['sku' => 'DRY-CP-1', 'stock' => 5, 'precio_ML' => 1200]);
        $dry = app(TireMeliSyncService::class)->sync([
            'apply' => false,
            'only_changed' => true,
            'resume' => true,
        ]);
        $this->assertTrue($dry['ok']);
        $this->assertSame(999, Cache::get($cpKey)['last_publication_id']);

        // Con confirmación explícita sí reinicia el checkpoint
        $confirmed = app(TireMeliSyncService::class)->sync([
            'apply' => false,
            'only_changed' => true,
            'reset_checkpoint' => true,
            'confirm_reset_checkpoint' => true,
        ]);
        $this->assertTrue($confirmed['ok']);
        $this->assertNull(Cache::get($cpKey));
    }

    /**
     * P1-03: Presupuesto real contabiliza intentos HTTP (reintentos + OAuth refresh) y respeta Retry-After acotado.
     */
    public function test_p1_03_counts_real_http_attempts_including_oauth_and_caps_retry_after(): void
    {
        // Expiramos token de cuenta 1 para forzar refresh OAuth
        $this->primaryAccount->forceFill(['expires_at' => now()->subMinute()])->save();
        Llanta::query()->create(['sku' => 'BUDGET-01', 'stock' => 10, 'precio_ML' => 1500]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'fresh-token',
                    'refresh_token' => 'fresh-refresh',
                    'expires_in' => 21600,
                ], 200);
            }

            // Retry-After gigante (300s) -> debe abortar sin bloquear y devolver rate_limited_429
            return Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '300']);
        });

        $res = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'account' => '1',
            'skus' => ['BUDGET-01'],
            'max_attempts' => 3,
            'max_retry_delay' => 5,
        ]);

        $this->assertTrue($res['ok']);
        $this->assertSame('rate_limited_429', $res['stopped_reason']);
        $this->assertSame(1, $res['stats']['oauth_refreshes']);
        // 1 intento OAuth refresh + 1 intento GET que devolvió 429 con Retry-After: 300 (abortado sin dormir 300s)
        $this->assertSame(2, $res['stats']['requests_used']);
        Sleep::assertNeverSlept();
    }

    /**
     * P1-04: Modo --mode=recent detecta nuevas publicaciones y drena pistas de webhook aisladas por cuenta
     * sin tocar stock local ni activar ProcessMeliItemNotification.
     */
    public function test_p1_04_recent_mode_and_webhook_hint_detect_new_listing_without_touching_local_stock(): void
    {
        $llanta = Llanta::query()->create(['sku' => 'NEW-TIRE-5MIN', 'stock' => 18, 'precio_ML' => 2200.00]);
        config()->set('services.meli.webhook_llantas_items_hint', true);
        config()->set('services.meli.app_id', 'APP123');

        // Webhook topic=items registra pista ligera aislada por cuenta
        $resp = $this->postJson('/api/meli/webhook', [
            'topic' => 'items',
            'resource' => '/items/MLM9990001',
            'user_id' => '3546871162',
            'application_id' => 'APP123',
        ]);
        $resp->assertOk()->assertJson(['ok' => true, 'hint_recorded' => true]);

        Http::fake(function (Request $request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/items/search')) {
                return Http::response(['results' => [], 'paging' => ['total' => 0]], 200);
            }
            if ($request->method() === 'GET' && (str_contains($url, '/items/MLM9990001') || str_contains($url, '/items?ids=MLM9990001'))) {
                $body = [
                    'id' => 'MLM9990001',
                    'seller_id' => 3546871162,
                    'status' => 'active',
                    'available_quantity' => 1,
                    'price' => 2200.00,
                    'attributes' => [['id' => 'SELLER_SKU', 'value_name' => 'NEW-TIRE-5MIN']],
                ];

                return Http::response(str_contains($url, '/items?ids=') ? [['code' => 200, 'body' => $body]] : $body, 200);
            }

            return Http::response([], 200);
        });

        $discover = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'recent',
        ]);

        $this->assertTrue($discover['ok']);
        $this->assertSame(1, $discover['stats']['linked_new']);
        $this->assertSame(18, (int) $llanta->fresh()->stock, 'El webhook/discover jamás debe sobrescribir stock local con available_quantity remoto');
        $this->assertSame(2, (int) MeliPublication::query()->where('mlm', 'MLM9990001')->value('meli_account_id'));
    }

    /**
     * P1-05: Protege contra SKU remoto ausente, respuesta PUT no verificada, pausas manuales y cambio local concurrente.
     */
    public function test_p1_05_write_protections_missing_sku_unverified_put_manual_pause_and_stale_local(): void
    {
        Llanta::query()->create(['sku' => 'P105-NOSKU', 'stock' => 10, 'precio_ML' => 1500]);
        Llanta::query()->create(['sku' => 'P105-UNVER', 'stock' => 10, 'precio_ML' => 1500]);
        Llanta::query()->create(['sku' => 'P105-MANPAUSE', 'stock' => 10, 'precio_ML' => 1500]);
        $staleLlanta = Llanta::query()->create(['sku' => 'P105-STALE', 'stock' => 10, 'precio_ML' => 1500]);

        foreach ([
            ['sku' => 'P105-NOSKU', 'mlm' => 'MLMP105A'],
            ['sku' => 'P105-UNVER', 'mlm' => 'MLMP105B'],
            ['sku' => 'P105-MANPAUSE', 'mlm' => 'MLMP105C'],
            ['sku' => 'P105-STALE', 'mlm' => 'MLMP105D'],
        ] as $row) {
            MeliPublication::query()->create([
                'user_id' => $this->user->id,
                'meli_account_id' => $this->primaryAccount->id,
                'sku' => $row['sku'],
                'mlm' => $row['mlm'],
                'status' => 'active',
                'is_current' => true,
            ]);
        }

        $puts = [];
        Http::fake(function (Request $request) use (&$puts, $staleLlanta) {
            $url = urldecode($request->url());
            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                // Simulamos que durante el GET ocurre una importación/venta concurrente sobre P105-STALE
                $staleLlanta->stock = 3;
                $staleLlanta->save();

                return Http::response([
                    // SKU remoto ausente -> debe omitirse
                    ['code' => 200, 'body' => ['id' => 'MLMP105A', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1500.00, 'seller_custom_field' => null, 'attributes' => []]],
                    // PUT devolverá cantidad distinta (5 en lugar de 10) -> no debe confirmarse
                    ['code' => 200, 'body' => ['id' => 'MLMP105B', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1500.00, 'seller_custom_field' => 'P105-UNVER']],
                    // Pausada manualmente (sin paused_by_sync y sin out_of_stock) -> no debe reactivarse
                    ['code' => 200, 'body' => ['id' => 'MLMP105C', 'seller_id' => 139184271, 'status' => 'paused', 'sub_status' => [], 'available_quantity' => 10, 'price' => 1500.00, 'seller_custom_field' => 'P105-MANPAUSE']],
                    // Stock local cambió a 3 durante evaluación -> debe abortar PUT por estado local obsoleto
                    ['code' => 200, 'body' => ['id' => 'MLMP105D', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1500.00, 'seller_custom_field' => 'P105-STALE']],
                ], 200);
            }

            if ($request->method() === 'PUT') {
                $id = basename((string) parse_url($url, PHP_URL_PATH));
                $puts[$id] = $request->data();

                // Para MLMP105B devolvemos cantidad 5 (no coincide con 10 enviado)
                return Http::response(['id' => $id, 'status' => 'active', 'available_quantity' => 5, 'price' => 1500.00], 200);
            }

            return Http::response([], 200);
        });

        $sync = app(TireMeliSyncService::class)->sync(['apply' => true]);

        $this->assertSame(1, $sync['stats']['skipped_ambiguous'], 'SKU remoto ausente debe omitirse');
        $this->assertSame(1, $sync['stats']['unverified_puts'], 'PUT con respuesta discordante no debe confirmarse');
        $this->assertSame(1, $sync['stats']['manual_pauses_protected'], 'Pausa manual debe protegerse sin reactivación');
        $this->assertSame(1, $sync['stats']['skipped_stale_local'], 'Cambio local concurrente debe abortar PUT obsoleto');
        $this->assertSame(0, $sync['stats']['updated']);

        $this->assertArrayHasKey('MLMP105B', $puts);
        $this->assertArrayNotHasKey('MLMP105A', $puts);
        $this->assertArrayNotHasKey('MLMP105C', $puts);
        $this->assertArrayNotHasKey('MLMP105D', $puts);

        $unverPub = MeliPublication::query()->where('mlm', 'MLMP105B')->firstOrFail();
        $this->assertSame(TireMeliCatalogService::CONFIRMATION_UNVERIFIED, data_get($unverPub->raw, 'tire_sync.confirmation_state'));
        $this->assertTrue((bool) data_get($unverPub->raw, 'tire_sync.retry_pending'));
    }
}
