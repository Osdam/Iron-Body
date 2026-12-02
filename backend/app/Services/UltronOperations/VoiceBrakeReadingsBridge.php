<?php

namespace App\Services\UltronOperations;

use App\Models\Voice\VoiceBrakeEntry;
use App\Services\Telephony\VoiceBrake;
use Illuminate\Support\Str;

/**
 * EL PUENTE de SOLO LECTURA del Centro de Operaciones hacia el freno de la voz (02-12-2026, #9 de Sofía).
 *
 * La protección 5 («el motor no sabe de la voz», `TelephonyIsolationTest`) se respeta: la lista previa del General
 * (`GeneralReadiness`, en el motor) no nombra la voz; le pregunta AQUÍ, fuera de las zonas del motor y como el puente
 * del Studio ({@see StudioReadingsBridge}), cuáles de sus incidentes graves abiertos son de un freno de voz por COSTE
 * cuya PROPIA apertura sigue echada. Ese es el estado seguro de un canal que el agente de texto no usa, y es lo único
 * que la lista deja aparte (y lo dice). Cualquier otro motivo del freno —la deriva del número, que es el de WhatsApp;
 * las guardas; el sello; las llamadas desconocidas— sigue bloqueando aunque el freno esté echado.
 *
 * Solo lecturas. Una evidencia ausente o malformada no deja nada aparte (falla cerrado: el incidente cuenta).
 */
final class VoiceBrakeReadingsBridge
{
    /** Motivos del freno de voz que no pueden afectar al canal de texto: solo el coste. */
    public const REASONS_APART = ['cost_cap'];

    /**
     * De estos incidentes, los ids de los que son de un freno de voz por coste con su propia apertura sin soltar.
     *
     * @param  iterable<object{id:int|string, source:?string, kind:?string, evidence:mixed}>  $incidents
     * @return list<int>
     */
    public function apartFromText(iterable $incidents): array
    {
        $ids = [];
        foreach ($incidents as $incidente) {
            if ($incidente->source !== VoiceBrake::INCIDENT_SOURCE || $incidente->kind !== VoiceBrake::INCIDENT_KIND) {
                continue;
            }
            $ev = is_array($incidente->evidence) ? $incidente->evidence : [];
            $uuid = $ev['brake_uuid'] ?? null;
            if (! in_array($ev['reason'] ?? null, self::REASONS_APART, true) || ! is_string($uuid) || ! Str::isUuid($uuid)) {
                continue;
            }
            if ($this->openingStillEngaged(strtolower($uuid))) {
                $ids[] = (int) $incidente->id;
            }
        }

        return $ids;
    }

    /** ¿Esa apertura existe, es por un motivo de {@see REASONS_APART} y no tiene suelta? (`voice_brakes` es un registro). */
    private function openingStillEngaged(string $uuid): bool
    {
        $apertura = VoiceBrakeEntry::query()->where('kind', VoiceBrakeEntry::KIND_OPEN)->where('uuid', $uuid)->first(['id', 'reason']);

        return $apertura !== null
            && in_array($apertura->reason, self::REASONS_APART, true)
            && ! VoiceBrakeEntry::query()->where('kind', VoiceBrakeEntry::KIND_RELEASE)->where('brake_id', $apertura->id)->exists();
    }
}
