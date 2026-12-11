<?php

namespace App\Services\Outreach\Run;

use App\Models\MarketingLead;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Autoridad C9 SOLO para plantillas H9 bajo el perfil nuevo, cerrado por
 * defecto. No modifica el consentimiento legado ni la política de General.
 */
final class WhatsappC9Authorization
{
    private readonly Closure $sendsEnabled;

    public function __construct(?Closure $sendsEnabled = null)
    {
        $this->sendsEnabled = $sendsEnabled ?? OutreachSendGate::sendsEnabledInCode(...);
    }

    public function commercialJob(string $uuid): bool
    {
        return DB::table(OutreachTables::JOBS.' as j')->join(OutreachTables::ENROLLMENTS.' as e', 'e.id', '=', 'j.enrollment_id')
            ->where('j.uuid', strtolower($uuid))->where('e.purpose', 'commercial')->exists();
    }

    /** null autoriza el permiso de esta persona, no reemplaza la escalera del canal. */
    public function refusal(string $uuid, MarketingLead $lead, string $to, string $templateHash, DateTimeImmutable $now): ?string
    {
        if (! WhatsappDestination::enabled()) {
            return 'verified_destinations_disabled';
        }
        try {
            return $this->check($uuid, $lead, $to, $templateHash, $now);
        } catch (Throwable) {
            return 'outreach_dispatch_unverifiable';
        }
    }

    private function check(string $uuid, MarketingLead $lead, string $to, string $hash, DateTimeImmutable $now): ?string
    {
        if (($offerDenial = app(ApprovedOfferAuthorization::class)->jobRefusal($uuid)) !== null) {
            return $offerDenial;
        }
        $campaign = app(CampaignSendAuthorization::class);
        if ($campaign->requiresJob($uuid) && ! $campaign->allowsJob($uuid, $to, $now)) {
            return 'campaign_authorization_unverifiable';
        }
        if (($this->sendsEnabled)() !== true) {
            return 'sends_disabled_in_code';
        }
        if (! OutreachConfig::enabled() || ! OutreachConfig::isLive() || ! OutreachConfig::whatsappEnabled()) {
            return 'mode_not_live';
        }
        $job = DB::table(OutreachTables::JOBS)->where('uuid', strtolower($uuid))->first();
        $enrollment = $job === null ? null : DB::table(OutreachTables::ENROLLMENTS)->where('id', $job->enrollment_id)->first();
        if ($job === null || $enrollment === null || $job->channel !== 'whatsapp_template' || $job->mode !== 'live'
            || ! in_array($job->status, ['dispatching', 'started'], true) || ! in_array($enrollment->status, ['active', 'waiting'], true)
            || $enrollment->ended_at !== null || (string) $job->template_hash !== $hash) {
            return 'outreach_dispatch_unverifiable';
        }
        // El cambio de autoridad se limita a comercial; las demás finalidades
        // conservan el permiso legado y no podrán iniciar hilos por esta ruta.
        if ($enrollment->purpose !== 'commercial') {
            return null;
        }
        $phoneRef = PhoneRef::fromRaw($to);
        if ($phoneRef === null || $job->phone_ref !== $phoneRef
            || OutreachStore::instant($job->expires_at) <= $now || OutreachStore::instant($enrollment->window_ends_at) <= $now
            || (int) $job->reserved_units < 1 || $job->budget_released_at !== null) {
            return 'whatsapp_identity_changed';
        }
        $subjectKey = (string) $enrollment->subject_key;
        $snapshot = (new BatchSnapshotBuilder)->build([$subjectKey], $now, CoreProjection::selectionFor([]));
        $subject = $snapshot->subject($subjectKey);
        if ($subject === null || ! $subject->resolved() || $subject->fact('subject.has_whatsapp_identity') !== true
            || $subject->phoneRef !== $phoneRef || (new WhatsappRecipient)->leadFor($subjectKey) !== (int) $lead->id) {
            return 'whatsapp_identity_changed';
        }
        if (! $lead->canReplyReactively()) {
            return 'do_not_contact';
        }
        $scope = app(OfferConsentAuthorization::class)->forJob($uuid, $subject);
        if ($scope !== null && $scope['consent'] !== 'granted') {
            return $scope['reason'];
        }
        if ($scope === null && ($subject->policy('c9.whatsapp.commercial.granted') !== true || $subject->policy('c9.whatsapp.commercial.revoked') !== false
            || CoreProjection::consentFor($subject->policy, 'whatsapp', 'commercial') !== 'granted')) {
            return 'no_consent_for_purpose_channel';
        }

        $safety = app(WhatsappRetrySafety::class);

        return $job->status === 'dispatching'
            ? $safety->beforeFirst($uuid, $to, $now)
            : $safety->refusal($uuid, (int) $job->marketing_message_id, $to, $now);
    }
}
