<?php

namespace App\Services\Marketing\Ultron\Operations;

use Illuminate\Support\Facades\Cache;

/**
 * LA GUARDA del modo General (contrato §5.1 y §5.2, `ultron:operations-guard` cada 5 minutos): baja SOLA a Canarios
 * (`general.auto_descent` más un incidente) si la última hora supera CUALQUIERA de los umbrales configurados. Sin
 * umbrales, el General no se puede activar (lista previa) y, si estuviera activo sin ellos, baja también: no se
 * inventan cifras.
 *
 * Caduca además las aprobaciones pendientes de más de 24 horas y deja constancia de su pasada (salud).
 */
class OperationsGuard
{
    /** Medida de la última hora ↔ umbral (contrato §6.5). */
    public const MEASURES = [
        'max_silent_turns_per_hour' => 'silent_turns',
        'max_blocked_sends_per_hour' => 'blocked_sends',
        'max_delivery_errors_per_hour' => 'delivery_errors',
        'max_generation_errors_per_hour' => 'generation_errors',
        'max_handoffs_per_hour' => 'handoffs',
    ];

    public function __construct(
        private readonly OperationsState $state,
        private readonly OperationsMetrics $metrics,
        private readonly SilentTurns $silentTurns,
    ) {}

    /**
     * @return array{general_active:bool, descended:bool, reason:?string, measures:?array<string,int>, expired:int}
     */
    public function run(): array
    {
        $caducadas = $this->state->expireStale();
        Cache::put(GeneralReadiness::GUARD_LAST_RUN_KEY, now()->toIso8601String(), now()->addDay());

        $ajustes = CanarySlots::settings();
        if ($ajustes === null || ! OperationsState::generalActive($ajustes)) {
            return ['general_active' => false, 'descended' => false, 'reason' => null, 'measures' => null, 'expired' => $caducadas];
        }

        $umbrales = $ajustes->general_descent_thresholds;
        if (! is_array($umbrales) || array_diff(OperationsState::THRESHOLD_KEYS, array_keys($umbrales)) !== []) {
            $bajo = $this->state->descendToCanary('thresholds_unset', ['detail' => 'El General estaba activo sin sus umbrales de bajada.']);

            return ['general_active' => ! $bajo, 'descended' => $bajo, 'reason' => 'thresholds_unset', 'measures' => null, 'expired' => $caducadas];
        }

        $medidas = $this->measures();
        foreach (self::MEASURES as $umbral => $medida) {
            $limite = (int) $umbrales[$umbral];
            if ($medidas[$medida] > $limite) {
                $bajo = $this->state->descendToCanary('threshold_exceeded', [
                    'threshold' => $umbral,
                    'value' => $medidas[$medida],
                    'limit' => $limite,
                    'measures' => $medidas,
                ]);

                return ['general_active' => ! $bajo, 'descended' => $bajo, 'reason' => 'threshold_exceeded:'.$umbral, 'measures' => $medidas, 'expired' => $caducadas];
            }
        }

        return ['general_active' => true, 'descended' => false, 'reason' => null, 'measures' => $medidas, 'expired' => $caducadas];
    }

    /** @return array{silent_turns:int, blocked_sends:int, delivery_errors:int, generation_errors:int, handoffs:int} */
    public function measures(): array
    {
        $hora = now()->subHour();
        $mudos = $this->silentTurns
            ->orphans(now()->subMinutes(SilentTurns::DEFAULT_GRACE_MINUTES), now()->subMinutes(60 + SilentTurns::DEFAULT_GRACE_MINUTES))
            ->filter(fn (array $h) => SilentTurns::actionable($h))
            ->count();

        return [
            'silent_turns' => $mudos,
            'blocked_sends' => $this->metrics->blockedSends($hora),
            'delivery_errors' => $this->metrics->deliveryErrors($hora),
            'generation_errors' => $this->metrics->generationErrors($hora),
            'handoffs' => $this->metrics->humanHandoffs($hora),
        ];
    }
}
