<?php

namespace App\Console\Commands\Marketing;

use App\Models\Incident;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\UltronAbort;
use App\Models\UltronCanarySlot;
use App\Services\IronGuard\IncidentRecorder;
use App\Services\Marketing\Ultron\Operations\CanarySlots;
use App\Services\Marketing\Ultron\Operations\GeneralReadiness;
use App\Services\Marketing\Ultron\Operations\SilentTurns;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\Ultron\UltronSource;
use App\Services\Observability\ChannelLog;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * EL VIGÍA DE LOS TURNOS. Busca a quien preguntó y no recibió nada.
 *
 * Todo lo demás del sistema comprueba que lo que SALE es correcto. Esto
 * comprueba lo contrario: que haya salido algo. Es la única pieza que puede
 * encontrar un silencio, porque un silencio no deja fila que revisar —de eso
 * se trata— y sólo se ve cruzando dos tablas que nadie cruzaba:
 *
 *   `marketing_automation_events`  → Laravel consideró atendible ese entrante.
 *   `marketing_ai_actions`         → hubo un desenlace para ese entrante.
 *
 * Un evento sin acción es un turno HUÉRFANO. Con una excepción legítima que hay
 * que descontar o el vigía miente: si después de ese mensaje la conversación sí
 * recibió una respuesta —porque el turno lo ganó un mensaje posterior de la
 * misma persona—, esa persona no se quedó sin contestación. El invariante que
 * importa no es «una respuesta por mensaje», es «nadie se queda sin respuesta».
 *
 * Qué hace cuando encuentra uno (Centro de Operaciones, contrato §5.3):
 *   1. Abre UN incidente en IRON GUARD por clase (no uno por mensaje).
 *   2. Vigila las conversaciones que ULTRON atiende (`UltronScope::membership`
 *      distinta de null, o con plaza aunque esté suspendida). Un turno mudo en
 *      una conversación con plaza SUSPENDE ESA PLAZA (`silent_turn`): para esa
 *      conversación, no todo ULTRON.
 *   3. ACCIONA EL FRENO global con DOS fallos independientes en 30 minutos:
 *      dos entrantes DISTINTOS (dos turnos), nunca dos pasadas ni dos
 *      reintentos del mismo turno, que son el mismo mensaje.
 *
 * Idempotente y de solo lectura sobre los mensajes: no los toca, no reenvía
 * nada y no reabre turnos. Correrlo diez veces con el mismo silencio deja un
 * incidente con diez ocurrencias, una plaza suspendida y, como mucho, un freno.
 */
class UltronTurnWatchdog extends Command
{
    protected $signature = 'ultron:turn-watchdog
        {--minutes=10 : gracia, en minutos: un turno más nuevo que esto todavía puede estar en vuelo}
        {--window=360 : hasta dónde mira hacia atrás, en minutos: un silencio de anteayer ya no es accionable}
        {--since= : mira solo eventos posteriores a esta fecha/hora ISO}
        {--limit=200 : tope de huérfanos a examinar en una pasada}
        {--no-abort : encuentra y reporta, pero no acciona el freno}
        {--json : salida en JSON}';

    protected $description = 'Encuentra entrantes atendibles que se quedaron sin desenlace: suspende la plaza del turno mudo y, con dos fallos independientes en 30 minutos, para ULTRON.';

    /** Dos fallos INDEPENDIENTES (entrantes distintos) dentro de esta ventana echan el freno global. */
    public const BRAKE_FAILURES = 2;

    public const BRAKE_WINDOW_MINUTES = 30;

