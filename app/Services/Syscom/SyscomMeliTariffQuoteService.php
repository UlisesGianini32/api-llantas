<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use Illuminate\Support\Facades\Http;

/**
 * Cotizador GET-only de tarifas Mercado Libre México para publicaciones SYSCOM.
 *
 * - Nunca renueva tokens OAuth ni envía PUT/POST/DELETE.
 * - Siempre utiliza quantity=1 en listing_prices (1 unidad vendida de la publicación).
 * - No interpreta datos faltantes como cero y no duplica cargos incluidos dentro de sale_fee_amount.
 * - HTTP 200 por sí solo NO basta: exige moneda MXN, listing_type exacto, billable_weight > 0 y
 *   correspondencia verificada con el escenario de envío antes de marcar VERIFIED.
 */
class SyscomMeliTariffQuoteService
{
    private const API_BASE_URL = 'https://api.mercadolibre.com';

    private int $consecutiveHttpErrors = 0;

    public function __construct(
        private readonly SyscomTieredProfitConfig $config,
        private readonly SyscomReadOnlyStateReader $readOnlyReader,
    ) {}

    public function resetCircuitBreaker(): void
    {
        $this->consecutiveHttpErrors = 0;
    }

    public function isCircuitOpen(): bool
    {
        return $this->consecutiveHttpErrors >= $this->config->maxConsecutiveHttpErrors();
    }

    public function cacheKeyFor(
        int $meliAccountId,
        string $mlm,
        float $candidatePrice,
        bool $freeShipping,
        string $categoryId,
        string $listingTypeId,
        string $logisticType
    ): string {
        $priceCents = (int) round($candidatePrice * 100);
        $fs = $freeShipping ? '1' : '0';

        return sprintf(
            'syscom:tariff-quote:%d:%s:%d:%s:%s:%s:%s',
            $meliAccountId,
            trim($mlm),
            $priceCents,
            $fs,
            trim($categoryId),
            trim($listingTypeId),
            trim($logisticType)
        );
    }

    /**
     * Recupera una cotización previamente validada desde caché en modo SOLO LECTURA (para uso operativo sin HTTP).
     *
     * @return ?array<string, mixed>
     */
    public function readCachedVerifiedQuote(
        int $meliAccountId,
        string $mlm,
        float $candidatePrice,
        bool $freeShipping,
        string $categoryId,
        string $listingTypeId,
        string $logisticType,
        ?int $nowTimestamp = null
    ): ?array {
        $key = $this->cacheKeyFor(
            $meliAccountId,
            $mlm,
            $candidatePrice,
            $freeShipping,
            $categoryId,
            $listingTypeId,
            $logisticType
        );

        $res = $this->readOnlyReader->readCacheEntry($key, $nowTimestamp);
        if (! $res['found'] || ! is_array($res['value'])) {
            return null;
        }

        if (($res['value']['verification_status'] ?? null) !== 'VERIFIED') {
            return null;
        }

        return $res['value'];
    }

