<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomotiveMeliMediaCandidate extends AutopartesModel
{
    protected $table = 'automotive_meli_media_candidates';

    public const SOURCE_MELI_CATALOG = 'meli_catalog';

    public const SOURCE_MANUFACTURER_URL = 'manufacturer_url';

    public const SOURCE_MANUFACTURER_FILE = 'manufacturer_file';

    public const SOURCE_CHATGPT_CANDIDATE = 'chatgpt_candidate';

    public const SOURCE_MANUAL_URL = 'manual_url';

    public const SOURCE_CAMERA_CAPTURE = 'camera_capture';

    public const SOURCE_CLIPBOARD_PASTE = 'clipboard_paste';

    public const SOURCE_FILE_UPLOAD = 'file_upload';

    // Estados de autorización de derechos de uso
    public const AUTH_PENDING = 'pending';

    public const AUTH_AUTHORIZED = 'authorized';

    public const AUTH_DENIED = 'denied';

    // PASO 3.8: Estados mínimos de gestión comercial de fotografías
    public const APPROVAL_NO_PHOTOS = 'no_photos';

    public const APPROVAL_CANDIDATES_FOUND = 'candidates_found';

    public const APPROVAL_PENDING_REVIEW = 'pending_review';

    public const APPROVAL_IDENTITY_UNCONFIRMED = 'identity_unconfirmed';

    public const APPROVAL_RIGHTS_PENDING = 'rights_pending';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_PENDING_UPLOAD = 'pending_upload';

    public const APPROVAL_UPLOADED = 'uploaded';

    public const APPROVAL_ERROR = 'error';

    public const APPROVAL_REJECTED = 'rejected';

    // Compatibilidad con review_status de Fase 2
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED_REFERENCE = 'approved_reference';

    public const STATUS_REJECTED = 'rejected';

    public const SHOT_PRODUCT = 'product';

    public const SHOT_LABEL = 'label';

    public const SHOT_PACKAGING = 'packaging';

    protected $fillable = [
        'automotive_part_id',
        'branch_id',
        'meli_account_id',
        'meli_account_scope',
        'source_type',
        'source_label',
        'source_url',
        'picture_id',
        'secure_url',
        'sha256',
        'width',
        'height',
        'size_bytes',
        'mime_type',
        'shot_type',
        'identity_note',
        'authorization_status',
        'rights_evidence',
        'review_status',
        'approval_status',
        'sort_order',
        'is_primary',
        'created_by',
        'reviewed_by',
        'reviewed_at',
        'uploaded_at',
        'last_error',
        'audit_log_json',
    ];

    protected function casts(): array
    {
        return [
            'meli_account_id' => 'integer',
            'meli_account_scope' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'size_bytes' => 'integer',
            'sort_order' => 'integer',
            'is_primary' => 'boolean',
            'created_by' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'uploaded_at' => 'datetime',
            'audit_log_json' => 'array',
        ];
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(AutomotivePart::class, 'automotive_part_id');
    }

    public function appendAudit(string $action, int $userId, array $meta = []): void
    {
        $log = is_array($this->audit_log_json) ? $this->audit_log_json : [];
        $log[] = [
            'action' => $action,
            'user_id' => $userId,
            'at' => now()->toIso8601String(),
            'meta' => $meta,
        ];
        $this->audit_log_json = array_slice($log, -50);
    }
}
