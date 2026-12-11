<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Facts\FactPass;
use App\Services\Outreach\Facts\LeadFacts;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneKey;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectKey;
use App\Services\Outreach\Facts\SubjectResolver;
use App\Services\Outreach\Facts\WhatsappSignals;
use Illuminate\Support\Facades\DB;

/**
 * C9 canónica para PREPARAR un destino que aún no tiene identidad WhatsApp.
 * No usa effective: sería un ciclo. No crea ni confirma autorizaciones.
 * La identidad de una respuesta real NO depende de este permiso actual.
 */
final class WhatsappPreparationConsent
{
    public function forMember(int $memberId, ?string $legalProfile = null): array
    {
        if ($legalProfile !== null && $legalProfile !== OutreachConsentConfig::TOTAL_ACCESS_PROFILE) {
            throw OutreachException::invalid(['legalProfile' => ['invalid']]);
        }
        $member = DB::table('members')->where('id', $memberId)->first();
        $key = SubjectKey::member($memberId);
        $subject = (new SubjectResolver)->forKeys([$key])[$key] ?? null;
        if ($member === null || $subject === null || ! $subject->resolved()) {
            throw OutreachException::notFound('member');
        }
        $phone = PhoneKey::normalize($member->phone);
        $ref = $phone === null ? null : PhoneRef::fromRaw($phone);
        $out = [
            'member' => $member, 'subject' => $subject, 'phone' => $phone, 'phoneRef' => $ref,
            'status' => 'missing', 'confirmed' => false, 'grantUuid' => null, 'requestUuid' => null, 'reason' => 'consent_required',
        ];
        if ($phone === null) {
            return array_replace($out, ['status' => 'blocked', 'reason' => 'destination_phone_required']);
        }
        $legal = OutreachConsentConfig::legalText('commercial', $legalProfile);
        if ($legal === null) {
            return array_replace($out, ['status' => 'blocked', 'reason' => OutreachConsentConfig::CODE_LEGAL_TEXT_MISSING]);
        }
        if (! (new OutreachConsentFacts)->hasLedger()) {
            return $out;
        }
        $pass = new FactPass(now()->toDateTimeImmutable(), [$key => $subject]);
        $refs = array_values(array_unique([$ref, ...array_map(PhoneRef::fromRaw(...), $pass->phonesOf($subject))]));
        $ledger = OutreachConsentFacts::read([$key => OutreachConsentFacts::keysOf($subject)], [$key => $refs], $legalProfile === null ? null : $legal);
        $winner = $ledger['own'][$key]['commercial'] ?? null;
        if (isset($ledger['byNumber'][$key]['commercial']) || ($winner['kind'] ?? null) === 'revoked') {
            return array_replace($out, ['status' => 'revoked', 'reason' => 'consent_revoked']);
        }
        if ($winner === null || $winner['kind'] !== 'granted') {
            return $out;
        }
        if ($winner['phone_ref'] === null || ! hash_equals((string) $ref, $winner['phone_ref'])) {
            return array_replace($out, ['status' => 'number_changed', 'reason' => 'consent_phone_changed']);
        }
        $grant = DB::table(OutreachConsentFacts::TABLE)->where('id', $winner['id'])->where('kind', 'granted')->first(['uuid', 'request_uuid']);
        if ($grant === null) {
            return $out;
        }
        $negative = (new LeadFacts)->facts($pass)[$key]['policy'];
        if (($negative['lead.do_not_contact'] ?? true) !== false || ($negative['lead.consent_denied'] ?? true) !== false
            || ($negative['lead.commercial_opt_out'] ?? true) !== false || ($negative['lead.do_not_contact_sibling'] ?? true) !== false
            || (new WhatsappSignals)->everPossiblyOptedOut($subject->leadIds)) {
            return array_replace($out, ['status' => 'blocked', 'reason' => 'destination_contact_blocked']);
        }

        return array_replace($out, ['status' => 'confirmed', 'confirmed' => true, 'grantUuid' => $grant->uuid, 'requestUuid' => $grant->request_uuid, 'reason' => null] + ($legalProfile === null ? [] : ['legalProfile' => $legalProfile, 'legalVersion' => $legal['version'], 'legalHash' => $legal['hash']]));
    }
}
