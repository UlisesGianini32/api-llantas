<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliChannelQuota extends AutopartesModel
{
    protected $table = 'automotive_meli_channel_quotas';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RELEASED = 'released';

    public const STATUS_PAUSED = 'paused';

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_id',
        'publication_id',
        'allocated_quantity',
        'order_committed_quantity',
        'status',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'publication_id' => 'integer',
            'allocated_quantity' => 'integer',
            'order_committed_quantity' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(AutomotivePart::class, 'automotive_part_id');
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(AutomotiveMeliPublication::class, 'publication_id');
    }

    /** Cupo libre en esta publicación (asignado menos comprometido por pedidos ML activos). */
    public function availableInChannel(): int
    {
        return max(0, (int) $this->allocated_quantity - (int) $this->order_committed_quantity);
    }
}
