<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\Admin;
use App\Models\Incident;
use App\Models\MarketingAgentSetting;
use App\Models\UltronAbort;
use App\Models\UltronOperationApproval;
use App\Models\UltronOperationEvent;
use App\Services\IronGuard\IncidentRecorder;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Observability\ChannelLog;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * EL ESTADO GLOBAL de ULTRON desde el Centro de Operaciones (contrato §5.1 y modelo C.1 de la arquitectura).
 *
 *  - Modos: `off` es la pausa de Mercadeo ({@see MarketingAgentSwitch::set()}, con su auditoría); `canary` quita la
 *    pausa y deja `scope=canary` y `general_activated_at=null`. Bajar el alcance nunca se bloquea.
 *  - El General solo con una aprobación `mode_general` (cuatro ojos, lista previa en verde al pedir Y al aprobar).
 *    Aprobar no quita una pausa. Reanudarlo tras una pausa exige `ultron.mode_general` y la lista en verde
 *    (`mode=general`, solo para reanudar). Con el General activo, sus límites solo se aprietan.
 *  - Ajustes con versión optimista (`operations_version`): 409 si no coincide.
 *  - El freno: echarlo es inmediato; soltarlo es una aprobación `brake_release` (pide una persona, decide OTRA, con
 *    nota) y se niega (409) si el vigía ve huérfanos en su ventana. Las aprobaciones caducan a las 24 horas.
 *
 * Toda escritura: fila bloqueada, versión creciente, evento de operaciones y auditoría humana en la MISMA transacción.
 */
class OperationsState
{
    public const MODE_OFF = 'off';

    public const MODE_CANARY = 'canary';

    public const MODE_GENERAL = 'general';

    public const CONFIRMATION_GENERAL = 'ACTIVAR MODO GENERAL';

    public const APPROVAL_TTL_HOURS = 24;

    /** Los ajustes que se pueden cambiar por `PUT settings` (contrato §6.5). */
    public const SETTINGS = [
        'canary_capacity', 'canary_auto_assign', 'canary_auto_max_per_hour', 'canary_auto_recent_hours',
        'canary_idle_minutes', 'canary_long_occupancy_minutes', 'human_cooldown_minutes', 'general_recency_minutes',
        'general_budget_turns_per_hour', 'general_budget_turns_per_day', 'general_descent_thresholds',
    ];

    /** Las claves exactas de los umbrales de bajada automática (contrato §6.5). */
    public const THRESHOLD_KEYS = [
        'max_silent_turns_per_hour', 'max_blocked_sends_per_hour', 'max_delivery_errors_per_hour',
        'max_generation_errors_per_hour', 'max_handoffs_per_hour',
    ];

    public const DECLARATION_KEYS = ['openai_key_rotated', 'iron_guard_reviewed', 'forbidden_phrases_evaluated'];

    public function __construct(
        private readonly MarketingAgentSwitch $agentSwitch,
        private readonly UltronAbortLatch $latch,
        private readonly GeneralReadiness $readiness,
        private readonly SilentTurns $silentTurns,
    ) {}

    /** El modo de la fila para el historial: off · canary · general (null si no se puede leer). */
    public static function modeLabel(?MarketingAgentSetting $ajustes): ?string
    {
        if ($ajustes === null) {
            return null;
        }
        if ($ajustes->paused) {
            return self::MODE_OFF;
        }

        return self::generalActive($ajustes) ? self::MODE_GENERAL : self::MODE_CANARY;
    }

    public static function generalActive(MarketingAgentSetting $ajustes): bool
    {
        return $ajustes->scope === MarketingAgentSetting::SCOPE_GENERAL && $ajustes->general_activated_at !== null;
    }

    // ── Modos ───────────────────────────────────────────────────────────────

