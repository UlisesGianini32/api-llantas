<?php

namespace Tests\Feature;

use App\Console\Commands\SyncMeliFinancialEventsCommand;
use App\Models\FinancialSourceEvent;
use App\Models\FinancialSyncRun;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\ProductoCompuesto;
use App\Models\User;
use App\Services\Profitability\MeliFinancialEventSyncService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityBillingBatchSyncTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(string $nickname, string $token = 'TEST_ACCESS_TOKEN'): MeliAccount
    {
        $user = User::factory()->create(['role' => 'admin']);

        return MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => (string) random_int(100000000, 999999999),
            'nickname' => $nickname,
            'site_id' => 'MLM',
            'access_token' => $token,
            'refresh_token' => 'TEST_REFRESH_TOKEN',
            'expires_at' => Carbon::now()->addHours(4),
            'is_default' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(
        MeliAccount $account,
        string $orderId,
        float $totalAmount,
        int $shippingId,
        ?string $syscomFolio = null,
        ?Carbon $createdAt = null,
        array $overrides = [],
    ): MeliOrder {
        $order = MeliOrder::query()->create(array_merge([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'total_amount' => $totalAmount,
            'currency_id' => 'MXN',
            'shipping_id' => $shippingId,
            'shipping_status' => 'delivered',
            'syscom_order_folio' => $syscomFolio,
            'raw' => [
                'id' => $orderId,
                'status' => 'paid',
                'total_amount' => $totalAmount,
                'currency_id' => 'MXN',
                'shipping' => ['id' => $shippingId],
            ],
            'created_at' => $createdAt ?? Carbon::now()->subDays(2),
        ], $overrides));

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYS-'.$orderId,
            'title' => 'Producto '.$orderId,
            'quantity' => 1,
            'unit_price' => $totalAmount,
        ]);

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function billingRow(
        string $orderId,
        int $shippingId,
        string $cvDetailId,
        float $cvAmount,
        string $cxdDetailId,
        float $cxdAmount,
        string $paymentId,
        float $ivaAmount,
        float $isrAmount,
        string $saleDate = '2026-11-20T12:00:00.000-06:00',
    ): array {
        return [
            'order_info' => [
                'order_id' => $orderId,
                'pack_id' => null,
            ],
            'shipping_info' => [
                'shipping_id' => (string) $shippingId,
                'currency_id' => 'MXN',
            ],
            'sales_info' => [
                'order_id' => $orderId,
                'currency_id' => 'MXN',
                'sale_date_time' => $saleDate,
            ],
            'charge_info' => [
                [
                    'detail_id' => $cvDetailId,
                    'detail_type' => 'CHARGE',
                    'detail_sub_type' => 'CV',
                    'detail_amount' => $cvAmount,
                    'currency_id' => 'MXN',
                    'creation_date_time' => $saleDate,
                ],
                [
                    'detail_id' => $cxdDetailId,
                    'detail_type' => 'CHARGE',
                    'detail_sub_type' => 'CXD',
                    'detail_amount' => $cxdAmount,
                    'currency_id' => 'MXN',
                    'creation_date_time' => $saleDate,
                ],
            ],
            'payment_info' => [
                [
                    'payment_id' => $paymentId,
                    'tax_details' => [
                        [
                            'tax_id' => 'IVA-'.$paymentId,
                            'concept' => 'IVA',
                            'original_amount' => $ivaAmount,
                            'refunded_amount' => 0,
                        ],
                        [
                            'tax_id' => 'ISR-'.$paymentId,
                            'concept' => 'ISR',
                            'original_amount' => $isrAmount,
                            'refunded_amount' => 0,
                        ],
                    ],
                ],
            ],
        ];
    }

    public function test_grouped_batch_sync_reconciles_real_regression_orders_and_skips_shipping_costs(): void
    {
        $account = $this->createAccount('AutopartesHMO');

        $o1 = $this->createOrder($account, '2000019281344266', 1628.60, 485520001, 'SYS-1001');
        $o2 = $this->createOrder($account, '2000019303249936', 1981.00, 485520002, 'SYS-1002');
        $o3 = $this->createOrder($account, '2000019306915944', 1413.60, 485520003, 'SYS-1003');

        $capturedBillingQueries = [];
        $shippingCostsCalled = 0;

        Http::fake(function (Request $request) use (&$capturedBillingQueries, &$shippingCostsCalled) {
            if (str_contains($request->url(), '/billing/integration/group/ML/order/details')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $capturedBillingQueries[] = $query;

                return Http::response([
                    'results' => [
                        $this->billingRow('2000019281344266', 485520001, 'D-CV-1', 283.38, 'D-CXD-1', 95.00, 'P-1', 130.29, 40.72),
                        $this->billingRow('2000019303249936', 485520002, 'D-CV-2', 264.27, 'D-CXD-2', 95.00, 'P-2', 158.48, 49.53),
                        $this->billingRow('2000019306915944', 485520003, 'D-CV-3', 163.98, 'D-CXD-3', 95.00, 'P-3', 113.09, 35.34),
                    ],
                ], 200);
            }

            if (str_contains($request->url(), '/shipments/')) {
                $shippingCostsCalled++;

                return Http::response(['senders' => [['cost' => 95.00]]], 200);
            }

            return Http::response([], 404);
        });

        $stats = app(MeliFinancialEventSyncService::class)->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'batch_size' => 10,
            'channel' => 'syscom',
            'max' => 20,
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $stats['status']);
        $this->assertSame('batch', $stats['mode']);
        $this->assertSame(3, $stats['orders_selected']);
        $this->assertSame(3, $stats['orders_processed']);
        $this->assertSame(1, $stats['batches_requested']);
        $this->assertSame(1, $stats['http_requests_count']);
        $this->assertSame(3, $stats['shipping_costs_skipped']);
        $this->assertSame(0, $shippingCostsCalled);
        $this->assertCount(1, $capturedBillingQueries);

        $requestedIds = explode(',', (string) ($capturedBillingQueries[0]['order_ids'] ?? ''));
        sort($requestedIds);
        $this->assertSame(['2000019281344266', '2000019303249936', '2000019306915944'], $requestedIds);

        $rec1 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $o1->id)->firstOrFail();
        $this->assertSame('platform_reconciled', $rec1->reconciliation_status);
        $this->assertSame(28338, $rec1->commission_net_cents);
        $this->assertSame(9500, $rec1->shipping_outbound_cents);
        $this->assertSame(13029, $rec1->tax_iva_original_cents);
        $this->assertSame(4072, $rec1->tax_isr_original_cents);

        $rec2 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $o2->id)->firstOrFail();
        $this->assertSame('platform_reconciled', $rec2->reconciliation_status);
        $this->assertSame(26427, $rec2->commission_net_cents);
        $this->assertSame(9500, $rec2->shipping_outbound_cents);
        $this->assertSame(15848, $rec2->tax_iva_original_cents);
        $this->assertSame(4953, $rec2->tax_isr_original_cents);

        $rec3 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $o3->id)->firstOrFail();
        $this->assertSame('platform_reconciled', $rec3->reconciliation_status);
        $this->assertSame(16398, $rec3->commission_net_cents);
        $this->assertSame(9500, $rec3->shipping_outbound_cents);
        $this->assertSame(11309, $rec3->tax_iva_original_cents);
        $this->assertSame(3534, $rec3->tax_isr_original_cents);
    }

    public function test_encapsulated_http_400_with_429_halts_saves_checkpoint_and_recovers_2000019338518478_without_duplicates(): void
    {
        $account = $this->createAccount('AutopartesHMO');
        $orderIncomplete = $this->createOrder($account, '2000019338518478', 1500.00, 485520078, 'SYS-1078');
        $orderNext = $this->createOrder($account, '2000019338518999', 1200.00, 485520099, 'SYS-1099');

        // Estado previo real de 2000019338518478: 1 evento almacenado tras sincronización incompleta
        $existingIdempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_BILLING,
            (string) $account->id,
            '2000019338518478',
            'billing:D-CV-78',
        ]));

        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $orderIncomplete->id,
            'order_id' => '2000019338518478',
            'shipping_id' => '485520078',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:D-CV-78',
            'idempotency_key' => $existingIdempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'commission',
            'movement_type' => 'CHARGE',
            'movement_subtype' => 'CV',
            'amount_cents' => -21000,
            'raw_amount_cents' => 21000,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::parse('2026-11-21T10:00:00Z'),
            'accounting_period' => '2026-11',
            'observed_at' => Carbon::now()->subHour(),
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => ['detail_id' => 'D-CV-78'],
        ]);

        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $orderIncomplete->id,
            'order_id' => '2000019338518478',
            'reconciliation_status' => 'partial',
            'has_incomplete_source_data' => true,
            'commission_original_cents' => 21000,
            'commission_net_cents' => 21000,
        ]);

        // 1) Primera corrida recibe HTTP 400 con marcador interno [429] + Retry-After
        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::sequence()
                ->push(
                    ['message' => '[REPORTING_CORE_API][ML_DETAILS_BY_ORDER][429] Too many requests'],
                    400,
                    ['Retry-After' => '45'],
                )
                ->push([
                    'results' => [
                        $this->billingRow('2000019338518478', 485520078, 'D-CV-78', 210.00, 'D-CXD-78', 95.00, 'P-78', 110.50, 34.50),
                        $this->billingRow('2000019338518999', 485520099, 'D-CV-99', 180.00, 'D-CXD-99', 95.00, 'P-99', 96.00, 30.00),
                    ],
                ], 200),
        ]);

        $sync = app(MeliFinancialEventSyncService::class);
        $first = $sync->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'batch_size' => 2,
            'channel' => 'syscom',
            'reconciliation_status' => 'pending_or_partial',
            'delay_ms' => 0,
        ]);

        $this->assertSame('rate_limited', $first['status']);
        $this->assertSame(1, $first['http_429_count']);
        $this->assertSame(45, $first['retry_after_seconds']);
        $this->assertSame(1, $first['http_requests_count']);
        $this->assertSame(0, $first['orders_processed']);
        $this->assertNotNull($first['run_id']);

        $run = FinancialSyncRun::query()->findOrFail($first['run_id']);
        $checkpoint = $run->options['checkpoint'] ?? [];
        $remaining = $checkpoint['remaining_order_ids'] ?? [];
        sort($remaining);
        $this->assertSame(['2000019338518478', '2000019338518999'], $remaining);

        // El evento previo sigue intacto y la orden sigue en estado partial
        $this->assertSame(1, FinancialSourceEvent::query()->where('meli_order_id', $orderIncomplete->id)->count());
        $recBefore = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $orderIncomplete->id)->firstOrFail();
        $this->assertSame('partial', $recBefore->reconciliation_status);

        // 2) Reanudación inmediata ANTES de vencer Retry-After se bloquea con 0 HTTP
        $tooEarly = $sync->sync([
            'resume_run_id' => $run->id,
            'delay_ms' => 0,
        ]);
        $this->assertSame('rate_limited', $tooEarly['status']);
        $this->assertSame(0, $tooEarly['http_requests_count']);

        // 3) Reanudación segura desde checkpoint tras vencer Retry-After
        Carbon::setTestNow(Carbon::now()->addSeconds(50));
        try {
            $resumed = $sync->sync([
                'resume_run_id' => $run->id,
                'delay_ms' => 0,
            ]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('completed', $resumed['status']);
        $this->assertSame(2, $resumed['orders_processed']);
        $this->assertSame(1, $resumed['events_skipped_idempotent']); // D-CV-78 omitido sin duplicar
        $this->assertSame(7, $resumed['events_created']); // 3 nuevos en 2000019338518478 + 4 en 2000019338518999

        $this->assertSame(4, FinancialSourceEvent::query()->where('meli_order_id', $orderIncomplete->id)->count());
        $recAfter = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $orderIncomplete->id)->firstOrFail();
        $this->assertSame('platform_reconciled', $recAfter->reconciliation_status);
        $this->assertFalse($recAfter->has_incomplete_source_data);
        $this->assertSame(21000, $recAfter->commission_net_cents);
        $this->assertSame(9500, $recAfter->shipping_outbound_cents);
        $this->assertSame(11050, $recAfter->tax_iva_original_cents);
        $this->assertSame(3450, $recAfter->tax_isr_original_cents);
    }

    public function test_period_endpoint_paginates_bill_and_credit_note_matches_cross_month_orders_and_is_idempotent(): void
    {
        $account = $this->createAccount('AutopartesHMO');

        // Orden creada en octubre, facturada en periodo de noviembre 2026-11-01
        $octOrder = $this->createOrder(
            $account,
            '2000019281344266',
            1628.60,
            485520001,
            'SYS-OCT-1',
            Carbon::parse('2026-10-30 22:15:00'),
        );
        $novOrder = $this->createOrder(
            $account,
            '2000019303249936',
            1981.00,
            485520002,
            'SYS-NOV-2',
            Carbon::parse('2026-11-03 11:00:00'),
        );

        $periodRequests = [];

        Http::fake(function (Request $request) use (&$periodRequests) {
            if (str_contains($request->url(), '/billing/integration/periods/key/2026-11-01/group/ML/details')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $periodRequests[] = $q;
                $docType = $q['document_type'] ?? 'BILL';
                $fromId = $q['from_id'] ?? null;

                if ($docType === 'BILL' && $fromId === null) {
                    return Http::response([
                        'results' => [
                            [
                                'charge_info' => [
                                    'detail_id' => 'PER-CV-1',
                                    'detail_type' => 'CHARGE',
                                    'detail_sub_type' => 'CV',
                                    'detail_amount' => 283.38,
                                    'currency_id' => 'MXN',
                                    'creation_date_time' => '2026-11-01T08:00:00Z',
                                ],
                                'sales_info' => [['order_id' => '2000019281344266', 'currency_id' => 'MXN']],
                                'shipping_info' => ['shipping_id' => '485520001'],
                            ],
                            [
                                'charge_info' => [
                                    'detail_id' => 'PER-CXD-1',
                                    'detail_type' => 'CHARGE',
                                    'detail_sub_type' => 'CXD',
                                    'detail_amount' => 95.00,
                                    'currency_id' => 'MXN',
                                    'creation_date_time' => '2026-11-01T08:00:00Z',
                                ],
                                'sales_info' => [['order_id' => '2000019281344266', 'currency_id' => 'MXN']],
                                'shipping_info' => ['shipping_id' => '485520001'],
                            ],
                        ],
                        'last_id' => 'PER-CXD-1',
                    ], 200);
                }

                if ($docType === 'BILL' && $fromId === 'PER-CXD-1') {
                    return Http::response([
                        'results' => [
                            [
                                'charge_info' => [
                                    'detail_id' => 'PER-CV-2',
                                    'detail_type' => 'CHARGE',
                                    'detail_sub_type' => 'CV',
                                    'detail_amount' => 264.27,
                                    'currency_id' => 'MXN',
                                    'creation_date_time' => '2026-11-03T12:00:00Z',
                                ],
                                'sales_info' => [['order_id' => '2000019303249936', 'currency_id' => 'MXN']],
                                'shipping_info' => ['shipping_id' => '485520002'],
                            ],
                            [
                                // Orden inexistente en BD local -> debe contarse en unmatched_order_rows
                                'charge_info' => [
                                    'detail_id' => 'PER-EXT-999',
                                    'detail_type' => 'CHARGE',
                                    'detail_sub_type' => 'CV',
                                    'detail_amount' => 50.00,
                                    'currency_id' => 'MXN',
                                    'creation_date_time' => '2026-11-04T12:00:00Z',
                                ],
                                'sales_info' => [['order_id' => '9999999999999999', 'currency_id' => 'MXN']],
                            ],
                        ],
                        'last_id' => 'PER-EXT-999',
                    ], 200);
                }

                if ($docType === 'BILL' && $fromId === 'PER-EXT-999') {
                    return Http::response(['results' => []], 200);
                }

                if ($docType === 'CREDIT_NOTE' && $fromId === null) {
                    return Http::response([
                        'results' => [
                            [
                                'charge_info' => [
                                    'detail_id' => 'PER-BON-2',
                                    'detail_type' => 'BONUS',
                                    'detail_sub_type' => 'BV',
                                    'detail_amount' => 14.27,
                                    'currency_id' => 'MXN',
                                    'creation_date_time' => '2026-11-10T10:00:00Z',
                                ],
                                'sales_info' => [['order_id' => '2000019303249936', 'currency_id' => 'MXN']],
                            ],
                        ],
                        'last_id' => 'PER-BON-2',
                    ], 200);
                }
            }

            if (str_contains($request->url(), '/billing/integration/group/ML/order/details')) {
                return Http::response([
                    'results' => [
                        [
                            'order_info' => ['order_id' => '2000019281344266'],
                            'charge_info' => [
                                ['detail_id' => 'PER-CV-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 283.38, 'currency_id' => 'MXN'],
                                ['detail_id' => 'PER-CXD-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CXD', 'detail_amount' => 95.00, 'currency_id' => 'MXN'],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['results' => []], 200);
        });

        $sync = app(MeliFinancialEventSyncService::class);
        $periodStats = $sync->sync([
            'account' => $account->id,
            'mode' => 'period',
            'period_key' => '2026-11-01',
            'period_limit' => 2,
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $periodStats['status']);
        $this->assertSame('period', $periodStats['mode']);
        $this->assertSame(4, $periodStats['period_pages_fetched']);
        $this->assertSame(2, $periodStats['orders_processed']);
        $this->assertSame(4, $periodStats['events_created']);
        $this->assertSame(1, $periodStats['unmatched_order_rows']);

        // Verifica orden cross-month (octubre) conciliada correctamente
        $recOct = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $octOrder->id)->firstOrFail();
        $this->assertSame(28338, $recOct->commission_net_cents);
        $this->assertSame(9500, $recOct->shipping_outbound_cents);

        // Verifica orden noviembre con BILL + CREDIT_NOTE (264.27 - 14.27 = 250.00 neto)
        $recNov = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $novOrder->id)->firstOrFail();
        $this->assertSame(26427, $recNov->commission_original_cents);
        $this->assertSame(1427, $recNov->commission_bonus_cents);
        $this->assertSame(25000, $recNov->commission_net_cents);

        // Idempotencia cruzada: sincronizar la misma orden vía batch NO duplica eventos
        $batchRepeat = $sync->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'batch_size' => 5,
            'order_id' => '2000019281344266',
            'skip_shipping_costs' => true,
            'delay_ms' => 0,
        ]);

        $this->assertSame(0, $batchRepeat['events_created']);
        $this->assertSame(2, $batchRepeat['events_skipped_idempotent']);
        $this->assertSame(2, FinancialSourceEvent::query()->where('meli_order_id', $octOrder->id)->count());
    }

    public function test_account_isolation_channel_filter_and_206_partial_protection(): void
    {
        $acc1 = $this->createAccount('Cuenta1', 'TOKEN_ACC_1');
        $acc2 = $this->createAccount('Cuenta2', 'TOKEN_ACC_2');

        $syscomAcc1 = $this->createOrder($acc1, '2000019900000001', 1200.00, 489900001, 'SYS-A1');
        $llantaAcc1 = $this->createOrder($acc1, '2000019900000002', 2500.00, 489900002, null);
        $llantaAcc1->items()->update(['sku' => 'LL-205-55-16', 'title' => 'Llanta 205/55R16 Michelin']);
        $syscomAcc2 = $this->createOrder($acc2, '2000019900000003', 1300.00, 489900003, 'SYS-A2');

        $requestsLog = [];

        Http::fake(function (Request $request) use (&$requestsLog) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $auth = $request->header('Authorization')[0] ?? '';
            $requestsLog[] = ['auth' => $auth, 'order_ids' => $q['order_ids'] ?? ''];

            // Simular 206 parcial para cuenta 2
            if (str_contains($auth, 'TOKEN_ACC_2')) {
                return Http::response([
                    'results' => [
                        $this->billingRow('2000019900000003', 489900003, 'D-CV-A2', 195.00, 'D-CXD-A2', 95.00, 'P-A2', 90.00, 28.00),
                    ],
                ], 206);
            }

            return Http::response([
                'results' => [
                    $this->billingRow('2000019900000001', 489900001, 'D-CV-A1', 180.00, 'D-CXD-A1', 95.00, 'P-A1', 85.00, 25.00),
                ],
            ], 200);
        });

        $stats = app(MeliFinancialEventSyncService::class)->sync([
            'mode' => 'batch',
            'batch_size' => 10,
            'channel' => 'syscom',
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $stats['status']);
        $this->assertSame(2, $stats['orders_selected']); // Solo las 2 Syscom, NO la de llantas
        $this->assertSame(2, $stats['batches_requested']); // 1 lote por cuenta (estrictamente aisladas)
        $this->assertSame(1, $stats['http_206_count']);

        $this->assertCount(2, $requestsLog);
        $byAuth = collect($requestsLog)->keyBy('auth');
        $this->assertSame('2000019900000001', $byAuth->get('Bearer TOKEN_ACC_1')['order_ids'] ?? null);
        $this->assertSame('2000019900000003', $byAuth->get('Bearer TOKEN_ACC_2')['order_ids'] ?? null);

        // Cuenta 1 (200) -> platform_reconciled
        $rec1 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $syscomAcc1->id)->firstOrFail();
        $this->assertSame('platform_reconciled', $rec1->reconciliation_status);

        // Cuenta 2 (206) -> NUNCA platform_reconciled
        $rec2 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $syscomAcc2->id)->firstOrFail();
        $this->assertSame('partial', $rec2->reconciliation_status);
        $this->assertTrue($rec2->has_incomplete_source_data);

        // Orden de llantas no fue tocada
        $this->assertNull(MeliOrderFinancialReconciliation::query()->where('meli_order_id', $llantaAcc1->id)->first());
    }

    public function test_reventa_2000020071514656_in_grouped_sync_preserves_214_97_profit_without_double_deduction(): void
    {
        $account = $this->createAccount('AutopartesHMO');

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '2000020071514656',
            'status' => 'paid',
            'total_amount' => 866.15,
            'currency_id' => 'MXN',
            'shipping_id' => 48766992061,
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-REV-656',
            'syscom_order_raw' => [
                'totales' => ['total' => 651.18],
                'productos' => [['modelo' => 'REV-SYS-200', 'cantidad' => 1, 'precio_unitario' => 651.18, 'importe' => 651.18]],
            ],
            'raw' => [
                'id' => '2000020071514656',
                'status' => 'paid',
                'total_amount' => 866.15,
                'currency_id' => 'MXN',
                'tags' => ['paid', 'delivered', 'resale'],
                'context' => ['channel' => 'marketplace', 'flows' => ['resale']],
                'shipping' => ['id' => 48766992061],
                'order_items' => [[
                    'item' => ['id' => 'MLM2000020071514656', 'seller_sku' => 'REV-SYS-200'],
                    'quantity' => 1,
                    'unit_price' => 866.15,
                    'sale_fee' => 0.0,
                ]],
            ],
            'created_at' => Carbon::now()->subDays(1),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM2000020071514656',
            'sku' => 'REV-SYS-200',
            'title' => 'Producto Reventa Syscom',
            'quantity' => 1,
            'unit_price' => 866.15,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [[
                    'order_info' => ['order_id' => '2000020071514656'],
                    'charge_info' => [
                        ['detail_id' => 'REV-CV-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 129.92, 'resale_included' => true],
                    ],
                    'payment_info' => [],
                ]],
            ], 200),
            'https://api.mercadolibre.com/shipments/48766992061/costs*' => Http::response([
                'senders' => [['cost' => 110.00]],
            ], 200),
        ]);

        $stats = app(MeliFinancialEventSyncService::class)->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'batch_size' => 5,
            'channel' => 'syscom',
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $stats['status']);
        $this->assertSame(1, $stats['orders_processed']);

        $calc = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $this->assertSame('reventa', $calc['sale_modality']);
        $this->assertEqualsWithDelta(866.15, (float) $calc['gross_sale'], 0.01);
        $this->assertEqualsWithDelta(651.18, (float) $calc['product_cost'], 0.01);
        $this->assertEqualsWithDelta(214.97, (float) $calc['operating_profit_estimated'], 0.01);
    }

    public function test_cli_dry_run_batch_performs_zero_db_writes_and_zero_oauth_refreshes(): void
    {
        $account = $this->createAccount('CuentaDryRun', 'DRY_TOKEN');
        $account->forceFill(['expires_at' => Carbon::now()->subMinutes(10)])->save();
        $this->createOrder($account, '2000019800000010', 1400.00, 488800010, 'SYS-DRY-10');

        $oauthCalled = false;
        Http::fake(function (Request $request) use (&$oauthCalled) {
            if (str_contains($request->url(), '/oauth/token')) {
                $oauthCalled = true;

                return Http::response(['access_token' => 'SHOULD_NOT_HAPPEN'], 200);
            }

            return Http::response([
                'results' => [
                    $this->billingRow('2000019800000010', 488800010, 'DRY-CV', 200.00, 'DRY-CXD', 95.00, 'DRY-P', 100.00, 30.00),
                ],
            ], 200);
        });

        $this->artisan('meli:sync-financial-events', [
            '--account' => $account->id,
            '--mode' => 'batch',
            '--batch-size' => 5,
            '--channel' => 'syscom',
            '--reconciliation-status' => 'pending_or_partial',
            '--delay-ms' => 0,
            '--dry-run' => true,
        ])->assertExitCode(0);

        $this->assertFalse($oauthCalled);
        $this->assertSame(0, FinancialSyncRun::query()->count());
        $this->assertSame(0, FinancialSourceEvent::query()->count());
        $this->assertSame(0, MeliOrderFinancialReconciliation::query()->count());
    }

    public function test_period_mode_saves_cursor_on_encapsulated_429_and_resumes_cleanly(): void
    {
        $account = $this->createAccount('AutopartesHMO');
        $order = $this->createOrder($account, '2000019306915944', 1413.60, 485520003, 'SYS-1003');

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/periods/key/2026-12-01/group/ML/details*' => Http::sequence()
                // Página 1 BILL (limit=1 -> continúa a from_id=CUR-1)
                ->push([
                    'results' => [[
                        'charge_info' => [
                            'detail_id' => 'CUR-1',
                            'detail_type' => 'CHARGE',
                            'detail_sub_type' => 'CV',
                            'detail_amount' => 163.98,
                            'currency_id' => 'MXN',
                            'creation_date_time' => '2026-12-02T10:00:00Z',
                        ],
                        'sales_info' => [['order_id' => '2000019306915944', 'currency_id' => 'MXN']],
                    ]],
                    'last_id' => 'CUR-1',
                ], 200)
                // Página 2 BILL recibe HTTP 400 con [429] encapsulado
                ->push(['message' => '[REPORTING_CORE_API][ML_PERIOD_DETAILS][429] rate limit'], 400, ['Retry-After' => '30'])
                // Al reanudar desde CUR-1: recibe CXD
                ->push([
                    'results' => [[
                        'charge_info' => [
                            'detail_id' => 'CUR-2',
                            'detail_type' => 'CHARGE',
                            'detail_sub_type' => 'CXD',
                            'detail_amount' => 95.00,
                            'currency_id' => 'MXN',
                            'creation_date_time' => '2026-12-02T10:00:00Z',
                        ],
                        'sales_info' => [['order_id' => '2000019306915944', 'currency_id' => 'MXN']],
                    ]],
                    'last_id' => 'CUR-2',
                ], 200)
                // Fin de BILL
                ->push(['results' => []], 200)
                // CREDIT_NOTE vacío
                ->push(['results' => []], 200),
        ]);

        $sync = app(MeliFinancialEventSyncService::class);
        $first = $sync->sync([
            'account' => $account->id,
            'mode' => 'period',
            'period_key' => '2026-12-01',
            'period_limit' => 1,
            'delay_ms' => 0,
        ]);

        $this->assertSame('rate_limited', $first['status']);
        $this->assertSame(1, $first['http_429_count']);
        $this->assertSame(30, $first['retry_after_seconds']);
        $this->assertSame(1, $first['events_created']);

        // Al interrumpirse a mitad de periodo, la orden NO se marca platform_reconciled
        $recMid = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertTrue($recMid->has_incomplete_source_data);
        $this->assertSame('partial', $recMid->reconciliation_status);

        $run = FinancialSyncRun::query()->findOrFail($first['run_id']);
        $this->assertSame('CUR-1', $run->options['checkpoint']['cursors']["{$account->id}:BILL"] ?? null);

        // Reanudar desde el checkpoint tras vencer Retry-After (30s)
        Carbon::setTestNow(Carbon::now()->addSeconds(35));
        try {
            $resumed = $sync->sync([
                'resume_run_id' => $run->id,
                'delay_ms' => 0,
            ]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('completed', $resumed['status']);
        $this->assertSame(1, $resumed['events_created']); // Solo CUR-2, sin duplicar CUR-1
        $this->assertSame(2, FinancialSourceEvent::query()->where('meli_order_id', $order->id)->count());

        $recFinal = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertFalse($recFinal->has_incomplete_source_data);
        $this->assertSame(16398, $recFinal->commission_net_cents);
        $this->assertSame(9500, $recFinal->shipping_outbound_cents);
    }

    public function test_p0_01_channel_classification_reuses_profitability_service_and_never_misclassifies_beauty_or_unknown(): void
    {
        $account = $this->createAccount('AutopartesHMO');

        $llanta = Llanta::query()->create([
            'sku' => 'MICH-205-1',
            'marca' => 'Michelin',
            'medida' => '205/55R16',
            'descripcion' => 'Llanta 205/55R16 Michelin',
            'costo' => 1100.00,
            'precio_ML' => 1650.00,
            'MLM' => 'MLM-LLANTA-1',
            'stock' => 10,
        ]);

        ProductoCompuesto::query()->create([
            'llanta_id' => $llanta->id,
            'sku' => 'MICH-205-2',
            'tipo' => 'par',
            'stock' => 4,
            'costo' => 2200.00,
            'precio_ML' => 3200.00,
            'MLM' => 'MLM-PAR-2',
        ]);

        ProductoCompuesto::query()->create([
            'llanta_id' => $llanta->id,
            'sku' => 'MICH-205-4',
            'tipo' => 'juego4',
            'stock' => 4,
            'costo' => 4400.00,
            'precio_ML' => 6200.00,
            'MLM' => 'MLM-J4-4',
        ]);

        $makeOrderWithItems = function (string $orderId, int $shipId, ?string $folio, array $items) use ($account): MeliOrder {
            $order = MeliOrder::query()->create([
                'meli_account_id' => $account->id,
                'order_id' => $orderId,
                'status' => 'paid',
                'total_amount' => 1500.00,
                'currency_id' => 'MXN',
                'shipping_id' => $shipId,
                'shipping_status' => 'delivered',
                'syscom_order_folio' => $folio,
                'raw' => ['id' => $orderId, 'status' => 'paid', 'total_amount' => 1500.00, 'shipping' => ['id' => $shipId]],
                'created_at' => Carbon::now()->subDay(),
            ]);

            foreach ($items as $it) {
                MeliOrderItem::query()->create(array_merge([
                    'meli_order_id' => $order->id,
                    'quantity' => 1,
                    'unit_price' => 1500.00,
                ], $it));
            }

            return $order->fresh(['items']);
        };

        // 1) Venta Syscom
        $syscomOrder = $makeOrderWithItems('2000019100000001', 491000001, 'SYS-001', [
            ['item_id' => 'MLM-SYS-1', 'sku' => 'DS-2CD1023G0', 'title' => 'Cámara Hikvision 2MP'],
        ]);
        // 2) Llanta individual
        $llantaIndiv = $makeOrderWithItems('2000019100000002', 491000002, null, [
            ['item_id' => 'MLM-LLANTA-1', 'sku' => 'MICH-205-1', 'title' => 'Llanta 205/55R16 Michelin'],
        ]);
        // 3) Compuesto par
        $llantaPar = $makeOrderWithItems('2000019100000003', 491000003, null, [
            ['item_id' => 'MLM-PAR-2', 'sku' => 'MICH-205-2', 'title' => 'Par 205/55R16 Michelin'],
        ]);
        // 4) Compuesto juego4
        $llantaJuego4 = $makeOrderWithItems('2000019100000004', 491000004, null, [
            ['item_id' => 'MLM-J4-4', 'sku' => 'MICH-205-4', 'title' => 'Juego 4 205/55R16 Michelin'],
        ]);
        // 5) Producto de belleza sin folio Syscom -> NUNCA llantas
        $beautyOrder = $makeOrderWithItems('2000019100000005', 491000005, null, [
            ['item_id' => 'MLM-SBS-1', 'sku' => 'TERMIX-43', 'title' => 'Cepillo Termix Profesional Peluquería'],
        ]);
        // 6) SKU desconocido / ambiguo sin folio Syscom -> NUNCA llantas
        $unknownOrder = $makeOrderWithItems('2000019100000006', 491000006, null, [
            ['item_id' => 'MLM-UNK-1', 'sku' => 'GEN-99999', 'title' => 'Artículo Genérico Sin Catálogo'],
        ]);
        // 7) Venta mixta (folio Syscom + ítem Syscom + ítem Llanta) -> consistente con ProfitabilityService
        $mixedOrder = $makeOrderWithItems('2000019100000007', 491000007, 'SYS-MIX-7', [
            ['item_id' => 'MLM-SYS-7', 'sku' => 'SYS-CAM-7', 'title' => 'Cámara Hikvision'],
            ['item_id' => 'MLM-LLANTA-1', 'sku' => 'MICH-205-1', 'title' => 'Llanta 205/55R16 Michelin'],
        ]);

        $prof = app(ProfitabilityService::class);
        $this->assertSame('syscom', $prof->resolveOrderChannel($syscomOrder));
        $this->assertSame('llantas', $prof->resolveOrderChannel($llantaIndiv));
        $this->assertSame('llantas', $prof->resolveOrderChannel($llantaPar));
        $this->assertSame('llantas', $prof->resolveOrderChannel($llantaJuego4));
        $this->assertSame('otro', $prof->resolveOrderChannel($beautyOrder));
        $this->assertSame('otro', $prof->resolveOrderChannel($unknownOrder));
        $this->assertSame('syscom', $prof->resolveOrderChannel($mixedOrder));

        $capturedLlantasIds = [];
        $capturedSyscomIds = [];

        Http::fake(function (Request $request) use (&$capturedLlantasIds, &$capturedSyscomIds) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $ids = array_values(array_filter(explode(',', (string) ($q['order_ids'] ?? ''))));
            if (in_array('2000019100000002', $ids, true)) {
                $capturedLlantasIds = $ids;
            }
            if (in_array('2000019100000001', $ids, true)) {
                $capturedSyscomIds = $ids;
            }

            return Http::response(['results' => []], 200);
        });

        $sync = app(MeliFinancialEventSyncService::class);

        // Filtrar llantas: SOLO individual, par y juego4 (NI belleza, NI desconocido, NI syscom)
        $llantasRes = $sync->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'channel' => 'llantas',
            'skip_shipping_costs' => true,
            'delay_ms' => 0,
            'dry_run' => true,
        ]);
        sort($capturedLlantasIds);
        $this->assertSame(3, $llantasRes['orders_selected']);
        $this->assertSame(['2000019100000002', '2000019100000003', '2000019100000004'], $capturedLlantasIds);

        // Filtrar syscom: venta Syscom + venta mixta con folio Syscom
        $syscomRes = $sync->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'channel' => 'syscom',
            'skip_shipping_costs' => true,
            'delay_ms' => 0,
            'dry_run' => true,
        ]);
        sort($capturedSyscomIds);
        $this->assertSame(2, $syscomRes['orders_selected']);
        $this->assertSame(['2000019100000001', '2000019100000007'], $capturedSyscomIds);
    }

    public function test_p0_02_artisan_resume_preserves_options_enforces_retry_after_and_rejects_invalid_checkpoints(): void
    {
        $acc1 = $this->createAccount('Cuenta1', 'TOK_1');
        $acc2 = $this->createAccount('Cuenta2', 'TOK_2');

        $o1 = $this->createOrder($acc1, '2000019281344266', 1628.60, 485520001, 'SYS-A1-1');
        $o2 = $this->createOrder($acc1, '2000019303249936', 1981.00, 485520002, 'SYS-A1-2');
        // Orden de cuenta 2 NO debe entrar al reanudar corrida de cuenta 1
        $this->createOrder($acc2, '2000019999999999', 1500.00, 485529999, 'SYS-A2-9');

        $billingHits = 0;
        Http::fake(function (Request $request) use (&$billingHits) {
            if (! str_contains($request->url(), '/billing/integration/group/ML/order/details')) {
                return Http::response([], 404);
            }

            $billingHits++;
            if ($billingHits === 1) {
                return Http::response(
                    ['message' => '[REPORTING_CORE_API][ML_DETAILS_BY_ORDER][429] rate limited'],
                    400,
                    ['Retry-After' => '40'],
                );
            }

            return Http::response([
                'results' => [
                    $this->billingRow('2000019281344266', 485520001, 'D-CV-1', 283.38, 'D-CXD-1', 95.00, 'P-1', 130.29, 40.72),
                    $this->billingRow('2000019303249936', 485520002, 'D-CV-2', 264.27, 'D-CXD-2', 95.00, 'P-2', 158.48, 49.53),
                ],
            ], 200);
        });

        // 1) Corrida inicial vía Artisan: cuenta 1, syscom, batch-size=2 -> 429 -> exit code 3
        $this->artisan('meli:sync-financial-events', [
            '--account' => $acc1->id,
            '--mode' => 'batch',
            '--batch-size' => 2,
            '--channel' => 'syscom',
            '--reconciliation-status' => 'pending_or_partial',
            '--max' => 10,
            '--delay-ms' => 0,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_RATE_LIMITED);

        $firstRun = FinancialSyncRun::query()->latest('id')->firstOrFail();
        $this->assertSame('rate_limited', $firstRun->status);
        $this->assertSame(1, $billingHits);

        // 2) Reanudar vía Artisan SIN otras banderas ANTES de vencer Retry-After -> exit code 3 y 0 HTTP
        $this->artisan('meli:sync-financial-events', [
            '--resume-run' => $firstRun->id,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_RATE_LIMITED);
        $this->assertSame(1, $billingHits);

        // 3) Reanudar vía Artisan con opción incompatible (--channel=llantas o --account distinta) -> exit code 6
        $this->artisan('meli:sync-financial-events', [
            '--resume-run' => $firstRun->id,
            '--channel' => 'llantas',
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_INVALID_OPTIONS);

        $this->artisan('meli:sync-financial-events', [
            '--resume-run' => $firstRun->id,
            '--account' => $acc2->id,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_INVALID_OPTIONS);
        $this->assertSame(1, $billingHits);

        // 4) Reanudar vía Artisan SOLO con --resume-run tras vencer Retry-After -> conserva cuenta 1, syscom, batch_size=2
        Carbon::setTestNow(Carbon::now()->addSeconds(45));
        try {
            $this->artisan('meli:sync-financial-events', [
                '--resume-run' => $firstRun->id,
            ])->assertExitCode(SyncMeliFinancialEventsCommand::SUCCESS);
        } finally {
            Carbon::setTestNow();
        }

        $resumedRun = FinancialSyncRun::query()->latest('id')->firstOrFail();
        $this->assertSame('completed', $resumedRun->status);
        $this->assertSame($acc1->id, $resumedRun->meli_account_id);
        $this->assertSame('syscom', $resumedRun->options['channel'] ?? null);
        $this->assertSame(2, $resumedRun->options['batch_size'] ?? null);
        $this->assertSame('pending_or_partial', $resumedRun->options['reconciliation_status'] ?? null);
        $this->assertSame(2, $resumedRun->orders_processed);
        $this->assertSame(2, $billingHits); // Solo 1 batch adicional para las 2 órdenes de cuenta 1 (NO tocó cuenta 2)

        // 5) Reanudar una corrida ya completada o inexistente -> exit code 6 y 0 HTTP (nunca abre nueva selección)
        $this->artisan('meli:sync-financial-events', [
            '--resume-run' => $resumedRun->id,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_INVALID_OPTIONS);

        $this->artisan('meli:sync-financial-events', [
            '--resume-run' => 999999,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_INVALID_OPTIONS);
        $this->assertSame(2, $billingHits);

        $this->assertSame('platform_reconciled', MeliOrderFinancialReconciliation::query()->where('meli_order_id', $o1->id)->value('reconciliation_status'));
        $this->assertSame('platform_reconciled', MeliOrderFinancialReconciliation::query()->where('meli_order_id', $o2->id)->value('reconciliation_status'));
    }

    public function test_p0_03_excludes_ambiguous_historical_tax_order_2000019436668172_and_recovers_partial_2000019338518478(): void
    {
        $this->assertFalse((bool) config('profitability.tax_repair_enabled', false));

        $account = $this->createAccount('AutopartesHMO');
        $ambiguousOrder = $this->createOrder($account, '2000019436668172', 1750.00, 485520172, 'SYS-1172');
        $partialShipOrder = $this->createOrder($account, '2000019338518478', 1500.00, 485520078, 'SYS-1078');

        // Caso protegido 2000019436668172: eventos históricos TAX_WITHHOLDING OTHER y TAX_REFUND OTHER
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ambiguousOrder->id,
            'order_id' => '2000019436668172',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'tax:amb:orig',
            'idempotency_key' => hash('sha256', 'amb:orig:2000019436668172'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'OTHER',
            'amount_cents' => -12000,
            'raw_amount_cents' => 12000,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::parse('2026-11-15T10:00:00Z'),
            'accounting_period' => '2026-11',
            'observed_at' => Carbon::now()->subDays(5),
            'reconciliation_status' => 'unclassified',
            'revision_number' => 1,
            'payload' => ['concept' => 'other'],
        ]);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ambiguousOrder->id,
            'order_id' => '2000019436668172',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'tax:amb:ref',
            'idempotency_key' => hash('sha256', 'amb:ref:2000019436668172'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_REFUND',
            'movement_subtype' => 'OTHER',
            'amount_cents' => 12000,
            'raw_amount_cents' => 12000,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::parse('2026-11-16T10:00:00Z'),
            'accounting_period' => '2026-11',
            'observed_at' => Carbon::now()->subDays(4),
            'reconciliation_status' => 'unclassified',
            'revision_number' => 1,
            'payload' => ['concept' => 'other'],
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ambiguousOrder->id,
            'order_id' => '2000019436668172',
            'reconciliation_status' => 'partial',
            'has_incomplete_source_data' => true,
        ]);

        // Caso recuperable 2000019338518478: solo evidencia de envío almacenada (sin impuestos ambiguos)
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $partialShipOrder->id,
            'order_id' => '2000019338518478',
            'shipping_id' => '485520078',
            'source' => FinancialSourceEvent::SOURCE_ML_SHIPMENT_COSTS,
            'external_event_id' => 'shipment_cost:485520078',
            'idempotency_key' => hash('sha256', 'ship:485520078'),
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'shipping_outbound',
            'movement_type' => 'SHIPMENT_COST_INFORMED',
            'movement_subtype' => 'SENDER_COST',
            'amount_cents' => -9500,
            'raw_amount_cents' => 9500,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::parse('2026-11-20T10:00:00Z'),
            'accounting_period' => '2026-11',
            'observed_at' => Carbon::now()->subDays(2),
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => ['cost' => 95.00],
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $partialShipOrder->id,
            'order_id' => '2000019338518478',
            'reconciliation_status' => 'partial',
            'has_incomplete_source_data' => true,
        ]);

        $requestedIds = [];
        Http::fake(function (Request $request) use (&$requestedIds) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $requestedIds = array_values(array_filter(explode(',', (string) ($q['order_ids'] ?? ''))));

            return Http::response([
                'results' => [
                    $this->billingRow('2000019338518478', 485520078, 'D-CV-78', 210.00, 'D-CXD-78', 95.00, 'P-78', 110.50, 34.50),
                ],
            ], 200);
        });

        $stats = app(MeliFinancialEventSyncService::class)->sync([
            'account' => $account->id,
            'mode' => 'batch',
            'batch_size' => 10,
            'channel' => 'syscom',
            'reconciliation_status' => 'pending_or_partial',
            'delay_ms' => 0,
        ]);

        $this->assertSame('completed', $stats['status']);
        $this->assertSame(1, $stats['orders_excluded_ambiguous_tax']);
        $this->assertSame(1, $stats['orders_selected']);
        $this->assertSame(['2000019338518478'], $requestedIds);

        // Eventos históricos de 2000019436668172 intactos
        $this->assertSame(2, FinancialSourceEvent::query()->where('meli_order_id', $ambiguousOrder->id)->count());
        $this->assertSame('partial', MeliOrderFinancialReconciliation::query()->where('meli_order_id', $ambiguousOrder->id)->value('reconciliation_status'));

        // Pedido 2000019338518478 recuperado limpiamente
        $rec78 = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $partialShipOrder->id)->firstOrFail();
        $this->assertSame('platform_reconciled', $rec78->reconciliation_status);
        $this->assertSame(21000, $rec78->commission_net_cents);
        $this->assertSame(9500, $rec78->shipping_outbound_cents);
    }

    public function test_p0_04_concurrent_locks_prevent_overlap_between_global_and_account_runs(): void
    {
        $acc1 = $this->createAccount('Cuenta1');
        $this->createOrder($acc1, '2000019700000001', 1200.00, 487000001, 'SYS-L1');

        Http::fake(['*' => Http::response(['results' => []], 200)]);

        // 1) Si lock global está activo, corrida de cuenta 1 debe bloquearse (exit code 5)
        $globalLock = Cache::lock('profitability:sync-financial-events:global', 60);
        $this->assertTrue($globalLock->get());
        try {
            $this->artisan('meli:sync-financial-events', [
                '--account' => $acc1->id,
                '--delay-ms' => 0,
            ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_LOCKED);
        } finally {
            $globalLock->release();
        }

        // 2) Si lock de cuenta 1 está activo, corrida global debe bloquearse (exit code 5) y liberar global
        $accLock = Cache::lock("profitability:sync-financial-events:account:{$acc1->id}", 60);
        $this->assertTrue($accLock->get());
        try {
            $this->artisan('meli:sync-financial-events', [
                '--delay-ms' => 0,
            ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_LOCKED);
        } finally {
            $accLock->release();
        }

        // 3) Al liberar ambos locks, la corrida global ejecuta normalmente (exit code 0)
        $this->artisan('meli:sync-financial-events', [
            '--skip-shipping-costs' => true,
            '--delay-ms' => 0,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::SUCCESS);
    }

    public function test_p0_05_exit_codes_checkpoint_on_shipping_interrupt_and_period_single_doc_type_partial(): void
    {
        $account = $this->createAccount('AutopartesHMO');
        $order = $this->createOrder($account, '2000019600000001', 1500.00, 486000001, 'SYS-P5-1');

        // 1) Interrupción por presupuesto durante shipments/costs -> exit code 4 y orden conservada en checkpoint
        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [[
                    'order_info' => ['order_id' => '2000019600000001'],
                    // Solo CV (sin CXD) -> intentará /shipments/486000001/costs pero max-http=1 lo detiene
                    'charge_info' => [
                        ['detail_id' => 'P5-CV-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'detail_amount' => 225.00, 'currency_id' => 'MXN'],
                    ],
                ]],
            ], 200),
            'https://api.mercadolibre.com/shipments/486000001/costs*' => Http::response(['senders' => [['cost' => 95.00]]], 200),
        ]);

        $this->artisan('meli:sync-financial-events', [
            '--account' => $account->id,
            '--mode' => 'batch',
            '--batch-size' => 5,
            '--max-http' => 1,
            '--delay-ms' => 0,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_BUDGET_REACHED);

        $budgetRun = FinancialSyncRun::query()->latest('id')->firstOrFail();
        $this->assertSame('budget_reached', $budgetRun->status);
        $this->assertSame(
            [['account_id' => $account->id, 'order_id' => '2000019600000001']],
            $budgetRun->options['checkpoint']['remaining_order_targets'] ?? [],
        );

        // 2) Modo period con SOLO document_type=BILL (sin CREDIT_NOTE) -> nunca marca platform_reconciled
        Http::fake([
            'https://api.mercadolibre.com/billing/integration/periods/key/2026-11-01/group/ML/details*' => Http::response([
                'results' => [[
                    'charge_info' => [
                        'detail_id' => 'P5-CXD-1',
                        'detail_type' => 'CHARGE',
                        'detail_sub_type' => 'CXD',
                        'detail_amount' => 95.00,
                        'currency_id' => 'MXN',
                        'creation_date_time' => '2026-11-20T10:00:00Z',
                    ],
                    'sales_info' => [['order_id' => '2000019600000001', 'currency_id' => 'MXN']],
                ]],
                'last_id' => 'P5-CXD-1',
            ], 200),
        ]);

        $this->artisan('meli:sync-financial-events', [
            '--account' => $account->id,
            '--mode' => 'period',
            '--period-key' => '2026-11-01',
            '--document-types' => 'BILL',
            '--delay-ms' => 0,
        ])->assertExitCode(SyncMeliFinancialEventsCommand::SUCCESS);

        $recPartial = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertTrue($recPartial->has_incomplete_source_data);
        $this->assertSame('partial', $recPartial->reconciliation_status);

        // 3) Modo period sin --period-key -> exit code 6 (invalid_options)
        $this->artisan('meli:sync-financial-events', [
            '--mode' => 'period',
        ])->assertExitCode(SyncMeliFinancialEventsCommand::EXIT_INVALID_OPTIONS);
    }
}
