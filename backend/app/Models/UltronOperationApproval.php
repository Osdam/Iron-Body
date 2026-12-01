<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Petición a cuatro ojos del Centro de Operaciones: soltar el freno de ULTRON o
 * activar el modo General. Quien pide nunca puede decidir.
 */
class UltronOperationApproval extends Model
{
    public const KIND_BRAKE_RELEASE = 'brake_release';

    public const KIND_MODE_GENERAL = 'mode_general';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'uuid', 'kind', 'status', 'requested_by_admin_id', 'requested_by_name', 'requested_at', 'reason',
        'evidence', 'evidence_hash', 'decided_by_admin_id', 'decided_by_name', 'decided_at', 'decision_note',
        'expires_at', 'client_request_id',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'evidence' => 'array',
            'decided_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
