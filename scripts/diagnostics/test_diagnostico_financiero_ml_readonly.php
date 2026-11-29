<?php

declare(strict_types=1);

require __DIR__.'/diagnostico_financiero_ml_readonly.php';

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $name): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$name}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$name}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $name): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "  [PASS] {$name}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$name} (expected=".json_encode($expected).', actual='.json_encode($actual).")\n";
    }
}

// 1. resolveCompoundPieces(): NO usa stock; solo 'par'=2, 'juego4'=4, desconocido=null
assertSame(2, MlFinancialDiagnosticRunner::resolveCompoundPieces('par'), 'Compuesto tipo par = 2 piezas');
assertSame(4, MlFinancialDiagnosticRunner::resolveCompoundPieces('juego4'), 'Compuesto tipo juego4 = 4 piezas');
assertSame(null, MlFinancialDiagnosticRunner::resolveCompoundPieces('kit_especial'), 'Compuesto desconocido devuelve null (jamás infiere desde stock)');
assertSame(null, MlFinancialDiagnosticRunner::resolveCompoundPieces(null), 'Compuesto null devuelve null');

// 2. buildReturnQuantities(): separa alcance autorizado, informado ML y recepción física + detecta inconsistencias
$qAuthOnly = MlFinancialDiagnosticRunner::buildReturnQuantities(
    commercialSold: 2,
    physicalSold: 8,
    claimedQuantity: 1,
    authorizedReturnQty: 1,
    returnedMlQty: null,
    receivedPhysicallyQty: null,
    hasReturnEvidence: true,
);
assertSame('parcial_autorizada', $qAuthOnly['authorized_scope'], 'Autorización parcial identificada separadamente');
assertSame('indeterminada', $qAuthOnly['ml_returned_scope'], 'Devolución autorizada NO equivale a devolución realizada por ML');
assertSame('no_disponible', $qAuthOnly['physical_receipt_scope'], 'Recepción física no disponible');
assertSame(false, $qAuthOnly['has_inconsistencies'], 'Sin inconsistencias cuando cantidades son válidas');

$qInconsistent = MlFinancialDiagnosticRunner::buildReturnQuantities(
    commercialSold: 2,
    physicalSold: 8,
    claimedQuantity: 3, // > commercialSold
    authorizedReturnQty: 2,
    returnedMlQty: 3, // > commercialSold
    receivedPhysicallyQty: null,
    hasReturnEvidence: true,
    itemsBreakdown: [
        ['item_id' => 'MLM1', 'commercial_sold' => 2, 'physical_sold' => 8, 'returned_ml' => 3],
    ],
);
assertSame(true, $qInconsistent['has_inconsistencies'], 'Detecta cantidades inconsistentes');
assertSame('inconsistente', $qInconsistent['ml_returned_scope'], 'No declara devolución total cuando hay inconsistencias');
assertSame('inconsistente', $qInconsistent['authorized_scope'], 'Alcance autorizado marcado inconsistente');

// 3. HTTP 401 en MP NO bloquea ML; MP deshabilitado por defecto
$mock1 = static function (string $url): array {
    if (str_contains($url, 'api.mercadopago.com')) {
        return ['status' => 401, 'body' => '{"message":"unauthorized"}'];
    }

    return ['status' => 200, 'body' => '{"senders":[{"cost":95.0}],"gross_amount":95.0,"currency_id":"MXN"}'];
};
$r1 = new MlFinancialDiagnosticRunner(maxHttpRequests: 20, maxSeconds: 30, delayMs: 0, probeMp: true, httpTransport: $mock1);
$mp401 = $r1->safeGet(1, 'tok', 'https://api.mercadopago.com/v1/payments/123');
assertSame(401, $mp401['http_status'], 'MP 401 devuelve status 401');
assertSame('no_disponible_mp_sin_permiso_401', $mp401['availability'], 'MP 401 clasificado como falta permiso MP');
$mlAfterMp401 = $r1->fetchOutboundShippingCost(1, 'tok', 'SHIP-1');
assertSame(200, $mlAfterMp401['http_status'], 'ML sigue operando tras 401 de MP');

$mpCalls = 0;
$rNoMp = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, probeMp: false, httpTransport: static function () use (&$mpCalls): array {
    $mpCalls++;

    return ['status' => 200, 'body' => '{}'];
});
assertSame('omitido_mp_no_autorizado', $rNoMp->safeGet(1, 'tok', 'https://api.mercadopago.com/v1/payments/1')['availability'], 'MP deshabilitado por defecto');
assertSame(0, $mpCalls, 'Cero llamadas HTTP a MP en modo piloto');

