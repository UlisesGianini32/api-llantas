<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Syscom\SyscomPublicationSyncService;
use App\Services\SyscomApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\TestCase;

class R453SyscomPublicationReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SyscomPublicationSyncService::resetSchemaCache();
        Sleep::fake();

        config()->set('syscom.sucursal_nombre', 'hermosillo');
        config()->set('syscom.sku_prefix', 'SYSCOM');
        config()->set('syscom.publications.shared_sku_stock_policy', 'split');
        config()->set('syscom.publications.reconcile_apply_meli_enabled', true);
        config()->set('syscom.publications.stale_sync_days', 7);
        config()->set('syscom.publications.max_stock_age_hours', 24);
        config()->set('services.meli.pause_syscom_when_stock_at_or_below', 0);
    }

    private function seedAccounts(): array
    {
        $user = User::factory()->create();

        $account1 = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-acc-1',
            'refresh_token' => 'ref-acc-1',
            'expires_at' => now()->addHours(5),
            'is_default' => true,
        ]);

        $account2 = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '999888777',
            'nickname' => 'TOBEAUTY',
            'access_token' => 'tok-acc-2',
            'refresh_token' => 'ref-acc-2',
            'expires_at' => now()->addHours(5),
            'is_default' => false,
        ]);

        return [$user, $account1, $account2];
    }

    /**
     * Casos 8, 10, 13, 14 y 20:
     * - Dos publicaciones vigentes del mismo SKU (MLM5981235382 sin cuenta + MLM6043523618 cuenta 1)
     * - Estado local active y remoto paused
     * - Stock cero confirmado
     * - Modo dry-run sin modificaciones comerciales ni locales
     * - Modo --apply-local reconcilia estado y asigna meli_account_id tras verificar seller_id
     */
    public function test_two_publications_same_sku_unassigned_account_and_dry_run_vs_apply_local(): void
    {
        [$user, $account1] = $this->seedAccounts();

        SyscomProduct::create([
            'syscom_producto_id' => 183737,
            'modelo' => 'DS-K1A8503EF-B',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);

        $pub1 = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => null,
            'sku' => 'SYSCOM-183737',
            'mlm' => 'MLM5981235382',
            'status' => 'paused',
            'last_sync_at' => now()->subDays(20),
            'raw' => ['id' => 'MLM5981235382', 'status' => 'paused', 'available_quantity' => 0],
            'is_current' => true,
        ]);

        $pub2 = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-183737',
            'mlm' => 'MLM6043523618',
            'status' => 'active',
            'last_sync_at' => now()->subDays(50),
            'raw' => ['id' => 'MLM6043523618', 'status' => 'active', 'available_quantity' => 2],
            'is_current' => true,
        ]);

        // Publicación de llanta (no SYSCOM): nunca debe ser tocada
        $tirePub = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'LLANTA-20555R16',
            'mlm' => 'MLM1111111111',
            'status' => 'active',
            'raw' => ['id' => 'MLM1111111111', 'status' => 'active', 'available_quantity' => 10],
            'is_current' => true,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items*' => Http::response([
                [
                    'code' => 200,
                    'body' => [
                        'id' => 'MLM5981235382',
                        'seller_id' => 139184271,
                        'status' => 'paused',
                        'sub_status' => ['out_of_stock'],
                        'available_quantity' => 0,
                    ],
                ],
                [
                    'code' => 200,
                    'body' => [
                        'id' => 'MLM6043523618',
                        'seller_id' => 139184271,
                        'status' => 'paused',
                        'sub_status' => ['out_of_stock'],
                        'available_quantity' => 0,
                    ],
                ],
            ], 200),
        ]);

        // 1) Modo dry-run: no modifica BD ni envía PUT a Mercado Libre
        $this->artisan('syscom:reconcile-publications', [
            '--dry-run' => true,
            '--sku' => 'SYSCOM-183737',
        ])->assertSuccessful();

        Http::assertNotSent(static fn ($req): bool => strtoupper($req->method()) === 'PUT');
        $pub1->refresh();
        $pub2->refresh();
        $this->assertNull($pub1->meli_account_id);
        $this->assertSame('active', $pub2->status);

        // Conflicto --dry-run + --apply-meli debe rechazarse
        $this->artisan('syscom:reconcile-publications', [
            '--dry-run' => true,
            '--apply-meli' => true,
        ])->assertExitCode(2);

        // 2) Modo --apply-local: actualiza ambas publicaciones y asigna meli_account_id tras verificar seller_id
        $this->artisan('syscom:reconcile-publications', [
            '--apply-local' => true,
            '--sku' => 'SYSCOM-183737',
        ])->assertSuccessful();

        Http::assertNotSent(static fn ($req): bool => strtoupper($req->method()) === 'PUT');

        $pub1->refresh();
        $pub2->refresh();
        $tirePub->refresh();

        $this->assertSame($account1->id, $pub1->meli_account_id);
        $this->assertSame('paused', $pub2->status);
        $this->assertSame(0, (int) data_get($pub2->raw, 'item.available_quantity'));
        $this->assertSame('active', $tirePub->status);
    }

    /**
     * Caso 9 y 8b: Publicaciones de cuentas diferentes del mismo SKU + distribución de stock compartido.
     */
    public function test_multiple_accounts_use_respective_tokens_and_split_shared_sku_stock(): void
    {
        [$user, $account1, $account2] = $this->seedAccounts();

        SyscomProduct::create([
            'syscom_producto_id' => 200100,
            'modelo' => 'CAM-SHARED',
            'stock_hermosillo' => 3,
            'total_existencia' => 10,
            'last_synced_at' => now(),
        ]);

        $p1 = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-200100',
            'mlm' => 'MLM2001001',
            'status' => 'active',
            'raw' => ['id' => 'MLM2001001', 'status' => 'active', 'available_quantity' => 5],
            'is_current' => true,
        ]);

        $p2 = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account2->id,
            'sku' => 'SYSCOM-200100',
            'mlm' => 'MLM2001002',
            'status' => 'active',
            'raw' => ['id' => 'MLM2001002', 'status' => 'active', 'available_quantity' => 5],
            'is_current' => true,
        ]);

        $putLog = [];
        Http::fake(function ($request) use (&$putLog) {
            $url = (string) $request->url();
            $method = strtoupper($request->method());
            $auth = $request->header('Authorization')[0] ?? '';

            if ($method === 'GET' && str_contains($url, 'MLM2001001')) {
                return Http::response([[
                    'code' => 200,
                    'body' => ['id' => 'MLM2001001', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 5],
                ]], 200);
            }

            if ($method === 'GET' && str_contains($url, 'MLM2001002')) {
                return Http::response([[
                    'code' => 200,
                    'body' => ['id' => 'MLM2001002', 'seller_id' => 999888777, 'status' => 'active', 'available_quantity' => 5],
                ]], 200);
            }

            if ($method === 'PUT') {
                $mlm = basename(parse_url($url, PHP_URL_PATH));
                $putLog[$mlm] = ['auth' => $auth, 'body' => $request->data()];

                return Http::response([
                    'id' => $mlm,
                    'seller_id' => $mlm === 'MLM2001001' ? 139184271 : 999888777,
                    'status' => 'active',
                    'available_quantity' => $request->data()['available_quantity'],
                ], 200);
            }

            return Http::response([], 404);
        });

        $result = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'skus' => ['SYSCOM-200100'],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['stats']['shared_sku_overexposure']);
        $this->assertSame('Bearer tok-acc-1', $putLog['MLM2001001']['auth']);
        $this->assertSame('Bearer tok-acc-2', $putLog['MLM2001002']['auth']);

        // Stock Hermosillo = 3 dividido entre 2 publicaciones activas -> 2 y 1 (suma = 3, nunca sobreexpone)
        $this->assertSame(2, (int) $putLog['MLM2001001']['body']['available_quantity']);
        $this->assertSame(1, (int) $putLog['MLM2001002']['body']['available_quantity']);
    }

    /**
     * Caso 11: Vendedor remoto distinto del esperado -> bloqueado, sin sobrescribir cuenta ni enviar PUT.
     */
    public function test_seller_mismatch_blocks_local_overwrite_and_meli_put(): void
    {
        [$user, $account1] = $this->seedAccounts();

        SyscomProduct::create([
            'syscom_producto_id' => 300100,
            'modelo' => 'MISMATCH-1',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);

        $pub = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-300100',
            'mlm' => 'MLM3001001',
            'status' => 'active',
            'raw' => ['id' => 'MLM3001001', 'status' => 'active', 'available_quantity' => 4],
            'is_current' => true,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items*' => Http::response([[
                'code' => 200,
                'body' => [
                    'id' => 'MLM3001001',
                    'seller_id' => 777777777, // Vendedor remoto distinto de 139184271
                    'status' => 'active',
                    'available_quantity' => 4,
                ],
            ]], 200),
        ]);

        $result = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'mlms' => ['MLM3001001'],
        ]);

        $this->assertSame(1, $result['stats']['seller_mismatch']);
        $this->assertSame(1, $result['stats']['meli_skipped_seller_mismatch']);
        $this->assertSame(0, $result['stats']['meli_updated']);
        Http::assertNotSent(static fn ($req): bool => strtoupper($req->method()) === 'PUT');

        $pub->refresh();
        $this->assertSame($account1->id, $pub->meli_account_id);
        $this->assertSame('active', $pub->status);
    }

    /**
     * Caso 12: Publicación under_review con cantidad positiva (258 unidades) ->
     * actualiza estado local a under_review, NUNCA envía PUT ni intenta reactivar.
     */
    public function test_under_review_with_positive_quantity_updates_local_status_and_never_puts(): void
    {
        [$user, $account1] = $this->seedAccounts();

        SyscomProduct::create([
            'syscom_producto_id' => 400100,
            'modelo' => 'MOD-258',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);

        $pub = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-400100',
            'mlm' => 'MLM4001001',
            'status' => 'active',
            'syscom_sync_pending_at' => now(),
            'raw' => ['id' => 'MLM4001001', 'status' => 'active', 'available_quantity' => 258],
            'is_current' => true,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items*' => Http::response([[
                'code' => 200,
                'body' => [
                    'id' => 'MLM4001001',
                    'seller_id' => 139184271,
                    'status' => 'under_review',
                    'sub_status' => ['forbidden'],
                    'available_quantity' => 258,
                ],
            ]], 200),
        ]);

        $result = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'mlms' => ['MLM4001001'],
        ]);

        $this->assertSame(1, $result['stats']['moderated']);
        $this->assertSame(1, $result['stats']['local_updated']);
        $this->assertSame(1, $result['stats']['meli_skipped_moderated']);
        $this->assertSame(0, $result['stats']['meli_updated']);
        Http::assertNotSent(static fn ($req): bool => strtoupper($req->method()) === 'PUT');

        $pub->refresh();
        $this->assertSame('under_review', $pub->status);
        $this->assertSame(['forbidden'], $pub->sub_status);
        $this->assertNull($pub->syscom_sync_pending_at);
    }

    /**
     * Caso 14 (activo con stock cero confirmado -> pausado en ML) y Caso 15 (fallo de API sin confirmación de stock).
     */
    public function test_confirmed_zero_stock_pauses_active_listing_while_unknown_api_stock_preserves_previous(): void
    {
        [$user, $account1] = $this->seedAccounts();

        $pZero = SyscomProduct::create([
            'syscom_producto_id' => 500100,
            'modelo' => 'ZERO-CONFIRMED',
            'stock_hermosillo' => 4,
            'total_existencia' => 4,
        ]);

        $pUnknown = SyscomProduct::create([
            'syscom_producto_id' => 500101,
            'modelo' => 'API-NO-EXISTENCIA',
            'stock_hermosillo' => 6,
            'total_existencia' => 10,
        ]);

        $pubZero = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-500100',
            'mlm' => 'MLM5001001',
            'status' => 'active',
            'raw' => ['id' => 'MLM5001001', 'status' => 'active', 'available_quantity' => 4],
            'is_current' => true,
        ]);

        // Simular syscom:sync-stock-fast --no-sync-ml:
        // 500100 devuelve existencia Hermosillo 0 confirmada; 500101 devuelve payload sin bloque existencia (stock desconocido)
        $apiMock = Mockery::mock(SyscomApiService::class);
        $apiMock->shouldReceive('getAccessToken')->andReturn('tok');
        $apiMock->shouldReceive('resolveBranchCodeByName')->andReturn('26');
        $apiMock->shouldReceive('getProductsByIds')->andReturn([
            [
                'producto_id' => 500100,
                'total_existencia' => 5,
                'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 0]]],
            ],
            [
                'producto_id' => 500101,
                'total_existencia' => 10,
                // Sin clave 'existencia' -> stock desconocido, debe conservar 6
            ],
        ]);
        $this->app->instance(SyscomApiService::class, $apiMock);

        $this->artisan('syscom:sync-stock-fast', ['--no-sync-ml' => true])
            ->assertSuccessful();

        $pZero->refresh();
        $pUnknown->refresh();
        $pubZero->refresh();

        $this->assertSame(0, (int) $pZero->stock_hermosillo);
        $this->assertNotNull($pubZero->syscom_sync_pending_at, 'El cambio de stock debe generar trabajo durable en meli_publications.');
        $this->assertSame(6, (int) $pUnknown->stock_hermosillo, 'Stock desconocido por API incompleta nunca debe sobreescribirse a 0.');

        // Ahora reconciliar con --apply-meli: debe pausar MLM5001001
        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::response([[
                'code' => 200,
                'body' => ['id' => 'MLM5001001', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 4],
            ]], 200),
            'https://api.mercadolibre.com/items/MLM5001001' => Http::response([
                'id' => 'MLM5001001',
                'seller_id' => 139184271,
                'status' => 'paused',
                'available_quantity' => 0,
            ], 200),
        ]);

        $res = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'only_pending' => true,
        ]);

        $this->assertTrue($res['ok']);
        $this->assertSame(1, $res['stats']['meli_updated']);
        $pubZero->refresh();
        $this->assertSame('paused', $pubZero->status);
        $this->assertNull($pubZero->syscom_sync_pending_at);
    }

    /**
     * Casos 16 y 17: HTTP 429 y reanudación tras sincronización parcial.
     */
    public function test_http_429_and_partial_sync_recovery_via_pending_marker(): void
    {
        [$user, $account1] = $this->seedAccounts();

        SyscomProduct::create([
            'syscom_producto_id' => 600101,
            'modelo' => 'REC-A',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);
        SyscomProduct::create([
            'syscom_producto_id' => 600102,
            'modelo' => 'REC-B',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'last_synced_at' => now(),
        ]);

        $pubA = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-600101',
            'mlm' => 'MLM600101',
            'status' => 'active',
            'syscom_sync_pending_at' => now(),
            'raw' => ['id' => 'MLM600101', 'status' => 'active', 'available_quantity' => 2],
            'is_current' => true,
        ]);
        $pubB = MeliPublication::create([
            'user_id' => $user->id,
            'meli_account_id' => $account1->id,
            'sku' => 'SYSCOM-600102',
            'mlm' => 'MLM600102',
            'status' => 'active',
            'syscom_sync_pending_at' => now(),
            'raw' => ['id' => 'MLM600102', 'status' => 'active', 'available_quantity' => 2],
            'is_current' => true,
        ]);

        // Corrida 1: PUT de MLM600101 OK, PUT de MLM600102 recibe 429 en sus 2 intentos.
        // Corrida 2 (--only-pending): solo reanuda MLM600102 y recibe 200.
        Http::fake([
            'https://api.mercadolibre.com/items?*' => Http::sequence()
                ->push([
                    ['code' => 200, 'body' => ['id' => 'MLM600101', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2]],
                    ['code' => 200, 'body' => ['id' => 'MLM600102', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2]],
                ], 200)
                ->push([
                    ['code' => 200, 'body' => ['id' => 'MLM600102', 'seller_id' => 139184271, 'status' => 'active', 'available_quantity' => 2]],
                ], 200),
            'https://api.mercadolibre.com/items/MLM600101' => Http::response([
                'id' => 'MLM600101', 'seller_id' => 139184271, 'status' => 'paused', 'available_quantity' => 0,
            ], 200),
            'https://api.mercadolibre.com/items/MLM600102' => Http::sequence()
                ->push(['message' => 'Too Many Requests'], 429, ['Retry-After' => '1'])
                ->push(['message' => 'Too Many Requests'], 429, ['Retry-After' => '1'])
                ->push(['id' => 'MLM600102', 'seller_id' => 139184271, 'status' => 'paused', 'available_quantity' => 0], 200),
        ]);

        $run1 = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'only_pending' => true,
            'max_attempts' => 2,
            'max_retry_delay' => 1,
        ]);

        $this->assertFalse($run1['ok']);
        $this->assertSame(1, $run1['stats']['meli_updated']);
        $this->assertSame(1, $run1['stats']['meli_failed']);
        $this->assertSame(1, $run1['stats']['rate_limited_429']);

        $pubA->refresh();
        $pubB->refresh();
        $this->assertSame('paused', $pubA->status);
        $this->assertNull($pubA->syscom_sync_pending_at);
        $this->assertSame('active', $pubB->status);
        $this->assertNotNull($pubB->syscom_sync_pending_at, 'La publicación con 429 debe permanecer pendiente para reanudación.');

        // Corrida 2 (--only-pending): solo reanuda MLM600102 y completa exitosamente
        $run2 = app(SyscomPublicationSyncService::class)->reconcile([
            'apply_meli' => true,
            'only_pending' => true,
        ]);

        $this->assertTrue($run2['ok']);
        $this->assertSame(1, $run2['stats']['evaluated']);
        $this->assertSame(1, $run2['stats']['meli_updated']);
        $pubB->refresh();
        $this->assertSame('paused', $pubB->status);
        $this->assertNull($pubB->syscom_sync_pending_at);
    }
}
