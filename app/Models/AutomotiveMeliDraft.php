<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliDraft extends AutopartesModel
{
    protected $table = 'automotive_meli_drafts';

    public const COMMERCIAL_DRAFT = 'draft';

    public const COMMERCIAL_IN_REVIEW = 'in_review';

    public const COMMERCIAL_READY = 'ready';

    public const COMMERCIAL_BLOCKED = 'blocked';

    public const COMMERCIAL_STATUSES = [
        self::COMMERCIAL_DRAFT,
        self::COMMERCIAL_IN_REVIEW,
        self::COMMERCIAL_READY,
        self::COMMERCIAL_BLOCKED,
    ];

    public const MEDIA_PENDING = 'pending';

    public const MEDIA_READY = 'ready';

    public const MEDIA_ERROR = 'error';

    public const PUBLISH_NOT_PUBLISHED = 'not_published';

    public const PUBLISH_QUEUED = 'queued';

    public const PUBLISH_PUBLISHED = 'published';

    public const PUBLISH_ERROR = 'error';

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_id',
        'meli_account_scope',
        'commercial_title',
        'commercial_brand',
        'commercial_mpn',
        'commercial_description',
        'universal_code',
        'meli_category_id',
        'meli_category_name',
        'meli_category_path',
        'attributes_json',
        'compatibilities_json',
        'primary_image_url',
        'media_count',
        'media_status',
        'commercial_status',
        'publish_status',
        'mlm_id',
        'ml_permalink',
        'last_error',
        'last_error_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'meli_account_scope' => 'integer',
            'attributes_json' => 'array',
            'compatibilities_json' => 'array',
            'media_count' => 'integer',
            'last_error_at' => 'datetime',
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
}