    public function handle(IncidentRecorder $incidents, UltronAbortLatch $latch, SilentTurns $silentTurns, UltronScope $scope, CanarySlots $slots): int
    {
        // La salud del Centro de Operaciones: cuándo pasó el vigía por última vez.
        Cache::put(GeneralReadiness::WATCHDOG_LAST_RUN_KEY, now()->toIso8601String(), now()->addDay());

        $gracia = max(1, (int) $this->option('minutes'));
        $corte = now()->subMinutes($gracia);

        /*
         * El otro extremo de la ventana, y la razón por la que existe: sin él,
         * la primera corrida en producción desenterraría los silencios de la
         * ronda anterior del canario —que ya se investigaron a mano— y pararía
         * el canario nada más encenderlo. Un vigía tiene que mirar lo que está
         * pasando, no lo que ya pasó y alguien ya miró.
         */
        $ventana = now()->subMinutes(max($gracia + 1, (int) $this->option('window')));

        $huerfanos = $silentTurns->orphans($corte, $ventana, $this->option('since'), max(1, (int) $this->option('limit')), $gracia);

        /*
         * Las rendiciones se miran en una ventana CORTA, no en la de seis
         * horas. Con la larga, la misma rendición se volvía a contar en cada
         * pasada —setenta y dos ocurrencias en seis horas por un solo turno— y
         * un incidente que se infla solo deja de medir nada. Con el doble de la
         * gracia, cada una se cuenta dos o tres veces y el número sigue
         * pareciéndose a la realidad.
         */
        $rendiciones = $this->rendiciones(now()->subMinutes(max(20, $gracia * 2)));

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'checked_before' => $corte->toIso8601String(),
                'orphans' => $huerfanos->values()->all(),
                'recoveries' => $rendiciones->values()->all(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->imprime($huerfanos, $gracia);
        }

        /*
         * Las RENDICIONES no son silencios: la persona recibió el texto curado
         * de Laravel. Pero son la señal de que el borrador del modelo se está
         * cayendo contra un guard, y esa señal no la manda nadie más: el
         * workflow responde 200 y el turno queda bien. Sin esto, un fallo
         * sistemático del Composer se vería solo leyendo los chats a mano.
         */
        if ($rendiciones->isNotEmpty()) {
            $incidenteRendicion = $incidents->record([
                'source' => 'ultron',
                'kind' => 'ultron.turn.recovered',
                'title' => 'ULTRON tuvo que rendirse al texto curado (RECOVERED_ULTRON_TURN)',
                'severity' => Incident::SEVERITY_MEDIUM,
                'evidence' => [
                    'recoveries' => $rendiciones->count(),
                    'reasons' => $rendiciones->pluck('reason')->countBy()->all(),
                    'action_ids' => $rendiciones->pluck('action_id')->take(20)->values()->all(),
                ],
                'correlation_ids' => $rendiciones->take(10)->map(fn (array $r) => 'message:'.$r['message_id'])->all(),
                'affected_conversations' => $rendiciones->pluck('conversation_id')->unique()->count(),
                'affected_messages' => $rendiciones->count(),
            ]);

            $this->warn($rendiciones->count().' rendicion(es): el borrador del modelo no pudo salir y contestó Laravel. Incidente '.$incidenteRendicion->id.'.');
            foreach ($rendiciones->pluck('reason')->countBy() as $motivo => $veces) {
                $this->line('   '.$motivo.' x'.$veces);
            }
        }

        // Una rendición no tumba el vigía: la persona SÍ recibió respuesta.
        if ($huerfanos->isEmpty()) {
            return self::SUCCESS;
        }

        $incidente = $incidents->record([
            'source' => 'ultron',
            // La CLASE, no la ocurrencia: cien silencios son un incidente con
            // cien ocurrencias, que es lo que hace legible el panel.
            'kind' => 'ultron.turn.orphaned',
            'title' => 'ULTRON dejó turnos sin desenlace (ORPHANED_ULTRON_TURN)',
            'severity' => Incident::SEVERITY_HIGH,
            'evidence' => [
                'grace_minutes' => $gracia,
                'orphans' => $huerfanos->count(),
                'pending' => $huerfanos->where('event_status', MarketingAutomationEvent::STATUS_PENDING)->count(),
                // Ids, nunca el texto de la conversación.
                'message_ids' => $huerfanos->pluck('message_id')->take(20)->values()->all(),
                'conversation_ids' => $huerfanos->pluck('conversation_id')->unique()->values()->all(),
                'oldest_at' => $huerfanos->min('event_at'),
            ],
            'correlation_ids' => $huerfanos->take(10)->map(fn (array $h) => 'message:'.$h['message_id'])->all(),
            'affected_conversations' => $huerfanos->pluck('conversation_id')->unique()->count(),
            'affected_messages' => $huerfanos->count(),
        ]);

        $this->warn('Incidente '.$incidente->id.' ('.$incidente->occurrences.' ocurrencias, severidad '.$incidente->severity.').');

        ChannelLog::warning('ultron.turn.orphaned', [
            'orphans' => $huerfanos->count(),
            'incident_id' => $incidente->id,
        ]);

        // ── La plaza y el freno ───────────────────────────────────────────────
        /*
         * QUÉ CUENTA, Y QUÉ NO.
         *
         * Un evento `pending` pasado de gracia no es un turno mudo: es un
         * evento que todavía no ha salido de la cola. Ocurre en cada despliegue
         * —se reinician los doce workers— y parar por eso convierte un retraso
         * en un silencio de verdad. Cuentan sólo los que SÍ llegaron a n8n
         * (`sent`) o los que murieron intentándolo (`failed`), y sólo en las
         * conversaciones que ULTRON atiende.
         */
        $miembros = [];
        $frenables = $huerfanos->filter(function (array $h) use ($scope, &$miembros): bool {
            if (! SilentTurns::actionable($h)) {
                return false;
            }
            $id = (int) $h['conversation_id'];
            $miembros[$id] ??= $this->atendida($scope, $id);

            return $miembros[$id];
        })->values();

        if ($frenables->isEmpty()) {
            if ($huerfanos->isNotEmpty() && $huerfanos->every(fn (array $h) => ! SilentTurns::actionable($h))) {
                $this->warn('Ningún huérfano frenable: los que hay siguen en la cola (pending). Mira el estado de los workers antes de suponer un mudo.');
            }

            return self::FAILURE;
        }

        if ($this->option('no-abort')) {
            $this->warn($frenables->count().' turno(s) mudo(s) en conversaciones atendidas; --no-abort: ni se suspende ninguna plaza ni se acciona el freno.');

            return self::FAILURE;
        }

        // 1. Cada turno mudo suspende la plaza de SU conversación (si la tiene).
        foreach ($frenables->groupBy('conversation_id') as $conversacion => $deEsa) {
            $plaza = $slots->suspendForSilentTurn((int) $conversacion, [
                'incident_id' => (int) $incidente->id,
                'message_ids' => $deEsa->pluck('message_id')->map(fn ($id) => (string) $id)->take(20)->values()->all(),
            ]);
            if ($plaza !== null) {
                $this->error('PLAZA '.$plaza->slot_no.' SUSPENDIDA (conversación #'.$conversacion.'): un turno se quedó mudo.');
            }
        }

        // 2. Dos fallos independientes en 30 minutos echan el freno global.
        $independientes = $this->fallosIndependientes($frenables);
        if ($independientes === null) {
            $this->warn('Un fallo aislado: su plaza queda suspendida y ULTRON sigue en marcha para los demás.');

            return self::FAILURE;
        }

        try {
            $abort = $latch->engage(
                UltronAbort::REASON_ORPHANED_TURN,
                'ultron:turn-watchdog',
                [
                    'incident_id' => (int) $incidente->id,
                    'conversation_ids' => $independientes->pluck('conversation_id')->unique()->values()->all(),
                    'message_ids' => $independientes->pluck('message_id')->take(20)->values()->all(),
                    'rule' => self::BRAKE_FAILURES.' fallos independientes en '.self::BRAKE_WINDOW_MINUTES.' min',
                ],
            );

            $this->error('ULTRON PARADO. Freno '.$abort->id.' accionado: '.self::BRAKE_FAILURES.' turnos mudos independientes en '.self::BRAKE_WINDOW_MINUTES.' minutos.');
            $this->line('  Se suelta a cuatro ojos desde ULTRON Studio → Operación, o a mano:  php artisan ultron:abort --release --by="<nombre>"');
        } catch (Throwable $e) {
            /*
             * Si el freno no se puede accionar —la tabla no existe todavía
             * porque el código salió antes que la migración—, el vigía NO
             * puede caerse: el incidente ya está abierto y eso es lo que
             * hace que alguien mire. Reventar aquí cambiaría «ULTRON PARADO»
             * por un error del scheduler que nadie lee.
             */
            ChannelLog::error('ultron.abort.engage_failed', [
                'error_class' => class_basename($e),
                'incident_id' => (int) $incidente->id,
            ]);

            $this->error('NO SE PUDO ACCIONAR EL FRENO ('.class_basename($e).'). ULTRON SIGUE EN MARCHA con turnos mudos.');
            $this->line('  Párralo a mano:  php artisan ultron:abort --engage --by="<nombre>"');
        }

        return self::FAILURE;
    }

