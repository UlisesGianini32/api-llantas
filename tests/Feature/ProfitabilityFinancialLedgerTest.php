<?php

namespace Tests\Feature;

use App\Models\FinancialReconciliationLink;
use App\Models\FinancialSourceEvent;
use App\Models\FinancialSyncRun;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliClaim;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\Profitability\MeliBillingNormalizer;
use App\Services\Profitability\MeliFinancialEventSyncService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ProfitabilityFinancialLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function createAccount(string $nickname = 'CuentaTestA', ?Carbon $expiresAt = null): MeliAccount
    {
        $user = User::factory()->create();

        return MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => (string) random_int(100000000, 999999999),
            'nickname' => $nickname,
            'site_id' => 'MLM',
            'access_token' => 'TEST_TOKEN_'.uniqid(),
            'refresh_token' => 'TEST_REFRESH_'.uniqid(),
            'expires_at' => $expiresAt ?? now()->addHours(4),
            'is_default' => true,
        ]);
    }

    private function createTireOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        string $status = 'paid',
        ?string $shippingId = null,
        ?Carbon $createdAt = null,
        array $rawOverrides = [],
    ): MeliOrder {
        $sku = 'LL-LEDGER-'.$orderId;
        Llanta::query()->create([
            'sku' => $sku,
            'marca' => 'TESTBRAND',
            'descripcion' => 'Llanta prueba '.$orderId,
            'medida' => '205/55R16',
            'costo' => 900.00,
            'precio_venta' => 1500.00,
            'stock' => 10,
        ]);

        $dt = $createdAt ?? now();
        $raw = array_replace_recursive([
            'id' => (int) $orderId,
            'status' => $status,
            'currency_id' => 'MXN',
            'total_amount' => $grossSale,
            'date_created' => $dt->toIso8601String(),
            'order_items' => [
                [
                    'item' => ['id' => 'MLM'.$orderId, 'title' => 'Llanta Prueba '.$orderId, 'seller_sku' => $sku],
                    'quantity' => 1,
                    'unit_price' => $grossSale,
                    'sale_fee' => round($grossSale * 0.15, 2),
                ],
            ],
            'shipping' => $shippingId ? ['id' => $shippingId] : [],
        ], $rawOverrides);

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => $status,
            'shipping_id' => $shippingId,
            'shipping_status' => $status === 'cancelled' ? 'cancelled' : 'delivered',
            'raw' => $raw,
            'created_at' => $dt,
            'updated_at' => $dt,
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => $sku,
            'title' => 'Llanta Prueba '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        return $order;
    }

    public function test_case_a_anonymized_open_claim_without_return_stays_disputed_and_never_zero_loss(): void
    {
        $account = $this->createAccount('CuentaCasoA');
        $order = $this->createTireOrder(
            account: $account,
            orderId: '9100000001',
            grossSale: 8500.00,
            status: 'paid',
            shippingId: '4100000001',
            rawOverrides: ['mediations' => [['id' => '5100000001']]],
        );

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response(['results' => []], 200),
            'https://api.mercadolibre.com/shipments/4100000001/costs*' => Http::response([
                'currency_id' => 'MXN',
                'senders' => [['cost' => 320.50]],
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000001' => Http::response([
                'id' => 5100000001,
                'status' => 'opened',
                'stage' => 'dispute',
                'type' => 'mediations',
                'quantity' => 4,
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000001/charges/return-cost' => Http::response([
                'amount' => 0,
                'currency_id' => 'MXN',
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v2/claims/5100000001/returns' => Http::response([
                'message' => 'Return not found',
            ], 404),
        ]);

        $sync = app(MeliFinancialEventSyncService::class);
        $res = $sync->sync(['account' => $account->id, 'order_id' => '9100000001', 'delay_ms' => 0]);

        $this->assertSame('completed', $res['status']);
        $this->assertSame(1, $res['orders_processed']);

        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame('disputed', $rec->reconciliation_status);
        $this->assertSame('claim_open', $rec->return_status);
        $this->assertSame(32050, $rec->shipping_outbound_cents);
        $this->assertSame(0, $rec->shipping_return_informed_cents);
        $this->assertNull($rec->shipping_return_reconciled_cents);
        $this->assertTrue((bool) ($rec->summary_meta['return_cost_zero_is_informative_only'] ?? false));

        $calc = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $this->assertNull($calc['net_profit']);
        $this->assertNull($calc['operating_profit_estimated']);
        $this->assertTrue($calc['is_pending_reconciliation']);
        $this->assertSame('claim_open', $calc['return_status']);
        $this->assertSame('disputed', $calc['reconciliation_status']);
    }

    public function test_case_b_anonymized_label_generated_links_shipment_cost_to_cxd_and_does_not_mark_received(): void
    {
        $account = $this->createAccount('CuentaCasoB');
        $order = $this->createTireOrder(
            account: $account,
            orderId: '9100000002',
            grossSale: 2400.00,
            status: 'paid',
            shippingId: '4100000002',
            rawOverrides: ['mediations' => [['id' => '5100000002']]],
        );

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [
                    [
                        'order_id' => '9100000002',
                        'shipping_info' => ['shipping_id' => '4100000002'],
                        'charge_info' => [
                            [
                                'detail_id' => 'D-B-1',
                                'detail_type' => 'CHARGE',
                                'detail_sub_type' => 'CV',
                                'detail_amount' => 360.00,
                                'creation_date_time' => now()->toIso8601String(),
                                'currency_id' => 'MXN',
                            ],
                            [
                                'detail_id' => 'D-B-2',
                                'detail_type' => 'CHARGE',
                                'detail_sub_type' => 'CXD',
                                'detail_amount' => 145.00,
                                'creation_date_time' => now()->toIso8601String(),
                                'currency_id' => 'MXN',
                            ],
                        ],
                        'payment_info' => [
                            'payment_id' => 'PAY-B-1',
                            'tax_details' => [
                                ['concept' => 'IVA', 'original_amount' => 192.00, 'refunded_amount' => 0],
                                ['concept' => 'ISR', 'original_amount' => 24.00, 'refunded_amount' => 0],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api.mercadolibre.com/shipments/4100000002/costs*' => Http::response([
                'currency_id' => 'MXN',
                'senders' => [['cost' => 145.00]],
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000002' => Http::response([
                'id' => 5100000002,
                'status' => 'opened',
                'stage' => 'claim',
                'type' => 'mediations',
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000002/charges/return-cost' => Http::response([
                'amount' => 0,
                'currency_id' => 'MXN',
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v2/claims/5100000002/returns' => Http::response([
                'id' => 8800001,
                'status' => 'label_generated',
                'status_money' => 'retained',
                'shipments' => [['shipment_id' => '4199000002', 'status' => 'ready_to_ship']],
                'orders' => [['order_id' => '9100000002', 'return_quantity' => 1]],
            ], 200),
        ]);

        $sync = app(MeliFinancialEventSyncService::class);
        $res = $sync->sync(['account' => $account->id, 'order_id' => '9100000002', 'delay_ms' => 0]);

        $this->assertSame(1, $res['links_created']);
        $this->assertSame(1, FinancialReconciliationLink::query()->where('meli_order_id', $order->id)->count());

        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame('label_generated', $rec->return_status);
        $this->assertSame('retained', $rec->money_status);
        $this->assertSame('return_pending_physical', $rec->reconciliation_status);
        $this->assertSame(36000, $rec->commission_original_cents);
        $this->assertSame(0, $rec->commission_bonus_cents);
        $this->assertSame(36000, $rec->commission_net_cents);
        // Anti-doble-conteo: 145.00 de CXD, NO 290.00 (CXD + shipment_costs)
        $this->assertSame(14500, $rec->shipping_outbound_cents);
        $this->assertSame(19200, $rec->tax_iva_original_cents);
        $this->assertSame(2400, $rec->tax_isr_original_cents);
        $this->assertFalse((bool) ($rec->summary_meta['physical_receipt_confirmed'] ?? true));

        $calc = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $this->assertSame(145.00, $calc['shipping_fee']);
        $this->assertSame('confirmed_billing', $calc['shipping_cost_status']);
        $this->assertNull($calc['net_profit']);
    }

    public function test_case_c_anonymized_cross_month_bonuses_full_tax_refund_still_pending_physical(): void
    {
        $account = $this->createAccount('CuentaCasoC');
        $octDate = Carbon::parse('2026-10-25 14:00:00');
        $order = $this->createTireOrder(
            account: $account,
            orderId: '9100000003',
            grossSale: 3000.00,
            status: 'cancelled',
            shippingId: '4100000003',
            createdAt: $octDate,
            rawOverrides: ['mediations' => [['id' => '5100000003']]],
        );

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [
                    [
                        'order_id' => '9100000003',
                        'charge_info' => [
                            ['detail_id' => 'D-C-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 450.00, 'creation_date_time' => '2026-10-25T14:05:00Z'],
                            ['detail_id' => 'D-C-2', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CXD', 'detail_amount' => 160.00, 'creation_date_time' => '2026-10-25T14:05:00Z'],
                            // BONUS en ML viene con monto positivo en el mes siguiente (2026-11)
                            ['detail_id' => 'D-C-3', 'detail_type' => 'BONUS', 'detail_sub_type' => 'BV', 'detail_amount' => 450.00, 'creation_date_time' => '2026-11-04T10:00:00Z'],
                            ['detail_id' => 'D-C-4', 'detail_type' => 'BONUS', 'detail_sub_type' => 'BXD', 'detail_amount' => 160.00, 'creation_date_time' => '2026-11-04T10:00:00Z'],
                        ],
                        'payment_info' => [
                            'payment_id' => 'PAY-C-1',
                            'date_approved' => '2026-10-25T14:01:00Z',
                            'tax_details' => [
                                ['concept' => 'IVA', 'original_amount' => 240.00, 'refunded_amount' => 240.00, 'date_last_updated' => '2026-11-04T10:05:00Z'],
                                ['concept' => 'ISR', 'original_amount' => 30.00, 'refunded_amount' => 30.00, 'date_last_updated' => '2026-11-04T10:05:00Z'],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://api.mercadolibre.com/shipments/4100000003/costs*' => Http::response([
                'senders' => [['cost' => 160.00]],
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000003' => Http::response([
                'id' => 5100000003,
                'status' => 'closed',
                'stage' => 'claim',
                'type' => 'mediations',
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000003/charges/return-cost' => Http::response([
                'amount' => 0,
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v2/claims/5100000003/returns' => Http::response([
                'id' => 8800003,
                'status' => 'shipped',
                'status_money' => 'refunded',
                'shipments' => [['shipment_id' => '4199000003', 'status' => 'shipped']],
            ], 200),
        ]);

        app(MeliFinancialEventSyncService::class)->sync(['account' => $account->id, 'order_id' => '9100000003', 'delay_ms' => 0]);

        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame(45000, $rec->commission_original_cents);
        $this->assertSame(45000, $rec->commission_bonus_cents);
        $this->assertSame(0, $rec->commission_net_cents);
        $this->assertSame(16000, $rec->shipping_outbound_cents);
        $this->assertSame(16000, $rec->shipping_bonus_cents);
        $this->assertSame(24000, $rec->tax_iva_original_cents);
        $this->assertSame(24000, $rec->tax_iva_refunded_cents);
        $this->assertSame(3000, $rec->tax_isr_original_cents);
        $this->assertSame(3000, $rec->tax_isr_refunded_cents);
        $this->assertTrue($rec->has_cross_month_adjustments);
        $this->assertSame('refunded_pending_physical', $rec->return_status);
        $this->assertSame('return_pending_physical', $rec->reconciliation_status);
        $this->assertTrue((bool) ($rec->summary_meta['platform_net_charges_zero'] ?? false));
        $this->assertTrue((bool) ($rec->summary_meta['platform_net_taxes_zero'] ?? false));
        // Jamás concluir pérdida total $0 de empresa porque la recepción física es desconocida
        $calc = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $this->assertNull($calc['net_profit']);
        $this->assertTrue($calc['is_pending_reconciliation']);
    }

    public function test_incremental_tax_refund_revisions_without_tax_id_and_idempotency(): void
    {
        $account = $this->createAccount('CuentaTaxRev');
        $order = $this->createTireOrder($account, '9100000004', 2000.00);

        $sync = app(MeliFinancialEventSyncService::class);

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::sequence()
                ->push([
                    'results' => [[
                        'order_id' => '9100000004',
                        'payment_info' => [
                            'payment_id' => 'PAY-REV-1',
                            'tax_details' => [
                                ['concept' => 'IVA', 'original_amount' => 100.00, 'refunded_amount' => 40.00],
                            ],
                        ],
                    ]],
                ], 200)
                ->push([
                    'results' => [[
                        'order_id' => '9100000004',
                        'payment_info' => [
                            'payment_id' => 'PAY-REV-1',
                            'tax_details' => [
                                ['concept' => 'IVA', 'original_amount' => 100.00, 'refunded_amount' => 40.00],
                            ],
                        ],
                    ]],
                ], 200)
                ->push([
                    'results' => [[
                        'order_id' => '9100000004',
                        'payment_info' => [
                            'payment_id' => 'PAY-REV-1',
                            'tax_details' => [
                                ['concept' => 'IVA', 'original_amount' => 100.00, 'refunded_amount' => 100.00],
                            ],
                        ],
                    ]],
                ], 200),
        ]);

        // 1) Primera corrida: retención original 100.00, reembolso parcial 40.00 (sin tax_id)
        $r1 = $sync->sync(['account' => $account->id, 'order_id' => '9100000004', 'delay_ms' => 0]);
        $this->assertSame(2, $r1['events_created']);

        // 2) Segunda corrida idéntica: 100% idempotente
        $r2 = $sync->sync(['account' => $account->id, 'order_id' => '9100000004', 'delay_ms' => 0]);
        $this->assertSame(0, $r2['events_created']);
        $this->assertSame(1, $r2['events_skipped_idempotent']); // orig skipped; refund delta=0

        // 3) Tercera corrida: reembolso sube a 100.00 -> crea revisión 2 por delta +60.00
        $r3 = $sync->sync(['account' => $account->id, 'order_id' => '9100000004', 'delay_ms' => 0]);
        $this->assertSame(1, $r3['events_created']);

        $refundEvents = FinancialSourceEvent::query()
            ->where('meli_order_id', $order->id)
            ->where('movement_type', 'TAX_REFUND')
            ->orderBy('revision_number')
            ->get();

        $this->assertCount(2, $refundEvents);
        $this->assertSame(4000, $refundEvents[0]->amount_cents);
        $this->assertSame(1, $refundEvents[0]->revision_number);
        $this->assertSame(6000, $refundEvents[1]->amount_cents);
        $this->assertSame(2, $refundEvents[1]->revision_number);

        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame(10000, $rec->tax_iva_original_cents);
        $this->assertSame(10000, $rec->tax_iva_refunded_cents);
    }

    public function test_multiple_same_type_events_unknown_charge_code_and_no_discount_double_deduction(): void
    {
        $account = $this->createAccount('CuentaUnknown');
        $order = $this->createTireOrder($account, '9100000005', 2500.00);

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [[
                    'order_id' => '9100000005',
                    'discount_info' => ['discount_amount' => 50.00],
                    'charge_info' => [
                        ['detail_id' => 'CV-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 200.00],
                        ['detail_id' => 'CV-2', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 100.00],
                        ['detail_id' => 'UNK-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'FUTURO_X', 'detail_amount' => 75.25],
                    ],
                ]],
            ], 200),
        ]);

        app(MeliFinancialEventSyncService::class)->sync(['account' => $account->id, 'order_id' => '9100000005', 'delay_ms' => 0]);

        $events = FinancialSourceEvent::query()->where('meli_order_id', $order->id)->get();
        $this->assertCount(3, $events);

        $unknown = $events->firstWhere('movement_subtype', 'FUTURO_X');
        $this->assertNotNull($unknown);
        $this->assertSame('unclassified', $unknown->event_category);
        $this->assertSame('unclassified', $unknown->reconciliation_status);

        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        // Dos CV (200 + 100 = 300.00), sin descontar discount_amount dos veces
        $this->assertSame(30000, $rec->commission_original_cents);
        $this->assertSame(1, $rec->unclassified_events_count);
        $this->assertSame('unclassified_events', $rec->reconciliation_status);

        $calc = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $this->assertNull($calc['net_profit']);
        $this->assertTrue($calc['is_pending_reconciliation']);
    }

    public function test_http_206_429_401_403_500_preserve_historical_events_and_halt_on_429(): void
    {
        $account = $this->createAccount('CuentaHttp');
        $order1 = $this->createTireOrder($account, '9100000010', 1800.00, 'paid', '4100000010');
        $order2 = $this->createTireOrder($account, '9100000011', 1800.00, 'paid', '4100000011');

        $sync = app(MeliFinancialEventSyncService::class);

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::sequence()
                ->push([
                    'results' => [[
                        'order_id' => '9100000010',
                        'charge_info' => [
                            ['detail_id' => 'HIST-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 270.00],
                        ],
                    ]],
                ], 200)
                ->push(['results' => []], 206)
                ->push(['message' => 'Too Many Requests'], 429)
                ->push(['message' => 'Forbidden'], 403),
            'https://api.mercadolibre.com/shipments/4100000010/costs*' => Http::sequence()
                ->push(['senders' => [['cost' => 110.00]]], 200)
                ->push(['message' => 'Internal error'], 500),
            'https://api.mercadolibre.com/shipments/4100000011/costs*' => Http::response(['message' => 'Forbidden'], 403),
        ]);

        // 1) Crear eventos históricos en order1
        $sync->sync(['account' => $account->id, 'order_id' => '9100000010', 'delay_ms' => 0]);
        $this->assertSame(2, FinancialSourceEvent::query()->where('meli_order_id', $order1->id)->count());

        // 2) HTTP 206 en Billing + HTTP 500 en shipments/costs: marca incompleto pero NO borra eventos históricos
        $res206 = $sync->sync(['account' => $account->id, 'order_id' => '9100000010', 'delay_ms' => 0]);
        $this->assertSame(1, $res206['http_206_count']);
        $this->assertSame(2, FinancialSourceEvent::query()->where('meli_order_id', $order1->id)->count());
        $rec1 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order1->id)->firstOrFail();
        $this->assertTrue($rec1->has_incomplete_source_data);
        $this->assertSame('partial', $rec1->reconciliation_status);

        // 3) HTTP 429 detiene corrida de inmediato sin procesar la segunda orden
        $res429 = $sync->sync(['account' => $account->id, 'max' => 5, 'delay_ms' => 0]);
        $this->assertSame('rate_limited', $res429['status']);
        $this->assertSame(1, $res429['http_429_count']);
        $this->assertSame(1, $res429['http_requests_count']);

        // 4) HTTP 403 pausa la cuenta de forma segura
        $res403 = $sync->sync(['account' => $account->id, 'order_id' => '9100000011', 'delay_ms' => 0]);
        $this->assertSame('completed_with_errors', $res403['status']);
        $this->assertGreaterThanOrEqual(1, $res403['errors_count']);
    }

    public function test_synthetic_positive_return_cost_and_in_transit_return_state(): void
    {
        // Escenario SINTÉTICO: return-cost positivo (no observado en piloto real donde fue 0)
        $account = $this->createAccount('CuentaSintetica');
        $order = $this->createTireOrder(
            account: $account,
            orderId: '9100000020',
            grossSale: 1900.00,
            status: 'paid',
            shippingId: '4100000020',
            rawOverrides: ['mediations' => [['id' => '5100000020']]],
        );

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response(['results' => []], 200),
            'https://api.mercadolibre.com/shipments/4100000020/costs*' => Http::response(['senders' => [['cost' => 130.00]]], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000020' => Http::response([
                'id' => 5100000020,
                'status' => 'opened',
                'stage' => 'claim',
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v1/claims/5100000020/charges/return-cost' => Http::response([
                'amount' => 185.50,
                'currency_id' => 'MXN',
            ], 200),
            'https://api.mercadolibre.com/post-purchase/v2/claims/5100000020/returns' => Http::response([
                'id' => 8800020,
                'status' => 'shipped',
                'status_money' => 'retained',
                'shipments' => [['shipment_id' => '4199000020', 'status' => 'in_transit']],
            ], 200),
        ]);

        app(MeliFinancialEventSyncService::class)->sync(['account' => $account->id, 'order_id' => '9100000020', 'delay_ms' => 0]);

        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame(18550, $rec->shipping_return_informed_cents);
        $this->assertNull($rec->shipping_return_reconciled_cents);
        $this->assertSame('in_transit', $rec->return_status);
        $this->assertSame('return_pending_physical', $rec->reconciliation_status);
    }

    public function test_shared_pack_shipping_proration_and_account_isolation_with_readonly_dashboard_and_csv(): void
    {
        $acc1 = $this->createAccount('CuentaPack1');
        $acc2 = $this->createAccount('CuentaPack2');

        $o1 = $this->createTireOrder($acc1, '9100000031', 1500.00, 'paid', '4100000030');
        $o2 = $this->createTireOrder($acc1, '9100000032', 1500.00, 'paid', '4100000030');
        $o3 = $this->createTireOrder($acc2, '9100000033', 2000.00, 'paid', '4100000033');

        // Reconciliación informativa compartida en o1 y o2 ($200 total -> $100 c/u)
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc1->id,
            'meli_order_id' => $o1->id,
            'order_id' => $o1->order_id,
            'reconciliation_status' => 'platform_reconciled',
            'return_status' => 'none',
            'commission_original_cents' => 22500,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 22500,
            'shipping_outbound_cents' => 20000,
            'summary_meta' => ['shipping_outbound_source' => 'ml_shipment_costs_informative'],
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc1->id,
            'meli_order_id' => $o2->id,
            'order_id' => $o2->order_id,
            'reconciliation_status' => 'platform_reconciled',
            'return_status' => 'none',
            'commission_original_cents' => 22500,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 22500,
            'shipping_outbound_cents' => 20000,
            'summary_meta' => ['shipping_outbound_source' => 'ml_shipment_costs_informative'],
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc2->id,
            'meli_order_id' => $o3->id,
            'order_id' => $o3->order_id,
            'reconciliation_status' => 'platform_reconciled',
            'return_status' => 'none',
            'commission_original_cents' => 30000,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 30000,
            'shipping_outbound_cents' => 15000,
            'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative'],
        ]);

        // Verificar aislamiento de cuentas y cero HTTP/escrituras en GET dashboard y CSV
        $user = User::factory()->create();
        $this->actingAs($user);

        Http::fake(function () {
            $this->fail('El dashboard/CSV de rentabilidad no debe ejecutar ninguna solicitud HTTP externa.');
        });

        $writeQueries = 0;
        DB::listen(function ($query) use (&$writeQueries): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writeQueries++;
            }
        });

        $respAcc1 = $this->get('/rentabilidad-comisiones?period=hoy&account_id='.$acc1->id);
        $respAcc1->assertStatus(200);
        $respAcc1->assertInertia(fn ($page) => $page
            ->component('Profitability/Index')
            ->where('metrics.total_orders_count', 2)
            ->where('orders.data.0.shipping_fee', 100)
            ->where('orders.data.1.shipping_fee', 100)
        );

        // Invariancia bajo filtro de búsqueda (solo o1 visible, sigue prorrateando a $100)
        $respSingle = $this->get('/rentabilidad-comisiones?period=hoy&account_id='.$acc1->id.'&search=9100000031');
        $respSingle->assertStatus(200);
        $respSingle->assertInertia(fn ($page) => $page
            ->where('orders.data.0.shipping_fee', 100)
        );

        // CSV incluye columnas nuevas del ledger
        $csvResp = $this->get('/rentabilidad-comisiones/export?period=hoy&account_id='.$acc2->id);
        $csvResp->assertStatus(200);
        $csvContent = $csvResp->streamedContent();
        $this->assertStringContainsString('Comision Original ML (MXN)', $csvContent);
        $this->assertStringContainsString('Estado Conciliacion Ledger', $csvContent);
        $this->assertStringContainsString('9100000033', $csvContent);
        $this->assertStringNotContainsString('9100000031', $csvContent);

        $this->assertSame(0, $writeQueries, 'Dashboard y CSV deben ser estrictamente de solo lectura (0 escrituras en BD).');
    }

    public function test_artisan_command_dry_run_performs_zero_db_writes_and_zero_token_refresh(): void
    {
        // Simular CACHE_STORE=database para verificar que --dry-run tampoco escribe en cache_locks
        config(['cache.default' => 'database']);

        // Cuenta con token expirado para comprobar que --dry-run JAMÁS llama a oauth/token
        $account = $this->createAccount('CuentaDryRun', now()->subHours(2));
        $this->createTireOrder($account, '9100000040', 1200.00, 'paid', '4100000040');

        Http::fake([
            'https://api.mercadolibre.com/oauth/token*' => function () {
                $this->fail('El modo --dry-run no debe renovar tokens OAuth.');
            },
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [[
                    'order_id' => '9100000040',
                    'charge_info' => [
                        ['detail_id' => 'DRY-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 180.00],
                    ],
                ]],
            ], 200),
            'https://api.mercadolibre.com/shipments/4100000040/costs*' => Http::response([
                'senders' => [['cost' => 95.00]],
            ], 200),
        ]);

        $writeQueries = 0;
        DB::listen(function ($query) use (&$writeQueries): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writeQueries++;
            }
        });

        $this->artisan('meli:sync-financial-events', [
            '--account' => $account->id,
            '--order-id' => '9100000040',
            '--delay-ms' => 0,
            '--dry-run' => true,
        ])->assertExitCode(0);

        $this->assertSame(0, $writeQueries, 'El modo --dry-run no debe ejecutar ninguna escritura en BD, ni siquiera en cache_locks.');
        $this->assertSame(0, FinancialSyncRun::query()->count());
        $this->assertSame(0, FinancialSourceEvent::query()->count());
        $this->assertSame(0, MeliOrderFinancialReconciliation::query()->count());
        $this->assertSame(0, FinancialReconciliationLink::query()->count());
    }

    public function test_currency_inference_sources_and_migration_reversibility(): void
    {
        $account = $this->createAccount('CuentaMoneda');
        $orderNoCurrency = $this->createTireOrder($account, '9100000050', 1000.00);
        $raw = $orderNoCurrency->raw;
        unset($raw['currency_id']);
        $raw['site_id'] = 'MLM';
        $orderNoCurrency->forceFill(['raw' => $raw])->save();

        $normalizer = app(MeliBillingNormalizer::class);
        [$curr1, $src1] = $normalizer->resolveCurrency('MXN', $orderNoCurrency, $account);
        $this->assertSame(['MXN', 'api_explicit'], [$curr1, $src1]);

        [$curr2, $src2] = $normalizer->resolveCurrency(null, $orderNoCurrency, $account);
        $this->assertSame(['MXN', 'inferred_site_mlm'], [$curr2, $src2]);

        // Verificar reversibilidad de la migración del ledger (respetando orden inverso de FKs en MariaDB)
        $mpMigration = require database_path('migrations/2026_11_29_000002_create_mp_report_imports_tables.php');
        $migration = require database_path('migrations/2026_11_28_000001_create_financial_ledger_tables.php');
        $mpMigration->down();
        $migration->down();

        $this->assertFalse(Schema::hasTable('financial_sync_runs'));
        $this->assertFalse(Schema::hasTable('meli_order_financial_reconciliations'));
        $this->assertFalse(Schema::hasTable('financial_reconciliation_links'));
        $this->assertFalse(Schema::hasTable('financial_source_events'));

        // Comprobar degradación limpia cuando las tablas del ledger aún no existen
        $summaryWithoutLedger = app(ProfitabilityService::class)->getSummary(['period' => 'hoy']);
        $this->assertSame(1, $summaryWithoutLedger['metrics']['total_orders_count']);

        $migration->up();
        $mpMigration->up();

        $this->assertTrue(Schema::hasTable('financial_sync_runs'));
        $this->assertTrue(Schema::hasTable('meli_order_financial_reconciliations'));
        $this->assertTrue(Schema::hasTable('financial_reconciliation_links'));
        $this->assertTrue(Schema::hasTable('financial_source_events'));
    }
}
