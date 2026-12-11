<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_canary_authorizations', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('exercise_key', 80)->unique();
            $t->uuid('request_uuid')->unique();
            $t->char('scope_hash', 64);
            $t->json('scope_json');
            $t->string('status', 12)->default('prepared');
            $t->unsignedBigInteger('prepared_by_admin_id');
            $t->unsignedBigInteger('prepared_by_identity_id');
            $t->unsignedBigInteger('approved_by_admin_id')->nullable();
            $t->unsignedBigInteger('approved_by_identity_id')->nullable();
            $t->json('preparation_evidence');
            $t->json('approval_evidence')->nullable();
            $t->timestamp('not_before');
            $t->timestamp('expires_at');
            $t->timestamp('prepared_at');
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revocation_reason', 100)->nullable();
            $t->unsignedInteger('reserved_units')->default(0);
            $t->unsignedBigInteger('reserved_micros')->default(0);
            $t->unsignedInteger('epoch')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('updated_at');
        });
        Schema::create('outreach_canary_targets', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('authorization_id')->constrained('outreach_canary_authorizations')->restrictOnDelete();
            $t->unsignedBigInteger('member_id');
            $t->string('subject_key', 24);
            $t->unsignedBigInteger('lead_id');
            $t->unsignedBigInteger('destination_id');
            $t->uuid('destination_uuid');
            $t->char('phone_ref', 64);
            $t->uuid('consent_uuid');
            $t->unsignedBigInteger('canary_id');
            $t->timestamp('created_at');
            $t->unique(['authorization_id', 'member_id']);
            $t->unique(['authorization_id', 'phone_ref']);
            $t->unique(['authorization_id', 'lead_id']);
            $t->unique(['authorization_id', 'canary_id']);
            $t->unique(['authorization_id', 'subject_key']);
            $t->unique(['id', 'authorization_id'], 'oct_id_authorization_unique');
        });
        Schema::create('outreach_canary_claims', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('authorization_id')->constrained('outreach_canary_authorizations')->restrictOnDelete();
            $t->foreignId('target_id')->unique()->constrained('outreach_canary_targets')->restrictOnDelete();
            $t->uuid('job_uuid')->unique();
            $t->unsignedBigInteger('marketing_message_id')->unique();
            $t->char('payload_hash', 64);
            $t->string('state', 12)->default('reserved');
            $t->unsignedBigInteger('cost_micros');
            $t->string('provider_message_id', 255)->nullable()->unique();
            $t->timestamp('created_at');
            $t->timestamp('updated_at');
            $t->foreign(['target_id', 'authorization_id'], 'occ_target_authorization_fk')->references(['id', 'authorization_id'])->on('outreach_canary_targets')->restrictOnDelete();
        });
        Schema::create('outreach_canary_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('authorization_id')->nullable()->constrained('outreach_canary_authorizations')->restrictOnDelete();
            $t->string('kind', 40);
            $t->unsignedBigInteger('actor_admin_id')->nullable();
            $t->json('details');
            $t->timestamp('created_at');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE outreach_canary_authorizations ADD CONSTRAINT oca_bounds CHECK (reserved_units BETWEEN 0 AND 3 AND reserved_micros=reserved_units*12500 AND reserved_micros<=40000 AND expires_at>not_before AND status IN ('prepared','approved','revoked'))");
            DB::statement("ALTER TABLE outreach_canary_authorizations ADD CONSTRAINT oca_four_eyes CHECK (status<>'approved' OR (approved_by_admin_id IS NOT NULL AND approved_by_identity_id IS NOT NULL AND approved_by_admin_id<>prepared_by_admin_id AND approved_by_identity_id<>prepared_by_identity_id AND approved_at IS NOT NULL AND approval_evidence IS NOT NULL))");
            DB::statement('ALTER TABLE outreach_canary_targets ADD CONSTRAINT oct_member_scope CHECK (member_id IN (913,5846,6431))');
            DB::statement("ALTER TABLE outreach_canary_targets ADD CONSTRAINT oct_subject_scope CHECK (subject_key='m:'||member_id::text)");
            DB::statement("ALTER TABLE outreach_canary_claims ADD CONSTRAINT occ_bounds CHECK (cost_micros=12500 AND state IN ('reserved','in_flight','accepted','unknown','rejected'))");
            DB::statement("ALTER TABLE outreach_canary_claims ADD CONSTRAINT occ_receipt CHECK ((state='accepted')=(provider_message_id IS NOT NULL))");
            DB::unprepared("CREATE OR REPLACE FUNCTION outreach_canary_immutable() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'outreach canary audit/scope is immutable' USING ERRCODE='42501'; END \$\$");
            DB::unprepared('CREATE TRIGGER oct_immutable BEFORE UPDATE OR DELETE ON outreach_canary_targets FOR EACH ROW EXECUTE FUNCTION outreach_canary_immutable()');
            DB::unprepared('CREATE TRIGGER oce_append_only BEFORE UPDATE OR DELETE ON outreach_canary_events FOR EACH ROW EXECUTE FUNCTION outreach_canary_immutable()');
            if (DB::selectOne("SELECT 1 AS n FROM pg_roles WHERE rolname='iron_app'")) {
                DB::unprepared('REVOKE ALL ON outreach_canary_authorizations,outreach_canary_targets,outreach_canary_claims,outreach_canary_events FROM PUBLIC,iron_app; GRANT SELECT,INSERT ON outreach_canary_authorizations,outreach_canary_targets,outreach_canary_claims,outreach_canary_events TO iron_app; GRANT UPDATE(status,approved_by_admin_id,approved_by_identity_id,approval_evidence,approved_at,revoked_at,revocation_reason,reserved_units,reserved_micros,epoch,updated_at) ON outreach_canary_authorizations TO iron_app; GRANT UPDATE(state,provider_message_id,updated_at) ON outreach_canary_claims TO iron_app; GRANT USAGE ON SEQUENCE outreach_canary_authorizations_id_seq,outreach_canary_targets_id_seq,outreach_canary_claims_id_seq,outreach_canary_events_id_seq TO iron_app;');
            }
        }
    }

    public function down(): void
    {
        foreach (['outreach_canary_events', 'outreach_canary_claims', 'outreach_canary_targets', 'outreach_canary_authorizations'] as $t) {
            if (Schema::hasTable($t) && DB::table($t)->exists()) {
                throw new RuntimeException('No se borra la auditoría del canario poblado.');
            }
        }
        foreach (['outreach_canary_events', 'outreach_canary_claims', 'outreach_canary_targets', 'outreach_canary_authorizations'] as $t) {
            Schema::dropIfExists($t);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS outreach_canary_immutable()');
        }
    }
};
