#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/diagnose_reventa_order_readonly.php';

$assertions = 0;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    global $assertions;
    $assertions++;
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL [{$label}]: expected ".json_encode($expected).', got '.json_encode($actual)."\n");
        exit(1);
    }
}

// 1. Validación de ruta de salida (rechaza httpdocs / appRoot y rutas vacías)
$rootDir = sys_get_temp_dir();
$insideCheck = ReventaOrderReadOnlyDiagnostic::validateOutputPath($rootDir.'/inside.json', $rootDir);
assertSameValue(false, $insideCheck['ok'], 'output inside app-root must be rejected');

$emptyCheck = ReventaOrderReadOnlyDiagnostic::validateOutputPath('', $rootDir);
assertSameValue(false, $emptyCheck['ok'], 'empty output path must be rejected');

// 2. Flujo feliz completo con verificación de pertenencia (seller.id, shipping.id, sender_id) y redacción de PII
$calls = [];
$mockTransport = static function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = ['url' => $url, 'headers' => $headers, 'timeout' => $timeout];

    if (str_contains($url, '/orders/2000020071514656/billing_info')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'billing_info' => [
                    'doc_type' => 'RFC',
                    'doc_number' => 'MLM010101XXX',
                    'additional_info' => [
                        ['type' => 'BUSINESS_NAME', 'value' => 'MercadoLibre S. de R.L. de C.V.'],
                        ['type' => 'TAX_REGIME', 'value' => '601'],
                    ],
                ],
            ]),
            'error' => null,
            'retry_after' => null,
        ];
    }

    if (str_contains($url, '/orders/2000020071514656')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'id' => 2000020071514656,
                'status' => 'paid',
                'currency_id' => 'MXN',
                'total_amount' => 866.15,
                'paid_amount' => 866.15,
                'buying_mode' => 'buy_it_now',
                'tags' => ['paid', 'delivered', 'resale'],
                'context' => [
                    'channel' => 'marketplace',
                    'site' => 'MLM',
                    'flows' => ['resale'],
                ],
                'seller' => ['id' => 5550001],
                'buyer' => [
                    'id' => 999999,
                    'nickname' => 'SECRET_BUYER',
                    'first_name' => 'Secret',
                    'last_name' => 'Name',
                    'email' => 'secret@example.com',
                ],
                'shipping' => ['id' => 48766992061],
                'order_items' => [
                    [
                        'item' => [
                            'id' => 'MLM1234567890',
                            'category_id' => 'MLM1234',
                            'seller_sku' => 'SYSCOM-225956',
                        ],
                        'quantity' => 1,
                        'unit_price' => 866.15,
                        'full_unit_price' => 866.15,
                        'sale_fee' => 0.0,
                        'listing_type_id' => 'gold_special',
                    ],
                ],
                'payments' => [
                    [
                        'id' => 111222333,
                        'status' => 'approved',
                        'transaction_amount' => 866.15,
                        'marketplace_fee' => 0.0,
                        'shipping_cost' => 0.0,
                        'taxes_amount' => 0.0,
                    ],
                ],
            ]),
            'error' => null,
            'retry_after' => null,
        ];
    }

    if (str_contains($url, '/shipments/48766992061/costs')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'gross_amount' => 0.0,
                'receiver' => ['cost' => 0.0, 'discounts' => []],
                'senders' => [['cost' => 0.0, 'save' => 0.0, 'discounts' => []]],
            ]),
            'error' => null,
            'retry_after' => null,
        ];
    }

    if (str_contains($url, '/shipments/48766992061')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'id' => 48766992061,
                'sender_id' => 5550001,
                'status' => 'delivered',
                'mode' => 'me2',
                'logistic_type' => 'xd_drop_off',
                'tags' => ['resale'],
                'receiver_address' => ['street_name' => 'Secret St 123', 'receiver_name' => 'Juan'],
                'shipping_option' => ['cost' => 0.0, 'list_cost' => 0.0],
            ]),
            'error' => null,
            'retry_after' => null,
        ];
    }

    if (str_contains($url, '/billing/integration/group/ML/order/details')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'results' => [
                    [
                        'order_id' => '2000020071514656',
                        'details' => [],
                        'payment_info' => [
                            [
                                'payment_id' => '111222333',
                                'payer_email' => 'pii@example.com',
                                'tax_details' => [],
                            ],
                        ],
                    ],
                ],
            ]),
            'error' => null,
            'retry_after' => null,
        ];
    }

    if (str_contains($url, '/items/MLM1234567890')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'id' => 'MLM1234567890',
                'status' => 'active',
                'price' => 1128.50,
                'base_price' => 1128.50,
                'currency_id' => 'MXN',
                'buying_mode' => 'buy_it_now',
                'listing_type_id' => 'gold_special',
                'channels' => ['marketplace'],
                'tags' => ['immediate_payment'],
            ]),
            'error' => null,
            'retry_after' => null,
        ];
    }

    return ['status' => 404, 'body' => '{}', 'error' => null, 'retry_after' => null];
};

