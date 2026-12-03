<?php

declare(strict_types=1);

namespace App\Services\Syscom;

/**
 * Resolvedor financiero escalonado SYSCOM con validación posterior al máximo entre fórmula y piso.
 *
 * Garantías:
 * - Conserva íntegramente las fórmulas existentes (costo * 1.50, (costo * 2) * 1.35, (costo * 4) * 1.30).
 * - Respeta precios manuales sin modificarlos.
 * - Usa costo total de adquisición (costo_unitario * piezas) para rangos y utilidad neta mínima.
 * - No duplica cargos ya incluidos dentro de sale_fee_amount (fixed_fee / financing_add_on_fee).
 * - No interpreta datos faltantes como cero.
 * - Revalida tarifas cuando cambia el precio candidato y tras aplicar max(fórmula, piso).
 * - Redondea hacia arriba al centavo cuando hace falta para garantizar el piso de utilidad.
 * - Bloquea cualquier reducción automática (fail-closed) ante cotización UNVERIFIED o datos insuficientes.
 */
class SyscomTieredPriceResolver
{
    private const MAX_SOLVER_ITERATIONS = 8;

    public function __construct(
        private readonly SyscomTieredProfitConfig $config,
    ) {}

    /**
     * @param  array{
     *   costo_unitario_mxn: float,
     *   piezas: int,
     *   formula_price_mxn: float,
     *   legacy_floor_mxn: float,
     *   current_ml_price_mxn: ?float,
     *   current_free_shipping: bool,
     *   is_manual: bool,
     *   manual_price_mxn?: ?float,
     *   identity_unique: bool,
     *   ml_status: string,
     *   currency_id: string,
     *   tc_valid: bool,
     *   tax_rule: array{
     *     available: bool,
     *     vat_included_rate: ?float,
     *     vat_withholding_rate: ?float,
     *     income_tax_withholding_rate: ?float
     *   }
     * }  $ctx
     * @param  callable(float, bool): array<string, mixed>  $quoteProvider
     * @return array<string, mixed>
     */
    public function resolve(array $ctx, callable $quoteProvider): array
    {
        $costoUnit = (float) ($ctx['costo_unitario_mxn'] ?? 0.0);
        $piezas = max(1, (int) ($ctx['piezas'] ?? 1));
        $costoTotal = round($costoUnit * $piezas, 4);
        $formulaPrice = round((float) ($ctx['formula_price_mxn'] ?? 0.0), 2);
        $legacyFloor = round((float) ($ctx['legacy_floor_mxn'] ?? 0.0), 2);
        $currentPrice = isset($ctx['current_ml_price_mxn']) && is_numeric($ctx['current_ml_price_mxn'])
            ? round((float) $ctx['current_ml_price_mxn'], 2)
            : null;
        $currentFs = (bool) ($ctx['current_free_shipping'] ?? true);

        // 1) Precio manual: se respeta íntegramente
        if ((bool) ($ctx['is_manual'] ?? false)) {
            $manual = isset($ctx['manual_price_mxn']) && is_numeric($ctx['manual_price_mxn'])
                ? round((float) $ctx['manual_price_mxn'], 2)
                : $currentPrice;

            return $this->result(
                decision: 'MANUAL_PRESERVED',
                allowedToReduce: false,
                recommendedPrice: $manual,
                recommendedFreeShipping: $currentFs,
                tierKey: $costoTotal > 0 ? $this->config->resolveTierForTotalCost($costoTotal)['key'] : 'invalid',
                minNetProfit: $costoTotal > 0 ? $this->config->minNetProfitForTotalCost($costoTotal) : 0.0,
                costoTotal: $costoTotal,
                formulaPrice: $formulaPrice,
                legacyFloor: $legacyFloor,
                quote: null,
                taxesMxn: null,
                recibesMxn: null,
                netProfitMxn: null,
                exclusionReasons: ['manual_price_mode'],
            );
        }

        // 2) Validaciones previas fail-closed
        $exclusions = [];
        if ($costoTotal <= 0.0 || ! is_finite($costoTotal)) {
            $exclusions[] = 'invalid_total_cost';
        }
        if (! (bool) ($ctx['identity_unique'] ?? false)) {
            $exclusions[] = 'ambiguous_publication_identity';
        }
        $status = strtolower(trim((string) ($ctx['ml_status'] ?? '')));
        if (! in_array($status, ['active', 'paused'], true)) {
            $exclusions[] = 'non_updatable_status';
        }
        if (strtoupper(trim((string) ($ctx['currency_id'] ?? ''))) !== 'MXN') {
            $exclusions[] = 'currency_not_mxn';
        }
        if (! (bool) ($ctx['tc_valid'] ?? false)) {
            $exclusions[] = 'expired_or_fallback_tc';
        }

        $taxRule = (array) ($ctx['tax_rule'] ?? []);
        if (
            ! (($taxRule['available'] ?? false) === true)
            || ! is_numeric($taxRule['vat_included_rate'] ?? null)
            || ! is_numeric($taxRule['vat_withholding_rate'] ?? null)
            || ! is_numeric($taxRule['income_tax_withholding_rate'] ?? null)
            || (float) $taxRule['vat_included_rate'] < 0.0
            || (float) $taxRule['vat_included_rate'] > 50.0
            || (float) $taxRule['vat_withholding_rate'] < 0.0
            || (float) $taxRule['vat_withholding_rate'] > 50.0
            || (float) $taxRule['income_tax_withholding_rate'] < 0.0
            || (float) $taxRule['income_tax_withholding_rate'] > 50.0
        ) {
            $exclusions[] = 'missing_or_invalid_account_tax_profile';
        }

        $tier = $costoTotal > 0.0 ? $this->config->resolveTierForTotalCost($costoTotal) : ['key' => 'invalid', 'min_net_profit_mxn' => 0.0];
        $minProfit = (float) $tier['min_net_profit_mxn'];

        if ($exclusions !== []) {
            return $this->blockedResult(
                $currentPrice,
                $currentFs,
                $tier['key'],
                $minProfit,
                $costoTotal,
                $formulaPrice,
                $legacyFloor,
                $exclusions
            );
        }

        $threshold = $this->config->freeShippingThresholdMxn();
        $allowBuyerUnder = $this->config->isBuyerShippingUnderThresholdAllowed();

        // 3) Evaluar escenarios candidatos (si allow_buyer_shipping_under_threshold=true, probar primero <299 con fs=false y tambien >=299 con fs=true)
        $targetRegimes = $allowBuyerUnder ? [false, true] : [true];
        $validSolutions = [];
        $lastReasons = [];

        foreach ($targetRegimes as $regimeFs) {
            $solved = $this->solveInRegime(
                costoTotal: $costoTotal,
                minProfit: $minProfit,
                formulaPrice: $formulaPrice,
                taxRule: $taxRule,
                regimeFreeShipping: $regimeFs,
                threshold: $threshold,
                quoteProvider: $quoteProvider,
            );

            if ($solved['ok']) {
                $validSolutions[] = $solved;
            } else {
                $lastReasons = array_merge($lastReasons, $solved['reasons']);
            }
        }

        if ($validSolutions === []) {
            return $this->blockedResult(
                $currentPrice,
                $currentFs,
                $tier['key'],
                $minProfit,
                $costoTotal,
                $formulaPrice,
                $legacyFloor,
                array_values(array_unique($lastReasons !== [] ? $lastReasons : ['no_verified_solution']))
            );
        }

        // Elegir la solución verificada más competitiva (menor precio válido >= max(fórmula, piso))
        usort($validSolutions, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);
        $best = $validSolutions[0];

        return $this->result(
            decision: 'APPROVED',
            allowedToReduce: true,
            recommendedPrice: $best['price'],
            recommendedFreeShipping: $best['free_shipping'],
            tierKey: $tier['key'],
            minNetProfit: $minProfit,
            costoTotal: $costoTotal,
            formulaPrice: $formulaPrice,
            legacyFloor: $legacyFloor,
            quote: $best['quote'],
            taxesMxn: $best['taxes_mxn'],
            recibesMxn: $best['recibes_mxn'],
            netProfitMxn: $best['net_profit_mxn'],
            exclusionReasons: [],
        );
    }

