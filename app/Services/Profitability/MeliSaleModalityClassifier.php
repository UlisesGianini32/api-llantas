<?php

namespace App\Services\Profitability;

use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;

/**
 * Clasifica de forma determinística y de solo lectura la modalidad de venta de una orden ML:
 * - conventional: venta tradicional 3P (comisión y envío descontados sobre venta bruta).
 * - reventa: venta modalidad REVENTA de Mercado Libre (ingreso del vendedor ya neto de comisión/envío a cargo de ML).
 * - pending_classification: señales ambiguas o contradictorias sin marcador verificable de la API.
 *
 * Regla de integridad (H6):
 * Jamás usa el SKU, el RFC ni una diferencia aislada de importes como único criterio de identificación.
 */
class MeliSaleModalityClassifier
{
    public const MODALITY_CONVENTIONAL = 'conventional';

    public const MODALITY_REVENTA = 'reventa';

    public const MODALITY_PENDING_CLASSIFICATION = 'pending_classification';

    /** @var list<string> */
    private const EXPLICIT_REVENTA_TOKENS = [
        'reventa',
        'resale',
        'meli_resale',
        'ml_resale',
        'meli_reventa',
        'ml_reventa',
        'b2b_resale',
        'marketplace_resale',
        'first_party_resale',
        '1p_resale',
        'reseller_meli',
    ];

    /** @var list<string> */
    private const AMBIGUOUS_RESALE_ADJACENT_TOKENS = [
        'b2b',
        '1p',
        'first_party',
        'wholesale_resale',
    ];

