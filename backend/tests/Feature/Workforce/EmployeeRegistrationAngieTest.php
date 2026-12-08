<?php

namespace Tests\Feature\Workforce;

use App\Models\Admin;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\Access\CrmPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * EL CASO ANGIE (2026-12-08), con su estado EXACTO de producción (caso 8 de
 * PLAN.md §8.1; diagnóstico en _checkpoints/empleados-angie-20261208).
 *
 * Angie solo existía en la capa «puerta»: socia con el plan «INGRESO
 * EMPLEADOS» hasta 2028-05-06, ficha de la app sin identidad, acceso de
 * empleado manual «Asesor» (2026-12-01 → 2027-12-31, sin días ni franjas,
 * concedido por «administradora») y, aparte, una cuenta del CRM con rol
 * Recepción. Nada la ponía en Personal: el kiosco respondía
 * `employee_not_found`.
 *
 * Registrarla desde Miembros SIN campos de puerta tiene que dejar una
 * identidad y un perfil `receptionist`, vincular el MISMO acceso cambiando solo
 * `identity_id` y `position`, y no tocar ni una columna de su usuario, su
 * ficha, sus pagos ni su cuenta del CRM. Se comparan FILAS COMPLETAS.
 *
 * Documento y teléfono son sintéticos: aquí no viaja ningún dato real.
 */
class EmployeeRegistrationAngieTest extends TestCase
{
    use RefreshDatabase;
    use WorkforceKit;

    private const DOC = '1075000584';

    /** @var list<string> */
    private array $escrituras = [];

    protected function setUp(): void
    {
        parent::setUp();
        // El acceso se concedió a las 12:03 y se editó dos veces hasta las 12:17.
        $this->reloj('2026-12-08 12:03');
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

    /**
     * user#584, member#583, employee_accesses#8 y admin#40, como estaban.
     *
     * @return array{user: User, member: Member, acceso: EmployeeAccess, cuenta: Admin}
     */
    private function angieEnProduccion(): array
    {
        $administradora = Admin::create([
            'name' => 'administradora', 'email' => 'administradora-'.uniqid().'@ironbody.test',
            'password' => 'secret-password', 'role' => Admin::ROLE_ADMINISTRATIVO, 'status' => 'active',
        ]);
        $plan = Plan::firstOrCreate(['name' => 'INGRESO EMPLEADOS'], [
            'price' => 1, 'duration_days' => 360, 'active' => true, 'features' => Plan::defaultFeatures(),
        ]);
        $user = User::create([
            'name' => 'angie celis',
            'email' => 'angie-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'document' => self::DOC,
            'phone' => '+57 300 000 0584',
            'status' => 'active',
            'plan' => 'INGRESO EMPLEADOS',
            'membership_start_date' => '2026-05-13',
            'membership_end_date' => '2028-05-06',
        ]);
        $member = Member::create([
            'user_id' => $user->id,
            'full_name' => 'angie celis',
            'email' => $user->email,
            'document_number' => self::DOC,
            'phone' => '+57 300 000 0584',
            'status' => Member::STATUS_ACTIVE,
            'is_staff' => false,
        ]);
        Payment::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'amount' => 1, 'method' => 'cash', 'status' => 'paid',
            'paid_at' => '2026-05-13 14:00:00', 'period_start' => '2026-05-13', 'period_end' => '2028-05-06',
        ]);
        $acceso = EmployeeAccess::create([
            'user_id' => $user->id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true,
            'starts_on' => '2026-12-01', 'ends_on' => '2027-12-31', 'access_days' => null, 'access_windows' => null, 'note' => null,
            'granted_by' => $administradora->id, 'granted_by_name' => 'administradora',
        ]);
        $this->reloj('2026-12-08 12:17');
        $acceso->touch();
        // Su cuenta del CRM: independiente de la identidad, por diseño.
        $cuenta = Admin::create([
            'name' => 'Angie Celis', 'email' => 'angie-crm-'.uniqid().'@ironbody.test',
            'password' => 'secret-password', 'role' => Admin::ROLE_RECEPCION, 'status' => 'active',
        ]);

