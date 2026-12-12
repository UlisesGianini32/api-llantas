<?php

namespace Tests\Feature;

use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\ReturnCase;
use App\Models\User;
use App\Services\Profitability\MeliOrderReconciliationCalculator;
use App\Services\Profitability\MeliSaleModalityClassifier;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityReventaStaticTagsTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(User $user, string $nickname): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => (string) random_int(100000000, 999999999),
            'nickname' => $nickname,
            'site_id' => 'MLM',
            'access_token' => 'SYNTHETIC_TOKEN',
            'refresh_token' => 'SYNTHETIC_REFRESH',
            'expires_at' => Carbon::now()->addHours(4),
            'is_default' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $rawOverrides
     */
    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        int $shippingId,
        float $grossSale,
        ?float $syscomCost,
        array $rawOverrides = [],
        string $status = 'paid',
        string $shippingStatus = 'delivered',
        ?float $shippingCost = null,
        ?string $folio = 'SYS-591',
    ): MeliOrder {
        $raw = array_merge([
            'id' => $orderId,
            'status' => $status,
            'total_amount' => $grossSale,
            'currency_id' => 'MXN',
            'tags' => ['paid', 'delivered'],
            'shipping' => ['id' => $shippingId],
            'order_items' => [[
                'item' => ['id' => 'MLM'.$orderId, 'seller_sku' => 'SYS-'.$orderId],
                'quantity' => 1,
                'unit_price' => $grossSale,
                'sale_fee' => null,
            ]],
            'payments' => [[
                'id' => 'PAY-'.$orderId,
                'status' => 'approved',
                'marketplace_fee' => null,
            ]],
        ], $rawOverrides);

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => $status,
            'total_amount' => $grossSale,
            'currency_id' => 'MXN',
            'shipping_id' => $shippingId,
            'shipping_status' => $shippingStatus,
            'shipping_cost' => $shippingCost,
            'syscom_order_folio' => $folio,
            'syscom_order_synced_at' => $syscomCost !== null ? Carbon::now()->subDays(2) : null,
            'syscom_order_raw' => $syscomCost !== null ? [
                'totales' => ['total' => $syscomCost],
                'productos' => [['modelo' => 'SYS-'.$orderId, 'cantidad' => 1, 'precio_unitario' => $syscomCost, 'importe' => $syscomCost]],
            ] : null,
            'raw' => $raw,
            'created_at' => Carbon::now()->subDays(2),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYS-'.$orderId,
            'title' => 'Equipo Syscom '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        return $order->fresh(['items', 'claims']);
    }

    private function createBillingEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $externalId,
        string $category,
        string $movementType,
        string $subtype,
        int $amountCents,
    ): FinancialSourceEvent {
        return FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'shipping_id' => (string) $order->shipping_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => $externalId,
            'idempotency_key' => hash('sha256', "{$account->id}|{$order->order_id}|{$externalId}"),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => $category,
            'movement_type' => $movementType,
            'movement_subtype' => $subtype,
            'amount_cents' => $amountCents,
            'raw_amount_cents' => abs($amountCents),
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::now()->subDays(2),
            'accounting_period' => Carbon::now()->format('Y-m'),
            'observed_at' => Carbon::now(),
            'reconciliation_status' => 'reconciled',
            'revision_number' => 1,
            'payload' => ['detail_id' => $externalId],
        ]);
    }

    public function test_static_tags_meli_resale_recognizes_reventa_confirmed_and_preserves_control_conventional(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'Cuenta1');
        $classifier = app(MeliSaleModalityClassifier::class);
        $profSvc = app(ProfitabilityService::class);

        // 1) static_tags con meli_resale como única señal explícita (caso real 2000019475467150: $1,048.18)
        $oResale1 = $this->createSyscomOrder($acc, '2000019475467150', 497546715, 1048.18, 700.00, [
            'static_tags' => ['meli_resale'],
        ], shippingCost: 110.00);

        $c1 = $classifier->classify($oResale1);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $c1['modality']);
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED, $c1['confidence']);
        $this->assertSame('api_order_static_tags', $c1['source']);
        $this->assertContains('order_static_tag:meli_resale', $c1['signals']);

        $row1 = $profSvc->calculateOrderProfitability($oResale1);
        $this->assertSame(0.0, $row1['meli_fee']); // NO hipótesis 15%
        $this->assertFalse($row1['meli_fee_is_hypothesis']);
        $this->assertSame(0.0, $row1['shipping_fee']); // NO descuenta envío informado ML
        $this->assertSame(348.18, $row1['operating_profit_estimated']); // 1048.18 - 700.00
        $this->assertNull($row1['taxes_fee']); // retenciones desconocidas -> null
        $this->assertNull($row1['net_profit']);
        $this->assertNull($row1['buyer_paid_amount']); // no confunde ingreso vendedor con pago comprador
        $this->assertTrue($row1['is_pending_reconciliation']); // no convierte a conciliación definitiva
        $this->assertFalse($row1['is_commission_eligible']);

        // 2) static_tags con meli_resale, b2b y pack_order (caso real 2000019650115988: $26,507.16)
        $oResale2 = $this->createSyscomOrder($acc, '2000019650115988', 496501159, 26507.16, 20000.00, [
            'static_tags' => ['meli_resale', 'b2b', 'pack_order'],
        ]);
        $c2 = $classifier->classify($oResale2);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $c2['modality']);
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED, $c2['confidence']);
        $this->assertSame('api_order_static_tags', $c2['source']);
        $this->assertContains('order_static_tag:meli_resale', $c2['signals']);

        // 3) Venta convencional de control (2000019463860430: $1,484.92, sale_fee $178.19 y marketplace_fee $178.19 -> NO duplica)
        $oConv = $this->createSyscomOrder($acc, '2000019463860430', 494638604, 1484.92, 900.00, [
            'static_tags' => [],
            'order_items' => [[
                'item' => ['id' => 'MLM2000019463860430', 'seller_sku' => 'SYS-CONV'],
                'quantity' => 1,
                'unit_price' => 1484.92,
                'sale_fee' => 178.19,
            ]],
            'payments' => [[
                'id' => 'PAY-CONV',
                'status' => 'approved',
                'marketplace_fee' => 178.19,
            ]],
        ], shippingCost: 95.00);

        $cConv = $classifier->classify($oConv);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_CONVENTIONAL, $cConv['modality']);
        $rowConv = $profSvc->calculateOrderProfitability($oConv);
        $this->assertSame(178.19, $rowConv['meli_fee']); // NO 356.38
    }

    public function test_static_tags_edge_cases_malformed_null_sale_fee_and_contradictory_signals(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaEdge');
        $classifier = app(MeliSaleModalityClassifier::class);
        $profSvc = app(ProfitabilityService::class);

        // 1) static_tags ausente, null o malformado + sale_fee null sin etiqueta Reventa -> convencional (NUNCA Reventa por sale_fee=null)
        foreach ([null, 'meli_resale_string_not_array', 12345, [['nested' => 'bad']]] as $idx => $badStatic) {
            $o = $this->createSyscomOrder($acc, '200009910000000'.$idx, 499100000 + $idx, 1000.00, 600.00, [
                'static_tags' => $badStatic,
            ]);
            $c = $classifier->classify($o);
            $this->assertSame(MeliSaleModalityClassifier::MODALITY_CONVENTIONAL, $c['modality']);
        }

        // 2) Señal contradictoria: static_tags=['meli_resale'] PERO sale_fee > 0 -> pending_classification y bloquea utilidad definitiva
        $oContra = $this->createSyscomOrder($acc, '2000099100000099', 499100099, 1200.00, 700.00, [
            'static_tags' => ['meli_resale'],
            'order_items' => [[
                'item' => ['id' => 'MLM-CONTRA', 'seller_sku' => 'SYS-CONTRA'],
                'quantity' => 1,
                'unit_price' => 1200.00,
                'sale_fee' => 180.00,
            ]],
        ]);

        $cContra = $classifier->classify($oContra);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION, $cContra['modality']);
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_AMBIGUOUS, $cContra['confidence']);
        $this->assertSame('contradictory_reventa_signal_and_positive_sale_fee', $cContra['source']);
        $this->assertContains('contradiction:positive_order_sale_fee', $cContra['signals']);

        $rowContra = $profSvc->calculateOrderProfitability($oContra);
        $this->assertNull($rowContra['operating_profit_estimated']);
        $this->assertNull($rowContra['net_profit']);
        $this->assertFalse($rowContra['is_commission_eligible']);
    }

    public function test_reventa_preserves_real_billing_charges_cxd_and_blocks_cancelled_or_returned(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaBilling');
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // 1) Reventa con cargo real adicional de Billing (CV $45.00) y cargo facturado CXD ($95.00) -> NUNCA ignorados!
        $oWithBilling = $this->createSyscomOrder($acc, '2000099200000001', 499200001, 1000.00, 600.00, [
            'static_tags' => ['meli_resale'],
        ], shippingCost: 110.00);
        $this->createBillingEvent($acc, $oWithBilling, 'REV-REAL-CV', 'commission', 'CHARGE', 'CV', -4500);
        $this->createBillingEvent($acc, $oWithBilling, 'REV-REAL-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -9500);
        $calcSvc->recalculateForOrder($oWithBilling);

        $rowB = $profSvc->calculateOrderProfitability($oWithBilling->fresh(['items', 'claims']));
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $rowB['sale_modality']);
        $this->assertSame(45.0, $rowB['meli_fee']);
        $this->assertSame(95.0, $rowB['shipping_fee']); // CXD facturado sí se descuenta (NO el informado de $110)
        $this->assertSame(260.0, $rowB['operating_profit_estimated']); // 1000 - 600 - 45 - 95

        // 2) Reventa cancelada -> bloquea utilidad y flujo
        $oCancelled = $this->createSyscomOrder($acc, '2000099200000002', 499200002, 1000.00, 600.00, [
            'static_tags' => ['meli_resale'],
        ], status: 'cancelled', shippingStatus: 'cancelled');
        $rowCanc = $profSvc->calculateOrderProfitability($oCancelled);
        $this->assertTrue($rowCanc['is_cancelled_or_returned']);
        $this->assertNull($rowCanc['operating_profit_estimated']);
        $this->assertNull($rowCanc['net_profit']);

        // 3) Reventa con devolución pendiente (return_pending_physical) -> bloquea utilidad y flujo
        $oReturn = $this->createSyscomOrder($acc, '2000099200000003', 499200003, 1000.00, 600.00, [
            'static_tags' => ['meli_resale'],
        ]);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $oReturn->id,
            'order_id' => '2000099200000003',
            'source' => FinancialSourceEvent::SOURCE_ML_RETURNS_V2,
            'external_event_id' => 'ret:v2:pending',
            'idempotency_key' => hash('sha256', 'ret:v2:pending:591'),
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'return_state',
            'movement_type' => 'RETURN_SNAPSHOT',
            'movement_subtype' => 'IN_TRANSIT',
            'amount_cents' => 0,
            'raw_amount_cents' => 0,
            'event_date' => Carbon::now(),
            'accounting_period' => Carbon::now()->format('Y-m'),
            'observed_at' => Carbon::now(),
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => ['return_status' => 'in_transit', 'shipment_status' => 'in_transit'],
        ]);
        $calcSvc->recalculateForOrder($oReturn);
        $rowRet = $profSvc->calculateOrderProfitability($oReturn->fresh(['items', 'claims']));
        $this->assertSame('return_pending_physical', $rowRet['reconciliation_status']);
        $this->assertNull($rowRet['operating_profit_estimated']);
        $this->assertNull($rowRet['net_profit']);
    }

    public function test_account_isolation_dashboard_csv_consistency_and_readonly_audit_command(): void
    {
        $this->assertFalse((bool) config('profitability.official_settlements_enabled', false));
        $this->assertFalse((bool) config('profitability.mp_import_enabled', false));
        $this->assertFalse((bool) config('profitability.return_restock_enabled', false));
        $this->assertFalse((bool) config('profitability.tax_repair_enabled', false));

        $admin = User::factory()->create(['role' => 'admin']);
        $acc1 = $this->createAccount($admin, 'Cuenta1');
        $acc2 = $this->createAccount($admin, 'Cuenta2');

        // Cuenta 1: pedido Reventa por static_tags.meli_resale ($1,048.18, costo $700)
        $this->createSyscomOrder($acc1, '2000019475467150', 497546715, 1048.18, 700.00, [
            'static_tags' => ['meli_resale'],
        ], shippingCost: 95.00);

        // Cuenta 2: pedido convencional sin static_tags ($1,484.92, sale_fee $178.19, costo $900)
        $this->createSyscomOrder($acc2, '2000019463860430', 494638604, 1484.92, 900.00, [
            'order_items' => [[
                'item' => ['id' => 'MLM-C2', 'seller_sku' => 'SYS-C2'],
                'quantity' => 1,
                'unit_price' => 1484.92,
                'sale_fee' => 178.19,
            ]],
        ], shippingCost: 95.00);

        $profSvc = app(ProfitabilityService::class);

        // Aislamiento entre cuentas + carácter referencial de comisiones
        $sum1 = $profSvc->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc1->id, 'channel' => 'syscom'], $admin);
        $this->assertSame(1, $sum1['metrics']['data_quality']['reventa_orders_count']);
        $this->assertSame(0.0, $sum1['metrics']['total_meli_fees']);
        $this->assertSame(348.18, $sum1['metrics']['total_operating_profit_estimated']);
        $this->assertTrue($sum1['metrics']['commission']['is_referential_only']);
        $this->assertFalse($sum1['metrics']['commission']['official_settlement_authorized']);

        $sum2 = $profSvc->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc2->id, 'channel' => 'syscom'], $admin);
        $this->assertSame(0, $sum2['metrics']['data_quality']['reventa_orders_count']);
        $this->assertSame(178.19, $sum2['metrics']['total_meli_fees']);

        // Consistencia Dashboard vs CSV
        $csvRes = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=este_mes&account_id='.$acc1->id.'&channel=syscom');
        $csvRes->assertOk();
        $csv = $csvRes->streamedContent();
        $this->assertStringContainsString('2000019475467150', $csv);
        $this->assertStringContainsString('Reventa ML', $csv);
        $this->assertStringContainsString('348.18', $csv);

        // P0-03: Comando de auditoría de solo lectura (0 escrituras BD, 0 HTTP)
        Http::fake(function () {
            $this->fail('La auditoría de solo lectura no debe emitir solicitudes HTTP.');
        });

        DB::enableQueryLog();
        DB::flushQueryLog();
        $exitCode = Artisan::call('profitability:audit-reventa-static-tags', [
            '--account' => $acc1->id,
            '--channel' => 'syscom',
            '--period' => Carbon::now()->format('Y-m'),
            '--json' => true,
        ]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $exitCode);
        foreach ($queries as $q) {
            $sql = ltrim((string) ($q['query'] ?? ''));
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|alter|drop|truncate)\b/i', $sql);
        }

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);
        $this->assertSame(1, $json['counts']['total_orders']);
        $this->assertSame(1, $json['counts']['with_static_tag_meli_resale']);
        $this->assertSame(1, $json['counts']['reclassified_conventional_to_reventa']);
        $this->assertSame(1048.18, $json['amounts']['affected_revenue']);
        // Antes (hipótesis 15%): 157.23 -> Después (Reventa): 0.00 -> Delta: -157.23
        $this->assertSame(157.23, (float) $json['before']['meli_fees']);
        $this->assertSame(0.0, (float) $json['after']['meli_fees']);
        $this->assertSame(-157.23, (float) $json['deltas']['meli_fees']);
    }

    public function test_paso_5_9_1_d1_p0_01_audit_matches_dashboard_and_csv_with_return_losses_and_recoveries(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaD1P001');
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // 1) Utilidad positiva verificada: $10,000 (20,000 - 7,000 - 2,500 - 500)
        $oWin = $this->createSyscomOrder($acc, '2000099500000001', 499500001, 20000.00, 7000.00, [
            'order_items' => [['item' => ['id' => 'MLM-W', 'seller_sku' => 'SYS-W'], 'quantity' => 1, 'unit_price' => 20000.00, 'sale_fee' => 2500.00]],
        ], shippingCost: 500.00, folio: 'SYS-D1-1');
        $this->createBillingEvent($acc, $oWin, 'D1-W-CV', 'commission', 'CHARGE', 'CV', -250000);
        $this->createBillingEvent($acc, $oWin, 'D1-W-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -50000);
        $calcSvc->recalculateForOrder($oWin);

        // 2) Pérdida activa verificada: $1,000 (2,000 - 2,500 - 300 - 200 = -1,000)
        $oLoss = $this->createSyscomOrder($acc, '2000099500000002', 499500002, 2000.00, 2500.00, [
            'order_items' => [['item' => ['id' => 'MLM-L', 'seller_sku' => 'SYS-L'], 'quantity' => 1, 'unit_price' => 2000.00, 'sale_fee' => 300.00]],
        ], shippingCost: 200.00, folio: 'SYS-D1-2');
        $this->createBillingEvent($acc, $oLoss, 'D1-L-CV', 'commission', 'CHARGE', 'CV', -30000);
        $this->createBillingEvent($acc, $oLoss, 'D1-L-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -20000);
        $calcSvc->recalculateForOrder($oLoss);

        // 3) Pérdida definitiva adicional por devolución resuelta: $2,000 (costo 2,000, reembolso comprador 3,000, cargos ML compensados a $0)
        $oRet = $this->createSyscomOrder($acc, '2000099500000003', 499500003, 3000.00, 2000.00, [
            'order_items' => [['item' => ['id' => 'MLM-R', 'seller_sku' => 'SYS-R'], 'quantity' => 1, 'unit_price' => 3000.00, 'sale_fee' => 450.00]],
        ], status: 'cancelled', shippingStatus: 'cancelled', shippingCost: 100.00, folio: 'SYS-D1-3');
        $this->createBillingEvent($acc, $oRet, 'D1-R-CV', 'commission', 'CHARGE', 'CV', -45000);
        $this->createBillingEvent($acc, $oRet, 'D1-R-BV', 'commission', 'BONUS', 'BV', 45000);
        $this->createBillingEvent($acc, $oRet, 'D1-R-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -10000);
        $this->createBillingEvent($acc, $oRet, 'D1-R-BXD', 'shipping_bonus', 'BONUS', 'BXD', 10000);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $oRet->id,
            'order_id' => '2000099500000003',
            'source' => 'mp_release_report',
            'external_event_id' => 'mp:ref:d1:300000',
            'idempotency_key' => hash('sha256', 'mp:ref:d1:300000'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'buyer_refund',
            'movement_type' => 'REFUND',
            'movement_subtype' => 'BUYER_REFUND',
            'amount_cents' => -300000,
            'raw_amount_cents' => 300000,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::now()->subDay(),
            'accounting_period' => Carbon::now()->format('Y-m'),
            'observed_at' => Carbon::now(),
            'reconciliation_status' => 'reconciled',
            'revision_number' => 1,
            'payload' => ['amount' => 3000.00],
        ]);
        $calcSvc->recalculateForOrder($oRet);
        ReturnCase::query()->create([
            'case_key' => 'RC-D1-RLOSS',
            'meli_account_id' => $acc->id,
            'meli_order_id' => $oRet->id,
            'order_id' => '2000099500000003',
            'channel' => 'syscom',
            'status' => ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            'logistic_status' => 'delivered',
            'inspection_status' => 'damaged_total',
            'ml_financial_status' => 'refunded',
        ]);

        // Comparar Auditoría, Dashboard y CSV con exactamente los mismos filtros
        $periodYm = Carbon::now()->format('Y-m');
        $exit = Artisan::call('profitability:audit-reventa-static-tags', [
            '--account' => $acc->id,
            '--channel' => 'syscom',
            '--period' => $periodYm,
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);
        $audit = json_decode(Artisan::output(), true);

        $dash = $profSvc->getSummary([
            'period' => 'custom',
            'from' => Carbon::now()->startOfMonth()->toDateString(),
            'to' => Carbon::now()->endOfMonth()->toDateString(),
            'account_id' => (string) $acc->id,
            'channel' => 'syscom',
        ], $admin)['metrics'];

        // Ejemplo obligatorio: +10,000 - 1,000 - 2,000 = 7,000 idéntico en Auditoría y Dashboard
        $this->assertSame(10000.0, (float) $audit['after']['verified_positive_profit']);
        $this->assertSame(1000.0, (float) $audit['after']['verified_active_losses']);
        $this->assertSame(2000.0, (float) $audit['after']['returns_definitive_losses']);
        $this->assertSame(7000.0, (float) $audit['after']['verified_economic_base']);

        $this->assertSame((float) $dash['profit_breakdown']['economic_base_breakdown']['net_verified_economic_base'], (float) $audit['after']['verified_economic_base']);
        $this->assertSame((float) $dash['total_meli_fees'], (float) $audit['after']['meli_fees']);
        $this->assertSame((float) $dash['total_shipping_fees'], (float) $audit['after']['shipping_fees']);
        $this->assertSame((float) $dash['total_operating_profit_estimated'], (float) $audit['after']['operating_profit']);

        $csvRes = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=custom&from='.Carbon::now()->startOfMonth()->toDateString().'&to='.Carbon::now()->endOfMonth()->toDateString().'&account_id='.$acc->id.'&channel=syscom');
        $csvRes->assertOk();
        $this->assertStringContainsString('7,000.00', $csvRes->streamedContent());
    }

    public function test_paso_5_9_1_d1_p0_02_preserves_nulls_unknown_to_calculable_confidence_upgrade_and_pack_proration(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $profSvc = app(ProfitabilityService::class);

        // 1) Ausencia total de base verificada + transición utilidad desconocida (null) -> calculable
        $accNull = $this->createAccount($admin, 'CuentaNullTransition');
        // Sin shipping_cost ni CXD -> antes (convencional) shipping_fee=null y operating_profit=null!
        // Después (Reventa por static_tags) shipping_fee=0.0 y operating_profit=348.18!
        $this->createSyscomOrder($accNull, '2000099600000001', 499600001, 1048.18, 700.00, [
            'static_tags' => ['meli_resale'],
        ], shippingCost: null);

        $auditNull = $profSvc->auditStaticTagsImpact([
            'period' => 'este_mes',
            'account_id' => (string) $accNull->id,
            'channel' => 'syscom',
        ]);

        // Antes: envío y utilidad desconocidos (NULL, nunca 0.0!) y base verificada NULL!
        $this->assertNull($auditNull['before']['shipping_fees']);
        $this->assertNull($auditNull['before']['operating_profit']);
        $this->assertNull($auditNull['before']['verified_economic_base']);
        $this->assertNull($auditNull['after']['verified_economic_base']);
        $this->assertSame('not_evaluable', $auditNull['before']['coverage']['operating_evaluation_status']);
        $this->assertSame('exact_match', $auditNull['after']['coverage']['operating_evaluation_status']);
        // Delta de utilidad operativa es NULL (no se reporta transición null->348.18 como "ganancia recuperada")
        $this->assertNull($auditNull['deltas']['operating_profit']);
        $this->assertSame(1, $auditNull['counts']['transitioned_unknown_to_calculable_count']);
        $this->assertSame(0, $auditNull['counts']['comparable_both_calculable_count']);
        $this->assertNull($auditNull['amounts']['comparable_operating_profit_delta']);

        // 2) Transición de confianza: Reventa probable (b2b + order_cost > total_amount) -> Reventa confirmada (static_tags.meli_resale)
        $accUpgrade = $this->createAccount($admin, 'CuentaUpgradeConf');
        $oProb = $this->createSyscomOrder($accUpgrade, '2000099600000002', 499600002, 866.15, 651.18, [
            'tags' => ['paid', 'delivered', 'b2b'],
            'static_tags' => ['meli_resale', 'b2b'],
            'buying_mode' => 'buy_equals_pay',
        ]);
        $oProb->forceFill(['shipping_raw' => ['order_cost' => 1128.50]])->save();

        $auditUp = $profSvc->auditStaticTagsImpact([
            'period' => 'este_mes',
            'account_id' => (string) $accUpgrade->id,
            'channel' => 'syscom',
        ]);
        $this->assertSame(1, $auditUp['counts']['confidence_upgraded_probable_to_confirmed']);
        $this->assertSame(0, $auditUp['counts']['already_reventa_confirmed']);

        // 3) Envíos compartidos por packs: 2 órdenes convencionales comparten shipping_id con costo $100.00 -> total $100.00 (no $200.00)
        $accPack = $this->createAccount($admin, 'CuentaPackProrate');
        $sharedShipId = 499600099;
        $p1 = $this->createSyscomOrder($accPack, '2000099600000010', $sharedShipId, 1000.00, 600.00, [
            'pack_id' => 'PACK-996',
            'order_items' => [['item' => ['id' => 'MLM-P1', 'seller_sku' => 'SYS-P1'], 'quantity' => 1, 'unit_price' => 1000.00, 'sale_fee' => 150.00]],
        ]);
        $p1->forceFill([
            'seller_shipping_cost' => 100.00,
            'seller_shipping_cost_source' => 'api_costs',
        ])->save();
        $p2 = $this->createSyscomOrder($accPack, '2000099600000011', $sharedShipId, 1000.00, 600.00, [
            'pack_id' => 'PACK-996',
            'order_items' => [['item' => ['id' => 'MLM-P2', 'seller_sku' => 'SYS-P2'], 'quantity' => 1, 'unit_price' => 1000.00, 'sale_fee' => 150.00]],
        ]);
        $p2->forceFill([
            'seller_shipping_cost' => 100.00,
            'seller_shipping_cost_source' => 'api_costs',
        ])->save();

        $auditPack = $profSvc->auditStaticTagsImpact([
            'period' => 'este_mes',
            'account_id' => (string) $accPack->id,
            'channel' => 'syscom',
        ]);
        $dashPack = $profSvc->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $accPack->id,
            'channel' => 'syscom',
        ], $admin)['metrics'];

        $this->assertSame(100.0, (float) $dashPack['total_shipping_fees']);
        $this->assertSame(100.0, (float) $auditPack['after']['shipping_fees']);
        $this->assertSame((float) $dashPack['total_operating_profit_estimated'], (float) $auditPack['after']['operating_profit']);
    }

    public function test_paso_5_9_1_d1_p1_01_contradictory_duplicate_tags_and_probable_reventa_meta_with_positive_sale_fee(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP101');
        $classifier = app(MeliSaleModalityClassifier::class);
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // 1) Etiquetas duplicadas entre raw.tags y raw.static_tags con sale_fee positivo -> pending_classification
        $oDup = $this->createSyscomOrder($acc, '2000099700000001', 499700001, 1200.00, 700.00, [
            'tags' => ['paid', 'delivered', 'meli_resale'],
            'static_tags' => ['meli_resale'],
            'order_items' => [[
                'item' => ['id' => 'MLM-DUP', 'seller_sku' => 'SYS-DUP'],
                'quantity' => 1,
                'unit_price' => 1200.00,
                'sale_fee' => 180.00,
            ]],
        ]);
        $cDup = $classifier->classify($oDup);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION, $cDup['modality']);
        $this->assertSame('contradictory_reventa_signal_and_positive_sale_fee', $cDup['source']);

        // 2) Metadata Reventa PROBABLE en reconciliation + static_tags.meli_resale + sale_fee positivo -> NO silencia contradicción
        $oProbMeta = $this->createSyscomOrder($acc, '2000099700000002', 499700002, 1200.00, 700.00, [
            'static_tags' => ['meli_resale'],
            'order_items' => [[
                'item' => ['id' => 'MLM-PM', 'seller_sku' => 'SYS-PM'],
                'quantity' => 1,
                'unit_price' => 1200.00,
                'sale_fee' => 180.00,
            ]],
        ]);
        $recProb = MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $oProbMeta->id,
            'order_id' => '2000099700000002',
            'reconciliation_status' => 'pending',
            'summary_meta' => [
                'sale_modality' => MeliSaleModalityClassifier::MODALITY_REVENTA,
                'sale_modality_confidence' => MeliSaleModalityClassifier::CONFIDENCE_PROBABLE,
            ],
        ]);
        $cProbMeta = $classifier->classify($oProbMeta, $recProb);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION, $cProbMeta['modality']);

        // 3) Cargo autoritativo real de Billing (CV $45.00) se preserva incluso en modalidad pending_classification
        $this->createBillingEvent($acc, $oDup, 'DUP-REAL-CV', 'commission', 'CHARGE', 'CV', -4500);
        $calcSvc->recalculateForOrder($oDup);
        $rowDup = $profSvc->calculateOrderProfitability($oDup->fresh(['items', 'claims']));
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION, $rowDup['sale_modality']);
        $this->assertSame(45.0, $rowDup['meli_fee']);
        $this->assertNull($rowDup['operating_profit_estimated']);
    }
}
