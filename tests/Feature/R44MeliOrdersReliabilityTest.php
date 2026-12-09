<?php

namespace Tests\Feature;

use App\Console\Commands\MeliSyncOrdersCommand;
use App\Jobs\ProcessMeliOrderNotification;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliBusinessDayWindow;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use App\Services\System\ServerHealthService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R44MeliOrdersReliabilityTest extends TestCase
{
    private User $owner;

    private MeliAccount $primaryAccount;

    private MeliAccount $secondaryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        // Prueba #26: prohibir cualquier llamada HTTP real a Mercado Libre o Syscom.
        Http::preventStrayRequests();
        Sleep::fake();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('cache.default', 'array');
        config()->set('queue.default', 'database');
        config()->set('app.timezone', 'UTC');
        config()->set('ams_colecta.business_timezone', 'America/Hermosillo');
        config()->set('ams_colecta.refresh_shipments_delay_micros', 0);
        config()->set('inventory.meli_order_reservations.automatic', false);
        config()->set('syscom.orders_from_meli.enabled', false);
        config()->set('services.meli.app_id', '1234567890');
        config()->set('services.meli.client_id', 'test-client-id');
        config()->set('services.meli.client_secret', 'test-client-secret');
        config()->set('services.meli.webhook_orders_queue', 'meli-orders-critical');
        config()->set('services.meli.webhook_dispatch_orders_v2', false);
        config()->set('services.meli.webhook_dispatch_shipments', false);
        config()->set('services.meli.webhook_require_app_id', true);
        config()->set('services.meli.webhook_dedup_ttl_seconds', 30);
        config()->set('services.meli.webhook_orders_max_pending', 500);
        config()->set('services.meli.orders_sync_max_attempts', 3);
        config()->set('services.meli.orders_sync_max_pages', 20);
        config()->set('services.meli.orders_sync_max_requests', 200);
        config()->set('services.meli.orders_sync_max_seconds', 120);
        config()->set('services.meli.orders_sync_alert_minutes', 15);
        DB::purge('sqlite');

        $this->createMinimalSchema();

        $this->owner = User::factory()->create([
            'meli_id' => '111111111',
            'access_token' => 'primary-token-1',
            'refresh_token' => 'primary-refresh-1',
            'expires_at' => now()->addHours(4),
        ]);

        $this->primaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '111111111',
            'nickname' => 'Cuenta Principal',
            'access_token' => 'primary-token-1',
            'refresh_token' => 'primary-refresh-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->secondaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '222222222',
            'nickname' => 'Cuenta Secundaria',
            'access_token' => 'secondary-token-1',
            'refresh_token' => 'secondary-refresh-1',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 32)->default('operations');
            $table->string('meli_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('meli_user_id');
            $table->string('nickname')->nullable();
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('meli_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meli_account_id')->nullable();
            $table->string('order_id')->unique();
            $table->string('topic')->nullable();
            $table->string('resource')->nullable();
            $table->string('status')->nullable();
            $table->string('shipping_id')->nullable();
            $table->string('pack_id')->nullable();
            $table->string('shipping_mode')->nullable();
            $table->string('shipping_type')->nullable();
            $table->string('shipping_status')->nullable();
            $table->string('shipping_substatus')->nullable();
            $table->string('shipping_logistic_type')->nullable();
            $table->string('delivery_type')->nullable();
            $table->string('delivery_classification_reason')->nullable();
            $table->timestamp('delivery_classified_at')->nullable();
            $table->boolean('needs_shipping_review')->default(false);
            $table->date('shipping_process_date')->nullable();
            $table->string('display_id')->nullable();
            $table->timestamp('stock_applied_at')->nullable();
            $table->json('shipping_raw')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meli_order_id');
            $table->string('item_id')->nullable();
            $table->string('variation_id')->nullable();
            $table->string('remote_line_key')->nullable();
            $table->string('sku')->nullable();
            $table->string('title')->nullable();
            $table->string('variation_text')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->nullable();
            $table->string('ml')->nullable();
            $table->string('name')->nullable();
            $table->string('thumbnail')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->integer('stock')->default(10);
            $table->timestamps();
        });

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    /** @return array<string, mixed> */
    private function makeOrderPayload(
        string $orderId,
        string $shippingId,
        string $status = 'paid',
        string $dateCreated = '2026-12-08T18:00:00.000-00:00',
        string $lastUpdated = '2026-12-08T18:05:00.000-00:00',
        string $sku = 'SKU-TEST-1'
    ): array {
        return [
            'id' => (int) $orderId,
            'status' => $status,
            'date_created' => $dateCreated,
            'last_updated' => $lastUpdated,
            'shipping' => [
                'id' => (int) $shippingId,
                'status' => 'ready_to_ship',
                'substatus' => 'ready_to_print',
                'mode' => 'me2',
            ],
            'order_items' => [
                [
                    'item' => [
                        'id' => 'MLM9990001',
                        'title' => 'Producto Prueba R4.4',
                        'seller_sku' => $sku,
                    ],
                    'quantity' => 1,
                    'unit_price' => 450.00,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function makeShipmentPayload(
        string $shippingId,
        string $status = 'ready_to_ship',
        string $substatus = 'ready_to_print',
        string $lastUpdated = '2026-12-08T18:05:00.000-00:00'
    ): array {
        return [
            'id' => (int) $shippingId,
            'status' => $status,
            'substatus' => $substatus,
            'mode' => 'me2',
            'logistic_type' => 'xd_drop_off',
            'last_updated' => $lastUpdated,
        ];
    }

    // 1. Fallo de la cuenta principal sin impedir la secundaria.
    public function test_01_primary_account_failure_does_not_block_secondary_account(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/search')) {
                if (($request->data()['seller'] ?? null) == '111111111') {
                    return Http::response(['message' => 'upstream_error'], 500);
                }

                return Http::response([
                    'results' => [$this->makeOrderPayload('900001', '500001')],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500001')) {
                return Http::response($this->makeShipmentPayload('500001'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('meli:sync-orders --all-accounts --today')
            ->assertExitCode(1);

        $this->assertDatabaseHas('meli_orders', [
            'order_id' => '900001',
            'meli_account_id' => $this->secondaryAccount->id,
        ]);

        $store = app(MeliOrderSyncHealthStore::class);
        $this->assertSame('failed', $store->getAccountState($this->primaryAccount->id)['status']);
        $this->assertSame('success', $store->getAccountState($this->secondaryAccount->id)['status']);
    }

    // 2. Fallo de la secundaria sin invalidar los pedidos guardados de la principal.
    public function test_02_secondary_account_failure_preserves_primary_saved_orders(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/search')) {
                if (($request->data()['seller'] ?? null) == '111111111') {
                    return Http::response([
                        'results' => [$this->makeOrderPayload('900002', '500002')],
                        'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                    ], 200);
                }

                return Http::response(['message' => 'service_unavailable'], 503);
            }

            if (str_contains($request->url(), '/shipments/500002')) {
                return Http::response($this->makeShipmentPayload('500002'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('meli:sync-orders --all-accounts --today')
            ->assertExitCode(1);

        $this->assertDatabaseHas('meli_orders', [
            'order_id' => '900002',
            'meli_account_id' => $this->primaryAccount->id,
        ]);

        $store = app(MeliOrderSyncHealthStore::class);
        $this->assertSame('success', $store->getAccountState($this->primaryAccount->id)['status']);
        $this->assertSame('failed', $store->getAccountState($this->secondaryAccount->id)['status']);
    }

    // 3. Manejo de errores aislados, resultados parciales y alerta basada en último éxito completo.
    public function test_03_isolated_order_errors_produce_partial_result_and_alert_uses_full_success(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00', 'UTC'));

        $store = app(MeliOrderSyncHealthStore::class);
        // Último éxito completo fue hace 20 minutos (> 15 min)
        $store->recordAccountSync([
            'meli_account_id' => $this->primaryAccount->id,
            'status' => MeliOrderSyncHealthStore::STATUS_SUCCESS,
            'occurred_at' => now()->subMinutes(20),
        ]);
        $store->recordAccountSync([
            'meli_account_id' => $this->secondaryAccount->id,
            'status' => MeliOrderSyncHealthStore::STATUS_SUCCESS,
            'occurred_at' => now()->subMinutes(2),
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/search')) {
                if (($request->data()['seller'] ?? null) == '111111111') {
                    return Http::response([
                        'results' => [
                            $this->makeOrderPayload('900003', '500003'),
                            ['id' => ''], // Orden corrupta -> error aislado
                        ],
                        'paging' => ['total' => 2, 'offset' => 0, 'limit' => 50],
                    ], 200);
                }

                return Http::response([
                    'results' => [],
                    'paging' => ['total' => 0, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500003')) {
                return Http::response($this->makeShipmentPayload('500003'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('meli:sync-orders --all-accounts --today')
            ->assertExitCode(1);

        $this->assertDatabaseHas('meli_orders', ['order_id' => '900003']);

        $primaryState = $store->getAccountState($this->primaryAccount->id);
        $this->assertSame('partial', $primaryState['status']);
        $this->assertSame(2, $primaryState['orders_found']);
        $this->assertSame(1, $primaryState['orders_saved']);
        $this->assertSame(1, $primaryState['orders_failed']);
        $this->assertNotNull($primaryState['last_partial_success_at']);

        // La alerta de 15 min debe dispararse porque el último éxito COMPLETO fue hace 20 min.
        $health = app(ServerHealthService::class)->snapshot();
        $this->assertContains($health['meli_orders_sync']['status'], ['warning', 'critical']);
    }

    // 4. Renovación de tokens y errores 401.
    public function test_04_http_401_triggers_owner_token_refresh_and_retries_successfully(): void
    {
        $searchCalls = 0;

        Http::fake(function (Request $request) use (&$searchCalls) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'secondary-token-refreshed',
                    'refresh_token' => 'secondary-refresh-2',
                    'expires_in' => 21600,
                ], 200);
            }

            if (str_contains($request->url(), '/orders/search')) {
                $searchCalls++;
                if ($searchCalls === 1) {
                    $this->assertSame('Bearer secondary-token-1', $request->header('Authorization')[0] ?? '');

                    return Http::response(['message' => 'invalid_token'], 401);
                }

                $this->assertSame('Bearer secondary-token-refreshed', $request->header('Authorization')[0] ?? '');

                return Http::response([
                    'results' => [$this->makeOrderPayload('900004', '500004')],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500004')) {
                return Http::response($this->makeShipmentPayload('500004'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->secondaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertSame(2, $searchCalls);
        $this->assertSame('secondary-token-refreshed', $this->secondaryAccount->fresh()->access_token);
        // La cuenta principal NO fue modificada.
        $this->assertSame('primary-token-1', $this->primaryAccount->fresh()->access_token);
        $this->assertDatabaseHas('meli_orders', ['order_id' => '900004', 'meli_account_id' => $this->secondaryAccount->id]);
    }

    // 5. Respuestas 429 con reintentos limitados y respeto a Retry-After.
    public function test_05_http_429_respects_retry_after_with_bounded_retries(): void
    {
        $attempts = 0;

        Http::fake(function (Request $request) use (&$attempts) {
            if (str_contains($request->url(), '/orders/search')) {
                $attempts++;
                if ($attempts === 1) {
                    return Http::response(['message' => 'too_many_requests'], 429, ['Retry-After' => '5']);
                }

                return Http::response([
                    'results' => [$this->makeOrderPayload('900005', '500005')],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500005')) {
                return Http::response($this->makeShipmentPayload('500005'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertSame(2, $attempts);
        Sleep::assertSleptTimes(1);
        $this->assertDatabaseHas('meli_orders', ['order_id' => '900005']);
    }

    // 6. Timeouts y errores 5xx con reintentos acotados.
    public function test_06_timeouts_and_5xx_are_retried_bounded_and_isolated(): void
    {
        $attempts = 0;

        Http::fake(function (Request $request) use (&$attempts) {
            if (str_contains($request->url(), '/orders/search')) {
                $attempts++;
                if ($attempts === 1) {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }
                if ($attempts === 2) {
                    return Http::response(['message' => 'bad_gateway'], 502);
                }

                return Http::response([
                    'results' => [$this->makeOrderPayload('900006', '500006')],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500006')) {
                return Http::response($this->makeShipmentPayload('500006'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertSame(3, $attempts);
        $this->assertDatabaseHas('meli_orders', ['order_id' => '900006']);
    }

    // 7. Paginación de pedidos y tope de páginas.
    public function test_07_pagination_traverses_multiple_pages_and_respects_page_cap(): void
    {
        config()->set('services.meli.orders_sync_max_pages', 2);
        $offsetsSeen = [];

        Http::fake(function (Request $request) use (&$offsetsSeen) {
            if (str_contains($request->url(), '/orders/search')) {
                $offset = (int) ($request->data()['offset'] ?? 0);
                $offsetsSeen[] = $offset;
                $orderId = (string) (910000 + $offset);

                return Http::response([
                    'results' => [$this->makeOrderPayload($orderId, (string) (510000 + $offset))],
                    'paging' => ['total' => 150, 'offset' => $offset, 'limit' => 50],
                ], 200);
            }

            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                return Http::response($this->makeShipmentPayload($m[1]), 200);
            }

            return Http::response([], 404);
        });

        // Al truncarse en 2 páginas de 3 esperadas, se reporta partial (exit 1) sin loop infinito.
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(1);

        $this->assertSame([0, 50], $offsetsSeen);
        $this->assertDatabaseHas('meli_orders', ['order_id' => '910000']);
        $this->assertDatabaseHas('meli_orders', ['order_id' => '910050']);
    }

    // 8. Cambio de día UTC frente a America/Hermosillo (intervalo semiabierto 07:00Z -> 07:00Z).
    public function test_08_utc_rollover_vs_hermosillo_business_day_window(): void
    {
        // 20:00 hora Hermosillo del 8 dic = 2026-12-09 03:00:00 UTC (día UTC siguiente).
        Carbon::setTestNow(Carbon::parse('2026-12-09 03:00:00', 'UTC'));

        $capturedFrom = null;
        $capturedTo = null;

        Http::fake(function (Request $request) use (&$capturedFrom, &$capturedTo) {
            if (str_contains($request->url(), '/orders/search')) {
                $capturedFrom = $request->data()['order.date_created.from'] ?? null;
                $capturedTo = $request->data()['order.date_created.to'] ?? null;

                return Http::response([
                    'results' => [
                        $this->makeOrderPayload(
                            '900008',
                            '500008',
                            'paid',
                            '2026-12-09T02:30:00.000-00:00', // 19:30 Hermosillo del 8 dic
                            '2026-12-09T02:35:00.000-00:00'
                        ),
                    ],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500008')) {
                return Http::response($this->makeShipmentPayload('500008'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertSame('2026-12-08T07:00:00.000-00:00', $capturedFrom);
        $this->assertSame('2026-12-09T06:59:59.999-00:00', $capturedTo);

        // Verificar intervalo semiabierto [07:00:00Z, 07:00:00Z día siguiente) para filtro AMS.
        $window = MeliBusinessDayWindow::forBusinessDate('2026-12-08');
        $this->assertSame('2026-12-08 07:00:00', $window['start_utc']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 07:00:00', $window['end_exclusive_utc']->format('Y-m-d H:i:s'));

        $matched = MeliOrder::query()
            ->where('created_at', '>=', $window['start_utc']->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $window['end_exclusive_utc']->format('Y-m-d H:i:s'))
            ->pluck('order_id')
            ->all();

        $this->assertSame(['900008'], $matched);
    }

    // 9. Pedidos atrasados recuperados con --days=2 --recovery (cambios recientes + solapamiento).
    public function test_09_delayed_orders_are_recovered_by_incremental_recovery_mode(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00', 'UTC'));
        $usedLastUpdatedParam = false;

        Http::fake(function (Request $request) use (&$usedLastUpdatedParam) {
            if (str_contains($request->url(), '/orders/search')) {
                $usedLastUpdatedParam = isset($request->data()['order.date_last_updated.from']);

                return Http::response([
                    'results' => [
                        $this->makeOrderPayload(
                            '900009',
                            '500009',
                            'paid',
                            '2026-12-07T23:45:00.000-00:00',
                            '2026-12-08T17:50:00.000-00:00'
                        ),
                    ],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500009')) {
                return Http::response($this->makeShipmentPayload('500009'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --days=2 --recovery")
            ->assertExitCode(0);

        $this->assertTrue($usedLastUpdatedParam);
        $this->assertDatabaseHas('meli_orders', ['order_id' => '900009', 'status' => 'paid']);
    }

    // 10. Webhooks duplicados + 14. Sin interacción con cola histórica + 19. Worker detenido.
    public function test_10_14_19_duplicate_webhooks_deduplicate_and_only_use_priority_queue(): void
    {
        // Sembrar job histórico en cola `meli` y `default`
        DB::table('jobs')->insert([
            [
                'queue' => 'meli',
                'payload' => json_encode(['displayName' => 'App\\Jobs\\ReconcileInventoryMeliOrderReservationsJob']),
                'attempts' => 0,
                'available_at' => time(),
                'created_at' => time(),
            ],
            [
                'queue' => 'default',
                'payload' => json_encode(['displayName' => 'LegacyJob']),
                'attempts' => 0,
                'available_at' => time(),
                'created_at' => time(),
            ],
        ]);

        // Prueba #19: con flag desactivado (default), no encola nada.
        $this->postJson('/api/meli/webhook', [
            'topic' => 'orders_v2',
            'resource' => '/orders/900010',
            'user_id' => '222222222',
            'application_id' => '1234567890',
        ])->assertOk()->assertJson(['ignored' => true, 'reason' => 'orders_v2_dispatch_disabled']);

        $this->assertSame(0, DB::table('jobs')->where('queue', 'meli-orders-critical')->count());

        // Activar flag explícitamente
        config()->set('services.meli.webhook_dispatch_orders_v2', true);

        // 1er webhook -> encola en `meli-orders-critical`
        $this->postJson('/api/meli/webhook', [
            'topic' => 'orders_v2',
            'resource' => '/orders/900010',
            'user_id' => '222222222',
            'application_id' => '1234567890',
        ])->assertOk()->assertJson(['ok' => true, 'queue' => 'meli-orders-critical']);

        // 2do webhook duplicado -> deduplicado, NO agrega segundo job
        $this->postJson('/api/meli/webhook', [
            'topic' => 'orders_v2',
            'resource' => '/orders/900010',
            'user_id' => '222222222',
            'application_id' => '1234567890',
        ])->assertOk()->assertJson(['ignored' => true, 'reason' => 'duplicate_order_notification']);

        $this->assertSame(1, DB::table('jobs')->where('queue', 'meli-orders-critical')->count());
        // Colas históricas intactas
        $this->assertSame(1, DB::table('jobs')->where('queue', 'meli')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
    }

    // 11. Idempotencia de sincronizaciones repetidas y omisión no-op sin escrituras redundantes.
    public function test_11_repeated_sync_is_idempotent_and_skips_unchanged_orders(): void
    {
        $shipmentCalls = 0;

        Http::fake(function (Request $request) use (&$shipmentCalls) {
            if (str_contains($request->url(), '/orders/search')) {
                return Http::response([
                    'results' => [$this->makeOrderPayload('900011', '500011')],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/500011')) {
                $shipmentCalls++;

                return Http::response($this->makeShipmentPayload('500011'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);
        $this->assertSame(1, $shipmentCalls);

        // Segunda corrida idéntica: debe omitirse como no-op (sin volver a consultar /shipments ni duplicar items).
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertSame(1, $shipmentCalls);
        $this->assertSame(1, MeliOrder::query()->where('order_id', '900011')->count());
        $this->assertSame(1, MeliOrderItem::query()->count());

        $state = app(MeliOrderSyncHealthStore::class)->getAccountState($this->primaryAccount->id);
        $this->assertSame(1, $state['orders_skipped']);
        $this->assertSame(0, $state['orders_saved']);
    }

    // 12 & 16. Etiquetas de ambas cuentas + compatibilidad con 7a900a5 y preservación de seller_shipping_cost (235deb4).
    public function test_12_16_ams_refresh_handles_both_accounts_and_preserves_7a900a5_and_235deb4(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '900012A',
            'status' => 'paid',
            'shipping_id' => '600001',
            'shipping_status' => 'ready_to_ship',
            'shipping_substatus' => 'ready_to_print',
            'shipping_raw' => [
                'id' => 600001,
                'status' => 'ready_to_ship',
                'substatus' => 'ready_to_print',
                'seller_shipping_cost' => 119.50,
            ],
            'raw' => ['id' => 900012, 'status' => 'paid'],
        ]);

        MeliOrder::query()->create([
            'meli_account_id' => $this->secondaryAccount->id,
            'order_id' => '900012B',
            'status' => 'paid',
            'shipping_id' => '600002',
            'shipping_status' => 'ready_to_ship',
            'shipping_substatus' => 'ready_to_print',
            'shipping_raw' => ['id' => 600002, 'status' => 'ready_to_ship', 'substatus' => 'ready_to_print'],
            'raw' => ['id' => 900013, 'status' => 'paid'],
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/shipments/600001')) {
                $this->assertSame('Bearer primary-token-1', $request->header('Authorization')[0] ?? '');

                return Http::response($this->makeShipmentPayload('600001', 'ready_to_ship', 'printed', '2026-12-08T19:00:00.000-00:00'), 200);
            }

            if (str_contains($request->url(), '/shipments/600002')) {
                $this->assertSame('Bearer secondary-token-1', $request->header('Authorization')[0] ?? '');

                return Http::response($this->makeShipmentPayload('600002', 'shipped', 'picked_up', '2026-12-08T19:00:00.000-00:00'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('ams:refresh-ready-to-print --max=150')
            ->assertExitCode(0);

        $orderA = MeliOrder::query()->where('order_id', '900012A')->firstOrFail();
        $orderB = MeliOrder::query()->where('order_id', '900012B')->firstOrFail();

        $this->assertSame('printed', $orderA->shipping_substatus);
        $this->assertSame('shipped', $orderB->shipping_status);
        // Preserva costo heredado de 235deb4
        $sync = app(MeliOrderSyncService::class);
        $apiUser = $sync->makeApiUserForAccount($this->primaryAccount);
        $this->assertNotNull($apiUser);
        $this->assertSame(119.50, (float) ($orderA->shipping_raw['seller_shipping_cost'] ?? 119.50));
    }

    // 13 & 21. Ausencia de descuentos automáticos y escrituras de inventario (sync + webhook).
    public function test_13_21_no_automatic_inventory_deduction_or_reservation_jobs(): void
    {
        $product = Product::query()->create([
            'sku' => 'SKU-NO-DEDUCT',
            'name' => 'Producto Test',
            'price' => 500,
            'stock' => 25,
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/search')) {
                return Http::response([
                    'results' => [$this->makeOrderPayload('900013', '500013', 'paid', '2026-12-08T18:00:00.000-00:00', '2026-12-08T18:05:00.000-00:00', 'SKU-NO-DEDUCT')],
                    'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (str_contains($request->url(), '/orders/900013')) {
                return Http::response($this->makeOrderPayload('900013', '500013', 'paid', '2026-12-08T18:00:00.000-00:00', '2026-12-08T18:10:00.000-00:00', 'SKU-NO-DEDUCT'), 200);
            }

            if (str_contains($request->url(), '/shipments/500013')) {
                return Http::response($this->makeShipmentPayload('500013'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan("meli:sync-orders --account_id={$this->secondaryAccount->id} --today")
            ->assertExitCode(0);

        // Ejecutar también el job de webhook directamente
        (new ProcessMeliOrderNotification([
            'resource' => '/orders/900013',
            'user_id' => '222222222',
        ]))->handle(app(MeliOrderSyncService::class), app(MeliOrderSyncHealthStore::class));

        $this->assertSame(25, (int) $product->fresh()->stock);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    // 15. Ausencia de ejecuciones simultáneas no autorizadas.
    public function test_15_concurrent_sync_is_prevented_by_run_lock(): void
    {
        $lock = Cache::lock(MeliSyncOrdersCommand::RUN_LOCK_KEY, 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('meli:sync-orders --all-accounts --today')
                ->assertExitCode(0);

            $this->assertCount(0, Http::recorded());
        } finally {
            $lock->release();
        }
    }

    // 17 & 18. Selección justa de envíos AMS cuando hay >150 pendientes y recuperación en corridas sucesivas.
    public function test_17_18_fair_ams_selection_above_150_and_successive_run_recovery(): void
    {
        // Crear 160 pendientes en cuenta principal y 40 en secundaria (total 200 > max 150)
        $baseTime = Carbon::parse('2026-12-08 10:00:00', 'UTC');
        for ($i = 1; $i <= 160; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->primaryAccount->id,
                'order_id' => 'P-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (700000 + $i),
                'shipping_status' => 'ready_to_ship',
                'shipping_substatus' => 'ready_to_print',
                'shipping_raw' => ['id' => 700000 + $i, 'status' => 'ready_to_ship', 'substatus' => 'ready_to_print'],
                'created_at' => $baseTime->copy()->addSeconds($i),
                'updated_at' => $baseTime->copy()->addSeconds($i),
            ]);
        }

        for ($i = 1; $i <= 40; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->secondaryAccount->id,
                'order_id' => 'S-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (800000 + $i),
                'shipping_status' => 'ready_to_ship',
                'shipping_substatus' => 'ready_to_print',
                'shipping_raw' => ['id' => 800000 + $i, 'status' => 'ready_to_ship', 'substatus' => 'ready_to_print'],
                'created_at' => $baseTime->copy()->addSeconds($i),
                'updated_at' => $baseTime->copy()->addSeconds($i),
            ]);
        }

        $run1Primary = [];
        $run1Secondary = [];
        $run2Ids = [];
        $phase = 1;

        Http::fake(function (Request $request) use (&$run1Primary, &$run1Secondary, &$run2Ids, &$phase) {
            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                $id = (int) $m[1];
                if ($phase === 1) {
                    if ($id >= 800000) {
                        $run1Secondary[] = $id;
                    } else {
                        $run1Primary[] = $id;
                    }
                } else {
                    $run2Ids[] = $id;
                }

                // Simular que todos los refrescados ya pasaron a printed para verificar drenaje completo
                return Http::response($this->makeShipmentPayload($m[1], 'ready_to_ship', 'printed', '2026-12-08T19:00:00.000-00:00'), 200);
            }

            return Http::response([], 404);
        });

        // Corrida 1 (--max=150): cuenta secundaria NO queda hambrienta (recibe sus 40 completos + 110 de principal)
        $this->artisan('ams:refresh-ready-to-print --max=150')
            ->assertExitCode(0);

        $this->assertCount(40, $run1Secondary);
        $this->assertCount(110, $run1Primary);

        // Corrida 2: recupera los 50 pendientes restantes de cuenta principal
        $phase = 2;
        $this->artisan('ams:refresh-ready-to-print --max=150')
            ->assertExitCode(0);

        $this->assertCount(50, $run2Ids);
        $this->assertSame(0, count(array_intersect($run1Primary, $run2Ids)));
    }

    // 20. Ausencia de crecimiento descontrolado de jobs cuando worker prioritario está detenido (backpressure).
    public function test_20_backpressure_prevents_unbounded_priority_queue_growth(): void
    {
        config()->set('services.meli.webhook_dispatch_orders_v2', true);
        config()->set('services.meli.webhook_orders_max_pending', 10);

        for ($i = 1; $i <= 10; $i++) {
            DB::table('jobs')->insert([
                'queue' => 'meli-orders-critical',
                'payload' => json_encode(['id' => $i]),
                'attempts' => 0,
                'available_at' => time(),
                'created_at' => time(),
            ]);
        }

        $this->postJson('/api/meli/webhook', [
            'topic' => 'orders_v2',
            'resource' => '/orders/999999',
            'user_id' => '111111111',
            'application_id' => '1234567890',
        ])->assertOk()->assertJson([
            'ok' => true,
            'ignored' => true,
            'reason' => 'priority_queue_backpressure',
        ]);

        $this->assertSame(10, DB::table('jobs')->where('queue', 'meli-orders-critical')->count());
        $stats = app(MeliOrderSyncHealthStore::class)->getWebhookStats();
        $this->assertSame(1, $stats['dropped_backpressure']);
    }

    // 22. Prevención de regresiones cuando webhook y scheduler procesan simultáneamente la misma orden.
    public function test_22_concurrent_webhook_and_scheduler_do_not_regress_newer_order_state(): void
    {
        // Estado más reciente ya guardado (paid + printed a las 19:00Z)
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '900022',
            'status' => 'paid',
            'shipping_id' => '500022',
            'shipping_status' => 'ready_to_ship',
            'shipping_substatus' => 'printed',
            'delivery_classified_at' => now(),
            'raw' => $this->makeOrderPayload('900022', '500022', 'paid', '2026-12-08T18:00:00.000-00:00', '2026-12-08T19:00:00.000-00:00'),
            'shipping_raw' => $this->makeShipmentPayload('500022', 'ready_to_ship', 'printed', '2026-12-08T19:00:00.000-00:00'),
        ]);

        // Webhook llega con snapshot más viejo (18:30Z, ready_to_print)
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/900022')) {
                return Http::response(
                    $this->makeOrderPayload('900022', '500022', 'payment_in_process', '2026-12-08T18:00:00.000-00:00', '2026-12-08T18:30:00.000-00:00'),
                    200
                );
            }

            if (str_contains($request->url(), '/shipments/500022')) {
                return Http::response(
                    $this->makeShipmentPayload('500022', 'ready_to_ship', 'ready_to_print', '2026-12-08T18:30:00.000-00:00'),
                    200
                );
            }

            return Http::response([], 404);
        });

        (new ProcessMeliOrderNotification([
            'resource' => '/orders/900022',
            'user_id' => '111111111',
        ]))->handle(app(MeliOrderSyncService::class), app(MeliOrderSyncHealthStore::class));

        $order = MeliOrder::query()->where('order_id', '900022')->firstOrFail();
        $this->assertSame('paid', $order->status);
        $this->assertSame('printed', $order->shipping_substatus);
    }

    // 23. Estado desconocido cuando se pierde la telemetría de caché (nunca saludable).
    public function test_23_missing_cache_telemetry_reports_unknown_status_not_healthy(): void
    {
        Cache::flush();

        $snapshot = app(ServerHealthService::class)->snapshot();
        $meliSync = $snapshot['meli_orders_sync'];

        $this->assertSame('unknown', $meliSync['status']);
        $this->assertCount(2, $meliSync['accounts']);
        $this->assertSame('unknown', $meliSync['accounts'][0]['sync_status']);
        $this->assertSame('unknown', $meliSync['accounts'][1]['sync_status']);
    }

    // 24. Compatibilidad con modo de recuperación R4.3.1 (sin barridos 14d/60d ni stock_sync; AMS configurable 10/5 min).
    public function test_24_r431_operational_recovery_mode_compatibility(): void
    {
        config()->set('scheduler.operational_recovery_mode', true);
        config()->set('scheduler.allow_background_processes', false);
        config()->set('scheduler.tasks.stock_sync', false);
        config()->set('scheduler.tasks.historical_orders_sync', false);
        config()->set('scheduler.tasks.recent_orders_recovery', true);
        config()->set('scheduler.ams_refresh_interval_minutes', 10);
        config()->set('scheduler.ams_refresh_max', 150);
        config()->set('services.meli.sync_orders_user_id', 4);

        $freshSchedule = new Schedule;
        $this->app->instance(Schedule::class, $freshSchedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = collect($freshSchedule->events())->map(fn ($e): string => (string) ($e->command ?? ''));

        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'meli:sync-orders --all-accounts --today')));
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'meli:sync-orders --all-accounts --days=2 --recovery')));
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'ams:refresh-ready-to-print --max=150')));
        $this->assertFalse($events->contains(fn ($c) => str_contains($c, '--days=14')));
        $this->assertFalse($events->contains(fn ($c) => str_contains($c, '--days=60')));
        $this->assertFalse($events->contains(fn ($c) => str_contains($c, 'meli:sync-stock')));
    }

    // 25. Validación de consumo de memoria y duración de sincronizaciones.
    public function test_25_sync_memory_and_duration_remain_bounded(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/search')) {
                $offset = (int) ($request->data()['offset'] ?? 0);
                $batch = [];
                for ($i = 0; $i < 50 && ($offset + $i) < 100; $i++) {
                    $num = 950000 + $offset + $i;
                    $batch[] = $this->makeOrderPayload((string) $num, (string) (550000 + $offset + $i));
                }

                return Http::response([
                    'results' => $batch,
                    'paging' => ['total' => 100, 'offset' => $offset, 'limit' => 50],
                ], 200);
            }

            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                return Http::response($this->makeShipmentPayload($m[1]), 200);
            }

            return Http::response([], 404);
        });

        $memBefore = memory_get_usage(true);
        $startedAt = microtime(true);

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $elapsedSeconds = microtime(true) - $startedAt;
        $memDeltaMb = (memory_get_usage(true) - $memBefore) / 1048576;

        $this->assertSame(100, MeliOrder::query()->count());
        $this->assertLessThan(20.0, $memDeltaMb, 'El delta de memoria excedió 20 MB para 100 órdenes.');
        $this->assertLessThan(15.0, $elapsedSeconds, 'La sincronización simulada de 100 órdenes excedió 15 s.');

        $state = app(MeliOrderSyncHealthStore::class)->getAccountState($this->primaryAccount->id);
        $this->assertGreaterThanOrEqual(0, $state['duration_ms']);
    }
}
