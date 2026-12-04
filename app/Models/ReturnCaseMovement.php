<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturnCaseMovement extends Model
{
    public const TYPE_PROVIDER_REFUND = 'provider_refund';

    public const TYPE_PROVIDER_CREDIT_NOTE = 'provider_credit_note';

    public const TYPE_PROVIDER_PENALTY = 'provider_penalty';

    public const TYPE_PROVIDER_SHIPPING = 'provider_shipping';

    public const TYPE_INTERNAL_EXPENSE = 'internal_expense';

    public const TYPE_MANUAL_ADJUSTMENT = 'manual_adjustment';

    public const TYPE_CORRECTION = 'correction';

    public const ALL_TYPES = [
        self::TYPE_PROVIDER_REFUND,
        self::TYPE_PROVIDER_CREDIT_NOTE,
        self::TYPE_PROVIDER_PENALTY,
        self::TYPE_PROVIDER_SHIPPING,
        self::TYPE_INTERNAL_EXPENSE,
        self::TYPE_MANUAL_ADJUSTMENT,
        self::TYPE_CORRECTION,
    ];

    public const SETTLEMENT_APPROVED = 'approved';

    public const SETTLEMENT_CREDIT_NOTE_ISSUED = 'credit_note_issued';

    public const SETTLEMENT_APPLIED = 'applied';

    public const SETTLEMENT_CASH_RECEIVED = 'cash_received';

    public const ALL_SETTLEMENT_STATUSES = [
        self::SETTLEMENT_APPROVED,
        self::SETTLEMENT_CREDIT_NOTE_ISSUED,
        self::SETTLEMENT_APPLIED,
        self::SETTLEMENT_CASH_RECEIVED,
    ];

    protected $table = 'return_case_movements';

    protected $fillable = [
        'return_case_id',
        'return_case_item_id',
        'meli_account_id',
        'idempotency_key',
        'movement_type',
        'direction',
        'amount_cents',
        'currency_id',
        'included_in_net_refund',
        'recovery_group_key',
        'settlement_status',
        'reference_folio',
        'reason',
        'user_id',
        'occurred_at',
        'meta',
    ];

    protected $casts = [
        'amount_cents' => 'integer',
        'included_in_net_refund' => 'boolean',
        'occurred_at' => 'datetime',
        'meta' => 'array',
    ];

    public function returnCase(): BelongsTo
    {
        return $this->belongsTo(ReturnCase::class, 'return_case_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ReturnCaseItem::class, 'return_case_item_id');
    }

    public function meliAccount(): BelongsTo
    {
        return $this->belongsTo(MeliAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
