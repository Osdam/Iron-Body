<?php

namespace Tests\Feature\Outreach\Offers;

use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization as Authority;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\Outreach\Offers\Support\ApprovedOfferWorld;
use Tests\Feature\UltronStudio\MetaTemplates\MetaTemplateFixtures;
use Tests\TestCase;

class ApprovedOfferPostgresSchemaTest extends TestCase
{
    use ApprovedOfferWorld, FactsWorld, MetaTemplateFixtures, RefreshDatabase;

    private array $people;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real QA PostgreSQL constraints.');
        }
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('55432', (string) config('database.connections.pgsql.port'));
        $this->assertMatchesRegularExpression('/^subs_bea_qa_r02_[a-z0-9_]+$/D', config('database.connections.pgsql.database'));
        Carbon::setTestNow(Carbon::parse('2026-12-11T20:00:00Z'));
        Http::preventStrayRequests();
        $this->strategyFlags();
        $this->grantStrategyPermissions();
        $this->people = $this->bootstrapPair();
        $this->plan(['id' => 15, 'active' => false, 'sellable' => false]);
        $this->plan(['id' => 22, 'active' => false, 'sellable' => false]);
        config(['outreach_offers.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rejects(string $state, callable $mutation): void
    {
        try {
            DB::transaction($mutation);
            $this->fail('Expected database rejection');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->errorInfo[0] ?? null, $e->getMessage());
        }
    }

    public function test_scope_and_audit_are_immutable_and_bindings_are_one_time(): void
    {
        $offer = $this->approved();
        foreach (['terms_json' => '{}', 'terms_hash' => str_repeat('a', 64), 'content_json' => '{}', 'source_version' => 99, 'prepared_by_identity_id' => 999999] as $field => $value) {
            $this->rejects('42501', fn () => DB::table(Authority::TABLE)->where('id', $offer['id'])->update([$field => $value]));
        }
        $this->rejects('42501', fn () => DB::table(Authority::TABLE)->delete());
        $this->rejects('42501', fn () => DB::table(Authority::TABLE)->where('id', $offer['id'])->update(['status' => 'prepared']));
        $this->rejects('42501', fn () => DB::table(Authority::EVENTS)->update(['kind' => 'silently_modified']));
        $this->rejects('42501', fn () => DB::table(Authority::EVENTS)->delete());
        DB::table(Authority::TABLE)->where('id', $offer['id'])->update(['template_uuid' => (string) Str::uuid(), 'template_hash' => str_repeat('b', 64)]);
        $this->rejects('42501', fn () => DB::table(Authority::TABLE)->where('id', $offer['id'])->update(['template_uuid' => (string) Str::uuid()]));
        $this->rejects('42501', fn () => DB::table(Authority::TABLE)->where('id', $offer['id'])->update(['template_uuid' => null, 'template_hash' => null]));
        app(Authority::class)->revoke($this->people[1], $offer['uuid'], 'Revocación auténtica del escenario QA');
        $this->rejects('42501', fn () => DB::table(Authority::TABLE)->where('id', $offer['id'])->update(['status' => 'approved']));
        Http::assertNothingSent();
    }

    public function test_database_enforces_independence_and_one_active_source_revision(): void
    {
        $offer = $this->prepared();
        $creator = (array) DB::table(Authority::TABLE)->where('id', $offer['id'])->first();
        $this->rejects('23514', fn () => DB::table(Authority::TABLE)->where('id', $offer['id'])->update(['status' => 'approved', 'approved_by_admin_id' => $creator['prepared_by_admin_id'], 'approved_by_identity_id' => $creator['prepared_by_identity_id'], 'approved_at' => now(), 'approval_evidence' => '{}']));
        $approved = app(Authority::class)->approve($this->people[1], $offer['uuid'], $this->evidence());
        $copy = (array) DB::table(Authority::TABLE)->where('id', $offer['id'])->first();
        unset($copy['id']);
        $copy['uuid'] = (string) Str::uuid();
        $copy['request_uuid'] = (string) Str::uuid();
        $copy['source_version'] = 2;
        $this->rejects('23505', fn () => DB::table(Authority::TABLE)->insert($copy));
        $this->assertSame('approved', $approved['status']);
    }

    public function test_app_has_only_necessary_privileges_and_rollback_preserves_used_audit(): void
    {
        DB::statement("DO $$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='iron_app') THEN CREATE ROLE iron_app NOLOGIN NOSUPERUSER NOINHERIT; END IF; END $$");
        DB::statement('GRANT USAGE ON SCHEMA public TO iron_app');
        $migration = require base_path('database/migrations/2026_12_11_220001_create_outreach_approved_offers.php');
        $sendMigration = require base_path('database/migrations/2026_12_11_230001_create_outreach_campaign_send_authorizations.php');
        $sendMigration->down();
        $migration->down();
        $migration->up();
        $this->approved();
        foreach ([Authority::TABLE, Authority::EVENTS] as $table) {
            $this->assertTrue(DB::selectOne("SELECT has_table_privilege('iron_app', ?, 'SELECT') AS p", [$table])->p);
            $this->assertTrue(DB::selectOne("SELECT has_table_privilege('iron_app', ?, 'INSERT') AS p", [$table])->p);
            $this->assertFalse(DB::selectOne("SELECT has_table_privilege('iron_app', ?, 'DELETE') AS p", [$table])->p);
            $this->assertFalse(DB::selectOne("SELECT has_table_privilege('iron_app', ?, 'TRUNCATE') AS p", [$table])->p);
        }
        foreach (['terms_json', 'content_json', 'terms_hash', 'not_before', 'expires_at', 'source_version'] as $column) {
            $this->assertFalse(DB::selectOne("SELECT has_column_privilege('iron_app', ?, ?, 'UPDATE') AS p", [Authority::TABLE, $column])->p);
        }
        $this->rejects('42501', function () {
            DB::statement('SET LOCAL ROLE iron_app');
            DB::table(Authority::TABLE)->update(['content_json' => '{}']);
        });
        try {
            $migration->down();
            $this->fail('Used audit was deleted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('retained', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(Authority::TABLE));
        Http::assertNothingSent();
    }
}
