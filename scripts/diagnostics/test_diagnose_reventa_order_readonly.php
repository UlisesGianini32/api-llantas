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

// 2. Redacción de PII en orden, billing_info y billing_order_details
$calls = [];
$mockTransport = static function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = ['url' => $url, 'headers' => $headers];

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
        ];
    }

    if (str_contains($url, '/shipments/48766992061')) {
        return [
            'status' => 200,
            'body' => json_encode([
                'id' => 48766992061,
                'status' => 'delivered',
                'mode' => 'me2',
                'logistic_type' => 'xd_drop_off',
                'tags' => ['resale'],
                'receiver_address' => ['street_name' => 'Secret St 123', 'receiver_name' => 'Juan'],
                'shipping_option' => ['cost' => 0.0, 'list_cost' => 0.0],
            ]),
            'error' => null,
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
        ];
    }

    return ['status' => 404, 'body' => '{}', 'error' => null];
};

$diag = new ReventaOrderReadOnlyDiagnostic($mockTransport);
$report = $diag->run(
    orderId: '2000020071514656',
    accountId: 1,
    shippingId: '48766992061',
    accessToken: 'TEST_TOKEN_DO_NOT_LEAK',
    skipApi: false,
    localData: ['order_found' => false, 'order' => null, 'items' => [], 'financial_events' => [], 'reconciliation' => null],
);

assertSameValue(6, count($calls), 'exact 6 GET calls executed');
assertSameValue(true, $report['read_only_guaranteed'], 'read_only_guaranteed flag');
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

fwrite(STDOUT, "OK: {$assertions} assertions passed.\n");
