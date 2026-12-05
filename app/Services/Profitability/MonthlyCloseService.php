<?php

namespace App\Services\Profitability;

use App\Exceptions\ProfitabilityFeatureDisabledException;
use App\Models\CommissionPayment;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\MeliOrder;
use App\Models\MonthlyClose;
use App\Models\MonthlyCloseAdjustment;
use App\Models\MonthlyCloseItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;

class MonthlyCloseService
{
    public function __construct(
        private readonly ProfitabilityService $profitabilityService,
        private readonly CommissionRuleService $ruleService,
    ) {}

    /**
     * Cálculo exacto de comisión en centavos enteros usando puntos base (bps) con redondeo half-up.
     * Nunca genera deuda automática del beneficiario (si base <= 0, comisión = 0).
     * Incluye protección contra desbordamiento de enteros.
     */
    public function calculateCommissionCents(int $baseCents, int $rateBps): int
    {
        if ($baseCents <= 0 || $rateBps <= 0) {
            return 0;
        }

        if ($rateBps > 10000) {
            throw new InvalidArgumentException("rate_bps fuera de rango permitido (0..10000): {$rateBps}.");
        }

        if ($baseCents > intdiv(PHP_INT_MAX - 5000, $rateBps)) {
            throw new OverflowException('Desbordamiento entero en cálculo de comisión.');
        }

        return intdiv(($baseCents * $rateBps) + 5000, 10000);
    }

