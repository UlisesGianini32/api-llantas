<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliPublication extends AutopartesModel
{
    protected $table = 'automotive_meli_publications';

    // PASO 4.5: Máquina de estados anti-duplicados
    public const STATUS_DRAFT = 'draft';

    public const STATUS_VALIDATED = 'validated';

    public const STATUS_PUBLISHING = 'publishing';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_PARTIALLY_PUBLISHED = 'partially_published';

    public const STATUS_UNKNOWN_RESULT = 'unknown_result';

    public const STATUS_RECONCILIATION_REQUIRED = 'reconciliation_required';

    public const STATUS_ERROR = 'error';

    public const STATUS_PAUSED = 'paused';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_VALIDATED,
        self::STATUS_PUBLISHING,
        self::STATUS_PUBLISHED,
        self::STATUS_PARTIALLY_PUBLISHED,
        self::STATUS_UNKNOWN_RESULT,
        self::STATUS_RECONCILIATION_REQUIRED,
        self::STATUS_ERROR,
        self::STATUS_PAUSED,
    ];

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_id',
        'seller_id',
        'official_store_id',
        'mlm_id',
        'catalog_product_id',
        'user_product_id',
        'stable_sku',
        'variation_id',
        'published_price_mxn',
        'published_quantity',
        'allocated_quota',
        'listing_type_id',
        'local_status',
        'remote_status',
        'idempotency_key',
        'last_synced_at',
        'reconciliation_attempts',
        'reconciliation_window_until',
        'reconciled_at',
        'approved_draft_version',
        'approved_pictures_hash',
        'last_error',
        'partial_failures_json',
        'payload_snapshot_json',
        'audit_log_json',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'official_store_id' => 'integer',
            'published_quantity' => 'integer',
            'allocated_quota' => 'integer',
            'last_synced_at' => 'datetime',
            'reconciliation_attempts' => 'integer',
            'reconciliation_window_until' => 'datetime',
            'reconciled_at' => 'datetime',
            'approved_draft_version' => 'integer',
            'partial_failures_json' => 'array',
            'payload_snapshot_json' => 'array',
            'audit_log_json' => 'array',
            'created_by' => 'integer',
            'updated_by' => 'integer',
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

    public function appendAudit(string $action, ?int $userId, array $meta = []): void
    {
        $log = is_array($this->audit_log_json) ? $this->audit_log_json : [];
        $log[] = [
            'action' => $action,
            'user_id' => $userId,
            'at' => now()->toIso8601String(),
            'meta' => $meta,
        ];
        $this->audit_log_json = array_slice($log, -80);
    }
}
