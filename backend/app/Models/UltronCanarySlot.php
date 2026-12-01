<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una plaza canaria de ULTRON: pertenece temporalmente a una conversación.
 * Activa = `released_at IS NULL`. Suspendida = activa con `suspended_at`.
 * Las filas nunca se borran: son el historial.
 */
class UltronCanarySlot extends Model
{
    public const MAX_SLOTS = 15;

    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_AUTO = 'auto';

    public const ORIGIN_MIGRATED = 'migrated';

    protected $fillable = [
        'uuid', 'slot_no', 'conversation_id', 'lead_id', 'origin', 'pinned',
        'assigned_by_type', 'assigned_by_admin_id', 'assigned_by_name', 'assigned_at', 'reason', 'admission',
        'suspended_at', 'suspend_reason',
        'released_at', 'released_by_type', 'released_by_admin_id', 'released_by_name', 'release_reason', 'release_note',
        'long_occupancy_warned_at', 'client_request_id', 'version',
    ];

    protected function casts(): array
    {
        return [
            'slot_no' => 'integer',
            'pinned' => 'boolean',
            'assigned_at' => 'datetime',
            'admission' => 'array',
            'suspended_at' => 'datetime',
            'released_at' => 'datetime',
            'long_occupancy_warned_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(MarketingConversation::class, 'conversation_id');
    }

    /** @param Builder<UltronCanarySlot> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }

    public function isActive(): bool
    {
        return $this->released_at === null;
    }

    public function isSuspended(): bool
    {
        return $this->released_at === null && $this->suspended_at !== null;
    }
}