$diag = new ReventaOrderReadOnlyDiagnostic($mockTransport, maxSeconds: 30);
$report = $diag->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TEST_TOKEN_DO_NOT_LEAK',
    skipApi: false,
    localData: ['order_found' => true, 'order' => ['meli_account_id' => 1, 'shipping_id' => '48766992061'], 'items' => [], 'financial_events' => [], 'reconciliation' => null],
    expectedSellerUserId: '5550001',
);

assertSameValue(6, count($calls), 'exact 6 GET calls executed');
assertSameValue(true, $report['read_only_guaranteed'], 'read_only_guaranteed flag');
assertSameValue(true, $report['safety_audit']['ownership_checks']['local_order_account_verified'], 'local account verified');
assertSameValue(true, $report['safety_audit']['ownership_checks']['api_order_seller_verified'], 'api seller verified');
assertSameValue(true, $report['safety_audit']['ownership_checks']['api_shipping_belongs_to_order'], 'api shipping belongs to order');
assertSameValue(true, $report['safety_audit']['ownership_checks']['api_shipment_sender_verified'], 'api shipment sender verified');
assertSameValue(null, $report['safety_audit']['halted_reason'], 'no halt on happy path');
assertSameValue(866.15, $report['evidence_summary']['total_amount'], 'order total_amount extracted');
assertSameValue(1128.50, $report['evidence_summary']['item_published_price'], 'item published price extracted');
assertSameValue(0.0, (float) $report['evidence_summary']['order_item_sale_fee'], 'order sale_fee extracted');
assertSameValue(0.0, (float) $report['evidence_summary']['shipment_sender_cost_api'], 'shipment sender cost extracted');
assertSameValue(['BUSINESS_NAME', 'TAX_REGIME'], $report['ml_api']['billing_info']['sanitized']['additional_info_types'], 'billing_info preserves only types, not values');

$serialized = json_encode($report);
assertSameValue(false, str_contains((string) $serialized, 'TEST_TOKEN_DO_NOT_LEAK'), 'access token must never appear in report');
assertSameValue(false, str_contains((string) $serialized, 'SECRET_BUYER'), 'buyer nickname must never appear in report');
assertSameValue(false, str_contains((string) $serialized, 'secret@example.com'), 'buyer email must never appear in report');
assertSameValue(false, str_contains((string) $serialized, 'MLM010101XXX'), 'RFC doc_number must never appear in report');
assertSameValue(false, str_contains((string) $serialized, 'Secret St 123'), 'street address must never appear in report');
assertSameValue(false, str_contains((string) $serialized, 'pii@example.com'), 'billing payer_email must never appear in report');

// 3. Detención inmediata ante HTTP 429 (sin reintentos ni llamadas subsecuentes)
$calls429 = 0;
$transport429 = static function (string $url, array $headers, int $timeout) use (&$calls429): array {
    $calls429++;

    return ['status' => 429, 'body' => '{"message":"too_many_requests"}', 'error' => null, 'retry_after' => '120'];
};
$diag429 = new ReventaOrderReadOnlyDiagnostic($transport429, maxSeconds: 30);
$report429 = $diag429->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TOK',
    skipApi: false,
    localData: ['order_found' => false, 'order' => null, 'items' => [], 'financial_events' => [], 'reconciliation' => null],
    expectedSellerUserId: '5550001',
);
assertSameValue(1, $calls429, 'HTTP 429 must halt immediately after first request');
assertSameValue(true, $report429['safety_audit']['rate_limited_429'], 'rate_limited_429 flag true');
assertSameValue('120', $report429['safety_audit']['retry_after'], 'retry_after captured');
assertSameValue('http_429_rate_limit', $report429['safety_audit']['halted_reason'], 'halted_reason http_429_rate_limit');

