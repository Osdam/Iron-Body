<?php

namespace Tests\Feature\Members;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Identity\IdentityLinkService;
use App\Services\Membership\MembershipAccess;
use App\Services\Membership\PlanAccessRules;
use App\Services\Payments\MembershipPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * EL EMPLEADO ENTRA PORQUE TRABAJA AQUÍ, NO PORQUE COMPRÓ UN PLAN.
 *
 * EL PROBLEMA QUE CIERRA. Para que un empleado pudiera entrenar había que
 * venderle una membresía. Eso es un cobro que nadie cobró —aparece en las
 * cifras como si alguien hubiera pagado— y, peor, no se acaba cuando se acaba
 * el trabajo: el día que renuncia sigue con su plan vigente hasta que alguien
 * se acuerda de ir a quitárselo.
 *
 * LO QUE SE FIJA AQUÍ
 *   · un empleado sin plan entra, y no hace falta inventarle una membresía;
 *   · sus horas son las mismas horas valle de los planes, con la misma clase,
 *     porque lo normal es que entrene fuera de su turno;
 *   · se apaga con un interruptor y deja de entrar ese mismo día;
 *   · convive con una membresía pagada: un entrenador puede ser empleado Y
 *     socio, y entonces entra por la puerta que esté abierta;
 *   · entrar como empleado NO gasta una entrada de un plan por consumo.
 */
class EmployeeAccessTest extends TestCase
{
    use RefreshDatabase;

    private array $h;

