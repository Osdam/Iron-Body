<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Historial del Centro de Operaciones (solo inserciones). Sin teléfonos ni
 * textos de mensajes: solo identificadores, motivos y datos de decisión.
 */
class UltronOperationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'event', 'mode', 'slot_id', 'conversation_id', 'actor_type', 'actor_admin_id', 'actor_name',
        'reason', 'data', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function record(
        string $event,
        ?string $mode = null,
        ?int $slotId = null,
        ?int $conversationId = null,
        string $actorType = 'system',
        ?int $actorAdminId = null,
        ?string $actorName = null,
        ?string $reason = null,
        array $data = [],
    ): self {
        return self::query()->create([
            'uuid' => (string) Str::uuid(),
            'event' => $event,
            'mode' => $mode,
            'slot_id' => $slotId,
            'conversation_id' => $conversationId,
            'actor_type' => $actorType,
            'actor_admin_id' => $actorAdminId,
            'actor_name' => $actorName,
            'reason' => $reason,
            'data' => $data === [] ? null : $data,
            'created_at' => now(),
        ]);
    }
}
