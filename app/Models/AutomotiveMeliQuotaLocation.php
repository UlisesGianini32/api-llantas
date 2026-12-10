<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliQuotaLocation extends AutopartesModel
{
    protected $table = 'automotive_meli_quota_locations';

    protected $fillable = [
        'quota_id',
        'branch_id',
        'automotive_part_id',
        'automotive_location_id',
        'meli_account_id',
        'publication_id',
        'allocated_quantity',
        'order_committed_quantity',
    ];

    protected function casts(): array
    {
        return [
            'quota_id' => 'integer',
            'branch_id' => 'integer',
            'automotive_part_id' => 'integer',
            'automotive_location_id' => 'integer',
            'meli_account_id' => 'integer',
            'publication_id' => 'integer',
            'allocated_quantity' => 'integer',
            'order_committed_quantity' => 'integer',
        ];
    }

    public function quota(): BelongsTo
    {
        return $this->belongsTo(AutomotiveMeliChannelQuota::class, 'quota_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(AutomotiveLocation::class, 'automotive_location_id');
    }
}
