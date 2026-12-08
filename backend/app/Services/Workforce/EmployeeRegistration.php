<?php

namespace App\Services\Workforce;

use App\Exceptions\WorkforceException;
use App\Http\Controllers\Api\Admin\EmployeeAccessController;
use App\Http\Controllers\Api\Admin\WorkforceStaffController;
use App\Models\Admin;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\TrainerRole;
use App\Models\User;
use App\Models\Workday;
use App\Models\WorkforcePin;
use App\Services\Audit\AuditTrail;
use App\Services\Identity\IdentityLinkService;
use App\Services\Members\MemberAccountCreator;
use App\Services\Members\MemberRecordResolver;
use App\Services\Membership\PlanAccessRules;
use App\Services\NotificationService;
use App\Support\Access\AdminActor;
use App\Support\Access\CrmPermission;
use App\Support\DocumentNormalizer;
use App\Support\Workforce\Positions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * UN EMPLEADO SE REGISTRA UNA VEZ (contrato §7.6, DISENO §10c).
 *
 * Hasta el 2026-12-08 había dos altas que no se conocían: «Acceso de empleado»
 * en Miembros abría la puerta del gimnasio y «Agregar personal» en Personal
 * daba el perfil laboral (kiosco, jornada, Supervisión). Angie recibió solo la
 * primera y el kiosco no la conocía. Este servicio es la única forma de que
 * nazcan juntas: la identidad (por documento), el perfil de personal y la
 * puerta VINCULADA (`employee_accesses.identity_id`), entre por la pantalla
 * que entre ({@see EmployeeAccessController}, {@see WorkforceStaffController}).
 *
 * Reglas que no se negocian:
 *  · todo rechazo (403, 422, 409) sale ANTES de escribir, tampoco una
 *    identidad; la identidad se crea FUERA de la transacción (PostgreSQL:
 *    {@see IdentityLinkService::ensureIdentity()} relee la ganadora de una
 *    carrera y esa relectura no cabe en una transacción abortada);
 *  · dentro, el orden de bloqueo es siempre identidad → entrenadores →
 *    perfil de personal → ficha de socio → acceso, el mismo que siguen el
 *    PATCH de Personal y la baja de entrenadores (por el observer); identidad
 *    y entrenadores con {@see self::ROW_MUTEX}, no con `FOR UPDATE`;
 *  · un choque de unicidad (otra alta simultánea de la misma persona) se
 *    traduce FUERA de la transacción, cuando ya no queda nada a medias;
 *  · nunca escribe `members.identity_id`, el plan, `membership_*`, pagos ni
 *    `admins`. La ficha de socio solo se CREA (desde Personal, si no existe),
 *    con {@see MemberAccountCreator}, igual que el alta de Miembros;
 *  · un entrenador nunca recibe perfil de personal: su ficha laboral es la de
 *    Entrenadores y aquí solo recibe la puerta;
 *  · nunca elige entre dos fichas ni entre dos documentos
 *    ({@see MemberRecordResolver}).
 */
final class EmployeeRegistration
{
    public const RESULT_CREATED = 'created';

    public const RESULT_LINKED = 'linked';

    public const RESULT_REACTIVATED = 'reactivated';

    public const RESULT_ALREADY = 'already_registered';

    public const RESULT_OFFBOARDED = 'offboarded';

    public const RESULT_REVOKED = 'revoked';

    public const SITUATION_NONE = 'none';

    public const SITUATION_STAFF_ACTIVE = 'staff_active';

    public const SITUATION_STAFF_INACTIVE = 'staff_inactive';

    public const SITUATION_TRAINER_ACTIVE = 'trainer_active';

    public const SITUATION_TRAINER_INACTIVE = 'trainer_inactive';

    public const ACTION_REGISTER = 'register';

    public const ACTION_LINK = 'link';

    public const ACTION_REACTIVATE = 'reactivate';

    public const ACTION_TRAINER_ACCESS = 'trainer_access';

    public const ACTION_NONE = 'none';

    public const LINK_NONE = 'none';

    public const LINK_UNLINKED = 'unlinked';

    public const LINK_LINKED = 'linked';

    public const BLOCKED_COMMISSION = 'employee_access_commission';

    public const BLOCKED_ELSEWHERE = 'identity_access_elsewhere';

    public const BLOCKED_TRAINER_INACTIVE = 'trainer_inactive';

    /** Lo que pide registrar, además de ver la ficha (§7.6.8). */
    public const REGISTER_PERMISSIONS = ['workforce.manage', 'members.employee'];

    public const SOURCE_COMMISSION = 'commission';

