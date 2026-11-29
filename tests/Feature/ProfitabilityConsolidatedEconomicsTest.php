<?php

namespace Tests\Feature;

use App\Contracts\Profitability\MercadoPagoReportImporterContract;
use App\Models\FinancialSourceEvent;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\ReturnCase;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseMovement;
use App\Models\User;
use App\Services\Profitability\AccountingPeriodSummaryService;
use App\Services\Profitability\OrderConsolidatedEconomicsService;
use App\Services\Profitability\ProfitabilityService;
use App\Services\Profitability\ReturnCaseService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityConsolidatedEconomicsTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        $user->role = User::ROLE_ADMIN;
        $user->save();

        return $user;
    }

    private function createAccount(User $owner, string $nickname): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $owner->id,
            'meli_user_id' => (string) random_int(100000000, 999999999),
            'nickname' => $nickname,
            'access_token' => 'TOK_'.uniqid(),
            'refresh_token' => 'REF_'.uniqid(),
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);
    }

    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        ?float $syscomCost,
        string $status = 'paid',
        ?string $shippingId = null,
        ?Carbon $createdAt = null,
        array $payments = [],
    ): MeliOrder {
        $dt = $createdAt ?? now();
        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => $status,
            'shipping_id' => $shippingId,
            'shipping_status' => $status === 'cancelled' ? 'returned' : 'delivered',
            'syscom_order_folio' => $syscomCost !== null ? ('SYS-'.$orderId) : null,
            'syscom_order_raw' => $syscomCost !== null ? ['resumen' => ['total' => $syscomCost]] : null,
            'raw' => [
                'id' => (int) $orderId,
                'status' => $status,
                'currency_id' => 'MXN',
                'total_amount' => $grossSale,
                'date_created' => $dt->toIso8601String(),
                'payments' => $payments,
            ],
            'created_at' => $dt,
            'updated_at' => $dt,
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYSCOM-'.$orderId,
            'title' => 'Equipo Syscom '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        return $order;
    }

    public function test_consolidated_order_handles_partial_refund_multiple_payments_and_unconfirmed_refund(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccount($admin, 'CuentaCons1');
        $prof = app(ProfitabilityService::class);

        // 1) Estado refunded SIN importe confirmado -> pending_reasons incluye pendiente_conciliacion_efectivo
        $ordUnconf = $this->createSyscomOrder($account, '9300000001', 2000.00, 1100.00, 'cancelled');
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordUnconf->id,
            'order_id' => $ordUnconf->order_id,
            'reconciliation_status' => 'return_pending_physical',
            'return_status' => 'refunded_pending_physical',
            'money_status' => 'refunded',
            'commission_original_cents' => 30000,
            'commission_bonus_cents' => 30000,
            'commission_net_cents' => 0,
            'shipping_outbound_cents' => 15000,
            'shipping_bonus_cents' => 15000,
            'tax_iva_original_cents' => 16000,
            'tax_iva_refunded_cents' => 16000,
        ]);
        $rowUnconf = $prof->calculateOrderProfitability($ordUnconf->fresh(['items', 'claims']));
        $cUnconf = $rowUnconf['consolidated'];
        $this->assertNull($cUnconf['buyer_refund_confirmed_cents']);
        $this->assertNull($cUnconf['operating_profit_reconciled_cents']);
        $this->assertNull($cUnconf['reconciled_cashflow_cents']);
        $this->assertContains(OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO, $cUnconf['pending_reasons']);
        $this->assertContains(OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_DEVOLUCION, $cUnconf['pending_reasons']);

        // 2) Reembolso parcial con múltiples pagos ($500 + $300 = $800 de $2000) -> net_sale_revenue = $1200
        $ordPartial = $this->createSyscomOrder($account, '9300000002', 2000.00, 1000.00, 'paid', null, now(), [
            ['id' => 'P1', 'transaction_amount_refunded' => 500.00],
            ['id' => 'P2', 'transaction_amount_refunded' => 300.00],
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordPartial->id,
            'order_id' => $ordPartial->order_id,
            'reconciliation_status' => 'platform_reconciled',
            'return_status' => 'none',
            'money_status' => 'refunded',
            'commission_original_cents' => 20000,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 20000,
            'shipping_outbound_cents' => 10000,
            'shipping_bonus_cents' => 0,
            'tax_iva_original_cents' => 10000,
            'tax_iva_refunded_cents' => 0,
            'summary_meta' => [
                'shipping_outbound_source' => 'ml_billing_cxd_authoritative',
                'cash_settlement_confirmed' => true,
            ],
        ]);

        $rowPartial = $prof->calculateOrderProfitability($ordPartial->fresh(['items', 'claims']));
        $cPartial = $rowPartial['consolidated'];
        $this->assertSame(200000, $cPartial['original_sale_cents']);
        $this->assertSame(80000, $cPartial['buyer_refund_confirmed_cents']);
        $this->assertSame(120000, $cPartial['net_sale_revenue_cents']);
        // Utilidad operativa = 1200 - 1000 (costo) - 200 (com) - 100 (env) = -100 (IVA 100 NO entra en utilidad operativa!)
        $this->assertSame(-10000, $cPartial['operating_profit_reconciled_cents']);
        // Flujo efectivo conciliado requiere evidencia de liquidación (-100 - 100 IVA = -200)
        $this->assertSame(-20000, $cPartial['reconciled_cashflow_cents']);
        $this->assertSame(OrderConsolidatedEconomicsService::QUALITY_CONCILIADA, $cPartial['quality_state']);

        // 3) Sin evidencia de liquidación de efectivo -> utilidad operativa puede calcularse, pero flujo efectivo conciliado = null
        $recNoCash = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $ordPartial->id)->firstOrFail();
        $recNoCash->forceFill(['summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative']])->save();
        $rowNoCash = $prof->calculateOrderProfitability($ordPartial->fresh(['items', 'claims']));
        $this->assertSame(-10000, $rowNoCash['consolidated']['operating_profit_reconciled_cents']);
        $this->assertNull($rowNoCash['consolidated']['reconciled_cashflow_cents']);
        $this->assertSame(-20000, $rowNoCash['consolidated']['estimated_cashflow_cents']);
        $this->assertSame(OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO, $rowNoCash['consolidated']['quality_state']);
    }

    public function test_two_return_cases_same_order_no_platform_double_count_and_asset_excluded_from_cashflow(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccount($admin, 'CuentaTwoCases');
        $rcSvc = app(ReturnCaseService::class);
        $prof = app(ProfitabilityService::class);

        $order = $this->createSyscomOrder($account, '9300000010', 2000.00, 1000.00, 'cancelled', null, now(), [
            ['id' => 'P10', 'transaction_amount_refunded' => 2000.00],
        ]);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'reconciliation_status' => 'return_pending_physical',
            'return_status' => 'refunded_pending_physical',
            'money_status' => 'refunded',
            'commission_original_cents' => 30000,
            'commission_bonus_cents' => 30000,
            'commission_net_cents' => 0,
            'shipping_outbound_cents' => 15000,
            'shipping_bonus_cents' => 0, // Envío ida $150 NO bonificado -> debe contarse UNA SOLA VEZ!
            'tax_iva_original_cents' => 16000,
            'tax_iva_refunded_cents' => 16000,
            'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative'],
        ]);

        // Expediente 1: Syscom reembolso parcial ($400 en nota de crédito aplicada, NO efectivo)
        $c1 = $rcSvc->openOrSyncFromOrder($order, 'CL-2A', 'RT-2A', $admin);
        $i1 = $c1->items->first();
        $rcSvc->registerPhysicalReceipt($c1, [$i1->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateSyscomRma($c1, ['syscom_rma_folio' => 'RMA-2A', 'syscom_request_status' => 'requested'], $admin);
        $rcSvc->updateSyscomRma($c1, ['syscom_request_status' => 'shipped_to_provider'], $admin);
        $rcSvc->updateSyscomRma($c1, ['syscom_request_status' => 'approved_partial'], $admin);
        $rcSvc->recordMovement($c1, [
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE,
            'amount' => 400.00,
            'settlement_status' => ReturnCaseMovement::SETTLEMENT_APPLIED,
            'reason' => 'Nota de crédito parcial aplicada en cuenta Syscom',
        ], $admin);

        // Expediente 2: segunda devolución con mercancía parcialmente recuperable ($300 activo)
        $c2 = $rcSvc->openOrSyncFromOrder($order, 'CL-2B', 'RT-2B', $admin);
        $i2 = $c2->items->first();
        $rcSvc->registerPhysicalReceipt($c2, [$i2->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($c2, $i2, [
            'physical_condition' => ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO,
            'recoverable_value' => 300.00,
            'inspection_evidence' => 'Pieza recuperable con descuento',
        ], $admin);

        $row = $prof->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $cons = $row['consolidated'];

        $this->assertSame(2, $cons['return_cases_count']);
        // Envío ML contado UNA SOLA VEZ ($150, NO $300!)
        $this->assertSame(15000, $cons['ml_logistic_net_cents']);
        $this->assertSame(40000, $cons['provider_monetary_recoveries_cents']);
        $this->assertSame(30000, $cons['recoverable_merchandise_asset_cents']);
        // Utilidad operativa = 0 (venta neta) - 1000 (costo) - 0 (com) - 150 (envío) + 400 (NC) + 300 (activo) = -450
        $this->assertSame(-45000, $cons['operating_profit_reconciled_cents']);
        // Flujo de efectivo conciliado es NULL porque la NC ($400) no fue efectivo depositado!
        $this->assertNull($cons['reconciled_cashflow_cents']);
    }

    public function test_november_adjustments_for_october_sales_and_subsequent_provider_recovery(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccount($admin, 'CuentaPeriodos');
        $rcSvc = app(ReturnCaseService::class);

        $octDate = Carbon::parse('2026-10-20 12:00:00');
        $octOrder = $this->createSyscomOrder($account, '9300000020', 2500.00, 1500.00, 'cancelled', null, $octDate);

        // Bonificación de noviembre (2026-11) correspondiente a venta de octubre (2026-10)
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $octOrder->id,
            'order_id' => $octOrder->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:BV-NOV-1',
            'idempotency_key' => hash('sha256', 'bv-nov-1'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'commission',
            'movement_type' => 'BONUS',
            'movement_subtype' => 'BV',
            'amount_cents' => 37500,
            'raw_amount_cents' => 37500,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => Carbon::parse('2026-11-05 10:00:00'),
            'accounting_period' => '2026-11',
            'observed_at' => Carbon::parse('2026-11-05 10:05:00'),
            'reconciliation_status' => 'reconciled',
        ]);

        // Recuperación posterior de Syscom en noviembre para venta de octubre
        $case = $rcSvc->openOrSyncFromOrder($octOrder, 'CL-OCT', 'RT-OCT', $admin);
        $rcSvc->recordMovement($case, [
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_REFUND,
            'amount' => 1500.00,
            'settlement_status' => ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED,
            'occurred_at' => '2026-11-12 15:00:00',
            'reason' => 'Reembolso Syscom recibido en noviembre por venta de octubre',
        ], $admin);

        $periodSvc = app(AccountingPeriodSummaryService::class);
        $novSummary = $periodSvc->summarizePeriod('2026-11', $account->id);

        $this->assertFalse($novSummary['is_monthly_close_enabled']);
        $this->assertSame(0, $novSummary['sales_originated_in_period']['orders_count']);
        $this->assertSame(375.0, $novSummary['adjustments_booked_in_period']['amount']);
        $this->assertSame(375.0, $novSummary['prior_sales_bonuses_in_period']['amount']);
        $this->assertSame(['9300000020'], $novSummary['prior_sales_bonuses_in_period']['order_ids']);
        $this->assertSame(1500.0, $novSummary['subsequent_provider_recoveries_in_period']['amount']);
    }

    public function test_dashboard_and_csv_consolidated_readonly_coverage_shared_shipping_and_mp_contract(): void
    {
        $admin = $this->createAdmin();
        $acc1 = $this->createAccount($admin, 'CuentaDash1');
        $acc2 = $this->createAccount($admin, 'CuentaDash2');

        // 2 órdenes Syscom compartiendo shipping_id en acc1 + 1 orden Llantas en acc2
        $o1 = $this->createSyscomOrder($acc1, '9300000031', 1500.00, 900.00, 'paid', 'SHP-9300');
        $o2 = $this->createSyscomOrder($acc1, '9300000032', 1500.00, null, 'paid', 'SHP-9300'); // costo desconocido -> incompleta!

        $llanta = Llanta::query()->create([
            'sku' => 'LL-9300000033',
            'marca' => 'TEST',
            'descripcion' => 'Llanta Cons',
            'medida' => '205/55R16',
            'costo' => 800.00,
            'precio_venta' => 1400.00,
            'stock' => 10,
        ]);
        $o3 = MeliOrder::query()->create([
            'meli_account_id' => $acc2->id,
            'order_id' => '9300000033',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9300000033, 'status' => 'paid', 'total_amount' => 1400.00, 'currency_id' => 'MXN'],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $o3->id,
            'item_id' => 'MLM9300000033',
            'sku' => $llanta->sku,
            'title' => 'Llanta Cons',
            'quantity' => 1,
            'unit_price' => 1400.00,
        ]);

        // Verificar dashboard y CSV estrictamente solo lectura (0 HTTP, 0 escrituras) y cobertura visible
        $this->actingAs($admin);
        Http::fake(function () {
            $this->fail('Dashboard y CSV no deben ejecutar llamadas HTTP externas.');
        });
        $writeQueries = 0;
        DB::listen(function ($q) use (&$writeQueries): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) {
                $writeQueries++;
            }
        });

        $resp = $this->get('/rentabilidad-comisiones?period=hoy&account_id='.$acc1->id);
        $resp->assertStatus(200);
        $resp->assertInertia(fn ($page) => $page
            ->component('Profitability/Index')
            ->where('metrics.consolidated.all.total_orders_count', 2)
            ->where('metrics.consolidated.all.has_incomplete_orders', true)
            ->where('metrics.consolidated.syscom.total_orders_count', 2)
            ->where('metrics.consolidated.llantas.total_orders_count', 0)
        );

        $csv = $this->get('/rentabilidad-comisiones/export?period=hoy&account_id='.$acc1->id);
        $csv->assertStatus(200);
        $csvBody = $csv->streamedContent();
        $this->assertStringContainsString('Estado Calidad Economica', $csvBody);
        $this->assertStringContainsString('Utilidad Operativa Conciliada (MXN)', $csvBody);
        $this->assertStringContainsString('9300000031', $csvBody);
        $this->assertStringNotContainsString('9300000033', $csvBody); // Aislamiento cuenta

        $this->assertSame(0, $writeQueries);

        // Verificar existencia del contrato de Mercado Pago (solo contrato, sin implementación aún)
        $this->assertTrue(interface_exists(MercadoPagoReportImporterContract::class));
    }
}
