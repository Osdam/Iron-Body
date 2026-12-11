<?php

namespace Tests\Feature\Outreach\Canary;

use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Canary\Support\CanaryWorld;
use Tests\TestCase;

class CanaryAuthorizationPostgresSchemaTest extends TestCase
{
    use CanaryWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Restricciones/roles PostgreSQL del banco QA.');
        }
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('55432', (string) config('database.connections.pgsql.port'));
        $this->assertMatchesRegularExpression('/^subs_bea_qa_canary_[a-z0-9_]+$/D', config('database.connections.pgsql.database'));
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:01:00', 'UTC'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->forgetCanaryFacts();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sqlRejected(string $state, callable $query): void
    {
        try {
            DB::transaction($query);
            $this->fail('La base debía rechazar esta mutación.');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->errorInfo[0] ?? null, $e->getMessage());
        }
    }

    public function test_objetivos_y_eventos_son_inmutables_y_los_limites_tienen_check_real(): void
    {
        $this->approveCanary($this->fixedCanaryWorld());
        $this->sqlRejected('42501', fn () => DB::table(CanaryAuthorization::TARGETS)->where('id', '>', 0)->update(['phone_ref' => str_repeat('a', 64)]));
        $this->sqlRejected('42501', fn () => DB::table(CanaryAuthorization::TARGETS)->where('id', '>', 0)->delete());
        $this->sqlRejected('42501', fn () => DB::table(CanaryAuthorization::EVENTS)->where('id', '>', 0)->update(['kind' => 'altered']));
        $this->sqlRejected('42501', fn () => DB::table(CanaryAuthorization::EVENTS)->where('id', '>', 0)->delete());
        $this->sqlRejected('23514', fn () => DB::table(CanaryAuthorization::AUTHORIZATIONS)->update(['reserved_units' => 4, 'reserved_micros' => 50000]));
        $this->sqlRejected('23514', fn () => DB::table(CanaryAuthorization::AUTHORIZATIONS)->update(['reserved_units' => 1, 'reserved_micros' => 10000]));
        $this->sqlRejected('23514', fn () => DB::table(CanaryAuthorization::AUTHORIZATIONS)->update(['approved_by_identity_id' => DB::table(CanaryAuthorization::AUTHORIZATIONS)->value('prepared_by_identity_id')]));
        $this->assertSame(3, DB::table(CanaryAuthorization::TARGETS)->count());
        $this->assertSame(2, DB::table(CanaryAuthorization::EVENTS)->count());
    }

    public function test_fk_compuesta_no_permite_reutilizar_un_target_en_otra_autorizacion(): void
    {
        $this->approveCanary($this->fixedCanaryWorld());
        $copy = (array) DB::table(CanaryAuthorization::AUTHORIZATIONS)->first();
        unset($copy['id']);
        $copy['uuid'] = (string) Str::uuid();
        $copy['request_uuid'] = (string) Str::uuid();
        $copy['exercise_key'] = 'QA-SYNTHETIC-COMPOSITE-FOREIGN-KEY';
        $other = DB::table(CanaryAuthorization::AUTHORIZATIONS)->insertGetId($copy);
        $target = DB::table(CanaryAuthorization::TARGETS)->first();
        $this->sqlRejected('23503', fn () => DB::table(CanaryAuthorization::CLAIMS)->insert(['authorization_id' => $other, 'target_id' => $target->id,
            'job_uuid' => (string) Str::uuid(), 'marketing_message_id' => 999999, 'payload_hash' => str_repeat('a', 64),
            'state' => 'reserved', 'cost_micros' => 12500, 'created_at' => now(), 'updated_at' => now()]));
        $this->assertSame(0, DB::table(CanaryAuthorization::CLAIMS)->count());
    }

    public function test_el_rol_app_no_puede_cambiar_alcance_payload_ni_borrar_auditoria(): void
    {
        // Rol NOLOGIN local transaccional; nunca se modifica un rol de producción.
        DB::statement("DO $$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='iron_app') THEN CREATE ROLE iron_app NOLOGIN NOSUPERUSER NOINHERIT; END IF; END $$");
        DB::statement('GRANT USAGE ON SCHEMA public TO iron_app');
        $migration = require base_path('database/migrations/2026_12_11_210001_create_outreach_canary_authorizations.php');
        $migration->down();
        $migration->up();
        $this->approveCanary($this->fixedCanaryWorld());
        foreach ([CanaryAuthorization::AUTHORIZATIONS, CanaryAuthorization::TARGETS, CanaryAuthorization::CLAIMS, CanaryAuthorization::EVENTS] as $table) {
            $p = DB::selectOne("SELECT has_table_privilege('iron_app', ?, 'SELECT') AS s, has_table_privilege('iron_app', ?, 'INSERT') AS i, has_table_privilege('iron_app', ?, 'DELETE') AS d", [$table, $table, $table]);
            $this->assertTrue($p->s);
            $this->assertTrue($p->i);
            $this->assertFalse($p->d);
        }
        foreach ([['outreach_canary_authorizations', 'scope_json'], ['outreach_canary_targets', 'phone_ref'], ['outreach_canary_claims', 'payload_hash'], ['outreach_canary_events', 'details']] as [$table, $column]) {
            $this->assertFalse(DB::selectOne("SELECT has_column_privilege('iron_app', ?, ?, 'UPDATE') AS u", [$table, $column])->u);
        }
        DB::transaction(function () {
            DB::statement('SET LOCAL ROLE iron_app');
            $this->assertSame(3, DB::table(CanaryAuthorization::TARGETS)->count());
            DB::table(CanaryAuthorization::EVENTS)->insert(['authorization_id' => 1, 'kind' => 'qa_role_insert', 'details' => '{}', 'created_at' => now()]);
        });
        $this->sqlRejected('42501', function () {
            DB::statement('SET LOCAL ROLE iron_app');
            DB::table(CanaryAuthorization::AUTHORIZATIONS)->update(['scope_json' => '{}']);
        });
        $this->sqlRejected('42501', function () {
            DB::statement('SET LOCAL ROLE iron_app');
            DB::table(CanaryAuthorization::EVENTS)->where('id', '>', 0)->delete();
        });
        try {
            $migration->down();
            $this->fail('Una reversión nunca borra auditoría poblada.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('auditoría', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(CanaryAuthorization::AUTHORIZATIONS));
        Http::assertNothingSent();
    }
}
