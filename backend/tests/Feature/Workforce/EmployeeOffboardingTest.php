<?php

namespace Tests\Feature\Workforce;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\ClassEvent;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RolePermission;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\TrainerFaceReference;
use App\Models\TrainerRole;
use App\Models\Workday;
use App\Models\WorkforcePin;
use App\Services\Commissions\TrainerCommissionAccess;
use App\Services\Workforce\WorkforcePins;
use App\Support\Access\RolePermissionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Workforce\Concerns\MemberKit;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * BAJAS COHERENTES: Personal y la puerta de Miembros se mueven juntos cuando
 * el acceso está VINCULADO (PLAN.md §3.5, §3.6, §3.7, §4.3; bajas de §8.1).
 *
 * Revierte, SOLO para accesos vinculados, la decisión del 2026-10-15
 * («desactivar el perfil laboral NO retira el acceso gratuito»). Lo que se fija:
 *   · desactivar en Personal apaga la puerta y la firma; reactivar la devuelve;
 *     cambiar los cargos reescribe la etiqueta;
 *   · desde Miembros, apagar la puerta de alguien del personal ES la baja
 *     laboral: el servidor exige la confirmación y enseña lo que se pierde;
 *   · un entrenador pierde la puerta solo si se queda sin perfil laboral
 *     activo, y reactivarlo no la devuelve;
 *   · las filas de comisiones y las heredadas no las toca nadie.
 * En todos los casos la membresía pagada, el plan y la ficha de socio quedan
 * intactos (I4).
 *
 * Las filas vinculadas se montan como ESTADO DE DATOS (§3.1: `identity_id` =
 * la identidad), no con el registro: aquí se prueba la baja, no el alta.
 */
class EmployeeOffboardingTest extends TestCase
{
    use MemberKit;
    use RefreshDatabase;
    use WorkforceKit;

    private const ANA = '1075000001';

    private const LAURA = '1075000004';

    private const CARLOS = '1075000020';

    private const CAMILO = '1075000030';

    private const REGISTRA = ['members.view', 'members.employee', 'workforce.view', 'workforce.manage'];

    private const ENTRENADORES = ['trainers.view', 'trainers.manage'];

    // Textos de §3.8.
    private const TEXTO_OFFBOARDING_REQUIRED = 'Es parte del personal: retirarle el acceso es darlo de baja. Usa «Dar de baja laboral».';

    private const TEXTO_REGISTRATION_REQUIRED = 'Para dar acceso de empleado hay que registrarlo como empleado: así queda también en Personal.';

    private const TEXTO_TRAINER_INACTIVE = 'Tiene ficha de entrenador inactiva. Reactívala en Entrenadores: no se crea otra ficha.';

    private const TEXTO_COMMISSION = 'Su acceso lo mantiene el piso de comisiones de entrenador; no se registra aquí.';

    // Consecuencias de la baja (§3.6), en el orden del contrato.
    private const NO_JORNADA = 'Deja de poder registrar su jornada en la tablet.';

    private const SIN_ROSTRO = 'Se borra su rostro registrado. No se puede recuperar: para volver necesitará un registro nuevo con autorización.';

    private const SIN_PIN = 'Se anula su PIN de la tablet.';

    private const JORNADA_ABIERTA = 'Su jornada abierta queda como incidencia para que un administrador registre la salida.';

    private const SIN_PUERTA = 'Se retira su acceso de empleado al gimnasio.';

    private const MEMBRESIA_INTACTA = 'Su membresía pagada, su plan y su cuenta del CRM no cambian.';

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

    /** @param  list<string>  $permisos */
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

    /** La puerta VINCULADA a una identidad: el estado que deja el registro (§3.1). */
    private function puertaVinculada(Member $socio, Identity $identity, string $cargo, array $extra = []): EmployeeAccess
    {
        return EmployeeAccess::query()->forceCreate(array_merge([
            'user_id' => $socio->user_id,
            'identity_id' => $identity->id,
            'position' => $cargo,
            'source' => 'manual',
            'active' => true,
            'starts_on' => '2026-12-01',
            'ends_on' => '2027-12-31',
            'granted_by_name' => 'Dueño Iron Body',
        ], $extra));
    }

