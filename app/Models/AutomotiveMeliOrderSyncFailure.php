<?php

namespace App\Models;

class AutomotiveMeliOrderSyncFailure extends AutopartesModel
{
    public const STATUS_PENDING_RECOVERY = 'pending_recovery';

    public const STATUS_RECOVERED = 'recovered';

    public const STATUS_EXHAUSTED = 'exhausted';

    public const STATUS_IGNORED = 'ignored';

    protected $table = 'automotive_meli_order_sync_failures';

    protected $fillable = [
        'meli_account_id',
        'seller_id',
        'meli_order_id',
        'status',
        'attempts',
        'max_attempts',
        'last_error',
        'last_attempted_at',
        'recovered_at',
        'recovered_by',
        'has_unreserved_paid_alert',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'last_attempted_at' => 'datetime',
            'recovered_at' => 'datetime',
            'recovered_by' => 'integer',
            'has_unreserved_paid_alert' => 'boolean',
        ];
    }
}
