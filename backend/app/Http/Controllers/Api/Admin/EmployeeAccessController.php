<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\WorkforceException;
use App\Http\Controllers\Concerns\ValidatesListSizesFirst;
use App\Http\Controllers\Controller;
use App\Models\EmployeeAccess;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Audit\AuditTrail;
use App\Services\Membership\MembershipAccess;
use App\Services\Membership\PlanAccessRules;
use App\Services\Workforce\EmployeeRegistration;
use App\Support\Access\AdminActor;
use App\Support\Access\CrmPermission;
use App\Support\Workforce\Positions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * EL ACCESO DE UN EMPLEADO: entrar a entrenar sin comprarse un plan.
 *
 * Hasta ahora, para que un empleado pudiera usar el gimnasio había que
 * venderle una membresía. Eso es un cobro que nadie cobró —entra en las cifras
 * como si alguien hubiera pagado— y no se acaba cuando se acaba el trabajo: el
 * día que renuncia sigue con su plan vigente hasta que alguien se acuerda de
 * quitárselo.
 *
 * Aquí el permiso es lo que es: laboral. Se enciende, se apaga, y tiene las
 * mismas horas y días que las horas valle de los planes, porque lo normal es
 * que el empleado entrene fuera de su turno.
 *
 * TIENE SU PROPIO PERMISO (`members.staff`). Conceder entrada gratuita no es
 * editar una ficha: es regalar lo que el gimnasio vende, igual que
 * `members.adjust`, y por eso no lo trae recepción de fábrica.
 *
 * DESDE EL 2026-12-08 UNA PUERTA NUEVA SOLO NACE AL REGISTRAR AL EMPLEADO
 * (`register`, contrato §7.6): así queda también en Personal, el kiosco y
 * Supervisión. Las filas de antes («heredadas», sin `identity_id`) se editan
 * y se retiran exactamente como hasta ahora; las VINCULADAS siguen a su perfil
 * laboral ({@see EmployeeRegistration}).
 */
class EmployeeAccessController extends Controller
{
    use ValidatesListSizesFirst;

    public function __construct(
        private readonly EmployeeRegistration $registration,
    ) {}

    /** GET /api/users/{user}/employee-access */
    public function show(Request $request, User $user): JsonResponse
    {
        return response()->json($this->payload($request, $user));
    }

    /**
     * POST /api/users/{user}/employee-registration — registrarla como empleada:
     * su perfil en Personal y su puerta vinculada, de una vez (§7.6.4).
     */
    public function register(Request $request, User $user): JsonResponse
    {
        // Antes de leer nada: registrar es también dar de alta en Personal, y
        // la respuesta trae la ficha del socio (nombre, plan, puerta), la misma
        // del GET, que pide ver socios (revisión de API, MENOR-1). En este
        // orden: quien ya recibía el 403 de personal lo sigue recibiendo.
        $admin = AdminActor::from($request);
        if (! CrmPermission::allows($admin, 'workforce.manage')) {
            throw WorkforceException::forbidden('workforce.manage', 'Registrar empleados pide además el permiso de administrar personal.');
        }
        if (! CrmPermission::allows($admin, 'members.view')) {
            throw WorkforceException::forbidden('members.view', 'Registrar empleados pide además el permiso de ver socios.');
        }
        $data = $this->validateListSizesFirst($request, [
            // Mismas reglas que el alta de Personal; obligatorios solo si hay
            // que crear el perfil (lo decide el servicio).
            'positions' => ['nullable', 'array', 'max:'.count(Positions::staffKeys())],
            'positions.*' => ['string', Rule::in(Positions::staffKeys())],
            'identity_id' => ['nullable', 'uuid'],
            'employee_access' => ['nullable', 'array'],
        ] + EmployeeRegistration::accessRules());

        // El bloque tal cual llegó (ya validado): se aplican SOLO los campos
        // que trae, y `{}` no desaparece como lo haría de lo validado.
        $door = $request->input('employee_access');
        $out = $this->registration->registerFromMember($user, $data, is_array($door) ? $door : null, $request);

        return response()->json([
            'ok' => true,
            'result' => $out['result'],
            'identity_id' => $out['identity']->uuid,
        ] + $this->payload($request, $user->refresh()), $out['result'] === EmployeeRegistration::RESULT_CREATED ? 201 : 200);
    }

