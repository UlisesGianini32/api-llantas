<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Syscom\SyscomPublicationSyncService;
use App\Services\SyscomOrderFromMeliService;
use App\Support\SyscomHermosilloStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R4531AdversarialHardeningTest extends TestCase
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
        config()->set('syscom.orders_from_meli.allowed_meli_account_ids', []);
        config()->set('syscom.orders_from_meli.sync_after', '');
        config()->set('syscom.orders_from_meli.max_order_age_hours', 72);
        config()->set('syscom.orders_from_meli.verify_stock_before_retry', true);
        config()->set('syscom.orders_from_meli.verify_remote_meli_order_before_retry', true);
        config()->set('syscom.publications.max_stock_age_hours', 24);
        config()->set('syscom.publications.stale_sync_days', 7);
        config()->set('services.meli.pause_syscom_when_stock_at_or_below', 0);
    }

    private function seedOrderAndAccount(string $orderId = '2000099900000001'): array
    {
        $owner = User::factory()->create();
        $operator = User::factory()->create();

        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-owner-1',
            'refresh_token' => 'ref-owner-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $order = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'raw' => ['id' => $orderId, 'date_created' => now()->subMinutes(5)->toIso8601String(), 'status' => 'paid'],
        ]);

        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        return [$owner, $operator, $account, $order->fresh(['items', 'meliAccount.user'])];
    }

    /**
     * P0-3.3 / P0-3.4: Write-ahead durable guard MUST be persisted BEFORE HTTP POST leaves the server.
     * Even if the Cache lock expires mid-request, a second worker sees AMBIGUOUS_MANUAL_VERIFY in DB
     * and refuses to send a duplicate POST.
     */
    public function test_durable_pre_post_guard_blocks_second_worker_even_if_cache_lock_expires(): void
    {
        [$owner, , , $order] = $this->seedOrderAndAccount('2000099900000002');
        $service = app(SyscomOrderFromMeliService::class);
        $postCount = 0;

        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => function () use ($owner, $order, $service, &$postCount) {
                $postCount++;

                // 1) Confirmar que la marca durable ya existe en BD ANTES de recibir respuesta HTTP.
                $dbRow = MeliOrder::query()->find($order->id);
                $this->assertNotNull($dbRow);
                $this->assertTrue($service->hasAmbiguousError($dbRow));
                $this->assertSame('in_flight', $dbRow->syscom_order_attempts[0]['outcome']);

                // 2) Simular expiración del Cache lock mientras el HTTP POST sigue en vuelo.
                Cache::lock('syscom:ml-order:2000099900000002')->forceRelease();

                // 3) Un segundo worker intenta comprar la misma orden -> DEBE bloquearse por BD sin emitir 2do POST.
                $service->syncIfEligible($owner, MeliOrder::query()->find($order->id));

                return Http::response([
                    'resumen' => ['folio_pedido' => '576-8888888/26-API'],
                    'orden_compra' => 'ML-2000099900000002',
                ], 200);
            },
        ]);

        $service->syncIfEligible($owner, $order);

        $this->assertSame(1, $postCount, 'Nunca debe emitirse un segundo POST aunque el Cache lock expire en vuelo.');
        $order->refresh();
        $this->assertSame('576-8888888/26-API', $order->syscom_order_folio);
        $this->assertSame(1, (int) $order->syscom_order_attempt_count);
    }

    /**
     * P0-3.7: Respuesta contradictoria (folio válido + campo error) debe clasificarse como AMBIGUOUS_MANUAL_VERIFY.
     */
    public function test_contradictory_response_with_both_folio_and_error_is_classified_ambiguous(): void
    {
        $classification = SyscomOrderFromMeliService::classifySyscomResponse(
            httpStatus: 200,
            json: [
                'error' => 'Advertencia parcial de surtido',
                'resumen' => ['folio_pedido' => '576-5934968/26-API'],
            ],
            rawBody: '',
            expectedOrdenCompra: 'ML-2000099900000003',
        );

        $this->assertSame('ambiguous', $classification['outcome']);
        $this->assertSame(SyscomOrderFromMeliService::CODE_AMBIGUOUS, $classification['code']);
        $this->assertNull($classification['folio']);
        $this->assertFalse($classification['retryable']);
    }

    /**
     * P0-3.8: Orden localmente `paid` pero cancelada remotamente en Mercado Libre -> reintento abortado (409).
     */
    public function test_manual_retry_aborts_when_order_is_cancelled_remotely_in_meli(): void
    {
        [, $operator, , $order] = $this->seedOrderAndAccount('2000099900000004');
        $order->update([
            'syscom_order_error' => SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX.' Sin stock previo',
            'syscom_order_error_code' => SyscomOrderFromMeliService::CODE_OUT_OF_STOCK,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/orders/2000099900000004' => Http::response([
                'id' => 2000099900000004,
                'status' => 'cancelled',
                'seller' => ['id' => 139184271],
            ], 200),
        ]);

        $this->actingAs($operator);
        $resp = $this->postJson(route('syscom.meli.pedidos.retry', $order));
        $resp->assertStatus(409)
            ->assertJson([
                'success' => false,
                'code' => 'ORDER_CANCELLED_REMOTELY',
            ]);

        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), 'syscom'));
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    /**
     * P0-3.9 / P0-5: Operador distinto al propietario + stock desconocido (sin desglose Hermosillo pero con nacional > 0).
     */
    public function test_manual_retry_records_operator_vs_owner_and_blocks_on_unknown_branch_stock(): void
    {
        [$owner, $operator, , $order] = $this->seedOrderAndAccount('2000099900000005');
        $order->update([
            'syscom_order_error' => SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX.' Sin stock previo',
            'syscom_order_error_code' => SyscomOrderFromMeliService::CODE_OUT_OF_STOCK,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/orders/2000099900000005' => Http::response([
                'id' => 2000099900000005,
                'status' => 'paid',
                'seller' => ['id' => 139184271],
            ], 200),
            'https://developers.syscom.mx/api/v1/productos/183737*' => Http::response([
                'producto_id' => 183737,
                'modelo' => 'DS-K1A8503EF-B',
                'total_existencia' => 25,
                // Sin sucursal Hermosillo en `existencia.detalle` -> stock local DESCONOCIDO (nunca usar nacional!)
                'existencia' => ['nuevo' => 25, 'detalle' => []],
            ], 200),
        ]);

        $this->actingAs($operator);
        $resp = $this->postJson(route('syscom.meli.pedidos.retry', $order));
        $resp->assertStatus(503)
            ->assertJson([
                'success' => false,
                'code' => 'SYSCOM_STOCK_UNKNOWN',
            ]);

        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), '/carrito/generar'));

        $order->refresh();
        $lastAttempt = $order->syscom_order_attempts[count($order->syscom_order_attempts) - 1];
        $this->assertSame($operator->id, $lastAttempt['acting_user_id']);
        $this->assertSame($owner->id, $lastAttempt['account_owner_user_id']);
    }

    /**
     * P0-3.10: Asignación manual de folio bloqueada con 409 mientras hay compra en curso (lock tomado).
     */
    public function test_manual_folio_assignment_is_blocked_while_purchase_lock_is_active(): void
    {
        [, $operator, , $order] = $this->seedOrderAndAccount('2000099900000006');

        $lock = Cache::lock('syscom:ml-order:2000099900000006', 60);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($operator);
            $resp = $this->putJson(route('syscom.meli.pedidos.update_folio', $order), [
                'syscom_order_folio' => '576-1234567/26-API',
            ]);
            $resp->assertStatus(409)
                ->assertJson(['success' => false]);
            $this->assertNull($order->fresh()->syscom_order_folio);
        } finally {
            $lock->release();
        }
    }

    /**
     * P0-4: Casos borde de asignación determinista (1 pieza / 2 pubs, 2 piezas / 5 pubs, política disabled por defecto).
     */
    public function test_deterministic_shared_sku_allocation_and_disabled_default(): void
    {
        $twoPubs = [
            ['mlm' => 'MLM-B', 'remote_status' => 'active', 'id' => 20],
            ['mlm' => 'MLM-A', 'remote_status' => 'active', 'id' => 10],
        ];

        // Política por defecto = disabled -> NO redistribuye automáticamente con stock > 0
        $disabledAlloc = SyscomPublicationSyncService::allocateSharedSkuStock(1, $twoPubs);
        $this->assertSame(['MLM-B' => null, 'MLM-A' => null], $disabledAlloc);

        // 1 pieza entre 2 publicaciones en split -> 1 a la primaria (menor id), 0 a la secundaria
        $alloc1of2 = SyscomPublicationSyncService::allocateSharedSkuStock(1, $twoPubs, 'split');
        $this->assertSame(['MLM-A' => 1, 'MLM-B' => 0], $alloc1of2);

        // 2 piezas entre 5 publicaciones en split -> [1, 1, 0, 0, 0] determinista sin importar el orden de entrada
        $fivePubs = [
            ['mlm' => 'MLM-5', 'remote_status' => 'active', 'id' => 50],
            ['mlm' => 'MLM-2', 'remote_status' => 'active', 'id' => 20],
            ['mlm' => 'MLM-4', 'remote_status' => 'paused', 'id' => 5],
            ['mlm' => 'MLM-1', 'remote_status' => 'active', 'id' => 10],
            ['mlm' => 'MLM-3', 'remote_status' => 'active', 'id' => 30],
        ];
        $alloc2of5 = SyscomPublicationSyncService::allocateSharedSkuStock(2, $fivePubs, 'split');
        $this->assertSame([
            'MLM-1' => 1,
            'MLM-2' => 1,
            'MLM-3' => 0,
            'MLM-5' => 0,
            'MLM-4' => 0,
        ], $alloc2of5);
        $this->assertSame(2, array_sum($alloc2of5));
    }

    /**
     * P0-4: Orden reducción-primero — si falla la reducción en Pub B, el incremento en Pub A se BLOQUEA.
     */
    public function test_reduction_failure_blocks_increase_on_same_sku_to_prevent_overexposure(): void
    {
        config()->set('syscom.publications.reconcile_apply_meli_enabled', true);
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

        SyscomProduct::create([
            'syscom_producto_id' => 700100,
            'modelo' => 'RED-FIRST',
            'stock_hermosillo' => 2,
            'total_existencia' => 2,
            'last_synced_at' => now(),
        ]);

        // Pub A (id menor): actualmente tiene 0 (necesita INCREMENTO a 1)
        MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-700100',
            'mlm' => 'MLM700100A',
            'status' => 'active',
            'raw' => ['id' => 'MLM700100A', 'status' => 'active', 'available_quantity' => 0],
            'is_current' => true,
        ]);

        // Pub B (id mayor): actualmente tiene 5 (necesita REDUCCIÓN a 1)
        MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-700100',
            'mlm' => 'MLM700100B',
            'status' => 'active',
            'raw' => ['id' => 'MLM700100B', 'status' => 'active', 'available_quantity' => 5],
            'is_current' => true,
        ]);

        $putOrder = [];
        Http::fake(function ($request) use (&$putOrder) {
            $url = (string) $request->url();
            if (strtoupper($request->method()) === 'GET') {
                return Http::response([
                    ['code' => 200, 'body' => ['id' => 'MLM700100A', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 0]],
                    ['code' => 200, 'body' => ['id' => 'MLM700100B', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 5]],
                ], 200);
            }

            $mlm = basename(parse_url($url, PHP_URL_PATH));
            $putOrder[] = $mlm;

            // La reducción en MLM700100B falla con HTTP 500
            return Http::response(['message' => 'Internal error'], 500);
        });

        $res = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'skus' => ['SYSCOM-700100'],
            'max_attempts' => 1,
        ]);

        $this->assertFalse($res['ok']);
        $this->assertSame(['MLM700100B'], $putOrder, 'Solo debe intentarse la reducción primero; al fallar, MLM700100A NO debe recibir PUT de incremento.');
        $this->assertSame(1, $res['stats']['meli_increases_blocked_by_reduction']);
    }

    /**
     * P0-4 / P0-5: Protección de pausadas manualmente, Full, catálogo, variaciones y stock stale/desconocido.
     */
    public function test_protects_manual_pause_full_catalog_variations_and_stale_stock(): void
    {
        config()->set('syscom.publications.reconcile_apply_meli_enabled', true);
        config()->set('syscom.publications.auto_reactivate_paused', false);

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

        // Producto fresco con stock 5
        SyscomProduct::create([
            'syscom_producto_id' => 800100,
            'modelo' => 'FRESH-5',
            'stock_hermosillo' => 5,
            'total_existencia' => 5,
            'last_synced_at' => now(),
        ]);

        // Producto obsoleto (last_synced_at hace 48h > max_stock_age_hours=24)
        SyscomProduct::create([
            'syscom_producto_id' => 800101,
            'modelo' => 'STALE-5',
            'stock_hermosillo' => 5,
            'total_existencia' => 5,
            'last_synced_at' => now()->subHours(48),
        ]);

        foreach ([
            ['sku' => 'SYSCOM-800100', 'mlm' => 'MLM800MANUAL'],
            ['sku' => 'SYSCOM-800100', 'mlm' => 'MLM800FULL'],
            ['sku' => 'SYSCOM-800100', 'mlm' => 'MLM800CATALOG'],
            ['sku' => 'SYSCOM-800100', 'mlm' => 'MLM800VARS'],
            ['sku' => 'SYSCOM-800101', 'mlm' => 'MLM800STALE'],
        ] as $row) {
            MeliPublication::create([
                'user_id' => $owner->id,
                'meli_account_id' => $account->id,
                'sku' => $row['sku'],
                'mlm' => $row['mlm'],
                'status' => 'active',
                'is_current' => true,
            ]);
        }

        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::response([
                ['code' => 200, 'body' => ['id' => 'MLM800MANUAL', 'seller_id' => 139184271, 'status' => 'paused', 'sub_status' => [], 'available_quantity' => 0]],
                ['code' => 200, 'body' => ['id' => 'MLM800FULL', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 1, 'shipping' => ['logistic_type' => 'fulfillment']]],
                ['code' => 200, 'body' => ['id' => 'MLM800CATALOG', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 1, 'catalog_listing' => true]],
                ['code' => 200, 'body' => ['id' => 'MLM800VARS', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 1, 'variations' => [['id' => 1]]]],
                ['code' => 200, 'body' => ['id' => 'MLM800STALE', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 1]],
            ], 200),
        ]);

        $res = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
        ]);

        Http::assertNotSent(static fn ($req): bool => strtoupper($req->method()) === 'PUT');
        $this->assertSame(3, $res['stats']['meli_skipped_inventory_model']);
        $this->assertSame(1, $res['stats']['stock_stale']);
        $this->assertSame(1, $res['stats']['meli_skipped_unconfirmed_stock']);
        $this->assertSame(0, $res['stats']['meli_updated']);
    }

    /**
     * P0-6: Compare-And-Swap en syscom_sync_pending_at + separación entre GET (last_sync_at) y PUT (syscom_stock_applied_at).
     */
    public function test_cas_preserves_newer_pending_marker_and_get_never_clears_pending_put(): void
    {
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
            'syscom_producto_id' => 900100,
            'modelo' => 'CAS-ITEM',
            'stock_hermosillo' => 4,
            'total_existencia' => 4,
            'last_synced_at' => now(),
        ]);

        $oldPending = now()->subMinutes(5);
        $newerPending = now()->addSeconds(30);

        $pub = MeliPublication::create([
            'user_id' => $owner->id,
            'meli_account_id' => $account->id,
            'sku' => 'SYSCOM-900100',
            'mlm' => 'MLM900100',
            'status' => 'active',
            'syscom_sync_pending_at' => $oldPending,
            'syscom_stock_applied_at' => null,
            'is_current' => true,
        ]);

        // 1) GET-only (--apply-local) actualiza last_sync_at, NO actualiza syscom_stock_applied_at y NO borra syscom_sync_pending_at
        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::response([
                ['code' => 200, 'body' => ['id' => 'MLM900100', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2]],
            ], 200),
            'https://api.mercadolibre.com/items/MLM900100' => function () use ($pub, $newerPending) {
                // Simular un nuevo cambio de stock concurrente mientras el PUT está en vuelo
                DB::table('meli_publications')
                    ->where('id', $pub->id)
                    ->update(['syscom_sync_pending_at' => $newerPending]);

                return Http::response([
                    'id' => 'MLM900100',
                    'seller_id' => 139184271,
                    'status' => 'active',
                    'available_quantity' => 4,
                ], 200);
            },
        ]);

        app(SyscomPublicationSyncService::class)->reconcile([
            'apply_local' => true,
            'mlms' => ['MLM900100'],
        ]);

        $pub->refresh();
        $this->assertNotNull($pub->last_sync_at);
        $this->assertNull($pub->syscom_stock_applied_at, 'Un GET-only nunca debe marcar syscom_stock_applied_at.');
        $this->assertNotNull($pub->syscom_sync_pending_at, 'Un GET-only nunca debe limpiar un PUT pendiente.');

        // 2) Ahora --apply-meli ejecuta PUT, pero en vuelo entra $newerPending -> CAS debe PRESERVAR $newerPending
        app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'mlms' => ['MLM900100'],
        ]);

        $pub->refresh();
        $this->assertNotNull($pub->syscom_stock_applied_at);
        $this->assertNotNull($pub->syscom_sync_pending_at, 'CAS debe preservar la marca pendiente creada concurrentemente durante el PUT.');
        $this->assertSame($newerPending->format('Y-m-d H:i:s'), $pub->syscom_sync_pending_at->format('Y-m-d H:i:s'));
    }

    /**
     * P1-7: Feature flag gate, paginación determinista --after-id y pilot allowlist.
     */
    public function test_feature_flag_blocks_apply_meli_by_default_and_cursor_pagination_advances(): void
    {
        config()->set('syscom.publications.reconcile_apply_meli_enabled', false);

        // 1) --apply-meli bloqueado por feature flag por defecto
        $blocked = app(SyscomPublicationSyncService::class)->reconcile(['apply_meli' => true]);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('blocked', $blocked['mode']);

        // 2) Paginación determinista con --after-id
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

        $p1 = MeliPublication::create(['user_id' => $owner->id, 'meli_account_id' => $account->id, 'sku' => 'SYSCOM-1', 'mlm' => 'MLM1', 'status' => 'paused', 'is_current' => true]);
        $p2 = MeliPublication::create(['user_id' => $owner->id, 'meli_account_id' => $account->id, 'sku' => 'SYSCOM-2', 'mlm' => 'MLM2', 'status' => 'paused', 'is_current' => true]);

        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::sequence()
                ->push([['code' => 200, 'body' => ['id' => 'MLM1', 'seller_id' => 139184271, 'status' => 'paused', 'available_quantity' => 0]]], 200)
                ->push([['code' => 200, 'body' => ['id' => 'MLM2', 'seller_id' => 139184271, 'status' => 'paused', 'available_quantity' => 0]]], 200),
        ]);

        $page1 = app(SyscomPublicationSyncService::class)->reconcile(['limit' => 1, 'after_id' => 0]);
        $this->assertSame($p1->id, $page1['last_processed_id']);
        $this->assertSame('MLM1', $page1['rows'][0]['mlm']);

        $page2 = app(SyscomPublicationSyncService::class)->reconcile(['limit' => 1, 'after_id' => $page1['last_processed_id']]);
        $this->assertSame($p2->id, $page2['last_processed_id']);
        $this->assertSame('MLM2', $page2['rows'][0]['mlm']);

        // 3) Confianza de stock Hermosillo
        $unknown = SyscomHermosilloStock::resolveBranchStockWithConfidence(['detalle' => []], '26', 'hermosillo', 12);
        $this->assertSame('unknown', $unknown['status']);
        $this->assertNull($unknown['stock']);

        $confirmedZero = SyscomHermosilloStock::resolveBranchStockWithConfidence(['detalle' => []], '26', 'hermosillo', 0);
        $this->assertSame('confirmed_zero', $confirmedZero['status']);
        $this->assertSame(0, $confirmedZero['stock']);
    }
}
