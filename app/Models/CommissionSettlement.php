<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CommissionSettlement extends Model
{
    public const STATUS_AUTHORIZED = 'authorized';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_PAID = 'paid';

    public const STATUS_VOIDED = 'voided';

    protected $table = 'commission_settlements';

    protected $fillable = [
        'monthly_close_id',
        'beneficiary_user_id',
        'meli_account_id',
        'channel',
        'period_ym',
        'status',
        'authorized_amount_cents',
        'paid_amount_cents',
        'remaining_amount_cents',
        'currency_id',
        'authorized_by_user_id',
        'authorized_at',
        'notes',
    ];

    protected $casts = [
        'authorized_amount_cents' => 'integer',
        'paid_amount_cents' => 'integer',
        'remaining_amount_cents' => 'integer',
        'authorized_at' => 'datetime',
    ];

    public function monthlyClose(): BelongsTo
    {
        return $this->belongsTo(MonthlyClose::class, 'monthly_close_id');
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(User::class, 'beneficiary_user_id');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by_user_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CommissionPayment::class, 'commission_settlement_id')->orderBy('id');
    }
}
