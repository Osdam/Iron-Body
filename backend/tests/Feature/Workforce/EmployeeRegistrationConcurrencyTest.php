<?php

namespace Tests\Feature\Workforce;

use App\Models\AuditLog;
use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\Notification;
use App\Models\StaffProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Workforce\Concerns\MemberKit;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * DOS ENTRADAS, UNA PERSONA: carreras entre «Registrar» (Miembros) y
 * «Agregar» (Personal) (caso 5 de PLAN.md §8.1; diseño en §4.2).
 *
 * En SQLite no hay dos conexiones: la carrera se provoca con un gancho
 * `creating` que inserta al COMPETIDOR justo después de que la petición haya
 * comprobado que no había nadie, como hace
 * AdminWorkforceTest::test_dos_altas_simultaneas_de_la_misma_persona_dan_409_y_no_500.
 * El índice único choca y la respuesta tiene que ser un 409 con su código
 * (nunca un 500) sin dejar nada a medias de ESTA petición: ni perfil, ni
 * puerta, ni usuario, ni ficha de socio, ni aviso de socio creado.
 *
 * La concurrencia REAL (dos procesos, PostgreSQL) es la repro de §8.4.
 */
class EmployeeRegistrationConcurrencyTest extends TestCase
{
    use MemberKit;
    use RefreshDatabase;
    use WorkforceKit;

    private const DOC = '1075000701';

    private const OTRO = '1075000702';

    private const TEXTO_REGISTRATION_CONFLICT = 'Otra persona acaba de registrar a esta persona. Vuelve a comprobarlo.';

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

    private function registrar(int $userId): TestResponse
    {
        return $this->postJson("/api/users/{$userId}/employee-registration", ['positions' => ['receptionist'], 'identity_id' => null],
            $this->adminWithPermissions(['members.view', 'members.employee', 'workforce.view', 'workforce.manage']));
    }

    private function agregar(array $cambios = []): TestResponse
    {
        return $this->postJson('/api/admin/workforce/staff', array_replace_recursive([
            'full_name' => 'Pedro Nuevo Ruiz',
            'document' => self::DOC,
            'phone' => '+57 310 222 3344',
            'positions' => ['maintenance'],
            'identity_id' => null,
            'member' => ['user_id' => null, 'birth_date' => '1995-04-10', 'email' => null],
            'employee_access' => ['starts_on' => null, 'ends_on' => null, 'access_days' => null, 'access_windows' => null, 'note' => null],
        ], $cambios), $this->adminWithPermissions(['members.view', 'members.employee', 'members.create', 'workforce.view', 'workforce.manage']));
    }

