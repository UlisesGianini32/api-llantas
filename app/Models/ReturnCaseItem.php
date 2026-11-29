<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReturnCaseItem extends Model
{
    public const CONDITION_NUEVA_VENDIBLE = 'nueva_vendible';

    public const CONDITION_VENDIBLE_CON_DESCUENTO = 'vendible_con_descuento';

    public const CONDITION_DANADA = 'danada';

    public const CONDITION_NO_RECUPERABLE = 'no_recuperable';

    public const CONDITION_PENDIENTE_INSPECCION = 'pendiente_inspeccion';

    public const CONDITION_NO_RECIBIDA = 'no_recibida';

    public const ALL_CONDITIONS = [
        self::CONDITION_NUEVA_VENDIBLE,
        self::CONDITION_VENDIBLE_CON_DESCUENTO,
        self::CONDITION_DANADA,
        self::CONDITION_NO_RECUPERABLE,
        self::CONDITION_PENDIENTE_INSPECCION,
        self::CONDITION_NO_RECIBIDA,
    ];

    protected $table = 'return_case_items';

    protected $fillable = [
        'return_case_id',
        'meli_order_item_id',
        'item_key',
        'item_id',
        'sku',
        'title',
        'compound_type',
        'units_per_commercial_qty',
        'commercial_qty_sold',
        'physical_qty_sold',
        'qty_claimed',
        'qty_authorized',
        'qty_shipped_back',
        'qty_received_physical',
        'unit_acquisition_cost_cents',
        'total_acquisition_cost_cents',
        'cost_source',
        'cost_has_historical_evidence',
        'physical_condition',
        'recoverable_value_cents',
        'inspection_evidence',
        'disposition',
        'meta',
    ];

    protected $casts = [
        'units_per_commercial_qty' => 'integer',
        'commercial_qty_sold' => 'integer',
        'physical_qty_sold' => 'integer',
        'qty_claimed' => 'integer',
        'qty_authorized' => 'integer',
        'qty_shipped_back' => 'integer',
        'qty_received_physical' => 'integer',
        'unit_acquisition_cost_cents' => 'integer',
        'total_acquisition_cost_cents' => 'integer',
        'cost_has_historical_evidence' => 'boolean',
        'recoverable_value_cents' => 'integer',
        'meta' => 'array',
    ];

    public function returnCase(): BelongsTo
    {
        return $this->belongsTo(ReturnCase::class, 'return_case_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(MeliOrderItem::class, 'meli_order_item_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(ReturnCaseMovement::class, 'return_case_item_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(ReturnCaseItemInspection::class, 'return_case_item_id')->orderBy('id');
    }
}
