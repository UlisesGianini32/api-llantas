<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyscomMeliPriceDecision extends Model
{
    protected $table = 'syscom_meli_price_decisions';

    protected $fillable = [
        'decision_uuid',
        'meli_account_id',
        'user_id',
        'mlm',
        'syscom_product_id',
        'syscom_producto_id',
        'price_scope',
        'piezas',
        'costo_unitario_mxn',
        'costo_total_mxn',
        'costo_fingerprint',
        'formula_price_mxn',
        'legacy_floor_mxn',
        'approved_price_mxn',
        'approved_free_shipping',
        'tier_key',
        'min_net_profit_mxn',
        'estimated_net_profit_mxn',
        'estimated_recibes_mxn',
        'estimated_taxes_mxn',
        'sale_fee_amount',
        'shipping_cost',
        'verification_status',
        'decision_status',
        'evidence_json',
        'verified_at',
        'expires_at',
    ];

    protected $casts = [
        'meli_account_id' => 'integer',
        'user_id' => 'integer',
        'syscom_product_id' => 'integer',
        'syscom_producto_id' => 'integer',
        'piezas' => 'integer',
        'costo_unitario_mxn' => 'float',
        'costo_total_mxn' => 'float',
        'formula_price_mxn' => 'float',
        'legacy_floor_mxn' => 'float',
        'approved_price_mxn' => 'float',
        'approved_free_shipping' => 'boolean',
        'min_net_profit_mxn' => 'float',
        'estimated_net_profit_mxn' => 'float',
        'estimated_recibes_mxn' => 'float',
        'estimated_taxes_mxn' => 'float',
        'sale_fee_amount' => 'float',
        'shipping_cost' => 'float',
        'evidence_json' => 'array',
        'verified_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function isCurrentlyValid(?int $nowTimestamp = null): bool
    {
        if ($this->decision_status !== 'APPROVED' || $this->verification_status !== 'VERIFIED') {
            return false;
        }
        if ($this->expires_at === null) {
            return false;
        }
        $now = $nowTimestamp ?? time();

        return $this->expires_at->getTimestamp() > $now;
    }
}
