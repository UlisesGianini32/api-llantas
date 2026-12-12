<?php

namespace App\Services\Profitability;

use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliPublication;
use Illuminate\Support\Facades\Schema;

/**
 * Clasifica de forma determinística y de solo lectura la modalidad de venta de una orden ML:
 * - conventional: venta tradicional 3P (comisión y envío descontados sobre venta bruta).
 * - reventa: venta modalidad REVENTA de Mercado Libre (ingreso del vendedor ya neto de comisión/envío a cargo de ML).
 * - pending_classification: señales ambiguas o contradictorias sin confirmación suficiente.
 *
 * Basado en evidencia real de producción México (pedido 2000020071514656):
 * - Orders: tags=['b2b','catalog',...], context.flows=['catalog','b2b'], buying_mode='buy_equals_pay',
 *   order_items[0].sale_fee=null, payments[0].marketplace_fee=null, total_amount=paid_amount=866.15.
 * - Shipment local/API: order_cost=1128.50 (> total_amount=866.15), shipping_option.list_cost=110.
 * - Item local (corroboración opcional): tags incluye 'resale_enabled' (sin usar nunca item.price actual ni HTTP).
 *
 * Regla de integridad (H6):
 * Jamás usa el SKU, el RFC, b2b aislado, resale_enabled aislado ni una diferencia de importes aislada
 * como único criterio de identificación.
 */
class MeliSaleModalityClassifier
{
    public const MODALITY_CONVENTIONAL = 'conventional';

    public const MODALITY_REVENTA = 'reventa';

    public const MODALITY_PENDING_CLASSIFICATION = 'pending_classification';

    public const CONFIDENCE_CONFIRMED = 'confirmed';

    public const CONFIDENCE_PROBABLE = 'probable';

    public const CONFIDENCE_AMBIGUOUS = 'ambiguous';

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
    private const B2B_TOKENS = [
        'b2b',
    ];

    /** @var list<string> */
    private const AMBIGUOUS_RESALE_ADJACENT_TOKENS = [
        '1p',
        'first_party',
        'wholesale_resale',
    ];

    /** @var ?bool */
    private ?bool $hasMeliPublicationsRawColumn = null;

    public function __construct(
        private readonly bool $allowStaticTagsDefault = true,
    ) {}

