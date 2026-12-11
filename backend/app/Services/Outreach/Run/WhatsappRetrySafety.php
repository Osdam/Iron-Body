<?php

namespace App\Services\Outreach\Run;

use App\Models\MarketingMessage;
use App\Services\Outreach\Core\ConditionEvaluator;
use App\Services\Outreach\Core\ContactBudget;
use App\Services\Outreach\Core\ContactCalendar;
use App\Services\Outreach\Core\EnrollmentGate;
use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Core\PolicyLadder;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\ContactHistoryFacts;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\FactPass;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectResolver;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Facts\WhatsappSignals;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Revalidación de solo lectura de reintentos H9 comerciales con prueba C9 obligatoria. */
final class WhatsappRetrySafety
{
    private readonly Closure $sendsEnabled;

    /** Doble privado de pruebas; sin setter ni bandera que abra la constante. */
    public function __construct(?Closure $sendsEnabled = null)
    {
        $this->sendsEnabled = $sendsEnabled ?? OutreachSendGate::sendsEnabledInCode(...);
    }

    /**
     * Nunca reserva otro contacto ni vuelve a contar el propio en N1. La
     * entrega sigue siendo la misma, con su reserva e idempotencia originales.
     * Por defecto consulta la constante; ninguna configuración puede abrirla.
     */
    public function refusal(string $jobUuid, int $messageId, #[\SensitiveParameter] string $to, DateTimeImmutable $now): ?string
    {
        try {
            return $this->check($jobUuid, $messageId, $to, $now);
        } catch (Throwable) {
            // Una lectura o firma ilegible no autoriza otro intento.
            return 'outreach_retry_unverifiable';
        }
    }

    /** Reutiliza TODAS las guardas vigentes antes del primer saliente H9. */
    public function beforeFirst(string $jobUuid, #[\SensitiveParameter] string $to, DateTimeImmutable $now): ?string
    {
        try {
            return $this->check($jobUuid, 0, $to, $now, true);
        } catch (Throwable) {
            return 'outreach_dispatch_unverifiable';
        }
    }

    private function check(string $jobUuid, int $messageId, #[\SensitiveParameter] string $to, DateTimeImmutable $now, bool $first = false): ?string
    {
        $j = DB::table(OutreachTables::JOBS)->where('uuid', $jobUuid)->first();
        $e = $j === null ? null : DB::table(OutreachTables::ENROLLMENTS)->where('id', $j->enrollment_id)->first();
        if ($j === null || $e === null) {
            return 'outreach_retry_unverifiable';
        }
        // El pacto acelerado solo afecta la finalidad comercial. Los avisos
        // transaccionales y los canales ajenos conservan sus propias puertas.
        if ($e->purpose !== 'commercial') {
            return null;
        }
        $stored = $messageId > 0 ? MarketingMessage::find($messageId) : null;
        if (($offerDenial = app(ApprovedOfferAuthorization::class)->jobRefusal($jobUuid, $stored)) !== null) {
            return $offerDenial;
        }
        $campaign = app(CampaignSendAuthorization::class);
        if ($campaign->requiresJob($jobUuid) && ! $campaign->allowsJob($jobUuid, $to, $now)) {
            return 'campaign_authorization_unverifiable';
        }
        $authorization = app(CanaryAuthorization::class);
        if ($authorization->requiresJobAuthorization($jobUuid)
            && ! $authorization->allowsJob($jobUuid, $to, (string) $j->template_hash, $messageId > 0 ? $messageId : null, $now)) {
            return 'canary_authorization_unverifiable';
        }
        if (($this->sendsEnabled)() !== true) {
            return 'sends_disabled_in_code';
        }
        if (! OutreachConfig::enabled() || ! OutreachConfig::isLive() || $j->mode !== 'live') {
            return 'mode_not_live';
        }
        if (! OutreachConfig::whatsappEnabled()) {
            return 'channel_disabled';
        }
        if ($j->channel !== 'whatsapp_template' || ($first ? $j->status !== 'dispatching' : ($j->status !== 'started' || (int) $j->marketing_message_id !== $messageId))) {
            return 'outreach_retry_unverifiable';
        }
        if (! in_array($e->status, ['active', 'waiting'], true) || $e->ended_at !== null) {
            return 'enrollment_closed';
        }
        if (OutreachStore::instant($e->window_ends_at) <= $now || OutreachStore::instant($j->expires_at) <= $now) {
            return 'enrollment_window_over';
        }
        $bridge = app(OutreachPublishedStrategies::class);
        $live = $bridge->liveVersion((int) $j->strategy_version_id, (string) $j->part);
        if ($live === null || ! $live->runnable() || (int) $j->publication_seq !== $live->publicationSeq) {
            return 'strategy_moved';
        }
        if ($live->paused() || $live->chainStatus !== OutreachPublishedStrategies::STATUS_ACTIVE) {
            return 'strategy_paused';
        }
        if (! $live->studio['referenceValid']) {
            return 'studio_reference_invalid';
        }
        if (! ContactCalendar::allows($now, OutreachConfig::ownHours(), $live->schedule())) {
            return 'outside_strategy_schedule';
        }
        $brakes = OutreachStop::ladderBrakes(app(OutreachStop::class)->openScopes(), $live->strategyUuid, 'whatsapp_template');
        if (in_array(true, $brakes, true)) {
            return 'outreach_brake_active';
        }
        $template = $j->template_version_id === null ? null : $bridge->approvedWhatsappTemplate((int) $j->template_version_id, (string) $j->template_hash, 'commercial');
        if ($template === null || ! $bridge->metaApproved($template)) {
            return 'template_not_approved_by_meta';
        }
        $step = $live->step((int) $j->step_index);
        if ($step === null) {
            return 'sequence_done';
        }
        $ref = $step['templates']['whatsapp_template'] ?? [];
        $state = $bridge->templateState($ref, 'whatsapp_template', 'commercial');
        if (! $state['approved'] || ! $state['categoryMatches'] || $state['violations'] !== [] || ($ref['uuid'] ?? null) !== $template['uuid'] || ($ref['hash'] ?? null) !== $j->template_hash) {
            return 'template_not_approved';
        }
        if ($state['usesPaymentLink'] && ! $live->studio['paymentLinksEnabled']) {
            return 'payment_links_disabled';
        }
        $price = OutreachConfig::whatsappPriceMicros($template['content']['category']);
        $cap = OutreachConfig::whatsappDailyCap();
        $budget = OutreachConfig::whatsappDailyBudgetMicros();
        if ($price <= 0 || $cap <= 0 || $budget <= 0 || (int) $j->reserved_units < 1 || (int) $j->reserved_micros < $price || $j->budget_released_at !== null) {
            return 'budget_not_reserved';
        }
        // La reserva es del día congelado. No convertirla en permiso para
        // gastar al día siguiente ni volver a reservar por el mismo mensaje.
        if ((string) $j->budget_day !== RelativeTime::bogotaDate($now)) {
            return 'budget_day_expired';
        }
        $used = app(BudgetReservations::class)->used((string) $j->budget_day, 'live', 'channel:whatsapp_template');
        if ($used['units'] < 1 || $used['units'] > $cap || $used['micros'] < $price || $used['micros'] > $budget) {
            return 'budget_exhausted';
        }
        $batch = app(BatchSnapshotBuilder::class)->build([(string) $e->subject_key], $now, CoreProjection::selectionFor($live->uses(), true));
        $s = $batch->subject((string) $e->subject_key);
        if ($s === null || ! $s->resolved() || $s->fact('subject.has_whatsapp_identity') !== true) {
            return 'unknown_subject';
        }
        $phone = PhoneRef::fromRaw($to);
        if ($phone === null || $s->phoneRef !== $phone || $j->phone_ref !== $phone) {
            return 'whatsapp_identity_changed';
        }
        $scope = app(OfferConsentAuthorization::class)->decision($live, $s);
        if ($scope !== null && $scope['consent'] !== 'granted') {
            return $scope['reason'];
        }
        if ($scope === null && ($s->policy('c9.whatsapp.commercial.granted') !== true || $s->policy('c9.whatsapp.commercial.revoked') !== false)) {
            return 'no_consent_for_purpose_channel';
        }
        $policy = CoreProjection::policyInput($s, 'commercial', $batch->global);
        if ($scope !== null) {
            $policy['consent']['whatsapp'] = $scope['consent'];
        }
        if ($policy['consent']['whatsapp'] !== 'granted') {
            return 'no_consent_for_purpose_channel';
        }
        if (($first || WhatsappDestination::enabled()) && $policy['subject']['isMinor'] !== false) {
            return 'adult_identity_required';
        }
        if ($policy['subject']['isMinor'] === true || $policy['optOut']['commercial'] !== false || $policy['optOut']['doNotContact'] !== false || $policy['optOut']['siblingDoNotContact'] !== false) {
            return 'do_not_contact';
        }
        $canaryPermit = ! $policy['brakes']['marketingAgentPaused']
            || app(CanaryAuthorization::class)->allowsJob($jobUuid, $to, (string) $j->template_hash, $messageId > 0 ? $messageId : null, $now)
            || ($campaign->requiresJob($jobUuid) && $campaign->allowsJob($jobUuid, $to, $now));
        if ($policy['conversation']['humanInControl'] !== false || $policy['brakes']['ultronAbortLatch'] || ! $canaryPermit || $policy['flags']['legacyAutonomy']) {
            return 'outreach_brake_active';
        }
        if ($policy['flags']['legacyFollowupsScheduler'] && $live->triggerEvent() === 'lead.followup_due') {
            return 'legacy_followups_active';
        }
        $campaignGeneral = $live->part === 'rest' && $live->triggerEvent() === OutreachCatalog::DATED_CAMPAIGN_EVENT
            && $campaign->requiresJob($jobUuid) && $campaign->allowsJob($jobUuid, $to, $now);
        if (($live->isCanary() || ($live->studio['canaryOnly'] && ! $campaignGeneral)) && $s->policy('canary.whatsapp') !== true) {
            return 'canary_scope_mismatch';
        }
        if (app(SubjectSuppressions::class)->isSuppressed((string) ($s->canonicalKey ?? $s->key), 'commercial', 'whatsapp')) {
            return 'global_suppression';
        }
        if (LadderInputBuilder::humanRequestedRecently($s->events, $now) !== false || LadderInputBuilder::complaintRecently($s->events, $now, 'commercial') !== false) {
            return 'human_requested_recently';
        }
        if (PolicyLadder::overdueBlocks([
            'known' => $s->has('receivable.has_overdue') && $s->fact('receivable.has_overdue') !== null ? true : null,
            'overdueDaysMax' => $s->fact('receivable.overdue_days_max'),
        ], ['serverDays' => OutreachConfig::collectionsBlockDays(), 'strategyDays' => $live->limits()['commercialBlockOverdueDays'] ?? null])) {
            return 'collections_overdue_blocks_commercial';
        }
        $facts = CoreProjection::snapshot($s, $live->strategyUuid);
        if (! EnrollmentGate::evaluate($live->audience(), $live->exclusions(), $live->success(), $facts, $now)['enroll']) {
            return 'context_changed';
        }
        $guard = $live->guard((int) $j->step_index);
        if ($guard !== null && ConditionEvaluator::evaluate($guard, $facts, $now, 'guard')->value !== true) {
            return 'step_guard_false';
        }
        $leadIds = app(WhatsappRecipient::class)->leadIdsOf((string) $e->subject_key);
        if (app(WhatsappSignals::class)->everPossiblyOptedOut($leadIds)) {
            return 'opt_out_word';
        }
        if ($first) {
            $person = (new SubjectResolver)->forKeys([(string) $e->subject_key])[(string) $e->subject_key];
            $own = DB::table('marketing_messages')->where('correlation_id', $j->uuid)->where('direction', 'outbound')->get(['id']);
            if ($own->count() > 1) {
                return 'outreach_dispatch_unverifiable';
            }
            // En el primer outbox el saliente ya existe; se excluye SOLO su
            // ID exacto. Los demás contactos, incluidos los del mismo instante,
            // siguen contando. La reserva propia tampoco consume dos veces.
            $history = (new ContactHistoryFacts)->contacts(new FactPass($now, [(string) $e->subject_key => $person]), $own->first()?->id)[(string) $e->subject_key];
            if ($history === null) {
                return 'outreach_dispatch_unverifiable';
            }
            $history = array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['at', 'medium', 'purpose', 'source'])), $history);
            $history = [...$history, ...app(OutreachStore::class)->recentStartedWithoutStaffOutcome((string) $e->subject_key, $now)];
            $refs = CoreProjection::phoneKeys($s) ?? [];
            $budget = ContactBudget::check($history, $now, 'commercial', 'whatsapp', OutreachConfig::effectiveLimits(), [
                'refs' => $refs, 'contacts' => app(OutreachStore::class)->phoneContactsToday($refs, RelativeTime::bogotaDate($now), (int) $j->id),
            ]);
            if (! $budget->allowed()) {
                return $budget->reasons[0];
            }
        }
        if (WhatsappDestination::enabled()) {
            $signals = app(WhatsappSignals::class);
            $previous = DB::table(OutreachTables::JOBS)->where('enrollment_id', $e->id)->where('channel', 'whatsapp_template')
                ->whereIn('status', ['started', 'ambiguous'])->orderBy('id')->first(['uuid', 'marketing_message_id']);
            $outbound = $previous === null ? null : $signals->outboundOf($previous->marketing_message_id !== null ? (int) $previous->marketing_message_id : null, $previous->uuid);
            if ($outbound !== null && $signals->inboundBetween($leadIds, $outbound['createdAt'], null, 1) !== []) {
                return 'reply_pending';
            }
        }

        return null;
    }
}
