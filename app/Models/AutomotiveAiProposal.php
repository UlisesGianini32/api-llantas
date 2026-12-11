<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveAiProposal extends AutopartesModel
{
    protected $table = 'automotive_ai_proposals';

    public const SOURCE_GROQ = 'groq';

    public const SOURCE_CHATGPT_IMPORT = 'chatgpt_import';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_PARTIALLY_APPLIED = 'partially_applied';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_STALE = 'stale';

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_id',
        'meli_account_scope',
        'source_type',
        'ai_run_id',
        'batch_token',
        'contract_version',
        'base_draft_version',
        'status',
        'payload_json',
        'diff_json',
        'warnings_json',
        'applied_fields_json',
        'created_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'meli_account_scope' => 'integer',
            'ai_run_id' => 'integer',
            'base_draft_version' => 'integer',
            'payload_json' => 'array',
            'diff_json' => 'array',
            'warnings_json' => 'array',
            'applied_fields_json' => 'array',
            'created_by' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(AutomotivePart::class, 'automotive_part_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(AutomotiveBranch::class, 'branch_id');
    }
}