    /**
     * @param  array<string, mixed>|null  $localPublicationMeta  Metadatos locales persistidos de la publicación (sin HTTP).
     * @return array{
     *   modality: string,
     *   confidence: string,
     *   label: string,
     *   source: string,
     *   revenue_basis: string,
     *   revenue_basis_label: string,
     *   listing_price: ?float,
     *   order_paid_amount: ?float,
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
        ?array $localPublicationMeta = null,
        ?bool $allowStaticTags = null,
    ): array {
        $useStaticTags = $allowStaticTags ?? $this->allowStaticTagsDefault;
        $raw = is_array($order->raw) ? $order->raw : [];
        $shippingRaw = is_array($order->shipping_raw) ? $order->shipping_raw : [];
        $recMeta = is_array($reconciliation?->summary_meta) ? $reconciliation->summary_meta : [];

        $sellerRevenue = $resolvedGrossSale ?? $this->resolveBaseOrderAmount($order, $raw);
        $listingPrice = $this->extractHistoricalListingPrice($raw, $shippingRaw);
        $orderPaidAmount = $this->extractOrderPaidAmount($raw);
        $explicitBuyerPaidAmount = $this->extractExplicitBuyerPaidAmount($raw);
        $mlBorneCommission = $this->extractMlBorneCommission($raw);
        $mlBorneShipping = $this->extractMlBorneShipping($raw, $shippingRaw);

        $signals = [];
        $explicitSource = null;
        $hasTagOrFlowExplicitReventa = false;

        // 1. Señales explícitas directas de modalidad REVENTA
        $orderTags = $this->normalizeStringList($raw['tags'] ?? []);
        foreach ($orderTags as $tag) {
            if (in_array($tag, self::EXPLICIT_REVENTA_TOKENS, true)) {
                $signals[] = "order_tag:{$tag}";
                $explicitSource ??= 'api_order_tags';
                $hasTagOrFlowExplicitReventa = true;
            }
        }

        // PASO 5.9.1-D (P0-01): reconocer raw.static_tags (ej. ["meli_resale"]) como fuente explícita
        $orderStaticTags = $useStaticTags ? $this->normalizeStringList($raw['static_tags'] ?? []) : [];
        foreach ($orderStaticTags as $staticTag) {
            if (in_array($staticTag, self::EXPLICIT_REVENTA_TOKENS, true)) {
                $signals[] = "order_static_tag:{$staticTag}";
                $explicitSource ??= 'api_order_static_tags';
                $hasTagOrFlowExplicitReventa = true;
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
                    confidence: self::CONFIDENCE_AMBIGUOUS,
                    source: 'explicit_pending_classification',
                    listingPrice: $listingPrice,
                    orderPaidAmount: $orderPaidAmount,
                    buyerPaidAmount: $explicitBuyerPaidAmount,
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

        if (($recMeta['sale_modality'] ?? null) === self::MODALITY_REVENTA && ($recMeta['sale_modality_confidence'] ?? null) === self::CONFIDENCE_CONFIRMED) {
            $signals[] = 'reconciliation_meta:reventa';
            $explicitSource ??= (is_string($recMeta['sale_modality_source'] ?? null) && $recMeta['sale_modality_source'] !== '')
                ? $recMeta['sale_modality_source']
                : 'ml_billing_reconciliation';
        }

        $hasPositiveSaleFee = $this->hasPositiveSaleFee($raw);
        $hasConfirmedBillingReventaResolution = ($recMeta['sale_modality'] ?? null) === self::MODALITY_REVENTA
            && ($recMeta['sale_modality_confidence'] ?? null) === self::CONFIDENCE_CONFIRMED
            && (
                (bool) ($recMeta['has_authoritative_billing'] ?? false)
                || (int) ($recMeta['absorbed_ml_reventa_events_count'] ?? 0) > 0
            );
        $hasExplicitResaleDetails = $resaleDetails !== null && $resaleDetails !== [];

        if ($explicitSource !== null) {
            // PASO 5.9.1-D.1 (P1-01): Cualquier etiqueta explícita Reventa (en tags o static_tags, incluso duplicadas)
            // combinada con sale_fee/marketplace_fee positivo es una contradicción que NO se resuelve por
            // metadata Reventa probable/no confirmada ni por etiquetas duplicadas. Solo evidencia explícita y
            // confiable (resale_details o Billing confirmado) puede resolver la contradicción.
            if (
                $hasTagOrFlowExplicitReventa
                && $hasPositiveSaleFee
                && ! $hasConfirmedBillingReventaResolution
                && ! $hasExplicitResaleDetails
            ) {
                $contradictorySignals = array_values(array_unique(array_merge(
                    $signals,
                    ['contradiction:positive_order_sale_fee'],
                )));

                return $this->buildResult(
                    modality: self::MODALITY_PENDING_CLASSIFICATION,
                    confidence: self::CONFIDENCE_AMBIGUOUS,
                    source: 'contradictory_reventa_signal_and_positive_sale_fee',
                    listingPrice: $listingPrice,
                    orderPaidAmount: $orderPaidAmount,
                    buyerPaidAmount: $explicitBuyerPaidAmount,
                    sellerRevenue: $sellerRevenue,
                    mlBorneCommission: $mlBorneCommission,
                    mlBorneShipping: $mlBorneShipping,
                    signals: $contradictorySignals,
                );
            }

            return $this->buildResult(
                modality: self::MODALITY_REVENTA,
                confidence: self::CONFIDENCE_CONFIRMED,
                source: $explicitSource,
                listingPrice: $listingPrice,
                orderPaidAmount: $orderPaidAmount,
                buyerPaidAmount: $explicitBuyerPaidAmount,
                sellerRevenue: $sellerRevenue,
                mlBorneCommission: $mlBorneCommission,
                mlBorneShipping: $mlBorneShipping,
                signals: array_values(array_unique($signals)),
            );
        }

        // 2. Señales combinadas reales de Mercado Libre México (evidencia pedido 2000020071514656):
        //    - Contexto B2B (tags/static_tags/context.flows contiene 'b2b')
        //    - buying_mode === 'buy_equals_pay'
        //    - Sin comisión positiva al vendedor (sale_fee=null|0 y marketplace_fee=null|0, sin CV positivo en Billing)
        //    - Precio histórico del envío (shipping_raw.order_cost) estrictamente mayor que total_amount
        //    - Corroboración opcional local de publicación (resale_enabled en BD local, sin HTTP)
        $hasBillingCommission = $reconciliation !== null && $reconciliation->commission_net_cents !== null && $reconciliation->commission_net_cents > 0;
        $hasNullOrZeroFees = ! $hasBillingCommission && ! $hasPositiveSaleFee && $this->hasOrderFeeStructureWithoutPositiveFee($raw);
        $hasExplicitZeroSaleFee = $this->hasExplicitZeroSaleFee($raw);

        $hasB2bTag = $this->hasAnyToken($orderTags, self::B2B_TOKENS)
            || $this->hasAnyToken($orderStaticTags, self::B2B_TOKENS);
        $hasB2bFlow = $this->hasAnyToken($contextFlows, self::B2B_TOKENS);
        $hasB2bSignal = $hasB2bTag || $hasB2bFlow;

        $buyingMode = $this->normalizeScalar($raw['buying_mode'] ?? null);
        $isBuyEqualsPay = $buyingMode === 'buy_equals_pay';

        $shipmentOrderCost = $this->extractShipmentOrderCost($shippingRaw, $raw);
        $hasShipmentOrderCostDivergence = $shipmentOrderCost !== null
            && $sellerRevenue > 0
            && ($shipmentOrderCost - $sellerRevenue) > 1.00;

        if ($hasB2bSignal && $hasNullOrZeroFees) {
            // Evaluar corroboración local únicamente en órdenes B2B sin comisión positiva (elimina N+1 en >99% de órdenes)
            $hasLocalResaleEnabled = $this->hasLocalPublicationResaleEnabled($order, $localPublicationMeta);

            $combinedSignals = [];
            if ($hasB2bTag) {
                $combinedSignals[] = 'order_tag:b2b';
            }
            if ($hasB2bFlow) {
                $combinedSignals[] = 'context_flow:b2b';
            }
            if ($isBuyEqualsPay) {
                $combinedSignals[] = 'buying_mode:buy_equals_pay';
            }
            $combinedSignals[] = 'order_fees:null_or_zero';
            if ($hasShipmentOrderCostDivergence) {
                $combinedSignals[] = 'shipment_order_cost_gt_total_amount';
            }
            if ($hasLocalResaleEnabled) {
                $combinedSignals[] = 'local_publication:resale_enabled';
            }

            // 2a. Evidencia combinada B2B observada en producción (2000020071514656: 1128.50 > 866.15 con b2b + sale_fee=null).
            //     Por haberse verificado en un único pedido real, se clasifica como REVENTA PROBABLE (provisional),
            //     evitando doble descuento pero manteniéndola pendiente de conciliación financiera definitiva.
            if ($hasShipmentOrderCostDivergence) {
                return $this->buildResult(
                    modality: self::MODALITY_REVENTA,
                    confidence: self::CONFIDENCE_PROBABLE,
                    source: 'api_b2b_reventa_combined',
                    listingPrice: $listingPrice,
                    orderPaidAmount: $orderPaidAmount,
                    buyerPaidAmount: $explicitBuyerPaidAmount,
                    sellerRevenue: $sellerRevenue,
                    mlBorneCommission: $mlBorneCommission,
                    mlBorneShipping: $mlBorneShipping,
                    signals: $combinedSignals,
                );
            }

            // 2b. Evidencia probable: B2B + buy_equals_pay + sin comisión + publicación local con resale_enabled
            //     (cuando aún no se ha sincronizado shipping_raw.order_cost)
            if ($isBuyEqualsPay && $hasLocalResaleEnabled) {
                return $this->buildResult(
                    modality: self::MODALITY_REVENTA,
                    confidence: self::CONFIDENCE_PROBABLE,
                    source: 'api_b2b_buy_equals_pay_local_resale_enabled',
                    listingPrice: $listingPrice,
                    orderPaidAmount: $orderPaidAmount,
                    buyerPaidAmount: $explicitBuyerPaidAmount,
                    sellerRevenue: $sellerRevenue,
                    mlBorneCommission: $mlBorneCommission,
                    mlBorneShipping: $mlBorneShipping,
                    signals: $combinedSignals,
                );
            }

            // 2c. B2B sin comisión en orden pero SIN divergencia de order_cost ni corroboración resale_enabled:
            //     No asumir automáticamente REVENTA ni aplicar hipótesis 15% convencional -> pending_classification
            return $this->buildResult(
                modality: self::MODALITY_PENDING_CLASSIFICATION,
                confidence: self::CONFIDENCE_AMBIGUOUS,
                source: 'b2b_unconfirmed_reventa',
                listingPrice: $listingPrice,
                orderPaidAmount: $orderPaidAmount,
                buyerPaidAmount: $explicitBuyerPaidAmount,
                sellerRevenue: $sellerRevenue,
                mlBorneCommission: $mlBorneCommission,
                mlBorneShipping: $mlBorneShipping,
                signals: $combinedSignals,
            );
        }

        // 3. Otras señales ambiguas sin confirmación (sin B2B/reventa explícito ni comisión positiva)
        if (! $hasBillingCommission && ! $hasPositiveSaleFee) {
            $ambiguousSignals = [];
            $hasAdjacentToken = $this->hasAnyToken($orderTags, self::AMBIGUOUS_RESALE_ADJACENT_TOKENS)
                || $this->hasAnyToken($orderStaticTags, self::AMBIGUOUS_RESALE_ADJACENT_TOKENS)
                || $this->hasAnyToken($contextFlows, self::AMBIGUOUS_RESALE_ADJACENT_TOKENS);

            if ($hasAdjacentToken) {
                $ambiguousSignals[] = 'adjacent_1p_token_without_reventa_confirmation';
            }

            $hasSubstantialPaidDifference = $orderPaidAmount !== null
                && $sellerRevenue > 0
                && ($orderPaidAmount - $sellerRevenue) > 1.00;
            $hasSubstantialListingDifference = $listingPrice !== null
                && $sellerRevenue > 0
                && ($listingPrice - $sellerRevenue) > 1.00;

            if ($hasExplicitZeroSaleFee && ($hasSubstantialPaidDifference || $hasSubstantialListingDifference)) {
                $ambiguousSignals[] = 'explicit_zero_sale_fee_with_price_divergence';
            }

            if ($ambiguousSignals !== []) {
                return $this->buildResult(
                    modality: self::MODALITY_PENDING_CLASSIFICATION,
                    confidence: self::CONFIDENCE_AMBIGUOUS,
                    source: 'ambiguous_api_signals',
                    listingPrice: $listingPrice,
                    orderPaidAmount: $orderPaidAmount,
                    buyerPaidAmount: $explicitBuyerPaidAmount,
                    sellerRevenue: $sellerRevenue,
                    mlBorneCommission: $mlBorneCommission,
                    mlBorneShipping: $mlBorneShipping,
                    signals: $ambiguousSignals,
                );
            }
        }

        // 4. Venta convencional (incluye ventas B2B convencionales con sale_fee > 0 o CV en Billing)
        $convSignals = [];
        if ($hasB2bSignal) {
            $convSignals[] = 'b2b_with_seller_commission';
        }

        return $this->buildResult(
            modality: self::MODALITY_CONVENTIONAL,
            confidence: self::CONFIDENCE_CONFIRMED,
            source: $hasBillingCommission || $hasPositiveSaleFee ? 'conventional_api_charges' : 'conventional_default',
            listingPrice: $listingPrice,
            orderPaidAmount: $orderPaidAmount,
            buyerPaidAmount: $orderPaidAmount,
            sellerRevenue: $sellerRevenue,
            mlBorneCommission: null,
            mlBorneShipping: null,
            signals: $convSignals,
        );
    }

    /**
     * @param  list<string>  $signals
     * @return array<string, mixed>
     */
    private function buildResult(
        string $modality,
        string $confidence,
        string $source,
        ?float $listingPrice,
        ?float $orderPaidAmount,
        ?float $buyerPaidAmount,
        float $sellerRevenue,
        ?float $mlBorneCommission,
        ?float $mlBorneShipping,
        array $signals,
    ): array {
        $isReventa = $modality === self::MODALITY_REVENTA;

        $label = match (true) {
            $isReventa && $confidence === self::CONFIDENCE_PROBABLE => 'Reventa ML (probable)',
            $isReventa => 'Reventa ML',
            $modality === self::MODALITY_PENDING_CLASSIFICATION => 'Pendiente clasificación',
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
            'confidence' => $confidence,
            'label' => $label,
            'source' => $source,
            'revenue_basis' => $revenueBasis,
            'revenue_basis_label' => $revenueBasisLabel,
            'listing_price' => $listingPrice,
            'order_paid_amount' => $orderPaidAmount,
            // En REVENTA nunca usar paid_amount (866.15) como importe pagado por el comprador final (1217.76)
            'buyer_paid_amount' => $isReventa ? $buyerPaidAmount : ($buyerPaidAmount ?? $orderPaidAmount),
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
     * Extrae el precio histórico de publicación desde metadatos de la orden o shipment.order_cost.
     * JAMÁS usa el precio actual de la publicación (item.price).
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $shippingRaw
     */
    private function extractHistoricalListingPrice(array $raw, array $shippingRaw): ?float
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

        // Evidencia histórica real del envío (ej. shipping_raw.order_cost = 1128.50)
        return $this->extractShipmentOrderCost($shippingRaw, $raw);
    }

    /**
     * @param  array<string, mixed>  $shippingRaw
     * @param  array<string, mixed>  $raw
     */
    private function extractShipmentOrderCost(array $shippingRaw, array $raw): ?float
    {
        foreach ([
            data_get($shippingRaw, 'order_cost'),
            data_get($raw, 'shipping.order_cost'),
        ] as $candidate) {
            if (is_numeric($candidate) && (float) $candidate > 0) {
                return round((float) $candidate, 2);
            }
        }

        return null;
    }

    /**
     * Importe pagado registrado en la orden del vendedor (raw.paid_amount / payments[].transaction_amount).
     *
     * @param  array<string, mixed>  $raw
     */
    private function extractOrderPaidAmount(array $raw): ?float
    {
        $paid = data_get($raw, 'paid_amount');
        if (is_numeric($paid) && (float) $paid > 0) {
            return round((float) $paid, 2);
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
     * Importe explícito pagado por el comprador final (solo cuando está documentado por separado en REVENTA).
     *
     * @param  array<string, mixed>  $raw
     */
    private function extractExplicitBuyerPaidAmount(array $raw): ?float
    {
        foreach ([
            'resale_details.buyer_paid_amount',
            'reventa_details.buyer_paid_amount',
        ] as $key) {
            $val = data_get($raw, $key);
            if (is_numeric($val) && (float) $val > 0) {
                return round((float) $val, 2);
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
     * @param  array<string, mixed>  $shippingRaw
     */
    private function extractMlBorneShipping(array $raw, array $shippingRaw): ?float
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

        foreach (['shipping_option.list_cost', 'lead_time.list_cost'] as $shipKey) {
            $val = data_get($shippingRaw, $shipKey);
            if (is_numeric($val) && (float) $val > 0) {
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
     * Verifica que la orden contenga order_items o payments donde sale_fee / marketplace_fee
     * están explícitamente presentes como null o 0 (nunca > 0).
     *
     * @param  array<string, mixed>  $raw
     */
    private function hasOrderFeeStructureWithoutPositiveFee(array $raw): bool
    {
        $items = (array) data_get($raw, 'order_items', []);
        $payments = (array) data_get($raw, 'payments', []);

        if ($items === [] && $payments === []) {
            return false;
        }

        $sawNullOrZeroFee = false;

        foreach ($items as $oi) {
            if (! is_array($oi)) {
                continue;
            }
            if (array_key_exists('sale_fee', $oi)) {
                if (is_numeric($oi['sale_fee']) && (float) $oi['sale_fee'] > 0) {
                    return false;
                }
                if ($oi['sale_fee'] === null || (is_numeric($oi['sale_fee']) && (float) $oi['sale_fee'] == 0.0)) {
                    $sawNullOrZeroFee = true;
                }
            }
        }

        foreach ($payments as $p) {
            if (! is_array($p)) {
                continue;
            }
            if (array_key_exists('marketplace_fee', $p)) {
                if (is_numeric($p['marketplace_fee']) && (float) $p['marketplace_fee'] > 0) {
                    return false;
                }
                if ($p['marketplace_fee'] === null || (is_numeric($p['marketplace_fee']) && (float) $p['marketplace_fee'] == 0.0)) {
                    $sawNullOrZeroFee = true;
                }
            }
        }

        return $sawNullOrZeroFee;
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
     * Corrobora únicamente contra metadatos locales persistidos de la publicación (CERO HTTP).
     *
     * @param  array<string, mixed>|null  $localPublicationMeta
     */
    private function hasLocalPublicationResaleEnabled(MeliOrder $order, ?array $localPublicationMeta = null): bool
    {
        if (is_array($localPublicationMeta)) {
            $pubTags = $this->normalizeStringList($localPublicationMeta['tags'] ?? []);
            if (in_array('resale_enabled', $pubTags, true)) {
                return true;
            }
        }

        // Revisar si raw de la orden ya trae item.tags persistido localmente
        $raw = is_array($order->raw) ? $order->raw : [];
        foreach ((array) data_get($raw, 'order_items', []) as $oi) {
            if (is_array($oi)) {
                $itemTags = $this->normalizeStringList(data_get($oi, 'item.tags', []));
                if (in_array('resale_enabled', $itemTags, true)) {
                    return true;
                }
            }
        }

        // Opcionalmente revisar tabla local meli_publications si tiene columna raw/tags (solo lectura BD)
        // Si ya se proporcionó $localPublicationMeta (aunque vacío) desde precarga, evitar consulta N+1.
        if (is_array($localPublicationMeta)) {
            return false;
        }

        try {
            if ($this->hasMeliPublicationsRawColumn === null) {
                $this->hasMeliPublicationsRawColumn = Schema::hasTable('meli_publications')
                    && Schema::hasColumn('meli_publications', 'raw');
            }
            if (! $this->hasMeliPublicationsRawColumn) {
                return false;
            }

            $itemIds = [];
            if ($order->relationLoaded('items')) {
                foreach ($order->items as $it) {
                    $mlm = trim((string) $it->item_id);
                    if ($mlm !== '') {
                        $itemIds[] = $mlm;
                    }
                }
            }
            if ($itemIds === []) {
                return false;
            }

            $pubs = MeliPublication::query()
                ->whereIn('mlm', array_values(array_unique($itemIds)))
                ->when($order->meli_account_id !== null, fn ($q) => $q->where('meli_account_id', $order->meli_account_id))
                ->get(['id', 'raw']);

            foreach ($pubs as $pub) {
                $pRaw = is_array($pub->raw) ? $pub->raw : [];
                $pTags = $this->normalizeStringList($pRaw['tags'] ?? []);
                if (in_array('resale_enabled', $pTags, true)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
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