    /**
     * Resuelve el menor precio >= max(formulaPrice, floor) dentro de un régimen de envío y
     * revalida todas las tarifas al precio final candidato.
     *
     * @param  array<string, mixed>  $taxRule
     * @param  callable(float, bool): array<string, mixed>  $quoteProvider
     * @return array<string, mixed>
     */
    private function solveInRegime(
        float $costoTotal,
        float $minProfit,
        float $formulaPrice,
        array $taxRule,
        bool $regimeFreeShipping,
        float $threshold,
        callable $quoteProvider
    ): array {
        $minAllowedInRegime = $regimeFreeShipping ? max(0.01, $threshold) : 0.01;
        $maxAllowedInRegime = $regimeFreeShipping ? INF : round($threshold - 0.01, 2);

        // Si la fórmula ya supera el techo del régimen buyer-paid (< 299), este régimen no aplica
        if (! $regimeFreeShipping && $formulaPrice >= $threshold) {
            return ['ok' => false, 'reasons' => ['formula_exceeds_buyer_shipping_threshold']];
        }

        $candidate = max($formulaPrice, $minAllowedInRegime);
        if ($candidate > $maxAllowedInRegime) {
            return ['ok' => false, 'reasons' => ['candidate_exceeds_regime_bound']];
        }

        $effectiveTaxRate = $this->effectiveTaxRate($taxRule);
        $lastReasons = [];

        for ($iter = 0; $iter < self::MAX_SOLVER_ITERATIONS; $iter++) {
            $candidate = $this->ceilCents($candidate);
            if ($candidate > $maxAllowedInRegime) {
                return ['ok' => false, 'reasons' => ['solved_price_crossed_threshold']];
            }

            $quote = $quoteProvider($candidate, $regimeFreeShipping);
            if (! (($quote['verified'] ?? false) === true)) {
                $lastReasons = array_values(array_unique((array) ($quote['reasons'] ?? ['quote_unverified'])));

                return ['ok' => false, 'reasons' => $lastReasons];
            }

            $saleFee = $quote['sale_fee_amount'] ?? null;
            $shipCost = $quote['shipping_cost'] ?? null;
            if (! is_numeric($saleFee) || ! is_numeric($shipCost)) {
                return ['ok' => false, 'reasons' => ['missing_numeric_charges']];
            }

            $saleFee = round((float) $saleFee, 2);
            $shipCost = round((float) $shipCost, 2);
            $taxes = $this->calculateTaxes($candidate, $taxRule);
            $recibes = round($candidate - $saleFee - $shipCost - $taxes, 2);
            $netProfit = round($recibes - $costoTotal, 2);

            // Verificación exacta post-max(fórmula, piso) y post-redondeo
            if ($netProfit >= $minProfit && $candidate >= $formulaPrice) {
                return [
                    'ok' => true,
                    'price' => $candidate,
                    'free_shipping' => $regimeFreeShipping,
                    'quote' => $quote,
                    'taxes_mxn' => $taxes,
                    'recibes_mxn' => $recibes,
                    'net_profit_mxn' => $netProfit,
                    'reasons' => [],
                ];
            }

            // Calcular incremento conservador usando tasa marginal observada (nunca debajo del faltante)
            $shortfall = $minProfit - $netProfit;
            $pctFee = is_numeric($quote['percentage_fee'] ?? null)
                ? ((float) $quote['percentage_fee'] / 100.0)
                : ($candidate > 0 ? min(0.5, $saleFee / $candidate) : 0.15);

            $marginalNetFrac = 1.0 - $pctFee - $effectiveTaxRate;
            if ($marginalNetFrac <= 0.05) {
                return ['ok' => false, 'reasons' => ['non_positive_marginal_net_fraction']];
            }

            $delta = $shortfall / $marginalNetFrac;
            // Garantizar avance mínimo de 0.01 hacia arriba para converger ante redondeos
            $nextCandidate = $this->ceilCents($candidate + max(0.01, $delta));

            if ($nextCandidate <= $candidate) {
                $nextCandidate = round($candidate + 0.01, 2);
            }

            $candidate = max($nextCandidate, $formulaPrice);
        }

        return ['ok' => false, 'reasons' => $lastReasons !== [] ? $lastReasons : ['solver_did_not_converge']];
    }