    /**
     * @return array{changed:bool}
     *
     * @throws OperationsException 403, 409
     */
    public function changeMode(OperationsActor $actor, string $mode, string $reason, string $clientRequestId): array
    {
        $clientRequestId = strtolower($clientRequestId);
        match ($mode) {
            self::MODE_OFF => $actor->can('ultron.operations_manage') || $actor->can('marketing.agent.manage')
                ? null : throw OperationsException::forbidden('ultron.operations_manage'),
            self::MODE_CANARY => $actor->require('ultron.operations_manage'),
            self::MODE_GENERAL => $actor->require('ultron.mode_general'),
            default => throw OperationsException::validation(['mode' => ['El modo no es válido.']]),
        };
        $authorization = app(CanaryAuthorization::class);
        if ($mode === self::MODE_OFF) {
            $authorization->requestEmergency('marketing_agent_paused', $actor->adminId());
            app(CampaignSendAuthorization::class)->requestEmergency('marketing_agent_paused', $actor->adminId());
        }
        if ($this->replayed($actor, 'mode.changed', $clientRequestId)) {
            return $mode === self::MODE_OFF
                ? $authorization->withEmergencyFence(static fn (): array => ['changed' => false])
                : ['changed' => false];
        }

        if ($mode === self::MODE_GENERAL) {
            // Reanudar el General tras una pausa: solo si ya estaba activado (si no, hace falta la aprobación). Se
            // vuelve a comprobar con la fila bloqueada; aquí solo se adelanta el motivo correcto.
            $ajustes = CanarySlots::settings();
            if ($ajustes === null || ! self::generalActive($ajustes)) {
                throw OperationsException::conflict('general_requires_approval', 'Activar el modo General exige una aprobación de otra persona con la lista previa en verde.');
            }
            $lista = $this->readiness->evaluate();
            if (! $lista['ready']) {
                throw OperationsException::conflict('general_not_ready', 'La lista previa del modo General no está en verde.', ['readiness' => $lista]);
            }
        }

        $change = fn (): array => DB::transaction(function () use ($actor, $mode, $reason, $clientRequestId): array {
            $fila = $this->lockedRow();
            $antes = self::modeLabel($fila);

            if ($mode === self::MODE_GENERAL) {
                if (! self::generalActive($fila)) {
                    throw OperationsException::conflict('general_requires_approval', 'Activar el modo General exige una aprobación de otra persona con la lista previa en verde.');
                }
                if (! $fila->paused) {
                    return ['changed' => false];
                }
                $this->agentSwitch->set(false, $actor->request, fromOperations: true);
            } elseif ($mode === self::MODE_OFF) {
                if ($fila->paused) {
                    return ['changed' => false];
                }
                $this->agentSwitch->set(true, $actor->request, fromOperations: true);
            } else {
                $cambia = $fila->paused || self::generalActive($fila) || $fila->scope !== MarketingAgentSetting::SCOPE_CANARY;
                if (! $cambia) {
                    return ['changed' => false];
                }
                if ($fila->paused) {
                    $this->agentSwitch->set(false, $actor->request, fromOperations: true);
                }
                $fila->refresh();
                $fila->forceFill(['scope' => MarketingAgentSetting::SCOPE_CANARY, 'general_activated_at' => null])->save();
            }

            $fila->refresh();
            $this->bump($fila);
            $despues = self::modeLabel($fila);
            $this->event('mode.changed', $actor, $reason, ['from' => $antes, 'to' => $despues, 'client_request_id' => $clientRequestId]);
            $actor->audit('Cambió el modo de ULTRON a «'.$despues.'»', 'ultron_operations', MarketingAgentSwitch::ROW_ID, 'mode.changed',
                [['field' => 'modo', 'from' => $antes, 'to' => $despues]], ['reason' => mb_substr($reason, 0, 500)]);

            return ['changed' => true];
        });

        return $mode === self::MODE_OFF ? $authorization->withEmergencyFence($change) : $change();
    }

