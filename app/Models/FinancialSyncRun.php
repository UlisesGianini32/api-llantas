<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialSyncRun extends Model
{
    protected $table = 'financial_sync_runs';

    protected $fillable = [
        'meli_account_id',
        'status',
        'dry_run',
        'orders_selected',
        'orders_processed',
        'events_created',
        'events_skipped_idempotent',
        'links_created',
        'http_requests_count',
        'http_206_count',
        'http_429_count',
        'errors_count',
        'options',
        'notes',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'dry_run' => 'boolean',
        'orders_selected' => 'integer',
        'orders_processed' => 'integer',
        'events_created' => 'integer',
        'events_skipped_idempotent' => 'integer',
        'links_created' => 'integer',
        'http_requests_count' => 'integer',
        'http_206_count' => 'integer',
        'http_429_count' => 'integer',
        'errors_count' => 'integer',
        'options' => 'array',
        'notes' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }
}
