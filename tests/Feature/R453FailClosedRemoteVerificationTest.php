<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\SyscomOrderFromMeliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R453FailClosedRemoteVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();

        config()->set('services.syscom.access_token', 'fake-syscom-token');
        config()->set('services.syscom.base_url', 'https://developers.syscom.mx/api/v1');
        config()->set('services.meli.client_id', 'fake-meli-client-id');
        config()->set('services.meli.client_secret', 'fake-meli-client-secret');
        config()->set('syscom.sucursal_nombre', 'hermosillo');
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
    }

    private function createRetryableOrder(?MeliAccount $account, string $orderId): MeliOrder
    {
        $order = MeliOrder::create([
            'meli_account_id' => $account?->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'syscom_order_error' => SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX.' Sin existencia previa',
            'syscom_order_error_code' => SyscomOrderFromMeliService::CODE_OUT_OF_STOCK,
            'syscom_order_attempt_count' => 1,
            'syscom_order_next_retry_at' => now()->subMinute(),
            'raw' => ['id' => $orderId, 'date_created' => now()->subHour()->toIso8601String()],
        ]);

        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        return $order->fresh(['items', 'meliAccount.user']);
    }

    /**
     * Caso 1 & 5: Cuenta sin token recuperable (sin access_token ni refresh_token) ->
     * bloquea TANTO reintento manual COMO automático sin emitir POST a SYSCOM.
     */
    public function test_account_without_recoverable_token_blocks_manual_and_auto_retry_without_post(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'NO-TOKEN',
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'is_default' => true,
        ]);

        $order = $this->createRetryableOrder($account, '2000095000000001');

        Http::fake();
        $service = app(SyscomOrderFromMeliService::class);

        // Reintento automático bloqueado (fail-closed)
        $service->syncIfEligible($owner, $order);
        // Reintento manual bloqueado (fail-closed)
        $manual = $service->retryOrderSafely($owner, $order);

        $this->assertFalse($manual['ok']);
        $this->assertSame(503, $manual['http_status']);
        $this->assertSame('ACCOUNT_AUTH_UNAVAILABLE', $manual['code']);
        Http::assertNothingSent();
    }

    /**
     * Caso 2 & 5: Cuenta inexistente (meli_account_id nulo aun con require_meli_account=false) ->
     * bloquea TANTO reintento manual COMO automático sin emitir POST ni sustituir con usuario ajeno.
     */
    public function test_missing_account_blocks_manual_and_auto_retry_without_post(): void
    {
        config()->set('syscom.orders_from_meli.require_meli_account', false);

        $otherUser = User::factory()->create();
        $order = $this->createRetryableOrder(null, '2000095000000002');

        Http::fake();
        $service = app(SyscomOrderFromMeliService::class);

        $service->syncIfEligible($otherUser, $order);
        $manual = $service->retryOrderSafely($otherUser, $order);

        $this->assertFalse($manual['ok']);
        $this->assertSame(422, $manual['http_status']);
        $this->assertSame('ACCOUNT_NOT_FOUND', $manual['code']);
        Http::assertNothingSent();
    }

    /**
     * Caso 3 & 5: Renovación de token OAuth fallida ->
     * bloquea TANTO reintento manual COMO automático sin emitir POST a SYSCOM.
     */
    public function test_failed_oauth_token_refresh_blocks_manual_and_auto_retry_without_post(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'EXPIRED-ACC',
            'access_token' => null,
            'refresh_token' => 'expired-refresh-token',
            'expires_at' => now()->subHour(),
            'is_default' => true,
        ]);

        $order = $this->createRetryableOrder($account, '2000095000000003');

        Http::fake([
            'https://api.mercadolibre.com/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
            'https://developers.syscom.mx/*' => Http::response(['folio' => 'SHOULD-NOT-RUN'], 200),
        ]);

        $service = app(SyscomOrderFromMeliService::class);

        $service->syncIfEligible($owner, $order);
        $manual = $service->retryOrderSafely($owner, $order);

        $this->assertFalse($manual['ok']);
        $this->assertSame(503, $manual['http_status']);
        $this->assertSame('ACCOUNT_AUTH_UNAVAILABLE', $manual['code']);
        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), 'syscom'));
    }

    /**
     * Caso 4 & 5: Orden remota no verificable (HTTP 500 o vendedor/ID incoherente) ->
     * bloquea TANTO reintento manual COMO automático sin emitir POST a SYSCOM.
     */
    public function test_unverifiable_or_mismatched_remote_order_blocks_manual_and_auto_retry_without_post(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'valid-tok',
            'refresh_token' => 'valid-ref',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $order500 = $this->createRetryableOrder($account, '2000095000000004');
        $orderSellerMismatch = $this->createRetryableOrder($account, '2000095000000005');

        Http::fake([
            'https://api.mercadolibre.com/orders/2000095000000004' => Http::response(['message' => 'Internal error'], 500),
            'https://api.mercadolibre.com/orders/2000095000000005' => Http::response([
                'id' => '2000095000000005',
                'status' => 'paid',
                'seller' => ['id' => 999999999], // distinto de 139184271
            ], 200),
            'https://developers.syscom.mx/*' => Http::response(['folio' => 'SHOULD-NOT-RUN'], 200),
        ]);

        $service = app(SyscomOrderFromMeliService::class);

        $service->syncIfEligible($owner, $order500);
        $manual500 = $service->retryOrderSafely($owner, $order500);
        $this->assertFalse($manual500['ok']);
        $this->assertSame(503, $manual500['http_status']);
        $this->assertSame('REMOTE_ORDER_CHECK_UNAVAILABLE', $manual500['code']);

        $service->syncIfEligible($owner, $orderSellerMismatch);
        $manualMismatch = $service->retryOrderSafely($owner, $orderSellerMismatch);
        $this->assertFalse($manualMismatch['ok']);
        $this->assertSame(409, $manualMismatch['http_status']);
        $this->assertSame('REMOTE_SELLER_MISMATCH', $manualMismatch['code']);

        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), 'syscom'));
    }

    /**
     * Caso 6: Reintento válido con todas las verificaciones aprobadas (incluyendo renovación de token
     * expirado vía MeliAccountApiClient, identidad orden/vendedor coherente, estado paid y stock Hermosillo).
     */
    public function test_valid_retry_refreshes_expired_token_verifies_order_and_stock_and_creates_folio(): void
    {
        $missingCols = array_values(array_filter(
            ['meli_id', 'access_token', 'refresh_token', 'expires_at', 'official_store_id'],
            static fn (string $col): bool => ! \Illuminate\Support\Facades\Schema::hasColumn('users', $col)
        ));
        if ($missingCols !== []) {
            \Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table) use ($missingCols): void {
                if (in_array('meli_id', $missingCols, true)) {
                    $table->string('meli_id')->nullable();
                }
                if (in_array('access_token', $missingCols, true)) {
                    $table->text('access_token')->nullable();
                }
                if (in_array('refresh_token', $missingCols, true)) {
                    $table->text('refresh_token')->nullable();
                }
                if (in_array('expires_at', $missingCols, true)) {
                    $table->timestamp('expires_at')->nullable();
                }
                if (in_array('official_store_id', $missingCols, true)) {
                    $table->unsignedBigInteger('official_store_id')->nullable();
                }
            });
        }

        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => null, // expirado/vacío, pero recuperable vía refresh_token
            'refresh_token' => 'valid-refresh-tok',
            'expires_at' => now()->subMinutes(10),
            'is_default' => true,
        ]);

        $order = $this->createRetryableOrder($account, '2000095000000006');

        Http::fake([
            'https://api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'fresh-access-token',
                'refresh_token' => 'fresh-refresh-token',
                'expires_in' => 21600,
            ], 200),
            'https://api.mercadolibre.com/orders/2000095000000006' => Http::response([
                'id' => 2000095000000006,
                'status' => 'paid',
                'seller' => ['id' => 139184271],
            ], 200),
            'https://developers.syscom.mx/api/v1/productos/183737*' => Http::response([
                'producto_id' => 183737,
                'modelo' => 'DS-K1A8503EF-B',
                'total_existencia' => 5,
                'existencia' => ['detalle' => [['codigo' => '26', 'nombre' => 'Hermosillo', 'cantidad' => 2]]],
            ], 200),
            'https://developers.syscom.mx/api/v1/carrito/generar' => Http::response([
                'resumen' => ['folio_pedido' => '576-9090909/26-API'],
                'orden_compra' => 'ML-2000095000000006',
            ], 200),
        ]);

        $service = app(SyscomOrderFromMeliService::class);
        $res = $service->retryOrderSafely($owner, $order);

        $this->assertTrue($res['ok']);
        $this->assertSame(200, $res['http_status']);
        $this->assertSame('576-9090909/26-API', $res['folio']);
        $this->assertSame('fresh-access-token', $account->fresh()->access_token);
        $this->assertSame('576-9090909/26-API', $order->fresh()->syscom_order_folio);
    }

    /**
     * Caso 7: Respuesta HTTP 200 con status=paid pero identidad remota incompleta o inconsistente
     * (sin id remoto, sin seller.id remoto, o con id remoto distinto) bloquea manual y automático sin POST a SYSCOM.
     */
    public function test_http_200_paid_with_incomplete_or_mismatched_remote_identity_blocks_manual_and_auto_retry_without_post(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'valid-tok',
            'refresh_token' => 'valid-ref',
            'expires_at' => now()->addHours(2),
            'is_default' => true,
        ]);

        $orderMissingId = $this->createRetryableOrder($account, '2000095000000007');
        $orderMissingSeller = $this->createRetryableOrder($account, '2000095000000008');
        $orderMismatchedId = $this->createRetryableOrder($account, '2000095000000009');

        Http::fake([
            'https://api.mercadolibre.com/orders/2000095000000007' => Http::response([
                'status' => 'paid',
                'seller' => ['id' => 139184271],
            ], 200),
            'https://api.mercadolibre.com/orders/2000095000000008' => Http::response([
                'id' => 2000095000000008,
                'status' => 'paid',
            ], 200),
            'https://api.mercadolibre.com/orders/2000095000000009' => Http::response([
                'id' => 2000095000009999,
                'status' => 'paid',
                'seller' => ['id' => 139184271],
            ], 200),
        ]);

        $service = app(SyscomOrderFromMeliService::class);

        $service->syncIfEligible($owner, $orderMissingId);
        $manualMissingId = $service->retryOrderSafely($owner, $orderMissingId);
        $this->assertFalse($manualMissingId['ok']);
        $this->assertSame(503, $manualMissingId['http_status']);
        $this->assertSame('REMOTE_ORDER_ID_MISSING', $manualMissingId['code']);

        $service->syncIfEligible($owner, $orderMissingSeller);
        $manualMissingSeller = $service->retryOrderSafely($owner, $orderMissingSeller);
        $this->assertFalse($manualMissingSeller['ok']);
        $this->assertSame(503, $manualMissingSeller['http_status']);
        $this->assertSame('REMOTE_SELLER_ID_MISSING', $manualMissingSeller['code']);

        $service->syncIfEligible($owner, $orderMismatchedId);
        $manualMismatchedId = $service->retryOrderSafely($owner, $orderMismatchedId);
        $this->assertFalse($manualMismatchedId['ok']);
        $this->assertSame(409, $manualMismatchedId['http_status']);
        $this->assertSame('REMOTE_ORDER_ID_MISMATCH', $manualMismatchedId['code']);

        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), 'syscom'));
    }

    /**
     * Caso 8: Cuenta local sin meli_user_id verificable bloquea manual y automático sin POST a SYSCOM,
     * incluso si Mercado Libre devolviera HTTP 200 con status=paid.
     */
    public function test_account_without_verifiable_meli_user_id_blocks_manual_and_auto_retry_without_post(): void
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '   ',
            'nickname' => 'SIN-SELLER-ID',
            'access_token' => 'valid-tok',
            'refresh_token' => 'valid-ref',
            'expires_at' => now()->addHours(2),
            'is_default' => true,
        ]);

        $order = $this->createRetryableOrder($account, '2000095000000010');

        Http::fake([
            'https://api.mercadolibre.com/orders/2000095000000010' => Http::response([
                'id' => 2000095000000010,
                'status' => 'paid',
                'seller' => ['id' => 139184271],
            ], 200),
        ]);

        $service = app(SyscomOrderFromMeliService::class);

        $service->syncIfEligible($owner, $order);
        $manual = $service->retryOrderSafely($owner, $order);

        $this->assertFalse($manual['ok']);
        $this->assertSame(422, $manual['http_status']);
        $this->assertSame('ACCOUNT_SELLER_UNVERIFIABLE', $manual['code']);

        Http::assertNotSent(static fn ($req): bool => str_contains((string) $req->url(), 'syscom'));
    }
}