    /**
     * @return array{
     *   modality: string,
     *   label: string,
     *   source: string,
     *   revenue_basis: string,
     *   revenue_basis_label: string,
     *   listing_price: ?float,
     *   buyer_paid_amount: ?float,
     *   seller_revenue: float,
     *   ml_borne_commission: ?float,
     *   ml_borne_shipping: ?float,
     *   charges_included_in_seller_revenue: bool,
     *   shipping_borne_by_ml: bool,
     *   signals: list<string>
     * }
     */
    public function classify(
        MeliOrder $order,
        ?MeliOrderFinancialReconciliation $reconciliation = null,
        ?float $resolvedGrossSale = null,
    ): array {
        $raw = is_array($order->raw) ? $order->raw : [];
        $shippingRaw = is_array($order->shipping_raw) ? $order->shipping_raw : [];
        $recMeta = is_array($reconciliation?->summary_meta) ? $reconciliation->summary_meta : [];

        $sellerRevenue = $resolvedGrossSale ?? $this->resolveBaseOrderAmount($order, $raw);
        $listingPrice = $this->extractListingPrice($raw, $order);
        $buyerPaidAmount = $this->extractBuyerPaidAmount($raw);
        $mlBorneCommission = $this->extractMlBorneCommission($raw);
        $mlBorneShipping = $this->extractMlBorneShipping($raw);

        $signals = [];
        $explicitSource = null;

        // 1. Señales verificables directas de la API de órdenes / contexto / tags / metadatos estructurados
        $orderTags = $this->normalizeStringList($raw['tags'] ?? []);
        foreach ($orderTags as $tag) {
            if (in_array($tag, self::EXPLICIT_REVENTA_TOKENS, true)) {
                $signals[] = "order_tag:{$tag}";
                $explicitSource ??= 'api_order_tags';
            }
        }

        $contextFlows = $this->normalizeStringList(data_get($raw, 'context.flows', []));
        foreach ($contextFlows as $flow) {
            if (in_array($flow, self::EXPLICIT_REVENTA_TOKENS, true)) {
                $signals[] = "context_flow:{$flow}";
                $explicitSource ??= 'api_context_flows';
            }
        }

        foreach ([
            'context.channel' => 'api_context_channel',
            'sale_modality' => 'api_sale_modality',
            'modality' => 'api_sale_modality',
            'order_type' => 'api_order_type',
            'business_model' => 'api_business_model',
            'commercial_model' => 'api_business_model',
        ] as $path => $srcName) {
            $val = $this->normalizeScalar(data_get($raw, $path));
            if ($val === 'pending_classification') {
                return $this->buildResult(
                    modality: self::MODALITY_PENDING_CLASSIFICATION,
                    source: 'explicit_pending_classification',
                    listingPrice: $listingPrice,
                    buyerPaidAmount: $buyerPaidAmount,
                    sellerRevenue: $sellerRevenue,
                    mlBorneCommission: $mlBorneCommission,
                    mlBorneShipping: $mlBorneShipping,
                    signals: ["{$path}:pending_classification"],
                );
            }
            if ($val !== '' && in_array($val, self::EXPLICIT_REVENTA_TOKENS, true)) {
                $signals[] = "{$path}:{$val}";
                $explicitSource ??= $srcName;
            }
        }

        if (($raw['is_resale'] ?? false) === true || ($raw['is_reventa'] ?? false) === true) {
            $signals[] = 'order_flag:reventa';
            $explicitSource ??= 'api_order_flag';
        }

        $resaleDetails = is_array($raw['resale_details'] ?? null)
            ? $raw['resale_details']
            : (is_array($raw['reventa_details'] ?? null) ? $raw['reventa_details'] : null);
        if ($resaleDetails !== null && $resaleDetails !== []) {
            $signals[] = 'order_resale_details';
            $explicitSource ??= 'api_resale_details';
        }

        $shippingTags = $this->normalizeStringList($shippingRaw['tags'] ?? []);
        foreach ($shippingTags as $sTag) {
            if (in_array($sTag, self::EXPLICIT_REVENTA_TOKENS, true)) {
                $signals[] = "shipping_tag:{$sTag}";
                $explicitSource ??= 'api_shipping_tags';
            }
        }

        if (($recMeta['sale_modality'] ?? null) === self::MODALITY_REVENTA) {
            $signals[] = 'reconciliation_meta:reventa';
            $explicitSource ??= 'ml_billing_reconciliation';
        }

        if ($explicitSource !== null) {
            return $this->buildResult(
                modality: self::MODALITY_REVENTA,
                source: $explicitSource,
                listingPrice: $listingPrice,
                buyerPaidAmount: $buyerPaidAmount,
                sellerRevenue: $sellerRevenue,
                mlBorneCommission: $mlBorneCommission,
                mlBorneShipping: $mlBorneShipping,
                signals: array_values(array_unique($signals)),
            );
        }

        // 2. Detección de ambigüedad (sin marcador verificable de REVENTA, pero con señales contradictorias
        //    que impiden clasificarla con seguridad como convencional).
        $hasBillingCommission = $reconciliation !== null && $reconciliation->commission_net_cents !== null && $reconciliation->commission_net_cents > 0;
        $hasPositiveSaleFee = $this->hasPositiveSaleFee($raw);
        $hasExplicitZeroSaleFee = $this->hasExplicitZeroSaleFee($raw);
        $hasAdjacentToken = $this->hasAnyToken($orderTags, self::AMBIGUOUS_RESALE_ADJACENT_TOKENS)
            || $this->hasAnyToken($contextFlows, self::AMBIGUOUS_RESALE_ADJACENT_TOKENS);

        $hasSubstantialPaidDifference = $buyerPaidAmount !== null
            && $sellerRevenue > 0
            && ($buyerPaidAmount - $sellerRevenue) > 1.00;
        $hasSubstantialListingDifference = $listingPrice !== null
            && $sellerRevenue > 0
            && ($listingPrice - $sellerRevenue) > 1.00;

        if (! $hasBillingCommission && ! $hasPositiveSaleFee) {
            $ambiguousSignals = [];

            if ($hasAdjacentToken) {
                $ambiguousSignals[] = 'adjacent_b2b_or_1p_token_without_reventa_confirmation';
            }

            // sale_fee === 0 explícito en API + diferencia estructural respecto a precio de publicación o pago comprador
            // (nunca por diferencia de importes sola, siempre combinada con sale_fee === 0 explícito en API)
            if ($hasExplicitZeroSaleFee && ($hasSubstantialPaidDifference || $hasSubstantialListingDifference)) {
                $ambiguousSignals[] = 'explicit_zero_sale_fee_with_price_divergence';
            }

            if ($ambiguousSignals !== []) {
                return $this->buildResult(
                    modality: self::MODALITY_PENDING_CLASSIFICATION,
                    source: 'ambiguous_api_signals',
                    listingPrice: $listingPrice,
                    buyerPaidAmount: $buyerPaidAmount,
                    sellerRevenue: $sellerRevenue,
                    mlBorneCommission: $mlBorneCommission,
                    mlBorneShipping: $mlBorneShipping,
                    signals: $ambiguousSignals,
                );
            }
        }

        // 3. Venta convencional por defecto (total compatibilidad histórica)
        return $this->buildResult(
            modality: self::MODALITY_CONVENTIONAL,
            source: $hasBillingCommission || $hasPositiveSaleFee ? 'conventional_api_charges' : 'conventional_default',
            listingPrice: $listingPrice,
            buyerPaidAmount: $buyerPaidAmount,
            sellerRevenue: $sellerRevenue,
            mlBorneCommission: null,
            mlBorneShipping: null,
            signals: [],
        );
    }

