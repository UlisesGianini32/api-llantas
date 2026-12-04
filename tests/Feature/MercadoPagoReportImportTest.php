<?php

namespace Tests\Feature;

use App\Contracts\Profitability\MercadoPagoReportImporterContract;
use App\Models\FinancialReconciliationLink;
use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MpReportImport;
use App\Models\MpReportImportRow;
use App\Models\ReturnCase;
use App\Models\User;
use App\Services\Profitability\MercadoPagoReportImporterService;
use App\Services\Profitability\ProfitabilityService;
use App\Services\Profitability\ReturnCaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class MercadoPagoReportImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Esta suite valida el flujo de importación MP cuando la bandera administrativa está habilitada explícitamente.
        config()->set('profitability.mp_import_enabled', true);
    }

    private function createUser(string $role = User::ROLE_ADMIN): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function createAccount(User $owner, string $meliUserId = '555000111', string $nickname = 'CuentaMP1'): MeliAccount
    {
        return MeliAccount::query()->create([
            'user_id' => $owner->id,
            'meli_user_id' => $meliUserId,
            'nickname' => $nickname,
            'access_token' => 'TOK_'.uniqid(),
            'refresh_token' => 'REF_'.uniqid(),
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);
    }

    private function createSyscomOrder(
        MeliAccount $account,
        string $orderId,
        float $grossSale,
        float $cost,
        ?string $packId = null,
        array $payments = [],
    ): MeliOrder {
        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'pack_id' => $packId,
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-'.$orderId,
            'syscom_order_raw' => ['resumen' => ['total' => $cost]],
            'raw' => [
                'id' => (int) $orderId,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => $grossSale,
                'payments' => $payments,
            ],
            'created_at' => now(),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM'.$orderId,
            'sku' => 'SYSCOM-'.$orderId,
            'title' => 'Producto '.$orderId,
            'quantity' => 1,
            'unit_price' => $grossSale,
        ]);

        return $order;
    }

    private function writeTempCsv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mp_csv_');
        file_put_contents($path, $content);

        return $path;
    }

    public function test_release_report_preview_confirm_no_double_count_billing_transfers_and_funds_states(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, '777000111', 'CuentaLiberaciones');
        $order = $this->createSyscomOrder($account, '9400000001', 2000.00, 1000.00, null, [
            ['id' => 'PAY-9401'],
        ]);

        // Evento previo autoritativo de ML Billing (comisión CV $300 + envío CXD $150 + IVA $160)
        FinancialSourceEvent::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'payment_id' => 'PAY-9401',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => 'billing:CV-9401',
            'idempotency_key' => hash('sha256', 'cv-9401'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'commission',
            'movement_type' => 'CHARGE',
            'movement_subtype' => 'CV',
            'amount_cents' => -30000,
            'raw_amount_cents' => 30000,
            'currency_id' => 'MXN',
            'currency_source' => 'api_explicit',
            'event_date' => now(),
            'accounting_period' => now()->format('Y-m'),
            'observed_at' => now(),
            'reconciliation_status' => 'reconciled',
        ]);

        MeliOrderFinancialReconciliation::query()->create([
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => $order->order_id,
            'reconciliation_status' => 'platform_reconciled',
            'return_status' => 'none',
            'commission_original_cents' => 30000,
            'commission_bonus_cents' => 0,
            'commission_net_cents' => 30000,
            'shipping_outbound_cents' => 15000,
            'shipping_bonus_cents' => 0,
            'tax_iva_original_cents' => 16000,
            'tax_iva_refunded_cents' => 0,
            'summary_meta' => ['shipping_outbound_source' => 'ml_billing_cxd_authoritative'],
        ]);

        // Reporte de Liberaciones oficial con BOM UTF-8, delimitador ';', pago conciliado por Payment ID,
        // fondo retenido (block), retiro (withdrawal), transferencia interna (transfer) y saldo inicial (non_economic)
        $csv = "\xEF\xBB\xBFDATE;SOURCE_ID;EXTERNAL_REFERENCE;RECORD_TYPE;DESCRIPTION;NET_CREDIT_AMOUNT;NET_DEBIT_AMOUNT;GROSS_AMOUNT;MP_FEE_AMOUNT;SHIPPING_FEE_AMOUNT;TAXES_AMOUNT;CURRENCY_ID;USER_ID\n"
            ."2026-11-01T00:00:00Z;; ;initial_available_balance;initial_available_balance;5000.00;0.00;0.00;0;0;0;MXN;777000111\n"
            ."2026-11-05T10:00:00Z;PAY-9401;;release;payment;1390.00;0.00;2000.00;-300.00;-150.00;-160.00;MXN;777000111\n"
            ."2026-11-06T12:00:00Z;BLK-9401;9400000001;block;reserve_for_dispute;0.00;500.00;500.00;0;0;0;MXN;777000111\n"
            ."2026-11-07T14:00:00Z;WDR-9401;;available_balance;withdrawal;0.00;1000.00;1000.00;0;0;0;MXN;777000111\n"
            ."2026-11-08T15:00:00Z;TRF-9401;;release;transfer;200.00;0.00;200.00;0;0;0;MXN;777000111\n";

        $tmp = $this->writeTempCsv($csv);
        /** @var MercadoPagoReportImporterService $importer */
        $importer = app(MercadoPagoReportImporterContract::class);

        // 1) Previsualización NO crea eventos financieros ni vínculos
        $preview = $importer->createPreviewFromFile($tmp, 'liberaciones_nov.csv', null, $account, $admin);
        $this->assertSame(MpReportImport::TYPE_RELEASE_REPORT, $preview->report_type);
        $this->assertSame('UTF-8-BOM', $preview->detected_encoding);
        $this->assertSame(';', $preview->detected_delimiter);
        $this->assertSame(MpReportImport::STATUS_PREVIEWED, $preview->status);
        $this->assertSame(1, FinancialSourceEvent::query()->count(), 'Previsualización no debe escribir eventos financieros.');
        $this->assertSame(0, FinancialReconciliationLink::query()->count());

        // 2) Confirmación explícita registra eventos y crea vínculo anti-doble-conteo con ML Billing
        $confirmed = $importer->confirmImport($preview, $admin);
        $this->assertSame(MpReportImport::STATUS_CONFIRMED, $confirmed->status);
        $this->assertSame(4, $confirmed->events_created); // release + block + withdrawal + transfer (excluye initial_available_balance)
        $this->assertSame(1, $confirmed->links_created);  // vínculo mp_billing_cash_match

        // Verificar que la orden ahora tiene evidencia de liquidación de efectivo SIN duplicar utilidad ni comisiones
        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $cons = $row['consolidated'];
        $this->assertTrue($cons['has_cash_settlement_evidence']);
        $this->assertSame(30000, $cons['ml_commission_net_cents']); // NO 60000!
        $this->assertSame(55000, $cons['operating_profit_reconciled_cents']); // 2000 - 1000 - 300 - 150 = 550
        $this->assertSame(39000, $cons['reconciled_cashflow_cents']); // 550 - 160 IVA = 390

        // 3) Reimportar exactamente el mismo archivo -> 100% duplicados, 0 eventos nuevos
        $preview2 = $importer->createPreviewFromFile($tmp, 'liberaciones_nov.csv', null, $account, $admin);
        $this->assertSame(4, $preview2->duplicate_rows);
        $confirmed2 = $importer->confirmImport($preview2, $admin);
        $this->assertSame(0, $confirmed2->events_created);

        @unlink($tmp);
    }

    public function test_settlement_report_partial_multiple_refunds_chargeback_bonuses_same_amount_date_and_reopen(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN);
        $account = $this->createAccount($admin, '888000222', 'CuentaSettlement');
        $order = $this->createSyscomOrder($account, '9400000010', 2000.00, 1000.00);
        $raw = $order->raw;
        $raw['payments'] = [['id' => 'P-10', 'transaction_amount_refunded' => 2000.00]];
        $order->forceFill(['raw' => $raw])->save();

        // Crear un ReturnCase ya CONCILIADO para comprobar reapertura auditada al llegar contracargo/bonificación posterior
        $rcSvc = app(ReturnCaseService::class);
        $case = $rcSvc->openOrSyncFromOrder($order, 'CL-MP', 'RT-MP', $admin);
        $item = $case->items->first();
        $rcSvc->registerPhysicalReceipt($case, [$item->id => ['qty_received_physical' => 1]], $admin);
        $rcSvc->updateItemInspection($case, $item, ['physical_condition' => 'nueva_vendible'], $admin);
        $rcSvc->transitionStatus($case->fresh(), ReturnCase::STATUS_MERCANCIA_RECUPERABLE, $admin, 'ok');
        $conciliated = $rcSvc->transitionStatus($case->fresh(), ReturnCase::STATUS_CONCILIADO, $admin, 'conciliado previo');
        $this->assertSame(ReturnCase::STATUS_CONCILIADO, $conciliated->status);

        // Reporte de Todas las Transacciones (Settlement):
        // - Dos reembolsos parciales legítimos con MISMO importe ($400) y MISMA fecha pero distinto SOURCE_ID
        // - Un contracargo ($200)
        // - Una bonificación posterior (CASHBACK $150)
        // - Una fila con moneda USD (rechazada) y una con USER_ID incompatible (rechazada)
        $csv = "DATE,SOURCE_ID,EXTERNAL_REFERENCE,TRANSACTION_TYPE,USER_ID,SITE,GROSS_AMOUNT,MP_FEE_AMOUNT,SETTLEMENT_NET_AMOUNT,SETTLEMENT_CURRENCY,ORDER_ID\n"
            ."2026-11-10T10:00:00Z,REF-A,9400000010,REFUND,888000222,MLM,-400.00,0,-400.00,MXN,9400000010\n"
            ."2026-11-10T10:00:00Z,REF-B,9400000010,REFUND,888000222,MLM,-400.00,0,-400.00,MXN,9400000010\n"
            ."2026-11-11T10:00:00Z,CBK-1,9400000010,CHARGEBACK,888000222,MLM,-200.00,0,-200.00,MXN,9400000010\n"
            ."2026-11-12T10:00:00Z,CSH-1,9400000010,CASHBACK,888000222,MLM,150.00,0,150.00,MXN,9400000010\n"
            ."2026-11-12T10:00:00Z,USD-1,9400000010,SETTLEMENT,888000222,MLM,100.00,0,100.00,USD,9400000010\n"
            ."2026-11-12T10:00:00Z,OTH-1,9400000010,SETTLEMENT,999999999,MLM,100.00,0,100.00,MXN,9400000010\n";

        $tmp = $this->writeTempCsv($csv);
        $importer = app(MercadoPagoReportImporterService::class);
        $preview = $importer->createPreviewFromFile($tmp, 'settlement_nov.csv', null, $account, $admin);

        $this->assertSame(MpReportImport::TYPE_SETTLEMENT_REPORT, $preview->report_type);
        $this->assertSame(4, $preview->matched_rows); // Ambos reembolsos con mismo monto/fecha preservados + chargeback + cashback
        $this->assertSame(2, $preview->rejected_rows); // USD + cuenta incompatible

        $confirmed = $importer->confirmImport($preview, $admin);
        $this->assertSame(4, $confirmed->events_created);

        // El ReturnCase previamente conciliado fue reabierto de forma auditada
        $this->assertSame(ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA, $conciliated->fresh()->status);
        $this->assertTrue((bool) ($conciliated->fresh()->meta['reopened_for_adjustments'] ?? false));

        // Reporte superpuesto (contiene REF-A repetido + nuevo REF-C) -> solo crea 1 evento nuevo
        $csvOverlap = "DATE,SOURCE_ID,EXTERNAL_REFERENCE,TRANSACTION_TYPE,USER_ID,SITE,GROSS_AMOUNT,MP_FEE_AMOUNT,SETTLEMENT_NET_AMOUNT,SETTLEMENT_CURRENCY,ORDER_ID\n"
            ."2026-11-10T10:00:00Z,REF-A,9400000010,REFUND,888000222,MLM,-400.00,0,-400.00,MXN,9400000010\n"
            ."2026-11-13T10:00:00Z,REF-C,9400000010,REFUND,888000222,MLM,-100.00,0,-100.00,MXN,9400000010\n";
        $tmp2 = $this->writeTempCsv($csvOverlap);
        $previewOverlap = $importer->createPreviewFromFile($tmp2, 'settlement_overlap.csv', null, $account, $admin);
        $this->assertSame(1, $previewOverlap->duplicate_rows);
        $this->assertSame(1, $previewOverlap->matched_rows);
        $confirmedOverlap = $importer->confirmImport($previewOverlap, $admin);
        $this->assertSame(1, $confirmedOverlap->events_created);

        @unlink($tmp);
        @unlink($tmp2);
    }

    public function test_ambiguous_rows_unknown_headers_limits_decimal_cents_concurrency_permissions_and_migration(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN);
        $warehouse = $this->createUser(User::ROLE_WAREHOUSE);
        $acc1 = $this->createAccount($admin, '111222333', 'CuentaAmb1');
        $acc2 = $this->createAccount($warehouse, '444555666', 'CuentaAmb2');

        // 2 órdenes compartiendo PACK_ID -> conciliación por PACK_ID sin ORDER_ID debe quedar AMBIGUA
        $this->createSyscomOrder($acc1, '9400000021', 500.00, 300.00, 'PACK-AMBIG-1');
        $this->createSyscomOrder($acc1, '9400000022', 500.00, 300.00, 'PACK-AMBIG-1');

        $importer = app(MercadoPagoReportImporterService::class);

        // 1) Conversión exacta decimal -> centavos enteros
        $this->assertSame(1999, $importer->parseDecimalToCents('19.99'));
        $this->assertSame(123456, $importer->parseDecimalToCents('1,234.56'));
        $this->assertSame(-1, $importer->parseDecimalToCents('-0.01'));
        $this->assertSame(10050, $importer->parseDecimalToCents('100,50'));

        // 2) Encabezados desconocidos -> unsupported
        $tmpUnknown = $this->writeTempCsv("COL_INVENTADA_1,COL_INVENTADA_2\nfoo,bar\n");
        $impUnknown = $importer->createPreviewFromFile($tmpUnknown, 'desconocido.csv', null, $acc1, $admin);
        $this->assertSame(MpReportImport::TYPE_UNSUPPORTED, $impUnknown->report_type);
        $this->assertSame(MpReportImport::STATUS_FAILED, $impUnknown->status);
        @unlink($tmpUnknown);

        // 3) Filas ambiguas (PACK_ID múltiple + fila sin SOURCE_ID)
        $csvAmb = "DATE,SOURCE_ID,EXTERNAL_REFERENCE,RECORD_TYPE,DESCRIPTION,NET_CREDIT_AMOUNT,NET_DEBIT_AMOUNT,GROSS_AMOUNT,CURRENCY_ID\n"
            ."2026-11-15T10:00:00Z,SRC-PACK,PACK-AMBIG-1,release,payment,1000.00,0,1000.00,MXN\n"
            ."2026-11-15T10:00:00Z,,9400000021,release,payment,500.00,0,500.00,MXN\n";
        $tmpAmb = $this->writeTempCsv($csvAmb);
        $impAmb = $importer->createPreviewFromFile($tmpAmb, 'ambiguos.csv', null, $acc1, $admin);
        $this->assertSame(2, $impAmb->ambiguous_rows);
        $this->assertSame(0, $impAmb->matched_rows);

        // 4) Límite de filas y tamaño
        try {
            $importer->createPreviewFromFile($tmpAmb, 'ambiguos.csv', null, $acc1, $admin, maxFileBytes: 50);
            $this->fail('Debió rechazar archivo que supera maxFileBytes.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('límite máximo', $e->getMessage());
        }
        try {
            $importer->createPreviewFromFile($tmpAmb, 'ambiguos.csv', null, $acc1, $admin, maxRows: 1);
            $this->fail('Debió rechazar archivo que supera maxRows.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('límite máximo', $e->getMessage());
        }

        // 5) Control de concurrencia al confirmar
        $lock = Cache::lock("mp-report-import:confirm:{$impAmb->id}", 60);
        $this->assertTrue($lock->get());
        try {
            $importer->confirmImport($impAmb, $admin, true);
            $this->fail('Debió bloquear confirmación concurrente.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('en proceso', $e->getMessage());
        } finally {
            $lock->release();
        }
        @unlink($tmpAmb);

        // 5b) Riesgos PASO 3.4: METADATA partial refund_id con mismo SOURCE_ID, cross-report dedup, IS_RELEASED=FALSE,
        // confirmación obligatoria si no hay USER_ID, y rechazo de reembolso sin bruto
        $orderH = $this->createSyscomOrder($acc1, '9400000090', 2000.00, 1000.00);
        $csvNoAccount = "DATE,SOURCE_ID,EXTERNAL_REFERENCE,TRANSACTION_TYPE,TRANSACTION_AMOUNT,SETTLEMENT_NET_AMOUNT,SETTLEMENT_CURRENCY,IS_RELEASED,MONEY_RELEASE_DATE,METADATA,ORDER_ID\n"
            ."2026-11-16T10:00:00Z,PAY-M90,9400000090,SETTLEMENT,2000.00,1550.00,MXN,FALSE,2026-11-25T10:00:00Z,{},9400000090\n"
            ."2026-11-17T10:00:00Z,PAY-M90,9400000090,REFUND,-300.00,-300.00,MXN,TRUE,2026-11-17T10:00:00Z,\"{\"\"refund_id\"\":\"\"RF-1\"\",\"\"buyer_email\"\":\"\"pii@secret.test\"\"}\",9400000090\n"
            ."2026-11-17T10:00:00Z,PAY-M90,9400000090,REFUND,-300.00,-300.00,MXN,TRUE,2026-11-17T10:00:00Z,\"{\"\"refund_id\"\":\"\"RF-2\"\"}\",9400000090\n"
            ."2026-11-18T10:00:00Z,PAY-M90,9400000090,REFUND,,-100.00,MXN,TRUE,,{},9400000090\n";
        $tmpH = $this->writeTempCsv($csvNoAccount);
        $impH = $importer->createPreviewFromFile($tmpH, 'harden_mp.csv', null, $acc1, $admin);
        $this->assertTrue((bool) ($impH->summary_meta['requires_account_confirmation'] ?? false));
        $this->assertSame(3, $impH->matched_rows); // 1 settlement (IS_RELEASED=FALSE -> funds_retained) + 2 partial refunds distintos por METADATA.refund_id
        $this->assertSame(1, $impH->rejected_rows); // reembolso sin TRANSACTION_AMOUNT/GROSS_AMOUNT rechazado

        // Confirmar sin accountOwnershipConfirmed debe fallar
        try {
            $importer->confirmImport($impH, $admin, false);
            $this->fail('Debió exigir confirmación explícita cuando el CSV no trae USER_ID.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('confirmación explícita', $e->getMessage());
        }

        // Confirmar con accountOwnershipConfirmed=true -> crea 3 eventos y NO guarda PII (buyer_email)
        $confH = $importer->confirmImport($impH, $admin, true);
        $this->assertSame(3, $confH->events_created);
        $rfEvent = FinancialSourceEvent::query()->where('meli_order_id', $orderH->id)->where('event_category', 'buyer_refund')->firstOrFail();
        $this->assertArrayNotHasKey('buyer_email', $rfEvent->payload ?? []);

        // Cross-report dedup: importar el mismo reembolso RF-1 desde mp_release_report -> detectado como duplicado!
        $csvRelDup = "DATE,SOURCE_ID,EXTERNAL_REFERENCE,RECORD_TYPE,DESCRIPTION,NET_CREDIT_AMOUNT,NET_DEBIT_AMOUNT,GROSS_AMOUNT,CURRENCY_ID,USER_ID,METADATA,ORDER_ID\n"
            ."2026-11-18T12:00:00Z,PAY-M90,9400000090,release,refund,0,300.00,-300.00,MXN,111222333,\"{\"\"refund_id\"\":\"\"RF-1\"\"}\",9400000090\n";
        $tmpRelDup = $this->writeTempCsv($csvRelDup);
        $impRelDup = $importer->createPreviewFromFile($tmpRelDup, 'rel_dup.csv', null, $acc1, $admin);
        $this->assertSame(1, $impRelDup->duplicate_rows);
        @unlink($tmpH);
        @unlink($tmpRelDup);

        // 6) Permisos HTTP y validación de archivo + GET estrictamente solo lectura
        Storage::fake('local');
        $fakeCsv = UploadedFile::fake()->createWithContent('ok.csv', "DATE,SOURCE_ID,EXTERNAL_REFERENCE,RECORD_TYPE,DESCRIPTION,NET_CREDIT_AMOUNT,NET_DEBIT_AMOUNT,GROSS_AMOUNT,CURRENCY_ID\n2026-11-15T10:00:00Z,S-HTTP,9400000021,release,payment,500.00,0,500.00,MXN\n");

        // Usuario sin rol autorizado -> 403
        $this->actingAs($warehouse);
        $this->post('/rentabilidad-comisiones/mercado-pago/preview', [
            'meli_account_id' => $acc1->id,
            'report_file' => $fakeCsv,
        ])->assertStatus(403);

        // Admin sube archivo inválido (.php) -> error de validación
        $this->actingAs($admin);
        $badFile = UploadedFile::fake()->create('exploit.php', 10, 'application/x-php');
        $this->post('/rentabilidad-comisiones/mercado-pago/preview', [
            'meli_account_id' => $acc1->id,
            'report_file' => $badFile,
        ])->assertSessionHasErrors('report_file');

        // GET /rentabilidad-comisiones con mp_import_id -> 0 HTTP, 0 escrituras
        Http::fake(fn () => $this->fail('GET no debe ejecutar HTTP externo.'));
        $writes = 0;
        DB::listen(function ($q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) {
                $writes++;
            }
        });
        $this->get('/rentabilidad-comisiones?tab=mercado_pago&mp_import_id='.$impAmb->id)->assertStatus(200);
        $this->assertSame(0, $writes);

        // 7) Reversibilidad de migración PASO 3.4
        $migration = require database_path('migrations/2026_11_29_000002_create_mp_report_imports_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('mp_report_import_rows'));
        $this->assertFalse(Schema::hasTable('mp_report_imports'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('mp_report_imports'));
        $this->assertTrue(Schema::hasTable('mp_report_import_rows'));
    }
}
