<?php

namespace Tests\Feature\Workforce;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\ClassEvent;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RolePermission;
use App\Models\StaffProfile;
use App\Models\TrainerRole;
use App\Models\User;
use App\Services\Identity\IdentityLinkService;
use App\Support\Access\RolePermissionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Workforce\Concerns\MemberKit;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * REGISTRO UNIFICADO DE EMPLEADOS: una persona, una identidad, un perfil y una
 * puerta, entre por Miembros o por Personal (PLAN.md §3; casos 1-4 y 7 de §8.1).
 *
 * El fallo que cierra es el de Angie (2026-12-08): una puerta sin Personal. En
 * Miembros se le dio «acceso de empleado» y nada la puso en Personal, así que
 * el kiosco respondía `employee_not_found`. Aquí se fija que:
 *   · registrar desde Miembros la deja en Personal, en el kiosco FIRMADO y en
 *     Supervisión, con su puerta vinculada y sin tocar su ficha de socio;
 *   · agregar en Personal le da la puerta en Miembros, con ficha de socio nueva
 *     (sin plan) o con la suya, sin tocar su plan ni sus pagos;
 *   · repetir no duplica, y la fila heredada se vincula conservando su id;
 *   · un documento dudoso bloquea: nunca se elige entre dos fichas;
 *   · un entrenador nunca recibe perfil de personal.
 *
 * Escritas contra el CONTRATO (rutas, cuerpos, códigos, `result` y textos), no
 * contra la implementación. Los supuestos van marcados `// CONTRATO:`.
 */
class EmployeeRegistrationTest extends TestCase
{
    use MemberKit;
    use RefreshDatabase;
    use WorkforceKit;

    private const LAURA = '1075000701';

    private const PEDRO = '1075000801';

    private const SOFIA = '1075000901';

    private const EDUARD = '1075000401';

    private const CARLOS = '1075000501';

    private const NORA = '1075000601';

    private const ANA = '1075000402';

    /** Miembros → «Registrar empleado»: §3.10. */
    private const REGISTRA = ['members.view', 'members.employee', 'workforce.view', 'workforce.manage'];

    /** Personal → «Agregar personal» con acceso y ficha nueva: §3.10. */
    private const AGREGA = ['members.view', 'members.employee', 'members.create', 'workforce.view', 'workforce.manage'];

    // Textos de §3.8.
    private const TEXTO_TRAINER_PROFILE_EXISTS = 'Esta persona es entrenador: su ficha laboral es la de Entrenadores. Su acceso al gimnasio se da en Miembros → Acceso de empleado.';

    private const TEXTO_MEMBER_MISMATCH = 'La ficha de socio de ese documento no es la que se comprobó. Vuelve a comprobarlo.';

    private const TEXTO_DOCUMENT_MISMATCH = 'Esta ficha tiene un documento distinto en el usuario y en la app. Corrígelo en Miembros → Editar antes de registrarla.';

    private const TEXTO_DOCUMENT_MISSING = 'Esta ficha no tiene documento. Complétalo en Miembros → Editar.';

    private const TEXTO_DOCUMENT_DUPLICATE = 'Ese documento aparece en otra ficha de socio. Revísalo en Miembros antes de registrar.';

    private const TEXTO_ACCESS_ELSEWHERE = 'Esta persona ya tiene el acceso de empleado en otra ficha de socio.';

    private const TEXTO_MINOR = 'Un menor de edad no se registra desde aquí: créalo en Miembros con su acudiente.';

    /** @var list<string> */
    private array $escrituras = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->reloj('2026-12-08 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reloj(string $bogota): void
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
    }

    // ── Utilería ────────────────────────────────────────────────────────────

    /**
     * Sesión con EXACTAMENTE esos permisos y un nombre conocido, para fijar
     * `granted_by_name` (lo que hace adminWithPermissions, con nombre propio).
     *
     * @param  list<string>  $permisos
     */
    private function adminNombrado(string $nombre, array $permisos): array
    {
        $rol = 'Prueba-'.substr(md5(implode(',', $permisos)), 0, 8);
        AdminRole::firstOrCreate(['name' => $rol], ['is_system' => false]);
        foreach ($permisos as $p) {
            RolePermission::updateOrCreate(['role' => $rol, 'permission' => $p], ['granted' => true]);
        }
        app(RolePermissionPolicy::class)->flush();

        return $this->actingAsAdmin(Admin::create([
            'name' => $nombre,
            'email' => 'adm-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'role' => $rol,
            'status' => 'active',
        ]));
    }

    private function registrar(int $userId, array $cuerpo, array $headers): TestResponse
    {
        return $this->postJson("/api/users/{$userId}/employee-registration", $cuerpo, $headers);
    }

    private function situacion(int $userId, array $headers): TestResponse
    {
        return $this->getJson("/api/users/{$userId}/employee-access", $headers)->assertOk();
    }

    /** El pago de 1 del plan de empleados, SIN acceso de empleado. */
    private function conPago(Member $member): Payment
    {
        $plan = Plan::firstOrCreate(['name' => 'INGRESO EMPLEADOS'], [
            'price' => 1, 'duration_days' => 360, 'active' => true, 'features' => Plan::defaultFeatures(),
        ]);

        return Payment::create([
            'user_id' => $member->user_id, 'plan_id' => $plan->id, 'amount' => 1,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => now(),
            'period_start' => '2026-09-23', 'period_end' => '2027-09-18',
        ]);
    }

    /**
     * Laura: socia con plan de empleados, su pago de 1 y un acceso manual
     * anterior («Administrativa»), como Yuri y Angie en producción. Sin
     * identidad.
     *
     * @return array{0: Member, 1: EmployeeAccess}
     */
    private function laura(): array
    {
        $socia = $this->socio(self::LAURA, ['full_name' => 'Laura Gómez Rojas'], ['name' => 'Laura Gómez Rojas']);

        return [$socia, $this->conPagoYAccesoGratuito($socia)];
    }

    /** Cuerpo de «Agregar personal» para alguien SIN ficha de socio (§3.7). */
    private function altaConFichaNueva(array $cambios = []): array
    {
        return array_replace_recursive([
            'full_name' => 'Pedro Nuevo Ruiz',
            'document' => self::PEDRO,
            'phone' => '+57 310 222 3344',
            'positions' => ['maintenance'],
            'identity_id' => null,
            'member' => ['user_id' => null, 'birth_date' => '1995-04-10', 'email' => null],
            'employee_access' => ['starts_on' => null, 'ends_on' => null, 'access_days' => null, 'access_windows' => null, 'note' => null],
        ], $cambios);
    }

