<?php

namespace Tests\Feature;

use App\Models\Llanta;
use App\Models\LlantaSkuAlias;
use App\Models\MeliAccount;
use App\Models\MeliAccountTaxProfile;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\ProductoCompuesto;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use App\Services\Profitability\MeliOrderShippingCostSyncService;
use App\Services\Profitability\ProfitabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ProfitabilityCriticalFixesTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(User $user, string $nickname, ?array $taxProfile = null): MeliAccount
    {
        $account = MeliAccount::create([
            'user_id' => $user->id,
            'meli_user_id' => (string) random_int(10000000, 99999999),
            'nickname' => $nickname,
            'access_token' => 'test-token-'.$nickname,
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);

        if ($taxProfile !== null) {
            MeliAccountTaxProfile::create([
                'meli_account_id' => $account->id,
                'enabled' => $taxProfile['enabled'] ?? true,
                'vat_included_rate' => $taxProfile['vat_included_rate'] ?? 16.0,
                'vat_withholding_rate' => $taxProfile['vat_withholding_rate'] ?? 8.0,
                'income_tax_withholding_rate' => $taxProfile['income_tax_withholding_rate'] ?? 2.5,
                'effective_from' => $taxProfile['effective_from'] ?? now()->subYear()->toDateString(),
            ]);
        }

        return $account;
    }

    private function createLlanta(string $sku = 'LL-205-55-16', float $costo = 1000.0, ?string $mlm = 'MLM100001'): Llanta
    {
        return Llanta::create([
            'sku' => $sku,
            'marca' => 'Michelin',
            'medida' => '205/55R16',
            'descripcion' => 'Llanta 205/55R16 Michelin',
            'costo' => $costo,
            'precio_ML' => $costo * 1.5,
            'MLM' => $mlm,
            'stock' => 20,
        ]);
    }

    public function test_tire_cost_individual_par_juego4_and_two_juego4_without_double_multiplying(): void
    {
        $user = User::factory()->create();
        $account = $this->createAccount($user, 'LlantasAcc', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 2.5,
        ]);

        $llanta = $this->createLlanta('MICH-205', 1000.0, 'MLM111111');

        // Par con costo = 0 para probar cálculo desde llanta * 2
        $parSinCostoPropio = ProductoCompuesto::create([
            'llanta_id' => $llanta->id,
            'sku' => 'MICH-205-2',
            'tipo' => 'par',
            'stock' => 2,
            'costo' => 0.00,
            'precio_ML' => 3000.00,
            'MLM' => 'MLM222222',
        ]);

        // Juego4 con costo TOTAL ya almacenado (4000.00 = 1000 * 4), como lo guarda CompuestoService
        $juego4ConCostoTotal = ProductoCompuesto::create([
            'llanta_id' => $llanta->id,
            'sku' => 'MICH-205-4',
            'tipo' => 'juego4',
            'stock' => 4,
            'costo' => 4000.00,
            'precio_ML' => 5800.00,
            'MLM' => 'MLM444444',
        ]);

        // 1) Llanta individual (1 pieza)
        $orderIndividual = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '300001',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 1600.0, 'order_items' => [['sale_fee' => 200.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderIndividual->id,
            'item_id' => 'MLM111111',
            'sku' => 'MICH-205',
            'title' => 'Llanta Michelin 205/55R16',
            'quantity' => 1,
            'unit_price' => 1600.0,
        ]);

        // 2) Par de llantas (2 piezas) resuelto por MLM en mayúsculas (MLM222222)
        $orderPar = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '300002',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 3000.0, 'order_items' => [['sale_fee' => 400.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderPar->id,
            'item_id' => $parSinCostoPropio->MLM,
            'sku' => 'SKU-NO-MATCH',
            'title' => 'Par Llantas Michelin 205/55R16',
            'quantity' => 1,
            'unit_price' => 3000.0,
        ]);

        // 3) Un juego de 4 llantas (4 piezas) con costo compuesto almacenado como importe total (4000, NO 16000)
        $orderJuego4 = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '300003',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 5800.0, 'order_items' => [['sale_fee' => 700.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderJuego4->id,
            'item_id' => $juego4ConCostoTotal->MLM,
            'sku' => $juego4ConCostoTotal->sku,
            'title' => 'Juego 4 Llantas Michelin 205/55R16',
            'quantity' => 1,
            'unit_price' => 5800.0,
        ]);

        // 4) Dos juegos de 4 llantas (8 piezas físicas = 4000 * 2 = 8000)
        $orderDosJuegos4 = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '300004',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 11600.0, 'order_items' => [['sale_fee' => 700.0, 'quantity' => 2]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderDosJuegos4->id,
            'item_id' => 'MLM-OTRO-JUEGO',
            'sku' => $juego4ConCostoTotal->sku, // Resolución por SKU de compuesto
            'title' => 'Juego 4 Llantas Michelin 205/55R16',
            'quantity' => 2,
            'unit_price' => 5800.0,
        ]);

        /** @var ProfitabilityService $service */
        $service = app(ProfitabilityService::class);
        $processed = $service->getProcessedOrders(['period' => 'hoy'])['orders']->keyBy('order_id');

        $this->assertSame(1000.0, $processed['300001']['product_cost']);
        $this->assertSame(1, $processed['300001']['physical_units']);
        $this->assertSame('confirmed', $processed['300001']['cost_status']);
        $this->assertFalse($processed['300001']['cost_has_historical_evidence']);

        $this->assertSame(2000.0, $processed['300002']['product_cost']);
        $this->assertSame(2, $processed['300002']['physical_units']);
        $this->assertSame('llanta_compound_from_unit', $processed['300002']['cost_source']);

        $this->assertSame(4000.0, $processed['300003']['product_cost']);
        $this->assertSame(4, $processed['300003']['physical_units']);
        $this->assertSame('llanta_compound_total', $processed['300003']['cost_source']);

        $this->assertSame(8000.0, $processed['300004']['product_cost']);
        $this->assertSame(8, $processed['300004']['physical_units']);
        $this->assertSame('llanta_compound_total', $processed['300004']['cost_source']);
    }

    public function test_resolves_tire_via_mlm_sku_and_alias_and_marks_unknown_cost_explicitly(): void
    {
        $llanta = $this->createLlanta('PIRELLI-185', 850.0, 'MLM555111');
        LlantaSkuAlias::create([
            'llanta_id' => $llanta->id,
            'sku_alias' => 'ALIAS-PIR-185',
            'source' => 'manual',
        ]);

        // Por alias
        $orderAlias = MeliOrder::create([
            'order_id' => '300010',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 1400.0],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderAlias->id,
            'item_id' => 'MLM999999',
            'sku' => 'ALIAS-PIR-185',
            'title' => 'Llanta Pirelli 185/65R15',
            'quantity' => 2,
            'unit_price' => 700.0,
        ]);

        // Por MLM únicamente
        $orderMlm = MeliOrder::create([
            'order_id' => '300011',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 1400.0],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderMlm->id,
            'item_id' => 'MLM555111',
            'sku' => 'SKU-DESCONOCIDO',
            'title' => 'Llanta Pirelli 185/65R15',
            'quantity' => 1,
            'unit_price' => 1400.0,
        ]);

        // Producto sin costo identificado (NO debe inferir precio / 1.5)
        $orderUnknown = MeliOrder::create([
            'order_id' => '300012',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 1500.0],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderUnknown->id,
            'item_id' => 'MLM-INEXISTENTE',
            'sku' => 'LL-NO-EXISTE',
            'title' => 'Llanta 225/45R17 Sin Catalogo',
            'quantity' => 1,
            'unit_price' => 1500.0,
        ]);

        /** @var ProfitabilityService $service */
        $service = app(ProfitabilityService::class);
        $summary = $service->getSummary(['period' => 'hoy']);
        $orders = collect($summary['orders']->items())->keyBy('order_id');

        $this->assertSame(1700.0, $orders['300010']['product_cost']);
        $this->assertSame('confirmed', $orders['300010']['cost_status']);

        $this->assertSame(850.0, $orders['300011']['product_cost']);
        $this->assertSame('confirmed', $orders['300011']['cost_status']);

        $this->assertNull($orders['300012']['product_cost']);
        $this->assertSame('unknown', $orders['300012']['cost_status']);
        $this->assertNull($orders['300012']['net_profit']);
        $this->assertTrue($orders['300012']['is_pending_reconciliation']);
        $this->assertSame(1, $summary['metrics']['data_quality']['cost_unknown_count']);
    }

    public function test_preserves_confirmed_shipping_cost_after_order_resync_and_handles_free_and_api_error(): void
    {
        Sleep::fake();

        $user = User::factory()->create();
        $account = $this->createAccount($user, 'ShippingAcc');

        $orderPaidShip = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '400001',
            'shipping_id' => '4500000100',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 2000.0, 'shipping' => ['id' => '4500000100']],
            'created_at' => now(),
        ]);

        $orderFreeShip = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '400002',
            'shipping_id' => '4500000101',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 2000.0, 'shipping' => ['id' => '4500000101']],
            'created_at' => now(),
        ]);

        $orderErrorShip = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '400003',
            'shipping_id' => '4500000103',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 2000.0, 'shipping' => ['id' => '4500000103']],
            'created_at' => now(),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000100/costs' => Http::response([
                'senders' => [['cost' => 145.50]],
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000101/costs' => Http::response([
                'senders' => [['cost' => 0]],
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000103/costs' => Http::response([
                'message' => 'internal_error',
            ], 500),
        ]);

        /** @var MeliOrderShippingCostSyncService $sync */
        $sync = app(MeliOrderShippingCostSyncService::class);
        $res = $sync->syncPending(accountId: $account->id, days: 7, maxShipments: 10, delayMs: 0);

        $this->assertSame(3, $res['shipments_checked']);
        $this->assertSame(1, $res['confirmed']);
        $this->assertSame(1, $res['confirmed_zero']);
        $this->assertSame(1, $res['failed']);

        $orderPaidShip->refresh();
        $orderFreeShip->refresh();
        $orderErrorShip->refresh();

        $this->assertSame('145.50', (string) $orderPaidShip->seller_shipping_cost);
        $this->assertSame(MeliOrderShippingCostSyncService::SOURCE_API_COSTS, $orderPaidShip->seller_shipping_cost_source);

        $this->assertSame('0.00', (string) $orderFreeShip->seller_shipping_cost);
        $this->assertSame(MeliOrderShippingCostSyncService::SOURCE_API_COSTS_ZERO, $orderFreeShip->seller_shipping_cost_source);

        // Error de API JAMÁS se convierte en costo cero
        $this->assertNull($orderErrorShip->seller_shipping_cost);
        $this->assertSame(MeliOrderShippingCostSyncService::SOURCE_API_ERROR, $orderErrorShip->seller_shipping_cost_source);

        // Simular que un re-sync de API falla sobre una orden que YA tenía costo confirmado: debe preservar 145.50
        Http::fake([
            'https://api.mercadolibre.com/shipments/4500000100/costs' => Http::response(['message' => 'timeout'], 503),
        ]);
        $sync->syncShipmentForOrders($account, '4500000100', [$orderPaidShip]);
        $orderPaidShip->refresh();
        $this->assertSame('145.50', (string) $orderPaidShip->seller_shipping_cost);
        $this->assertSame(MeliOrderShippingCostSyncService::SOURCE_API_COSTS, $orderPaidShip->seller_shipping_cost_source);

        // Simular resincronización completa de la orden vía MeliOrderSyncService: NO debe borrar seller_shipping_cost
        $orderPaidShip->forceFill(['shipping_raw' => ['id' => '4500000100', 'seller_shipping_cost' => 145.50]])->save();
        Http::fake([
            'https://api.mercadolibre.com/orders/400001' => Http::response([
                'id' => 400001,
                'status' => 'paid',
                'total_amount' => 2000.0,
                'date_created' => now()->toIso8601String(),
                'shipping' => ['id' => '4500000100'],
                'order_items' => [[
                    'quantity' => 1,
                    'unit_price' => 2000.0,
                    'item' => ['id' => 'MLM400001', 'title' => 'Llanta Test', 'seller_sku' => 'LL-400001'],
                ]],
            ], 200),
            'https://api.mercadolibre.com/shipments/4500000100' => Http::response([
                'id' => '4500000100',
                'status' => 'delivered',
                'mode' => 'me2',
            ], 200),
            'https://api.mercadolibre.com/items/MLM400001' => Http::response([
                'id' => 'MLM400001',
                'shipping' => ['mode' => 'me2'],
            ], 200),
        ]);

        $apiUser = $user->replicate();
        $apiUser->forceFill([
            'id' => $user->id,
            'meli_id' => $account->meli_user_id,
            'access_token' => $account->access_token,
        ]);
        $apiUser->exists = true;

        app(MeliOrderSyncService::class)->syncOrderById($apiUser, '400001');
        $orderPaidShip->refresh();

        $this->assertSame('145.50', (string) $orderPaidShip->seller_shipping_cost);
        $this->assertSame(MeliOrderShippingCostSyncService::SOURCE_API_COSTS, $orderPaidShip->seller_shipping_cost_source);
        $this->assertSame(145.5, (float) data_get($orderPaidShip->shipping_raw, 'seller_shipping_cost'));

        // Verificar cómo ProfitabilityService interpreta los 3 casos
        /** @var ProfitabilityService $profitService */
        $profitService = app(ProfitabilityService::class);
        $resPaid = $profitService->calculateOrderProfitability($orderPaidShip);
        $resFree = $profitService->calculateOrderProfitability($orderFreeShip);
        $resErr = $profitService->calculateOrderProfitability($orderErrorShip);

        $this->assertSame(145.5, $resPaid['shipping_fee']);
        $this->assertSame('confirmed_api', $resPaid['shipping_cost_status']);

        $this->assertSame(0.0, $resFree['shipping_fee']);
        $this->assertSame('confirmed_zero', $resFree['shipping_cost_status']);

        $this->assertNull($resErr['shipping_fee']);
        $this->assertSame('unknown', $resErr['shipping_cost_status']);
        $this->assertNull($resErr['net_profit']);
    }

    public function test_shared_shipping_id_prorates_cost_without_double_counting(): void
    {
        $user = User::factory()->create();
        $account = $this->createAccount($user, 'PackAcc', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 2.5,
        ]);

        // Dos órdenes en el mismo pack compartiendo shipping_id = 4500000200 con envío total de $100.00
        // Orden A = $1000 (25%), Orden B = $3000 (75%) -> deben recibir $25.00 y $75.00 (suma exacta $100.00)
        $orderA = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '500001',
            'pack_id' => 'PACK-999',
            'shipping_id' => '4500000200',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'seller_shipping_cost' => 100.00,
            'seller_shipping_cost_source' => MeliOrderShippingCostSyncService::SOURCE_API_COSTS,
            'syscom_order_folio' => 'SYS-A',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1000.0, 'order_items' => [['sale_fee' => 100.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderA->id,
            'item_id' => 'MLM5001',
            'sku' => 'SYS-A',
            'title' => 'Cámara Syscom A',
            'quantity' => 1,
            'unit_price' => 1000.0,
        ]);

        $orderB = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '500002',
            'pack_id' => 'PACK-999',
            'shipping_id' => '4500000200',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'seller_shipping_cost' => 100.00,
            'seller_shipping_cost_source' => MeliOrderShippingCostSyncService::SOURCE_API_COSTS,
            'syscom_order_folio' => 'SYS-B',
            'syscom_order_raw' => ['resumen' => ['total' => 1500.0]],
            'raw' => ['total_amount' => 3000.0, 'order_items' => [['sale_fee' => 300.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderB->id,
            'item_id' => 'MLM5002',
            'sku' => 'SYS-B',
            'title' => 'Cámara Syscom B',
            'quantity' => 1,
            'unit_price' => 3000.0,
        ]);

        /** @var ProfitabilityService $service */
        $service = app(ProfitabilityService::class);
        $summary = $service->getSummary(['period' => 'hoy']);
        $orders = collect($summary['orders']->items())->keyBy('order_id');

        $this->assertSame(25.0, $orders['500001']['shipping_fee']);
        $this->assertTrue($orders['500001']['shipping_is_prorated']);
        $this->assertSame(2, $orders['500001']['shipping_shared_orders_count']);

        $this->assertSame(75.0, $orders['500002']['shipping_fee']);
        $this->assertTrue($orders['500002']['shipping_is_prorated']);

        // El envío total agregado NO debe duplicarse ($100.00, no $200.00)
        $this->assertSame(100.0, $summary['metrics']['total_shipping_fees']);
    }

    public function test_tax_profiles_by_account_and_effective_date_and_missing_profile_not_zero(): void
    {
        $user = User::factory()->create();

        // Cuenta A: Persona física con retenciones (8% IVA, 2.5% ISR) vigente desde hace 10 días
        $accFisica = $this->createAccount($user, 'CuentaFisica', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 2.5,
            'effective_from' => now()->subDays(10)->toDateString(),
        ]);

        // Cuenta B: Persona moral (0% retención explícitamente configurada)
        $accMoral = $this->createAccount($user, 'CuentaMoral', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 0.0,
            'income_tax_withholding_rate' => 0.0,
            'effective_from' => now()->subYear()->toDateString(),
        ]);

        // Cuenta C: Sin perfil fiscal configurado
        $accSinPerfil = $this->createAccount($user, 'CuentaSinPerfil', null);

        // 1) Orden hoy en Cuenta A -> aplica perfil vigente (8% / 2.5%)
        $orderFisicaHoy = MeliOrder::create([
            'meli_account_id' => $accFisica->id,
            'order_id' => '600001',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-601',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1160.0, 'order_items' => [['sale_fee' => 100.0]]],
            'created_at' => now(),
        ]);

        // 2) Orden en Cuenta A ANTES de effective_from (hace 20 días) -> perfil aún no vigente -> unknown
        $orderFisicaAntes = MeliOrder::create([
            'meli_account_id' => $accFisica->id,
            'order_id' => '600002',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-602',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1160.0, 'order_items' => [['sale_fee' => 100.0]]],
            'created_at' => now()->subDays(20),
        ]);

        // 3) Orden en Cuenta B (persona moral 0%) -> 0.00 confirmado por perfil
        $orderMoral = MeliOrder::create([
            'meli_account_id' => $accMoral->id,
            'order_id' => '600003',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-603',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1160.0, 'order_items' => [['sale_fee' => 100.0]]],
            'created_at' => now(),
        ]);

        // 4) Orden en Cuenta C (sin perfil) -> NO asume 0 ni 8%/2.5% -> unknown
        $orderSinPerfil = MeliOrder::create([
            'meli_account_id' => $accSinPerfil->id,
            'order_id' => '600004',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-604',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1160.0, 'order_items' => [['sale_fee' => 100.0]]],
            'created_at' => now(),
        ]);

        /** @var ProfitabilityService $service */
        $service = app(ProfitabilityService::class);

        $r1 = $service->calculateOrderProfitability($orderFisicaHoy);
        $this->assertSame('estimated_profile', $r1['tax_status']);
        $this->assertSame(25.0, $r1['isr_fee']);
        $this->assertSame(80.0, $r1['iva_fee']);
        $this->assertSame(105.0, $r1['taxes_fee']);
        // Utilidad operativa estimada (sin restar retenciones): 1160 - 100 - 0 - 500 = 560
        $this->assertSame(560.0, $r1['operating_profit_estimated']);
        // Flujo neto tras retenciones: 560 - 105 = 455
        $this->assertSame(455.0, $r1['net_profit']);

        $r2 = $service->calculateOrderProfitability($orderFisicaAntes);
        $this->assertSame('unknown', $r2['tax_status']);
        $this->assertNull($r2['taxes_fee']);
        $this->assertNull($r2['net_profit']);
        $this->assertSame(560.0, $r2['operating_profit_estimated']);

        $r3 = $service->calculateOrderProfitability($orderMoral);
        $this->assertSame('confirmed_zero_profile', $r3['tax_status']);
        $this->assertSame(0.0, $r3['taxes_fee']);
        $this->assertSame(560.0, $r3['net_profit']);

        $r4 = $service->calculateOrderProfitability($orderSinPerfil);
        $this->assertSame('unknown', $r4['tax_status']);
        $this->assertNull($r4['taxes_fee']);
        $this->assertNull($r4['net_profit']);
        $this->assertTrue($r4['is_pending_reconciliation']);
    }

    public function test_account_filter_and_zero_external_http_or_db_writes_on_dashboard_and_csv(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $acc1 = $this->createAccount($user, 'CuentaUno', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 2.5,
        ]);
        $acc2 = $this->createAccount($user, 'CuentaDos', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 0.0,
            'income_tax_withholding_rate' => 0.0,
        ]);

        // Orden con shipping_id SIN costo guardado: antes hacía GET /shipments/{id}/costs y UPDATE meli_orders
        $order1 = MeliOrder::create([
            'meli_account_id' => $acc1->id,
            'order_id' => '700001',
            'shipping_id' => '4500000300',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-701',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1000.0, 'shipping' => ['id' => '4500000300']],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $order1->id,
            'item_id' => 'MLM7001',
            'sku' => 'SYS-701',
            'title' => 'Cámara Syscom Uno',
            'quantity' => 1,
            'unit_price' => 1000.0,
        ]);

        $order2 = MeliOrder::create([
            'meli_account_id' => $acc2->id,
            'order_id' => '700002',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-702',
            'syscom_order_raw' => ['resumen' => ['total' => 600.0]],
            'raw' => ['total_amount' => 1200.0],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $order2->id,
            'item_id' => 'MLM7002',
            'sku' => 'SYS-702',
            'title' => 'Cámara Syscom Dos',
            'quantity' => 1,
            'unit_price' => 1200.0,
        ]);

        Http::fake();
        $writeQueries = [];
        DB::listen(function ($query) use (&$writeQueries): void {
            $sql = ltrim(strtoupper($query->sql));
            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'DELETE')) {
                $writeQueries[] = $query->sql;
            }
        });

        // 1. Dashboard filtrado por CuentaUno
        $response = $this->get('/rentabilidad-comisiones?period=hoy&account_id='.$acc1->id);
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Profitability/Index')
            ->where('metrics.total_orders_count', 1)
            ->where('orders.data.0.order_id', '700001')
            ->where('filters.account_id', (string) $acc1->id)
        );

        // 2. Exportación CSV filtrada por CuentaDos
        $csvResponse = $this->get('/rentabilidad-comisiones/export?period=hoy&account_id='.$acc2->id);
        $csvResponse->assertStatus(200);
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('700002', $csvContent);
        $this->assertStringNotContainsString('700001', $csvContent);
        $this->assertStringContainsString('RENTABILIDAD ESTIMADA', $csvContent);

        // 3. Cero llamadas HTTP externas y cero escrituras en BD durante GET dashboard + CSV
        Http::assertNothingSent();
        $this->assertSame([], $writeQueries, 'El GET de rentabilidad y la exportación CSV no deben ejecutar escrituras en BD.');
    }

    public function test_shared_shipping_proration_is_invariant_across_channel_date_account_and_pagination_filters(): void
    {
        $user = User::factory()->create();
        $acc = $this->createAccount($user, 'MixedPackAcc', [
            'vat_included_rate' => 16.0,
            'vat_withholding_rate' => 8.0,
            'income_tax_withholding_rate' => 2.5,
        ]);

        // Pack compartido con 1 orden SYSCOM ($1000 -> 25%) y 1 orden LLANTAS ($3000 -> 75%) con envío total $100
        $orderSyscom = MeliOrder::create([
            'meli_account_id' => $acc->id,
            'order_id' => '800001',
            'pack_id' => 'PACK-INV-1',
            'shipping_id' => '4500000400',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'seller_shipping_cost' => 100.00,
            'seller_shipping_cost_source' => MeliOrderShippingCostSyncService::SOURCE_API_COSTS,
            'syscom_order_folio' => 'SYS-801',
            'syscom_order_raw' => ['resumen' => ['total' => 500.0]],
            'raw' => ['total_amount' => 1000.0, 'order_items' => [['sale_fee' => 100.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderSyscom->id,
            'item_id' => 'MLM8001',
            'sku' => 'SYS-801',
            'title' => 'Cámara Syscom Pack',
            'quantity' => 1,
            'unit_price' => 1000.0,
        ]);

        $llanta = $this->createLlanta('LL-INV-1', 1200.0, 'MLM8002');
        $orderLlanta = MeliOrder::create([
            'meli_account_id' => $acc->id,
            'order_id' => '800002',
            'pack_id' => 'PACK-INV-1',
            'shipping_id' => '4500000400',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'seller_shipping_cost' => 100.00,
            'seller_shipping_cost_source' => MeliOrderShippingCostSyncService::SOURCE_API_COSTS,
            'raw' => ['total_amount' => 3000.0, 'order_items' => [['sale_fee' => 300.0]]],
            'created_at' => now()->subDay(), // Distinta fecha para probar filtro de fechas
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $orderLlanta->id,
            'item_id' => $llanta->MLM,
            'sku' => $llanta->sku,
            'title' => 'Llanta 205/55R16 Pack',
            'quantity' => 1,
            'unit_price' => 3000.0,
        ]);

        /** @var ProfitabilityService $service */
        $service = app(ProfitabilityService::class);

        // Filtrando SOLO hoy y SOLO canal syscom (excluye la orden hermana de ayer/llantas):
        // El denominador DEBE incluir ambas órdenes del shipping_id -> $25.00, NO $100.00
        $onlySyscomToday = $service->getSummary([
            'period' => 'hoy',
            'channel' => 'syscom',
            'account_id' => (string) $acc->id,
            'per_page' => 10,
            'page' => 1,
        ]);

        $this->assertSame(1, $onlySyscomToday['metrics']['total_orders_count']);
        $this->assertSame(25.0, $onlySyscomToday['orders']->items()[0]['shipping_fee']);
        $this->assertSame(2, $onlySyscomToday['orders']->items()[0]['shipping_shared_orders_count']);
        $this->assertSame(25.0, $onlySyscomToday['metrics']['total_shipping_fees']);
    }

    public function test_aggregates_never_present_unknown_costs_shipping_or_taxes_as_zero(): void
    {
        $user = User::factory()->create();
        $accSinPerfil = $this->createAccount($user, 'SinPerfilAgg', null);

        $order = MeliOrder::create([
            'meli_account_id' => $accSinPerfil->id,
            'order_id' => '900001',
            'shipping_id' => '4500000102',
            'seller_shipping_cost' => null,
            'seller_shipping_cost_source' => MeliOrderShippingCostSyncService::SOURCE_API_ERROR,
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['total_amount' => 1500.0, 'order_items' => [['sale_fee' => 200.0]]],
            'created_at' => now(),
        ]);
        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM-UNKNOWN-900',
            'sku' => 'LL-UNKNOWN-900',
            'title' => 'Llanta 205/55R16 Desconocida',
            'quantity' => 1,
            'unit_price' => 1500.0,
        ]);

        /** @var ProfitabilityService $service */
        $service = app(ProfitabilityService::class);
        $summary = $service->getSummary(['period' => 'hoy']);

        $this->assertNull($summary['metrics']['total_product_cost']);
        $this->assertNull($summary['metrics']['total_shipping_fees']);
        $this->assertNull($summary['metrics']['total_taxes_fees']);
        $this->assertNull($summary['metrics']['total_operating_profit_estimated']);
        $this->assertNull($summary['metrics']['total_net_profit']);
        $this->assertTrue($summary['metrics']['data_quality']['total_product_cost_is_partial']);
        $this->assertTrue($summary['metrics']['data_quality']['total_shipping_fees_is_partial']);
        $this->assertTrue($summary['metrics']['data_quality']['total_taxes_fees_is_partial']);
    }
}
