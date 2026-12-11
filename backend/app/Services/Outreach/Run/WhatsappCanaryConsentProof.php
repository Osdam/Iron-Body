<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Support\Privacy\PhoneFingerprint;
use Illuminate\Support\Facades\DB;

/** A scoped C9 reference is evidence, never a client assertion of consent. */
final class WhatsappCanaryConsentProof
{
    public function verify(string $grantUuid, string $phoneHash): array
    {
        $grant = DB::table(OutreachConsentFacts::TABLE)->where('uuid', strtolower($grantUuid))->where('kind', 'granted')->first();
        $legal = OutreachConsentConfig::legalText('commercial', OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
        if ($grant === null || $legal === null || $grant->member_id === null
            || $grant->legal_version !== $legal['version'] || ! hash_equals((string) $grant->legal_hash, $legal['hash'])) {
            $this->deny();
        }
        $state = (new WhatsappPreparationConsent)->forMember((int) $grant->member_id, OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
        if (! $state['confirmed'] || $state['grantUuid'] !== strtolower($grantUuid)
            || ! hash_equals($phoneHash, PhoneFingerprint::of('+'.$state['phone']))) {
            $this->deny();
        }
        $subject = $state['subject'];
        $destinations = WhatsappDestination::registered($subject->leadIds, $subject->memberIds);
        $leads = DB::table('marketing_leads')->whereIn('id', $subject->leadIds)->get()->keyBy('id')->all();
        // Require the explicit member/contact verification, independently of
        // which older C9 grant established that immutable identity proof.
        $leadId = WhatsappDestination::lead($subject, $leads, [], $destinations);
        if ($leadId === null || ! isset($destinations[$leadId])) {
            $this->deny();
        }

        return [
            'grantUuid' => $state['grantUuid'], 'requestUuid' => $state['requestUuid'],
            'legalProfile' => OutreachConsentConfig::TOTAL_ACCESS_PROFILE,
            'legalVersion' => $legal['version'], 'legalHash' => $legal['hash'],
            'memberId' => (int) $state['member']->id, 'destinationUuid' => $destinations[$leadId]->uuid,
        ];
    }

    private function deny(): never
    {
        throw OutreachException::conflict('canary_consent_required', 'Se necesita la autorización vigente de esta oferta y un contacto de WhatsApp verificado de la misma persona y número.');
    }
}
