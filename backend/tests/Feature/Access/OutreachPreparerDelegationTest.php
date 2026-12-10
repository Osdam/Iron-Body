<?php

namespace Tests\Feature\Access;

use App\Models\Admin;
use App\Models\OutreachConsent;
use App\Models\RolePermission;
use App\Models\UltronStudio\StudioCanaryNumber;
use App\Support\Access\CrmPermission;
use App\Support\Access\RolePermissionPolicy;
use App\Support\Moderation\ModerationPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutreachPreparerDelegationTest extends TestCase
{
    use RefreshDatabase;

    private const GRANTS = ['commercial_automation.consents_record', 'ultron.canary_manage'];

    private const UUID = 'a1234567-1234-4123-8123-123456789abc';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['iron_crm.strategy_editor_admin_uuids' => [], 'iron_crm.outreach_preparer_admin_uuids' => []]);
    }

    private function account(string $role = Admin::ROLE_ADMINISTRATIVO): Admin
    {
        return Admin::create([
            'name' => 'Preparador de prueba', 'email' => Str::uuid().'@ironbody.test',
            'password' => 'test-password', 'role' => $role, 'status' => 'active',
        ]);
    }

    public function test_vacio_conserva_todos_los_roles_y_no_escribe_politica(): void
    {
        foreach (Admin::ROLES as $role) {
            $this->assertSame(CrmPermission::defaultsFor($role), CrmPermission::forAdmin($this->account($role)));
        }
        $this->assertSame([], $this->readConfig(null));
        $this->assertSame(0, RolePermission::count());
    }

    public function test_solo_uuid_elegido_recibe_los_dos_permisos_sin_cambiar_rol_moderacion_o_aprobaciones(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, 'ultron.view', true);
        $target = $this->account();
        $other = $this->account();
        $base = CrmPermission::forAdmin($target);
        $moderation = ModerationPermission::forAdmin($target);
        config(['iron_crm.outreach_preparer_admin_uuids' => [$target->uuid]]);

        $this->assertSame([...$base, ...self::GRANTS], CrmPermission::forAdmin($target));
        $this->assertSame($base, CrmPermission::forAdmin($other));
        $this->assertSame($base, app(RolePermissionPolicy::class)->effectiveFor($target->role));
        $this->assertSame(Admin::ROLE_ADMINISTRATIVO, $target->fresh()->role);
        $this->assertSame($moderation, ModerationPermission::forAdmin($target->fresh()));
        $this->assertSame(1, RolePermission::count());
        foreach (['commercial_automation.consents_confirm', 'ultron.canary_authorize', 'ultron.approve', 'ultron.strategies_publish', 'ultron.meta_templates_submit'] as $forbidden) {
            $this->assertNotContains($forbidden, CrmPermission::forAdmin($target));
        }
        $this->getJson('/api/admin/auth/me', $this->actingAsAdmin($target))->assertOk()
            ->assertJsonPath('user.permissions', [...$base, ...self::GRANTS]);
        config(['iron_crm.outreach_preparer_admin_uuids' => []]);
        $this->assertSame($base, CrmPermission::forAdmin($target));
    }

    public function test_conserva_la_delegacion_editor_existente_y_no_duplica_concesiones(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, 'ultron.view', true);
        $target = $this->account();
        config(['iron_crm.strategy_editor_admin_uuids' => [$target->uuid]]);
        $editorBefore = CrmPermission::forAdmin($target);
        $this->assertContains('ultron.strategies_edit', $editorBefore);
        config(['iron_crm.outreach_preparer_admin_uuids' => [$target->uuid]]);
        $this->assertSame([...$editorBefore, ...self::GRANTS], CrmPermission::forAdmin($target));

        $super = $this->account(Admin::ROLE_SUPER_ADMIN);
        $superBefore = CrmPermission::forAdmin($super);
        config(['iron_crm.outreach_preparer_admin_uuids' => [$target->uuid, $super->uuid]]);
        $this->assertSame($superBefore, CrmPermission::forAdmin($super));
        $this->assertSame(count($superBefore), count(array_unique(CrmPermission::forAdmin($super))));
    }

    public function test_inactivo_sin_view_rol_desconocido_y_credencial_compartida_no_reciben_concesiones(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, 'ultron.view', true);
        $inactive = $this->account();
        $inactive->update(['status' => 'inactive']);
        $noView = $this->account(Admin::ROLE_RECEPCION);
        $unknown = $this->account('Rol desconocido');
        $shared = CrmPermission::forAdmin(null);
        config(['iron_crm.outreach_preparer_admin_uuids' => [$inactive->uuid, $noView->uuid, $unknown->uuid]]);

        $this->assertSame([], CrmPermission::forAdmin($inactive));
        $this->assertSame([], CrmPermission::forAdmin($unknown));
        $this->assertSame($shared, CrmPermission::forAdmin(null));
        foreach (self::GRANTS as $permission) {
            $this->assertNotContains($permission, CrmPermission::forAdmin($noView));
            $this->assertNotContains($permission, $shared);
        }
    }

    public function test_denegaciones_explicitas_individuales_y_view_prevalecen(): void
    {
        $target = $this->account();
        $policy = app(RolePermissionPolicy::class);
        $policy->set($target->role, 'ultron.view', true);
        config(['iron_crm.outreach_preparer_admin_uuids' => [$target->uuid]]);
        $base = app(RolePermissionPolicy::class)->effectiveFor($target->role);
        foreach (self::GRANTS as $denied) {
            $row = RolePermission::create(['role' => $target->role, 'permission' => $denied, 'granted' => false]);
            $policy->flush();
            $otherGrant = array_values(array_diff(self::GRANTS, [$denied]));
            $this->assertSame([...$base, ...$otherGrant], CrmPermission::forAdmin($target));
            $row->delete();
            $policy->flush();
        }
        $policy->set($target->role, 'ultron.view', false);
        foreach (self::GRANTS as $permission) {
            $this->assertNotContains($permission, CrmPermission::forAdmin($target));
        }
    }

    public function test_config_invalida_falla_cerrada_y_uuid_mayuscula_se_normaliza(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, 'ultron.view', true);
        $target = $this->account();
        $base = CrmPermission::forAdmin($target);
        foreach ([$target->uuid, true, null, ['uuid' => $target->uuid], [$target->uuid, '*'], [$target->uuid, 26], array_fill(0, 21, $target->uuid)] as $invalid) {
            config(['iron_crm.outreach_preparer_admin_uuids' => $invalid]);
            $this->assertSame($base, CrmPermission::forAdmin($target));
        }
        config(['iron_crm.outreach_preparer_admin_uuids' => [strtoupper($target->uuid)]]);
        $this->assertSame([...$base, ...self::GRANTS], CrmPermission::forAdmin($target));
    }

    public function test_api_deja_preparar_pero_no_confirmar_autorizar_o_publicar(): void
    {
        app(RolePermissionPolicy::class)->set(Admin::ROLE_ADMINISTRATIVO, 'ultron.view', true);
        $target = $this->account();
        config(['iron_crm.outreach_preparer_admin_uuids' => [$target->uuid]]);
        $headers = $this->actingAsAdmin($target);
        $uuid = (string) Str::uuid();

        // Pasa la llave de registrar; el texto legal sigue siendo obligatorio.
        $this->postJson('/api/admin/commercial-automation/consents', [], $headers)
            ->assertStatus(409)->assertJsonPath('code', 'consent_legal_text_missing');
        $this->postJson("/api/admin/commercial-automation/consents/{$uuid}/confirm", [], $headers)
            ->assertForbidden()->assertJsonPath('required_permission', 'commercial_automation.consents_confirm');
        $this->postJson("/api/admin/ultron-studio/integrations/canaries/{$uuid}/authorize", [], $headers)
            ->assertForbidden()->assertJsonPath('required_permission', 'ultron.canary_authorize');
        $this->postJson("/api/admin/ultron-studio/strategies/versions/{$uuid}/publish", [], $headers)
            ->assertForbidden()->assertJsonPath('required_permission', 'ultron.strategies_publish');

        $this->assertSame(0, OutreachConsent::count());
        $this->assertSame(0, StudioCanaryNumber::count());
    }

    public function test_parser_vacio_estricto_y_acotado(): void
    {
        foreach ([null, '', ' ', 'true', '26', '*', self::UUID.',', self::UUID.',bad', 'x'.self::UUID, self::UUID."\nother", implode(',', array_fill(0, 21, self::UUID)), str_repeat(' ', 740)] as $invalid) {
            $this->assertSame([], $this->readConfig($invalid));
        }
        $this->assertSame([self::UUID], $this->readConfig(' '.strtoupper(self::UUID).' , '.self::UUID.' '));
        $this->assertSame([self::UUID], $this->readConfig(implode(',', array_fill(0, 20, self::UUID))));
    }

    private function readConfig(?string $value): array
    {
        $key = 'OUTREACH_PREPARER_ADMIN_UUIDS';
        $before = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
        if ($value !== null) {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
        try {
            return (require base_path('config/iron_crm.php'))['outreach_preparer_admin_uuids'];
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
