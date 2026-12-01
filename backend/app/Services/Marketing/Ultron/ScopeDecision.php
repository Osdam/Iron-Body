<?php

namespace App\Services\Marketing\Ultron;

/**
 * La respuesta de {@see UltronScope}: si ULTRON puede atender (o enviar en) una
 * conversación, por qué, en qué modo y con qué parte de la publicación del Studio.
 *
 * `reason` es un código estable. Los de denegación conservan los que ya existían
 * (`ultron_disabled`, `ultron_aborted`, `agent_paused`, `not_canary_conversation`)
 * para que los llamantes no cambien sus respuestas.
 */
final class ScopeDecision
{
    public const MODE_CEILING_OFF = 'ceiling_off';

    public const MODE_BRAKE = 'brake';

    public const MODE_OFF = 'off';

    public const MODE_CANARY = 'canary';

    public const MODE_GENERAL = 'general';

    public const MODE_UNAVAILABLE = 'unavailable';

    public const PART_CANARY = 'canary';

    public const PART_REST = 'rest';

    private function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly string $mode,
        public readonly ?int $slotId = null,
        public readonly ?string $part = null,
    ) {}

    public static function deny(string $reason, string $mode): self
    {
        return new self(false, $reason, $mode);
    }

    public static function allow(string $reason, string $mode, ?int $slotId, string $part): self
    {
        return new self(true, $reason, $mode, $slotId, $part);
    }

    /** @return array{allowed:bool, reason:string, mode:string, slot_id:?int, part:?string} */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'reason' => $this->reason,
            'mode' => $this->mode,
            'slot_id' => $this->slotId,
            'part' => $this->part,
        ];
    }
}
