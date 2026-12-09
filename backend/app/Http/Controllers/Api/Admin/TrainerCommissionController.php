<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Trainer;
use App\Models\TrainerCommissionAgreement;
use App\Models\TrainerCommissionCharge;
use App\Services\Audit\AuditTrail;
use App\Exceptions\CashShiftException;
use App\Exceptions\CommissionChargeReplayException;
use App\Exceptions\CorrectionException;
use App\Exceptions\ReceivableException;
use App\Services\Billing\Money;
use App\Services\Commissions\TrainerCommissionAccess;
use App\Services\Commissions\TrainerCommissions;
use App\Services\Payments\PaymentSplits;
use App\Support\Access\AdminActor;
use App\Rules\PaymentMethodInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

/**
 * EL PISO DE LOS ENTRENADORES: pactarlo, cobrarlo y ver a quién le falta.
 *
 * Antes esto se registraba como un PLAN llamado «Comisión de personalizados»,
 * y un plan define la membresía de quien lo tiene: había socios cuya vigencia
 * la fijaba una comisión. Este módulo es su sitio propio.
 *
 * TRES PERMISOS, PORQUE SON TRES DECISIONES DE DISTINTO PESO
 *   `commissions.view`   → ver el panel del mes y el histórico.
 *   `commissions.charge` → registrar que pagó, o abrirle la deuda. Mostrador.
 *   `commissions.manage` → pactar el valor y con quién. Eso es precio, y el
 *                          precio no lo cambia quien cobra.
 */
class TrainerCommissionController extends Controller
{
    /** GET /api/admin/commissions/board?period=YYYY-MM */
    public function board(Request $request, TrainerCommissions $servicio): JsonResponse
    {
        return response()->json($servicio->board($this->period($request)));
    }

    /** Qué estados del seguimiento deja ver cada filtro. Juntos son todos, sin repetir. */
    private const FOLLOW_UP_FILTERS = [
        'all' => null,
        'upcoming' => ['proximo', 'vence_hoy'],
        'overdue' => ['vencido'],
        'paid' => ['al_dia'],
        'unregistered' => ['sin_registrar'],
        'inactive' => ['inactivo'],
    ];

