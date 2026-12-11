<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveAiRun extends AutopartesModel
{
    protected $table = 'automotive_ai_runs';

    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CACHED = 'cached';

    public const STATUS_QUOTA_EXHAUSTED = 'quota_exhausted';

    public const STATUS_RATE_LIMITED = 'rate_limited';

    public const STATUS_FAILED = 'failed';

    public const STATUS_BLOCKED = 'blocked';

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_scope',
        'quota_scope',
        'provider',
        'model',
        'prompt_version',
        'input_hash',
        'status',
        'cache_hit',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'reserved_tokens',
        'http_status',
        'http_attempts',
        'duration_ms',
        'error_message',
        'response_payload_json',
        'requested_by',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_scope' => 'integer',
            'cache_hit' => 'boolean',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'total_tokens' => 'integer',
            'reserved_tokens' => 'integer',
            'http_status' => 'integer',
            'http_attempts' => 'integer',
            'duration_ms' => 'integer',
            'response_payload_json' => 'array',
            'requested_by' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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