    /**
     * El cerrojo de las filas de `identities` y `trainers` en PostgreSQL. Es un
     * MUTEX del registro, no una escritura: `FOR NO KEY UPDATE` choca consigo
     * mismo (dos registros de la misma persona siguen yendo de uno en uno) pero
     * NO con el `FOR KEY SHARE` que toma la comprobación de FK de cualquier
     * INSERT que apunte a esa fila. Con `FOR UPDATE`, el PATCH de Personal a
     * `inactive` (su observer marca la jornada abierta como incidencia e
     * inserta un `workday_event` con FK a la identidad) esperaba al registro
     * mientras el registro esperaba su perfil: interbloqueo 40P01 (revisión de
     * BD; repro en docs/asistencia-laboral/repro/). A `identities` la
     * referencian 13 claves foráneas (jornadas, eventos, PIN…) y a `trainers`
     * 10 (clases, valoraciones…). SQLite no tiene cerrojos de fila: allí no se
     * emite. Mismo criterio que `ValuationAgenda::ROW_MUTEX` (valoraciones).
     */
    public const ROW_MUTEX = 'for no key update';

    // Lo que se pierde con la baja laboral (§7.6.6), en este orden.
    public const CONSEQUENCE_NO_WORKDAY = 'Deja de poder registrar su jornada en la tablet.';

    public const CONSEQUENCE_FACE = 'Se borra su rostro registrado. No se puede recuperar: para volver necesitará un registro nuevo con autorización.';

    public const CONSEQUENCE_PIN = 'Se anula su PIN de la tablet.';

    public const CONSEQUENCE_OPEN_WORKDAY = 'Su jornada abierta queda como incidencia para que un administrador registre la salida.';

    public const CONSEQUENCE_ACCESS = 'Se retira su acceso de empleado al gimnasio.';

    public const CONSEQUENCE_MEMBERSHIP = 'Su membresía pagada, su plan y su cuenta del CRM no cambian.';

    public function __construct(
        private readonly IdentityLinkService $identities,
        private readonly MemberRecordResolver $records,
        private readonly MemberAccountCreator $accounts,
        private readonly EmployeeDirectory $directory,
        private readonly EmployeeAccessSync $sync,
        private readonly WorkforceEvents $events,
        private readonly AuditTrail $auditTrail,
        private readonly FaceReferenceService $faces,
        private readonly WorkforcePins $pins,
    ) {}

    /**
     * Los campos de la puerta, con las mismas reglas que el PUT de Miembros.
     *
     * @return array<string, list<mixed>>
     */
    public static function accessRules(string $prefix = 'employee_access.'): array
    {
        return [
            $prefix.'starts_on' => ['nullable', 'date_format:Y-m-d'],
            $prefix.'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$prefix.'starts_on'],
            $prefix.'note' => ['nullable', 'string', 'max:255'],
            $prefix.'access_days' => ['nullable', 'array', 'max:7'],
            $prefix.'access_days.*' => ['integer', 'between:0,7'],
            $prefix.'access_windows' => ['nullable', 'array', 'max:'.PlanAccessRules::MAX_WINDOWS],
            $prefix.'access_windows.*.from' => ['required', 'string', 'max:5'],
            $prefix.'access_windows.*.to' => ['required', 'string', 'max:5'],
            $prefix.'access_windows.*.label' => ['nullable', 'string', 'max:40'],
        ];
    }

    // ── Situación (solo lee) ────────────────────────────────────────────────

    /**
     * Bloque `workforce` de `GET users/{user}/employee-access` (§7.6.3).
     *
     * @return array<string, mixed>
     */
    public function situation(User $user, ?Admin $admin): array
    {
        $s = $this->assess($user);
        $missing = array_values(array_filter(
            self::REGISTER_PERMISSIONS,
            fn (string $permission): bool => ! CrmPermission::allows($admin, $permission),
        ));

        return [
            'situation' => $s['situation'],
            'access_link' => $s['access_link'],
            'identity_id' => $s['identity']?->uuid,
            'full_name' => ($s['staff']?->full_name ?: $s['trainer']?->full_name) ?: null,
            'positions' => $this->describe($this->positionKeys($s['staff'], $s['trainer'])),
            'staff' => $s['staff'] ? ['status' => $s['staff']->isActive() ? 'active' : 'inactive'] : null,
            'trainer' => $s['trainer'] ? ['id' => $s['trainer']->id, 'status' => $s['trainer']->isActive() ? 'active' : 'inactive'] : null,
            'blocked_reason' => $s['blocked_reason'],
            'next_action' => $s['next_action'],
            'can_register' => $s['blocked_reason'] === null && $s['next_action'] !== self::ACTION_NONE && $missing === [],
            'missing_permissions' => $missing,
            'catalog' => $this->describe(Positions::staffKeys()),
        ];
    }

    /**
     * ¿Apagar esta puerta es dar de baja a alguien del personal? Lo es si está
     * vinculada y su perfil de personal está activo (§7.6.6).
     */
    public function isOffboarding(EmployeeAccess $row): bool
    {
        return $row->identity_id !== null
            && StaffProfile::query()
                ->where('identity_id', $row->identity_id)
                ->where('status', StaffProfile::STATUS_ACTIVE)
                ->exists();
    }