    // ── Ajustes ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $fields  ya validados (rangos del §6.5)
     * @return array{changed:bool}
     *
     * @throws OperationsException 409 `version_conflict` | `general_requires_limits` | `general_limits_require_approval`
     */
    public function updateSettings(OperationsActor $actor, int $expectedVersion, string $reason, array $fields): array
    {
        return DB::transaction(function () use ($actor, $expectedVersion, $reason, $fields): array {
            if (array_key_exists('canary_capacity', $fields)) {
                // La capacidad se cambia dentro de la misma reserva que las asignaciones: no se cruzan.
                app(CanarySlots::class)->reservationLock();
            }
            $fila = $this->lockedRow();
            if ((int) $fila->operations_version !== $expectedVersion) {
                throw OperationsException::conflict('version_conflict', 'Los ajustes cambiaron mientras los editabas. Recarga para ver cómo quedaron.', [
                    'current_version' => (int) $fila->operations_version,
                ]);
            }

            $cambios = [];
            foreach (self::SETTINGS as $campo) {
                if (! array_key_exists($campo, $fields)) {
                    continue;
                }
                $nuevo = $fields[$campo];
                $actual = $fila->{$campo};
                if ($campo === 'general_descent_thresholds') {
                    $nuevo = $nuevo === null ? null : self::normalizeThresholds($nuevo);
                    $actual = $actual === null ? null : self::normalizeThresholds($actual);
                }
                if ($nuevo !== $actual) {
                    $cambios[] = ['field' => $campo, 'from' => $actual, 'to' => $nuevo];
                }
            }
            if ($cambios === []) {
                return ['changed' => false];
            }

            $nuevos = array_column($cambios, 'to', 'field');
            if (self::generalActive($fila)) {
                foreach (['general_budget_turns_per_hour', 'general_budget_turns_per_day', 'general_descent_thresholds'] as $limite) {
                    if (array_key_exists($limite, $nuevos) && $nuevos[$limite] === null) {
                        throw OperationsException::conflict('general_requires_limits', 'Con el modo General activo, el presupuesto y los umbrales no se pueden vaciar. Baja antes a Canarios.');
                    }
                }
                // El General se aprobó a cuatro ojos con ESTOS límites: aflojarlos (más presupuesto, umbrales más
                // altos, una ventana de antigüedad más larga o menos cortesía humana) sería cambiar lo aprobado sin
                // otra persona, así que no lo abre ninguna llave: se baja a Canarios y se pide el General otra vez.
                // Apretarlos es la dirección segura y basta con gestionar.
                $aflojados = self::loosenedGeneralLimits($cambios);
                if ($aflojados !== []) {
                    throw OperationsException::conflict('general_limits_require_approval',
                        'Con el modo General activo, sus límites solo se pueden apretar. Para aflojarlos, baja a Canarios y pide de nuevo el General.',
                        ['loosened' => $aflojados]);
                }
            }

            $fila->forceFill($nuevos)->save();
            $this->bump($fila);
            $this->event('settings.changed', $actor, $reason, ['changes' => $cambios]);
            $actor->audit('Cambió los ajustes de operación de ULTRON', 'ultron_operations', MarketingAgentSwitch::ROW_ID, 'settings.changed',
                array_map(fn (array $c) => ['field' => $c['field'], 'from' => self::auditValue($c['from']), 'to' => self::auditValue($c['to'])], $cambios),
                ['reason' => mb_substr($reason, 0, 500)]);

            return ['changed' => true];
        });
    }

    /**
     * Qué cambios AFLOJAN los límites del General: más presupuesto (o fijar uno que no había), algún umbral más alto
     * (o fijarlos donde no había), una ventana de antigüedad más larga o una ventana de cortesía humana más corta.
     *
     * @param  list<array{field:string, from:mixed, to:mixed}>  $cambios
     * @return list<string>
     */
    public static function loosenedGeneralLimits(array $cambios): array
    {
        $aflojados = [];
        foreach ($cambios as $c) {
            $de = $c['from'];
            $a = $c['to'];
            $afloja = match ($c['field']) {
                'general_budget_turns_per_hour', 'general_budget_turns_per_day', 'general_recency_minutes' => $a !== null && ($de === null || (int) $a > (int) $de),
                'human_cooldown_minutes' => $a !== null && $de !== null && (int) $a < (int) $de,
                'general_descent_thresholds' => is_array($a) && (! is_array($de) || collect(self::THRESHOLD_KEYS)->contains(fn (string $k) => (int) ($a[$k] ?? 0) > (int) ($de[$k] ?? 0))),
                default => false,
            };
            if ($afloja) {
                $aflojados[] = $c['field'];
            }
        }

        return $aflojados;
    }

    /**
     * La huella de los parámetros con los que se pide el General (presupuesto, umbrales, antigüedad y cortesía): la
     * aprobación vale para ESOS parámetros; si cambian antes de decidir, la petición queda obsoleta.
     */
    public static function generalParamsHash(?MarketingAgentSetting $ajustes): string
    {
        return hash('sha256', (string) json_encode([
            'hour' => $ajustes?->general_budget_turns_per_hour,
            'day' => $ajustes?->general_budget_turns_per_day,
            'thresholds' => is_array($ajustes?->general_descent_thresholds) ? self::normalizeThresholds($ajustes->general_descent_thresholds) : null,
            'recency' => $ajustes === null ? null : (int) $ajustes->general_recency_minutes,
            'cooldown' => $ajustes === null ? null : (int) $ajustes->human_cooldown_minutes,
        ]));
    }

    /** @return array<string, int> */
    public static function normalizeThresholds(mixed $umbrales): array
    {
        $out = [];
        foreach (self::THRESHOLD_KEYS as $clave) {
            $out[$clave] = (int) (is_array($umbrales) ? ($umbrales[$clave] ?? 0) : 0);
        }

        return $out;
    }

    // ── Freno ───────────────────────────────────────────────────────────────

