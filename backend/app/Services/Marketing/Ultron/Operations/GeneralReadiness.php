<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\Incident;
use App\Models\MarketingAgentSetting;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Observability\ChannelLog;
use App\Models\Voice\VoiceBrakeEntry;
use App\Services\Telephony\VoiceBrake;
use App\Services\UltronOperations\StudioReadingsBridge;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * LA LISTA PREVIA del modo General (contrato §6.6 y F.2 del plan), calculada en el momento, con su huella. Se exige
 * en verde al pedir la activación Y al aprobarla, y para reanudar el General tras una pausa.
 *
 * Todo es LECTURA: el Studio, por el puente de solo lectura ({@see StudioReadingsBridge}), y el catálogo
 * ({@see UltronCommercialCatalog::capture()}) no se modifican. Lo que no se puede leer queda `unknown`, nunca `ok`: `ready` exige TODO en `ok`.
 */
class GeneralReadiness
{
    public const STATUS_OK = 'ok';

    public const STATUS_FAIL = 'fail';

    public const STATUS_UNKNOWN = 'unknown';

    /** Las claves, en su orden (contrato §6.6). */
    public const KEYS = [
        'brake_released', 'no_orphans', 'published_version', 'catalog_benefits', 'budgets_configured',
        'descent_thresholds_configured', 'security_declarations', 'forbidden_phrases_evaluated',
        'no_serious_incidents', 'human_rules_active', 'operations_code',
    ];

    /** Última pasada del vigía y de la guarda (caché; lo escriben las propias órdenes). */
    public const WATCHDOG_LAST_RUN_KEY = 'ultron:operations:watchdog_last_run_at';

    public const GUARD_LAST_RUN_KEY = 'ultron:operations:guard_last_run_at';

    /** Una pasada más vieja que esto no cuenta como «en marcha» (programadas cada 5 minutos). */
    public const SCHEDULER_FRESH_MINUTES = 15;

    /**
     * Motivos del freno de voz cuyo incidente no bloquea el General de texto mientras su propio freno siga echado: solo
     * el coste, que no puede afectar al canal de texto (02-12-2026, revisión de seguridad del ítem de incidentes).
     */
    public const VOICE_BRAKE_REASONS_APART = ['cost_cap'];

    public function __construct(
        private readonly UltronAbortLatch $latch,
        private readonly SilentTurns $silentTurns,
        private readonly StudioReadingsBridge $studio,
        private readonly UltronCommercialCatalog $catalog,
    ) {}

