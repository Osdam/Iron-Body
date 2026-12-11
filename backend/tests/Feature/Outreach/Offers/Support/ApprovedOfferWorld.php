<?php

namespace Tests\Feature\Outreach\Offers\Support;

use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use Illuminate\Support\Str;

/** Synthetic QA source, never a commercial approval. */
trait ApprovedOfferWorld
{
    protected function content(): array
    {
        return ['metaName' => 'aprobar_total_access_qa_v1', 'language' => 'es_CO', 'category' => 'marketing', 'variables' => ['first_name'], 'optOutLine' => true,
            'bodyPreview' => 'Hola, {{1}}. Conoce dos semanas de clases gratis para antiguos TOTAL ACCESS. Responda BAJA para no recibir más mensajes.',
            'examples' => ['first_name' => 'Persona QA'], 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Darme de baja', 'role' => 'opt_out']]];
    }

    protected function proposal(): array
    {
        return ['source_reference' => 'Fuente empresarial sintética de pruebas', 'content_reference' => 'Texto comercial sintético de pruebas',
            'not_before_utc' => '2026-12-11T20:00:00Z', 'expires_at_utc' => '2026-12-15T05:00:00Z',
            'terms' => ['offer_type' => ApprovedOfferAuthorization::TYPE, 'duration' => ['quantity' => 2, 'unit' => 'weeks'],
                'classes_included' => 'Clases QA; no constituye oferta real', 'benefit_start_rule' => 'Regla QA de inicio acordada en el banco',
                'redemption_instructions' => 'Canje QA sin uso ni cliente real', 'additional_conditions' => 'Ninguna adicional según escenario QA',
                'campaign' => ['scheduled_bogota_date' => '2026-12-14', 'historical_plan_ids' => [15, 22], 'audience_membership_status' => 'all', 'snapshot_as_of_utc' => '2026-12-11T19:00:00Z', 'canary_not_before_utc' => null]],
            'content' => $this->content()];
    }

    protected function evidence(): array
    {
        return ['owner_reference' => 'Aprobación empresarial sólo sintética', 'commercial_text_reference' => 'Texto aprobado sólo en pruebas', 'independent_review_reference' => 'Revisión de otra persona sintética', 'conditions_reference' => 'Condiciones completas de simulación', 'conditions_and_text_approved' => true];
    }

    protected function prepared(): array
    {
        return app(ApprovedOfferAuthorization::class)->prepare($this->people[0], (string) Str::uuid(), $this->proposal());
    }

    protected function approved(): array
    {
        $row = $this->prepared();

        return app(ApprovedOfferAuthorization::class)->approve($this->people[1], $row['uuid'], $this->evidence());
    }
}
