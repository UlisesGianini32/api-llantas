<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyCloseAdjustment extends Model
{
    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_VOIDED = 'voided';

    public const TYPE_ML_BONUS = 'ml_bonus';

    public const TYPE_LATE_RETURN = 'late_return';

    public const TYPE_PROVIDER_REFUND = 'provider_refund';

    public const TYPE_RECOVERED_MERCHANDISE = 'recovered_merchandise';

    public const TYPE_CHARGEBACK = 'chargeback';

    public const TYPE_COST_CORRECTION = 'cost_correction';

    public const TYPE_REVERSAL = 'reversal';

    public const TYPE_MP_SETTLEMENT = 'mp_settlement';

    protected $table = 'monthly_close_adjustments';

    protected $fillable = [
        'adjustment_key',
        'origin_monthly_close_id',
        'applied_monthly_close_id',
        'meli_account_id',
        'meli_order_id',
        'order_id',
        'channel',
        'origin_period_ym',
        'recognition_period_ym',
        'adjustment_type',
        'delta_profit_cents',
        'commission_delta_cents',
        'currency_id',
        'status',
        'reason',
        'created_by_user_id',
        'reviewed_by_user_id',
        'reviewed_at',
    ];

    protected $casts = [
        'delta_profit_cents' => 'integer',
        'commission_delta_cents' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    public function originClose(): BelongsTo
    {
        return $this->belongsTo(MonthlyClose::class, 'origin_monthly_close_id');
    }

    public function appliedClose(): BelongsTo
    {
        return $this->belongsTo(MonthlyClose::class, 'applied_monthly_close_id');
    }
}
