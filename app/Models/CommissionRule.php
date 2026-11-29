<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionRule extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_AUTHORIZED = 'authorized';

    public const STATUS_INACTIVE = 'inactive';

    public const BASE_OPERATING_PROFIT = 'operating_profit_reconciled';

    public const BASE_CASH_RECONCILED = 'cash_reconciled_profit';

    protected $table = 'commission_rules';

    protected $fillable = [
        'beneficiary_user_id',
        'channel',
        'meli_account_id',
        'rate_bps',
        'effective_from',
        'effective_to',
        'calculation_base',
        'policy_config',
        'status',
        'version',
        'authorized_by_user_id',
        'authorized_at',
        'notes',
    ];

    protected $casts = [
        'rate_bps' => 'integer',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'policy_config' => 'array',
        'version' => 'integer',
        'authorized_at' => 'datetime',
    ];

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(User::class, 'beneficiary_user_id');
    }

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by_user_id');
    }

    public function ratePercent(): float
    {
        return round($this->rate_bps / 100, 2);
    }
}
