<?php

namespace Tests\Feature;

use App\Models\FinancialSourceEvent;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliAccountTaxProfile;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\ReturnCase;
use App\Models\User;
use App\Services\Profitability\MeliOrderReconciliationCalculator;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProfitabilitySummaryCommissionIntegrityTest extends TestCase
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
     * Crea una orden Syscom sintética con costo histórico confirmado en syscom_order_raw.
     */
    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        int $shippingId,
        float $grossSale,
        ?float $syscomCost,
        ?float $saleFee,
        ?float $shippingCost,
        string $status = 'paid',
        ?string $folio = 'SYS-SYN-1',
        ?Carbon $createdAt = null,
    ): MeliOrder {
        $raw = [
            'id' => $orderId,
            'status' => $status,
            'total_amount' => $grossSale,
            'currency_id' => 'MXN',
            'shipping' => ['id' => $shippingId],
            'order_items' => [[
                'item' => ['id' => 'MLM'.$orderId, 'seller_sku' => 'SYS-'.$orderId],
                'quantity' => 1,
                'unit_price' => $grossSale,
                'sale_fee' => $saleFee,
            ]],
        ];

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => $status,
            'total_amount' => $grossSale,
            'currency_id' => 'MXN',
            'shipping_id' => $shippingId,
            'shipping_status' => $status === 'paid' ? 'delivered' : 'cancelled',
            'shipping_cost' => $shippingCost,
            'syscom_order_folio' => $folio,
            'syscom_order_synced_at' => $syscomCost !== null ? ($createdAt ?? Carbon::now()->subDays(2)) : null,
            'syscom_order_raw' => $syscomCost !== null ? [
                'totales' => ['total' => $syscomCost],
                'productos' => [['modelo' => 'SYS-'.$orderId, 'cantidad' => 1, 'precio_unitario' => $syscomCost, 'importe' => $syscomCost]],
            ] : null,
            'raw' => $raw,
            'created_at' => $createdAt ?? Carbon::now()->subDays(2),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYS-'.$orderId,
            'title' => 'Cámara Hikvision '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        return $order;
    }

    private function createBillingEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $externalId,
        string $category,
        string $movementType,
        string $subtype,
        int $amountCents,
        string $status = 'reconciled',
        ?string $accountingPeriod = null,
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
            'accounting_period' => $accountingPeriod ?? Carbon::now()->format('Y-m'),
            'observed_at' => Carbon::now(),
            'reconciliation_status' => $status,
            'revision_number' => 1,
            'payload' => ['detail_id' => $externalId],
        ]);
    }

    public function test_cases_a_b_c_d_exact_reconciliation_and_orphan_bonus_protection(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = $this->createAccount($admin, 'CuentaPrincipal');
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // CASO A: venta con información financiera completa (2000019281344266)
        // Venta 1889.22 - Costo 1209.09 - Comision 283.38 - Envio 95.00 = 301.75 op; - (130.29 + 40.72) = 130.74 flujo
        $orderA = $this->createSyscomOrder($account, '2000019281344266', 485520001, 1889.22, 1209.09, 283.38, 95.00, 'paid', 'SYS-A');
        $this->createBillingEvent($account, $orderA, 'A-CV', 'commission', 'CHARGE', 'CV', -28338);
        $this->createBillingEvent($account, $orderA, 'A-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -9500);
        $this->createBillingEvent($account, $orderA, 'A-IVA', 'tax_iva', 'TAX_WITHHOLDING', 'IVA', -13029);
        $this->createBillingEvent($account, $orderA, 'A-ISR', 'tax_isr', 'TAX_WITHHOLDING', 'ISR', -4072);
        $calcSvc->recalculateForOrder($orderA);

        $rowA = $profSvc->calculateOrderProfitability($orderA->fresh(['items', 'claims']));
        $this->assertSame(301.75, $rowA['operating_profit_estimated']);
        $this->assertSame(130.74, $rowA['net_profit']);
        $this->assertTrue($rowA['is_verified_operating']);
        $this->assertTrue($rowA['is_commission_eligible']);

        // CASO B: venta con retenciones desconocidas (2000019338518478)
        // Venta 783.54 - Costo 133.70 - Comision 105.78 - Envio 152.00 = 392.06 op; IVA/ISR desconocidos -> flujo NULL
        $orderB = $this->createSyscomOrder($account, '2000019338518478', 485520002, 783.54, 133.70, 105.78, 152.00, 'paid', 'SYS-B');
        $this->createBillingEvent($account, $orderB, 'B-CV', 'commission', 'CHARGE', 'CV', -10578);
        $this->createBillingEvent($account, $orderB, 'B-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -15200);
        $calcSvc->recalculateForOrder($orderB);

        $rowB = $profSvc->calculateOrderProfitability($orderB->fresh(['items', 'claims']));
        $this->assertSame(392.06, $rowB['operating_profit_estimated']);
        $this->assertNull($rowB['iva_fee']);
        $this->assertNull($rowB['isr_fee']);
        $this->assertNull($rowB['taxes_fee']);
        $this->assertNull($rowB['net_profit']);
        $this->assertTrue($rowB['is_verified_operating']);

        // CASO C: cancelación con cargos compensados (2000019386562766) -> cargos netos $0.00 pero costo/recuperación pendiente
        $orderC = $this->createSyscomOrder($account, '2000019386562766', 485520003, 1500.00, 900.00, 197.60, 95.00, 'cancelled', 'SYS-C');
        $this->createBillingEvent($account, $orderC, 'C-CV', 'commission', 'CHARGE', 'CV', -19760);
        $this->createBillingEvent($account, $orderC, 'C-BV', 'commission', 'BONUS', 'BV', 19760);
        $this->createBillingEvent($account, $orderC, 'C-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -9500);
        $this->createBillingEvent($account, $orderC, 'C-BXD', 'shipping_bonus', 'BONUS', 'BXD', 9500);
        $this->createBillingEvent($account, $orderC, 'C-IVA-O', 'tax_iva', 'TAX_WITHHOLDING', 'IVA', -11850);
        $this->createBillingEvent($account, $orderC, 'C-IVA-R', 'tax_iva', 'TAX_REFUND', 'IVA', 11850);
        $this->createBillingEvent($account, $orderC, 'C-ISR-O', 'tax_isr', 'TAX_WITHHOLDING', 'ISR', -3703);
        $this->createBillingEvent($account, $orderC, 'C-ISR-R', 'tax_isr', 'TAX_REFUND', 'ISR', 3703);
        $calcSvc->recalculateForOrder($orderC);

        $rowC = $profSvc->calculateOrderProfitability($orderC->fresh(['items', 'claims']));
        $this->assertTrue($rowC['is_cancelled_or_returned']);
        $this->assertSame(0.0, $rowC['commission_net']);
        $this->assertNull($rowC['operating_profit_estimated']);
        $this->assertNull($rowC['net_profit']);
        $this->assertFalse($rowC['is_commission_eligible']);

        // CASO D: bonificaciones SIN cargos originales (2000019391108934)
        // Aunque el status local fuera 'paid', una bonificación huérfana JAMÁS puede inflar utilidad ni base elegible
        $orderD = $this->createSyscomOrder($account, '2000019391108934', 485520004, 1200.00, 700.00, 0.0, 95.00, 'paid', 'SYS-D');
        $this->createBillingEvent($account, $orderD, 'D-BV', 'commission', 'BONUS', 'BV', 15757);
        $this->createBillingEvent($account, $orderD, 'D-BXD', 'shipping_bonus', 'BONUS', 'BXD', 9500);
        $resD = $calcSvc->recalculateForOrder($orderD);

        $this->assertTrue($resD['reconciliation']->has_incomplete_source_data);
        $this->assertNotSame('platform_reconciled', $resD['reconciliation']->reconciliation_status);
        $this->assertTrue((bool) ($resD['reconciliation']->summary_meta['has_orphan_bonus_without_original_charge'] ?? false));

        $rowD = $profSvc->calculateOrderProfitability($orderD->fresh(['items', 'claims']));
        $this->assertTrue($rowD['has_orphan_bonus_without_original_charge']);
        $this->assertNull($rowD['operating_profit_estimated']);
        $this->assertNull($rowD['net_profit']);
        $this->assertFalse($rowD['is_verified_operating']);
        $this->assertFalse($rowD['is_commission_eligible']);
        $this->assertContains('orphan_bonus_without_original_charge', $rowD['commission_exclusion_reasons']);
    }

    public function test_p0_01_and_p0_02_exact_cents_reconciliation_bridge_and_separated_cashflow_coverage(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = $this->createAccount($admin, 'CuentaPrincipal');
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // Orden 1: activa con impuestos reales (entra a utilidad operativa Y a flujo neto)
        $o1 = $this->createSyscomOrder($account, '2000080100000001', 488010001, 1889.22, 1209.09, 283.38, 95.00, 'paid', 'SYS-01');
        $this->createBillingEvent($account, $o1, 'O1-CV', 'commission', 'CHARGE', 'CV', -28338);
        $this->createBillingEvent($account, $o1, 'O1-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -9500);
        $this->createBillingEvent($account, $o1, 'O1-IVA', 'tax_iva', 'TAX_WITHHOLDING', 'IVA', -13029);
        $this->createBillingEvent($account, $o1, 'O1-ISR', 'tax_isr', 'TAX_WITHHOLDING', 'ISR', -4072);
        $calcSvc->recalculateForOrder($o1);

        // Orden 2: activa SIN perfil fiscal (entra a utilidad operativa, EXCLUIDA de flujo neto)
        $o2 = $this->createSyscomOrder($account, '2000080100000002', 488010002, 783.54, 133.70, 105.78, 152.00, 'paid', 'SYS-02');
        $this->createBillingEvent($account, $o2, 'O2-CV', 'commission', 'CHARGE', 'CV', -10578);
        $this->createBillingEvent($account, $o2, 'O2-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -15200);
        $calcSvc->recalculateForOrder($o2);

        // Orden 3: activa bloqueada por eventos ambiguos (unclassified_events) con resultado aritmético de -$69.25!
        // 500.00 - 400.00 - 74.25 - 95.00 = -69.25 -> reproduce exactamente la causa raíz del puente de $69.25!
        $o3 = $this->createSyscomOrder($account, '2000080100000003', 488010003, 500.00, 400.00, 74.25, 95.00, 'paid', 'SYS-03');
        $this->createBillingEvent($account, $o3, 'O3-CV', 'commission', 'CHARGE', 'CV', -7425);
        $this->createBillingEvent($account, $o3, 'O3-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -9500);
        $this->createBillingEvent($account, $o3, 'O3-TAX-AMB', 'unclassified', 'TAX_WITHHOLDING', 'OTHER', -5000, 'unclassified');
        $calcSvc->recalculateForOrder($o3);

        $summary = $profSvc->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $account->id,
            'channel' => 'syscom',
        ], $admin);

        $m = $summary['metrics'];
        $opRec = $m['operating_reconciliation'];
        $opCov = $m['coverage']['operating'];
        $cfCov = $m['coverage']['cashflow'];

        // 1) Cuadre EXACTO al centavo sobre el universo calculable (o1 + o2): 301.75 + 392.06 = 693.81
        $this->assertSame(0, $opRec['formula_delta_cents']);
        $this->assertSame(693.81, $m['total_operating_profit_estimated']);
        $this->assertSame(2, $opRec['calculable_orders_count']);
        $this->assertSame(1, $opRec['excluded_orders_count']);

        // 2) Puente explícito de exactamente +$69.25 frente a la resta de las 3 activas (693.81 - 624.56 = 69.25)
        $this->assertTrue($opRec['has_bridge_difference']);
        $this->assertSame(624.56, $opRec['active_arithmetic_operating_profit']);
        $this->assertSame(69.25, $opRec['bridge_amount']);
        $this->assertSame(6925, $opRec['bridge_cents']);
        $this->assertArrayHasKey('reconciliation_unclassified_events', $opRec['exclusion_reasons']);

        // 3) Separación de cobertura de Flujo Neto (solo 1 de 3 activas tiene retenciones reales)
        $this->assertSame(2, $opCov['included_count']);
        $this->assertSame(1, $opCov['excluded_count']);
        $this->assertSame(1, $cfCov['included_count']);
        $this->assertSame(2, $cfCov['excluded_count']);
        $this->assertTrue($cfCov['is_partial']);
        $this->assertNotNull($cfCov['warning']);
        // En el subconjunto fiscal (solo o1): 301.75 - 171.01 = 130.74 exacto
        $this->assertSame(301.75, $cfCov['operating_profit_subset']);
        $this->assertSame(171.01, $cfCov['taxes_subset']);
        $this->assertSame(130.29, $cfCov['iva_subset']);
        $this->assertSame(40.72, $cfCov['isr_subset']);
        $this->assertSame(130.74, $cfCov['net_cashflow_subset']);
        $this->assertSame(130.74, $m['total_net_profit']);
    }

    public function test_confirmed_zero_tax_profile_and_three_commission_bases_with_negative_remainders(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = $this->createAccount($admin, 'CuentaZeroTax');
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // Retenciones confirmadas en cero (perfil fiscal exento / 0%)
        MeliAccountTaxProfile::query()->create([
            'meli_account_id' => $account->id,
            'enabled' => true,
            'effective_from' => Carbon::now()->subMonth()->toDateString(),
            'effective_to' => null,
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 0.0,
            'income_tax_withholding_rate' => 0.0,
        ]);

        // Orden con utilidad operativa de $100.00 (venta 1000, costo 700, comisión 150, envío 50)
        $o1 = $this->createSyscomOrder($account, '2000080200000001', 488020001, 1000.00, 700.00, 150.00, 50.00, 'paid', 'SYS-Z1');
        $this->createBillingEvent($account, $o1, 'Z1-CV', 'commission', 'CHARGE', 'CV', -15000);
        $this->createBillingEvent($account, $o1, 'Z1-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -5000);
        $calcSvc->recalculateForOrder($o1);

        // 1) Base predeterminada: operating_profit (elegible = $100.00, 10% -> comisión $10.00, remanente $90.00)
        $sOp = $profSvc->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $account->id,
            'commission_pct' => 10,
        ], $admin);

        $this->assertSame(0.0, $sOp['metrics']['total_taxes_fees']);
        $this->assertSame(100.0, $sOp['metrics']['total_operating_profit_estimated']);
        $this->assertSame(100.0, $sOp['metrics']['total_net_profit']);
        $this->assertSame('operating_profit', $sOp['metrics']['commission']['base']);
        $this->assertFalse($sOp['metrics']['commission']['is_referential_only']);
        $this->assertSame(10.0, $sOp['metrics']['commission']['user_amount']);
        $this->assertSame(90.0, $sOp['metrics']['commission']['company_amount']);

        // 2) Base sales al 15% sobre $1000 = $150.00 -> remanente NEGATIVO (-$50.00) NO ocultado!
        $sSales = $profSvc->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $account->id,
            'commission_base' => 'sales',
            'commission_pct' => 15,
        ], $admin);

        $this->assertSame('sales', $sSales['metrics']['commission']['base']);
        $this->assertSame(150.0, $sSales['metrics']['commission']['user_amount']);
        $this->assertSame(-50.0, $sSales['metrics']['commission']['company_amount']);
        $this->assertNotNull($sSales['metrics']['commission']['warning']);

        // 3) Base profit (flujo neto) al 20% sobre $100 = $20.00 -> remanente $80.00
        $sProfit = $profSvc->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $account->id,
            'commission_base' => 'profit',
            'commission_pct' => 20,
        ], $admin);

        $this->assertSame('profit', $sProfit['metrics']['commission']['base']);
        $this->assertSame(20.0, $sProfit['metrics']['commission']['user_amount']);
        $this->assertSame(80.0, $sProfit['metrics']['commission']['company_amount']);
    }

    public function test_p0_04_disjoint_verified_vs_estimated_losses_cross_month_and_partial_recovery(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = $this->createAccount($admin, 'CuentaDesglose');
        $calcSvc = app(MeliOrderReconciliationCalculator::class);
        $profSvc = app(ProfitabilityService::class);

        // Orden 1: Verificada con ganancia (+$200.00)
        $oVerifWin = $this->createSyscomOrder($account, '2000080300000001', 488030001, 1000.00, 600.00, 150.00, 50.00, 'paid', 'SYS-V1');
        $this->createBillingEvent($account, $oVerifWin, 'V1-CV', 'commission', 'CHARGE', 'CV', -15000);
        $this->createBillingEvent($account, $oVerifWin, 'V1-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -5000);
        $calcSvc->recalculateForOrder($oVerifWin);

        // Orden 2: Verificada con PÉRDIDA operativa (-$50.00)
        $oVerifLoss = $this->createSyscomOrder($account, '2000080300000002', 488030002, 500.00, 400.00, 75.00, 75.00, 'paid', 'SYS-V2');
        $this->createBillingEvent($account, $oVerifLoss, 'V2-CV', 'commission', 'CHARGE', 'CV', -7500);
        $this->createBillingEvent($account, $oVerifLoss, 'V2-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -7500);
        $calcSvc->recalculateForOrder($oVerifLoss);

        // Orden 3: Solo estimada (sin evidencia ML -> hipótesis 15%, con pérdida estimada -$30.00)
        // Envío confirmado por Billing CXD $50.00, pero comisión es hipótesis 15% ($60.00) -> NO verificada
        $oEst = $this->createSyscomOrder($account, '2000080300000003', 488030003, 400.00, 320.00, null, 50.00, 'paid', 'SYS-E3');
        $this->createBillingEvent($account, $oEst, 'E3-CXD', 'shipping_outbound', 'CHARGE', 'CXD', -5000);
        $calcSvc->recalculateForOrder($oEst);

        // Orden 4: Devolución entre meses con recuperación parcial de mercancía
        $oCrossMonth = $this->createSyscomOrder(
            $account,
            '2000080300000004',
            488030004,
            1200.00,
            800.00,
            180.00,
            95.00,
            'cancelled',
            'SYS-CM4',
            Carbon::now()->startOfMonth()->addDay(),
        );
        $this->createBillingEvent($account, $oCrossMonth, 'CM-CV', 'commission', 'CHARGE', 'CV', -18000, 'reconciled', Carbon::now()->format('Y-m'));
        $this->createBillingEvent($account, $oCrossMonth, 'CM-BV', 'commission', 'BONUS', 'BV', 18000, 'reconciled', Carbon::now()->addMonth()->format('Y-m'));
        $calcSvc->recalculateForOrder($oCrossMonth);

        ReturnCase::query()->create([
            'case_key' => 'RC-2000080300000004',
            'meli_account_id' => $account->id,
            'meli_order_id' => $oCrossMonth->id,
            'order_id' => '2000080300000004',
            'channel' => 'syscom',
            'status' => 'received_inspected',
            'logistic_status' => 'delivered',
            'inspection_status' => 'partially_damaged',
            'ml_financial_status' => 'refunded',
        ]);

        $summary = $profSvc->getSummary([
            'period' => 'este_mes',
            'account_id' => (string) $account->id,
        ], $admin);

        $pb = $summary['metrics']['profit_breakdown'];

        // Verificada (+200 - 50 = +150) y Estimada (400 - 320 - 60 - 50 = -30) son DISJUNTAS y suman exacto +120
        $this->assertSame(150.0, $pb['operating_profit_verified']['amount']);
        $this->assertSame(2, $pb['operating_profit_verified']['orders_count']);
        $this->assertSame(-30.0, $pb['operating_profit_estimated_only']['amount']);
        $this->assertSame(1, $pb['operating_profit_estimated_only']['orders_count']);
        $this->assertSame(120.0, $pb['operating_profit_total']['amount']);
        $this->assertSame(3, $pb['operating_profit_total']['orders_count']);

        // Pérdidas confirmadas (50 de V2) y estimadas (30 de E3) + devolución pendiente (CM4)
        $this->assertGreaterThanOrEqual(50.0, $pb['confirmed_losses']['amount']);
        $this->assertSame(30.0, $pb['estimated_losses']['amount']);
        $this->assertSame(1, $pb['returns_pending_determination']['orders_count']);
        $this->assertSame(1200.0, $pb['returns_pending_determination']['gross_amount']);

        // Devolución cross-month detectada
        $this->assertSame(1, $summary['metrics']['data_quality']['ledger_cross_month_orders_count']);
    }

    public function test_p0_06_account_isolation_channel_separation_csv_consistency_cache_and_flags(): void
    {
        // 20) Todas las banderas financieras restringidas permanecen en false
        $this->assertFalse((bool) config('profitability.official_settlements_enabled', false));
        $this->assertFalse((bool) config('profitability.mp_import_enabled', false));
        $this->assertFalse((bool) config('profitability.return_restock_enabled', false));
        $this->assertFalse((bool) config('profitability.tax_repair_enabled', false));

        $admin = User::factory()->create(['role' => 'admin']);
        $opsUser = User::factory()->create(['role' => 'operations']);
        $acc1 = $this->createAccount($opsUser, 'CuentaUno');
        $acc2 = $this->createAccount($admin, 'CuentaDos');

        // Syscom con folio + Syscom sin folio (clasificado por catálogo/SKU -> explica diferencia 64 vs 65)
        $this->createSyscomOrder($acc1, '2000080400000001', 488040001, 1000.00, 600.00, 150.00, 50.00, 'paid', 'SYS-F1');
        $this->createSyscomOrder($acc1, '2000080400000002', 488040002, 800.00, 500.00, 120.00, 50.00, 'paid', null);

        // Llanta en Cuenta 1
        Llanta::query()->create([
            'sku' => 'LL-205-55-16',
            'marca' => 'Michelin',
            'medida' => '205/55R16',
            'descripcion' => 'Llanta 205/55R16 Michelin',
            'costo' => 1100.00,
            'precio_ML' => 1800.00,
            'MLM' => 'MLM-LL-1',
            'stock' => 10,
        ]);
        $tireOrder = MeliOrder::query()->create([
            'meli_account_id' => $acc1->id,
            'order_id' => '2000080400000003',
            'status' => 'paid',
            'total_amount' => 1800.00,
            'currency_id' => 'MXN',
            'shipping_id' => 488040003,
            'shipping_status' => 'delivered',
            'shipping_cost' => 100.00,
            'raw' => ['id' => '2000080400000003', 'status' => 'paid', 'total_amount' => 1800.00, 'order_items' => [['item' => ['id' => 'MLM-LL-1', 'seller_sku' => 'LL-205-55-16'], 'quantity' => 1, 'unit_price' => 1800.00, 'sale_fee' => 270.00]]],
            'created_at' => Carbon::now()->subDays(2),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $tireOrder->id,
            'item_id' => 'MLM-LL-1',
            'sku' => 'LL-205-55-16',
            'title' => 'Llanta 205/55R16 Michelin',
            'quantity' => 1,
            'unit_price' => 1800.00,
        ]);

        // Orden en Cuenta 2 (aislada de opsUser)
        $this->createSyscomOrder($acc2, '2000080400000004', 488040004, 2000.00, 1200.00, 300.00, 95.00, 'paid', 'SYS-F2');

        $profSvc = app(ProfitabilityService::class);

        // 16) Aislamiento entre cuentas: opsUser solo ve Cuenta 1 (2 Syscom + 1 Llanta)
        $opsSummary = $profSvc->getSummary(['period' => 'este_mes', 'channel' => 'syscom'], $opsUser);
        $this->assertSame(2, $opsSummary['metrics']['total_orders_count']);
        $this->assertSame(1, $opsSummary['metrics']['data_quality']['syscom_with_folio_count']);
        $this->assertSame(1, $opsSummary['metrics']['data_quality']['syscom_without_folio_count']);

        // 17) Separación Syscom vs Llantas
        $llantasSummary = $profSvc->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc1->id, 'channel' => 'llantas'], $admin);
        $this->assertSame(1, $llantasSummary['metrics']['total_orders_count']);
        $this->assertSame(1800.0, $llantasSummary['metrics']['total_sales_net']);

        // 19) Compatibilidad con caché P0.2: cambiar commission_base y commission_pct reutiliza caché en O(1)
        DB::enableQueryLog();
        DB::flushQueryLog();
        $cachedCall = $profSvc->getSummary([
            'period' => 'este_mes',
            'channel' => 'syscom',
            'commission_base' => 'sales',
            'commission_pct' => 5,
        ], $opsUser);
        $queriesUsed = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(25, $queriesUsed);
        $this->assertSame(90.0, $cachedCall['metrics']['commission']['user_amount']); // 5% de 1800.00

        // 18) Consistencia entre dashboard y exportación CSV
        $csvRes = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=este_mes&account_id='.$acc1->id.'&channel=syscom&commission_base=operating_profit&commission_pct=10');
        $csvRes->assertOk();
        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString('Cobertura Utilidad Operativa', $csvContent);
        $this->assertStringContainsString('Cobertura Flujo Neto', $csvContent);
        $this->assertStringContainsString('Base Elegible para Comisiones', $csvContent);
        $this->assertStringContainsString('Ordenes Syscom con folio / sin folio', $csvContent);
    }
}