    /**
     * Cotiza tarifas reales GET-only para una publicación y precio candidato específicos.
     *
     * @param  array{
     *   meli_account_id: int,
     *   meli_user_id: string,
     *   access_token: string,
     *   mlm: string,
     *   category_id: string,
     *   listing_type_id: string,
     *   currency_id: string,
     *   shipping_mode: ?string,
     *   logistic_type: ?string,
     *   condition?: ?string,
     *   dimensions?: ?string
     * }  $pub
     * @return array{
     *   verified: bool,
     *   verification_status: string,
     *   reasons: list<string>,
     *   candidate_price: float,
     *   free_shipping: bool,
     *   sale_fee_amount: ?float,
     *   percentage_fee: ?float,
     *   fixed_fee_info: ?float,
     *   financing_addon_info: ?float,
     *   shipping_cost: ?float,
     *   billable_weight: ?float,
     *   ship_http_status: ?int,
     *   lp_http_status: ?int
     * }
     */
    public function quoteLiveReadOnly(
        array $pub,
        float $candidatePrice,
        bool $freeShipping,
        bool $buyerPaidConfirmedByScenario = false
    ): array {
        $price = round($candidatePrice, 2);
        $reasons = [];

        if ($price <= 0.0 || ! is_finite($price)) {
            return $this->unverifiedResult($price, $freeShipping, ['invalid_candidate_price']);
        }

        if ($this->isCircuitOpen()) {
            return $this->unverifiedResult($price, $freeShipping, ['circuit_breaker_open']);
        }

        $token = trim((string) ($pub['access_token'] ?? ''));
        $sellerId = trim((string) ($pub['meli_user_id'] ?? ''));
        $mlm = trim((string) ($pub['mlm'] ?? ''));
        $categoryId = trim((string) ($pub['category_id'] ?? ''));
        $listingTypeId = trim((string) ($pub['listing_type_id'] ?? ''));
        $currencyId = strtoupper(trim((string) ($pub['currency_id'] ?? '')));
        $shippingMode = $this->nullableString($pub['shipping_mode'] ?? null);
        $logisticType = $this->nullableString($pub['logistic_type'] ?? null);

        if ($token === '' || $sellerId === '' || $mlm === '') {
            return $this->unverifiedResult($price, $freeShipping, ['missing_account_or_item_identity']);
        }
        if ($categoryId === '' || $listingTypeId === '') {
            return $this->unverifiedResult($price, $freeShipping, ['missing_category_or_listing_type']);
        }
        if ($currencyId !== 'MXN') {
            return $this->unverifiedResult($price, $freeShipping, ['currency_not_mxn']);
        }

        // 1) Cotizar envio + peso facturable
        $shipParams = array_filter([
            'item_id' => $mlm,
            'item_price' => $price,
            'listing_type_id' => $listingTypeId,
            'mode' => $shippingMode,
            'condition' => $this->nullableString($pub['condition'] ?? 'new') ?? 'new',
            'logistic_type' => $logisticType,
            'free_shipping' => $freeShipping ? 'true' : 'false',
            'dimensions' => $this->nullableString($pub['dimensions'] ?? null),
            'verbose' => 'true',
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $shipRes = $this->safeGet($token, '/users/' . rawurlencode($sellerId) . '/shipping_options/free', $shipParams);

        if (in_array($shipRes['status'], [401, 403, 429], true)) {
            return $this->unverifiedResult(
                $price,
                $freeShipping,
                ['ship_http_' . $shipRes['status']],
                shipHttpStatus: $shipRes['status']
            );
        }

        $shipCur = strtoupper((string) data_get($shipRes['json'], 'coverage.all_country.currency_id', ''));
        $shipCostRaw = data_get($shipRes['json'], 'coverage.all_country.list_cost');
        $bwRaw = data_get($shipRes['json'], 'coverage.all_country.billable_weight');

        $shipCost = is_numeric($shipCostRaw) ? round((float) $shipCostRaw, 2) : null;
        $bw = (is_numeric($bwRaw) && (float) $bwRaw > 0.0) ? (float) $bwRaw : null;

        if (! $shipRes['ok']) {
            $reasons[] = 'ship_http_' . $shipRes['status'];
        }
        if ($shipCur !== 'MXN') {
            $reasons[] = 'ship_currency_mismatch';
        }
        if ($shipCost === null || $shipCost < 0.0) {
            $reasons[] = 'ship_cost_missing';
        }
        if ($bw === null) {
            $reasons[] = 'billable_weight_invalid';
        }

        // 2) Cotizar comision en listing_prices con quantity=1 SIEMPRE
        $lpParams = array_filter([
            'price' => $price,
            'category_id' => $categoryId,
            'currency_id' => 'MXN',
            'listing_type_id' => $listingTypeId,
            'logistic_type' => $logisticType,
            'shipping_modes' => $shippingMode,
            'billable_weight' => $bw,
            'quantity' => 1,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $lpRes = $this->safeGet($token, '/sites/MLM/listing_prices', $lpParams);

        if (in_array($lpRes['status'], [401, 403, 429], true)) {
            return $this->unverifiedResult(
                $price,
                $freeShipping,
                array_values(array_unique(array_merge($reasons, ['lp_http_' . $lpRes['status']]))),
                shippingCost: $shipCost,
                billableWeight: $bw,
                shipHttpStatus: $shipRes['status'],
                lpHttpStatus: $lpRes['status']
            );
        }

        $entry = $this->extractListingPriceEntry($lpRes['json'], $listingTypeId);
        $saleFeeRaw = $entry['sale_fee_amount'] ?? null;
        $saleFee = is_numeric($saleFeeRaw) ? round((float) $saleFeeRaw, 2) : null;
        $pctFeeRaw = data_get($entry, 'sale_fee_details.percentage_fee');
        $fixedFeeRaw = data_get($entry, 'sale_fee_details.fixed_fee');
        $finAddonRaw = data_get($entry, 'sale_fee_details.financing_add_on_fee');
        $lpCur = strtoupper(trim((string) ($entry['currency_id'] ?? '')));
        $lpLt = trim((string) ($entry['listing_type_id'] ?? ''));

        if (! $lpRes['ok']) {
            $reasons[] = 'lp_http_' . $lpRes['status'];
        }
        if ($saleFee === null || $saleFee < 0.0) {
            $reasons[] = 'sale_fee_missing';
        }
        if ($lpLt !== '' && $lpLt !== $listingTypeId) {
            $reasons[] = 'listing_type_mismatch';
        }
        if ($lpCur !== '' && $lpCur !== 'MXN') {
            $reasons[] = 'lp_currency_mismatch';
        }
        if (! $freeShipping && ! $buyerPaidConfirmedByScenario) {
            // /shipping_options/free cotiza envio gratis; sin confirmacion explicita de escenario buyer-paid -> UNVERIFIED
            $reasons[] = 'buyer_paid_shipping_unverified';
        }

        $verified = $reasons === [];

        return [
            'verified' => $verified,
            'verification_status' => $verified ? 'VERIFIED' : 'UNVERIFIED',
            'reasons' => $reasons,
            'candidate_price' => $price,
            'free_shipping' => $freeShipping,
            'sale_fee_amount' => $saleFee,
            'percentage_fee' => is_numeric($pctFeeRaw) ? (float) $pctFeeRaw : null,
            'fixed_fee_info' => is_numeric($fixedFeeRaw) ? round((float) $fixedFeeRaw, 2) : null,
            'financing_addon_info' => is_numeric($finAddonRaw) ? (float) $finAddonRaw : null,
            'shipping_cost' => $shipCost,
            'billable_weight' => $bw,
            'ship_http_status' => $shipRes['status'],
            'lp_http_status' => $lpRes['status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, status: int, json: mixed}
     */
    private function safeGet(string $token, string $path, array $params): array
    {
        $url = self::API_BASE_URL . '/' . ltrim($path, '/');
        $sleepMs = $this->config->rateLimitSleepMs();

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }

            try {
                $resp = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(15)
                    ->get($url, $params);
                $status = $resp->status();

                if ($status === 429) {
                    $this->consecutiveHttpErrors++;
                    if ($attempt < 2 && ! $this->isCircuitOpen()) {
                        $retryAfter = (int) ($resp->header('Retry-After') ?: 2);
                        if ($sleepMs > 0) {
                            sleep(min(10, max(1, $retryAfter)));
                        }
                        continue;
                    }

                    return ['ok' => false, 'status' => 429, 'json' => null];
                }

                if ($status >= 200 && $status < 300) {
                    $this->consecutiveHttpErrors = 0;

                    return ['ok' => true, 'status' => $status, 'json' => $resp->json()];
                }

                $this->consecutiveHttpErrors++;

                return ['ok' => false, 'status' => $status, 'json' => null];
            } catch (\Throwable) {
                $this->consecutiveHttpErrors++;
                if ($attempt < 2 && ! $this->isCircuitOpen()) {
                    continue;
                }

                return ['ok' => false, 'status' => -1, 'json' => null];
            }
        }

        return ['ok' => false, 'status' => -1, 'json' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractListingPriceEntry(mixed $payload, string $listingTypeId): array
    {
        if (! is_array($payload)) {
            return [];
        }

        if (array_key_exists('sale_fee_amount', $payload)) {
            return $payload;
        }

        $entries = is_array($payload['listing_prices'] ?? null) ? $payload['listing_prices'] : $payload;
        foreach ($entries as $entry) {
            if (is_array($entry) && (string) ($entry['listing_type_id'] ?? '') === $listingTypeId) {
                return $entry;
            }
        }

        return [];
    }

    private function nullableString(mixed $value): ?string
    {
        $s = trim((string) ($value ?? ''));

        return $s !== '' ? $s : null;
    }

    /**
     * @param  list<string>  $reasons
     * @return array<string, mixed>
     */
    private function unverifiedResult(
        float $price,
        bool $freeShipping,
        array $reasons,
        ?float $shippingCost = null,
        ?float $billableWeight = null,
        ?int $shipHttpStatus = null,
        ?int $lpHttpStatus = null
    ): array {
        return [
            'verified' => false,
            'verification_status' => 'UNVERIFIED',
            'reasons' => $reasons,
            'candidate_price' => $price,
            'free_shipping' => $freeShipping,
            'sale_fee_amount' => null,
            'percentage_fee' => null,
            'fixed_fee_info' => null,
            'financing_addon_info' => null,
            'shipping_cost' => $shippingCost,
            'billable_weight' => $billableWeight,
            'ship_http_status' => $shipHttpStatus,
            'lp_http_status' => $lpHttpStatus,
        ];
    }
}
