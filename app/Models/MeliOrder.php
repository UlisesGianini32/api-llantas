<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MeliOrder extends Model
{
    protected $table = 'meli_orders';

    protected $fillable = [
        'meli_account_id',
        'order_id',
        'topic',
        'resource',
        'status',
        'shipping_id',
        'pack_id',
        'shipping_status',
        'shipping_substatus',
        'shipping_mode',
        'shipping_type',
        'shipping_logistic_type',
        'delivery_type',
        'delivery_classification_reason',
        'delivery_classified_at',
        'needs_shipping_review',
        'shipping_process_date',
        'display_id',
        'shipping_raw',
        'seller_shipping_cost',
        'seller_shipping_cost_source',
        'seller_shipping_cost_synced_at',
        'seller_shipping_cost_raw',
        'raw',
        'processed_at',
        'stock_applied_at',
        'syscom_order_folio',
        'syscom_order_synced_at',
        'syscom_order_error',
        'syscom_order_error_code',
        'syscom_order_attempt_count',
        'syscom_order_last_attempt_at',
        'syscom_order_next_retry_at',
        'syscom_order_raw',
        'syscom_order_attempts',
        'syscom_order_cancelled_at',
        'syscom_order_cancel_error',
        'syscom_order_cancel_raw',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'raw' => 'array',
        'shipping_raw' => 'array',
        'seller_shipping_cost' => 'decimal:2',
        'seller_shipping_cost_synced_at' => 'datetime',
        'seller_shipping_cost_raw' => 'array',
        'shipping_process_date' => 'date',
        'delivery_classified_at' => 'datetime',
        'needs_shipping_review' => 'boolean',
        'processed_at' => 'datetime',
        'stock_applied_at' => 'datetime',
        'syscom_order_synced_at' => 'datetime',
        'syscom_order_attempt_count' => 'integer',
        'syscom_order_last_attempt_at' => 'datetime',
        'syscom_order_next_retry_at' => 'datetime',
        'syscom_order_raw' => 'array',
        'syscom_order_attempts' => 'array',
        'syscom_order_cancelled_at' => 'datetime',
        'syscom_order_cancel_raw' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MeliOrderItem::class, 'meli_order_id');
    }

    public function claims(): HasMany
    {
        return $this->hasMany(MeliClaim::class, 'meli_order_id');
    }

    public function financialEvents(): HasMany
    {
        return $this->hasMany(FinancialSourceEvent::class, 'meli_order_id');
    }

    public function financialReconciliation(): HasOne
    {
        return $this->hasOne(MeliOrderFinancialReconciliation::class, 'meli_order_id');
    }

    public function returnCases(): HasMany
    {
        return $this->hasMany(ReturnCase::class, 'meli_order_id');
    }
}
