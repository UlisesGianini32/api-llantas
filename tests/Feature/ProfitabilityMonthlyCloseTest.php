<?php

namespace Tests\Feature;

use App\Models\CommissionPayment;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MonthlyClose;
use App\Models\MonthlyCloseAdjustment;
use App\Models\ReturnCase;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseMovement;
use App\Models\User;
use App\Contracts\Profitability\MercadoPagoReportImporterContract;
use App\Services\Profitability\CommissionRuleService;
use App\Services\Profitability\MercadoPagoReportImporterService;
use App\Services\Profitability\MonthlyCloseService;
use App\Services\Profitability\ReturnCaseService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Tests\TestCase;

class ProfitabilityMonthlyCloseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Esta suite valida el flujo completo cuando las banderas administrativas están habilitadas explícitamente.
        config()->set('profitability.official_settlements_enabled', true);
        config()->set('profitability.mp_import_enabled', true);
    }

    private function createUser(string $role = User::ROLE_ADMIN, string $name = 'Admin'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function createAccount(User $owner, string $nickname = 'CuentaCierre1'): MeliAccount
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

    /**
     * Crea una orden Syscom sintética con reconciliación opcional.
     */
    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        float $syscomCost,
        Carbon $createdAt,
        bool $reconciled = true,
        int $commNetCents = 20000,
        int $shipOutCents = 10000,
        array $payments = [],
        string $status = 'paid',
        string $moneyStatus = 'settled',
    ): MeliOrder {
        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => $status,
            'shipping_id' => '45'.$orderId,
            'shipping_status' => $status === 'cancelled' ? 'returned' : 'delivered',
            'syscom_order_folio' => 'SYS-'.$orderId,
            'syscom_order_raw' => ['resumen' => ['total' => $syscomCost]],
            'raw' => [
                'id' => (int) $orderId,
                'status' => $status,
                'currency_id' => 'MXN',
                'total_amount' => $grossSale,
                'date_created' => $createdAt->toIso8601String(),
                'payments' => $payments,
            ],
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYSCOM-'.$orderId,
            'title' => 'Equipo Syscom '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        if ($reconciled) {
            MeliOrderFinancialReconciliation::query()->create([
                'meli_account_id' => $account->id,
                'meli_order_id' => $order->id,
                'order_id' => $order->order_id,
                'reconciliation_status' => 'platform_reconciled',
                'return_status' => 'none',
                'money_status' => $moneyStatus,
                'commission_original_cents' => $commNetCents,
                'commission_bonus_cents' => 0,
                'commission_net_cents' => $commNetCents,
                'shipping_outbound_cents' => $shipOutCents,
                'shipping_bonus_cents' => 0,
                'shipping_net_cents' => $shipOutCents,
                'tax_iva_original_cents' => 0,
                'tax_iva_refunded_cents' => 0,
            ]);
        }

        return $order;
    }

    /**
     * Crea una orden Llantas sintética con reconciliación opcional.
     */
    private function createTireOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        float $unitCost,
        Carbon $createdAt,
        bool $reconciled = true,
        int $commNetCents = 25000,
        int $shipOutCents = 15000,
    ): MeliOrder {
        $sku = 'LL-MC-'.$orderId;
        $mlm = 'MLM'.$orderId;

        Llanta::query()->create([
            'sku' => $sku,
            'MLM' => $mlm,
            'marca' => 'SYNTH',
            'descripcion' => 'Llanta Cierre '.$orderId,
            'medida' => '205/55R16',
            'costo' => $unitCost,
            'precio_venta' => $grossSale,
            'stock' => 10,
        ]);

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'shipping_id' => '45'.$orderId,
            'shipping_status' => 'delivered',
            'raw' => [
                'id' => (int) $orderId,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => $grossSale,
                'date_created' => $createdAt->toIso8601String(),
            ],
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => $mlm,
            'sku' => $sku,
            'title' => 'Llanta '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        if ($reconciled) {
            MeliOrderFinancialReconciliation::query()->create([
                'meli_account_id' => $account->id,
                'meli_order_id' => $order->id,
                'order_id' => $order->order_id,
                'reconciliation_status' => 'platform_reconciled',
                'return_status' => 'none',
                'money_status' => 'settled',
                'commission_original_cents' => $commNetCents,
                'commission_bonus_cents' => 0,
                'commission_net_cents' => $commNetCents,
                'shipping_outbound_cents' => $shipOutCents,
                'shipping_bonus_cents' => 0,
                'shipping_net_cents' => $shipOutCents,
                'tax_iva_original_cents' => 0,
                'tax_iva_refunded_cents' => 0,
            ]);
        }

        return $order;
    }

    public function test_positive_profit_exact_rounding_negative_profit_zero_commission_and_rule_validations(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'Aprobador Admin');
        $beneficiary = $this->createUser(User::ROLE_OPERATIONS, 'Operador Comision');
        $account = $this->createAccount($admin, 'CuentaReglas');

        $ruleSvc = app(CommissionRuleService::class);
        $closeSvc = app(MonthlyCloseService::class);

        // 1) Redondeo exacto en centavos (half-up) y utilidad negativa -> comisión 0 (sin deuda automática)
        $this->assertSame(1234, $closeSvc->calculateCommissionCents(10000, 1234)); // 100.00 * 12.34% = 12.34
        $this->assertSame(1, $closeSvc->calculateCommissionCents(5, 1000)); // 0.05 * 10% = 0.005 -> half-up 0.01 (1 ctvo)
        $this->assertSame(0, $closeSvc->calculateCommissionCents(4, 1000)); // 0.04 * 10% = 0.004 -> 0
        $this->assertSame(0, $closeSvc->calculateCommissionCents(-50000, 1500)); // Utilidad negativa -> 0
        $this->assertSame(0, $closeSvc->calculateCommissionCents(50000, 0)); // Porcentaje cero -> 0

        // 2) Sin regla autorizada debe bloquear generación de cierre
        try {
            $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $admin);
            $this->fail('Debió bloquear cierre sin regla autorizada.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('No existe una regla de comisión expresamente autorizada', $e->getMessage());
        }

        // 3) Crear regla en borrador -> sigue bloqueado hasta autorizarse
        $draftRule = $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1250, // 12.50%
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-10-31',
        ], $admin, false);
        $this->assertSame(CommissionRule::STATUS_DRAFT, $draftRule->status);

        // Autorizar regla
        $ruleOct = $ruleSvc->authorizeRule($draftRule, $admin);
        $this->assertSame(CommissionRule::STATUS_AUTHORIZED, $ruleOct->status);

        // 4) Vigencia superpuesta debe bloquearse
        try {
            $ruleSvc->createRule([
                'beneficiary_user_id' => $beneficiary->id,
                'channel' => 'syscom',
                'meli_account_id' => $account->id,
                'rate_bps' => 1500,
                'effective_from' => '2026-10-15',
                'effective_to' => '2026-11-15',
            ], $admin, true);
            $this->fail('Debió bloquear vigencia superpuesta.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Vigencia superpuesta', $e->getMessage());
        }

        // 5) Regla diferente para noviembre (cambio de porcentaje entre periodos) y porcentaje 0 para Llantas
        $ruleNov = $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1500, // 15.00%
            'effective_from' => '2026-11-01',
            'effective_to' => '2026-11-30',
        ], $admin, true);
        $ruleLlantasZero = $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'llantas',
            'meli_account_id' => $account->id,
            'rate_bps' => 0, // 0%
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-12-31',
            'policy_config' => ['allow_catalog_cost_fallback' => true],
        ], $admin, true);

        // 6) Órdenes en octubre: Syscom utilidad positiva $700 ($2000 - $1000 costo - $200 comm - $100 ship)
        $octDate = Carbon::create(2026, 10, 15, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9600000001', 2000.00, 1000.00, $octDate, true, 20000, 10000);
        // Llantas utilidad positiva $600 ($2500 - $1500 - $250 - $150) con tasa 0%
        $this->createTireOrder($account, '9600000002', 2500.00, 1500.00, $octDate, true, 25000, 15000);

        $closeOctSys = $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $admin);
        $this->assertSame(MonthlyClose::STATUS_LISTO_REVISION, $closeOctSys->status);
        $this->assertSame(70000, $closeOctSys->reconciled_profit_cents);
        $this->assertSame(1250, $closeOctSys->rate_bps);
        // 70000 * 1250 / 10000 = 8750 ($87.50)
        $this->assertSame(8750, $closeOctSys->calculated_commission_cents);
        $this->assertSame(8750, $closeOctSys->authorized_commission_cents);

        $closeOctLlantas = $closeSvc->generateDraft('2026-10', 'llantas', $account->id, $admin);
        $this->assertSame(60000, $closeOctLlantas->reconciled_profit_cents);
        $this->assertSame(0, $closeOctLlantas->rate_bps);
        $this->assertSame(0, $closeOctLlantas->authorized_commission_cents);

        // 7) Noviembre con tasa 15% y pérdida neta -> comisión = 0 (sin deuda automática)
        $novDate = Carbon::create(2026, 11, 10, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9600000003', 1000.00, 1200.00, $novDate, true, 15000, 10000);
        $closeNovSys = $closeSvc->generateDraft('2026-11', 'syscom', $account->id, $admin);
        $this->assertSame(1500, $closeNovSys->rate_bps);
        $this->assertLessThan(0, $closeNovSys->reconciled_profit_cents);
        $this->assertSame(0, $closeNovSys->calculated_commission_cents);
        $this->assertSame(0, $closeNovSys->authorized_commission_cents);
    }

    public function test_partial_total_refunds_multiple_return_cases_cross_channel_offset_and_carryforward(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'Admin Pol');
        $beneficiary = $this->createUser(User::ROLE_OPERATIONS, 'Beneficiario Pol');
        $account = $this->createAccount($admin, 'CuentaPoliticas');

        $ruleSvc = app(CommissionRuleService::class);
        $closeSvc = app(MonthlyCloseService::class);
        $rcSvc = app(ReturnCaseService::class);

        // Regla Syscom con carryforward habilitado
        $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000, // 10%
            'effective_from' => '2026-09-01',
            'effective_to' => '2026-12-31',
            'policy_config' => [
                'carry_forward_negative_balance' => true,
                'offset_losses_same_channel' => true,
            ],
        ], $admin, true);

        // Regla Llantas con compensación entre canales habilitada (offset_losses_cross_channel = true)
        $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'llantas',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-09-01',
            'effective_to' => '2026-12-31',
            'policy_config' => [
                'offset_losses_cross_channel' => true,
                'allow_catalog_cost_fallback' => true,
            ],
        ], $admin, true);

        // Septiembre: Syscom tiene pérdida de -$300 (venta $1000 - costo $1000 - comm $200 - ship $100)
        $sepDate = Carbon::create(2026, 9, 12, 10, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9610000001', 1000.00, 1000.00, $sepDate, true, 20000, 10000);
        $closeSepSys = $closeSvc->generateDraft('2026-09', 'syscom', $account->id, $admin);
        $this->assertSame(-30000, $closeSepSys->eligible_base_cents);
        $this->assertSame(0, $closeSepSys->authorized_commission_cents);
        $closeSvc->approveClose($closeSepSys, $admin);

        // Septiembre Llantas: utilidad $1000 ($3000 - $1600 - $250 - $150), compensa -$300 de Syscom -> base $700 -> com $70
        $this->createTireOrder($account, '9610000002', 3000.00, 1600.00, $sepDate, true, 25000, 15000);
        $closeSepLlantas = $closeSvc->generateDraft('2026-09', 'llantas', $account->id, $admin);
        $this->assertSame(100000, $closeSepLlantas->reconciled_profit_cents);
        $this->assertSame(70000, $closeSepLlantas->eligible_base_cents);
        $this->assertSame(30000, $closeSepLlantas->summary_snapshot['cross_channel_loss_offset_cents']);
        $this->assertSame(7000, $closeSepLlantas->authorized_commission_cents);

        // Octubre Syscom: utilidad $800, pero arrastra -$300 de Septiembre -> base $500 -> com $50
        $octDate = Carbon::create(2026, 10, 14, 10, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9610000003', 2100.00, 1000.00, $octDate, true, 20000, 10000);
        $closeOctSys = $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $admin);
        $this->assertSame(80000, $closeOctSys->reconciled_profit_cents);
        $this->assertSame(-30000, $closeOctSys->prior_carryforward_cents);
        $this->assertSame(50000, $closeOctSys->eligible_base_cents);
        $this->assertSame(5000, $closeOctSys->authorized_commission_cents);

        // Devolución parcial confirmada + múltiples expedientes de devolución sobre misma orden
        $novDate = Carbon::create(2026, 11, 15, 10, 0, 0, 'America/Hermosillo');
        $ordMulti = $this->createSyscomOrder(
            $account,
            '9610000004',
            2000.00,
            1000.00,
            $novDate,
            true,
            10000,
            5000,
            [['id' => 'PAY1', 'transaction_amount_refunded' => 500.00]],
            'paid',
            'refunded',
        );
        // Dos expedientes cerrados sobre la misma orden (parciales con recuperación de proveedor)
        $rc1 = $rcSvc->openOrSyncFromOrder($ordMulti, 'CLM-MULTI-1', 'RET-MULTI-1', $admin, [
            'channel' => 'syscom',
        ]);
        $i1 = $rc1->items->first();
        $rcSvc->registerPhysicalReceipt($rc1, [$i1->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateSyscomRma($rc1, ['syscom_rma_folio' => 'RMA-MC-1', 'syscom_request_status' => 'requested'], $admin);
        $rcSvc->updateSyscomRma($rc1, ['syscom_request_status' => 'shipped_to_provider'], $admin);
        $rcSvc->updateSyscomRma($rc1, ['syscom_request_status' => 'approved_partial'], $admin);
        $rcSvc->recordMovement($rc1, [
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_REFUND,
            'settlement_status' => ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED,
            'amount' => 300.00,
            'reference' => 'NC-SYS-1',
            'reason' => 'Reembolso proveedor 1',
            'notes' => 'Reembolso proveedor 1',
        ], $admin);

        $rc2 = $rcSvc->openOrSyncFromOrder($ordMulti, 'CLM-MULTI-2', 'RET-MULTI-2', $admin, [
            'channel' => 'syscom',
        ]);
        $i2 = $rc2->items->first();
        $rcSvc->registerPhysicalReceipt($rc2, [$i2->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($rc2, $i2, [
            'physical_condition' => ReturnCaseItem::CONDITION_NO_RECUPERABLE,
            'recoverable_value' => 0.00,
            'inspection_evidence' => 'Daño irreparable en expediente 2',
        ], $admin);

        $closeNov = $closeSvc->generateDraft('2026-11', 'syscom', $account->id, $admin);
        $this->assertSame(1, $closeNov->included_orders_count);
        $this->assertSame(50000, $closeNov->confirmed_refunds_cents);
        // Venta neta: 2000-500=1500; - costo 1000 - comm 100 - ship 50 + recup prov 300 = $650 (65000 ctvs)
        $this->assertSame(65000, $closeNov->reconciled_profit_cents);
    }

    public function test_pending_orders_blocked_by_default_vs_authorized_partial_close_and_immutable_snapshot_with_single_use_adjustments(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'Admin Cierre');
        $beneficiary = $this->createUser(User::ROLE_OPERATIONS, 'Beneficiario Cierre');
        $account = $this->createAccount($admin, 'CuentaSnapshot');

        $ruleSvc = app(CommissionRuleService::class);
        $closeSvc = app(MonthlyCloseService::class);

        $ruleStrict = $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-10-31',
            'policy_config' => ['allow_partial_close' => false],
        ], $admin, true);

        $octDate = Carbon::create(2026, 10, 10, 12, 0, 0, 'America/Hermosillo');
        // 1 orden conciliada + 1 orden pendiente (sin reconciliación ML)
        $this->createSyscomOrder($account, '9620000001', 2000.00, 1000.00, $octDate, true, 20000, 10000);
        $this->createSyscomOrder($account, '9620000002', 1500.00, 800.00, $octDate, false);

        // Con política estricta -> estado pendiente_evidencia y bloquea aprobación
        $draftPending = $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $admin);
        $this->assertSame(MonthlyClose::STATUS_PENDIENTE_EVIDENCIA, $draftPending->status);
        $this->assertSame(1, $draftPending->included_orders_count);
        $this->assertSame(1, $draftPending->excluded_orders_count);
        $this->assertSame(150000, $draftPending->pending_sales_cents);

        try {
            $closeSvc->approveClose($draftPending, $admin);
            $this->fail('Debió impedir aprobar un cierre en estado pendiente_evidencia.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('listo_revision', $e->getMessage());
        }

        // Con cierre parcial expresamente autorizado -> listo_revision y aprobable
        $ruleStrict->forceFill(['policy_config' => ['allow_partial_close' => true]])->save();
        $draftReady = $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $admin);
        $this->assertSame(MonthlyClose::STATUS_LISTO_REVISION, $draftReady->status);
        $approvedOct = $closeSvc->approveClose($draftReady, $admin);
        $this->assertSame(MonthlyClose::STATUS_APROBADO, $approvedOct->status);
        $frozenOctCommission = $approvedOct->authorized_commission_cents; // 7000 ($70)
        $this->assertSame(7000, $frozenOctCommission);

        // Snapshot inmutable: intentar regenerar octubre después de aprobado falla y no altera el snapshot
        try {
            $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $admin);
            $this->fail('Debió bloquear regeneración de cierre aprobado.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('inmutable', $e->getMessage());
        }

        // Eventos posteriores al cierre de octubre (bonificación ML, reembolso proveedor, reporte MP)
        // se registran como ajustes en noviembre SIN alterar octubre
        /** @var MercadoPagoReportImporterService $mpService */
        $mpService = app(MercadoPagoReportImporterContract::class);
        $mpCsv = "\xEF\xBB\xBFDATE;SOURCE_ID;EXTERNAL_REFERENCE;RECORD_TYPE;DESCRIPTION;NET_CREDIT_AMOUNT;NET_DEBIT_AMOUNT;GROSS_AMOUNT;MP_FEE_AMOUNT;SHIPPING_FEE_AMOUNT;TAXES_AMOUNT;CURRENCY;COLLECTOR_ID\n"
            ."2026-11-02T10:00:00Z;MP-POST-1;9620000001;release;payment;150.00;0.00;150.00;0.00;0.00;0.00;MXN;{$account->meli_user_id}\n";
        $tmpCsv = tempnam(sys_get_temp_dir(), 'mp_post_');
        file_put_contents($tmpCsv, $mpCsv);
        try {
            $preview = $mpService->createPreviewFromFile($tmpCsv, 'liberaciones_post_oct.csv', null, $account, $admin);
            $mpService->confirmImport($preview, $admin, true);
        } finally {
            @unlink($tmpCsv);
        }

        $adjBonus = $closeSvc->createCrossPeriodAdjustment([
            'origin_monthly_close_id' => $approvedOct->id,
            'meli_account_id' => $account->id,
            'order_id' => '9620000001',
            'channel' => 'syscom',
            'origin_period_ym' => '2026-10',
            'recognition_period_ym' => '2026-11',
            'adjustment_type' => MonthlyCloseAdjustment::TYPE_ML_BONUS,
            'delta_profit_cents' => 15000, // +$150 bonificación ML posterior
            'reason' => 'Bonificación ML recibida en noviembre correspondiente a orden de octubre',
        ], $admin);

        $adjProvider = $closeSvc->createCrossPeriodAdjustment([
            'origin_monthly_close_id' => $approvedOct->id,
            'meli_account_id' => $account->id,
            'order_id' => '9620000001',
            'channel' => 'syscom',
            'origin_period_ym' => '2026-10',
            'recognition_period_ym' => '2026-11',
            'adjustment_type' => MonthlyCloseAdjustment::TYPE_PROVIDER_REFUND,
            'delta_profit_cents' => 25000, // +$250 reembolso proveedor posterior
            'reason' => 'Nota de crédito Syscom recibida en noviembre',
        ], $admin);

        // Regla para noviembre y orden en noviembre
        $ruleSvc->createRule([
            'beneficiary_user_id' => $beneficiary->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-11-01',
            'effective_to' => '2026-12-31',
        ], $admin, true);

        $novDate = Carbon::create(2026, 11, 12, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9620000003', 2000.00, 1000.00, $novDate, true, 20000, 10000);

        $closeNov = $closeSvc->generateDraft('2026-11', 'syscom', $account->id, $admin);
        // Utilidad nov = $700 -> com $70 + ajustes ($150 + $250 = $400 * 10% = $40) -> total $110 (11000 ctvs)
        $this->assertSame(7000, $closeNov->calculated_commission_cents);
        $this->assertSame(4000, $closeNov->prior_period_adjustments_cents);
        $this->assertSame(11000, $closeNov->authorized_commission_cents);

        $approvedNov = $closeSvc->approveClose($closeNov, $admin);
        $this->assertSame(MonthlyCloseAdjustment::STATUS_APPLIED, $adjBonus->fresh()->status);
        $this->assertSame(MonthlyCloseAdjustment::STATUS_APPLIED, $adjProvider->fresh()->status);
        $this->assertSame($approvedNov->id, $adjBonus->fresh()->applied_monthly_close_id);

        // Verificar que octubre sigue INTACTO
        $this->assertSame($frozenOctCommission, $approvedOct->fresh()->authorized_commission_cents);

        // Ajuste aplicado UNA SOLA VEZ: al generar diciembre, los ajustes ya aplicados no se vuelven a sumar
        $decDate = Carbon::create(2026, 12, 5, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9620000004', 2000.00, 1000.00, $decDate, true, 20000, 10000);
        $closeDec = $closeSvc->generateDraft('2026-12', 'syscom', $account->id, $admin);
        $this->assertSame(0, $closeDec->prior_period_adjustments_cents);
        $this->assertSame(7000, $closeDec->authorized_commission_cents);
    }

    public function test_segregation_of_duties_partial_payments_anti_double_payment_void_and_concurrency(): void
    {
        $adminA = $this->createUser(User::ROLE_ADMIN, 'Admin A (Beneficiario)');
        $adminB = $this->createUser(User::ROLE_ADMIN, 'Admin B (Aprobador)');
        $account = $this->createAccount($adminA, 'CuentaPagos');

        $ruleSvc = app(CommissionRuleService::class);
        $closeSvc = app(MonthlyCloseService::class);

        // Regla donde Admin A es el beneficiario y allow_self_approval = false
        $ruleSvc->createRule([
            'beneficiary_user_id' => $adminA->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-12-31',
            'policy_config' => ['allow_self_approval' => false],
        ], $adminB, true);

        $octDate = Carbon::create(2026, 10, 20, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9630000001', 3000.00, 1500.00, $octDate, true, 30000, 20000);
        // Utilidad = 3000 - 1500 - 300 - 200 = $1000 -> comisión = $100 (10000 ctvs)

        $draft = $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $adminA);

        // 1) Segregación de funciones: Admin A no puede aprobar sus propias comisiones
        try {
            $closeSvc->approveClose($draft, $adminA);
            $this->fail('Debió bloquear auto-aprobación del beneficiario.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Segregación de funciones', $e->getMessage());
        }

        // 2) Lock de concurrencia en aprobación
        $approveLock = Cache::lock("monthly-close:approve:{$draft->id}", 30);
        $this->assertTrue($approveLock->get());
        try {
            $closeSvc->approveClose($draft, $adminB);
            $this->fail('Debió bloquear aprobación concurrente.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ya está en proceso', $e->getMessage());
        } finally {
            $approveLock->release();
        }

        // Admin B aprueba correctamente
        $approved = $closeSvc->approveClose($draft, $adminB);
        $this->assertSame(MonthlyClose::STATUS_APROBADO, $approved->status);

        // 3) Autorizar liquidación (paso separado del pago)
        $settlement = $closeSvc->authorizeSettlement($approved, $adminB, 'Liquidación octubre');
        $this->assertSame(CommissionSettlement::STATUS_AUTHORIZED, $settlement->status);
        $this->assertSame(10000, $settlement->authorized_amount_cents);
        $this->assertSame(10000, $settlement->remaining_amount_cents);

        // 4) Pago parcial #1 ($60) + idempotencia
        $p1 = $closeSvc->recordPayment($settlement, [
            'amount' => 60.00,
            'payment_date' => '2026-11-05',
            'reference' => 'SPEI-001',
            'idempotency_key' => 'PAY-OCT-1',
        ], $adminB);
        $p1Repeat = $closeSvc->recordPayment($settlement, [
            'amount' => 60.00,
            'payment_date' => '2026-11-05',
            'reference' => 'SPEI-001',
            'idempotency_key' => 'PAY-OCT-1',
        ], $adminB);
        $this->assertSame($p1->id, $p1Repeat->id);
        $this->assertSame(CommissionSettlement::STATUS_PARTIALLY_PAID, $settlement->fresh()->status);
        $this->assertSame(4000, $settlement->fresh()->remaining_amount_cents);

        // 5) Sobrepago bloqueado ($50 > $40 pendiente)
        try {
            $closeSvc->recordPayment($settlement->fresh(), [
                'amount' => 50.00,
                'payment_date' => '2026-11-06',
                'reference' => 'SPEI-OVER',
            ], $adminB);
            $this->fail('Debió bloquear sobrepago.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('excede el saldo pendiente', $e->getMessage());
        }

        // 6) Anulación bloqueada cuando ya existen pagos registrados
        try {
            $closeSvc->voidClose($approved->fresh(), $adminB, 'Intento anular con pagos');
            $this->fail('Debió bloquear anulación con pagos registrados.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('ya tiene pagos de comisión registrados', $e->getMessage());
        }

        // 7) Pago parcial #2 ($40) liquida completamente el cierre
        $closeSvc->recordPayment($settlement->fresh(), [
            'amount' => 40.00,
            'payment_date' => '2026-11-07',
            'reference' => 'SPEI-002',
        ], $adminB);
        $this->assertSame(CommissionSettlement::STATUS_PAID, $settlement->fresh()->status);
        $this->assertSame(0, $settlement->fresh()->remaining_amount_cents);
        $this->assertSame(MonthlyClose::STATUS_LIQUIDADO, $approved->fresh()->status);

        // 8) Doble pago bloqueado una vez liquidado
        try {
            $closeSvc->recordPayment($settlement->fresh(), [
                'amount' => 10.00,
                'payment_date' => '2026-11-08',
                'reference' => 'SPEI-DUP',
            ], $adminB);
            $this->fail('Debió bloquear doble pago sobre liquidación pagada.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no se permite doble pago', $e->getMessage());
        }

        // 9) Anulación auditada de un cierre SIN pagos preserva el registro histórico anulado y permite nuevo borrador
        $novDate = Carbon::create(2026, 11, 20, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9630000002', 2000.00, 1000.00, $novDate, true, 20000, 10000);
        $draftNov = $closeSvc->generateDraft('2026-11', 'syscom', $account->id, $adminB);
        $voidedNov = $closeSvc->voidClose($draftNov, $adminB, 'Revisión extraordinaria');
        $this->assertSame(MonthlyClose::STATUS_ANULADO, $voidedNov->status);
        $this->assertSame('Revisión extraordinaria', $voidedNov->void_reason);

        $reopenedNov = $closeSvc->generateDraft('2026-11', 'syscom', $account->id, $adminB);
        $this->assertNotSame($voidedNov->id, $reopenedNov->id);
        $this->assertSame(MonthlyClose::STATUS_LISTO_REVISION, $reopenedNov->status);
    }

    public function test_account_isolation_http_permissions_read_only_get_csv_injection_and_migration_reversibility(): void
    {
        Http::fake(fn () => $this->fail('GET /rentabilidad-comisiones y CSV nunca deben hacer llamadas HTTP externas.'));

        $admin = $this->createUser(User::ROLE_ADMIN, '=SUM(1+1)'); // Payloads peligrosos para probar CSV Injection
        $opsUser = $this->createUser(User::ROLE_OPERATIONS, 'Ops Restringido');
        $accountA = $this->createAccount($admin, '+CuentaA');
        $accountB = $this->createAccount($admin, 'CuentaB');

        $ruleSvc = app(CommissionRuleService::class);
        $closeSvc = app(MonthlyCloseService::class);

        $ruleSvc->createRule([
            'beneficiary_user_id' => $admin->id,
            'channel' => 'syscom',
            'meli_account_id' => $accountA->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-12-31',
            'policy_config' => ['allow_self_approval' => true],
        ], $admin, true);

        $octDate = Carbon::create(2026, 10, 15, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($accountA, '9640000001', 2000.00, 1000.00, $octDate, true, 20000, 10000);
        $this->createSyscomOrder($accountB, '9640000002', 5000.00, 2000.00, $octDate, true, 50000, 10000);

        // 1) Aislamiento entre cuentas: cierre de Cuenta A solo incluye orden de Cuenta A
        $closeA = $closeSvc->generateDraft('2026-10', 'syscom', $accountA->id, $admin);
        $this->assertSame(1, $closeA->total_orders_count);
        $this->assertSame(200000, $closeA->original_sales_cents);

        // 2) Permisos HTTP: usuario no-admin bloqueado con 403 en todos los endpoints de cierres
        $this->actingAs($opsUser)
            ->post('/rentabilidad-comisiones/cierres/generar', [
                'period_ym' => '2026-10',
                'channel' => 'syscom',
                'meli_account_id' => $accountA->id,
            ])
            ->assertStatus(403);

        $this->actingAs($opsUser)
            ->get("/rentabilidad-comisiones/cierres/{$closeA->id}/export-csv")
            ->assertStatus(403);

        // 3) GET dashboard y CSV estrictamente READ-ONLY (0 escrituras en BD, 0 HTTP) + CSV Injection protegido
        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $sql = ltrim(strtolower($query->sql));
            if (preg_match('/^(insert|update|delete|replace)\b/', $sql)) {
                $writes++;
            }
        });

        $this->actingAs($admin)
            ->get('/rentabilidad-comisiones?period=custom&from=2026-10-01&to=2026-10-31')
            ->assertStatus(200);

        $csvResp = $this->actingAs($admin)
            ->get("/rentabilidad-comisiones/cierres/{$closeA->id}/export-csv");
        $csvResp->assertStatus(200);
        $csvContent = $csvResp->streamedContent();

        $this->assertSame(0, $writes, 'GET /rentabilidad-comisiones y CSV no deben ejecutar escrituras en BD.');
        $this->assertStringContainsString("'+CuentaA", $csvContent);
        $this->assertStringContainsString("'=SUM(1+1)", $csvContent);
        $this->assertStringContainsString('9640000001', $csvContent);
        $this->assertStringNotContainsString('9640000002', $csvContent);

        // 4) Reversibilidad de migración de PASO 4 (down -> up)
        $migration = require database_path('migrations/2026_11_29_000004_create_monthly_closes_and_commissions_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('commission_payments'));
        $this->assertFalse(Schema::hasTable('commission_settlements'));
        $this->assertFalse(Schema::hasTable('monthly_close_adjustments'));
        $this->assertFalse(Schema::hasTable('monthly_close_items'));
        $this->assertFalse(Schema::hasTable('monthly_closes'));
        $this->assertFalse(Schema::hasTable('commission_rules'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('commission_rules'));
        $this->assertTrue(Schema::hasTable('monthly_closes'));
        $this->assertTrue(Schema::hasTable('monthly_close_items'));
        $this->assertTrue(Schema::hasTable('monthly_close_adjustments'));
        $this->assertTrue(Schema::hasTable('commission_settlements'));
        $this->assertTrue(Schema::hasTable('commission_payments'));
    }

    public function test_paso_5_1_hardening_loss_single_consumption_stale_snapshot_midmonth_rule_catalog_provenance_segregation_and_utc_boundary(): void
    {
        $adminA = $this->createUser(User::ROLE_ADMIN, 'Admin Beneficiario');
        $adminB = $this->createUser(User::ROLE_ADMIN, 'Admin Aprobador');
        $account = $this->createAccount($adminA, 'CuentaHardening');

        $ruleSvc = app(CommissionRuleService::class);
        $closeSvc = app(MonthlyCloseService::class);

        // 2.7) Protección contra desbordamiento entero
        try {
            $closeSvc->calculateCommissionCents(PHP_INT_MAX, 5000);
            $this->fail('Debió lanzar OverflowException ante desbordamiento entero.');
        } catch (OverflowException $e) {
            $this->assertStringContainsString('Desbordamiento', $e->getMessage());
        }

        // 2.6) Segregación de funciones: beneficiario no puede autorizar su propia regla
        try {
            $ruleSvc->createRule([
                'beneficiary_user_id' => $adminA->id,
                'channel' => 'syscom',
                'meli_account_id' => $account->id,
                'rate_bps' => 1000,
                'effective_from' => '2026-08-01',
                'effective_to' => '2026-08-31',
            ], $adminA, true);
            $this->fail('Debió impedir auto-autorización de regla.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Segregación de funciones', $e->getMessage());
        }

        // 2.3) Regla general + específica coexisten con precedencia determinística (específica > general)
        $ruleGeneral = $ruleSvc->createRule([
            'beneficiary_user_id' => $adminA->id,
            'channel' => 'syscom',
            'meli_account_id' => null,
            'rate_bps' => 800, // 8% general
            'effective_from' => '2026-08-01',
            'effective_to' => '2026-12-31',
            'policy_config' => ['carry_forward_negative_balance' => true],
        ], $adminB, true);
        $ruleSpecific = $ruleSvc->createRule([
            'beneficiary_user_id' => $adminA->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000, // 10% específica
            'effective_from' => '2026-08-01',
            'effective_to' => '2026-10-31',
            'policy_config' => ['carry_forward_negative_balance' => true],
        ], $adminB, true);

        $found = $ruleSvc->findAuthorizedRuleForPeriod(
            'syscom',
            $account->id,
            Carbon::create(2026, 8, 1, 0, 0, 0, 'America/Hermosillo'),
            Carbon::create(2026, 8, 31, 23, 59, 59, 'America/Hermosillo'),
            $adminA->id,
        );
        $this->assertSame($ruleSpecific->id, $found?->id);

        // 2.3) Cambio de porcentaje intrames (Nov 1-15 = 10%, Nov 16-30 = 15%) bloquea selección ambigua
        $ruleSvc->createRule([
            'beneficiary_user_id' => $adminA->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-11-01',
            'effective_to' => '2026-11-15',
        ], $adminB, true);
        $ruleSvc->createRule([
            'beneficiary_user_id' => $adminA->id,
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'rate_bps' => 1500,
            'effective_from' => '2026-11-16',
            'effective_to' => '2026-11-30',
        ], $adminB, true);

        try {
            $closeSvc->generateDraft('2026-11', 'syscom', $account->id, $adminB);
            $this->fail('Debió bloquear cambio de porcentaje dentro del mismo mes.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Cambio de porcentaje detectado dentro del mismo mes', $e->getMessage());
        }

        // 2.4) Costos de catálogo Llantas: bloqueado por defecto (allow_catalog_cost_fallback=false)
        $ruleLlantasStrict = $ruleSvc->createRule([
            'beneficiary_user_id' => $adminA->id,
            'channel' => 'llantas',
            'meli_account_id' => $account->id,
            'rate_bps' => 1000,
            'effective_from' => '2026-08-01',
            'effective_to' => '2026-10-31',
            'policy_config' => [
                'offset_losses_cross_channel' => true,
                'allow_catalog_cost_fallback' => false,
            ],
        ], $adminB, true);

        $augDate = Carbon::create(2026, 8, 15, 12, 0, 0, 'America/Hermosillo');
        $this->createTireOrder($account, '9650000001', 3000.00, 1600.00, $augDate, true, 25000, 15000);
        $closeAugLlantasStrict = $closeSvc->generateDraft('2026-08', 'llantas', $account->id, $adminB);
        $this->assertSame(MonthlyClose::STATUS_PENDIENTE_EVIDENCIA, $closeAugLlantasStrict->status);
        $this->assertSame(0, $closeAugLlantasStrict->included_orders_count);

        // Con allow_catalog_cost_fallback=true, etiqueta estimada_autorizada (NO conciliada) y preserva trazabilidad
        $ruleLlantasStrict->forceFill([
            'policy_config' => [
                'offset_losses_cross_channel' => true,
                'allow_catalog_cost_fallback' => true,
            ],
        ])->save();

        // 2.1) Pérdida de Syscom en agosto (-$300) aún NO aprobada (listo_revision) -> bloquea Llantas con dependencia
        $this->createSyscomOrder($account, '9650000002', 1000.00, 1000.00, $augDate, true, 20000, 10000);
        $closeAugSysDraft = $closeSvc->generateDraft('2026-08', 'syscom', $account->id, $adminB);
        $this->assertSame(MonthlyClose::STATUS_LISTO_REVISION, $closeAugSysDraft->status);

        $closeAugLlantasDep = $closeSvc->generateDraft('2026-08', 'llantas', $account->id, $adminB);
        $this->assertSame(MonthlyClose::STATUS_PENDIENTE_EVIDENCIA, $closeAugLlantasDep->status);
        $this->assertTrue((bool) ($closeAugLlantasDep->summary_snapshot['pending_cross_channel_dependency'] ?? false));

        // Aprobar Syscom agosto -> ahora Llantas puede compensar los -$300
        $closeAugSysApproved = $closeSvc->approveClose($closeAugSysDraft, $adminB);
        $closeAugLlantasReady = $closeSvc->generateDraft('2026-08', 'llantas', $account->id, $adminB);
        $this->assertSame(MonthlyClose::STATUS_LISTO_REVISION, $closeAugLlantasReady->status);
        $this->assertSame(30000, $closeAugLlantasReady->summary_snapshot['cross_channel_loss_offset_cents']);
        $this->assertTrue((bool) $closeAugLlantasReady->summary_snapshot['uses_catalog_cost_fallback']);
        $this->assertSame(0, $closeAugLlantasReady->summary_snapshot['strictly_reconciled_profit_cents']);
        $this->assertSame(100000, $closeAugLlantasReady->summary_snapshot['estimated_catalog_profit_cents']);
        $tireItem = $closeAugLlantasReady->items->first();
        $this->assertSame('estimada_autorizada', $tireItem->quality_state);
        $this->assertNull($tireItem->operating_profit_reconciled_cents);
        $this->assertSame('catalog_estimated_authorized', $tireItem->snapshot_payload['cost_basis'] ?? null);
        $this->assertNotEmpty($tireItem->snapshot_payload['cost_observed_at'] ?? null);

        // Aprobar Llantas agosto consume la pérdida de Syscom agosto (30000 ctvs)
        $closeAugLlantasApproved = $closeSvc->approveClose($closeAugLlantasReady, $adminB);
        $this->assertSame(30000, $closeAugSysApproved->fresh()->summary_snapshot['loss_consumed_cents']);

        // 2.1) En septiembre, carryforward de Syscom NO puede volver a descontar la pérdida ya consumida en agosto
        $sepDate = Carbon::create(2026, 9, 10, 12, 0, 0, 'America/Hermosillo');
        $this->createSyscomOrder($account, '9650000003', 2000.00, 1000.00, $sepDate, true, 20000, 10000);
        $closeSepSys = $closeSvc->generateDraft('2026-09', 'syscom', $account->id, $adminB);
        $this->assertSame(0, $closeSepSys->prior_carryforward_cents);
        $this->assertSame(70000, $closeSepSys->eligible_base_cents);

        // 2.5) Snapshot obsoleto: si aparece una nueva orden después de generar borrador, approveClose aborta
        $this->createSyscomOrder($account, '9650000004', 2000.00, 1000.00, $sepDate, true, 20000, 10000);
        try {
            $closeSvc->approveClose($closeSepSys, $adminB);
            $this->fail('Debió abortar aprobación de borrador desactualizado.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('borrador está desactualizado', $e->getMessage());
        }

        // Regenerar y aprobar correctamente
        $closeSepSysFresh = $closeSvc->generateDraft('2026-09', 'syscom', $account->id, $adminB);
        $closeSepSysApproved = $closeSvc->approveClose($closeSepSysFresh, $adminB);
        $this->assertSame(140000, $closeSepSysApproved->reconciled_profit_cents);

        // 2.6) Segregación en authorizeSettlement y recordPayment: Admin A (beneficiario) no puede autorizar ni registrar su propio pago
        try {
            $closeSvc->authorizeSettlement($closeSepSysApproved, $adminA);
            $this->fail('Debió impedir auto-autorización de liquidación.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Segregación de funciones', $e->getMessage());
        }
        $settlementSep = $closeSvc->authorizeSettlement($closeSepSysApproved, $adminB);
        try {
            $closeSvc->recordPayment($settlementSep, [
                'amount' => 50.00,
                'payment_date' => '2026-10-01',
                'reference' => 'SELF-PAY',
            ], $adminA);
            $this->fail('Debió impedir auto-registro de pago.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Segregación de funciones', $e->getMessage());
        }

        // 2.2) Ajuste idempotente por source_event_key + anulación de cierre sin pagos NO pierde ajustes
        $adj1 = $closeSvc->createCrossPeriodAdjustment([
            'source_event_key' => 'ML-BONUS-9650000002-REV1',
            'meli_account_id' => $account->id,
            'order_id' => '9650000002',
            'channel' => 'syscom',
            'origin_period_ym' => '2026-08',
            'recognition_period_ym' => '2026-10',
            'adjustment_type' => MonthlyCloseAdjustment::TYPE_ML_BONUS,
            'delta_profit_cents' => -500000, // Ajuste negativo fuerte -> comisión nunca negativa
            'reason' => 'Contracargo posterior',
        ], $adminB);
        $adj1Dup = $closeSvc->createCrossPeriodAdjustment([
            'source_event_key' => 'ML-BONUS-9650000002-REV1',
            'meli_account_id' => $account->id,
            'order_id' => '9650000002',
            'channel' => 'syscom',
            'origin_period_ym' => '2026-08',
            'recognition_period_ym' => '2026-10',
            'adjustment_type' => MonthlyCloseAdjustment::TYPE_ML_BONUS,
            'delta_profit_cents' => -500000,
            'reason' => 'Reintento mismo evento',
        ], $adminB);
        $this->assertSame($adj1->id, $adj1Dup->id);

        // 2.7) Frontera horaria America/Hermosillo vs UTC:
        // Orden el 31-oct 20:00 America/Hermosillo = 01-nov 03:00 UTC -> debe entrar en OCTUBRE (2026-10)
        $octBoundaryUtc = Carbon::create(2026, 10, 31, 20, 0, 0, 'America/Hermosillo')->setTimezone(config('app.timezone', 'UTC'));
        $this->createSyscomOrder($account, '9650000005', 2000.00, 1000.00, $octBoundaryUtc, true, 20000, 10000);

        $closeOct = $closeSvc->generateDraft('2026-10', 'syscom', $account->id, $adminB);
        $this->assertSame(1, $closeOct->total_orders_count);
        $this->assertSame(0, $closeOct->authorized_commission_cents); // Ajuste negativo no genera deuda
        $closeOctApproved = $closeSvc->approveClose($closeOct, $adminB);
        $this->assertSame(MonthlyCloseAdjustment::STATUS_APPLIED, $adj1->fresh()->status);

        // Anular octubre (sin pagos) revierte el ajuste a pending_review para no perderlo
        $closeSvc->voidClose($closeOctApproved, $adminB, 'Anulación antes de pagos');
        $this->assertSame(MonthlyCloseAdjustment::STATUS_PENDING_REVIEW, $adj1->fresh()->status);
        $this->assertNull($adj1->fresh()->applied_monthly_close_id);

        // Anular Llantas agosto (sin pagos) libera la pérdida en Syscom agosto
        $closeSvc->voidClose($closeAugLlantasApproved, $adminB, 'Liberar pérdida');
        $this->assertSame(0, $closeAugSysApproved->fresh()->summary_snapshot['loss_consumed_cents']);
    }
}