    /**
     * @return array{ready:bool, hash:string, items:list<array{key:string,status:string,label:string,detail:string}>}
     */
    public function evaluate(): array
    {
        $ajustes = null;
        try {
            $ajustes = CanarySlots::settings();
        } catch (Throwable) {
            $ajustes = null;
        }

        $items = [
            $this->item('brake_released', 'El freno de ULTRON está suelto', fn () => $this->latch->engaged()
                ? [self::STATUS_FAIL, 'El freno está echado.']
                : [self::STATUS_OK, 'El freno está suelto.']),
            $this->item('no_orphans', 'El vigía no ve turnos mudos en su ventana', function () {
                $n = $this->silentTurns->inWatchdogWindow()->count();

                return $n === 0 ? [self::STATUS_OK, 'Ningún turno sin desenlace en las últimas 6 horas.'] : [self::STATUS_FAIL, "{$n} turno(s) sin desenlace en las últimas 6 horas."];
            }),
            $this->item('published_version', 'Hay una versión PUBLISHED verificada para el resto y el compilador coincide', fn () => $this->publishedVersion()),
            $this->item('catalog_benefits', 'El catálogo da beneficios en todos los planes vendibles', fn () => $this->catalogBenefits()),
            $this->item('budgets_configured', 'Presupuesto de turnos por hora y por día configurado', function () use ($ajustes) {
                if ($ajustes === null) {
                    return [self::STATUS_UNKNOWN, 'No se pudieron leer los ajustes.'];
                }
                $h = $ajustes->general_budget_turns_per_hour;
                $d = $ajustes->general_budget_turns_per_day;

                return $h !== null && $d !== null
                    ? [self::STATUS_OK, "{$h} turnos por hora y {$d} por día."]
                    : [self::STATUS_FAIL, 'Falta fijar el presupuesto por hora o por día.'];
            }),
            $this->item('descent_thresholds_configured', 'Umbrales de bajada automática configurados', function () use ($ajustes) {
                if ($ajustes === null) {
                    return [self::STATUS_UNKNOWN, 'No se pudieron leer los ajustes.'];
                }
                $u = $ajustes->general_descent_thresholds;
                if (! is_array($u)) {
                    return [self::STATUS_FAIL, 'Faltan los umbrales de bajada automática.'];
                }
                $faltan = array_values(array_diff(OperationsState::THRESHOLD_KEYS, array_keys($u)));

                return $faltan === [] ? [self::STATUS_OK, 'Los cinco umbrales están fijados.'] : [self::STATUS_FAIL, 'Faltan umbrales: '.implode(', ', $faltan).'.'];
            }),
            $this->item('security_declarations', 'Clave de OpenAI rotada e IRON GUARD revisado (declarados)', function () use ($ajustes) {
                if ($ajustes === null) {
                    return [self::STATUS_UNKNOWN, 'No se pudieron leer los ajustes.'];
                }
                $faltan = array_values(array_filter(['openai_key_rotated', 'iron_guard_reviewed'], fn (string $k) => ! $this->declared($ajustes, $k)));

                return $faltan === [] ? [self::STATUS_OK, 'Declarados los dos hechos.'] : [self::STATUS_FAIL, 'Falta declarar: '.implode(', ', $faltan).'.'];
            }),
            $this->item('forbidden_phrases_evaluated', 'Frases prohibidas evaluadas en los canarios (declarado)', function () use ($ajustes) {
                if ($ajustes === null) {
                    return [self::STATUS_UNKNOWN, 'No se pudieron leer los ajustes.'];
                }

                return $this->declared($ajustes, 'forbidden_phrases_evaluated')
                    ? [self::STATUS_OK, 'Declarado.'] : [self::STATUS_FAIL, 'Falta declarar la evaluación de las frases prohibidas.'];
            }),
            $this->item('no_serious_incidents', 'Ningún incidente grave abierto en IRON GUARD', function () {
                $graves = Incident::query()
                    ->whereIn('status', [Incident::STATUS_OPEN, Incident::STATUS_ACKNOWLEDGED])
                    ->whereIn('severity', [Incident::SEVERITY_HIGH, Incident::SEVERITY_CRITICAL]);
                $n = (clone $graves)->count();
                // 02-12-2026 (#9 de Sofía): un freno de voz echado POR COSTE es el estado seguro de un canal que el agente de
                // texto no usa. Su incidente no bloquea el General de WhatsApp mientras SU PROPIA apertura siga sin soltar, y
                // se dice aquí. Cualquier otro motivo (deriva del número, que es el de WhatsApp; guardas; sellos; llamadas
                // desconocidas) sigue bloqueando aunque el freno esté echado, y al soltarse vuelve a contar.
                $voz = 0;
                $deVoz = (clone $graves)->where('source', VoiceBrake::INCIDENT_SOURCE)->where('kind', VoiceBrake::INCIDENT_KIND)->get(['id', 'evidence']);
                foreach ($deVoz as $incidente) {
                    $ev = is_array($incidente->evidence) ? $incidente->evidence : [];
                    if (in_array($ev['reason'] ?? null, self::VOICE_BRAKE_REASONS_APART, true)
                        && is_string($ev['brake_uuid'] ?? null) && self::voiceBrakeStillEngaged($ev['brake_uuid'])) {
                        $voz++;
                    }
                }
                $bloquean = $n - $voz;
                $aparte = $voz > 0 ? " Aparte, {$voz} del freno de voz, echado a propósito (Sofía parada); no afecta al agente de texto." : '';

                return $bloquean === 0
                    ? [self::STATUS_OK, 'Sin incidentes altos o críticos abiertos que afecten al agente de texto.'.$aparte]
                    : [self::STATUS_FAIL, "{$bloquean} incidente(s) alto(s) o crítico(s) abierto(s).".$aparte];
            }),
            $this->item('human_rules_active', 'Las reglas de atención humana están activas', function () use ($ajustes) {
                if ($ajustes === null) {
                    return [self::STATUS_UNKNOWN, 'No se pudieron leer los ajustes.'];
                }
                $minutos = (int) $ajustes->human_cooldown_minutes;

                return $minutos > 0
                    ? [self::STATUS_OK, "Exclusiones fijas (relevo, persona asignada, revisión) y ventana de cortesía de {$minutos} min."]
                    : [self::STATUS_FAIL, 'La ventana de cortesía tras una respuesta humana está en 0.'];
            }),
            $this->item('operations_code', 'El vigía y la guarda automática están en marcha', function () {
                $vigia = Cache::get(self::WATCHDOG_LAST_RUN_KEY);
                $guarda = Cache::get(self::GUARD_LAST_RUN_KEY);
                $fresco = fn ($v) => is_string($v) && strtotime($v) !== false && strtotime($v) >= now()->subMinutes(self::SCHEDULER_FRESH_MINUTES)->getTimestamp();
                if ($vigia === null || $guarda === null) {
                    return [self::STATUS_FAIL, 'No consta ninguna pasada reciente del vigía o de la guarda.'];
                }

                return $fresco($vigia) && $fresco($guarda)
                    ? [self::STATUS_OK, 'Última pasada del vigía y de la guarda hace menos de '.self::SCHEDULER_FRESH_MINUTES.' min.']
                    : [self::STATUS_FAIL, 'El vigía o la guarda no pasan desde hace más de '.self::SCHEDULER_FRESH_MINUTES.' min.'];
            }),
        ];

        $ready = collect($items)->every(fn (array $i) => $i['status'] === self::STATUS_OK);
        $hash = hash('sha256', (string) json_encode(array_map(fn (array $i) => [$i['key'], $i['status'], $i['detail']], $items), JSON_UNESCAPED_UNICODE));

        return ['ready' => $ready, 'hash' => $hash, 'items' => $items];
    }