    /** @return array{changed:bool} */
    public function engageBrake(OperationsActor $actor, string $reason, string $clientRequestId): array
    {
        $actor->require('ultron.brake_engage');
        $clientRequestId = strtolower($clientRequestId);
        $authorization = app(CanaryAuthorization::class);
        $authorization->requestEmergency('ultron_abort_latch', $actor->adminId());
        app(CampaignSendAuthorization::class)->requestEmergency('ultron_abort_latch', $actor->adminId());

        return $authorization->withEmergencyFence(function () use ($actor, $reason, $clientRequestId): array {
            if ($this->replayed($actor, 'brake.engaged', $clientRequestId)) {
                return ['changed' => false];
            }

            return DB::transaction(function () use ($actor, $reason, $clientRequestId): array {
                $fila = $this->lockedRow();
                if ($this->latch->engaged()) {
                    return ['changed' => false];
                }
                $parada = $this->latch->engage(UltronAbort::REASON_MANUAL, $actor->name, [
                    'note' => mb_substr($reason, 0, 500),
                    'admin_id' => $actor->adminId(),
                    'source' => 'operations',
                ]);
                $this->bump($fila);
                $this->event('brake.engaged', $actor, $reason, ['abort_id' => (int) $parada->id, 'client_request_id' => $clientRequestId]);
                $actor->audit('Echó el freno de ULTRON', 'ultron_operations', MarketingAgentSwitch::ROW_ID, 'brake.engaged',
                    [['field' => 'freno', 'from' => 'suelto', 'to' => 'echado']], ['reason' => mb_substr($reason, 0, 500), 'abort_id' => (int) $parada->id]);

                return ['changed' => true];
            });
        });
    }

    // ── Aprobaciones a cuatro ojos ──────────────────────────────────────────

    /**
     * Pedir: soltar el freno (`brake_release`) o activar el General (`mode_general`).
     *
     * @return array{approval:UltronOperationApproval, replayed:bool}
     */
    public function requestApproval(OperationsActor $actor, string $kind, string $reason, ?string $confirmation, string $clientRequestId): array
    {
        $this->requireKindPermission($actor, $kind);
        $clientRequestId = strtolower($clientRequestId);
        $this->expireStale();

        $previa = UltronOperationApproval::query()->where('client_request_id', $clientRequestId)->first();
        if ($previa !== null) {
            if ($previa->kind !== $kind || (int) $previa->requested_by_admin_id !== $actor->adminId()) {
                throw OperationsException::conflict('client_request_reused', 'Ese identificador de petición ya se usó para otra operación. Vuelve a intentarlo desde el CRM.');
            }

            return ['approval' => $previa, 'replayed' => true];
        }

        $evidencia = null;
        $huella = null;
        if ($kind === UltronOperationApproval::KIND_MODE_GENERAL) {
            if ($confirmation !== self::CONFIRMATION_GENERAL) {
                throw OperationsException::validation(['confirmation_text' => ['Escribe exactamente «'.self::CONFIRMATION_GENERAL.'».']]);
            }
            $ajustes = CanarySlots::settings();
            if ($ajustes !== null && self::generalActive($ajustes)) {
                throw OperationsException::conflict('general_already_active', 'El modo General ya está activo.');
            }
            $lista = $this->readiness->evaluate();
            if (! $lista['ready']) {
                throw OperationsException::conflict('general_not_ready', 'La lista previa del modo General no está en verde.', ['readiness' => $lista]);
            }
            $evidencia = $lista + ['params_hash' => self::generalParamsHash($ajustes)];
            $huella = $lista['hash'];
        } else {
            $parada = $this->latch->current();
            if ($parada === null) {
                throw OperationsException::conflict('brake_not_engaged', 'El freno no está echado: no hay nada que soltar.');
            }
            $evidencia = [
                'abort_id' => (int) $parada->id,
                'engaged_at' => $parada->engaged_at?->toIso8601String(),
                'abort_reason' => (string) $parada->reason,
            ];
            $huella = hash('sha256', (string) json_encode($evidencia));
        }

        return DB::transaction(function () use ($actor, $kind, $reason, $clientRequestId, $evidencia, $huella): array {
            $this->lockedRow();
            $pendiente = UltronOperationApproval::query()->where('kind', $kind)->where('status', UltronOperationApproval::STATUS_PENDING)->first();
            if ($pendiente !== null) {
                throw OperationsException::conflict('approval_already_pending', 'Ya hay una petición pendiente de esta clase. Decídela o cancélala antes de pedir otra.', ['approval_uuid' => (string) $pendiente->uuid]);
            }

            $aprobacion = UltronOperationApproval::query()->create([
                'uuid' => (string) Str::uuid(),
                'kind' => $kind,
                'status' => UltronOperationApproval::STATUS_PENDING,
                'requested_by_admin_id' => $actor->adminId(),
                'requested_by_name' => $actor->name,
                'requested_at' => now(),
                'reason' => mb_substr($reason, 0, 1000),
                'evidence' => $evidencia,
                'evidence_hash' => $huella,
                'expires_at' => now()->addHours(self::APPROVAL_TTL_HOURS),
                'client_request_id' => $clientRequestId,
            ]);
            $evento = $kind === UltronOperationApproval::KIND_MODE_GENERAL ? 'general.requested' : 'brake.release_requested';
            $this->event($evento, $actor, $reason, ['approval_uuid' => (string) $aprobacion->uuid, 'evidence_hash' => $huella]);
            $actor->audit($kind === UltronOperationApproval::KIND_MODE_GENERAL ? 'Pidió activar el modo General de ULTRON' : 'Pidió soltar el freno de ULTRON',
                'ultron_operation_approval', (string) $aprobacion->uuid, $evento, null, ['reason' => mb_substr($reason, 0, 500)]);

            return ['approval' => $aprobacion, 'replayed' => false];
        });
    }

