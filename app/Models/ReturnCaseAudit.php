<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturnCaseAudit extends Model
{
    public $timestamps = false;

    protected $table = 'return_case_audits';

    protected $fillable = [
        'return_case_id',
        'user_id',
        'action',
        'field',
        'old_values',
        'new_values',
        'reason',
        'created_at',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];

    public function returnCase(): BelongsTo
    {
        return $this->belongsTo(ReturnCase::class, 'return_case_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