    /**
     * Lo que se pierde con la baja laboral, leído del estado real y sin
     * escribir: lo que la retención y la jornada harán al desactivar el
     * perfil de personal. Si la persona conserva un perfil de entrenador
     * activo, rostro, PIN y jornada no se pierden y no se anuncian.
     *
     * @return list<string>
     */
    public function offboardingConsequences(Identity $identity, ?EmployeeAccess $row): array
    {
        // El perfil que queda: el mismo criterio que EmployeeDirectory.
        $keeps = Trainer::query()
            ->where('identity_id', $identity->getKey())
            ->whereIn('status', ['active', 'activo'])
            ->with('roleAssignments')
            ->orderBy('id')
            ->first();
        $remaining = $keeps === null ? [] : array_values(array_filter(
            $keeps->roleNames(),
            fn (string $role): bool => in_array($role, TrainerRole::ALL, true),
        ));
        $keepsWorkday = $keeps !== null && Positions::workdayPosition($remaining) !== null;

        $out = [];
        if (! $keepsWorkday) {
            $out[] = self::CONSEQUENCE_NO_WORKDAY;
        }
        if ($keeps === null) {
            $face = $this->faces->status($this->faces->referenceForIdentity($identity));
            if (in_array($face, [FaceReferenceService::STATUS_ACTIVE, FaceReferenceService::STATUS_RENEWAL_PENDING], true)) {
                $out[] = self::CONSEQUENCE_FACE;
            }
            if (in_array($this->pins->status((int) $identity->getKey()), [WorkforcePin::STATUS_ACTIVE, WorkforcePin::STATUS_LOCKED], true)) {
                $out[] = self::CONSEQUENCE_PIN;
            }
        }
        if (! $keepsWorkday && Workday::query()->open()->where('identity_id', $identity->getKey())->exists()) {
            $out[] = self::CONSEQUENCE_OPEN_WORKDAY;
        }
        if ($row !== null && $row->active) {
            $out[] = self::CONSEQUENCE_ACCESS;
        }
        $out[] = self::CONSEQUENCE_MEMBERSHIP;

        return $out;
    }

    // ── Registro desde Miembros (§7.6.4) ────────────────────────────────────

    /**
     * @param  array{positions?: list<string>|null, identity_id?: string|null}  $in  cuerpo validado
     * @param  array<string, mixed>|null  $door  el bloque `employee_access` tal cual llegó (ya validado)
     * @return array{result: string, identity: Identity, access: EmployeeAccess}
     */
    public function registerFromMember(User $user, array $in, ?array $door, Request $request): array
    {
        // Todo lo que puede rechazar, leído antes de escribir nada.
        $state = $this->assess($user);
        $this->throwIfDocumentConflict($state['conflict']);
        $this->confirmIdentity($in, $state['identity']);
        $this->throwIfBlocked($state);
        $positions = $this->requiredPositions($state['next_action'], $in['positions'] ?? null);

        if ($state['next_action'] === self::ACTION_NONE) {
            // Ya vinculada y encendida: no cambia nada, ni la puerta.
            return ['result' => self::RESULT_ALREADY, 'identity' => $state['identity'], 'access' => $state['row']];
        }

        $member = Member::query()->where('user_id', $user->id)->first();
        $phone = $member?->phone ?: $user->phone;
        // Fuera de la transacción, como el alta de Personal (ver la clase).
        $identity = $state['identity'] ?? $this->identities->ensureIdentity($state['document'], $phone);

        try {
            return DB::transaction(fn (): array => $this->registerLocked($user, $identity, $positions, $phone, $door, $request));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->fromUniqueViolation($e);
        }
    }

    /**
     * @param  list<string>  $positions
     * @param  array<string, mixed>|null  $door
     * @return array{result: string, identity: Identity, access: EmployeeAccess}
     */
    private function registerLocked(User $user, Identity $identity, array $positions, ?string $phone, ?array $door, Request $request): array
    {
        $this->lockPerson($identity);
        EmployeeAccess::query()->where('user_id', $user->id)->lockForUpdate()->first();

        // Con los bloqueos puestos se vuelve a mirar: entre la comprobación y
        // aquí pudo llegar otra alta, otra baja u otro registro.
        $state = $this->assess($user);
        if ($state['identity']?->getKey() !== $identity->getKey()) {
            throw WorkforceException::registrationConflict();
        }
        $this->throwIfDocumentConflict($state['conflict']);
        $this->throwIfBlocked($state);
        if ($state['next_action'] === self::ACTION_NONE) {
            return ['result' => self::RESULT_ALREADY, 'identity' => $identity, 'access' => $state['row']];
        }

        $staff = $state['staff'];
        $result = self::RESULT_LINKED;
        if ($state['next_action'] === self::ACTION_REGISTER) {
            // Antes no hacía falta crear el perfil y ahora sí: sin cargos no se crea.
            $positions = $positions !== [] ? $positions : $this->requiredPositions(self::ACTION_REGISTER, null);
            $staff = $this->createStaffProfile($identity, (string) $user->name, $phone, $positions, $request);
            $result = self::RESULT_CREATED;
        } elseif ($state['next_action'] === self::ACTION_REACTIVATE) {
            $this->reactivateStaffProfile($staff, $identity, $request);
            $result = self::RESULT_REACTIVATED;
        }

        $label = EmployeeAccessSync::labelFor($this->labelKeys($staff, $state['trainer']));
        [$row, $created] = $this->linkAccess($user, $identity, $state['row'], $label, $door, $request);
        $this->sync->trace($request, $user, $row, $created ? 'create' : 'update', self::registeredSummary($label));

        if ($result === self::RESULT_LINKED) {
            // Personal no cambia de perfil, pero su fila sí (`employee_access_linked`).
            $this->events->publish(WorkforceEvents::STAFF_UPDATED, 'updated', (string) $identity->uuid, WorkforceEvents::SOURCE_CRM);
        }

        return ['result' => $result, 'identity' => $identity, 'access' => $row];
    }

