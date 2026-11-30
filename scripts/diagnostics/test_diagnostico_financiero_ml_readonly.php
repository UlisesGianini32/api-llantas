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

// 12. Pruebas de integración con esquema SQLite representativo de MariaDB de producción
//     (inventory_channel_links usa external_listing_id, SIN remote_listing_id; cero N+1)
$scriptSource = (string) file_get_contents(__DIR__.'/diagnostico_financiero_ml_readonly.php');
assertTrue(! str_contains($scriptSource, 'remote_listing_id'), 'El script no contiene referencias a la columna inexistente remote_listing_id');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE meli_account_tax_profiles (id INTEGER PRIMARY KEY, meli_account_id INTEGER)');
$pdo->exec('CREATE TABLE producto_compuestos (id INTEGER PRIMARY KEY, llanta_id INTEGER, sku TEXT, tipo TEXT, stock INTEGER, MLM TEXT)');
$pdo->exec('CREATE TABLE llantas (id INTEGER PRIMARY KEY, sku TEXT, MLM TEXT)');
$pdo->exec('CREATE TABLE llanta_sku_aliases (id INTEGER PRIMARY KEY, llanta_id INTEGER, sku_alias TEXT)');
$pdo->exec('CREATE TABLE syscom_meli_queues (id INTEGER PRIMARY KEY, syscom_product_id INTEGER, mlm TEXT)');
$pdo->exec('CREATE TABLE syscom_products (id INTEGER PRIMARY KEY, syscom_producto_id INTEGER, modelo TEXT)');
$pdo->exec('CREATE TABLE inventory_products (id INTEGER PRIMARY KEY, sku TEXT)');
$pdo->exec('CREATE TABLE inventory_channel_links (id INTEGER PRIMARY KEY, inventory_product_id INTEGER, channel TEXT, external_listing_id TEXT)');

$pdo->exec("INSERT INTO producto_compuestos (llanta_id, sku, tipo, stock, MLM) VALUES (1, 'LL-205-2', 'par', 2, 'MLM-PAR-1'), (1, 'LL-205-4', 'juego4', 4, 'MLM-J4-1'), (1, 'LL-205-X', 'otro_tipo', 6, 'MLM-UNK-1')");
$pdo->exec("INSERT INTO llantas (sku, MLM) VALUES ('LL-IND-1', 'MLM-LL-1')");
$pdo->exec("INSERT INTO llanta_sku_aliases (llanta_id, sku_alias) VALUES (1, 'LL-ALIAS-1')");
$pdo->exec("INSERT INTO syscom_meli_queues (syscom_product_id, mlm) VALUES (10, 'MLM-SYS-1')");
$pdo->exec("INSERT INTO syscom_products (syscom_producto_id, modelo) VALUES (10, 'DS-2CD2043')");
$pdo->exec("INSERT INTO inventory_products (sku) VALUES ('BEAUTY-SKU-1')");
$pdo->exec("INSERT INTO inventory_channel_links (inventory_product_id, channel, external_listing_id) VALUES (1, 'mercadolibre', 'MLM-BEAUTY-1')");

$hasTable = static function (string $t) use ($pdo): bool {
    $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
    $st->execute([$t]);

    return $st->fetchColumn() !== false;
};
$hasColumn = static function (string $t, string $c) use ($pdo): bool {
    $st = $pdo->query('PRAGMA table_info('.$t.')');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $col) {
        if (strcasecmp((string) $col['name'], $c) === 0) {
            return true;
        }
    }

    return false;
};

$caps = MlFinancialDiagnosticRunner::inspectSchemaCapabilities($hasTable, $hasColumn);
assertSame(true, $caps['inventory_channel_links_external_listing_id'], 'Esquema prod: detecta inventory_channel_links.external_listing_id');
assertSame(true, $caps['producto_compuestos_mlm'], 'Esquema prod: detecta producto_compuestos.MLM');

$sqlQueryCount = 0;
$fetchRows = static function (string $table, string $column, array $values, array $selectCols) use ($pdo, &$sqlQueryCount): array {
    $sqlQueryCount++;
    $placeholders = implode(',', array_fill(0, count($values), '?'));
    $colsSql = implode(',', $selectCols);
    $st = $pdo->prepare("SELECT {$colsSql} FROM {$table} WHERE {$column} IN ({$placeholders})");
    $st->execute($values);

    return $st->fetchAll(PDO::FETCH_ASSOC);
};

