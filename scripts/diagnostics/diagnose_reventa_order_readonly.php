#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * PASO 5.5.4 — Hallazgo H6: Diagnóstico READ-ONLY endurecido para un único pedido REVENTA de Mercado Libre.
 *
 * Uso en producción (fuera de httpdocs, sin desplegar ni modificar producción):
 *   /opt/plesk/php/8.4/bin/php /tmp/diagnose_reventa_order_readonly.php \
 *     --app-root=/var/www/vhosts/mrpoolhmo.com/httpdocs \
 *     --order-id=2000020071514656 \
 *     --account-id=1 \
 *     --shipping-id=48766992061 \
 *     --max-seconds=30 \
 *     --output=/tmp/diagnostico_h6_reventa_2000020071514656.json
 *
 * También puede ejecutarse solo sobre BD local (sin HTTP) con --skip-api.
 *
 * GARANTÍAS DE SEGURIDAD:
 * - Exclusivamente SELECT en BD y solicitudes HTTP GET contra api.mercadolibre.com.
 * - CERO escrituras en BD, CERO renovación de tokens OAuth, CERO limpieza de caché, CERO POST/PUT/DELETE.
 * - Tope estricto de 6 solicitudes HTTP GET y límite de tiempo wall-clock (--max-seconds, máx. 60s).
 * - Detención inmediata ante HTTP 429 (sin reintentos) registrando Retry-After.
 * - Validación estricta de pertenencia del pedido (seller.id == meli_accounts.meli_user_id) y
 *   del envío (shipping_id == order.shipping.id y sender_id == meli_user_id) antes de consultar endpoints subsecuentes.
 * - Redacción estricta de PII (sin nombres, correos, teléfonos, domicilios, RFC ni tokens).
 * - Si se usa --output, exige ruta fuera de httpdocs y crea el archivo con umask(0077) + fopen('xb').
 */

final class ReventaOrderReadOnlyDiagnostic
{
    private const ALLOWED_HOST = 'api.mercadolibre.com';

    private const MAX_HTTP_REQUESTS = 6;

    /** @var list<string> */
    private const PII_KEYS = [
        'first_name',
        'last_name',
        'full_name',
        'name',
        'nickname',
        'email',
        'payer_email',
        'buyer_email',
        'phone',
        'alternative_phone',
        'address',
        'address_line',
        'street_name',
        'street_number',
        'comment',
        'receiver_name',
        'receiver_phone',
        'doc_number',
        'tax_id_number',
        'rfc',
        'curp',
        'identification',
        'access_token',
        'refresh_token',
        'client_secret',
        'authorization',
        'zip_code',
        'latitude',
        'longitude',
        'geolocation',
        'neighborhood',
        'municipality',
    ];

    private int $httpCount = 0;

    private int $maxSeconds;

    private float $startedAt = 0.0;

    private bool $rateLimited = false;

    private ?string $retryAfter = null;

    private bool $timeoutReached = false;

    private ?string $haltedReason = null;

    /** @var list<array<string, mixed>> */
    private array $httpAudit = [];

    /** @var callable(string, array<string, string>, int): array{status:int|null,body:string,error:?string,retry_after?:?string} */
    private $httpTransport;

    /** @var callable(): float */
    private $clock;