    private Admin $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = Admin::create([
            'name' => 'Dueño Iron Body',
            'email' => 'empleado-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'role' => Admin::ROLE_SUPER_ADMIN,
            'status' => 'active',
        ]);
        $this->h = $this->actingAsAdmin($this->dueno);
    }

    private function hoy(): CarbonImmutable
    {
        return MembershipPeriod::today();
    }

    private function persona(array $attrs = []): User
    {
        return User::create(array_merge([
            'name' => 'Laura Entrenadora',
            'email' => 'persona-'.uniqid().'@example.com',
            'password' => 'secret',
            'status' => 'active',
        ], $attrs));
    }

    /** El acceso resuelto, a una hora concreta del día de hoy. */
    private function acceso(User $user, ?int $hora = null): array
    {
        $momento = $hora === null ? null : $this->hoy()->setTime($hora, 0);

        return app(MembershipAccess::class)->state($user->refresh(), $momento);
    }

    /**
     * La puerta HEREDADA, como las que ya tiene producción. Desde el registro
     * unificado (contrato §7.6.6) el PUT ya no crea filas, así que la primera
     * vez nace por modelo, como en `MemberKit::conPagoYAccesoGratuito`; el
     * cuerpo lo sigue aplicando el PUT real, que es lo que estos tests ejercitan.
     */
    private function conceder(User $user, array $cuerpo = []): \Illuminate\Testing\TestResponse
    {
        EmployeeAccess::firstOrCreate(['user_id' => $user->id], [
            'source' => 'manual',
            'active' => true,
            'granted_by' => $this->dueno->id,
            'granted_by_name' => $this->dueno->name,
        ]);

        return $this->putJson("/api/users/{$user->id}/employee-access", $cuerpo, $this->h);
    }

    // ── La puerta del empleado ──────────────────────────────────────────────

    public function test_un_empleado_sin_plan_entra(): void
    {
        $user = $this->persona();

        // Esto es lo que antes obligaba a venderle una mensualidad.
        $this->assertFalse($this->acceso($user)['can_enter']);

        $this->conceder($user, ['position' => 'Entrenador'])->assertOk();

        $acceso = $this->acceso($user);
        $this->assertTrue($acceso['can_enter']);
        $this->assertSame(MembershipAccess::VIA_EMPLOYEE, $acceso['via']);
        $this->assertSame('Entrenador', $acceso['employee']['position']);
        // Y sigue sin membresía: no se le inventó ninguna por la puerta de atrás.
        $this->assertNull($user->refresh()->membership_end_date);
        $this->assertNull($acceso['plan']);
    }

    public function test_las_horas_del_empleado_son_las_mismas_horas_valle_de_un_plan(): void
    {
        // «Puede entrenar de 2 a 5», que es cuando no está en su turno.
        $user = $this->persona();
        $this->conceder($user, [
            'position' => 'Recepción',
            'access_windows' => [['from' => '14:00', 'to' => '17:00']],
        ])->assertOk();

        $this->assertTrue($this->acceso($user, 15)['can_enter']);

        $fuera = $this->acceso($user, 9);
        $this->assertFalse($fuera['can_enter']);
        $this->assertSame(MembershipAccess::REASON_HOURS, $fuera['reason']);
        // El texto le habla de SU acceso, no de «su plan»: no tiene ninguno.
        $this->assertStringContainsString('acceso de empleado', $fuera['message']);
        $this->assertStringContainsString('14:00', $fuera['message']);
    }

    public function test_los_dias_del_empleado_tambien_limitan(): void
    {
        $user = $this->persona();
        $manana = $this->hoy()->addDay();

        // Solo el día de mañana: hoy tiene que quedar fuera.
        $this->conceder($user, ['access_days' => [$manana->isoWeekday()]])->assertOk();

        $hoy = $this->acceso($user, 10);
        $this->assertFalse($hoy['can_enter']);
        $this->assertSame(MembershipAccess::REASON_WEEKDAY, $hoy['reason']);

        $this->assertTrue(
            app(MembershipAccess::class)->state($user->refresh(), $manana->setTime(10, 0))['can_enter'],
        );
    }

    public function test_renuncia_y_deja_de_entrar_hoy_mismo(): void
    {
        $user = $this->persona();
        $this->conceder($user, ['position' => 'Aseo'])->assertOk();
        $this->assertTrue($this->acceso($user)['can_enter']);

        $this->deleteJson("/api/users/{$user->id}/employee-access", [], $this->h)->assertOk();

        $acceso = $this->acceso($user);
        $this->assertFalse($acceso['can_enter']);
        $this->assertStringContainsString('acceso de empleado', (string) $acceso['message']);

        // La fila NO se borra: queda quién lo cortó y cuándo. «¿Desde cuándo y
        // hasta cuándo entró gratis?» tiene que poder contestarse.
        $empleo = EmployeeAccess::where('user_id', $user->id)->firstOrFail();
        $this->assertFalse($empleo->active);
        $this->assertNotNull($empleo->revoked_at);
        $this->assertSame('Dueño Iron Body', $empleo->revoked_by_name);
        $this->assertSame('Aseo', $empleo->position);
    }

    public function test_un_contrato_con_fecha_de_fin_se_apaga_solo(): void
    {
        // El practicante de tres meses: nadie tiene que acordarse de nada.
        $user = $this->persona();
        $this->conceder($user, ['ends_on' => $this->hoy()->subDay()->toDateString()])->assertOk();

        $acceso = $this->acceso($user);
        $this->assertFalse($acceso['can_enter']);
        $this->assertStringContainsString('terminó el', (string) $acceso['message']);
        // Sigue constando como empleado, con su permiso ya vencido.
        $this->assertFalse($acceso['employee']['current']);
        $this->assertTrue($acceso['employee']['active']);
    }

    public function test_un_permiso_que_aun_no_empieza_no_abre(): void
    {
        $user = $this->persona();
        $this->conceder($user, ['starts_on' => $this->hoy()->addDays(3)->toDateString()])->assertOk();

        $this->assertFalse($this->acceso($user)['can_enter']);
    }

    // ── Las dos puertas a la vez ────────────────────────────────────────────

    public function test_el_entrenador_que_ademas_paga_su_membresia_entra_a_cualquier_hora(): void
    {
        // Es empleado con franja de 14 a 17, Y socio con un plan normal. A las
        // nueve de la mañana entra: lo que le abre es lo que pagó.
        $plan = Plan::create(['name' => 'Mensual', 'price' => 90000, 'duration_days' => 30, 'active' => true]);
        $user = $this->persona([
            'plan' => $plan->name,
            'membership_start_date' => $this->hoy()->subDays(5)->toDateString(),
            'membership_end_date' => $this->hoy()->addDays(25)->toDateString(),
        ]);
        $this->conceder($user, ['access_windows' => [['from' => '14:00', 'to' => '17:00']]])->assertOk();

        $manana = $this->acceso($user, 9);
        $this->assertTrue($manana['can_enter']);
        $this->assertSame(MembershipAccess::VIA_MEMBERSHIP, $manana['via']);

        // Y en su franja de empleado entra por esa puerta.
        $this->assertSame(MembershipAccess::VIA_EMPLOYEE, $this->acceso($user, 15)['via']);
    }

    public function test_al_socio_vencido_que_ademas_es_empleado_se_le_dice_lo_de_la_membresia(): void
    {
        // Tiene las dos puertas y las dos cerradas. El motivo útil es el que
        // puede arreglar: su membresía venció. Lo otro ya lo sabe.
        $plan = Plan::create(['name' => 'Mensual', 'price' => 90000, 'duration_days' => 30, 'active' => true]);
        $user = $this->persona([
            'plan' => $plan->name,
            'membership_start_date' => $this->hoy()->subDays(40)->toDateString(),
            'membership_end_date' => $this->hoy()->subDays(10)->toDateString(),
        ]);
        $this->conceder($user, ['access_windows' => [['from' => '14:00', 'to' => '17:00']]])->assertOk();

        $acceso = $this->acceso($user, 9);
        $this->assertFalse($acceso['can_enter']);
        $this->assertSame(MembershipAccess::REASON_EXPIRED, $acceso['reason']);
    }

    public function test_entrar_como_empleado_no_gasta_una_entrada_del_plan(): void
    {
        // Tiene un plan por consumo Y acceso de empleado. Si entra en su franja
        // de empleado, las 15 entradas que compró siguen enteras: esa entrada
        // no se la vendió nadie.
        $plan = Plan::create([
            'name' => 'Valera', 'price' => 65000, 'duration_days' => 30,
            'access_mode' => PlanAccessRules::MODE_ENTRIES, 'entry_credits' => 15, 'active' => true,
        ]);
        $inicio = $this->hoy()->subDays(5);
        $user = $this->persona([
            'plan' => $plan->name,
            'membership_start_date' => $inicio->toDateString(),
            'membership_end_date' => $inicio->addDays(30)->toDateString(),
        ]);
        Payment::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'amount' => $plan->price,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => $inicio->setTime(9, 0),
            'period_start' => $inicio->toDateString(), 'period_end' => $inicio->addDays(30)->toDateString(),
        ]);
        $this->conceder($user, ['access_windows' => [['from' => '14:00', 'to' => '17:00']]])->assertOk();

        $comoEmpleado = $this->acceso($user, 15);
        $this->assertSame(MembershipAccess::VIA_EMPLOYEE, $comoEmpleado['via']);
        $this->assertFalse(MembershipAccess::consumesEntry($comoEmpleado, true));

        // Y por la puerta de la membresía sí se gasta, como siempre.
        $comoSocio = $this->acceso($user, 9);
        $this->assertSame(MembershipAccess::VIA_MEMBERSHIP, $comoSocio['via']);
        $this->assertTrue(MembershipAccess::consumesEntry($comoSocio, true));
    }

    /**
     * Socio del plan Valera (15 entradas) que además es empleado de 14 a 17.
     * El reloj va en UTC, como en producción: el día del gimnasio lo calcula
     * el código.
     */
    private function valeraQueAdemasEsEmpleado(): User
    {
        $plan = Plan::create([
            'name' => 'Valera', 'price' => 65000, 'duration_days' => 30,
            'access_mode' => PlanAccessRules::MODE_ENTRIES, 'entry_credits' => 15, 'active' => true,
        ]);
        $inicio = $this->hoy()->subDays(5);
        $user = $this->persona([
            'plan' => $plan->name,
            'membership_start_date' => $inicio->toDateString(),
            'membership_end_date' => $inicio->addDays(30)->toDateString(),
        ]);
        Payment::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'amount' => $plan->price,
            'method' => 'cash', 'status' => 'paid', 'paid_at' => $inicio->setTime(9, 0)->utc(),
            'period_start' => $inicio->toDateString(), 'period_end' => $inicio->addDays(30)->toDateString(),
        ]);
        $this->conceder($user, ['access_windows' => [['from' => '14:00', 'to' => '17:00']]])->assertOk();

        return $user;
    }

    /** Lo que manda el lector de la sede al reconocer a alguien en la puerta. */
    private function entraPorLaPuerta(User $user): array
    {
        return $this->postJson('/api/attendances', [
            'user_id' => $user->id, 'action' => 'entry', 'source' => 'facial',
        ], $this->h)->assertStatus(201)->json();
    }

    public function test_el_dia_que_entra_como_empleado_no_se_descuenta_de_sus_entradas(): void
    {
        // Miércoles a las 15:00 de Neiva: dentro de su franja de empleado.
        $this->travelTo(CarbonImmutable::parse('2026-10-14 15:00', MembershipAccess::TZ)->utc());
        $user = $this->valeraQueAdemasEsEmpleado();

        $res = $this->entraPorLaPuerta($user);

        $this->assertSame(
            MembershipAccess::VIA_EMPLOYEE,
            \App\Models\Attendance::where('user_id', $user->id)->firstOrFail()->access_via,
        );
        // El registro se guardó, pero esa entrada no la vendió nadie: las 15
        // que compró siguen enteras. Antes se contaba como un día gastado.
        $this->assertSame(0, $res['access']['entries']['used']);
        $this->assertSame(15, $res['access']['entries']['left']);
        $this->assertFalse($res['access']['entries']['used_today']);
    }

    public function test_la_entrada_por_la_membresia_si_se_descuenta(): void
    {
        // El martes entró como empleado (15:00); el miércoles vuelve a las
        // 9:00, fuera de su franja, y le abre lo que pagó.
        $this->travelTo(CarbonImmutable::parse('2026-10-13 15:00', MembershipAccess::TZ)->utc());
        $user = $this->valeraQueAdemasEsEmpleado();
        $this->entraPorLaPuerta($user);

        $this->travelTo(CarbonImmutable::parse('2026-10-14 09:00', MembershipAccess::TZ)->utc());
        $res = $this->entraPorLaPuerta($user);

        $this->assertSame(
            MembershipAccess::VIA_MEMBERSHIP,
            \App\Models\Attendance::where('user_id', $user->id)->orderByDesc('id')->firstOrFail()->access_via,
        );
        // Un día pagado (el miércoles), no dos.
        $this->assertSame(1, $res['access']['entries']['used']);
        $this->assertSame(14, $res['access']['entries']['left']);
        $this->assertTrue($res['access']['entries']['used_today']);
        $this->assertSame('2026-10-14', $res['access']['entries']['last_entry_on']);
    }

    // ── Lo que viaja al terminal ────────────────────────────────────────────

    public function test_el_listado_que_lee_el_terminal_trae_el_acceso_de_empleado(): void
    {
        // El terminal sincroniza con GET /api/users y decide en la puerta con
        // lo que venga ahi. Si este bloque no viaja, el lector no sabe que es
        // empleado y le dice «membresia vencida» a alguien que si puede
        // entrar: justo lo que pasaba.
        $user = $this->persona([
            'plan' => 'Mensual',
            'membership_start_date' => $this->hoy()->subDays(40)->toDateString(),
            'membership_end_date' => $this->hoy()->subDay()->toDateString(),
        ]);
        $this->conceder($user, [
            'position' => 'Especial',
            'starts_on' => $this->hoy()->toDateString(),
            'ends_on' => $this->hoy()->addDays(60)->toDateString(),
        ])->assertOk();

        $fila = collect($this->getJson('/api/users', $this->h)->assertOk()->json('data'))
            ->firstWhere('id', $user->id);

        $this->assertNotNull($fila, 'el socio tiene que salir en el listado');
        $this->assertNotNull($fila['access']['employee'] ?? null, 'falta el bloque employee');
        $this->assertTrue($fila['access']['employee']['current'], 'su permiso vale hoy');
        $this->assertSame('Especial', $fila['access']['employee']['position']);
        // Y el veredicto completo: entra, aunque la membresia este vencida.
        $this->assertTrue($fila['access']['can_enter']);
        $this->assertSame(MembershipAccess::VIA_EMPLOYEE, $fila['access']['via']);
    }

    // ── El registro de quién entra ──────────────────────────────────────────

    public function test_la_asistencia_guarda_que_entro_como_empleado(): void
    {
        // Sin esto no hay forma de contestar «a que hora entran los empleados»:
        // un entrenador que ademas paga su membresia queda indistinguible de
        // cualquier otro socio, porque lo que los separa no es el nombre sino
        // la puerta que usaron.
        $user = $this->persona();
        $this->conceder($user, ['position' => 'Entrenador'])->assertOk();

        $this->postJson('/api/attendances', [
            'user_id' => $user->id, 'action' => 'entry', 'source' => 'manual',
        ], $this->h)->assertStatus(201);

        $marcaje = \App\Models\Attendance::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(MembershipAccess::VIA_EMPLOYEE, $marcaje->access_via);
        $this->assertSame('Entrenador', $marcaje->employee_role);
    }

    public function test_el_socio_normal_queda_marcado_como_membresia(): void
    {
        $plan = Plan::create(['name' => 'Mensual', 'price' => 90000, 'duration_days' => 30, 'active' => true]);
        $user = $this->persona([
            'plan' => $plan->name,
            'membership_start_date' => $this->hoy()->subDays(5)->toDateString(),
            'membership_end_date' => $this->hoy()->addDays(25)->toDateString(),
        ]);

        $this->postJson('/api/attendances', [
            'user_id' => $user->id, 'action' => 'entry', 'source' => 'manual',
        ], $this->h)->assertStatus(201);

        $marcaje = \App\Models\Attendance::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(MembershipAccess::VIA_MEMBERSHIP, $marcaje->access_via);
        $this->assertNull($marcaje->employee_role);
    }

    public function test_el_cargo_queda_congelado_aunque_despues_renuncie(): void
    {
        $user = $this->persona();
        $this->conceder($user, ['position' => 'Recepción'])->assertOk();
        $this->postJson('/api/attendances', [
            'user_id' => $user->id, 'action' => 'entry', 'source' => 'manual',
        ], $this->h)->assertStatus(201);

        $this->deleteJson("/api/users/{$user->id}/employee-access", [], $this->h)->assertOk();

        // Dejo de trabajar aqui, pero aquel dia entro como recepcionista.
        $this->assertSame(
            'Recepción',
            \App\Models\Attendance::where('user_id', $user->id)->firstOrFail()->employee_role,
        );
    }

    // ── Quién puede concederlo ──────────────────────────────────────────────

    public function test_recepcion_no_reparte_accesos_gratuitos(): void
    {
        $user = $this->persona();
        $this->h = $this->actingAsAdmin(Admin::create([
            'name' => 'Laura Mostrador',
            'email' => 'recepcion-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'role' => Admin::ROLE_RECEPCION,
            'status' => 'active',
        ]));

        $this->putJson("/api/users/{$user->id}/employee-access", ['position' => 'Entrenador'], $this->h)->assertStatus(403);
        $this->assertNull(EmployeeAccess::where('user_id', $user->id)->first());

        // Pero sí puede CONSULTARLO: lo necesita cuando alguien se planta en la
        // puerta y hay que explicarle por qué no abre.
        $this->getJson("/api/users/{$user->id}/employee-access", $this->h)->assertOk();
    }

    public function test_el_permiso_aparece_en_la_pantalla_de_roles(): void
    {
        $fila = collect(\App\Support\Access\PermissionCatalog::rows())
            ->firstWhere('key', 'members.employee');

        $this->assertNotNull($fila, 'un permiso que nadie puede conceder es un interruptor desconectado');
        $this->assertSame('members', $fila['domain']);
        $this->assertNotNull($fila['help']);
    }

    // ── El formulario ───────────────────────────────────────────────────────

    public function test_una_franja_sin_sentido_no_deja_a_nadie_encerrado_fuera(): void
    {
        // Lista vacía de días = sin restricción, no «ningún día permitido».
        $user = $this->persona();
        $this->conceder($user, ['access_days' => [], 'access_windows' => []])->assertOk();

        $empleo = EmployeeAccess::where('user_id', $user->id)->firstOrFail();
        $this->assertNull($empleo->access_days);
        $this->assertNull($empleo->access_windows);
        $this->assertTrue($this->acceso($user, 3)['can_enter']);
    }

    public function test_editar_el_acceso_conserva_quien_lo_concedio(): void
    {
        $user = $this->persona();
        $this->conceder($user, ['position' => 'Entrenador'])->assertOk();

        $otro = $this->actingAsAdmin(Admin::create([
            'name' => 'Otro Admin',
            'email' => 'otro-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'role' => Admin::ROLE_SUPER_ADMIN,
            'status' => 'active',
        ]));
        $this->putJson("/api/users/{$user->id}/employee-access", ['position' => 'Jefe de piso'], $otro)
            ->assertOk();

        $empleo = EmployeeAccess::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('Jefe de piso', $empleo->position);
        // La pregunta que importa es quién ABRIÓ esta puerta, y esa no cambia
        // porque alguien después corrija el cargo.
        $this->assertSame('Dueño Iron Body', $empleo->granted_by_name);
    }

    // ── Registro unificado (contrato §7.6.6) ────────────────────────────────

    public function test_sin_puerta_el_put_ya_no_la_crea_hay_que_registrar_al_empleado(): void
    {
        // Una puerta sin Personal es el caso Angie: ya no nace por aquí.
        $user = $this->persona();

        $this->putJson("/api/users/{$user->id}/employee-access", ['position' => 'Entrenador'], $this->h)
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'employee_registration_required');

        $this->assertSame(0, EmployeeAccess::query()->count());
        $this->assertFalse($this->acceso($user)['can_enter']);
    }

    public function test_en_una_puerta_vinculada_el_put_conserva_el_interruptor_y_no_toca_el_cargo(): void
    {
        // De baja en Personal y con su puerta vinculada apagada.
        $user = $this->persona();
        $identity = app(IdentityLinkService::class)->ensureIdentity('1075009901');
        StaffProfile::create([
            'identity_id' => $identity->id,
            'full_name' => 'Laura Entrenadora',
            'positions' => ['receptionist'],
            'status' => StaffProfile::STATUS_INACTIVE,
        ]);
        $cortada = now()->subDay()->startOfSecond();
        EmployeeAccess::create([
            'user_id' => $user->id, 'identity_id' => $identity->id, 'position' => 'Recepción',
            'source' => 'manual', 'active' => false, 'revoked_at' => $cortada,
            'revoked_by_name' => 'Dueño Iron Body', 'granted_by_name' => 'Dueño Iron Body',
        ]);

        // Un formulario que no manda `active` no le reabre la puerta, y el
        // cargo lo escribe el servidor desde Personal.
        $this->putJson("/api/users/{$user->id}/employee-access", [
            'position' => 'Gerente',
            'note' => 'Turno de tarde',
            'access_windows' => [['from' => '14:00', 'to' => '17:00']],
        ], $this->h)
            ->assertOk()
            ->assertJsonPath('access.employee.position', 'Recepción')
            ->assertJsonPath('access.employee.linked', true)
            ->assertJsonPath('access.employee.active', false);

        $empleo = EmployeeAccess::where('user_id', $user->id)->firstOrFail();
        $this->assertFalse($empleo->active);
        $this->assertSame('Recepción', $empleo->position);
        $this->assertSame('Turno de tarde', $empleo->note);
        $this->assertSame([['from' => '14:00', 'to' => '17:00']], array_map(
            fn (array $f) => ['from' => $f['from'], 'to' => $f['to']],
            $empleo->access_windows,
        ));
        $this->assertTrue($cortada->equalTo($empleo->revoked_at), 'El corte de su baja no se reescribe.');
        $this->assertSame((int) $identity->id, (int) $empleo->identity_id);
        $this->assertFalse($this->acceso($user, 15)['can_enter']);
    }

    public function test_en_una_puerta_vinculada_encenderla_sigue_al_perfil_de_personal(): void
    {
        $encender = fn (User $u) => $this->putJson("/api/users/{$u->id}/employee-access", ['active' => true], $this->h);
        $cortada = fn (User $u, int $identityId) => EmployeeAccess::create([
            'user_id' => $u->id, 'identity_id' => $identityId, 'position' => 'Entrenador de planta',
            'source' => 'manual', 'active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Baja laboral',
        ]);

        // Perfil de personal inactivo, aunque siga como entrenador: se registra.
        $doble = $this->persona();
        $suya = app(IdentityLinkService::class)->ensureIdentity('1075009902');
        Trainer::create(['full_name' => 'Coach Doble', 'document' => '1075009902', 'status' => 'active', 'identity_id' => $suya->id]);
        StaffProfile::create(['identity_id' => $suya->id, 'full_name' => 'Coach Doble', 'positions' => ['administrative'], 'status' => StaffProfile::STATUS_INACTIVE]);
        $cortada($doble, $suya->id);
        $encender($doble)->assertStatus(409)->assertJsonPath('code', 'employee_registration_required');
        $this->assertFalse(EmployeeAccess::where('user_id', $doble->id)->firstOrFail()->active);

        // Solo entrenador y DE BAJA: encenderla pide al entrenador activo
        // (decisión 7, I3) → 409 trainer_inactive, sin escribir nada.
        $entrenador = $this->persona();
        $deEntrenador = app(IdentityLinkService::class)->ensureIdentity('1075009903');
        $coach = Trainer::create(['full_name' => 'Coach Solo', 'document' => '1075009903', 'status' => 'inactive', 'identity_id' => $deEntrenador->id]);
        $cortada($entrenador, $deEntrenador->id);
        $antes = EmployeeAccess::where('user_id', $entrenador->id)->firstOrFail()->getAttributes();
        $encender($entrenador)->assertStatus(409)->assertJsonPath('code', 'trainer_inactive');
        $this->assertSame($antes, EmployeeAccess::where('user_id', $entrenador->id)->firstOrFail()->getAttributes(), 'Nada escrito.');
        $this->assertSame(0, AuditLog::query()->where('entity_id', (string) $entrenador->id)->count(), 'Ni traza.');

        // Con el entrenador ACTIVO sigue siendo solo la puerta (D4): se enciende.
        Trainer::query()->whereKey($coach->id)->update(['status' => 'active']);
        $encender($entrenador)->assertOk()->assertJsonPath('access.employee.active', true);

        // Sin ningún perfil laboral no hay a quién seguir: se registra.
        $nadie = $this->persona();
        $cortada($nadie, app(IdentityLinkService::class)->ensureIdentity('1075009904')->id);
        $encender($nadie)->assertStatus(409)->assertJsonPath('code', 'employee_registration_required');
        $this->assertFalse(EmployeeAccess::where('user_id', $nadie->id)->firstOrFail()->active);
    }

    // ── La nota de la puerta en las trazas (revisión de seguridad M-4) ──────

    public function test_registrar_una_puerta_heredada_con_nota_deja_en_la_traza_que_la_tenia_pero_no_su_texto(): void
    {
        // La nota es texto libre (puede ser sensible) y la traza es permanente:
        // las trazas NUEVAS dicen solo si había nota (contrato §7.6.4).
        $nota = 'Nota sensible de la puerta heredada';
        $user = $this->persona(['document' => '1075009905']);
        Member::create([
            'user_id' => $user->id, 'full_name' => 'Laura Entrenadora', 'email' => $user->email,
            'document_number' => '1075009905', 'phone' => '+57 300 000 0005', 'status' => Member::STATUS_ACTIVE,
        ]);
        EmployeeAccess::create([
            'user_id' => $user->id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true, 'note' => $nota,
            'granted_by' => $this->dueno->id, 'granted_by_name' => $this->dueno->name,
        ]);

        $this->postJson("/api/users/{$user->id}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => null], $this->h)
            ->assertCreated()
            ->assertJsonPath('result', 'created');

        $traza = AuditLog::query()->where('module', 'Miembros')->where('entity', 'acceso de empleado')->sole();
        $this->assertSame('Registró como empleado (Recepción)', $traza->summary);
        $this->assertSame(true, $traza->metadata['note_set'] ?? null, 'La traza dice que la puerta tenía nota.');
        $this->assertArrayNotHasKey('note', $traza->metadata);
        // Ni en esa ni en ninguna otra traza del registro.
        $trazas = AuditLog::query()->get()
            ->map(fn (AuditLog $l) => json_encode([$l->summary, $l->target_name, $l->metadata, $l->changes], JSON_UNESCAPED_UNICODE))
            ->implode("\n");
        $this->assertStringNotContainsString($nota, $trazas);
        // La nota sigue en su puerta: solo deja de copiarse en la traza.
        $this->assertSame($nota, EmployeeAccess::where('user_id', $user->id)->value('note'));
    }

    public function test_el_put_deja_la_traza_de_siempre_con_su_nota_en_una_puerta_heredada_y_en_una_vinculada(): void
    {
        // La traza del PUT es la de 5bd0dee2 (EmployeeAccessController::audit),
        // también cuando la puerta ya está vinculada: M-4 es solo para las nuevas.
        $heredada = $this->persona();
        $this->conceder($heredada, ['position' => 'Recepción', 'note' => 'Turno de tarde'])->assertOk();

        $vinculada = $this->persona();
        $identity = app(IdentityLinkService::class)->ensureIdentity('1075009906');
        StaffProfile::create([
            'identity_id' => $identity->id, 'full_name' => 'Laura Entrenadora', 'positions' => ['receptionist'],
            'status' => StaffProfile::STATUS_ACTIVE,
        ]);
        EmployeeAccess::create([
            'user_id' => $vinculada->id, 'identity_id' => $identity->id, 'position' => 'Recepción',
            'source' => 'manual', 'active' => true, 'granted_by_name' => 'Dueño Iron Body',
        ]);
        $this->putJson("/api/users/{$vinculada->id}/employee-access", ['note' => 'Turno de tarde'], $this->h)->assertOk();

        foreach (['heredada' => $heredada, 'vinculada' => $vinculada] as $caso => $user) {
            $traza = AuditLog::query()->where('entity', 'acceso de empleado')->where('entity_id', (string) $user->id)->sole();
            $this->assertSame(['update', 'Miembros', 'Cambió el acceso de empleado'], [$traza->action, $traza->module, $traza->summary], $caso);
            $this->assertSame(['position' => 'Recepción', 'active' => true, 'note' => 'Turno de tarde'], $traza->metadata, $caso);
        }
    }

    // ── Carrera PUT/DELETE con un registro (revisión de API) ────────────────

    /**
     * Otro registro vincula la puerta ENTRE la primera lectura de la petición y
     * su escritura: confirma su perfil de personal activo y el vínculo, como
     * otra transacción (DB::table: sin eventos de modelo).
     */
    private function registroEnMedio(User $user): void
    {
        $hecho = false;
        EmployeeAccess::retrieved(function (EmployeeAccess $fila) use (&$hecho, $user): void {
            if ($hecho || (int) $fila->user_id !== (int) $user->id) {
                return;
            }
            $hecho = true;
            $identity = app(IdentityLinkService::class)->ensureIdentity((string) $user->document);
            DB::table('staff_profiles')->insert([
                'uuid' => (string) Str::uuid(), 'identity_id' => $identity->id, 'full_name' => $user->name,
                'positions' => '["receptionist"]', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('employee_accesses')->where('id', $fila->id)->update(['identity_id' => $identity->id, 'position' => 'Recepción']);
        });
    }

    private function heredadaActiva(User $user): EmployeeAccess
    {
        return EmployeeAccess::create([
            'user_id' => $user->id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true,
            'granted_by' => $this->dueno->id, 'granted_by_name' => $this->dueno->name,
        ]);
    }

    public function test_si_un_registro_vincula_la_puerta_antes_de_escribir_el_put_no_le_pone_el_cargo_a_mano(): void
    {
        $user = $this->persona(['document' => '1075009907']);
        $this->heredadaActiva($user);
        $this->registroEnMedio($user);

        $this->putJson("/api/users/{$user->id}/employee-access", ['position' => 'Gerente', 'note' => 'Turno de tarde'], $this->adminWithPermissions(['members.employee']))
            ->assertOk()
            ->assertJsonPath('access.employee.linked', true)
            ->assertJsonPath('access.employee.position', 'Recepción');

        $fila = EmployeeAccess::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('Recepción', $fila->position, 'I5: el cargo de una puerta vinculada lo escribe Personal.');
        $this->assertTrue($fila->active);
        $this->assertSame('Turno de tarde', $fila->note);
        // La traza cuenta la fila que quedó, no la leída antes del vínculo.
        $traza = AuditLog::query()->where('entity', 'acceso de empleado')->where('entity_id', (string) $user->id)->sole();
        $this->assertSame('Recepción', $traza->metadata['position']);
    }

    public function test_si_un_registro_vincula_la_puerta_antes_de_escribir_el_delete_no_la_apaga_sin_la_baja_laboral(): void
    {
        $user = $this->persona(['document' => '1075009908']);
        $this->heredadaActiva($user);
        $this->registroEnMedio($user);

        // Ya es la puerta de alguien ACTIVO en Personal: apagarla es la baja
        // laboral, que pide workforce.manage antes que nada (§7.6.6).
        $this->deleteJson("/api/users/{$user->id}/employee-access", [], $this->adminWithPermissions(['members.employee']))
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden')
            ->assertJsonPath('required_permission', 'workforce.manage');

        $fila = EmployeeAccess::where('user_id', $user->id)->firstOrFail();
        $this->assertTrue($fila->active, 'I3: no se apaga la puerta de quien sigue activo en Personal sin su baja.');
        $this->assertNull($fila->revoked_at);
        $this->assertSame(StaffProfile::STATUS_ACTIVE, StaffProfile::query()->value('status'));
        $this->assertSame(0, AuditLog::query()->where('entity', 'acceso de empleado')->count());
    }

    // ── Registrar pide además ver socios (revisión de API, MENOR-1) ─────────

    public function test_registrar_sin_ver_socios_da_403_sin_escribir_ni_devolver_la_ficha(): void
    {
        // La respuesta del registro trae la ficha del socio (nombre, plan y
        // puerta), la misma del GET, que pide `members.view` (§7.6.8).
        $porRegistrar = $this->persona(['document' => '1075009911']);
        $yaRegistrada = $this->persona(['document' => '1075009912']);
        foreach ([$porRegistrar, $yaRegistrada] as $user) {
            Member::create([
                'user_id' => $user->id, 'full_name' => 'Laura Entrenadora', 'email' => $user->email,
                'document_number' => $user->document, 'phone' => '+57 300 000 0011', 'status' => Member::STATUS_ACTIVE,
            ]);
            $this->heredadaActiva($user);
        }
        // Ya registrada, el POST no escribe (`already_registered`), pero responde con la ficha.
        $identidad = $this->postJson("/api/users/{$yaRegistrada->id}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => null], $this->h)
            ->assertCreated()
            ->json('identity_id');

        $sinVer = $this->adminWithPermissions(['members.employee', 'workforce.manage', 'workforce.view']);
        $foto = fn (): array => [
            Identity::count(), StaffProfile::count(), Member::count(), User::count(), AuditLog::count(),
            EmployeeAccess::query()->orderBy('id')->get()->map->getAttributes()->all(),
        ];
        $antes = $foto();

        foreach (['por registrar' => [$porRegistrar, null], 'ya registrada' => [$yaRegistrada, $identidad]] as $caso => [$user, $confirma]) {
            $r = $this->postJson("/api/users/{$user->id}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => $confirma], $sinVer)
                ->assertForbidden()
                ->assertJsonPath('code', 'forbidden')
                ->assertJsonPath('required_permission', 'members.view')
                ->assertJsonPath('message', 'Registrar empleados pide además el permiso de ver socios.');
            $this->assertSame([], array_values(array_intersect(['member', 'access', 'workforce', 'identity_id', 'result'], array_keys($r->json()))), "{$caso}: ni un dato del socio.");
        }
        $this->assertEquals($antes, $foto(), 'Nada escrito: ni identidad, ni perfil, ni puerta, ni traza.');

        // Con `members.view` además, basta.
        $this->postJson("/api/users/{$porRegistrar->id}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => null], $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.manage', 'workforce.view']))
            ->assertCreated()
            ->assertJsonPath('result', 'created');
    }
}