$maps = MlFinancialDiagnosticRunner::preloadCatalogMaps(
    ['LL-205-2', 'LL-205-4', 'LL-205-X', 'LL-IND-1', 'LL-ALIAS-1', 'DS-2CD2043', 'BEAUTY-SKU-1', 'NO-EXISTE'],
    ['MLM-PAR-1', 'MLM-J4-1', 'MLM-UNK-1', 'MLM-LL-1', 'MLM-SYS-1', 'MLM-BEAUTY-1', 'MLM-NO-EXISTE'],
    $caps,
    $fetchRows
);

assertSame([], $maps['unavailable_sources'], 'Esquema prod completo: 0 fuentes no disponibles');
assertSame(9, $sqlQueryCount, 'Precarga en bloque ejecuta exactamente 9 consultas totales (cero N+1)');

// Clasificación en memoria (0 consultas SQL adicionales)
$queriesBeforeClassify = $sqlQueryCount;
$cBeauty = MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps([['item_id' => 'MLM-BEAUTY-1', 'sku' => 'OTRO', 'quantity' => 1]], false, $maps);
$cPar = MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps([['item_id' => 'MLM-PAR-1', 'sku' => '', 'quantity' => 2]], false, $maps);
$cUnkComp = MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps([['item_id' => 'MLM-UNK-1', 'sku' => '', 'quantity' => 1]], false, $maps);
$cSys = MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps([['item_id' => 'MLM-SYS-1', 'sku' => 'DS-2CD2043', 'quantity' => 1]], false, $maps);
$cMixed = MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps([
    ['item_id' => 'MLM-SYS-1', 'sku' => 'DS-2CD2043', 'quantity' => 1],
    ['item_id' => 'MLM-LL-1', 'sku' => 'LL-IND-1', 'quantity' => 1],
], false, $maps);
$cNoEvidence = MlFinancialDiagnosticRunner::classifyOrderFromPreloadedMaps([['item_id' => 'MLM-NO-EXISTE', 'sku' => 'NO-EXISTE', 'quantity' => 1]], false, $maps);

assertSame($queriesBeforeClassify, $sqlQueryCount, 'Clasificar 6 órdenes en memoria ejecuta 0 consultas SQL adicionales');
assertSame('otro_catalogo', $cBeauty['channel'], 'external_listing_id clasifica publicación de belleza como otro_catalogo');
assertSame('llantas', $cPar['channel'], 'Par clasificado como llantas');
assertSame(4, $cPar['physical_sold'], '2 pares = 4 piezas físicas');
assertSame(null, $cUnkComp['physical_sold'], 'Compuesto con tipo desconocido devuelve physical_sold=null (no usa stock=6)');
assertSame('syscom', $cSys['channel'], 'Syscom clasificado por catálogo');
assertSame('mixed', $cMixed['channel'], 'Orden mixta Syscom+Llantas clasificada como mixed');
assertSame('sin_evidencia_catalogo', $cNoEvidence['channel'], 'Orden sin evidencia en catálogo queda como sin_evidencia_catalogo');

// 13. Degradación segura si falta columna opcional (sin lanzar excepción SQL)
$pdoPartial = new PDO('sqlite::memory:');
$pdoPartial->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdoPartial->exec('CREATE TABLE inventory_channel_links (id INTEGER PRIMARY KEY, channel TEXT)'); // Sin external_listing_id
$capsPartial = MlFinancialDiagnosticRunner::inspectSchemaCapabilities(
    static function (string $t) use ($pdoPartial): bool {
        $st = $pdoPartial->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
        $st->execute([$t]);

        return $st->fetchColumn() !== false;
    },
    static function (string $t, string $c) use ($pdoPartial): bool {
        $st = $pdoPartial->query('PRAGMA table_info('.$t.')');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $col) {
            if (strcasecmp((string) $col['name'], $c) === 0) {
                return true;
            }
        }

        return false;
    }
);
$mapsPartial = MlFinancialDiagnosticRunner::preloadCatalogMaps(['SKU1'], ['MLM1'], $capsPartial, static function (): array {
    throw new RuntimeException('No debe consultar columnas no disponibles');
});
assertSame(false, $capsPartial['inventory_channel_links_external_listing_id'], 'Columna opcional faltante marcada como false');
assertTrue(in_array('inventory_channel_links.external_listing_id', $mapsPartial['unavailable_sources'], true), 'Columna faltante reportada en unavailable_sources sin excepción');

