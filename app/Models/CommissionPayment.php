<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionPayment extends Model
{
    protected $table = 'commission_payments';

    protected $fillable = [
        'commission_settlement_id',
        'idempotency_key',
        'amount_cents',
        'currency_id',
        'payment_date',
        'reference',
        'payment_method',
        'receipt_path',
        'recorded_by_user_id',
        'notes',
    ];

    protected $casts = [
        'amount_cents' => 'integer',
        'payment_date' => 'date',
    ];

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CommissionSettlement::class, 'commission_settlement_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
