<?php

namespace Tests\Feature\Access;

use App\Models\Admin;
use App\Models\RolePermission;
use App\Services\UltronStudio\StudioStrategyConfig;
use App\Support\Access\CrmPermission;
use App\Support\Access\RolePermissionPolicy;
use App\Support\Moderation\ModerationPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudioStrategyEditorDelegationTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = 'a1234567-1234-4123-8123-123456789abc';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['iron_crm.strategy_editor_admin_uuids' => []]);
    }

    private function account(string $role = Admin::ROLE_ADMINISTRATIVO): Admin
    {
        return Admin::create([
            'name' => 'Cuenta de prueba', 'email' => Str::uuid().'@ironbody.test',
            'password' => 'test-password', 'role' => $role, 'status' => 'active',
        ]);
    }

    public function test_vacio_no_cambia_ningun_permiso_ni_la_politica_por_rol(): void
    {
        foreach (Admin::ROLES as $role) {
            $this->assertSame(CrmPermission::defaultsFor($role), CrmPermission::forAdmin($this->account($role)));
        }
        $this->assertSame(0, RolePermission::count());
        $this->assertSame([], $this->readEditorConfig(null));
    }

    public function test_delega_solo_edicion_al_uuid_sin_cambiar_rol_moderacion_ni_otros_permisos(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, StudioStrategyConfig::VIEW, true);
        $target = $this->account();
        $other = $this->account();
        $before = CrmPermission::forAdmin($target);
        $moderation = ModerationPermission::forAdmin($target);
        config(['iron_crm.strategy_editor_admin_uuids' => [(string) $target->uuid]]);

        $this->assertSame([...$before, StudioStrategyConfig::EDIT], CrmPermission::forAdmin($target));
        $this->assertSame($before, CrmPermission::forAdmin($other));
        $this->assertSame($before, app(RolePermissionPolicy::class)->effectiveFor($target->role));
        $this->assertSame($moderation, ModerationPermission::forAdmin($target->fresh()));
        $this->assertSame(Admin::ROLE_ADMINISTRATIVO, $target->fresh()->role);
        $this->assertSame(1, RolePermission::count(), 'Solo persiste el VIEW previo; delegar no escribe permisos.');

        $this->getJson('/api/admin/auth/me', $this->actingAsAdmin($target))->assertOk()
            ->assertJsonPath('user.permissions', [...$before, StudioStrategyConfig::EDIT]);
        config(['iron_crm.strategy_editor_admin_uuids' => []]);
        $this->assertSame($before, CrmPermission::forAdmin($target), 'Retirar la configuración revoca la delegación.');
    }

    public function test_inactivo_sin_view_rol_desconocido_y_token_compartido_no_reciben_delegacion(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, StudioStrategyConfig::VIEW, true);
        $inactive = $this->account();
        $inactive->update(['status' => 'inactive']);
        $noView = $this->account(Admin::ROLE_RECEPCION);
        $unknown = $this->account('Rol desconocido');
        $sharedBefore = CrmPermission::forAdmin(null);
        config(['iron_crm.strategy_editor_admin_uuids' => [$inactive->uuid, $noView->uuid, $unknown->uuid]]);

        $this->assertSame([], CrmPermission::forAdmin($inactive));
        $this->assertSame([], CrmPermission::forAdmin($unknown));
        $this->assertNotContains(StudioStrategyConfig::EDIT, CrmPermission::forAdmin($noView));
        $this->assertSame($sharedBefore, CrmPermission::forAdmin(null));
        $this->assertNotContains(StudioStrategyConfig::EDIT, $sharedBefore);
    }

    public function test_revocar_view_o_denegar_edit_expresamente_prevalece_sobre_la_delegacion(): void
    {
        $target = $this->account();
        config(['iron_crm.strategy_editor_admin_uuids' => [$target->uuid]]);
        $policy = app(RolePermissionPolicy::class);
        $policy->set($target->role, StudioStrategyConfig::VIEW, false);
        $this->assertNotContains(StudioStrategyConfig::EDIT, CrmPermission::forAdmin($target));

        $policy->set($target->role, StudioStrategyConfig::VIEW, true);
        // Una fila negativa se distingue de la ausencia de permiso por defecto.
        RolePermission::create(['role' => $target->role, 'permission' => StudioStrategyConfig::EDIT, 'granted' => false]);
        $policy->flush();
        $this->assertTrue($policy->explicitlyDenies($target->role, StudioStrategyConfig::EDIT));
        $this->assertNotContains(StudioStrategyConfig::EDIT, CrmPermission::forAdmin($target));
    }

    public function test_config_cacheada_invalida_falla_cerrada_incluso_si_incluye_el_uuid_correcto(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, StudioStrategyConfig::VIEW, true);
        $target = $this->account();
        foreach ([$target->uuid, true, null, ['uuid' => $target->uuid], [$target->uuid, '*'], [$target->uuid, 26], array_fill(0, 21, $target->uuid)] as $invalid) {
            config(['iron_crm.strategy_editor_admin_uuids' => $invalid]);
            $this->assertNotContains(StudioStrategyConfig::EDIT, CrmPermission::forAdmin($target));
        }
        config(['iron_crm.strategy_editor_admin_uuids' => [strtoupper($target->uuid)]]);
        $this->assertContains(StudioStrategyConfig::EDIT, CrmPermission::forAdmin($target));
    }

    public function test_parser_estricto_acotado_y_vacio_por_defecto(): void
    {
        foreach ([null, '', ' ', '26', '*', self::UUID.',', self::UUID.',bad', 'x'.self::UUID, self::UUID."\nother", implode(',', array_fill(0, 21, self::UUID)), str_repeat(' ', 740)] as $invalid) {
            $this->assertSame([], $this->readEditorConfig($invalid));
        }
        $this->assertSame([self::UUID], $this->readEditorConfig(' '.strtoupper(self::UUID).' , '.self::UUID.' '));
        $this->assertSame([self::UUID], $this->readEditorConfig(implode(',', array_fill(0, 20, self::UUID))));
    }

    public function test_api_permite_crear_estrategia_pero_no_general_aprobar_o_publicar(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, StudioStrategyConfig::VIEW, true);
        $target = $this->account();
        config([
            'iron_crm.strategy_editor_admin_uuids' => [$target->uuid],
            'ultron_studio.strategies.enabled' => true,
        ]);
        $headers = $this->actingAsAdmin($target);
        $this->postJson('/api/admin/ultron-studio/strategies', [
            'clientRequestId' => (string) Str::uuid(), 'key' => 'delegacion-test',
            'name' => 'Estrategia de prueba', 'purpose' => 'commercial',
        ], $headers)->assertCreated();
        $this->putJson('/api/admin/ultron-studio/draft', [], $headers)
            ->assertForbidden()->assertJsonPath('required_permission', 'ultron.edit_draft');
        $uuid = (string) Str::uuid();
        $this->postJson("/api/admin/ultron-studio/strategies/versions/{$uuid}/approve", [], $headers)
            ->assertForbidden()->assertJsonPath('required_permission', StudioStrategyConfig::APPROVE);
        $this->postJson("/api/admin/ultron-studio/strategies/versions/{$uuid}/publish", [], $headers)
            ->assertForbidden()->assertJsonPath('required_permission', StudioStrategyConfig::PUBLISH);
    }

    private function readEditorConfig(?string $value): array
    {
        $key = 'ULTRON_STUDIO_STRATEGIES_EDITOR_ADMIN_UUIDS';
        $before = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
        if ($value !== null) {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
        try {
            return (require base_path('config/iron_crm.php'))['strategy_editor_admin_uuids'];
        } finally {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
            [$server, $environment, $process] = $before;
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
            if ($environment !== null) {
                $_ENV[$key] = $environment;
            }
            if ($process !== false) {
                putenv("{$key}={$process}");
            }
        }
    }
}
