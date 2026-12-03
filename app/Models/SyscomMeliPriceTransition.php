<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyscomMeliPriceTransition extends Model
{
    public const STATUS_BACKUP_CREATED = 'BACKUP_CREATED';
    public const STATUS_PUT_IN_FLIGHT = 'PUT_IN_FLIGHT';
    public const STATUS_APPLIED_VERIFIED = 'APPLIED_VERIFIED';
    public const STATUS_ROLLBACK_VERIFIED = 'ROLLBACK_VERIFIED';
    public const STATUS_ROLLBACK_FAILED = 'ROLLBACK_FAILED';
    public const STATUS_REMOTE_STATE_UNKNOWN = 'REMOTE_STATE_UNKNOWN';
    public const STATUS_REQUIRES_MANUAL_REVIEW = 'REQUIRES_MANUAL_REVIEW';
    public const STATUS_EXCLUDED = 'EXCLUDED';

    /** @var list<string> */
    public const BLOCKING_STATUSES = [
        self::STATUS_PUT_IN_FLIGHT,
        self::STATUS_REMOTE_STATE_UNKNOWN,
        self::STATUS_ROLLBACK_FAILED,
        self::STATUS_REQUIRES_MANUAL_REVIEW,
    ];

    protected $table = 'syscom_meli_price_transitions';

    protected $fillable = [
        'operation_id',
        'decision_id',
        'meli_account_id',
        'user_id',
        'mlm',
        'original_price_mxn',
        'original_free_shipping',
        'original_shipping_mode',
        'original_logistic_type',
        'original_status',
        'target_price_mxn',
        'target_free_shipping',
        'financial_evidence_json',
        'execution_status',
        'verification_result_json',
        'rollback_result_json',
        'last_error',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'decision_id' => 'integer',
        'meli_account_id' => 'integer',
        'user_id' => 'integer',
        'original_price_mxn' => 'float',
        'original_free_shipping' => 'boolean',
        'target_price_mxn' => 'float',
        'target_free_shipping' => 'boolean',
        'financial_evidence_json' => 'array',
        'verification_result_json' => 'array',
        'rollback_result_json' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