    /**
     * @param  list<string>  $signals
     * @return array<string, mixed>
     */
    private function buildResult(
        string $modality,
        string $source,
        ?float $listingPrice,
        ?float $buyerPaidAmount,
        float $sellerRevenue,
        ?float $mlBorneCommission,
        ?float $mlBorneShipping,
        array $signals,
    ): array {
        $isReventa = $modality === self::MODALITY_REVENTA;

        $label = match ($modality) {
            self::MODALITY_REVENTA => 'Reventa ML',
            self::MODALITY_PENDING_CLASSIFICATION => 'Pendiente clasificación',
            default => 'Convencional',
        };

        $revenueBasis = match ($modality) {
            self::MODALITY_REVENTA => 'seller_net_product_value',
            self::MODALITY_PENDING_CLASSIFICATION => 'unclassified',
            default => 'gross_sale',
        };

        $revenueBasisLabel = match ($modality) {
            self::MODALITY_REVENTA => 'Ingreso neto producto (REVENTA)',
            self::MODALITY_PENDING_CLASSIFICATION => 'Pendiente clasificación',
            default => 'Venta bruta convencional',
        };

        return [
            'modality' => $modality,
            'label' => $label,
            'source' => $source,
            'revenue_basis' => $revenueBasis,
            'revenue_basis_label' => $revenueBasisLabel,
            'listing_price' => $listingPrice,
            'buyer_paid_amount' => $buyerPaidAmount,
            'seller_revenue' => round(max(0.0, $sellerRevenue), 2),
            'ml_borne_commission' => $mlBorneCommission,
            'ml_borne_shipping' => $mlBorneShipping,
            'charges_included_in_seller_revenue' => $isReventa,
            'shipping_borne_by_ml' => $isReventa,
            'signals' => $signals,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function resolveBaseOrderAmount(MeliOrder $order, array $raw): float
    {
        $total = (float) data_get($raw, 'total_amount', 0);
        if ($total <= 0 && $order->relationLoaded('items') && $order->items->isNotEmpty()) {
            $total = (float) $order->items->sum(fn ($i) => ((float) $i->unit_price) * ((int) $i->quantity));
        }

        return round(max(0.0, $total), 2);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function extractListingPrice(array $raw, MeliOrder $order): ?float
    {
        foreach ([
            'resale_details.listing_price',
            'reventa_details.listing_price',
            'listing_price',
        ] as $key) {
            $val = data_get($raw, $key);
            if (is_numeric($val) && (float) $val > 0) {
                return round((float) $val, 2);
            }
        }

        $rawItems = data_get($raw, 'order_items', []);
        if (is_array($rawItems) && $rawItems !== []) {
            $sum = 0.0;
            $found = false;
            foreach ($rawItems as $oi) {
                if (! is_array($oi)) {
                    continue;
                }
                $full = $oi['full_unit_price'] ?? null;
                if (is_numeric($full) && (float) $full > 0) {
                    $qty = max(1, (int) ($oi['quantity'] ?? 1));
                    $sum += ((float) $full) * $qty;
                    $found = true;
                }
            }
            if ($found && $sum > 0) {
                return round($sum, 2);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function extractBuyerPaidAmount(array $raw): ?float
    {
        foreach ([
            'resale_details.buyer_paid_amount',
            'reventa_details.buyer_paid_amount',
            'paid_amount',
        ] as $key) {
            $val = data_get($raw, $key);
            if (is_numeric($val) && (float) $val > 0) {
                return round((float) $val, 2);
            }
        }

        $payments = data_get($raw, 'payments', []);
        if (is_array($payments) && $payments !== []) {
            $sum = 0.0;
            $found = false;
            foreach ($payments as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $status = strtolower(trim((string) ($p['status'] ?? 'approved')));
                if (in_array($status, ['rejected', 'cancelled', 'canceled'], true)) {
                    continue;
                }
                $amt = $p['total_paid_amount'] ?? $p['transaction_amount'] ?? null;
                if (is_numeric($amt) && (float) $amt > 0) {
                    $sum += (float) $amt;
                    $found = true;
                }
            }
            if ($found && $sum > 0) {
                return round($sum, 2);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function extractMlBorneCommission(array $raw): ?float
    {
        foreach ([
            'resale_details.ml_commission',
            'resale_details.commission_amount',
            'reventa_details.ml_commission',
            'reventa_details.commission_amount',
        ] as $key) {
            $val = data_get($raw, $key);
            if (is_numeric($val) && (float) $val >= 0) {
                return round((float) $val, 2);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function extractMlBorneShipping(array $raw): ?float
    {
        foreach ([
            'resale_details.ml_shipping',
            'resale_details.shipping_amount',
            'reventa_details.ml_shipping',
            'reventa_details.shipping_amount',
        ] as $key) {
            $val = data_get($raw, $key);
            if (is_numeric($val) && (float) $val >= 0) {
                return round((float) $val, 2);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function hasPositiveSaleFee(array $raw): bool
    {
        foreach ((array) data_get($raw, 'order_items', []) as $oi) {
            if (is_array($oi) && is_numeric($oi['sale_fee'] ?? null) && (float) $oi['sale_fee'] > 0) {
                return true;
            }
        }
        foreach ((array) data_get($raw, 'payments', []) as $p) {
            if (is_array($p) && is_numeric($p['marketplace_fee'] ?? null) && (float) $p['marketplace_fee'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function hasExplicitZeroSaleFee(array $raw): bool
    {
        $items = (array) data_get($raw, 'order_items', []);
        if ($items === []) {
            return false;
        }

        $sawExplicitZero = false;
        foreach ($items as $oi) {
            if (! is_array($oi)) {
                continue;
            }
            if (! array_key_exists('sale_fee', $oi) || ! is_numeric($oi['sale_fee'])) {
                return false;
            }
            if ((float) $oi['sale_fee'] > 0) {
                return false;
            }
            $sawExplicitZero = true;
        }

        return $sawExplicitZero;
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $out = [];
        foreach ($values as $v) {
            $s = $this->normalizeScalar($v);
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return array_values(array_unique($out));
    }

    private function normalizeScalar(mixed $val): string
    {
        if (! is_scalar($val)) {
            return '';
        }

        return mb_strtolower(trim((string) $val));
    }

    /**
     * @param  list<string>  $haystack
     * @param  list<string>  $needles
     */
    private function hasAnyToken(array $haystack, array $needles): bool
    {
        foreach ($haystack as $token) {
            if (in_array($token, $needles, true)) {
                return true;
            }
        }

        return false;
    }
}
