<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyCloseItem extends Model
{
    public const INCLUSION_INCLUDED = 'included';

    public const INCLUSION_EXCLUDED_PENDING = 'excluded_pending';

    protected $table = 'monthly_close_items';

    protected $fillable = [
        'monthly_close_id',
        'meli_account_id',
        'meli_order_id',
        'order_id',
        'channel',
        'inclusion_status',
        'exclusion_reasons',
        'quality_state',
        'original_sale_cents',
        'buyer_refund_confirmed_cents',
        'acquisition_cost_cents',
        'ml_commission_net_cents',
        'ml_logistic_net_cents',
        'provider_recoveries_cents',
        'recoverable_asset_cents',
        'internal_expenses_cents',
        'operating_profit_reconciled_cents',
        'reconciled_cashflow_cents',
        'snapshot_payload',
    ];

    protected $casts = [
        'exclusion_reasons' => 'array',
        'original_sale_cents' => 'integer',
        'buyer_refund_confirmed_cents' => 'integer',
        'acquisition_cost_cents' => 'integer',
        'ml_commission_net_cents' => 'integer',
        'ml_logistic_net_cents' => 'integer',
        'provider_recoveries_cents' => 'integer',
        'recoverable_asset_cents' => 'integer',
        'internal_expenses_cents' => 'integer',
        'operating_profit_reconciled_cents' => 'integer',
        'reconciled_cashflow_cents' => 'integer',
        'snapshot_payload' => 'array',
    ];

    public function monthlyClose(): BelongsTo
    {
        return $this->belongsTo(MonthlyClose::class, 'monthly_close_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }
}
