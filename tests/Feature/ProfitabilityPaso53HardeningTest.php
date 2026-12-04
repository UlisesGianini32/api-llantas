<?php

namespace Tests\Feature;

use App\Exceptions\ProfitabilityFeatureDisabledException;
use App\Models\Llanta;
use App\Models\LlantaSkuAlias;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Models\ReturnCase;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseMovement;
use App\Models\User;
use App\Services\Profitability\CommissionRuleService;
use App\Services\Profitability\MercadoPagoReportImporterService;
use App\Services\Profitability\MonthlyCloseService;
use App\Services\Profitability\ProfitabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityPaso53HardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = User::ROLE_ADMIN): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function createAccount(User $owner, string $meliUserId, string $nickname): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $owner->id,
            'meli_user_id' => $meliUserId,
            'nickname' => $nickname,
            'access_token' => 'TOK_'.uniqid(),
            'refresh_token' => 'REF_'.uniqid(),
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);
    }

    /**
     * Corrección A:
     * - Resolución por SKU cuando el MLM de la orden difiere del MLM en llantas (caso real sintetizado).
     * - Resolución por meli_publications acotado por meli_account_id (sin mezclar cuentas).
     * - Detección de conflicto SKU vs MLM y ambigüedad múltiple.
     * - Aislamiento de productos de belleza/Syscom y sin doble multiplicación en compuestos.
     */
    public function test_correction_a_tire_cost_resolution_conflicts_ambiguity_and_account_isolation(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN);
        $accA = $this->createAccount($admin, '800100001', 'CuentaLlantasA');
        $accB = $this->createAccount($admin, '800100002', 'CuentaLlantasB');

        // 1. Caso real sintetizado: orden con SKU exacto y MLM distinto al de la tabla llantas
        $llantaMain = Llanta::query()->create([
            'sku' => 'SYN-2054517-T1',
            'MLM' => 'MLM9000100001',
            'descripcion' => 'Llanta 205/45R17 Test Main',
            'marca' => 'TEST',
            'modelo' => 'M1',
            'medida' => '205/45R17',
            'costo' => 861.00,
            'precio' => 1490.00,
            'stock' => 10,
        ]);

        $ordSkuDifferentMlm = MeliOrder::query()->create([
            'meli_account_id' => $accA->id,
            'order_id' => '9853000001',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000001, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1490.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordSkuDifferentMlm->id,
            'item_id' => 'MLM9000999999', // MLM distinto al de llantas.MLM
            'sku' => 'SYN-2054517-T1',     // SKU coincide con llantaMain
            'title' => 'Llanta 205/45R17 Test',
            'quantity' => 1,
            'unit_price' => 1490.00,
        ]);

        $prof = app(ProfitabilityService::class);
        $row1 = $prof->calculateOrderProfitability($ordSkuDifferentMlm->fresh(['items', 'claims']));
        $this->assertSame('llantas', $row1['channel']);
        $this->assertSame(861.00, $row1['product_cost']);
        $this->assertSame('confirmed', $row1['cost_status']);
        $this->assertSame('llanta_catalog_sku', $row1['cost_source']);
        $this->assertFalse($row1['cost_has_historical_evidence']);
        $this->assertNull($row1['consolidated']['operating_profit_reconciled_cents']);

        // 2. Resolución por meli_publications acotada por meli_account_id (misma cuenta resuelve; otra cuenta NO)
        MeliPublication::query()->create([
            'user_id' => $admin->id,
            'meli_account_id' => $accA->id,
            'sku' => 'SYN-2054517-T1',
            'mlm' => 'MLM9000555555',
            'status' => 'active',
        ]);

        $ordPubSameAcc = MeliOrder::query()->create([
            'meli_account_id' => $accA->id,
            'order_id' => '9853000002',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000002, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1490.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordPubSameAcc->id,
            'item_id' => 'MLM9000555555',
            'sku' => '', // Sin SKU en orden; debe resolver por meli_publications de accA
            'title' => 'Llanta 205/45R17 Publicación',
            'quantity' => 2,
            'unit_price' => 1490.00,
        ]);

        $rowPubSame = $prof->calculateOrderProfitability($ordPubSameAcc->fresh(['items', 'claims']));
        $this->assertSame('llantas', $rowPubSame['channel']);
        $this->assertSame(1722.00, $rowPubSame['product_cost']);
        $this->assertSame('llanta_meli_publication_account', $rowPubSame['cost_source']);
        $this->assertFalse($rowPubSame['cost_has_historical_evidence']);

        // Misma publicación pero en accB -> NO debe heredar publicación de accA
        $ordPubOtherAcc = MeliOrder::query()->create([
            'meli_account_id' => $accB->id,
            'order_id' => '9853000003',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000003, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1490.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordPubOtherAcc->id,
            'item_id' => 'MLM9000555555',
            'sku' => '',
            'title' => 'Llanta 205/45R17 Otra Cuenta',
            'quantity' => 1,
            'unit_price' => 1490.00,
        ]);

        $rowPubOther = $prof->calculateOrderProfitability($ordPubOtherAcc->fresh(['items', 'claims']));
        $this->assertNull($rowPubOther['product_cost']);
        $this->assertSame('unknown', $rowPubOther['cost_status']);

        // 3. Conflicto SKU vs MLM (SKU apunta a Llanta A y MLM apunta a Llanta B) -> costo unknown
        $llantaOther = Llanta::query()->create([
            'sku' => 'SYN-2054517-T2',
            'MLM' => 'MLM9000200002',
            'descripcion' => 'Llanta 205/45R17 Test Other',
            'marca' => 'TEST2',
            'modelo' => 'M2',
            'medida' => '205/45R17',
            'costo' => 999.00,
            'precio' => 1690.00,
            'stock' => 5,
        ]);

        $ordConflict = MeliOrder::query()->create([
            'meli_account_id' => $accA->id,
            'order_id' => '9853000004',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000004, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1590.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordConflict->id,
            'item_id' => 'MLM9000200002', // Apunta a llantaOther
            'sku' => 'SYN-2054517-T1',    // Apunta a llantaMain
            'title' => 'Llanta 205/45R17 Conflicto',
            'quantity' => 1,
            'unit_price' => 1590.00,
        ]);

        $rowConflict = $prof->calculateOrderProfitability($ordConflict->fresh(['items', 'claims']));
        $this->assertNull($rowConflict['product_cost']);
        $this->assertSame('unknown', $rowConflict['cost_status']);
        $this->assertSame('llanta_sku_mlm_conflict', $rowConflict['cost_source']);

        // 4. Ambigüedad por dos llantas compartiendo el mismo MLM -> unknown
        Llanta::query()->create([
            'sku' => 'SYN-AMB-1',
            'MLM' => 'MLM9000777777',
            'descripcion' => 'Llanta Ambigua 1',
            'marca' => 'AMB',
            'modelo' => 'A1',
            'medida' => '205/45R17',
            'costo' => 700.00,
            'precio' => 1300.00,
            'stock' => 2,
        ]);
        Llanta::query()->create([
            'sku' => 'SYN-AMB-2',
            'MLM' => 'MLM9000777777',
            'descripcion' => 'Llanta Ambigua 2',
            'marca' => 'AMB',
            'modelo' => 'A2',
            'medida' => '205/45R17',
            'costo' => 750.00,
            'precio' => 1350.00,
            'stock' => 2,
        ]);

        $ordAmb = MeliOrder::query()->create([
            'meli_account_id' => $accA->id,
            'order_id' => '9853000005',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000005, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1590.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordAmb->id,
            'item_id' => 'MLM9000777777',
            'sku' => '',
            'title' => 'Llanta MLM Ambiguo',
            'quantity' => 1,
            'unit_price' => 1590.00,
        ]);

        $rowAmb = $prof->calculateOrderProfitability($ordAmb->fresh(['items', 'claims']));
        $this->assertNull($rowAmb['product_cost']);
        $this->assertSame('unknown', $rowAmb['cost_status']);
        $this->assertSame('llanta_mlm_ambiguous', $rowAmb['cost_source']);

        // 5. Producto de belleza jamás se clasifica como llantas ni recibe costo de llantas
        $ordBeauty = MeliOrder::query()->create([
            'meli_account_id' => $accA->id,
            'order_id' => '9853000006',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000006, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 450.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordBeauty->id,
            'item_id' => 'MLM9000888888',
            'sku' => 'TXP-SHAMPOO-01',
            'title' => 'Shampoo Keratina Salon 1L',
            'quantity' => 1,
            'unit_price' => 450.00,
        ]);

        $rowBeauty = $prof->calculateOrderProfitability($ordBeauty->fresh(['items', 'claims']));
        $this->assertSame('otro', $rowBeauty['channel']);
        $this->assertNull($rowBeauty['product_cost']);

        // 6. Compuesto (par) no duplica costo al multiplicar
        ProductoCompuesto::query()->create([
            'llanta_id' => $llantaMain->id,
            'sku' => 'SYN-PAR-2054517',
            'MLM' => 'MLM9000300003',
            'tipo' => 'par',
            'costo' => 1722.00, // Ya es el total de 2 piezas
            'precio' => 2980.00,
            'stock' => 4,
        ]);

        $ordComp = MeliOrder::query()->create([
            'meli_account_id' => $accA->id,
            'order_id' => '9853000007',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9853000007, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 2980.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordComp->id,
            'item_id' => 'MLM9000300003',
            'sku' => 'SYN-PAR-2054517',
            'title' => 'Par 2 Llantas 205/45R17',
            'quantity' => 1,
            'unit_price' => 2980.00,
        ]);

        $rowComp = $prof->calculateOrderProfitability($ordComp->fresh(['items', 'claims']));
        $this->assertSame(1722.00, $rowComp['product_cost']);
        $this->assertSame(2, $rowComp['physical_units']);
        $this->assertFalse($rowComp['cost_has_historical_evidence']);
    }

    /**
     * Corrección B:
     * Cancelación de pedido Syscom preserva costo histórico original, distingue recuperación/pendiente,
     * no asume $0 ni reembolso automático, no duplica beneficio y mantiene bloqueada la utilidad conciliada.
     */
    public function test_correction_b_syscom_cancellation_preserves_original_cost_and_blocks_unconfirmed_profit(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, '800200001', 'CuentaSyscomB');

        // Escenario 1: Syscom cancelado SIN expediente de devolución/proveedor -> costo preservado, utilidad conciliada bloqueada
        $ord1 = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9853100001',
            'status' => 'cancelled',
            'shipping_status' => 'cancelled',
            'syscom_order_folio' => 'SYS-CAN-01',
            'syscom_order_cancelled_at' => now(),
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'MXN', 'tipo_cambio' => 18.70],
                'totales' => ['subtotal' => 1000.00, 'flete' => 0, 'iva' => 160.00, 'total' => 1160.00],
            ],
            'raw' => ['id' => 9853100001, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 1800.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ord1->id,
            'item_id' => 'MLM9853101',
            'sku' => 'SYSCOM-901',
            'title' => 'Equipo Syscom Cancelado',
            'quantity' => 1,
            'unit_price' => 1800.00,
        ]);

        $prof = app(ProfitabilityService::class);
        $row1 = $prof->calculateOrderProfitability($ord1->fresh(['items', 'claims']));

        $this->assertSame(1160.00, $row1['product_cost']);
        $this->assertSame(1160.00, $row1['syscom_original_cost']);
        $this->assertTrue($row1['syscom_order_cancelled']);
        $this->assertSame('cancelled_with_original_cost', $row1['cost_status']);
        $this->assertSame(116000, $row1['consolidated']['original_acquisition_cost_cents']);
        $this->assertSame('cancelled_pending_provider_evidence', $row1['consolidated']['syscom_cost_disposition']);
        $this->assertContains('pendiente_proveedor', $row1['consolidated']['pending_reasons']);
        $this->assertNull($row1['consolidated']['operating_profit_reconciled_cents']);

        // Escenario 2: Syscom cancelado CON expediente cerrado y reembolso parcial (600 MXN) -> no duplica beneficio
        $ord2 = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9853100002',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'syscom_order_folio' => 'SYS-CAN-02',
            'syscom_order_cancelled_at' => now(),
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'MXN', 'tipo_cambio' => 18.70],
                'totales' => ['subtotal' => 1000.00, 'flete' => 0, 'iva' => 160.00, 'total' => 1160.00],
            ],
            'raw' => [
                'id' => 9853100002,
                'status' => 'cancelled',
                'currency_id' => 'MXN',
                'total_amount' => 1800.00,
                'payments' => [['id' => 991002, 'status' => 'refunded', 'transaction_amount' => 1800.00, 'transaction_amount_refunded' => 1800.00]],
            ],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ord2->id,
            'item_id' => 'MLM9853102',
            'sku' => 'SYSCOM-902',
            'title' => 'Equipo Syscom Reembolso Parcial',
            'quantity' => 1,
            'unit_price' => 1800.00,
        ]);

        MeliOrderFinancialReconciliation::query()->create([
            'meli_order_id' => $ord2->id,
            'meli_account_id' => $account->id,
            'order_id' => $ord2->order_id,
            'commission_original_cents' => 27000,
            'commission_bonus_cents' => 27000,
            'commission_net_cents' => 0,
            'shipping_outbound_cents' => 0,
            'shipping_bonus_cents' => 0,
            'shipping_return_reconciled_cents' => 0,
            'tax_iva_original_cents' => 0,
            'tax_iva_refunded_cents' => 0,
            'tax_isr_original_cents' => 0,
            'tax_isr_refunded_cents' => 0,
            'money_status' => 'refunded',
            'return_status' => 'closed',
            'reconciliation_status' => 'platform_reconciled',
            'unclassified_events_count' => 0,
            'has_incomplete_source_data' => false,
            'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative', 'cash_settlement_confirmed' => true],
        ]);

        $rc = ReturnCase::query()->create([
            'case_key' => 'RC-SYN-B2',
            'meli_order_id' => $ord2->id,
            'meli_account_id' => $account->id,
            'order_id' => $ord2->order_id,
            'channel' => 'syscom',
            'status' => ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            'reason' => 'Cancelación proveedor',
            'created_by' => $admin->id,
        ]);
        ReturnCaseItem::query()->create([
            'return_case_id' => $rc->id,
            'item_key' => 'ITEM-SYN-B2',
            'sku' => 'SYSCOM-902',
            'title' => 'Equipo Syscom Reembolso Parcial',
            'commercial_qty_sold' => 1,
            'physical_qty_sold' => 1,
            'qty_claimed' => 1,
            'qty_received_physical' => 1,
            'unit_acquisition_cost_cents' => 116000,
            'total_acquisition_cost_cents' => 116000,
            'cost_source' => 'syscom_order_raw',
            'cost_has_historical_evidence' => true,
            'physical_condition' => ReturnCaseItem::CONDITION_NO_RECUPERABLE,
            'recoverable_value_cents' => 0,
            'disposition' => 'devuelto_proveedor',
        ]);
        ReturnCaseMovement::query()->create([
            'return_case_id' => $rc->id,
            'meli_account_id' => $account->id,
            'idempotency_key' => 'MOV-SYN-B2-REFUND',
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_REFUND,
            'direction' => 'credit',
            'amount_cents' => 60000,
            'currency_id' => 'MXN',
            'settlement_status' => ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED,
            'occurred_at' => now(),
            'reason' => 'Reembolso parcial Syscom',
            'user_id' => $admin->id,
        ]);

        $row2 = $prof->calculateOrderProfitability($ord2->fresh(['items', 'claims']));
        $this->assertSame('partial_recovery', $row2['consolidated']['syscom_cost_disposition']);
        // Venta neta 0 - costo original 1160 + recuperación proveedor 600 = -560.00 (SIN doble beneficio)
        $this->assertSame(-56000, $row2['consolidated']['operating_profit_reconciled_cents']);
        $this->assertSame(56000, $row2['consolidated']['definitive_loss_cents']);
    }

    /**
     * Corrección C:
     * Diferencia fuentes de comisión ML (ml_billing, order_sale_fee, hypothesis_15pct),
     * etiqueta la hipótesis 15% y jamás la usa como utilidad conciliada.
     */
    public function test_correction_c_ml_fee_sources_and_hypothesis_15pct_labeling(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, '800300001', 'CuentaFeeC');
        $prof = app(ProfitabilityService::class);

        // 1. Sin sale_fee ni Billing -> hypothesis_15pct
        $ordHyp = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9853200001',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-FEE-1',
            'syscom_order_raw' => ['totales' => ['total' => 500.00], 'resumen' => ['moneda' => 'MXN']],
            'raw' => ['id' => 9853200001, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 1000.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordHyp->id,
            'item_id' => 'MLM9853201',
            'sku' => 'SYSCOM-921',
            'title' => 'Producto Sin Fee',
            'quantity' => 1,
            'unit_price' => 1000.00,
        ]);

        $rowHyp = $prof->calculateOrderProfitability($ordHyp->fresh(['items', 'claims']));
        $this->assertFalse($rowHyp['meli_fee_is_exact']);
        $this->assertTrue($rowHyp['meli_fee_is_hypothesis']);
        $this->assertSame('hypothesis_15pct', $rowHyp['meli_fee_source']);
        $this->assertStringContainsString('Hipótesis', $rowHyp['meli_fee_label']);
        $this->assertNull($rowHyp['consolidated']['ml_commission_net_cents']);
        $this->assertNull($rowHyp['consolidated']['operating_profit_reconciled_cents']);

        // 2. Con sale_fee en raw.order_items -> order_sale_fee
        $ordSaleFee = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9853200002',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-FEE-2',
            'syscom_order_raw' => ['totales' => ['total' => 500.00], 'resumen' => ['moneda' => 'MXN']],
            'raw' => [
                'id' => 9853200002,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => 1000.00,
                'order_items' => [['quantity' => 1, 'sale_fee' => 135.00]],
            ],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordSaleFee->id,
            'item_id' => 'MLM9853202',
            'sku' => 'SYSCOM-922',
            'title' => 'Producto Sale Fee',
            'quantity' => 1,
            'unit_price' => 1000.00,
        ]);

        $rowSaleFee = $prof->calculateOrderProfitability($ordSaleFee->fresh(['items', 'claims']));
        $this->assertTrue($rowSaleFee['meli_fee_is_exact']);
        $this->assertFalse($rowSaleFee['meli_fee_is_hypothesis']);
        $this->assertSame('order_sale_fee', $rowSaleFee['meli_fee_source']);

        // 3. Con ledger Billing ML -> ml_billing
        MeliOrderFinancialReconciliation::query()->create([
            'meli_order_id' => $ordSaleFee->id,
            'meli_account_id' => $account->id,
            'order_id' => $ordSaleFee->order_id,
            'commission_original_cents' => 14000,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 14000,
            'reconciliation_status' => 'platform_reconciled',
        ]);
        $rowBilling = $prof->calculateOrderProfitability($ordSaleFee->fresh(['items', 'claims']));
        $this->assertTrue($rowBilling['meli_fee_is_exact']);
        $this->assertFalse($rowBilling['meli_fee_is_hypothesis']);
        $this->assertSame('ml_billing', $rowBilling['meli_fee_source']);
        $this->assertSame(140.00, $rowBilling['meli_fee']);

        // 4. CSV export incluye columna Fuente Comision ML y muestra la hipótesis
        $resp = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=este_mes');
        $resp->assertStatus(200);
        $csv = $resp->streamedContent();
        $this->assertStringContainsString('Fuente Comision ML', $csv);
        $this->assertStringContainsString('Hipótesis 15%', $csv);
    }

    /**
     * Corrección D:
     * Banderas deshabilitadas por defecto bloquean en backend (HTTP 423 + excepción de dominio)
     * incluso para admin, con cero escrituras en BD, manteniendo consulta/CSV/expedientes activos.
     */
    public function test_correction_d_default_backend_locks_block_sensitive_operations_even_for_admin(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, '800400001', 'CuentaLocksD');

        // Confirmar valores por defecto en config
        $this->assertFalse((bool) config('profitability.official_settlements_enabled'));
        $this->assertFalse((bool) config('profitability.mp_import_enabled'));
        $this->assertFalse((bool) config('profitability.return_restock_enabled'));

        // 1. Rutas HTTP devuelven 423 Locked incluso para admin y dejan 0 registros creados
        $this->actingAs($admin)
            ->post('/rentabilidad-comisiones/cierres/reglas', [
                'name' => 'Regla Bloqueada',
                'beneficiary_user_id' => $admin->id,
                'channel_scope' => 'both',
                'base_type' => 'reconciled_operating_profit',
                'rate_pct' => 10,
                'effective_from' => now()->toDateString(),
            ])
            ->assertStatus(423);

        $this->actingAs($admin)
            ->post('/rentabilidad-comisiones/cierres/generar', [
                'period_ym' => now()->format('Y-m'),
                'channel_scope' => 'both',
            ])
            ->assertStatus(423);

        $csvFile = UploadedFile::fake()->createWithContent('mp.csv', "SOURCE_ID,GROSS_AMOUNT\n123,100.00\n");
        $this->actingAs($admin)
            ->post('/rentabilidad-comisiones/mercado-pago/preview', [
                'meli_account_id' => $account->id,
                'report_type' => 'release_report',
                'report_file' => $csvFile,
            ])
            ->assertStatus(423);

        $this->assertSame(0, DB::table('commission_rules')->count());
        $this->assertSame(0, DB::table('monthly_closes')->count());
        $this->assertSame(0, DB::table('mp_report_imports')->count());

        // 2. Bloqueo en capa de servicio (defensa en profundidad)
        try {
            app(CommissionRuleService::class)->createRule(['name' => 'X'], $admin);
            $this->fail('CommissionRuleService::createRule debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        try {
            app(MonthlyCloseService::class)->generateDraft(now()->format('Y-m'), 'both', null, $admin);
            $this->fail('MonthlyCloseService::generateDraft debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        try {
            app(MercadoPagoReportImporterService::class)->createPreviewFromFile('dummy.csv', 'mp.csv', null, $account, $admin);
            $this->fail('MercadoPagoReportImporterService::createPreviewFromFile debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        // 3. Reingreso a inventario bloqueado en HTTP 423 por defecto
        $ord = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9853300001',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'raw' => ['id' => 9853300001, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 1000.00],
            'created_at' => now(),
        ]);
        $rc = ReturnCase::query()->create([
            'case_key' => 'RC-SYN-D1',
            'meli_order_id' => $ord->id,
            'meli_account_id' => $account->id,
            'order_id' => $ord->order_id,
            'channel' => 'llantas',
            'status' => ReturnCase::STATUS_PENDIENTE_INSPECCION,
            'created_by' => $admin->id,
        ]);
        $rcItem = ReturnCaseItem::query()->create([
            'return_case_id' => $rc->id,
            'item_key' => 'ITEM-SYN-D1',
            'sku' => 'SYN-LOCK-01',
            'title' => 'Llanta Bloqueo',
            'commercial_qty_sold' => 1,
            'physical_qty_sold' => 1,
            'qty_claimed' => 1,
            'qty_received_physical' => 1,
            'unit_acquisition_cost_cents' => 50000,
            'total_acquisition_cost_cents' => 50000,
            'physical_condition' => ReturnCaseItem::CONDITION_PENDIENTE_INSPECCION,
            'disposition' => 'pendiente',
        ]);

        $this->actingAs($admin)
            ->post("/rentabilidad-comisiones/devoluciones/{$rc->id}/items/{$rcItem->id}/restock", [
                'quantity' => 1,
            ])
            ->assertStatus(423);

        // 4. Consulta principal y exportación CSV siguen funcionando normalmente (200 OK)
        $this->actingAs($admin)
            ->get('/rentabilidad-comisiones')
            ->assertStatus(200);

        $this->actingAs($admin)
            ->get('/rentabilidad-comisiones/export?period=este_mes')
            ->assertStatus(200);
    }
}
