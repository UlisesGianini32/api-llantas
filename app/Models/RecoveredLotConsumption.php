<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecoveredLotConsumption extends Model
{
    protected $table = 'recovered_lot_consumptions';

    protected $fillable = [
        'recovered_merchandise_lot_id',
        'meli_account_id',
        'meli_order_id',
        'external_sale_ref',
        'idempotency_key',
        'quantity_consumed',
        'carrying_cost_unit_cents',
        'carrying_cost_total_cents',
        'sale_price_total_cents',
        'gross_profit_cents',
        'currency_id',
        'user_id',
        'consumed_at',
        'reason',
    ];

    protected $casts = [
        'quantity_consumed' => 'integer',
        'carrying_cost_unit_cents' => 'integer',
        'carrying_cost_total_cents' => 'integer',
        'sale_price_total_cents' => 'integer',
        'gross_profit_cents' => 'integer',
        'consumed_at' => 'datetime',
    ];

    public function lot(): BelongsTo
    {
        return $this->belongsTo(RecoveredMerchandiseLot::class, 'recovered_merchandise_lot_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