    /**
     * Decidir (otra persona, con la misma llave y una nota).
     *
     * @throws OperationsException 403 `four_eyes_required`, 404, 409
     */
    public function decide(OperationsActor $actor, string $uuid, string $decision, string $note): UltronOperationApproval
    {
        $aprobacion = $this->findApproval($uuid);
        $this->requireKindPermission($actor, (string) $aprobacion->kind);
        if ((int) $aprobacion->requested_by_admin_id === $actor->adminId()) {
            throw new OperationsException('Nadie decide lo que pidió: tiene que decidirlo otra persona con la misma llave.', 'four_eyes_required', 403);
        }
        // Caducan aquí también las OBSOLETAS: la de soltar un freno que ya no es el echado, o la del General con otros
        // parámetros que los que se pidieron. No se deciden: hay que pedirlas otra vez (el motivo va en `details`).
        $this->expireStale();
        $aprobacion->refresh();
        if ($aprobacion->status !== UltronOperationApproval::STATUS_PENDING) {
            $caducada = $aprobacion->status === UltronOperationApproval::STATUS_EXPIRED;
            throw OperationsException::conflict($caducada ? 'approval_expired' : 'approval_not_pending',
                $caducada ? 'Esta petición caducó o ya no corresponde al estado actual: hay que pedirla otra vez.' : 'Esta petición ya no está pendiente.',
                ['status' => (string) $aprobacion->status, 'reason' => $caducada ? $aprobacion->decision_note : null]);
        }
        $esGeneral = $aprobacion->kind === UltronOperationApproval::KIND_MODE_GENERAL;

        if ($decision === 'approve') {
            if ($esGeneral) {
                $lista = $this->readiness->evaluate();
                if (! $lista['ready']) {
                    throw OperationsException::conflict('general_not_ready', 'La lista previa del modo General no está en verde.', ['readiness' => $lista]);
                }
            } else {
                $huerfanos = $this->silentTurns->inWatchdogWindow();
                if ($huerfanos->isNotEmpty()) {
                    throw OperationsException::conflict('orphans_in_window', 'El vigía ve turnos sin desenlace en su ventana: si se suelta ahora, el freno volvería a echarse.', [
                        'orphans' => $huerfanos->count(),
                        'conversation_ids' => $huerfanos->pluck('conversation_id')->unique()->values()->take(20)->all(),
                    ]);
                }
            }
        }

        $decidida = DB::transaction(function () use ($actor, $aprobacion, $decision, $note, $esGeneral): UltronOperationApproval|string {
            $fila = $this->lockedRow();
            $viva = UltronOperationApproval::query()->whereKey($aprobacion->id)->lockForUpdate()->firstOrFail();
            if ($viva->status !== UltronOperationApproval::STATUS_PENDING) {
                throw OperationsException::conflict('approval_not_pending', 'Esta petición ya no está pendiente.', ['status' => (string) $viva->status]);
            }
            // La caducidad, otra vez con la fila bloqueada: entre `expireStale()` y este cerrojo pasa tiempo (la lista
            // previa, los huérfanos). Caduca AQUÍ y se confirma (por eso se devuelve el motivo en vez de lanzar: lanzar
            // desharía también la caducidad); el 409 sale después de confirmar.
            if ($viva->expires_at !== null && $viva->expires_at->isPast()) {
                $this->markExpired($viva, 'expired_ttl');

                return 'expired_ttl';
            }
            // Con la fila de ajustes bloqueada: lo que se aprueba es exactamente lo que se pidió.
            if ($decision === 'approve' && ($obsoleta = $this->staleReason($viva)) !== null) {
                throw OperationsException::conflict('approval_stale', 'La petición ya no corresponde al estado actual (otro freno u otros parámetros). Hay que pedirla otra vez.', ['reason' => $obsoleta]);
            }

            $aprobar = $decision === 'approve';
            $viva->forceFill([
                'status' => $aprobar ? UltronOperationApproval::STATUS_APPROVED : UltronOperationApproval::STATUS_REJECTED,
                'decided_by_admin_id' => $actor->adminId(),
                'decided_by_name' => $actor->name,
                'decided_at' => now(),
                'decision_note' => mb_substr($note, 0, 1000),
            ])->save();

            if (! $aprobar) {
                $evento = $esGeneral ? 'general.rejected' : 'brake.release_rejected';
                $this->event($evento, $actor, $note, ['approval_uuid' => (string) $viva->uuid]);
                $actor->audit($esGeneral ? 'Rechazó activar el modo General de ULTRON' : 'Rechazó soltar el freno de ULTRON', 'ultron_operation_approval', (string) $viva->uuid, $evento);

                return $viva;
            }

            if ($esGeneral) {
                // Aprobar NUNCA quita una pausa: la pausa la puso alguien por un motivo que esta aprobación no revisó.
                // Si está en pausa, el General queda activado y en pausa; se reanuda con `mode=general` (su llave y la
                // lista en verde).
                $enPausa = (bool) $fila->paused;
                $fila->forceFill([
                    'scope' => MarketingAgentSetting::SCOPE_GENERAL,
                    'general_activated_at' => now(),
                    'general_activated_by' => (int) $viva->requested_by_admin_id,
                    'general_approved_by' => $actor->adminId(),
                ])->save();
                $this->bump($fila);
                $this->event('general.approved', $actor, $note, ['approval_uuid' => (string) $viva->uuid]);
                $this->event('general.activated', $actor, $note, ['approval_uuid' => (string) $viva->uuid, 'evidence_hash' => (string) $viva->evidence_hash, 'paused' => $enPausa]);
                $actor->audit($enPausa ? 'Aprobó y activó el modo General de ULTRON (sigue en pausa)' : 'Aprobó y activó el modo General de ULTRON',
                    'ultron_operation_approval', (string) $viva->uuid, 'general.activated',
                    [['field' => 'modo', 'from' => 'canary', 'to' => 'general']], ['paused' => $enPausa]);
            } else {
                $soltada = $this->latch->release($actor->name, mb_substr($note, 0, 500));
                $this->bump($fila);
                $this->event('brake.released', $actor, $note, ['approval_uuid' => (string) $viva->uuid, 'abort_id' => $soltada?->id === null ? null : (int) $soltada->id]);
                $actor->audit('Aprobó soltar el freno de ULTRON', 'ultron_operation_approval', (string) $viva->uuid, 'brake.released',
                    [['field' => 'freno', 'from' => 'echado', 'to' => 'suelto']]);
            }

            return $viva;
        });

        if (is_string($decidida)) {
            throw OperationsException::conflict('approval_expired', 'Esta petición caducó o ya no corresponde al estado actual: hay que pedirla otra vez.',
                ['status' => UltronOperationApproval::STATUS_EXPIRED, 'reason' => $decidida]);
        }

        return $decidida;
    }