    /**
     * @param  array<string, mixed>  $taxRule
     */
    public function calculateTaxes(float $price, array $taxRule): float
    {
        $vatIncluded = (float) $taxRule['vat_included_rate'];
        $vatWithholding = (float) $taxRule['vat_withholding_rate'];
        $isrWithholding = (float) $taxRule['income_tax_withholding_rate'];

        $base = $price / (1.0 + ($vatIncluded / 100.0));
        $iva = round($base * ($vatWithholding / 100.0), 2);
        $isr = round($base * ($isrWithholding / 100.0), 2);

        return round($iva + $isr, 2);
    }

    /**
     * @param  array<string, mixed>  $taxRule
     */
    private function effectiveTaxRate(array $taxRule): float
    {
        $vatIncluded = (float) $taxRule['vat_included_rate'];
        $vatWithholding = (float) $taxRule['vat_withholding_rate'];
        $isrWithholding = (float) $taxRule['income_tax_withholding_rate'];

        return (($vatWithholding + $isrWithholding) / 100.0) / (1.0 + ($vatIncluded / 100.0));
    }

    private function ceilCents(float $value): float
    {
        return round(ceil(($value * 100.0) - 1e-9) / 100.0, 2);
    }

    /**
     * @param  list<string>  $reasons
     * @return array<string, mixed>
     */
    private function blockedResult(
        ?float $currentPrice,
        bool $currentFs,
        string $tierKey,
        float $minProfit,
        float $costoTotal,
        float $formulaPrice,
        float $legacyFloor,
        array $reasons
    ): array {
        return $this->result(
            decision: 'BLOCKED_FREEZE_REDUCTION',
            allowedToReduce: false,
            recommendedPrice: $currentPrice,
            recommendedFreeShipping: $currentFs,
            tierKey: $tierKey,
            minNetProfit: $minProfit,
            costoTotal: $costoTotal,
            formulaPrice: $formulaPrice,
            legacyFloor: $legacyFloor,
            quote: null,
            taxesMxn: null,
            recibesMxn: null,
            netProfitMxn: null,
            exclusionReasons: $reasons,
        );
    }

