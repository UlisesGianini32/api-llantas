<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\Profitability\ProfitabilityService;
use App\Services\Profitability\SplitPackReconciliationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfitabilitySplitPackReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(User $user, string $nickname, string $meliUserId): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => $meliUserId,
            'nickname' => $nickname,
            'site_id' => 'MLM',
            'access_token' => 'SYNTHETIC_TOKEN_'.$meliUserId,
            'refresh_token' => 'SYNTHETIC_REFRESH_'.$meliUserId,
            'expires_at' => Carbon::now()->addHours(4),
            'is_default' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $rawOverrides
     * @param  array<string, mixed>  $orderOverrides
     */
    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        int $shippingId,
        string $sku,
        int $qty,
        float $grossSale,
        ?float $syscomCost,
        ?string $folio,
        string $status = 'paid',
        string $shippingStatus = 'delivered',
        array $rawOverrides = [],
        array $orderOverrides = [],
    ): MeliOrder {
        $raw = array_merge([
            'id' => $orderId,
            'status' => $status,
            'total_amount' => $grossSale,
            'currency_id' => 'MXN',
            'tags' => [$status],
            'static_tags' => ['meli_resale'],
            'shipping' => ['id' => $shippingId],
            'order_items' => [[
                'item' => ['id' => 'MLM'.$orderId, 'seller_sku' => $sku],
                'quantity' => $qty,
                'unit_price' => round($grossSale / max(1, $qty), 2),
                'sale_fee' => null,
            ]],
            'payments' => [[
                'id' => 'PAY-'.$orderId,
                'status' => $status === 'paid' ? 'approved' : 'cancelled',
                'marketplace_fee' => null,
            ]],
        ], $rawOverrides);

        $order = MeliOrder::query()->create(array_merge([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => $status,
            'shipping_id' => $shippingId,
            'shipping_status' => $shippingStatus,
            'syscom_order_folio' => $folio,
            'syscom_order_synced_at' => $syscomCost !== null ? Carbon::now()->subDays(3) : null,
            'syscom_order_raw' => $syscomCost !== null ? [
                'resumen' => ['moneda' => 'MXN'],
                'totales' => ['total' => $syscomCost],
            ] : null,
            'raw' => $raw,
            'created_at' => Carbon::now()->subDays(2),
        ], $orderOverrides));

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => $sku,
            'title' => 'Batería Syscom '.$sku,
            'quantity' => $qty,
            'unit_price' => round($grossSale / max(1, $qty), 2),
        ]);

        return $order->fresh(['items', 'claims']);
    }

    public function test_operation_1_split_3_units_to_1_plus_2_exact_cents_no_double_counting_and_csv_consistency(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaPrincipal', '100100101');

        // Original: 3 unidades, ingreso 13457.22, costo 10347.33, folio 576-7583045/26-API, pack_splitted
        $orig = $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019545989100',
            shippingId: 4510000001,
            sku: 'SYSCOM-233338',
            qty: 3,
            grossSale: 13457.22,
            syscomCost: 10347.33,
            folio: '576-7583045/26-API',
            status: 'cancelled',
            shippingStatus: 'cancelled',
            rawOverrides: [
                'pack_id' => '2000016049038813',
                'cancel_detail' => ['code' => 'pack_splitted', 'description' => 'Pack splitted'],
            ],
            orderOverrides: ['pack_id' => '2000016049038813'],
        );

        // Sucesores: 1 unidad (4580.74) y 2 unidades (8876.48), ya pagados y entregados
        $s1 = $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019549997314',
            shippingId: 4510000002,
            sku: 'SYSCOM-233338',
            qty: 1,
            grossSale: 4580.74,
            syscomCost: 3449.11,
            folio: '576-7583045/26-API',
        );
        $s2 = $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019549993444',
            shippingId: 4510000003,
            sku: 'SYSCOM-233338',
            qty: 2,
            grossSale: 8876.48,
            syscomCost: 6898.22,
            folio: '576-7583045/26-API',
        );

        // A) SIN relación aprobada: JAMÁS vincula automáticamente; original queda como división pendiente de vinculación,
        // pero los sucesores ya están incluidos en la utilidad operativa sin duplicar ingresos.
        config(['profitability.approved_split_pack_relations' => []]);
        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $unlinked = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc->id, 'channel' => 'syscom'], $admin);
        $retUnlinked = $unlinked['metrics']['profit_breakdown']['returns_classification'];

        $this->assertSame(1, $retUnlinked['administrative_split_pack_pending_link']['orders_count']);
        $this->assertSame(0, $retUnlinked['administrative_split_pack_linked']['orders_count']);
        $this->assertSame(0, $retUnlinked['pending_physical_recovery']['orders_count']);
        $this->assertSame(13457.22, (float) $unlinked['metrics']['total_sales_net']);
        $this->assertSame(3109.89, (float) $unlinked['metrics']['total_operating_profit_estimated']);

        // B) CON relación explícita aprobada y factura corroborada FA26/2139987
        config(['profitability.approved_split_pack_relations' => [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019545989100',
            'pack_id' => '2000016049038813',
            'approved' => true,
            'invoice_verified' => true,
            'invoice_reference' => 'FA26/2139987',
            'successors' => [
                ['order_id' => '2000019549997314', 'units' => 1],
                ['order_id' => '2000019549993444', 'units' => 2],
            ],
        ]]]);

        $linked = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc->id, 'channel' => 'syscom'], $admin);
        $m = $linked['metrics'];
        $ret = $m['profit_breakdown']['returns_classification'];
        $sp = $m['profit_breakdown']['split_pack_summary'];

        // Estado original en BD permanece intacto como cancelled
        $this->assertSame('cancelled', $orig->fresh()->status);

        // Ingreso contabilizado UNA SOLA VEZ (13457.22), 0 exposición de devoluciones, utilidad potencial exacta 3109.89
        $this->assertSame(13457.22, (float) $m['total_sales_gross']);
        $this->assertSame(13457.22, (float) $m['total_sales_net']);
        $this->assertSame(0.0, (float) $m['total_returns_amount']);
        $this->assertSame(10347.33, (float) $m['total_product_cost']);
        $this->assertSame(3109.89, (float) $m['total_operating_profit_estimated']);

        $this->assertSame(1, $ret['administrative_split_pack_linked']['orders_count']);
        $this->assertSame(0, $ret['administrative_split_pack_pending_link']['orders_count']);
        $this->assertSame(0, $ret['total_pending_determination_count']);
        $this->assertSame(2, $sp['linked_successor_orders_count']);
        $this->assertSame(0, $sp['possible_duplicate_purchases_count']);
        $this->assertSame(0.0, (float) $sp['total_cost_difference']);

        // Verificar consistencia con exportación CSV
        $response = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=este_mes&account_id='.$acc->id.'&channel=syscom');
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Cancelación administrativa por división (vinculada)', $csv);
        $this->assertStringContainsString('successor_linked', $csv);
        $this->assertFalse((bool) config('profitability.official_settlements_enabled'));
    }

    public function test_operation_2_split_2_units_to_1_plus_1_detects_cost_difference_and_possible_duplicate_purchase(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaOp2', '100100102');

        // Original: 2 unidades, ingreso 8971.48, costo histórico 6898.22, folio pendiente de corroborar
        $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019588093294',
            shippingId: 4510000011,
            sku: 'SYSCOM-233338',
            qty: 2,
            grossSale: 8971.48,
            syscomCost: 6898.22,
            folio: '576-7622244/26-API',
            status: 'cancelled',
            shippingStatus: 'cancelled',
            rawOverrides: [
                'pack_id' => '2000016087199801',
                'cancel_detail' => ['code' => 'pack_splitted'],
            ],
            orderOverrides: ['pack_id' => '2000016087199801'],
        );

        // Sucesores con folios distintos registrados localmente (no hallados en portal) y costo 3441.71 c/u (dif total $14.80)
        $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019615606196',
            shippingId: 4510000012,
            sku: 'SYSCOM-233338',
            qty: 1,
            grossSale: 4580.74,
            syscomCost: 3441.71,
            folio: '576-SUC-NO-PORTAL-1',
        );
        $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019615606148',
            shippingId: 4510000013,
            sku: 'SYSCOM-233338',
            qty: 1,
            grossSale: 4390.74,
            syscomCost: 3441.71,
            folio: '576-SUC-NO-PORTAL-2',
        );

        config(['profitability.approved_split_pack_relations' => [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019588093294',
            'pack_id' => '2000016087199801',
            'approved' => true,
            'invoice_verified' => false,
            'invoice_reference' => null,
            'successors' => [
                ['order_id' => '2000019615606196', 'units' => 1],
                ['order_id' => '2000019615606148', 'units' => 1],
            ],
        ]]]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $summary = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc->id, 'channel' => 'syscom'], $admin);
        $m = $summary['metrics'];
        $sp = $m['profit_breakdown']['split_pack_summary'];

        // Costo histórico original 6898.22 preservado exactamente (3449.11 + 3449.11)
        $this->assertSame(6898.22, (float) $m['total_product_cost']);
        // Diferencia exacta de $14.80 detectada frente a los costos locales de sucesores (6883.42)
        $this->assertSame(1480, $sp['total_cost_difference_cents']);
        $this->assertSame(14.80, (float) $sp['total_cost_difference']);
        // Posibles compras duplicadas detectadas en ambos sucesores
        $this->assertSame(2, $sp['possible_duplicate_purchases_count']);
        // Jamás elegibles automáticamente para comisión al estar factura y compras adicionales pendientes de comprobación
        $this->assertSame(0, (int) $m['profit_breakdown']['commission_eligible']['orders_count']);
    }

    public function test_exact_cents_conservation_ambiguous_relations_and_account_isolation(): void
    {
        $splitSvc = new SplitPackReconciliationService();

        // Conservación exacta de centavos con residuo indivisible: 10000 / 3 = 3334 + 3333 + 3333
        $alloc = $splitSvc->allocateCostInCents(10000, [
            ['order_id' => '200003', 'units' => 1],
            ['order_id' => '200001', 'units' => 1],
            ['order_id' => '200002', 'units' => 1],
        ]);
        $this->assertSame(10000, array_sum($alloc));
        $this->assertSame(3334, $alloc['200001']);
        $this->assertSame(3333, $alloc['200002']);
        $this->assertSame(3333, $alloc['200003']);

        // Relaciones ambiguas y cross-account deben rechazarse y dejar la orden original como pendiente de vinculación
        $admin = User::factory()->create(['role' => 'admin']);
        $acc1 = $this->createAccount($admin, 'CuentaIso1', '100100201');
        $acc2 = $this->createAccount($admin, 'CuentaIso2', '100100202');

        $this->createSyscomOrder(
            account: $acc1,
            orderId: '2000099900000001',
            shippingId: 4510000021,
            sku: 'SYSCOM-233338',
            qty: 2,
            grossSale: 8000.00,
            syscomCost: 6000.00,
            folio: '576-ISO-1',
            status: 'cancelled',
            shippingStatus: 'cancelled',
            rawOverrides: ['cancel_detail' => ['code' => 'pack_splitted']],
        );
        // Sucesor en OTRA cuenta (acc2) -> jamás debe vincularse con acc1
        $this->createSyscomOrder(
            account: $acc2,
            orderId: '2000099900000002',
            shippingId: 4510000022,
            sku: 'SYSCOM-233338',
            qty: 2,
            grossSale: 8000.00,
            syscomCost: 6000.00,
            folio: '576-ISO-2',
        );

        // Intento cross-account y un intento con approved=false
        config(['profitability.approved_split_pack_relations' => [
            [
                'meli_account_id' => $acc1->id,
                'original_order_id' => '2000099900000001',
                'approved' => true,
                'invoice_verified' => true,
                'successors' => [
                    ['order_id' => '2000099900000002', 'units' => 2],
                ],
            ],
        ]]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $resAcc1 = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc1->id, 'channel' => 'syscom'], $admin);
        $retAcc1 = $resAcc1['metrics']['profit_breakdown']['returns_classification'];

        $this->assertSame(0, $retAcc1['administrative_split_pack_linked']['orders_count']);
        $this->assertSame(1, $retAcc1['administrative_split_pack_pending_link']['orders_count']);
    }

    public function test_real_cancellation_without_folio_separates_estimated_vs_incurred_cost_and_preserves_physical_returns(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaNoPurchase', '100100301');

        // Producto en catálogo Syscom para generar costo estimado de referencia (~10799.60)
        SyscomProduct::query()->create([
            'syscom_producto_id' => '999888',
            'modelo' => 'SYSCOM-999888',
            'titulo' => 'Equipo Syscom Sin Compra',
            'precio_lista' => 500.00,
            'precio_descuento' => 500.00,
            'precio_especial' => 500.00,
            'precio_1' => 500.00,
            'tipo_cambio' => 18.62,
            'total_existencia' => 5,
        ]);

        // 1) Cancelación real sin compra registrada: buyer_cancel_express, folio=NULL, synced_at=NULL, raw=NULL
        $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019587934052',
            shippingId: 4510000031,
            sku: 'SYSCOM-999888',
            qty: 1,
            grossSale: 13500.00,
            syscomCost: null,
            folio: null,
            status: 'cancelled',
            shippingStatus: 'cancelled',
            rawOverrides: ['cancel_detail' => ['code' => 'buyer_cancel_express']],
        );

        // 2) Devolución física auténtica pendiente
        $physOrder = $this->createSyscomOrder(
            account: $acc,
            orderId: '2000019587939999',
            shippingId: 4510000032,
            sku: 'SYSCOM-999888',
            qty: 1,
            grossSale: 5000.00,
            syscomCost: 3500.00,
            folio: '576-PHYS-1',
            status: 'paid',
            shippingStatus: 'returned',
        );
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $physOrder->id,
            'order_id' => $physOrder->order_id,
            'reconciliation_status' => 'return_pending_physical',
            'return_status' => 'refunded_pending_physical',
            'currency_id' => 'MXN',
            'gross_sale_cents' => 500000,
        ]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $summary = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc->id, 'channel' => 'syscom'], $admin);
        $ret = $summary['metrics']['profit_breakdown']['returns_classification'];

        // Conjuntos estrictamente disjuntos: 1 cancelación sin compra + 1 devolución física pendiente
        $this->assertSame(1, $ret['cancellations_without_confirmed_purchase']['orders_count']);
        $this->assertNull($ret['cancellations_without_confirmed_purchase']['incurred_cost']);
        $this->assertSame(1, $ret['pending_physical_recovery']['orders_count']);
        $this->assertSame(0, $ret['resolved_with_definitive_loss']['orders_count']);
        $this->assertSame(2, $ret['total_cancelled_or_returned_count']);

        // Verificar fila individual de 2000019587934052: costo incurrido NULL (pendiente compras manuales), no pérdida confirmada
        $rows = collect($summary['orders']->items());
        $noPurchaseRow = $rows->firstWhere('order_id', '2000019587934052');
        $this->assertNotNull($noPurchaseRow);
        $this->assertSame(SplitPackReconciliationService::TYPE_CANCELLATION_NO_PURCHASE, $noPurchaseRow['economic_cancellation_type']);
        $this->assertSame('no_automatic_purchase_evidence', $noPurchaseRow['acquisition_evidence_status']);
        $this->assertNull($noPurchaseRow['incurred_acquisition_cost']);
        $this->assertNotNull($noPurchaseRow['estimated_catalog_cost']);
        $this->assertGreaterThan(0.0, (float) $noPurchaseRow['estimated_catalog_cost']);
    }
}
