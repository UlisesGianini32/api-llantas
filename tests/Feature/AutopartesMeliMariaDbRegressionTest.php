<?php

namespace Tests\Feature;

use App\Jobs\ProcessMeliOrderNotification;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveBranchCapability;
use App\Models\AutomotiveBranchMembership;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliOrderReturnReceipt;
use App\Models\AutomotiveMeliOrderSyncFailure;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\AutomotiveStockService;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliOrderRecoveryService;
use App\Services\Autopartes\Meli\AutomotiveMeliPublishService;
use App\Services\Autopartes\Meli\AutomotiveMeliReservationService;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * P0-03: Suite de integración y regresión EFECTIVA sobre MariaDB 10.5.29 aislada (NUNCA sobrescribe con SQLite).
 */
class AutopartesMeliMariaDbRegressionTest extends TestCase
{
    private function requireMariaDb10529(): void
    {
        $enabled = filter_var(env('AUTOPARTES_MARIADB_TEST_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
        if (! $enabled) {
            $this->markTestSkipped('Suite exclusiva de MariaDB 10.5.29 aislada (AUTOPARTES_MARIADB_TEST_ENABLED=true).');
        }

        $coreDriver = DB::connection()->getDriverName();
        $autoDriver = DB::connection('autopartes')->getDriverName();
        if (! in_array($coreDriver, ['mysql', 'mariadb'], true) || ! in_array($autoDriver, ['mysql', 'mariadb'], true)) {
            $this->fail("Se requiere MariaDB real, pero los drivers efectivos son core={$coreDriver}, autopartes={$autoDriver}.");
        }

        $ver = (string) (DB::connection('autopartes')->selectOne('SELECT VERSION() AS v')->v ?? '');
        if (! str_contains($ver, '10.5.29')) {
            $this->fail("Se requiere MariaDB 10.5.29 exacta, detectada '{$ver}'.");
        }

        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_end_to_end_lifecycle_and_recovery_on_real_mariadb_10_5_29(): void
    {
        $this->requireMariaDb10529();

        config()->set('autopartes.enabled', true);
        config()->set('autopartes.controllers_enabled', true);
        config()->set('autopartes.block_external_channels', false);
        config()->set('autopartes.meli.enabled', true);
        config()->set('autopartes.meli.meli_writes_enabled', true);
        config()->set('autopartes.meli.publish_preview_enabled', true);
        config()->set('autopartes.meli.publish_enabled', true);
        config()->set('autopartes.meli.orders_processing_enabled', true);
        config()->set('autopartes.meli.stock_sync_enabled', true);
        config()->set('autopartes.meli.stock_sync_allow_remote_increase', false);

        $suffix = Str::lower(Str::random(6));
        $branch = AutomotiveBranch::create(['code' => 'M'.strtoupper($suffix), 'name' => 'MariaDB '.$suffix, 'is_active' => true]);
        $loc = AutomotiveLocation::create(['branch_id' => $branch->id, 'code' => 'MLOC-'.$suffix, 'name' => 'Rec', 'type' => 'reception', 'is_active' => true]);
        $user = User::create([
            'name' => 'Op MariaDB',
            'email' => "mdb-{$suffix}@test.local",
            'password' => bcrypt('secret123'),
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
        $membership = AutomotiveBranchMembership::create(['branch_id' => $branch->id, 'user_id' => $user->id, 'is_active' => true]);
        foreach ([
            BranchCatalogAccess::MELI_VIEW,
            BranchCatalogAccess::MELI_EDIT,
            BranchCatalogAccess::MELI_APPROVE,
            BranchCatalogAccess::MELI_PREVIEW,
            BranchCatalogAccess::MELI_PUBLISH,
            BranchCatalogAccess::MELI_QUOTA_MANAGE,
            BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE,
            BranchCatalogAccess::MELI_RECONCILE,
        ] as $cap) {
            AutomotiveBranchCapability::create(['branch_user_id' => $membership->id, 'capability' => $cap]);
        }

        $account = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => '88'.rand(100000, 999999),
            'nickname' => 'MDB_ACC_'.$suffix,
            'access_token' => 'tok-mdb',
            'expires_at' => now()->addHours(4),
        ]);

        $part = AutomotivePart::create([
            'code' => 'PH5536-'.$suffix,
            'identity_status' => AutomotivePart::STATUS_VERIFIED,
            'item_number' => 'PH5536-'.$suffix,
            'manufacturer_part_number' => 'PH5536',
            'description' => 'OIL FILTER PH5536',
            'allow_receipt' => true,
            'is_active' => true,
        ]);

        AutomotiveInventoryBalance::create([
            'branch_id' => $branch->id,
            'automotive_part_id' => $part->id,
            'automotive_location_id' => $loc->id,
            'physical_quantity' => 62,
            'reserved_quantity' => 0,
        ]);

        AutomotivePartBranchSetting::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $branch->id,
            'primary_location_id' => $loc->id,
            'is_sellable' => true,
            'sale_price_mxn' => '289.00',
            'price_status' => AutomotivePartBranchSetting::PRICE_STATUS_APPROVED,
            'sale_blocked' => false,
        ]);

        AutomotiveMeliMediaCandidate::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $branch->id,
            'meli_account_id' => $account->id,
            'meli_account_scope' => $account->id,
            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE,
            'picture_id' => 'MLM-PIC-'.$suffix,
            'secure_url' => 'https://http2.mlstatic.com/'.$suffix.'.jpg',
            'authorization_status' => AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED,
            'review_status' => AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE,
            'approval_status' => AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED,
            'is_primary' => true,
        ]);

