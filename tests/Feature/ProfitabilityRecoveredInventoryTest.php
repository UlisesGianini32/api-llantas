<?php

namespace Tests\Feature;

use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\ProductoCompuesto;
use App\Models\RecoveredLotConsumption;
use App\Models\RecoveredMerchandiseLot;
use App\Models\ReturnCase;
use App\Models\ReturnCaseAudit;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseMovement;
use App\Models\User;
use App\Services\Profitability\RecoveredInventoryService;
use App\Services\Profitability\ReturnCaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ProfitabilityRecoveredInventoryTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = User::ROLE_ADMIN): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function createAccount(User $owner, string $nickname = 'CuentaInv1'): MeliAccount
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

    private function createTireOrder(
        MeliAccount $account,
        string $orderId,
        float $unitCost,
        string $compoundType = 'individual',
        int $initialStock = 10,
    ): array {
        $sku = 'LL-REC-'.$orderId;
        $mlm = 'MLM'.$orderId;
        $llanta = Llanta::query()->create([
            'sku' => $sku,
            'MLM' => $compoundType === 'individual' ? $mlm : null,
            'marca' => 'TESTTIRE',
            'descripcion' => 'Llanta Rec '.$orderId,
            'medida' => '205/55R16',
            'costo' => $unitCost,
            'precio_venta' => 1800.00,
            'stock' => $initialStock,
        ]);

        $comp = null;
        if (in_array($compoundType, ['par', 'juego4'], true)) {
            $comp = ProductoCompuesto::query()->create([
                'llanta_id' => $llanta->id,
                'sku' => $sku.'-'.strtoupper($compoundType),
                'MLM' => $mlm,
                'tipo' => $compoundType,
                'precio' => 4000.00,
                'stock' => 2,
            ]);
        }

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'raw' => ['id' => (int) $orderId, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 1800.00],
            'created_at' => now(),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => $mlm,
            'sku' => $compoundType === 'individual' ? $sku : ($sku.'-'.strtoupper($compoundType)),
            'title' => 'Llanta '.$compoundType.' '.$orderId,
            'quantity' => 1,
            'unit_price' => 1800.00,
        ]);

        return [$order, $llanta, $comp];
    }

    public function test_feature_disabled_by_default_preview_zero_writes_zero_http_zero_jobs_and_mandatory_resale_example(): void
    {
        Queue::fake();
        Http::fake(fn () => $this->fail('El reingreso controlado nunca debe hacer llamadas HTTP reales a Mercado Libre.'));

        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, 'CuentaInvA');
        $rcSvc = app(ReturnCaseService::class);
        $invSvc = app(RecoveredInventoryService::class);

        // Ejemplo sintético obligatorio: costo original $1000, valor recuperable $700, deterioro $300, venta posterior $900 -> utilidad bruta $200
        [$order, $llanta] = $this->createTireOrder($account, '9500000001', 1000.00, 'individual', 10);
        $case = $rcSvc->openOrSyncFromOrder($order, 'CL-R1', 'RT-R1', $admin);
        $item = $case->items->first();
        $rcSvc->registerPhysicalReceipt($case, [$item->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($case, $item, [
            'physical_condition' => ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO,
            'recoverable_value' => 700.00,
            'inspection_evidence' => 'Etiqueta raspada, vendible con descuento',
        ], $admin);

        // 1) Configuración deshabilitada por defecto
        $this->assertFalse((bool) config('profitability.return_restock_enabled'));

        // 2) Previsualización: 0 escrituras en BD, 0 HTTP, 0 jobs
        $writes = 0;
        DB::listen(function ($q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) {
                $writes++;
            }
        });

        $preview = $invSvc->previewRestock($case->fresh(), $item->fresh());
        $this->assertSame(0, $writes, 'La previsualización no debe escribir en BD.');
        $this->assertTrue($preview['can_restock']);
        $this->assertFalse($preview['feature_enabled']);
        $this->assertSame(100000, $preview['original_unit_cost_cents']);
        $this->assertSame(70000, $preview['carrying_value_unit_cents']);
        $this->assertSame(30000, $preview['impairment_unit_cents']);

        // Confirmar con feature deshabilitada -> RuntimeException
        try {
            $invSvc->confirmRestock($case->fresh(), $item->fresh(), ['quantity' => 1, 'reason' => 'Prueba'], $admin);
            $this->fail('Debió bloquear reingreso mientras PROFITABILITY_RETURN_RESTOCK_ENABLED=false.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('deshabilitado por configuración', $e->getMessage());
        }
        $this->assertSame(10, $llanta->fresh()->stock);

        // 3) Habilitar feature explícitamente y confirmar reingreso
        config(['profitability.return_restock_enabled' => true]);
        $lot = $invSvc->confirmRestock($case->fresh(), $item->fresh(), [
            'quantity' => 1,
            'reason' => 'Reingreso condicionado aprobado',
            'idempotency_key' => 'RESTOCK-9501',
        ], $admin);

        // Stock sube +1, costo maestro de la llanta NO se sobrescribe ($1000 intacto!), 0 jobs despachados
        $this->assertSame(11, $llanta->fresh()->stock);
        $this->assertEquals(1000.00, (float) $llanta->fresh()->costo);
        $this->assertSame(70000, $lot->carrying_value_unit_cents);
        $this->assertSame(30000, $lot->impairment_unit_cents);
        Queue::assertNothingPushed();

        // 4) Doble solicitud con mismo idempotency_key -> idempotente (no duplica stock)
        $lotAgain = $invSvc->confirmRestock($case->fresh(), $item->fresh(), [
            'quantity' => 1,
            'reason' => 'Reingreso condicionado aprobado',
            'idempotency_key' => 'RESTOCK-9501',
        ], $admin);
        $this->assertSame($lot->id, $lotAgain->id);
        $this->assertSame(11, $llanta->fresh()->stock);

        // 5) Venta posterior por $900 MXN -> utilidad bruta exacta = $200 MXN (900 - 700), sin doble recuperación
        $consumption = $invSvc->consumeLotForResale($lot, 1, 90000, $admin, 'SALE-RESALE-1');
        $this->assertSame(70000, $consumption->carrying_cost_total_cents);
        $this->assertSame(90000, $consumption->sale_price_total_cents);
        $this->assertSame(20000, $consumption->gross_profit_cents);
        $this->assertSame(0, $lot->fresh()->quantity_available);
        $this->assertSame(RecoveredMerchandiseLot::STATUS_CONSUMED, $lot->fresh()->status);

        // Intentar consumir una segunda vez la misma unidad -> bloqueado!
        try {
            $invSvc->consumeLotForResale($lot->fresh(), 1, 90000, $admin, 'SALE-RESALE-DUP');
            $this->fail('Debió impedir consumir dos veces la misma unidad recuperada.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('disponibles', $e->getMessage());
        }
    }

    public function test_par_juego4_mixed_conditions_partial_restock_partial_resale_and_audited_reversal(): void
    {
        config(['profitability.return_restock_enabled' => true]);
        Queue::fake();

        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, 'CuentaComp');
        $rcSvc = app(ReturnCaseService::class);
        $invSvc = app(RecoveredInventoryService::class);

        // 1) Juego4 ($900 c/u): 2 nuevas vendibles, 1 dañada, 1 no recibida -> solo 2 piezas físicas aptas!
        [$ordJ4, $llantaJ4, $compJ4] = $this->createTireOrder($account, '9500000010', 900.00, 'juego4', 8);
        $caseJ4 = $rcSvc->openOrSyncFromOrder($ordJ4, 'CL-J4', 'RT-J4', $admin);
        $itemJ4 = $caseJ4->items->first();
        $rcSvc->recordItemInspectionSplits($caseJ4, $itemJ4, [
            ['quantity' => 2, 'physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE, 'disposition' => 'reingreso_vendible'],
            ['quantity' => 1, 'physical_condition' => ReturnCaseItem::CONDITION_DANADA, 'unit_recoverable_value' => 200.00, 'disposition' => 'baja_dano'],
            ['quantity' => 1, 'physical_condition' => ReturnCaseItem::CONDITION_NO_RECIBIDA, 'disposition' => 'no_recibida'],
        ], $admin, 'Inspección mixta juego4');

        // Intentar reingresar 3 piezas -> bloqueado porque solo 2 son aptas vendibles (dañada excluida!)
        $prevOver = $invSvc->previewRestock($caseJ4->fresh(), $itemJ4->fresh(), ['quantity' => 3]);
        $this->assertFalse($prevOver['can_restock']);
        $this->assertSame(2, $prevOver['eligible_physical_qty']);

        // Reingreso parcial de 1 pieza primero, luego la 2da pieza; stock de producto_compuestos NO se modifica directamente
        $lot1 = $invSvc->confirmRestock($caseJ4->fresh(), $itemJ4->fresh(), ['quantity' => 1, 'reason' => 'Reingreso parcial 1/2'], $admin);
        $lot2 = $invSvc->confirmRestock($caseJ4->fresh(), $itemJ4->fresh(), ['quantity' => 1, 'reason' => 'Reingreso parcial 2/2'], $admin);
        $this->assertSame(10, $llantaJ4->fresh()->stock); // 8 + 1 + 1
        $this->assertSame(2, $compJ4->fresh()->stock, 'No debe modificar producto_compuestos.stock directamente.');

        // Venta parcial de 1 pieza en lote de 2 (o en lot1) + reversión auditada de lot2 erróneo
        $revLot2 = $invSvc->reverseRestock($lot2, $admin, 'Error de conteo en bodega');
        $this->assertSame(RecoveredMerchandiseLot::STATUS_REVERSED, $revLot2->status);
        $this->assertSame(9, $llantaJ4->fresh()->stock); // 10 - 1 revertida
        $this->assertTrue(ReturnCaseAudit::query()->where('return_case_id', $caseJ4->id)->where('action', 'recovered_inventory_reversed')->exists());

        // 2) Par parcialmente recuperado (2 vendidas, 1 recibida nueva) -> reingresa 1 pieza física
        [$ordPar, $llantaPar] = $this->createTireOrder($account, '9500000011', 850.00, 'par', 4);
        $casePar = $rcSvc->openOrSyncFromOrder($ordPar, 'CL-PAR', 'RT-PAR', $admin);
        $itemPar = $casePar->items->first();
        $rcSvc->registerPhysicalReceipt($casePar, [$itemPar->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($casePar, $itemPar, ['physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE], $admin);
        $lotPar = $invSvc->confirmRestock($casePar->fresh(), $itemPar->fresh(), ['quantity' => 1, 'reason' => '1 pieza de par recuperada'], $admin);
        $this->assertSame(5, $llantaPar->fresh()->stock);
        $this->assertSame(85000, $lotPar->carrying_value_unit_cents);

        // Venta parcial de un lote de 2 unidades (consumo 1 de 2 -> partially_consumed)
        $lotBatch = RecoveredMerchandiseLot::query()->create([
            'lot_key' => hash('sha256', 'batch-partial-test'),
            'meli_account_id' => $account->id,
            'return_case_id' => $casePar->id,
            'return_case_item_id' => $itemPar->id,
            'channel' => 'llantas',
            'sku' => $llantaPar->sku,
            'llanta_id' => $llantaPar->id,
            'disposition' => RecoveredMerchandiseLot::DISPOSITION_REINGRESO_VENDIBLE,
            'status' => RecoveredMerchandiseLot::STATUS_RESTOCKED,
            'quantity_total' => 2,
            'quantity_restocked' => 2,
            'quantity_available' => 2,
            'quantity_consumed' => 0,
            'original_unit_cost_cents' => 85000,
            'approved_recoverable_unit_cents' => 85000,
            'impairment_unit_cents' => 0,
            'carrying_value_unit_cents' => 85000,
            'currency_id' => 'MXN',
        ]);
        $cPartial = $invSvc->consumeLotForResale($lotBatch, 1, 120000, $admin, 'RESALE-PART-1');
        $this->assertSame(35000, $cPartial->gross_profit_cents);
        $this->assertSame(1, $lotBatch->fresh()->quantity_available);
        $this->assertSame(RecoveredMerchandiseLot::STATUS_PARTIALLY_CONSUMED, $lotBatch->fresh()->status);
        $this->assertSame(1, RecoveredLotConsumption::query()->where('recovered_merchandise_lot_id', $lotBatch->id)->count());
    }

    public function test_syscom_rules_ambiguous_sku_damaged_in_transit_concurrency_permissions_and_migration(): void
    {
        config(['profitability.return_restock_enabled' => true]);
        Queue::fake();

        $admin = $this->createUser(User::ROLE_ADMIN);
        $warehouse = $this->createUser(User::ROLE_WAREHOUSE);
        $account = $this->createAccount($admin, 'CuentaSysInv');
        $rcSvc = app(ReturnCaseService::class);
        $invSvc = app(RecoveredInventoryService::class);

        // Producto propio existente en InventoryProduct (no se crean productos automáticamente)
        $loc = InventoryLocation::query()->create([
            'code' => 'ALM-REC-1',
            'name' => 'Almacén Recuperados',
            'is_active' => true,
        ]);
        $invProd = InventoryProduct::query()->create([
            'sku' => 'SYSCOM-9500000020',
            'product_type' => InventoryProduct::SIMPLE,
            'name' => 'Cámara Propia Recuperada',
            'cost' => 1000.00,
            'primary_location_id' => $loc->id,
            'is_active' => true,
        ]);

        // 1) Syscom rechazado por proveedor y recuperable -> crea InventoryMovement::RETURN sin alterar cost maestro
        $ordSys = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9500000020',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'syscom_order_folio' => 'SYS-9520',
            'syscom_order_raw' => ['resumen' => ['total' => 1000.00]],
            'raw' => ['id' => 9500000020, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 1600.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordSys->id,
            'item_id' => 'MLM9520',
            'sku' => 'SYSCOM-9500000020',
            'title' => 'Cámara Syscom',
            'quantity' => 1,
            'unit_price' => 1600.00,
        ]);

        $caseSys = $rcSvc->openOrSyncFromOrder($ordSys, 'CL-S20', 'RT-S20', $admin);
        $itemSys = $caseSys->items->first();

        // En tránsito / no recibida -> bloqueado
        $prevTransit = $invSvc->previewRestock($caseSys, $itemSys);
        $this->assertFalse($prevTransit['can_restock']);

        // Recibir y enviar al proveedor -> bloqueado porque está en poder del proveedor!
        $rcSvc->registerPhysicalReceipt($caseSys, [$itemSys->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateSyscomRma($caseSys, ['syscom_rma_folio' => 'RMA-20', 'syscom_request_status' => 'requested'], $admin);
        $rcSvc->updateSyscomRma($caseSys, ['syscom_request_status' => 'shipped_to_provider'], $admin);
        $prevAtProv = $invSvc->previewRestock($caseSys->fresh(), $itemSys->fresh());
        $this->assertFalse($prevAtProv['can_restock']);

        // Syscom rechaza pero recuperable -> ahora SÍ puede reingresar a InventoryProduct vía InventoryMovement::RETURN
        $rcSvc->updateSyscomRma($caseSys->fresh(), ['syscom_request_status' => 'rejected_recoverable'], $admin);
        $rcSvc->updateItemInspection($caseSys->fresh(), $itemSys->fresh(), [
            'physical_condition' => ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO,
            'recoverable_value' => 800.00,
        ], $admin);

        // Concurrencia: lock activo bloquea reingreso simultáneo
        $lock = Cache::lock("return-restock:case:{$caseSys->id}:item:{$itemSys->id}", 60);
        $this->assertTrue($lock->get());
        try {
            $invSvc->confirmRestock($caseSys->fresh(), $itemSys->fresh(), ['quantity' => 1, 'reason' => 'concurrente'], $admin);
            $this->fail('Debió bloquear reingreso concurrente.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('en curso', $e->getMessage());
        } finally {
            $lock->release();
        }

        $lotSys = $invSvc->confirmRestock($caseSys->fresh(), $itemSys->fresh(), ['quantity' => 1, 'reason' => 'Syscom rechazado recuperable'], $admin);
        $this->assertNotNull($lotSys->inventory_movement_id);
        $mov = InventoryMovement::query()->findOrFail($lotSys->inventory_movement_id);
        $this->assertSame(InventoryMovement::RETURN, $mov->type);
        $this->assertSame(1, $mov->quantity);
        $this->assertEquals(1000.00, (float) $invProd->fresh()->cost, 'No debe sobrescribir el costo maestro de InventoryProduct.');

        // 2) Syscom recuperación monetaria completa incompatible con reingreso físico -> bloqueado
        $ordCompat = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9500000021',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'syscom_order_folio' => 'SYS-9521',
            'syscom_order_raw' => ['resumen' => ['total' => 1000.00]],
            'raw' => ['id' => 9500000021, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 1600.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordCompat->id,
            'item_id' => 'MLM9521',
            'sku' => 'SYSCOM-9500000020',
            'title' => 'Cámara Syscom 2',
            'quantity' => 1,
            'unit_price' => 1600.00,
        ]);
        $caseCompat = $rcSvc->openOrSyncFromOrder($ordCompat, 'CL-S21', 'RT-S21', $admin);
        $itemCompat = $caseCompat->items->first();
        $rcSvc->registerPhysicalReceipt($caseCompat, [$itemCompat->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($caseCompat, $itemCompat, ['physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE], $admin);
        $rcSvc->recordMovement($caseCompat, ['movement_type' => ReturnCaseMovement::TYPE_PROVIDER_REFUND, 'amount' => 1000.00, 'reason' => 'Reembolso 100%'], $admin);
        $prevIncompat = $invSvc->previewRestock($caseCompat->fresh(), $itemCompat->fresh());
        $this->assertFalse($prevIncompat['can_restock']);

        // 3) SKU inexistente en inventario -> bloqueado, nunca crea producto automáticamente
        $ordNoSku = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => '9500000022',
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'syscom_order_folio' => 'SYS-9522',
            'syscom_order_raw' => ['resumen' => ['total' => 500.00]],
            'raw' => ['id' => 9500000022, 'status' => 'cancelled', 'currency_id' => 'MXN', 'total_amount' => 900.00],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordNoSku->id,
            'item_id' => 'MLM9522',
            'sku' => 'SKU-INEXISTENTE-999',
            'title' => 'Producto sin alta',
            'quantity' => 1,
            'unit_price' => 900.00,
        ]);
        $caseNoSku = $rcSvc->openOrSyncFromOrder($ordNoSku, 'CL-S22', 'RT-S22', $admin);
        $itemNoSku = $caseNoSku->items->first();
        $rcSvc->registerPhysicalReceipt($caseNoSku, [$itemNoSku->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($caseNoSku, $itemNoSku, ['physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE], $admin);
        $prevNoSku = $invSvc->previewRestock($caseNoSku->fresh(), $itemNoSku->fresh());
        $this->assertFalse($prevNoSku['can_restock']);
        $this->assertFalse(InventoryProduct::query()->where('sku', 'SKU-INEXISTENTE-999')->exists());

        // 4) Permisos HTTP: usuario sin acceso recibe 403
        $this->actingAs($warehouse);
        $this->post("/rentabilidad-comisiones/devoluciones/{$caseSys->id}/items/{$itemSys->id}/restock", [
            'quantity' => 1,
            'reason' => 'Intento no autorizado',
        ])->assertStatus(403);

        // 5) Reversibilidad de migración PASO 3.5
        $migration = require database_path('migrations/2026_11_29_000003_create_recovered_merchandise_lots_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('recovered_lot_consumptions'));
        $this->assertFalse(Schema::hasTable('recovered_merchandise_lots'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('recovered_merchandise_lots'));
        $this->assertTrue(Schema::hasTable('recovered_lot_consumptions'));
    }
}
