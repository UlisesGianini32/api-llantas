<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MonthlyClose extends Model
{
    public const STATUS_BORRADOR = 'borrador';

    public const STATUS_PENDIENTE_EVIDENCIA = 'pendiente_evidencia';

    public const STATUS_LISTO_REVISION = 'listo_revision';

    public const STATUS_APROBADO = 'aprobado';

    public const STATUS_LIQUIDADO = 'liquidado';

    public const STATUS_ANULADO = 'anulado';

    public const ALL_STATUSES = [
        self::STATUS_BORRADOR,
        self::STATUS_PENDIENTE_EVIDENCIA,
        self::STATUS_LISTO_REVISION,
        self::STATUS_APROBADO,
        self::STATUS_LIQUIDADO,
        self::STATUS_ANULADO,
    ];

    protected $table = 'monthly_closes';

    protected $fillable = [
        'close_key',
        'period_ym',
        'accounting_timezone',
        'meli_account_id',
        'channel',
        'commission_rule_id',
        'rule_version',
        'status',
        'currency_id',
        'total_orders_count',
        'included_orders_count',
        'excluded_orders_count',
        'coverage_pct',
        'original_sales_cents',
        'confirmed_refunds_cents',
        'reconciled_profit_cents',
        'reconciled_losses_cents',
        'pending_sales_cents',
        'eligible_base_cents',
        'prior_carryforward_cents',
        'rate_bps',
        'calculated_commission_cents',
        'prior_period_adjustments_cents',
        'authorized_commission_cents',
        'paid_commission_cents',
        'calculation_version',
        'policy_snapshot',
        'summary_snapshot',
        'generated_by_user_id',
        'generated_at',
        'approved_by_user_id',
        'approved_at',
        'voided_by_user_id',
        'voided_at',
        'void_reason',
    ];

    protected $casts = [
        'rule_version' => 'integer',
        'total_orders_count' => 'integer',
        'included_orders_count' => 'integer',
        'excluded_orders_count' => 'integer',
        'coverage_pct' => 'float',
        'original_sales_cents' => 'integer',
        'confirmed_refunds_cents' => 'integer',
        'reconciled_profit_cents' => 'integer',
        'reconciled_losses_cents' => 'integer',
        'pending_sales_cents' => 'integer',
        'eligible_base_cents' => 'integer',
        'prior_carryforward_cents' => 'integer',
        'rate_bps' => 'integer',
        'calculated_commission_cents' => 'integer',
        'prior_period_adjustments_cents' => 'integer',
        'authorized_commission_cents' => 'integer',
        'paid_commission_cents' => 'integer',
        'policy_snapshot' => 'array',
        'summary_snapshot' => 'array',
        'generated_at' => 'datetime',
        'approved_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function commissionRule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class);
    }

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MonthlyCloseItem::class, 'monthly_close_id')->orderBy('id');
    }

    public function appliedAdjustments(): HasMany
    {
        return $this->hasMany(MonthlyCloseAdjustment::class, 'applied_monthly_close_id');
    }

    public function settlement(): HasOne
    {
        return $this->hasOne(CommissionSettlement::class, 'monthly_close_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