    /**
     * Turnos que terminaron en el texto curado porque el CRM rechazó el del
     * modelo. Se reconocen por `metadata.recovery`, que sólo escribe la
     * rendición.
     *
     * @return Collection<int,array{action_id:int,conversation_id:int,message_id:int,reason:string}>
     */
    private function rendiciones(\DateTimeInterface $ventana): Collection
    {
        return MarketingAiAction::query()
            ->where('source_type', UltronSource::INBOUND_MESSAGE)
            ->whereNotNull('metadata->recovery')
            ->where('created_at', '>=', $ventana)
            ->when($this->option('since'), fn ($q, $desde) => $q->where('created_at', '>=', $desde))
            ->orderByDesc('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'conversation_id', 'source_event_id', 'metadata'])
            ->map(fn (MarketingAiAction $a) => [
                'action_id' => (int) $a->id,
                'conversation_id' => (int) $a->conversation_id,
                'message_id' => (int) $a->source_event_id,
                'reason' => (string) data_get($a->metadata, 'recovery.reason', 'unknown'),
            ])
            ->values();
    }

    /**
     * ¿ULTRON atiende esta conversación? Pertenencia del alcance (canaria con
     * plaza o el resto en modo General) o una plaza viva aunque esté
     * suspendida: una plaza que el propio vigía suspendió sigue contando para
     * la regla de los dos fallos mientras nadie la libere.
     */
    private function atendida(UltronScope $scope, int $conversationId): bool
    {
        try {
            return $scope->membership($conversationId) !== null
                || UltronCanarySlot::query()->active()->where('conversation_id', $conversationId)->exists();
        } catch (Throwable) {
            // Sin poder leer el alcance, se vigila: ante la duda cuenta (el lado seguro es frenar).
            return true;
        }
    }

    /**
     * Dos fallos INDEPENDIENTES dentro de 30 minutos: entrantes distintos (un
     * reintento del mismo turno es el mismo mensaje y no suma) cuyos eventos
     * nacieron a menos de 30 minutos uno de otro. Devuelve esos fallos o null.
     *
     * @param  Collection<int,array<string,mixed>>  $frenables
     * @return Collection<int,array<string,mixed>>|null
     */
    private function fallosIndependientes(Collection $frenables): ?Collection
    {
        $porMensaje = $frenables->unique('message_id')
            ->sortBy(fn (array $h) => (string) $h['event_at'])
            ->values();
        $n = $porMensaje->count();
        for ($i = 0; $i + self::BRAKE_FAILURES - 1 < $n; $i++) {
            $primero = strtotime((string) $porMensaje[$i]['event_at']);
            $ultimo = strtotime((string) $porMensaje[$i + self::BRAKE_FAILURES - 1]['event_at']);
            if ($primero !== false && $ultimo !== false && ($ultimo - $primero) <= self::BRAKE_WINDOW_MINUTES * 60) {
                return $porMensaje->slice($i, self::BRAKE_FAILURES)->values();
            }
        }

        return null;
    }

    /** @param  Collection<int,array<string,mixed>>  $huerfanos */
    private function imprime(Collection $huerfanos, int $gracia): void
    {
        $this->info('VIGÍA DE TURNOS — gracia de '.$gracia.' min');

        if ($huerfanos->isEmpty()) {
            $this->line('  Sin turnos huérfanos: todo entrante atendible terminó en algo.');

            return;
        }

        $this->error('  '.$huerfanos->count().' turno(s) sin desenlace:');
        $this->table(
            ['mensaje', 'conversación', 'evento', 'estado', 'esperando (min)'],
            $huerfanos->map(fn (array $h) => [
                $h['message_id'], $h['conversation_id'], $h['event_id'], $h['event_status'], $h['waited_minutes'],
            ])->all(),
        );
    }
}
