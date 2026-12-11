<?php

namespace App\Models;

class AutomotiveAiQuotaLock extends AutopartesModel
{
    protected $table = 'automotive_ai_quota_locks';

    protected $fillable = [
        'quota_scope',
        'active_run_id',
        'locked_until',
        'paused_until',
        'pause_reason',
        'last_ratelimit_headers_json',
    ];

    protected function casts(): array
    {
        return [
            'active_run_id' => 'integer',
            'locked_until' => 'datetime',
            'paused_until' => 'datetime',
            'last_ratelimit_headers_json' => 'array',
        ];
    }
}