    /** La identidad que la petición ya resolvió (fuera de la transacción). */
    private function identidadDelDocumento(): ?int
    {
        $id = Identity::query()->where('document_normalized', self::DOC)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Otra alta de Personal de la misma persona confirma su perfil ahora. */
    private function competidorEnPersonal(bool &$insertado, ?bool &$fichaYaCreada = null): void
    {
        StaffProfile::creating(function () use (&$insertado, &$fichaYaCreada): void {
            if ($insertado) {
                return;
            }
            $insertado = true;
            $fichaYaCreada = User::query()->where('document', self::DOC)->exists();
            DB::table('staff_profiles')->insert([
                'uuid' => (string) Str::uuid(), 'identity_id' => $this->identidadDelDocumento(), 'full_name' => 'La otra alta',
                'positions' => '["receptionist"]', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * Otro registro confirma la puerta ahora.
     *
     * @param  'user_id'|'identity_id'  $choque  el índice único con el que choca
     */
    private function competidorEnLaPuerta(bool &$insertado, string $choque, int $userId): void
    {
        EmployeeAccess::creating(function () use (&$insertado, $choque, $userId): void {
            if ($insertado) {
                return;
            }
            $insertado = true;
            DB::table('employee_accesses')->insert(array_merge(
                ['user_id' => $userId, 'position' => 'La otra', 'source' => 'manual', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
                $choque === 'identity_id' ? ['identity_id' => $this->identidadDelDocumento()] : [],
            ));
        });
    }

    /** Nada de ESTA petición: ni perfil, ni puerta, ni traza de alta. */
    private function assertNadaAMedias(): void
    {
        $this->assertSame(0, StaffProfile::query()->where('full_name', '!=', 'La otra alta')->count(), 'Ningún perfil de esta petición.');
        $this->assertSame(0, EmployeeAccess::query()->where('position', '!=', 'La otra')->count(), 'Ninguna puerta de esta petición.');
        $this->assertSame(0, EmployeeAccess::query()->whereNotNull('identity_id')->where('position', '!=', 'La otra')->count());
        $this->assertSame(0, AuditLog::query()->where('summary', 'like', 'Registró como empleado%')->count());
        $this->assertSame(1, Identity::query()->where('document_normalized', self::DOC)->count(), 'Una sola identidad para el documento.');
    }

    // ── Desde Miembros ──────────────────────────────────────────────────────

    public function test_si_otra_alta_crea_el_perfil_mientras_se_registra_desde_miembros_responde_409_staff_profile_exists_sin_nada_a_medias(): void
    {
        $socio = $this->socio(self::DOC);
        $antes = $this->intocable($socio);
        $insertado = false;
        $this->competidorEnPersonal($insertado);

        $this->registrar($socio->user_id)
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'staff_profile_exists');

        $this->assertTrue($insertado, 'El competidor llegó a insertar: la carrera ocurrió.');
        $this->assertNadaAMedias();
        $this->assertSame($antes, $this->intocable($socio));
    }

    public function test_si_otro_registro_crea_la_puerta_mientras_se_registra_desde_miembros_responde_409_registration_conflict_sin_nada_a_medias(): void
    {
        $socio = $this->socio(self::DOC);
        $antes = $this->intocable($socio);
        $insertado = false;
        $this->competidorEnLaPuerta($insertado, 'user_id', $socio->user_id);

        $this->registrar($socio->user_id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'registration_conflict')
            ->assertJsonPath('message', self::TEXTO_REGISTRATION_CONFLICT);

        $this->assertTrue($insertado);
        $this->assertNadaAMedias();
        $this->assertSame($antes['user'], $this->intocable($socio)['user']);
        $this->assertSame($antes['payments'], $this->intocable($socio)['payments']);
    }

    public function test_si_otra_ficha_toma_la_identidad_mientras_se_registra_desde_miembros_responde_409_registration_conflict(): void
    {
        // Choca con el índice NUEVO (`employee_accesses.identity_id`, I1).
        $socio = $this->socio(self::DOC);
        $otra = $this->socio(self::OTRO, ['full_name' => 'Otra Ficha'], ['name' => 'Otra Ficha']);
        $insertado = false;
        $this->competidorEnLaPuerta($insertado, 'identity_id', $otra->user_id);

        $this->registrar($socio->user_id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'registration_conflict');

        $this->assertTrue($insertado);
        $this->assertNadaAMedias();
        $this->assertNull(EmployeeAccess::query()->where('user_id', $socio->user_id)->first());
    }

    // ── Desde Personal ──────────────────────────────────────────────────────

    public function test_si_otra_alta_crea_el_perfil_mientras_se_agrega_en_personal_responde_409_staff_profile_exists_sin_ficha_a_medias(): void
    {
        $usuarios = User::count();
        $fichas = Member::count();
        $insertado = false;
        $fichaYaCreada = null;
        $this->competidorEnPersonal($insertado, $fichaYaCreada);

        $this->agregar()
            ->assertStatus(409)
            ->assertJsonPath('code', 'staff_profile_exists');

        $this->assertTrue($insertado);
        // CONTRATO: §4.2 «d. ficha de socio» va antes de «e. staff»: al chocar,
        // la ficha nueva ya existía en la transacción. Si no, esta prueba no
        // ejercita su deshacer y lo de abajo pasaría en vacío.
        $this->assertTrue($fichaYaCreada, 'Precondición: la carrera llega con la ficha nueva ya creada (§4.2 d → e).');
        $this->assertNadaAMedias();
        $this->assertSame($usuarios, User::count(), 'Ni usuario…');
        $this->assertSame($fichas, Member::count(), '…ni ficha de socio a medias.');
        $this->assertSame(0, Notification::query()->where('title', 'Miembro creado')->count(), 'Ni aviso de un socio que no existe.');
    }

    public function test_si_otro_registro_crea_la_puerta_mientras_se_agrega_en_personal_no_queda_ni_usuario_ni_ficha(): void
    {
        // El usuario de esta alta aún no existe: el competidor choca por la identidad.
        $otra = $this->socio(self::OTRO, ['full_name' => 'Otra Ficha'], ['name' => 'Otra Ficha']);
        $usuarios = User::count();
        $fichas = Member::count();
        $insertado = false;
        $this->competidorEnLaPuerta($insertado, 'identity_id', $otra->user_id);

        $this->agregar()
            ->assertStatus(409)
            ->assertJsonPath('code', 'registration_conflict')
            ->assertJsonPath('message', self::TEXTO_REGISTRATION_CONFLICT);

        $this->assertTrue($insertado);
        $this->assertNadaAMedias();
        $this->assertSame($usuarios, User::count());
        $this->assertSame($fichas, Member::count());
        $this->assertSame(0, User::query()->where('document', self::DOC)->count());
        $this->assertSame(0, Notification::query()->where('title', 'Miembro creado')->count());
    }

    public function test_si_otro_alta_de_socio_toma_el_documento_mientras_se_agrega_en_personal_responde_409_registration_conflict(): void
    {
        // §3.8: «choques en ficha nueva: documento → registration_conflict».
        $insertado = false;
        User::creating(function () use (&$insertado): void {
            if ($insertado) {
                return;
            }
            $insertado = true;
            DB::table('users')->insert([
                'name' => 'La otra alta', 'email' => 'otra-'.uniqid().'@ironbody.test', 'password' => 'x',
                'document' => self::DOC, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->agregar()
            ->assertStatus(409)
            ->assertJsonPath('code', 'registration_conflict');

        $this->assertTrue($insertado);
        $this->assertNadaAMedias();
        $this->assertSame(0, User::query()->where('name', 'Pedro Nuevo Ruiz')->count());
        $this->assertSame(0, Member::query()->where('full_name', 'Pedro Nuevo Ruiz')->count());
    }

    public function test_si_otro_socio_toma_el_correo_mientras_se_agrega_en_personal_responde_422_email(): void
    {
        // §3.8: «choques en ficha nueva: correo → 422», con la clave ANIDADA de
        // la aclaración A6 (DECISIONES-LEAD): `errors["member.email"]`.
        $insertado = false;
        User::creating(function () use (&$insertado): void {
            if ($insertado) {
                return;
            }
            $insertado = true;
            DB::table('users')->insert([
                'name' => 'La otra alta', 'email' => 'pedro@correo.test', 'password' => 'x',
                'document' => self::OTRO, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->agregar(['member' => ['email' => 'pedro@correo.test']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('member.email')
            ->assertJsonMissingValidationErrors('email');

        $this->assertTrue($insertado);
        $this->assertNadaAMedias();
        $this->assertSame(0, User::query()->where('name', 'Pedro Nuevo Ruiz')->count());
        $this->assertSame(0, Member::query()->where('full_name', 'Pedro Nuevo Ruiz')->count());
    }

    // ── La identidad, fuera de la transacción (como el alta de hoy) ─────────

    /**
     * En PostgreSQL, la relectura de `ensureIdentity` ante una carrera falla
     * dentro de una transacción abortada: el INSERT de la identidad tiene que
     * ir al nivel de fuera (el de la prueba). Mismo patrón que
     * AdminWorkforceTest::test_la_identidad_del_alta_se_resuelve_fuera_de_la_transaccion.
     *
     * @return list<int>
     */
    private function nivelesDeInsercionDeIdentidades(callable $peticion): array
    {
        $niveles = [];
        DB::listen(function ($q) use (&$niveles): void {
            if (str_starts_with(strtolower($q->sql), 'insert into "identities"')) {
                $niveles[] = DB::transactionLevel();
            }
        });
        $peticion();

        return $niveles;
    }

    public function test_la_identidad_del_registro_desde_miembros_se_resuelve_fuera_de_la_transaccion(): void
    {
        $socio = $this->socio(self::DOC);
        $base = DB::transactionLevel();

        $niveles = $this->nivelesDeInsercionDeIdentidades(fn () => $this->registrar($socio->user_id)->assertCreated());

        $this->assertSame([$base], $niveles);
    }

    public function test_la_identidad_del_alta_de_personal_con_puerta_se_resuelve_fuera_de_la_transaccion(): void
    {
        $base = DB::transactionLevel();

        // Con `registration`: que sea el alta nueva y no la deprecada, que ya lo cumple.
        $niveles = $this->nivelesDeInsercionDeIdentidades(fn () => $this->agregar()->assertCreated()->assertJsonPath('registration.member_created', true));

        $this->assertSame([$base], $niveles);
    }
}
