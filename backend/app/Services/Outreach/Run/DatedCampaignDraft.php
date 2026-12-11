<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Core\StrategyContent;
use App\Services\Outreach\Facts\CatalogDomains;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\UltronStudio\StudioCatalog;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Borrador verificable: los datos ausentes quedan pendientes, nunca UUID o condiciones inventados. */
final class DatedCampaignDraft
{
    public function prepare(?int $offerId, array $choices = []): array
    {
        $pending = [];
        $offer = null;
        if ($offerId !== null && $offerId > 0) {
            try {
                $offer = app(ApprovedOfferAuthorization::class)->readOffer($offerId, false);
            } catch (Throwable) {
                $offer = null;
            }
        }
        if (! is_array($offer)) {
            $pending[] = 'authentic_offer_record';
        } else {
            try {
                app(DatedCampaignSource::class)->prepareDefinition($offer['terms']['campaign'] ?? [], RelativeTime::utc(now()));
            } catch (Throwable) {
                $pending[] = 'authentic_offer_campaign_definition';
            }
        }
        foreach (['goal', 'success', 'schedule', 'newEnrollmentsPerDay', 'contactsPerDay', 'enrollmentDays', 'template_uuid', 'template_hash'] as $key) {
            if (! array_key_exists($key, $choices) || $choices[$key] === null) {
                $pending[] = $key;
            }
        }
        $template = null;
        if (is_string($choices['template_uuid'] ?? null) && is_string($choices['template_hash'] ?? null)) {
            $template = DB::table('ultron_studio_message_templates')->where('uuid', $choices['template_uuid'])->first();
            if (! $template || $template->content_hash !== $choices['template_hash'] || $template->channel !== 'whatsapp' || $template->purpose !== 'commercial') {
                $pending[] = 'authentic_whatsapp_template';
            } elseif (is_array($offer) && ($offer['contentHash'] ?? $offer['content_hash'] ?? null) !== $template->content_hash) {
                $pending[] = 'template_matches_approved_offer';
            }
        }
        $content = null;
        $validation = null;
        if ($pending === []) {
            $content = [
                'format' => StrategyContent::FORMAT, 'goal' => $choices['goal'], 'purpose' => 'commercial', 'priority' => 60,
                'trigger' => ['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => $offerId]],
                'audience' => ['all' => [
                    ['fact' => 'subject.is_minor', 'op' => 'eq', 'value' => false],
                    ['fact' => 'subject.has_whatsapp_identity', 'op' => 'eq', 'value' => true],
                ]],
                'success' => $choices['success'], 'schedule' => $choices['schedule'],
                'sequence' => [[
                    'id' => 'invitacion', 'delay' => ['n' => 0, 'unit' => 'hours', 'from' => 'enrollment'],
                    'channels' => ['whatsapp_template'],
                    'templates' => ['whatsapp_template' => ['uuid' => $choices['template_uuid'], 'hash' => $choices['template_hash']]],
                    'on' => ['no_answer' => 'end_exit'],
                ]],
                'limits' => ['maxTouches' => 1, 'newEnrollmentsPerDay' => $choices['newEnrollmentsPerDay'], 'contactsPerDay' => $choices['contactsPerDay'],
                    'enrollmentDays' => $choices['enrollmentDays'], 'cooldownDays' => 0],
                'canary' => ['channel' => 'whatsapp'],
                'studio' => ['kind' => 'baseline', 'catalogVersion' => StudioCatalog::VERSION, 'catalogHash' => StudioCatalog::hash()],
            ];
            $validation = StrategyContent::fromArray($content, (new CatalogDomains)->read());
            if ($validation['canonical'] === null) {
                $pending[] = 'strategy_structure';
            } else {
                $content = $validation['canonical'];
            }
        }

        return [
            'format' => 'dated-campaign-draft/1', 'campaign_key' => DatedCampaignSource::KEY,
            'scheduled_bogota_date' => DatedCampaignSource::SEND_DATE,
            'catalog_version' => OutreachCatalog::CAMPAIGN_VERSION,
            'read_only' => true, 'production_saved' => false, 'published' => false, 'send_authorized' => false,
            'structurally_valid' => $pending === [], 'content' => $content, 'pending_fields' => array_values(array_unique($pending)),
            'schema_errors' => $validation['errors'] ?? [],
            'operational_gates' => ['approved_offer_and_text', 'strategy_binding', 'offer_c9_profile_and_individual_consents', 'meta_approved_template',
                'shadow_and_independent_acceptance', 'separate_send_grant_and_gate_authorization'],
        ];
    }
}
