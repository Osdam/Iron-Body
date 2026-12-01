<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\UltronOperationApproval;
use App\Services\Marketing\Ultron\Operations\CanarySlots;
use App\Services\Marketing\Ultron\Operations\GeneralReadiness;
use App\Services\Marketing\Ultron\Operations\OperationsActor;
use App\Services\Marketing\Ultron\Operations\OperationsException;
use App\Services\Marketing\Ultron\Operations\OperationsRateLimit;
use App\Services\Marketing\Ultron\Operations\OperationsReadModel;
use App\Services\Marketing\Ultron\Operations\OperationsState;
use App\Services\Observability\ChannelLog;
use App\Support\Access\AuthorizationMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * EL CENTRO DE OPERACIONES de ULTRON (contrato §6, bajo `/api/admin/ultron/operations`). Lo consume la página
 * «Operación» del Studio en el CRM.
 *
 * Tres cerraduras: la puerta ({@see AuthorizationMap}: la llave de cada ruta), una PERSONA ({@see OperationsActor}:
 * el token compartido no entra) y, dentro del dominio, la llave otra vez y `ultron.operations_view` (toda llave
 * presupone ver lo que toca), salvo `mode=off`, que también abre `marketing.agent.manage` (la pausa de Mercadeo).
 *
 * Respuestas `{ok, data}` (más `meta` en las listas paginadas y `changed`/`replayed` en las escrituras). Errores
 * `{ok:false, code, message, details?}`: 403 sin la llave, 404, 409 (conflicto o regla) y 422 (validación).
 */
class UltronOperationsController extends Controller implements HasMiddleware
{
    private const READS = ['show', 'slots', 'candidates', 'approvals', 'readiness', 'events'];

    private const REASON_RULES = ['required', 'string', 'min:3', 'max:500'];

    public function __construct(
        private readonly OperationsReadModel $read,
        private readonly OperationsState $state,
        private readonly CanarySlots $slotsService,
        private readonly GeneralReadiness $readinessService,
    ) {}

    /** @return list<Middleware> */
    public static function middleware(): array
    {
        OperationsRateLimit::register();

        return [
            new Middleware('throttle:'.OperationsRateLimit::READ, only: array_values(array_diff(self::READS, ['candidates']))),
            new Middleware('throttle:'.OperationsRateLimit::SEARCH, only: ['candidates']),
            new Middleware('throttle:'.OperationsRateLimit::WRITE, except: self::READS),
        ];
    }

    /** GET /api/admin/ultron/operations */
    public function show(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);

