<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Plazas canarias de ULTRON (01-12-2026). Una plaza pertenece temporalmente a una CONVERSACIÓN, no a un teléfono.
 * Las filas no se borran: liberar solo cierra la fila (`released_at`), y la conversación, su memoria, sus mensajes y
 * el sello de versión de cada turno quedan intactos.
 *
 * La tabla nace completa, con sus claves foráneas: en SQLite, añadir después una FK reconstruye la tabla y pierde el
 * WHERE de los índices parciales. Los dos índices únicos parciales son la última red contra la sobreasignación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ultron_canary_slots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedSmallInteger('slot_no');
            $table->foreignId('conversation_id')->constrained('marketing_conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->string('origin', 16);
            $table->boolean('pinned')->default(false);
            $table->string('assigned_by_type', 16);
            $table->foreignId('assigned_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('assigned_by_name', 120)->nullable();
            $table->timestamp('assigned_at');
            $table->string('reason', 500)->nullable();
            $table->json('admission')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspend_reason', 160)->nullable();
            $table->timestamp('released_at')->nullable()->index();
            $table->string('released_by_type', 16)->nullable();
            $table->foreignId('released_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('released_by_name', 120)->nullable();
            $table->string('release_reason', 64)->nullable();
            $table->string('release_note', 500)->nullable();
            $table->timestamp('long_occupancy_warned_at')->nullable();
            $table->uuid('client_request_id')->nullable()->unique();
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX ucs_conversation_active ON ultron_canary_slots (conversation_id) WHERE released_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX ucs_slot_no_active ON ultron_canary_slots (slot_no) WHERE released_at IS NULL');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ultron_canary_slots ADD CONSTRAINT ucs_slot_no_range CHECK (slot_no BETWEEN 1 AND 15)');
            DB::statement("ALTER TABLE ultron_canary_slots ADD CONSTRAINT ucs_origin_valid CHECK (origin IN ('manual', 'auto', 'migrated'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ultron_canary_slots');
    }
};