    /**
     * @param  callable(string, array<string, string>, int): array{status:int|null,body:string,error:?string,retry_after?:?string}|null  $httpTransport
     * @param  callable(): float|null  $clock
     */
    public function __construct(
        ?callable $httpTransport = null,
        int $maxSeconds = 30,
        ?callable $clock = null,
    ) {
        $this->httpTransport = $httpTransport ?? [self::class, 'defaultCurlGet'];
        $this->maxSeconds = max(5, min(60, $maxSeconds));
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * @return array{ok:bool,error:?string}
     */
    public static function validateOutputPath(string $outputPath, string $appRoot): array
    {
        $trimmed = trim($outputPath);
        if ($trimmed === '') {
            return ['ok' => false, 'error' => 'Ruta de salida vacía.'];
        }

        if (file_exists($trimmed) || is_link($trimmed)) {
            return ['ok' => false, 'error' => 'El archivo de salida ya existe o es un symlink (no se sobrescribe).'];
        }

        $dir = dirname($trimmed);
        $realDir = realpath($dir);
        if ($realDir === false || ! is_dir($realDir)) {
            return ['ok' => false, 'error' => "El directorio destino no existe: {$dir}"];
        }

        $realAppRoot = realpath($appRoot);
        if ($realAppRoot !== false) {
            $normRoot = rtrim(str_replace('\\', '/', $realAppRoot), '/').'/';
            $normDir = rtrim(str_replace('\\', '/', $realDir), '/').'/';
            if (str_starts_with(strtolower($normDir), strtolower($normRoot))) {
                return ['ok' => false, 'error' => 'Por seguridad, --output debe estar fuera de app-root/httpdocs (ej. /tmp/...).'];
            }
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * @param  array<string, mixed>  $localData
     * @return array<string, mixed>
     */
    public function run(
        string $orderId,
        int $accountId,
        ?string $shippingId,
        ?string $accessToken,
        bool $skipApi,
        array $localData,
        ?string $expectedSellerUserId = null,
    ): array {
        $this->startedAt = ($this->clock)();
        $this->httpCount = 0;
        $this->rateLimited = false;
        $this->retryAfter = null;
        $this->timeoutReached = false;
        $this->haltedReason = null;
        $this->httpAudit = [];

        $api = [
            'skipped' => $skipApi,
            'order' => null,
            'billing_info' => null,
            'shipment' => null,
            'shipment_costs' => null,
            'billing_order_details' => null,
            'item' => null,
        ];

        $ownershipChecks = [
            'expected_account_id' => $accountId,
            'expected_seller_user_id_present' => $expectedSellerUserId !== null && trim($expectedSellerUserId) !== '',
            'local_order_account_verified' => null,
            'api_order_seller_verified' => null,
            'api_shipping_belongs_to_order' => null,
            'api_shipment_sender_verified' => null,
        ];

        // 0) Validar pertenencia local del pedido a la cuenta autorizada (si existe en BD local)
        $localOrderAccountId = $localData['order']['meli_account_id'] ?? null;
        if (($localData['order_found'] ?? false) === true && $localOrderAccountId !== null) {
            if ((int) $localOrderAccountId !== $accountId) {
                $ownershipChecks['local_order_account_verified'] = false;
                $this->haltedReason = 'local_order_account_mismatch';
            } else {
                $ownershipChecks['local_order_account_verified'] = true;
            }
        }

        $localShippingId = $this->firstNonEmpty([
            $localData['order']['shipping_id'] ?? null,
            $localData['order']['raw_sanitized']['shipping']['id'] ?? null,
        ]);

        // Validar coherencia entre --shipping-id y shipping_id de BD local si ambos existen
        if ($this->haltedReason === null && $shippingId !== null && trim($shippingId) !== '' && $localShippingId !== null && trim($shippingId) !== $localShippingId) {
            $ownershipChecks['api_shipping_belongs_to_order'] = false;
            $this->haltedReason = 'shipping_id_mismatch_with_local_order';
        }

        $resolvedShippingId = $this->firstNonEmpty([
            $shippingId,
            $localShippingId,
        ]);

        $resolvedItemId = $this->firstNonEmpty([
            $localData['items'][0]['item_id'] ?? null,
            $localData['order']['raw_sanitized']['order_items'][0]['item']['id'] ?? null,
        ]);

        if ($this->haltedReason === null && ! $skipApi && $accessToken !== null && trim($accessToken) !== '') {
            // 1) GET /orders/{order_id}
            $orderRes = $this->getJson("/orders/{$orderId}", [], $accessToken);
            $orderJson = (in_array($orderRes['status'], [200, 206], true) && is_array($orderRes['json']))
                ? $orderRes['json']
                : null;

            // Verificar pertenencia del pedido a la cuenta autorizada (seller.id == meli_user_id)
            if ($this->haltedReason === null && $orderJson !== null && $expectedSellerUserId !== null && trim($expectedSellerUserId) !== '') {
                $apiSellerId = isset($orderJson['seller']['id']) && is_scalar($orderJson['seller']['id'])
                    ? trim((string) $orderJson['seller']['id'])
                    : null;

                if ($apiSellerId === null || $apiSellerId === '') {
                    $ownershipChecks['api_order_seller_verified'] = false;
                    $this->haltedReason = 'api_order_seller_id_missing';
                    $orderJson = null;
                } elseif ($apiSellerId !== trim($expectedSellerUserId)) {
                    $ownershipChecks['api_order_seller_verified'] = false;
                    $this->haltedReason = 'api_order_seller_mismatch';
                    $orderJson = null;
                } else {
                    $ownershipChecks['api_order_seller_verified'] = true;
                }
            }

            $api['order'] = [
                'http_status' => $orderRes['status'],
                'error' => $orderRes['error'],
                'sanitized' => $orderJson !== null ? self::sanitizeOrderPayload($orderJson) : null,
            ];

            if ($this->canContinue() && $orderJson !== null) {
                $apiOrderShippingId = isset($orderJson['shipping']['id']) && is_scalar($orderJson['shipping']['id'])
                    ? trim((string) $orderJson['shipping']['id'])
                    : null;

                if ($resolvedShippingId !== null && $apiOrderShippingId !== null && $apiOrderShippingId !== '' && $resolvedShippingId !== $apiOrderShippingId) {
                    $ownershipChecks['api_shipping_belongs_to_order'] = false;
                    $this->haltedReason = 'shipping_id_mismatch_with_api_order';
                } elseif ($apiOrderShippingId !== null && $apiOrderShippingId !== '') {
                    $resolvedShippingId = $apiOrderShippingId;
                    $ownershipChecks['api_shipping_belongs_to_order'] = true;
                }

                $resolvedItemId = $this->firstNonEmpty([
                    $resolvedItemId,
                    isset($orderJson['order_items'][0]['item']['id']) ? (string) $orderJson['order_items'][0]['item']['id'] : null,
                ]);
            }

            // 2) GET /orders/{order_id}/billing_info (solo estructura no-PII)
            if ($this->canContinue()) {
                $billingInfoRes = $this->getJson("/orders/{$orderId}/billing_info", [], $accessToken);
                $api['billing_info'] = [
                    'http_status' => $billingInfoRes['status'],
                    'error' => $billingInfoRes['error'],
                    'sanitized' => is_array($billingInfoRes['json']) ? self::sanitizeBillingInfoPayload($billingInfoRes['json']) : null,
                ];
            }

            // 3) GET /shipments/{shipping_id} (X-Format-New: true)
            if ($this->canContinue() && $resolvedShippingId !== null) {
                $shipRes = $this->getJson(
                    '/shipments/'.rawurlencode($resolvedShippingId),
                    ['X-Format-New' => 'true'],
                    $accessToken
                );
                $shipJson = is_array($shipRes['json']) ? $shipRes['json'] : null;

                // Verificar que sender_id del envío coincida con la cuenta autorizada (si está presente)
                if ($shipJson !== null && $expectedSellerUserId !== null && trim($expectedSellerUserId) !== '') {
                    $apiSenderId = isset($shipJson['sender_id']) && is_scalar($shipJson['sender_id'])
                        ? trim((string) $shipJson['sender_id'])
                        : null;
                    if ($apiSenderId !== null && $apiSenderId !== '') {
                        if ($apiSenderId !== trim($expectedSellerUserId)) {
                            $ownershipChecks['api_shipment_sender_verified'] = false;
                            $this->haltedReason = 'api_shipment_sender_mismatch';
                            $shipJson = null;
                        } else {
                            $ownershipChecks['api_shipment_sender_verified'] = true;
                        }
                    }
                }

                $api['shipment'] = [
                    'http_status' => $shipRes['status'],
                    'error' => $shipRes['error'],
                    'sanitized' => $shipJson !== null ? self::sanitizeShipmentPayload($shipJson) : null,
                ];

                // 4) GET /shipments/{shipping_id}/costs (X-Format-New: true)
                if ($this->canContinue()) {
                    $shipCostsRes = $this->getJson(
                        '/shipments/'.rawurlencode($resolvedShippingId).'/costs',
                        ['X-Format-New' => 'true'],
                        $accessToken
                    );
                    $api['shipment_costs'] = [
                        'http_status' => $shipCostsRes['status'],
                        'error' => $shipCostsRes['error'],
                        'sanitized' => is_array($shipCostsRes['json']) ? self::sanitizeShipmentCostsPayload($shipCostsRes['json']) : null,
                    ];
                }
            }

            // 5) GET /billing/integration/group/ML/order/details?order_ids={order_id}
            if ($this->canContinue()) {
                $billingDetailsRes = $this->getJson(
                    '/billing/integration/group/ML/order/details?order_ids='.rawurlencode($orderId),
                    [],
                    $accessToken
                );
                $api['billing_order_details'] = [
                    'http_status' => $billingDetailsRes['status'],
                    'error' => $billingDetailsRes['error'],
                    'sanitized' => is_array($billingDetailsRes['json']) ? self::sanitizeBillingOrderDetailsPayload($billingDetailsRes['json']) : null,
                ];
            }

            // 6) GET /items/{item_id} (para contrastar precio publicado vs importe de orden)
            if ($this->canContinue() && $resolvedItemId !== null) {
                $itemRes = $this->getJson(
                    '/items/'.rawurlencode($resolvedItemId),
                    [],
                    $accessToken
                );
                $api['item'] = [
                    'http_status' => $itemRes['status'],
                    'error' => $itemRes['error'],
                    'sanitized' => is_array($itemRes['json']) ? self::sanitizeItemPayload($itemRes['json']) : null,
                ];
            }
        }

        $analysis = self::buildEvidenceSummary($localData, $api);

        return [
            'diagnostic_version' => 'H6-PASO-5.5.4-v2',
            'observed_at' => gmdate('c'),
            'read_only_guaranteed' => true,
            'target' => [
                'order_id' => $orderId,
                'account_id' => $accountId,
                'shipping_id' => $resolvedShippingId,
                'item_id' => $resolvedItemId,
            ],
            'safety_audit' => [
                'max_http_requests' => self::MAX_HTTP_REQUESTS,
                'http_requests_executed' => $this->httpCount,
                'max_seconds' => $this->maxSeconds,
                'elapsed_seconds' => round(max(0.0, ($this->clock)() - $this->startedAt), 3),
                'rate_limited_429' => $this->rateLimited,
                'retry_after' => $this->retryAfter,
                'timeout_reached' => $this->timeoutReached,
                'halted_reason' => $this->haltedReason,
                'ownership_checks' => $ownershipChecks,
            ],
            'local_db' => $localData,
            'ml_api' => $api,
            'evidence_summary' => $analysis,
            'http_audit' => $this->httpAudit,
        ];
    }

    private function canContinue(): bool
    {
        if ($this->rateLimited || $this->timeoutReached || $this->haltedReason !== null) {
            return false;
        }

        $elapsed = ($this->clock)() - $this->startedAt;
        if ($elapsed >= $this->maxSeconds) {
            $this->timeoutReached = true;
            $this->haltedReason = 'max_seconds_reached';

            return false;
        }

        return $this->httpCount < self::MAX_HTTP_REQUESTS;
    }

    /**
     * @param  array<string, string>  $extraHeaders
     * @return array{status:int|null,json:mixed,error:?string}
     */
    private function getJson(string $pathAndQuery, array $extraHeaders, string $accessToken): array
    {
        if (! $this->canContinue()) {
            return ['status' => null, 'json' => null, 'error' => $this->haltedReason ?? 'HTTP budget reached'];
        }

        $url = 'https://'.self::ALLOWED_HOST.$pathAndQuery;
        $parsedHost = parse_url($url, PHP_URL_HOST);
        if ($parsedHost !== self::ALLOWED_HOST) {
            return ['status' => null, 'json' => null, 'error' => 'Host blocked'];
        }

        $remainingSeconds = max(1, (int) floor($this->maxSeconds - (($this->clock)() - $this->startedAt)));
        $requestTimeout = min(15, $remainingSeconds);

        $headers = array_merge([
            'Authorization' => 'Bearer '.$accessToken,
            'Accept' => 'application/json',
        ], $extraHeaders);

        $this->httpCount++;
        $started = ($this->clock)();
        $res = ($this->httpTransport)($url, $headers, $requestTimeout);
        $elapsedMs = (int) round(max(0.0, (($this->clock)() - $started) * 1000));

        $status = $res['status'];
        $retryAfter = self::sanitizeRetryAfter($res['retry_after'] ?? null);

        if ($status === 429) {
            $this->rateLimited = true;
            $this->retryAfter = $retryAfter;
            $this->haltedReason = 'http_429_rate_limit';
        } elseif ((($this->clock)() - $this->startedAt) >= $this->maxSeconds) {
            $this->timeoutReached = true;
            $this->haltedReason ??= 'max_seconds_reached';
        }

        $this->httpAudit[] = [
            'method' => 'GET',
            'path' => $pathAndQuery,
            'status' => $status,
            'retry_after' => $retryAfter,
            'elapsed_ms' => $elapsedMs,
            'error' => $res['error'],
        ];

        $decoded = null;
        if (is_string($res['body']) && $res['body'] !== '') {
            $decoded = json_decode($res['body'], true);
        }

        return [
            'status' => $status,
            'json' => $decoded,
            'error' => $res['error'],
        ];
    }

    public static function sanitizeRetryAfter(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim($raw);
        if ($clean === '' || strlen($clean) > 64) {
            return null;
        }

        return preg_replace('/[^A-Za-z0-9,: \-]/', '', $clean) ?: null;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status:int|null,body:string,error:?string,retry_after:?string}
     */
    public static function defaultCurlGet(string $url, array $headers, int $timeoutSeconds): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => null, 'body' => '', 'error' => 'curl_init failed', 'retry_after' => null];
        }

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }

