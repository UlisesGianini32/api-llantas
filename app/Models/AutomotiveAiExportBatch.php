<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveAiExportBatch extends AutopartesModel
{
    protected $table = 'automotive_ai_export_batches';

    protected $fillable = [
        'batch_token',
        'branch_id',
        'meli_account_id',
        'meli_account_scope',
        'contract_version',
        'part_ids_json',
        'part_codes_json',
        'draft_versions_json',
        'created_by',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'meli_account_scope' => 'integer',
            'part_ids_json' => 'array',
            'part_codes_json' => 'array',
            'draft_versions_json' => 'array',
            'created_by' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(AutomotiveBranch::class, 'branch_id');
    }
}