    /** Cancelar: solo quien pidió, solo si sigue pendiente. */
    public function cancel(OperationsActor $actor, string $uuid): UltronOperationApproval
    {
        $aprobacion = $this->findApproval($uuid);
        if ((int) $aprobacion->requested_by_admin_id !== $actor->adminId()) {
            throw new OperationsException('Solo quien hizo la petición puede cancelarla.', 'not_requester', 403);
        }

        return DB::transaction(function () use ($actor, $aprobacion): UltronOperationApproval {
            $viva = UltronOperationApproval::query()->whereKey($aprobacion->id)->lockForUpdate()->firstOrFail();
            if ($viva->status !== UltronOperationApproval::STATUS_PENDING) {
                throw OperationsException::conflict('approval_not_pending', 'Esta petición ya no está pendiente.', ['status' => (string) $viva->status]);
            }
            $viva->forceFill(['status' => UltronOperationApproval::STATUS_CANCELLED, 'decided_at' => now(), 'decision_note' => 'cancelled_by_requester'])->save();
            $this->event('approval.cancelled', $actor, null, ['approval_uuid' => (string) $viva->uuid, 'kind' => (string) $viva->kind]);
            $actor->audit('Canceló su petición pendiente de ULTRON', 'ultron_operation_approval', (string) $viva->uuid, 'approval.cancelled');

            return $viva;
        });
    }