        $retryAfter = null;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => min(8, max(1, $timeoutSeconds)),
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$retryAfter): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2 && strtolower(trim($parts[0])) === 'retry-after') {
                    $retryAfter = trim($parts[1]);
                }

                return $len;
            },
        ]);

        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return [
                'status' => $status > 0 ? $status : null,
                'body' => '',
                'error' => $err !== '' ? $err : 'curl_exec failed',
                'retry_after' => $retryAfter,
            ];
        }

        return [
            'status' => $status > 0 ? $status : null,
            'body' => (string) $body,
            'error' => null,
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function sanitizeOrderPayload(array $raw): array
    {
        $orderItems = [];
        if (isset($raw['order_items']) && is_array($raw['order_items'])) {
            foreach ($raw['order_items'] as $oi) {
                if (! is_array($oi)) {
                    continue;
                }
                $item = is_array($oi['item'] ?? null) ? $oi['item'] : [];
                $orderItems[] = [
                    'item' => [
                        'id' => $item['id'] ?? null,
                        'category_id' => $item['category_id'] ?? null,
                        'condition' => $item['condition'] ?? null,
                        'seller_sku' => $item['seller_sku'] ?? null,
                        'seller_custom_field' => $item['seller_custom_field'] ?? null,
                        'variation_id' => $item['variation_id'] ?? null,
                        'global_price' => $item['global_price'] ?? null,
                        'net_weight' => $item['net_weight'] ?? null,
                    ],
                    'quantity' => $oi['quantity'] ?? null,
                    'requested_quantity' => $oi['requested_quantity'] ?? null,
                    'unit_price' => $oi['unit_price'] ?? null,
                    'full_unit_price' => $oi['full_unit_price'] ?? null,
                    'currency_id' => $oi['currency_id'] ?? null,
                    'sale_fee' => $oi['sale_fee'] ?? null,
                    'listing_type_id' => $oi['listing_type_id'] ?? null,
                    'base_exchange_rate' => $oi['base_exchange_rate'] ?? null,
                    'base_currency_id' => $oi['base_currency_id'] ?? null,
                    'bundle' => $oi['bundle'] ?? null,
                    'keys' => array_values(array_keys($oi)),
                ];
            }
        }

        $payments = [];
        if (isset($raw['payments']) && is_array($raw['payments'])) {
            foreach ($raw['payments'] as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $payments[] = [
                    'id' => $p['id'] ?? null,
                    'status' => $p['status'] ?? null,
                    'status_detail' => $p['status_detail'] ?? null,
                    'operation_type' => $p['operation_type'] ?? null,
                    'payment_type' => $p['payment_type'] ?? null,
                    'payment_method_id' => $p['payment_method_id'] ?? null,
                    'currency_id' => $p['currency_id'] ?? null,
                    'transaction_amount' => $p['transaction_amount'] ?? null,
                    'transaction_amount_refunded' => $p['transaction_amount_refunded'] ?? null,
                    'total_paid_amount' => $p['total_paid_amount'] ?? null,
                    'shipping_cost' => $p['shipping_cost'] ?? null,
                    'marketplace_fee' => $p['marketplace_fee'] ?? null,
                    'coupon_amount' => $p['coupon_amount'] ?? null,
                    'taxes_amount' => $p['taxes_amount'] ?? null,
                    'overpaid_amount' => $p['overpaid_amount'] ?? null,
                    'date_approved' => $p['date_approved'] ?? null,
                    'keys' => array_values(array_keys($p)),
                ];
            }
        }

        $buyer = is_array($raw['buyer'] ?? null) ? $raw['buyer'] : [];
        $buyerSafe = [
            'id_present' => isset($buyer['id']) && $buyer['id'] !== '',
            'keys' => array_values(array_keys($buyer)),
            'has_billing_info' => isset($buyer['billing_info']) && is_array($buyer['billing_info']),
        ];

        $shipping = is_array($raw['shipping'] ?? null) ? $raw['shipping'] : [];

        return [
            'top_keys' => array_values(array_keys($raw)),
            'id' => $raw['id'] ?? null,
            'pack_id' => $raw['pack_id'] ?? null,
            'status' => $raw['status'] ?? null,
            'status_detail' => $raw['status_detail'] ?? null,
            'date_created' => $raw['date_created'] ?? null,
            'date_closed' => $raw['date_closed'] ?? null,
            'currency_id' => $raw['currency_id'] ?? null,
            'total_amount' => $raw['total_amount'] ?? null,
            'paid_amount' => $raw['paid_amount'] ?? null,
            'buying_mode' => $raw['buying_mode'] ?? null,
            'tags' => is_array($raw['tags'] ?? null) ? array_values($raw['tags']) : [],
            'context' => is_array($raw['context'] ?? null) ? self::stripPiiRecursive($raw['context']) : null,
            'order_request' => is_array($raw['order_request'] ?? null) ? self::stripPiiRecursive($raw['order_request']) : null,
            'fulfilled' => $raw['fulfilled'] ?? null,
            'taxes' => is_array($raw['taxes'] ?? null) ? self::stripPiiRecursive($raw['taxes']) : null,
            'coupon' => is_array($raw['coupon'] ?? null) ? self::stripPiiRecursive($raw['coupon']) : null,
            'mediations' => is_array($raw['mediations'] ?? null) ? count($raw['mediations']) : 0,
            'shipping' => [
                'id' => $shipping['id'] ?? null,
                'keys' => array_values(array_keys($shipping)),
            ],
            'buyer' => $buyerSafe,
            'order_items' => $orderItems,
            'payments' => $payments,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function sanitizeBillingInfoPayload(array $raw): array
    {
        $bi = is_array($raw['billing_info'] ?? null) ? $raw['billing_info'] : $raw;
        $additionalInfoTypes = [];
        if (isset($bi['additional_info']) && is_array($bi['additional_info'])) {
            foreach ($bi['additional_info'] as $entry) {
                if (is_array($entry) && isset($entry['type'])) {
                    $additionalInfoTypes[] = (string) $entry['type'];
                }
            }
        }

        return [
            'top_keys' => array_values(array_keys($raw)),
            'billing_info_keys' => array_values(array_keys($bi)),
            'doc_type' => $bi['doc_type'] ?? null,
            'additional_info_types' => array_values(array_unique($additionalInfoTypes)),
            'invoicing_type' => $bi['invoicing_type'] ?? $raw['invoicing_type'] ?? null,
            'buyer_type' => $bi['buyer_type'] ?? $raw['buyer_type'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function sanitizeShipmentPayload(array $raw): array
    {
        $opt = is_array($raw['shipping_option'] ?? null) ? $raw['shipping_option'] : [];
        $lead = is_array($raw['lead_time'] ?? null) ? $raw['lead_time'] : [];

        return [
            'top_keys' => array_values(array_keys($raw)),
            'id' => $raw['id'] ?? null,
            'status' => $raw['status'] ?? null,
            'substatus' => $raw['substatus'] ?? null,
            'mode' => $raw['mode'] ?? null,
            'logistic_type' => $raw['logistic_type'] ?? ($raw['logistic']['type'] ?? null),
            'tags' => is_array($raw['tags'] ?? null) ? array_values($raw['tags']) : [],
            'order_cost' => $raw['order_cost'] ?? null,
            'base_cost' => $raw['base_cost'] ?? null,
            'cost_components' => is_array($raw['cost_components'] ?? null) ? self::stripPiiRecursive($raw['cost_components']) : null,
            'shipping_option' => [
                'shipping_method_id' => $opt['shipping_method_id'] ?? null,
                'cost' => $opt['cost'] ?? null,
                'list_cost' => $opt['list_cost'] ?? null,
                'currency_id' => $opt['currency_id'] ?? null,
            ],
            'lead_time' => [
                'cost' => $lead['cost'] ?? null,
                'list_cost' => $lead['list_cost'] ?? null,
                'currency_id' => $lead['currency_id'] ?? null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function sanitizeShipmentCostsPayload(array $raw): array
    {
        $senders = [];
        if (isset($raw['senders']) && is_array($raw['senders'])) {
            foreach ($raw['senders'] as $s) {
                if (! is_array($s)) {
                    continue;
                }
                $senders[] = [
                    'cost' => $s['cost'] ?? null,
                    'save' => $s['save'] ?? null,
                    'compensation' => $s['compensation'] ?? null,
                    'compensations' => is_array($s['compensations'] ?? null) ? self::stripPiiRecursive($s['compensations']) : null,
                    'discounts' => is_array($s['discounts'] ?? null) ? self::stripPiiRecursive($s['discounts']) : null,
                    'keys' => array_values(array_keys($s)),
                ];
            }
        }

        $receiver = is_array($raw['receiver'] ?? null) ? $raw['receiver'] : [];

        return [
            'top_keys' => array_values(array_keys($raw)),
            'gross_amount' => $raw['gross_amount'] ?? null,
            'receiver' => [
                'cost' => $receiver['cost'] ?? null,
                'save' => $receiver['save'] ?? null,
                'discounts' => is_array($receiver['discounts'] ?? null) ? self::stripPiiRecursive($receiver['discounts']) : null,
            ],
            'senders' => $senders,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function sanitizeBillingOrderDetailsPayload(array $raw): array
    {
        $rows = [];
        $sourceRows = is_array($raw['results'] ?? null) ? $raw['results'] : (is_array($raw['data'] ?? null) ? $raw['data'] : []);

        foreach ($sourceRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rows[] = self::stripPiiRecursive($row);
        }

        return [
            'top_keys' => array_values(array_keys($raw)),
            'results_count' => count($rows),
            'results' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function sanitizeItemPayload(array $raw): array
    {
        $ship = is_array($raw['shipping'] ?? null) ? $raw['shipping'] : [];

        return [
            'id' => $raw['id'] ?? null,
            'status' => $raw['status'] ?? null,
            'price' => $raw['price'] ?? null,
            'base_price' => $raw['base_price'] ?? null,
            'original_price' => $raw['original_price'] ?? null,
            'currency_id' => $raw['currency_id'] ?? null,
            'buying_mode' => $raw['buying_mode'] ?? null,
            'listing_type_id' => $raw['listing_type_id'] ?? null,
            'catalog_listing' => $raw['catalog_listing'] ?? null,
            'catalog_product_id' => $raw['catalog_product_id'] ?? null,
            'channels' => is_array($raw['channels'] ?? null) ? array_values($raw['channels']) : [],
            'tags' => is_array($raw['tags'] ?? null) ? array_values($raw['tags']) : [],
            'shipping' => [
                'mode' => $ship['mode'] ?? null,
                'free_shipping' => $ship['free_shipping'] ?? null,
                'logistic_type' => $ship['logistic_type'] ?? null,
            ],
        ];
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    public static function stripPiiRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $k => $v) {
            $keyLower = is_string($k) ? strtolower($k) : '';
            if ($keyLower !== '' && in_array($keyLower, self::PII_KEYS, true)) {
                $out[$k] = '[REDACTED]';

                continue;
            }
            $out[$k] = self::stripPiiRecursive($v);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $localData
     * @param  array<string, mixed>  $api
     * @return array<string, mixed>
     */
    public static function buildEvidenceSummary(array $localData, array $api): array
    {
        $apiOrder = is_array($api['order']['sanitized'] ?? null) ? $api['order']['sanitized'] : [];
        $localOrderRaw = is_array($localData['order']['raw_sanitized'] ?? null) ? $localData['order']['raw_sanitized'] : [];
        $orderSource = $apiOrder !== [] ? $apiOrder : $localOrderRaw;

        $tags = is_array($orderSource['tags'] ?? null) ? $orderSource['tags'] : [];
        $flows = is_array($orderSource['context']['flows'] ?? null) ? $orderSource['context']['flows'] : [];
        $channel = $orderSource['context']['channel'] ?? null;

        $firstItem = is_array($orderSource['order_items'][0] ?? null) ? $orderSource['order_items'][0] : [];
        $saleFee = $firstItem['sale_fee'] ?? null;
        $unitPrice = $firstItem['unit_price'] ?? null;
        $fullUnitPrice = $firstItem['full_unit_price'] ?? null;
        $totalAmount = $orderSource['total_amount'] ?? null;
        $paidAmount = $orderSource['paid_amount'] ?? null;

        $shipCosts = is_array($api['shipment_costs']['sanitized'] ?? null) ? $api['shipment_costs']['sanitized'] : [];
        $senderCost = $shipCosts['senders'][0]['cost'] ?? null;

        $billing = is_array($api['billing_order_details']['sanitized'] ?? null) ? $api['billing_order_details']['sanitized'] : [];
        $billingResultsCount = $billing['results_count'] ?? null;

        return [
            'order_tags' => $tags,
            'context_channel' => $channel,
            'context_flows' => $flows,
            'total_amount' => $totalAmount,
            'paid_amount' => $paidAmount,
            'order_item_unit_price' => $unitPrice,
            'order_item_full_unit_price' => $fullUnitPrice,
            'order_item_sale_fee' => $saleFee,
            'item_published_price' => $api['item']['sanitized']['price'] ?? null,
            'shipment_sender_cost_api' => $senderCost,
            'billing_order_details_results_count' => $billingResultsCount,
            'local_financial_events_count' => count($localData['financial_events'] ?? []),
            'has_local_reconciliation' => ($localData['reconciliation'] ?? null) !== null,
        ];
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmpty(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (is_scalar($c) && trim((string) $c) !== '') {
                return trim((string) $c);
            }
        }

        return null;
    }
}

// Ejecución CLI directa únicamente si se invoca como script principal
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $opts = getopt('', [
        'app-root:',
        'order-id::',
        'account-id::',
        'shipping-id::',
        'max-seconds::',
        'output::',
        'skip-api',
    ]);

    $appRoot = isset($opts['app-root']) ? rtrim((string) $opts['app-root'], "/\\") : getcwd();
    $orderId = isset($opts['order-id']) && trim((string) $opts['order-id']) !== '' ? trim((string) $opts['order-id']) : '2000020071514656';
    $accountId = isset($opts['account-id']) && ctype_digit((string) $opts['account-id']) ? (int) $opts['account-id'] : 1;
    $shippingId = isset($opts['shipping-id']) && trim((string) $opts['shipping-id']) !== '' ? trim((string) $opts['shipping-id']) : null;
    $maxSeconds = isset($opts['max-seconds']) && ctype_digit((string) $opts['max-seconds']) ? (int) $opts['max-seconds'] : 30;
    $outputPath = isset($opts['output']) ? trim((string) $opts['output']) : null;
    $skipApi = array_key_exists('skip-api', $opts);

    if (! is_file($appRoot.'/vendor/autoload.php') || ! is_file($appRoot.'/bootstrap/app.php')) {
        fwrite(STDERR, "ERROR: No se encontró Laravel en {$appRoot}\n");
        exit(1);
    }

    if ($outputPath !== null && $outputPath !== '') {
        $check = ReventaOrderReadOnlyDiagnostic::validateOutputPath($outputPath, $appRoot);
        if (! $check['ok']) {
            fwrite(STDERR, "ERROR: {$check['error']}\n");
            exit(1);
        }
    }

    require $appRoot.'/vendor/autoload.php';
    $app = require $appRoot.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();

    $db = \Illuminate\Support\Facades\DB::class;
    $schema = \Illuminate\Support\Facades\Schema::class;

    // 1) Lectura estrictamente SELECT de BD local (buscando por order_id para validar pertenencia de cuenta)
    $orderModel = \App\Models\MeliOrder::query()
        ->where('order_id', $orderId)
        ->first();

    $localData = [
        'order_found' => $orderModel !== null,
        'order' => null,
        'items' => [],
        'financial_events' => [],
        'reconciliation' => null,
        'tax_profile' => null,
        'account_token_status' => 'not_checked',
    ];

    if ($orderModel !== null) {
        $raw = is_array($orderModel->raw) ? $orderModel->raw : [];
        $shipRaw = is_array($orderModel->shipping_raw) ? $orderModel->shipping_raw : [];
        $shipCostRaw = is_array($orderModel->seller_shipping_cost_raw) ? $orderModel->seller_shipping_cost_raw : [];
        $sysRaw = is_array($orderModel->syscom_order_raw) ? $orderModel->syscom_order_raw : [];

        $localData['order'] = [
            'id' => (int) $orderModel->id,
            'meli_account_id' => $orderModel->meli_account_id !== null ? (int) $orderModel->meli_account_id : null,
            'order_id' => (string) $orderModel->order_id,
            'pack_id' => $orderModel->pack_id,
            'shipping_id' => $orderModel->shipping_id,
            'status' => $orderModel->status,
            'shipping_status' => $orderModel->shipping_status,
            'shipping_substatus' => $orderModel->shipping_substatus,
            'shipping_mode' => $orderModel->shipping_mode,
            'shipping_logistic_type' => $orderModel->shipping_logistic_type,
            'delivery_type' => $orderModel->delivery_type,
            'seller_shipping_cost' => $orderModel->seller_shipping_cost,
            'seller_shipping_cost_source' => $orderModel->seller_shipping_cost_source,
            'seller_shipping_cost_synced_at' => $orderModel->seller_shipping_cost_synced_at?->toIso8601String(),
            'seller_shipping_cost_raw_sanitized' => $shipCostRaw !== [] ? ReventaOrderReadOnlyDiagnostic::sanitizeShipmentCostsPayload($shipCostRaw) : null,
            'syscom_order_folio' => $orderModel->syscom_order_folio,
            'syscom_order_cancelled_at' => $orderModel->syscom_order_cancelled_at?->toIso8601String(),
            'syscom_totales' => is_array($sysRaw['totales'] ?? null) ? $sysRaw['totales'] : null,
            'syscom_resumen_moneda' => $sysRaw['resumen']['moneda'] ?? ($sysRaw['moneda'] ?? null),
            'syscom_resumen_tipo_cambio' => $sysRaw['resumen']['tipo_cambio'] ?? ($sysRaw['tipo_cambio'] ?? null),
            'created_at' => $orderModel->created_at?->toIso8601String(),
            'raw_sanitized' => $raw !== [] ? ReventaOrderReadOnlyDiagnostic::sanitizeOrderPayload($raw) : null,
            'shipping_raw_sanitized' => $shipRaw !== [] ? ReventaOrderReadOnlyDiagnostic::sanitizeShipmentPayload($shipRaw) : null,
        ];

        if ((int) ($orderModel->meli_account_id ?? 0) === $accountId) {
            $localData['items'] = $db::table('meli_order_items')
                ->where('meli_order_id', $orderModel->id)
                ->get(['id', 'item_id', 'sku', 'title', 'quantity', 'unit_price'])
                ->map(static fn ($r) => (array) $r)
                ->all();

            if ($schema::hasTable('financial_source_events')) {
                $localData['financial_events'] = $db::table('financial_source_events')
                    ->where('meli_account_id', $accountId)
                    ->where(function ($q) use ($orderModel, $orderId): void {
                        $q->where('meli_order_id', $orderModel->id)
                            ->orWhere('order_id', $orderId);
                    })
                    ->orderBy('id')
                    ->get([
                        'id',
                        'source',
                        'event_role',
                        'event_category',
                        'movement_type',
                        'movement_subtype',
                        'amount_cents',
                        'raw_amount_cents',
                        'currency_id',
                        'event_date',
                        'accounting_period',
                        'reconciliation_status',
                        'payload',
                    ])
                    ->map(static function ($r): array {
                        $arr = (array) $r;
                        if (is_string($arr['payload'] ?? null)) {
                            $decoded = json_decode($arr['payload'], true);
                            $arr['payload'] = is_array($decoded) ? ReventaOrderReadOnlyDiagnostic::stripPiiRecursive($decoded) : null;
                        }

                        return $arr;
                    })
                    ->all();
            }

            if ($schema::hasTable('meli_order_financial_reconciliations')) {
                $rec = $db::table('meli_order_financial_reconciliations')
                    ->where('meli_account_id', $accountId)
                    ->where('meli_order_id', $orderModel->id)
                    ->first();
                if ($rec !== null) {
                    $recArr = (array) $rec;
                    if (is_string($recArr['summary_meta'] ?? null)) {
                        $recArr['summary_meta'] = json_decode($recArr['summary_meta'], true);
                    }
                    $localData['reconciliation'] = $recArr;
                }
            }
        }
    }

    if ($schema::hasTable('meli_account_tax_profiles')) {
        $tp = $db::table('meli_account_tax_profiles')
            ->where('meli_account_id', $accountId)
            ->first(['id', 'meli_account_id', 'enabled', 'vat_included_rate', 'vat_withholding_rate', 'income_tax_withholding_rate', 'effective_from']);
        $localData['tax_profile'] = $tp !== null ? (array) $tp : null;
    }

    // 2) Obtener access_token vigente y meli_user_id de la cuenta autorizada sin refrescar jamás
    $accessToken = null;
    $expectedSellerUserId = null;
    $account = \App\Models\MeliAccount::query()->find($accountId);
    if ($account === null) {
        $localData['account_token_status'] = 'account_not_found';
    } else {
        $expectedSellerUserId = filled($account->meli_user_id) ? trim((string) $account->meli_user_id) : null;
        if (! $skipApi) {
            if (! filled($account->access_token)) {
                $localData['account_token_status'] = 'missing_access_token';
            } elseif ($account->expires_at !== null && $account->expires_at->isPast()) {
                $localData['account_token_status'] = 'expired_not_refreshed_readonly';
            } else {
                $localData['account_token_status'] = 'valid';
                $accessToken = (string) $account->access_token;
            }
        }
    }

    $diagnostic = new ReventaOrderReadOnlyDiagnostic(maxSeconds: $maxSeconds);
    $report = $diagnostic->run(
        orderId: $orderId,
        accountId: $accountId,
        shippingId: $shippingId,
        accessToken: $accessToken,
        skipApi: $skipApi || $accessToken === null,
        localData: $localData,
        expectedSellerUserId: $expectedSellerUserId,
    );

    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

    if ($outputPath !== null && $outputPath !== '') {
        $oldUmask = umask(0077);
        $fh = @fopen($outputPath, 'xb');
        umask($oldUmask);
        if ($fh === false) {
            fwrite(STDERR, "ERROR: No se pudo crear {$outputPath} de forma exclusiva.\n");
            exit(1);
        }
        fwrite($fh, $json);
        fclose($fh);
        fwrite(STDOUT, "Diagnóstico guardado en {$outputPath}\n");
    } else {
        fwrite(STDOUT, $json);
    }
}