        AutomotiveMeliDraft::create([
            'automotive_part_id' => $part->id,
            'branch_id' => $branch->id,
            'meli_account_id' => $account->id,
            'meli_account_scope' => $account->id,
            'commercial_title' => 'Filtro Aceite PH5536 '.$suffix,
            'verified_brand' => 'MARCA_TEST',
            'commercial_mpn' => 'PH5536',
            'commercial_description' => 'Descripción técnica verificada',
            'condition' => 'new',
            'condition_verified' => true,
            'condition_verified_by' => $user->id,
            'condition_verified_at' => now(),
            'channel_price_mxn' => '289.00',
            'channel_price_approved_by' => $user->id,
            'channel_price_approved_at' => now(),
            'meli_category_id' => 'MLM165702',
            'meli_category_name' => 'Filtros de Aceite',
            'category_validated_at' => now(),
            'attributes_consulted_at' => now(),
            'missing_attributes_json' => [],
            'media_count' => 1,
            'media_approved_count' => 1,
            'media_usable_count' => 1,
            'media_status' => AutomotiveMeliDraft::MEDIA_READY,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'ai_needs_human_review' => false,
            'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_READY,
            'approval_status' => AutomotiveMeliDraft::APPROVAL_PUBLISHABLE,
            'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
        ]);

        $mlmId = 'MLM-MDB-'.strtoupper($suffix);
        $orderId = '200009'.rand(10000, 99999);

        Http::fake([
            'https://api.mercadolibre.com/items' => Http::response(['id' => $mlmId, 'status' => 'active'], 201),
            "https://api.mercadolibre.com/items/{$mlmId}/description" => Http::response(['plain_text' => 'ok'], 201),
            "https://api.mercadolibre.com/orders/{$orderId}" => Http::sequence()
                ->push(['error' => 'temporary_503'], 503)
                ->push(['error' => 'temporary_503'], 503)
                ->push(['error' => 'temporary_503'], 503)
                ->push([
                    'id' => $orderId,
                    'status' => 'paid',
                    'order_items' => [
                        ['id' => 'line-abc', 'item' => ['id' => $mlmId, 'seller_sku' => $branch->code.'-'.$part->code], 'quantity' => 1],
                    ],
                ], 200),
        ]);

        // 1. Preview + Publish (cupo = 1 -> físico 62, reservado 1, POS disponible 61)
        $pubSvc = app(AutomotiveMeliPublishService::class);
        $preview = $pubSvc->buildPreview($branch, $part, $account, 1, $user);
        $this->assertTrue($preview['eligible']);
        $this->assertSame('pending_official_lookup', $preview['costs']['status']);

        $pub = $pubSvc->publishSingle($branch, $part, $account, 1, $user, Str::uuid()->toString());
        $this->assertSame(AutomotiveMeliPublication::STATUS_PUBLISHED, $pub->local_status);
        $this->assertSame(61, app(AutomotiveStockService::class)->branchAvailableStock($part, $branch));

        // 2. Webhook real falla en 1er intento -> persiste en automotive_meli_order_sync_failures (P0-07)
        $ordersMock = Mockery::mock(MeliOrderSyncService::class);
        $ordersMock->shouldReceive('makeApiUserForAccount')->once()->andReturn($user);
        $ordersMock->shouldReceive('syncOrderById')->once();
        $healthMock = Mockery::mock(MeliOrderSyncHealthStore::class);
        $healthMock->shouldReceive('recordWebhookEvent')->with('processed')->once();
        $healthMock->shouldReceive('sanitize')->andReturnUsing(fn ($m) => (string) $m);

        (new ProcessMeliOrderNotification([
            'resource' => "/orders/{$orderId}",
            'user_id' => $account->meli_user_id,
            'topic' => 'orders_v2',
        ]))->handle($ordersMock, $healthMock);

        $failure = AutomotiveMeliOrderSyncFailure::where('meli_order_id', $orderId)->firstOrFail();
        $this->assertSame(AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY, $failure->status);
        $this->assertTrue($failure->has_unreserved_paid_alert);

        // 3. Recuperación manual exitosa -> crea orden y compromete cupo
        $recoveryRes = app(AutomotiveMeliOrderRecoveryService::class)->retryFailure($failure, $user);
        $this->assertTrue($recoveryRes['ok']);
        $this->assertSame(AutomotiveMeliOrderSyncFailure::STATUS_RECOVERED, $failure->fresh()->status);

        $order = AutomotiveMeliOrder::where('meli_order_id', $orderId)->firstOrFail();
        $this->assertSame(AutomotiveMeliOrder::STATUS_RESERVED, $order->order_status);

        // 4. Despacho físico confirmado -> stock físico 62 -> 61
        $resSvc = app(AutomotiveMeliReservationService::class);
        $dispatched = $resSvc->dispatchOrderPhysicalOut($order, $user, true);
        $this->assertSame(61, app(AutomotiveStockService::class)->branchPhysicalStock($part, $branch));

        // 5. Devolución idempotente repetida con misma receipt_key -> stock 61 -> 62 (una sola vez!)
        $rKey = 'MDB-RET-'.$suffix;
        $resSvc->confirmPhysicalReturnRestock($dispatched->fresh(), true, true, $user, 1, $loc->id, 'CASE-MDB', $rKey);
        $resSvc->confirmPhysicalReturnRestock($dispatched->fresh(), true, true, $user, 1, $loc->id, 'CASE-MDB', $rKey);

        $this->assertSame(62, app(AutomotiveStockService::class)->branchPhysicalStock($part, $branch));
        $this->assertSame(1, AutomotiveMeliOrderReturnReceipt::where('order_id', $order->id)->count());
    }
}
