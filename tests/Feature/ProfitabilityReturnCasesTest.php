<?php

namespace Tests\Feature;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\ProductoCompuesto;
use App\Models\ReturnCase;
use App\Models\ReturnCaseAudit;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseMovement;
use App\Models\User;
use App\Services\Profitability\ReturnCaseEconomicsService;
use App\Services\Profitability\ReturnCaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ProfitabilityReturnCasesTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $role = User::ROLE_ADMIN): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function createAccount(User $owner, string $nickname = 'CuentaRetA'): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $owner->id,
            'meli_user_id' => (string) random_int(100000000, 999999999),
            'nickname' => $nickname,
            'access_token' => 'TOKEN_'.uniqid(),
            'refresh_token' => 'REFRESH_'.uniqid(),
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);
    }

    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        ?float $syscomCostMxn,
        int $qty = 1,
    ): MeliOrder {
        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'syscom_order_folio' => $syscomCostMxn !== null ? ('SYS-'.$orderId) : null,
            'syscom_order_raw' => $syscomCostMxn !== null ? ['resumen' => ['total' => $syscomCostMxn]] : null,
            'raw' => [
                'id' => (int) $orderId,
                'status' => 'cancelled',
                'currency_id' => 'MXN',
                'total_amount' => $grossSale,
            ],
            'created_at' => now(),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYSCOM-'.$orderId,
            'title' => 'Equipo Syscom '.$orderId,
            'quantity' => $qty,
            'unit_price' => round($grossSale / max(1, $qty), 2),
        ]);

        return $order;
    }

    private function createTireOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        ?float $unitCost,
        string $compoundType = 'individual',
        int $commercialQty = 1,
    ): array {
        $sku = 'LL-RET-'.$orderId;
        $mlm = 'MLM'.$orderId;
        $llanta = null;

        if ($unitCost !== null) {
            $llanta = Llanta::query()->create([
                'sku' => $sku,
                'MLM' => $compoundType === 'individual' ? $mlm : null,
                'marca' => 'TESTTIRE',
                'descripcion' => 'Llanta Prueba '.$orderId,
                'medida' => '205/55R16',
                'costo' => $unitCost,
                'precio_venta' => 1800.00,
                'stock' => 20,
            ]);

            if (in_array($compoundType, ['par', 'juego4'], true)) {
                ProductoCompuesto::query()->create([
                    'llanta_id' => $llanta->id,
                    'sku' => $sku.'-'.strtoupper($compoundType),
                    'MLM' => $mlm,
                    'tipo' => $compoundType,
                    'precio' => $grossSale,
                    'stock' => 5,
                ]);
            }
        }

        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'cancelled',
            'shipping_status' => 'returned',
            'raw' => [
                'id' => (int) $orderId,
                'status' => 'cancelled',
                'currency_id' => 'MXN',
                'total_amount' => $grossSale,
            ],
            'created_at' => now(),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => $mlm,
            'sku' => $compoundType === 'individual' ? $sku : ($sku.'-'.strtoupper($compoundType)),
            'title' => 'Llanta '.$compoundType.' '.$orderId,
            'quantity' => $commercialQty,
            'unit_price' => round($grossSale / max(1, $commercialQty), 2),
        ]);

        return [$order, $llanta];
    }

    public function test_syscom_full_refund_partial_refund_rejected_recoverable_and_definitive_loss(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, 'CuentaSyscom');
        $service = app(ReturnCaseService::class);
        $econSvc = app(ReturnCaseEconomicsService::class);

        // CASO A: Syscom devuelve 100% del costo ($1000), envío proveedor $120, cargos netos ML $0
        $orderA = $this->createSyscomOrder($account, '9200000001', 1600.00, 1000.00);
        $rawA = $orderA->raw;
        $rawA['payments'] = [['id' => 'P-A1', 'transaction_amount_refunded' => 1600.00]];
        $orderA->forceFill(['raw' => $rawA])->save();
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $orderA->id,
            'order_id' => $orderA->order_id,
            'reconciliation_status' => 'return_pending_physical',
            'return_status' => 'refunded_pending_physical',
            'money_status' => 'refunded',
            'commission_original_cents' => 24000,
            'commission_bonus_cents' => 24000,
            'commission_net_cents' => 0,
            'shipping_outbound_cents' => 15000,
            'shipping_bonus_cents' => 15000,
            'tax_iva_original_cents' => 12800,
            'tax_iva_refunded_cents' => 12800,
        ]);

        $caseA = $service->openOrSyncFromOrder($orderA, 'C-A1', 'R-A1', $admin);
        $itemA = $caseA->items->first();
        $service->registerPhysicalReceipt($caseA, [$itemA->id => ['qty_received_physical' => 1]], $admin);
        $service->updateSyscomRma($caseA, ['syscom_rma_folio' => 'RMA-100', 'syscom_request_status' => 'requested'], $admin);
        $service->updateSyscomRma($caseA, ['syscom_request_status' => 'shipped_to_provider'], $admin);
        $service->updateSyscomRma($caseA, ['syscom_request_status' => 'approved_full', 'syscom_credit_note_folio' => 'NC-100'], $admin);
        $service->recordMovement($caseA, ['movement_type' => ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE, 'amount' => 1000.00, 'reference_folio' => 'NC-100', 'reason' => 'Reembolso 100% Syscom'], $admin);
        $service->recordMovement($caseA, ['movement_type' => ReturnCaseMovement::TYPE_PROVIDER_SHIPPING, 'amount' => 120.00, 'reason' => 'Guía envío a Syscom'], $admin);

        $econA = $econSvc->calculate($caseA->fresh());
        $this->assertSame('reconciled', $econA['economic_status']);
        $this->assertTrue($econA['provider_kept_merchandise']);
        // Anti-doble-conteo: no suma valor recuperable de mercancía cuando Syscom ya reembolsó
        $this->assertSame(0.0, $econA['recoverable_merchandise_value']);
        $this->assertSame(1000.0, $econA['received_provider_recoveries']);
        $this->assertSame(120.0, $econA['definitive_loss']);
        $this->assertSame(-120.0, $econA['reconciled_profit']);

        // CASO B: Syscom devuelve parcial ($750 de $1000) con penalización $250 YA incluida en reembolso neto (NO descontar 2 veces)
        $orderB = $this->createSyscomOrder($account, '9200000002', 1600.00, 1000.00);
        $caseB = $service->openOrSyncFromOrder($orderB, 'C-B1', 'R-B1', $admin);
        $itemB = $caseB->items->first();
        $service->registerPhysicalReceipt($caseB, [$itemB->id => ['qty_received_physical' => 1]], $admin);
        $service->updateSyscomRma($caseB, ['syscom_rma_folio' => 'RMA-200', 'syscom_request_status' => 'requested'], $admin);
        $service->updateSyscomRma($caseB, ['syscom_request_status' => 'shipped_to_provider'], $admin);
        $service->updateSyscomRma($caseB, ['syscom_request_status' => 'approved_partial'], $admin);
        $service->recordMovement($caseB, ['movement_type' => ReturnCaseMovement::TYPE_PROVIDER_REFUND, 'amount' => 500.00, 'reference_folio' => 'REF-1', 'reason' => 'Primer abono Syscom'], $admin);
        $service->recordMovement($caseB, ['movement_type' => ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE, 'amount' => 250.00, 'reference_folio' => 'NC-2', 'reason' => 'Segundo abono NC Syscom'], $admin);
        $service->recordMovement($caseB, [
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_PENALTY,
            'amount' => 250.00,
            'included_in_net_refund' => true,
            'reason' => 'Cargo administrativo 25% ya descontado en reembolso neto',
        ], $admin);

        $econB = $econSvc->calculate($caseB->fresh());
        $this->assertSame(750.0, $econB['received_provider_recoveries']);
        $this->assertSame(0.0, $econB['provider_penalties_effective']);
        $this->assertSame(250.0, $econB['provider_penalties_included_in_net']);
        // Pérdida real = $1000 - $750 = $250 (NO $500 por doble descuento!)
        $this->assertSame(250.0, $econB['definitive_loss']);

        // CASO C: Syscom rechaza devolución, pero mercancía es recuperable (nueva y vendible)
        $orderC = $this->createSyscomOrder($account, '9200000003', 1600.00, 1000.00);
        $caseC = $service->openOrSyncFromOrder($orderC, 'C-C1', 'R-C1', $admin);
        $itemC = $caseC->items->first();
        $service->registerPhysicalReceipt($caseC, [$itemC->id => ['qty_received_physical' => 1]], $admin);
        $service->updateSyscomRma($caseC, ['syscom_rma_folio' => 'RMA-300', 'syscom_request_status' => 'rejected_recoverable'], $admin);
        $service->updateItemInspection($caseC, $itemC, [
            'physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE,
            'inspection_evidence' => 'Caja intacta, sellada de fábrica',
            'disposition' => 'reingreso_propuesto_venta',
        ], $admin);

        $econC = $econSvc->calculate($caseC->fresh());
        $this->assertSame('reconciled', $econC['economic_status']);
        $this->assertSame(1000.0, $econC['recoverable_merchandise_value']);
        $this->assertSame(0.0, $econC['definitive_loss']);

        // CASO D: Syscom rechaza devolución y mercancía NO es recuperable (pérdida definitiva)
        $orderD = $this->createSyscomOrder($account, '9200000004', 1600.00, 1000.00);
        $caseD = $service->openOrSyncFromOrder($orderD, 'C-D1', 'R-D1', $admin);
        $itemD = $caseD->items->first();
        $service->registerPhysicalReceipt($caseD, [$itemD->id => ['qty_received_physical' => 1]], $admin);
        $service->updateSyscomRma($caseD, ['syscom_rma_folio' => 'RMA-400', 'syscom_request_status' => 'rejected_non_recoverable'], $admin);
        $service->updateItemInspection($caseD, $itemD, [
            'physical_condition' => ReturnCaseItem::CONDITION_NO_RECUPERABLE,
            'inspection_evidence' => 'Equipo quemado por mal uso',
            'disposition' => 'merma_baja',
        ], $admin);

        $econD = $econSvc->calculate($caseD->fresh());
        $this->assertSame('reconciled', $econD['economic_status']);
        $this->assertSame(0.0, $econD['recoverable_merchandise_value']);
        $this->assertSame(1000.0, $econD['definitive_loss']);
    }

    public function test_tires_individual_par_juego4_damaged_discounted_unreceived_and_no_stock_mutation(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, 'CuentaLlantas');
        $service = app(ReturnCaseService::class);
        $econSvc = app(ReturnCaseEconomicsService::class);

        // 1) Llanta individual recuperada (nueva y vendible) -> NO es pérdida total y NO modifica stock
        [$ordInd, $llantaInd] = $this->createTireOrder($account, '9200000010', 1800.00, 1100.00, 'individual', 1);
        $stockBefore = $llantaInd->stock;
        $caseInd = $service->openOrSyncFromOrder($ordInd, 'C-T1', 'R-T1', $admin);
        $itemInd = $caseInd->items->first();
        $service->registerPhysicalReceipt($caseInd, [$itemInd->id => ['qty_received_physical' => 1]], $admin);
        $service->updateItemInspection($caseInd, $itemInd, [
            'physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE,
            'inspection_evidence' => 'Sin rodar, etiquetas intactas',
            'disposition' => 'reingreso_propuesto_venta',
        ], $admin);
        $econInd = $econSvc->calculate($caseInd->fresh());
        $this->assertSame(1100.0, $econInd['recoverable_merchandise_value']);
        $this->assertSame(0.0, $econInd['definitive_loss']);
        $this->assertSame($stockBefore, $llantaInd->fresh()->stock, 'PASO 3.2 no debe modificar existencias automáticamente.');

        // 2) Par con devolución parcial (2 piezas vendidas, 1 recibida vendible con descuento $700 vs costo $1000)
        [$ordPar] = $this->createTireOrder($account, '9200000011', 3400.00, 1000.00, 'par', 1);
        $casePar = $service->openOrSyncFromOrder($ordPar, 'C-T2', 'R-T2', $admin, ['qty_claimed' => 1]);
        $itemPar = $casePar->items->first();
        $this->assertSame('par', $itemPar->compound_type);
        $this->assertSame(2, $itemPar->physical_qty_sold);
        // Ajustar devolución parcial física a 1 pieza recibida
        $itemPar->forceFill(['qty_claimed' => 0, 'qty_authorized' => 0])->save();
        $service->registerPhysicalReceipt($casePar, [$itemPar->id => ['qty_received_physical' => 1]], $admin);
        $service->updateItemInspection($casePar, $itemPar, [
            'physical_condition' => ReturnCaseItem::CONDITION_VENDIBLE_CON_DESCUENTO,
            'recoverable_value' => 700.00,
            'inspection_evidence' => 'Marca leve de montaje',
            'disposition' => 'venta_descuento',
        ], $admin);
        $econPar = $econSvc->calculate($casePar->fresh());
        $this->assertSame(1, $econPar['total_physical_affected']);
        $this->assertSame(1000.0, $econPar['affected_acquisition_cost']);
        $this->assertSame(700.0, $econPar['recoverable_merchandise_value']);
        $this->assertSame(300.0, $econPar['definitive_loss']);

        // 3) Juego de cuatro con recepción parcial (4 vendidas, 2 recibidas dañadas con valor recuperable $400)
        [$ordJ4] = $this->createTireOrder($account, '9200000012', 6400.00, 900.00, 'juego4', 1);
        $caseJ4 = $service->openOrSyncFromOrder($ordJ4, 'C-T3', 'R-T3', $admin);
        $itemJ4 = $caseJ4->items->first();
        $this->assertSame('juego4', $itemJ4->compound_type);
        $this->assertSame(4, $itemJ4->physical_qty_sold);
        $itemJ4->forceFill(['qty_claimed' => 0, 'qty_authorized' => 0])->save();
        $service->registerPhysicalReceipt($caseJ4, [$itemJ4->id => ['qty_received_physical' => 2]], $admin);
        $service->updateItemInspection($caseJ4, $itemJ4, [
            'physical_condition' => ReturnCaseItem::CONDITION_DANADA,
            'recoverable_value' => 400.00,
            'inspection_evidence' => '2 llantas con ceja dañada',
            'disposition' => 'venta_descuento',
        ], $admin);
        $econJ4 = $econSvc->calculate($caseJ4->fresh());
        $this->assertSame(1800.0, $econJ4['affected_acquisition_cost']);
        $this->assertSame(400.0, $econJ4['recoverable_merchandise_value']);
        $this->assertSame(1400.0, $econJ4['definitive_loss']);

        // 4) Mercancía no recibida (pérdida definitiva cuando se cierra como no recibida)
        [$ordNoRec] = $this->createTireOrder($account, '9200000013', 1800.00, 1000.00, 'individual', 1);
        $caseNoRec = $service->openOrSyncFromOrder($ordNoRec, 'C-T4', 'R-T4', $admin);
        $itemNoRec = $caseNoRec->items->first();
        $service->registerPhysicalReceipt($caseNoRec, [$itemNoRec->id => ['qty_received_physical' => 0, 'mark_not_received' => true]], $admin);
        $service->transitionStatus($caseNoRec, ReturnCase::STATUS_PERDIDA_DEFINITIVA, $admin, 'Paquetería extravió retorno');
        $econNoRec = $econSvc->calculate($caseNoRec->fresh());
        $this->assertSame(0.0, $econNoRec['recoverable_merchandise_value']);
        $this->assertSame(1000.0, $econNoRec['definitive_loss']);
    }

    public function test_unknown_cost_synthetic_return_shipping_subsequent_bonuses_and_closed_claim_in_transit(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, 'CuentaEdge');
        $service = app(ReturnCaseService::class);
        $econSvc = app(ReturnCaseEconomicsService::class);

        // 1) Costos históricos desconocidos -> nunca $0 artificial
        [$ordUnknown] = $this->createTireOrder($account, '9200000020', 2000.00, null, 'individual', 1);
        $caseUnknown = $service->openOrSyncFromOrder($ordUnknown, 'C-U1', 'R-U1', $admin, ['channel' => 'llantas']);
        $itemUnknown = $caseUnknown->items->first();
        $service->registerPhysicalReceipt($caseUnknown, [$itemUnknown->id => ['qty_received_physical' => 1]], $admin);
        $service->updateItemInspection($caseUnknown, $itemUnknown, ['physical_condition' => ReturnCaseItem::CONDITION_NO_RECUPERABLE], $admin);
        $econUnknown = $econSvc->calculate($caseUnknown->fresh());
        $this->assertSame('pending', $econUnknown['economic_status']);
        $this->assertTrue($econUnknown['has_unknown_cost']);
        $this->assertNull($econUnknown['definitive_loss']);
        $this->assertNull($econUnknown['reconciled_profit']);

        // 2) Fixture SINTÉTICO de devolución con cargo de envío de retorno positivo + bonificaciones posteriores de ML
        [$ordSyn] = $this->createTireOrder($account, '9200000021', 2000.00, 1200.00, 'individual', 1);
        $rawSyn = $ordSyn->raw;
        $rawSyn['payments'] = [['id' => 'P-SYN1', 'transaction_amount_refunded' => 2000.00]];
        $ordSyn->forceFill(['raw' => $rawSyn])->save();
        $recSyn = MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordSyn->id,
            'order_id' => $ordSyn->order_id,
            'reconciliation_status' => 'return_pending_physical',
            'return_status' => 'refunded_pending_physical',
            'money_status' => 'refunded',
            'commission_original_cents' => 30000,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 30000,
            'shipping_outbound_cents' => 15000,
            'shipping_bonus_cents' => 0,
            // Fixture sintético de cargo de envío de retorno positivo ($185.00)
            'shipping_return_informed_cents' => 18500,
            'shipping_return_reconciled_cents' => null,
            // Retenciones fiscales (NO deben entrar como gasto operativo definitivo)
            'tax_iva_original_cents' => 16000,
            'tax_iva_refunded_cents' => 0,
        ]);

        // Reclamo cerrado en ML pero mercancía aún en tránsito -> NO es conciliado automáticamente
        $caseSyn = $service->openOrSyncFromOrder($ordSyn, 'C-S1', 'R-S1', $admin);
        $this->assertSame(ReturnCase::STATUS_EN_TRANSITO, $caseSyn->status);
        $econTransit = $econSvc->calculate($caseSyn);
        $this->assertSame('pending', $econTransit['economic_status']);
        $this->assertNull($econTransit['definitive_loss']);

        // Recibir mercancía nueva y vendible
        $itemSyn = $caseSyn->items->first();
        $service->registerPhysicalReceipt($caseSyn, [$itemSyn->id => ['qty_received_physical' => 1]], $admin);
        $service->updateItemInspection($caseSyn, $itemSyn, ['physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE], $admin);
        $econBeforeBonus = $econSvc->calculate($caseSyn->fresh());
        // Pérdida antes de bonificaciones ML = comisión 300 + envío ida 150 + retorno sintético 185 = 635 (IVA 160 excluido!)
        $this->assertSame(635.0, $econBeforeBonus['definitive_loss']);

        // Llegan bonificaciones posteriores de ML (BV=300, BXD=150) -> pérdida baja a solo 185
        $recSyn->forceFill([
            'commission_bonus_cents' => 30000,
            'commission_net_cents' => 0,
            'shipping_bonus_cents' => 15000,
            'has_cross_month_adjustments' => true,
        ])->save();

        $econAfterBonus = $econSvc->calculate($caseSyn->fresh());
        $this->assertSame(185.0, $econAfterBonus['definitive_loss']);
        $this->assertTrue($econAfterBonus['ledger']['has_cross_month_adjustments']);
    }

    public function test_account_isolation_permissions_idempotency_concurrency_audit_and_migration_reversibility(): void
    {
        $ownerA = $this->createUserWithRole(User::ROLE_OPERATIONS);
        $ownerB = $this->createUserWithRole(User::ROLE_OPERATIONS);
        $warehouseUser = $this->createUserWithRole(User::ROLE_WAREHOUSE);
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);

        $accA = $this->createAccount($ownerA, 'CuentaA');
        $accB = $this->createAccount($ownerB, 'CuentaB');

        $ordA = $this->createSyscomOrder($accA, '9200000031', 1500.00, 900.00);
        $ordB = $this->createSyscomOrder($accB, '9200000032', 1500.00, 900.00);

        $service = app(ReturnCaseService::class);

        // Idempotencia: repetir sincronización no duplica expedientes ni partidas
        $c1 = $service->openOrSyncFromOrder($ordA, 'CL-1', 'RT-1', $ownerA);
        $c1Again = $service->openOrSyncFromOrder($ordA, 'CL-1', 'RT-1', $ownerA);
        $this->assertSame($c1->id, $c1Again->id);
        $this->assertSame(1, ReturnCase::query()->where('meli_order_id', $ordA->id)->count());
        $this->assertSame(1, ReturnCaseItem::query()->where('return_case_id', $c1->id)->count());

        // Múltiples reclamos de la misma orden sí crean expedientes independientes
        $c2 = $service->openOrSyncFromOrder($ordA, 'CL-2', 'RT-2', $ownerA);
        $this->assertNotSame($c1->id, $c2->id);
        $this->assertSame(2, ReturnCase::query()->where('meli_order_id', $ordA->id)->count());

        // Concurrencia: transición con versión obsoleta lanza RuntimeException; transición inválida lanza InvalidArgumentException
        try {
            $service->transitionStatus($c1, ReturnCase::STATUS_ETIQUETA_GENERADA, $ownerA, 'ok', 999);
            $this->fail('Debió lanzar conflicto de concurrencia.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Conflicto de concurrencia', $e->getMessage());
        }

        try {
            $service->transitionStatus($c1, ReturnCase::STATUS_CONCILIADO, $ownerA, 'salto inválido');
            $this->fail('Debió rechazar transición directa a conciliado desde pendiente_devolucion.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no permitida', $e->getMessage());
        }

        // Idempotencia de movimientos económicos
        $m1 = $service->recordMovement($c1, [
            'movement_type' => ReturnCaseMovement::TYPE_INTERNAL_EXPENSE,
            'amount' => 50.00,
            'reason' => 'Empaque retorno',
            'idempotency_key' => 'EMP-001',
        ], $ownerA);
        $m2 = $service->recordMovement($c1, [
            'movement_type' => ReturnCaseMovement::TYPE_INTERNAL_EXPENSE,
            'amount' => 50.00,
            'reason' => 'Empaque retorno',
            'idempotency_key' => 'EMP-001',
        ], $ownerA);
        $this->assertSame($m1->id, $m2->id);
        $this->assertSame(1, ReturnCaseMovement::query()->where('return_case_id', $c1->id)->count());

        // Auditoría registrada
        $this->assertGreaterThanOrEqual(2, ReturnCaseAudit::query()->where('return_case_id', $c1->id)->count());

        // Permisos y aislamiento de cuentas
        $caseB = $service->openOrSyncFromOrder($ordB, 'CL-B', 'RT-B', $ownerB);

        // Guest -> redirect login
        $this->get('/rentabilidad-comisiones/devoluciones/'.$caseB->id)->assertRedirect('/login');

        // Reutilización de política existente (UserAccess): roles no-admin bloqueados con 403 en /rentabilidad-comisiones
        $this->actingAs($warehouseUser);
        $this->get('/rentabilidad-comisiones/devoluciones/'.$c1->id)->assertStatus(403);

        $this->actingAs($ownerA);
        $this->get('/rentabilidad-comisiones/devoluciones/'.$caseB->id)->assertStatus(403);
        $this->post('/rentabilidad-comisiones/devoluciones/'.$caseB->id.'/transition', [
            'status' => ReturnCase::STATUS_ETIQUETA_GENERADA,
        ])->assertStatus(403);

        // Política de aislamiento por cuenta (ReturnCasePolicy + listCasesForUser)
        $policy = app(\App\Policies\ReturnCasePolicy::class);
        $this->assertTrue($policy->view($ownerA, $c1));
        $this->assertFalse($policy->view($ownerA, $caseB));
        $this->assertFalse($policy->update($ownerA, $caseB));

        // Listado para ownerA solo muestra expedientes de Cuenta A (estrictamente solo lectura, 0 HTTP, 0 escrituras)
        Http::fake(function () {
            $this->fail('La vista GET de devoluciones no debe ejecutar llamadas HTTP externas.');
        });
        $writeQueries = 0;
        DB::listen(function ($query) use (&$writeQueries): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writeQueries++;
            }
        });

        $listA = $service->listCasesForUser($ownerA);
        $this->assertCount(2, $listA['cases']);
        $this->assertSame(0, $writeQueries);

        // Admin puede ver detalle de ambos expedientes (0 HTTP, 0 escrituras)
        $this->actingAs($admin);
        $this->get('/rentabilidad-comisiones/devoluciones/'.$c1->id)
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page->component('Profitability/ReturnShow'));
        $this->get('/rentabilidad-comisiones/devoluciones/'.$caseB->id)->assertStatus(200);
        $this->assertSame(0, $writeQueries);

        // Reversibilidad de migración PASO 3.2 (respetando orden LIFO de migraciones dependientes)
        $migration35 = file_exists(database_path('migrations/2026_11_29_000003_create_recovered_merchandise_lots_tables.php'))
            ? require database_path('migrations/2026_11_29_000003_create_recovered_merchandise_lots_tables.php')
            : null;
        $migration35?->down();

        $migration = require database_path('migrations/2026_11_29_000001_create_return_cases_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('return_case_audits'));
        $this->assertFalse(Schema::hasTable('return_case_item_inspections'));
        $this->assertFalse(Schema::hasTable('return_case_movements'));
        $this->assertFalse(Schema::hasTable('return_case_items'));
        $this->assertFalse(Schema::hasTable('return_cases'));
        $migration->up();
        $migration35?->up();
        $this->assertTrue(Schema::hasTable('return_cases'));
        $this->assertTrue(Schema::hasTable('return_case_item_inspections'));
    }

    public function test_paso_3_2_hardening_refund_evidence_identity_recovery_dedup_mixed_splits_resale_and_reopen(): void
    {
        $admin = $this->createUserWithRole(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, 'CuentaHarden');
        $service = app(ReturnCaseService::class);
        $econSvc = app(ReturnCaseEconomicsService::class);

        // 2.1) money_status = refunded SIN importe confirmado -> buyer_refund = null, bloquea conciliación
        $ordNoRef = $this->createSyscomOrder($account, '9200000051', 1500.00, 900.00);
        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $ordNoRef->id,
            'order_id' => $ordNoRef->order_id,
            'reconciliation_status' => 'return_pending_physical',
            'return_status' => 'refunded_pending_physical',
            'money_status' => 'refunded',
        ]);
        $caseNoRef = $service->openOrSyncFromOrder($ordNoRef, 'CL-NR1', null, $admin);
        $itemNoRef = $caseNoRef->items->first();
        $service->registerPhysicalReceipt($caseNoRef, [$itemNoRef->id => ['qty_received_physical' => 1]], $admin);
        $service->updateItemInspection($caseNoRef, $itemNoRef, ['physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE], $admin);
        $econNoRef = $econSvc->calculate($caseNoRef->fresh());
        $this->assertNull($econNoRef['ledger']['buyer_refund']);
        $this->assertSame('pending', $econNoRef['economic_status']);

        // 2.7) Impedir marcar como conciliado mientras falte evidencia
        try {
            $service->transitionStatus($caseNoRef, ReturnCase::STATUS_MERCANCIA_RECUPERABLE, $admin, 'recuperable');
            $service->transitionStatus($caseNoRef->fresh(), ReturnCase::STATUS_CONCILIADO, $admin, 'intento prematuro');
            $this->fail('Debió bloquear conciliación sin importe de reembolso confirmado.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('evidencia pendiente', $e->getMessage());
        }

        // 2.3) Aparición posterior de return_id vincula el mismo expediente sin duplicarlo
        $caseLinked = $service->openOrSyncFromOrder($ordNoRef, 'CL-NR1', 'RET-LATE-1', $admin);
        $this->assertSame($caseNoRef->id, $caseLinked->id);
        $this->assertSame('RET-LATE-1', $caseLinked->return_id);
        $this->assertSame(1, ReturnCase::query()->where('meli_order_id', $ordNoRef->id)->count());

        // Segundo return_id legítimo para el mismo claim sí crea un segundo expediente separado
        $caseSecond = $service->openOrSyncFromOrder($ordNoRef, 'CL-NR1', 'RET-LATE-2', $admin);
        $this->assertNotSame($caseNoRef->id, $caseSecond->id);
        $this->assertSame(2, ReturnCase::query()->where('meli_order_id', $ordNoRef->id)->count());

        // 2.2) Con 2 expedientes en la misma orden, los cargos de plataforma NO se duplican en cada expediente
        $econSib = $econSvc->calculate($caseLinked->fresh());
        $this->assertSame(2, $econSib['sibling_cases_count']);
        $this->assertFalse($econSib['platform_charges_allocated_to_case']);

        // 2.4) Nota de crédito y reembolso bancario con mismo recovery_group_key NO se suman dos veces
        $ordRec = $this->createSyscomOrder($account, '9200000052', 1600.00, 1000.00);
        $rawRec = $ordRec->raw;
        $rawRec['payments'] = [
            ['id' => 'PM-1', 'transaction_amount_refunded' => 1000.00],
            ['id' => 'PM-2', 'transaction_amount_refunded' => 600.00],
        ];
        $ordRec->forceFill(['raw' => $rawRec])->save();
        $caseRec = $service->openOrSyncFromOrder($ordRec, 'CL-REC', 'RT-REC', $admin);
        $itemRec = $caseRec->items->first();
        $service->registerPhysicalReceipt($caseRec, [$itemRec->id => ['qty_received_physical' => 1]], $admin);
        $service->updateSyscomRma($caseRec, ['syscom_rma_folio' => 'RMA-DEDUP', 'syscom_request_status' => 'requested'], $admin);
        $service->updateSyscomRma($caseRec, ['syscom_request_status' => 'shipped_to_provider'], $admin);
        $service->updateSyscomRma($caseRec, ['syscom_request_status' => 'approved_full'], $admin);
        $service->recordMovement($caseRec, [
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_CREDIT_NOTE,
            'amount' => 1000.00,
            'recovery_group_key' => 'SYSCOM-RMA-DEDUP',
            'settlement_status' => ReturnCaseMovement::SETTLEMENT_CREDIT_NOTE_ISSUED,
            'reference_folio' => 'NC-55',
            'reason' => 'Nota de crédito emitida',
        ], $admin);
        $service->recordMovement($caseRec, [
            'movement_type' => ReturnCaseMovement::TYPE_PROVIDER_REFUND,
            'amount' => 1000.00,
            'recovery_group_key' => 'SYSCOM-RMA-DEDUP',
            'settlement_status' => ReturnCaseMovement::SETTLEMENT_CASH_RECEIVED,
            'reference_folio' => 'TRANSF-55',
            'reason' => 'Reembolso bancario correspondiente a NC-55',
        ], $admin);

        $econRec = $econSvc->calculate($caseRec->fresh());
        $this->assertSame(1600.0, $econRec['ledger']['buyer_refund']); // Múltiples pagos sumados: 1000 + 600
        $this->assertSame(1000.0, $econRec['provider_recovery_approved']);
        $this->assertSame(1000.0, $econRec['provider_credit_note_issued']);
        $this->assertSame(1000.0, $econRec['provider_recovery_applied']); // NO $2000!
        $this->assertSame(1000.0, $econRec['provider_cash_received']);
        $this->assertSame(0.0, $econRec['definitive_loss']);

        // Conciliar y luego reabrir de forma auditada por bonificación posterior
        $conciliated = $service->transitionStatus($caseRec->fresh(), ReturnCase::STATUS_CONCILIADO, $admin, 'Conciliación completa');
        $this->assertSame(ReturnCase::STATUS_CONCILIADO, $conciliated->status);
        $reopened = $service->reopenForAdjustment($conciliated, $admin, 'Llegó bonificación posterior de ML en el mes siguiente');
        $this->assertSame(ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA, $reopened->status);
        $this->assertTrue((bool) ($reopened->meta['reopened_for_adjustments'] ?? false));

        // 2.5 y 2.6) Juego de 4 llantas ($900 c/u = $3600): 2 nuevas ($1800), 1 dañada ($300), 1 no recibida ($0)
        [$ordJ4Mix] = $this->createTireOrder($account, '9200000053', 6000.00, 900.00, 'juego4', 1);
        $caseJ4Mix = $service->openOrSyncFromOrder($ordJ4Mix, 'CL-MIX', 'RT-MIX', $admin);
        $itemJ4Mix = $caseJ4Mix->items->first();
        $service->recordItemInspectionSplits($caseJ4Mix, $itemJ4Mix, [
            ['quantity' => 2, 'physical_condition' => ReturnCaseItem::CONDITION_NUEVA_VENDIBLE, 'disposition' => 'reingreso_propuesto_venta'],
            ['quantity' => 1, 'physical_condition' => ReturnCaseItem::CONDITION_DANADA, 'unit_recoverable_value' => 300.00, 'disposition' => 'venta_descuento'],
            ['quantity' => 1, 'physical_condition' => ReturnCaseItem::CONDITION_NO_RECIBIDA, 'disposition' => 'no_recibida'],
        ], $admin, 'Inspección mixta juego4');

        $econMix = $econSvc->calculate($caseJ4Mix->fresh());
        $this->assertSame(3600.0, $econMix['affected_acquisition_cost']);
        $this->assertSame(2100.0, $econMix['recoverable_merchandise_value']); // 1800 + 300 + 0
        $this->assertSame(1500.0, $econMix['impairment_loss']); // 3600 - 2100
        $this->assertSame(1500.0, $econMix['definitive_loss']);

        // 2.6) Futura reventa de las 2 llantas nuevas usando valor en libros ($900 c/u) evita doble recuperación
        $resale = $econSvc->calculateFutureResaleImpact(carryingCostCents: 180000, resalePriceCents: 300000, resaleFeesCents: 45000);
        // Utilidad operativa de la reventa = 3000 - 1800 - 450 = 750 (NO 3000 - 0 - 450 = 2550)
        $this->assertSame(75000, $resale['resale_operating_profit_cents']);
    }
}