    /** Cuerpo de «Agregar personal» para alguien CON ficha de socio confirmada. */
    private function altaConFicha(string $documento, string $nombre, ?int $userId, array $acceso = []): array
    {
        return [
            'full_name' => $nombre,
            'document' => $documento,
            'phone' => null,
            'positions' => ['administrative'],
            'identity_id' => null,
            'member' => ['user_id' => $userId, 'birth_date' => null, 'email' => null],
            // `{}` de verdad, como lo manda el CRM cuando la ficha ya tiene puerta.
            'employee_access' => $acceso === [] ? (object) [] : $acceso,
        ];
    }

    /**
     * Todo lo que un rechazo no puede dejar escrito.
     *
     * @return array<string, int>
     */
    private function conteos(): array
    {
        return collect(['identities', 'staff_profiles', 'employee_accesses', 'users', 'members', 'payments', 'notifications', 'class_events', 'audit_logs'])
            ->mapWithKeys(fn (string $tabla) => [$tabla => DB::table($tabla)->count()])
            ->all();
    }

    /** @param  list<string>  $tablas */
    private function vigilarEscrituras(array $tablas): void
    {
        $patron = '/^\s*(insert|update|delete)\b.*"('.implode('|', $tablas).')"/i';
        DB::listen(function ($q) use ($patron): void {
            if (preg_match($patron, $q->sql) === 1) {
                $this->escrituras[] = $q->sql;
            }
        });
    }

    /** La fila cruda, sin lo que una escritura legítima del vínculo cambia. */
    private function filaSinVinculo(int $accesoId): array
    {
        $fila = (array) DB::table('employee_accesses')->where('id', $accesoId)->first();
        unset($fila['identity_id'], $fila['position'], $fila['updated_at']);

        return $fila;
    }

    // ── 1. Miembros → Personal → kiosco firmado ─────────────────────────────

    public function test_registrar_desde_miembros_crea_identidad_y_perfil_y_vincula_la_puerta_sin_tocar_la_ficha_de_socio(): void
    {
        [$socia, $acceso] = $this->laura();
        $antes = $this->intocable($socia);
        $this->assertSame(0, Identity::count());
        // Otra hora para lo que se escriba ahora: un `users` tocado se notaría.
        $this->travel(5)->minutes();
        $this->vigilarEscrituras(['users', 'members', 'payments']);

        $res = $this->registrar($socia->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $this->adminNombrado('Marta Supervisora', self::REGISTRA))
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result', 'created')
            ->assertJsonPath('member.id', $socia->user_id)
            ->assertJsonPath('access.employee.position', 'Recepción')
            ->assertJsonPath('access.employee.source', 'manual')
            ->assertJsonPath('access.employee.linked', true)
            ->assertJsonPath('access.employee.active', true)
            ->assertJsonPath('workforce.situation', 'staff_active')
            ->assertJsonPath('workforce.access_link', 'linked')
            ->assertJsonPath('workforce.staff.status', 'active')
            ->assertJsonPath('workforce.trainer', null)
            ->assertJsonPath('workforce.next_action', 'none');

        $identity = Identity::query()->sole();
        $this->assertSame(self::LAURA, $identity->document_normalized);
        $res->assertJsonPath('identity_id', $identity->uuid)->assertJsonPath('workforce.identity_id', $identity->uuid);

        $perfil = StaffProfile::query()->sole();
        $this->assertSame((int) $identity->id, (int) $perfil->identity_id);
        $this->assertSame(StaffProfile::STATUS_ACTIVE, $perfil->status);
        $this->assertSame(['receptionist'], $perfil->positions);
        // §3.9: nombre de `users.name`; teléfono `members.phone ?: users.phone`.
        $this->assertSame('Laura Gómez Rojas', $perfil->full_name);
        $this->assertSame('+57 300 555 1234', $perfil->phone);
        // §3.9: la identidad recibe ese teléfono al crearse.
        $this->assertSame('573005551234', $identity->phone_normalized);

        $vinculado = EmployeeAccess::query()->sole();
        $this->assertSame($acceso->id, $vinculado->id, 'Se vincula la fila que ya tenía: no nace otra.');
        $this->assertSame((int) $identity->id, (int) $vinculado->identity_id);
        $this->assertSame('Recepción', $vinculado->position, 'I5: la etiqueta del catálogo, no el texto libre de antes.');
        $this->assertTrue($vinculado->active);
        $this->assertNull($vinculado->revoked_at);
        $this->assertSame('Dueño Iron Body', $vinculado->granted_by_name, 'Quién abrió la puerta no cambia al vincularla.');
        $this->assertNull($socia->refresh()->identity_id, 'I4: nunca escribe members.identity_id.');

        $esperado = $antes;
        $esperado['employee_access'][0]['position'] = 'Recepción';
        $this->assertSame($esperado, $this->intocable($socia), 'Plan, pagos, usuario y ficha intactos; del acceso solo cambia el cargo.');
        $this->assertSame([], $this->escrituras, 'Ninguna escritura sobre users, members ni payments.');
    }

    public function test_la_registrada_desde_miembros_aparece_en_el_kiosco_firmado_en_personal_y_en_supervision(): void
    {
        [$socia] = $this->laura();
        $tablet = $this->tablet();
        $supervisa = $this->adminWithPermissions(['workforce.view']);
        $elegibles = fn () => $this->getJson('/api/admin/workforce/workdays/summary?from=2026-12-08&to=2026-12-08', $supervisa)
            ->assertOk()->json('data.eligible_employees');
        $antes = $elegibles();
        // El síntoma de Angie, antes de registrarla.
        $this->identify(self::LAURA, $tablet)->assertNotFound()->assertJsonPath('code', 'employee_not_found');

        $uuid = $this->registrar($socia->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $this->adminWithPermissions(self::REGISTRA))
            ->assertCreated()->json('identity_id');

        $this->identify(self::LAURA, $tablet)
            ->assertOk()
            ->assertJsonPath('employee.display_name', 'Laura R.')
            ->assertJsonPath('employee.positions.0.key', 'receptionist')
            ->assertJsonPath('employee.capabilities.workday', true);

        $roster = collect($this->signed('GET', '/api/kiosk/employees/roster', null, $tablet)->assertOk()->json('data'));
        $this->assertSame(['Laura R.'], $roster->pluck('display_name')->all(), 'El roster de la tablet la trae.');
        $this->assertSame('receptionist', $roster->first()['positions'][0]['key']);
        $this->assertTrue($roster->first()['capabilities']['workday']);

        $fila = collect($this->getJson('/api/admin/workforce/staff', $supervisa)->assertOk()->json('data'))->firstWhere('identity_id', $uuid);
        $this->assertNotNull($fila, 'Personal la lista.');
        $this->assertSame('active', $fila['status']);
        $this->assertTrue($fila['employee_access_linked'] ?? null, '§3.7: la fila dice que su acceso está vinculado.');

        $this->assertSame($antes + 1, $elegibles(), 'Supervisión la cuenta entre quienes registran jornada.');
    }

