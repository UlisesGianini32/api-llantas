<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecoveredMerchandiseLot extends Model
{
    public const DISPOSITION_REINGRESO_VENDIBLE = 'reingreso_vendible';

    public const DISPOSITION_REINGRESO_CONDICIONADO = 'reingreso_condicionado';

    public const DISPOSITION_PENDIENTE_PROVEEDOR = 'pendiente_proveedor';

    public const DISPOSITION_ENVIADO_PROVEEDOR = 'enviado_proveedor';

    public const DISPOSITION_BAJA_DANO = 'baja_dano';

    public const DISPOSITION_PERDIDA_DEFINITIVA = 'perdida_definitiva';

    public const DISPOSITION_PENDIENTE_INSPECCION = 'pendiente_inspeccion';

    public const ALL_DISPOSITIONS = [
        self::DISPOSITION_REINGRESO_VENDIBLE,
        self::DISPOSITION_REINGRESO_CONDICIONADO,
        self::DISPOSITION_PENDIENTE_PROVEEDOR,
        self::DISPOSITION_ENVIADO_PROVEEDOR,
        self::DISPOSITION_BAJA_DANO,
        self::DISPOSITION_PERDIDA_DEFINITIVA,
        self::DISPOSITION_PENDIENTE_INSPECCION,
    ];

    public const STATUS_VALUED_ONLY = 'valued_only';

    public const STATUS_RESTOCKED = 'restocked';

    public const STATUS_PARTIALLY_CONSUMED = 'partially_consumed';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_REVERSED = 'reversed';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    protected $table = 'recovered_merchandise_lots';

    protected $fillable = [
        'lot_key',
        'meli_account_id',
        'return_case_id',
        'return_case_item_id',
        'return_case_item_inspection_id',
        'channel',
        'sku',
        'inventory_product_id',
        'llanta_id',
        'disposition',
        'status',
        'quantity_total',
        'quantity_restocked',
        'quantity_available',
        'quantity_consumed',
        'original_unit_cost_cents',
        'approved_recoverable_unit_cents',
        'impairment_unit_cents',
        'carrying_value_unit_cents',
        'currency_id',
        'valuation_source',
        'inventory_movement_id',
        'reversal_movement_id',
        'user_id',
        'restocked_by_user_id',
        'restocked_at',
        'reversed_by_user_id',
        'reversed_at',
        'reason',
        'evidence',
        'meta',
    ];

    protected $casts = [
        'quantity_total' => 'integer',
        'quantity_restocked' => 'integer',
        'quantity_available' => 'integer',
        'quantity_consumed' => 'integer',
        'original_unit_cost_cents' => 'integer',
        'approved_recoverable_unit_cents' => 'integer',
        'impairment_unit_cents' => 'integer',
        'carrying_value_unit_cents' => 'integer',
        'restocked_at' => 'datetime',
        'reversed_at' => 'datetime',
        'meta' => 'array',
    ];

    public function returnCase(): BelongsTo
    {
        return $this->belongsTo(ReturnCase::class, 'return_case_id');
    }

    public function returnCaseItem(): BelongsTo
    {
        return $this->belongsTo(ReturnCaseItem::class, 'return_case_item_id');
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(ReturnCaseItemInspection::class, 'return_case_item_inspection_id');
    }

    public function inventoryProduct(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'inventory_product_id');
    }

    public function llanta(): BelongsTo
    {
        return $this->belongsTo(Llanta::class, 'llanta_id');
    }

    public function inventoryMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id');
    }

    public function consumptions(): HasMany
    {
        return $this->hasMany(RecoveredLotConsumption::class, 'recovered_merchandise_lot_id')->orderBy('id');
    }
}
