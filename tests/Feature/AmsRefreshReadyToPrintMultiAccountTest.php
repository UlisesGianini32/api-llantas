<?php

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AmsRefreshReadyToPrintMultiAccountTest extends TestCase
{
    private User $owner;

    private MeliAccount $primaryAccount;

    private MeliAccount $secondaryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('ams_colecta.refresh_shipments_delay_micros', 0);
        config()->set('services.meli.client_id', 'test-client-id');
        config()->set('services.meli.client_secret', 'test-client-secret');
        DB::purge('sqlite');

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
            $table->date('shipping_process_date')->nullable();
            $table->string('display_id')->nullable();
            $table->json('shipping_raw')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meli_order_id');
            $table->string('item_id')->nullable();
            $table->string('sku')->nullable();
            $table->string('title')->nullable();
            $table->string('variation_text')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->timestamps();
        });

        $this->owner = User::factory()->create([
            'meli_id' => '139184271',
            'access_token' => 'primary-token-1',
            'refresh_token' => 'primary-refresh-1',
            'expires_at' => now()->addHours(4),
        ]);

        $this->primaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'Cuenta Principal',
            'access_token' => 'primary-token-1',
            'refresh_token' => 'primary-refresh-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->secondaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '3546871162',
            'nickname' => 'Cuenta Secundaria',
            'access_token' => 'secondary-token-2',
            'refresh_token' => 'secondary-refresh-2',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach (['meli_order_items', 'meli_orders', 'meli_accounts', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_command_refreshes_both_accounts_using_exclusively_their_owner_tokens(): void
    {
        $primaryOrder = $this->createReadyToPrintOrder($this->primaryAccount, '2000010000000001', '48000000001');
        $secondaryOrder1 = $this->createReadyToPrintOrder($this->secondaryAccount, '2000019990372782', '48729621121');
        $secondaryOrder2 = $this->createReadyToPrintOrder($this->secondaryAccount, '2000019979999880', '48724935428');

        Http::fake(function (Request $request) {
            if ($request->url() === 'https://api.mercadolibre.com/shipments/48000000001') {
                if (! $request->hasHeader('Authorization', 'Bearer primary-token-1')) {
                    return Http::response(['error' => 'COH-SSA-forbidden'], 403);
                }

                return Http::response([
                    'id' => 48000000001,
                    'status' => 'ready_to_ship',
                    'substatus' => 'printed',
                    'last_updated' => now()->addMinute()->toIso8601String(),
                ], 200);
            }

            if (in_array($request->url(), [
                'https://api.mercadolibre.com/shipments/48729621121',
                'https://api.mercadolibre.com/shipments/48724935428',
            ], true)) {
                if (! $request->hasHeader('Authorization', 'Bearer secondary-token-2')) {
                    return Http::response(['error' => 'COH-SSA-forbidden'], 403);
                }

                $id = basename($request->url());

                return Http::response([
                    'id' => (int) $id,
                    'status' => 'ready_to_ship',
                    'substatus' => 'printed',
                    'last_updated' => now()->addMinute()->toIso8601String(),
                ], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $this->artisan('ams:refresh-ready-to-print')
            ->assertExitCode(0);

        $this->assertSame('printed', $primaryOrder->fresh()->shipping_substatus);
        $this->assertSame('printed', $secondaryOrder1->fresh()->shipping_substatus);
        $this->assertSame('printed', $secondaryOrder2->fresh()->shipping_substatus);

        $recorded = collect(Http::recorded())->pluck(0);
        $this->assertCount(3, $recorded);

        foreach ($recorded as $req) {
            /** @var Request $req */
            if (str_ends_with($req->url(), '/48000000001')) {
                $this->assertTrue($req->hasHeader('Authorization', 'Bearer primary-token-1'));
            } else {
                $this->assertTrue($req->hasHeader('Authorization', 'Bearer secondary-token-2'));
            }
        }
    }

    public function test_account_without_token_is_skipped_and_never_uses_primary_credentials(): void
    {
        $this->secondaryAccount->forceFill([
            'access_token' => null,
            'refresh_token' => null,
        ])->save();

        $primaryOrder = $this->createReadyToPrintOrder($this->primaryAccount, '2000010000000010', '48000000010');
        $secondaryOrder = $this->createReadyToPrintOrder($this->secondaryAccount, '2000019990372782', '48729621121');
        $unassignedOrder = MeliOrder::query()->create([
            'meli_account_id' => null,
            'order_id' => '2000010000000099',
            'status' => 'paid',
            'shipping_id' => '48000000099',
            'shipping_status' => 'ready_to_ship',
            'shipping_substatus' => 'ready_to_print',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/48000000010' => Http::response([
                'id' => 48000000010,
                'status' => 'ready_to_ship',
                'substatus' => 'printed',
                'last_updated' => now()->addMinute()->toIso8601String(),
            ], 200),
        ]);

        $this->artisan('ams:refresh-ready-to-print')
            ->assertExitCode(0);

        $this->assertSame('printed', $primaryOrder->fresh()->shipping_substatus);
        $this->assertSame('ready_to_print', $secondaryOrder->fresh()->shipping_substatus);
        $this->assertSame('ready_to_print', $unassignedOrder->fresh()->shipping_substatus);

        $urls = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->url())->all();
        $this->assertSame(['https://api.mercadolibre.com/shipments/48000000010'], $urls);
    }

    public function test_http_403_does_not_alter_local_state_and_does_not_block_other_account(): void
    {
        $primaryOrder = $this->createReadyToPrintOrder($this->primaryAccount, '2000010000000020', '48000000020');
        $secondaryOrder = $this->createReadyToPrintOrder($this->secondaryAccount, '2000019990372782', '48729621121');

        Http::fake([
            'https://api.mercadolibre.com/shipments/48000000020' => Http::response([
                'error' => 'COH-SSA-forbidden',
                'message' => 'Access denied',
            ], 403),
            'https://api.mercadolibre.com/shipments/48729621121' => Http::response([
                'id' => 48729621121,
                'status' => 'ready_to_ship',
                'substatus' => 'printed',
                'last_updated' => now()->addMinute()->toIso8601String(),
            ], 200),
        ]);

        $this->artisan('ams:refresh-ready-to-print')
            ->assertExitCode(0);

        $this->assertSame('ready_to_ship', $primaryOrder->fresh()->shipping_status);
        $this->assertSame('ready_to_print', $primaryOrder->fresh()->shipping_substatus);
        $this->assertSame('printed', $secondaryOrder->fresh()->shipping_substatus);
    }

    public function test_global_max_limit_deduplication_and_user_id_scope(): void
    {
        // PACK: 2 orders sharing the same shipping_id on account 2 -> deduplicated to 1 HTTP call
        $this->createReadyToPrintOrder($this->secondaryAccount, '2000019990372782', '48729621121', now()->subMinutes(1));
        $this->createReadyToPrintOrder($this->secondaryAccount, '2000019990372783', '48729621121', now()->subMinutes(2));
        // Second distinct shipment on account 1
        $this->createReadyToPrintOrder($this->primaryAccount, '2000010000000031', '48000000031', now()->subMinutes(3));
        // Third distinct shipment (should be excluded by --max=2)
        $olderOrder = $this->createReadyToPrintOrder($this->primaryAccount, '2000010000000032', '48000000032', now()->subMinutes(10));

        // Another user's account + order (should be excluded by --user_id)
        $otherUser = User::factory()->create();
        $otherAccount = MeliAccount::query()->create([
            'user_id' => $otherUser->id,
            'meli_user_id' => '999999999',
            'nickname' => 'Otro Usuario',
            'access_token' => 'other-token',
            'is_default' => true,
        ]);
        $otherOrder = $this->createReadyToPrintOrder($otherAccount, '2000010000000090', '48000000090', now());

        Http::fake(function (Request $request) {
            $id = basename($request->url());

            return Http::response([
                'id' => (int) $id,
                'status' => 'ready_to_ship',
                'substatus' => 'printed',
                'last_updated' => now()->addMinute()->toIso8601String(),
            ], 200);
        });

        $this->artisan('ams:refresh-ready-to-print', [
            '--user_id' => $this->owner->id,
            '--max' => 2,
        ])->assertExitCode(0);

        $urls = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->url())->sort()->values()->all();
        $this->assertSame([
            'https://api.mercadolibre.com/shipments/48000000031',
            'https://api.mercadolibre.com/shipments/48729621121',
        ], $urls);

        $this->assertSame('ready_to_print', $olderOrder->fresh()->shipping_substatus);
        $this->assertSame('ready_to_print', $otherOrder->fresh()->shipping_substatus);
    }

    public function test_sync_service_refreshes_401_token_only_on_owner_account_and_isolates_shipments(): void
    {
        $primaryOrder = $this->createReadyToPrintOrder($this->primaryAccount, '2000010000000040', '48000000040');
        $secondaryOrder = $this->createReadyToPrintOrder($this->secondaryAccount, '2000019990372782', '48729621121');

        $attempt = 0;
        Http::fake(function (Request $request) use (&$attempt) {
            if ($request->url() === 'https://api.mercadolibre.com/oauth/token') {
                $this->assertSame('secondary-refresh-2', $request['refresh_token']);

                return Http::response([
                    'access_token' => 'secondary-token-2-refreshed',
                    'refresh_token' => 'secondary-refresh-2-new',
                    'expires_in' => 21600,
                ], 200);
            }

            if ($request->url() === 'https://api.mercadolibre.com/shipments/48729621121') {
                $attempt++;
                if ($attempt === 1) {
                    $this->assertTrue($request->hasHeader('Authorization', 'Bearer secondary-token-2'));

                    return Http::response(['error' => 'unauthorized'], 401);
                }

                $this->assertTrue($request->hasHeader('Authorization', 'Bearer secondary-token-2-refreshed'));

                return Http::response([
                    'id' => 48729621121,
                    'status' => 'ready_to_ship',
                    'substatus' => 'printed',
                    'last_updated' => now()->addMinute()->toIso8601String(),
                ], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        /** @var MeliOrderSyncService $sync */
        $sync = app(MeliOrderSyncService::class);
        $apiUser = $sync->makeApiUserForAccount($this->secondaryAccount);
        $this->assertNotNull($apiUser);

        // Pass BOTH primary and secondary shipping_ids: primary shipping_id must be ignored before any HTTP call
        $touched = $sync->refreshShipmentsByShippingIds($apiUser, ['48000000040', '48729621121'], $this->secondaryAccount->id);

        $this->assertSame(1, $touched);
        $this->assertSame('printed', $secondaryOrder->fresh()->shipping_substatus);
        $this->assertSame('ready_to_print', $primaryOrder->fresh()->shipping_substatus);

        // Refreshed token persisted ONLY on secondaryAccount; primaryAccount and users table remain untouched
        $this->assertSame('secondary-token-2-refreshed', $this->secondaryAccount->fresh()->access_token);
        $this->assertSame('primary-token-1', $this->primaryAccount->fresh()->access_token);
        $this->assertSame('primary-token-1', $this->owner->fresh()->access_token);
    }

    private function createReadyToPrintOrder(
        MeliAccount $account,
        string $orderId,
        string $shippingId,
        mixed $createdAt = null
    ): MeliOrder {
        $ts = $createdAt ?? now();

        return MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'shipping_id' => $shippingId,
            'shipping_status' => 'ready_to_ship',
            'shipping_substatus' => 'ready_to_print',
            'shipping_raw' => [
                'id' => (int) $shippingId,
                'status' => 'ready_to_ship',
                'substatus' => 'ready_to_print',
                'last_updated' => now()->subMinutes(5)->toIso8601String(),
            ],
            'raw' => [
                'id' => (int) $orderId,
                'status' => 'paid',
                'shipping' => ['id' => (int) $shippingId],
            ],
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
    }
}
