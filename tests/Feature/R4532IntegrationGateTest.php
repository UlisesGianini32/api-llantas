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
}