    /**
     * Caducan las pendientes de más de 24 horas y las OBSOLETAS (soltar un freno que ya no es el echado; el General
     * con otros parámetros), cada una con su evento y su motivo. Devuelve cuántas.
     */
    public function expireStale(): int
    {
        $n = 0;
        foreach (UltronOperationApproval::query()->where('status', UltronOperationApproval::STATUS_PENDING)->get() as $pendiente) {
            $motivo = ($pendiente->expires_at !== null && $pendiente->expires_at->isPast()) ? 'expired_ttl' : $this->staleReason($pendiente);
            if ($motivo !== null) {
                $n += $this->expire($pendiente->id, $motivo);
            }
        }

        return $n;
    }

    /**
     * ¿La petición pendiente sigue hablando del estado actual? `stale_requester`: quien la pidió ya no está activo o
     * perdió la llave de su clase (los cuatro ojos son DOS personas con la llave, también al decidir).
     * `stale_brake`: el freno echado no es el que se pidió soltar (o ya no hay ninguno). `stale_params`: los
     * parámetros del General no son los de la petición.
     */
    private function staleReason(UltronOperationApproval $aprobacion): ?string
    {
        $llave = $aprobacion->kind === UltronOperationApproval::KIND_MODE_GENERAL ? 'ultron.mode_general' : 'ultron.brake_release';
        $quienPidio = Admin::query()->find((int) $aprobacion->requested_by_admin_id);
        // `forAdmin()` ya no da ninguna llave a una cuenta inactiva; sin cuenta (borrada), tampoco hay a quién atribuirla.
        if ($quienPidio === null || ! CrmPermission::allows($quienPidio, $llave)) {
            return 'stale_requester';
        }
        if ($aprobacion->kind === UltronOperationApproval::KIND_BRAKE_RELEASE) {
            $actual = $this->latch->current();
            $pedida = (int) ($aprobacion->evidence['abort_id'] ?? 0);

            return $actual === null || (int) $actual->id !== $pedida ? 'stale_brake' : null;
        }
        $pedidos = $aprobacion->evidence['params_hash'] ?? null;

        return is_string($pedidos) && hash_equals($pedidos, self::generalParamsHash(CanarySlots::settings())) ? null : 'stale_params';
    }

    /** Caduca UNA pendiente, con su evento y su motivo. Devuelve 1 si la caducó. */
    private function expire(int $id, string $motivo): int
    {
        return DB::transaction(function () use ($id, $motivo): int {
            $viva = UltronOperationApproval::query()->whereKey($id)->lockForUpdate()->first();
            if ($viva === null || $viva->status !== UltronOperationApproval::STATUS_PENDING) {
                return 0;
            }
            $this->markExpired($viva, $motivo);

            return 1;
        });
    }

    /** La caducidad de una pendiente YA bloqueada por quien llama, con su evento y su motivo. */
    private function markExpired(UltronOperationApproval $viva, string $motivo): void
    {
        $viva->forceFill(['status' => UltronOperationApproval::STATUS_EXPIRED, 'decision_note' => $motivo])->save();
        $this->event('approval.expired', OperationsActor::system('ultron:operations'), $motivo, ['approval_uuid' => (string) $viva->uuid, 'kind' => (string) $viva->kind]);
    }

    // ── Declaraciones del General ───────────────────────────────────────────

    public function declare(OperationsActor $actor, string $key, string $note, string $evidenceRef): void
    {
        $actor->require('ultron.mode_general');
        DB::transaction(function () use ($actor, $key, $note, $evidenceRef): void {
            $fila = $this->lockedRow();
            $declaraciones = is_array($fila->general_declarations) ? $fila->general_declarations : [];
            $declaraciones[$key] = [
                'declared_at' => now()->toIso8601String(),
                'declared_by_admin_id' => $actor->adminId(),
                'declared_by_name' => $actor->name,
                'note' => mb_substr($note, 0, 1000),
                'evidence_ref' => mb_substr($evidenceRef, 0, 500),
            ];
            $fila->forceFill(['general_declarations' => $declaraciones])->save();
            $this->bump($fila);
            $this->event('general.declaration', $actor, $note, ['key' => $key, 'evidence_ref' => mb_substr($evidenceRef, 0, 500)]);
            $actor->audit('Declaró «'.$key.'» para el modo General de ULTRON', 'ultron_operations', MarketingAgentSwitch::ROW_ID, 'general.declaration', null, ['key' => $key]);
        });
    }