    /**
     * Ana: recepcionista activa, socia con plan y pago, y su puerta vinculada.
     *
     * @return array{0: Identity, 1: Member, 2: EmployeeAccess}
     */
    private function empleadaVinculada(array $acceso = []): array
    {
        $ana = $this->receptionist(self::ANA, 'Ana María Rojas');
        $socia = $this->socio(self::ANA, ['full_name' => 'Ana María Rojas'], ['name' => 'Ana María Rojas']);
        $this->conPago($socia);

        return [$ana, $socia, $this->puertaVinculada($socia, $ana, 'Recepción', $acceso)];
    }

    /**
     * Entrenador activo con su ficha de socio (plan y pago).
     *
     * @return array{0: Trainer, 1: Member}
     */
    private function entrenador(string $documento = self::CARLOS, string $nombre = 'Carlos Pérez', array $roles = [TrainerRole::FLOOR]): array
    {
        $coach = $this->trainerPerson($documento, $roles, $nombre);
        $socio = $this->socio($documento, ['full_name' => $nombre], ['name' => $nombre]);
        $this->conPago($socio);

        return [$coach, $socio];
    }

    /** De baja en Personal como estado de datos: sin pasar por los observers. */
    private function deBaja(Identity $identity): void
    {
        StaffProfile::query()->where('identity_id', $identity->id)
            ->update(['status' => StaffProfile::STATUS_INACTIVE, 'deactivated_at' => now()]);
    }

    private function conPin(Identity $identity): void
    {
        WorkforcePin::create(['identity_id' => $identity->id, 'pin_hash' => Hash::make('482916'), 'set_at' => now()]);
    }

    /** Lo que ninguna baja puede tocar de la ficha de socio (intocable sin la puerta). */
    private function fichaIntacta(Member $member): array
    {
        $foto = $this->intocable($member);
        unset($foto['employee_access']);

        return $foto;
    }

    private function fila(int $accesoId): array
    {
        return (array) DB::table('employee_accesses')->where('id', $accesoId)->first();
    }

    /** Todo lo laboral de una persona, fila a fila. */
    private function fotoLaboral(Identity $identity, EmployeeAccess $acceso): array
    {
        return [
            'staff' => (array) DB::table('staff_profiles')->where('identity_id', $identity->id)->first(),
            'acceso' => $this->fila($acceso->id),
            'rostros' => TrainerFaceReference::query()->orderBy('id')->get()->map(fn ($r) => $r->getAttributes())->all(),
            'pin' => (array) DB::table('workforce_pins')->where('identity_id', $identity->id)->first(),
            'jornadas' => DB::table('workdays')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function retirar(int $userId, array $cuerpo, array $headers): TestResponse
    {
        return $this->deleteJson("/api/users/{$userId}/employee-access", $cuerpo, $headers);
    }

    private function darDeBajaEntrenador(Trainer $coach): TestResponse
    {
        return $this->postJson("/api/admin/trainers/{$coach->id}/deactivate", ['confirm_deactivation' => true], $this->adminWithPermissions(self::ENTRENADORES));
    }

    // ── 1. PATCH de Personal ⇄ puerta ───────────────────────────────────────

    public function test_desactivar_en_personal_apaga_la_puerta_vinculada_la_firma_y_revoca_la_plantilla(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();
        $this->enroll($ana, self::ANA, $this->face(1), $this->tablet())->assertCreated();
        $ficha = $this->fichaIntacta($socia);
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'inactive'], $this->adminNombrado('Laura Supervisora', ['workforce.manage']))
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.biometric.status', 'revoked');

        $acceso->refresh();
        $this->assertFalse($acceso->active, 'I3: personal inactivo ⇔ puerta apagada.');
        $this->assertSame(now()->toIso8601String(), $acceso->revoked_at?->toIso8601String());
        // CONTRATO: §4.3 «revoked_by_name = actor (o «Baja laboral»)»: con una
        // persona detrás de la petición, su nombre.
        $this->assertSame('Laura Supervisora', $acceso->revoked_by_name);
        $this->assertSame('2027-12-31', $acceso->ends_on?->toDateString(), '§3.9: la baja no reescribe la vigencia de la puerta.');
        $this->assertSame('Recepción', $acceso->position);
        $this->assertNull(TrainerFaceReference::query()->firstOrFail()->getRawOriginal('template'), 'La retención de hoy sigue igual.');
        $this->assertSame($ficha, $this->fichaIntacta($socia), 'Membresía pagada, plan y ficha intactos.');
        $this->assertSame(1, AuditLog::query()->where('module', 'Miembros')->where('summary', 'Retiró el acceso de empleado por baja laboral')->count());
    }

