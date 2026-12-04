<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReturnCase extends Model
{
    public const STATUS_PENDIENTE_DEVOLUCION = 'pendiente_devolucion';

    public const STATUS_ETIQUETA_GENERADA = 'etiqueta_generada';

    public const STATUS_EN_TRANSITO = 'en_transito';

    public const STATUS_RECIBIDO_ALMACEN = 'recibido_almacen';

    public const STATUS_PENDIENTE_INSPECCION = 'pendiente_inspeccion';

    public const STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR = 'pendiente_devolucion_proveedor';

    public const STATUS_ENVIADO_PROVEEDOR = 'enviado_proveedor';

    public const STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR = 'pendiente_reembolso_proveedor';

    public const STATUS_REEMBOLSO_PARCIAL = 'reembolso_parcial';

    public const STATUS_REEMBOLSO_TOTAL = 'reembolso_total';

    public const STATUS_MERCANCIA_RECUPERABLE = 'mercancia_recuperable';

    public const STATUS_PERDIDA_DEFINITIVA = 'perdida_definitiva';

    public const STATUS_PENDIENTE_CONCILIACION_FINANCIERA = 'pendiente_conciliacion_financiera';

    public const STATUS_CONCILIADO = 'conciliado';

    public const ALL_STATUSES = [
        self::STATUS_PENDIENTE_DEVOLUCION,
        self::STATUS_ETIQUETA_GENERADA,
        self::STATUS_EN_TRANSITO,
        self::STATUS_RECIBIDO_ALMACEN,
        self::STATUS_PENDIENTE_INSPECCION,
        self::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
        self::STATUS_ENVIADO_PROVEEDOR,
        self::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
        self::STATUS_REEMBOLSO_PARCIAL,
        self::STATUS_REEMBOLSO_TOTAL,
        self::STATUS_MERCANCIA_RECUPERABLE,
        self::STATUS_PERDIDA_DEFINITIVA,
        self::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
        self::STATUS_CONCILIADO,
    ];

    protected $table = 'return_cases';

    protected $fillable = [
        'case_key',
        'meli_account_id',
        'meli_order_id',
        'order_id',
        'claim_id',
        'return_id',
        'channel',
        'status',
        'ml_financial_status',
        'logistic_status',
        'inspection_status',
        'responsible_user_id',
        'syscom_rma_folio',
        'syscom_request_status',
        'syscom_requested_at',
        'syscom_shipped_at',
        'syscom_resolved_at',
        'syscom_credit_note_folio',
        'received_at',
        'inspected_at',
        'reconciled_at',
        'internal_notes',
        'version',
        'meta',
    ];

    protected $casts = [
        'syscom_requested_at' => 'datetime',
        'syscom_shipped_at' => 'datetime',
        'syscom_resolved_at' => 'datetime',
        'received_at' => 'datetime',
        'inspected_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'version' => 'integer',
        'meta' => 'array',
    ];

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MeliOrder::class, 'meli_order_id');
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturnCaseItem::class, 'return_case_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(ReturnCaseMovement::class, 'return_case_id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(ReturnCaseAudit::class, 'return_case_id')->orderByDesc('id');
    }

    public function recoveredLots(): HasMany
    {
        return $this->hasMany(RecoveredMerchandiseLot::class, 'return_case_id')->orderByDesc('id');
    }
}
