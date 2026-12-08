<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\WorkforceException;
use App\Http\Controllers\Concerns\ValidatesListSizesFirst;
use App\Http\Controllers\Controller;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\Workday;
use App\Models\WorkforceAuthorizationCode;
use App\Services\Audit\AuditTrail;
use App\Services\Identity\IdentityLinkService;
use App\Services\Workforce\AuthorizationCodeService;
use App\Services\Workforce\EmployeeDirectory;
use App\Services\Workforce\EmployeeProfile;
use App\Services\Workforce\EmployeeRegistration;
use App\Services\Workforce\FaceReferenceService;
use App\Services\Workforce\StaffRecord;
use App\Services\Workforce\WorkforceEvents;
use App\Support\Access\AdminActor;
use App\Support\Access\CrmPermission;
use App\Support\Workforce\Positions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Personal (CRM, pestaña «Personal y biometría»). Contrato §7.2.
 *
 * Una persona, una identidad: el alta de personal ENLAZA con la identidad del
 * documento si ya existe (un socio que empieza a trabajar aquí, un entrenador
 * que además atiende recepción), nunca crea otra. Desde la ficha unificada el
 * CRM comprueba antes (`lookup`) y confirma con `identity_id` a quién vio; el
 * alta sin esa confirmación sigue funcionando como siempre. El alta NUNCA toca
 * la ficha de socio: vincularla exige el código SMS del socio
 * ({@see WorkforceMemberLinkController}).
 *
 * Desde el 2026-12-08 el alta trae además los bloques `member` y
 * `employee_access` y da también la puerta de Miembros, creando la ficha de
 * socio si no existe ({@see EmployeeRegistration}, contrato §7.6.5). Sin ellos
 * es el alta de siempre, deprecada. Con o sin ellos, a un entrenador ya no se
 * le «suma» un perfil de personal.
 */
class WorkforceStaffController extends Controller
{
    use ValidatesListSizesFirst;

    public function __construct(
        private readonly EmployeeDirectory $directory,
        private readonly FaceReferenceService $faces,
        private readonly IdentityLinkService $identities,
        private readonly AuthorizationCodeService $codes,
        private readonly WorkforceEvents $events,
        private readonly AuditTrail $auditTrail,
        private readonly StaffRecord $records,
        private readonly EmployeeRegistration $registration,
    ) {}