    /**
     * Genera o actualiza un borrador de cierre mensual reutilizando OrderConsolidatedEconomicsService.
     * Exige una regla de comisión expresamente autorizada. Nunca oculta pérdidas ni órdenes pendientes.
     *
     * @param  array<string, mixed>  $options
     */
    public function generateDraft(
        string $periodYm,
        string $channel,
        ?int $accountId,
        User $actor,
        array $options = [],
    ): MonthlyClose {
        $this->assertOfficialSettlementsEnabled('La generación de cierres mensuales oficiales');

        if (! preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            throw new InvalidArgumentException("Formato de periodo inválido: '{$periodYm}'. Use YYYY-MM.");
        }

        $cleanChannel = strtolower(trim($channel));
        if (! in_array($cleanChannel, ['syscom', 'llantas'], true)) {
            throw new InvalidArgumentException("Canal inválido para cierre mensual: '{$cleanChannel}'.");
        }

        $timezone = (string) ($options['timezone'] ?? config('profitability.accounting_timezone', 'America/Hermosillo'));
        $periodStart = Carbon::createFromFormat('Y-m', $periodYm, $timezone)->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();

        $beneficiaryId = isset($options['beneficiary_user_id']) ? (int) $options['beneficiary_user_id'] : null;
        $rule = isset($options['commission_rule_id'])
            ? CommissionRule::query()->where('status', CommissionRule::STATUS_AUTHORIZED)->find((int) $options['commission_rule_id'])
            : $this->ruleService->findAuthorizedRuleForPeriod($cleanChannel, $accountId, $periodStart, $periodEnd, $beneficiaryId);

        if ($rule === null) {
            throw new InvalidArgumentException("No existe una regla de comisión expresamente autorizada para {$cleanChannel} en el periodo {$periodYm}.");
        }

        $policy = is_array($rule->policy_config) ? $rule->policy_config : [];
        $closeKey = hash('sha256', implode('|', [
            'mc',
            $periodYm,
            $cleanChannel,
            $accountId !== null ? (string) $accountId : 'all',
            (string) $rule->beneficiary_user_id,
        ]));

        $lock = Cache::lock("monthly-close:gen:{$closeKey}", 60);
        if (! $lock->get()) {
            throw new RuntimeException('Ya existe una generación de cierre en curso para este periodo y ámbito.');
        }

        try {
            return DB::transaction(function () use ($closeKey, $periodYm, $timezone, $periodStart, $periodEnd, $cleanChannel, $accountId, $rule, $policy, $actor): MonthlyClose {
                $existing = MonthlyClose::query()->where('close_key', $closeKey)->lockForUpdate()->first();
                if ($existing !== null && in_array($existing->status, [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO], true)) {
                    throw new RuntimeException("El cierre #{$existing->id} ({$periodYm} / {$cleanChannel}) ya está {$existing->status} y su snapshot es inmutable.");
                }

                $computed = $this->computePeriodCloseData(
                    $periodYm,
                    $timezone,
                    $periodStart,
                    $periodEnd,
                    $cleanChannel,
                    $accountId,
                    $rule,
                    $policy,
                );

                $close = MonthlyClose::query()->updateOrCreate(
                    ['close_key' => $closeKey],
                    [
                        'period_ym' => $periodYm,
                        'accounting_timezone' => $timezone,
                        'meli_account_id' => $accountId,
                        'channel' => $cleanChannel,
                        'commission_rule_id' => $rule->id,
                        'rule_version' => $rule->version,
                        'status' => $computed['status'],
                        'currency_id' => 'MXN',
                        'total_orders_count' => $computed['total_orders_count'],
                        'included_orders_count' => $computed['included_orders_count'],
                        'excluded_orders_count' => $computed['excluded_orders_count'],
                        'coverage_pct' => $computed['coverage_pct'],
                        'original_sales_cents' => $computed['original_sales_cents'],
                        'confirmed_refunds_cents' => $computed['confirmed_refunds_cents'],
                        'reconciled_profit_cents' => $computed['reconciled_profit_cents'],
                        'reconciled_losses_cents' => $computed['reconciled_losses_cents'],
                        'pending_sales_cents' => $computed['pending_sales_cents'],
                        'eligible_base_cents' => $computed['eligible_base_cents'],
                        'prior_carryforward_cents' => $computed['prior_carryforward_cents'],
                        'rate_bps' => $rule->rate_bps,
                        'calculated_commission_cents' => $computed['calculated_commission_cents'],
                        'prior_period_adjustments_cents' => $computed['prior_period_adjustments_cents'],
                        'authorized_commission_cents' => $computed['authorized_commission_cents'],
                        'paid_commission_cents' => 0,
                        'calculation_version' => 'v4.1',
                        'policy_snapshot' => $policy,
                        'summary_snapshot' => $computed['summary_snapshot'],
                        'generated_by_user_id' => $actor->id,
                        'generated_at' => Carbon::now(),
                    ]
                );

                // Regenerar partidas del borrador (nunca sucede si ya estaba aprobado)
                $close->items()->delete();
                foreach ($computed['items'] as $it) {
                    $close->items()->create($it);
                }

                return $close->fresh(['items', 'commissionRule.beneficiary', 'meliAccount']);
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Aprueba un cierre mensual verificando vigencia de la evidencia (snapshot consistente),
     * consumiendo atómicamente pérdidas asignadas (una sola vez) y aplicando ajustes una sola vez.
     */
    public function approveClose(MonthlyClose $close, User $actor): MonthlyClose
    {
        $this->assertOfficialSettlementsEnabled('La aprobación de cierres mensuales oficiales');

        $lock = Cache::lock("monthly-close:approve:{$close->id}", 60);
        if (! $lock->get()) {
            throw new RuntimeException('La aprobación de este cierre ya está en proceso.');
        }

        try {
            return DB::transaction(function () use ($close, $actor): MonthlyClose {
                /** @var MonthlyClose $locked */
                $locked = MonthlyClose::query()->whereKey($close->id)->with(['commissionRule', 'items'])->lockForUpdate()->firstOrFail();

                if ($locked->status !== MonthlyClose::STATUS_LISTO_REVISION) {
                    throw new InvalidArgumentException("Solo se puede aprobar un cierre en estado 'listo_revision' (actual: '{$locked->status}').");
                }

                $policy = is_array($locked->policy_snapshot) ? $locked->policy_snapshot : [];
                $beneficiaryId = $locked->commissionRule?->beneficiary_user_id;
                $this->assertNotSelfApproval($actor, $beneficiaryId, $policy, 'aprobar sus propias comisiones');

                // 1) Verificación de consistencia de snapshot (evidencia viva vs borrador)
                $rule = $locked->commissionRule;
                if ($rule === null || $rule->status !== CommissionRule::STATUS_AUTHORIZED) {
                    throw new RuntimeException('La regla de comisión asociada ya no está autorizada; regenere el borrador.');
                }

                $timezone = (string) ($locked->accounting_timezone ?: config('profitability.accounting_timezone', 'America/Hermosillo'));
                $periodStart = Carbon::createFromFormat('Y-m', $locked->period_ym, $timezone)->startOfMonth();
                $periodEnd = $periodStart->copy()->endOfMonth();

                $liveComputed = $this->computePeriodCloseData(
                    $locked->period_ym,
                    $timezone,
                    $periodStart,
                    $periodEnd,
                    $locked->channel,
                    $locked->meli_account_id !== null ? (int) $locked->meli_account_id : null,
                    $rule,
                    is_array($rule->policy_config) ? $rule->policy_config : [],
                );

                $storedHash = (string) ($locked->summary_snapshot['evidence_hash'] ?? '');
                $liveHash = (string) ($liveComputed['summary_snapshot']['evidence_hash'] ?? '');
                if ($storedHash === '' || ! hash_equals($storedHash, $liveHash)) {
                    throw new RuntimeException(
                        'El borrador está desactualizado: cambiaron órdenes, devoluciones, reportes MP, costos, ajustes o la regla de comisión desde su generación. Regenere el borrador antes de aprobar.'
                    );
                }

                // 2) Consumir atómicamente pérdidas asignadas (cross-channel y carryforward) para evitar doble descuento
                $snap = is_array($locked->summary_snapshot) ? $locked->summary_snapshot : [];
                $crossSourceId = $snap['cross_channel_loss_source_close_id'] ?? null;
                $crossOffsetCents = (int) ($snap['cross_channel_loss_offset_cents'] ?? 0);
                if ($crossSourceId !== null && $crossOffsetCents > 0) {
                    $this->consumeLossAllocationFromSourceClose(
                        (int) $crossSourceId,
                        $locked->id,
                        'cross_channel',
                        $crossOffsetCents,
                    );
                }

                $carrySourceId = $snap['carryforward_loss_source_close_id'] ?? null;
                $carryCents = abs((int) ($locked->prior_carryforward_cents ?? 0));
                if ($carrySourceId !== null && $carryCents > 0) {
                    $this->consumeLossAllocationFromSourceClose(
                        (int) $carrySourceId,
                        $locked->id,
                        'carry_forward',
                        $carryCents,
                    );
                }

                // 3) Marcar ajustes pendientes como aplicados UNA SOLA VEZ (con bloqueo pesimista)
                $adjIds = $snap['pending_adjustment_ids'] ?? [];
                if (! empty($adjIds)) {
                    $lockedAdjs = MonthlyCloseAdjustment::query()
                        ->whereIn('id', $adjIds)
                        ->lockForUpdate()
                        ->get();

                    if ($lockedAdjs->count() !== count($adjIds)) {
                        throw new RuntimeException('Uno o más ajustes del borrador ya no existen; regenere el borrador.');
                    }

                    foreach ($lockedAdjs as $adj) {
                        if ($adj->status !== MonthlyCloseAdjustment::STATUS_PENDING_REVIEW || $adj->applied_monthly_close_id !== null) {
                            throw new RuntimeException("El ajuste #{$adj->id} ya fue aplicado o modificado por otro cierre; regenere el borrador.");
                        }
                    }

                    MonthlyCloseAdjustment::query()
                        ->whereIn('id', $adjIds)
                        ->update([
                            'status' => MonthlyCloseAdjustment::STATUS_APPLIED,
                            'applied_monthly_close_id' => $locked->id,
                            'reviewed_by_user_id' => $actor->id,
                            'reviewed_at' => Carbon::now(),
                        ]);
                }

                $frozenSnapshot = array_merge($snap, [
                    'frozen_at' => Carbon::now()->toIso8601String(),
                    'frozen_totals' => [
                        'original_sales_cents' => $locked->original_sales_cents,
                        'reconciled_profit_cents' => $locked->reconciled_profit_cents,
                        'eligible_base_cents' => $locked->eligible_base_cents,
                        'authorized_commission_cents' => $locked->authorized_commission_cents,
                    ],
                ]);

                $locked->forceFill([
                    'status' => MonthlyClose::STATUS_APROBADO,
                    'approved_by_user_id' => $actor->id,
                    'approved_at' => Carbon::now(),
                    'summary_snapshot' => $frozenSnapshot,
                ])->save();

                return $locked->fresh(['items', 'appliedAdjustments', 'commissionRule.beneficiary']);
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Registra un ajuste posterior entre periodos de forma idempotente respecto del evento económico original,
     * sin alterar snapshots aprobados ni pagos históricos.
     *
     * @param  array<string, mixed>  $data
     */
    public function createCrossPeriodAdjustment(array $data, User $actor): MonthlyCloseAdjustment
    {
        $this->assertOfficialSettlementsEnabled('La creación de ajustes oficiales entre periodos');

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Debe indicar el motivo del ajuste entre periodos.');
        }

        $sourceEventKey = trim((string) ($data['source_event_key'] ?? ''));
        $explicitKey = trim((string) ($data['adjustment_key'] ?? ''));

        if ($sourceEventKey !== '') {
            $adjKey = hash('sha256', "adj-src:{$sourceEventKey}");
        } elseif ($explicitKey !== '') {
            $adjKey = hash('sha256', "adj:{$explicitKey}");
        } else {
            $adjKey = hash('sha256', implode('|', [
                'adj',
                (string) ($data['order_id'] ?? ''),
                (string) ($data['channel'] ?? ''),
                (string) ($data['origin_period_ym'] ?? ''),
                (string) ($data['recognition_period_ym'] ?? ''),
                (string) ($data['adjustment_type'] ?? ''),
                (string) ($data['delta_profit_cents'] ?? 0),
            ]));
        }

        return DB::transaction(function () use ($adjKey, $data, $reason, $actor): MonthlyCloseAdjustment {
            $existing = MonthlyCloseAdjustment::query()->where('adjustment_key', $adjKey)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            return MonthlyCloseAdjustment::query()->create([
                'adjustment_key' => $adjKey,
                'origin_monthly_close_id' => $data['origin_monthly_close_id'] ?? null,
                'meli_account_id' => $data['meli_account_id'] ?? null,
                'meli_order_id' => $data['meli_order_id'] ?? null,
                'order_id' => (string) $data['order_id'],
                'channel' => (string) $data['channel'],
                'origin_period_ym' => (string) $data['origin_period_ym'],
                'recognition_period_ym' => (string) $data['recognition_period_ym'],
                'adjustment_type' => (string) $data['adjustment_type'],
                'delta_profit_cents' => (int) $data['delta_profit_cents'],
                'commission_delta_cents' => (int) ($data['commission_delta_cents'] ?? 0),
                'currency_id' => (string) ($data['currency_id'] ?? 'MXN'),
                'status' => MonthlyCloseAdjustment::STATUS_PENDING_REVIEW,
                'reason' => $reason,
                'created_by_user_id' => $actor->id,
            ]);
        });
    }

    /**
     * Autoriza la liquidación de comisión de un cierre aprobado (paso separado del pago).
     * Respeta segregación de funciones (no permite auto-autorización sin allow_self_approval).
     */
    public function authorizeSettlement(MonthlyClose $close, User $actor, ?string $notes = null): CommissionSettlement
    {
        $this->assertOfficialSettlementsEnabled('La autorización de liquidaciones oficiales');

        return DB::transaction(function () use ($close, $actor, $notes): CommissionSettlement {
            /** @var MonthlyClose $locked */
            $locked = MonthlyClose::query()->whereKey($close->id)->with('commissionRule')->lockForUpdate()->firstOrFail();

            if ($locked->status !== MonthlyClose::STATUS_APROBADO) {
                throw new InvalidArgumentException('Solo se puede autorizar liquidación sobre un cierre previamente aprobado.');
            }

            $policy = is_array($locked->policy_snapshot) ? $locked->policy_snapshot : [];
            $beneficiaryId = $locked->commissionRule?->beneficiary_user_id;
            $this->assertNotSelfApproval($actor, $beneficiaryId, $policy, 'autorizar su propia liquidación de comisiones');

            $effectiveBeneficiaryId = $beneficiaryId ?? $actor->id;
            $authorizedCents = max(0, (int) $locked->authorized_commission_cents);

            $settlement = CommissionSettlement::query()->firstOrCreate(
                ['monthly_close_id' => $locked->id],
                [
                    'beneficiary_user_id' => $effectiveBeneficiaryId,
                    'meli_account_id' => $locked->meli_account_id,
                    'channel' => $locked->channel,
                    'period_ym' => $locked->period_ym,
                    'status' => $authorizedCents === 0 ? CommissionSettlement::STATUS_PAID : CommissionSettlement::STATUS_AUTHORIZED,
                    'authorized_amount_cents' => $authorizedCents,
                    'paid_amount_cents' => 0,
                    'remaining_amount_cents' => $authorizedCents,
                    'currency_id' => $locked->currency_id,
                    'authorized_by_user_id' => $actor->id,
                    'authorized_at' => Carbon::now(),
                    'notes' => $notes,
                ]
            );

            if ($authorizedCents === 0 && $locked->status !== MonthlyClose::STATUS_LIQUIDADO) {
                $locked->forceFill(['status' => MonthlyClose::STATUS_LIQUIDADO])->save();
            }

            return $settlement->fresh(['payments', 'beneficiary']);
        });
    }

    /**
     * Registra administrativamente un pago externo (parcial o total). No ejecuta transferencias bancarias.
     * Impide doble pago, sobrepago y auto-registro de pago por el propio beneficiario sin política explícita.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordPayment(CommissionSettlement $settlement, array $data, User $actor): CommissionPayment
    {
        $this->assertOfficialSettlementsEnabled('El registro oficial de pagos de comisiones');

        $amountCents = isset($data['amount_cents'])
            ? (int) $data['amount_cents']
            : (int) round(((float) ($data['amount'] ?? 0)) * 100);

        if ($amountCents <= 0) {
            throw new InvalidArgumentException('El importe del pago registrado debe ser mayor a cero.');
        }

        $reference = trim((string) ($data['reference'] ?? ''));
        if ($reference === '') {
            throw new InvalidArgumentException('Debe indicar una referencia comprobable del pago externo.');
        }

        $paymentDate = ! empty($data['payment_date']) ? Carbon::parse((string) $data['payment_date'])->toDateString() : Carbon::now()->toDateString();
        $explicitKey = trim((string) ($data['idempotency_key'] ?? ''));
        $idemKey = $explicitKey !== ''
            ? hash('sha256', "cpay:{$settlement->id}:{$explicitKey}")
            : hash('sha256', "cpay:{$settlement->id}:{$amountCents}:{$paymentDate}:{$reference}");

        return DB::transaction(function () use ($settlement, $amountCents, $reference, $paymentDate, $idemKey, $data, $actor): CommissionPayment {
            /** @var CommissionSettlement $locked */
            $locked = CommissionSettlement::query()->whereKey($settlement->id)->with('monthlyClose')->lockForUpdate()->firstOrFail();

            $policy = is_array($locked->monthlyClose?->policy_snapshot) ? $locked->monthlyClose->policy_snapshot : [];
            $this->assertNotSelfApproval($actor, $locked->beneficiary_user_id, $policy, 'registrar pagos de sus propias comisiones');

            $existing = CommissionPayment::query()->where('idempotency_key', $idemKey)->first();
            if ($existing !== null) {
                return $existing;
            }

            if ($locked->status === CommissionSettlement::STATUS_PAID || (int) $locked->remaining_amount_cents <= 0) {
                throw new InvalidArgumentException('Esta liquidación ya fue pagada completamente; no se permite doble pago.');
            }
            if ($locked->status === CommissionSettlement::STATUS_VOIDED) {
                throw new InvalidArgumentException('No es posible registrar pagos sobre una liquidación anulada.');
            }
            if ($amountCents > (int) $locked->remaining_amount_cents) {
                throw new InvalidArgumentException("El pago ({$amountCents} ctvs) excede el saldo pendiente ({$locked->remaining_amount_cents} ctvs).");
            }

            $payment = CommissionPayment::query()->create([
                'commission_settlement_id' => $locked->id,
                'idempotency_key' => $idemKey,
                'amount_cents' => $amountCents,
                'currency_id' => $locked->currency_id,
                'payment_date' => $paymentDate,
                'reference' => $reference,
                'payment_method' => (string) ($data['payment_method'] ?? 'transferencia'),
                'receipt_path' => $data['receipt_path'] ?? null,
                'recorded_by_user_id' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            $newPaid = (int) $locked->paid_amount_cents + $amountCents;
            $newRemaining = max(0, (int) $locked->authorized_amount_cents - $newPaid);

            $locked->forceFill([
                'paid_amount_cents' => $newPaid,
                'remaining_amount_cents' => $newRemaining,
                'status' => $newRemaining === 0 ? CommissionSettlement::STATUS_PAID : CommissionSettlement::STATUS_PARTIALLY_PAID,
            ])->save();

            if ($locked->monthlyClose !== null) {
                $closeUpdates = ['paid_commission_cents' => $newPaid];
                if ($newRemaining === 0) {
                    $closeUpdates['status'] = MonthlyClose::STATUS_LIQUIDADO;
                }
                $locked->monthlyClose->forceFill($closeUpdates)->save();
            }

            return $payment;
        });
    }

    /**
     * Anulación auditada de un cierre (bloqueada si ya existen pagos registrados).
     * Revierte ajustes aplicados a pending_review para que ningún ajuste se pierda al anular,
     * y libera asignaciones de pérdidas consumidas en cierres origen.
     */
    public function voidClose(MonthlyClose $close, User $actor, string $reason): MonthlyClose
    {
        $this->assertOfficialSettlementsEnabled('La anulación de cierres mensuales oficiales');

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('Debe especificar el motivo de anulación del cierre.');
        }

        return DB::transaction(function () use ($close, $actor, $cleanReason): MonthlyClose {
            /** @var MonthlyClose $locked */
            $locked = MonthlyClose::query()->whereKey($close->id)->with('settlement')->lockForUpdate()->firstOrFail();

            if ((int) $locked->paid_commission_cents > 0 || ($locked->settlement !== null && (int) $locked->settlement->paid_amount_cents > 0)) {
                throw new InvalidArgumentException('No es posible anular un cierre que ya tiene pagos de comisión registrados; registre un ajuste posterior.');
            }

            // Revertir ajustes aplicados por este cierre (sin pagos) a pending_review para no perderlos
            MonthlyCloseAdjustment::query()
                ->where('applied_monthly_close_id', $locked->id)
                ->where('status', MonthlyCloseAdjustment::STATUS_APPLIED)
                ->update([
                    'status' => MonthlyCloseAdjustment::STATUS_PENDING_REVIEW,
                    'applied_monthly_close_id' => null,
                    'reviewed_by_user_id' => null,
                    'reviewed_at' => null,
                ]);

            // Liberar pérdidas consumidas por este cierre en cierres origen (si estaba aprobado)
            $snap = is_array($locked->summary_snapshot) ? $locked->summary_snapshot : [];
            if (! empty($snap['cross_channel_loss_source_close_id'])) {
                $this->releaseLossAllocationFromSourceClose((int) $snap['cross_channel_loss_source_close_id'], $locked->id);
            }
            if (! empty($snap['carryforward_loss_source_close_id'])) {
                $this->releaseLossAllocationFromSourceClose((int) $snap['carryforward_loss_source_close_id'], $locked->id);
            }

            $locked->forceFill([
                'close_key' => hash('sha256', "voided:{$locked->id}:{$locked->close_key}"),
                'status' => MonthlyClose::STATUS_ANULADO,
                'voided_by_user_id' => $actor->id,
                'voided_at' => Carbon::now(),
                'void_reason' => $cleanReason,
            ])->save();

            if ($locked->settlement !== null) {
                $locked->settlement->forceFill(['status' => CommissionSettlement::STATUS_VOIDED])->save();
            }

            return $locked->fresh();
        });
    }

    /**
     * Resumen solo lectura de cierres, reglas y liquidaciones para el dashboard.
     *
     * @return array<string, mixed>
     */
    public function getDashboardSection(User $user, ?string $periodYm = null, ?int $accountId = null): array
    {
        if (! Schema::hasTable('monthly_closes') || ! Schema::hasTable('commission_rules')) {
            return ['rules' => [], 'closes' => [], 'adjustments' => []];
        }

        $rulesQuery = CommissionRule::query()->with(['beneficiary:id,name', 'meliAccount:id,nickname'])->orderByDesc('id')->limit(30);
        $closesQuery = MonthlyClose::query()->with(['commissionRule.beneficiary:id,name', 'meliAccount:id,nickname', 'settlement.payments'])->orderByDesc('period_ym')->orderByDesc('id')->limit(30);
        $adjQuery = MonthlyCloseAdjustment::query()->orderByDesc('id')->limit(30);

        if ($periodYm !== null && preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            $closesQuery->where('period_ym', $periodYm);
            $adjQuery->where('recognition_period_ym', $periodYm);
        }
        if ($accountId !== null) {
            $closesQuery->where('meli_account_id', $accountId);
            $adjQuery->where('meli_account_id', $accountId);
        }

        return [
            'rules' => $rulesQuery->get()->map(fn (CommissionRule $r) => [
                'id' => $r->id,
                'beneficiary_name' => $r->beneficiary?->name ?? ('Usuario #'.$r->beneficiary_user_id),
                'channel' => $r->channel,
                'account_nickname' => $r->meliAccount?->nickname ?? 'Todas las cuentas',
                'rate_bps' => $r->rate_bps,
                'rate_pct' => $r->ratePercent(),
                'effective_from' => $r->effective_from?->toDateString(),
                'effective_to' => $r->effective_to?->toDateString(),
                'calculation_base' => $r->calculation_base,
                'status' => $r->status,
            ])->values()->all(),
            'closes' => $closesQuery->get()->map(fn (MonthlyClose $c) => [
                'id' => $c->id,
                'period_ym' => $c->period_ym,
                'channel' => $c->channel,
                'account_nickname' => $c->meliAccount?->nickname ?? 'Todas',
                'beneficiary_name' => $c->commissionRule?->beneficiary?->name ?? '—',
                'status' => $c->status,
                'total_orders_count' => $c->total_orders_count,
                'included_orders_count' => $c->included_orders_count,
                'excluded_orders_count' => $c->excluded_orders_count,
                'coverage_pct' => $c->coverage_pct,
                'original_sales' => round($c->original_sales_cents / 100, 2),
                'confirmed_refunds' => round($c->confirmed_refunds_cents / 100, 2),
                'reconciled_profit' => round($c->reconciled_profit_cents / 100, 2),
                'reconciled_losses' => round($c->reconciled_losses_cents / 100, 2),
                'pending_sales' => round($c->pending_sales_cents / 100, 2),
                'eligible_base' => round($c->eligible_base_cents / 100, 2),
                'rate_pct' => round($c->rate_bps / 100, 2),
                'calculated_commission' => round($c->calculated_commission_cents / 100, 2),
                'prior_period_adjustments' => round($c->prior_period_adjustments_cents / 100, 2),
                'authorized_commission' => round($c->authorized_commission_cents / 100, 2),
                'paid_commission' => round($c->paid_commission_cents / 100, 2),
                'pending_payment' => round(max(0, $c->authorized_commission_cents - $c->paid_commission_cents) / 100, 2),
                'settlement_id' => $c->settlement?->id,
                'settlement_status' => $c->settlement?->status,
            ])->values()->all(),
            'adjustments' => $adjQuery->get()->map(fn (MonthlyCloseAdjustment $a) => [
                'id' => $a->id,
                'order_id' => $a->order_id,
                'channel' => $a->channel,
                'origin_period_ym' => $a->origin_period_ym,
                'recognition_period_ym' => $a->recognition_period_ym,
                'adjustment_type' => $a->adjustment_type,
                'delta_profit' => round($a->delta_profit_cents / 100, 2),
                'commission_delta' => round($a->commission_delta_cents / 100, 2),
                'status' => $a->status,
                'reason' => $a->reason,
            ])->values()->all(),
        ];
    }

    /**
     * Calcula los datos completos del cierre mensual y genera una huella determinística (`evidence_hash`)
     * usada tanto en `generateDraft` como para validar vigencia en `approveClose`.
     *
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    private function computePeriodCloseData(
        string $periodYm,
        string $timezone,
        Carbon $periodStart,
        Carbon $periodEnd,
        string $cleanChannel,
        ?int $accountId,
        CommissionRule $rule,
        array $policy,
    ): array {
        // Ampliar ventana ±1 día y filtrar con exactitud en zona contable (America/Hermosillo vs UTC almacenado)
        $processed = app(ProfitabilityService::class)->getProcessedOrders([
            'period' => 'custom',
            'from' => $periodStart->copy()->subDay()->toDateString(),
            'to' => $periodEnd->copy()->addDay()->toDateString(),
            'channel' => $cleanChannel,
            'account_id' => $accountId !== null ? (string) $accountId : 'all',
        ]);

        $orders = $this->filterOrdersByAccountingTimezone($processed['orders'], $periodStart, $periodEnd, $timezone);

        $requireCash = (bool) ($policy['require_cash_settlement'] ?? false)
            || $rule->calculation_base === CommissionRule::BASE_CASH_RECONCILED;
        $offsetSameChannel = (bool) ($policy['offset_losses_same_channel'] ?? true);
        $offsetCrossChannel = (bool) ($policy['offset_losses_cross_channel'] ?? false);
        $carryForwardEnabled = (bool) ($policy['carry_forward_negative_balance'] ?? false);
        $allowPartialClose = (bool) ($policy['allow_partial_close'] ?? false);
        $allowCatalogCostFallback = (bool) ($policy['allow_catalog_cost_fallback'] ?? false);

        $totalOrders = $orders->count();
        $includedCount = 0;
        $excludedCount = 0;
        $originalSalesCents = 0;
        $confirmedRefundsCents = 0;
        $reconciledProfitPositiveCents = 0;
        $reconciledLossesCents = 0;
        $strictlyReconciledProfitCents = 0;
        $estimatedCatalogProfitCents = 0;
        $catalogFallbackOrdersCount = 0;
        $pendingSalesCents = 0;
        $itemsToPersist = [];
        $evidenceItems = [];

        foreach ($orders as $row) {
            $cons = $row['consolidated'] ?? [];
            $origCents = (int) ($cons['original_sale_cents'] ?? 0);
            $originalSalesCents += $origCents;
            if (($cons['buyer_refund_confirmed_cents'] ?? null) !== null) {
                $confirmedRefundsCents += (int) $cons['buyer_refund_confirmed_cents'];
            }

            $targetProfitCents = $requireCash
                ? ($cons['reconciled_cashflow_cents'] ?? null)
                : ($cons['operating_profit_reconciled_cents'] ?? null);

            $usedCatalogFallback = false;
            $itemQualityState = (string) ($cons['quality_state'] ?? 'estimada');
            $itemSnapshotPayload = $cons;

            // Política controlada de costo de catálogo (default false). Nunca se etiqueta como histórico confirmado.
            if ($targetProfitCents === null && ! $requireCash && $allowCatalogCostFallback) {
                $pendingReasons = is_array($cons['pending_reasons'] ?? null) ? $cons['pending_reasons'] : [];
                $nonCashBlockers = array_values(array_diff($pendingReasons, [
                    OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_CONCILIACION_EFECTIVO,
                    OrderConsolidatedEconomicsService::QUALITY_PENDIENTE_EVIDENCIA_COSTO,
                ]));
                if (empty($nonCashBlockers)
                    && ($cons['net_sale_revenue_cents'] ?? null) !== null
                    && ($cons['historical_acquisition_cost_cents'] ?? null) !== null
                    && ($cons['ml_commission_net_cents'] ?? null) !== null
                    && ($cons['ml_logistic_net_cents'] ?? null) !== null
                    && ($cons['recoverable_merchandise_asset_cents'] ?? null) !== null) {
                    $targetProfitCents = (int) $cons['net_sale_revenue_cents']
                        - (int) $cons['historical_acquisition_cost_cents']
                        - (int) $cons['ml_commission_net_cents']
                        - (int) $cons['ml_logistic_net_cents']
                        + (int) ($cons['provider_monetary_recoveries_cents'] ?? 0)
                        + (int) $cons['recoverable_merchandise_asset_cents']
                        - (int) ($cons['internal_expenses_cents'] ?? 0);
                    $usedCatalogFallback = true;
                    $catalogFallbackOrdersCount++;
                    $itemQualityState = 'estimada_autorizada';
                    $itemSnapshotPayload = array_merge($cons, [
                        'cost_basis' => 'catalog_estimated_authorized',
                        'cost_source' => (string) ($row['cost_source'] ?? 'catalog'),
                        'cost_observed_at' => Carbon::now()->toIso8601String(),
                        'is_estimated_profit' => true,
                        'estimated_authorized_profit_cents' => $targetProfitCents,
                    ]);
                }
            }

            $isIncluded = $targetProfitCents !== null;
            if ($isIncluded) {
                $includedCount++;
                if ($targetProfitCents >= 0) {
                    $reconciledProfitPositiveCents += $targetProfitCents;
                } else {
                    $reconciledLossesCents += abs($targetProfitCents);
                }
                if ($usedCatalogFallback) {
                    $estimatedCatalogProfitCents += $targetProfitCents;
                } else {
                    $strictlyReconciledProfitCents += $targetProfitCents;
                }
            } else {
                $excludedCount++;
                $pendingSalesCents += $origCents;
            }

            $itemsToPersist[] = [
                'meli_account_id' => $row['meli_account_id'] ?? null,
                'meli_order_id' => $row['id'] ?? null,
                'order_id' => (string) $row['order_id'],
                'channel' => $cleanChannel,
                'inclusion_status' => $isIncluded ? MonthlyCloseItem::INCLUSION_INCLUDED : MonthlyCloseItem::INCLUSION_EXCLUDED_PENDING,
                'exclusion_reasons' => $isIncluded ? [] : ($cons['pending_reasons'] ?? []),
                'quality_state' => $itemQualityState,
                'original_sale_cents' => $origCents,
                'buyer_refund_confirmed_cents' => $cons['buyer_refund_confirmed_cents'] ?? null,
                'acquisition_cost_cents' => $cons['historical_acquisition_cost_cents'] ?? null,
                'ml_commission_net_cents' => $cons['ml_commission_net_cents'] ?? null,
                'ml_logistic_net_cents' => $cons['ml_logistic_net_cents'] ?? null,
                'provider_recoveries_cents' => (int) ($cons['provider_monetary_recoveries_cents'] ?? 0),
                'recoverable_asset_cents' => $cons['recoverable_merchandise_asset_cents'] ?? null,
                'internal_expenses_cents' => (int) ($cons['internal_expenses_cents'] ?? 0),
                'operating_profit_reconciled_cents' => $usedCatalogFallback ? null : ($cons['operating_profit_reconciled_cents'] ?? null),
                'reconciled_cashflow_cents' => $cons['reconciled_cashflow_cents'] ?? null,
                'snapshot_payload' => $itemSnapshotPayload,
            ];

            $evidenceItems[] = [
                'order_id' => (string) $row['order_id'],
                'inclusion' => $isIncluded ? 'in' : 'out',
                'quality' => $itemQualityState,
                'orig' => $origCents,
                'refund' => $cons['buyer_refund_confirmed_cents'] ?? null,
                'cost' => $cons['historical_acquisition_cost_cents'] ?? null,
                'comm' => $cons['ml_commission_net_cents'] ?? null,
                'log' => $cons['ml_logistic_net_cents'] ?? null,
                'prov' => (int) ($cons['provider_monetary_recoveries_cents'] ?? 0),
                'asset' => $cons['recoverable_merchandise_asset_cents'] ?? null,
                'int' => (int) ($cons['internal_expenses_cents'] ?? 0),
                'profit' => $targetProfitCents,
                'cash' => $cons['reconciled_cashflow_cents'] ?? null,
                'has_cash_ev' => (bool) ($cons['has_cash_settlement_evidence'] ?? false),
                'rc_count' => (int) ($cons['return_cases_count'] ?? 0),
            ];
        }

        // Utilidad neta conciliada del canal
        $netReconciledProfitCents = $reconciledProfitPositiveCents - $reconciledLossesCents;
        $eligibleBaseCents = $offsetSameChannel ? $netReconciledProfitCents : $reconciledProfitPositiveCents;

        // Política G: compensación de pérdidas entre canales (SOLO cierres APROBADO/LIQUIDADO; nunca listo_revision)
        $crossChannelLossOffsetCents = 0;
        $crossChannelSourceCloseId = null;
        $pendingCrossChannelDependency = false;
        if ($offsetCrossChannel) {
            $otherChannel = $cleanChannel === 'syscom' ? 'llantas' : 'syscom';
            $otherApproved = MonthlyClose::query()
                ->where('period_ym', $periodYm)
                ->where('channel', $otherChannel)
                ->when($accountId !== null, fn ($q) => $q->where('meli_account_id', $accountId), fn ($q) => $q->whereNull('meli_account_id'))
                ->whereIn('status', [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO])
                ->first();

            if ($otherApproved !== null && (int) $otherApproved->eligible_base_cents < 0) {
                $availableLoss = $this->availableUnconsumedLossCents($otherApproved);
                if ($availableLoss > 0) {
                    $crossChannelLossOffsetCents = $availableLoss;
                    $crossChannelSourceCloseId = $otherApproved->id;
                    $eligibleBaseCents -= $crossChannelLossOffsetCents;
                }
            } elseif ($otherApproved === null) {
                // Si existe un cierre no aprobado del otro canal con pérdida, marcar dependencia pendiente
                $otherUnapprovedWithLoss = MonthlyClose::query()
                    ->where('period_ym', $periodYm)
                    ->where('channel', $otherChannel)
                    ->when($accountId !== null, fn ($q) => $q->where('meli_account_id', $accountId), fn ($q) => $q->whereNull('meli_account_id'))
                    ->whereIn('status', [MonthlyClose::STATUS_BORRADOR, MonthlyClose::STATUS_PENDIENTE_EVIDENCIA, MonthlyClose::STATUS_LISTO_REVISION])
                    ->where('eligible_base_cents', '<', 0)
                    ->exists();
                if ($otherUnapprovedWithLoss) {
                    $pendingCrossChannelDependency = true;
                }
            }
        }

        // Política I: arrastre de saldo negativo de periodo anterior (respetando pérdidas ya consumidas)
        $priorCarryforwardCents = 0;
        $carryforwardSourceCloseId = null;
        if ($carryForwardEnabled) {
            $prevYm = $periodStart->copy()->subMonth()->format('Y-m');
            $prevClose = MonthlyClose::query()
                ->where('period_ym', $prevYm)
                ->where('channel', $cleanChannel)
                ->when($accountId !== null, fn ($q) => $q->where('meli_account_id', $accountId), fn ($q) => $q->whereNull('meli_account_id'))
                ->whereIn('status', [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO])
                ->first();

            if ($prevClose !== null && (int) $prevClose->eligible_base_cents < 0) {
                $availableCarryLoss = $this->availableUnconsumedLossCents($prevClose);
                if ($availableCarryLoss > 0) {
                    $priorCarryforwardCents = -$availableCarryLoss; // negativo
                    $carryforwardSourceCloseId = $prevClose->id;
                    $eligibleBaseCents += $priorCarryforwardCents;
                }
            }
        }

        // Ajustes pendientes de periodos anteriores reconocidos en este periodo (se aplican UNA sola vez)
        $pendingAdjustments = MonthlyCloseAdjustment::query()
            ->where('recognition_period_ym', $periodYm)
            ->where('channel', $cleanChannel)
            ->where('status', MonthlyCloseAdjustment::STATUS_PENDING_REVIEW)
            ->when($accountId !== null, fn ($q) => $q->where('meli_account_id', $accountId))
            ->orderBy('id')
            ->get();

        $priorAdjustmentsProfitCents = (int) $pendingAdjustments->sum('delta_profit_cents');
        $priorAdjustmentsCommissionCents = 0;
        $evidenceAdjustments = [];
        foreach ($pendingAdjustments as $adj) {
            $adjComm = $adj->commission_delta_cents !== 0
                ? (int) $adj->commission_delta_cents
                : ($adj->delta_profit_cents >= 0
                    ? $this->calculateCommissionCents((int) $adj->delta_profit_cents, (int) $rule->rate_bps)
                    : -$this->calculateCommissionCents(abs((int) $adj->delta_profit_cents), (int) $rule->rate_bps));
            $priorAdjustmentsCommissionCents += $adjComm;
            $evidenceAdjustments[] = [
                'id' => $adj->id,
                'delta_profit' => (int) $adj->delta_profit_cents,
                'delta_comm' => $adjComm,
            ];
        }

        $calculatedCommissionCents = $this->calculateCommissionCents($eligibleBaseCents, (int) $rule->rate_bps);
        // Nunca generar deuda automática del beneficiario
        $authorizedCommissionCents = max(0, $calculatedCommissionCents + $priorAdjustmentsCommissionCents);

        $coveragePct = $totalOrders > 0 ? round(($includedCount / $totalOrders) * 100, 2) : 100.0;
        $hasPendingEvidence = $excludedCount > 0;
        $status = (($hasPendingEvidence && ! $allowPartialClose) || $pendingCrossChannelDependency)
            ? MonthlyClose::STATUS_PENDIENTE_EVIDENCIA
            : MonthlyClose::STATUS_LISTO_REVISION;

        usort($evidenceItems, fn (array $a, array $b) => strcmp($a['order_id'], $b['order_id']));
        $evidenceHash = hash('sha256', (string) json_encode([
            'rule' => [
                'id' => $rule->id,
                'version' => $rule->version,
                'rate_bps' => $rule->rate_bps,
                'calculation_base' => $rule->calculation_base,
                'policy' => $policy,
            ],
            'cross_source_id' => $crossChannelSourceCloseId,
            'cross_offset' => $crossChannelLossOffsetCents,
            'pending_cross_dep' => $pendingCrossChannelDependency,
            'carry_source_id' => $carryforwardSourceCloseId,
            'carry' => $priorCarryforwardCents,
            'items' => $evidenceItems,
            'adjustments' => $evidenceAdjustments,
        ]));

        return [
            'status' => $status,
            'total_orders_count' => $totalOrders,
            'included_orders_count' => $includedCount,
            'excluded_orders_count' => $excludedCount,
            'coverage_pct' => $coveragePct,
            'original_sales_cents' => $originalSalesCents,
            'confirmed_refunds_cents' => $confirmedRefundsCents,
            'reconciled_profit_cents' => $netReconciledProfitCents,
            'reconciled_losses_cents' => $reconciledLossesCents,
            'pending_sales_cents' => $pendingSalesCents,
            'eligible_base_cents' => $eligibleBaseCents,
            'prior_carryforward_cents' => $priorCarryforwardCents,
            'calculated_commission_cents' => $calculatedCommissionCents,
            'prior_period_adjustments_cents' => $priorAdjustmentsCommissionCents,
            'authorized_commission_cents' => $authorizedCommissionCents,
            'items' => $itemsToPersist,
            'summary_snapshot' => [
                'evidence_hash' => $evidenceHash,
                'cross_channel_loss_offset_cents' => $crossChannelLossOffsetCents,
                'cross_channel_loss_source_close_id' => $crossChannelSourceCloseId,
                'pending_cross_channel_dependency' => $pendingCrossChannelDependency,
                'carryforward_loss_source_close_id' => $carryforwardSourceCloseId,
                'prior_adjustments_profit_cents' => $priorAdjustmentsProfitCents,
                'pending_adjustment_ids' => $pendingAdjustments->pluck('id')->values()->all(),
                'beneficiary_user_id' => $rule->beneficiary_user_id,
                'strictly_reconciled_profit_cents' => $strictlyReconciledProfitCents,
                'estimated_catalog_profit_cents' => $estimatedCatalogProfitCents,
                'uses_catalog_cost_fallback' => $catalogFallbackOrdersCount > 0,
                'catalog_fallback_orders_count' => $catalogFallbackOrdersCount,
                'loss_consumed_cents' => 0,
                'loss_allocations' => [],
            ],
        ];
    }

    /**
     * Filtra exactamente las órdenes cuyo `created_at` (almacenado en app.timezone/UTC)
     * pertenece al periodo `[periodStart, periodEnd]` en la zona contable (ej. America/Hermosillo).
     *
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return Collection<int, array<string, mixed>>
     */
    private function filterOrdersByAccountingTimezone(
        Collection $orders,
        Carbon $periodStart,
        Carbon $periodEnd,
        string $timezone,
    ): Collection {
        if ($orders->isEmpty()) {
            return $orders;
        }

        $ids = $orders->pluck('id')->filter()->values()->all();
        $timestamps = MeliOrder::query()
            ->whereIn('id', $ids)
            ->pluck('created_at', 'id');

        return $orders->filter(function (array $row) use ($timestamps, $periodStart, $periodEnd, $timezone): bool {
            $id = $row['id'] ?? null;
            if ($id === null || ! isset($timestamps[$id])) {
                return true;
            }
            $ts = $timestamps[$id];
            $dt = $ts instanceof Carbon ? $ts->copy() : Carbon::parse((string) $ts, config('app.timezone', 'UTC'));

            return $dt->setTimezone($timezone)->betweenIncluded($periodStart, $periodEnd);
        })->values();
    }

    private function availableUnconsumedLossCents(MonthlyClose $sourceClose): int
    {
        if ((int) $sourceClose->eligible_base_cents >= 0) {
            return 0;
        }

        $totalLoss = abs((int) $sourceClose->eligible_base_cents);
        $snap = is_array($sourceClose->summary_snapshot) ? $sourceClose->summary_snapshot : [];
        $consumed = (int) ($snap['loss_consumed_cents'] ?? 0);

        return max(0, $totalLoss - $consumed);
    }

    private function consumeLossAllocationFromSourceClose(
        int $sourceCloseId,
        int $targetCloseId,
        string $allocationType,
        int $amountCents,
    ): void {
        /** @var MonthlyClose $source */
        $source = MonthlyClose::query()->whereKey($sourceCloseId)->lockForUpdate()->firstOrFail();

        if (! in_array($source->status, [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO], true)) {
            throw new RuntimeException("El cierre origen #{$source->id} de la pérdida compensada ya no está aprobado.");
        }

        $available = $this->availableUnconsumedLossCents($source);
        if ($amountCents > $available) {
            throw new RuntimeException(
                "La pérdida del cierre origen #{$source->id} ya fue consumida total o parcialmente (disponible: {$available} ctvs, solicitado: {$amountCents} ctvs). Regenere el borrador."
            );
        }

        $snap = is_array($source->summary_snapshot) ? $source->summary_snapshot : [];
        $allocations = is_array($snap['loss_allocations'] ?? null) ? $snap['loss_allocations'] : [];
        $allocations[] = [
            'target_close_id' => $targetCloseId,
            'type' => $allocationType,
            'amount_cents' => $amountCents,
            'allocated_at' => Carbon::now()->toIso8601String(),
        ];

        $snap['loss_consumed_cents'] = (int) ($snap['loss_consumed_cents'] ?? 0) + $amountCents;
        $snap['loss_allocations'] = $allocations;

        $source->forceFill(['summary_snapshot' => $snap])->save();
    }

    private function releaseLossAllocationFromSourceClose(int $sourceCloseId, int $targetCloseId): void
    {
        $source = MonthlyClose::query()->whereKey($sourceCloseId)->lockForUpdate()->first();
        if ($source === null) {
            return;
        }

        $snap = is_array($source->summary_snapshot) ? $source->summary_snapshot : [];
        $allocations = is_array($snap['loss_allocations'] ?? null) ? $snap['loss_allocations'] : [];
        $released = 0;
        $remaining = [];
        foreach ($allocations as $alloc) {
            if ((int) ($alloc['target_close_id'] ?? 0) === $targetCloseId) {
                $released += (int) ($alloc['amount_cents'] ?? 0);
            } else {
                $remaining[] = $alloc;
            }
        }

        if ($released > 0) {
            $snap['loss_allocations'] = $remaining;
            $snap['loss_consumed_cents'] = max(0, (int) ($snap['loss_consumed_cents'] ?? 0) - $released);
            $source->forceFill(['summary_snapshot' => $snap])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function assertNotSelfApproval(User $actor, ?int $beneficiaryId, array $policy, string $actionLabel): void
    {
        if ($beneficiaryId !== null && (int) $actor->id === (int) $beneficiaryId && ! (bool) ($policy['allow_self_approval'] ?? false)) {
            throw new InvalidArgumentException("Segregación de funciones: el beneficiario no puede {$actionLabel} sin política explícita allow_self_approval.");
        }
    }

    private function assertOfficialSettlementsEnabled(string $actionLabel): void
    {
        if (! (bool) config('profitability.official_settlements_enabled', false)) {
            throw new ProfitabilityFeatureDisabledException(
                "{$actionLabel} está deshabilitada en modo de consulta y auditoría (PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED=false).",
                'official_settlements_enabled',
            );
        }
    }
}
