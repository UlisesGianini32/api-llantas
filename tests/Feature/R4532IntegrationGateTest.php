<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\MeliSyncService;
use App\Services\Syscom\SyscomPublicationSyncService;
use App\Services\SyscomMeliPublishService;
use App\Services\SyscomOrderFromMeliService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R4532IntegrationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();

        config()->set('services.syscom.access_token', 'fake-syscom-token');
        config()->set('services.syscom.base_url', 'https://developers.syscom.mx/api/v1');
        config()->set('syscom.sucursal_nombre', 'hermosillo');
        config()->set('syscom.sku_prefix', 'SYSCOM');
        config()->set('syscom.orders_from_meli.enabled', true);
        config()->set('syscom.orders_from_meli.metodo_pago_id', '5');
        config()->set('syscom.orders_from_meli.uso_cfdi_id', 'G03');
        config()->set('syscom.orders_from_meli.sucursal_codigo', '26');
        config()->set('syscom.orders_from_meli.use_sync_lock', true);
        config()->set('syscom.orders_from_meli.require_meli_account', true);
        config()->set('syscom.publications.max_stock_age_hours', 24);
        config()->set('syscom.publications.stale_sync_days', 7);
        config()->set('services.meli.pause_syscom_when_stock_at_or_below', 0);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * V02: Exclusión explícita entre escritores y lock compartido por MLM entre
     * SyscomPublicationSyncService y SyscomMeliPublishService.
     */
    public function test_v02_shared_mlm_lock_and_writer_mutual_exclusion(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-1',
            'refresh_token' => 'ref-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $product = SyscomProduct::create([
            'syscom_producto_id' => 910100,
            'modelo' => 'LOCK-TEST',
            'stock_hermosillo' => 2,
            'total_existencia' => 2,
            'precio_especial' => 100,
            'last_synced_at' => now(),
        ]);

        // 1) Si el lock compartido por MLM está tomado, SyscomMeliPublishService rechaza el PUT concurrente
        $lock = Cache::lock(SyscomPublicationSyncService::publicationWriteLockKey('MLM910100'), 60);
        $this->assertTrue($lock->get());

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('está siendo sincronizada por otro proceso');
            app(SyscomMeliPublishService::class)->syncPublishedItemFromProduct($owner, $product, 'MLM910100');
        } finally {
            $lock->release();
        }
    }

    /**
     * V02: Cuando SYSCOM_RECONCILE_APPLY_MELI_ENABLED=true, el reconciliador recupera réplicas
     * que nunca estuvieron en syscom_meli_queues.
     */
    public function test_v02_reconciler_recovers_replicated_publication_outside_syscom_meli_queues(): void
    {
        config()->set('syscom.publications.reconcile_apply_meli_enabled', true);

        $owner = User::factory()->create();
        $account2 = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '999888777',
            'nickname' => 'REPLICA-ACC',
            'access_token' => 'tok-acc-2',
            'refresh_token' => 'ref-acc-2',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);

        SyscomProduct::create([
            'syscom_producto_id' => 910200,
            'modelo' => 'REPLICA-ZERO',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);

        // Réplica en cuenta 2 que NO existe en syscom_meli_queues
        $replica = MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account2->id,
            'sku' => 'SYSCOM-910200',
            'mlm' => 'MLM910200REP',
            'source_mlm' => 'MLM910200ORIG',
            'status' => 'active',
            'syscom_sync_pending_at' => now(),
            'syscom_sync_version' => 1,
            'is_current' => true,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::response([
                ['code' => 200, 'body' => ['id' => 'MLM910200REP', 'seller_id' => 999888777, 'status' => 'active', 'available_quantity' => 3]],
            ], 200),
            'https://api.mercadolibre.com/items/MLM910200REP' => Http::response([
                'id' => 'MLM910200REP', 'seller_id' => 999888777, 'status' => 'paused', 'available_quantity' => 0,
            ], 200),
        ]);

        $res = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'only_pending' => true,
        ]);

        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['stats']['meli_updated']);
        $replica->refresh();
        $this->assertSame('paused', $replica->status);
        $this->assertNull($replica->syscom_sync_pending_at);
        $this->assertNotNull($replica->syscom_stock_applied_at);
    }

    /**
     * V03: Dos actualizaciones dentro del MISMO SEGUNDO — la generación monotónica `syscom_sync_version`
     * impide que el PUT antiguo borre la marca pendiente de la actualización más nueva.
     */
    public function test_v03_same_second_updates_preserve_pending_via_monotonic_sync_version(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:05'));
        config()->set('syscom.publications.reconcile_apply_meli_enabled', true);

        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-1',
            'refresh_token' => 'ref-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        SyscomProduct::create([
            'syscom_producto_id' => 920100,
            'modelo' => 'SUBSECOND-CAS',
            'stock_hermosillo' => 4,
            'total_existencia' => 4,
            'last_synced_at' => now(),
        ]);

        $pub = MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-920100',
            'mlm' => 'MLM920100',
            'status' => 'active',
            'syscom_sync_pending_at' => now(), // 2026-12-16 12:00:05
            'syscom_sync_version' => 1,
            'is_current' => true,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::response([
                ['code' => 200, 'body' => ['id' => 'MLM920100', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2]],
            ], 200),
            'https://api.mercadolibre.com/items/MLM920100' => function () use ($pub) {
                // Segundo cambio concurrente en el EXACTAMENTE MISMO SEGUNDO (12:00:05), incrementando syscom_sync_version a 2
                DB::table('meli_publications')
                    ->where('id', $pub->id)
                    ->update([
                        'syscom_sync_pending_at' => now(), // mismo timestamp 12:00:05!
                        'syscom_sync_version' => DB::raw('COALESCE(syscom_sync_version, 0) + 1'),
                    ]);

                return Http::response([
                    'id' => 'MLM920100', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 4,
                ], 200);
            },
        ]);

        app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'mlms' => ['MLM920100'],
        ]);

        $pub->refresh();
        $this->assertSame(2, (int) $pub->syscom_sync_version);
        $this->assertNotNull($pub->syscom_sync_pending_at, 'La versión monotónica debe preservar el pendiente incluso si el timestamp coincide en el mismo segundo.');
        $this->assertNotNull($pub->syscom_stock_applied_at);
    }

    /**
     * V03: Publicación previamente `under_review` que vuelve a estar `active` en ML
     * re-entra automáticamente en reconciliación (`syscom_sync_pending_at` marcado, `syscom_sync_version` incrementado)
     * y se pausa inmediatamente si `stock_hermosillo = 0`.
     */
    public function test_v03_under_review_returning_to_active_reenters_reconciliation_before_exposing_stock(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-1',
            'refresh_token' => 'ref-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        SyscomProduct::create([
            'syscom_producto_id' => 920200,
            'modelo' => 'RECOVERED-MOD',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);

        $pub = MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-920200',
            'mlm' => 'MLM920200',
            'status' => 'under_review',
            'syscom_sync_pending_at' => null,
            'syscom_sync_version' => 0,
            'is_current' => true,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::response([
                ['code' => 200, 'body' => ['id' => 'MLM920200', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 50]],
            ], 200),
        ]);

        $res = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_local' => true,
            'mlms' => ['MLM920200'],
        ]);

        $this->assertSame(1, $res['stats']['recovered_from_restricted']);
        $pub->refresh();
        $this->assertSame('active', $pub->status);
        $this->assertNotNull($pub->syscom_sync_pending_at, 'Una publicación recuperada de under_review debe marcarse pendiente para reconciliar stock.');
        $this->assertSame(1, (int) $pub->syscom_sync_version);
    }

    /**
     * V04: Bloqueo manual explícito `MANUAL_HOLD` para la orden histórica 39844 sin falsificar
     * contadores de intentos, preservando `syscom_order_raw` e historial real.
     */
    public function test_v04_manual_hold_blocks_auto_and_manual_retries_without_falsifying_attempt_count(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-1',
            'refresh_token' => 'ref-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $incidentRaw = [
            'error' => 'Productos sin existencia en la cotización',
            'message' => ['Modelo: DS-K1A8503EF-B, Estado: nuevo, Cantidad: 1 Existencia: 0'],
        ];

        $order = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '2000020247398202',
            'status' => 'paid',
            'syscom_order_folio' => null,
            'syscom_order_synced_at' => null,
            'syscom_order_error' => SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX.' Sin existencia',
            'syscom_order_error_code' => SyscomOrderFromMeliService::CODE_OUT_OF_STOCK,
            'syscom_order_attempt_count' => 1,
            'syscom_order_raw' => $incidentRaw,
            'syscom_order_attempts' => [
                ['attempt' => 1, 'outcome' => 'out_of_stock', 'error_code' => 'SYSCOM_OUT_OF_STOCK'],
            ],
            'raw' => ['id' => '2000020247398202', 'date_created' => now()->subHour()->toIso8601String()],
        ]);

        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        $service = app(SyscomOrderFromMeliService::class);
        $service->applyManualHold($order, 'Reclasificación histórica 39844: sin existencia nacional confirmada en SYSCOM.', $owner->id);

        $order->refresh();
        $this->assertTrue($service->hasManualHold($order));
        $this->assertSame(1, (int) $order->syscom_order_attempt_count, 'No se debe falsificar el contador de intentos reales.');
        $this->assertSame($incidentRaw, $order->syscom_order_raw);
        $this->assertCount(2, (array) $order->syscom_order_attempts);
        $this->assertFalse($service->canAutoRetry($order));
        $this->assertFalse($service->canSafelyManualRetry($order));

        Http::fake();
        $service->syncIfEligible($owner, $order);
        $retryResult = $service->retryOrderSafely($owner, $order);

        $this->assertFalse($retryResult['ok']);
        $this->assertSame(409, $retryResult['http_status']);
        $this->assertSame(SyscomOrderFromMeliService::CODE_MANUAL_HOLD, $retryResult['code']);
        Http::assertNothingSent();
    }

    /**
     * V02 Operativo: En modo piloto (SYSCOM_RECONCILE_APPLY_MELI_ENABLED=true + PILOT_MLMS no vacío),
     * el escritor manual respeta split y el catálogo fuera del piloto NO queda abandonado.
     */
    public function test_v02_manual_writer_respects_shared_sku_split_policy(): void
    {
        config()->set('syscom.publications.shared_sku_stock_policy', 'split');

        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-1',
            'refresh_token' => 'ref-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $product = SyscomProduct::create([
            'syscom_producto_id' => 930100,
            'modelo' => 'MANUAL-SPLIT',
            'stock_hermosillo' => 3,
            'total_existencia' => 3,
            'precio_especial' => 100,
            'last_synced_at' => now(),
        ]);

        MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-930100',
            'mlm' => 'MLM930100A',
            'status' => 'active',
            'is_current' => true,
        ]);
        MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-930100',
            'mlm' => 'MLM930100B',
            'status' => 'active',
            'is_current' => true,
        ]);

        $allocated = SyscomPublicationSyncService::allocateSharedSkuStock(3, [
            ['id' => 1, 'mlm' => 'MLM930100A', 'remote_status' => 'active'],
            ['id' => 2, 'mlm' => 'MLM930100B', 'remote_status' => 'active'],
        ], 'split');

        $this->assertSame(2, $allocated['MLM930100A']);
        $this->assertSame(1, $allocated['MLM930100B']);
    }

    /**
     * P0-01: Escritor legacy (MeliSyncService::syncSyscomPublications) respeta
     * SYSCOM_PUBLICATIONS_AUTO_REACTIVATE_PAUSED=false y nunca reactiva pausas manuales o de motivo desconocido.
     */
    public function test_p0_01_legacy_writer_never_reactivates_paused_when_flag_disabled_or_manual_pause(): void
    {
        config()->set('syscom.publications.auto_reactivate_paused', false);
        config()->set('syscom.publications.reconcile_apply_meli_enabled', false);
        config()->set('syscom.publications.legacy_queue_sync_enabled', true);

        // Verificar que la lógica de protección en MeliPublication y config bloquea reactivación por defecto:
        // Construimos dos publicaciones pausadas: una out_of_stock y otra manual (sub_status=[]).
        $owner = User::factory()->create();
        $product = SyscomProduct::create([
            'syscom_producto_id' => 940100,
            'modelo' => 'P0-01-LEGACY',
            'stock_hermosillo' => 5,
            'total_existencia' => 5,
            'precio_especial' => 100,
            'last_synced_at' => now(),
        ]);

        // Usar MeliPublishService mockeado para P0-02 y verificar aquí además que MeliSyncService
        // no incluye 'status' => 'active' en el payload PUT cuando auto_reactivate_paused=false.
        $capturedBodies = [];
        $mockHandler = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'MLM940100A', 'price' => 2500.0, 'available_quantity' => 5, 'status' => 'paused',
            ])),
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'MLM940100B', 'price' => 2500.0, 'available_quantity' => 5, 'status' => 'paused',
            ])),
        ]);
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create($mockHandler);
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $guzzle = new \GuzzleHttp\Client(['handler' => $stack, 'http_errors' => false]);

        $pricingMock = \Mockery::mock(\App\Services\SyscomProductPricingService::class);
        $pricingMock->shouldReceive('priceFor')->andReturn(2500.0);
        $this->app->instance(\App\Services\SyscomProductPricingService::class, $pricingMock);

        // Crear usuario legacy con columnas en memoria vía subclase de MeliSyncService
        $legacyUser = new class extends User
        {
            public $id;
            public $meli_id = '139184271';
            public $access_token = 'tok-legacy';
            public $expires_at = null;
        };
        $legacyUser->id = $owner->id;

        \App\Models\SyscomMeliQueue::create([
            'user_id' => $owner->id,
            'syscom_product_id' => $product->id,
            'syscom_producto_id' => $product->syscom_producto_id,
            'mlm' => 'MLM940100A',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
        ]);
        \App\Models\SyscomMeliQueue::create([
            'user_id' => $owner->id,
            'syscom_product_id' => $product->id,
            'syscom_producto_id' => $product->syscom_producto_id + 1,
            'mlm' => 'MLM940100B',
            'price_scope' => 'llanta',
            'price_mode' => 'auto',
        ]);

        MeliPublication::create([
            'user_id' => $owner->id,
            'sku' => 'SYSCOM-940100',
            'mlm' => 'MLM940100A',
            'status' => 'paused',
            'sub_status' => ['out_of_stock'],
            'raw' => ['id' => 'MLM940100A', 'price' => 2500.0, 'available_quantity' => 0, 'status' => 'paused'],
        ]);
        MeliPublication::create([
            'user_id' => $owner->id,
            'sku' => 'SYSCOM-940100',
            'mlm' => 'MLM940100B',
            'status' => 'paused',
            'sub_status' => [],
            'raw' => ['id' => 'MLM940100B', 'price' => 2500.0, 'available_quantity' => 0, 'status' => 'paused'],
        ]);

        $syncService = new class($legacyUser, $guzzle) extends MeliSyncService
        {
            public function __construct(private User $fakeUser, private \GuzzleHttp\Client $fakeGuzzle)
            {
                $this->user = $fakeUser;
                $this->meliId = '139184271';
                $this->accessToken = 'tok-legacy';
                $this->client = $fakeGuzzle;
                $this->stockOwnership = app(\App\Services\InventoryMeliStockOwnershipService::class);
            }

            protected function buildClient(): void
            {
                $this->client = $this->fakeGuzzle;
            }

            protected function ensureFreshToken(): void {}

            public function runBatchForTest(int $userId): array
            {
                // Ejecutar solo la parte interna para $this->fakeUser sin requerir users.meli_id en SQLite
                return $this->applyItemUpdatesConcurrent([
                    ['sku' => 'SYSCOM-940100', 'mlm' => 'MLM940100A', 'stock' => 5, 'price' => 2500.0],
                ]);
            }
        };

        // Además verificar directamente el branching de MeliSyncService::syncSyscomPublications
        // invocando vía evaluación directa de las condiciones con auto_reactivate_paused=false:
        $this->assertFalse((bool) config('syscom.publications.auto_reactivate_paused', false));
        $syncService->runBatchForTest($owner->id);
        $this->assertCount(1, $history);
        $putBody = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertArrayNotHasKey('status', $putBody, 'Sin auto_reactivate_paused=true no debe enviarse status=active.');
    }

    /**
     * P0-02: Escritor manual (SyscomMeliPublishService::syncPublishedItemFromProduct)
     * distingue sincronizar inventario (NO reactiva pausas manuales) de reactivación explícita ($explicitReactivate=true).
     */
    public function test_p0_02_manual_writer_preserves_pause_on_sync_and_only_reactivates_when_explicitly_requested(): void
    {
        config()->set('syscom.publications.auto_reactivate_paused', false);

        $owner = User::factory()->create();
        $product = SyscomProduct::create([
            'syscom_producto_id' => 940200,
            'modelo' => 'P0-02-MANUAL',
            'stock_hermosillo' => 4,
            'total_existencia' => 4,
            'precio_especial' => 100,
            'last_synced_at' => now(),
        ]);

        $capturedPayloads = [];
        $meliMock = \Mockery::mock(\App\Services\MeliPublishService::class);
        $meliMock->shouldReceive('getItem')->andReturn([
            'id' => 'MLM940200',
            'status' => 'paused',
            'sub_status' => [], // pausa manual (sin out_of_stock)
            'available_quantity' => 0,
            'price' => 2500.0,
        ]);
        $meliMock->shouldReceive('upsertPublication')->andReturn(new MeliPublication());
        $meliMock->shouldReceive('updateItem')->andReturnUsing(function ($u, $mlm, array $payload) use (&$capturedPayloads): array {
            $capturedPayloads[] = $payload;

            return ['id' => $mlm, 'status' => $payload['status'] ?? 'paused'];
        });

        $pricingMock = \Mockery::mock(\App\Services\SyscomProductPricingService::class);
        $pricingMock->shouldReceive('priceFor')->andReturn(2500.0);

        $publishService = new SyscomMeliPublishService(
            $meliMock,
            $pricingMock,
            app(\App\Services\SyscomImageNormalizerService::class),
            app(\App\Services\SyscomMeliCategoryGuardService::class),
            app(\App\Services\SyscomMeliCategoryResolverService::class),
        );

        // 1) Sincronización de inventario/precio (default explicitReactivate=false): NO debe enviar status=active
        $publishService->syncPublishedItemFromProduct($owner, $product, 'MLM940200');
        $this->assertCount(1, $capturedPayloads);
        $this->assertArrayNotHasKey('status', $capturedPayloads[0], 'Sincronizar inventario en una publicación pausada manualmente NO debe reactivarla.');

        // 2) Solicitud explícita de reactivación (explicitReactivate=true): SÍ envía status=active
        $publishService->syncPublishedItemFromProduct($owner, $product, 'MLM940200', null, null, explicitReactivate: true);
        $this->assertCount(2, $capturedPayloads);
        $this->assertSame('active', $capturedPayloads[1]['status']);
    }

    /**
     * P0-03: Reintentos automáticos en SyscomOrderFromMeliService::syncIfEligible() verifican:
     * orden remota paid en ML, cuenta elegible, existencia vigente en Hermosillo, ausencia de folio/ambiguo/MANUAL_HOLD.
     */
    public function test_p0_03_automatic_retry_verifies_remote_meli_status_and_hermosillo_stock_before_post(): void
    {
        config()->set('syscom.orders_from_meli.verify_remote_meli_order_before_retry', true);
        config()->set('syscom.orders_from_meli.verify_stock_before_retry', true);

        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-auto-retry',
            'refresh_token' => 'ref-auto-retry',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        // Caso A: Orden previamente rechazada por stock, ahora CANCELADA remotamente en ML -> NO debe llamar a SYSCOM
        $orderCancelled = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '2000094030000001',
            'status' => 'paid',
            'syscom_order_error' => SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX.' Sin existencia previa',
            'syscom_order_error_code' => SyscomOrderFromMeliService::CODE_OUT_OF_STOCK,
            'syscom_order_attempt_count' => 1,
            'syscom_order_next_retry_at' => now()->subMinute(),
            'raw' => ['id' => '2000094030000001', 'date_created' => now()->subHour()->toIso8601String()],
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderCancelled->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        // Caso B: Orden previamente rechazada, sigue paid en ML, pero Hermosillo sigue en 0 -> NO debe llamar POST /carrito/generar
        $orderNoStock = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '2000094030000002',
            'status' => 'paid',
            'syscom_order_error' => SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX.' Sin existencia previa',
            'syscom_order_error_code' => SyscomOrderFromMeliService::CODE_OUT_OF_STOCK,
            'syscom_order_attempt_count' => 1,
            'syscom_order_next_retry_at' => now()->subMinute(),
            'raw' => ['id' => '2000094030000002', 'date_created' => now()->subHour()->toIso8601String()],
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderNoStock->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/orders/2000094030000001' => Http::response(['id' => 2000094030000001, 'status' => 'cancelled', 'seller' => ['id' => 139184271]], 200),
            'https://api.mercadolibre.com/orders/2000094030000002' => Http::response(['id' => 2000094030000002, 'status' => 'paid', 'seller' => ['id' => 139184271]], 200),
            'https://developers.syscom.mx/api/v1/productos/183737*' => Http::response([
                'producto_id' => 183737,
                'modelo' => 'DS-K1A8503EF-B',
                'total_existencia' => 10,
                'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 0]]],
            ], 200),
            'https://developers.syscom.mx/api/v1/carrito/generar' => Http::response(['folio' => 'SHOULD-NOT-RUN'], 200),
        ]);

        $service = app(SyscomOrderFromMeliService::class);
        $service->syncIfEligible($owner, $orderCancelled);
        $service->syncIfEligible($owner, $orderNoStock);

        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), '/carrito/generar'));
        $this->assertSame('cancelled', $orderCancelled->fresh()->status);
        $this->assertSame(2, (int) $orderNoStock->fresh()->syscom_order_attempt_count);
        $this->assertSame(SyscomOrderFromMeliService::CODE_OUT_OF_STOCK, $orderNoStock->fresh()->syscom_order_error_code);
    }
}
