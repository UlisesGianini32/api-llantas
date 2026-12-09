<?php

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\User;
use App\Services\MercadoLibre\MeliOrderSyncCheckpointStore;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use App\Services\MercadoLibre\PendingShipmentsRotationStore;
use App\Services\System\ServerHealthService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class R441PendingShipmentsReconciliationTest extends TestCase
{
    private User $owner;

    private MeliAccount $primaryAccount;

    private MeliAccount $secondaryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        // Prueba #22: prohibir cualquier llamada HTTP real a Mercado Libre o Syscom.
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
        config()->set('services.meli.client_id', 'test-client-id');
        config()->set('services.meli.client_secret', 'test-client-secret');
        config()->set('services.meli.orders_sync_max_attempts', 2);
        config()->set('services.meli.orders_sync_max_pages', 20);
        config()->set('services.meli.orders_sync_max_requests', 150);
        config()->set('services.meli.orders_sync_max_seconds', 120);
        config()->set('scheduler.pending_shipments_max', 30);
        config()->set('scheduler.pending_shipments_max_http_requests', 60);
        DB::purge('sqlite');

        $this->createMinimalSchema();

        $this->owner = User::factory()->create([
            'meli_id' => '139184271',
            'access_token' => 'primary-secret-token-1',
            'refresh_token' => 'primary-secret-refresh-1',
            'expires_at' => now()->addHours(4),
        ]);

        $this->primaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'Cuenta Principal',
            'access_token' => 'primary-secret-token-1',
            'refresh_token' => 'primary-secret-refresh-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->secondaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '3546871162',
            'nickname' => 'Cuenta Secundaria',
            'access_token' => 'secondary-secret-token-1',
            'refresh_token' => 'secondary-secret-refresh-1',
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
    private function makeShipment(string $id, string $status, string $substatus, string $lastUpdated = '2026-12-08T23:11:59.000-00:00'): array
    {
        return [
            'id' => (int) $id,
            'status' => $status,
            'substatus' => $substatus,
            'mode' => 'me2',
            'logistic_type' => 'xd_drop_off',
            'last_updated' => $lastUpdated,
        ];
    }

    /** @return array<string, mixed> */
    private function makeOrder(
        string $orderId,
        string $shippingId,
        string $sellerId = '139184271',
        string $dateCreated = '2026-12-08T18:00:00.000-00:00',
        string $lastUpdated = '2026-12-08T18:05:00.000-00:00',
        string $status = 'paid'
    ): array {
        return [
            'id' => (int) $orderId,
            'status' => $status,
            'seller' => ['id' => (int) $sellerId],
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
                        'id' => 'MLM9991234',
                        'title' => 'Producto R4.4.1',
                        'seller_sku' => 'SKU-R441',
                    ],
                    'quantity' => 1,
                    'unit_price' => 500.00,
                ],
            ],
        ];
    }

    // 1 & 8. Pedido de 4 días en pending/buffered cambia a ready_to_print y alinea filtros efectivos JSON de AMS.
    public function test_01_08_four_day_old_buffered_order_transitions_to_ready_to_print_and_updates_json(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 23:15:00', 'UTC'));

        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000019994774428',
            'status' => 'paid',
            'shipping_id' => '48731727051',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
            'shipping_raw' => $this->makeShipment('48731727051', 'pending', 'buffered', '2026-12-04T22:22:07.000-00:00'),
            'raw' => ['id' => 2000019994774428, 'status' => 'paid'],
            'created_at' => Carbon::parse('2026-12-04 22:00:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-12-04 22:22:07', 'UTC'),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/48731727051' => Http::response(
                $this->makeShipment('48731727051', 'ready_to_ship', 'ready_to_print', '2026-12-08T23:11:59.000-00:00'),
                200
            ),
        ]);

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(0);

        $order = MeliOrder::query()->where('order_id', '2000019994774428')->firstOrFail();
        $this->assertSame('ready_to_ship', $order->shipping_status);
        $this->assertSame('ready_to_print', $order->shipping_substatus);
        $this->assertSame('ready_to_ship', data_get($order->shipping_raw, 'status'));
        $this->assertSame('ready_to_print', data_get($order->shipping_raw, 'substatus'));

        $state = app(MeliOrderSyncHealthStore::class)->getPendingShipmentsState();
        $this->assertSame(1, $state['transitioned_to_ready_to_print']);
    }

    // 2. Pedido que permanece buffered se marca revisado sin errores ni cambios artificiales.
    public function test_02_order_remaining_buffered_stays_pending_and_records_success(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000010002',
            'status' => 'paid',
            'shipping_id' => '48700000002',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
            'shipping_raw' => $this->makeShipment('48700000002', 'pending', 'buffered', '2026-12-08T10:00:00.000-00:00'),
            'raw' => ['id' => 2000010002, 'status' => 'paid'],
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/48700000002' => Http::response(
                $this->makeShipment('48700000002', 'pending', 'buffered', '2026-12-08T12:00:00.000-00:00'),
                200
            ),
        ]);

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(0);

        $order = MeliOrder::query()->where('order_id', '2000010002')->firstOrFail();
        $this->assertSame('pending', $order->shipping_status);
        $this->assertSame('buffered', $order->shipping_substatus);

        $rotation = app(PendingShipmentsRotationStore::class)->all();
        $key = PendingShipmentsRotationStore::compositeKey($this->primaryAccount->id, '48700000002');
        $this->assertNotNull($rotation[$key]['last_success_at'] ?? null);
    }

    // 3 & 5. Pedido de cuenta secundaria libera etiqueta con su token propietario y aislamiento estricto.
    public function test_03_05_secondary_account_order_releases_label_with_strict_owner_token(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->secondaryAccount->id,
            'order_id' => '2000010003',
            'status' => 'paid',
            'shipping_id' => '48700000003',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
            'shipping_raw' => $this->makeShipment('48700000003', 'pending', 'buffered', '2026-12-06T10:00:00.000-00:00'),
            'raw' => ['id' => 2000010003, 'status' => 'paid'],
        ]);

        // Orden sin cuenta asignada: jamás debe consultarse con token principal
        MeliOrder::query()->create([
            'meli_account_id' => null,
            'order_id' => '2000010099',
            'status' => 'paid',
            'shipping_id' => '48700000099',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/shipments/48700000003')) {
                $this->assertSame('Bearer secondary-secret-token-1', $request->header('Authorization')[0] ?? '');

                return Http::response($this->makeShipment('48700000003', 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(0);

        $this->assertCount(1, Http::recorded());
        $order = MeliOrder::query()->where('order_id', '2000010003')->firstOrFail();
        $this->assertSame('ready_to_ship', $order->shipping_status);
        $this->assertSame('ready_to_print', $order->shipping_substatus);
    }

    // 4. Agrupación de varias órdenes con el mismo shipping_id (1 sola llamada HTTP).
    public function test_04_multiple_orders_sharing_shipping_id_are_grouped_into_one_http_call(): void
    {
        foreach (['2000010041', '2000010042'] as $oid) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->primaryAccount->id,
                'order_id' => $oid,
                'status' => 'paid',
                'shipping_id' => '48700000004',
                'shipping_status' => 'pending',
                'shipping_substatus' => 'buffered',
                'shipping_raw' => $this->makeShipment('48700000004', 'pending', 'buffered', '2026-12-07T10:00:00.000-00:00'),
                'raw' => ['id' => (int) $oid, 'status' => 'paid'],
            ]);
        }

        Http::fake([
            'https://api.mercadolibre.com/shipments/48700000004' => Http::response(
                $this->makeShipment('48700000004', 'ready_to_ship', 'ready_to_print'),
                200
            ),
        ]);

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(0);

        $this->assertCount(1, Http::recorded());
        $this->assertSame('ready_to_print', MeliOrder::where('order_id', '2000010041')->value('shipping_substatus'));
        $this->assertSame('ready_to_print', MeliOrder::where('order_id', '2000010042')->value('shipping_substatus'));
    }

    // 6 & 7. Exclusión de pedidos cancelados, envíos terminales y FULL.
    public function test_06_07_excludes_cancelled_orders_terminal_shipments_and_full(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000010061',
            'status' => 'cancelled',
            'shipping_id' => '48700000061',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000010062',
            'status' => 'paid',
            'shipping_id' => '48700000062',
            'shipping_status' => 'delivered',
            'shipping_substatus' => 'delivered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000010063',
            'status' => 'paid',
            'shipping_id' => '48700000063',
            'shipping_status' => 'shipped',
            'shipping_substatus' => 'in_transit',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000010064',
            'status' => 'paid',
            'shipping_id' => '48700000064',
            'shipping_mode' => 'fulfillment',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake();

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(0);

        $this->assertCount(0, Http::recorded());
    }

    // 9 & 10. Rotación justa cuando hay >30 candidatos y ausencia de inanición de pedidos antiguos.
    public function test_09_10_fair_rotation_above_30_candidates_and_no_starvation_of_old_orders(): void
    {
        // 5 pedidos antiguos (hace 10 días) en cuenta principal (min_order_id más bajos)
        for ($i = 1; $i <= 5; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->primaryAccount->id,
                'order_id' => 'OLD-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (400000000 + $i),
                'shipping_status' => 'pending',
                'shipping_substatus' => 'buffered',
                'created_at' => now()->subDays(10),
            ]);
        }

        // 25 pedidos nuevos en cuenta principal
        for ($i = 1; $i <= 25; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->primaryAccount->id,
                'order_id' => 'NEW-P-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (410000000 + $i),
                'shipping_status' => 'pending',
                'shipping_substatus' => 'buffered',
                'created_at' => now()->subMinutes($i),
            ]);
        }

        // 15 pedidos en cuenta secundaria (total = 45 > max 30)
        for ($i = 1; $i <= 15; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->secondaryAccount->id,
                'order_id' => 'NEW-S-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (420000000 + $i),
                'shipping_status' => 'pending',
                'shipping_substatus' => 'buffered',
                'created_at' => now()->subMinutes($i),
            ]);
        }

        $run1Ids = [];
        $run2Ids = [];
        $phase = 1;

        Http::fake(function (Request $request) use (&$run1Ids, &$run2Ids, &$phase) {
            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                if ($phase === 1) {
                    $run1Ids[] = $m[1];
                } else {
                    $run2Ids[] = $m[1];
                }

                // Permanecen pending/buffered para demostrar rotación incluso sin cambiar estado
                return Http::response($this->makeShipment($m[1], 'pending', 'buffered'), 200);
            }

            return Http::response([], 404);
        });

        // Corrida 1 (--max=30): debe incluir TODOS los 5 pedidos antiguos y reparto justo (15 P + 15 S)
        $this->artisan('ams:refresh-pending-shipments --max=30')->assertExitCode(0);
        $this->assertCount(30, $run1Ids);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertContains((string) (400000000 + $i), $run1Ids, 'Pedido antiguo no fue priorizado.');
        }
        $run1Sec = array_filter($run1Ids, fn (string $id): bool => str_starts_with($id, '420'));
        $this->assertCount(15, $run1Sec);

        // Corrida 2 (--max=30): los 15 restantes de cuenta principal que nunca fueron revisados deben entrar primero
        $phase = 2;
        $this->artisan('ams:refresh-pending-shipments --max=30')->assertExitCode(0);
        $unseenAfterRun1 = array_diff($run2Ids, $run1Ids);
        $this->assertCount(15, $unseenAfterRun1);
    }

    // 11 & 12. Fallo HTTP aislado (403, timeout, 401 refresh, 429 rate-limit stop) sin bloquear avance general.
    public function test_11_12_http_errors_401_403_429_and_timeout_are_handled_and_isolated(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'ERR-403',
            'status' => 'paid',
            'shipping_id' => '48700000403',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'ERR-TIMEOUT',
            'status' => 'paid',
            'shipping_id' => '48700000408',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'OK-401-REFRESH',
            'status' => 'paid',
            'shipping_id' => '48700000401',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->secondaryAccount->id,
            'order_id' => 'ERR-429-A',
            'status' => 'paid',
            'shipping_id' => '48700000429',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->secondaryAccount->id,
            'order_id' => 'ERR-429-B',
            'status' => 'paid',
            'shipping_id' => '48700000430',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        $calls401 = 0;
        $called430 = false;

        Http::fake(function (Request $request) use (&$calls401, &$called430) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'primary-secret-token-2',
                    'refresh_token' => 'primary-secret-refresh-2',
                    'expires_in' => 21600,
                ], 200);
            }
            if (str_contains($request->url(), '/shipments/48700000403')) {
                return Http::response(['message' => 'forbidden'], 403);
            }
            if (str_contains($request->url(), '/shipments/48700000408')) {
                throw new ConnectionException('cURL error 28: timed out');
            }
            if (str_contains($request->url(), '/shipments/48700000401')) {
                $calls401++;
                if ($calls401 === 1) {
                    return Http::response(['message' => 'expired'], 401);
                }

                return Http::response($this->makeShipment('48700000401', 'ready_to_ship', 'ready_to_print'), 200);
            }
            if (str_contains($request->url(), '/shipments/48700000429')) {
                return Http::response(['message' => 'rate_limited'], 429, ['Retry-After' => '5']);
            }
            if (str_contains($request->url(), '/shipments/48700000430')) {
                $called430 = true;

                return Http::response($this->makeShipment('48700000430', 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        // Resultado parcial (exit 1) porque hubo errores, pero 401 se recuperó y 429 interrumpió cuenta secundaria.
        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(1);

        $this->assertSame('ready_to_print', MeliOrder::where('order_id', 'OK-401-REFRESH')->value('shipping_substatus'));
        $this->assertFalse($called430, '429 persistente debió interrumpir el resto de la cuenta.');

        // Envíos fallidos NO tienen last_success_at y SÍ tienen backoff_until
        $rotation = app(PendingShipmentsRotationStore::class)->all();
        $k403 = PendingShipmentsRotationStore::compositeKey($this->primaryAccount->id, '48700000403');
        $this->assertNull($rotation[$k403]['last_success_at'] ?? null);
        $this->assertNotNull($rotation[$k403]['backoff_until'] ?? null);
    }

    // 13, 14 & 15. Recuperación truncada a mitad de página continúa sin perder registros y tolera cambios remotos.
    public function test_13_14_15_truncated_recovery_resumes_mid_page_without_skipping_orders_and_handles_remote_changes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00', 'UTC'));
        // Presupuesto bajo para forzar truncamiento a mitad de página (1 search + 4 shipments = 5 requests)
        config()->set('services.meli.orders_sync_max_requests', 5);

        $allOrders = [
            $this->makeOrder('920001', '620001', '139184271', '2026-12-08T17:50:00.000-00:00', '2026-12-08T17:50:00.000-00:00'),
            $this->makeOrder('920002', '620002', '139184271', '2026-12-08T17:40:00.000-00:00', '2026-12-08T17:40:00.000-00:00'),
            $this->makeOrder('920003', '620003', '139184271', '2026-12-08T17:30:00.000-00:00', '2026-12-08T17:30:00.000-00:00'),
            $this->makeOrder('920004', '620004', '139184271', '2026-12-08T17:20:00.000-00:00', '2026-12-08T17:20:00.000-00:00'),
            $this->makeOrder('920005', '620005', '139184271', '2026-12-08T17:10:00.000-00:00', '2026-12-08T17:10:00.000-00:00'),
            $this->makeOrder('920006', '620006', '139184271', '2026-12-08T17:00:00.000-00:00', '2026-12-08T17:00:00.000-00:00'),
        ];

        $run = 1;
        Http::fake(function (Request $request) use (&$allOrders, &$run) {
            if (str_contains($request->url(), '/orders/search')) {
                $toParam = (string) ($request->data()['order.date_last_updated.to'] ?? '');
                $toTs = Carbon::parse($toParam)->setTimezone('UTC');

                // Filtrar por ventana temporal como lo hace Mercado Libre (inmune a cambios de offset)
                $filtered = array_values(array_filter(
                    $allOrders,
                    fn (array $o): bool => Carbon::parse($o['last_updated'])->setTimezone('UTC')->lessThanOrEqualTo($toTs)
                ));

                return Http::response([
                    'results' => $filtered,
                    'paging' => ['total' => count($filtered), 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                return Http::response($this->makeShipment($m[1], 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        // Corrida 1: se trunca a mitad de página -> devuelve exit 1 (partial) y guarda checkpoint
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --days=2 --recovery")
            ->assertExitCode(1);

        $checkpoints = app(MeliOrderSyncCheckpointStore::class);
        $this->assertTrue($checkpoints->hasPending($this->primaryAccount->id, 'recovery'));
        $savedAfterRun1 = MeliOrder::query()->count();
        $this->assertGreaterThan(0, $savedAfterRun1);
        $this->assertLessThan(6, $savedAfterRun1);

        // Simular cambio remoto (llega una nueva orden 920000 más reciente que desplazaría offsets)
        array_unshift(
            $allOrders,
            $this->makeOrder('920000', '620000', '139184271', '2026-12-08T17:59:00.000-00:00', '2026-12-08T17:59:00.000-00:00')
        );
        $run = 2;

        // Corrida 2: reanuda desde checkpoint y completa las órdenes restantes (920005 y 920006)
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --days=2 --recovery")
            ->assertExitCode(0);

        $this->assertFalse($checkpoints->hasPending($this->primaryAccount->id, 'recovery'));
        foreach (['920001', '920002', '920003', '920004', '920005', '920006'] as $oid) {
            $this->assertDatabaseHas('meli_orders', ['order_id' => $oid]);
        }
    }

    // 16 & 17. Sincronización diaria --today con truncamiento sincroniza ventas nuevas + completa cola de forma idempotente.
    public function test_16_17_today_sync_handles_high_volume_truncation_and_is_idempotent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00', 'UTC'));
        config()->set('services.meli.orders_sync_max_requests', 5);

        $orders = [
            $this->makeOrder('930001', '630001', '139184271', '2026-12-08T17:50:00.000-00:00', '2026-12-08T17:50:00.000-00:00'),
            $this->makeOrder('930002', '630002', '139184271', '2026-12-08T17:40:00.000-00:00', '2026-12-08T17:40:00.000-00:00'),
            $this->makeOrder('930003', '630003', '139184271', '2026-12-08T17:30:00.000-00:00', '2026-12-08T17:30:00.000-00:00'),
            $this->makeOrder('930004', '630004', '139184271', '2026-12-08T17:20:00.000-00:00', '2026-12-08T17:20:00.000-00:00'),
            $this->makeOrder('930005', '630005', '139184271', '2026-12-08T17:10:00.000-00:00', '2026-12-08T17:10:00.000-00:00'),
            $this->makeOrder('930006', '630006', '139184271', '2026-12-08T17:00:00.000-00:00', '2026-12-08T17:00:00.000-00:00'),
        ];

        Http::fake(function (Request $request) use (&$orders) {
            if (str_contains($request->url(), '/orders/search')) {
                $fromTs = Carbon::parse((string) ($request->data()['order.date_created.from'] ?? ''))->setTimezone('UTC');
                $toTs = Carbon::parse((string) ($request->data()['order.date_created.to'] ?? ''))->setTimezone('UTC');

                $filtered = array_values(array_filter($orders, function (array $o) use ($fromTs, $toTs): bool {
                    $t = Carbon::parse($o['date_created'])->setTimezone('UTC');

                    return $t->greaterThanOrEqualTo($fromTs) && $t->lessThanOrEqualTo($toTs);
                }));

                return Http::response([
                    'results' => $filtered,
                    'paging' => ['total' => count($filtered), 'offset' => 0, 'limit' => 50],
                ], 200);
            }

            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                return Http::response($this->makeShipment($m[1], 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        // Corrida 1: trunca y guarda checkpoint `today`
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(1);

        $checkpoints = app(MeliOrderSyncCheckpointStore::class);
        $this->assertTrue($checkpoints->hasPending($this->primaryAccount->id, 'today'));

        // Llega venta nueva a las 18:03 UTC y corre el siguiente ciclo a las 18:05 UTC
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:05:00', 'UTC'));
        array_unshift(
            $orders,
            $this->makeOrder('930099', '630099', '139184271', '2026-12-08T18:03:00.000-00:00', '2026-12-08T18:03:00.000-00:00')
        );
        config()->set('services.meli.orders_sync_max_requests', 15);

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertFalse($checkpoints->hasPending($this->primaryAccount->id, 'today'));
        // Tanto la venta nueva (930099) como la cola pendiente (930005, 930006) quedaron guardadas
        foreach (['930099', '930001', '930005', '930006'] as $oid) {
            $this->assertDatabaseHas('meli_orders', ['order_id' => $oid]);
        }

        // Corrida 3 (idempotencia): 0 duplicados
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);
        $this->assertSame(7, MeliOrder::query()->count());
    }

    // 18 & 19. meli:sync-order con --account_id, rechazo de opciones incompatibles y rechazo de cuenta incorrecta.
    public function test_18_19_sync_order_by_id_supports_account_id_and_rejects_wrong_account(): void
    {
        // Opciones incompatibles -> FAILURE
        $this->artisan("meli:sync-order 2000019994774428 --account_id={$this->primaryAccount->id} --user_id={$this->owner->id}")
            ->assertExitCode(1);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/2000019994774428')) {
                return Http::response(
                    $this->makeOrder('2000019994774428', '48731727051', '139184271'),
                    200
                );
            }
            if (str_contains($request->url(), '/shipments/48731727051')) {
                return Http::response($this->makeShipment('48731727051', 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        // Cuenta incorrecta (secundaria intenta sincronizar orden de seller 139184271) -> rechazada sin guardar
        $this->artisan("meli:sync-order 2000019994774428 --account_id={$this->secondaryAccount->id}")
            ->assertExitCode(1);

        $this->assertDatabaseMissing('meli_orders', ['order_id' => '2000019994774428']);

        // Cuenta propietaria correcta -> éxito y sin exponer tokens en salida
        $this->artisan("meli:sync-order 2000019994774428 --account_id={$this->primaryAccount->id}")
            ->doesntExpectOutputToContain('primary-secret-token-1')
            ->assertExitCode(0);

        $this->assertDatabaseHas('meli_orders', [
            'order_id' => '2000019994774428',
            'meli_account_id' => $this->primaryAccount->id,
            'shipping_substatus' => 'ready_to_print',
        ]);
    }

    // 20 & 21. Cero nuevos jobs de reservas de inventario y compatibilidad con R4.4 / R4.3.1 en scheduler y salud.
    public function test_20_21_no_reservation_jobs_and_scheduler_recovery_compatibility(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => '2000010200',
            'status' => 'paid',
            'shipping_id' => '48700000200',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/48700000200' => Http::response(
                $this->makeShipment('48700000200', 'ready_to_ship', 'ready_to_print'),
                200
            ),
        ]);

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(0);
        $this->assertSame(0, DB::table('jobs')->count());

        // Verificar programación en modo recuperación R4.3.1
        config()->set('scheduler.operational_recovery_mode', true);
        config()->set('scheduler.allow_background_processes', false);
        config()->set('scheduler.tasks.stock_sync', false);
        config()->set('scheduler.tasks.historical_orders_sync', false);
        config()->set('scheduler.tasks.recent_orders_recovery', true);
        config()->set('scheduler.tasks.pending_shipments_refresh', true);
        config()->set('scheduler.pending_shipments_interval_minutes', 10);
        config()->set('scheduler.pending_shipments_max', 30);
        config()->set('services.meli.sync_orders_user_id', 4);

        $freshSchedule = new Schedule;
        $this->app->instance(Schedule::class, $freshSchedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = collect($freshSchedule->events())->map(fn ($e): string => (string) ($e->command ?? ''));
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'ams:refresh-pending-shipments --max=30')));
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'ams:refresh-ready-to-print --max=150')));
        $this->assertFalse($events->contains(fn ($c) => str_contains($c, '--days=14')));
        $this->assertFalse($events->contains(fn ($c) => str_contains($c, '--days=60')));

        // Verificar observabilidad en backend de /sistema/estado
        $snapshot = app(ServerHealthService::class)->snapshot();
        $this->assertSame('success', $snapshot['meli_orders_sync']['pending_shipments_status']);
        $this->assertSame(1, $snapshot['meli_orders_sync']['pending_shipments_transitioned']);
    }

    // P1-T01: Presupuesto restante de una sola solicitud con respuesta HTTP 429 (no reintenta ni excede presupuesto).
    public function test_p1_01_single_remaining_http_budget_with_429_does_not_retry_or_exceed_budget(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'P1-429-1',
            'status' => 'paid',
            'shipping_id' => '48790000001',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/48790000001' => Http::response(
                ['message' => 'too_many_requests'],
                429,
                ['Retry-After' => '5']
            ),
        ]);

        $this->artisan('ams:refresh-pending-shipments --max=10 --max-http=1')
            ->assertExitCode(1);

        // Estrictamente 1 solicitud HTTP: no reintentó el 429 al agotarse el presupuesto.
        $this->assertCount(1, Http::recorded());
        Sleep::assertNeverSlept();
    }

    // P1-T02: Presupuesto agotado por renovación OAuth (contabiliza OAuth y detiene sin exceder).
    public function test_p1_02_oauth_refresh_is_counted_in_http_budget_and_stops_when_exhausted(): void
    {
        $this->primaryAccount->update([
            'expires_at' => now()->subMinutes(1), // Fuerza renovación proactiva OAuth
        ]);

        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'P1-OAUTH-1',
            'status' => 'paid',
            'shipping_id' => '48790000002',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'primary-secret-token-refreshed',
                    'refresh_token' => 'primary-secret-refresh-2',
                    'expires_in' => 21600,
                ], 200);
            }

            return Http::response($this->makeShipment('48790000002', 'ready_to_ship', 'ready_to_print'), 200);
        });

        // Presupuesto total = 1: el POST /oauth/token consume esa solicitud y NO se ejecuta GET /shipments.
        $this->artisan('ams:refresh-pending-shipments --max=10 --max-http=1')
            ->assertExitCode(1);

        $this->assertCount(1, Http::recorded());
        $this->assertStringContainsString('/oauth/token', Http::recorded()[0][0]->url());
    }

    // P1-T03: Checkpoint pendiente NO se descarta después de 12 ciclos; aplica backoff y alerta.
    public function test_p1_03_pending_checkpoint_survives_after_12_cycles_with_backoff(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00', 'UTC'));
        $store = app(MeliOrderSyncCheckpointStore::class);

        $store->savePending(
            accountId: $this->primaryAccount->id,
            mode: 'recovery',
            businessDate: '2026-12-08',
            windowFromUtc: '2026-12-07T07:00:00+00:00',
            windowToUtc: '2026-12-08T18:00:00+00:00',
            resumeToUtc: '2026-12-08T12:00:00+00:00',
            failedOrderIds: ['999001'],
            previousCycles: 12,
        );

        $cp = $store->get($this->primaryAccount->id, 'recovery');
        $this->assertNotNull($cp, 'El checkpoint pendiente NO debe eliminarse tras 12 ciclos.');
        $this->assertSame(13, $cp['cycles']);
        $this->assertGreaterThanOrEqual(1, $cp['stagnant_cycles']);
        $this->assertTrue($store->isInBackoff($cp));
    }

    // P1-T04: Checkpoint pendiente durante cambio de día comercial se promueve de today -> recovery sin perderse.
    public function test_p1_04_pending_today_checkpoint_is_promoted_to_recovery_on_day_rollover(): void
    {
        $store = app(MeliOrderSyncCheckpointStore::class);
        $store->savePending(
            accountId: $this->primaryAccount->id,
            mode: 'today',
            businessDate: '2026-12-08',
            windowFromUtc: '2026-12-08T07:00:00+00:00',
            windowToUtc: '2026-12-09T06:50:00+00:00',
            resumeToUtc: '2026-12-09T04:00:00+00:00',
            failedOrderIds: ['888001', '888002'],
            previousCycles: 1,
        );

        // Cambia el día comercial a 2026-12-09 (08:00 UTC = 01:00 Hermosillo del 9 dic)
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00', 'UTC'));

        Http::fake([
            'https://api.mercadolibre.com/orders/search*' => Http::response([
                'results' => [],
                'paging' => ['total' => 0, 'offset' => 0, 'limit' => 50],
            ], 200),
        ]);

        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --today")
            ->assertExitCode(0);

        $this->assertFalse($store->hasPending($this->primaryAccount->id, 'today'));
        $promoted = $store->get($this->primaryAccount->id, 'recovery');
        $this->assertNotNull($promoted, 'El progreso pendiente del día anterior debió promoverse a recovery.');
        $this->assertSame(['888001', '888002'], $promoted['failed_order_ids']);
    }

    // P1-T05: Más de 25 órdenes fallidas se preservan (hasta 100) y el overflow se contabiliza explícitamente.
    public function test_p1_05_more_than_25_failed_orders_are_preserved_and_overflow_tracked(): void
    {
        $store = app(MeliOrderSyncCheckpointStore::class);
        $ids = array_map(static fn (int $i): string => (string) (700000 + $i), range(1, 110));

        $store->savePending(
            accountId: $this->primaryAccount->id,
            mode: 'recovery',
            businessDate: '2026-12-08',
            windowFromUtc: '2026-12-07T07:00:00+00:00',
            windowToUtc: '2026-12-08T18:00:00+00:00',
            resumeToUtc: '2026-12-08T12:00:00+00:00',
            failedOrderIds: $ids,
        );

        $cp = $store->get($this->primaryAccount->id, 'recovery');
        $this->assertCount(100, $cp['failed_order_ids']);
        $this->assertSame(10, $cp['failed_order_overflow_count']);
    }

    // P1-T06: Varias órdenes con timestamp idéntico avanzan sin pérdidas ni bucles infinitos.
    public function test_p1_06_multiple_orders_with_identical_timestamp_complete_without_infinite_loop(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00', 'UTC'));
        config()->set('services.meli.orders_sync_max_requests', 4); // 1 search + 3 shipments

        $sameTs = '2026-12-08T17:30:00.000-00:00';
        $orders = [];
        for ($i = 1; $i <= 6; $i++) {
            $orders[] = $this->makeOrder((string) (940000 + $i), (string) (640000 + $i), '139184271', $sameTs, $sameTs);
        }

        Http::fake(function (Request $request) use ($orders) {
            if (str_contains($request->url(), '/orders/search')) {
                return Http::response([
                    'results' => $orders,
                    'paging' => ['total' => count($orders), 'offset' => 0, 'limit' => 50],
                ], 200);
            }
            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                return Http::response($this->makeShipment($m[1], 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        // Corrida 1: guarda las primeras 3 y registra processed_ids_at_cursor
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --days=2 --recovery")
            ->assertExitCode(1);

        $this->assertSame(3, MeliOrder::query()->count());
        $cp = app(MeliOrderSyncCheckpointStore::class)->get($this->primaryAccount->id, 'recovery');
        $this->assertCount(3, $cp['processed_ids_at_cursor']);

        // Corrida 2: omite las 3 ya procesadas con 0 HTTP extra y completa las otras 3 con el mismo timestamp
        $this->artisan("meli:sync-orders --account_id={$this->primaryAccount->id} --days=2 --recovery")
            ->assertExitCode(0);

        $this->assertSame(6, MeliOrder::query()->count());
        $this->assertFalse(app(MeliOrderSyncCheckpointStore::class)->hasPending($this->primaryAccount->id, 'recovery'));
    }

    // P1-T07: Reintento con backoff vencido obtiene cuota reservada aunque entren continuamente nuevos candidatos.
    public function test_p1_07_due_retry_gets_reserved_quota_despite_continuous_new_candidates(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'RETRY-DUE-1',
            'status' => 'paid',
            'shipping_id' => '48791000001',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        for ($i = 1; $i <= 20; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->primaryAccount->id,
                'order_id' => 'NEW-FLOOD-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (48791000100 + $i),
                'shipping_status' => 'pending',
                'shipping_substatus' => 'buffered',
            ]);
        }

        // Registrar RETRY-DUE-1 con fallo y backoff ya vencido
        $rotationStore = app(PendingShipmentsRotationStore::class);
        $state = [];
        $rotationStore->recordFailure($state, $this->primaryAccount->id, '48791000001', time() - 7200);
        $rotationStore->save($state);

        $consulted = [];
        Http::fake(function (Request $request) use (&$consulted) {
            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                $consulted[] = $m[1];

                return Http::response($this->makeShipment($m[1], 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('ams:refresh-pending-shipments --max=5')->assertExitCode(0);

        $this->assertContains('48791000001', $consulted, 'El reintento con backoff vencido debió ejecutarse mediante cuota reservada.');
    }

    // P1-T08: Más de 5,000 entradas en rotación se compactan preservando errores activos.
    public function test_p1_08_rotation_store_compacts_above_5000_entries_preserving_active_errors(): void
    {
        $store = app(PendingShipmentsRotationStore::class);
        $state = [];

        for ($i = 1; $i <= 5050; $i++) {
            $store->recordSuccess($state, $this->primaryAccount->id, (string) (5000000 + $i), 1700000000 + $i);
        }

        // Agregar entrada con error activo
        $store->recordFailure($state, $this->secondaryAccount->id, '999999999', 1699999999);
        $store->save($state);

        $persisted = $store->all();
        $this->assertCount(PendingShipmentsRotationStore::MAX_ENTRIES, $persisted);
        $errorKey = PendingShipmentsRotationStore::compositeKey($this->secondaryAccount->id, '999999999');
        $this->assertArrayHasKey($errorKey, $persisted, 'Las entradas con error activo deben preservarse al compactar >5,000.');
    }

    // P1-T09: Respuesta de /shipments con ID distinto al solicitado es rechazada sin alterar BD (P1-05).
    public function test_p1_09_mismatched_shipment_id_response_is_rejected_without_mutating_db(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'MISMATCH-SHIP-1',
            'status' => 'paid',
            'shipping_id' => '48792000001',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/48792000001' => Http::response(
                $this->makeShipment('99999999999', 'ready_to_ship', 'ready_to_print'),
                200
            ),
        ]);

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(1);

        $this->assertSame('buffered', MeliOrder::where('order_id', 'MISMATCH-SHIP-1')->value('shipping_substatus'));
    }

    // P1-T10: Excepción inesperada durante reconciliación de una cuenta no impide procesar la otra (P1-05).
    public function test_p1_10_unexpected_exception_in_one_account_does_not_block_other_account(): void
    {
        MeliOrder::query()->create([
            'meli_account_id' => $this->primaryAccount->id,
            'order_id' => 'BOOM-P1',
            'status' => 'paid',
            'shipping_id' => '48793000001',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);
        MeliOrder::query()->create([
            'meli_account_id' => $this->secondaryAccount->id,
            'order_id' => 'OK-S2',
            'status' => 'paid',
            'shipping_id' => '48793000002',
            'shipping_status' => 'pending',
            'shipping_substatus' => 'buffered',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/shipments/48793000001')) {
                throw new \RuntimeException('Unexpected runtime crash');
            }
            if (str_contains($request->url(), '/shipments/48793000002')) {
                return Http::response($this->makeShipment('48793000002', 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('ams:refresh-pending-shipments')->assertExitCode(1);

        $this->assertSame('buffered', MeliOrder::where('order_id', 'BOOM-P1')->value('shipping_substatus'));
        $this->assertSame('ready_to_print', MeliOrder::where('order_id', 'OK-S2')->value('shipping_substatus'));
    }

    // P1-T11: Presupuesto agotado se reporta explícitamente como partial (nunca success).
    public function test_p1_11_exhausted_http_budget_is_reported_as_partial_not_success(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            MeliOrder::query()->create([
                'meli_account_id' => $this->primaryAccount->id,
                'order_id' => 'BUDGET-'.$i,
                'status' => 'paid',
                'shipping_id' => (string) (48794000000 + $i),
                'shipping_status' => 'pending',
                'shipping_substatus' => 'buffered',
            ]);
        }

        Http::fake(function (Request $request) {
            if (preg_match('#/shipments/(\d+)#', $request->url(), $m)) {
                return Http::response($this->makeShipment($m[1], 'ready_to_ship', 'ready_to_print'), 200);
            }

            return Http::response([], 404);
        });

        $this->artisan('ams:refresh-pending-shipments --max=5 --max-http=2')
            ->assertExitCode(1);

        $this->assertCount(2, Http::recorded());
        $state = app(MeliOrderSyncHealthStore::class)->getPendingShipmentsState();
        $this->assertSame('partial', $state['status']);
        $this->assertSame(2, $state['consulted']);
    }
}