    /**
     * @param  ?array<string, mixed>  $quote
     * @param  list<string>  $exclusionReasons
     * @return array<string, mixed>
     */
    private function result(
        string $decision,
        bool $allowedToReduce,
        ?float $recommendedPrice,
        bool $recommendedFreeShipping,
        string $tierKey,
        float $minNetProfit,
        float $costoTotal,
        float $formulaPrice,
        float $legacyFloor,
        ?array $quote,
        ?float $taxesMxn,
        ?float $recibesMxn,
        ?float $netProfitMxn,
        array $exclusionReasons
    ): array {
        return [
            'decision' => $decision,
            'allowed_to_reduce' => $allowedToReduce,
            'recommended_price_mxn' => $recommendedPrice,
            'recommended_free_shipping' => $recommendedFreeShipping,
            'tier_key' => $tierKey,
            'min_net_profit_mxn' => $minNetProfit,
            'costo_total_mxn' => round($costoTotal, 2),
            'formula_price_mxn' => $formulaPrice,
            'legacy_floor_mxn' => $legacyFloor,
            'quote' => $quote,
            'taxes_mxn' => $taxesMxn,
            'recibes_mxn' => $recibesMxn,
            'net_profit_mxn' => $netProfitMxn,
            'exclusion_reasons' => $exclusionReasons,
        ];
    }
}
