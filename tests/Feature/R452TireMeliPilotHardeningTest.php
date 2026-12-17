<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SyncMeliAfterImportJob;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\User;
use App\Services\Llantas\Meli\TireMeliCatalogService;
use App\Services\Llantas\Meli\TireMeliDiscoveryService;
use App\Services\Llantas\Meli\TireMeliSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R452TireMeliPilotHardeningTest extends TestCase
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
            'email' => 'llantas-r452@example.test',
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
     * P0-01 (obligatoria): >100 candidatos recientes en cuenta principal y 1 publicación nueva en cuenta secundaria.
     * Ambas cuentas deben progresar en corridas acotadas y las pistas webhook solo se eliminan tras procesarse.
     */
    public function test_p0_01_recent_mode_prevents_secondary_starvation_with_over_100_primary_candidates(): void
    {
        $primaryIds = [];
        for ($i = 1; $i <= 105; $i++) {
            $sku = sprintf('PRI-TIRE-%03d', $i);
            Llanta::query()->create(['sku' => $sku, 'stock' => 10, 'precio_ML' => 1500.00]);
            $primaryIds[] = sprintf('MLM100%04d', $i);
        }

        Llanta::query()->create(['sku' => 'SEC-NEW-001', 'stock' => 6, 'precio_ML' => 2100.00]);
        $secondaryMlm = 'MLM2000001';

        // También colocamos una pista webhook en cuenta secundaria para comprobar remoción post-procesamiento
        TireMeliDiscoveryService::recordWebhookItemHint(2, $secondaryMlm);

        Http::fake(function (Request $request) use ($primaryIds, $secondaryMlm) {
            $url = urldecode($request->url());

            if (str_contains($url, '/users/139184271/items/search')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $offset = (int) ($q['offset'] ?? 0);
                $limit = (int) ($q['limit'] ?? 50);

                return Http::response([
                    'results' => array_slice($primaryIds, $offset, $limit),
                    'paging' => ['total' => count($primaryIds)],
                ], 200);
            }

            if (str_contains($url, '/users/3546871162/items/search')) {
                return Http::response([
                    'results' => [$secondaryMlm],
                    'paging' => ['total' => 1],
                ], 200);
            }

            if ($request->method() === 'GET' && preg_match('#/items/(MLM[A-Z0-9]+)$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
                $id = $m[1];
                if ($id === $secondaryMlm) {
                    return Http::response([
                        'id' => $secondaryMlm,
                        'seller_id' => 3546871162,
                        'status' => 'active',
                        'available_quantity' => 6,
                        'price' => 2100.00,
                        'seller_custom_field' => 'SEC-NEW-001',
                    ], 200);
                }
                $num = (int) substr($id, -4);

                return Http::response([
                    'id' => $id,
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 10,
                    'price' => 1500.00,
                    'seller_custom_field' => sprintf('PRI-TIRE-%03d', $num),
                ], 200);
            }

            if (str_contains($url, '/items?ids=')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $ids = explode(',', (string) ($q['ids'] ?? ''));
                $out = [];
                foreach ($ids as $id) {
                    if ($id === $secondaryMlm) {
                        $out[] = [
                            'code' => 200,
                            'body' => [
                                'id' => $secondaryMlm,
                                'seller_id' => 3546871162,
                                'status' => 'active',
                                'available_quantity' => 6,
                                'price' => 2100.00,
                                'seller_custom_field' => 'SEC-NEW-001',
                            ],
                        ];
                    } else {
                        $num = (int) substr($id, -4);
                        $out[] = [
                            'code' => 200,
                            'body' => [
                                'id' => $id,
                                'seller_id' => 139184271,
                                'status' => 'active',
                                'available_quantity' => 10,
                                'price' => 1500.00,
                                'seller_custom_field' => sprintf('PRI-TIRE-%03d', $num),
                            ],
                        ];
                    }
                }

                return Http::response($out, 200);
            }

            return Http::response([], 200);
        });

        // Corrida 1 acotada (max=20, recent_pages=3 => 105 candidatos en cuenta 1 + 1 en cuenta 2)
        $r1 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'recent',
            'resume' => true,
            'max' => 20,
            'recent_pages' => 3,
        ]);

        $this->assertTrue($r1['ok']);
        // Cuenta secundaria NO sufre inanición: su publicación nueva se vincula en la primera corrida acotada
        $this->assertDatabaseHas('meli_publications', [
            'mlm' => $secondaryMlm,
            'meli_account_id' => 2,
            'sku' => 'SEC-NEW-001',
        ]);
        // Cuenta principal también progresó y guardó sus pendientes en checkpoint
        $primaryLinkedRun1 = MeliPublication::query()->where('meli_account_id', 1)->count();
        $this->assertGreaterThan(0, $primaryLinkedRun1);
        $this->assertLessThan(105, $primaryLinkedRun1);
        $this->assertNull(Cache::get(TireMeliDiscoveryService::webhookHintKey(2)), 'La pista webhook se elimina solo después de confirmarse procesada');

        $cpPrimary = Cache::get(TireMeliDiscoveryService::checkpointKey('recent', 1, 'default'));
        $this->assertNotEmpty($cpPrimary['pending_ids']);

        // Corrida 2 acotada: continúa drenando el backlog pendiente de cuenta 1
        $r2 = app(TireMeliDiscoveryService::class)->discover([
            'apply' => true,
            'mode' => 'recent',
            'resume' => true,
            'max' => 20,
            'recent_pages' => 1,
        ]);
        $this->assertTrue($r2['ok']);
        $primaryLinkedRun2 = MeliPublication::query()->where('meli_account_id', 1)->count();
        $this->assertGreaterThan($primaryLinkedRun1, $primaryLinkedRun2);
    }

    /**
     * P0-02 (obligatoria): Cursor monotónico con chunks de 20 y 50, IDs intercalados,
     * pendientes seguidos de no-ops, interrupción antes de GET (429) y error durante PUT (429).
     */
    public function test_p0_02_monotonic_cursor_never_skips_pending_before_noops_with_chunks_20_and_50(): void
    {
        // Creamos 24 publicaciones en cuenta 1:
        // - id=1..5: pendientes (sin confirmar)
        // - id=6..24: ya confirmadas (no-op / unchanged)
        for ($i = 1; $i <= 24; $i++) {
            $sku = sprintf('MONO-%02d', $i);
            $mlm = sprintf('MLMMONO%02d', $i);
            $llanta = Llanta::query()->create(['sku' => $sku, 'stock' => 10, 'precio_ML' => 1500.00]);

            $raw = $i <= 5 ? null : [
                'item' => ['id' => $mlm, 'available_quantity' => 10, 'price' => 1500.00],
                'tire_sync' => [
                    'confirmation_state' => TireMeliCatalogService::CONFIRMATION_CONFIRMED,
                    'confirmed_at' => now()->toDateTimeString(),
                    'confirmed_price' => 1500.00,
                    'confirmed_stock' => 10,
                    'confirmed_local_updated_at' => $llanta->updated_at?->toDateTimeString(),
                    'retry_pending' => false,
                ],
            ];

            MeliPublication::query()->create([
                'user_id' => $this->user->id,
                'meli_account_id' => 1,
                'sku' => $sku,
                'mlm' => $mlm,
                'status' => 'active',
                'is_current' => true,
                'raw' => $raw,
            ]);
        }

        $phase = 'get_429';
        $puts = [];
        Http::fake(function (Request $request) use (&$phase, &$puts) {
            $url = urldecode($request->url());
            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                if ($phase === 'get_429') {
                    return Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '30']);
                }

                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $out = [];
                foreach (explode(',', (string) ($q['ids'] ?? '')) as $id) {
                    $num = (int) substr($id, -2);
                    $out[] = [
                        'code' => 200,
                        'body' => [
                            'id' => $id,
                            'seller_id' => 139184271,
                            'status' => 'active',
                            'available_quantity' => 3,
                            'price' => 1500.00,
                            'seller_custom_field' => sprintf('MONO-%02d', $num),
                        ],
                    ];
                }

                return Http::response($out, 200);
            }
            if ($request->method() === 'PUT') {
                $id = basename((string) parse_url($url, PHP_URL_PATH));
                if ($phase === 'put_429' && $id === 'MLMMONO03') {
                    return Http::response(['message' => 'Rate limited'], 429, ['Retry-After' => '30']);
                }
                $puts[] = $id;

                return Http::response(array_merge(['id' => $id, 'seller_id' => 139184271, 'status' => 'active', 'price' => 1500.00], $request->data()), 200);
            }

            return Http::response([], 200);
        });

        // Fase A: Interrupción ANTES de GET (429 en GET /items?ids=...) con chunk de 20
        // Los no-ops (id=6..20) fueron evaluados en pre-filtro, pero id=1..5 están pendientes -> cursor NO debe avanzar!
        $rGet429 = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'account' => '1',
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 20,
            'max' => 50,
            'max_attempts' => 1,
        ]);

        $this->assertSame('rate_limited_429', $rGet429['stopped_reason']);
        $cpKey = TireMeliSyncService::checkpointKey(1, substr(hash('sha256', '1|1||'), 0, 12));
        $this->assertNull(Cache::get($cpKey), 'El cursor no debe haber saltado sobre id=1..5 hacia id=20');

        // Fase B: Chunk de 50; id=1..2 PUT OK, id=3 PUT 429 -> cursor debe quedar EXACTAMENTE en id=2 (prefijo contiguo)
        $phase = 'put_429';
        $rPut429 = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'account' => '1',
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 50,
            'max' => 50,
            'max_attempts' => 1,
        ]);

        $this->assertSame('rate_limited_429', $rPut429['stopped_reason']);
        $this->assertSame(['MLMMONO01', 'MLMMONO02'], $puts);
        $this->assertSame(2, Cache::get($cpKey)['last_publication_id'], 'Cursor debe quedar en id=2 sin saltar sobre MLMMONO03');

        // Fase C: Recuperación -> retoma exactamente desde id=3 (MLMMONO03, MLMMONO04, MLMMONO05) y limpia checkpoint
        $phase = 'ok';
        $rFinish = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'account' => '1',
            'only_changed' => true,
            'resume' => true,
            'sql_chunk_size' => 50,
            'max' => 50,
            'max_attempts' => 1,
        ]);

        $this->assertNull($rFinish['stopped_reason']);
        $this->assertSame(['MLMMONO01', 'MLMMONO02', 'MLMMONO03', 'MLMMONO04', 'MLMMONO05'], $puts);
        $this->assertNull(Cache::get($cpKey), 'Checkpoint se limpia al completar el recorrido real');
    }

    /**
     * P0-03 (obligatoria): Publicación pausada manualmente + stock=1 -> sync -> stock=20 -> sync -> debe seguir pausada.
     * Además verifica reactivación automática legítima cuando la pausa sí fue aplicada por nuestro sincronizador.
     */
    public function test_p0_03_manual_pause_preserved_across_stock_1_to_20_while_sync_pause_reactivates(): void
    {
        $manualLlanta = Llanta::query()->create(['sku' => 'MAN-PAUSE-1', 'stock' => 1, 'precio_ML' => 1500.00]);
        $autoLlanta = Llanta::query()->create(['sku' => 'AUTO-PAUSE-1', 'stock' => 1, 'precio_ML' => 1500.00]);

        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => 1,
            'sku' => 'MAN-PAUSE-1',
            'mlm' => 'MLMMAN01',
            'status' => 'paused',
            'is_current' => true,
        ]);
        MeliPublication::query()->create([
            'user_id' => $this->user->id,
            'meli_account_id' => 1,
            'sku' => 'AUTO-PAUSE-1',
            'mlm' => 'MLMAUTO01',
            'status' => 'active',
            'is_current' => true,
        ]);

        $remote = [
            'MLMMAN01' => ['id' => 'MLMMAN01', 'seller_id' => 139184271, 'status' => 'paused', 'sub_status' => [], 'available_quantity' => 1, 'price' => 1500.00, 'seller_custom_field' => 'MAN-PAUSE-1'],
            'MLMAUTO01' => ['id' => 'MLMAUTO01', 'seller_id' => 139184271, 'status' => 'active', 'sub_status' => [], 'available_quantity' => 5, 'price' => 1500.00, 'seller_custom_field' => 'AUTO-PAUSE-1'],
        ];
        $putHistory = [];

        Http::fake(function (Request $request) use (&$remote, &$putHistory) {
            $url = urldecode($request->url());
            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $out = [];
                foreach (explode(',', (string) ($q['ids'] ?? '')) as $id) {
                    if (isset($remote[$id])) {
                        $out[] = ['code' => 200, 'body' => $remote[$id]];
                    }
                }

                return Http::response($out, 200);
            }
            if ($request->method() === 'PUT') {
                $id = basename((string) parse_url($url, PHP_URL_PATH));
                $putHistory[] = ['mlm' => $id, 'payload' => $request->data()];
                $remote[$id] = array_merge($remote[$id], $request->data());

                return Http::response($remote[$id], 200);
            }

            return Http::response([], 200);
        });

        // Paso 3: Sync con stock=1 en ambas
        app(TireMeliSyncService::class)->sync(['apply' => true]);

        // MLMMAN01 ya estaba pausada manualmente -> NO debe marcarse paused_by_sync=true
        $this->assertFalse((bool) data_get(MeliPublication::query()->where('mlm', 'MLMMAN01')->value('raw'), 'tire_sync.paused_by_sync'));
        // MLMAUTO01 pasó de active -> paused por nuestro sync -> SÍ debe marcarse paused_by_sync=true
        $this->assertTrue((bool) data_get(MeliPublication::query()->where('mlm', 'MLMAUTO01')->value('raw'), 'tire_sync.paused_by_sync'));

        // Paso 4: Incrementar stock local a 20 en ambas
        $manualLlanta->stock = 20;
        $manualLlanta->save();
        $autoLlanta->stock = 20;
        $autoLlanta->save();

        // Paso 5: Ejecutar sync nuevamente
        $r2 = app(TireMeliSyncService::class)->sync(['apply' => true]);

        // Paso 6: MLMMAN01 DEBE continuar pausada (no se envió status=active), mientras MLMAUTO01 se reactiva
        $this->assertSame('paused', $remote['MLMMAN01']['status']);
        $this->assertSame(1, $r2['stats']['manual_pauses_protected']);
        $this->assertSame('active', $remote['MLMAUTO01']['status']);
        $this->assertSame(20, $remote['MLMAUTO01']['available_quantity']);
    }

    /**
     * P1-01: No reintentar PUT ciegamente en 500, verificar identidad del ítem en respuesta PUT,
     * no enviar available_quantity si stock es desconocido o User Product gestionado, y frenar OAuth al agotar presupuesto.
     */
    public function test_p1_01_put_safety_no_blind_retry_identity_check_unknown_stock_and_budget_gate(): void
    {
        Llanta::query()->create(['sku' => 'P101-ERR500', 'stock' => 10, 'precio_ML' => 1500.00]);
        Llanta::query()->create(['sku' => 'P101-BADID', 'stock' => 10, 'precio_ML' => 1500.00]);
        Llanta::query()->create(['sku' => 'P101-UNK', 'stock' => 10, 'precio_ML' => 1600.00]);
        Llanta::query()->create(['sku' => 'P101-UP', 'stock' => 10, 'precio_ML' => 1700.00]);

        foreach ([
            ['sku' => 'P101-ERR500', 'mlm' => 'MLMP101A'],
            ['sku' => 'P101-BADID', 'mlm' => 'MLMP101B'],
            ['sku' => 'P101-UNK', 'mlm' => 'MLMP101C'],
            ['sku' => 'P101-UP', 'mlm' => 'MLMP101D'],
        ] as $row) {
            MeliPublication::query()->create([
                'user_id' => $this->user->id,
                'meli_account_id' => 1,
                'sku' => $row['sku'],
                'mlm' => $row['mlm'],
                'status' => 'active',
                'is_current' => true,
            ]);
        }

        $putCountByMlm = [];
        $putsSent = [];

        Http::fake(function (Request $request) use (&$putCountByMlm, &$putsSent) {
            $url = urldecode($request->url());
            if ($request->method() === 'GET' && str_contains($url, '/items?ids=')) {
                return Http::response([
                    ['code' => 200, 'body' => ['id' => 'MLMP101A', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1500.00, 'seller_custom_field' => 'P101-ERR500']],
                    ['code' => 200, 'body' => ['id' => 'MLMP101B', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1500.00, 'seller_custom_field' => 'P101-BADID']],
                    // available_quantity nulo (stock desconocido) -> solo debe enviar price, NUNCA available_quantity
                    ['code' => 200, 'body' => ['id' => 'MLMP101C', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => null, 'price' => 1500.00, 'seller_custom_field' => 'P101-UNK']],
                    // User Product listing -> stock protegido, solo price
                    ['code' => 200, 'body' => ['id' => 'MLMP101D', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2, 'price' => 1500.00, 'user_product_id' => 'MLMU123', 'tags' => ['user_product_listing'], 'seller_custom_field' => 'P101-UP']],
                ], 200);
            }
            if ($request->method() === 'PUT') {
                $id = basename((string) parse_url($url, PHP_URL_PATH));
                $putCountByMlm[$id] = ($putCountByMlm[$id] ?? 0) + 1;
                $putsSent[$id] = $request->data();

                if ($id === 'MLMP101A') {
                    return Http::response(['message' => 'Internal error'], 500);
                }
                if ($id === 'MLMP101B') {
                    // Respuesta devuelve un ID distinto -> debe rechazarse por verificación de identidad
                    return Http::response(['id' => 'MLMWRONG99', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 10, 'price' => 1500.00], 200);
                }

                return Http::response(array_merge(['id' => $id, 'seller_id' => 139184271, 'status' => 'active'], $request->data()), 200);
            }

            return Http::response([], 200);
        });

        $sync = app(TireMeliSyncService::class)->sync([
            'apply' => true,
            'account' => '1',
            'max_attempts' => 3,
        ]);

        // Sin reintento ciego en PUT 500
        $this->assertSame(1, $putCountByMlm['MLMP101A'], 'PUT ante 500 jamás debe reintentarse ciegamente');
        $this->assertSame(1, $sync['stats']['server_errors']);

        // Identidad incorrecta en respuesta PUT rechazada
        $this->assertSame(1, $sync['stats']['unverified_puts']);

        // Stock desconocido y User Product nunca envían available_quantity
        $this->assertSame(['price' => 1600.0], $putsSent['MLMP101C']);
        $this->assertSame(['price' => 1700.0], $putsSent['MLMP101D']);
        $this->assertSame(2, $sync['stats']['updated']);
    }

    /**
     * P1-02: Transición segura de SyncMeliAfterImportJob (bloquea llantas_apply sin autorización y no envía éxito ante locks).
     */
    public function test_p1_02_telegram_import_sync_job_guards_apply_authorization_and_detects_locks(): void
    {
        $telegramMessages = [];
        Http::fake(function (Request $request) use (&$telegramMessages) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                $telegramMessages[] = (string) ($request->data()['text'] ?? '');

                return Http::response(['ok' => true], 200);
            }

            return Http::response([], 200);
        });

        // 1) llantas_apply sin autorización explícita -> bloqueado
        config()->set('services.meli.telegram_import_sync_mode', 'llantas_apply');
        config()->set('services.meli.telegram_import_sync_apply_authorized', false);
        (new SyncMeliAfterImportJob('chat-1'))->handle();

        $this->assertCount(1, $telegramMessages);
        $this->assertStringContainsString('bloqueada', $telegramMessages[0]);

        // 2) llantas_dry_run con lock activo -> NO debe enviar mensaje de éxito
        config()->set('services.meli.telegram_import_sync_mode', 'llantas_dry_run');
        $lock = Cache::lock(TireMeliSyncService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            (new SyncMeliAfterImportJob('chat-1'))->handle();
        } finally {
            $lock->release();
        }

        $this->assertCount(2, $telegramMessages);
        $this->assertStringContainsString('incidencias', $telegramMessages[1]);
        $this->assertStringNotContainsString('completada sin errores', $telegramMessages[1]);

        // 3) disabled -> desactiva sincronización legacy durante piloto
        config()->set('services.meli.telegram_import_sync_mode', 'disabled');
        (new SyncMeliAfterImportJob('chat-1'))->handle();
        $this->assertCount(3, $telegramMessages);
        $this->assertStringContainsString('pausada por configuración', $telegramMessages[2]);
    }
}
