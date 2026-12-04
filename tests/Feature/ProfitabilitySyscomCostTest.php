<?php

namespace Tests\Feature;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\ProductoCompuesto;
use App\Models\User;
use App\Services\Profitability\MeliBillingNormalizer;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfitabilitySyscomCostTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(): MeliAccount
    {
        $user = User::factory()->create();
        $user->role = User::ROLE_ADMIN;
        $user->save();

        return MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => (string) random_int(100000000, 999999999),
            'nickname' => 'CuentaSysCost',
            'access_token' => 'TOK_'.uniqid(),
            'refresh_token' => 'REF_'.uniqid(),
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);
    }

    public function test_syscom_totales_mxn_usd_no_double_fx_no_double_iva_multi_item_cancelled_legacy_and_cash_isolation(): void
    {
        $account = $this->createAccount();
        $prof = app(ProfitabilityService::class);

        // 1) Estructura real producción: MXN con tipo_cambio informativo (18.72) e iva_aplicado=16
        // NO debe multiplicar por tipo_cambio ni duplicar IVA ni duplicar por múltiples partidas
        $ordMxn = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000001',
            'status' => 'paid',
            'shipping_id' => '4610000001',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-TEST-MXN-1',
            'syscom_order_synced_at' => Carbon::parse('2026-11-12 18:18:12'),
            'syscom_order_raw' => [
                'resumen' => [
                    'moneda' => 'MXN',
                    'tipo_cambio' => 18.72,
                    'iva_aplicado' => 16,
                    'fecha_creacion' => '2026-11-12T18:18:12',
                ],
                'totales' => [
                    'subtotal' => 846.80,
                    'flete' => 0,
                    'iva' => 135.49,
                    'total' => 982.29,
                ],
                'productos' => [
                    ['precio' => 423.40, 'cantidad' => 2],
                ],
            ],
            'raw' => ['id' => 9710000001, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1560.57],
            'created_at' => now(),
        ]);
        // Múltiples partidas en la misma orden: el total de compra NO debe duplicarse
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordMxn->id,
            'item_id' => 'MLM9710001A',
            'sku' => 'SYSCOM-101',
            'title' => 'Item Syscom A',
            'quantity' => 2,
            'unit_price' => 500.00,
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordMxn->id,
            'item_id' => 'MLM9710001B',
            'sku' => 'SYSCOM-102',
            'title' => 'Item Syscom B',
            'quantity' => 1,
            'unit_price' => 560.57,
        ]);

        $rowMxn = $prof->calculateOrderProfitability($ordMxn->fresh(['items', 'claims']));
        $this->assertSame(982.29, $rowMxn['product_cost']);
        $this->assertSame('confirmed', $rowMxn['cost_status']);
        $this->assertSame('syscom_order_raw_totales_mxn', $rowMxn['cost_source']);
        $this->assertSame('2026-11-12T18:18:12', $rowMxn['cost_observed_at']);
        $this->assertTrue($rowMxn['cost_has_historical_evidence']);
        // Pedido Syscom NO implica evidencia de pago efectivo ni flujo conciliado
        $this->assertFalse($rowMxn['consolidated']['has_cash_settlement_evidence']);
        $this->assertNull($rowMxn['consolidated']['reconciled_cashflow_cents']);

        // 2) Moneda USD con tipo de cambio histórico verificable: convierte UNA sola vez (100 * 18.50 = 1850.00)
        $ordUsd = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000002',
            'status' => 'paid',
            'shipping_id' => '4610000002',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-TEST-USD-1',
            'syscom_order_synced_at' => Carbon::parse('2026-11-10 10:00:00'),
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'USD', 'tipo_cambio' => 18.50, 'iva_aplicado' => 16],
                'totales' => ['subtotal' => 86.21, 'flete' => 0, 'iva' => 13.79, 'total' => 100.00],
            ],
            'raw' => ['id' => 9710000002, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 2500.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordUsd->id,
            'item_id' => 'MLM9710002',
            'sku' => 'SYSCOM-202',
            'title' => 'Item USD',
            'quantity' => 1,
            'unit_price' => 2500.00,
        ]);
        $rowUsd = $prof->calculateOrderProfitability($ordUsd->fresh(['items', 'claims']));
        $this->assertSame(1850.00, $rowUsd['product_cost']);
        $this->assertSame('syscom_order_raw_totales_usd_fx', $rowUsd['cost_source']);
        $this->assertTrue($rowUsd['cost_has_historical_evidence']);

        // 3) Moneda USD SIN tipo_cambio histórico -> costo desconocido (null), nunca asumir USD=MXN
        $ordUsdNoFx = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000003',
            'status' => 'paid',
            'shipping_id' => '4610000003',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-TEST-USD-NOFX',
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'USD'],
                'totales' => ['subtotal' => 86.21, 'iva' => 13.79, 'total' => 100.00],
            ],
            'raw' => ['id' => 9710000003, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 2500.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordUsdNoFx->id,
            'item_id' => 'MLM9710003',
            'sku' => 'SYSCOM-203',
            'title' => 'Item USD sin TC',
            'quantity' => 1,
            'unit_price' => 2500.00,
        ]);
        $rowUsdNoFx = $prof->calculateOrderProfitability($ordUsdNoFx->fresh(['items', 'claims']));
        $this->assertNull($rowUsdNoFx['product_cost']);
        $this->assertSame('unknown', $rowUsdNoFx['cost_status']);
        $this->assertFalse($rowUsdNoFx['cost_has_historical_evidence']);

        // 4) Pedido Syscom cancelado -> Corrección B (PASO 5.3): preserva costo histórico original (580.00),
        // marca cancelled_with_original_cost y bloquea utilidad conciliada hasta tener evidencia del proveedor.
        $ordCancelled = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000004',
            'status' => 'cancelled',
            'shipping_id' => '4610000004',
            'shipping_status' => 'cancelled',
            'syscom_order_folio' => 'SYS-TEST-CAN',
            'syscom_order_cancelled_at' => now(),
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'MXN', 'tipo_cambio' => 18.70],
                'totales' => ['subtotal' => 500.00, 'flete' => 0, 'iva' => 80.00, 'total' => 580.00],
            ],
            'raw' => ['id' => 9710000004, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 900.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordCancelled->id,
            'item_id' => 'MLM9710004',
            'sku' => 'SYSCOM-204',
            'title' => 'Item Cancelado',
            'quantity' => 1,
            'unit_price' => 900.00,
        ]);
        $rowCan = $prof->calculateOrderProfitability($ordCancelled->fresh(['items', 'claims']));
        $this->assertSame(580.00, $rowCan['product_cost']);
        $this->assertSame(580.00, $rowCan['syscom_original_cost']);
        $this->assertTrue($rowCan['syscom_order_cancelled']);
        $this->assertSame('cancelled_with_original_cost', $rowCan['cost_status']);
        $this->assertSame('syscom_order_raw_totales_mxn_cancelled', $rowCan['cost_source']);
        $this->assertTrue($rowCan['cost_has_historical_evidence']);
        $this->assertNull($rowCan['consolidated']['operating_profit_reconciled_cents']);
        $this->assertContains('pendiente_proveedor', $rowCan['consolidated']['pending_reasons']);

        // 5) Compatibilidad con formato histórico anterior (`resumen.total`)
        $ordLegacy = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000005',
            'status' => 'paid',
            'shipping_id' => '4610000005',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-TEST-LEG',
            'syscom_order_raw' => ['resumen' => ['total' => 640.50]],
            'raw' => ['id' => 9710000005, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1200.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordLegacy->id,
            'item_id' => 'MLM9710005',
            'sku' => 'SYSCOM-205',
            'title' => 'Item Legacy',
            'quantity' => 1,
            'unit_price' => 1200.00,
        ]);
        $rowLeg = $prof->calculateOrderProfitability($ordLegacy->fresh(['items', 'claims']));
        $this->assertSame(640.50, $rowLeg['product_cost']);
        $this->assertSame('syscom_order_raw', $rowLeg['cost_source']);
        $this->assertTrue($rowLeg['cost_has_historical_evidence']);
    }

    public function test_rejected_payment_tax_details_not_double_counted_and_compound_tire_catalog_not_historical(): void
    {
        $account = $this->createAccount();

        // 1) Orden con pago rechazado + pago aprobado con mismos tax_details -> NO duplicar IVA/ISR
        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000010',
            'status' => 'paid',
            'shipping_id' => '4610000010',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9710000010, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1753.11],
            'created_at' => now(),
        ]);
        $normalizer = app(MeliBillingNormalizer::class);
        $events = $normalizer->normalizeOrderDetails($account, $order, [
            'results' => [
                [
                    'order_id' => '9710000010',
                    'details' => [
                        ['detail_id' => '74244439560', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CV', 'amount' => 175.31, 'date' => '2026-10-27T07:57:10'],
                    ],
                    'payment_info' => [
                        [
                            'payment_id' => '184491201663',
                            'status' => 'rejected',
                            'date_approved' => null,
                            'tax_details' => [
                                ['mov_detail_code' => 'tax_withholding', 'mov_financial_entity_code' => 'iva', 'original_amount' => 120.90, 'refunded_amount' => 0],
                                ['mov_detail_code' => 'tax_withholding', 'mov_financial_entity_code' => 'isr', 'original_amount' => 37.78, 'refunded_amount' => 0],
                            ],
                        ],
                        [
                            'payment_id' => '186334192066',
                            'status' => 'approved',
                            'date_approved' => '2026-10-27T13:56:48',
                            'tax_details' => [
                                ['mov_detail_code' => 'tax_withholding', 'mov_financial_entity_code' => 'iva', 'original_amount' => 120.90, 'refunded_amount' => 0],
                                ['mov_detail_code' => 'tax_withholding', 'mov_financial_entity_code' => 'isr', 'original_amount' => 37.78, 'refunded_amount' => 0],
                            ],
                        ],
                    ],
                ],
            ],
        ], now());

        $ivaEvents = array_values(array_filter($events, fn (array $e) => $e['event_category'] === 'tax_iva'));
        $isrEvents = array_values(array_filter($events, fn (array $e) => $e['event_category'] === 'tax_isr'));
        $this->assertCount(1, $ivaEvents, 'El pago rejected no debe duplicar retención IVA.');
        $this->assertCount(1, $isrEvents, 'El pago rejected no debe duplicar retención ISR.');
        $this->assertSame(-12090, $ivaEvents[0]['amount_cents']);
        $this->assertSame(-3778, $isrEvents[0]['amount_cents']);

        // 2) Compuesto par de llantas: costo del par (2254.00) NO se multiplica por 2 nuevamente y NO es costo histórico
        $llanta = Llanta::query()->create([
            'sku' => 'TEST-LL-PAR',
            'marca' => 'TEST',
            'medida' => '205/55R15',
            'descripcion' => 'Llanta Par Test',
            'costo' => 1127.00,
            'precio_ML' => 1645.42,
            'stock' => 10,
        ]);
        ProductoCompuesto::query()->create([
            'llanta_id' => $llanta->id,
            'sku' => 'TEST-LL-PAR-2',
            'MLM' => 'MLM97100020',
            'tipo' => 'par',
            'costo' => 2254.00,
            'precio_ML' => 3290.84,
            'stock' => 4,
        ]);
        $ordPar = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9710000020',
            'status' => 'paid',
            'shipping_id' => '4610000020',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9710000020, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 3290.84],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordPar->id,
            'item_id' => 'MLM97100020',
            'sku' => 'TEST-LL-PAR-2',
            'title' => 'Par Llantas Test',
            'quantity' => 1,
            'unit_price' => 3290.84,
        ]);

        $rowPar = app(ProfitabilityService::class)->calculateOrderProfitability($ordPar->fresh(['items', 'claims']));
        $this->assertSame(2254.00, $rowPar['product_cost']);
        $this->assertSame(2, $rowPar['physical_units']);
        $this->assertFalse($rowPar['cost_has_historical_evidence']);
        $this->assertNull($rowPar['consolidated']['operating_profit_reconciled_cents']);
    }
}