    private function declared(MarketingAgentSetting $ajustes, string $clave): bool
    {
        $d = $ajustes->general_declarations;

        return is_array($d) && isset($d[$clave]['declared_at']);
    }

    /**
     * ¿Sigue echada ESA apertura del freno de voz (sin su suelta) y es por un motivo de {@see VOICE_BRAKE_REASONS_APART}?
     * `voice_brakes` es un registro: la apertura (kind=open) y su suelta (kind=release, brake_id = id de la apertura).
     */
    private static function voiceBrakeStillEngaged(string $uuid): bool
    {
        $apertura = VoiceBrakeEntry::query()->where('kind', VoiceBrakeEntry::KIND_OPEN)->where('uuid', strtolower($uuid))->first(['id', 'reason']);

        return $apertura !== null
            && in_array($apertura->reason, self::VOICE_BRAKE_REASONS_APART, true)
            && ! VoiceBrakeEntry::query()->where('kind', VoiceBrakeEntry::KIND_RELEASE)->where('brake_id', $apertura->id)->exists();
    }

    /**
     * PUBLISHED verificada para el resto, leída del Studio SIN modificarlo por el puente de solo lectura
     * ({@see StudioReadingsBridge::publishedForRest()}).
     *
     * @return array{0:string,1:string}
     */
    private function publishedVersion(): array
    {
        [$ok, $detalle] = $this->studio->publishedForRest();

        return [$ok ? self::STATUS_OK : self::STATUS_FAIL, $detalle];
    }

    /**
     * La captura c9 del catálogo (la que ve el motor): `benefits_available=true` en todos los planes vendibles. Es
     * O-U7-1: hoy falla con los planes 2 y 4.
     *
     * @return array{0:string,1:string}
     */
    private function catalogBenefits(): array
    {
        $captura = $this->catalog->capture();
        $planes = $captura['plans'] ?? [];
        if ($planes === []) {
            return [self::STATUS_FAIL, 'No hay planes vendibles en el catálogo.'];
        }
        $sin = array_values(array_map(fn (array $p) => (int) $p['id'], array_filter($planes, fn (array $p) => ($p['benefits_available'] ?? false) !== true)));

        return $sin === []
            ? [self::STATUS_OK, count($planes).' planes vendibles con beneficios legibles.']
            : [self::STATUS_FAIL, 'Planes sin beneficios legibles: '.implode(', ', $sin).'.'];
    }

    /**
     * @param  Closure(): array{0:string,1:string}  $check
     * @return array{key:string,status:string,label:string,detail:string}
     */
    private function item(string $key, string $label, Closure $check): array
    {
        try {
            [$estado, $detalle] = $check();
        } catch (Throwable $e) {
            ChannelLog::warning('ultron.operations.readiness_unavailable', ['item' => $key, 'error_class' => class_basename($e)]);
            [$estado, $detalle] = [self::STATUS_UNKNOWN, 'No se pudo comprobar ahora.'];
        }

        return ['key' => $key, 'status' => $estado, 'label' => $label, 'detail' => $detalle];
    }
}
