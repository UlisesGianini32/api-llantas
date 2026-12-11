<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliOrder extends AutopartesModel
{
    protected $table = 'automotive_meli_orders';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_PAID = 'paid';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_RETURNED_PENDING_INSPECTION = 'returned_pending_inspection';

    public const STATUS_RETURNED_RESTOCKED = 'returned_restocked';

    protected $fillable = [
        'branch_id',
        'meli_account_id',
        'seller_id',
        'meli_order_id',
        'order_item_key',
        'publication_id',
        'automotive_part_id',
        'mlm_id',
        'variation_id',
        'quantity',
        'dispatched_quantity',
        'returned_quantity',
        'return_case_id',
        'order_status',
        'reserved_from_quota',
        'paid_at',
        'reserved_at',
        'dispatched_at',
        'cancelled_at',
        'return_received_physically',
        'return_condition_ok',
        'return_restocked_at',
        'events_log_json',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'publication_id' => 'integer',
            'automotive_part_id' => 'integer',
            'quantity' => 'integer',
            'dispatched_quantity' => 'integer',
            'returned_quantity' => 'integer',
            'reserved_from_quota' => 'boolean',
            'paid_at' => 'datetime',
            'reserved_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'return_received_physically' => 'boolean',
            'return_condition_ok' => 'boolean',
            'return_restocked_at' => 'datetime',
            'events_log_json' => 'array',
        ];
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(AutomotiveMeliPublication::class, 'publication_id');
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(AutomotivePart::class, 'automotive_part_id');
    }

    public function appendEvent(string $event, array $meta = []): void
    {
        $log = is_array($this->events_log_json) ? $this->events_log_json : [];
        $log[] = [
            'event' => $event,
            'at' => now()->toIso8601String(),
            'meta' => $meta,
        ];
        $this->events_log_json = array_slice($log, -60);
    }
}