    /**
     * PUT /api/users/{user}/employee-access — lo crea o lo actualiza.
     *
     * Un solo verbo para las dos cosas: desde el mostrador no se distingue
     * «darle acceso» de «cambiarle la franja», y partirlo en dos rutas solo
     * obligaría al CRM a saber si la fila ya existía.
     */
    public function store(Request $request, User $user): JsonResponse
    {
        // Primero el tamaño de cada lista y después cada día y cada franja
        // (M-2, Hito 7 de ULTRON STUDIO): el comodín se expande sobre todos los
        // elementos antes de mirar el tope; 10 000 franjas tardaban 15,6 s.
        $data = $this->validateListSizesFirst($request, [
            'position' => ['nullable', 'string', 'max:60'],
            'active' => ['nullable', 'boolean'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:255'],
            // Mismo formato que las reglas de un plan: los normaliza
            // PlanAccessRules, que es quien después las va a aplicar.
            'access_days' => ['nullable', 'array', 'max:7'],
            'access_days.*' => ['integer', 'between:0,7'],
            'access_windows' => ['nullable', 'array', 'max:'.PlanAccessRules::MAX_WINDOWS],
            'access_windows.*.from' => ['required', 'string', 'max:5'],
            'access_windows.*.to' => ['required', 'string', 'max:5'],
            'access_windows.*.label' => ['nullable', 'string', 'max:40'],
        ]);

        $existia = EmployeeAccess::where('user_id', $user->id)->first();

        // Una puerta nueva ya no nace aquí: solo al registrar al empleado, para
        // que no vuelva a haber una puerta sin Personal (caso Angie, §7.6.6).
        if ($existia === null) {
            throw WorkforceException::employeeRegistrationRequired();
        }

        // La rama (heredada o vinculada) se decide con la fila BLOQUEADA y se
        // escribe sobre ella, nunca sobre la leída arriba: un registro pudo
        // vincularla entre medias (revisión de API, carrera PUT/DELETE), y una
        // puerta vinculada no recibe el cargo a mano (I5) ni se apaga sin la
        // baja laboral (I3). Solo la fila del acceso, que es el ÚLTIMO cerrojo
        // del orden de §4.2: quien bloquea identidad → perfil → acceso nos
        // espera, y con ella tomada no esperamos ningún otro cerrojo.
        DB::transaction(function () use ($request, $user, $existia, $data): void {
            $empleo = EmployeeAccess::query()->whereKey($existia->getKey())->lockForUpdate()->firstOrFail();
            if ($empleo->identity_id !== null) {
                $this->storeLinked($request, $user, $empleo, $data);

                return;
            }

            // Fila heredada (sin vincular): exactamente como hasta ahora.
            $actor = AdminActor::from($request);
            $activo = (bool) ($data['active'] ?? true);

            $dias = PlanAccessRules::normalizeDays($data['access_days'] ?? null);
            $franjas = PlanAccessRules::normalizeWindows($data['access_windows'] ?? null);

            $empleo->fill([
                'position' => $data['position'] ?? null,
                'active' => $activo,
                'starts_on' => $data['starts_on'] ?? null,
                'ends_on' => $data['ends_on'] ?? null,
                // Vacío se guarda como null y no como []: así la columna dice «sin
                // restricción» y no «una lista vacía de días permitidos», que es la
                // forma de dejar a alguien encerrado fuera por un formulario.
                'access_days' => $dias === [] ? null : $dias,
                'access_windows' => $franjas === [] ? null : $franjas,
                'note' => $data['note'] ?? null,
                // Quién lo dio se escribe la primera vez y no se pisa después: la
                // pregunta que importa es quién abrió esta puerta.
                'granted_by' => $empleo->granted_by ?? $actor?->id,
                'granted_by_name' => $empleo->granted_by_name ?? $actor?->name,
                // Reactivar limpia el corte anterior; apagarlo lo firma.
                'revoked_at' => $activo ? null : ($empleo->revoked_at ?? now()),
                'revoked_by_name' => $activo ? null : ($empleo->revoked_by_name ?? $actor?->name),
            ])->save();

            $this->audit($request, $user, $empleo, 'update');
        });

        return response()->json($this->payload($request, $user->refresh()));
    }

    /**
     * PUT sobre una puerta VINCULADA (§7.6.6), con la fila ya BLOQUEADA y dentro
     * de la transacción de store(). Los campos de puerta como siempre; el cargo
     * lo escribe el servidor (I5) y el interruptor sigue al perfil laboral:
     *  · `active` ausente se conserva (un formulario que no lo manda no reabre
     *    la puerta de quien está de baja);
     *  · apagarla con el perfil de personal activo es la baja laboral → 409;
     *  · encenderla con el perfil de personal inactivo es darle entrada a quien
     *    ya no trabaja aquí → 409, se registra.
     * Un entrenador sin perfil de personal la apaga libremente (para él es solo
     * la puerta, D4), pero encenderla pide al entrenador ACTIVO: de baja → 409
     * `trainer_inactive` (decisión 7, I3). Sin perfil de personal ni de
     * entrenador no hay perfil al que seguir: encenderla también pide registrar.
     *
     * @param  array<string, mixed>  $data
     */
    private function storeLinked(Request $request, User $user, EmployeeAccess $empleo, array $data): void
    {
        $activo = isset($data['active']) ? (bool) $data['active'] : null;
        $dias = PlanAccessRules::normalizeDays($data['access_days'] ?? null);
        $franjas = PlanAccessRules::normalizeWindows($data['access_windows'] ?? null);

        // El perfil se lee sin bloquearlo: el PATCH de Personal bloquea perfil →
        // acceso, así que leerlo con el acceso ya tomado no forma ciclo.
        $staff = StaffProfile::query()->where('identity_id', $empleo->identity_id)->first();
        if ($activo === false && $staff?->isActive()) {
            throw WorkforceException::employeeOffboardingRequired();
        }
        if ($activo === true) {
            if ($staff !== null) {
                if (! $staff->isActive()) {
                    throw WorkforceException::employeeRegistrationRequired();
                }
            } else {
                $entrenadores = Trainer::query()->where('identity_id', $empleo->identity_id)->get();
                if ($entrenadores->isEmpty()) {
                    throw WorkforceException::employeeRegistrationRequired();
                }
                if (! $entrenadores->contains(fn (Trainer $t): bool => $t->isActive())) {
                    throw WorkforceException::trainerInactive();
                }
            }
        }

        $cambios = [
            'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null,
            'access_days' => $dias === [] ? null : $dias,
            'access_windows' => $franjas === [] ? null : $franjas,
            'note' => $data['note'] ?? null,
        ];
        if ($activo === true) {
            $cambios += ['active' => true, 'revoked_at' => null, 'revoked_by_name' => null];
        } elseif ($activo === false && $empleo->active) {
            $cambios += ['active' => false, 'revoked_at' => now(), 'revoked_by_name' => AdminActor::name($request)];
        }
        $empleo->fill($cambios)->save();

        $this->audit($request, $user, $empleo, 'update');
    }

    /**
     * DELETE /api/users/{user}/employee-access — renunció.
     *
     * NO borra la fila: la apaga y la firma. «¿Desde cuándo y hasta cuándo
     * entró esta persona gratis?» es una pregunta que alguien va a hacer, y
     * borrar el registro es quedarse sin respuesta.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $existia = EmployeeAccess::where('user_id', $user->id)->first();

        if (! $existia) {
            return response()->json(['ok' => false, 'message' => 'Esta persona no tiene acceso de empleado.'], 404);
        }

        // Como en store(): la rama se decide con la fila BLOQUEADA (un registro
        // pudo vincularla entre medias) y se apaga esa, no la leída arriba.
        [$esBaja, $empleo] = DB::transaction(function () use ($request, $user, $existia): array {
            $empleo = EmployeeAccess::query()->whereKey($existia->getKey())->lockForUpdate()->firstOrFail();

            // La puerta vinculada de alguien ACTIVO en Personal: apagarla es la
            // baja laboral, con su permiso y su confirmación (§7.6.6). Se hace
            // abajo, fuera de este cerrojo.
            if ($this->registration->isOffboarding($empleo)) {
                return [true, $empleo];
            }

            // Heredada, o vinculada sin perfil de personal activo: como hasta ahora.
            $actor = AdminActor::from($request);
            $empleo->update([
                'active' => false,
                'revoked_at' => now(),
                'revoked_by_name' => $actor?->name,
            ]);

            $this->audit($request, $user, $empleo, 'delete');

            return [false, $empleo];
        });

        if ($esBaja) {
            // La baja bloquea identidad → entrenadores → perfil → acceso (§4.2)
            // y vuelve a comprobarlo todo dentro: no puede empezar con el acceso
            // ya tomado, por eso va después de soltarlo.
            $out = $this->registration->offboardFromMember($user, $empleo, $request->boolean('confirm_offboarding'), $request);

            return response()->json(['ok' => true, 'result' => $out['result']] + $this->payload($request, $user->refresh()));
        }

        return response()->json(['ok' => true, 'result' => EmployeeRegistration::RESULT_REVOKED] + $this->payload($request, $user->refresh()));
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, User $user): array
    {
        $admin = AdminActor::from($request);

        return [
            'member' => ['id' => $user->id, 'name' => $user->name, 'plan' => $user->plan],
            'access' => app(MembershipAccess::class)->state($user),
            'weekdays' => collect(PlanAccessRules::DAY_NAMES)
                ->map(fn (string $nombre, int $iso) => ['iso' => $iso, 'name' => $nombre])
                ->values(),
            // Su situación en Personal (§7.6.3): solo para quien ve Personal.
            'workforce' => CrmPermission::allows($admin, 'workforce.view')
                ? $this->registration->situation($user, $admin)
                : null,
        ];
    }

    private function audit(Request $request, User $user, EmployeeAccess $empleo, string $action): void
    {
        $resumen = match ($action) {
            'create' => 'Dio acceso de empleado',
            'delete' => 'Retiró el acceso de empleado',
            default => $empleo->active ? 'Cambió el acceso de empleado' : 'Desactivó el acceso de empleado',
        };

        app(AuditTrail::class)->record($request, [
            'action' => $action === 'create' ? 'create' : 'update',
            'module' => 'Miembros',
            'entity' => 'acceso de empleado',
            'entity_id' => (string) $user->id,
            'target_name' => $user->name,
            'summary' => $resumen,
            'metadata' => array_filter([
                'position' => $empleo->position,
                'active' => $empleo->active,
                'starts_on' => $empleo->starts_on?->toDateString(),
                'ends_on' => $empleo->ends_on?->toDateString(),
                'days' => $empleo->access_days,
                'windows' => $empleo->access_windows,
                'note' => $empleo->note,
            ], fn ($v) => $v !== null && $v !== []),
        ]);
    }
}
