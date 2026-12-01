<?php

namespace Tests\Concerns;

use App\Models\MarketingConversation;
use App\Models\UltronCanarySlot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Estado operativo de ULTRON en las pruebas (Centro de Operaciones, 01-12-2026).
 *
 * Antes, una canaria vacía significaba «sin restricción» y más de cien pruebas ejercían ULTRON sin declarar alcance.
 * Ahora el alcance sale SOLO de la base, así que cada prueba arranca con un estado EXPLÍCITO: modo General activo, con
 * presupuesto holgado y sin ventana de cortesía ni de antigüedad, que es el equivalente declarado del comportamiento
 * que esas pruebas asumían. Es estado, no un doble: el código de producción recorre el mismo camino.
 *
 * Las pruebas del canario lo cambian con {@see ultronSoloCanaria()} o {@see ultronSinAlcance()}.
 */
trait InteractsWithUltronOperations
{
    /** Estado por defecto de la batería: General activo, sin límites que interfieran. */
    protected function prepararOperacionesUltronPorDefecto(): void
    {
        try {
            if (! Schema::hasTable('marketing_agent_settings') || ! Schema::hasColumn('marketing_agent_settings', 'scope')) {
                return;
            }
            $valores = [
                'scope' => 'general',
                'general_activated_at' => '2000-01-01 00:00:00',
                'general_budget_turns_per_hour' => 1000000,
                'general_budget_turns_per_day' => 1000000,
                'general_recency_minutes' => 32767, // el máximo de smallint (PostgreSQL rechaza 65535 y abortaba la transacción de la prueba)
                'human_cooldown_minutes' => 0,
                'updated_at' => now(),
            ];
            if (DB::table('marketing_agent_settings')->where('id', 1)->exists()) {
                DB::table('marketing_agent_settings')->where('id', 1)->update($valores);
            } else {
                DB::table('marketing_agent_settings')->insert($valores + ['id' => 1, 'paused' => false, 'version' => 0, 'created_at' => now()]);
            }
        } catch (Throwable) {
            // Sin base de datos (pruebas unitarias puras): no hay estado que preparar.
        }
    }

    /**
     * Modo Canarios con UNA conversación con plaza (el antiguo `canary_conversation_id = X`). Si la conversación no
     * existe, el alcance queda en Canarios sin plazas: nadie (igual que una canaria que no coincide con ninguna).
     */
    protected function ultronSoloCanaria(MarketingConversation|int $conversation, bool $pinned = true): ?UltronCanarySlot
    {
        $id = $conversation instanceof MarketingConversation ? (int) $conversation->id : (int) $conversation;
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'canary', 'general_activated_at' => null]);
        DB::table('ultron_canary_slots')->whereNull('released_at')->update(['released_at' => now(), 'released_by_type' => 'system', 'release_reason' => 'test_reset']);

        $fila = DB::table('marketing_conversations')->where('id', $id)->first(['id', 'lead_id']);
        if ($fila === null) {
            return null;
        }

        return UltronCanarySlot::query()->create([
            'uuid' => (string) Str::uuid(),
            'slot_no' => 1,
            'conversation_id' => $fila->id,
            'lead_id' => $fila->lead_id,
            'origin' => UltronCanarySlot::ORIGIN_MANUAL,
            'pinned' => $pinned,
            'assigned_by_type' => 'system',
            'assigned_at' => now(),
            'reason' => 'prueba',
        ]);
    }

    /** Modo Canarios sin ninguna plaza: ULTRON no atiende a nadie. */
    protected function ultronSinAlcance(): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'canary', 'general_activated_at' => null]);
        DB::table('ultron_canary_slots')->whereNull('released_at')->update(['released_at' => now(), 'released_by_type' => 'system', 'release_reason' => 'test_reset']);
    }
}
