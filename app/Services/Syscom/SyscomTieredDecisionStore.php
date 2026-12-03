<?php

declare(strict_types=1);

namespace App\Services\Syscom;

use App\Models\SyscomMeliPriceDecision;
use App\Models\SyscomMeliPriceTransition;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Repositorio de decisiones financieras persistentes (separado del comando de simulación solo lectura).
 */
class SyscomTieredDecisionStore
{
    public function __construct(
        private readonly SyscomTieredProfitConfig $config,
    ) {}

    public function buildCostFingerprint(
        float $costoUnitarioMxn,
        int $piezas,
        string $priceScope,
        string $formula
    ): string {
        $payload = sprintf(
            '%.4f|%d|%s|%s',
            round($costoUnitarioMxn, 4),
            max(1, $piezas),
            trim($priceScope),
            trim($formula)
        );

        return hash('sha256', $payload);
    }

    /**
     * Persiste una decisión financiera previamente aprobada (VERIFIED + APPROVED).
     * Nunca es invocado por syscom:simulate-tiered-pricing.
     *
     * @param  array<string, mixed>  $resolved  Salida de SyscomTieredPriceResolver::resolve()
     * @param  array{
     *   meli_account_id: int,
     *   user_id: int,
     *   mlm: string,
     *   syscom_product_id: int,
     *   syscom_producto_id: int,
     *   price_scope: string,
     *   piezas: int,
     *   costo_unitario_mxn: float,
     *   formula: string,
     *   tax_rule: array<string, mixed>,
     *   tc_info?: array<string, mixed>
     * }  $meta
     */
    public function persistApprovedDecision(array $resolved, array $meta, ?int $ttlMinutes = null): SyscomMeliPriceDecision
    {
        if (($resolved['decision'] ?? null) !== 'APPROVED') {
            throw new InvalidArgumentException('Solo se pueden persistir decisiones con estado APPROVED.');
        }
        $quote = is_array($resolved['quote'] ?? null) ? $resolved['quote'] : [];
        if (($quote['verified'] ?? false) !== true || ($quote['verification_status'] ?? null) !== 'VERIFIED') {
            throw new InvalidArgumentException('Solo se pueden persistir decisiones respaldadas por cotización VERIFIED.');
        }

        $approvedPrice = (float) ($resolved['recommended_price_mxn'] ?? 0.0);
        $formulaPrice = (float) ($resolved['formula_price_mxn'] ?? 0.0);
        if (! is_finite($approvedPrice) || $approvedPrice <= 0.0 || $approvedPrice < $formulaPrice) {
            throw new InvalidArgumentException('El precio aprobado debe ser positivo, finito y >= precio de fórmula.');
        }

        $accountId = (int) $meta['meli_account_id'];
        $mlm = strtoupper(trim((string) $meta['mlm']));
        if ($accountId <= 0 || $mlm === '') {
            throw new InvalidArgumentException('Cuenta ML y MLM son obligatorios para persistir la decisión.');
        }

        $fingerprint = $this->buildCostFingerprint(
            (float) $meta['costo_unitario_mxn'],
            (int) $meta['piezas'],
            (string) $meta['price_scope'],
            (string) $meta['formula']
        );

        // Marcar decisiones previas de la misma publicación como SUPERSEDED
        SyscomMeliPriceDecision::query()
            ->where('meli_account_id', $accountId)
            ->where('mlm', $mlm)
            ->where('decision_status', 'APPROVED')
            ->update(['decision_status' => 'SUPERSEDED']);

        $ttl = $ttlMinutes ?? $this->config->decisionTtlMinutes();
        $now = now();

        return SyscomMeliPriceDecision::query()->create([
            'decision_uuid' => (string) Str::uuid(),
            'meli_account_id' => $accountId,
            'user_id' => (int) $meta['user_id'],
            'mlm' => $mlm,
            'syscom_product_id' => (int) $meta['syscom_product_id'],
            'syscom_producto_id' => (int) $meta['syscom_producto_id'],
            'price_scope' => (string) $meta['price_scope'],
            'piezas' => max(1, (int) $meta['piezas']),
            'costo_unitario_mxn' => round((float) $meta['costo_unitario_mxn'], 4),
            'costo_total_mxn' => round((float) $resolved['costo_total_mxn'], 4),
            'costo_fingerprint' => $fingerprint,
            'formula_price_mxn' => round($formulaPrice, 2),
            'legacy_floor_mxn' => round((float) $resolved['legacy_floor_mxn'], 2),
            'approved_price_mxn' => round($approvedPrice, 2),
            'approved_free_shipping' => (bool) $resolved['recommended_free_shipping'],
            'tier_key' => (string) $resolved['tier_key'],
            'min_net_profit_mxn' => round((float) $resolved['min_net_profit_mxn'], 2),
            'estimated_net_profit_mxn' => round((float) $resolved['net_profit_mxn'], 2),
            'estimated_recibes_mxn' => round((float) $resolved['recibes_mxn'], 2),
            'estimated_taxes_mxn' => round((float) $resolved['taxes_mxn'], 2),
            'sale_fee_amount' => round((float) $quote['sale_fee_amount'], 2),
            'shipping_cost' => round((float) $quote['shipping_cost'], 2),
            'verification_status' => 'VERIFIED',
            'decision_status' => 'APPROVED',
            'evidence_json' => [
                'quote' => $quote,
                'tax_rule' => $meta['tax_rule'],
                'tc_info' => $meta['tc_info'] ?? null,
                'formula' => $meta['formula'],
            ],
            'verified_at' => $now,
            'expires_at' => $now->copy()->addMinutes(max(5, $ttl)),
        ]);
    }

    /**
     * Obtiene la última decisión APPROVED+VERIFIED para una publicación (incluye caducadas para evaluar congelamiento).
     */
    public function findLatestApproved(int $meliAccountId, int $userId, string $mlm): ?SyscomMeliPriceDecision
    {
        if (! Schema::hasTable('syscom_meli_price_decisions')) {
            return null;
        }

        $q = SyscomMeliPriceDecision::query()
            ->where('mlm', strtoupper(trim($mlm)))
            ->where('decision_status', 'APPROVED')
            ->where('verification_status', 'VERIFIED')
            ->orderByDesc('id');

        if ($meliAccountId > 0) {
            $q->where('meli_account_id', $meliAccountId);
        } else {
            $q->where('user_id', $userId);
        }

        return $q->first();
    }

    public function hasBlockingTransition(int $meliAccountId, string $mlm): bool
    {
        if (! Schema::hasTable('syscom_meli_price_transitions')) {
            return false;
        }

        $q = SyscomMeliPriceTransition::query()
            ->where('mlm', strtoupper(trim($mlm)))
            ->whereIn('execution_status', SyscomMeliPriceTransition::BLOCKING_STATUSES);

        if ($meliAccountId > 0) {
            $q->where('meli_account_id', $meliAccountId);
        }

        return $q->exists();
    }
}
