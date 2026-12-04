<?php

namespace App\Services\Profitability;

use App\Exceptions\ProfitabilityFeatureDisabledException;
use App\Models\CommissionRule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CommissionRuleService
{
    /**
     * Crea una regla de comisión en estado borrador o autorizada (sin porcentajes contractuales por defecto).
     *
     * @param  array<string, mixed>  $data
     */
    public function createRule(array $data, User $actor, bool $authorizeImmediately = false): CommissionRule
    {
        if (! (bool) config('profitability.official_settlements_enabled', false)) {
            throw new ProfitabilityFeatureDisabledException(
                'La creación de reglas contractuales de comisión está deshabilitada (PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED=false).',
                'official_settlements_enabled',
            );
        }

        $channel = strtolower(trim((string) ($data['channel'] ?? '')));
        if (! in_array($channel, ['syscom', 'llantas'], true)) {
            throw new InvalidArgumentException("Canal de negocio inválido para regla de comisión: '{$channel}'.");
        }

        if (! isset($data['rate_bps']) || ! is_numeric($data['rate_bps'])) {
            throw new InvalidArgumentException('Debe especificar explícitamente rate_bps (puntos base, ej. 1000 = 10.00%). No existen porcentajes por defecto.');
        }

        $rateBps = (int) $data['rate_bps'];
        if ($rateBps < 0 || $rateBps > 10000) {
            throw new InvalidArgumentException('El porcentaje en puntos base (rate_bps) debe estar entre 0 y 10000.');
        }

        $beneficiaryId = (int) ($data['beneficiary_user_id'] ?? 0);
        if ($beneficiaryId <= 0) {
            throw new InvalidArgumentException('Debe especificar un beneficiario válido.');
        }

        $accountId = isset($data['meli_account_id']) && $data['meli_account_id'] !== '' ? (int) $data['meli_account_id'] : null;
        $effectiveFrom = Carbon::parse((string) $data['effective_from'])->startOfDay();
        $effectiveTo = ! empty($data['effective_to']) ? Carbon::parse((string) $data['effective_to'])->startOfDay() : null;

        if ($effectiveTo !== null && $effectiveTo->lt($effectiveFrom)) {
            throw new InvalidArgumentException('La fecha de fin de vigencia no puede ser anterior a la fecha de inicio.');
        }

        $calcBase = (string) ($data['calculation_base'] ?? CommissionRule::BASE_OPERATING_PROFIT);
        if (! in_array($calcBase, [CommissionRule::BASE_OPERATING_PROFIT, CommissionRule::BASE_CASH_RECONCILED], true)) {
            throw new InvalidArgumentException("Base de cálculo inválida: '{$calcBase}'.");
        }

        $policyConfig = $this->normalizePolicyConfig(is_array($data['policy_config'] ?? null) ? $data['policy_config'] : []);

        if ($authorizeImmediately && (int) $actor->id === $beneficiaryId && ! (bool) $policyConfig['allow_self_approval']) {
            throw new InvalidArgumentException('Segregación de funciones: el beneficiario no puede autorizar su propia regla de comisión sin política explícita allow_self_approval.');
        }

        return DB::transaction(function () use ($beneficiaryId, $channel, $accountId, $rateBps, $effectiveFrom, $effectiveTo, $calcBase, $policyConfig, $data, $actor, $authorizeImmediately): CommissionRule {
            if ($authorizeImmediately) {
                $this->assertNoOverlap($beneficiaryId, $channel, $accountId, $effectiveFrom, $effectiveTo);
            }

            return CommissionRule::query()->create([
                'beneficiary_user_id' => $beneficiaryId,
                'channel' => $channel,
                'meli_account_id' => $accountId,
                'rate_bps' => $rateBps,
                'effective_from' => $effectiveFrom->toDateString(),
                'effective_to' => $effectiveTo?->toDateString(),
                'calculation_base' => $calcBase,
                'policy_config' => $policyConfig,
                'status' => $authorizeImmediately ? CommissionRule::STATUS_AUTHORIZED : CommissionRule::STATUS_DRAFT,
                'version' => 1,
                'authorized_by_user_id' => $authorizeImmediately ? $actor->id : null,
                'authorized_at' => $authorizeImmediately ? Carbon::now() : null,
                'notes' => $data['notes'] ?? null,
            ]);
        });
    }

    public function authorizeRule(CommissionRule $rule, User $actor): CommissionRule
    {
        if (! (bool) config('profitability.official_settlements_enabled', false)) {
            throw new ProfitabilityFeatureDisabledException(
                'La autorización de reglas contractuales de comisión está deshabilitada (PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED=false).',
                'official_settlements_enabled',
            );
        }

        return DB::transaction(function () use ($rule, $actor): CommissionRule {
            /** @var CommissionRule $locked */
            $locked = CommissionRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();

            $policy = is_array($locked->policy_config) ? $locked->policy_config : [];
            if ((int) $actor->id === (int) $locked->beneficiary_user_id && ! (bool) ($policy['allow_self_approval'] ?? false)) {
                throw new InvalidArgumentException('Segregación de funciones: el beneficiario no puede autorizar su propia regla de comisión sin política explícita allow_self_approval.');
            }

            $this->assertNoOverlap(
                (int) $locked->beneficiary_user_id,
                (string) $locked->channel,
                $locked->meli_account_id !== null ? (int) $locked->meli_account_id : null,
                Carbon::parse($locked->effective_from)->startOfDay(),
                $locked->effective_to ? Carbon::parse($locked->effective_to)->startOfDay() : null,
                $locked->id,
            );

            $locked->forceFill([
                'status' => CommissionRule::STATUS_AUTHORIZED,
                'authorized_by_user_id' => $actor->id,
                'authorized_at' => Carbon::now(),
            ])->save();

            return $locked->fresh();
        });
    }

    /**
     * Busca la regla expresamente autorizada vigente para el periodo, canal y cuenta.
     *
     * Precedencia determinística explícita:
     * 1. Regla específica de cuenta (`meli_account_id = $accountId`) tiene precedencia sobre regla general (`meli_account_id IS NULL`).
     * 2. Si existen múltiples reglas vigentes en sub-rangos dentro del mismo mes (cambio de porcentaje intrames),
     *    lanza InvalidArgumentException para impedir aplicar el último porcentaje a todo el mes histórico.
     * 3. Si existen múltiples beneficiarios activos sin especificar `beneficiaryUserId`, lanza InvalidArgumentException por ambigüedad.
     */
    public function findAuthorizedRuleForPeriod(
        string $channel,
        ?int $accountId,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?int $beneficiaryUserId = null,
    ): ?CommissionRule {
        $baseQuery = CommissionRule::query()
            ->where('status', CommissionRule::STATUS_AUTHORIZED)
            ->where('channel', $channel)
            ->whereDate('effective_from', '<=', $periodEnd->toDateString())
            ->where(function ($q) use ($periodStart): void {
                $q->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $periodStart->toDateString());
            });

        if ($beneficiaryUserId !== null) {
            $baseQuery->where('beneficiary_user_id', $beneficiaryUserId);
        }

        // Priorizar regla específica de cuenta (precedencia explícita y determinística)
        if ($accountId !== null) {
            $specificRules = (clone $baseQuery)
                ->where('meli_account_id', $accountId)
                ->orderBy('effective_from')
                ->get();

            if ($specificRules->isNotEmpty()) {
                return $this->resolveSingleRuleOrThrow($specificRules, $channel, $periodStart, $periodEnd, 'específica de cuenta');
            }
        }

        $generalRules = $baseQuery
            ->whereNull('meli_account_id')
            ->orderBy('effective_from')
            ->get();

        if ($generalRules->isEmpty()) {
            return null;
        }

        return $this->resolveSingleRuleOrThrow($generalRules, $channel, $periodStart, $periodEnd, 'general');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, CommissionRule>  $rules
     */
    private function resolveSingleRuleOrThrow($rules, string $channel, Carbon $periodStart, Carbon $periodEnd, string $scopeLabel): CommissionRule
    {
        $beneficiaries = $rules->pluck('beneficiary_user_id')->unique()->values();
        if ($beneficiaries->count() > 1) {
            throw new InvalidArgumentException(
                "Ambigüedad de reglas autorizadas ({$scopeLabel}) para {$channel}: existen múltiples beneficiarios activos en {$periodStart->format('Y-m')}. Especifique beneficiary_user_id o commission_rule_id."
            );
        }

        if ($rules->count() > 1) {
            throw new InvalidArgumentException(
                "Cambio de porcentaje detectado dentro del mismo mes ({$periodStart->format('Y-m')}) para {$channel} ({$rules->count()} reglas vigentes). No se permite aplicar automáticamente una sola tasa a todas las ventas históricas del periodo."
            );
        }

        /** @var CommissionRule $rule */
        $rule = $rules->first();

        return $rule;
    }

    private function assertNoOverlap(
        int $beneficiaryUserId,
        string $channel,
        ?int $accountId,
        Carbon $from,
        ?Carbon $to,
        ?int $ignoreId = null,
    ): void {
        $query = CommissionRule::query()
            ->where('status', CommissionRule::STATUS_AUTHORIZED)
            ->where('beneficiary_user_id', $beneficiaryUserId)
            ->where('channel', $channel);

        if ($accountId === null) {
            $query->whereNull('meli_account_id');
        } else {
            $query->where('meli_account_id', $accountId);
        }

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        // Bloqueo pesimista para evitar reglas simultáneas con vigencias superpuestas
        foreach ($query->lockForUpdate()->get() as $existing) {
            $exFrom = Carbon::parse($existing->effective_from)->startOfDay();
            $exTo = $existing->effective_to ? Carbon::parse($existing->effective_to)->startOfDay() : null;

            $startsBeforeOtherEnds = $exTo === null || $from->lte($exTo);
            $endsAfterOtherStarts = $to === null || $to->gte($exFrom);

            if ($startsBeforeOtherEnds && $endsAfterOtherStarts) {
                throw new InvalidArgumentException("Vigencia superpuesta con la regla autorizada #{$existing->id} para el mismo beneficiario, canal y cuenta.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizePolicyConfig(array $raw): array
    {
        return [
            'allow_partial_close' => (bool) ($raw['allow_partial_close'] ?? false),
            'allow_catalog_cost_fallback' => (bool) ($raw['allow_catalog_cost_fallback'] ?? false),
            'require_cash_settlement' => (bool) ($raw['require_cash_settlement'] ?? false),
            'offset_losses_same_channel' => (bool) ($raw['offset_losses_same_channel'] ?? true),
            'offset_losses_cross_channel' => (bool) ($raw['offset_losses_cross_channel'] ?? false),
            'carry_forward_negative_balance' => (bool) ($raw['carry_forward_negative_balance'] ?? false),
            'allow_self_approval' => (bool) ($raw['allow_self_approval'] ?? false),
            'pending_return_policy' => (string) ($raw['pending_return_policy'] ?? 'exclude_until_reconciled'),
            'pending_provider_policy' => (string) ($raw['pending_provider_policy'] ?? 'exclude_until_reconciled'),
            'pending_ml_policy' => (string) ($raw['pending_ml_policy'] ?? 'exclude_until_reconciled'),
        ];
    }
}
