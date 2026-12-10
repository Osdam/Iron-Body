<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_whatsapp_destinations', function (Blueprint $table): void {
            $table->string('preparation_mode', 32)->nullable();
            $table->uuid('consent_uuid')->nullable();
            $table->char('preparation_request_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('outreach_whatsapp_destinations')->whereNotNull('preparation_mode')->exists()) {
            throw new RuntimeException('Conserva la prueba histórica de C9 y preparación; revierte por código/bandera.');
        }
        Schema::table('outreach_whatsapp_destinations', function (Blueprint $table): void {
            $table->dropColumn(['preparation_mode', 'consent_uuid', 'preparation_request_hash']);
        });
    }
};
