<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_campaign_send_authorizations', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->uuid('request_uuid')->unique();
            $t->string('campaign_key', 80);
            $t->foreignId('offer_id')->constrained('outreach_approved_offers')->restrictOnDelete();
            $t->string('part', 12);
            $t->string('status', 12)->default('prepared');
            $t->json('scope_json');
            $t->char('scope_hash', 64);
            $t->unsignedBigInteger('prepared_by_admin_id');
            $t->unsignedBigInteger('prepared_by_identity_id');
            $t->unsignedBigInteger('approved_by_admin_id')->nullable();
            $t->unsignedBigInteger('approved_by_identity_id')->nullable();
            $t->json('preparation_evidence');
            $t->json('approval_evidence')->nullable();
            $t->timestamp('not_before');
            $t->timestamp('expires_at');
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revocation_reason', 100)->nullable();
            $t->unsignedInteger('max_units');
            $t->unsignedInteger('daily_cap');
            $t->unsignedBigInteger('budget_micros');
            $t->unsignedInteger('reserved_units')->default(0);
            $t->unsignedBigInteger('reserved_micros')->default(0);
            $t->timestamps();
        });
        Schema::create('outreach_campaign_send_targets', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('authorization_id')->constrained('outreach_campaign_send_authorizations')->restrictOnDelete();
            $t->unsignedBigInteger('member_id');
            $t->unsignedBigInteger('lead_id');
            $t->char('phone_ref', 64);
            $t->uuid('consent_uuid');
            $t->timestamp('created_at');
            $t->unique(['authorization_id', 'member_id']);
            $t->unique(['authorization_id', 'phone_ref']);
            $t->unique(['id', 'authorization_id'], 'ocst_id_auth_unique');
        });
        Schema::create('outreach_campaign_send_claims', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('authorization_id')->constrained('outreach_campaign_send_authorizations')->restrictOnDelete();
            $t->foreignId('target_id')->constrained('outreach_campaign_send_targets')->restrictOnDelete();
            $t->string('campaign_key', 80);
            $t->unsignedBigInteger('member_id');
            $t->char('phone_ref', 64);
            $t->uuid('job_uuid')->unique();
            $t->unsignedBigInteger('marketing_message_id')->unique();
            $t->char('payload_hash', 64);
            $t->string('state', 12)->default('reserved');
            $t->unsignedBigInteger('cost_micros');
            $t->string('provider_message_id', 255)->nullable()->unique();
            $t->timestamps();
            $t->unique(['campaign_key', 'member_id']);
            $t->unique(['campaign_key', 'phone_ref']);
            $t->foreign(['target_id', 'authorization_id'], 'ocsc_target_auth_fk')->references(['id', 'authorization_id'])->on('outreach_campaign_send_targets')->restrictOnDelete();
        });
        Schema::create('outreach_campaign_send_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('authorization_id')->nullable()->constrained('outreach_campaign_send_authorizations')->restrictOnDelete();
            $t->string('kind', 50);
            $t->unsignedBigInteger('actor_admin_id')->nullable();
            $t->json('details');
            $t->timestamp('created_at');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE outreach_campaign_send_authorizations ADD CONSTRAINT ocsa_bounds CHECK (campaign_key='total-access-clases-2-semanas-20261214' AND part IN ('canary','general') AND status IN ('prepared','approved','revoked') AND max_units BETWEEN 3 AND 56 AND daily_cap BETWEEN 1 AND max_units AND budget_micros BETWEEN max_units*12500 AND 700000 AND reserved_units BETWEEN 0 AND max_units AND reserved_micros=reserved_units*12500 AND reserved_micros<=budget_micros AND expires_at>not_before AND (part<>'canary' OR (max_units=3 AND daily_cap<=3 AND budget_micros<=40000)))");
            DB::statement("ALTER TABLE outreach_campaign_send_authorizations ADD CONSTRAINT ocsa_eyes CHECK (status<>'approved' OR (approved_by_admin_id IS NOT NULL AND approved_by_identity_id IS NOT NULL AND approved_by_admin_id<>prepared_by_admin_id AND approved_by_identity_id<>prepared_by_identity_id AND approved_at IS NOT NULL AND approval_evidence IS NOT NULL))");
            DB::statement("CREATE UNIQUE INDEX ocsa_one_active_part ON outreach_campaign_send_authorizations(campaign_key,part) WHERE status='approved'");
            DB::statement("ALTER TABLE outreach_campaign_send_claims ADD CONSTRAINT ocsc_bounds CHECK (campaign_key='total-access-clases-2-semanas-20261214' AND cost_micros=12500 AND state IN ('reserved','in_flight','accepted','unknown','rejected') AND ((state='accepted')=(provider_message_id IS NOT NULL)))");
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION outreach_campaign_send_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_TABLE_NAME IN ('outreach_campaign_send_targets','outreach_campaign_send_events') OR TG_OP='DELETE' THEN RAISE EXCEPTION 'campaign audit is immutable' USING ERRCODE='42501'; END IF;
 IF TG_TABLE_NAME='outreach_campaign_send_authorizations' THEN
  IF ROW(NEW.uuid,NEW.request_uuid,NEW.campaign_key,NEW.offer_id,NEW.part,NEW.scope_json::text,NEW.scope_hash,NEW.prepared_by_admin_id,NEW.prepared_by_identity_id,NEW.preparation_evidence::text,NEW.not_before,NEW.expires_at,NEW.max_units,NEW.daily_cap,NEW.budget_micros,NEW.created_at) IS DISTINCT FROM ROW(OLD.uuid,OLD.request_uuid,OLD.campaign_key,OLD.offer_id,OLD.part,OLD.scope_json::text,OLD.scope_hash,OLD.prepared_by_admin_id,OLD.prepared_by_identity_id,OLD.preparation_evidence::text,OLD.not_before,OLD.expires_at,OLD.max_units,OLD.daily_cap,OLD.budget_micros,OLD.created_at)
  OR (OLD.status='revoked' AND NEW.status<>'revoked') OR (OLD.status='approved' AND NEW.status NOT IN ('approved','revoked')) OR NEW.reserved_units<OLD.reserved_units OR NEW.reserved_micros<OLD.reserved_micros
  OR (OLD.approved_at IS NOT NULL AND ROW(NEW.approved_by_admin_id,NEW.approved_by_identity_id,NEW.approval_evidence::text,NEW.approved_at) IS DISTINCT FROM ROW(OLD.approved_by_admin_id,OLD.approved_by_identity_id,OLD.approval_evidence::text,OLD.approved_at))
  THEN RAISE EXCEPTION 'campaign scope is immutable' USING ERRCODE='42501'; END IF;
 ELSE
  IF ROW(NEW.authorization_id,NEW.target_id,NEW.campaign_key,NEW.member_id,NEW.phone_ref,NEW.job_uuid,NEW.marketing_message_id,NEW.payload_hash,NEW.cost_micros,NEW.created_at) IS DISTINCT FROM ROW(OLD.authorization_id,OLD.target_id,OLD.campaign_key,OLD.member_id,OLD.phone_ref,OLD.job_uuid,OLD.marketing_message_id,OLD.payload_hash,OLD.cost_micros,OLD.created_at)
  OR (OLD.state IN ('accepted','unknown','rejected') AND ROW(NEW.state,NEW.provider_message_id) IS DISTINCT FROM ROW(OLD.state,OLD.provider_message_id))
  THEN RAISE EXCEPTION 'campaign claim is immutable' USING ERRCODE='42501'; END IF;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER ocsa_immutable BEFORE UPDATE OR DELETE ON outreach_campaign_send_authorizations FOR EACH ROW EXECUTE FUNCTION outreach_campaign_send_immutable();
CREATE TRIGGER ocst_immutable BEFORE UPDATE OR DELETE ON outreach_campaign_send_targets FOR EACH ROW EXECUTE FUNCTION outreach_campaign_send_immutable();
CREATE TRIGGER ocsc_immutable BEFORE UPDATE OR DELETE ON outreach_campaign_send_claims FOR EACH ROW EXECUTE FUNCTION outreach_campaign_send_immutable();
CREATE TRIGGER ocse_immutable BEFORE UPDATE OR DELETE ON outreach_campaign_send_events FOR EACH ROW EXECUTE FUNCTION outreach_campaign_send_immutable();
SQL);
            if (DB::selectOne("SELECT 1 AS n FROM pg_roles WHERE rolname='iron_app'")) {
                DB::unprepared('REVOKE ALL ON outreach_campaign_send_authorizations,outreach_campaign_send_targets,outreach_campaign_send_claims,outreach_campaign_send_events FROM PUBLIC,iron_app; GRANT SELECT,INSERT ON outreach_campaign_send_authorizations,outreach_campaign_send_targets,outreach_campaign_send_claims,outreach_campaign_send_events TO iron_app; GRANT UPDATE(status,approved_by_admin_id,approved_by_identity_id,approval_evidence,approved_at,revoked_at,revocation_reason,reserved_units,reserved_micros,updated_at) ON outreach_campaign_send_authorizations TO iron_app; GRANT UPDATE(state,provider_message_id,updated_at) ON outreach_campaign_send_claims TO iron_app; GRANT USAGE ON SEQUENCE outreach_campaign_send_authorizations_id_seq,outreach_campaign_send_targets_id_seq,outreach_campaign_send_claims_id_seq,outreach_campaign_send_events_id_seq TO iron_app;');
            }
        }
    }

    public function down(): void
    {
        $tables = ['outreach_campaign_send_events', 'outreach_campaign_send_claims', 'outreach_campaign_send_targets', 'outreach_campaign_send_authorizations'];
        foreach ($tables as $t) {
            if (Schema::hasTable($t) && DB::table($t)->exists()) {
                throw new RuntimeException('Campaign send audit must be retained.');
            }
        }
        foreach ($tables as $t) {
            Schema::dropIfExists($t);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS outreach_campaign_send_immutable()');
        }
    }
};
