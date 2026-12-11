<?php

namespace Tests\Feature\Outreach\Campaigns;

use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization as Authority;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Outreach\Campaigns\Support\CampaignSendWorld;
use Tests\TestCase;

class CampaignSendPostgresSchemaTest extends TestCase
{
    use CampaignSendWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real isolated QA PostgreSQL required.');
        }
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('55432', (string) config('database.connections.pgsql.port'));
        $this->assertMatchesRegularExpression('/^subs_bea_qa_campaign_send_[a-z0-9_]+$/D', config('database.connections.pgsql.database'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rejected(string $state, callable $mutation): void
    {
        try {
            DB::transaction($mutation);
            $this->fail('Mutation unexpectedly accepted.');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->errorInfo[0] ?? null, $e->getMessage());
        }
    }

    public function test_scope_targets_and_events_are_immutable_and_used_audit_cannot_rollback(): void
    {
        $w = $this->campaignApproved($this->campaignWorld());
        $a = DB::table(Authority::AUTH)->sole();
        foreach (['scope_json' => '{}', 'scope_hash' => str_repeat('a', 64), 'expires_at' => '2026-12-14 22:00:00', 'budget_micros' => 50000, 'max_units' => 4, 'prepared_by_identity_id' => 99999] as $k => $v) {
            $this->rejected('42501', fn () => DB::table(Authority::AUTH)->where('id', $a->id)->update([$k => $v]));
        }
        foreach ([Authority::AUTH, Authority::TARGETS, Authority::EVENTS] as $table) {
            $this->rejected('42501', fn () => DB::table($table)->delete());
        }
        $this->rejected('42501', fn () => DB::table(Authority::AUTH)->where('id', $a->id)->update(['status' => 'prepared']));
        $this->rejected('42501', fn () => DB::table(Authority::TARGETS)->update(['consent_uuid' => '00000000-0000-4000-8000-000000000001']));
        $this->rejected('42501', fn () => DB::table(Authority::EVENTS)->update(['kind' => 'rewritten']));
        $migration = require base_path('database/migrations/2026_12_11_230001_create_outreach_campaign_send_authorizations.php');
        try {
            $migration->down();
            $this->fail('Used audit deleted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('retained', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(Authority::AUTH));
        $w['send']->revoke($w['reviewer'], $a->uuid, 'Synthetic QA terminal revocation');
        $this->rejected('42501', fn () => DB::table(Authority::AUTH)->where('id', $a->id)->update(['status' => 'approved']));
    }

    public function test_database_and_application_role_enforce_money_independence_and_append_only_audit(): void
    {
        DB::statement("DO $$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='iron_app') THEN CREATE ROLE iron_app NOLOGIN NOSUPERUSER NOINHERIT; END IF; END $$");
        DB::statement('GRANT USAGE ON SCHEMA public TO iron_app');
        $migration = require base_path('database/migrations/2026_12_11_230001_create_outreach_campaign_send_authorizations.php');
        $migration->down();
        $migration->up();
        $w = $this->campaignWorld();
        $p = $this->campaignPrepare($w);
        $a = DB::table(Authority::AUTH)->sole();
        $this->rejected('23514', fn () => DB::table(Authority::AUTH)->where('id', $a->id)->update(['status' => 'approved', 'approved_by_admin_id' => $a->prepared_by_admin_id,
            'approved_by_identity_id' => $a->prepared_by_identity_id, 'approved_at' => now(), 'approval_evidence' => '{}']));
        $this->rejected('23514', fn () => DB::table(Authority::AUTH)->where('id', $a->id)->update(['reserved_units' => 1, 'reserved_micros' => 12501]));
        foreach ([Authority::AUTH, Authority::TARGETS, Authority::CLAIMS, Authority::EVENTS] as $table) {
            $this->assertTrue(DB::selectOne("SELECT has_table_privilege('iron_app',?,'SELECT') AS p", [$table])->p);
            $this->assertTrue(DB::selectOne("SELECT has_table_privilege('iron_app',?,'INSERT') AS p", [$table])->p);
            $this->assertFalse(DB::selectOne("SELECT has_table_privilege('iron_app',?,'DELETE') AS p", [$table])->p);
            $this->assertFalse(DB::selectOne("SELECT has_table_privilege('iron_app',?,'TRUNCATE') AS p", [$table])->p);
        }
        foreach (['scope_json', 'scope_hash', 'expires_at', 'budget_micros', 'max_units', 'prepared_by_identity_id'] as $column) {
            $this->assertFalse(DB::selectOne("SELECT has_column_privilege('iron_app',?,?,'UPDATE') AS p", [Authority::AUTH, $column])->p);
        }
        $this->rejected('42501', function () {
            DB::statement('SET LOCAL ROLE iron_app');
            DB::table(Authority::AUTH)->update(['scope_json' => '{}']);
        });
        $this->assertSame(0, DB::table(Authority::CLAIMS)->count());
        $this->assertSame('prepared', $p['status']);
    }
}