    public function test_reactivar_en_personal_devuelve_la_puerta_vinculada_sin_tocar_su_vigencia(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada(['active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Laura Supervisora']);
        $this->deBaja($ana);
        $ficha = $this->fichaIntacta($socia);
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'active'], $this->adminWithPermissions(['workforce.manage', 'members.employee']))
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $acceso->refresh();
        $this->assertTrue($acceso->active);
        $this->assertNull($acceso->revoked_at);
        $this->assertNull($acceso->revoked_by_name);
        $this->assertSame('2027-12-31', $acceso->ends_on?->toDateString(), '§3.9: reactivar tampoco reescribe la vigencia.');
        $this->assertSame($ficha, $this->fichaIntacta($socia));
        $this->assertSame(1, AuditLog::query()->where('module', 'Miembros')->where('summary', 'Reactivó el acceso de empleado')->count());
    }

    public function test_cambiar_los_cargos_en_personal_reescribe_la_etiqueta_de_la_puerta_vinculada(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();
        $ficha = $this->fichaIntacta($socia);

        $this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['positions' => ['receptionist', 'maintenance']], $this->adminWithPermissions(['workforce.manage']))
            ->assertOk();

        $acceso->refresh();
        $this->assertSame('Recepción · Aseo y mantenimiento', $acceso->position, 'I5: etiquetas del catálogo unidas por « · ».');
        $this->assertTrue($acceso->active);
        $this->assertSame($ficha, $this->fichaIntacta($socia));
    }

    public function test_quien_deja_personal_pero_sigue_de_entrenador_conserva_su_puerta(): void
    {
        // Perfil doble heredado (las pruebas lo crean por modelo).
        [$coach, $socia] = $this->entrenador(self::LAURA, 'Laura Méndez');
        StaffProfile::create(['identity_id' => $coach->identity_id, 'full_name' => 'Laura Méndez', 'positions' => ['receptionist'], 'status' => 'active']);
        $acceso = $this->puertaVinculada($socia, $coach->identity, 'Recepción');
        $antes = $this->fila($acceso->id);
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/workforce/staff/{$coach->identity->uuid}", ['status' => 'inactive'], $this->adminWithPermissions(['workforce.manage']))
            ->assertOk();

        $despues = $this->fila($acceso->id);
        $this->assertEquals(1, $despues['active'], 'Sigue con un perfil laboral activo: la puerta sigue abierta.');
        $this->assertNull($despues['revoked_at']);
        // La etiqueta puede pasar a la de sus roles de entrenador (I5); lo que
        // se fija aquí es que la puerta no se cierra.
        unset($antes['position'], $antes['updated_at'], $despues['position'], $despues['updated_at']);
        $this->assertSame($antes, $despues);
    }

    public function test_quien_deja_de_ser_entrenador_pero_sigue_en_personal_conserva_su_puerta(): void
    {
        [$coach, $socia] = $this->entrenador(self::LAURA, 'Laura Méndez');
        StaffProfile::create(['identity_id' => $coach->identity_id, 'full_name' => 'Laura Méndez', 'positions' => ['receptionist'], 'status' => 'active']);
        $acceso = $this->puertaVinculada($socia, $coach->identity, 'Recepción');
        $this->travel(5)->minutes();

        $this->darDeBajaEntrenador($coach)->assertOk();

        $acceso->refresh();
        $this->assertTrue($acceso->active, 'I3: sigue activa en Personal, la puerta sigue abierta.');
        $this->assertNull($acceso->revoked_at);
    }

    // ── 2. Baja laboral desde Miembros ──────────────────────────────────────

    public function test_la_baja_laboral_desde_miembros_sin_confirmar_da_409_con_las_consecuencias_reales_y_no_cambia_nada(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();
        $tablet = $this->tablet();
        $this->clock('in', $this->enroll($ana, self::ANA, $this->face(1), $tablet)->json('verification.token'), $tablet)->assertCreated();
        $this->conPin($ana);
        $foto = $this->fotoLaboral($ana, $acceso);
        $ficha = $this->fichaIntacta($socia);
        $admin = $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.manage']);

        foreach ([[], ['confirm_offboarding' => false]] as $cuerpo) {
            $this->retirar($socia->user_id, $cuerpo, $admin)
                ->assertStatus(409)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'offboarding_requires_confirmation')
                ->assertJsonPath('message', 'Dar de baja a Ana María Rojas borra su rostro y su PIN y no se puede deshacer. Confírmalo para continuar.')
                ->assertJsonPath('employee.full_name', 'Ana María Rojas')
                ->assertJsonPath('employee.positions', [['key' => 'receptionist', 'label' => 'Recepción']])
                // CONTRATO: §3.6, el ejemplo completo: con rostro, PIN y jornada
                // abierta salen las seis líneas, en ese orden.
                ->assertJsonPath('consequences', [self::NO_JORNADA, self::SIN_ROSTRO, self::SIN_PIN, self::JORNADA_ABIERTA, self::SIN_PUERTA, self::MEMBRESIA_INTACTA]);
        }

        $this->assertSame($foto, $this->fotoLaboral($ana, $acceso), 'Sin confirmar no se toca nada: perfil, puerta, rostro, PIN ni jornada.');
        $this->assertSame($ficha, $this->fichaIntacta($socia));
    }

    public function test_las_consecuencias_de_la_baja_salen_del_estado_real_de_la_persona(): void
    {
        // Sin rostro, sin PIN y sin jornada abierta: no se le dice que pierde
        // lo que no tiene (§3.6, «se calculan con el estado real»).
        [$ana, $socia] = $this->empleadaVinculada();

        $this->retirar($socia->user_id, [], $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.manage']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'offboarding_requires_confirmation')
            ->assertJsonPath('consequences', [self::NO_JORNADA, self::SIN_PUERTA, self::MEMBRESIA_INTACTA]);

        $this->assertSame('active', StaffProfile::query()->sole()->status);
    }

    public function test_la_baja_laboral_confirmada_desde_miembros_da_de_baja_en_personal_y_apaga_la_puerta_sin_tocar_la_membresia(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();
        $tablet = $this->tablet();
        $this->clock('in', $this->enroll($ana, self::ANA, $this->face(1), $tablet)->json('verification.token'), $tablet)->assertCreated();
        $this->conPin($ana);
        $ficha = $this->fichaIntacta($socia);
        $this->travel(5)->minutes();

        $this->retirar($socia->user_id, ['confirm_offboarding' => true], $this->adminNombrado('Laura Supervisora', ['members.view', 'members.employee', 'workforce.manage']))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result', 'offboarded')
            ->assertJsonPath('access.employee.active', false)
            ->assertJsonPath('access.employee.linked', true);

        $perfil = StaffProfile::query()->sole();
        $this->assertSame(StaffProfile::STATUS_INACTIVE, $perfil->status);
        $this->assertSame(now()->toIso8601String(), $perfil->deactivated_at?->toIso8601String());
        $this->assertNull(TrainerFaceReference::query()->firstOrFail()->getRawOriginal('template'), 'Rostro borrado (retención).');
        $this->assertSame(WorkforcePin::STATUS_REVOKED, app(WorkforcePins::class)->status((int) $ana->id), 'PIN anulado.');
        $jornada = Workday::query()->sole();
        $this->assertSame(Workday::STATUS_INCIDENT, $jornada->status);
        $this->assertSame(Workday::INCIDENT_PROFILE_DEACTIVATED, $jornada->incident_reason);

        $acceso->refresh();
        $this->assertFalse($acceso->active);
        $this->assertNotNull($acceso->revoked_at);
        $this->assertSame('Laura Supervisora', $acceso->revoked_by_name);
        $this->assertSame('2027-12-31', $acceso->ends_on?->toDateString());
        $this->assertSame($ficha, $this->fichaIntacta($socia), 'Membresía pagada, plan y ficha intactos.');
        $this->identify(self::ANA, $tablet)->assertNotFound()->assertJsonPath('code', 'employee_not_found');
    }

    public function test_la_baja_laboral_desde_miembros_deja_traza_en_los_dos_modulos_y_avisa_a_personal(): void
    {
        [$ana, $socia] = $this->empleadaVinculada();

        $this->retirar($socia->user_id, ['confirm_offboarding' => true], $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.manage']))
            ->assertOk();

        $this->assertGreaterThanOrEqual(1, AuditLog::query()->where('module', 'workforce')->where('entity', 'staff_profile')->count());
        $this->assertGreaterThanOrEqual(1, AuditLog::query()->where('module', 'Miembros')->where('entity', 'acceso de empleado')->count());
        $this->assertSame(1, ClassEvent::query()->where('type', 'staff.updated')->where('reason', 'deactivated')->where('subject', $ana->uuid)->count());
    }

    // ── PUT sobre una puerta vinculada ──────────────────────────────────────

    public function test_apagar_por_put_la_puerta_de_alguien_activo_en_personal_da_409_employee_offboarding_required(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();
        $antes = $this->fila($acceso->id);

        $this->putJson("/api/users/{$socia->user_id}/employee-access", ['active' => false], $this->adminWithPermissions(['members.employee']))
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'employee_offboarding_required')
            ->assertJsonPath('message', self::TEXTO_OFFBOARDING_REQUIRED);

        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame(StaffProfile::STATUS_ACTIVE, StaffProfile::query()->sole()->status);
    }

    public function test_encender_por_put_la_puerta_de_alguien_de_baja_en_personal_da_409_employee_registration_required(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada(['active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Laura Supervisora']);
        $this->deBaja($ana);
        $antes = $this->fila($acceso->id);

        $this->putJson("/api/users/{$socia->user_id}/employee-access", ['active' => true], $this->adminWithPermissions(['members.employee']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'employee_registration_required')
            ->assertJsonPath('message', self::TEXTO_REGISTRATION_REQUIRED);

        $this->assertSame($antes, $this->fila($acceso->id));
        $this->assertSame(StaffProfile::STATUS_INACTIVE, StaffProfile::query()->sole()->status);
    }

    public function test_un_put_sin_active_no_reabre_la_puerta_vinculada_de_alguien_de_baja(): void
    {
        // Hoy, `active` ausente vale true y reabriría la puerta en silencio (D3.4).
        [$ana, $socia, $acceso] = $this->empleadaVinculada(['active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Laura Supervisora']);
        $this->deBaja($ana);
        $antes = $this->fila($acceso->id);
        $this->travel(5)->minutes();

        $this->putJson("/api/users/{$socia->user_id}/employee-access", ['ends_on' => '2028-01-31'], $this->adminWithPermissions(['members.employee']))
            ->assertOk()
            ->assertJsonPath('access.employee.active', false);

        $despues = $this->fila($acceso->id);
        $this->assertEquals(0, $despues['active'], '`active` ausente se conserva.');
        $this->assertSame($antes['revoked_at'], $despues['revoked_at']);
        $this->assertSame('Laura Supervisora', $despues['revoked_by_name']);
        $this->assertSame('2028-01-31', substr((string) $despues['ends_on'], 0, 10), 'Los campos de puerta sí se editan.');
    }

    public function test_un_put_en_una_puerta_vinculada_ignora_el_cargo_del_formulario(): void
    {
        [$ana, $socia, $acceso] = $this->empleadaVinculada();

        $this->putJson("/api/users/{$socia->user_id}/employee-access", ['position' => 'Jefa de piso', 'note' => 'Turno de tarde'], $this->adminWithPermissions(['members.employee']))
            ->assertOk();

        $acceso->refresh();
        $this->assertSame('Recepción', $acceso->position, 'I5: en filas vinculadas la etiqueta la escribe el servidor.');
        $this->assertSame('Turno de tarde', $acceso->note);
        $this->assertTrue($acceso->active, '`active` ausente se conserva.');
    }

    // ── 3. Entrenadores ─────────────────────────────────────────────────────

    public function test_la_puerta_vinculada_de_un_entrenador_sin_personal_se_apaga_y_enciende_por_put(): void
    {
        // D4: para el entrenador el acceso es solo la puerta.
        [$coach, $socio] = $this->entrenador();
        $acceso = $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta');
        $admin = $this->adminWithPermissions(['members.employee']);

        $this->putJson("/api/users/{$socio->user_id}/employee-access", ['active' => false], $admin)->assertOk();
        $this->assertFalse($acceso->fresh()->active);
        $this->putJson("/api/users/{$socio->user_id}/employee-access", ['active' => true], $admin)->assertOk();
        $this->assertTrue($acceso->fresh()->active);

        $this->assertSame('active', $coach->refresh()->status, 'La puerta no toca al entrenador.');
        $this->assertSame(0, StaffProfile::count());
    }

    public function test_retirar_la_puerta_de_un_entrenador_vinculado_sin_personal_es_como_hoy_y_no_toca_al_entrenador(): void
    {
        [$coach, $socio] = $this->entrenador();
        $acceso = $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta');
        $ficha = $this->fichaIntacta($socio);
        $this->travel(5)->minutes();

        $this->retirar($socio->user_id, [], $this->adminNombrado('Laura Supervisora', ['members.employee']))
            ->assertOk()
            ->assertJsonPath('result', 'revoked');

        $acceso->refresh();
        $this->assertFalse($acceso->active);
        $this->assertSame(now()->toIso8601String(), $acceso->revoked_at?->toIso8601String());
        $this->assertSame('Laura Supervisora', $acceso->revoked_by_name);
        $this->assertSame('active', $coach->refresh()->status);
        $this->assertSame(0, StaffProfile::count());
        $this->assertSame($ficha, $this->fichaIntacta($socio));
    }

    public function test_dar_de_baja_al_entrenador_desde_su_ficha_retira_su_puerta_vinculada(): void
    {
        [$coach, $socio] = $this->entrenador();
        $acceso = $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta');
        $ficha = $this->fichaIntacta($socio);
        $this->travel(5)->minutes();

        $this->darDeBajaEntrenador($coach)->assertOk();

        $acceso->refresh();
        $this->assertFalse($acceso->active, 'Sin ningún perfil laboral activo, la puerta se cierra.');
        $this->assertNotNull($acceso->revoked_at);
        $this->assertSame('2027-12-31', $acceso->ends_on?->toDateString());
        $this->assertSame($ficha, $this->fichaIntacta($socio));
    }

    public function test_dar_de_baja_al_entrenador_desde_el_modulo_entrenadores_retira_su_puerta_vinculada(): void
    {
        [$coach, $socio] = $this->entrenador();
        $acceso = $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta');
        $ficha = $this->fichaIntacta($socio);
        $this->travel(5)->minutes();

        $this->patchJson("/api/trainers/{$coach->id}", ['status' => 'inactive', 'confirm_deactivation' => true], $this->adminWithPermissions(self::ENTRENADORES))
            ->assertOk();

        $acceso->refresh();
        $this->assertFalse($acceso->active);
        $this->assertNotNull($acceso->revoked_at);
        $this->assertSame($ficha, $this->fichaIntacta($socio));
    }

    public function test_reactivar_al_entrenador_no_le_devuelve_la_puerta(): void
    {
        [$coach, $socio] = $this->entrenador();
        Trainer::query()->whereKey($coach->id)->update(['status' => 'inactive']);
        $acceso = $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta', ['active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Baja laboral']);
        $antes = $this->fila($acceso->id);
        $this->travel(5)->minutes();

        $this->postJson("/api/admin/trainers/{$coach->id}/activate", [], $this->adminWithPermissions(self::ENTRENADORES))->assertOk();

        $this->assertSame('active', $coach->refresh()->status);
        $this->assertSame($antes, $this->fila($acceso->id), 'D4: para el entrenador la puerta es opcional; reactivarlo no la abre.');
    }

    public function test_la_baja_del_entrenador_avisa_de_que_se_retira_su_puerta_vinculada(): void
    {
        [$coach, $socio] = $this->entrenador();
        $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta');

        $resumen = $this->getJson("/api/admin/trainers/{$coach->id}/offboarding", $this->adminWithPermissions(self::ENTRENADORES))
            ->assertOk()
            ->assertJsonPath('data.employee_access', ['linked' => true, 'active' => true]);
        $this->assertContains(self::SIN_PUERTA, $resumen->json('data.consequences'));

        // La misma información en el 409 de la baja sin confirmar.
        $confirmar = $this->postJson("/api/admin/trainers/{$coach->id}/deactivate", [], $this->adminWithPermissions(self::ENTRENADORES))
            ->assertStatus(409)
            ->assertJsonPath('code', 'deactivation_requires_confirmation')
            ->assertJsonPath('data.employee_access', ['linked' => true, 'active' => true]);
        $this->assertContains(self::SIN_PUERTA, $confirmar->json('data.consequences'));
    }

    public function test_con_perfil_doble_la_baja_del_entrenador_no_avisa_de_la_puerta_ni_la_retira(): void
    {
        [$coach, $socia] = $this->entrenador(self::LAURA, 'Laura Méndez');
        StaffProfile::create(['identity_id' => $coach->identity_id, 'full_name' => 'Laura Méndez', 'positions' => ['receptionist'], 'status' => 'active']);
        $acceso = $this->puertaVinculada($socia, $coach->identity, 'Recepción');

        $resumen = $this->getJson("/api/admin/trainers/{$coach->id}/offboarding", $this->adminWithPermissions(self::ENTRENADORES))
            ->assertOk()
            ->assertJsonPath('data.employee_access', null);
        $this->assertNotContains(self::SIN_PUERTA, $resumen->json('data.consequences'));

        $this->darDeBajaEntrenador($coach)->assertOk();
        $this->assertTrue($acceso->fresh()->active);
    }

    public function test_un_entrenador_inactivo_no_se_registra_y_su_fila_heredada_queda_intacta(): void
    {
        // Camilo en producción: ficha de entrenador inactiva y una puerta
        // manual anterior («Entrenador medio tiempo»).
        [$camilo, $socio] = $this->entrenador(self::CAMILO, 'Camilo Torres');
        Trainer::query()->whereKey($camilo->id)->update(['status' => 'inactive']);
        $heredada = EmployeeAccess::create([
            'user_id' => $socio->user_id, 'position' => 'Entrenador medio tiempo', 'source' => 'manual', 'active' => true,
            'starts_on' => '2026-10-14', 'granted_by_name' => 'Dueño Iron Body',
        ]);
        $antes = $this->fila($heredada->id);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->getJson("/api/users/{$socio->user_id}/employee-access", $admin)
            ->assertOk()
            ->assertJsonPath('workforce.situation', 'trainer_inactive')
            ->assertJsonPath('workforce.trainer.id', $camilo->id)
            ->assertJsonPath('workforce.trainer.status', 'inactive')
            ->assertJsonPath('workforce.access_link', 'unlinked')
            ->assertJsonPath('workforce.blocked_reason', 'trainer_inactive')
            ->assertJsonPath('workforce.next_action', 'none')
            ->assertJsonPath('workforce.can_register', false);

        $this->postJson("/api/users/{$socio->user_id}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => $camilo->identity->uuid], $admin)
            ->assertStatus(409)
            ->assertJsonPath('code', 'trainer_inactive')
            ->assertJsonPath('message', self::TEXTO_TRAINER_INACTIVE);

        $this->assertSame($antes, $this->fila($heredada->id));
        $this->assertSame(0, StaffProfile::count(), 'No se crea otra ficha laboral.');
        $this->assertSame('inactive', $camilo->refresh()->status);
    }

    // ── 4. Comisiones ───────────────────────────────────────────────────────

    public function test_una_fila_de_comisiones_no_se_registra_ni_se_vincula(): void
    {
        [$coach, $socio] = $this->entrenador();
        $comision = EmployeeAccess::create([
            'user_id' => $socio->user_id, 'position' => 'Entrenador', 'source' => 'commission', 'active' => true,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'granted_by_name' => 'Piso al día',
        ]);
        $antes = $this->fila($comision->id);
        $admin = $this->adminWithPermissions(self::REGISTRA);

        $this->getJson("/api/users/{$socio->user_id}/employee-access", $admin)
            ->assertOk()
            ->assertJsonPath('workforce.blocked_reason', 'employee_access_commission')
            ->assertJsonPath('workforce.can_register', false);

        $this->postJson("/api/users/{$socio->user_id}/employee-registration", ['identity_id' => $coach->identity->uuid], $admin)
            ->assertStatus(409)
            ->assertJsonPath('code', 'employee_access_commission')
            ->assertJsonPath('message', self::TEXTO_COMMISSION);

        $this->assertSame($antes, $this->fila($comision->id), 'I2: una fila de comisiones nunca lleva identity_id.');
    }

    public function test_la_baja_del_entrenador_deja_intacta_su_fila_de_comisiones(): void
    {
        [$coach, $socio] = $this->entrenador();
        $comision = EmployeeAccess::create([
            'user_id' => $socio->user_id, 'position' => 'Entrenador', 'source' => 'commission', 'active' => true,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'granted_by_name' => 'Piso al día',
        ]);
        $antes = $this->fila($comision->id);
        $this->travel(5)->minutes();

        $this->darDeBajaEntrenador($coach)->assertOk();

        $this->assertSame($antes, $this->fila($comision->id), 'La fila de comisiones la mueve solo el piso.');
    }

    public function test_la_sincronizacion_de_comisiones_devuelve_la_puerta_manual_vinculada_sin_tocarla(): void
    {
        [$coach, $socio] = $this->entrenador();
        // Comisiones encuentra al socio por `members.identity_id` (vínculo OTP
        // heredado): estado de datos para que `sync` llegue a la fila.
        $socio->forceFill(['identity_id' => $coach->identity_id])->save();
        $acceso = $this->puertaVinculada($socio, $coach->identity, 'Entrenador de planta');
        $antes = $this->fila($acceso->id);
        $this->travel(5)->minutes();

        $devuelta = app(TrainerCommissionAccess::class)->sync($coach->fresh());

        $this->assertSame($acceso->id, $devuelta?->id);
        $this->assertSame($antes, $this->fila($acceso->id), 'Lo manual manda: el piso no la toca.');
    }

    // ── 5. Legado: filas sin vincular ───────────────────────────────────────

    public function test_una_fila_heredada_se_edita_por_put_exactamente_como_hoy(): void
    {
        $socio = $this->socio('1075000040', ['full_name' => 'Leidy Nieto'], ['name' => 'Leidy Nieto']);
        $heredada = EmployeeAccess::create([
            'user_id' => $socio->user_id, 'position' => 'Asesor', 'source' => 'manual', 'active' => false,
            'revoked_at' => now(), 'revoked_by_name' => 'Otro Admin', 'granted_by_name' => 'administradora',
        ]);

        // Hoy: `active` ausente vale true, el cargo es texto libre y quien la
        // dio no cambia.
        $this->putJson("/api/users/{$socio->user_id}/employee-access", ['position' => 'Asesora de ventas'], $this->adminWithPermissions(['members.employee']))
            ->assertOk();

        $heredada->refresh();
        $this->assertTrue($heredada->active);
        $this->assertNull($heredada->revoked_at);
        $this->assertNull($heredada->revoked_by_name);
        $this->assertSame('Asesora de ventas', $heredada->position);
        $this->assertSame('administradora', $heredada->granted_by_name);
        $this->assertNull($this->fila($heredada->id)['identity_id'] ?? null, 'Un PUT no vincula.');
        $this->assertSame(0, StaffProfile::count());
    }

    public function test_una_fila_heredada_se_retira_por_delete_como_hoy_sin_tocar_personal(): void
    {
        // Recepcionista de Personal con una puerta anterior SIN vincular.
        $ana = $this->receptionist(self::ANA, 'Ana María Rojas');
        $socia = $this->socio(self::ANA, ['full_name' => 'Ana María Rojas'], ['name' => 'Ana María Rojas']);
        $heredada = $this->conPagoYAccesoGratuito($socia);
        $this->travel(5)->minutes();

        $this->retirar($socia->user_id, [], $this->adminNombrado('Laura Supervisora', ['members.employee']))
            ->assertOk()
            ->assertJsonPath('result', 'revoked');

        $heredada->refresh();
        $this->assertFalse($heredada->active);
        $this->assertNotNull($heredada->revoked_at);
        $this->assertSame('Laura Supervisora', $heredada->revoked_by_name);
        $this->assertSame(StaffProfile::STATUS_ACTIVE, StaffProfile::query()->where('identity_id', $ana->id)->value('status'), 'Retirar una puerta heredada no es una baja laboral.');
    }

    public function test_la_baja_en_personal_no_toca_una_fila_heredada(): void
    {
        $ana = $this->receptionist(self::ANA, 'Ana María Rojas');
        $socia = $this->socio(self::ANA, ['full_name' => 'Ana María Rojas'], ['name' => 'Ana María Rojas']);
        $heredada = $this->conPagoYAccesoGratuito($socia);
        $antes = $this->fila($heredada->id);
        $this->travel(5)->minutes();

        $this->patchJson("/api/admin/workforce/staff/{$ana->uuid}", ['status' => 'inactive'], $this->adminWithPermissions(['workforce.manage']))->assertOk();

        $this->assertSame($antes, $this->fila($heredada->id), 'Sin vincular, la baja en Personal no la toca (decisión del 2026-10-15).');
    }

    public function test_la_baja_del_entrenador_no_toca_una_fila_heredada(): void
    {
        [$coach, $socio] = $this->entrenador();
        $heredada = EmployeeAccess::create([
            'user_id' => $socio->user_id, 'position' => 'Entrenador', 'source' => 'manual', 'active' => true, 'granted_by_name' => 'Dueño Iron Body',
        ]);
        $antes = $this->fila($heredada->id);
        $this->travel(5)->minutes();

        $this->darDeBajaEntrenador($coach)->assertOk();

        $this->assertSame($antes, $this->fila($heredada->id));
    }
}
