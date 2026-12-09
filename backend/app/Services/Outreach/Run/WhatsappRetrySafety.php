<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Core\ConditionEvaluator;
use App\Services\Outreach\Core\ContactCalendar;
use App\Services\Outreach\Core\EnrollmentGate;
use App\Services\Outreach\Core\PolicyLadder;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Facts\WhatsappSignals;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Revalidación de solo lectura de reintentos H9 comerciales con prueba C9 obligatoria. */
final class WhatsappRetrySafety
{
    /**
     * Nunca reserva otro contacto ni vuelve a contar el propio en N1. La
     * entrega sigue siendo la misma, con su reserva e idempotencia originales.
     * No tiene costuras que permitan abrir la puerta de envío en producción.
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

    private function check(string $jobUuid, int $messageId, #[\SensitiveParameter] string $to, DateTimeImmutable $now): ?string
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
        if (! OutreachSendGate::sendsEnabledInCode()) {
            return 'sends_disabled_in_code';
        }
        if (! OutreachConfig::enabled() || ! OutreachConfig::isLive() || $j->mode !== 'live') {
            return 'mode_not_live';
        }
        if (! OutreachConfig::whatsappEnabled()) {
            return 'channel_disabled';
        }
        if ($j->channel !== 'whatsapp_template' || $j->status !== 'started' || (int) $j->marketing_message_id !== $messageId) {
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
        if ($s->policy('c9.whatsapp.commercial.granted') !== true || $s->policy('c9.whatsapp.commercial.revoked') !== false) {
            return 'no_consent_for_purpose_channel';
        }
        $policy = CoreProjection::policyInput($s, 'commercial', $batch->global);
        if ($policy['consent']['whatsapp'] !== 'granted') {
            return 'no_consent_for_purpose_channel';
        }
        if ($policy['subject']['isMinor'] === true || $policy['optOut']['commercial'] !== false || $policy['optOut']['doNotContact'] !== false || $policy['optOut']['siblingDoNotContact'] !== false) {
            return 'do_not_contact';
        }
        if ($policy['conversation']['humanInControl'] !== false || $policy['brakes']['ultronAbortLatch'] || $policy['brakes']['marketingAgentPaused'] || $policy['flags']['legacyAutonomy']) {
            return 'outreach_brake_active';
        }
        if ($policy['flags']['legacyFollowupsScheduler'] && $live->triggerEvent() === 'lead.followup_due') {
            return 'legacy_followups_active';
        }
        if (($live->isCanary() || $live->studio['canaryOnly']) && $s->policy('canary.whatsapp') !== true) {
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

        return null;
    }
}