// 4. Límite de tiempo wall-clock (--max-seconds) detiene consultas restantes
$fakeNow = 1000.0;
$callsTimeout = 0;
$transportSlow = static function (string $url, array $headers, int $timeout) use (&$callsTimeout, &$fakeNow): array {
    $callsTimeout++;
    $fakeNow += 6.0; // Excede maxSeconds = 5 en la primera llamada

    return [
        'status' => 200,
        'body' => json_encode(['id' => 2000020071514656, 'seller' => ['id' => 5550001], 'shipping' => ['id' => 48766992061]]),
        'error' => null,
        'retry_after' => null,
    ];
};
$diagTimeout = new ReventaOrderReadOnlyDiagnostic($transportSlow, maxSeconds: 5, clock: static function () use (&$fakeNow): float {
    return $fakeNow;
});
$reportTimeout = $diagTimeout->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TOK',
    skipApi: false,
    localData: ['order_found' => false, 'order' => null, 'items' => [], 'financial_events' => [], 'reconciliation' => null],
    expectedSellerUserId: '5550001',
);
assertSameValue(1, $callsTimeout, 'timeout must stop remaining HTTP requests');
assertSameValue(true, $reportTimeout['safety_audit']['timeout_reached'], 'timeout_reached flag true');
assertSameValue('max_seconds_reached', $reportTimeout['safety_audit']['halted_reason'], 'halted_reason max_seconds_reached');

// 5. Validación de pertenencia: pedido de otra cuenta local -> 0 llamadas HTTP
$callsWrongLocal = 0;
$diagWrongLocal = new ReventaOrderReadOnlyDiagnostic(static function () use (&$callsWrongLocal): array {
    $callsWrongLocal++;

    return ['status' => 200, 'body' => '{}', 'error' => null, 'retry_after' => null];
});
$reportWrongLocal = $diagWrongLocal->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TOK',
    skipApi: false,
    localData: ['order_found' => true, 'order' => ['meli_account_id' => 2, 'shipping_id' => '48766992061'], 'items' => [], 'financial_events' => [], 'reconciliation' => null],
    expectedSellerUserId: '5550001',
);
assertSameValue(0, $callsWrongLocal, 'local account mismatch must execute 0 HTTP calls');
assertSameValue('local_order_account_mismatch', $reportWrongLocal['safety_audit']['halted_reason'], 'halted_reason local_order_account_mismatch');

// 6. Validación de pertenencia: seller.id en API distinto a la cuenta autorizada -> detiene y descarta payload
$callsWrongSeller = 0;
$diagWrongSeller = new ReventaOrderReadOnlyDiagnostic(static function () use (&$callsWrongSeller): array {
    $callsWrongSeller++;

    return [
        'status' => 200,
        'body' => json_encode(['id' => 2000020071514656, 'seller' => ['id' => 9999999], 'shipping' => ['id' => 48766992061]]),
        'error' => null,
        'retry_after' => null,
    ];
});
$reportWrongSeller = $diagWrongSeller->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TOK',
    skipApi: false,
    localData: ['order_found' => false, 'order' => null, 'items' => [], 'financial_events' => [], 'reconciliation' => null],
    expectedSellerUserId: '5550001',
);
assertSameValue(1, $callsWrongSeller, 'api seller mismatch must stop after order call');
assertSameValue(false, $reportWrongSeller['safety_audit']['ownership_checks']['api_order_seller_verified'], 'api_order_seller_verified false');
assertSameValue('api_order_seller_mismatch', $reportWrongSeller['safety_audit']['halted_reason'], 'halted_reason api_order_seller_mismatch');
assertSameValue(null, $reportWrongSeller['ml_api']['order']['sanitized'], 'order payload discarded on seller mismatch');

// 7. Validación de pertenencia: shipping_id distinto al del pedido -> no consulta /shipments
$callsWrongShip = 0;
$diagWrongShip = new ReventaOrderReadOnlyDiagnostic(static function () use (&$callsWrongShip): array {
    $callsWrongShip++;

    return [
        'status' => 200,
        'body' => json_encode(['id' => 2000020071514656, 'seller' => ['id' => 5550001], 'shipping' => ['id' => 99999999999]]),
        'error' => null,
        'retry_after' => null,
    ];
});
$reportWrongShip = $diagWrongShip->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TOK',
    skipApi: false,
    localData: ['order_found' => false, 'order' => null, 'items' => [], 'financial_events' => [], 'reconciliation' => null],
    expectedSellerUserId: '5550001',
);
assertSameValue(1, $callsWrongShip, 'shipping_id mismatch must stop before /shipments');
assertSameValue('shipping_id_mismatch_with_api_order', $reportWrongShip['safety_audit']['halted_reason'], 'halted_reason shipping_id_mismatch_with_api_order');

fwrite(STDOUT, "OK: {$assertions} assertions passed.\n");
