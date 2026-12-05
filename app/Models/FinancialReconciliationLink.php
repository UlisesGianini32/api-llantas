<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialReconciliationLink extends Model
{
    public const TYPE_OUTBOUND_SHIPPING_MATCH = 'outbound_shipping_match';

    public const TYPE_RETURN_SHIPPING_MATCH = 'return_shipping_match';

    public const TYPE_BONUS_OFFSET = 'bonus_offset';

    public const TYPE_TAX_REFUND_OFFSET = 'tax_refund_offset';

    protected $table = 'financial_reconciliation_links';

    protected $fillable = [
        'meli_account_id',
        'meli_order_id',
        'informative_event_id',
        'authoritative_event_id',
        'link_type',
        'reconciled_amount_cents',
        'notes',
        'reconciled_at',
    ];

    protected $casts = [
        'reconciled_amount_cents' => 'integer',
        'reconciled_at' => 'datetime',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }

    public function informativeEvent(): BelongsTo
    {
        return $this->belongsTo(FinancialSourceEvent::class, 'informative_event_id');
    }

    public function authoritativeEvent(): BelongsTo
    {
        return $this->belongsTo(FinancialSourceEvent::class, 'authoritative_event_id');
    }
}
