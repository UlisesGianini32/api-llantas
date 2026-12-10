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

    /** Estados que un formulario HTTP puede asignar manualmente (nunca 'ready' directo). */
    public const MANUAL_COMMERCIAL_STATUSES = [
        self::COMMERCIAL_DRAFT,
        self::COMMERCIAL_IN_REVIEW,
        self::COMMERCIAL_BLOCKED,
    ];

    public const APPROVAL_UNPREPARED = 'unprepared';

    public const APPROVAL_PREPARED = 'prepared';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_PUBLISHABLE = 'publishable';

    public const AI_PENDING = 'pending';

    public const AI_INVESTIGATING = 'investigating';

    public const AI_PREPARED = 'prepared';

    public const AI_NEEDS_REVIEW = 'needs_review';

    public const AI_APPROVED = 'approved';

    public const AI_INSUFFICIENT_INFO = 'insufficient_info';

    public const AI_QUOTA_EXHAUSTED = 'quota_exhausted';

    public const AI_ERROR = 'error';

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
        'documental_vendor',
        'candidate_manufacturer',
        'candidate_brand',
        'verified_brand',
        'verified_manufacturer',
        'commercial_mpn',
        'model_name',
        'commercial_description',
        'channel_price_mxn',
        'channel_price_approved_by',
        'channel_price_approved_at',
        'listing_type_id',
        'condition',
        'condition_verified',
        'condition_verified_by',
        'condition_verified_at',
        'warranty_text',
        'official_store_id',
        'package_weight_grams',
        'package_length_cm',
        'package_width_cm',
        'package_height_cm',
        'universal_code',
        'gtin_type',
        'gtin_verified',
        'gtin_required',
        'meli_category_id',
        'meli_category_name',
        'meli_category_path',
        'category_validated_at',
        'candidate_categories_json',
        'attributes_json',
        'missing_attributes_json',
        'attributes_consulted_at',
        'compatibilities_json',
        'ai_contradictions_json',
        'resolved_contradictions_json',
        'ai_missing_info_json',
        'ai_sources_json',
        'ai_photo_queries_json',
        'ai_needs_human_review',
        'primary_image_url',
        'media_count',
        'media_candidates_count',
        'media_approved_count',
        'media_usable_count',
        'media_status',
        'commercial_status',
        'ai_status',
        'approval_status',
        'approved_by',
        'approved_at',
        'approved_fields_json',
        'field_evidences_json',
        'publish_status',
        'mlm_id',
        'ml_permalink',
        'last_error',
        'last_error_at',
        'updated_by',
        'draft_version',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'meli_account_scope' => 'integer',
            'official_store_id' => 'integer',
            'channel_price_approved_by' => 'integer',
            'channel_price_approved_at' => 'datetime',
            'condition_verified' => 'boolean',
            'condition_verified_by' => 'integer',
            'condition_verified_at' => 'datetime',
            'package_weight_grams' => 'integer',
            'package_length_cm' => 'integer',
            'package_width_cm' => 'integer',
            'package_height_cm' => 'integer',
            'media_candidates_count' => 'integer',
            'media_approved_count' => 'integer',
            'media_usable_count' => 'integer',
            'gtin_verified' => 'boolean',
            'gtin_required' => 'boolean',
            'category_validated_at' => 'datetime',
            'attributes_consulted_at' => 'datetime',
            'candidate_categories_json' => 'array',
            'attributes_json' => 'array',
            'missing_attributes_json' => 'array',
            'compatibilities_json' => 'array',
            'ai_contradictions_json' => 'array',
            'resolved_contradictions_json' => 'array',
            'ai_missing_info_json' => 'array',
            'ai_sources_json' => 'array',
            'ai_photo_queries_json' => 'array',
            'ai_needs_human_review' => 'boolean',
            'media_count' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'approved_fields_json' => 'array',
            'field_evidences_json' => 'array',
            'last_error_at' => 'datetime',
            'updated_by' => 'integer',
            'draft_version' => 'integer',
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