    public function positions(): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => Positions::toArray()]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:80'],
            'position' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);

        $search = mb_strtolower(trim((string) ($data['search'] ?? '')));
        $open = Workday::query()->open()->pluck('clock_in_at', 'identity_id');
        // Quién tiene su acceso de empleado vinculado: una consulta por listado.
        $linked = EmployeeAccess::query()->whereNotNull('identity_id')->pluck('identity_id')->flip();

        $rows = $this->directory->everyone()
            ->filter(fn (EmployeeProfile $p) => $search === '' || str_contains(mb_strtolower($p->fullName), $search)
                || str_contains((string) $p->identity->document_normalized, $search))
            ->filter(fn (EmployeeProfile $p) => empty($data['position']) || in_array($data['position'], $p->positions, true))
            ->filter(fn (EmployeeProfile $p) => empty($data['status']) || ($data['status'] === 'active') === $p->isActive())
            ->sortBy(fn (EmployeeProfile $p) => mb_strtolower($p->fullName))
            ->map(fn (EmployeeProfile $p) => $this->row($p, $open[$p->identity->getKey()] ?? null, isset($linked[$p->identity->getKey()])))
            ->values();

        return response()->json(['ok' => true, 'data' => $rows]);
    }

    /**
     * La ficha de una persona: la fila del listado más sus perfiles, su jornada
     * y —con `members.view`— su ficha de socio. Contrato §7.2.
     */
    public function show(Request $request, string $identity): JsonResponse
    {
        $person = $this->records->resolve($identity);
        $admin = AdminActor::from($request);

        return response()->json(['ok' => true, 'data' => $this->records->record(
            $person,
            withPhone: CrmPermission::allows($admin, 'workforce.manage'),
            withMember: CrmPermission::allows($admin, 'members.view'),
        )]);
    }

    /**
     * Comprobación previa del alta: ¿esta persona ya existe como personal,
     * entrenador o socio? POST para que el documento no quede en la URL ni en
     * los logs de acceso. Solo lee: no crea identidades.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'document' => ['required', 'string', 'min:4', 'max:30'],
        ]);

        return response()->json(['ok' => true, 'data' => $this->records->lookup(
            $data['document'],
            withMember: CrmPermission::allows(AdminActor::from($request), 'members.view'),
        )]);
    }

    public function store(Request $request): JsonResponse
    {
        // Primero el tamaño de `positions` y después cada cargo (M-2, Hito 7 de
        // ULTRON STUDIO): sin tope, 10 000 cargos tardaban 61 s en llegar al
        // 422. El tope es el catálogo: el CRM marca casillas de los cargos de
        // personal, sin repetir, así que nunca envía más.
        $data = $this->validateListSizesFirst($request, [
            'full_name' => ['required', 'string', 'min:3', 'max:160'],
            'document' => ['required', 'string', 'min:4', 'max:30'],
            'phone' => ['nullable', 'string', 'max:40'],
            'positions' => ['required', 'array', 'min:1', 'max:'.count(Positions::staffKeys())],
            'positions.*' => ['string', Rule::in(Positions::staffKeys())],
            // Confirmación de la comprobación previa (`lookup`): la persona que
            // se vio en pantalla. Opcional: sin ella, el alta de siempre.
            'identity_id' => ['nullable', 'uuid'],
            // Registro unificado (§7.6.5): la ficha de socio confirmada y la
            // puerta. Sin `employee_access`, el alta de siempre (deprecada).
            'member' => ['nullable', 'array'],
            'employee_access' => ['nullable', 'array'],
        ]);

        // Tal cual llegó: `{}` también es «con acceso» y de lo validado desaparece.
        $door = $request->input('employee_access');
        $member = [];
        if (is_array($door)) {
            // Dar la puerta de Miembros pide lo mismo que darla en Miembros.
            $admin = AdminActor::from($request);
            if (! CrmPermission::allows($admin, 'members.employee')) {
                throw WorkforceException::forbidden('members.employee', 'Dar el acceso de empleado pide además el permiso de acceso de empleado de Miembros.');
            }
            if (! CrmPermission::allows($admin, 'members.view')) {
                throw WorkforceException::forbidden('members.view', 'Dar el acceso de empleado pide además el permiso de ver socios.');
            }
            $member = (array) ($this->validateListSizesFirst($request, [
                'member.user_id' => ['nullable', 'integer'],
                'member.birth_date' => ['nullable', 'string', 'max:20'],
                'member.email' => ['nullable', 'email', 'max:255'],
            ] + EmployeeRegistration::accessRules())['member'] ?? []);
        }

        $identity = $this->identities->findByDocument($data['document']);
        if (! empty($data['identity_id']) && ($identity === null || $identity->uuid !== $data['identity_id'])) {
            // El documento tiene que seguir siendo de quien se comprobó. Si ya
            // no hay identidad o es otra, no se crea nada: quien da el alta
            // vuelve a comprobar en vez de enlazar con alguien que no vio.
            throw WorkforceException::identityMismatch();
        }
        if ($identity !== null && Trainer::query()->where('identity_id', $identity->getKey())->exists()) {
            // Un entrenador ya tiene su ficha laboral: el cargo de personal ya no
            // «se suma» (§7.6.5). Su puerta se da en Miembros.
            throw WorkforceException::trainerProfileExists();
        }
        if ($identity !== null && StaffProfile::query()->where('identity_id', $identity->getKey())->exists()) {
            throw WorkforceException::staffProfileExists();
        }

        if (is_array($door)) {
            $out = $this->registration->registerFromStaffForm($data, $member, $door, $request);
            $person = $this->directory->profile($out['profile']->identity()->firstOrFail());

            return response()->json(['ok' => true, 'data' => $this->row($person, null), 'registration' => [
                'result' => EmployeeRegistration::RESULT_CREATED,
                'user_id' => $out['user']->id,
                'member_created' => $out['member_created'],
                'access' => EmployeeRegistration::LINK_LINKED,
            ]], 201);
        }

        // Fuera de la transacción: ante dos altas a la vez, `ensureIdentity`
        // relee la identidad ganadora, y en PostgreSQL esa relectura falla
        // dentro de una transacción ya abortada por la violación de unicidad.
        $identity ??= $this->identities->ensureIdentity($data['document'], $data['phone'] ?? null);

        try {
            $profile = DB::transaction(fn (): StaffProfile => $this->createProfile($identity, $data, $request));
        } catch (UniqueConstraintViolationException) {
            // La otra alta simultánea de la misma persona ganó.
            throw WorkforceException::staffProfileExists();
        }

        $person = $this->directory->profile($profile->identity()->firstOrFail());

        return response()->json(['ok' => true, 'data' => $this->row($person, null), 'registration' => null], 201);
    }

    /** @param  array<string, mixed>  $data */
    private function createProfile(Identity $identity, array $data, Request $request): StaffProfile
    {
        // identidad → entrenadores → perfil, el orden y el cerrojo de todos los
        // caminos (EmployeeRegistration::ROW_MUTEX). Serializa dos altas o
        // registros de la MISMA persona, y un entrenador ya confirmado se ve
        // aquí y no recibe perfil de personal. NO impide que Entrenadores le
        // vincule un perfil de entrenador A LA VEZ: `attachTrainer`
        // (IdentityLinkService) no bloquea la identidad (`trainers.identity_id`
        // no tiene FK hacia ella) ni mira Personal. Riesgo residual previo,
        // aceptado por el lead (0 casos en producción).
        Identity::query()->whereKey($identity->getKey())->lock(EmployeeRegistration::ROW_MUTEX)->first();
        if (Trainer::query()->where('identity_id', $identity->getKey())->lock(EmployeeRegistration::ROW_MUTEX)->first() !== null) {
            throw WorkforceException::trainerProfileExists();
        }
        if (StaffProfile::query()->where('identity_id', $identity->getKey())->exists()) {
            throw WorkforceException::staffProfileExists();
        }

        return $this->registration->createStaffProfile($identity, (string) $data['full_name'], $data['phone'] ?? null, $data['positions'], $request);
    }

    public function update(Request $request, string $identity): JsonResponse
    {
        // Como en el alta: primero el tamaño de `positions` (M-2, Hito 7).
        $data = $this->validateListSizesFirst($request, [
            'full_name' => ['sometimes', 'string', 'min:3', 'max:160'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'positions' => ['sometimes', 'array', 'min:1', 'max:'.count(Positions::staffKeys())],
            'positions.*' => ['string', Rule::in(Positions::staffKeys())],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);
        $person = Identity::query()->where('uuid', $identity)->firstOrFail();
        // Sin perfil en Personal, el 404 de siempre, sin abrir la transacción.
        $found = StaffProfile::query()->where('identity_id', $person->getKey())->firstOrFail();

        DB::transaction(function () use ($data, $found, $person, $request): void {
            // Se decide y se escribe con el perfil BLOQUEADO (revisión de API,
            // IMPORTANTE-1, punto 4): la lectura de arriba no ve una baja
            // confirmada entre medias. Es el primer cerrojo de la transacción,
            // donde antes lo tomaba el UPDATE: perfil → puerta (los observers),
            // el orden de siempre.
            $profile = StaffProfile::query()->whereKey($found->getKey())->lockForUpdate()->firstOrFail();

            // Reactivar a quien tiene su puerta vinculada se la devuelve: eso es dar
            // entrada gratuita y pide su permiso (§7.6.8). Desactivar no: quitar no
            // es regalar. Antes de escribir nada: el 403 solo suelta el cerrojo.
            if (($data['status'] ?? null) === StaffProfile::STATUS_ACTIVE && ! $profile->isActive()
                && EmployeeAccess::query()->where('identity_id', $person->getKey())->where('source', 'manual')->exists()
                && ! CrmPermission::allows(AdminActor::from($request), 'members.employee')) {
                throw WorkforceException::forbidden('members.employee', 'Reactivarla le devuelve su acceso de empleado: pide además el permiso de acceso de empleado de Miembros.');
            }

            $changes = array_intersect_key($data, array_flip(['full_name', 'phone', 'positions', 'status']));
            if (isset($changes['positions'])) {
                $changes['positions'] = array_values(array_unique($changes['positions']));
            }
            if (($changes['status'] ?? null) === StaffProfile::STATUS_INACTIVE && $profile->isActive()) {
                $changes['deactivated_at'] = now();
            }
            if (($changes['status'] ?? null) === StaffProfile::STATUS_ACTIVE) {
                $changes['deactivated_at'] = null;
            }
            $before = $profile->getOriginal();
            // El observer revoca y borra la plantilla si la persona ya no
            // conserva ningún perfil activo.
            $profile->fill($changes)->save();

            $reason = ($changes['status'] ?? null) === StaffProfile::STATUS_INACTIVE ? 'deactivated' : 'updated';
            $this->events->publish(WorkforceEvents::STAFF_UPDATED, $reason, (string) $person->uuid, WorkforceEvents::SOURCE_CRM);
            $this->auditTrail->record($request, [
                'action' => isset($changes['status']) ? 'status' : 'update',
                'module' => 'workforce',
                'entity' => 'staff_profile',
                'entity_id' => $profile->uuid,
                'target_name' => $profile->full_name,
                'summary' => 'Editó una persona del personal',
                'changes' => $this->auditTrail->changesOf($profile, $before, ['full_name', 'positions', 'status']),
            ]);
        });

        $open = Workday::query()->open()->where('identity_id', $person->getKey())->value('clock_in_at');

        return response()->json(['ok' => true, 'data' => $this->row($this->directory->profile($person), $open)]);
    }

    /** Código de respaldo para UNA operación sin rostro (la cámara falló). */
    public function fallbackCode(Request $request, string $identity): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', 'in:workday,class'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        // Un código de clases abre también el portal del entrenador (sus socios):
        // emitirlo es suplantar a un entrenador, así que exige además
        // `trainers.manage`, no solo gestionar personal (revisión 2026-10-11, F5).
        // No se emite un código que el servidor va a rechazar (las clases se
        // operan con rostro): el 19-10-2026 se emitían para «iniciar clase».
        if ($data['purpose'] === 'class' && ! (bool) config('workforce.classes.fallback_code', false)) {
            throw WorkforceException::classFallbackDisabled();
        }
        if ($data['purpose'] === 'class' && ! CrmPermission::allows(AdminActor::from($request), 'trainers.manage')) {
            return response()->json([
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'Generar un código de clases exige además el permiso de administrar entrenadores.',
                'required_permission' => 'trainers.manage',
            ], 403);
        }
        $person = Identity::query()->where('uuid', $identity)->firstOrFail();
        if (! $this->directory->profile($person)->isActive()) {
            throw WorkforceException::employeeNotFound();
        }

        $purpose = $data['purpose'] === 'workday' ? WorkforceAuthorizationCode::PURPOSE_FALLBACK_WORKDAY : WorkforceAuthorizationCode::PURPOSE_FALLBACK_CLASS;
        $issued = $this->codes->issue($person, $purpose, $data['reason'], AdminActor::id($request), AdminActor::label($request));

        $this->faces->audit(FaceReferenceService::EVENT_CODE_ISSUED, null, [
            'identity_id' => $person->getKey(),
            'purpose' => $purpose,
            'reason' => $data['reason'],
            'by' => AdminActor::label($request),
        ], $request, AdminActor::id($request));
        $this->auditTrail->record($request, [
            'action' => 'create',
            'module' => 'workforce',
            'entity' => 'authorization_code',
            'entity_id' => (string) $issued['model']->getKey(),
            'summary' => 'Generó un código de respaldo ('.$data['purpose'].')',
            'metadata' => ['purpose' => $purpose, 'identity' => $person->uuid],
        ]);

        return response()->json([
            'ok' => true,
            'code' => $issued['code'],
            'expires_at' => $issued['model']->expires_at->toIso8601String(),
            'purpose' => $data['purpose'],
        ], 201);
    }

    /** La fila la arma {@see StaffRecord}: la misma para el listado y la ficha. */
    private function row(EmployeeProfile $p, mixed $openSince, ?bool $accessLinked = null): array
    {
        return $this->records->row($p, $openSince, CrmPermission::allows(AdminActor::from(request()), 'workforce.manage'), $accessLinked);
    }
}
