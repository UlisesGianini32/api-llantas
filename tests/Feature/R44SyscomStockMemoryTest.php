<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliPublication;
use App\Models\PriceRule;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\InventoryMeliStockOwnershipService;
use App\Services\MeliOAuthService;
use App\Services\MeliSyncService;
use App\Services\SyscomApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class R44SyscomStockMemoryTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $httpHistory = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        config()->set('inventory.meli_order_reservations.automatic', false);
        config()->set('syscom.sucursal_nombre', 'hermosillo');
        config()->set('syscom.costo_base', 'especial');
        config()->set('syscom.iva_pct', 16);
        config()->set('syscom.meli_public_price_floor_mxn', 0);
        config()->set('syscom.meli_public_price_min_above_cost_mxn', 0);
        config()->set('syscom.meli_min_estimated_net_profit_mxn', 0);
        config()->set('services.meli.pause_syscom_when_stock_at_or_below', 0);
        config()->set('services.meli.sync_skip_noop_puts', true);
        config()->set('services.meli.sync_concurrency', 8);

        $this->httpHistory = [];
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        foreach ([
            'jobs',
            'inventory_reservations',
            'inventory_movements',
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

    public function test_deduplication_business_rules_accounts_missing_items_and_no_side_effects(): void
    {
        $user1 = $this->createMeliUser('u1@example.com', '139184271', 'token-u1');
        $user2 = $this->createMeliUser('u2@example.com', '999888777', 'token-u2');

        // Producto 1 vinculado a 2 publicaciones en 2 cuentas (una auto llanta, otra manual par)
        $p1 = SyscomProduct::create([
            'syscom_producto_id' => 100001,
            'modelo' => 'CAM-HIK-1',
            'stock_hermosillo' => 5,
            'total_existencia' => 10,
            'precio_lista' => 100.00,
            'precio_especial' => 90.00,
            'precio_descuento' => 80.00,
        ]);

        // Producto 2 pasa a stock 0 -> debe pausarse en ML
        $p2 = SyscomProduct::create([
            'syscom_producto_id' => 100002,
            'modelo' => 'SW-TP-2',
            'stock_hermosillo' => 3,
            'total_existencia' => 3,
            'precio_lista' => 50.00,
            'precio_especial' => 45.00,
            'precio_descuento' => 40.00,
        ]);

        // Producto 3 estaba pausado con stock 0 y vuelve a tener stock -> debe reactivarse
        $p3 = SyscomProduct::create([
            'syscom_producto_id' => 100003,
            'modelo' => 'POE-3',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'precio_lista' => 60.00,
            'precio_especial' => 55.00,
            'precio_descuento' => 50.00,
        ]);

        // Producto 4 omitido por API -> debe conservar stock y precios anteriores
        $p4 = SyscomProduct::create([
            'syscom_producto_id' => 100004,
            'modelo' => 'MISSING-4',
            'stock_hermosillo' => 7,
            'total_existencia' => 12,
            'precio_lista' => 77.00,
            'precio_especial' => 70.00,
            'precio_descuento' => 65.00,
        ]);

        // Publicación ajena a SYSCOM (no está en syscom_meli_queues) -> NO debe tocarse
        MeliPublication::create([
            'user_id' => $user1->id,
            'mlm' => 'MLM-NON-SYSCOM',
            'sku' => 'LLANTA-999',
            'status' => 'active',
            'raw' => ['id' => 'MLM-NON-SYSCOM', 'price' => 999.0, 'available_quantity' => 4, 'status' => 'active'],
        ]);

        SyscomMeliQueue::create([
            'user_id' => $user1->id,
            'syscom_product_id' => $p1->id,
            'syscom_producto_id' => $p1->syscom_producto_id,
            'mlm' => 'MLM-P1-U1',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
        ]);
        SyscomMeliQueue::create([
            'user_id' => $user2->id,
            'syscom_product_id' => $p1->id,
            'syscom_producto_id' => $p1->syscom_producto_id,
            'mlm' => 'MLM-P1-U2-MANUAL',
            'price_scope' => 'par',
            'price_mode' => 'manual',
            'desired_price' => 4321.50,
        ]);
        SyscomMeliQueue::create([
            'user_id' => $user1->id,
            'syscom_product_id' => $p2->id,
            'syscom_producto_id' => $p2->syscom_producto_id,
            'mlm' => 'MLM-P2-PAUSE',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
        ]);
        SyscomMeliQueue::create([
            'user_id' => $user1->id,
            'syscom_product_id' => $p3->id,
            'syscom_producto_id' => $p3->syscom_producto_id,
            'mlm' => 'MLM-P3-REACTIVATE',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
        ]);
        SyscomMeliQueue::create([
            'user_id' => $user1->id,
            'syscom_product_id' => $p4->id,
            'syscom_producto_id' => $p4->syscom_producto_id,
            'mlm' => 'MLM-P4-MISSING',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
            'last_stock_synced_at' => now()->addMinute(), // ya sincronizada previamente
        ]);

        MeliPublication::create([
            'user_id' => $user1->id,
            'mlm' => 'MLM-P3-REACTIVATE',
            'sku' => 'SYSCOM-100003',
            'status' => 'paused',
            'raw' => ['id' => 'MLM-P3-REACTIVATE', 'price' => 500.0, 'available_quantity' => 0, 'status' => 'paused'],
        ]);

        $requestedSyscomBatches = [];
        $this->mockSyscomApi(function (array $ids) use (&$requestedSyscomBatches): array {
            $requestedSyscomBatches[] = $ids;

            return [
                [
                    'producto_id' => 100001,
                    'total_existencia' => 20,
                    'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 8]]],
                    'precios' => ['precio_lista' => 110, 'precio_especial' => 95, 'precio_descuento' => 85],
                ],
                [
                    'producto_id' => 100002,
                    'total_existencia' => 5,
                    'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 0]]],
                    'precios' => ['precio_lista' => 50, 'precio_especial' => 45, 'precio_descuento' => 40],
                ],
                [
                    'producto_id' => 100003,
                    'total_existencia' => 6,
                    'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 6]]],
                    'precios' => ['precio_lista' => 60, 'precio_especial' => 55, 'precio_descuento' => 50],
                ],
                // 100004 omitido intencionalmente
            ];
        });

        $this->bindFakeMeliSyncService(static function (string $mlm, array $body): Response {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => $mlm,
                'price' => $body['price'],
                'available_quantity' => $body['available_quantity'] ?? 0,
                'status' => $body['status'] ?? 'active',
            ]));
        });

        $this->artisan('syscom:sync-stock-fast', ['--chunk' => 100])
            ->assertSuccessful();

        // Deduplicación: 100001 se pidió UNA sola vez pese a tener 2 publicaciones
        $this->assertCount(1, $requestedSyscomBatches);
        $this->assertSame([100001, 100002, 100003, 100004], $requestedSyscomBatches[0]);

        // Producto omitido conserva stock y precios anteriores
        $p4->refresh();
        $this->assertSame(7, (int) $p4->stock_hermosillo);
        $this->assertSame('65.00', number_format((float) $p4->precio_descuento, 2, '.', ''));

        // Verificar PUTs enviados a ML: cuentas, precio manual, pausado y reactivación
        $putsByMlm = [];
        foreach ($this->httpHistory as $entry) {
            $uri = (string) $entry['request']->getUri();
            $mlm = basename($uri);
            $putsByMlm[$mlm] = [
                'auth' => $entry['request']->getHeaderLine('Authorization'),
                'body' => json_decode((string) $entry['request']->getBody(), true),
            ];
        }

        $this->assertArrayNotHasKey('MLM-NON-SYSCOM', $putsByMlm);
        $this->assertArrayNotHasKey('MLM-P4-MISSING', $putsByMlm);

        $this->assertSame('Bearer token-u1', $putsByMlm['MLM-P1-U1']['auth']);
        $this->assertSame(8, $putsByMlm['MLM-P1-U1']['body']['available_quantity']);

        $this->assertSame('Bearer token-u2', $putsByMlm['MLM-P1-U2-MANUAL']['auth']);
        $this->assertSame(4321.5, (float) $putsByMlm['MLM-P1-U2-MANUAL']['body']['price']);
        $this->assertSame(8, $putsByMlm['MLM-P1-U2-MANUAL']['body']['available_quantity']);

        $this->assertSame('paused', $putsByMlm['MLM-P2-PAUSE']['body']['status']);
        $this->assertSame(0, $putsByMlm['MLM-P2-PAUSE']['body']['available_quantity']);

        $this->assertSame('active', $putsByMlm['MLM-P3-REACTIVATE']['body']['status']);
        $this->assertSame(6, $putsByMlm['MLM-P3-REACTIVATE']['body']['available_quantity']);

        // Sin jobs en cola ni mutaciones en inventario interno
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('inventory_movements')->count());
        $this->assertSame(0, DB::table('inventory_reservations')->count());
    }

    public function test_recovers_pending_ml_publications_after_partial_api_failure_even_when_changed_is_zero(): void
    {
        $user = $this->createMeliUser('recover@example.com', '139184271', 'token-rec');

        $p1 = SyscomProduct::create([
            'syscom_producto_id' => 200001,
            'modelo' => 'REC-1',
            'stock_hermosillo' => 1,
            'total_existencia' => 1,
            'precio_lista' => 100.00,
            'precio_especial' => 90.00,
            'precio_descuento' => 80.00,
        ]);
        $p2 = SyscomProduct::create([
            'syscom_producto_id' => 200002,
            'modelo' => 'REC-2',
            'stock_hermosillo' => 1,
            'total_existencia' => 1,
            'precio_lista' => 100.00,
            'precio_especial' => 90.00,
            'precio_descuento' => 80.00,
        ]);

        $q1 = SyscomMeliQueue::create([
            'user_id' => $user->id,
            'syscom_product_id' => $p1->id,
            'syscom_producto_id' => $p1->syscom_producto_id,
            'mlm' => 'MLM-REC-1',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
            'last_stock_synced_at' => now()->subHour(),
        ]);
        $q2 = SyscomMeliQueue::create([
            'user_id' => $user->id,
            'syscom_product_id' => $p2->id,
            'syscom_producto_id' => $p2->syscom_producto_id,
            'mlm' => 'MLM-REC-2',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
            'last_stock_synced_at' => now()->subHour(),
        ]);

        // Ambas respuestas SYSCOM devuelven stock nuevo = 9
        $this->mockSyscomApi(static fn (): array => [
            [
                'producto_id' => 200001,
                'total_existencia' => 9,
                'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 9]]],
                'precios' => ['precio_lista' => 100, 'precio_especial' => 90, 'precio_descuento' => 80],
            ],
            [
                'producto_id' => 200002,
                'total_existencia' => 9,
                'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 9]]],
                'precios' => ['precio_lista' => 100, 'precio_especial' => 90, 'precio_descuento' => 80],
            ],
        ]);

        // Corrida 1: MLM-REC-1 OK (200), MLM-REC-2 falla (500)
        $failMlm2 = true;
        $this->bindFakeMeliSyncService(function (string $mlm, array $body) use (&$failMlm2): Response {
            if ($mlm === 'MLM-REC-2' && $failMlm2) {
                return new Response(500, [], 'Internal Server Error');
            }

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => $mlm,
                'price' => $body['price'],
                'available_quantity' => $body['available_quantity'] ?? 0,
                'status' => $body['status'] ?? 'active',
            ]));
        });

        $this->artisan('syscom:sync-stock-fast', ['--chunk' => 100])
            ->assertFailed();

        $this->assertNotNull($q1->fresh()->last_stock_synced_at);
        $this->assertNull($q2->fresh()->last_stock_synced_at);

        // Corrida 2: SYSCOM devuelve exactamente lo mismo (changed = 0), pero MLM-REC-2 sigue pendiente y ahora ML responde 200
        $failMlm2 = false;
        $this->httpHistory = [];

        $this->artisan('syscom:sync-stock-fast', ['--chunk' => 100])
            ->assertSuccessful()
            ->expectsOutputToContain('recuperación tras fallo parcial previo');

        // Solo se reintentó MLM-REC-2
        $retriedMlms = array_map(static fn (array $e): string => basename((string) $e['request']->getUri()), $this->httpHistory);
        $this->assertSame(['MLM-REC-2'], $retriedMlms);
        $this->assertNotNull($q2->fresh()->last_stock_synced_at);
    }

    public function test_sync_ml_only_option_recovers_pre_existing_local_changes_without_calling_syscom_api(): void
    {
        $user = $this->createMeliUser('syncmlonly@example.com', '139184271', 'token-only');

        $p = SyscomProduct::create([
            'syscom_producto_id' => 300001,
            'modelo' => 'ONLY-ML-1',
            'stock_hermosillo' => 14,
            'total_existencia' => 14,
            'precio_lista' => 100.00,
            'precio_especial' => 90.00,
            'precio_descuento' => 80.00,
            'last_synced_at' => now(),
        ]);

        SyscomMeliQueue::create([
            'user_id' => $user->id,
            'syscom_product_id' => $p->id,
            'syscom_producto_id' => $p->syscom_producto_id,
            'mlm' => 'MLM-ONLY-1',
            'price_scope' => 'llanta',
            'price_mode' => 'manual',
            'desired_price' => 1999.00,
            'last_stock_synced_at' => now()->subDay(),
        ]);

        // Publicación local aún refleja stock viejo (2 != 14)
        MeliPublication::create([
            'user_id' => $user->id,
            'mlm' => 'MLM-ONLY-1',
            'sku' => 'SYSCOM-300001',
            'status' => 'active',
            'raw' => ['id' => 'MLM-ONLY-1', 'price' => 1999.00, 'available_quantity' => 2, 'status' => 'active'],
        ]);

        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldNotReceive('getAccessToken');
        $syscomMock->shouldNotReceive('getProductsByIds');
        $syscomMock->shouldReceive('getTipoCambioMxn')->andReturn(18.0);
        $this->app->instance(SyscomApiService::class, $syscomMock);

        $this->bindFakeMeliSyncService(static fn (string $mlm, array $body): Response => new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode(['id' => $mlm, 'price' => $body['price'], 'available_quantity' => $body['available_quantity'], 'status' => 'active'])
        ));

        $this->artisan('syscom:sync-stock-fast', ['--sync-ml-only' => true, '--ml-chunk' => 50])
            ->assertSuccessful();

        $this->assertCount(1, $this->httpHistory);
        $body = json_decode((string) $this->httpHistory[0]['request']->getBody(), true);
        $this->assertSame(14, $body['available_quantity']);
        $this->assertSame(1999.0, (float) $body['price']);
    }

    public function test_5000_products_with_realistic_json_payloads_complete_well_under_128_mib(): void
    {
        $user = $this->createMeliUser('scale@example.com', '139184271', 'token-scale');

        // Payloads representativos (~3.5 KB en raw_detail y ~3.5 KB en meli_publications.raw;
        // 5000 filas completas en memoria con modelos Eloquent superaban 128-256 MiB antes de R4.4).
        $padding = str_repeat('SYSCOM_SPEC_PAYLOAD_DATA_', 140);
        $rawDetailBlob = json_encode(['descripcion_larga' => $padding, 'imagenes' => array_fill(0, 6, 'https://ftp3.syscom.mx/img/sample.jpg')]);
        $now = now()->toDateTimeString();

        $productRows = [];
        $queueRows = [];
        $pubRows = [];

        for ($i = 1; $i <= 5000; $i++) {
            $syscomId = 500000 + $i;
            $mlm = 'MLM500'.str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $productRows[] = [
                'id' => $i,
                'syscom_producto_id' => $syscomId,
                'modelo' => "MOD-{$i}",
                'stock_hermosillo' => 5,
                'total_existencia' => 10,
                'precio_lista' => 120.00,
                'precio_especial' => 100.00,
                'precio_descuento' => 90.00,
                'raw_list' => $rawDetailBlob,
                'raw_detail' => $rawDetailBlob,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $queueRows[] = [
                'id' => $i,
                'user_id' => $user->id,
                'syscom_product_id' => $i,
                'syscom_producto_id' => $syscomId,
                'mlm' => $mlm,
                'price_scope' => 'llanta',
                'price_mode' => 'manual',
                'desired_price' => 2500.00,
                'last_stock_synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            // 4800 ya coinciden con ML (no-op), 200 cambian de stock (5 -> 12)
            $pubRows[] = [
                'user_id' => $user->id,
                'mlm' => $mlm,
                'sku' => "SYSCOM-{$syscomId}",
                'status' => 'active',
                'raw' => json_encode([
                    'id' => $mlm,
                    'price' => 2500.00,
                    'available_quantity' => 5,
                    'status' => 'active',
                    'attributes' => [['id' => 'BRAND', 'value_name' => $padding]],
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($productRows) === 500) {
                DB::table('syscom_products')->insert($productRows);
                DB::table('syscom_meli_queues')->insert($queueRows);
                DB::table('meli_publications')->insert($pubRows);
                $productRows = $queueRows = $pubRows = [];
            }
        }
        unset($rawDetailBlob, $padding);
        gc_collect_cycles();

        $this->mockSyscomApi(static function (array $ids): array {
            $out = [];
            foreach ($ids as $syscomId) {
                $idx = $syscomId - 500000;
                $newStock = ($idx <= 200) ? 12 : 5;
                $newTotal = ($idx <= 200) ? 14 : 10;
                $out[] = [
                    'producto_id' => $syscomId,
                    'total_existencia' => $newTotal,
                    'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => $newStock]]],
                    'precios' => ['precio_lista' => 120, 'precio_especial' => 100, 'precio_descuento' => 90],
                ];
            }

            return $out;
        });

        $putCount = 0;
        $this->bindFakeMeliSyncService(static function (string $mlm, array $body) use (&$putCount): Response {
            $putCount++;

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => $mlm,
                'price' => $body['price'],
                'available_quantity' => $body['available_quantity'] ?? 0,
                'status' => 'active',
            ]));
        }, trackHistory: false);

        $this->artisan('syscom:sync-stock-fast', ['--chunk' => 300, '--ml-chunk' => 100])
            ->assertSuccessful()
            ->expectsOutputToContain('procesados=5000, modificados=200, stock_cambió=200');

        $peakMiB = memory_get_peak_usage(true) / 1048576;

        // Solo los 200 productos modificados dispararon PUT a ML
        $this->assertSame(200, $putCount);
        // Debe permanecer cómodamente debajo de 128 MiB con margen de seguridad
        $this->assertLessThan(96.0, $peakMiB, sprintf('Pico de memoria demasiado alto: %.2f MiB', $peakMiB));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('inventory_movements')->count());
    }

    private function createMeliUser(string $email, string $meliId, string $token): User
    {
        return User::create([
            'name' => 'Seller '.$meliId,
            'email' => $email,
            'password' => bcrypt('test-only'),
            'meli_id' => $meliId,
            'access_token' => $token,
            'expires_at' => now()->addHours(4),
        ]);
    }

    private function mockSyscomApi(\Closure $batchHandler): void
    {
        $apiMock = Mockery::mock(SyscomApiService::class);
        $apiMock->shouldReceive('getAccessToken')->andReturn('fake-syscom-token');
        $apiMock->shouldReceive('resolveBranchCodeByName')->andReturn('26');
        $apiMock->shouldReceive('getTipoCambioMxn')->andReturn(18.0);
        $apiMock->shouldReceive('getProductsByIds')->andReturnUsing(
            static fn (string $token, array $ids) => $batchHandler($ids)
        );
        $this->app->instance(SyscomApiService::class, $apiMock);
    }

    private function bindFakeMeliSyncService(\Closure $putResponder, bool $trackHistory = true): void
    {
        $oauth = Mockery::mock(MeliOAuthService::class);
        $ownership = Mockery::mock(InventoryMeliStockOwnershipService::class);
        $ownership->shouldReceive('legacyAccountIdForUser')->andReturn(1);
        $ownership->shouldReceive('shouldSkipLegacyListing')->andReturn(false);

        $historyRef = &$this->httpHistory;

        $service = new class($oauth, $ownership, $putResponder, $historyRef, $trackHistory) extends MeliSyncService
        {
            private \Closure $putResponder;

            /** @var array<int, array<string, mixed>> */
            private array $historyRef;

            private bool $trackHistory;

            public function __construct(
                MeliOAuthService $meliOAuth,
                InventoryMeliStockOwnershipService $stockOwnership,
                \Closure $putResponder,
                array &$historyRef,
                bool $trackHistory,
            ) {
                $this->putResponder = $putResponder;
                $this->historyRef = &$historyRef;
                $this->trackHistory = $trackHistory;
                parent::__construct($meliOAuth, $stockOwnership);
            }

            protected function buildClient(): void
            {
                $responder = $this->putResponder;
                $handler = HandlerStack::create(function ($request) use ($responder) {
                    $mlm = basename((string) $request->getUri());
                    $body = json_decode((string) $request->getBody(), true) ?: [];

                    return \GuzzleHttp\Promise\Create::promiseFor($responder($mlm, $body));
                });

                if ($this->trackHistory) {
                    $handler->push(Middleware::history($this->historyRef));
                }

                $this->client = new Client([
                    'handler' => $handler,
                    'headers' => [
                        'Authorization' => 'Bearer '.$this->accessToken,
                        'Content-Type' => 'application/json',
                    ],
                    'http_errors' => false,
                    'timeout' => 30,
                ]);
            }
        };

        $this->app->instance(MeliSyncService::class, $service);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('meli_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('price_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('rule_set');
            $table->string('scope');
            $table->string('formula');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'llanta', 'formula' => 'costo * 1.12', 'active' => true]);
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'par', 'formula' => '(costo * 2) * 1.12', 'active' => true]);
        PriceRule::create(['rule_set' => 'syscom', 'scope' => 'juego4', 'formula' => '(costo * 4) * 1.10', 'active' => true]);

        Schema::create('syscom_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('syscom_producto_id')->index();
            $table->string('modelo')->nullable();
            $table->string('titulo')->nullable();
            $table->decimal('precio_lista', 12, 2)->default(0);
            $table->decimal('precio_especial', 12, 2)->default(0);
            $table->decimal('precio_descuento', 12, 2)->default(0);
            $table->integer('total_existencia')->default(0);
            $table->integer('stock_hermosillo')->default(0);
            $table->longText('raw_list')->nullable();
            $table->longText('raw_detail')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('syscom_meli_queues', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('syscom_product_id')->index();
            $table->unsignedBigInteger('syscom_producto_id')->nullable();
            $table->string('mlm')->nullable()->index();
            $table->string('status')->nullable();
            $table->string('price_scope')->default('llanta');
            $table->string('price_mode')->default('auto');
            $table->decimal('desired_price', 12, 2)->nullable();
            $table->timestamp('last_stock_synced_at')->nullable();
            $table->timestamp('last_price_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_publications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('mlm')->index();
            $table->string('sku')->nullable();
            $table->string('status')->nullable();
            $table->json('sub_status')->nullable();
            $table->string('permalink')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->longText('raw')->nullable();
            $table->timestamps();
        });

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at')->default(0);
            $table->unsignedInteger('created_at')->default(0);
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_product_id');
            $table->integer('quantity');
            $table->timestamps();
        });

        Schema::create('inventory_reservations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_product_id');
            $table->integer('quantity');
            $table->timestamps();
        });
    }
}