// 4. diagnostic_complete / financial_data_complete vs execution_completed ante 403, 404, 500, vacío, JSON inválido, 206
foreach ([403, 404, 500] as $errCode) {
    $rErr = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, httpTransport: static fn (): array => ['status' => $errCode, 'body' => '{"error":"fail"}']);
    $rErr->safeGet(1, 'tok', 'https://api.mercadolibre.com/post-purchase/v1/claims/9/charges/return-cost');
    assertSame(true, $rErr->isExecutionCompleted(), "HTTP {$errCode}: ejecución completada=true");
    assertSame(false, $rErr->isFinancialDataComplete(), "HTTP {$errCode}: financial_data_complete=false");
}

$rEmpty = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, httpTransport: static fn (): array => ['status' => 200, 'body' => '']);
assertSame('respuesta_vacia_no_confirma_ausencia', $rEmpty->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/1')['availability'], 'Cuerpo vacío no confirma ausencia');
assertSame(false, $rEmpty->isFinancialDataComplete(), 'Cuerpo vacío marca financial_data_complete=false');

$rBadJson = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, httpTransport: static fn (): array => ['status' => 200, 'body' => '<html>bad']);
assertSame('no_disponible_json_invalido', $rBadJson->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/1')['availability'], 'JSON inválido detectado');
assertSame(false, $rBadJson->isFinancialDataComplete(), 'JSON inválido marca financial_data_complete=false');

$r206 = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, httpTransport: static fn (): array => ['status' => 206, 'body' => '{"results":[{"order_id":"100","details":[]}]}']);
$res206 = $r206->safeGet(1, 'tok', 'https://api.mercadolibre.com/billing/integration/group/ML/order/details');
assertTrue($res206['is_partial_206'], 'HTTP 206 marcado como parcial');
assertSame(false, $r206->isFinancialDataComplete(), 'HTTP 206 marca financial_data_complete=false');

// 5. HTTP 429 detiene consultas y marca ejecución y datos incompletos
$r429 = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, httpTransport: static fn (): array => ['status' => 429, 'body' => '{"message":"rate_limit"}']);
assertSame('no_disponible_rate_limit_429', $r429->safeGet(2, 'tok', 'https://api.mercadolibre.com/orders/1')['availability'], 'HTTP 429 detectado');
assertSame(false, $r429->isExecutionCompleted(), 'HTTP 429 marca execution_completed=false');
assertSame(false, $r429->isFinancialDataComplete(), 'HTTP 429 marca financial_data_complete=false');