// 14. PASO 5.2.1 — Selección explícita (--order-ids / --account-id), validaciones y desambiguación
$pValid = MlFinancialDiagnosticRunner::parseAndValidateExplicitOrderIds(['2000010001, 2000010002 ,2000010001', '2000010003']);
assertSame(true, $pValid['ok'], 'Lista válida con duplicados aceptada');
assertSame(['2000010001', '2000010002', '2000010003'], $pValid['order_ids'], 'Duplicados eliminados preservando orden');

$twelve = implode(',', array_map(static fn (int $i): string => (string) (2000010000 + $i), range(1, 12)));
$pTwelve = MlFinancialDiagnosticRunner::parseAndValidateExplicitOrderIds([$twelve]);
assertSame(true, $pTwelve['ok'], 'Máximo exacto de 12 órdenes aceptado');
assertSame(12, count($pTwelve['order_ids']), 'Exactamente 12 órdenes devueltas');

$thirteen = implode(',', array_map(static fn (int $i): string => (string) (2000010000 + $i), range(1, 13)));
$pThirteen = MlFinancialDiagnosticRunner::parseAndValidateExplicitOrderIds([$thirteen]);
assertSame(false, $pThirteen['ok'], '13 órdenes rechazadas (máximo 12)');

$pBad = MlFinancialDiagnosticRunner::parseAndValidateExplicitOrderIds(['2000010001,ABC-999,12']);
assertSame(false, $pBad['ok'], 'Identificadores no numéricos o cortos rechazados');
assertSame(['ABC-999', '12'], $pBad['invalid_tokens'], 'Tokens inválidos reportados explícitamente');

$pEmpty = MlFinancialDiagnosticRunner::parseAndValidateExplicitOrderIds([' , ']);
assertSame(false, $pEmpty['ok'], 'Lista vacía rechazada');

$accNull = MlFinancialDiagnosticRunner::parseAndValidateAccountId(null);
assertSame(true, $accNull['ok'], 'account_id null aceptado');
assertSame(null, $accNull['account_id'], 'account_id null permanece null');

$accOk = MlFinancialDiagnosticRunner::parseAndValidateAccountId('3');
assertSame(true, $accOk['ok'], 'account_id positivo aceptado');
assertSame(3, $accOk['account_id'], 'account_id parseado como entero');

$accBad = MlFinancialDiagnosticRunner::parseAndValidateAccountId('0');
assertSame(false, $accBad['ok'], 'account_id 0 rechazado');

$accAlpha = MlFinancialDiagnosticRunner::parseAndValidateAccountId('abc');
assertSame(false, $accAlpha['ok'], 'account_id no numérico rechazado');

$matchedFixture = [
    ['order_id' => '2000010001', 'meli_account_id' => 1, 'row' => ['id' => 1, 'order_id' => '2000010001', 'has_claim' => false]],
    ['order_id' => '2000010002', 'meli_account_id' => 1, 'row' => ['id' => 2, 'order_id' => '2000010002', 'has_claim' => true]],
    ['order_id' => '2000010002', 'meli_account_id' => 2, 'row' => ['id' => 3, 'order_id' => '2000010002', 'has_claim' => false]],
    ['order_id' => '2000099999', 'meli_account_id' => 1, 'row' => ['id' => 4, 'order_id' => '2000099999', 'has_claim' => true]], // Fuera de selección
];

$resNoAcc = MlFinancialDiagnosticRunner::resolveExplicitSelection(
    ['2000010001', '2000010002', '2000010004'],
    $matchedFixture,
    null
);
assertSame(['2000010001'], $resNoAcc['resolved_order_ids'], 'Solo se resuelve la orden inequívoca (incluyendo venta normal sin reclamo)');
assertSame(['2000010004'], $resNoAcc['missing_order_ids'], 'Orden inexistente reportada en missing_order_ids');
assertSame(1, count($resNoAcc['ambiguous_order_ids']), 'Orden en múltiples cuentas reportada como ambigua y excluida');
assertSame('2000010002', $resNoAcc['ambiguous_order_ids'][0]['order_id'], 'ID ambiguo identificado correctamente');
assertSame([1, 2], $resNoAcc['ambiguous_order_ids'][0]['account_ids'], 'Cuentas en conflicto reportadas en ambigüedad');