    public function test_registrar_desde_miembros_deja_traza_en_los_dos_modulos_y_avisa_a_personal(): void
    {
        [$socia] = $this->laura();

        $uuid = $this->registrar($socia->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $this->adminWithPermissions(self::REGISTRA))
            ->assertCreated()->json('identity_id');

        $this->assertSame(1, AuditLog::query()->where('module', 'Miembros')->where('summary', 'Registró como empleado (Recepción)')->count());
        $this->assertSame(1, AuditLog::query()->where('module', 'workforce')->where('summary', 'like', 'Dio de alta%')->count());
        $this->assertSame(1, ClassEvent::query()->where('type', 'staff.updated')->where('reason', 'created')->where('subject', $uuid)->count());
    }

    public function test_las_trazas_del_registro_no_guardan_el_documento_ni_el_telefono(): void
    {
        // CONTRATO: PLAN.md §9 paso 7, «PII en trazas (sin documentos ni
        // teléfonos en `metadata`)». Se mira la traza entera, no solo metadata.
        [$socia] = $this->laura();

        $this->registrar($socia->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $this->adminWithPermissions(self::REGISTRA))
            ->assertCreated();

        $trazas = AuditLog::query()->get()
            ->map(fn (AuditLog $l) => json_encode([$l->summary, $l->target_name, $l->metadata, $l->changes], JSON_UNESCAPED_UNICODE))
            ->implode("\n");
        $this->assertNotSame('', $trazas);
        $this->assertStringNotContainsString(self::LAURA, $trazas);
        $this->assertStringNotContainsString('555 1234', $trazas);
        $this->assertStringNotContainsString('5551234', $trazas);
    }

    public function test_registrar_a_un_socio_sin_acceso_le_crea_la_puerta_con_los_campos_del_formulario(): void
    {
        $socio = $this->socio(self::PEDRO, ['full_name' => 'Pedro Ruiz'], ['name' => 'Pedro Ruiz']);

        $this->registrar($socio->user_id, [
            'positions' => ['maintenance'],
            'identity_id' => null,
            'employee_access' => [
                'starts_on' => '2026-12-08', 'ends_on' => '2027-06-30', 'access_days' => [1, 3, 5],
                'access_windows' => [['from' => '14:00', 'to' => '17:00', 'label' => null]], 'note' => 'Entrena después del turno',
            ],
        ], $this->adminNombrado('Marta Supervisora', self::REGISTRA))
            ->assertCreated()
            ->assertJsonPath('result', 'created');

        $acceso = EmployeeAccess::query()->sole();
        $this->assertSame($socio->user_id, $acceso->user_id);
        $this->assertSame((int) Identity::query()->sole()->id, (int) $acceso->identity_id);
        $this->assertSame('manual', $acceso->source);
        $this->assertTrue($acceso->active);
        $this->assertSame('Aseo y mantenimiento', $acceso->position);
        $this->assertSame('2026-12-08', $acceso->starts_on?->toDateString());
        $this->assertSame('2027-06-30', $acceso->ends_on?->toDateString());
        $this->assertSame([1, 3, 5], $acceso->access_days);
        $this->assertSame([['from' => '14:00', 'to' => '17:00', 'label' => null]], $acceso->access_windows);
        $this->assertSame('Entrena después del turno', $acceso->note);
        $this->assertSame('Marta Supervisora', $acceso->granted_by_name);
        $this->assertNull($acceso->revoked_at);
    }

    // ── 2. Personal → Miembros, sin ficha de socio ──────────────────────────

    public function test_agregar_personal_sin_ficha_de_socio_crea_usuario_y_ficha_sin_plan_con_el_acceso_vinculado(): void
    {
        $usuarios = User::count();
        $fichas = Member::count();

        $res = $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(), $this->adminNombrado('Marta Supervisora', self::AGREGA))
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.positions.0.key', 'maintenance')
            ->assertJsonPath('data.capabilities.workday', true)
            ->assertJsonPath('registration.result', 'created')
            ->assertJsonPath('registration.member_created', true)
            ->assertJsonPath('registration.access', 'linked');

        $identity = Identity::query()->sole();
        $res->assertJsonPath('data.identity_id', $identity->uuid);
        $this->assertSame($usuarios + 1, User::count());
        $this->assertSame($fichas + 1, Member::count());

