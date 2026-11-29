<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinancialSourceEvent extends Model
{
    public const SOURCE_ML_BILLING = 'ml_billing';

    public const SOURCE_ML_SHIPMENT_COSTS = 'ml_shipment_costs';

    public const SOURCE_ML_RETURN_COST = 'ml_return_cost';

    public const SOURCE_ML_RETURNS_V2 = 'ml_returns_v2';

    public const SOURCE_ML_CLAIM = 'ml_claim';

    public const ROLE_AUTHORITATIVE = 'authoritative';

    public const ROLE_INFORMATIVE = 'informative';

    protected $table = 'financial_source_events';

    protected $fillable = [
        'meli_account_id',
        'meli_order_id',
        'order_id',
        'pack_id',
        'shipping_id',
        'claim_id',
        'payment_id',
        'source',
        'external_event_id',
        'idempotency_key',
        'event_role',
        'event_category',
        'movement_type',
        'movement_subtype',
        'amount_cents',
        'raw_amount_cents',
        'currency_id',
        'currency_source',
        'event_date',
        'accounting_period',
        'observed_at',
        'reconciliation_status',
        'revision_number',
        'payload',
    ];

    protected $casts = [
        'amount_cents' => 'integer',
        'raw_amount_cents' => 'integer',
        'revision_number' => 'integer',
        'event_date' => 'datetime',
        'observed_at' => 'datetime',
        'payload' => 'array',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }

    public function informativeLinks(): HasMany
    {
        return $this->hasMany(FinancialReconciliationLink::class, 'informative_event_id');
    }

    public function authoritativeLinks(): HasMany
    {
        return $this->hasMany(FinancialReconciliationLink::class, 'authoritative_event_id');
    }
}