    // ── Alta desde Personal con los bloques nuevos (§7.6.5) ─────────────────

    /**
     * El cuerpo ya validado y los permisos de la ruta y de los bloques ya
     * comprobados; el documento no tiene perfil de entrenador ni de personal.
     *
     * @param  array<string, mixed>  $data  full_name, document, phone, positions
     * @param  array<string, mixed>  $member  bloque `member` validado
     * @param  array<string, mixed>  $door  bloque `employee_access` tal cual llegó (ya validado)
     * @return array{profile: StaffProfile, user: User, member_created: bool, access: EmployeeAccess}
     */
    public function registerFromStaffForm(array $data, array $member, array $door, Request $request): array
    {
        $document = (string) $data['document'];
        if (DocumentNormalizer::normalize($document) === null) {
            throw WorkforceException::memberDocumentMissing();
        }

        $found = $this->records->forDocument($document);
        if ($found['conflict'] !== null) {
            throw WorkforceException::memberDocumentDuplicate();
        }
        $user = $found['user'];
        $claimed = isset($member['user_id']) ? (int) $member['user_id'] : null;
        if ($claimed !== $user?->id) {
            // El CRM confirmó otra ficha (o ninguna) de la que resuelve el
            // documento: no se adivina cuál quería.
            throw WorkforceException::memberMismatch();
        }

        $identity = $this->identities->findByDocument($document);
        $newMember = null;
        if ($user !== null) {
            $state = $this->assess($user);
            $this->throwIfDocumentConflict($state['conflict']);
            if ($identity !== null && $state['identity'] !== null && $state['identity']->getKey() !== $identity->getKey()) {
                // Su acceso ya es de otra persona: el documento se le cambió
                // después de registrarla.
                throw WorkforceException::memberDocumentMismatch();
            }
            $this->throwIfBlocked($state);
        } else {
            $newMember = $this->newMemberInput($data, $member, $request);
            $elsewhere = $identity !== null
                ? EmployeeAccess::query()->where('identity_id', $identity->getKey())->first()
                : null;
            if ($elsewhere !== null) {
                throw WorkforceException::identityAccessElsewhere((int) $elsewhere->user_id);
            }
        }

        // Fuera de la transacción (ver la clase).
        $identity ??= $this->identities->ensureIdentity($document, $data['phone'] ?? null);

        try {
            $out = DB::transaction(fn (): array => $this->staffFormLocked($identity, $user, $newMember, $data, $door, $request));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->fromUniqueViolation($e);
        }

        if ($out['member_created']) {
            // Después de confirmar: el aviso se traga sus propios fallos y en
            // PostgreSQL uno tragado dentro dejaría la transacción abortada.
            app(NotificationService::class)->notifyMemberCreated($out['user'], $out['user']->name, $out['user']->document);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $newMember  campos de la ficha nueva, o null si ya existe
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $door
     * @return array{profile: StaffProfile, user: User, member_created: bool, access: EmployeeAccess}
     */
    private function staffFormLocked(Identity $identity, ?User $user, ?array $newMember, array $data, array $door, Request $request): array
    {
        $this->lockPerson($identity);
        if (Trainer::query()->where('identity_id', $identity->getKey())->exists()) {
            throw WorkforceException::trainerProfileExists();
        }
        if (StaffProfile::query()->where('identity_id', $identity->getKey())->exists()) {
            throw WorkforceException::staffProfileExists();
        }

        $memberCreated = false;
        if ($user === null) {
            $user = $this->accounts->create($newMember, [], (string) Member::normalizeDocumentNumber((string) $data['document']), false);
            $memberCreated = true;
            // La misma traza que el alta de Miembros (UserController::store).
            $this->auditTrail->record($request, [
                'action' => 'create', 'module' => 'Miembros', 'entity' => 'cliente',
                'entity_id' => $user->id, 'target_name' => $user->name,
                'summary' => "Dio de alta a {$user->name}",
                'metadata' => ['plan_id' => $user->plan_id],
            ]);
        }

        $profile = $this->createStaffProfile($identity, (string) $data['full_name'], $data['phone'] ?? null, (array) $data['positions'], $request);

        $row = EmployeeAccess::query()->where('user_id', $user->id)->lockForUpdate()->first();
        if ($row?->source === self::SOURCE_COMMISSION) {
            throw WorkforceException::employeeAccessCommission();
        }
        if ($row?->identity_id !== null && (int) $row->identity_id !== (int) $identity->getKey()) {
            throw WorkforceException::memberDocumentMismatch();
        }
        $elsewhere = EmployeeAccess::query()
            ->where('identity_id', $identity->getKey())
            ->where('user_id', '!=', $user->id)
            ->first();
        if ($elsewhere !== null) {
            throw WorkforceException::identityAccessElsewhere((int) $elsewhere->user_id);
        }

        $label = EmployeeAccessSync::labelFor($profile->positionKeys());
        [$row, $created] = $this->linkAccess($user, $identity, $row, $label, $door, $request);
        $this->sync->trace($request, $user, $row, $created ? 'create' : 'update', self::registeredSummary($label));

        return ['profile' => $profile, 'user' => $user, 'member_created' => $memberCreated, 'access' => $row];
    }

    // ── Baja laboral desde Miembros (§7.6.6) ────────────────────────────────

    /**
     * La puerta vinculada de alguien ACTIVO en Personal no se apaga sola:
     * apagarla es darlo de baja. Quien llama ya comprobó
     * {@see isOffboarding()}.
     *
     * @return array{result: string, access: EmployeeAccess}
     */
    public function offboardFromMember(User $user, EmployeeAccess $row, bool $confirmed, Request $request): array
    {
        if (! CrmPermission::allows(AdminActor::from($request), 'workforce.manage')) {
            throw WorkforceException::forbidden('workforce.manage', 'Dar de baja a una persona del personal pide además el permiso de administrar personal.');
        }

        $identity = Identity::query()->findOrFail($row->identity_id);
        $staff = StaffProfile::query()->where('identity_id', $identity->getKey())->firstOrFail();
        if (! $confirmed) {
            throw WorkforceException::offboardingRequiresConfirmation(
                (string) $staff->full_name,
                ['full_name' => (string) $staff->full_name, 'positions' => $this->describe($staff->positionKeys())],
                $this->offboardingConsequences($identity, $row),
            );
        }

        $row = DB::transaction(function () use ($user, $row, $identity, $request): EmployeeAccess {
            $this->lockPerson($identity);
            $staff = StaffProfile::query()->where('identity_id', $identity->getKey())->firstOrFail();
            $row = EmployeeAccess::query()->whereKey($row->getKey())->lockForUpdate()->firstOrFail();

            if ($staff->isActive()) {
                $before = $staff->getOriginal();
                // La retención y la jornada corren como desde Personal
                // (WorkforceProfileObserver); la puerta la apaga esta acción,
                // aunque conserve un perfil de entrenador: es explícita.
                $this->sync->muted(fn () => $staff->fill([
                    'status' => StaffProfile::STATUS_INACTIVE,
                    'deactivated_at' => now(),
                ])->save());
                $this->events->publish(WorkforceEvents::STAFF_UPDATED, 'deactivated', (string) $identity->uuid, WorkforceEvents::SOURCE_CRM);
                $this->auditTrail->record($request, [
                    'action' => 'status',
                    'module' => 'workforce',
                    'entity' => 'staff_profile',
                    'entity_id' => $staff->uuid,
                    'target_name' => $staff->full_name,
                    'summary' => 'Dio de baja a una persona del personal',
                    'changes' => $this->auditTrail->changesOf($staff, $before, ['status']),
                ]);
            }

            if ($row->active) {
                $row->fill($this->sync->revocation())->save();
                $this->sync->trace($request, $user, $row, 'update', 'Retiró el acceso de empleado por baja laboral');
            }

            return $row;
        });

        return ['result' => self::RESULT_OFFBOARDED, 'access' => $row];
    }

    // ── Piezas compartidas ──────────────────────────────────────────────────

    /**
     * Crea el perfil de personal con su evento y su traza. Va dentro de la
     * transacción de quien llama; es la misma alta que la de Personal.
     *
     * @param  list<string>  $positions
     */
    public function createStaffProfile(Identity $identity, string $fullName, ?string $phone, array $positions, Request $request): StaffProfile
    {
        $profile = StaffProfile::create([
            'identity_id' => $identity->getKey(),
            'full_name' => mb_substr(trim($fullName), 0, 160),
            'phone' => $phone,
            'positions' => array_values(array_unique($positions)),
            'status' => StaffProfile::STATUS_ACTIVE,
            'created_by' => AdminActor::id($request),
            'created_by_name' => AdminActor::name($request),
        ]);
        $this->events->publish(WorkforceEvents::STAFF_UPDATED, 'created', (string) $identity->uuid, WorkforceEvents::SOURCE_CRM);
        $this->auditTrail->record($request, [
            'action' => 'create',
            'module' => 'workforce',
            'entity' => 'staff_profile',
            'entity_id' => $profile->uuid,
            'target_name' => $profile->full_name,
            'summary' => 'Dio de alta a una persona del personal',
            'metadata' => ['positions' => $profile->positions],
        ]);

        return $profile;
    }

    /** Reactivación desde Miembros: el perfil vuelve con sus cargos de siempre. */
    private function reactivateStaffProfile(StaffProfile $staff, Identity $identity, Request $request): void
    {
        $before = $staff->getOriginal();
        // La puerta la vincula y la enciende el registro (con su traza): el
        // observer no repite el trabajo.
        $this->sync->muted(fn () => $staff->fill([
            'status' => StaffProfile::STATUS_ACTIVE,
            'deactivated_at' => null,
        ])->save());
        $this->events->publish(WorkforceEvents::STAFF_UPDATED, 'updated', (string) $identity->uuid, WorkforceEvents::SOURCE_CRM);
        $this->auditTrail->record($request, [
            'action' => 'status',
            'module' => 'workforce',
            'entity' => 'staff_profile',
            'entity_id' => $staff->uuid,
            'target_name' => $staff->full_name,
            'summary' => 'Reactivó a una persona del personal',
            'changes' => $this->auditTrail->changesOf($staff, $before, ['status']),
        ]);
    }

    /**
     * Vincula la fila que ya tenía la ficha (conserva su id, quién la dio y su
     * puerta salvo los campos que lleguen) o crea una nueva. Siempre encendida,
     * sin revocación y con el cargo del catálogo (I5).
     *
     * @param  array<string, mixed>|null  $door
     * @return array{0: EmployeeAccess, 1: bool}
     */
    private function linkAccess(User $user, Identity $identity, ?EmployeeAccess $row, string $label, ?array $door, Request $request): array
    {
        $fields = $this->doorFields($door ?? []) + [
            'identity_id' => $identity->getKey(),
            'active' => true,
            'revoked_at' => null,
            'revoked_by_name' => null,
        ] + ($label !== '' ? ['position' => $label] : []);

        if ($row !== null) {
            $row->fill($fields)->save();

            return [$row, false];
        }

        return [EmployeeAccess::create($fields + [
            'user_id' => $user->id,
            'source' => EmployeeAccessSync::SOURCE_MANUAL,
            'granted_by' => AdminActor::id($request),
            'granted_by_name' => AdminActor::name($request),
        ]), true];
    }

    /**
     * Solo los campos de puerta que llegaron, normalizados como en el PUT:
     * los que no llegan se conservan.
     *
     * @param  array<string, mixed>  $door
     * @return array<string, mixed>
     */
    private function doorFields(array $door): array
    {
        $out = [];
        foreach (['starts_on', 'ends_on', 'note'] as $key) {
            if (array_key_exists($key, $door)) {
                $out[$key] = $door[$key];
            }
        }
        if (array_key_exists('access_days', $door)) {
            $days = PlanAccessRules::normalizeDays($door['access_days']);
            $out['access_days'] = $days === [] ? null : $days;
        }
        if (array_key_exists('access_windows', $door)) {
            $windows = PlanAccessRules::normalizeWindows($door['access_windows']);
            $out['access_windows'] = $windows === [] ? null : $windows;
        }

        return $out;
    }

    /**
     * Ficha nueva desde Personal: los mismos requisitos que el alta de
     * Miembros para un adulto. Un menor necesita acudiente, que este
     * formulario no recoge.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $member
     * @return array<string, mixed> los campos para {@see MemberAccountCreator::create()}
     */
    private function newMemberInput(array $data, array $member, Request $request): array
    {
        if (! CrmPermission::allows(AdminActor::from($request), 'members.create')) {
            throw WorkforceException::forbidden('members.create', 'Crear su ficha de socio pide además el permiso de crear socios.');
        }

        Validator::make(
            ['phone' => $data['phone'] ?? null, 'member' => ['birth_date' => $member['birth_date'] ?? null]],
            ['phone' => ['required', 'string', 'max:20'], 'member.birth_date' => ['required', 'date']],
            [],
            ['phone' => 'teléfono', 'member.birth_date' => 'fecha de nacimiento'],
        )->validate();

        $age = Member::ageFromBirthDate($member['birth_date']);
        if ($age === null) {
            throw ValidationException::withMessages(['member.birth_date' => ['La fecha de nacimiento no es válida.']]);
        }
        if ($age < Member::minRegistrationAge()) {
            throw ValidationException::withMessages(['member.birth_date' => ['El registro no está disponible para menores de '.Member::minRegistrationAge().' años.']]);
        }
        if ($age < Member::legalAdultAge()) {
            throw WorkforceException::memberMinorUnsupported();
        }

        // El correo es del bloque `member` (aclaración A6 del lead): su error va
        // en `errors["member.email"]`, no en el `email` del alta de Miembros.
        $email = filled($member['email'] ?? null) ? (string) $member['email'] : null;
        if ($email !== null && User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['member.email' => ['Este correo ya está registrado.']]);
        }

        return [
            'fullName' => trim((string) $data['full_name']),
            'email' => $email,
            'phone' => (string) $data['phone'],
            'birthDate' => $member['birth_date'],
        ];
    }

    /**
     * Todo lo que el registro necesita saber de una ficha, SIN escribir.
     *
     * @return array{row: ?EmployeeAccess, document: ?string, conflict: ?string, identity: ?Identity,
     *               staff: ?StaffProfile, trainer: ?Trainer, situation: string, access_link: string,
     *               elsewhere: ?EmployeeAccess, blocked_reason: ?string, next_action: string}
     */
    private function assess(User $user): array
    {
        $row = EmployeeAccess::query()->where('user_id', $user->id)->first();
        ['document' => $document, 'conflict' => $conflict] = $this->records->documentOf($user);

        $identity = null;
        if ($row?->identity_id !== null) {
            $identity = Identity::query()->find($row->identity_id);
            // El acceso ya es de una persona: si la ficha ya no lleva su
            // documento, se le cambió después de registrarla. No se elige.
            if ($conflict === null && $identity?->document_normalized !== $document) {
                $conflict = MemberRecordResolver::DOCUMENT_MISMATCH;
            }
        } elseif ($document !== null) {
            $identity = $this->identities->findByDocument($document);
        }

        $staff = $identity ? StaffProfile::query()->where('identity_id', $identity->getKey())->first() : null;
        /** @var Collection<int, Trainer> $trainers */
        $trainers = $identity
            ? Trainer::query()->where('identity_id', $identity->getKey())->with('roleAssignments')->orderBy('id')->get()
            : collect();
        $trainer = $trainers->first(fn (Trainer $t): bool => $t->isActive()) ?? $trainers->first();

        $situation = match (true) {
            $trainer?->isActive() === true => self::SITUATION_TRAINER_ACTIVE,
            $staff?->isActive() === true => self::SITUATION_STAFF_ACTIVE,
            $trainer !== null => self::SITUATION_TRAINER_INACTIVE,
            $staff !== null => self::SITUATION_STAFF_INACTIVE,
            default => self::SITUATION_NONE,
        };
        $accessLink = match (true) {
            $row === null => self::LINK_NONE,
            $row->identity_id !== null => self::LINK_LINKED,
            default => self::LINK_UNLINKED,
        };
        $elsewhere = $identity
            ? EmployeeAccess::query()->where('identity_id', $identity->getKey())->where('user_id', '!=', $user->id)->first()
            : null;

        $blocked = match (true) {
            $conflict !== null => $conflict,
            $row?->source === self::SOURCE_COMMISSION => self::BLOCKED_COMMISSION,
            $elsewhere !== null => self::BLOCKED_ELSEWHERE,
            $situation === self::SITUATION_TRAINER_INACTIVE => self::BLOCKED_TRAINER_INACTIVE,
            default => null,
        };
        $linkedOn = $accessLink === self::LINK_LINKED && (bool) $row?->active;
        $next = $blocked !== null ? self::ACTION_NONE : match ($situation) {
            self::SITUATION_NONE => self::ACTION_REGISTER,
            self::SITUATION_STAFF_ACTIVE => $linkedOn ? self::ACTION_NONE : self::ACTION_LINK,
            self::SITUATION_STAFF_INACTIVE => self::ACTION_REACTIVATE,
            self::SITUATION_TRAINER_ACTIVE => $linkedOn ? self::ACTION_NONE : self::ACTION_TRAINER_ACCESS,
            default => self::ACTION_NONE,
        };

        return [
            'row' => $row,
            'document' => $document,
            'conflict' => $conflict,
            'identity' => $identity,
            'staff' => $staff,
            'trainer' => $trainer,
            'situation' => $situation,
            'access_link' => $accessLink,
            'elsewhere' => $elsewhere,
            'blocked_reason' => $blocked,
            'next_action' => $next,
        ];
    }

    /**
     * identidad → entrenadores → perfil de personal (§4.2 del plan). Las dos
     * primeras con {@see self::ROW_MUTEX}: las referencian FK y el registro no
     * las escribe. Al perfil de personal no lo referencia ninguna FK y el
     * registro sí lo escribe: ahí `FOR UPDATE` no choca con nada más.
     */
    private function lockPerson(Identity $identity): void
    {
        Identity::query()->whereKey($identity->getKey())->lock(self::ROW_MUTEX)->first();
        Trainer::query()->where('identity_id', $identity->getKey())->lock(self::ROW_MUTEX)->get();
        StaffProfile::query()->where('identity_id', $identity->getKey())->lockForUpdate()->first();
    }

    private function throwIfDocumentConflict(?string $conflict): void
    {
        match ($conflict) {
            null => null,
            MemberRecordResolver::DOCUMENT_MISSING => throw WorkforceException::memberDocumentMissing(),
            MemberRecordResolver::DOCUMENT_DUPLICATE => throw WorkforceException::memberDocumentDuplicate(),
            default => throw WorkforceException::memberDocumentMismatch(),
        };
    }

    /** @param  array<string, mixed>  $state */
    private function throwIfBlocked(array $state): void
    {
        match ($state['blocked_reason']) {
            self::BLOCKED_COMMISSION => throw WorkforceException::employeeAccessCommission(),
            self::BLOCKED_ELSEWHERE => throw WorkforceException::identityAccessElsewhere((int) $state['elsewhere']->user_id),
            self::BLOCKED_TRAINER_INACTIVE => throw WorkforceException::trainerInactive(),
            default => $this->throwIfDocumentConflict($state['blocked_reason']),
        };
    }

    /**
     * `identity_id` confirma la situación que se vio. Presente y `null` = «se
     * vio sin identidad»; ausente = sin confirmación.
     *
     * @param  array<string, mixed>  $in
     */
    private function confirmIdentity(array $in, ?Identity $identity): void
    {
        if (array_key_exists('identity_id', $in) && $in['identity_id'] !== $identity?->uuid) {
            throw WorkforceException::identityMismatch();
        }
    }

    /**
     * Los cargos solo hacen falta para crear el perfil; su forma ya la validó
     * el controlador (cargos de personal, sin pasarse del catálogo).
     *
     * @return list<string>
     */
    private function requiredPositions(string $nextAction, mixed $positions): array
    {
        if ($nextAction !== self::ACTION_REGISTER) {
            return [];
        }
        Validator::make(['positions' => $positions], ['positions' => ['required', 'array', 'min:1']])->validate();

        return array_values(array_unique((array) $positions));
    }

    /**
     * Las claves de la etiqueta de la puerta (I5): las del perfil de personal
     * o, sin él, las de los roles del entrenador.
     *
     * @return list<string>
     */
    private function labelKeys(?StaffProfile $staff, ?Trainer $trainer): array
    {
        return $staff !== null ? $staff->positionKeys() : $this->trainerKeys($trainer);
    }

    /** @return list<string> */
    private function positionKeys(?StaffProfile $staff, ?Trainer $trainer): array
    {
        $keys = array_merge($this->trainerKeys($trainer), $staff?->positionKeys() ?? []);

        return array_values(array_filter(array_keys(Positions::catalog()), fn (string $k): bool => in_array($k, $keys, true)));
    }

    /** @return list<string> */
    private function trainerKeys(?Trainer $trainer): array
    {
        return array_values(array_filter($trainer?->roleNames() ?? [], fn (string $role): bool => in_array($role, TrainerRole::ALL, true)));
    }

    /**
     * @param  list<string>  $keys
     * @return list<array{key: string, label: string}>
     */
    private function describe(array $keys): array
    {
        return array_map(fn (string $key): array => ['key' => $key, 'label' => Positions::label($key)], array_values($keys));
    }

    private static function registeredSummary(string $label): string
    {
        return $label !== '' ? "Registró como empleado ({$label})" : 'Registró como empleado';
    }

    /**
     * Un choque de unicidad es otra alta simultánea de la misma persona que
     * ganó. Se traduce por el índice; lo que no se reconoce sale como es.
     */
    private function fromUniqueViolation(UniqueConstraintViolationException $e): \Throwable
    {
        $message = $e->getMessage();
        $names = static fn (string ...$keys): bool => array_reduce(
            $keys,
            static fn (bool $hit, string $key): bool => $hit || str_contains($message, $key),
            false,
        );

        if ($names('staff_profiles_identity_id_unique', 'staff_profiles.identity_id')) {
            return WorkforceException::staffProfileExists();
        }
        if ($names(
            'employee_accesses_user_id_unique', 'employee_accesses.user_id',
            'employee_accesses_identity_id_unique', 'employee_accesses.identity_id',
            'members_user_id_unique', 'members.user_id',
        )) {
            return WorkforceException::registrationConflict();
        }

        // La ficha nueva: el correo, con el texto del alta de Miembros pero en su
        // bloque (`errors["member.email"]`, aclaración A6); el documento es
        // otra alta de la misma persona que llegó antes.
        $translated = MemberAccountCreator::translateUniqueViolation($e);
        if ($translated instanceof ValidationException) {
            return array_key_exists('email', $translated->errors())
                ? ValidationException::withMessages(['member.email' => $translated->errors()['email']])
                : WorkforceException::registrationConflict();
        }

        return $translated;
    }
}
