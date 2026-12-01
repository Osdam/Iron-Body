<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Centro de Operaciones de ULTRON STUDIO (01-12-2026): la fila única de la pausa de Mercadeo pasa a ser también la
 * única fuente de verdad del modo operativo. «Desactivado» sigue siendo `paused`; el alcance (`scope`) decide entre
 * Canarios (solo conversaciones con plaza) y General. Solo añade columnas: la pausa, su versión y su auditoría no
 * cambian.
 *
 * Los presupuestos y los umbrales del modo General nacen vacíos (NULL): mientras estén vacíos, el modo General no se
 * puede activar ni admitir turnos. No se inventan cifras.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_agent_settings', function (Blueprint $table) {
            $table->string('scope', 16)->default('canary')->after('version');
            $table->unsignedSmallInteger('canary_capacity')->default(1)->after('scope');
            $table->boolean('canary_auto_assign')->default(false)->after('canary_capacity');
            $table->unsignedSmallInteger('canary_auto_max_per_hour')->default(5)->after('canary_auto_assign');
            $table->unsignedSmallInteger('canary_auto_recent_hours')->default(72)->after('canary_auto_max_per_hour');
            $table->unsignedInteger('canary_idle_minutes')->default(1440)->after('canary_auto_recent_hours');
            $table->unsignedInteger('canary_long_occupancy_minutes')->default(4320)->after('canary_idle_minutes');
            $table->unsignedInteger('human_cooldown_minutes')->default(1440)->after('canary_long_occupancy_minutes');
            $table->timestamp('general_activated_at')->nullable()->after('human_cooldown_minutes');
            $table->foreignId('general_activated_by')->nullable()->after('general_activated_at')->constrained('admins')->nullOnDelete();
            $table->foreignId('general_approved_by')->nullable()->after('general_activated_by')->constrained('admins')->nullOnDelete();
            $table->unsignedInteger('general_budget_turns_per_hour')->nullable()->after('general_approved_by');
            $table->unsignedInteger('general_budget_turns_per_day')->nullable()->after('general_budget_turns_per_hour');
            $table->json('general_descent_thresholds')->nullable()->after('general_budget_turns_per_day');
            $table->unsignedSmallInteger('general_recency_minutes')->default(15)->after('general_descent_thresholds');
            $table->json('general_declarations')->nullable()->after('general_recency_minutes');
            $table->unsignedInteger('operations_version')->default(0)->after('general_declarations');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE marketing_agent_settings ADD CONSTRAINT mas_scope_valid CHECK (scope IN ('canary', 'general'))");
            DB::statement('ALTER TABLE marketing_agent_settings ADD CONSTRAINT mas_canary_capacity_range CHECK (canary_capacity BETWEEN 1 AND 15)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE marketing_agent_settings DROP CONSTRAINT IF EXISTS mas_scope_valid');
            DB::statement('ALTER TABLE marketing_agent_settings DROP CONSTRAINT IF EXISTS mas_canary_capacity_range');
        }

        Schema::table('marketing_agent_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('general_activated_by');
            $table->dropConstrainedForeignId('general_approved_by');
            $table->dropColumn([
                'scope', 'canary_capacity', 'canary_auto_assign', 'canary_auto_max_per_hour', 'canary_auto_recent_hours',
                'canary_idle_minutes', 'canary_long_occupancy_minutes', 'human_cooldown_minutes', 'general_activated_at',
                'general_budget_turns_per_hour', 'general_budget_turns_per_day', 'general_descent_thresholds',
                'general_recency_minutes', 'general_declarations', 'operations_version',
            ]);
        });
    }
};