        $user = User::query()->where('document', self::PEDRO)->sole();
        $res->assertJsonPath('registration.user_id', $user->id);
        $this->assertSame('Pedro Nuevo Ruiz', $user->name);
        $this->assertSame('+57 310 222 3344', $user->phone);
        $this->assertSame('active', $user->status);
        $this->assertNull($user->plan, 'Sin plan: la puerta es el acceso de empleado, no una membresía inventada.');
        $this->assertNull($user->membership_end_date);
        $this->assertNotEmpty($user->email, 'Sin correo, se genera uno.');
        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->count());

        $ficha = Member::query()->where('user_id', $user->id)->sole();
        $this->assertSame(self::PEDRO, $ficha->document_number);
        $this->assertNull($ficha->identity_id, 'I4: nunca escribe members.identity_id.');
        $this->assertFalse((bool) $ficha->is_minor);
        $this->assertSame(Member::STATUS_ACTIVE, $ficha->status);

        $acceso = EmployeeAccess::query()->sole();
        $this->assertSame($user->id, $acceso->user_id);
        $this->assertSame((int) $identity->id, (int) $acceso->identity_id);
        $this->assertSame('manual', $acceso->source);
        $this->assertTrue($acceso->active);
        $this->assertSame('Aseo y mantenimiento', $acceso->position);
        $this->assertNull($acceso->starts_on);
        $this->assertNull($acceso->ends_on);
        $this->assertNull($acceso->access_days);
        $this->assertNull($acceso->access_windows);
        $this->assertSame('Marta Supervisora', $acceso->granted_by_name);

        // La puerta de recepción (el terminal) la ve como empleada vinculada.
        $fila = collect($this->getJson('/api/users?search='.self::PEDRO, $this->adminWithPermissions(['members.view']))->assertOk()->json('data'))
            ->firstWhere('id', $user->id);
        $this->assertNotNull($fila, 'Miembros la encuentra por documento.');
        $this->assertTrue($fila['access']['employee']['linked'] ?? null);
        $this->assertTrue($fila['access']['employee']['current'] ?? null);
        $this->assertSame('manual', $fila['access']['employee']['source'] ?? null);
    }

    public function test_agregar_personal_con_ficha_nueva_deja_traza_en_personal_y_en_miembros_y_avisa_del_socio_creado(): void
    {
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(), $this->adminWithPermissions(self::AGREGA))->assertCreated();

        $this->assertSame(1, AuditLog::query()->where('module', 'workforce')->where('entity', 'staff_profile')->count());
        // CONTRATO: §4.2 paso g, «AuditTrail × 2 (+ «Dio de alta a …» y
        // notifyMemberCreated si se creó la ficha)»: el texto de la ficha es el
        // de UserController::store.
        $this->assertSame(1, AuditLog::query()->where('module', 'Miembros')->where('summary', 'Dio de alta a Pedro Nuevo Ruiz')->count());
        $this->assertSame(1, AuditLog::query()->where('module', 'Miembros')->where('entity', 'acceso de empleado')->count());
        $this->assertSame(1, Notification::query()->where('title', 'Miembro creado')->count());
    }

    public function test_la_ficha_nueva_desde_personal_exige_telefono_y_fecha_de_nacimiento_validos(): void
    {
        $admin = $this->adminWithPermissions(self::AGREGA);
        $conteos = $this->conteos();
        $sinTelefono = $this->altaConFichaNueva();
        unset($sinTelefono['phone']);
        $sinFecha = $this->altaConFichaNueva();
        unset($sinFecha['member']['birth_date']);

        $this->postJson('/api/admin/workforce/staff', $sinTelefono, $admin)->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(['phone' => '+57 310 222 3344 ext 99']), $admin)
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/api/admin/workforce/staff', $sinFecha, $admin)->assertStatus(422)->assertJsonValidationErrors('member.birth_date');
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(['member' => ['birth_date' => 'no-es-fecha']]), $admin)
            ->assertStatus(422)->assertJsonValidationErrors('member.birth_date');
        // CONTRATO: §3.7 «válida y con la edad mínima de minRegistrationAge()»;
        // el formato del 422 no está fijado, solo que se rechaza.
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(['member' => ['birth_date' => '2027-01-01']]), $admin)
            ->assertStatus(422);
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(['member' => ['birth_date' => now()->subYears(10)->toDateString()]]), $admin)
            ->assertStatus(422);

        $this->assertSame($conteos, $this->conteos(), 'Ningún 422 deja identidad, perfil, ficha ni acceso.');
    }

    public function test_el_correo_de_la_ficha_nueva_tiene_que_ser_unico(): void
    {
        User::create(['name' => 'Otro Socio', 'email' => 'pedro@correo.test', 'password' => 'secret-password', 'status' => 'active']);
        $conteos = $this->conteos();

        // CONTRATO: §3.7 «email opcional y único», con la clave ANIDADA de la
        // aclaración A6 (DECISIONES-LEAD): `errors["member.email"]`, no `email`.
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(['member' => ['email' => 'pedro@correo.test']]), $this->adminWithPermissions(self::AGREGA))
            ->assertStatus(422)
            ->assertJsonValidationErrors('member.email')
            ->assertJsonMissingValidationErrors('email');

        $this->assertSame($conteos, $this->conteos());
    }

    // ── 3. Personal con ficha de socio existente ────────────────────────────

    public function test_agregar_personal_con_su_ficha_de_socio_confirmada_le_da_el_acceso_sin_tocar_plan_ni_pagos(): void
    {
        $socia = $this->socio(self::SOFIA, ['full_name' => 'Sofía Ramírez'], ['name' => 'Sofía Ramírez']);
        $this->conPago($socia);
        $antes = $this->intocable($socia);
        $usuarios = User::count();
        $fichas = Member::count();
        $this->travel(5)->minutes();
        $this->vigilarEscrituras(['users', 'members', 'payments']);

        $this->postJson('/api/admin/workforce/staff', $this->altaConFicha(self::SOFIA, 'Sofía Ramírez', $socia->user_id, [
            'starts_on' => null, 'ends_on' => null, 'access_days' => null, 'access_windows' => null, 'note' => null,
        ]), $this->adminWithPermissions(self::AGREGA))
            ->assertCreated()
            ->assertJsonPath('registration.result', 'created')
            ->assertJsonPath('registration.user_id', $socia->user_id)
            ->assertJsonPath('registration.member_created', false)
            ->assertJsonPath('registration.access', 'linked');

        $this->assertSame($usuarios, User::count());
        $this->assertSame($fichas, Member::count());
        $acceso = EmployeeAccess::query()->sole();
        $this->assertSame($socia->user_id, $acceso->user_id);
        $this->assertSame((int) Identity::query()->sole()->id, (int) $acceso->identity_id);
        $this->assertSame('Administrativo', $acceso->position);
        $this->assertTrue($acceso->active);
        $this->assertNull($socia->refresh()->identity_id);

        $despues = $this->intocable($socia);
        unset($antes['employee_access'], $despues['employee_access']);
        $this->assertSame($antes, $despues, 'Plan, pagos, usuario y ficha intactos.');
        $this->assertSame([], $this->escrituras);
    }

    public function test_agregar_personal_cuya_ficha_ya_tiene_acceso_heredado_lo_vincula_y_conserva_su_puerta(): void
    {
        $socia = $this->socio(self::SOFIA, ['full_name' => 'Sofía Ramírez'], ['name' => 'Sofía Ramírez']);
        $heredada = EmployeeAccess::create([
            'user_id' => $socia->user_id, 'position' => 'Asesora', 'source' => 'manual', 'active' => true,
            'starts_on' => '2026-12-01', 'ends_on' => '2027-12-31', 'access_days' => [1, 2, 3, 4, 5],
            'access_windows' => [['from' => '14:00', 'to' => '17:00', 'label' => null]], 'note' => 'Entrena después del turno',
            'granted_by_name' => 'administradora',
        ]);
        $antes = $this->filaSinVinculo($heredada->id);
        $this->travel(5)->minutes();

        // §3.7: si la ficha ya tiene acceso, el CRM manda `employee_access: {}`.
        $this->postJson('/api/admin/workforce/staff', $this->altaConFicha(self::SOFIA, 'Sofía Ramírez', $socia->user_id, []), $this->adminWithPermissions(self::AGREGA))
            ->assertCreated()
            ->assertJsonPath('registration.access', 'linked');

        $this->assertSame(1, EmployeeAccess::count());
        $vinculada = EmployeeAccess::query()->sole();
        $this->assertSame($heredada->id, $vinculada->id);
        $this->assertSame((int) Identity::query()->sole()->id, (int) $vinculada->identity_id);
        $this->assertSame('Administrativo', $vinculada->position);
        $this->assertSame($antes, $this->filaSinVinculo($heredada->id), 'Fechas, días, franjas, nota y quién la dio: igual.');
    }

    public function test_agregar_personal_sin_confirmar_la_ficha_de_socio_que_resuelve_el_documento_da_409_y_no_escribe_nada(): void
    {
        $socia = $this->socio(self::SOFIA, ['full_name' => 'Sofía Ramírez'], ['name' => 'Sofía Ramírez']);
        $this->conPago($socia);
        $otra = $this->socio('1075000909', ['full_name' => 'Otra Socia'], ['name' => 'Otra Socia']);
        $antes = $this->intocable($socia);
        $admin = $this->adminWithPermissions(self::AGREGA);
        $conteos = $this->conteos();

        $intentos = [
            'dice que no hay ficha y sí la hay' => $this->altaConFichaNueva(['full_name' => 'Sofía Ramírez', 'document' => self::SOFIA]),
            'confirma la ficha de otra persona' => $this->altaConFicha(self::SOFIA, 'Sofía Ramírez', $otra->user_id),
            // Con teléfono y fecha: que el 409 no dependa de validar antes la ficha nueva.
            'confirma una ficha y el documento no tiene ninguna' => $this->altaConFichaNueva(['full_name' => 'Nadie Aún', 'document' => '1075000902', 'member' => ['user_id' => $socia->user_id]]),
        ];
        foreach ($intentos as $caso => $cuerpo) {
            $this->postJson('/api/admin/workforce/staff', $cuerpo, $admin)
                ->assertStatus(409)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'member_mismatch')
                ->assertJsonPath('message', self::TEXTO_MEMBER_MISMATCH);
        }

        // CONTRATO: §8.1.3 «Sin confirmar → 409 `member_mismatch` y nada
        // escrito», con §4.2 paso 2 (conflictos de documento antes de
        // `ensureIdentity`): tampoco queda una identidad nueva.
        $this->assertSame($conteos, $this->conteos());
        $this->assertSame($antes, $this->intocable($socia));
    }

    // ── 4. Idempotencia y filas heredadas ───────────────────────────────────

    public function test_registrar_dos_veces_responde_already_registered_y_no_cambia_nada_ni_la_puerta(): void
    {
        $socia = $this->socio(self::LAURA, ['full_name' => 'Laura Gómez Rojas'], ['name' => 'Laura Gómez Rojas']);
        $admin = $this->adminWithPermissions(self::REGISTRA);
        $this->registrar($socia->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $admin)->assertCreated();
        $identity = Identity::query()->sole();
        $acceso = EmployeeAccess::query()->sole()->getAttributes();
        $perfil = StaffProfile::query()->sole()->getAttributes();
        $this->travel(5)->minutes();

        // CONTRATO: §3.4 «200 `already_registered` (no cambia nada, ni la
        // puerta)»: aunque el cuerpo traiga cargos y campos de puerta distintos.
        $this->registrar($socia->user_id, [
            'positions' => ['maintenance'],
            'identity_id' => $identity->uuid,
            'employee_access' => ['ends_on' => '2027-01-31', 'access_windows' => [['from' => '06:00', 'to' => '08:00', 'label' => null]], 'note' => 'Otra cosa'],
        ], $admin)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result', 'already_registered')
            ->assertJsonPath('identity_id', $identity->uuid);

        $this->assertSame(1, Identity::count());
        $this->assertSame(1, StaffProfile::count());
        $this->assertSame(1, EmployeeAccess::count());
        $this->assertSame($acceso, EmployeeAccess::query()->sole()->getAttributes(), 'La puerta no cambia.');
        $this->assertSame($perfil, StaffProfile::query()->sole()->getAttributes(), 'Los cargos se editan en Personal.');
    }

    public function test_registrar_la_fila_heredada_de_alguien_que_ya_esta_en_personal_la_vincula_conservando_su_id_y_su_puerta(): void
    {
        $eduard = $this->receptionist(self::EDUARD, 'Eduard Pérez');
        $socio = $this->socio(self::EDUARD, ['full_name' => 'Eduard Pérez'], ['name' => 'Eduard Pérez']);
        $heredada = EmployeeAccess::create([
            'user_id' => $socio->user_id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true,
            'starts_on' => '2026-12-01', 'ends_on' => '2027-12-31', 'access_days' => [1, 2, 3, 4, 5],
            'access_windows' => [['from' => '14:00', 'to' => '17:00', 'label' => null]], 'note' => 'Entrena después del turno',
            'granted_by_name' => 'administradora',
        ]);
        $antes = $this->filaSinVinculo($heredada->id);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->situacion($socio->user_id, $admin)
            ->assertJsonPath('access.employee.linked', false)
            ->assertJsonPath('workforce.situation', 'staff_active')
            ->assertJsonPath('workforce.access_link', 'unlinked')
            ->assertJsonPath('workforce.identity_id', $eduard->uuid)
            ->assertJsonPath('workforce.next_action', 'link')
            ->assertJsonPath('workforce.can_register', true);
        $this->travel(5)->minutes();

        $this->registrar($socio->user_id, ['identity_id' => $eduard->uuid], $admin)
            ->assertOk()
            ->assertJsonPath('result', 'linked')
            ->assertJsonPath('identity_id', $eduard->uuid)
            ->assertJsonPath('access.employee.linked', true)
            ->assertJsonPath('workforce.access_link', 'linked')
            ->assertJsonPath('workforce.next_action', 'none');

        $this->assertSame(1, EmployeeAccess::count());
        $vinculada = EmployeeAccess::query()->sole();
        $this->assertSame($heredada->id, $vinculada->id, 'El id del acceso se conserva.');
        $this->assertSame((int) $eduard->id, (int) $vinculada->identity_id);
        $this->assertSame('Recepción', $vinculada->position);
        $this->assertSame($antes, $this->filaSinVinculo($heredada->id), 'Fechas, días, franjas, nota y quién la dio: igual.');
        $this->assertSame(1, StaffProfile::count());
        $this->assertSame(1, Identity::count());
    }

    public function test_registrar_a_alguien_activo_en_personal_sin_acceso_le_crea_la_puerta_sin_restricciones(): void
    {
        // Eduard y Ana en producción: en Personal, sin puerta (`next_action = link`).
        $eduard = $this->receptionist(self::EDUARD, 'Eduard Pérez');
        $socio = $this->socio(self::EDUARD, ['full_name' => 'Eduard Pérez'], ['name' => 'Eduard Pérez']);

        $this->registrar($socio->user_id, ['identity_id' => $eduard->uuid], $this->adminNombrado('Marta Supervisora', self::REGISTRA))
            ->assertOk()
            ->assertJsonPath('result', 'linked');

        $acceso = EmployeeAccess::query()->sole();
        $this->assertSame($socio->user_id, $acceso->user_id);
        $this->assertSame((int) $eduard->id, (int) $acceso->identity_id);
        $this->assertSame('manual', $acceso->source);
        $this->assertTrue($acceso->active);
        $this->assertSame('Recepción', $acceso->position);
        $this->assertNull($acceso->starts_on);
        $this->assertNull($acceso->ends_on);
        $this->assertNull($acceso->access_days);
        $this->assertNull($acceso->access_windows);
        $this->assertNull($acceso->note);
        $this->assertSame('Marta Supervisora', $acceso->granted_by_name);
        $this->assertSame(1, StaffProfile::count());
    }

    public function test_registrar_a_alguien_que_ya_esta_en_personal_conserva_sus_cargos_aunque_el_formulario_mande_otros(): void
    {
        $eduard = $this->receptionist(self::EDUARD, 'Eduard Pérez');
        $socio = $this->socio(self::EDUARD, ['full_name' => 'Eduard Pérez'], ['name' => 'Eduard Pérez']);

        $this->registrar($socio->user_id, ['positions' => ['maintenance'], 'identity_id' => $eduard->uuid], $this->adminWithPermissions(self::REGISTRA))
            ->assertOk()
            ->assertJsonPath('result', 'linked');

        $this->assertSame(['receptionist'], StaffProfile::query()->sole()->positions, '§3.4: los cargos se editan en Personal.');
        $this->assertSame('Recepción', EmployeeAccess::query()->sole()->position);
    }

    public function test_registrar_a_alguien_de_baja_en_personal_lo_reactiva_con_su_puerta(): void
    {
        $ana = $this->receptionist(self::ANA, 'Ana Torres');
        StaffProfile::query()->where('identity_id', $ana->id)->update(['status' => 'inactive', 'deactivated_at' => now()]);
        $socia = $this->socio(self::ANA, ['full_name' => 'Ana Torres'], ['name' => 'Ana Torres']);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->situacion($socia->user_id, $admin)
            ->assertJsonPath('workforce.situation', 'staff_inactive')
            ->assertJsonPath('workforce.staff.status', 'inactive')
            ->assertJsonPath('workforce.next_action', 'reactivate')
            ->assertJsonPath('workforce.can_register', true);
        $this->travel(5)->minutes();

        $this->registrar($socia->user_id, ['identity_id' => $ana->uuid], $admin)
            ->assertOk()
            ->assertJsonPath('result', 'reactivated')
            ->assertJsonPath('workforce.situation', 'staff_active');

        $perfil = StaffProfile::query()->sole();
        $this->assertSame(StaffProfile::STATUS_ACTIVE, $perfil->status);
        $this->assertNull($perfil->deactivated_at);
        $this->assertSame(['receptionist'], $perfil->positions);
        $acceso = EmployeeAccess::query()->sole();
        $this->assertSame((int) $ana->id, (int) $acceso->identity_id);
        $this->assertTrue($acceso->active);
        $this->assertNull($acceso->revoked_at);
        $this->assertSame(1, ClassEvent::query()->where('type', 'staff.updated')->where('reason', 'updated')->where('subject', $ana->uuid)->count());
        $this->assertSame(1, AuditLog::query()->where('module', 'workforce')->where('summary', 'like', 'Reactivó%')->count());
    }

    public function test_agregar_dos_veces_en_personal_no_duplica_usuario_ficha_identidad_ni_puerta(): void
    {
        // El doble clic en «Agregar»: la segunda petición llega con el mismo cuerpo.
        $admin = $this->adminWithPermissions(self::AGREGA);
        // La primera crea la ficha (si no, la prueba pasaría por el alta deprecada).
        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(), $admin)
            ->assertCreated()
            ->assertJsonPath('registration.member_created', true);
        $conteos = $this->conteos();

        $res = $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(), $admin)->assertStatus(409);

        // CONTRATO: §4.2 no fija qué comprobación sale antes; las dos son 409
        // sin escritura (`staff_profile_exists` §3.7, `member_mismatch` §3.8).
        $this->assertContains($res->json('code'), ['staff_profile_exists', 'member_mismatch']);
        $this->assertSame($conteos, $this->conteos());
    }

    // ── Cargos e identidad confirmada ───────────────────────────────────────

    public function test_registrar_a_una_persona_nueva_exige_cargos_de_personal_validos_y_no_escribe_nada(): void
    {
        $socio = $this->socio(self::PEDRO, ['full_name' => 'Pedro Ruiz'], ['name' => 'Pedro Ruiz']);
        $admin = $this->adminWithPermissions(self::REGISTRA);
        $conteos = $this->conteos();

        $intentos = [
            'sin cargos' => ['identity_id' => null],
            'lista vacía' => ['positions' => [], 'identity_id' => null],
            'cargo de entrenador' => ['positions' => ['trainer_floor'], 'identity_id' => null],
            'cargo que no existe' => ['positions' => ['gerente'], 'identity_id' => null],
        ];
        foreach ($intentos as $caso => $cuerpo) {
            $res = $this->registrar($socio->user_id, $cuerpo, $admin)->assertStatus(422);
            // CONTRATO: §3.4 «positions: obligatorio SOLO si hay que crear el
            // perfil», «mismas reglas que POST staff» → error de validación.
            $this->assertNotEmpty(
                array_filter(array_keys((array) $res->json('errors')), fn (string $k) => str_starts_with($k, 'positions')),
                "{$caso}: el 422 nombra `positions`.",
            );
        }

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_registrar_con_una_identidad_que_no_es_la_del_documento_da_409_identity_mismatch_sin_escribir(): void
    {
        $socio = $this->socio(self::PEDRO, ['full_name' => 'Pedro Ruiz'], ['name' => 'Pedro Ruiz']);
        $otra = app(IdentityLinkService::class)->ensureIdentity('1075000999');
        $admin = $this->adminWithPermissions(self::REGISTRA);
        $conteos = $this->conteos();

        // Persona nueva para el servidor, pero el CRM dice haber visto a alguien.
        // Como en el alta de Personal (StaffRecordTest): tampoco crea la identidad.
        $this->registrar($socio->user_id, ['positions' => ['receptionist'], 'identity_id' => (string) Str::uuid()], $admin)
            ->assertStatus(409)->assertJsonPath('code', 'identity_mismatch');
        $this->assertSame($conteos, $this->conteos());

        // El documento sí tiene identidad, pero no la que se vio.
        app(IdentityLinkService::class)->ensureIdentity(self::PEDRO);
        $conteos = $this->conteos();
        $this->registrar($socio->user_id, ['positions' => ['receptionist'], 'identity_id' => $otra->uuid], $admin)
            ->assertStatus(409)->assertJsonPath('code', 'identity_mismatch');
        $this->assertSame($conteos, $this->conteos());
    }

    // ── 7. Documentos ───────────────────────────────────────────────────────

    public function test_una_ficha_con_documentos_distintos_en_usuario_y_app_se_bloquea_sin_elegir_uno(): void
    {
        $socio = $this->socio('1075000310', ['document_number' => '1075000311']);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->situacion($socio->user_id, $admin)
            ->assertJsonPath('workforce.blocked_reason', 'document_mismatch')
            ->assertJsonPath('workforce.next_action', 'none')
            ->assertJsonPath('workforce.can_register', false);
        $conteos = $this->conteos();

        $this->registrar($socio->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $admin)
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'member_document_mismatch')
            ->assertJsonPath('message', self::TEXTO_DOCUMENT_MISMATCH);

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_un_documento_con_puntos_que_coincide_normalizado_no_es_una_discrepancia(): void
    {
        // §3.8: se comparan NORMALIZADOS. «1.075.000.312» y «1075000312» son el mismo.
        $socio = $this->socio('1.075.000.312', ['document_number' => '1075000312']);

        $this->registrar($socio->user_id, ['positions' => ['receptionist'], 'identity_id' => null], $this->adminWithPermissions(self::REGISTRA))
            ->assertCreated()
            ->assertJsonPath('result', 'created');

        $this->assertSame('1075000312', Identity::query()->sole()->document_normalized);
    }

    public function test_una_ficha_sin_documento_no_se_registra(): void
    {
        $sinDocumento = User::create(['name' => 'Sin Documento', 'email' => 'sin-doc-'.uniqid().'@ironbody.test', 'password' => 'secret-password', 'status' => 'active']);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->situacion($sinDocumento->id, $admin)
            ->assertJsonPath('workforce.blocked_reason', 'document_missing')
            ->assertJsonPath('workforce.can_register', false);
        $conteos = $this->conteos();

        $this->registrar($sinDocumento->id, ['positions' => ['receptionist'], 'identity_id' => null], $admin)
            ->assertStatus(422)
            ->assertJsonPath('code', 'member_document_missing')
            ->assertJsonPath('message', self::TEXTO_DOCUMENT_MISSING);

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_un_documento_que_aparece_en_dos_fichas_bloquea_y_nunca_se_elige_una(): void
    {
        // Como #1022/#7720 en producción: un usuario antiguo con el documento
        // con puntos y sin ficha de la app, y otra ficha con el mismo número.
        $antiguo = User::create(['name' => 'Usuario Antiguo', 'email' => 'antiguo-'.uniqid().'@ironbody.test', 'password' => 'secret-password', 'document' => '1.075.000.777', 'status' => 'active']);
        $socia = $this->socio('1075000777', ['full_name' => 'Yuri Andrea Socia']);
        $admin = $this->adminWithPermissions(self::AGREGA);

        $this->situacion($socia->user_id, $admin)
            ->assertJsonPath('workforce.blocked_reason', 'document_duplicate')
            ->assertJsonPath('workforce.can_register', false);
        $conteos = $this->conteos();

        foreach ([$socia->user_id, $antiguo->id] as $userId) {
            $this->registrar($userId, ['positions' => ['receptionist'], 'identity_id' => null], $admin)
                ->assertStatus(409)
                ->assertJsonPath('code', 'member_document_duplicate')
                ->assertJsonPath('message', self::TEXTO_DOCUMENT_DUPLICATE);
        }
        // CONTRATO: §3.8 «member_document_duplicate: el documento resuelve a
        // otra ficha» también desde Personal, aunque el CRM confirme una de ellas.
        $this->postJson('/api/admin/workforce/staff', $this->altaConFicha('1075000777', 'Yuri Andrea Socia', $socia->user_id), $admin)
            ->assertStatus(409)
            ->assertJsonPath('code', 'member_document_duplicate');

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_si_la_identidad_ya_tiene_la_puerta_en_otra_ficha_no_se_abre_una_segunda(): void
    {
        // Nora se registró con su ficha antigua (después le corrigieron el
        // documento ahí) y ahora tiene otra ficha con su documento.
        $nora = app(IdentityLinkService::class)->ensureIdentity(self::NORA);
        StaffProfile::create(['identity_id' => $nora->id, 'full_name' => 'Nora Pérez', 'positions' => ['receptionist'], 'status' => 'active']);
        $antigua = $this->socio('1075000690', ['full_name' => 'Nora Pérez'], ['name' => 'Nora Pérez']);
        EmployeeAccess::query()->forceCreate([
            'user_id' => $antigua->user_id, 'identity_id' => $nora->id, 'position' => 'Recepción', 'source' => 'manual', 'active' => true,
        ]);
        $nueva = $this->socio(self::NORA, ['full_name' => 'Nora Pérez'], ['name' => 'Nora Pérez']);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->situacion($nueva->user_id, $admin)
            ->assertJsonPath('workforce.blocked_reason', 'identity_access_elsewhere')
            ->assertJsonPath('workforce.can_register', false);
        $conteos = $this->conteos();

        $this->registrar($nueva->user_id, ['identity_id' => $nora->uuid], $admin)
            ->assertStatus(409)
            ->assertJsonPath('code', 'identity_access_elsewhere')
            ->assertJsonPath('user_id', $antigua->user_id)
            ->assertJsonPath('message', self::TEXTO_ACCESS_ELSEWHERE);

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_un_menor_de_edad_no_se_crea_como_socio_desde_personal(): void
    {
        $conteos = $this->conteos();

        $this->postJson('/api/admin/workforce/staff', $this->altaConFichaNueva(['member' => ['birth_date' => now()->subYears(16)->toDateString()]]), $this->adminWithPermissions(self::AGREGA))
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'member_minor_unsupported')
            ->assertJsonPath('message', self::TEXTO_MINOR);

        $this->assertSame($conteos, $this->conteos());
    }

    // ── Entrenadores ────────────────────────────────────────────────────────

    public function test_un_entrenador_activo_recibe_la_puerta_vinculada_sin_perfil_de_personal(): void
    {
        $coach = $this->trainerPerson(self::CARLOS, [TrainerRole::FLOOR, TrainerRole::FUNCTIONAL], 'Carlos Pérez');
        $socio = $this->socio(self::CARLOS, ['full_name' => 'Carlos Pérez'], ['name' => 'Carlos Pérez']);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->situacion($socio->user_id, $admin)
            ->assertJsonPath('workforce.situation', 'trainer_active')
            ->assertJsonPath('workforce.trainer.id', $coach->id)
            ->assertJsonPath('workforce.trainer.status', 'active')
            ->assertJsonPath('workforce.staff', null)
            ->assertJsonPath('workforce.next_action', 'trainer_access')
            ->assertJsonPath('workforce.can_register', true);

        $this->registrar($socio->user_id, ['identity_id' => $coach->identity->uuid], $admin)
            ->assertOk()
            ->assertJsonPath('result', 'linked')
            ->assertJsonPath('workforce.situation', 'trainer_active')
            ->assertJsonPath('workforce.access_link', 'linked')
            ->assertJsonPath('workforce.next_action', 'none');

        $this->assertSame(0, StaffProfile::count(), 'Un entrenador nunca recibe perfil de personal.');
        $acceso = EmployeeAccess::query()->sole();
        $this->assertSame((int) $coach->identity_id, (int) $acceso->identity_id);
        $this->assertSame('manual', $acceso->source);
        $this->assertTrue($acceso->active);
        $this->assertSame('Entrenador de planta · Entrenador funcional', $acceso->position, 'I5: las etiquetas de sus roles, en orden del catálogo.');
        $this->assertSame('active', $coach->refresh()->status);
    }

    public function test_los_cargos_de_personal_del_formulario_no_le_crean_perfil_a_un_entrenador(): void
    {
        $coach = $this->trainerPerson(self::CARLOS, [TrainerRole::FLOOR], 'Carlos Pérez');
        $socio = $this->socio(self::CARLOS, ['full_name' => 'Carlos Pérez'], ['name' => 'Carlos Pérez']);

        // CONTRATO: §3.4 «perfil de personal… nunca si hay entrenador» y
        // «si el perfil ya existe se conservan sus cargos»: se ignoran, como
        // en `link`, y el resultado es el mismo `linked`.
        $this->registrar($socio->user_id, ['positions' => ['receptionist'], 'identity_id' => $coach->identity->uuid], $this->adminWithPermissions(self::REGISTRA))
            ->assertOk()
            ->assertJsonPath('result', 'linked');

        $this->assertSame(0, StaffProfile::count());
        $this->assertSame('Entrenador de planta', EmployeeAccess::query()->sole()->position);
    }

    public function test_agregar_personal_con_el_documento_de_un_entrenador_da_409_trainer_profile_exists_con_o_sin_bloques(): void
    {
        $this->trainerPerson('1075000521', [TrainerRole::FLOOR], 'Carlos Pérez');
        $inactivo = $this->trainerPerson('1075000522', [TrainerRole::FUNCTIONAL], 'Camilo Torres');
        $inactivo->forceFill(['status' => 'inactive'])->save();
        $admin = $this->adminWithPermissions(self::AGREGA);
        $conteos = $this->conteos();

        foreach (['1075000521', '1075000522'] as $documento) {
            $deprecada = ['full_name' => 'Alguien', 'document' => $documento, 'positions' => ['receptionist']];
            $conBloques = $this->altaConFichaNueva(['full_name' => 'Alguien', 'document' => $documento]);
            foreach ([$deprecada, $conBloques] as $cuerpo) {
                $this->postJson('/api/admin/workforce/staff', $cuerpo, $admin)
                    ->assertStatus(409)
                    ->assertJsonPath('ok', false)
                    ->assertJsonPath('code', 'trainer_profile_exists')
                    ->assertJsonPath('message', self::TEXTO_TRAINER_PROFILE_EXISTS);
            }
        }

        $this->assertSame(0, StaffProfile::count(), '«El cargo de personal se suma» ya no existe.');
        $this->assertSame($conteos, $this->conteos());
    }

    // ── Alta deprecada ──────────────────────────────────────────────────────

    public function test_el_alta_de_personal_sin_los_bloques_nuevos_sigue_como_hoy_y_no_toca_la_puerta(): void
    {
        $socia = $this->socio(self::SOFIA, ['full_name' => 'Sofía Ramírez'], ['name' => 'Sofía Ramírez']);
        $acceso = $this->conPagoYAccesoGratuito($socia);
        $antes = $this->intocable($socia);
        $fila = (array) DB::table('employee_accesses')->where('id', $acceso->id)->first();
        $this->travel(5)->minutes();

        $this->postJson('/api/admin/workforce/staff', ['full_name' => 'Sofía Ramírez', 'document' => self::SOFIA, 'positions' => ['administrative']], $this->adminWithPermissions(['workforce.manage']))
            ->assertCreated()
            ->assertJsonPath('data.positions.0.key', 'administrative')
            ->assertJsonPath('registration', null);

        $this->assertSame($fila, (array) DB::table('employee_accesses')->where('id', $acceso->id)->first(), 'Sin bloque, la puerta heredada ni se vincula ni se toca.');
        $this->assertSame($antes, $this->intocable($socia));
        $this->assertSame(1, StaffProfile::count());
    }
}
