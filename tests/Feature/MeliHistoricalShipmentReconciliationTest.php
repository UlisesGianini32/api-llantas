<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FinancialSourceEvent;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\MercadoLibre\MeliHistoricalShipmentReconciliationService;
use App\Services\Profitability\ProfitabilityCacheService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MeliHistoricalShipmentReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(User $user, string $nickname, string $meliUserId, ?Carbon $expiresAt = null): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => $meliUserId,
            'nickname' => $nickname,
            'site_id' => 'MLM',
            'access_token' => 'SYNTHETIC_ACCESS_'.$meliUserId,
            'refresh_token' => 'SYNTHETIC_REFRESH_'.$meliUserId,
            'expires_at' => $expiresAt ?? Carbon::now()->addHours(4),
            'is_default' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(
        MeliAccount $account,
        string $orderId,
        int $shippingId,
        string $shippingStatus = 'shipped',
        ?string $shippingSubstatus = null,
        ?array $shippingRaw = null,
        array $overrides = [],
    ): MeliOrder {
        $baseShippingRaw = $shippingRaw ?? [
            'id' => $shippingId,
            'status' => $shippingStatus,
            'substatus' => $shippingSubstatus,
            'mode' => 'me2',
            'logistic_type' => 'xd_drop_off',
            'last_updated' => '2026-11-10T10:00:00.000-04:00',
            'status_history' => [
                'date_ready_to_ship' => '2026-11-09T10:00:00.000-04:00',
                'date_shipped' => '2026-11-10T10:00:00.000-04:00',
            ],
            'seller_shipping_cost' => 95.00,
            'legacy_audit_note' => 'keep-me',
        ];

        $raw = $overrides['raw'] ?? [
            'id' => $orderId,
            'status' => 'paid',
            'total_amount' => 1500.00,
            'currency_id' => 'MXN',
            'tags' => ['paid'],
            'shipping' => ['id' => $shippingId],
            'order_items' => [[
                'item' => ['id' => 'MLM'.$orderId, 'seller_sku' => 'SYS-'.$orderId],
                'quantity' => 1,
                'unit_price' => 1500.00,
                'sale_fee' => 225.00,
            ]],
        ];

        $data = array_merge([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'shipping_id' => $shippingId,
            'pack_id' => null,
            'shipping_status' => $shippingStatus,
            'shipping_substatus' => $shippingSubstatus,
            'shipping_mode' => 'me2',
            'shipping_logistic_type' => 'xd_drop_off',
            'shipping_raw' => $baseShippingRaw,
            'seller_shipping_cost' => 95.00,
            'seller_shipping_cost_source' => 'api_costs',
            'syscom_order_folio' => 'SYS-FOLIO-'.$orderId,
            'syscom_order_synced_at' => Carbon::now()->subDays(5),
            'syscom_order_raw' => ['totales' => ['total' => 900.00]],
            'stock_applied_at' => Carbon::now()->subDays(5),
            'raw' => $raw,
            'created_at' => Carbon::parse('2026-11-10 18:00:00', 'UTC'),
        ], $overrides);

        $order = MeliOrder::query()->create($data);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYS-'.$orderId,
            'title' => 'Producto Syscom '.$orderId,
            'quantity' => 1,
            'unit_price' => 1500.00,
        ]);

        return $order->fresh(['items']);
    }

    public function test_transitions_shipped_and_ready_to_ship_to_delivered_preserving_metadata_and_zero_side_effects(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $acc1 = $this->createAccount($admin, 'Cuenta1', '111111111');

        $llanta = Llanta::query()->create([
            'marca' => 'PIRELLI',
            'modelo' => 'PZERO',
            'medida' => '205/55R16',
            'descripcion' => 'Llanta Pirelli PZero 205/55R16',
            'sku' => 'LL-KEEP-STOCK',
            'precio' => 2500.00,
            'costo' => 1800.00,
            'stock' => 12,
        ]);

        $orderShipped = $this->createOrder($acc1, '2000019900478472', 4500000001, 'shipped', 'in_transit');
        $orderReady = $this->createOrder($acc1, '2000019895727644', 4500000002, 'ready_to_ship', 'printed');

        $event = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc1->id,
            'meli_order_id' => $orderShipped->id,
            'order_id' => $orderShipped->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'BILL-KEEP-001',
            'idempotency_key' => 'test-keep-bill-001',
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'commission',
            'movement_type' => 'charge',
            'movement_subtype' => 'CV',
            'amount_cents' => 22500,
            'raw_amount_cents' => 22500,
            'currency_id' => 'MXN',
            'currency_source' => 'billing_explicit',
            'event_date' => Carbon::parse('2026-11-10 19:00:00', 'UTC'),
            'raw_payload' => ['keep' => true],
        ]);

        $recon = MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc1->id,
            'meli_order_id' => $orderShipped->id,
            'order_id' => $orderShipped->order_id,
            'reconciliation_status' => 'pending_reconciliation',
            'currency_id' => 'MXN',
            'gross_sale_cents' => 150000,
            'ml_commission_cents' => 22500,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000001' => Http::response([
                'id' => 4500000001,
                'order_id' => 2000019900478472,
                'sender_id' => 111111111,
                'status' => 'delivered',
                'substatus' => null,
                'mode' => 'me2',
                'logistic_type' => 'xd_drop_off',
                'last_updated' => '2026-11-15T14:30:00.000-04:00',
                'status_history' => [
                    'date_delivered' => '2026-11-15T14:30:00.000-04:00',
                ],
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000002' => Http::response([
                'id' => 4500000002,
                'order_id' => 2000019895727644,
                'sender_id' => 111111111,
                'status' => 'delivered',
                'substatus' => null,
                'mode' => 'me2',
                'logistic_type' => 'xd_drop_off',
                'last_updated' => '2026-11-16T11:00:00.000-04:00',
                'status_history' => [
                    'date_delivered' => '2026-11-16T11:00:00.000-04:00',
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('meli:reconcile-historical-shipments', [
            '--account' => (string) $acc1->id,
            '--order-ids' => '2000019900478472,2000019895727644',
            '--delay-ms' => '0',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame('completed', $payload['status']);
        $this->assertSame(2, $payload['orders_updated']);
        $this->assertSame(2, $payload['http_requests']);
        $this->assertSame(1, $payload['transitions']['shipped -> delivered']);
        $this->assertSame(1, $payload['transitions']['ready_to_ship -> delivered']);
        $this->assertSame([$acc1->id], $payload['cache_invalidated_account_ids']);

        $orderShipped->refresh();
        $orderReady->refresh();

        $this->assertSame('delivered', $orderShipped->shipping_status);
        $this->assertNull($orderShipped->shipping_substatus);
        $this->assertSame('delivered', $orderReady->shipping_status);

        // Metadatos históricos preservados en shipping_raw
        $this->assertSame(95.0, (float) data_get($orderShipped->shipping_raw, 'seller_shipping_cost'));
        $this->assertSame('keep-me', data_get($orderShipped->shipping_raw, 'legacy_audit_note'));
        $this->assertSame('2026-11-09T10:00:00.000-04:00', data_get($orderShipped->shipping_raw, 'status_history.date_ready_to_ship'));
        $this->assertSame('2026-11-15T14:30:00.000-04:00', data_get($orderShipped->shipping_raw, 'status_history.date_delivered'));

        // Conservación estricta de inventario, costos, Syscom, eventos financieros y conciliación
        $this->assertSame(12, (int) $llanta->fresh()->stock);
        $this->assertSame('SYS-FOLIO-2000019900478472', $orderShipped->syscom_order_folio);
        $this->assertSame('95.00', (string) $orderShipped->seller_shipping_cost);
        $this->assertSame(1, FinancialSourceEvent::query()->whereKey($event->id)->count());
        $this->assertSame('pending_reconciliation', $recon->fresh()->reconciliation_status);
        Queue::assertNothingPushed();

        // Idempotencia: segunda corrida produce 0 actualizaciones y 0 invalidaciones de caché
        $exitCode2 = Artisan::call('meli:reconcile-historical-shipments', [
            '--account' => (string) $acc1->id,
            '--order-ids' => '2000019900478472,2000019895727644',
            '--delay-ms' => '0',
            '--json' => true,
        ]);
        $this->assertSame(0, $exitCode2);
        $payload2 = json_decode(Artisan::output(), true);
        $this->assertSame(0, $payload2['orders_updated']);
        $this->assertSame(2, $payload2['orders_unchanged']);
        $this->assertSame([], $payload2['cache_invalidated_account_ids']);
    }

    public function test_dry_run_performs_zero_db_writes_zero_oauth_refresh_and_zero_cache_invalidation(): void
    {
        // P0-02: Probar explícitamente con CACHE_STORE=database -> 0 escrituras en cache, cache_locks y negocio
        config(['cache.default' => 'database']);

        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaDryRun', '222222222', Carbon::now()->addHours(2));
        $order = $this->createOrder($acc, '2000019861406822', 4500000010, 'shipped');
        $originalUpdatedAt = $order->updated_at->toIso8601String();

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000010' => Http::response([
                'id' => 4500000010,
                'order_id' => 2000019861406822,
                'sender_id' => 222222222,
                'status' => 'delivered',
                'last_updated' => '2026-11-18T12:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/oauth/token' => Http::response(['error' => 'must_not_be_called'], 500),
        ]);

        $writeQueries = [];
        DB::listen(static function ($query) use (&$writeQueries): void {
            $sql = ltrim(strtolower($query->sql));
            if (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete')) {
                $writeQueries[] = $query->sql;
            }
        });

        $exitCode = Artisan::call('meli:reconcile-historical-shipments', [
            '--account' => (string) $acc->id,
            '--order-ids' => '2000019861406822',
            '--delay-ms' => '0',
            '--dry-run' => true,
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $payload = json_decode(Artisan::output(), true);
        $this->assertTrue($payload['dry_run']);
        $this->assertSame('file', $payload['lock_store']);
        $this->assertSame(1, $payload['orders_would_update']);
        $this->assertSame(0, $payload['orders_updated']);
        $this->assertSame([], $payload['cache_invalidated_account_ids']);
        $this->assertSame([], $writeQueries, 'dry-run con CACHE_STORE=database debe generar 0 escrituras en BD (incluyendo cache/cache_locks)');

        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), '/oauth/token'));

        $order->refresh();
        $this->assertSame('shipped', $order->shipping_status);
        $this->assertSame($originalUpdatedAt, $order->updated_at->toIso8601String());
    }

    public function test_account_isolation_and_pack_shared_shipping_deduplication(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc1 = $this->createAccount($admin, 'CuentaA', '333333331');
        $acc2 = $this->createAccount($admin, 'CuentaB', '333333332');

        // Pack compartido en Cuenta 1 (2 órdenes, 1 solo shipping_id)
        $pack1 = $this->createOrder($acc1, '2000019821932244', 4500000099, 'shipped', null, null, ['pack_id' => 'PACK-99']);
        $pack2 = $this->createOrder($acc1, '2000019821917566', 4500000099, 'shipped', null, null, ['pack_id' => 'PACK-99']);

        // Orden en Cuenta 2 que NO debe ser tocada cuando se filtra --account=acc1
        $acc2Order = $this->createOrder($acc2, '2000019856251692', 4500000199, 'shipped');

        $httpCalls = 0;
        Http::fake(function ($request) use (&$httpCalls) {
            $httpCalls++;
            if (str_ends_with($request->url(), '/shipments/4500000099')) {
                return Http::response([
                    'id' => 4500000099,
                    'sender_id' => 333333331,
                    'status' => 'delivered',
                    'last_updated' => '2026-11-20T15:00:00.000-04:00',
                ], 200);
            }

            return Http::response(['error' => 'unexpected_url'], 500);
        });

        $exitCode = Artisan::call('meli:reconcile-historical-shipments', [
            '--account' => (string) $acc1->id,
            '--order-ids' => '2000019821932244,2000019821917566,2000019856251692',
            '--delay-ms' => '0',
            '--json' => true,
        ]);

        // P1-03: No declarar completed cuando una orden solicitada quedó fuera de alcance/cuenta
        $this->assertSame(1, $exitCode);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_PARTIAL, $payload['status']);
        $this->assertTrue($payload['partial']);
        $this->assertSame(1, $httpCalls, 'Pack compartido debe consultar GET /shipments exactamente 1 vez');
        $this->assertSame(1, $payload['shipments_deduplicated']);
        $this->assertSame(2, $payload['orders_updated']);
        $this->assertSame(['2000019856251692'], $payload['orders_missing_or_out_of_scope']);

        $this->assertSame('delivered', $pack1->fresh()->shipping_status);
        $this->assertSame('delivered', $pack2->fresh()->shipping_status);
        $this->assertSame('shipped', $acc2Order->fresh()->shipping_status);
    }

    public function test_rejects_stale_and_ambiguous_responses_and_halts_on_inconsistent_payload(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaFresh', '444444444');

        // 1) Evidencia remota más antigua que la local -> omitir sin sobrescribir
        $staleOrder = $this->createOrder($acc, '2000019799130534', 4500000020, 'delivered', null, [
            'id' => 4500000020,
            'status' => 'delivered',
            'last_updated' => '2026-11-20T18:00:00.000-04:00',
        ]);

        // 2) Empate exacto de timestamp con estado contradictorio -> omitir
        $tieOrder = $this->createOrder($acc, '2000019786120650', 4500000021, 'shipped', null, [
            'id' => 4500000021,
            'status' => 'shipped',
            'last_updated' => '2026-11-15T12:00:00.000-04:00',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000020' => Http::response([
                'id' => 4500000020,
                'order_id' => 2000019799130534,
                'sender_id' => 444444444,
                'status' => 'shipped',
                'last_updated' => '2026-11-19T10:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000021' => Http::response([
                'id' => 4500000021,
                'order_id' => 2000019786120650,
                'sender_id' => 444444444,
                'status' => 'delivered',
                'last_updated' => '2026-11-15T12:00:00.000-04:00',
            ], 200),
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019799130534', '2000019786120650'],
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $res['status']);
        $this->assertSame(0, $res['orders_updated']);
        $this->assertSame(2, $res['orders_skipped_stale_or_ambiguous']);
        $this->assertSame('delivered', $staleOrder->fresh()->shipping_status);
        $this->assertSame('shipped', $tieOrder->fresh()->shipping_status);

        // 3) Respuesta inconsistente (shipping_id distinto al solicitado) -> HALT inmediato
        $mismatchOrder = $this->createOrder($acc, '2000019774131664', 4500000022, 'shipped');
        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000022' => Http::response([
                'id' => 4599999999,
                'status' => 'delivered',
                'last_updated' => '2026-11-22T12:00:00.000-04:00',
            ], 200),
        ]);

        $resMismatch = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019774131664'],
            'delay_ms' => 0,
        ]);
        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_INCONSISTENT_RESPONSE, $resMismatch['status']);
        $this->assertTrue($resMismatch['halted']);
        $this->assertSame('shipped', $mismatchOrder->fresh()->shipping_status);
    }

    public function test_halts_immediately_on_http_429_401_and_403(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaHalts', '555555555');

        $o1 = $this->createOrder($acc, '2000019728249864', 4500000031, 'shipped');
        $o2 = $this->createOrder($acc, '2000019701488674', 4500000032, 'shipped');

        $service = app(MeliHistoricalShipmentReconciliationService::class);

        // Secuencia HTTP 429 -> 401 -> 403 en el primer envío; nunca debe consultar el segundo
        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000031' => Http::sequence()
                ->push(['message' => 'too_many_requests'], 429, ['Retry-After' => '30'])
                ->push(['message' => 'invalid_token'], 401)
                ->push(['message' => 'forbidden'], 403),
            'https://api.mercadolibre.com/shipments/4500000032' => Http::response(['id' => 4500000032, 'status' => 'delivered'], 200),
        ]);

        // Caso HTTP 429 -> rate_limited y HALT
        $res429 = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019728249864', '2000019701488674'],
            'delay_ms' => 0,
        ]);
        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_RATE_LIMITED, $res429['status']);
        $this->assertTrue($res429['halted']);
        $this->assertSame(1, $res429['http_requests']);
        $this->assertSame('shipped', $o1->fresh()->shipping_status);
        $this->assertSame('shipped', $o2->fresh()->shipping_status);

        // Caso HTTP 401 -> auth_error y HALT
        $res401 = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019728249864', '2000019701488674'],
            'delay_ms' => 0,
        ]);
        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_AUTH_ERROR, $res401['status']);
        $this->assertSame(1, $res401['http_requests']);

        // Caso HTTP 403 -> auth_error y HALT
        $res403 = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019728249864'],
            'delay_ms' => 0,
        ]);
        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_AUTH_ERROR, $res403['status']);
        $this->assertSame(1, $res403['http_requests']);
    }

    public function test_bounded_profitability_cache_invalidation_and_mutex_lock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc1 = $this->createAccount($admin, 'CuentaCache1', '666666661');
        $acc2 = $this->createAccount($admin, 'CuentaCache2', '666666662');

        $order1 = $this->createOrder($acc1, '2000019621714772', 4500000041, 'shipped', null, null, [
            'created_at' => Carbon::now()->subDays(2),
        ]);
        $this->createOrder($acc2, '2000019621714773', 4500000042, 'delivered', null, null, [
            'created_at' => Carbon::now()->subDays(2),
        ]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        /** @var ProfitabilityCacheService $cacheSvc */
        $cacheSvc = app(ProfitabilityCacheService::class);

        // Calentar caché del dashboard para Cuenta 1
        $beforeSummary = $prof->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $acc1->id,
            'channel' => 'syscom',
        ], $admin);
        $beforeRow = collect($beforeSummary['orders']->items())->firstWhere('order_id', '2000019621714772');
        $this->assertSame('shipped', $beforeRow['shipping_status'] ?? null);

        $acc1VersionBefore = (int) $cacheSvc->store()->get('profitability:v4:account_version:'.$acc1->id, 0);
        $acc2VersionBefore = (int) $cacheSvc->store()->get('profitability:v4:account_version:'.$acc2->id, 0);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000041' => Http::response([
                'id' => 4500000041,
                'order_id' => 2000019621714772,
                'sender_id' => 666666661,
                'status' => 'delivered',
                'last_updated' => Carbon::now()->toIso8601String(),
            ], 200),
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc1->id,
            'order_ids' => ['2000019621714772'],
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $res['status']);
        $this->assertSame([$acc1->id], $res['cache_invalidated_account_ids']);

        $acc1VersionAfter = (int) $cacheSvc->store()->get('profitability:v4:account_version:'.$acc1->id, 0);
        $acc2VersionAfter = (int) $cacheSvc->store()->get('profitability:v4:account_version:'.$acc2->id, 0);
        $this->assertGreaterThan($acc1VersionBefore, $acc1VersionAfter);
        $this->assertSame($acc2VersionBefore, $acc2VersionAfter, 'No debe incrementar la versión de caché de cuentas no afectadas');

        // Dashboard refleja la orden entregada tras la invalidación acotada, SIN volverla elegible oficial automáticamente
        $afterSummary = $prof->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $acc1->id,
            'channel' => 'syscom',
        ], $admin);
        $afterRow = collect($afterSummary['orders']->items())->firstWhere('order_id', '2000019621714772');
        $this->assertSame('delivered', $afterRow['shipping_status'] ?? null);
        $this->assertSame('delivered', $order1->fresh()->shipping_status);
        $this->assertNotSame('platform_reconciled', $afterRow['reconciliation_status'] ?? null);
        $this->assertFalse((bool) config('profitability.official_settlements_enabled', false));

        // Exclusión mutua: si el lock de cuenta está tomado en el lockStore seguro, rechaza sin hacer HTTP
        $lockStore = $service->lockStore()->getStore();
        $lock = $lockStore->lock(MeliHistoricalShipmentReconciliationService::ACCOUNT_LOCK_PREFIX.$acc1->id, 60);
        $this->assertTrue($lock->get());
        try {
            $lockedRes = $service->reconcile([
                'account_id' => $acc1->id,
                'order_ids' => ['2000019621714772'],
                'delay_ms' => 0,
            ]);
            $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_LOCKED, $lockedRes['status']);
            $this->assertSame(0, $lockedRes['http_requests']);
        } finally {
            $lock->release();
        }
    }

    public function test_p0_01_expired_token_in_real_mode_halts_with_zero_oauth_refresh_and_zero_credential_writes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaTokenExpirado', '888888881', Carbon::now()->subMinutes(15));
        $originalToken = $acc->access_token;
        $order = $this->createOrder($acc, '2000019900000201', 4500000201, 'shipped');

        Http::fake([
            'https://api.mercadolibre.com/oauth/token' => Http::response(['access_token' => 'MUST_NOT_REFRESH'], 200),
            'https://api.mercadolibre.com/shipments/*' => Http::response(['id' => 4500000201, 'status' => 'delivered'], 200),
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019900000201'],
            'delay_ms' => 0,
            'dry_run' => false,
        ]);

        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_AUTH_ERROR, $res['status']);
        $this->assertSame('expired_access_token', $res['halt_reason']);
        $this->assertSame(0, $res['http_requests']);
        $this->assertSame(0, $res['orders_updated']);
        Http::assertNothingSent();
        $this->assertSame($originalToken, $acc->fresh()->access_token);
        $this->assertSame('shipped', $order->fresh()->shipping_status);
    }

    public function test_p0_03_json_exception_preserves_shipping_raw_and_partial_response_preserves_nested_metadata(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaRawPreserve', '888888882');

        // 1) Respuesta parcial con metadatos históricos anidados -> debe preservarlos intactos
        $nestedOrder = $this->createOrder($acc, '2000019900000202', 4500000202, 'shipped', 'in_transit', [
            'id' => 4500000202,
            'status' => 'shipped',
            'last_updated' => '2026-11-10T10:00:00.000-04:00',
            'seller_shipping_cost' => 112.50,
            'shipping_option' => [
                'id' => 999111,
                'name' => 'Estándar',
                'list_cost' => 112.50,
                'cost' => 0.0,
            ],
            'cost_components' => [
                'special_discount' => 25.00,
                'loyal_discount' => 10.00,
            ],
            'status_history' => [
                'date_ready_to_ship' => '2026-11-09T09:00:00.000-04:00',
                'date_shipped' => '2026-11-10T10:00:00.000-04:00',
            ],
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000202' => Http::response([
                'id' => 4500000202,
                'order_id' => 2000019900000202,
                'sender_id' => 888888882,
                'status' => 'delivered',
                'substatus' => null,
                'last_updated' => '2026-11-15T12:00:00.000-04:00',
                'shipping_option' => [
                    'name' => 'Estándar',
                ],
                'cost_components' => [
                    'special_discount' => null,
                ],
                'status_history' => [
                    'date_delivered' => '2026-11-15T12:00:00.000-04:00',
                ],
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000203' => Http::response([
                'id' => 4500000203,
                'order_id' => 2000019900000203,
                'sender_id' => 888888882,
                'status' => 'delivered',
                'last_updated' => '2026-11-15T12:00:00.000-04:00',
            ], 200),
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $resNested = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019900000202'],
            'delay_ms' => 0,
        ]);

        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_COMPLETED, $resNested['status']);
        $nestedOrder->refresh();
        $this->assertSame('delivered', $nestedOrder->shipping_status);
        $this->assertSame(112.50, (float) data_get($nestedOrder->shipping_raw, 'seller_shipping_cost'));
        $this->assertSame(999111, data_get($nestedOrder->shipping_raw, 'shipping_option.id'));
        $this->assertSame(112.50, (float) data_get($nestedOrder->shipping_raw, 'shipping_option.list_cost'));
        $this->assertSame(25.00, (float) data_get($nestedOrder->shipping_raw, 'cost_components.special_discount'));
        $this->assertSame(10.00, (float) data_get($nestedOrder->shipping_raw, 'cost_components.loyal_discount'));
        $this->assertSame('2026-11-09T09:00:00.000-04:00', data_get($nestedOrder->shipping_raw, 'status_history.date_ready_to_ship'));
        $this->assertSame('2026-11-15T12:00:00.000-04:00', data_get($nestedOrder->shipping_raw, 'status_history.date_delivered'));

        // 2) JsonException al serializar shipping_raw -> aborta actualización y conserva shipping_raw original intacto
        $jsonFailOrder = $this->createOrder($acc, '2000019900000203', 4500000203, 'shipped');
        $originalRaw = $jsonFailOrder->shipping_raw;

        $failingEncoderService = new class(
            app(\App\Services\MercadoLibre\MeliAccountApiClient::class),
            app(\App\Services\MeliOrderRemoteFreshnessGuard::class),
            app(ProfitabilityService::class),
            app(ProfitabilityCacheService::class),
        ) extends MeliHistoricalShipmentReconciliationService {
            protected function encodeShippingRaw(array $payload): string
            {
                throw new \JsonException('Simulated UTF-8 serialization failure');
            }
        };

        $resJson = $failingEncoderService->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019900000203'],
            'delay_ms' => 0,
        ]);

        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_PARTIAL, $resJson['status']);
        $this->assertSame(0, $resJson['orders_updated']);
        $this->assertSame(1, $resJson['orders_skipped_serialization_error']);
        $jsonFailOrder->refresh();
        $this->assertSame('shipped', $jsonFailOrder->shipping_status);
        $this->assertSame($originalRaw, $jsonFailOrder->shipping_raw, 'shipping_raw jamás debe reemplazarse por NULL ante JsonException');
    }

    public function test_p0_04_only_target_status_delivered_skips_non_delivered_remote_statuses(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaTarget', '888888883');

        $oDelivered = $this->createOrder($acc, '2000019900000301', 4500000301, 'shipped');
        $oCancelled = $this->createOrder($acc, '2000019900000302', 4500000302, 'shipped');
        $oNotDelivered = $this->createOrder($acc, '2000019900000303', 4500000303, 'ready_to_ship');

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000301' => Http::response([
                'id' => 4500000301, 'order_id' => 2000019900000301, 'sender_id' => 888888883,
                'status' => 'delivered', 'last_updated' => '2026-11-18T12:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000302' => Http::response([
                'id' => 4500000302, 'order_id' => 2000019900000302, 'sender_id' => 888888883,
                'status' => 'cancelled', 'last_updated' => '2026-11-18T12:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000303' => Http::response([
                'id' => 4500000303, 'order_id' => 2000019900000303, 'sender_id' => 888888883,
                'status' => 'not_delivered', 'last_updated' => '2026-11-18T12:00:00.000-04:00',
            ], 200),
        ]);

        $exitCode = Artisan::call('meli:reconcile-historical-shipments', [
            '--account' => (string) $acc->id,
            '--order-ids' => '2000019900000301,2000019900000302,2000019900000303',
            '--only-target-status' => 'delivered',
            '--delay-ms' => '0',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame(1, $payload['orders_updated']);
        $this->assertSame(2, $payload['orders_skipped_target_status_mismatch']);

        $this->assertSame('delivered', $oDelivered->fresh()->shipping_status);
        $this->assertSame('shipped', $oCancelled->fresh()->shipping_status);
        $this->assertSame('ready_to_ship', $oNotDelivered->fresh()->shipping_status);
    }

    public function test_p1_01_cumulative_order_ids_and_date_range_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaCumulativa', '888888884');

        // Orden dentro de noviembre 2026
        $inRange = $this->createOrder($acc, '2000019900000401', 4500000401, 'shipped', null, null, [
            'created_at' => Carbon::parse('2026-11-15 18:00:00', 'UTC'),
        ]);
        // Orden de octubre 2026 (fuera de --from=2026-11-01 --to=2026-11-30 aunque se pase en --order-ids)
        $outOfRange = $this->createOrder($acc, '2000019900000402', 4500000402, 'shipped', null, null, [
            'created_at' => Carbon::parse('2026-10-25 18:00:00', 'UTC'),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000401' => Http::response([
                'id' => 4500000401, 'order_id' => 2000019900000401, 'sender_id' => 888888884,
                'status' => 'delivered', 'last_updated' => '2026-11-20T12:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000402' => Http::response([
                'id' => 4500000402, 'order_id' => 2000019900000402, 'sender_id' => 888888884,
                'status' => 'delivered', 'last_updated' => '2026-11-20T12:00:00.000-04:00',
            ], 200),
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc->id,
            'channel' => 'syscom',
            'from' => '2026-11-01',
            'to' => '2026-11-30',
            'order_ids' => ['2000019900000401', '2000019900000402'],
            'delay_ms' => 0,
        ]);

        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_PARTIAL, $res['status']);
        $this->assertSame(1, $res['http_requests']);
        $this->assertSame(1, $res['orders_updated']);
        $this->assertSame(['2000019900000402'], $res['orders_missing_or_out_of_scope']);
        $this->assertSame('delivered', $inRange->fresh()->shipping_status);
        $this->assertSame('shipped', $outOfRange->fresh()->shipping_status);
    }

    public function test_p1_02_bounded_selection_with_two_thousand_orders_stops_early_without_n_plus_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaVolumen', '888888885');

        // Insertar 2,000 órdenes sintéticas directamente en bloques para simular volumen real
        $nowUtc = Carbon::parse('2026-11-15 18:00:00', 'UTC')->toDateTimeString();
        $rows = [];
        for ($i = 1; $i <= 2000; $i++) {
            $orderId = (string) (2000095000000000 + $i);
            $shipId = 4595000000 + $i;
            $rows[] = [
                'meli_account_id' => $acc->id,
                'order_id' => $orderId,
                'status' => 'paid',
                'shipping_id' => $shipId,
                'shipping_status' => 'shipped',
                'shipping_mode' => 'me2',
                'shipping_logistic_type' => 'xd_drop_off',
                'shipping_raw' => json_encode(['id' => $shipId, 'status' => 'shipped', 'last_updated' => '2026-11-15T10:00:00.000-04:00']),
                'syscom_order_folio' => 'SYS-BULK-'.$i,
                'raw' => json_encode(['id' => $orderId, 'status' => 'paid', 'total_amount' => 1000]),
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ];
            if (count($rows) === 250) {
                DB::table('meli_orders')->insert($rows);
                $rows = [];
            }
        }

        Http::fake(static function ($request) {
            preg_match('#/shipments/(\d+)$#', $request->url(), $m);
            $sid = (int) ($m[1] ?? 0);

            return Http::response([
                'id' => $sid,
                'sender_id' => 888888885,
                'status' => 'delivered',
                'last_updated' => '2026-11-20T12:00:00.000-04:00',
            ], 200);
        });

        $selectQueries = 0;
        DB::listen(static function ($query) use (&$selectQueries): void {
            if (str_starts_with(ltrim(strtolower($query->sql)), 'select')) {
                $selectQueries++;
            }
        });

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc->id,
            'channel' => 'syscom',
            'from' => '2026-11-01',
            'to' => '2026-11-30',
            'max' => 5,
            'max_http' => 5,
            'delay_ms' => 0,
            'dry_run' => true,
        ]);

        // Corte temprano: solo 5 envíos consultados, marcado como partial por has_more_candidates y sin N+1
        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_PARTIAL, $res['status']);
        $this->assertTrue($res['has_more_candidates']);
        $this->assertSame(5, $res['shipments_deduplicated']);
        $this->assertSame(5, $res['http_requests']);
        $this->assertSame(5, $res['orders_would_update']);
        $this->assertLessThan(20, $selectQueries, 'La selección acotada sobre 2,000 órdenes no debe hacer N+1 ni escanear toda la tabla');
    }

    public function test_p1_03_partial_execution_invalidates_cache_after_exception_on_subsequent_shipment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaPartialCache', '888888886');

        $o1 = $this->createOrder($acc, '2000019900000501', 4500000501, 'shipped');
        $o2 = $this->createOrder($acc, '2000019900000502', 4500000502, 'shipped');

        /** @var ProfitabilityCacheService $cacheSvc */
        $cacheSvc = app(ProfitabilityCacheService::class);
        $versionBefore = (int) $cacheSvc->store()->get('profitability:v4:account_version:'.$acc->id, 0);

        // Primer envío 200 OK (se confirma en BD); segundo envío lanza excepción de red/HTTP
        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000501' => Http::response([
                'id' => 4500000501,
                'order_id' => 2000019900000501,
                'sender_id' => 888888886,
                'status' => 'delivered',
                'last_updated' => '2026-11-20T12:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000502' => static function () {
                throw new \RuntimeException('Simulated transient network crash');
            },
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc->id,
            'order_ids' => ['2000019900000501', '2000019900000502'],
            'delay_ms' => 0,
        ]);

        $this->assertTrue($res['halted']);
        $this->assertTrue($res['partial']);
        $this->assertSame('unexpected_http_exception', $res['halt_reason']);
        $this->assertSame(1, $res['orders_updated']);
        $this->assertSame([$acc->id], $res['cache_invalidated_account_ids']);

        $versionAfter = (int) $cacheSvc->store()->get('profitability:v4:account_version:'.$acc->id, 0);
        $this->assertGreaterThan($versionBefore, $versionAfter, 'La caché de la cuenta ya actualizada debe invalidarse incluso tras excepción posterior');
        $this->assertSame('delivered', $o1->fresh()->shipping_status);
        $this->assertSame('shipped', $o2->fresh()->shipping_status);
    }

    public function test_channel_date_range_max_and_max_http_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaFilters', '777777777');

        // 2 órdenes Syscom en rango 2026-11-10..2026-11-12 y 1 fuera de rango (2026-10-01)
        $s1 = $this->createOrder($acc, '2000019900000101', 4500000101, 'shipped', null, null, [
            'created_at' => Carbon::parse('2026-11-10 18:00:00', 'UTC'),
        ]);
        $s2 = $this->createOrder($acc, '2000019900000102', 4500000102, 'shipped', null, null, [
            'created_at' => Carbon::parse('2026-11-11 18:00:00', 'UTC'),
        ]);
        $sOld = $this->createOrder($acc, '2000019900000103', 4500000103, 'shipped', null, null, [
            'created_at' => Carbon::parse('2026-10-01 18:00:00', 'UTC'),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000101' => Http::response([
                'id' => 4500000101,
                'order_id' => 2000019900000101,
                'sender_id' => 777777777,
                'status' => 'delivered',
                'last_updated' => '2026-11-15T12:00:00.000-04:00',
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000102' => Http::response([
                'id' => 4500000102,
                'order_id' => 2000019900000102,
                'sender_id' => 777777777,
                'status' => 'delivered',
                'last_updated' => '2026-11-15T12:00:00.000-04:00',
            ], 200),
        ]);

        $service = app(MeliHistoricalShipmentReconciliationService::class);
        $res = $service->reconcile([
            'account_id' => $acc->id,
            'channel' => 'syscom',
            'from' => '2026-11-10',
            'to' => '2026-11-12',
            'max' => 10,
            'max_http' => 1,
            'delay_ms' => 0,
        ]);

        $this->assertSame(MeliHistoricalShipmentReconciliationService::STATUS_BUDGET_REACHED, $res['status']);
        $this->assertSame(2, $res['orders_selected'], 'Debe excluir orden fuera de rango --from/--to');
        $this->assertSame(1, $res['http_requests'], 'Debe respetar --max-http=1');
        $this->assertSame(1, $res['orders_updated']);
        $this->assertSame('delivered', $s1->fresh()->shipping_status);
        $this->assertSame('shipped', $s2->fresh()->shipping_status);
        $this->assertSame('shipped', $sOld->fresh()->shipping_status);
    }
}
