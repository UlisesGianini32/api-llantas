<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MpReportImportRow extends Model
{
    public const STATUS_MATCHED = 'matched';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_AMBIGUOUS = 'ambiguous';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CASH_ONLY = 'cash_only';

    protected $table = 'mp_report_import_rows';

    protected $fillable = [
        'mp_report_import_id',
        'meli_account_id',
        'row_number',
        'row_status',
        'movement_category',
        'recognition_scope',
        'source_id',
        'external_reference',
        'order_id',
        'meli_order_id',
        'financial_source_event_id',
        'idempotency_key',
        'gross_amount_cents',
        'net_amount_cents',
        'fee_amount_cents',
        'shipping_amount_cents',
        'tax_amount_cents',
        'currency_id',
        'event_date',
        'accounting_period',
        'validation_error',
        'candidate_order_ids',
        'payload',
    ];

    protected $casts = [
        'row_number' => 'integer',
        'gross_amount_cents' => 'integer',
        'net_amount_cents' => 'integer',
        'fee_amount_cents' => 'integer',
        'shipping_amount_cents' => 'integer',
        'tax_amount_cents' => 'integer',
        'event_date' => 'datetime',
        'candidate_order_ids' => 'array',
        'payload' => 'array',
    ];

    public function import(): BelongsTo
    {
        return $this->belongsTo(MpReportImport::class, 'mp_report_import_id');
    }

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }

    public function financialSourceEvent(): BelongsTo
    {
        return $this->belongsTo(FinancialSourceEvent::class, 'financial_source_event_id');
    }
}
