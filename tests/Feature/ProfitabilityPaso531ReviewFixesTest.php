<?php

namespace Tests\Feature;

use App\Exceptions\ProfitabilityFeatureDisabledException;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\FinancialSourceEvent;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MonthlyClose;
use App\Models\MonthlyCloseAdjustment;
use App\Models\RecoveredLotConsumption;
use App\Models\RecoveredMerchandiseLot;
use App\Models\ReturnCase;
use App\Models\ReturnCaseItem;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use App\Services\Profitability\MonthlyCloseService;
use App\Services\Profitability\OrderConsolidatedEconomicsService;
use App\Services\Profitability\ProfitabilityService;
use App\Services\Profitability\RecoveredInventoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityPaso531ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = User::ROLE_ADMIN, string $name = 'Admin'): User
    {
        $user = User::factory()->create(['name' => $name]);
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
     * H1: Con registros preexistentes y PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED=false,
     * voidClose y createCrossPeriodAdjustment están bloqueados en controlador (HTTP 423) y servicio
     * sin producir escrituras en BD.
     */
    public function test_h1_void_close_and_adjustments_blocked_with_preexisting_records(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN, 'AdminH1');
        $beneficiary = $this->createUser('user', 'BenefH1');
        $account = $this->createAccount($admin, '810100001', 'CuentaH1');

        $rule = CommissionRule::query()->create([
            'name' => 'Regla Preexistente H1',
            'beneficiary_user_id' => $beneficiary->id,
            'meli_account_id' => $account->id,
            'channel' => 'syscom',
            'calculation_base' => 'reconciled_operating_profit',
            'rate_bps' => 1000,
            'effective_from' => now()->startOfMonth()->toDateString(),
            'status' => CommissionRule::STATUS_AUTHORIZED,
            'created_by_user_id' => $admin->id,
            'authorized_by_user_id' => $admin->id,
            'authorized_at' => now(),
        ]);

        $close = MonthlyClose::query()->create([
            'close_key' => 'CLOSE-H1-PREEXIST',
            'period_ym' => now()->format('Y-m'),
            'channel' => 'syscom',
            'meli_account_id' => $account->id,
            'commission_rule_id' => $rule->id,
            'status' => MonthlyClose::STATUS_APROBADO,
            'currency_id' => 'MXN',
            'rate_bps' => 1000,
            'authorized_commission_cents' => 50000,
            'paid_commission_cents' => 0,
            'created_by_user_id' => $admin->id,
            'approved_by_user_id' => $admin->id,
            'approved_at' => now(),
        ]);

        CommissionSettlement::query()->create([
            'monthly_close_id' => $close->id,
            'beneficiary_user_id' => $beneficiary->id,
            'meli_account_id' => $account->id,
            'period_ym' => $close->period_ym,
            'channel' => 'syscom',
            'currency_id' => 'MXN',
            'authorized_amount_cents' => 50000,
            'paid_amount_cents' => 0,
            'remaining_amount_cents' => 50000,
            'status' => CommissionSettlement::STATUS_AUTHORIZED,
            'authorized_by_user_id' => $admin->id,
            'authorized_at' => now(),
        ]);

        // Asegurar bandera deshabilitada por defecto
        config()->set('profitability.official_settlements_enabled', false);

        // 1. Ruta HTTP voidClose devuelve 423 incluso para admin
        $this->actingAs($admin)
            ->post("/rentabilidad-comisiones/cierres/{$close->id}/anular", [
                'reason' => 'Intento de anulación con bandera deshabilitada',
            ])
            ->assertStatus(423);

        // 2. Llamada directa a MonthlyCloseService::voidClose() lanza 423
        try {
            app(MonthlyCloseService::class)->voidClose($close, $admin, 'Bypass directo');
            $this->fail('MonthlyCloseService::voidClose debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        // 3. Llamada directa a MonthlyCloseService::createCrossPeriodAdjustment() lanza 423
        try {
            app(MonthlyCloseService::class)->createCrossPeriodAdjustment([
                'origin_monthly_close_id' => $close->id,
                'origin_period_ym' => $close->period_ym,
                'channel' => 'syscom',
                'adjustment_type' => 'late_return',
                'delta_profit_cents' => -10000,
                'commission_delta_cents' => -1000,
                'reason' => 'Intento ajuste bloqueado',
            ], $admin);
            $this->fail('MonthlyCloseService::createCrossPeriodAdjustment debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        // 4. Confirmar cero escrituras sobre los registros preexistentes
        $this->assertSame(MonthlyClose::STATUS_APROBADO, $close->fresh()->status);
        $this->assertSame(0, MonthlyCloseAdjustment::query()->count());
    }

    /**
     * H2: Con lotes preexistentes y PROFITABILITY_RETURN_RESTOCK_ENABLED=false,
     * reverseRestock y consumeLotForResale están bloqueados en controlador y servicio
     * con cero modificaciones de stock o consumos, manteniendo preview disponible.
     */
    public function test_h2_reverse_restock_and_consume_lot_blocked_with_preexisting_lots_and_zero_stock_mutation(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN, 'AdminH2');
        $account = $this->createAccount($admin, '810200001', 'CuentaH2');

        $llanta = Llanta::query()->create([
            'sku' => 'SYN-H2-TIRE',
            'MLM' => 'MLM81020001',
            'descripcion' => 'Llanta H2 Bloqueo',
            'marca' => 'TEST',
            'modelo' => 'H2',
            'medida' => '205/55R16',
            'costo' => 900.00,
            'precio' => 1500.00,
            'stock' => 12,
        ]);

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9853102001',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'raw' => ['id' => 9853102001, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 1500.00],
            'created_at' => now(),
        ]);

        $rc = ReturnCase::query()->create([
            'case_key' => 'RC-H2-LOT',
            'meli_order_id' => $order->id,
            'meli_account_id' => $account->id,
            'order_id' => $order->order_id,
            'channel' => 'llantas',
            'status' => ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            'created_by' => $admin->id,
        ]);

        $rcItem = ReturnCaseItem::query()->create([
            'return_case_id' => $rc->id,
            'item_key' => 'ITEM-H2-1',
            'sku' => 'SYN-H2-TIRE',
            'title' => 'Llanta H2 Bloqueo',
            'commercial_qty_sold' => 2,
            'physical_qty_sold' => 2,
            'qty_claimed' => 2,
            'qty_received_physical' => 2,
            'unit_acquisition_cost_cents' => 90000,
            'total_acquisition_cost_cents' => 180000,
            'physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE,
            'recoverable_value_cents' => 180000,
            'disposition' => 'reingreso_vendible',
        ]);

        $lot = RecoveredMerchandiseLot::query()->create([
            'lot_key' => hash('sha256', 'preexisting-lot-h2'),
            'meli_account_id' => $account->id,
            'return_case_id' => $rc->id,
            'return_case_item_id' => $rcItem->id,
            'channel' => 'llantas',
            'sku' => 'SYN-H2-TIRE',
            'llanta_id' => $llanta->id,
            'disposition' => 'reingreso_vendible',
            'status' => RecoveredMerchandiseLot::STATUS_RESTOCKED,
            'quantity_total' => 2,
            'quantity_restocked' => 2,
            'quantity_available' => 2,
            'quantity_consumed' => 0,
            'original_unit_cost_cents' => 90000,
            'approved_recoverable_unit_cents' => 90000,
            'impairment_unit_cents' => 0,
            'carrying_value_unit_cents' => 90000,
            'currency_id' => 'MXN',
            'valuation_source' => 'inspection_approved',
            'user_id' => $admin->id,
            'restocked_by_user_id' => $admin->id,
            'restocked_at' => now(),
            'reason' => 'Lote preexistente H2',
        ]);

        config()->set('profitability.return_restock_enabled', false);

        // 1. Ruta HTTP reverseLot devuelve 423
        $this->actingAs($admin)
            ->post("/rentabilidad-comisiones/devoluciones/{$rc->id}/lots/{$lot->id}/reverse", [
                'reason' => 'Intento reversión bloqueada',
            ])
            ->assertStatus(423);

        // 2. Servicio reverseRestock lanza 423
        try {
            app(RecoveredInventoryService::class)->reverseRestock($lot, $admin, 'Bypass reverse');
            $this->fail('RecoveredInventoryService::reverseRestock debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        // 3. Servicio consumeLotForResale lanza 423
        try {
            app(RecoveredInventoryService::class)->consumeLotForResale($lot, 1, 150000, $admin, 'SALE-H2-1');
            $this->fail('RecoveredInventoryService::consumeLotForResale debió lanzar ProfitabilityFeatureDisabledException');
        } catch (ProfitabilityFeatureDisabledException $e) {
            $this->assertSame(423, $e->getCode());
        }

        // 4. Stock, lote y consumos completamente intactos
        $this->assertSame(12, (int) $llanta->fresh()->stock);
        $this->assertSame(RecoveredMerchandiseLot::STATUS_RESTOCKED, $lot->fresh()->status);
        $this->assertSame(2, (int) $lot->fresh()->quantity_available);
        $this->assertSame(0, RecoveredLotConsumption::query()->count());

        // 5. Preview read-only sigue funcionando sin mutar nada
        $preview = app(RecoveredInventoryService::class)->previewRestock($rc, $rcItem, ['quantity' => 1]);
        $this->assertIsArray($preview);
        $this->assertSame(12, (int) $llanta->fresh()->stock);
    }

    /**
     * H3: Criterio conservador de conciliación de efectivo (reembolso aislado, liberación parcial,
     * fondos retenidos, liquidación completa respaldada) + preservación de reembolso parcial confirmado
     * en orden pagada sin expediente local.
     */
    public function test_h3_conservative_cash_settlement_and_partial_refund_preservation(): void
    {
        Http::fake();
        $admin = $this->createUser(User::ROLE_ADMIN, 'AdminH3');
        $account = $this->createAccount($admin, '810300001', 'CuentaH3');

        $makeReconciledSyscomOrder = function (string $orderId, array $payments = []) use ($account): MeliOrder {
            $order = MeliOrder::query()->create([
                'meli_account_id' => $account->id,
                'order_id' => $orderId,
                'status' => 'paid',
                'shipping_status' => 'delivered',
                'syscom_order_folio' => 'SYS-'.$orderId,
                'syscom_order_raw' => ['resumen' => ['moneda' => 'MXN'], 'totales' => ['total' => 1000.00]],
                'raw' => [
                    'id' => (int) $orderId,
                    'status' => 'paid',
                    'currency_id' => 'MXN',
                    'total_amount' => 2000.00,
                    'payments' => $payments,
                ],
                'created_at' => now(),
            ]);
            MeliOrderItem::query()->create([
                'meli_order_id' => $order->id,
                'item_id' => 'MLM'.$orderId,
                'sku' => 'SYSCOM-'.$orderId,
                'title' => 'Syscom H3 '.$orderId,
                'quantity' => 1,
                'unit_price' => 2000.00,
            ]);
            MeliOrderFinancialReconciliation::query()->create([
                'meli_order_id' => $order->id,
                'meli_account_id' => $account->id,
                'order_id' => $orderId,
                'commission_original_cents' => 30000,
                'commission_bonus_cents' => 0,
                'commission_net_cents' => 30000,
                'shipping_outbound_cents' => 15000,
                'shipping_bonus_cents' => 0,
                'tax_iva_original_cents' => 16000,
                'tax_iva_refunded_cents' => 0,
                'tax_isr_original_cents' => 0,
                'tax_isr_refunded_cents' => 0,
                'money_status' => 'settled',
                'reconciliation_status' => 'platform_reconciled',
                'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative'],
            ]);

            return $order;
        };

        // Neto ML esperado en cada orden: 2000 - 300 - 150 - 160 = 1390.00 MXN (139000 ctvs)
        // 1) Reembolso aislado sin liberación de la venta -> NO concilia efectivo
        $ordRefundOnly = $makeReconciledSyscomOrder('9853103001');
        FinancialSourceEvent::query()->create([
            'external_event_id' => 'H3-REFUND-ONLY',
            'idempotency_key' => hash('sha256', 'H3-REFUND-ONLY'),
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordRefundOnly->id,
            'order_id' => $ordRefundOnly->order_id,
            'source' => 'mp_settlement_report',
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'buyer_refund',
            'movement_type' => 'mp_refund',
            'amount_cents' => -20000,
            'currency_id' => 'MXN',
            'event_date' => now(),
            'observed_at' => now(),
        ]);

        // 2) Liberación parcial (500.00 MXN < 1390.00 MXN) -> NO concilia efectivo
        $ordPartialRel = $makeReconciledSyscomOrder('9853103002');
        FinancialSourceEvent::query()->create([
            'external_event_id' => 'H3-PARTIAL-REL',
            'idempotency_key' => hash('sha256', 'H3-PARTIAL-REL'),
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordPartialRel->id,
            'order_id' => $ordPartialRel->order_id,
            'source' => 'mp_release_report',
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'cash_release',
            'movement_type' => 'mp_release',
            'amount_cents' => 50000,
            'currency_id' => 'MXN',
            'event_date' => now(),
            'observed_at' => now(),
        ]);

        // 3) Fondos retenidos (release 1390.00 + funds_retained 500.00 sin desbloqueo) -> NO concilia efectivo
        $ordRetained = $makeReconciledSyscomOrder('9853103003');
        FinancialSourceEvent::query()->create([
            'external_event_id' => 'H3-RET-REL',
            'idempotency_key' => hash('sha256', 'H3-RET-REL'),
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordRetained->id,
            'order_id' => $ordRetained->order_id,
            'source' => 'mp_release_report',
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'cash_release',
            'movement_type' => 'mp_release',
            'amount_cents' => 139000,
            'currency_id' => 'MXN',
            'event_date' => now(),
            'observed_at' => now(),
        ]);
        FinancialSourceEvent::query()->create([
            'external_event_id' => 'H3-RET-BLK',
            'idempotency_key' => hash('sha256', 'H3-RET-BLK'),
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordRetained->id,
            'order_id' => $ordRetained->order_id,
            'source' => 'mp_release_report',
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'funds_retained',
            'movement_type' => 'mp_block',
            'amount_cents' => -50000,
            'currency_id' => 'MXN',
            'event_date' => now(),
            'observed_at' => now(),
        ]);

        // 4) Liquidación completa respaldada (release 1390.00 sin retenciones) -> SÍ concilia efectivo (390.00 MXN)
        $ordFull = $makeReconciledSyscomOrder('9853103004');
        FinancialSourceEvent::query()->create([
            'external_event_id' => 'H3-FULL-REL',
            'idempotency_key' => hash('sha256', 'H3-FULL-REL'),
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordFull->id,
            'order_id' => $ordFull->order_id,
            'source' => 'mp_release_report',
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'cash_release',
            'movement_type' => 'mp_release',
            'amount_cents' => 139000,
            'currency_id' => 'MXN',
            'event_date' => now(),
            'observed_at' => now(),
        ]);

        // 5) Reembolso parcial confirmado en orden pagada sin expediente local -> NO sobrescribir con 0
        $ordPartialRefundPaid = $makeReconciledSyscomOrder('9853103005', [
            [
                'id' => 99103005,
                'status' => 'approved',
                'transaction_amount' => 2000.00,
                'transaction_amount_refunded' => 300.00,
            ],
        ]);

        // Verificar en modo consulta individual
        $prof = app(ProfitabilityService::class);
        $r1 = $prof->calculateOrderProfitability($ordRefundOnly->fresh(['items', 'claims']));
        $r2 = $prof->calculateOrderProfitability($ordPartialRel->fresh(['items', 'claims']));
        $r3 = $prof->calculateOrderProfitability($ordRetained->fresh(['items', 'claims']));
        $r4 = $prof->calculateOrderProfitability($ordFull->fresh(['items', 'claims']));
        $r5 = $prof->calculateOrderProfitability($ordPartialRefundPaid->fresh(['items', 'claims']));

        $this->assertFalse($r1['consolidated']['has_cash_settlement_evidence']);
        $this->assertNull($r1['consolidated']['reconciled_cashflow_cents']);

        $this->assertFalse($r2['consolidated']['has_cash_settlement_evidence']);
        $this->assertNull($r2['consolidated']['reconciled_cashflow_cents']);

        $this->assertFalse($r3['consolidated']['has_cash_settlement_evidence']);
        $this->assertNull($r3['consolidated']['reconciled_cashflow_cents']);

        $this->assertTrue($r4['consolidated']['has_cash_settlement_evidence']);
        $this->assertSame(39000, $r4['consolidated']['reconciled_cashflow_cents']);

        $this->assertSame(30000, $r5['consolidated']['buyer_refund_confirmed_cents']);
        $this->assertSame(170000, $r5['consolidated']['net_sale_revenue_cents']);

        // Verificar paridad exacta en precarga en lote (getSummary / preloadForOrders)
        $summary = $prof->getSummary(['period' => 'este_mes', 'channel' => 'syscom', 'per_page' => 50]);
        $byOrderId = collect($summary['orders']->items())->keyBy('order_id');
        $this->assertNull($byOrderId['9853103001']['consolidated']['reconciled_cashflow_cents']);
        $this->assertNull($byOrderId['9853103002']['consolidated']['reconciled_cashflow_cents']);
        $this->assertNull($byOrderId['9853103003']['consolidated']['reconciled_cashflow_cents']);
        $this->assertSame(39000, $byOrderId['9853103004']['consolidated']['reconciled_cashflow_cents']);
        $this->assertSame(30000, $byOrderId['9853103005']['consolidated']['buyer_refund_confirmed_cents']);
    }

    /**
     * H4: MeliOrderSyncService preserva seller_shipping_cost bajo bloqueo de fila en AMBOS caminos
     * (actualización completa updateOrCreate y actualización exclusiva de envío más reciente),
     * sin alterar campos dedicados ni contaminar entre cuentas.
     */
    public function test_h4_meli_order_sync_preserves_shipping_cost_under_lock_in_both_paths(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 17:00:00', 'America/Hermosillo'));

        try {
            $admin = $this->createUser(User::ROLE_ADMIN, 'AdminH4');
        $acc = $this->createAccount($admin, '810400001', 'CuentaH4');
        $acc->forceFill(['is_default' => true])->save();
            $admin->setAttribute('meli_id', '810400001');
            $admin->setAttribute('access_token', 'TOK_H4');
            $admin->setAttribute('meli_access_token', 'TOK_H4');

        // Crear orden existente con seller_shipping_cost legado en shipping_raw y columna dedicada
        $existing = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9853104001',
            'status' => 'paid',
            'shipping_id' => '45104001',
            'shipping_status' => 'ready_to_ship',
            'shipping_raw' => [
                'id' => 45104001,
                'status' => 'ready_to_ship',
                'last_updated' => '2026-12-01T10:00:00.000-07:00',
                'seller_shipping_cost' => 142.50,
            ],
            'seller_shipping_cost' => 142.50,
            'seller_shipping_cost_source' => 'ml_shipment_costs',
            'raw' => [
                'id' => 9853104001,
                'status' => 'paid',
                'date_created' => '2026-12-01T09:00:00.000-07:00',
                'last_updated' => '2026-12-01T12:00:00.000-07:00',
                'total_amount' => 1500.00,
                'shipping' => ['id' => 45104001],
                'order_items' => [
                    [
                        'item' => ['id' => 'MLM8104001', 'title' => 'Llanta H4', 'seller_sku' => 'SKU-H4'],
                        'quantity' => 1,
                        'unit_price' => 1500.00,
                    ],
                ],
            ],
            'created_at' => Carbon::parse('2026-12-01 09:00:00'),
        ]);

        // Secuencia HTTP: llamada 1 (camino shipment-only -> shipped), llamada 2 (camino updateOrCreate -> delivered)
        Http::fake([
            'https://api.mercadolibre.com/shipments/45104001' => Http::sequence()
                ->push([
                    'id' => 45104001,
                    'status' => 'shipped',
                    'substatus' => 'in_transit',
                    'mode' => 'me2',
                    'logistic_type' => 'drop_off',
                    'last_updated' => '2026-12-01T14:00:00.000-07:00',
                ], 200)
                ->push([
                    'id' => 45104001,
                    'status' => 'delivered',
                    'substatus' => null,
                    'mode' => 'me2',
                    'logistic_type' => 'drop_off',
                    'last_updated' => '2026-12-01T16:00:00.000-07:00',
                ], 200),
            'https://api.mercadolibre.com/items/*' => Http::response([
                'id' => 'MLM8104001',
                'shipping' => ['mode' => 'me2'],
            ], 200),
        ]);

        /** @var MeliOrderSyncService $sync */
        $sync = app(MeliOrderSyncService::class);
        $storeOrder = new \ReflectionMethod($sync, 'storeOrder');
        $storeOrder->setAccessible(true);
        $storeOrder->invoke($sync, $admin, [
            'id' => 9853104001,
            'status' => 'paid',
            'seller' => ['id' => 810400001],
            'date_created' => '2026-12-01T09:00:00.000-07:00',
            'last_updated' => '2026-12-01T11:00:00.000-07:00', // Más antiguo que 12:00 -> fuerza camino shipment-only
            'total_amount' => 1500.00,
            'shipping' => ['id' => 45104001],
            'order_items' => [
                [
                    'item' => ['id' => 'MLM8104001', 'title' => 'Llanta H4', 'seller_sku' => 'SKU-H4'],
                    'quantity' => 1,
                    'unit_price' => 1500.00,
                ],
            ],
        ]);

        $afterPath1 = $existing->fresh();
        $this->assertSame('shipped', $afterPath1->shipping_status);
        $this->assertSame(142.50, (float) ($afterPath1->shipping_raw['seller_shipping_cost'] ?? 0));
        $this->assertSame(142.50, (float) $afterPath1->seller_shipping_cost);

        // Camino 2: Payload de orden MÁS RECIENTE (16:00) y envío MÁS RECIENTE (16:00) sin seller_shipping_cost
        // -> camino updateOrCreate también preserva 142.50
        $storeOrder->invoke($sync, $admin, [
            'id' => 9853104001,
            'status' => 'paid',
            'seller' => ['id' => 810400001],
            'date_created' => '2026-12-01T09:00:00.000-07:00',
            'last_updated' => '2026-12-01T16:00:00.000-07:00',
            'total_amount' => 1500.00,
            'shipping' => ['id' => 45104001],
            'order_items' => [
                [
                    'item' => ['id' => 'MLM8104001', 'title' => 'Llanta H4', 'seller_sku' => 'SKU-H4'],
                    'quantity' => 1,
                    'unit_price' => 1500.00,
                ],
            ],
        ]);

        $afterPath2 = $existing->fresh();
            $this->assertSame('delivered', $afterPath2->shipping_status);
            $this->assertSame(142.50, (float) ($afterPath2->shipping_raw['seller_shipping_cost'] ?? 0));
            $this->assertSame(142.50, (float) $afterPath2->seller_shipping_cost);
        } finally {
            Carbon::setTestNow();
        }
    }
}
