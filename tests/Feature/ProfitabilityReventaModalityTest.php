<?php

namespace Tests\Feature;

use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliAccountTaxProfile;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\Profitability\MeliFinancialEventSyncService;
use App\Services\Profitability\MeliOrderReconciliationCalculator;
use App\Services\Profitability\MeliSaleModalityClassifier;
use App\Services\Profitability\OrderConsolidatedEconomicsService;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityReventaModalityTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $u = User::factory()->create();
        $u->role = User::ROLE_ADMIN;
        $u->save();

        return $u;
    }

    private function createAccountWithConventionalTaxProfile(User $owner, string $meliUserId = '1000001', string $nickname = 'CuentaPrincipal'): MeliAccount
    {
        $account = MeliAccount::query()->create([
            'user_id' => $owner->id,
            'meli_user_id' => $meliUserId,
            'nickname' => $nickname,
            'access_token' => 'TOK_'.uniqid(),
            'refresh_token' => 'REF_'.uniqid(),
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        // Perfil fiscal convencional habilitado (8% IVA + 1% ISR sobre base sin IVA)
        MeliAccountTaxProfile::query()->create([
            'meli_account_id' => $account->id,
            'enabled' => true,
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 1.0,
            'effective_from' => Carbon::parse('2026-01-01'),
        ]);

        return $account;
    }

    private function createDocumentedReventaOrder(MeliAccount $account, array $overrides = []): MeliOrder
    {
        $raw = array_merge([
            'id' => 2000020071514656,
            'status' => 'paid',
            'currency_id' => 'MXN',
            'total_amount' => 866.15,
            'paid_amount' => 1217.76,
            'date_created' => '2026-12-08T12:00:00-07:00',
            'tags' => ['paid', 'delivered', 'resale'],
            'context' => [
                'channel' => 'marketplace',
                'site' => 'MLM',
                'flows' => ['resale'],
            ],
            'resale_details' => [
                'listing_price' => 1128.50,
                'ml_commission' => 152.35,
                'ml_shipping' => 110.00,
                'buyer_paid_amount' => 1217.76,
                'seller_taxes' => 0.00,
            ],
            'order_items' => [
                [
                    'item' => [
                        'id' => 'MLM225956001',
                        'seller_sku' => 'SYSCOM-225956',
                    ],
                    'quantity' => 1,
                    'unit_price' => 866.15,
                    'full_unit_price' => 1128.50,
                    'sale_fee' => 0.0,
                    'listing_type_id' => 'gold_special',
                ],
            ],
            'payments' => [
                [
                    'id' => 9900112233,
                    'status' => 'approved',
                    'transaction_amount' => 866.15,
                    'total_paid_amount' => 1217.76,
                    'marketplace_fee' => 0.0,
                    'shipping_cost' => 0.0,
                ],
            ],
            'shipping' => ['id' => 48766992061],
        ], $overrides['raw'] ?? []);

        unset($overrides['raw']);

        $order = MeliOrder::query()->create(array_merge([
            'meli_account_id' => $account->id,
            'order_id' => '2000020071514656',
            'status' => 'paid',
            'shipping_id' => '48766992061',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-225956',
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'MXN', 'fecha_creacion' => '2026-12-08T12:05:00-07:00'],
                'totales' => ['total' => 651.18],
            ],
            'raw' => $raw,
            'created_at' => Carbon::parse('2026-12-08 12:00:00'),
        ], $overrides));

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM225956001',
            'sku' => 'SYSCOM-225956',
            'title' => 'Equipo Syscom Reventa',
            'quantity' => 1,
            'unit_price' => 866.15,
        ]);

        return $order;
    }

    /**
     * Prueba obligatoria 1:
     * Venta convencional con comisión, envío y retenciones preserva cálculo exacto tradicional.
     */
    public function test_conventional_sale_with_commission_shipping_and_taxes_preserved(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '2000099900000001',
            'status' => 'paid',
            'shipping_id' => '48766999001',
            'shipping_status' => 'delivered',
            'seller_shipping_cost' => 110.00,
            'seller_shipping_cost_source' => 'api_costs',
            'syscom_order_folio' => 'SYS-CONV-1',
            'syscom_order_raw' => ['resumen' => ['moneda' => 'MXN'], 'totales' => ['total' => 651.18]],
            'raw' => [
                'id' => 2000099900000001,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => 1128.50,
                'paid_amount' => 1128.50,
                'tags' => ['paid', 'delivered'],
                'context' => ['channel' => 'marketplace', 'site' => 'MLM', 'flows' => ['catalog']],
                'order_items' => [
                    [
                        'item' => ['id' => 'MLMCONV1', 'seller_sku' => 'SYSCOM-225956'],
                        'quantity' => 1,
                        'unit_price' => 1128.50,
                        'full_unit_price' => 1128.50,
                        'sale_fee' => 152.35,
                    ],
                ],
            ],
            'created_at' => Carbon::parse('2026-12-08 10:00:00'),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLMCONV1',
            'sku' => 'SYSCOM-225956',
            'title' => 'Equipo Convencional',
            'quantity' => 1,
            'unit_price' => 1128.50,
        ]);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order);

        $this->assertSame(MeliSaleModalityClassifier::MODALITY_CONVENTIONAL, $row['sale_modality']);
        $this->assertSame('gross_sale', $row['revenue_basis']);
        $this->assertEquals(1128.50, $row['gross_sale']);
        $this->assertEquals(152.35, $row['meli_fee']);
        $this->assertSame('order_sale_fee', $row['meli_fee_source']);
        $this->assertEquals(110.00, $row['shipping_fee']);
        $this->assertSame('confirmed_api', $row['shipping_cost_status']);
        // Perfil fiscal convencional aplicado (8% IVA + 1% ISR sobre 1128.50 / 1.16 = 972.8448 -> IVA 77.83, ISR 9.73 -> 87.56)
        $this->assertSame('estimated_profile', $row['tax_status']);
        $this->assertEquals(87.56, $row['taxes_fee']);
        // Utilidad operativa: 1128.50 - 152.35 - 110.00 - 651.18 = 214.97
        $this->assertEquals(214.97, $row['operating_profit_estimated']);
        $this->assertSame(21497, $row['operating_profit_estimated_cents']);
        // Flujo neto tras retenciones: 214.97 - 87.56 = 127.41
        $this->assertEquals(127.41, $row['net_profit']);
    }

    /**
     * Prueba obligatoria 2:
     * Reventa con los valores del caso documentado (pedido 2000020071514656):
     * - 1128.50 - 152.35 - 110.00 = 866.15
     * - Utilidad esperada: 214.97 (21497 centavos), pendiente de conciliación financiera definitiva.
     * - Sin hipótesis 15%, sin doble envío $110, sin perfil fiscal convencional automático.
     */
    public function test_reventa_documented_case_2000020071514656_yields_21497_cents_pending_reconciliation(): void
    {
        config()->set('syscom.meli_recibes_estimate.shipping_absorb_mxn', 110.0);

        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $order = $this->createDocumentedReventaOrder($account);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order);

        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $row['sale_modality']);
        $this->assertSame('Reventa ML', $row['sale_modality_label']);
        $this->assertSame('seller_net_product_value', $row['revenue_basis']);

        // Separación explícita de importes
        $this->assertEquals(1128.50, $row['listing_price']);
        $this->assertEquals(1217.76, $row['buyer_paid_amount']);
        $this->assertEquals(866.15, $row['seller_revenue']);
        $this->assertEquals(866.15, $row['gross_sale']);
        $this->assertEquals(152.35, $row['ml_borne_commission']);
        $this->assertEquals(110.00, $row['ml_borne_shipping']);

        // Sin doble descuento de comisión (NO 15% = 129.92) ni envío (NO 110.00)
        $this->assertEquals(0.0, $row['meli_fee']);
        $this->assertFalse($row['meli_fee_is_hypothesis']);
        $this->assertSame('reventa_included', $row['meli_fee_source']);
        $this->assertEquals(0.0, $row['shipping_fee']);
        $this->assertSame('reventa_ml_borne', $row['shipping_cost_status']);

        // Impuestos mostrados al vendedor $0.00 (no aplicó perfil fiscal convencional 8%/1%)
        $this->assertEquals(0.0, $row['taxes_fee']);
        $this->assertSame('real', $row['tax_status']);

        // Utilidad esperada exacta: 866.15 - 651.18 = 214.97 (21497 centavos), pendiente de conciliación
        $this->assertEquals(866.15, $row['meli_net_received']);
        $this->assertEquals(214.97, $row['operating_profit_estimated']);
        $this->assertSame(21497, $row['operating_profit_estimated_cents']);
        $this->assertEquals(214.97, $row['net_profit']);
        $this->assertSame(21497, $row['net_profit_cents']);
        $this->assertTrue($row['is_pending_reconciliation']);
        $this->assertNotSame(OrderConsolidatedEconomicsService::QUALITY_CONCILIADA, $row['consolidated']['quality_state']);
        $this->assertNull($row['consolidated']['operating_profit_reconciled_cents']);
    }

    /**
     * Prueba obligatoria 3:
     * Reventa con cargos adicionales reales, bonificaciones y retenciones fiscales reales en Billing.
     */
    public function test_reventa_with_real_additional_charges_bonuses_and_real_taxes(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $order = $this->createDocumentedReventaOrder($account, ['order_id' => '2000020071514657']);

        // Cargo adicional real a cargo del vendedor ($35.00), bonificación ($5.00), envío adicional real ($25.00), IVA real ($12.00) e ISR real ($8.00)
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:extra-cv-1',
            'idempotency_key' => hash('sha256', 'reventa-extra-cv-1'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'commission',
            'movement_type' => 'CHARGE',
            'movement_subtype' => 'CV',
            'amount_cents' => -3500,
            'raw_amount_cents' => 3500,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-12-08 12:10:00'),
            'accounting_period' => '2026-12',
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:extra-bv-1',
            'idempotency_key' => hash('sha256', 'reventa-extra-bv-1'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'commission',
            'movement_type' => 'BONUS',
            'movement_subtype' => 'BV',
            'amount_cents' => 500,
            'raw_amount_cents' => 500,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-12-08 12:11:00'),
            'accounting_period' => '2026-12',
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:extra-cxd-1',
            'idempotency_key' => hash('sha256', 'reventa-extra-cxd-1'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'shipping_outbound',
            'movement_type' => 'CHARGE',
            'movement_subtype' => 'CXD',
            'amount_cents' => -2500,
            'raw_amount_cents' => 2500,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-12-08 12:12:00'),
            'accounting_period' => '2026-12',
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:extra-iva-1',
            'idempotency_key' => hash('sha256', 'reventa-extra-iva-1'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'tax_iva',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'IVA',
            'amount_cents' => -1200,
            'raw_amount_cents' => 1200,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-12-08 12:13:00'),
            'accounting_period' => '2026-12',
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:extra-isr-1',
            'idempotency_key' => hash('sha256', 'reventa-extra-isr-1'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'tax_isr',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'ISR',
            'amount_cents' => -800,
            'raw_amount_cents' => 800,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-12-08 12:14:00'),
            'accounting_period' => '2026-12',
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);

        app(MeliOrderReconciliationCalculator::class)->recalculateForOrder($order);
        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh());

        $this->assertEquals(30.00, $row['meli_fee']);
        $this->assertSame('ml_billing', $row['meli_fee_source']);
        $this->assertEquals(25.00, $row['shipping_fee']);
        $this->assertSame('confirmed_billing', $row['shipping_cost_status']);
        $this->assertEquals(20.00, $row['taxes_fee']);
        $this->assertSame('real', $row['tax_status']);
        $this->assertSame('ml_billing_ledger', $row['tax_source']);

        // Operativa: 866.15 - 30.00 - 25.00 - 651.18 = 159.97 (15997 centavos)
        $this->assertEquals(159.97, $row['operating_profit_estimated']);
        $this->assertSame(15997, $row['operating_profit_estimated_cents']);
        // Flujo neto: 866.15 - 30.00 - 25.00 - 20.00 - 651.18 = 139.97 (13997 centavos)
        $this->assertEquals(791.15, $row['meli_net_received']);
        $this->assertEquals(139.97, $row['net_profit']);
        $this->assertSame(13997, $row['net_profit_cents']);
    }

    /**
     * Prueba obligatoria 4:
     * Reventa cancelada o devuelta bloquea utilidad definitiva y queda pendiente de conciliación.
     */
    public function test_reventa_cancelled_or_returned_blocks_definitive_profit(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $order = $this->createDocumentedReventaOrder($account, [
            'order_id' => '2000020071514658',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
        ]);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order);

        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $row['sale_modality']);
        $this->assertTrue($row['is_cancelled_or_returned']);
        $this->assertNull($row['operating_profit_estimated']);
        $this->assertNull($row['net_profit']);
        $this->assertNull($row['meli_net_received']);
        $this->assertTrue($row['is_pending_reconciliation']);
        $this->assertNull($row['consolidated']['operating_profit_reconciled_cents']);
        $this->assertContains(
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_DEVOLUCION,
            $row['consolidated']['pending_reasons']
        );
    }

    /**
     * Prueba obligatoria 5:
     * Reventa sin información financiera suficiente (sin costo histórico ni evidencia fiscal)
     * NO aplica perfil fiscal convencional, NO asume $0 de impuestos ni hipótesis 15%.
     */
    public function test_reventa_without_sufficient_financial_info_stays_incomplete(): void
    {
        config()->set('syscom.meli_recibes_estimate.shipping_absorb_mxn', 110.0);

        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $order = $this->createDocumentedReventaOrder($account, [
            'order_id' => '2000020071514659',
            'syscom_order_folio' => null,
            'syscom_order_raw' => null,
            'raw' => [
                'id' => 2000020071514659,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => 866.15,
                'paid_amount' => 1217.76,
                'tags' => ['paid', 'resale'],
                'context' => ['channel' => 'marketplace', 'site' => 'MLM', 'flows' => ['resale']],
                'resale_details' => ['listing_price' => 1128.50], // SIN seller_taxes
                'order_items' => [
                    [
                        'item' => ['id' => 'MLM_NO_COST', 'seller_sku' => 'SYSCOM-UNKNOWN-999'],
                        'quantity' => 1,
                        'unit_price' => 866.15,
                        'full_unit_price' => 1128.50,
                        'sale_fee' => 0.0,
                    ],
                ],
                'shipping' => ['id' => 48766992099],
            ],
        ]);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order);

        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $row['sale_modality']);
        $this->assertFalse($row['meli_fee_is_hypothesis']);
        $this->assertEquals(0.0, $row['meli_fee']);
        $this->assertEquals(0.0, $row['shipping_fee']);
        $this->assertSame('reventa_pending_tax_evidence', $row['tax_status']);
        $this->assertNull($row['taxes_fee']);
        $this->assertNull($row['meli_net_received']);
        $this->assertNull($row['operating_profit_estimated']);
        $this->assertNull($row['net_profit']);
        $this->assertTrue($row['is_pending_reconciliation']);
    }

    /**
     * Prueba obligatoria 6:
     * Ausencia de doble descuento al sincronizar Billing y /shipments/{id}/costs posteriormente.
     * - Si Billing trae cargos marcados como absorbidos por ML en REVENTA (CV=152.35, CXD=110.00)
     *   y /shipments/{id}/costs devuelve 110.00, NO se vuelven a descontar del neto de $866.15.
     * - Si Billing devuelve results vacíos para REVENTA, tampoco cae en hipótesis 15% ni envío $110.
     */
    public function test_reventa_syncing_billing_subsequently_does_not_double_deduct(): void
    {
        config()->set('syscom.meli_recibes_estimate.shipping_absorb_mxn', 110.0);

        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $order = $this->createDocumentedReventaOrder($account);

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [
                    [
                        'order_id' => '2000020071514656',
                        'details' => [
                            [
                                'charge_info' => [
                                    'detail_id' => '90001',
                                    'detail_type' => 'CHARGE',
                                    'detail_sub_type' => 'CV',
                                    'detail_amount' => 152.35,
                                    'payer' => 'mercadolibre',
                                    'resale_included' => true,
                                    'creation_date_time' => '2026-12-08T12:01:00',
                                    'currency_id' => 'MXN',
                                ],
                            ],
                            [
                                'charge_info' => [
                                    'detail_id' => '90002',
                                    'detail_type' => 'CHARGE',
                                    'detail_sub_type' => 'CXD',
                                    'detail_amount' => 110.00,
                                    'borne_by' => 'mercadolibre',
                                    'resale_included' => true,
                                    'creation_date_time' => '2026-12-08T12:01:05',
                                    'currency_id' => 'MXN',
                                ],
                            ],
                        ],
                        'payment_info' => [],
                    ],
                ],
            ], 200),
            'https://api.mercadolibre.com/shipments/48766992061/costs*' => Http::response([
                'gross_amount' => 110.00,
                'senders' => [['cost' => 110.00]],
            ], 200),
        ]);

        $syncStats = app(MeliFinancialEventSyncService::class)->sync([
            'account' => $account->id,
            'order_id' => $order->order_id,
            'max' => 5,
            'delay_ms' => 0,
        ]);
        $this->assertSame('completed', $syncStats['status']);

        // Eventos informativos preservados en auditoría como absorbed_by_ml_reventa
        $this->assertSame(
            2,
            FinancialSourceEvent::query()
                ->where('meli_order_id', $order->id)
                ->where('reconciliation_status', 'absorbed_by_ml_reventa')
                ->count()
        );

        // Registrar liberación de efectivo MP por los $866.15 recibidos
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'source' => 'mp_release_report',
            'external_event_id' => 'mp:rel:86615',
            'idempotency_key' => hash('sha256', 'mp-rel-2000020071514656'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'cash_release',
            'movement_type' => 'RELEASE',
            'amount_cents' => 86615,
            'raw_amount_cents' => 86615,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-12-10 10:00:00'),
            'accounting_period' => '2026-12',
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh());

        $this->assertEquals(0.0, $row['meli_fee']);
        $this->assertSame('reventa_included_confirmed', $row['meli_fee_source']);
        $this->assertEquals(0.0, $row['shipping_fee']);
        $this->assertSame('reventa_ml_borne_confirmed', $row['shipping_cost_status']);
        $this->assertEquals(214.97, $row['operating_profit_estimated']);
        $this->assertSame(21497, $row['operating_profit_estimated_cents']);
        $this->assertEquals(214.97, $row['net_profit']);
        $this->assertSame(21497, $row['net_profit_cents']);
        $this->assertSame(21497, $row['consolidated']['operating_profit_reconciled_cents']);
        $this->assertSame(21497, $row['consolidated']['reconciled_cashflow_cents']);
        $this->assertSame(OrderConsolidatedEconomicsService::QUALITY_CONCILIADA, $row['consolidated']['quality_state']);
    }

    /**
     * Prueba de clasificación ambigua (Requisito 10):
     * Si la modalidad no puede determinarse de forma fiable (ej. sale_fee=0 explícito + paid_amount > total_amount
     * sin tag/flow verificable de REVENTA ni CV en Billing), se marca como pending_classification.
     */
    public function test_ambiguous_modality_marked_pending_classification_and_blocks_profit(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);

        $ambiguousOrder = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '2000020071514999',
            'status' => 'paid',
            'shipping_id' => '48766992999',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-AMB-1',
            'syscom_order_raw' => ['resumen' => ['moneda' => 'MXN'], 'totales' => ['total' => 651.18]],
            'raw' => [
                'id' => 2000020071514999,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => 866.15,
                'paid_amount' => 1217.76,
                'tags' => ['paid', 'delivered'], // SIN tag ni flow de reventa
                'order_items' => [
                    [
                        'item' => ['id' => 'MLM_AMB_1', 'seller_sku' => 'SYSCOM-225956'],
                        'quantity' => 1,
                        'unit_price' => 866.15,
                        'full_unit_price' => 1128.50,
                        'sale_fee' => 0.0, // sale_fee=0 explícito + divergencia de precios sin marcador REVENTA
                    ],
                ],
            ],
            'created_at' => Carbon::parse('2026-12-08 13:00:00'),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ambiguousOrder->id,
            'item_id' => 'MLM_AMB_1',
            'sku' => 'SYSCOM-225956',
            'title' => 'Equipo Ambiguo',
            'quantity' => 1,
            'unit_price' => 866.15,
        ]);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($ambiguousOrder);

        $this->assertSame(MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION, $row['sale_modality']);
        $this->assertFalse($row['meli_fee_is_hypothesis']);
        $this->assertNull($row['operating_profit_estimated']);
        $this->assertNull($row['net_profit']);
        $this->assertTrue($row['is_pending_reconciliation']);
        $this->assertSame(
            OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_CLASIFICACION,
            $row['consolidated']['quality_state']
        );
        $this->assertNull($row['consolidated']['operating_profit_reconciled_cents']);
    }

    /**
     * Prueba obligatoria 7:
     * Consistencia entre dashboard (getSummary), CSV, ledger consolidado y simulador de comisiones.
     */
    public function test_consistency_across_dashboard_csv_ledger_and_commission_simulator(): void
    {
        config()->set('syscom.meli_recibes_estimate.shipping_absorb_mxn', 110.0);

        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $this->createDocumentedReventaOrder($account);

        $filters = [
            'period' => 'personalizado',
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'channel' => 'syscom',
            'commission_pct' => 10,
            'commission_base' => 'profit',
        ];

        $summary = app(ProfitabilityService::class)->getSummary($filters);

        $this->assertEquals(866.15, $summary['metrics']['total_sales_gross']);
        $this->assertEquals(0.0, $summary['metrics']['total_meli_fees']);
        $this->assertEquals(0.0, $summary['metrics']['total_shipping_fees']);
        $this->assertEquals(0.0, $summary['metrics']['total_taxes_fees']);
        $this->assertEquals(651.18, $summary['metrics']['total_product_cost']);
        $this->assertEquals(214.97, $summary['metrics']['total_operating_profit_estimated']);
        $this->assertEquals(214.97, $summary['metrics']['total_net_profit']);
        $this->assertSame(1, $summary['metrics']['data_quality']['reventa_orders_count']);
        $this->assertSame(0, $summary['metrics']['data_quality']['hypothesis_fee_orders_count']);

        // Simulador de comisión consistente: 10% sobre $214.97 = $21.50
        $this->assertEquals(21.50, $summary['metrics']['commission']['user_amount']);
        $this->assertEquals(193.47, $summary['metrics']['commission']['company_amount']);

        // Exportación CSV consistente con modalidad y desglose de importes
        $response = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?'.http_build_query($filters));
        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Modalidad Venta', $csv);
        $this->assertStringContainsString('Precio Publicacion (MXN)', $csv);
        $this->assertStringContainsString('Pagado Comprador (MXN)', $csv);
        $this->assertStringContainsString('Ingreso Vendedor / Venta Bruta (MXN)', $csv);
        $this->assertStringContainsString('Reventa ML', $csv);
        $this->assertStringContainsString('1128.50', $csv);
        $this->assertStringContainsString('1217.76', $csv);
        $this->assertStringContainsString('866.15', $csv);
        $this->assertStringContainsString('214.97', $csv);
    }

    /**
     * Prueba con fixture real sanitizado del diagnóstico productivo (PASO 5.5.6 — pedido 2000020071514656):
     * - tags=['b2b','catalog','paid','not_delivered'], context.flows=['catalog','b2b'], buying_mode='buy_equals_pay'
     * - sale_fee=null, marketplace_fee=null, full_unit_price=null, taxes.amount=null, payments[0].taxes_amount=0
     * - total_amount=866.15, paid_amount=866.15 (NO es el pago del comprador final 1217.76)
     * - shipping_raw.order_cost=1128.50, shipping_option.list_cost=110, senders[0].cost=110
     * - Billing HTTP 200 results_count=0 (vacío NO equivale a conciliado ni a impuestos $0 definitivos)
     * - Utilidad operativa estimada: 21497 centavos ($214.97), pendiente de conciliación y NO elegible para liquidación.
     */
    public function test_real_production_diagnostic_fixture_2000020071514656_reventa_confirmed(): void
    {
        config()->set('syscom.meli_recibes_estimate.shipping_absorb_mxn', 110.0);

        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '2000020071514656',
            'status' => 'paid',
            'shipping_id' => '48766992061',
            'shipping_status' => 'ready_to_ship',
            'shipping_raw' => [
                'id' => 48766992061,
                'order_cost' => 1128.50,
                'shipping_option' => ['cost' => 0, 'list_cost' => 110],
                'lead_time' => ['cost' => 0, 'list_cost' => 110],
            ],
            'seller_shipping_cost' => 110.00,
            'seller_shipping_cost_source' => 'api_costs',
            'seller_shipping_cost_raw' => [
                'senders' => [['cost' => 110, 'save' => 110, 'discounts' => [['type' => 'mandatory', 'promoted_amount' => 110]]]],
                'receiver' => ['cost' => 0],
            ],
            'syscom_order_folio' => 'SYS-REAL-225956',
            'syscom_order_raw' => [
                'resumen' => ['moneda' => 'MXN', 'fecha_creacion' => '2026-12-08T12:00:00-07:00'],
                'totales' => ['subtotal' => 561.36, 'iva' => 89.82, 'total' => 651.18],
            ],
            'raw' => [
                'id' => 2000020071514656,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'buying_mode' => 'buy_equals_pay',
                'total_amount' => 866.15,
                'paid_amount' => 866.15,
                'tags' => ['b2b', 'catalog', 'paid', 'not_delivered'],
                'context' => [
                    'channel' => 'marketplace',
                    'site' => 'MLM',
                    'flows' => ['catalog', 'b2b'],
                ],
                'taxes' => ['amount' => null],
                'order_items' => [
                    [
                        'item' => ['id' => 'MLM5959997090', 'seller_sku' => 'SYSCOM-225956'],
                        'quantity' => 1,
                        'unit_price' => 866.15,
                        'full_unit_price' => null,
                        'sale_fee' => null,
                    ],
                ],
                'payments' => [
                    [
                        'id' => 7700112233,
                        'status' => 'approved',
                        'transaction_amount' => 866.15,
                        'marketplace_fee' => null,
                        'shipping_cost' => 0,
                        'taxes_amount' => 0,
                    ],
                ],
                'shipping' => ['id' => 48766992061],
            ],
            'created_at' => Carbon::parse('2026-12-08 12:00:00'),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM5959997090',
            'sku' => 'SYSCOM-225956',
            'title' => 'Producto Real Reventa',
            'quantity' => 1,
            'unit_price' => 866.15,
        ]);

        // Sincronizar Billing vacío (HTTP 200, results=[]) + shipment costs (senders[0].cost=110)
        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response(['results' => []], 200),
            'https://api.mercadolibre.com/shipments/48766992061/costs*' => Http::response([
                'senders' => [['cost' => 110, 'save' => 110]],
                'receiver' => ['cost' => 0],
            ], 200),
        ]);

        app(MeliFinancialEventSyncService::class)->sync([
            'account' => $account->id,
            'order_id' => $order->order_id,
            'max' => 5,
            'delay_ms' => 0,
        ]);

        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh());

        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $row['sale_modality']);
        // Clasificación combinada B2B de un único pedido real permanece provisional (probable), no universalmente confirmada
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_PROBABLE, $row['sale_modality_confidence']);
        $this->assertSame('api_b2b_reventa_combined', $row['sale_modality_source']);

        // Precio histórico desde shipping_raw.order_cost (1128.50), NO precio actual del item (1137.70)
        $this->assertEquals(1128.50, $row['listing_price']);
        // paid_amount (866.15) es el pago de la orden del vendedor, NO el del comprador final
        $this->assertEquals(866.15, $row['order_paid_amount']);
        $this->assertNull($row['buyer_paid_amount']);
        $this->assertEquals(866.15, $row['seller_revenue']);

        // Sin doble descuento del 15% ni de los $110 informativos de senders[0].cost
        $this->assertEquals(0.0, $row['meli_fee']);
        $this->assertFalse($row['meli_fee_is_hypothesis']);
        $this->assertSame('reventa_included', $row['meli_fee_source']);
        $this->assertEquals(0.0, $row['shipping_fee']);
        $this->assertSame('reventa_ml_borne', $row['shipping_cost_status']);

        // NO asume retenciones IVA/ISR = $0 definitivas por payments.taxes_amount=0 ni Billing vacío
        $this->assertSame('reventa_pending_tax_evidence', $row['tax_status']);
        $this->assertNull($row['taxes_fee']);
        $this->assertNull($row['meli_net_received']);
        $this->assertNull($row['net_profit']);

        // Utilidad operativa estimada exacta: 866.15 - 651.18 = 214.97 (21497 centavos), NO conciliada
        $this->assertEquals(214.97, $row['operating_profit_estimated']);
        $this->assertSame(21497, $row['operating_profit_estimated_cents']);
        $this->assertTrue($row['is_pending_reconciliation']);
        $this->assertNotSame(OrderConsolidatedEconomicsService::QUALITY_CONCILIADA, $row['consolidated']['quality_state']);
        $this->assertNull($row['consolidated']['operating_profit_reconciled_cents']);
    }

    /**
     * Valida distinción entre:
     * - B2B no confirmada como reventa (sin order_cost > total_amount ni resale_enabled) -> pending_classification (ambiguous)
     * - B2B con sale_fee > 0 -> conventional (confirmed)
     * - Publicación con resale_enabled aislada en venta con sale_fee > 0 -> conventional (resale_enabled solo NO fuerza reventa)
     */
    public function test_b2b_unconfirmed_vs_b2b_conventional_vs_resale_enabled_alone(): void
    {
        $admin = $this->createAdmin();
        $account = $this->createAccountWithConventionalTaxProfile($admin);
        $classifier = new MeliSaleModalityClassifier();

        // 1) B2B sin comisión pero SIN order_cost divergente ni resale_enabled -> pending_classification
        $b2bUnconfirmed = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '2000020071515001',
            'status' => 'paid',
            'raw' => [
                'buying_mode' => 'buy_equals_pay',
                'total_amount' => 866.15,
                'paid_amount' => 866.15,
                'tags' => ['b2b', 'paid'],
                'context' => ['flows' => ['b2b']],
                'order_items' => [['unit_price' => 866.15, 'sale_fee' => null]],
                'payments' => [['transaction_amount' => 866.15, 'marketplace_fee' => null]],
            ],
            'shipping_raw' => ['order_cost' => 866.15],
        ]);
        $res1 = $classifier->classify($b2bUnconfirmed);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_PENDING_CLASSIFICATION, $res1['modality']);
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_AMBIGUOUS, $res1['confidence']);

        // 2) B2B + buy_equals_pay + sale_fee=null + publicación local resale_enabled (sin order_cost aún) -> reventa (probable)
        $res2 = $classifier->classify($b2bUnconfirmed, null, null, ['tags' => ['resale_enabled']]);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_REVENTA, $res2['modality']);
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_PROBABLE, $res2['confidence']);

        // 3) B2B convencional con sale_fee > 0 -> conventional (confirmed)
        $b2bConventional = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '2000020071515002',
            'status' => 'paid',
            'raw' => [
                'buying_mode' => 'buy_it_now',
                'total_amount' => 1128.50,
                'tags' => ['b2b', 'paid'],
                'context' => ['flows' => ['b2b']],
                'order_items' => [['unit_price' => 1128.50, 'sale_fee' => 152.35]],
            ],
        ]);
        $res3 = $classifier->classify($b2bConventional, null, null, ['tags' => ['resale_enabled']]);
        $this->assertSame(MeliSaleModalityClassifier::MODALITY_CONVENTIONAL, $res3['modality']);
        $this->assertSame(MeliSaleModalityClassifier::CONFIDENCE_CONFIRMED, $res3['confidence']);
    }
}
