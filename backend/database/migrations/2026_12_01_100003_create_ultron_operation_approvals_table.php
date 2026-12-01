<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Aprobaciones a cuatro ojos del Centro de Operaciones (01-12-2026): soltar el freno de ULTRON y activar el modo
 * General. Una persona pide, OTRA decide; nunca la misma (servicio y, en PostgreSQL, CHECK).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ultron_operation_approvals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 32);
            $table->string('status', 16)->default('pending');
            $table->foreignId('requested_by_admin_id')->constrained('admins');
            $table->string('requested_by_name', 120)->nullable();
            $table->timestamp('requested_at');
            $table->string('reason', 1000);
            $table->json('evidence')->nullable();
            $table->char('evidence_hash', 64)->nullable();
            $table->foreignId('decided_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('decided_by_name', 120)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->timestamp('expires_at');
            $table->uuid('client_request_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['kind', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE ultron_operation_approvals ADD CONSTRAINT uoa_kind_valid CHECK (kind IN ('brake_release', 'mode_general'))");
            DB::statement("ALTER TABLE ultron_operation_approvals ADD CONSTRAINT uoa_status_valid CHECK (status IN ('pending', 'approved', 'rejected', 'expired', 'cancelled'))");
            DB::statement('ALTER TABLE ultron_operation_approvals ADD CONSTRAINT uoa_four_eyes CHECK (decided_by_admin_id IS NULL OR decided_by_admin_id <> requested_by_admin_id)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ultron_operation_approvals');
    }
};
