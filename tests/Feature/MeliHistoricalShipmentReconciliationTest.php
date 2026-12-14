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
        $admin = User::factory()->create(['role' => 'admin']);
        // Token ya expirado: en --dry-run JAMÁS debe intentar renovar OAuth
        $acc = $this->createAccount($admin, 'CuentaDryRun', '222222222', Carbon::now()->subHour());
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

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $sql = ltrim(strtolower($query->sql));
            if (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete')) {
                // Ignorar únicamente locks en tabla cache si el driver fuera database
                if (! str_contains($sql, 'cache')) {
                    $queries[] = $query->sql;
                }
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
        $this->assertSame(1, $payload['orders_would_update']);
        $this->assertSame(0, $payload['orders_updated']);
        $this->assertSame([], $payload['cache_invalidated_account_ids']);
        $this->assertSame([], $queries, 'dry-run no debe realizar ninguna escritura en BD');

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

        $this->assertSame(0, $exitCode);
        $payload = json_decode(Artisan::output(), true);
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

        // Exclusión mutua: si el lock de cuenta está tomado, rechaza sin hacer HTTP
        $lock = Cache::lock(MeliHistoricalShipmentReconciliationService::ACCOUNT_LOCK_PREFIX.$acc1->id, 60);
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
