<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MpReportImport extends Model
{
    public const TYPE_RELEASE_REPORT = 'mp_release_report';

    public const TYPE_SETTLEMENT_REPORT = 'mp_settlement_report';

    public const TYPE_UNSUPPORTED = 'unsupported';

    public const STATUS_PREVIEWED = 'previewed';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'mp_report_imports';

    protected $fillable = [
        'meli_account_id',
        'report_type',
        'original_filename',
        'stored_path',
        'file_sha256',
        'file_size_bytes',
        'detected_encoding',
        'detected_delimiter',
        'currency_id',
        'period_from',
        'period_to',
        'status',
        'total_rows',
        'valid_rows',
        'duplicate_rows',
        'rejected_rows',
        'matched_rows',
        'unmatched_rows',
        'ambiguous_rows',
        'events_created',
        'links_created',
        'user_id',
        'confirmed_by_user_id',
        'confirmed_at',
        'summary_meta',
    ];

    protected $casts = [
        'file_size_bytes' => 'integer',
        'period_from' => 'date',
        'period_to' => 'date',
        'total_rows' => 'integer',
        'valid_rows' => 'integer',
        'duplicate_rows' => 'integer',
        'rejected_rows' => 'integer',
        'matched_rows' => 'integer',
        'unmatched_rows' => 'integer',
        'ambiguous_rows' => 'integer',
        'events_created' => 'integer',
        'links_created' => 'integer',
        'confirmed_at' => 'datetime',
        'summary_meta' => 'array',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(MpReportImportRow::class, 'mp_report_import_id')->orderBy('row_number');
    }
}