        return response()->json(['ok' => true, 'data' => $this->read->overview($actor)]);
    }

    /** GET /api/admin/ultron/operations/slots?status=active|released|all&page= */
    public function slots(Request $request): JsonResponse
    {
        $this->viewer($request);
        $data = $this->validated($request->query(), [
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'released', 'all'])],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $pagina = $this->read->slotsPage($data['status'] ?? 'active', (int) ($data['page'] ?? 1));

        return response()->json(['ok' => true, 'data' => $pagina['data'], 'meta' => $pagina['meta']]);
    }

    /**
     * GET /api/admin/ultron/operations/candidates?q= (un id, EXACTAMENTE 4 cifras o un nombre de 3 letras o más; lo
     * demás, 422). Con su propio limitador ({@see OperationsRateLimit::SEARCH}) y un rastro por búsqueda: quién, de qué
     * tipo y cuántas salieron. Nunca el texto buscado.
     */
    public function candidates(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);
        $data = $this->validated($request->query(), ['q' => ['required', 'string', 'max:80', function (string $atributo, mixed $valor, \Closure $fail): void {
            if (! is_string($valor) || OperationsReadModel::candidateSearchType($valor) === null) {
                $fail('Busca por el número de la conversación, por las 4 últimas cifras del teléfono o por un nombre de al menos 3 letras.');
            }
        }]]);
        $q = (string) $data['q'];
        $candidatas = $this->read->candidates($q);
        ChannelLog::info('ultron.operations.candidates_searched', [
            'admin_id' => $actor->adminId(),
            'search_type' => OperationsReadModel::candidateSearchType($q),
            'results' => count($candidatas),
        ]);

        return response()->json(['ok' => true, 'data' => $candidatas]);
    }

    /** POST /api/admin/ultron/operations/slots   {conversation_id, pinned, reason, client_request_id} */
    public function assign(Request $request): JsonResponse
    {
        $actor = $this->manager($request);
        $data = $this->validated($request->all(), [
            'conversation_id' => ['required', 'integer', 'min:1'],
            'pinned' => ['sometimes', 'boolean'],
            'reason' => self::REASON_RULES,
            'client_request_id' => ['required', 'uuid'],
        ]);
        $r = $this->slotsService->assign($actor, (int) $data['conversation_id'], (bool) ($data['pinned'] ?? false), (string) $data['reason'], (string) $data['client_request_id']);

        return response()->json(['ok' => true, 'replayed' => $r['replayed'], 'data' => $this->read->presentSlot($r['slot'])], $r['replayed'] ? 200 : 201);
    }

    /** POST …/slots/{uuid}/release */
    public function release(Request $request, string $uuid): JsonResponse
    {
        [$actor, $d] = $this->slotAction($request);

        return $this->slotResponse($this->slotsService->release($actor, $uuid, $d['reason'], $d['client_request_id']));
    }

    /** POST …/slots/{uuid}/pin */
    public function pin(Request $request, string $uuid): JsonResponse
    {
        [$actor, $d] = $this->slotAction($request);

        return $this->slotResponse($this->slotsService->pin($actor, $uuid, true, $d['reason'], $d['client_request_id']));
    }

    /** POST …/slots/{uuid}/unpin */
    public function unpin(Request $request, string $uuid): JsonResponse
    {
        [$actor, $d] = $this->slotAction($request);

        return $this->slotResponse($this->slotsService->pin($actor, $uuid, false, $d['reason'], $d['client_request_id']));
    }

    /** POST …/slots/{uuid}/suspend */
    public function suspend(Request $request, string $uuid): JsonResponse
    {
        [$actor, $d] = $this->slotAction($request);

        return $this->slotResponse($this->slotsService->suspend($actor, $uuid, $d['reason'], $d['client_request_id']));
    }

    /** POST …/slots/{uuid}/resume */
    public function resume(Request $request, string $uuid): JsonResponse
    {
        [$actor, $d] = $this->slotAction($request);

        return $this->slotResponse($this->slotsService->resume($actor, $uuid, $d['reason'], $d['client_request_id']));
    }

    /** POST …/slots/{uuid}/handoff: el relevo existente y la plaza suspendida (`human_handoff`) */
    public function handoff(Request $request, string $uuid): JsonResponse
    {
        [$actor, $d] = $this->slotAction($request);

        return $this->slotResponse($this->slotsService->handoff($actor, $uuid, $d['reason'], $d['client_request_id']));
    }

    /** PUT /api/admin/ultron/operations/settings   {operations_version, reason, …campos} */
    public function updateSettings(Request $request): JsonResponse
    {
        $actor = $this->manager($request);
        $entero = fn (int $min, int $max) => ['sometimes', 'integer', "min:{$min}", "max:{$max}"];
        $presupuesto = ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'];
        $data = $this->validated($request->all(), [
            'operations_version' => ['required', 'integer', 'min:0'],
            'reason' => self::REASON_RULES,
            'canary_capacity' => $entero(1, 15),
            'canary_auto_assign' => ['sometimes', 'boolean'],
            'canary_auto_max_per_hour' => $entero(1, 60),
            'canary_auto_recent_hours' => $entero(1, 168),
            'canary_idle_minutes' => $entero(30, 10080),
            'canary_long_occupancy_minutes' => $entero(60, 43200),
            'human_cooldown_minutes' => $entero(0, 10080),
            'general_recency_minutes' => $entero(1, 240),
            'general_budget_turns_per_hour' => $presupuesto,
            'general_budget_turns_per_day' => $presupuesto,
            'general_descent_thresholds' => ['sometimes', 'nullable', 'array:'.implode(',', OperationsState::THRESHOLD_KEYS)],
            ...array_combine(
                array_map(fn (string $k) => 'general_descent_thresholds.'.$k, OperationsState::THRESHOLD_KEYS),
                array_fill(0, count(OperationsState::THRESHOLD_KEYS), ['required_with:general_descent_thresholds', 'integer', 'min:0', 'max:10000']),
            ),
        ]);

        $campos = [];
        foreach (OperationsState::SETTINGS as $campo) {
            if (array_key_exists($campo, $data)) {
                $valor = $data[$campo];
                $campos[$campo] = match (true) {
                    $valor === null => null,
                    $campo === 'canary_auto_assign' => (bool) $valor,
                    $campo === 'general_descent_thresholds' => OperationsState::normalizeThresholds($valor),
                    default => (int) $valor,
                };
            }
        }
        $r = $this->state->updateSettings($actor, (int) $data['operations_version'], (string) $data['reason'], $campos);

        return response()->json(['ok' => true, 'changed' => $r['changed'], 'data' => $this->read->overview($actor)]);
    }

    /**
     * POST /api/admin/ultron/operations/mode   {mode: off|canary|general, reason, client_request_id}
     *
     * `general` SOLO reanuda un General ya aprobado y pausado (`ultron.mode_general` y la lista en verde); activarlo
     * por primera vez exige la aprobación (`approvals`).
     */
    public function mode(Request $request): JsonResponse
    {
        $actor = OperationsActor::person($request);
        $data = $this->validated($request->all(), [
            'mode' => ['required', Rule::in([OperationsState::MODE_OFF, OperationsState::MODE_CANARY, OperationsState::MODE_GENERAL])],
            'reason' => self::REASON_RULES,
            'client_request_id' => ['required', 'uuid'],
        ]);
        if ($data['mode'] !== OperationsState::MODE_OFF || ! $actor->can('marketing.agent.manage')) {
            $actor->require('ultron.operations_view');
        }
        $r = $this->state->changeMode($actor, (string) $data['mode'], (string) $data['reason'], (string) $data['client_request_id']);

        return response()->json(['ok' => true, 'changed' => $r['changed'], 'data' => $actor->can('ultron.operations_view') ? $this->read->overview($actor) : null]);
    }

    /** POST /api/admin/ultron/operations/brake/engage   {reason, client_request_id}: inmediato */
    public function engageBrake(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);
        $data = $this->validated($request->all(), ['reason' => self::REASON_RULES, 'client_request_id' => ['required', 'uuid']]);
        $r = $this->state->engageBrake($actor, (string) $data['reason'], (string) $data['client_request_id']);

        return response()->json(['ok' => true, 'changed' => $r['changed'], 'data' => $this->read->overview($actor)]);
    }

    /** GET /api/admin/ultron/operations/approvals?status=pending|all */
    public function approvals(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);
        $data = $this->validated($request->query(), ['status' => ['sometimes', 'nullable', Rule::in(['pending', 'all'])]]);
        $this->state->expireStale();

        return response()->json(['ok' => true, 'data' => $this->read->approvals($data['status'] ?? 'pending', $actor)]);
    }

    /** POST /api/admin/ultron/operations/approvals   {kind, reason, confirmation_text?, client_request_id} */
    public function requestApproval(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);
        $data = $this->validated($request->all(), [
            'kind' => ['required', Rule::in([UltronOperationApproval::KIND_BRAKE_RELEASE, UltronOperationApproval::KIND_MODE_GENERAL])],
            'reason' => self::REASON_RULES,
            'confirmation_text' => ['sometimes', 'nullable', 'string', 'max:64'],
            'client_request_id' => ['required', 'uuid'],
        ]);
        $r = $this->state->requestApproval($actor, (string) $data['kind'], (string) $data['reason'], $data['confirmation_text'] ?? null, (string) $data['client_request_id']);

        return response()->json(['ok' => true, 'replayed' => $r['replayed'], 'data' => OperationsReadModel::presentApproval($r['approval'], $actor)], $r['replayed'] ? 200 : 201);
    }

    /** POST /api/admin/ultron/operations/approvals/{uuid}/decide   {decision: approve|reject, note} */
    public function decide(Request $request, string $uuid): JsonResponse
    {
        $actor = $this->viewer($request);
        $data = $this->validated($request->all(), [
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $aprobacion = $this->state->decide($actor, $uuid, (string) $data['decision'], (string) $data['note']);

        return response()->json(['ok' => true, 'data' => OperationsReadModel::presentApproval($aprobacion, $actor)]);
    }

    /** POST /api/admin/ultron/operations/approvals/{uuid}/cancel (quien pidió) */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $actor = $this->viewer($request);
        $aprobacion = $this->state->cancel($actor, $uuid);

        return response()->json(['ok' => true, 'data' => OperationsReadModel::presentApproval($aprobacion, $actor)]);
    }

    /** GET /api/admin/ultron/operations/general/readiness */
    public function readiness(Request $request): JsonResponse
    {
        $this->viewer($request);

        return response()->json(['ok' => true, 'data' => $this->readinessService->evaluate()]);
    }

    /** POST /api/admin/ultron/operations/general/declarations   {key, note, evidence_ref} */
    public function declare(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);
        $data = $this->validated($request->all(), [
            'key' => ['required', Rule::in(OperationsState::DECLARATION_KEYS)],
            'note' => ['required', 'string', 'min:3', 'max:1000'],
            'evidence_ref' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        $this->state->declare($actor, (string) $data['key'], (string) $data['note'], (string) $data['evidence_ref']);

        return response()->json(['ok' => true, 'data' => $this->readinessService->evaluate()]);
    }

    /** GET /api/admin/ultron/operations/events?event=&conversation_id=&from=&to=&page= */
    public function events(Request $request): JsonResponse
    {
        $this->viewer($request);
        $data = $this->validated($request->query(), [
            'event' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z_]+\.[a-z_]+$/'],
            'conversation_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $pagina = $this->read->eventsPage([
            'event' => $data['event'] ?? null,
            'conversation_id' => isset($data['conversation_id']) ? (int) $data['conversation_id'] : null,
            'from' => isset($data['from']) ? \Illuminate\Support\Carbon::parse((string) $data['from']) : null,
            'to' => isset($data['to']) ? self::until((string) $data['to']) : null,
        ], (int) ($data['page'] ?? 1));

        return response()->json(['ok' => true, 'data' => $pagina['data'], 'meta' => $pagina['meta']]);
    }

    // ── Internos ────────────────────────────────────────────────────────────

    /**
     * El final del filtro `to`: una FECHA sola (`2026-12-01`) incluye ese día entero (hasta su último segundo); con
     * hora, tal cual. `from` no lo necesita: una fecha sola ya es el principio del día.
     */
    private static function until(string $to): \Illuminate\Support\Carbon
    {
        $instante = \Illuminate\Support\Carbon::parse($to);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', trim($to)) === 1 ? $instante->endOfDay() : $instante;
    }

    private function viewer(Request $request): OperationsActor
    {
        $actor = OperationsActor::person($request);
        $actor->require('ultron.operations_view');

        return $actor;
    }

    private function manager(Request $request): OperationsActor
    {
        $actor = $this->viewer($request);
        $actor->require('ultron.operations_manage');

        return $actor;
    }

    /** @return array{0:OperationsActor, 1:array{reason:string, client_request_id:string}} */
    private function slotAction(Request $request): array
    {
        $actor = $this->manager($request);
        $data = $this->validated($request->all(), ['reason' => self::REASON_RULES, 'client_request_id' => ['required', 'uuid']]);

        return [$actor, ['reason' => (string) $data['reason'], 'client_request_id' => (string) $data['client_request_id']]];
    }

    /** @param  array{slot:\App\Models\UltronCanarySlot, changed:bool}  $r */
    private function slotResponse(array $r): JsonResponse
    {
        return response()->json(['ok' => true, 'changed' => $r['changed'], 'data' => $this->read->presentSlot($r['slot'])]);
    }

    /**
     * 422 con la forma del contrato (`{code: validation_failed, message, details: {errors}}`).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(array $input, array $rules): array
    {
        $v = Validator::make($input, $rules);
        if ($v->fails()) {
            throw OperationsException::validation($v->errors()->toArray());
        }

        return $v->validated();
    }
}