        // Hasta el registro pasa casi una hora: una escritura se notaría en las marcas.
        $this->reloj('2026-12-08 13:03');

        return ['user' => $user, 'member' => $member, 'acceso' => $acceso, 'cuenta' => $cuenta];
    }

    /** Filas completas de todo lo que el registro NO puede tocar (I4). */
    private function foto(array $angie): array
    {
        $filas = fn (string $tabla, string $columna, mixed $valor) => DB::table($tabla)->where($columna, $valor)->orderBy('id')->get()
            ->map(fn ($r) => (array) $r)->all();

        return [
            'users' => $filas('users', 'id', $angie['user']->id),
            'members' => $filas('members', 'id', $angie['member']->id),
            'payments' => $filas('payments', 'user_id', $angie['user']->id),
            'admins' => $filas('admins', 'id', $angie['cuenta']->id),
            'admin_roles' => $filas('admin_roles', 'name', Admin::ROLE_RECEPCION),
            'role_permissions' => $filas('role_permissions', 'role', Admin::ROLE_RECEPCION),
            'permisos' => CrmPermission::forAdmin(Admin::query()->findOrFail($angie['cuenta']->id)),
        ];
    }

    private function acceso(int $id): array
    {
        return (array) DB::table('employee_accesses')->where('id', $id)->first();
    }

    private function quienRegistra(): array
    {
        return $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.view', 'workforce.manage']);
    }

    /** @param  array<string, string>|null  $quien  cabeceras de quien registra, si ya las hay */
    private function registrar(int $userId, ?array $quien = null): TestResponse
    {
        // Sin campos de puerta: ni `employee_access`.
        return $this->postJson("/api/users/{$userId}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => null], $quien ?? $this->quienRegistra());
    }

    public function test_antes_de_registrarla_miembros_ve_su_puerta_heredada_y_ofrece_registrarla(): void
    {
        $angie = $this->angieEnProduccion();

        $res = $this->getJson("/api/users/{$angie['user']->id}/employee-access", $this->quienRegistra())
            ->assertOk()
            ->assertJsonPath('member.id', $angie['user']->id)
            ->assertJsonPath('member.name', 'angie celis')
            ->assertJsonPath('member.plan', 'INGRESO EMPLEADOS')
            ->assertJsonPath('access.employee.position', 'Asesor')
            ->assertJsonPath('access.employee.source', 'manual')
            ->assertJsonPath('access.employee.linked', false)
            ->assertJsonPath('access.employee.active', true)
            ->assertJsonPath('access.employee.current', true)
            ->assertJsonPath('access.employee.starts_on', '2026-12-01')
            ->assertJsonPath('access.employee.ends_on', '2027-12-31');

        // El bloque `workforce` del ejemplo de §3.3, clave a clave.
        $res->assertJsonPath('workforce.situation', 'none')
            ->assertJsonPath('workforce.access_link', 'unlinked')
            ->assertJsonPath('workforce.identity_id', null)
            ->assertJsonPath('workforce.full_name', null)
            ->assertJsonPath('workforce.positions', [])
            ->assertJsonPath('workforce.staff', null)
            ->assertJsonPath('workforce.trainer', null)
            ->assertJsonPath('workforce.blocked_reason', null)
            ->assertJsonPath('workforce.next_action', 'register')
            ->assertJsonPath('workforce.can_register', true)
            ->assertJsonPath('workforce.missing_permissions', [])
            ->assertJsonPath('workforce.catalog', [
                ['key' => 'receptionist', 'label' => 'Recepción'],
                ['key' => 'administrative', 'label' => 'Administrativo'],
                ['key' => 'maintenance', 'label' => 'Aseo y mantenimiento'],
            ]);
        $this->assertSame(0, Identity::count(), 'Consultar no crea identidades.');
    }

    public function test_registrarla_sin_campos_de_puerta_deja_una_identidad_un_perfil_y_su_mismo_acceso_vinculado(): void
    {
        $angie = $this->angieEnProduccion();
        $antes = $this->acceso($angie['acceso']->id);

        $res = $this->registrar($angie['user']->id)
            // CONTRATO: §3.4 «201 created (persona nueva)»: es nueva en
            // Personal aunque su puerta ya existiera (esa se vincula).
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result', 'created');

        $identity = Identity::query()->sole();
        $this->assertSame(self::DOC, $identity->document_normalized);
        $res->assertJsonPath('identity_id', $identity->uuid);

        $perfil = StaffProfile::query()->sole();
        $this->assertSame((int) $identity->id, (int) $perfil->identity_id);
        $this->assertSame(['receptionist'], $perfil->positions);
        $this->assertSame(StaffProfile::STATUS_ACTIVE, $perfil->status);
        $this->assertSame('angie celis', $perfil->full_name, '§3.9: el nombre de users.name, tal cual.');

        $this->assertSame(1, EmployeeAccess::count());
        $despues = $this->acceso($angie['acceso']->id);
        $this->assertNotSame([], $despues, 'El MISMO acceso: su id se conserva.');
        $this->assertSame((int) $identity->id, (int) $despues['identity_id']);
        $this->assertSame('Recepción', $despues['position']);

        // CONTRATO: §11 «solo cambian identity_id y position del acceso #8»;
        // `updated_at` es la marca de esa misma escritura.
        unset($antes['identity_id'], $antes['position'], $antes['updated_at'], $despues['identity_id'], $despues['position'], $despues['updated_at']);
        $this->assertSame($antes, $despues, 'Mismas fechas, días, franjas, nota, granted_by, granted_by_name, estado y creación.');
    }

    public function test_registrarla_no_toca_ni_una_columna_de_su_usuario_su_ficha_sus_pagos_ni_su_cuenta_del_crm(): void
    {
        $angie = $this->angieEnProduccion();
        // Quien registra se crea ANTES de la foto y de la escucha: su rol y sus
        // permisos son de la preparación de la prueba, no del registro.
        $quien = $this->quienRegistra();
        $antes = $this->foto($angie);
        DB::listen(function ($q): void {
            if (preg_match('/^\s*(insert|update|delete)\b.*"(users|members|payments|admin_roles|role_permissions)"/i', $q->sql) === 1) {
                $this->escrituras[] = $q->sql;
            }
        });

        $this->registrar($angie['user']->id, $quien)->assertSuccessful();

        $this->assertSame($antes, $this->foto($angie), 'users (incluido updated_at), members, pagos, admins y permisos: idénticos.');
        $this->assertSame([], $this->escrituras, 'I4: ninguna escritura sobre usuario, ficha, pagos ni roles.');
        $this->assertNull(Member::query()->findOrFail($angie['member']->id)->identity_id, 'Nunca escribe members.identity_id.');
    }

    public function test_registrada_el_kiosco_firmado_la_identifica_y_el_roster_la_trae(): void
    {
        $angie = $this->angieEnProduccion();
        $tablet = $this->tablet();
        // El síntoma del 2026-12-08 a las 17:11 UTC.
        $this->identify(self::DOC, $tablet)->assertNotFound()->assertJsonPath('code', 'employee_not_found');

        $this->registrar($angie['user']->id)->assertSuccessful();

        $this->identify(self::DOC, $tablet)
            ->assertOk()
            ->assertJsonPath('employee.display_name', 'angie c.')
            ->assertJsonPath('employee.positions', [['key' => 'receptionist', 'label' => 'Recepción']])
            ->assertJsonPath('employee.capabilities.workday', true)
            ->assertJsonPath('employee.biometric.status', 'not_enrolled');

        $fila = collect($this->signed('GET', '/api/kiosk/employees/roster', null, $tablet)->assertOk()->json('data'))
            ->firstWhere('display_name', 'angie c.');
        $this->assertNotNull($fila, 'El roster de la tablet la trae.');
        $this->assertTrue($fila['capabilities']['workday']);
    }
}