    /**
     * GET /api/admin/commissions/follow-up?window=7&filter=all|upcoming|overdue|paid|unregistered|inactive
     *
     * El seguimiento de vencimientos ({@see TrainerCommissions::followUp()}).
     * Mismo permiso que el panel (`commissions.view`): es leer. El resumen
     * describe TODOS los acuerdos; el filtro solo recorta las filas, para que
     * las tarjetas no cambien al filtrar.
     */
    public function followUp(Request $request, TrainerCommissions $servicio): JsonResponse
    {
        $data = $request->validate([
            'window' => ['nullable', 'integer', 'min:1', 'max:30'],
            'filter' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::FOLLOW_UP_FILTERS))],
        ]);

        $filtro = $data['filter'] ?? 'all';
        $estados = self::FOLLOW_UP_FILTERS[$filtro];
        $seguimiento = $servicio->followUp(null, (int) ($data['window'] ?? TrainerCommissions::FOLLOW_UP_WINDOW));

        return response()->json([
            'filter' => $filtro,
            'summary' => $seguimiento['summary'],
            'rows' => $estados === null
                ? $seguimiento['rows']
                : array_values(array_filter($seguimiento['rows'], fn (array $f) => in_array($f['due_state'], $estados, true))),
        ]);
    }

    /** GET /api/admin/commissions/agreements */
    public function index(Request $request): JsonResponse
    {
        $acuerdos = TrainerCommissionAgreement::query()
            ->when(
                ! $request->boolean('include_ended'),
                fn ($q) => $q->where('active', true)
            )
            ->with(['trainer:id,full_name', 'member:id,full_name,document_number'])
            ->orderByDesc('active')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TrainerCommissionAgreement $a) => $this->agreementArray($a));

        return response()->json(['data' => $acuerdos]);
    }

    /**
     * POST /api/admin/commissions/agreements
     *
     * Las reglas del alta (duplicado activo, reabrir el terminado, la traza)
     * viven en TrainerCommissions::createAgreement(): la reclasificación de un
     * cobro pacta por ahí mismo, y dos copias acabarían discrepando.
     */
    public function store(Request $request, TrainerCommissions $servicio): JsonResponse
    {
        $data = $request->validate([
            'trainer_id' => ['required', 'integer', 'exists:trainers,id', Trainer::assignableRule()],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            // El valor es del trato. 50.000 es lo habitual, no una regla.
            //
            // CERO SE ADMITE. Deja pactar el trato mientras se decide el
            // precio, y sirve para probar. Lo que no se puede es COBRAR un mes
            // en cero: eso lo rechaza la cuenta por cobrar, porque una deuda
            // de cero pesos no es una deuda.
            'amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            // Cuántos días cubre cada cobro. Hoy se cobra mensual, pero eso es
            // una costumbre: en cuanto alguien pacte quince días, el mes del
            // calendario deja de servir para contar nada.
            'cycle_days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'payer' => ['required', 'in:'.implode(',', TrainerCommissionAgreement::PAYERS)],
            // Si se pasa de la fecha, ¿le retira al cliente los beneficios de
            // la app? Nace apagado: ver la migración.
            'blocks_app' => ['nullable', 'boolean'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $acuerdo = $servicio->createAgreement(
                Trainer::query()->findOrFail($data['trainer_id']),
                Member::query()->findOrFail($data['member_id']),
                $data,
                AdminActor::from($request),
            );
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json($this->agreementArray($acuerdo->fresh(['trainer', 'member'])), 201);
    }

    /** PUT /api/admin/commissions/agreements/{agreement} */
    public function update(Request $request, TrainerCommissionAgreement $agreement): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['sometimes', 'numeric', 'min:0', 'max:99999999'],
            'cycle_days' => ['sometimes', 'integer', 'min:1', 'max:366'],
            'payer' => ['sometimes', 'in:'.implode(',', TrainerCommissionAgreement::PAYERS)],
            'blocks_app' => ['nullable', 'boolean'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $this->assertCoherentDates($agreement, $data);

        // Cambiar el trato NO reescribe lo ya cobrado: cada mes guardó su
        // importe y su pagador. Octubre siguió costando lo que costó.
        $agreement->fill($data)->save();

        $this->audit($request, $agreement, 'update', 'Cambió el piso de un cliente personalizado');

        return response()->json($this->agreementArray($agreement->fresh(['trainer', 'member'])));
    }

    /**
     * UNA FECHA SOLA SE COMPARA CON LA GUARDADA.
     *
     * `after_or_equal:starts_on` solo compara cuando llegan las dos: con el fin
     * solo, da por buena cualquier fecha. Antes daba igual, porque las fechas
     * no decidían nada; ahora la vigencia decide qué meses se cobran, y un fin
     * anterior al inicio dejaría el trato sin un solo mes cobrable.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertCoherentDates(TrainerCommissionAgreement $acuerdo, array $data): void
    {
        $llegaInicio = array_key_exists('starts_on', $data);
        $llegaFin = array_key_exists('ends_on', $data);
        // Ninguna, o las dos: entonces ya las comparó la validación.
        if ($llegaInicio === $llegaFin) {
            return;
        }

        // Texto `Y-m-d` contra texto `Y-m-d`: son fechas de calendario.
        $inicio = $llegaInicio ? $data['starts_on'] : $acuerdo->starts_on?->toDateString();
        $fin = $llegaFin ? $data['ends_on'] : $acuerdo->ends_on?->toDateString();
        if ($inicio === null || $fin === null || $fin >= $inicio) {
            return;
        }

        throw ValidationException::withMessages($llegaInicio
            ? ['starts_on' => ['El inicio no puede ser posterior al fin del acuerdo ('.CarbonImmutable::parse($fin)->format('d-m-Y').').']]
            : ['ends_on' => ['El fin no puede ser anterior al inicio del acuerdo ('.CarbonImmutable::parse($inicio)->format('d-m-Y').').']]);
    }

    /**
     * DELETE /api/admin/commissions/agreements/{agreement} — se acabó el trato.
     *
     * No se borra: se cierra. Los meses ya cobrados siguen siendo ciertos y las
     * deudas abiertas siguen debiéndose; lo que se acaba es seguir cobrándolo.
     */
    public function destroy(Request $request, TrainerCommissionAgreement $agreement): JsonResponse
    {
        $actor = AdminActor::from($request);

        $agreement->update([
            'active' => false,
            'ended_at' => now(),
            'ended_by_name' => $actor?->name,
        ]);

        $this->audit($request, $agreement, 'delete', 'Terminó el piso de un cliente personalizado');

        return response()->json($this->agreementArray($agreement->fresh(['trainer', 'member'])));
    }

    /**
     * POST /api/admin/commissions/agreements/{agreement}/charge
     *
     * Con `method` se registra que pagó ahora; sin él se le abre la deuda. Son
     * la misma operación porque en el mostrador son el mismo momento: «vengo a
     * pagar octubre» y «de octubre te quedas debiendo» se deciden ahí.
     *
     * PAGO REPARTIDO: `method: mixed` con `splits`, como en las cajas. Con
     * `client_request_id`, repetir el pago devuelve el original (200
     * `idempotent_replay`) en vez de cobrar dos veces. El contrato, en
     * docs/ops/VENCIMIENTOS-PERSONALIZADOS.md (§10).
     */
    public function charge(Request $request, TrainerCommissionAgreement $agreement, TrainerCommissions $servicio): JsonResponse
    {
        $data = $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
            'method' => ['nullable', 'string', 'max:30', new PaymentMethodInput],
            'due_at' => ['nullable', 'date_format:Y-m-d'],
            // Un mes a medias o un descuento puntual. No toca el acuerdo.
            'amount' => ['nullable', 'numeric', 'min:1', 'max:99999999'],
            // El tramo, corregible solo para este cobro.
            'cycle_days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'covers_from' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:255'],
            // Las partes del pago repartido, con las reglas de las cajas: de 2 a
            // 6, cada una con un medio que la caja sabe contar y al menos 0,01.
            // `mixed` sin partes ya lo frena PaymentMethodInput.
            ...PaymentSplits::rules(),
            // La clave del reintento (UUID). Solo cuenta si paga ahora.
            'client_request_id' => ['nullable', 'uuid'],
        ]);

        $medio = $data['method'] ?? null;
        $mixto = $medio !== null && strtolower(trim($medio)) === PaymentSplits::MIXED;
        $partes = $data['splits'] ?? null;
        $importe = isset($data['amount']) ? (float) $data['amount'] : null;

        // AL CENTAVO, EN MIXTO. La suma del desglose se compara en centavos
        // enteros, pero cada parte se guarda redondeada a dos decimales: con un
        // tercero, una suma que cuadraba podía guardarse descuadrada por un
        // centavo. Es regla de este cobro y no de PaymentSplits::rules(), que
        // comparten las cajas; el pago de un solo medio sigue como estaba.
        if ($mixto) {
            $request->validate([
                'amount' => ['nullable', 'decimal:0,2'],
                'splits.*.amount' => ['decimal:0,2'],
            ], [
                'amount.decimal' => 'El valor de un pago repartido lleva como mucho dos decimales.',
                'splits.*.amount.decimal' => 'Cada parte del pago lleva como mucho dos decimales.',
            ]);
        }

        // COHERENCIA, ANTES DE ESCRIBIR NADA, como en la venta a plazos: partes
        // sin «mixto» —o sin medio— se perderían en silencio, y un desglose que
        // no suma el total descuadraría el arqueo por medio. El total es el
        // EFECTIVO, el mismo que calcula el servicio: el corregido para este mes
        // o el del acuerdo. settle() lo vuelve a comprobar en su transacción.
        if ($partes !== null && ! $mixto) {
            throw ValidationException::withMessages([
                'method' => ['Para repartir el cobro entre varios medios, el método tiene que ser «mixto».'],
            ]);
        }
        if ($partes !== null) {
            app(PaymentSplits::class)->assertMatchesTotal($partes, Money::fromAmount($importe ?? (float) $agreement->amount)->toFloat());
        }

        $periodo = $this->period($request);

        try {
            $cobro = $servicio->charge(
                $agreement,
                $periodo,
                $medio,
                AdminActor::from($request),
                isset($data['due_at']) ? CarbonImmutable::parse($data['due_at']) : null,
                $importe,
                $data['notes'] ?? null,
                isset($data['cycle_days']) ? (int) $data['cycle_days'] : null,
                isset($data['covers_from']) ? CarbonImmutable::parse($data['covers_from']) : null,
                splits: $partes,
                // Sin medio no hay abono que la guarde: «abrir la deuda» va sin clave.
                clientRequestId: $medio !== null ? ($data['client_request_id'] ?? null) : null,
            );

            app(AuditTrail::class)->record($request, [
                'action' => 'create',
                'module' => 'Comisiones',
                'entity' => 'piso de entrenador',
                'entity_id' => (string) $agreement->id,
                'target_name' => $agreement->trainer?->full_name,
                'summary' => ($data['method'] ?? null)
                    ? 'Registró el pago del piso de '.$cobro['period_label']
                    : 'Abrió la deuda del piso de '.$cobro['period_label'],
                'metadata' => [
                    'period' => $cobro['period'],
                    'amount' => $cobro['amount'],
                    'payer' => $cobro['payer'],
                    'receivable_id' => $cobro['receivable_id'],
                ],
            ]);
        } catch (CommissionChargeReplayException $e) {
            // La misma petición otra vez: el cobro original tal y como está, y
            // SIN traza, porque esta petición no ha hecho nada.
            return response()->json(['ok' => true, 'idempotent_replay' => true, 'charge' => $e->charge], 200);
        } catch (CorrectionException $e) {
            // La clave ya se usó para otra operación: 422
            // `client_request_id_conflict`, con su `code` y sin datos ajenos.
            return $e->render();
        } catch (CashShiftException $e) {
            // El caso real: no hay caja del gimnasio abierta. Se dice qué hacer,
            // no el nombre de la excepción.
            return response()->json([
                'ok' => false,
                'message' => 'No hay una caja del gimnasio abierta. Ábrela para registrar el pago, o deja la deuda abierta sin cobrar ahora.',
            ], 422);
        } catch (PDOException $e) {
            // UN FALLO DE LA BASE NO SE LE ENSEÑA AL MOSTRADOR. QueryException
            // hereda de PDOException y esta de RuntimeException: el catch de
            // abajo lo pintaba como un 422 con el SQL y sus valores en el
            // mensaje. Al log va entera, como cualquier fallo que llega al
            // manejador de Laravel —es lo que hace el resto de Caja—; al cliente,
            // un resultado incierto: el fallo también puede ocurrir DESPUÉS del
            // commit, al presentar el cobro o escribir la traza administrativa.
            // El CRM conserva la clave y el reintento devuelve el original.
            report($e);

            return response()->json([
                'ok' => false,
                'code' => 'charge_not_saved',
                'message' => 'No se pudo confirmar el cobro. Vuelve a intentarlo: si ya quedó registrado, no se cobrará dos veces.',
            ], 500);
        } catch (ReceivableException|RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'charge' => $cobro], 201);
    }

    /**
     * PATCH /api/admin/commissions/charges/{charge}/coverage — correr fechas.
     *
     * Para cuando el mes se pagó pero no se entrenó: una semana de parón, un
     * viaje. Cambia DESDE CUÁNDO cuenta y CUÁNTOS días dura, y nada más: el
     * dinero ya entró y no se vuelve a tocar.
     *
     * Va con `commissions.manage` y no con cobrar: alargar el tramo le alarga
     * al entrenador los días que puede entrar por el mismo dinero, y eso es
     * una decisión comercial, no mostrador.
     */
    public function moveCoverage(Request $request, TrainerCommissionCharge $charge, TrainerCommissions $servicio): JsonResponse
    {
        $data = $request->validate([
            'covers_from' => ['nullable', 'date_format:Y-m-d'],
            'cycle_days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'reason' => ['required', 'string', 'min:4', 'max:255'],
        ]);

        try {
            $resultado = $servicio->moveCoverage(
                $charge,
                isset($data['covers_from']) ? CarbonImmutable::parse($data['covers_from']) : null,
                isset($data['cycle_days']) ? (int) $data['cycle_days'] : null,
                $data['reason'],
                AdminActor::from($request),
            );
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        app(AuditTrail::class)->record($request, [
            'action' => 'update',
            'module' => 'Comisiones',
            'entity' => 'piso de entrenador',
            'entity_id' => (string) $charge->agreement_id,
            'target_name' => $charge->agreement?->trainer?->full_name,
            'summary' => 'Corrió el tramo del piso de '.$charge->periodLabel(),
            'metadata' => [
                // El cobro exacto: un mes puede tener uno anulado y el vigente,
                // y el histórico tiene que poner la corrección en el suyo.
                'charge_id' => $charge->id,
                'period' => $resultado['period'],
                'covers_from' => $resultado['covers_from'],
                'covers_to' => $resultado['covers_to'],
                'reason' => $data['reason'],
            ],
        ]);

        return response()->json(['ok' => true, 'charge' => $resultado]);
    }

    /**
     * POST /api/admin/commissions/charges/{charge}/cancel — el mes no iba.
     *
     * Revierte el dinero si lo había y anula la deuda, las dos cosas con
     * motivo. No borra nada: queda el abono, queda su reverso y queda la
     * deuda anulada, que es lo que permite contestar «¿se le cobró octubre?»
     * con un «sí, y se anuló el día tal porque…».
     *
     * PERMISO APARTE (`commissions.cancel`). Quien se equivoca al cobrar no
     * debería poder deshacerlo sin que lo vea nadie: es la misma regla que
     * para anular un abono en Cuentas por cobrar.
     */
    public function cancelCharge(Request $request, TrainerCommissionCharge $charge, TrainerCommissions $servicio): JsonResponse
    {
        $data = $request->validate([
            // El motivo es obligatorio: una anulación sin explicación es un
            // agujero en el arqueo que nadie puede investigar después.
            'reason' => ['required', 'string', 'min:4', 'max:255'],
            // Solo la compensación documentada de una reclasificación lo envía.
            'reclassification_compensation' => ['sometimes', 'boolean'],
        ]);

        try {
            $resultado = $servicio->cancelCharge(
                $charge,
                $data['reason'],
                AdminActor::from($request),
                (bool) ($data['reclassification_compensation'] ?? false),
            );
        } catch (CorrectionException $e) {
            // Turno cerrado sin permiso de administrar la caja: se conservan su
            // 403 y su `code` (closed_shift_requires_manage), no un 422 genérico.
            return $e->render();
        } catch (ReceivableException|RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        app(AuditTrail::class)->record($request, [
            'action' => 'delete',
            'module' => 'Comisiones',
            'entity' => 'piso de entrenador',
            'entity_id' => (string) $charge->agreement_id,
            'target_name' => $charge->agreement?->trainer?->full_name,
            'summary' => 'Anuló el piso de '.$charge->periodLabel(),
            'metadata' => [
                'period' => $resultado['period'],
                'amount' => $resultado['amount'],
                'reason' => $data['reason'],
                'receivable_id' => $charge->receivable_id,
            ],
        ]);

        return response()->json(['ok' => true, 'charge' => $resultado]);
    }

    /** GET /api/admin/commissions/agreements/{agreement}/history */
    public function history(TrainerCommissionAgreement $agreement, TrainerCommissions $servicio): JsonResponse
    {
        return response()->json([
            'agreement' => $this->agreementArray($agreement->load(['trainer', 'member'])),
            'charges' => $servicio->history($agreement),
        ]);
    }

    /**
     * GET /api/admin/commissions/people — los entrenadores.
     *
     * Solo ellos. Los socios NO vienen aquí: son más de tres mil, y mandarlos
     * todos para que el navegador pinte un desplegable con tres mil opciones
     * es una descarga grande para un problema que no se resuelve —nadie
     * encuentra a nadie en una lista así—. Los socios se buscan.
     */
    public function people(): JsonResponse
    {
        return response()->json([
            'trainers' => Trainer::query()
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'document', 'status', 'main_specialty'])
                ->map(fn (Trainer $t) => [
                    'id' => $t->id,
                    'name' => $t->full_name,
                    'document' => $t->document,
                    'specialty' => $t->main_specialty,
                    'active' => $t->status === 'active',
                ]),
        ]);
    }

    /**
     * GET /api/admin/commissions/members?q= — buscar al cliente.
     *
     * Por nombre o por documento, que es como se busca a alguien que está
     * delante: o se sabe cómo se llama, o se tiene su cédula en la mano.
     *
     * Sin término no se devuelve nada. Es a propósito: una lista «de muestra»
     * invita a elegir de ella, y en tres mil socios la muestra casi nunca
     * contiene a quien se busca.
     */
    public function members(Request $request): JsonResponse
    {
        $termino = trim((string) $request->input('q', ''));

        if (mb_strlen($termino) < 2) {
            return response()->json(['data' => [], 'hint' => 'Escribe al menos dos letras o el documento.']);
        }

        $driver = Member::query()->getConnection()->getDriverName();
        // `ilike` en PostgreSQL —allí LIKE distingue mayúsculas—; en SQLite y
        // MySQL el collation por defecto ya es insensible.
        $operador = $driver === 'pgsql' ? 'ilike' : 'like';
        $patron = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $termino).'%';

        $socios = Member::query()
            ->where(function ($q) use ($operador, $patron): void {
                $q->where('full_name', $operador, $patron)
                    ->orWhere('document_number', $operador, $patron);
            })
            ->orderBy('full_name')
            ->limit(25)
            ->get(['id', 'full_name', 'document_number', 'status'])
            ->map(fn (Member $m) => [
                'id' => $m->id,
                'name' => $m->full_name,
                'document' => $m->document_number,
                'status' => $m->status,
            ]);

        return response()->json(['data' => $socios]);
    }

    // ────────────────────────────────────────────────────────────────────────

    /** El mes sobre el que se trabaja. Sin decir nada, el actual. */
    private function period(Request $request): CarbonImmutable
    {
        $pedido = (string) $request->input('period', '');

        if (preg_match('/^\d{4}-\d{2}$/', $pedido)) {
            return CarbonImmutable::parse($pedido.'-01')->startOfMonth();
        }

        return CarbonImmutable::now()->startOfMonth();
    }

    /** @return array<string, mixed> */
    private function agreementArray(TrainerCommissionAgreement $a): array
    {
        return [
            'id' => $a->id,
            'trainer' => ['id' => $a->trainer_id, 'name' => $a->trainer?->full_name],
            'member' => ['id' => $a->member_id, 'name' => $a->member?->full_name],
            'amount' => (float) $a->amount,
            'cycle_days' => (int) ($a->cycle_days ?? TrainerCommissions::DEFAULT_CYCLE_DAYS),
            'payer' => $a->payer,
            'payer_label' => $a->payerLabel(),
            'blocks_app' => (bool) $a->blocks_app,
            'active' => (bool) $a->active,
            'starts_on' => $a->starts_on?->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'notes' => $a->notes,
            'by' => $a->created_by_name,
            'ended_at' => $a->ended_at?->toIso8601String(),
            'ended_by' => $a->ended_by_name,
        ];
    }

    private function audit(Request $request, TrainerCommissionAgreement $a, string $action, string $resumen): void
    {
        app(AuditTrail::class)->record($request, [
            'action' => $action,
            'module' => 'Comisiones',
            'entity' => 'piso de entrenador',
            'entity_id' => (string) $a->id,
            'target_name' => $a->trainer?->full_name,
            'summary' => $resumen,
            'metadata' => [
                'trainer_id' => $a->trainer_id,
                'member_id' => $a->member_id,
                'amount' => (float) $a->amount,
                'payer' => $a->payer,
            ],
        ]);
    }
}
