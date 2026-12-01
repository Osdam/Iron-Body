<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Historial del Centro de Operaciones (01-12-2026): solo inserciones. Cada cambio de modo, de ajustes, de plazas, del
 * freno y cada admisión o rechazo automático deja una fila. Sin teléfonos ni textos de mensajes: solo identificadores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ultron_operation_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('event', 64)->index();
            $table->string('mode', 16)->nullable();
            $table->unsignedBigInteger('slot_id')->nullable()->index();
            $table->unsignedBigInteger('conversation_id')->nullable()->index();
            $table->string('actor_type', 16);
            $table->unsignedBigInteger('actor_admin_id')->nullable();
            $table->string('actor_name', 120)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ultron_operation_events');
    }
};
