<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use InvalidArgumentException;

class SyscomTieredProfitConfig
{
    public function isTieredProfitEnabled(): bool
    {
        return (bool) config('syscom.meli_profit_protection.tiered_profit_enabled', false);
    }

    public function isFixMultiPieceCostFloorEnabled(): bool
    {
        return (bool) config('syscom.meli_profit_protection.fix_multi_piece_cost_floor', false);
    }

    public function isBuyerShippingUnderThresholdAllowed(): bool
    {
        return (bool) config('syscom.meli_profit_protection.allow_buyer_shipping_under_threshold', false);
    }

    public function freeShippingThresholdMxn(): float
    {
        return max(0.0, (float) config('syscom.meli_profit_protection.free_shipping_threshold_mxn', 299.0));
    }

    public function quoteTtlMinutes(): int
    {
        return max(5, (int) config('syscom.meli_profit_protection.quote_ttl_minutes', 180));
    }

    public function decisionTtlMinutes(): int
    {
        return max(5, (int) config('syscom.meli_profit_protection.decision_ttl_minutes', 360));
    }

    public function rateLimitSleepMs(): int
    {
        return max(0, (int) config('syscom.meli_profit_protection.rate_limit_sleep_ms', 500));
    }

    public function maxConsecutiveHttpErrors(): int
    {
        return max(1, (int) config('syscom.meli_profit_protection.max_consecutive_http_errors', 3));
    }

    public function maxRequestsPerRun(): int
    {
        return max(2, (int) config('syscom.meli_profit_protection.max_requests_per_run', 100));
    }

    public function transitionLockSeconds(): int
    {
        return max(10, (int) config('syscom.meli_profit_protection.transition_lock_seconds', 60));
    }

    /**
     * Lista blanca explícita de MLMs autorizados para piloto (vacía = ninguno autorizado).
     *
     * @return list<string>
     */
    public function allowedPilotMlms(): array
    {
        $raw = config('syscom.meli_profit_protection.pilot_allowed_mlms', []);
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($v): string => strtoupper(trim((string) $v)),
            $raw
        ), static fn (string $v): bool => $v !== '')));
    }

    public function isMlmAllowedForPilot(string $mlm): bool
    {
        $norm = strtoupper(trim($mlm));
        if ($norm === '') {
            return false;
        }

        return in_array($norm, $this->allowedPilotMlms(), true);
    }

    /**
     * Clave única de exclusión mutua compartida entre transiciones y rutas operativas de sincronización.
     */
    public function operationLockKey(int $meliAccountId, string $mlm): string
    {
        return sprintf('syscom:price-op:%d:%s', $meliAccountId, strtoupper(trim($mlm)));
    }

    /**
     * Devuelve los rangos configurados y validados (sin huecos, estrictamente crecientes y con tramo final abierto).
     *
     * @return list<array{key: string, max_cost_mxn: ?float, min_net_profit_mxn: float}>
     */
    public function validatedTiers(): array
    {
        $rawJson = trim((string) config('syscom.meli_profit_protection.tiers_json', ''));
        if ($rawJson !== '') {
            $decoded = json_decode($rawJson, true);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('SYSCOM_MELI_PROFIT_TIERS_JSON no contiene un arreglo JSON válido.');
            }
            $rawTiers = $decoded;
        } else {
            $rawTiers = config('syscom.meli_profit_protection.tiers', []);
        }

        if (! is_array($rawTiers) || $rawTiers === []) {
            throw new InvalidArgumentException('La configuración de rangos de utilidad mínima SYSCOM está vacía.');
        }

        $validated = [];
        $prevMax = 0.0;
        $hasCatchAll = false;

        foreach ($rawTiers as $idx => $tier) {
            if (! is_array($tier)) {
                throw new InvalidArgumentException("Rango SYSCOM #{$idx} inválido.");
            }
            if ($hasCatchAll) {
                throw new InvalidArgumentException('El rango abierto (max_cost_mxn = null) debe ser el último.');
            }

            $maxRaw = $tier['max_cost_mxn'] ?? null;
            $maxCost = null;
            if ($maxRaw !== null && $maxRaw !== '') {
                if (! is_numeric($maxRaw) || (float) $maxRaw <= $prevMax) {
                    throw new InvalidArgumentException(
                        "Rango SYSCOM #{$idx}: max_cost_mxn debe ser numérico y estrictamente mayor a {$prevMax}."
                    );
                }
                $maxCost = (float) $maxRaw;
                $prevMax = $maxCost;
            } else {
                $hasCatchAll = true;
            }

            $minRaw = $tier['min_net_profit_mxn'] ?? null;
            if (! is_numeric($minRaw) || (float) $minRaw < 0.0) {
                throw new InvalidArgumentException("Rango SYSCOM #{$idx}: min_net_profit_mxn debe ser numérico >= 0.");
            }

            $key = trim((string) ($tier['key'] ?? ($maxCost === null ? 'mas_de_' . (int) $prevMax : 'hasta_' . (int) $maxCost)));
            if ($key === '') {
                $key = 'rango_' . $idx;
            }

            $validated[] = [
                'key' => $key,
                'max_cost_mxn' => $maxCost,
                'min_net_profit_mxn' => round((float) $minRaw, 2),
            ];
        }

        if (! $hasCatchAll) {
            throw new InvalidArgumentException('Los rangos SYSCOM deben incluir un tramo final abierto (max_cost_mxn = null).');
        }

        return $validated;
    }

    /**
     * Resuelve el rango contiguo exacto (sin huecos por redondeo) para el costo total MXN con IVA.
     *
     * @return array{key: string, max_cost_mxn: ?float, min_net_profit_mxn: float}
     */
    public function resolveTierForTotalCost(float $totalCostMxn): array
    {
        if (! is_finite($totalCostMxn) || $totalCostMxn <= 0.0) {
            throw new InvalidArgumentException('El costo total MXN debe ser mayor que cero.');
        }

        $tiers = $this->validatedTiers();
        foreach ($tiers as $tier) {
            if ($tier['max_cost_mxn'] === null || $totalCostMxn <= $tier['max_cost_mxn']) {
                return $tier;
            }
        }

        return $tiers[count($tiers) - 1];
    }

    public function minNetProfitForTotalCost(float $totalCostMxn): float
    {
        return $this->resolveTierForTotalCost($totalCostMxn)['min_net_profit_mxn'];
    }
}
