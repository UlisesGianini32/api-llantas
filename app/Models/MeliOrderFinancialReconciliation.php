<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeliOrderFinancialReconciliation extends Model
{
    protected $table = 'meli_order_financial_reconciliations';

    protected $fillable = [
        'meli_account_id',
        'meli_order_id',
        'order_id',
        'reconciliation_status',
        'return_status',
        'money_status',
        'commission_original_cents',
        'commission_bonus_cents',
        'commission_net_cents',
        'shipping_outbound_cents',
        'shipping_bonus_cents',
        'shipping_return_informed_cents',
        'shipping_return_reconciled_cents',
        'tax_iva_original_cents',
        'tax_iva_refunded_cents',
        'tax_isr_original_cents',
        'tax_isr_refunded_cents',
        'unclassified_events_count',
        'has_cross_month_adjustments',
        'has_incomplete_source_data',
        'last_synced_at',
        'summary_meta',
    ];

    protected $casts = [
        'commission_original_cents' => 'integer',
        'commission_bonus_cents' => 'integer',
        'commission_net_cents' => 'integer',
        'shipping_outbound_cents' => 'integer',
        'shipping_bonus_cents' => 'integer',
        'shipping_return_informed_cents' => 'integer',
        'shipping_return_reconciled_cents' => 'integer',
        'tax_iva_original_cents' => 'integer',
        'tax_iva_refunded_cents' => 'integer',
        'tax_isr_original_cents' => 'integer',
        'tax_isr_refunded_cents' => 'integer',
        'unclassified_events_count' => 'integer',
        'has_cross_month_adjustments' => 'boolean',
        'has_incomplete_source_data' => 'boolean',
        'last_synced_at' => 'datetime',
        'summary_meta' => 'array',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }
}