$resWithAcc = MlFinancialDiagnosticRunner::resolveExplicitSelection(
    ['2000010001', '2000010002', '2000010004'],
    $matchedFixture,
    1
);
assertSame(['2000010001', '2000010002'], $resWithAcc['resolved_order_ids'], 'Con --account-id=1 se desambigua 2000010002 y nunca se incluye 2000099999');
assertSame([], $resWithAcc['ambiguous_order_ids'], 'Sin ambigüedades al especificar --account-id=1');
assertSame(['2000010004'], $resWithAcc['missing_order_ids'], 'Orden inexistente sigue reportándose con --account-id=1');

// 15. PASO 5.2.2 — Diagnóstico incremental (--sources, --skip-billing-period, Retry-After sanitizado, halt inmediato 429 y observed_at)
$srcDefault = MlFinancialDiagnosticRunner::parseAndValidateSources(null, false);
assertSame(true, $srcDefault['ok'], 'Fuentes por defecto aceptadas');
assertSame(['billing_order', 'billing_period', 'shipping_costs', 'claims'], $srcDefault['sources'], 'Todas las fuentes activas por defecto');

$srcSkipPeriod = MlFinancialDiagnosticRunner::parseAndValidateSources(null, true);
assertSame(true, $srcSkipPeriod['ok'], '--skip-billing-period aceptado');
assertSame(['billing_order', 'shipping_costs', 'claims'], $srcSkipPeriod['sources'], '--skip-billing-period omite explícitamente billing_period');

$srcShippingOnly = MlFinancialDiagnosticRunner::parseAndValidateSources('shipping_costs, shipping_costs', true);
assertSame(true, $srcShippingOnly['ok'], '--sources=shipping_costs aceptado y deduplicado');
assertSame(['shipping_costs'], $srcShippingOnly['sources'], 'Solo shipping_costs habilitado en piloto incremental');

$srcInvalid = MlFinancialDiagnosticRunner::parseAndValidateSources('shipping_costs,mercadopago', false);
assertSame(false, $srcInvalid['ok'], 'Fuente inválida/no permitida (mercadopago) rechazada');

$srcEmptyAfterSkip = MlFinancialDiagnosticRunner::parseAndValidateSources('billing_period', true);
assertSame(false, $srcEmptyAfterSkip['ok'], 'Combinación que deja 0 fuentes rechazadas');

assertSame('120', MlFinancialDiagnosticRunner::sanitizeRetryAfter('120'), 'Retry-After numérico preservado');
assertSame('Wed, 21 Oct 2026 07:28:00 GMT', MlFinancialDiagnosticRunner::sanitizeRetryAfter('Wed, 21 Oct 2026 07:28:00 GMT'), 'Retry-After HTTP-date estándar preservado');
assertSame(null, MlFinancialDiagnosticRunner::sanitizeRetryAfter('token=secret_user@mail.com'), 'Retry-After arbitrario/con PII rechazado (-> null)');

$callsAfter429 = 0;
$runner429 = new MlFinancialDiagnosticRunner(
    maxHttpRequests: 10,
    maxSeconds: 60,
    delayMs: 0,
    probeMp: false,
    httpTransport: static function () use (&$callsAfter429): array {
        $callsAfter429++;

        return ['status' => 429, 'body' => '{}', 'retry_after' => '45', 'exception_class' => null];
    },
);
$first429 = $runner429->safeGet(1, 'tok1', 'https://api.mercadolibre.com/shipments/100/costs');
$secondBlocked = $runner429->safeGet(2, 'tok2', 'https://api.mercadolibre.com/shipments/101/costs');
assertSame(429, $first429['http_status'], 'Primer llamado captura HTTP 429');
assertSame('45', $first429['retry_after'], 'Retry-After sanitizado devuelto en respuesta 429');
assertSame(true, $runner429->isRateLimitTriggered(), 'Bandera global rateLimitTriggered activada tras HTTP 429');
assertSame(1, $callsAfter429, 'Detención inmediata tras 429: 0 reintentos y 0 rotación hacia otra cuenta');
assertSame('omitido_por_rate_limit_429', $secondBlocked['availability'], 'Segunda llamada bloqueada inmediatamente tras 429');
assertSame(1, count($runner429->getRateLimitEvents()), 'Evento 429 registrado con observed_at y retry_after');
assertSame('45', $runner429->getRateLimitEvents()[0]['retry_after'], 'retry_after preservado en rate_limit_events');
assertTrue(! empty($runner429->getHttpAuditLog()[0]['observed_at']), 'observed_at ISO-8601 registrado en http_audit_log');

echo "\nResumen pruebas simuladas + integración PASO 5.2.2: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