    // ── Bajada automática (la guarda) ───────────────────────────────────────

    /**
     * Baja del General a Canarios: `scope=canary`, `general_activated_at=null`. La pausa no cambia. Deja el evento
     * `general.auto_descent` y abre un incidente en IRON GUARD (después de confirmar: el incidente no puede deshacer
     * la bajada). Devuelve si bajó.
     *
     * @param  array<string, mixed>  $data
     */
    public function descendToCanary(string $reason, array $data): bool
    {
        $bajo = DB::transaction(function () use ($reason, $data): bool {
            $fila = $this->lockedRow();
            if (! self::generalActive($fila)) {
                return false;
            }
            $fila->forceFill(['scope' => MarketingAgentSetting::SCOPE_CANARY, 'general_activated_at' => null])->save();
            $this->bump($fila);
            $this->event('general.auto_descent', OperationsActor::system('ultron:operations-guard'), $reason, $data);

            return true;
        });

        if ($bajo) {
            try {
                app(IncidentRecorder::class)->record([
                    'source' => 'ultron',
                    'kind' => 'ultron.operations.auto_descent',
                    'title' => 'ULTRON bajó solo del modo General a Canarios',
                    'severity' => Incident::SEVERITY_HIGH,
                    'evidence' => ['reason' => $reason] + $data,
                    'correlation_ids' => [],
                    'affected_conversations' => 0,
                    'affected_messages' => 0,
                ]);
            } catch (Throwable $e) {
                // La bajada ya está confirmada, que es lo que protege; el incidente es la señal. Constancia ruidosa.
                ChannelLog::error('ultron.operations.descent_incident_failed', ['error_class' => class_basename($e)]);
            }
        }

        return $bajo;
    }

    // ── Internos ────────────────────────────────────────────────────────────

    public function findApproval(string $uuid): UltronOperationApproval
    {
        if (! Str::isUuid($uuid)) {
            throw OperationsException::notFound('La petición');
        }

        return UltronOperationApproval::query()->where('uuid', strtolower($uuid))->first()
            ?? throw OperationsException::notFound('La petición');
    }

    private function requireKindPermission(OperationsActor $actor, string $kind): void
    {
        match ($kind) {
            UltronOperationApproval::KIND_BRAKE_RELEASE => $actor->require('ultron.brake_release'),
            UltronOperationApproval::KIND_MODE_GENERAL => $actor->require('ultron.mode_general'),
            default => throw OperationsException::validation(['kind' => ['La clase de petición no es válida.']]),
        };
    }

    /** La fila única, bloqueada (se crea si falta, como hace la pausa). */
    private function lockedRow(): MarketingAgentSetting
    {
        return CanarySlots::settings(lock: true)
            ?? MarketingAgentSetting::query()->create(['id' => MarketingAgentSwitch::ROW_ID, 'paused' => false, 'version' => 0]);
    }

    private function bump(MarketingAgentSetting $fila): void
    {
        $fila->forceFill(['operations_version' => (int) $fila->operations_version + 1])->save();
    }

    /** @param  array<string, mixed>  $data */
    private function event(string $event, OperationsActor $actor, ?string $reason, array $data = []): void
    {
        UltronOperationEvent::record(
            $event,
            self::modeLabel(CanarySlots::settings()),
            null,
            null,
            $actor->type,
            $actor->adminId(),
            $actor->name,
            $reason === null ? null : mb_substr($reason, 0, 500),
            $data,
        );
    }

    /** ¿Esta persona ya hizo esta acción con este `client_request_id`? (reintento de la misma petición) */
    private function replayed(OperationsActor $actor, string $event, string $clientRequestId): bool
    {
        $eventos = UltronOperationEvent::query()
            ->where('event', $event)
            ->where('actor_type', OperationsActor::TYPE_ADMIN)
            ->where('actor_admin_id', $actor->adminId())
            ->where('created_at', '>=', now()->subDay())
            ->get(['data']);
        foreach ($eventos as $e) {
            if (($e->data['client_request_id'] ?? null) === $clientRequestId) {
                return true;
            }
        }

        return false;
    }

    private static function auditValue(mixed $valor): mixed
    {
        return is_array($valor) ? json_encode($valor) : $valor;
    }
}
