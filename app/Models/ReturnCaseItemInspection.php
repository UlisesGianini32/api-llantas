<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturnCaseItemInspection extends Model
{
    protected $table = 'return_case_item_inspections';

    protected $fillable = [
        'return_case_id',
        'return_case_item_id',
        'quantity',
        'physical_condition',
        'unit_recoverable_value_cents',
        'total_recoverable_value_cents',
        'disposition',
        'inspection_evidence',
        'user_id',
        'inspected_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_recoverable_value_cents' => 'integer',
        'total_recoverable_value_cents' => 'integer',
        'inspected_at' => 'datetime',
    ];

    public function returnCase(): BelongsTo
    {
        return $this->belongsTo(ReturnCase::class, 'return_case_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ReturnCaseItem::class, 'return_case_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
