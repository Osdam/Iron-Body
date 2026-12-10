<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_whatsapp_provider_identities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('destination_id');
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('lead_id');
            $table->string('business_phone_number_id', 64);
            $table->string('waba_id', 64);
            $table->string('provider_kind', 16);
            $table->char('provider_ref', 64);
            $table->text('provider_id_encrypted');
            $table->char('phone_ref', 64);
            $table->string('source_kind', 24);
            $table->unsignedBigInteger('source_id');
            $table->timestamp('created_at');
            $table->unique(['business_phone_number_id', 'provider_ref'], 'owpi_scope_provider_unique');
            $table->index(['destination_id', 'lead_id'], 'owpi_destination_lead_idx');
            $table->foreign('destination_id', 'owpi_destination_fk')->references('id')->on('outreach_whatsapp_destinations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_whatsapp_provider_identities') && DB::table('outreach_whatsapp_provider_identities')->exists()) {
            throw new RuntimeException('Conserva las identidades observadas y su auditoría; revierte por bandera/código.');
        }
        Schema::dropIfExists('outreach_whatsapp_provider_identities');
    }
};
