<?php

namespace App\Console\Commands\Marketing;

use App\Services\Marketing\Ultron\Operations\OperationsGuard;
use Illuminate\Console\Command;

/**
 * LA GUARDA DEL MODO GENERAL (Centro de Operaciones, contrato §5.1 y §5.2). Cada 5 minutos: si el General está activo
 * y la última hora supera CUALQUIER umbral configurado, baja sola a Canarios (`general.auto_descent` más un incidente).
 * Caduca además las aprobaciones de más de 24 horas. Solo baja el alcance: nunca enciende nada.
 */
class UltronOperationsGuardCommand extends Command
{
    protected $signature = 'ultron:operations-guard {--json : salida en JSON}';

    protected $description = 'Baja ULTRON del modo General a Canarios si se supera un umbral, y caduca las aprobaciones vencidas.';

    public function handle(OperationsGuard $guard): int
    {
        $r = $guard->run();

        if ($this->option('json')) {
            $this->line((string) json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } elseif ($r['descended']) {
            $this->error('ULTRON BAJÓ A CANARIOS: '.$r['reason'].'.');
        } else {
            $this->info($r['general_active'] ? 'Modo General dentro de los umbrales.' : 'El modo General no está activo: nada que vigilar.');
        }
        if ($r['expired'] > 0) {
            $this->warn($r['expired'].' aprobación(es) caducada(s).');
        }

        return $r['descended'] ? self::FAILURE : self::SUCCESS;
    }
}
