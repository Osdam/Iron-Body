<?php

namespace Tests\Feature\Workforce;

use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\StaffProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Workforce\Concerns\MemberKit;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * PERMISOS DEL REGISTRO UNIFICADO: la matriz de PLAN.md §3.10, fila a fila.
 *
 * Registrar empleados cruza dos módulos y la autorización va en AND: lo que
 * regala entrada gratuita (`members.employee`) y lo que da de alta o de baja a
 * una persona (`workforce.manage`). Cada combinación SIN permiso responde 403
 * `forbidden` con `required_permission` y deja los conteos como estaban: toda
 * comprobación ocurre antes de abrir la transacción, y antes de resolver la
 * identidad, así que un 403 nunca deja nada a medias.
 *
 * Las sesiones llevan EXACTAMENTE los permisos de cada caso
 * (adminWithPermissions): si mañana una ruta pide algo más, la prueba lo dice.
 */
class EmployeeRegistrationPermissionsTest extends TestCase
{
    use MemberKit;
    use RefreshDatabase;
    use WorkforceKit;

    private const DOC = '1075000701';

    private const PEDRO = '1075000801';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00', 'America/Bogota')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Utilería ────────────────────────────────────────────────────────────

    /** @return array<string, int> */
    private function conteos(): array
    {
        return collect(['identities', 'staff_profiles', 'employee_accesses', 'users', 'members', 'payments', 'notifications', 'class_events', 'audit_logs'])
            ->mapWithKeys(fn (string $tabla) => [$tabla => DB::table($tabla)->count()])
            ->all();
    }

