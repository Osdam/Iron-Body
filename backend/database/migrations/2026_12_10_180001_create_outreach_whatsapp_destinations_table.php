<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Aditiva, vacía e inerte: no toca fichas, conversaciones, consentimientos ni versiones. */
    public function up(): void
    {
        Schema::create('outreach_whatsapp_destinations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->uuid('client_request_id')->unique();
            $table->unsignedBigInteger('member_id')->unique();
            $table->unsignedBigInteger('lead_id')->unique();
            $table->char('phone_ref', 64)->unique();
            $table->unsignedBigInteger('verified_by_admin_id');
            $table->unsignedBigInteger('verified_by_identity_id');
            $table->string('authorization_reference', 180);
            $table->string('evidence', 300);
            $table->timestamp('verified_at');
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_whatsapp_destinations') && DB::table('outreach_whatsapp_destinations')->exists()) {
            throw new RuntimeException('Conserva el registro auditado: revierte por bandera/código; no borres destinos registrados.');
        }
        Schema::dropIfExists('outreach_whatsapp_destinations');
    }
};
