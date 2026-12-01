<?php

namespace App\Models;

use App\Services\Marketing\MarketingAgentSwitch;
use Illuminate\Database\Eloquent\Model;

/**
 * La fila única del interruptor del agente IA. Se lee y se escribe solo a
 * través de {@see MarketingAgentSwitch} (la pausa) y del Centro de Operaciones
 * de ULTRON (el modo, las plazas y el modo General). Es la ÚNICA fuente de
 * verdad del modo operativo: «Desactivado» es `paused`; el alcance es `scope`.
 */
class MarketingAgentSetting extends Model
{
    public const SCOPE_CANARY = 'canary';

    public const SCOPE_GENERAL = 'general';

    protected $fillable = [
        'id',
        'paused',
        'paused_at',
        'resumed_at',
        'changed_by_admin_id',
        'changed_by_name',
        'changed_at',
        'version',
        'scope',
        'canary_capacity',
        'canary_auto_assign',
        'canary_auto_max_per_hour',
        'canary_auto_recent_hours',
        'canary_idle_minutes',
        'canary_long_occupancy_minutes',
        'human_cooldown_minutes',
        'general_activated_at',
        'general_activated_by',
        'general_approved_by',
        'general_budget_turns_per_hour',
        'general_budget_turns_per_day',
        'general_descent_thresholds',
        'general_recency_minutes',
        'general_declarations',
        'operations_version',
    ];

    protected function casts(): array
    {
        return [
            'paused' => 'boolean',
            'paused_at' => 'datetime',
            'resumed_at' => 'datetime',
            'changed_at' => 'datetime',
            'version' => 'integer',
            'canary_capacity' => 'integer',
            'canary_auto_assign' => 'boolean',
            'canary_auto_max_per_hour' => 'integer',
            'canary_auto_recent_hours' => 'integer',
            'canary_idle_minutes' => 'integer',
            'canary_long_occupancy_minutes' => 'integer',
            'human_cooldown_minutes' => 'integer',
            'general_activated_at' => 'datetime',
            'general_budget_turns_per_hour' => 'integer',
            'general_budget_turns_per_day' => 'integer',
            'general_descent_thresholds' => 'array',
            'general_recency_minutes' => 'integer',
            'general_declarations' => 'array',
            'operations_version' => 'integer',
        ];
    }
}
