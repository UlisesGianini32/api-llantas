<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliOrderReturnReceipt extends AutopartesModel
{
    protected $table = 'automotive_meli_order_return_receipts';

    protected $fillable = [
        'order_id',
        'branch_id',
        'automotive_part_id',
        'location_id',
        'meli_account_id',
        'meli_order_id',
        'order_item_key',
        'receipt_key',
        'return_case_id',
        'quantity',
        'movement_id',
        'received_by',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'branch_id' => 'integer',
            'automotive_part_id' => 'integer',
            'location_id' => 'integer',
            'meli_account_id' => 'integer',
            'quantity' => 'integer',
            'movement_id' => 'integer',
            'received_by' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(AutomotiveMeliOrder::class, 'order_id');
    }
}
