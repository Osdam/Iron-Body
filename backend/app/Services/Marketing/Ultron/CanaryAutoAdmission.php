<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;

/**
 * Admisión automática de plazas canarias (Centro de Operaciones, 01-12-2026).
 *
 * La llama {@see UltronScope::admitsTurn()} cuando el modo es Canarios y la conversación no tiene plaza. Devuelve la
 * plaza nueva o null. Apagada por defecto (`canary_auto_assign = false`): con la bandera apagada no hace nada.
 *
 * Distingue admisión automática (dar una plaza) de respuesta automática (que la decide el motor después, con todas
 * sus puertas). Nunca admite por haber encendido la bandera: solo ante un entrante nuevo.
 *
 * CONTRATO (lo completa el bloque B): solo prospectos elegibles con actividad reciente (`canary_auto_recent_hours`),
 * tope por hora (`canary_auto_max_per_hour`), capacidad (`canary_capacity`) con cerrojo de la reserva y los índices
 * únicos parciales, exclusiones (persona asignada, revisión pendiente, relevo, intervención humana reciente, no
 * contactar, cerrada, el canario de cobro), idempotencia por mensaje entrante y un evento por admisión o rechazo.
 */
class CanaryAutoAdmission
{
    public function consider(MarketingConversation $conversation, MarketingMessage $inbound, MarketingAgentSetting $settings): ?UltronCanarySlot
    {
        if (! $settings->canary_auto_assign) {
            return null;
        }

        return null;
    }
}
