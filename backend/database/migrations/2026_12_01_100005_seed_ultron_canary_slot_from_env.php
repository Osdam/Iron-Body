<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Transición al Centro de Operaciones (01-12-2026): la conversación canaria del entorno
 * (`MARKETING_ULTRON_CANARY_CONVERSATION_ID`) pasa a ser la plaza 1, fijada, con origen `migrated`. Desde aquí el
 * alcance sale SOLO de la base: `UltronScope` no lee esa variable.
 *
 * Una variable vacía NO se convierte en modo General: el alcance queda en Canarios con 0 plazas, es decir, nadie.
 * No amplía el alcance real: con la #991 en el entorno, producción sigue atendiendo solo a la #991.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'canary']);

        $canaria = config('marketing.ultron.canary_conversation_id');
        if ($canaria === null || (int) $canaria <= 0) {
            return;
        }

        $conversacion = DB::table('marketing_conversations')->where('id', (int) $canaria)->first(['id', 'lead_id']);
        if ($conversacion === null) {
            return;
        }

        $ahora = now();
        DB::table('ultron_canary_slots')->insert([
            'uuid' => (string) Str::uuid(),
            'slot_no' => 1,
            'conversation_id' => $conversacion->id,
            'lead_id' => $conversacion->lead_id,
            'origin' => 'migrated',
            'pinned' => true,
            'assigned_by_type' => 'system',
            'assigned_at' => $ahora,
            'reason' => 'Migrada desde MARKETING_ULTRON_CANARY_CONVERSATION_ID al crear el Centro de Operaciones',
            'version' => 0,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        DB::table('ultron_operation_events')->insert([
            'uuid' => (string) Str::uuid(),
            'event' => 'slot.migrated',
            'mode' => 'canary',
            'conversation_id' => $conversacion->id,
            'actor_type' => 'system',
            'reason' => 'Plaza 1 creada desde la variable de la conversación canaria',
            'created_at' => $ahora,
        ]);
    }

    public function down(): void
    {
        DB::table('ultron_canary_slots')->where('origin', 'migrated')->delete();
    }
};
