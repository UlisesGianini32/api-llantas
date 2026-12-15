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

    public function test_paso_5_10_4a_p0_01_validates_real_quantities_sku_conservation_missing_items_and_multi_sku(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP001', '100100401');
        $splitSvc = new SplitPackReconciliationService();

        // 1) Cantidad declarada (2) != cantidad real en items (1) -> rechazada
        $orig1 = $this->createSyscomOrder($acc, '2000019910000001', 4510000101, 'SYSCOM-A', 2, 2000.00, 1400.00, 'F-1', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        $succ1 = $this->createSyscomOrder($acc, '2000019910000002', 4510000102, 'SYSCOM-A', 1, 1000.00, 700.00, 'F-1');

        $mapDeclared = $splitSvc->buildApprovedLinkMap(
            collect([$orig1, $succ1]),
            static fn (MeliOrder $o): int => 140000,
            [[
                'meli_account_id' => $acc->id,
                'original_order_id' => '2000019910000001',
                'approved' => true,
                'invoice_verified' => false,
                'successors' => [['order_id' => '2000019910000002', 'units' => 2]],
            ]],
        );
        $this->assertSame([], $mapDeclared['linked_originals']);
        $this->assertSame('successor_declared_units_mismatch', $mapDeclared['rejected_relations'][0]['reason']);

        // 2) SKU incorrecto con cantidades coincidentes (SYSCOM-A vs SYSCOM-B) -> rechazada
        $succWrongSku = $this->createSyscomOrder($acc, '2000019910000003', 4510000103, 'SYSCOM-B', 2, 2000.00, 1400.00, 'F-1');
        $mapSku = $splitSvc->buildApprovedLinkMap(
            collect([$orig1, $succWrongSku]),
            static fn (MeliOrder $o): int => 140000,
            [[
                'meli_account_id' => $acc->id,
                'original_order_id' => '2000019910000001',
                'approved' => true,
                'invoice_verified' => false,
                'successors' => [['order_id' => '2000019910000003', 'units' => 2]],
            ]],
        );
        $this->assertSame([], $mapSku['linked_originals']);
        $this->assertSame('ambiguous_sku_or_qty_mismatch', $mapSku['rejected_relations'][0]['reason']);

        // 3) Original sin artículos materializados -> rechazada
        $origNoItems = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '2000019910000004',
            'status' => 'cancelled',
            'shipping_id' => 4510000104,
            'shipping_status' => 'cancelled',
            'raw' => ['id' => '2000019910000004', 'status' => 'cancelled', 'cancel_detail' => ['code' => 'pack_splitted']],
        ]);
        $mapNoItems = $splitSvc->buildApprovedLinkMap(
            collect([$origNoItems, $succ1]),
            static fn (MeliOrder $o): int => 140000,
            [[
                'meli_account_id' => $acc->id,
                'original_order_id' => '2000019910000004',
                'approved' => true,
                'invoice_verified' => false,
                'successors' => [['order_id' => '2000019910000002', 'units' => 1]],
            ]],
        );
        $this->assertSame([], $mapNoItems['linked_originals']);
        $this->assertSame('original_missing_materialized_items', $mapNoItems['rejected_relations'][0]['reason']);

        // 4) Multi-SKU: sin desglose histórico -> rechazada; con desglose histórico exacto -> asigna por costo de SKU
        $origMulti = $this->createSyscomOrder($acc, '2000019910000005', 4510000105, 'SYSCOM-X', 1, 3000.00, 2500.00, 'F-M', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $origMulti->id,
            'item_id' => 'MLM-Y',
            'sku' => 'SYSCOM-Y',
            'title' => 'Item Y',
            'quantity' => 1,
            'unit_price' => 2000.00,
        ]);
        $origMulti->load('items');

        $succX = $this->createSyscomOrder($acc, '2000019910000006', 4510000106, 'SYSCOM-X', 1, 1000.00, 500.00, 'F-M');
        $succY = $this->createSyscomOrder($acc, '2000019910000007', 4510000107, 'SYSCOM-Y', 1, 2000.00, 2000.00, 'F-M');

        $multiRel = [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019910000005',
            'approved' => true,
            'invoice_verified' => true,
            'invoice_reference' => 'FA-MULTI-1',
            'successors' => [
                ['order_id' => '2000019910000006', 'units' => 1],
                ['order_id' => '2000019910000007', 'units' => 1],
            ],
        ]];

        // Sin productos en syscom_order_raw -> rechazada
        $mapMultiReject = $splitSvc->buildApprovedLinkMap(collect([$origMulti, $succX, $succY]), static fn (): int => 250000, $multiRel);
        $this->assertSame('ambiguous_multi_sku_missing_unit_costs', $mapMultiReject['rejected_relations'][0]['reason']);

        // Con desglose histórico por SKU (500 + 2000 = 2500) -> asigna 50000 y 200000 centavos exactos
        $origMulti->forceFill([
            'syscom_order_raw' => [
                'totales' => ['total' => 2500.00],
                'productos' => [
                    ['modelo' => 'SYSCOM-X', 'cantidad' => 1, 'importe' => 500.00],
                    ['modelo' => 'SYSCOM-Y', 'cantidad' => 1, 'importe' => 2000.00],
                ],
            ],
        ])->save();
        $mapMultiOk = $splitSvc->buildApprovedLinkMap(collect([$origMulti->fresh(['items']), $succX, $succY]), static fn (): int => 250000, $multiRel);
        $this->assertSame(50000, $mapMultiOk['linked_successors'][$acc->id.':2000019910000006']['allocated_cost_cents']);
        $this->assertSame(200000, $mapMultiOk['linked_successors'][$acc->id.':2000019910000007']['allocated_cost_cents']);
    }

    public function test_paso_5_10_4a_p0_02_rejects_all_conflicting_relations_duplicates_and_cycles(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP002', '100100402');
        $splitSvc = new SplitPackReconciliationService();

        $origA = $this->createSyscomOrder($acc, '2000019920000001', 4510000201, 'SYSCOM-D', 1, 1000.00, 700.00, 'F-A', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        $origB = $this->createSyscomOrder($acc, '2000019920000002', 4510000202, 'SYSCOM-D', 1, 1000.00, 700.00, 'F-B', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        $sharedSucc = $this->createSyscomOrder($acc, '2000019920000003', 4510000203, 'SYSCOM-D', 1, 1000.00, 700.00, 'F-A');

        // Dos relaciones reclaman el mismo sucesor -> AMBAS deben ser rechazadas (nunca gana la primera)
        $mapDup = $splitSvc->buildApprovedLinkMap(
            collect([$origA, $origB, $sharedSucc]),
            static fn (): int => 70000,
            [
                [
                    'meli_account_id' => $acc->id,
                    'original_order_id' => '2000019920000001',
                    'approved' => true,
                    'invoice_verified' => false,
                    'successors' => [['order_id' => '2000019920000003', 'units' => 1]],
                ],
                [
                    'meli_account_id' => $acc->id,
                    'original_order_id' => '2000019920000002',
                    'approved' => true,
                    'invoice_verified' => false,
                    'successors' => [['order_id' => '2000019920000003', 'units' => 1]],
                ],
            ],
        );

        $this->assertSame([], $mapDup['linked_originals']);
        $this->assertSame([], $mapDup['linked_successors']);
        $this->assertCount(2, $mapDup['rejected_relations']);
        $this->assertSame('ambiguous_duplicate_successor_conflict', $mapDup['rejected_relations'][0]['reason']);
        $this->assertSame('ambiguous_duplicate_successor_conflict', $mapDup['rejected_relations'][1]['reason']);

        // Cadena / ciclo: origA -> origB y origB -> sharedSucc -> AMBAS rechazadas
        $mapChain = $splitSvc->buildApprovedLinkMap(
            collect([$origA, $origB, $sharedSucc]),
            static fn (): int => 70000,
            [
                [
                    'meli_account_id' => $acc->id,
                    'original_order_id' => '2000019920000001',
                    'approved' => true,
                    'invoice_verified' => false,
                    'successors' => [['order_id' => '2000019920000002', 'units' => 1]],
                ],
                [
                    'meli_account_id' => $acc->id,
                    'original_order_id' => '2000019920000002',
                    'approved' => true,
                    'invoice_verified' => false,
                    'successors' => [['order_id' => '2000019920000003', 'units' => 1]],
                ],
            ],
        );
        $this->assertSame([], $mapChain['linked_originals']);
        $this->assertCount(2, $mapChain['rejected_relations']);
        $this->assertSame('ambiguous_circular_or_chained_split', $mapChain['rejected_relations'][0]['reason']);
        $this->assertSame('ambiguous_circular_or_chained_split', $mapChain['rejected_relations'][1]['reason']);
    }

    public function test_paso_5_10_4a_p0_03_commercial_status_unpaid_successor_rejected_and_returned_successor_preserves_obligations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP003', '100100403');

        // 1) Sucesor no pagado (status=pending) -> relación rechazada
        $origUnpaid = $this->createSyscomOrder($acc, '2000019930000001', 4510000301, 'SYSCOM-P', 1, 1000.00, 700.00, 'F-P', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        $succPending = $this->createSyscomOrder($acc, '2000019930000002', 4510000302, 'SYSCOM-P', 1, 1000.00, 700.00, 'F-P', 'pending', 'pending');

        $splitSvc = new SplitPackReconciliationService();
        $mapUnpaid = $splitSvc->buildApprovedLinkMap(
            collect([$origUnpaid, $succPending]),
            static fn (): int => 70000,
            [[
                'meli_account_id' => $acc->id,
                'original_order_id' => '2000019930000001',
                'approved' => true,
                'invoice_verified' => false,
                'successors' => [['order_id' => '2000019930000002', 'units' => 1]],
            ]],
        );
        $this->assertSame([], $mapUnpaid['linked_originals']);
        $this->assertSame('successor_not_paid', $mapUnpaid['rejected_relations'][0]['reason']);

        // 2) Sucesor pagado que posteriormente tuvo devolución física -> conserva obligaciones económicas
        $accRet = $this->createAccount($admin, 'CuentaP003Ret', '100100493');
        $origRet = $this->createSyscomOrder($accRet, '2000019930000010', 4510000310, 'SYSCOM-R', 2, 2000.00, 1400.00, 'F-R', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        $succOk = $this->createSyscomOrder($accRet, '2000019930000011', 4510000311, 'SYSCOM-R', 1, 1000.00, 700.00, 'F-R', 'paid', 'delivered');
        $succReturned = $this->createSyscomOrder($accRet, '2000019930000012', 4510000312, 'SYSCOM-R', 1, 1000.00, 700.00, 'F-R', 'paid', 'returned');

        config(['profitability.approved_split_pack_relations' => [[
            'meli_account_id' => $accRet->id,
            'original_order_id' => '2000019930000010',
            'approved' => true,
            'invoice_verified' => true,
            'invoice_reference' => 'FA-RET-1',
            'successors' => [
                ['order_id' => '2000019930000011', 'units' => 1],
                ['order_id' => '2000019930000012', 'units' => 1],
            ],
        ]]]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $summary = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $accRet->id, 'channel' => 'syscom'], $admin);
        $ret = $summary['metrics']['profit_breakdown']['returns_classification'];
        $sp = $summary['metrics']['profit_breakdown']['split_pack_summary'];

        $this->assertSame(1, $ret['administrative_split_pack_linked']['orders_count']);
        $this->assertSame(1, $ret['pending_physical_recovery']['orders_count'], 'El sucesor devuelto debe conservar su obligación de devolución física');
        $this->assertSame(1, $sp['linked_successors_with_return_count']);
        $this->assertSame(1000.00, (float) $summary['metrics']['total_sales_net'], 'Solo el sucesor no devuelto suma a venta neta activa');
    }

    public function test_paso_5_10_4a_p1_01_strict_boolean_approvals_and_invoice_reference_required(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP101', '100100404');
        $splitSvc = new SplitPackReconciliationService();

        $orig = $this->createSyscomOrder($acc, '2000019940000001', 4510000401, 'SYSCOM-B', 1, 1000.00, 700.00, 'F-B', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        $succ = $this->createSyscomOrder($acc, '2000019940000002', 4510000402, 'SYSCOM-B', 1, 1000.00, 700.00, 'F-B');

        // String "false" JAMÁS debe convertirse en booleano true
        $resStrFalse = $splitSvc->buildApprovedLinkMap(collect([$orig, $succ]), static fn (): int => 70000, [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019940000001',
            'approved' => 'false',
            'invoice_verified' => false,
            'successors' => [['order_id' => '2000019940000002', 'units' => 1]],
        ]]);
        $this->assertSame([], $resStrFalse['linked_originals']);
        $this->assertSame('relation_not_strictly_approved', $resStrFalse['rejected_relations'][0]['reason']);

        // invoice_verified como string "false" -> rechazada
        $resInvType = $splitSvc->buildApprovedLinkMap(collect([$orig, $succ]), static fn (): int => 70000, [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019940000001',
            'approved' => true,
            'invoice_verified' => 'false',
            'successors' => [['order_id' => '2000019940000002', 'units' => 1]],
        ]]);
        $this->assertSame('invalid_invoice_verified_type', $resInvType['rejected_relations'][0]['reason']);

        // invoice_verified === true sin invoice_reference -> rechazada
        $resMissingRef = $splitSvc->buildApprovedLinkMap(collect([$orig, $succ]), static fn (): int => 70000, [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019940000001',
            'approved' => true,
            'invoice_verified' => true,
            'invoice_reference' => '',
            'successors' => [['order_id' => '2000019940000002', 'units' => 1]],
        ]]);
        $this->assertSame('invoice_verified_missing_reference', $resMissingRef['rejected_relations'][0]['reason']);
    }

    public function test_paso_5_10_4a_p1_02_additional_purchase_evidence_resolution_and_preservation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP102', '100100405');

        $this->createSyscomOrder($acc, '2000019950000001', 4510000501, 'SYSCOM-AP', 2, 8971.48, 6898.22, '576-ORIG', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']]);
        // Sucesor 1: se confirma documentalmente que NO hubo compra adicional -> usa costo histórico original (3449.11)
        $this->createSyscomOrder($acc, '2000019950000002', 4510000502, 'SYSCOM-AP', 1, 4580.74, 3441.71, '576-SUC-1');
        // Sucesor 2: se confirma documentalmente que SÍ hubo compra adicional real -> conserva su costo propio (3441.71) y queda pendiente
        $this->createSyscomOrder($acc, '2000019950000003', 4510000503, 'SYSCOM-AP', 1, 4390.74, 3441.71, '576-SUC-2');

        config(['profitability.approved_split_pack_relations' => [[
            'meli_account_id' => $acc->id,
            'original_order_id' => '2000019950000001',
            'approved' => true,
            'invoice_verified' => true,
            'invoice_reference' => 'FA26/2139987',
            'successors' => [
                [
                    'order_id' => '2000019950000002',
                    'units' => 1,
                    'additional_purchase_evidence' => [
                        'status' => SplitPackReconciliationService::ADDITIONAL_PURCHASE_NONE_CONFIRMED,
                        'approved' => true,
                        'reference' => 'PORTAL-SYSCOM-NO-DUP-001',
                    ],
                ],
                [
                    'order_id' => '2000019950000003',
                    'units' => 1,
                    'additional_purchase_evidence' => [
                        'status' => SplitPackReconciliationService::ADDITIONAL_PURCHASE_CONFIRMED,
                        'approved' => true,
                        'reference' => 'FACTURA-ADICIONAL-999',
                    ],
                ],
            ],
        ]]]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $summary = $prof->getSummary(['period' => 'este_mes', 'account_id' => (string) $acc->id, 'channel' => 'syscom'], $admin);
        $rows = collect($summary['orders']->items())->keyBy('order_id');
        $sp = $summary['metrics']['profit_breakdown']['split_pack_summary'];

        $rowNoAdd = $rows['2000019950000002'];
        $this->assertFalse($rowNoAdd['split_pack_possible_duplicate_purchase']);
        $this->assertSame(SplitPackReconciliationService::ADDITIONAL_PURCHASE_NONE_CONFIRMED, $rowNoAdd['split_pack_additional_purchase_status']);
        $this->assertSame(3449.11, (float) $rowNoAdd['product_cost']);

        $rowAdd = $rows['2000019950000003'];
        $this->assertTrue($rowAdd['split_pack_possible_duplicate_purchase']);
        $this->assertSame(SplitPackReconciliationService::ADDITIONAL_PURCHASE_CONFIRMED, $rowAdd['split_pack_additional_purchase_status']);
        $this->assertSame(3441.71, (float) $rowAdd['product_cost']);
        $this->assertFalse((bool) $rowAdd['is_commission_eligible']);
        $this->assertContains('split_pack_additional_purchase_pending_resolution', $rowAdd['commission_exclusion_reasons']);
        $this->assertSame(1, $sp['additional_purchase_confirmed_count']);
        $this->assertFalse((bool) config('profitability.official_settlements_enabled'));
    }

    public function test_paso_5_10_4a_p1_03_partial_date_filters_and_rejected_relations_visible_in_dashboard_and_csv(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $acc = $this->createAccount($admin, 'CuentaP103', '100100406');

        // Original en día 10; sucesor 1 en día 10; sucesor 2 en día 20 (fuera del filtro parcial 10..12)
        $this->createSyscomOrder($acc, '2000019960000001', 4510000601, 'SYSCOM-PF', 2, 2000.00, 1400.00, 'F-PF', 'cancelled', 'cancelled', ['cancel_detail' => ['code' => 'pack_splitted']], ['created_at' => Carbon::parse('2026-11-10 18:00:00', 'UTC')]);
        $this->createSyscomOrder($acc, '2000019960000002', 4510000602, 'SYSCOM-PF', 1, 1000.00, 700.00, 'F-PF', 'paid', 'delivered', [], ['created_at' => Carbon::parse('2026-11-10 20:00:00', 'UTC')]);
        $this->createSyscomOrder($acc, '2000019960000003', 4510000603, 'SYSCOM-PF', 1, 1000.00, 700.00, 'F-PF', 'paid', 'delivered', [], ['created_at' => Carbon::parse('2026-11-20 18:00:00', 'UTC')]);

        config(['profitability.approved_split_pack_relations' => [
            [
                'meli_account_id' => $acc->id,
                'original_order_id' => '2000019960000001',
                'approved' => true,
                'invoice_verified' => true,
                'invoice_reference' => 'FA-PF-1',
                'successors' => [
                    ['order_id' => '2000019960000002', 'units' => 1],
                    ['order_id' => '2000019960000003', 'units' => 1],
                ],
            ],
            [
                'meli_account_id' => $acc->id,
                'original_order_id' => '2000019969999999',
                'approved' => 'false',
                'invoice_verified' => false,
                'successors' => [['order_id' => '2000019960000002', 'units' => 1]],
            ],
        ]]);

        /** @var ProfitabilityService $prof */
        $prof = app(ProfitabilityService::class);
        $partial = $prof->getSummary([
            'period' => 'custom',
            'from' => '2026-11-10',
            'to' => '2026-11-12',
            'account_id' => (string) $acc->id,
            'channel' => 'syscom',
        ], $admin);

        // En el filtro parcial (solo original + sucesor 1): venta neta 1000.00, costo asignado 700.00, utilidad 300.00
        $this->assertSame(1000.00, (float) $partial['metrics']['total_sales_net']);
        $this->assertSame(700.00, (float) $partial['metrics']['total_product_cost']);
        $this->assertSame(300.00, (float) $partial['metrics']['total_operating_profit_estimated']);
        $this->assertSame(1, $partial['metrics']['profit_breakdown']['split_pack_summary']['rejected_relations_count']);

        // Verificar que CSV reporta la relación rechazada y su motivo
        $resp = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=custom&from=2026-11-10&to=2026-11-12&account_id='.$acc->id.'&channel=syscom');
        $resp->assertOk();
        $csv = $resp->streamedContent();
        $this->assertStringContainsString('Relaciones Division Paquete Rechazadas (1):', $csv);
        $this->assertStringContainsString('2000019969999999:relation_not_strictly_approved', $csv);
    }
}