    private function prohibido(TestResponse $res, string $permiso): TestResponse
    {
        return $res->assertForbidden()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'forbidden')
            ->assertJsonPath('required_permission', $permiso);
    }

    private function registrar(int $userId, array $headers, array $cuerpo = ['positions' => ['receptionist'], 'identity_id' => null]): TestResponse
    {
        return $this->postJson("/api/users/{$userId}/employee-registration", $cuerpo, $headers);
    }

    private function fila(int $accesoId): array
    {
        return (array) DB::table('employee_accesses')->where('id', $accesoId)->first();
    }

    /** Cuerpo de «Agregar personal» con los bloques nuevos (§3.7). */
    private function altaConAcceso(?int $userId = null, string $documento = self::PEDRO): array
    {
        return [
            'full_name' => 'Pedro Nuevo Ruiz',
            'document' => $documento,
            'phone' => '+57 310 222 3344',
            'positions' => ['maintenance'],
            'identity_id' => null,
            'member' => ['user_id' => $userId, 'birth_date' => '1995-04-10', 'email' => null],
            'employee_access' => ['starts_on' => null, 'ends_on' => null, 'access_days' => null, 'access_windows' => null, 'note' => null],
        ];
    }

    /**
     * Recepcionista activa con su puerta VINCULADA (estado de datos, §3.1).
     *
     * @return array{0: Identity, 1: Member, 2: EmployeeAccess}
     */
    private function empleadaVinculada(array $acceso = []): array
    {
        $ana = $this->receptionist(self::DOC, 'Ana María Rojas');
        $socia = $this->socio(self::DOC, ['full_name' => 'Ana María Rojas'], ['name' => 'Ana María Rojas']);
        $fila = EmployeeAccess::query()->forceCreate(array_merge([
            'user_id' => $socia->user_id, 'identity_id' => $ana->id, 'position' => 'Recepción', 'source' => 'manual', 'active' => true,
            'granted_by_name' => 'Dueño Iron Body',
        ], $acceso));

        return [$ana, $socia, $fila];
    }

    // ── Ver la situación: GET / members.view; bloque con workforce.view ─────

    public function test_ver_la_situacion_pide_ver_socios_y_el_bloque_laboral_pide_ver_personal(): void
    {
        $socio = $this->socio(self::DOC);
        $uri = "/api/users/{$socio->user_id}/employee-access";

        $this->prohibido($this->getJson($uri, $this->adminWithPermissions(['workforce.view', 'workforce.manage'])), 'members.view');

        $sinPersonal = $this->getJson($uri, $this->adminWithPermissions(['members.view']))->assertOk();
        $this->assertArrayHasKey('workforce', $sinPersonal->json(), '§3.3: el bloque viaja, en null.');
        $this->assertNull($sinPersonal->json('workforce'), 'Sin workforce.view no se dice nada de Personal.');

        $this->getJson($uri, $this->adminWithPermissions(['members.view', 'workforce.view']))
            ->assertOk()
            ->assertJsonPath('workforce.situation', 'none')
            ->assertJsonPath('workforce.next_action', 'register');
    }

    public function test_la_situacion_dice_que_permisos_faltan_para_registrar(): void
    {
        $socio = $this->socio(self::DOC);
        $uri = "/api/users/{$socio->user_id}/employee-access";
        $casos = [
            [['members.view', 'workforce.view'], ['workforce.manage', 'members.employee']],
            [['members.view', 'workforce.view', 'workforce.manage'], ['members.employee']],
            [['members.view', 'workforce.view', 'members.employee'], ['workforce.manage']],
        ];

        foreach ($casos as [$permisos, $faltan]) {
            $res = $this->getJson($uri, $this->adminWithPermissions($permisos))
                ->assertOk()
                ->assertJsonPath('workforce.next_action', 'register')
                ->assertJsonPath('workforce.can_register', false);
            $this->assertEqualsCanonicalizing($faltan, $res->json('workforce.missing_permissions'), implode(',', $permisos));
        }

        $this->getJson($uri, $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.view', 'workforce.manage']))
            ->assertOk()
            ->assertJsonPath('workforce.can_register', true)
            ->assertJsonPath('workforce.missing_permissions', []);
    }

    // ── Editar y retirar la puerta: PUT / DELETE con members.employee ───────

    public function test_editar_la_puerta_sin_permiso_de_acceso_de_empleado_da_403_sin_cambios(): void
    {
        $socia = $this->socio(self::DOC);
        $acceso = $this->conPagoYAccesoGratuito($socia);
        $antes = $this->fila($acceso->id);
        $conteos = $this->conteos();

        $this->prohibido(
            $this->putJson("/api/users/{$socia->user_id}/employee-access", ['position' => 'Jefa de piso', 'active' => false], $this->adminWithPermissions(['members.view', 'members.edit', 'workforce.manage'])),
            'members.employee',
        );

        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame($conteos, $this->conteos());
    }

    public function test_retirar_la_puerta_heredada_sin_permiso_de_acceso_de_empleado_da_403_sin_cambios(): void
    {
        $socia = $this->socio(self::DOC);
        $acceso = $this->conPagoYAccesoGratuito($socia);
        $antes = $this->fila($acceso->id);
        $conteos = $this->conteos();

        $this->prohibido(
            $this->deleteJson("/api/users/{$socia->user_id}/employee-access", [], $this->adminWithPermissions(['members.view', 'members.archive', 'workforce.manage'])),
            'members.employee',
        );

        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame($conteos, $this->conteos());
    }

    // ── Baja laboral desde Miembros: DELETE + workforce.manage ─────────────

    public function test_la_baja_laboral_desde_miembros_sin_administrar_personal_da_403_sin_cambios(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();
        $antes = $this->fila($acceso->id);
        $perfil = (array) DB::table('staff_profiles')->where('identity_id', $ana->id)->first();
        $conteos = $this->conteos();
        $soloPuerta = $this->adminWithPermissions(['members.view', 'members.employee']);

        // CONTRATO: §3.10 «toda comprobación ocurre ANTES»: también sin la
        // confirmación, el permiso sale primero (ni las consecuencias se enseñan).
        foreach ([['confirm_offboarding' => true], []] as $cuerpo) {
            $this->prohibido($this->deleteJson("/api/users/{$socia->user_id}/employee-access", $cuerpo, $soloPuerta), 'workforce.manage');
        }

        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame($perfil, (array) DB::table('staff_profiles')->where('identity_id', $ana->id)->first());
        $this->assertSame($conteos, $this->conteos());
    }

    // ── Registrar: POST employee-registration / members.employee + workforce.manage

    public function test_registrar_sin_permiso_de_acceso_de_empleado_da_403_sin_cambios(): void
    {
        $socio = $this->socio(self::DOC);
        $conteos = $this->conteos();

        $this->prohibido($this->registrar($socio->user_id, $this->adminWithPermissions(['members.view', 'workforce.view', 'workforce.manage'])), 'members.employee');

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_registrar_sin_administrar_personal_da_403_sin_cambios_ni_identidad(): void
    {
        $socio = $this->socio(self::DOC);
        $conteos = $this->conteos();

        $this->prohibido($this->registrar($socio->user_id, $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.view'])), 'workforce.manage')
            // CONTRATO: §3.8, el ejemplo de texto para este permiso.
            ->assertJsonPath('message', 'Registrar empleados pide además el permiso de administrar personal.');

        $this->assertSame($conteos, $this->conteos(), 'Ni identidad: se comprueba antes de ensureIdentity.');
        $this->assertSame(0, Identity::count());
    }

    public function test_registrar_sin_ver_socios_da_403_sin_cambios_ni_identidad(): void
    {
        // Decisión 8 del lead (DECISIONES-LEAD, 2026-12-08): el registro devuelve
        // nombre, plan y puerta del socio, como el GET, que ya pide `members.view`.
        $socio = $this->socio(self::DOC);
        $conteos = $this->conteos();

        $this->prohibido($this->registrar($socio->user_id, $this->adminWithPermissions(['members.employee', 'workforce.manage'])), 'members.view');

        $this->assertSame($conteos, $this->conteos(), 'Ni identidad: se comprueba antes de ensureIdentity.');
        $this->assertSame(0, Identity::count());
    }

    public function test_registrar_basta_con_ver_socios_acceso_de_empleado_y_administrar_personal(): void
    {
        $socio = $this->socio(self::DOC);

        $this->registrar($socio->user_id, $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.manage']))
            ->assertCreated()
            ->assertJsonPath('result', 'created');

        $this->assertSame(1, StaffProfile::count());
    }

    // ── Agregar personal con acceso: POST staff / workforce.manage + … ──────

    public function test_agregar_personal_con_acceso_sin_permiso_de_acceso_de_empleado_da_403_sin_cambios(): void
    {
        $conteos = $this->conteos();

        $this->prohibido($this->postJson('/api/admin/workforce/staff', $this->altaConAcceso(), $this->adminWithPermissions(['workforce.manage', 'members.view', 'members.create'])), 'members.employee');

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_agregar_personal_con_acceso_sin_ver_socios_da_403_sin_cambios(): void
    {
        $conteos = $this->conteos();

        $this->prohibido($this->postJson('/api/admin/workforce/staff', $this->altaConAcceso(), $this->adminWithPermissions(['workforce.manage', 'members.employee', 'members.create'])), 'members.view');

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_agregar_personal_con_ficha_nueva_sin_crear_socios_da_403_sin_cambios(): void
    {
        $conteos = $this->conteos();

        $this->prohibido($this->postJson('/api/admin/workforce/staff', $this->altaConAcceso(), $this->adminWithPermissions(['workforce.manage', 'members.employee', 'members.view'])), 'members.create');

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_agregar_personal_con_su_ficha_existente_no_pide_crear_socios(): void
    {
        $socia = $this->socio(self::DOC, ['full_name' => 'Pedro Nuevo Ruiz'], ['name' => 'Pedro Nuevo Ruiz']);

        $this->postJson('/api/admin/workforce/staff', $this->altaConAcceso($socia->user_id, self::DOC), $this->adminWithPermissions(['workforce.manage', 'members.employee', 'members.view']))
            ->assertCreated()
            ->assertJsonPath('registration.member_created', false);
    }

    public function test_agregar_personal_con_acceso_sin_administrar_personal_da_403_sin_cambios(): void
    {
        $conteos = $this->conteos();

        $this->prohibido($this->postJson('/api/admin/workforce/staff', $this->altaConAcceso(), $this->adminWithPermissions(['members.view', 'members.employee', 'members.create', 'workforce.view'])), 'workforce.manage');

        $this->assertSame($conteos, $this->conteos());
    }

    // ── PATCH de Personal: reactivar pide members.employee; desactivar no ───

    public function test_reactivar_personal_con_puerta_vinculada_sin_permiso_de_acceso_de_empleado_da_403_sin_cambios(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada(['active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Laura Supervisora']);
        StaffProfile::query()->where('identity_id', $ana->id)->update(['status' => 'inactive', 'deactivated_at' => now()]);
        $perfil = (array) DB::table('staff_profiles')->where('identity_id', $ana->id)->first();
        $antes = $this->fila($acceso->id);
        $conteos = $this->conteos();

        // Si no, `workforce.manage` regalaría entrada gratuita (D3.5).
        $this->prohibido($this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'active'], $this->adminWithPermissions(['workforce.manage'])), 'members.employee');

        $this->assertSame($perfil, (array) DB::table('staff_profiles')->where('identity_id', $ana->id)->first());
        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame($conteos, $this->conteos());
    }

    public function test_reactivar_personal_sin_puerta_vinculada_no_pide_permiso_de_acceso_de_empleado(): void
    {
        // Sin puerta vinculada no hay nada que regalar: el PATCH de hoy.
        $ana = $this->receptionist(self::DOC, 'Ana María Rojas');
        StaffProfile::query()->where('identity_id', $ana->id)->update(['status' => 'inactive', 'deactivated_at' => now()]);

        $this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'active'], $this->adminWithPermissions(['workforce.manage']))
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
    }

    public function test_desactivar_personal_con_puerta_vinculada_no_pide_permiso_de_acceso_de_empleado(): void
    {
        // «Quitar no es regalar» (§3.10).
        [$ana, , $acceso] = $this->empleadaVinculada();

        $this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'inactive'], $this->adminWithPermissions(['workforce.manage']))
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertFalse($acceso->fresh()->active);
    }

    // ── Recepción, token compartido y sin sesión ────────────────────────────

    public function test_recepcion_ve_la_puerta_pero_no_registra_ni_retira_ni_agrega_personal(): void
    {
        // Recepción: `members.*` sin `members.employee`, sin `workforce.*`.
        $ana = $this->receptionist('1075000002', 'Rita Recepción');
        $socia = $this->socio(self::DOC);
        $acceso = $this->conPagoYAccesoGratuito($socia);
        $antes = $this->fila($acceso->id);
        $recepcion = $this->adminAs('Recepción');
        $conteos = $this->conteos();

        $situacion = $this->getJson("/api/users/{$socia->user_id}/employee-access", $recepcion)->assertOk();
        $this->assertNull($situacion->json('workforce'), 'Sin workforce.view no ve el bloque laboral.');

        $this->prohibido($this->putJson("/api/users/{$socia->user_id}/employee-access", ['note' => 'x'], $recepcion), 'members.employee');
        $this->prohibido($this->deleteJson("/api/users/{$socia->user_id}/employee-access", ['confirm_offboarding' => true], $recepcion), 'members.employee');
        $this->prohibido($this->registrar($socia->user_id, $recepcion), 'members.employee');
        $this->prohibido($this->postJson('/api/admin/workforce/staff', $this->altaConAcceso(), $recepcion), 'workforce.manage');
        $this->prohibido($this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'inactive'], $recepcion), 'workforce.manage');

        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame($conteos, $this->conteos());
    }

    public function test_el_token_compartido_no_registra_empleados(): void
    {
        $socio = $this->socio(self::DOC);
        $conteos = $this->conteos();

        $this->registrar($socio->user_id, $this->sharedTokenHeaders())->assertForbidden();
        $this->postJson('/api/admin/workforce/staff', $this->altaConAcceso(), $this->sharedTokenHeaders())->assertForbidden();

        $this->assertSame($conteos, $this->conteos());
    }

    public function test_sin_sesion_el_registro_responde_401(): void
    {
        $socio = $this->socio(self::DOC);
        $conteos = $this->conteos();

        $this->postJson("/api/users/{$socio->user_id}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => null])->assertStatus(401);

        $this->assertSame($conteos, $this->conteos());
    }
}
