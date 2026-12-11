<?php

namespace Tests\Feature;

use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MonthlyClose;
use App\Models\User;
use App\Services\Profitability\MeliBillingNormalizer;
use App\Services\Profitability\MeliFinancialEventSyncService;
use App\Services\Profitability\MeliOrderReconciliationCalculator;
use App\Services\Profitability\ProfitabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfitabilityRealTaxNormalizationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = User::ROLE_ADMIN): User
    {
        $u = User::factory()->create();
        $u->role = $role;
        $u->save();

        return $u;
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
     * Prueba 1, 3, 4, 7, 8, 9:
     * - Estructura real de Billing ML: details[].charge_info (CV/CXD) + payment_info[].tax_details[] con mov_financial_entity/mov_detail.
     * - IVA e ISR distintos para el mismo pago (sin colisión).
     * - Retenciones originales + devoluciones parciales/totales con preservación de raw_tax_evidence sin PII.
     * - Fechas fiscales de devolución desconocidas permanecen NULL (no atribuidas al mes de observación).
     * - Pagos rechazados ignorados (sin duplicación).
     * - Comisión real sustituye la hipótesis 15% y se refleja en dashboard y CSV.
     * - Repetición de sincronización sin duplicados (idempotencia).
     */
    public function test_real_ml_billing_nested_charges_and_iva_isr_taxes_idempotency_dates_and_csv(): void
    {
        $admin = $this->createUser();
        $acc = $this->createAccount($admin, '855200001', 'CuentaFiscal1');

        $order = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9855200001',
            'status' => 'paid',
            'shipping_id' => '485520001',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-552-1',
            'syscom_order_raw' => ['resumen' => ['moneda' => 'MXN'], 'totales' => ['total' => 982.29]],
            'raw' => [
                'id' => 9855200001,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => 1560.57,
                'date_created' => '2026-11-09T18:46:12+00:00',
            ],
            'created_at' => Carbon::parse('2026-11-09 18:46:12'),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM9855201',
            'sku' => 'SYSCOM-5521',
            'title' => 'Equipo Fiscal Real',
            'quantity' => 1,
            'unit_price' => 1560.57,
        ]);

        // Payload real de Billing ML: details[].charge_info anidado + mov_financial_entity / mov_detail reales
        // + pago rechazado que debe ignorarse + campo PII que NO debe conservarse
        $billingPayload = [
            'results' => [
                [
                    'order_id' => '9855200001',
                    'details' => [
                        [
                            'charge_info' => [
                                'detail_id' => '755520001',
                                'detail_type' => 'CHARGE',
                                'detail_sub_type' => 'CV',
                                'detail_amount' => 179.47,
                                'creation_date_time' => '2026-11-09T12:46:40',
                                'currency_id' => 'MXN',
                            ],
                            'discount_info' => ['discount_amount' => 0],
                            'shipping_info' => ['shipping_id' => '485520001'],
                        ],
                        [
                            'charge_info' => [
                                'detail_id' => '755520002',
                                'detail_type' => 'CHARGE',
                                'detail_sub_type' => 'CXD',
                                'detail_amount' => 95.00,
                                'creation_date_time' => '2026-11-09T12:46:38',
                                'currency_id' => 'MXN',
                            ],
                            'discount_info' => ['discount_amount' => 95.00],
                            'shipping_info' => ['shipping_id' => '485520001'],
                        ],
                    ],
                    'payment_info' => [
                        [
                            'payment_id' => '187629133999',
                            'status' => 'rejected',
                            'date_approved' => null,
                            'tax_details' => [
                                [
                                    'tax_id' => null,
                                    'mov_detail' => 'tax_withholding',
                                    'mov_financial_entity' => 'iva',
                                    'original_amount' => 107.63,
                                    'refunded_amount' => 0,
                                ],
                            ],
                        ],
                        [
                            'payment_id' => '187629133117',
                            'status' => 'approved',
                            'date_approved' => '2026-11-09T18:46:15',
                            'tax_details' => [
                                [
                                    'tax_id' => null,
                                    'mov_detail' => 'tax_withholding',
                                    'mov_financial_entity' => 'iva',
                                    'tax_status' => 'applied',
                                    'original_amount' => 107.63,
                                    'refunded_amount' => 50.00, // Devolución parcial sin fecha explícita
                                    'payer_email' => 'secret@pii.example', // NO debe guardarse
                                ],
                                [
                                    'tax_id' => null,
                                    'mov_detail' => 'tax_withholding',
                                    'mov_financial_entity' => 'isr',
                                    'tax_status' => 'applied',
                                    'original_amount' => 33.63,
                                    'refunded_amount' => 0,
                                    'access_token' => 'SECRET_TOKEN', // NO debe guardarse
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response($billingPayload, 200),
            'https://api.mercadolibre.com/shipments/485520001/costs*' => Http::response(['senders' => [['cost' => 95.00]]], 200),
        ]);

        /** @var MeliFinancialEventSyncService $sync */
        $sync = app(MeliFinancialEventSyncService::class);
        $sync->sync(['account' => $acc->id, 'order_id' => '9855200001', 'delay_ms' => 0, 'dry_run' => false]);

        // 1. Verificar eventos creados: CV, CXD, IVA orig, IVA refund parcial, ISR orig, shipment_costs = 6
        $billingEvents = FinancialSourceEvent::query()
            ->where('meli_order_id', $order->id)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->get();

        $this->assertSame(5, $billingEvents->count()); // CV, CXD, IVA orig, IVA refund, ISR orig
        $this->assertSame(0, $billingEvents->where('event_category', 'unclassified')->count());

        // 2. Evidencia fiscal sanitizada preservada sin PII ni credenciales
        $ivaOrig = $billingEvents->firstWhere(fn ($e) => $e->event_category === 'tax_iva' && $e->movement_type === 'TAX_WITHHOLDING');
        $isrOrig = $billingEvents->firstWhere(fn ($e) => $e->event_category === 'tax_isr' && $e->movement_type === 'TAX_WITHHOLDING');
        $ivaRefund = $billingEvents->firstWhere(fn ($e) => $e->event_category === 'tax_iva' && $e->movement_type === 'TAX_REFUND');

        $this->assertNotNull($ivaOrig);
        $this->assertNotNull($isrOrig);
        $this->assertNotNull($ivaRefund);
        $this->assertSame(-10763, $ivaOrig->amount_cents);
        $this->assertSame(-3363, $isrOrig->amount_cents);
        $this->assertSame(5000, $ivaRefund->amount_cents);
        $this->assertSame('iva', $ivaOrig->payload['raw_tax_evidence']['mov_financial_entity'] ?? null);
        $this->assertSame('isr', $isrOrig->payload['raw_tax_evidence']['mov_financial_entity'] ?? null);
        $this->assertArrayNotHasKey('payer_email', $ivaOrig->payload['raw_tax_evidence'] ?? []);
        $this->assertArrayNotHasKey('access_token', $isrOrig->payload['raw_tax_evidence'] ?? []);

        // 3. Fecha de devolución fiscal desconocida NO se atribuye al mes actual de observación
        $this->assertNull($ivaRefund->event_date);
        $this->assertNull($ivaRefund->accounting_period);
        $this->assertNotNull($ivaRefund->observed_at);
        $this->assertFalse((bool) ($ivaRefund->payload['event_date_confirmed'] ?? true));

        // 4. Reconciliación consolidada exacta
        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame(17947, $rec->commission_net_cents);
        $this->assertSame(9500, $rec->shipping_outbound_cents);
        $this->assertSame(10763, $rec->tax_iva_original_cents);
        $this->assertSame(5000, $rec->tax_iva_refunded_cents);
        $this->assertSame(3363, $rec->tax_isr_original_cents);
        $this->assertSame(0, $rec->tax_isr_refunded_cents);
        $this->assertSame(0, $rec->unclassified_events_count);

        // 5. Repetición de sincronización -> 0 duplicados
        $countBefore = FinancialSourceEvent::query()->where('meli_order_id', $order->id)->count();
        $sync->sync(['account' => $acc->id, 'order_id' => '9855200001', 'delay_ms' => 0, 'dry_run' => false]);
        $this->assertSame($countBefore, FinancialSourceEvent::query()->where('meli_order_id', $order->id)->count());

        // 6. Dashboard y CSV usan comisión real (sustituyendo hipótesis 15%) y retenciones reales
        $row = app(ProfitabilityService::class)->calculateOrderProfitability($order->fresh(['items', 'claims']));
        $this->assertSame(179.47, $row['meli_fee']);
        $this->assertSame('ml_billing', $row['meli_fee_source']);
        $this->assertFalse($row['meli_fee_is_hypothesis']);
        $this->assertSame('real', $row['tax_status']);
        $this->assertSame(57.63, $row['iva_fee']); // 107.63 - 50.00
        $this->assertSame(33.63, $row['isr_fee']);
        $this->assertSame(91.26, $row['taxes_fee']);

        $csvResp = $this->actingAs($admin)->get('/rentabilidad-comisiones/export?period=custom&from=2026-11-01&to=2026-11-30');
        $csvResp->assertOk();
        $csv = $csvResp->streamedContent();
        $this->assertStringContainsString('Billing ML', $csv);
        $this->assertStringContainsString('179.47', $csv);
        $this->assertStringContainsString('91.26', $csv);
    }

    /**
     * Prueba 2: Impuestos desconocidos sin tax_id NO colisionan silenciosamente bajo other:default.
     */
    public function test_unknown_taxes_do_not_silently_collide_under_other_default(): void
    {
        $admin = $this->createUser();
        $acc = $this->createAccount($admin, '855200002', 'CuentaFiscal2');
        $order = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9855200002',
            'status' => 'paid',
            'raw' => ['id' => 9855200002, 'currency_id' => 'MXN', 'total_amount' => 1000.00],
            'created_at' => now(),
        ]);

        $normalizer = app(MeliBillingNormalizer::class);
        $events = $normalizer->normalizeOrderDetails($acc, $order, [
            'results' => [
                [
                    'order_id' => '9855200002',
                    'payment_info' => [
                        [
                            'payment_id' => '190000001',
                            'status' => 'approved',
                            'date_approved' => '2026-11-10T10:00:00',
                            'tax_details' => [
                                [
                                    'tax_id' => null,
                                    'mov_detail' => 'municipal_fee',
                                    'mov_financial_entity' => 'local_a',
                                    'original_amount' => 25.00,
                                    'refunded_amount' => 0,
                                ],
                                [
                                    'tax_id' => null,
                                    'mov_detail' => 'state_surcharge',
                                    'mov_financial_entity' => 'local_b',
                                    'original_amount' => 15.00,
                                    'refunded_amount' => 0,
                                ],
                                [
                                    'tax_id' => null,
                                    'original_amount' => 10.00,
                                    'refunded_amount' => 0,
                                ],
                                [
                                    'tax_id' => null,
                                    'original_amount' => 12.00,
                                    'refunded_amount' => 0,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ], now());

        $this->assertCount(4, $events);
        $externalIds = array_column($events, 'external_event_id');
        $idemKeys = array_column($events, 'idempotency_key');
        $this->assertCount(4, array_unique($externalIds));
        $this->assertCount(4, array_unique($idemKeys));
    }

    /**
     * Prueba 5: Reparación histórica idempotente y auditable con --dry-run y ejecución real
     * sin borrar eventos existentes ni duplicar retenciones.
     */
    public function test_repair_command_reclassifies_or_supersedes_other_events_idempotently_with_dry_run(): void
    {
        $admin = $this->createUser();
        $acc = $this->createAccount($admin, '855200003', 'CuentaRepair');
        $order = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9855200003',
            'status' => 'paid',
            'raw' => ['id' => 9855200003, 'currency_id' => 'MXN', 'total_amount' => 1560.57],
            'created_at' => Carbon::parse('2026-11-09 18:00:00'),
        ]);

        // Caso A: Evento histórico OTHER con tax_id explícito, ya re-sincronizado con tax_iva limpio del mismo tax_id
        $legacyOther = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $order->id,
            'order_id' => '9855200003',
            'payment_id' => '187629133117',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855200003:187629133117:other:default:orig",
            'idempotency_key' => hash('sha256', 'legacy-other-orig'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'OTHER',
            'amount_cents' => -10763,
            'raw_amount_cents' => 10763,
            'currency_id' => 'MXN',
            'reconciliation_status' => 'unclassified',
            'payload' => ['concept' => 'other', 'tax_id' => 'TAX-IVA-9855200003', 'entity' => 'default', 'original_amount' => 107.63],
        ]);

        FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $order->id,
            'order_id' => '9855200003',
            'payment_id' => '187629133117',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855200003:187629133117:id:TAX-IVA-9855200003:orig",
            'idempotency_key' => hash('sha256', 'clean-iva-orig'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'tax_iva',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'IVA',
            'amount_cents' => -10763,
            'raw_amount_cents' => 10763,
            'currency_id' => 'MXN',
            'reconciliation_status' => 'reconciled',
            'payload' => ['concept' => 'iva', 'tax_id' => 'TAX-IVA-9855200003', 'raw_tax_evidence' => ['mov_financial_entity' => 'iva']],
        ]);

        // Caso B: Evento OTHER con evidencia fiscal real ISR preservada -> reclasificación directa
        $repairableIsr = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $order->id,
            'order_id' => '9855200003',
            'payment_id' => '187629133117',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855200003:187629133117:other:isr_old:orig",
            'idempotency_key' => hash('sha256', 'legacy-isr-evid'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'OTHER',
            'amount_cents' => -3363,
            'raw_amount_cents' => 3363,
            'currency_id' => 'MXN',
            'reconciliation_status' => 'unclassified',
            'payload' => ['concept' => 'other', 'raw_tax_evidence' => ['mov_financial_entity' => 'isr']],
        ]);

        // 1. Por defecto PROFITABILITY_TAX_REPAIR_ENABLED=false: dry-run permitido, ejecución real bloqueada
        $this->assertFalse((bool) config('profitability.tax_repair_enabled'));
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855200003',
        ]));

        // Dry-run: 0 escrituras aun con la bandera en false
        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855200003',
            '--dry-run' => true,
        ]));
        $dryOut = json_decode(Artisan::output(), true);
        $this->assertTrue($dryOut['dry_run']);
        $this->assertSame(2, $dryOut['scanned']);
        $this->assertSame(1, $dryOut['superseded_duplicates']);
        $this->assertSame(1, $dryOut['reclassified']);
        $this->assertSame('unclassified', $legacyOther->fresh()->reconciliation_status);
        $this->assertSame('unclassified', $repairableIsr->fresh()->event_category);

        // 2. Habilitar bandera explícitamente para ejecución real: no borra filas, superseder duplicado por tax_id y reclasifica ISR
        config()->set('profitability.tax_repair_enabled', true);
        $totalBefore = FinancialSourceEvent::query()->count();
        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855200003',
        ]));
        $realOut = json_decode(Artisan::output(), true);
        $this->assertFalse($realOut['dry_run']);
        $this->assertSame(1, $realOut['superseded_duplicates']);
        $this->assertSame(1, $realOut['reclassified']);
        $this->assertSame(1, $realOut['orders_recalculated']);
        $this->assertSame($totalBefore, FinancialSourceEvent::query()->count()); // Jamás borra eventos

        $this->assertSame('superseded_by_repair', $legacyOther->fresh()->reconciliation_status);
        $this->assertSame('tax_isr', $repairableIsr->fresh()->event_category);
        $this->assertSame('reconciled', $repairableIsr->fresh()->reconciliation_status);

        // Verificar reconciliación sin doble conteo de IVA y con ISR reclasificado
        $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $order->id)->firstOrFail();
        $this->assertSame(10763, $rec->tax_iva_original_cents);
        $this->assertSame(3363, $rec->tax_isr_original_cents);
        $this->assertSame(0, $rec->unclassified_events_count);

        // 3. Idempotencia: segunda corrida procesa 0 eventos
        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855200003',
        ]));
        $secondOut = json_decode(Artisan::output(), true);
        $this->assertSame(0, $secondOut['scanned']);
    }

    /**
     * Prueba 6 & 10: Billing vacío permanece pendiente (nunca cero) y aislamiento estricto entre cuentas ML.
     */
    public function test_empty_billing_stays_pending_and_two_ml_accounts_remain_strictly_isolated(): void
    {
        $admin = $this->createUser();
        $acc1 = $this->createAccount($admin, '855200011', 'CuentaA');
        $acc2 = $this->createAccount($admin, '855200012', 'CuentaB');

        // Orden en cuenta 1 con Billing vacío -> retenciones unknown (null, NUNCA 0) y ledger pending
        $ordEmpty = MeliOrder::query()->create([
            'meli_account_id' => $acc1->id,
            'order_id' => '9855200010',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'syscom_order_folio' => 'SYS-552-EMPTY',
            'syscom_order_raw' => ['resumen' => ['moneda' => 'MXN'], 'totales' => ['total' => 3280.14]],
            'raw' => ['id' => 9855200010, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 4338.21],
            'created_at' => now(),
        ]);
        MeliOrderItem::query()->create([
            'meli_order_id' => $ordEmpty->id,
            'item_id' => 'MLM9855210',
            'sku' => 'SYSCOM-55210',
            'title' => 'Pedido Billing Vacio',
            'quantity' => 1,
            'unit_price' => 4338.21,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response(['results' => []], 200),
        ]);

        app(MeliFinancialEventSyncService::class)->sync(['account' => $acc1->id, 'order_id' => '9855200010', 'delay_ms' => 0, 'dry_run' => false]);
        $rowEmpty = app(ProfitabilityService::class)->calculateOrderProfitability($ordEmpty->fresh(['items', 'claims']));
        $this->assertNull($rowEmpty['taxes_fee']);
        $this->assertNull($rowEmpty['iva_fee']);
        $this->assertNull($rowEmpty['isr_fee']);
        $this->assertSame('unknown', $rowEmpty['tax_status']);
        $this->assertSame('pending', $rowEmpty['reconciliation_status']);
        $this->assertTrue($rowEmpty['meli_fee_is_hypothesis']);

        // Aislamiento entre cuenta 1 y cuenta 2: eventos de cuenta 2 no contaminan cuenta 1
        $ordAcc2 = MeliOrder::query()->create([
            'meli_account_id' => $acc2->id,
            'order_id' => '9855200020',
            'status' => 'paid',
            'shipping_status' => 'delivered',
            'raw' => ['id' => 9855200020, 'status' => 'paid', 'currency_id' => 'MXN', 'total_amount' => 2000.00],
            'created_at' => now(),
        ]);
        $norm = app(MeliBillingNormalizer::class);
        $ev1 = $norm->normalizeOrderDetails($acc1, $ordEmpty, [
            'results' => [[
                'order_id' => '9855200010',
                'payment_info' => [[
                    'payment_id' => '5550001',
                    'status' => 'approved',
                    'tax_details' => [['mov_financial_entity' => 'iva', 'original_amount' => 100.00, 'refunded_amount' => 0]],
                ]],
            ]],
        ], now());
        $ev2 = $norm->normalizeOrderDetails($acc2, $ordAcc2, [
            'results' => [[
                'order_id' => '9855200020',
                'payment_info' => [[
                    'payment_id' => '5550001',
                    'status' => 'approved',
                    'tax_details' => [['mov_financial_entity' => 'iva', 'original_amount' => 200.00, 'refunded_amount' => 0]],
                ]],
            ]],
        ], now());

        $this->assertNotSame($ev1[0]['idempotency_key'], $ev2[0]['idempotency_key']);
        $this->assertSame($acc1->id, $ev1[0]['meli_account_id']);
        $this->assertSame($acc2->id, $ev2[0]['meli_account_id']);
    }

    /**
     * PASO 5.5.6 Sección C:
     * - Ciclo completo: sincronizar -> reparar -> resincronizar -> reparar (identidad canónica, 0 duplicados).
     * - Rechaza --account-id o --order-id inválidos sin ampliar alcance.
     * - Respeta exclusión compartida (Cache::lock) con sincronización financiera.
     * - Protege periodos con MonthlyClose aprobado/liquidado.
     * - No sustituye eventos ambiguos exclusivamente por coincidencia de importe.
     */
    public function test_repair_command_hardening_canonical_resync_scope_locks_and_approved_period_guard(): void
    {
        config()->set('profitability.tax_repair_enabled', true);

        $admin = $this->createUser();
        $acc = $this->createAccount($admin, '855600001', 'CuentaRepairC');

        $order = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9855600001',
            'status' => 'paid',
            'raw' => ['id' => 9855600001, 'currency_id' => 'MXN', 'total_amount' => 1000.00, 'date_created' => '2026-11-10T10:00:00+00:00'],
            'created_at' => Carbon::parse('2026-11-10 10:00:00'),
        ]);

        // Evento legado TAX_WITHHOLDING + TAX_REFUND clasificados como OTHER pero con evidencia real de ISR
        $legacyIsr = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $order->id,
            'order_id' => '9855600001',
            'payment_id' => '7770001',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855600001:7770001:other:default:orig",
            'idempotency_key' => hash('sha256', 'legacy-other-isr-9855600001'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'OTHER',
            'amount_cents' => -1345,
            'raw_amount_cents' => 1345,
            'currency_id' => 'MXN',
            'currency_source' => 'billing_payload',
            'event_date' => Carbon::parse('2026-11-10 10:01:00'),
            'accounting_period' => '2026-11',
            'observed_at' => now(),
            'reconciliation_status' => 'unclassified',
            'revision_number' => 1,
            'payload' => ['raw_tax_evidence' => ['mov_financial_entity' => 'isr', 'mov_detail' => 'tax_withholding']],
        ]);
        $legacyIsrRefund = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $order->id,
            'order_id' => '9855600001',
            'payment_id' => '7770001',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855600001:7770001:other:default:refund:cum:500",
            'idempotency_key' => hash('sha256', 'legacy-other-isr-refund-9855600001'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_REFUND',
            'movement_subtype' => 'OTHER',
            'amount_cents' => 500,
            'raw_amount_cents' => 500,
            'currency_id' => 'MXN',
            'currency_source' => 'billing_payload',
            'event_date' => null,
            'accounting_period' => null,
            'observed_at' => now(),
            'reconciliation_status' => 'unclassified',
            'revision_number' => 1,
            'payload' => [
                'cumulative_refunded_cents' => 500,
                'raw_tax_evidence' => ['mov_financial_entity' => 'isr', 'mov_detail' => 'tax_withholding'],
            ],
        ]);

        // 1) Exigir --account-id y --order-id obligatorios y rechazar pedidos inexistentes
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes'));
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes', ['--account-id' => (string) $acc->id]));
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes', ['--order-id' => '9855600001']));
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes', ['--account-id' => 'abc', '--order-id' => '9855600001']));
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes', ['--account-id' => '999999', '--order-id' => '9855600001']));
        $this->assertNotSame(0, Artisan::call('profitability:repair-misclassified-taxes', ['--account-id' => (string) $acc->id, '--order-id' => '999999999999']));
        $this->assertSame('unclassified', $legacyIsr->fresh()->event_category);

        // 2) Exclusión compartida con MeliFinancialEventSyncService
        $heldLock = Cache::lock("profitability:sync-financial-events:account:{$acc->id}", 60);
        $this->assertTrue($heldLock->get());
        try {
            $exitLocked = Artisan::call('profitability:repair-misclassified-taxes', [
                '--account-id' => (string) $acc->id,
                '--order-id' => '9855600001',
            ]);
            $this->assertNotSame(0, $exitLocked);
            $this->assertSame('unclassified', $legacyIsr->fresh()->event_category);
        } finally {
            $heldLock->release();
        }

        // 3) Reparar -> reclasifica withholding (:orig) y refund (:refund:cum:500) con identidad canónica unificada
        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855600001',
        ]));

        $repaired = $legacyIsr->fresh();
        $repairedRefund = $legacyIsrRefund->fresh();
        $this->assertSame('tax_isr', $repaired->event_category);
        $this->assertSame('reconciled', $repaired->reconciliation_status);
        $this->assertSame("tax:{$acc->id}:9855600001:7770001:isr:isr:orig", $repaired->external_event_id);
        $this->assertSame('tax_isr', $repairedRefund->event_category);
        $this->assertSame('reconciled', $repairedRefund->reconciliation_status);
        $this->assertSame("tax:{$acc->id}:9855600001:7770001:isr:isr:refund:cum:500", $repairedRefund->external_event_id);

        // 4) Resincronizar contra Billing real (withholding + refund) -> 0 eventos duplicados
        Http::fake([
            'https://api.mercadolibre.com/billing/integration/group/ML/order/details*' => Http::response([
                'results' => [[
                    'order_id' => '9855600001',
                    'details' => [],
                    'payment_info' => [[
                        'payment_id' => '7770001',
                        'status' => 'approved',
                        'date_approved' => '2026-11-10T10:01:00',
                        'tax_details' => [[
                            'tax_id' => null,
                            'mov_detail' => 'tax_withholding',
                            'mov_financial_entity' => 'isr',
                            'original_amount' => 13.45,
                            'refunded_amount' => 5.00,
                        ]],
                    ]],
                ]],
            ], 200),
        ]);

        $resyncStats = app(MeliFinancialEventSyncService::class)->sync([
            'account' => $acc->id,
            'order_id' => '9855600001',
            'max' => 5,
            'delay_ms' => 0,
        ]);
        $this->assertSame(0, $resyncStats['events_created']);
        $this->assertSame(1, $resyncStats['events_skipped_idempotent']);

        // 5) Segundo reparar -> 0 cambios (completamente idempotente)
        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855600001',
        ]));
        $secondStats = json_decode(Artisan::output(), true);
        $this->assertSame(0, $secondStats['scanned']);
        $this->assertSame(2, FinancialSourceEvent::query()->where('meli_order_id', $order->id)->count());

        // 6) Protección de periodo aprobado (MonthlyClose aprobado no debe modificarse)
        $approvedOrder = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9855600002',
            'status' => 'paid',
            'raw' => ['id' => 9855600002, 'currency_id' => 'MXN', 'total_amount' => 500.00, 'date_created' => '2026-10-15T10:00:00+00:00'],
            'created_at' => Carbon::parse('2026-10-15 10:00:00'),
        ]);
        $approvedEvent = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $approvedOrder->id,
            'order_id' => '9855600002',
            'payment_id' => '7770002',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855600002:7770002:other:default:orig",
            'idempotency_key' => hash('sha256', 'approved-period-event'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'OTHER',
            'amount_cents' => -500,
            'raw_amount_cents' => 500,
            'currency_id' => 'MXN',
            'event_date' => Carbon::parse('2026-10-15 10:01:00'),
            'accounting_period' => '2026-10',
            'observed_at' => now(),
            'reconciliation_status' => 'unclassified',
            'revision_number' => 1,
            'payload' => ['raw_tax_evidence' => ['mov_financial_entity' => 'iva']],
        ]);
        MonthlyClose::query()->create([
            'close_key' => '2026-10:acc:'.$acc->id.':all',
            'period_ym' => '2026-10',
            'accounting_timezone' => 'America/Hermosillo',
            'meli_account_id' => $acc->id,
            'channel' => 'all',
            'status' => MonthlyClose::STATUS_APROBADO,
            'currency_id' => 'MXN',
            'generated_by_user_id' => $admin->id,
            'generated_at' => now(),
            'approved_by_user_id' => $admin->id,
            'approved_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855600002',
        ]));
        $approvedStats = json_decode(Artisan::output(), true);
        $this->assertSame(1, $approvedStats['skipped_approved_period']);
        $this->assertSame('unclassified', $approvedEvent->fresh()->event_category);

        // 7) No sustituir exclusivamente por importe cuando existen dos impuestos del mismo monto (ambiguo)
        $ambOrder = MeliOrder::query()->create([
            'meli_account_id' => $acc->id,
            'order_id' => '9855600003',
            'status' => 'paid',
            'raw' => ['id' => 9855600003, 'currency_id' => 'MXN', 'total_amount' => 500.00, 'date_created' => '2026-11-15T10:00:00+00:00'],
            'created_at' => Carbon::parse('2026-11-15 10:00:00'),
        ]);
        foreach (['tax_iva' => 'iva', 'tax_isr' => 'isr'] as $cat => $sub) {
            FinancialSourceEvent::query()->create([
                'meli_account_id' => $acc->id,
                'meli_order_id' => $ambOrder->id,
                'order_id' => '9855600003',
                'payment_id' => '7770003',
                'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
                'external_event_id' => "tax:{$acc->id}:9855600003:7770003:{$sub}:default:orig",
                'idempotency_key' => hash('sha256', "amb-clean-{$sub}"),
                'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
                'event_category' => $cat,
                'movement_type' => 'TAX_WITHHOLDING',
                'movement_subtype' => strtoupper($sub),
                'amount_cents' => -1000,
                'raw_amount_cents' => 1000,
                'currency_id' => 'MXN',
                'accounting_period' => '2026-11',
                'observed_at' => now(),
                'reconciliation_status' => 'reconciled',
                'revision_number' => 1,
            ]);
        }
        $ambLegacy = FinancialSourceEvent::query()->create([
            'meli_account_id' => $acc->id,
            'meli_order_id' => $ambOrder->id,
            'order_id' => '9855600003',
            'payment_id' => '7770003',
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => "tax:{$acc->id}:9855600003:7770003:other:default:orig",
            'idempotency_key' => hash('sha256', 'amb-legacy-other'),
            'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
            'event_category' => 'unclassified',
            'movement_type' => 'TAX_WITHHOLDING',
            'movement_subtype' => 'OTHER',
            'amount_cents' => -1000,
            'raw_amount_cents' => 1000,
            'currency_id' => 'MXN',
            'accounting_period' => '2026-11',
            'observed_at' => now(),
            'reconciliation_status' => 'unclassified',
            'revision_number' => 1,
            'payload' => ['concept' => 'other'],
        ]);

        $this->assertSame(0, Artisan::call('profitability:repair-misclassified-taxes', [
            '--account-id' => (string) $acc->id,
            '--order-id' => '9855600003',
        ]));
        $ambStats = json_decode(Artisan::output(), true);
        $this->assertSame(0, $ambStats['superseded_duplicates']);
        $this->assertSame(1, $ambStats['unresolvable_needs_resync']);
        $this->assertSame('unclassified', $ambLegacy->fresh()->reconciliation_status);
    }
}
