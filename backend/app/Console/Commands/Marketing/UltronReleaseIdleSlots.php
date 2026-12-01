<?php

namespace App\Console\Commands\Marketing;

use App\Models\UltronCanarySlot;
use App\Services\Marketing\Ultron\Operations\CanarySlots;
use Illuminate\Console\Command;

/**
 * LIBERA LAS PLAZAS CANARIAS INACTIVAS (Centro de Operaciones, contrato §5.2). Cada 5 minutos.
 *
 *  - Inactividad desde `max(conversación.last_inbound_at, plaza.assigned_at)`: los salientes NO cuentan (que ULTRON
 *    hable no mantiene viva una plaza; que la persona escriba, sí).
 *  - Nunca libera una plaza fijada, ni una con un turno EN VUELO (eventos `pending`/`processing`/`sent` sin desenlace
 *    en los últimos 30 minutos, o salientes de la IA en cola o enviándose).
 *  - Libera bajo el cerrojo de la conversación (el de la ingesta y el commit), con el motivo `idle_timeout`. Liberar
 *    solo cierra la fila de la plaza: la memoria, los mensajes y las acciones quedan intactos.
 *  - Ocupación prolongada: marca `long_occupancy_warned_at` UNA vez, con su evento (también en las fijadas).
 */
class UltronReleaseIdleSlots extends Command
{
    protected $signature = 'ultron:release-idle-slots {--json : salida en JSON}';

    protected $description = 'Libera las plazas canarias inactivas (nunca las fijadas ni con un turno en vuelo) y avisa de las ocupaciones prolongadas.';

    public function handle(CanarySlots $slots): int
    {
        $ajustes = CanarySlots::settings();
        if ($ajustes === null) {
            $this->error('No se pudo leer el estado de operación: no se libera nada.');

            return self::FAILURE;
        }
        $inactividad = max(1, (int) $ajustes->canary_idle_minutes);
        $prolongada = max(1, (int) $ajustes->canary_long_occupancy_minutes);

        $liberadas = [];
        $avisadas = [];
        $activas = UltronCanarySlot::query()->active()->with('conversation:id,last_inbound_at')->orderBy('slot_no')->get();
        foreach ($activas as $plaza) {
            if (! $plaza->pinned) {
                $desde = CanarySlots::idleSince($plaza, $plaza->conversation);
                if ($desde->lessThanOrEqualTo(now()->subMinutes($inactividad)) && $slots->releaseIfIdle((int) $plaza->id, $inactividad)) {
                    $liberadas[] = (int) $plaza->slot_no;

                    continue;
                }
            }
            if ($plaza->long_occupancy_warned_at === null && $plaza->assigned_at !== null
                && $plaza->assigned_at->lessThanOrEqualTo(now()->subMinutes($prolongada))
                && $slots->warnLongOccupancy((int) $plaza->id)) {
                $avisadas[] = (int) $plaza->slot_no;
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['released' => $liberadas, 'long_occupancy_warned' => $avisadas], JSON_PRETTY_PRINT));
        } else {
            $this->info('Plazas liberadas por inactividad: '.($liberadas === [] ? 'ninguna' : implode(', ', $liberadas)).'.');
            if ($avisadas !== []) {
                $this->warn('Ocupación prolongada: plazas '.implode(', ', $avisadas).'.');
            }
        }

        return self::SUCCESS;
    }
}
