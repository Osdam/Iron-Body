<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_approved_offers', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->uuid('request_uuid')->unique();
            $t->string('source_key', 80);
            $t->unsignedInteger('source_version');
            $t->char('proposal_hash', 64);
            $t->unique(['source_key', 'source_version']);
            $t->string('offer_type', 80);
            $t->json('terms_json');
            $t->char('terms_hash', 64);
            $t->json('content_json');
            $t->char('content_hash', 64)->index();
            $t->timestamp('not_before');
            $t->timestamp('expires_at');
            $t->string('status', 12)->default('prepared');
            $t->unsignedBigInteger('prepared_by_admin_id');
            $t->unsignedBigInteger('prepared_by_identity_id');
            $t->unsignedBigInteger('approved_by_admin_id')->nullable();
            $t->unsignedBigInteger('approved_by_identity_id')->nullable();
            $t->json('preparation_evidence');
            $t->json('approval_evidence')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revocation_reason', 300)->nullable();
            $t->uuid('template_uuid')->nullable()->unique();
            $t->char('template_hash', 64)->nullable();
            $t->uuid('strategy_uuid')->nullable()->unique();
            $t->uuid('strategy_version_uuid')->nullable()->unique();
            $t->char('strategy_content_hash', 64)->nullable();
            $t->timestamps();
        });
        Schema::create('outreach_approved_offer_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('offer_id')->constrained('outreach_approved_offers')->restrictOnDelete();
            $t->string('kind', 40);
            $t->unsignedBigInteger('actor_admin_id')->nullable();
            $t->json('details');
            $t->timestamp('created_at');
        });
        DB::statement("CREATE UNIQUE INDEX oao_one_approved_source ON outreach_approved_offers(source_key) WHERE status='approved'");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE outreach_approved_offers ADD CONSTRAINT oao_scope CHECK (offer_type='TOTAL_ACCESS_2_WEEK_FREE_CLASSES' AND status IN ('prepared','approved','revoked') AND expires_at>not_before)");
            DB::statement("ALTER TABLE outreach_approved_offers ADD CONSTRAINT oao_four_eyes CHECK (status<>'approved' OR (approved_by_admin_id IS NOT NULL AND approved_by_identity_id IS NOT NULL AND approved_by_admin_id<>prepared_by_admin_id AND approved_by_identity_id<>prepared_by_identity_id AND approval_evidence IS NOT NULL AND approved_at IS NOT NULL))");
            DB::statement('ALTER TABLE outreach_approved_offers ADD CONSTRAINT oao_template_pair CHECK ((template_uuid IS NULL)=(template_hash IS NULL))');
            DB::statement('ALTER TABLE outreach_approved_offers ADD CONSTRAINT oao_strategy_pair CHECK ((strategy_uuid IS NULL)=(strategy_version_uuid IS NULL) AND (strategy_uuid IS NULL)=(strategy_content_hash IS NULL))');
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION outreach_approved_offer_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_TABLE_NAME='outreach_approved_offer_events' OR TG_OP='DELETE' THEN RAISE EXCEPTION 'approved offer audit is immutable' USING ERRCODE='42501'; END IF;
 IF ROW(NEW.uuid,NEW.request_uuid,NEW.source_key,NEW.source_version,NEW.proposal_hash,NEW.offer_type,NEW.terms_json::text,NEW.terms_hash,NEW.content_json::text,NEW.content_hash,NEW.not_before,NEW.expires_at,NEW.prepared_by_admin_id,NEW.prepared_by_identity_id,NEW.preparation_evidence::text,NEW.created_at) IS DISTINCT FROM ROW(OLD.uuid,OLD.request_uuid,OLD.source_key,OLD.source_version,OLD.proposal_hash,OLD.offer_type,OLD.terms_json::text,OLD.terms_hash,OLD.content_json::text,OLD.content_hash,OLD.not_before,OLD.expires_at,OLD.prepared_by_admin_id,OLD.prepared_by_identity_id,OLD.preparation_evidence::text,OLD.created_at)
 OR (OLD.status='revoked' AND NEW.status<>'revoked')
 OR (OLD.status='approved' AND NEW.status NOT IN ('approved','revoked'))
 OR (OLD.approved_at IS NOT NULL AND ROW(NEW.approved_by_admin_id,NEW.approved_by_identity_id,NEW.approval_evidence::text,NEW.approved_at) IS DISTINCT FROM ROW(OLD.approved_by_admin_id,OLD.approved_by_identity_id,OLD.approval_evidence::text,OLD.approved_at))
 OR (OLD.template_uuid IS NOT NULL AND ROW(NEW.template_uuid,NEW.template_hash) IS DISTINCT FROM ROW(OLD.template_uuid,OLD.template_hash))
 OR (OLD.strategy_uuid IS NOT NULL AND ROW(NEW.strategy_uuid,NEW.strategy_version_uuid,NEW.strategy_content_hash) IS DISTINCT FROM ROW(OLD.strategy_uuid,OLD.strategy_version_uuid,OLD.strategy_content_hash))
 THEN RAISE EXCEPTION 'approved offer scope is immutable' USING ERRCODE='42501'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER oao_immutable BEFORE UPDATE OR DELETE ON outreach_approved_offers FOR EACH ROW EXECUTE FUNCTION outreach_approved_offer_immutable();
CREATE TRIGGER oaoe_immutable BEFORE UPDATE OR DELETE ON outreach_approved_offer_events FOR EACH ROW EXECUTE FUNCTION outreach_approved_offer_immutable();
SQL);
            if (DB::selectOne("SELECT 1 AS n FROM pg_roles WHERE rolname='iron_app'")) {
                DB::unprepared('REVOKE ALL ON outreach_approved_offers,outreach_approved_offer_events FROM PUBLIC,iron_app; GRANT SELECT,INSERT ON outreach_approved_offers,outreach_approved_offer_events TO iron_app; GRANT UPDATE(status,approved_by_admin_id,approved_by_identity_id,approval_evidence,approved_at,revoked_at,revocation_reason,template_uuid,template_hash,strategy_uuid,strategy_version_uuid,strategy_content_hash,updated_at) ON outreach_approved_offers TO iron_app; GRANT USAGE ON SEQUENCE outreach_approved_offers_id_seq,outreach_approved_offer_events_id_seq TO iron_app;');
            }
        }
    }

    public function down(): void
    {
        foreach (['outreach_approved_offer_events', 'outreach_approved_offers'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Approved offer audit must be retained.');
            }
        }
        Schema::dropIfExists('outreach_approved_offer_events');
        Schema::dropIfExists('outreach_approved_offers');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS outreach_approved_offer_immutable()');
        }
    }
};
