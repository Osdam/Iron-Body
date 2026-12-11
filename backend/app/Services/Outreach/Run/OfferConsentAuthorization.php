<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Facts\SubjectResolver;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Alcance legal de WhatsApp comercial; sólo lectura, nunca concede una aprobación. */
final class OfferConsentAuthorization
{
    public const EXPIRY_STRATEGY_UUID = '2f1c4f3e-426e-4537-ad13-a17ee93b1712';

    public const EXPIRY_VERSION_UUID = '84b66c79-7111-488e-bb4f-b332b041dd4c';

    public const EXPIRY_CONTENT_HASH = 'b6270ed50ce2c8232f37dc62710ac9b1d1a6d88d2ab37beca92e07fa61bf955d';

    public const EXPIRY_LEGAL_VERSION = 'c9-wa-comercial/2026-12-10.2';

    public const EXPIRY_LEGAL_HASH = '353d28f15d8a034f74a26c5fc143436e72bfcf130ad78038f9db4bcde54b9ab8';

    /** null conserva otros contratos históricos. Una decisión gestionada nunca recurre al granted genérico. */
    public function decision(LiveStrategy $live, SubjectFacts $subject): ?array
    {
        if ($live->purpose !== 'commercial' || (! $this->required($subject) && ! $this->managed($live))) {
            return null;
        }
        try {
            $profile = $this->profile($live);
            if ($profile === false) {
                return $this->deny('consent_scope_unknown');
            }
            if ($profile !== null && ! OutreachConsentConfig::profilesEnabled()) {
                return $this->deny('consent_profile_disabled');
            }
            $legal = OutreachConsentConfig::legalText('commercial', $profile);
            if ($legal === null || ($profile === null && ($legal['version'] !== self::EXPIRY_LEGAL_VERSION || $legal['hash'] !== self::EXPIRY_LEGAL_HASH))) {
                return $this->deny('consent_legal_text_missing');
            }
            if (! $subject->resolved() || $subject->fact('subject.has_whatsapp_identity') !== true || $subject->phoneRef === null || $subject->phoneRefs === null) {
                return $this->deny('whatsapp_identity_changed');
            }
            foreach (['lead.consent_denied', 'lead.commercial_opt_out', 'lead.do_not_contact', 'lead.do_not_contact_sibling'] as $negative) {
                if ($subject->policy($negative) !== false) {
                    return $this->deny('do_not_contact', 'denied');
                }
            }
            $key = (string) $subject->canonicalKey;
            $person = (new SubjectResolver)->forKeys([$key])[$key] ?? null;
            if ($person === null || ! $person->resolved() || $person->key !== $key) {
                return $this->deny('whatsapp_identity_changed');
            }
            $read = OutreachConsentFacts::read([$key => OutreachConsentFacts::keysOf($person)], [$key => $subject->phoneRefs], $legal);
            $grant = $read['own'][$key]['commercial'] ?? null;
            if (($grant['kind'] ?? null) === 'revoked' || isset($read['byNumber'][$key]['commercial'])) {
                return $this->deny('no_consent_for_purpose_channel', 'denied');
            }
            if (($grant['kind'] ?? null) !== 'granted' || ! is_string($grant['phone_ref']) || ! hash_equals($subject->phoneRef, $grant['phone_ref'])) {
                return $this->deny('no_consent_for_purpose_channel');
            }

            return ['consent' => 'granted', 'reason' => null];
        } catch (Throwable) {
            return $this->deny('consent_scope_unverifiable');
        }
    }

    /** El trabajo se vuelve a vincular a su versión viva; metadata no selecciona perfiles. */
    public function forJob(string $jobUuid, SubjectFacts $subject): ?array
    {
        $required = $this->required($subject);
        try {
            $job = DB::table(OutreachTables::JOBS)->where('uuid', $jobUuid)->first(['strategy_version_id', 'part']);
            $live = $job === null ? null : app(OutreachPublishedStrategies::class)->liveVersion((int) $job->strategy_version_id, (string) $job->part);

            return $live === null ? ($required ? $this->deny('consent_scope_unverifiable') : null) : $this->decision($live, $subject);
        } catch (Throwable) {
            return $this->deny('consent_scope_unverifiable');
        }
    }

    private function managed(LiveStrategy $live): bool
    {
        return $live->triggerEvent() === OutreachCatalog::DATED_CAMPAIGN_EVENT
            || app(ApprovedOfferAuthorization::class)->strategyIsOffer($live);
    }

    private function required(SubjectFacts $subject): bool
    {
        $legacy = OutreachConsentConfig::legalText('commercial');

        if (config('outreach_consents.profiles.enabled', false) !== false
            || ! is_array(config('outreach_consents.profiles.total_access_offer.strategies', []))
            || $this->bindings() !== [] || ($legacy['hash'] ?? null) === self::EXPIRY_LEGAL_HASH) {
            return true;
        }
        // El alcance de una aceptación persiste aunque se quite su configuración.
        // Nunca convierte .2 ni el permiso de oferta en un granted genérico.
        try {
            $key = (string) $subject->canonicalKey;
            $person = (new SubjectResolver)->forKeys([$key])[$key] ?? null;
            if ($person === null || ! $person->resolved()) {
                return true;
            }

            return DB::table(OutreachConsentFacts::TABLE)->whereIn('subject_key', OutreachConsentFacts::keysOf($person))
                ->where('purpose', 'commercial')->where('kind', 'granted')
                ->where(function ($q): void {
                    $q->where(function ($narrow): void {
                        $narrow->where('legal_hash', self::EXPIRY_LEGAL_HASH)->orWhere('legal_version', self::EXPIRY_LEGAL_VERSION);
                    })->orWhere('legal_version', 'like', OutreachConsentConfig::OFFER_VERSION_PREFIX.'%');
                })->exists();
        } catch (Throwable) {
            return true;
        }
    }

    /** null = perfil fijo de vencimiento; false = nada autoriza esa versión. */
    private function profile(LiveStrategy $live): string|false|null
    {
        if ($live->strategyUuid === self::EXPIRY_STRATEGY_UUID || $live->versionUuid === self::EXPIRY_VERSION_UUID) {
            return $live->strategyUuid === self::EXPIRY_STRATEGY_UUID && $live->versionUuid === self::EXPIRY_VERSION_UUID && $live->contentHash === self::EXPIRY_CONTENT_HASH
                ? null : false;
        }
        $source = app(ApprovedOfferAuthorization::class);
        $ref = $live->steps()[0]['templates']['whatsapp_template'] ?? null;
        if ($source->strategyIsOffer($live)) {
            return is_array($ref) && is_string($ref['uuid'] ?? null) && is_string($ref['hash'] ?? null)
                && $source->permitsStrategy($live, $ref['uuid'], $ref['hash']) ? OutreachConsentConfig::TOTAL_ACCESS_PROFILE : false;
        }
        $binding = $this->bindings()[$live->strategyUuid] ?? null;
        if (! is_array($binding) || ($binding['version_uuid'] ?? null) !== $live->versionUuid || ($binding['content_hash'] ?? null) !== $live->contentHash
            || ($binding['profile'] ?? null) !== OutreachConsentConfig::TOTAL_ACCESS_PROFILE) {
            return false;
        }

        return OutreachConsentConfig::TOTAL_ACCESS_PROFILE;
    }

    private function bindings(): array
    {
        $bindings = config('outreach_consents.profiles.total_access_offer.strategies', []);

        return is_array($bindings) ? $bindings : [];
    }

    private function deny(string $reason, string $consent = 'missing'): array
    {
        return ['consent' => $consent, 'reason' => $reason];
    }
}
