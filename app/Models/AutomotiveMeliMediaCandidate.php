<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliMediaCandidate extends AutopartesModel
{
    protected $table = 'automotive_meli_media_candidates';

    public const SOURCE_MELI_CATALOG = 'meli_catalog';

    public const SOURCE_MANUFACTURER_URL = 'manufacturer_url';

    public const SOURCE_CHATGPT_CANDIDATE = 'chatgpt_candidate';

    public const SOURCE_MANUAL_URL = 'manual_url';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED_REFERENCE = 'approved_reference';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_scope',
        'source_type',
        'source_label',
        'source_url',
        'identity_note',
        'review_status',
        'created_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_scope' => 'integer',
            'created_by' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(AutomotivePart::class, 'automotive_part_id');
    }
}
