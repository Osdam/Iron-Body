<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Core\CanonicalJson;
use App\Services\Outreach\Facts\SubjectFacts;
use Throwable;

/** Read-only sample projection; preparation consent never substitutes for identity. */
final class DatedCampaignSampleConsent
{
    public function read(SubjectFacts $subject): array
    {
        $consent = 'missing';
        $legal = OutreachConsentConfig::legalText('commercial', OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
        $proof = ['subject' => $subject->ref, 'identity' => $subject->fact('subject.has_whatsapp_identity'), 'phone' => $subject->phoneRef,
            'legalHash' => $legal['hash'] ?? null, 'legalVersion' => $legal['version'] ?? null];
        try {
            if ($subject->resolved() && preg_match('/^m:([1-9][0-9]*)$/D', (string) $subject->canonicalKey, $m) === 1) {
                $state = (new WhatsappPreparationConsent)->forMember((int) $m[1], OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
                $proof += ['status' => $state['status'], 'grant' => $state['grantUuid'], 'grantPhone' => $state['phoneRef']];
                if ($state['status'] === 'revoked') {
                    $consent = 'denied';
                } elseif ($state['confirmed'] && $subject->fact('subject.has_whatsapp_identity') === true
                    && is_string($subject->phoneRef) && $subject->phoneRef === $state['phoneRef']) {
                    $consent = 'granted';
                }
            }
        } catch (Throwable) {
            $proof['unverifiable'] = true;
        }

        return ['consent' => $consent, 'evidenceHash' => CanonicalJson::hash($proof)];
    }
}