// 6. Timeout dinámico ajustado al presupuesto temporal restante + límite global de solicitudes
$now = 1000.0;
$capturedTimeouts = [];
$rTime = new MlFinancialDiagnosticRunner(
    maxHttpRequests: 10,
    maxSeconds: 10,
    delayMs: 0,
    httpTransport: static function (string $u, string $t, array $q, array $h, int $ct, int $to) use (&$capturedTimeouts): array {
        $capturedTimeouts[] = ['connect' => $ct, 'timeout' => $to];

        return ['status' => 200, 'body' => '{"ok":true}'];
    },
    clock: static function () use (&$now): float {
        return $now;
    },
    processStartedAt: 1000.0,
);
$now = 1006.2; // Quedan 3.8s -> timeout debe acotarse a 3s (y connectTimeout <= 3s)
$rTime->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/1');
assertSame(3, $capturedTimeouts[0]['timeout'], 'Timeout HTTP ajustado dinámicamente a presupuesto restante (3s)');
assertSame(3, $capturedTimeouts[0]['connect'], 'ConnectTimeout ajustado dinámicamente a presupuesto restante (3s)');
$now = 1009.5; // Quedan 0.5s < 1s -> aborta antes de llamar
assertSame('no_disponible_tiempo_maximo_alcanzado', $rTime->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/2')['availability'], 'Presupuesto temporal < 1s aborta solicitud');
assertSame(false, $rTime->isExecutionCompleted(), 'Exceso de tiempo marca execution_completed=false');

$rLim = new MlFinancialDiagnosticRunner(maxHttpRequests: 2, maxSeconds: 30, delayMs: 0, httpTransport: static fn (): array => ['status' => 200, 'body' => '{"ok":true}']);
$rLim->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/1');
$rLim->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/2');
assertSame('no_disponible_limite_http_alcanzado', $rLim->safeGet(1, 'tok', 'https://api.mercadolibre.com/orders/3')['availability'], 'Tope global HTTP respetado');

// 7. Privacidad por tipo y contenido: payer_role restringido a roles reconocidos, sin destination.name ni descripciones libres
$rcValid = MlFinancialDiagnosticRunner::allowlistReturnCost([
    'claim_id' => 555,
    'currency_id' => 'MXN',
    'amount' => 145.5,
    'status' => 'charged',
    'payer' => ['role' => 'SELLER', 'email' => 'secret@example.com', 'first_name' => 'Juan'],
    'reason' => 'return_shipping_cost',
]);
assertSame('seller', $rcValid['payer_role'], 'payer_role reconocido (seller) preservado en minúsculas');

$rcArbitrary = MlFinancialDiagnosticRunner::allowlistReturnCost([
    'claim_id' => 556,
    'payer' => 'Juan Perez <juan@mail.com>',
    'reason' => 'Cliente devolvió en Calle Hidalgo 123',
]);
assertSame(null, $rcArbitrary['payer_role'], 'payer_role arbitrario con PII rechazado (-> null)');
assertSame(null, $rcArbitrary['reason_code'], 'reason con texto libre rechazado (-> null)');

$retV2Clean = MlFinancialDiagnosticRunner::allowlistReturnsV2([
    'id' => 9001,
    'claim_id' => 555,
    'status' => 'delivered',
    'shipments' => [
        ['shipment_id' => 777, 'status' => 'delivered', 'type' => 'return', 'destination' => ['name' => 'Casa de Juan Perez']],
    ],
]);
assertTrue(! array_key_exists('destination_type', $retV2Clean['shipments'][0]), 'No exporta destination.name en returns v2');

// 8. Parser de Billing: preserva charge_info, sales_info, shipping_info, discount_info y múltiples cargos sin sobrescribir
$billingNested = [
    'results' => [
        [
            'site_id' => 'MLM',
            'details' => [
                [
                    'charge_info' => [
                        'detail_id' => 'CHG-101',
                        'detail_type' => 'CHARGE',
                        'detail_sub_type' => 'CVFV',
                        'transaction_detail' => 'SALE_FEE',
                        'detail_amount' => 150.0,
                        'detail_description' => 'Texto libre con posible PII Juan',
                        'creation_date_time' => '2026-11-10T10:00:00',
                    ],
                    'sales_info' => ['order_id' => '999', 'pack_id' => 'PACK-9'],
                    'shipping_info' => ['shipping_id' => 'SHP-9'],
                    'discount_info' => ['charge_amount' => 150.0, 'discount_amount' => 10.0],
                    'items_info' => ['item_id' => 'MLM123', 'quantity' => 2],
                ],
            ],
            'payment_info' => [
                'payment_id' => 'PAY-1',
                'status' => 'approved',
                'tax_details' => [
                    'tax_id' => 'TAX-1',
                    'mov_detail' => 'IVA_RET',
                    'tax_status' => 'applied',
                    'original_amount' => 68.97,
                    'refunded_amount' => 0.0,
                ],
            ],
        ],
        [
            'order_id' => '999',
            'details' => [
                ['charge_info' => ['detail_id' => 'BON-102', 'detail_type' => 'BONUS', 'detail_sub_type' => 'CVFV_BONIF', 'detail_amount' => -150.0]],
            ],
        ],
        [
            // Movimiento sin order_id -> debe ir a unlinked_rows (jamás descartarse)
            'details' => [
                ['charge_info' => ['detail_id' => 'UNL-1', 'detail_type' => 'CHARGE', 'detail_sub_type' => 'OTHER', 'detail_amount' => 25.0]],
            ],
        ],
    ],
];
$ext = MlFinancialDiagnosticRunner::extractBillingRows($billingNested);
assertSame(2, count($ext['by_order']['999']), 'Múltiples movimientos de orden 999 preservados sin sobrescribir');
assertSame('CHG-101', $ext['by_order']['999'][0]['details'][0]['detail_id'], 'Preserva charge_info.detail_id');
assertSame('CVFV', $ext['by_order']['999'][0]['details'][0]['detail_sub_type'], 'Preserva charge_info.detail_sub_type');
assertSame('PACK-9', $ext['by_order']['999'][0]['pack_id'], 'Preserva sales_info.pack_id');
assertSame('SHP-9', $ext['by_order']['999'][0]['details'][0]['shipping_id'], 'Preserva shipping_info.shipping_id');
assertSame(10.0, $ext['by_order']['999'][0]['details'][0]['discount_amount'], 'Preserva discount_info.discount_amount');
assertSame(1, count($ext['unlinked_rows']), 'Movimientos sin order_id preservados en unlinked_rows');
assertTrue(! str_contains((string) json_encode($ext), 'posible PII Juan'), 'No exporta detail_description libre en Billing');

// 9. Billing por periodo preserva metadatos, paginación truncada y unlinked_rows
$rPeriod = new MlFinancialDiagnosticRunner(
    maxHttpRequests: 10,
    maxSeconds: 30,
    delayMs: 0,
    httpTransport: static fn (): array => [
        'status' => 200,
        'body' => json_encode([
            'paging' => ['total' => 300, 'offset' => 0, 'limit' => 150],
            'results' => [
                ['details' => [['charge_info' => ['detail_id' => 'P-UNL', 'detail_type' => 'CHARGE', 'detail_amount' => 50.0]]]],
            ],
        ]),
    ]
);
$pRes = $rPeriod->fetchBillingPeriodOrderDetails(1, 'tok', '2026-11-01', ['999'], maxPages: 1);
assertSame(200, $pRes['meta']['http_status'], 'Periodo Billing preserva http_status');
assertSame(true, $pRes['meta']['truncated_pagination'], 'Periodo Billing preserva truncated_pagination=true');
assertSame(1, count($pRes['unlinked_rows']), 'Periodo Billing preserva unlinked_rows');
assertSame(false, $rPeriod->isFinancialDataComplete(), 'Paginación truncada + unlinked marca financial_data_complete=false');

// 10. Envío compartido deduplicado
$shipCalls = 0;
$rDedup = new MlFinancialDiagnosticRunner(maxHttpRequests: 10, maxSeconds: 30, delayMs: 0, httpTransport: static function () use (&$shipCalls): array {
    $shipCalls++;

    return ['status' => 200, 'body' => '{"senders":[{"cost":110.0}],"currency_id":"MXN"}'];
});
$rDedup->fetchOutboundShippingCost(1, 'tok', 'SHARED-99');
$s2 = $rDedup->fetchOutboundShippingCost(1, 'tok', 'SHARED-99');
assertSame(1, $shipCalls, 'Envío compartido consultado 1 sola vez');
assertSame(true, $s2['from_dedup_cache'], 'Segunda lectura viene de caché deduplicada');

// 11. writeReportSafely() y validateOutputPath(): sin pre-escritura/borrado, rechazo httpdocs, rechazo sobrescritura, fopen xb
$tmpDir = sys_get_temp_dir();
$fakeHttpdocs = $tmpDir.DIRECTORY_SEPARATOR.'fake_httpdocs_222_'.getmypid();
@mkdir($fakeHttpdocs, 0700, true);
assertSame(false, MlFinancialDiagnosticRunner::validateOutputPath($fakeHttpdocs.DIRECTORY_SEPARATOR.'out.json', $fakeHttpdocs)['ok'], 'Rechaza ruta dentro de httpdocs');

$safeOut = $tmpDir.DIRECTORY_SEPARATOR.'diag_222_safe_'.getmypid().'.json';
@unlink($safeOut);
assertSame(true, MlFinancialDiagnosticRunner::validateOutputPath($safeOut, $fakeHttpdocs)['ok'], 'validateOutputPath no crea archivo temporal');
assertSame(false, file_exists($safeOut), 'validateOutputPath deja el disco intacto (sin crear ni borrar)');

$w1 = MlFinancialDiagnosticRunner::writeReportSafely(['ok' => true], $safeOut, $fakeHttpdocs);
assertSame(true, $w1['ok'], 'writeReportSafely crea archivo exclusivo con fopen(xb)');
$w2 = MlFinancialDiagnosticRunner::writeReportSafely(['ok' => true], $safeOut, $fakeHttpdocs);
assertSame(false, $w2['ok'], 'writeReportSafely prohíbe sobrescritura en modo piloto');
assertSame(false, MlFinancialDiagnosticRunner::writeReportSafely(['ok' => true], $tmpDir.DIRECTORY_SEPARATOR.'no_dir_999'.DIRECTORY_SEPARATOR.'out.json', $fakeHttpdocs)['ok'], 'Detecta error de escritura en directorio inexistente');
@unlink($safeOut);
@rmdir($fakeHttpdocs);

echo "\nResumen pruebas simuladas PASO 2.2.2: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
