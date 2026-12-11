<?php

namespace App\Services\Outreach\Run\Campaigns;

use App\Models\Admin;
use App\Models\MarketingMessage;
use App\Models\UltronStudio\StudioStrategyVersion;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\HistoricalPaidPlanAudience;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneKey;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Facts\SubjectRef;
use App\Services\Outreach\Facts\SubjectResolver;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\DatedCampaignSource;
use App\Services\Outreach\Run\LadderInputBuilder;
use App\Services\Outreach\Run\LiveStrategy;
use App\Services\Outreach\Run\OfferConsentAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\OutreachConfig;
use App\Services\Outreach\Run\OutreachConsentConfig;
use App\Services\Outreach\Run\OutreachPublishedStrategies;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Services\UltronStudio\StudioStrategyEvidence;
use App\Support\Access\CrmPermission;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Permiso de envío separado del contenido y de8dd. Nace OFF, sin registros ni apertura. */
final class CampaignSendAuthorization
{
    public const AUTH = 'outreach_campaign_send_authorizations';

    public const TARGETS = 'outreach_campaign_send_targets';

    public const CLAIMS = 'outreach_campaign_send_claims';

    public const EVENTS = 'outreach_campaign_send_events';

    public const KEY = 'total-access-clases-2-semanas-20261214';

    public const COST = 12500;

    private readonly Closure $gate;

    public function __construct(?Closure $gate = null)
    {
        $this->gate = $gate ?? static fn (): bool => OutreachSendGate::sendsEnabledInCode();
    }

    public function enabled(): bool
    {
        return config('outreach_campaign_send.enabled', false) === true;
    }

    /** Preparar no activa modo, Gate ni proveedor; referencias reales requeridas. */
    public function prepare(Admin $by, int $offerId, string $part, array $members, int $dailyCap, int $budgetMicros, DateTimeImmutable $expires, string $requestUuid, array $evidence): array
    {
        $identity = $this->actor($by, 'ultron.strategies_edit');
        $this->tables();
        $this->reference($evidence['reference'] ?? null);
        $members = array_values(array_unique($members));
        sort($members, SORT_NUMERIC);
        if (! Str::isUuid($requestUuid) || ! in_array($part, ['canary', 'general'], true) || count($members) < 3 || count($members) > 56
            || array_filter($members, static fn ($id): bool => ! is_int($id) || $id < 1) !== [] || ($part === 'canary' && count($members) !== 3)
            || $dailyCap < 1 || $dailyCap > count($members) || $budgetMicros < count($members) * self::COST
            || $budgetMicros > ($part === 'canary' ? 40000 : 700000)) {
            throw new CampaignSendDenied('campaign_scope_invalid');
        }
        $now = $this->now();
        $offer = $this->offer($offerId);
        if ($expires <= $now || $expires > $this->instant($offer->expires_at) || $expires > new DateTimeImmutable('2026-12-15T05:00:00Z')) {
            throw new CampaignSendDenied('campaign_expiry_invalid');
        }
        $live = $this->liveForOffer($offer, $part);
        if (! $live) {
            throw new CampaignSendDenied('campaign_strategy_unavailable');
        }
        $prior = DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->pluck('member_id')->map(fn ($v): int => (int) $v)->all();
        if ($part === 'general' && array_diff($prior, $members) !== []) {
            throw new CampaignSendDenied('campaign_previous_claims_not_accounted');
        }
        $pins = $this->targetPins($live, $members, $offer, $now);
        $scope = ['offer_uuid' => $offer->uuid, 'terms_hash' => $offer->terms_hash, 'content_hash' => $offer->content_hash,
            'strategy_uuid' => $offer->strategy_uuid, 'strategy_version_uuid' => $offer->strategy_version_uuid, 'strategy_hash' => $offer->strategy_content_hash,
            'template_uuid' => $offer->template_uuid, 'template_hash' => $offer->template_hash, 'members' => $members, 'targets' => $pins,
            'general' => $this->general(), 'part' => $part, 'daily_cap' => $dailyCap, 'budget_micros' => $budgetMicros, 'expires_at' => $expires->format(DATE_ATOM)];
        $hash = $this->hash($scope);

        return app(CanaryAuthorization::class)->withEmergencyFence(fn () => DB::transaction(function () use ($by, $identity, $offerId, $part, $dailyCap, $budgetMicros, $expires, $requestUuid, $evidence, $scope, $hash, $members, $pins, $now) {
            $old = DB::table(self::AUTH)->where('request_uuid', $requestUuid)->lockForUpdate()->first();
            if ($old) {
                if ($old->scope_hash !== $hash || (int) $old->prepared_by_admin_id !== (int) $by->id || $this->hash($this->decode($old->preparation_evidence)) !== $this->hash($evidence)) {
                    throw new CampaignSendDenied('campaign_request_conflict');
                }

                return $this->dto($old);
            }
            $uuid = (string) Str::uuid();
            $id = DB::table(self::AUTH)->insertGetId(['uuid' => $uuid, 'request_uuid' => $requestUuid, 'campaign_key' => self::KEY, 'offer_id' => $offerId, 'part' => $part, 'status' => 'prepared',
                'scope_json' => json_encode($scope, JSON_THROW_ON_ERROR), 'scope_hash' => $hash, 'prepared_by_admin_id' => $by->id, 'prepared_by_identity_id' => $identity['identityId'],
                'preparation_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'not_before' => $this->sql($now), 'expires_at' => $this->sql($expires),
                'max_units' => count($members), 'daily_cap' => $dailyCap, 'budget_micros' => $budgetMicros, 'reserved_units' => 0, 'reserved_micros' => 0, 'created_at' => $this->sql($now), 'updated_at' => $this->sql($now)]);
            foreach ($pins as $pin) {
                DB::table(self::TARGETS)->insert(['authorization_id' => $id] + $pin + ['created_at' => $this->sql($now)]);
            }
            $this->event($id, 'prepared', (int) $by->id, ['scope_hash' => $hash]);

            return $this->dto(DB::table(self::AUTH)->find($id));
        }, 3));
    }

    public function approve(Admin $by, string $uuid, array $evidence): array
    {
        $person = $this->actor($by, 'ultron.strategies_publish');
        $this->actor($by, 'ultron.canary_authorize');
        if (! $this->enabled()) {
            throw new CampaignSendDenied('campaign_send_flag_off');
        }
        foreach (['approval_reference', 'independent_review_reference', 'meta_checked_reference', 'funding_reference', 'budget_reference', 'live_authorization_reference'] as $k) {
            $this->reference($evidence[$k] ?? null);
        }
        if (($evidence['prerequisites_confirmed'] ?? false) !== true) {
            throw new CampaignSendDenied('campaign_prerequisites_unconfirmed');
        }

        return app(CanaryAuthorization::class)->withEmergencyFence(fn () => DB::transaction(function () use ($by, $person, $uuid, $evidence) {
            $a = DB::table(self::AUTH)->where('uuid', $uuid)->lockForUpdate()->first();
            if (! $a || $a->status === 'revoked') {
                throw new CampaignSendDenied('campaign_authorization_unavailable');
            }
            if ((int) $a->prepared_by_admin_id === (int) $by->id || (int) $a->prepared_by_identity_id === (int) $person['identityId']) {
                throw new CampaignSendDenied('four_eyes_required');
            }
            if ($a->status === 'approved') {
                if ((int) $a->approved_by_admin_id !== (int) $by->id || $this->hash($this->decode($a->approval_evidence)) !== $this->hash($evidence)) {
                    throw new CampaignSendDenied('campaign_approval_conflict');
                }

                return $this->dto($a);
            }
            $scope = $this->decode($a->scope_json);
            $offer = $this->offer((int) $a->offer_id);
            $live = $this->liveForOffer($offer, $a->part);
            if (! $live) {
                throw new CampaignSendDenied('campaign_strategy_unavailable');
            }
            $this->scopeCurrent($a, $live, $offer, $this->now(), false);
            $this->protocol($evidence, $live, $a);
            if ($a->part === 'general') {
                if (($evidence['campaign_general_scope_approved'] ?? false) !== true) {
                    throw new CampaignSendDenied('campaign_general_scope_approval_required');
                }
                $this->reference($evidence['canary_only_reference_exception_reference'] ?? null);
                $this->canaryEvidence($live);
                // Entrega de fase auditada: el canario ya aceptado no conserva una
                // autoridad caducada capaz de revocar el permiso GENERAL sucesor.
                $canaries = DB::table(self::AUTH)->where('offer_id', $a->offer_id)->where('part', 'canary')->whereIn('status', ['prepared', 'approved'])->lockForUpdate()->get();
                foreach ($canaries as $canary) {
                    DB::table(self::AUTH)->where('id', $canary->id)->update(['status' => 'revoked', 'revoked_at' => $this->sql($this->now()),
                        'revocation_reason' => 'campaign_canary_phase_completed', 'updated_at' => $this->sql($this->now())]);
                    $this->event((int) $canary->id, 'canary_phase_completed', (int) $by->id, ['successor_uuid' => $a->uuid]);
                }
            }
            DB::table(self::AUTH)->where('id', $a->id)->where('status', 'prepared')->update(['status' => 'approved', 'approved_by_admin_id' => $by->id, 'approved_by_identity_id' => $person['identityId'],
                'approval_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'approved_at' => $this->sql($this->now()), 'updated_at' => $this->sql($this->now())]);
            $this->event((int) $a->id, 'send_approved', (int) $by->id, ['part' => $a->part, 'scope_hash' => $scope === [] ? null : $a->scope_hash]);

            return $this->dto(DB::table(self::AUTH)->find($a->id));
        }, 3));
    }

    public function status(): array
    {
        return ['enabled' => $this->enabled(), 'schema' => $this->available(), 'authorizations' => $this->available() ? DB::table(self::AUTH)->orderBy('id')->get()->map(fn ($a) => $this->dto($a))->all() : []];
    }

    public function requiresJob(string $uuid): bool
    {
        try {
            if (Schema::hasTable(self::CLAIMS) && DB::table(self::CLAIMS)->where('job_uuid', $uuid)->exists()) {
                return true;
            }
            $content = DB::table('outreach_jobs as j')->join('ultron_studio_strategy_versions as v', 'v.id', '=', 'j.strategy_version_id')->where('j.uuid', $uuid)->value('v.content_json');
            if (is_string($content) && ($this->decode($content)['trigger']['event'] ?? null) === OutreachCatalog::DATED_CAMPAIGN_EVENT) {
                return true;
            }

            return app(ApprovedOfferAuthorization::class)->requiresJob($uuid);
        } catch (Throwable) {
            return true;
        }
    }

    public function requiresMessage(MarketingMessage $message): bool
    {
        try {
            if (Schema::hasTable(self::CLAIMS) && DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->exists()) {
                return true;
            }
            if (is_string($message->correlation_id) && Str::isUuid($message->correlation_id) && $this->requiresJob($message->correlation_id)) {
                return true;
            }

            return app(ApprovedOfferAuthorization::class)->requiresMessage($message);
        } catch (Throwable) {
            return true;
        }
    }

    public function allowsPlanning(LiveStrategy $live, SubjectFacts $subject, string $channel, DateTimeImmutable $now): bool
    {
        try {
            if ($channel !== 'whatsapp_template' || ! $subject->resolved()) {
                return false;
            }
            [$a] = $this->active($live, $now);
            $member = (int) substr((string) $subject->canonicalKey, 2);
            if (app(DatedCampaignSource::class)->reasonForLive($live, $subject, $now, 'live') !== null) {
                return false;
            }

            return DB::table(self::TARGETS)->where('authorization_id', $a->id)->where('member_id', $member)->exists()
                && ! DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->where('member_id', $member)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public function allowsJob(string $uuid, ?string $to = null, ?DateTimeImmutable $now = null): bool
    {
        try {
            $this->job($uuid, $to, $now ?? $this->now());

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function allowsMessage(MarketingMessage $message, string $to): bool
    {
        try {
            $claim = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->first();
            if (! $claim || ! in_array($claim->state, ['reserved', 'in_flight'], true)) {
                return false;
            }
            $this->job($claim->job_uuid, $to, $this->now());
            $stored = $message->fresh();

            return $stored !== null && $claim->payload_hash === $this->payloadHash($message) && $claim->payload_hash === $this->payloadHash($stored)
                && app(ApprovedOfferAuthorization::class)->jobRefusal($claim->job_uuid, $stored) === null;
        } catch (Throwable) {
            return false;
        }
    }

    public function bindMessage(string $jobUuid, MarketingMessage $message, string $to): bool
    {
        try {
            return app(CanaryAuthorization::class)->withEmergencyFence(fn () => DB::transaction(function () use ($jobUuid, $message, $to) {
                [$a,$target] = $this->job($jobUuid, $to, $this->now());
                $a = DB::table(self::AUTH)->where('id', $a->id)->lockForUpdate()->first();
                $this->job($jobUuid, $to, $this->now());
                if ($message->correlation_id !== $jobUuid || data_get($message->metadata, 'outreach_job_uuid') !== $jobUuid || data_get($message->metadata, 'kind') !== 'outreach_template'
                    || $message->direction !== 'outbound' || $message->sender_type !== MarketingMessage::SENDER_AI
                    || (int) DB::table('marketing_conversations')->where('id', $message->conversation_id)->value('lead_id') !== (int) $target->lead_id
                    || app(ApprovedOfferAuthorization::class)->jobRefusal($jobUuid, $message) !== null) {
                    throw new CampaignSendDenied('campaign_payload_unbound');
                }
                $hash = $this->payloadHash($message);
                $existing = DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->where(function ($q) use ($target, $jobUuid, $message) {
                    $q->where('member_id', $target->member_id)->orWhere('phone_ref', $target->phone_ref)->orWhere('job_uuid', $jobUuid)->orWhere('marketing_message_id', $message->id);
                })->first();
                if ($existing) {
                    return $existing->job_uuid === $jobUuid && (int) $existing->marketing_message_id === (int) $message->id && $existing->payload_hash === $hash;
                }
                $total = DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->count();
                $units = (int) $a->reserved_units;
                if ($total >= (int) $a->max_units || $units >= (int) $a->max_units || ($total + 1) * self::COST > (int) $a->budget_micros) {
                    throw new CampaignSendDenied('campaign_budget_exhausted');
                }
                DB::table(self::CLAIMS)->insert(['authorization_id' => $a->id, 'target_id' => $target->id, 'campaign_key' => self::KEY, 'member_id' => $target->member_id,
                    'phone_ref' => $target->phone_ref, 'job_uuid' => $jobUuid, 'marketing_message_id' => $message->id, 'payload_hash' => $hash, 'state' => 'reserved', 'cost_micros' => self::COST,
                    'created_at' => $this->sql($this->now()), 'updated_at' => $this->sql($this->now())]);
                DB::table(self::AUTH)->where('id', $a->id)->update(['reserved_units' => $units + 1, 'reserved_micros' => ($units + 1) * self::COST, 'updated_at' => $this->sql($this->now())]);
                $this->event((int) $a->id, 'slot_reserved', null, ['member_id' => (int) $target->member_id, 'message_id' => (int) $message->id]);

                return true;
            }, 3));
        } catch (Throwable) {
            return false;
        }
    }

    /** Receipt durable primero: reparar Inbox tras crash no requiere otro HTTP ni permiso vigente. */
    public function acceptedReceipt(MarketingMessage $message): ?string
    {
        if (! Schema::hasTable(self::CLAIMS)) {
            return null;
        }
        $c = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->where('state', 'accepted')->first();

        return $c && $c->payload_hash === $this->payloadHash($message) && is_string($c->provider_message_id) && $c->provider_message_id !== '' ? $c->provider_message_id : null;
    }

    /** Un crash tras marcar in_flight nunca acredita que el proveedor rechazó el mensaje. */
    public function recoverUncertainDelivery(MarketingMessage $message): bool
    {
        if (! Schema::hasTable(self::CLAIMS)) {
            return false;
        }

        return app(CanaryAuthorization::class)->withEmergencyFence(function () use ($message): bool {
            $claim = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->first();
            if (! $claim || ! in_array($claim->state, ['in_flight', 'unknown', 'accepted'], true)) {
                return false;
            }
            if ($claim->state === 'accepted' && $this->acceptedReceipt($message) !== null) {
                return false;
            }
            if ($claim->state === 'in_flight') {
                $this->settle($claim, 'unknown', null);
            }
            $this->requestEmergency('campaign_delivery_ambiguous');

            return true;
        });
    }

    public function withHttpFence(MarketingMessage $message, string $to, Closure $send): array
    {
        return app(CanaryAuthorization::class)->withEmergencyFence(function () use ($message, $to, $send) {
            if ($this->recoverUncertainDelivery($message)) {
                throw new CampaignSendDenied('campaign_delivery_ambiguous');
            }
            $claim = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->first();
            if (! $claim || ! $this->allowsMessage($message, $to) || $claim->state !== 'reserved') {
                $this->requestEmergency('campaign_send_guard_denied');
                throw new CampaignSendDenied;
            }
            $job = DB::table('outreach_jobs')->where('uuid', $claim->job_uuid)->first();
            $safety = app(WhatsappRetrySafety::class);
            $refusal = $job->status === 'dispatching' ? $safety->beforeFirst($claim->job_uuid, $to, $this->now()) : $safety->refusal($claim->job_uuid, (int) $message->id, $to, $this->now());
            if ($refusal !== null) {
                $this->requestEmergency($refusal);
                throw new CampaignSendDenied($refusal);
            }
            $changed = DB::table(self::CLAIMS)->where('id', $claim->id)->where('state', 'reserved')->update(['state' => 'in_flight', 'updated_at' => $this->sql($this->now())]);
            if ($changed !== 1) {
                throw new CampaignSendDenied('campaign_claim_consumed');
            }
            try {
                $result = $send();
            } catch (Throwable) {
                $this->settle($claim, 'unknown', null);
                $this->requestEmergency('campaign_delivery_ambiguous');
                throw new CampaignSendDenied('campaign_delivery_ambiguous');
            }
            if (! is_array($result) || ! is_bool($result['ok'] ?? null) || ($result['reason'] ?? null) === 'transport_error' || (($result['ok'] ?? false) === true && empty($result['message_id']))) {
                $this->settle($claim, 'unknown', null);
                $this->requestEmergency('campaign_delivery_ambiguous');
                throw new CampaignSendDenied('campaign_delivery_ambiguous');
            }
            if ($result['ok'] === true && is_string($result['message_id'])) {
                $this->settle($claim, 'accepted', $result['message_id']);
            } elseif (($result['message_id'] ?? null) === null && ((int) ($result['http_status'] ?? 0) === 429 || in_array((int) ($result['error_code'] ?? 0), [429, 130429, 131056], true))) {
                $this->settle($claim, 'reserved', null);
            } else {
                $this->settle($claim, 'rejected', null);
                $this->requestEmergency('campaign_delivery_rejected');
            }

            return $result;
        });
    }

    /** Publica intención ANTES de esperar el fence. No depende de la bandera ni de tablas auxiliares. */
    public function requestEmergency(string $reason, ?int $actor = null, ?int $offerId = null): int
    {
        if (! Schema::hasTable(self::AUTH)) {
            return 0;
        }

        return DB::transaction(function () use ($reason, $actor, $offerId) {
            $q = DB::table(self::AUTH)->whereIn('status', ['prepared', 'approved']);
            if ($offerId !== null) {
                $q->where('offer_id', $offerId);
            }
            $rows = $q->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $a) {
                DB::table(self::AUTH)->where('id', $a->id)->update(['status' => 'revoked', 'revoked_at' => $this->sql($this->now()), 'revocation_reason' => substr($reason, 0, 100), 'updated_at' => $this->sql($this->now())]);
                if (Schema::hasTable(self::EVENTS)) {
                    $this->event((int) $a->id, 'revoked', $actor, ['reason' => substr($reason, 0, 100)]);
                }
            }

            return count($rows);
        }, 3);
    }

    public function requestEmergencyForOffer(int $offerId, string $reason, ?int $actor = null): int
    {
        return $this->requestEmergency($reason, $actor, $offerId);
    }

    public function requestEmergencyForScope(string $scope, ?string $ref, string $reason, ?int $actor = null): int
    {
        if ($scope === 'global' || ($scope === 'channel' && $ref === 'whatsapp_template')) {
            return $this->requestEmergency($reason, $actor);
        }
        if ($scope !== 'strategy' || ! $ref || ! Schema::hasTable(self::AUTH) || ! Schema::hasTable('outreach_approved_offers')) {
            return 0;
        }
        $ids = DB::table('outreach_approved_offers')->where('strategy_uuid', $ref)->pluck('id');
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->requestEmergency($reason, $actor, (int) $id);
        }

        return $n;
    }

    public function revoke(Admin $by, string $uuid, string $reason): int
    {
        $this->actor($by, 'commercial_automation.stop');
        $this->reference($reason);
        $a = DB::table(self::AUTH)->where('uuid', $uuid)->first();
        if (! $a) {
            throw new CampaignSendDenied('campaign_authorization_missing');
        }
        $count = $this->requestEmergency($reason, (int) $by->id, (int) $a->offer_id);

        return app(CanaryAuthorization::class)->withEmergencyFence(static fn (): int => $count);
    }

    /** Rutas mutadoras la llaman; los allows* permanecen de sólo lectura. */
    public function enforceCohortSafety(): void
    {
        if (! $this->enabled() || ! $this->available()) {
            return;
        }
        foreach (DB::table(self::AUTH)->where('status', 'approved')->get() as $a) {
            try {
                $offer = $this->offer((int) $a->offer_id);
                $live = $this->liveForOffer($offer, $a->part);
                if (! $live) {
                    throw new CampaignSendDenied;
                }
                $this->scopeCurrent($a, $live, $offer, $this->now(), true);
            } catch (Throwable) {
                $this->requestEmergency('campaign_cohort_no_longer_safe', null, (int) $a->offer_id);
            }
        }
    }

    private function active(LiveStrategy $live, DateTimeImmutable $now): array
    {
        if (! $this->enabled() || ! OutreachConfig::isLive() || ! OutreachConfig::whatsappEnabled() || ($this->gate)() !== true) {
            throw new CampaignSendDenied;
        }
        $this->tables();
        $offer = DB::table('outreach_approved_offers')->where('strategy_uuid', $live->strategyUuid)->where('strategy_version_uuid', $live->versionUuid)->where('strategy_content_hash', $live->contentHash)->first();
        if (! $offer) {
            throw new CampaignSendDenied('campaign_offer_unbound');
        }
        $a = DB::table(self::AUTH)->where('offer_id', $offer->id)->where('part', $live->part === 'rest' ? 'general' : $live->part)->where('status', 'approved')->first();
        if (! $a) {
            throw new CampaignSendDenied;
        }
        $this->scopeCurrent($a, $live, $offer, $now, true);

        return [$a, $offer];
    }

    private function job(string $uuid, ?string $to, DateTimeImmutable $now): array
    {
        $job = DB::table('outreach_jobs')->where('uuid', $uuid)->first();
        if (! $job || $job->mode !== 'live' || $job->channel !== 'whatsapp_template' || ! in_array($job->status, ['planned', 'claimed', 'dispatching', 'started'], true)) {
            throw new CampaignSendDenied('campaign_job_unbound');
        }
        $live = app(OutreachPublishedStrategies::class)->liveVersion((int) $job->strategy_version_id, (string) $job->part);
        if (! $live) {
            throw new CampaignSendDenied('campaign_strategy_unavailable');
        }
        [$a,$offer] = $this->active($live, $now);
        $member = (int) substr((string) $job->subject_key, 2);
        $target = DB::table(self::TARGETS)->where('authorization_id', $a->id)->where('member_id', $member)->first();
        if (! $target || $job->subject_key !== 'm:'.$member) {
            throw new CampaignSendDenied('campaign_target_unbound');
        }
        if ($to !== null) {
            $normal = PhoneKey::normalize($to);
            $phone = PhoneRef::withKey((string) $normal, SubjectRef::appKey());
            if (! $normal || ! hash_equals($target->phone_ref, $phone)) {
                throw new CampaignSendDenied('campaign_phone_changed');
            }
        }
        $other = DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->where(function ($q) use ($member, $target) {
            $q->where('member_id', $member)->orWhere('phone_ref', $target->phone_ref);
        })->first();
        if ($other && $other->job_uuid !== $uuid) {
            throw new CampaignSendDenied('campaign_target_already_consumed');
        }
        if ($other && in_array($other->state, ['accepted', 'unknown', 'rejected'], true)) {
            throw new CampaignSendDenied('campaign_claim_consumed');
        }
        $snapshot = (new BatchSnapshotBuilder)->build([$job->subject_key], $now, CoreProjection::selectionFor(['facts' => ['membership.active', 'membership.frozen']]));
        if (app(DatedCampaignSource::class)->reasonForLive($live, $snapshot->subject($job->subject_key), $now, 'live') !== null) {
            throw new CampaignSendDenied('campaign_source_scope_changed');
        }
        if (DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->where('state', 'unknown')->exists()
            || DB::table(self::CLAIMS)->where('campaign_key', self::KEY)->where('state', 'in_flight')->where('job_uuid', '<>', $uuid)->exists()) {
            throw new CampaignSendDenied('campaign_delivery_ambiguous');
        }
        if (app(ApprovedOfferAuthorization::class)->jobRefusal($uuid) !== null) {
            throw new CampaignSendDenied('campaign_offer_denied');
        }

        return [$a, $target, $live, $offer];
    }

    public function jobUuidForMessage(MarketingMessage $message): ?string
    {
        if (Schema::hasTable(self::CLAIMS)) {
            $uuid = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->value('job_uuid');
            if (is_string($uuid)) {
                return $uuid;
            }
        }

        return is_string($message->correlation_id) && Str::isUuid($message->correlation_id) ? $message->correlation_id : null;
    }

    private function scopeCurrent(object $a, LiveStrategy $live, object $offer, DateTimeImmutable $now, bool $runtime): void
    {
        $scope = $this->decode($a->scope_json);
        if (! hash_equals($a->scope_hash, $this->hash($scope)) || $a->campaign_key !== self::KEY || $a->status === 'revoked'
            || $this->instant($a->expires_at) <= $now || $this->instant($a->not_before) > $now
            || $offer->uuid !== ($scope['offer_uuid'] ?? null) || $offer->terms_hash !== ($scope['terms_hash'] ?? null) || $offer->content_hash !== ($scope['content_hash'] ?? null)
            || $live->strategyUuid !== ($scope['strategy_uuid'] ?? null) || $live->versionUuid !== ($scope['strategy_version_uuid'] ?? null) || $live->contentHash !== ($scope['strategy_hash'] ?? null)
            || ($runtime && $a->part !== ($live->part === 'rest' ? 'general' : $live->part)) || $live->purpose !== 'commercial' || ! $live->chainReadable() || $live->paused()
            || $live->triggerEvent() !== OutreachCatalog::DATED_CAMPAIGN_EVENT
            || ! app(ApprovedOfferAuthorization::class)->permitsStrategy($live, $scope['template_uuid'], $scope['template_hash'])) {
            throw new CampaignSendDenied('campaign_scope_changed');
        }
        if ($this->general() !== $scope['general'] || $scope['general']['paused'] !== true || $scope['general']['scope'] !== 'general'
            || app(UltronAbortLatch::class)->engaged() || config('commercial.autonomy_enabled') === true) {
            throw new CampaignSendDenied('campaign_emergency_or_general_changed');
        }
        $brakes = OutreachStop::ladderBrakes(app(OutreachStop::class)->openScopes(), $live->strategyUuid, 'whatsapp_template');
        if (in_array(true, $brakes, true)) {
            throw new CampaignSendDenied('campaign_emergency_active');
        }
        $creator = Admin::find($a->prepared_by_admin_id);
        if (! $creator || ! $creator->isActive() || ($this->actor($creator, 'ultron.strategies_edit')['identityId'] ?? null) !== (int) $a->prepared_by_identity_id) {
            throw new CampaignSendDenied('campaign_approval_identity_changed');
        }
        if ($runtime) {
            $approver = $a->approved_by_admin_id ? Admin::find($a->approved_by_admin_id) : null;
            if (! $approver || (int) ($this->actor($approver, 'ultron.strategies_publish')['identityId'] ?? 0) !== (int) $a->approved_by_identity_id) {
                throw new CampaignSendDenied('campaign_approval_identity_changed');
            }
            $this->actor($approver, 'ultron.canary_authorize');
            if (OutreachConfig::whatsappPriceMicros('marketing') !== self::COST || OutreachConfig::whatsappDailyCap() < 1 || OutreachConfig::whatsappDailyCap() > (int) $a->daily_cap
                || OutreachConfig::whatsappDailyBudgetMicros() < self::COST || OutreachConfig::whatsappDailyBudgetMicros() > (int) $a->budget_micros) {
                throw new CampaignSendDenied('campaign_budget_configuration_changed');
            }
        }
        $pins = $this->targetPins($live, $scope['members'], $offer, $now, $a->part === 'canary');
        if ($pins !== $scope['targets']) {
            throw new CampaignSendDenied('campaign_target_changed');
        }
        $stored = DB::table(self::TARGETS)->where('authorization_id', $a->id)->orderBy('member_id')->get(['member_id', 'lead_id', 'phone_ref', 'consent_uuid'])->map(fn ($r): array => ['member_id' => (int) $r->member_id, 'lead_id' => (int) $r->lead_id, 'phone_ref' => $r->phone_ref, 'consent_uuid' => $r->consent_uuid])->all();
        if ($stored !== $pins) {
            throw new CampaignSendDenied('campaign_target_changed');
        }
        if ($runtime && $a->part === 'general') {
            $approval = $this->decode($a->approval_evidence);
            if (($approval['campaign_general_scope_approved'] ?? false) !== true) {
                throw new CampaignSendDenied('campaign_general_scope_approval_required');
            }
            $this->reference($approval['canary_only_reference_exception_reference'] ?? null);
            $this->canaryEvidence($live);
        }
    }

    private function targetPins(LiveStrategy $live, array $members, object $offer, DateTimeImmutable $now, bool $requireActiveCanary = false): array
    {
        $terms = $this->decode($offer->terms_json);
        $campaign = $terms['campaign'] ?? [];
        $cohort = $campaign['cohort_member_ids'] ?? null;
        if (! is_array($cohort) || array_diff($members, $cohort) !== []) {
            throw new CampaignSendDenied('campaign_outside_approved_cohort');
        }
        $history = (new HistoricalPaidPlanAudience)->read([15, 22], $now);
        $paid = array_column($history['subjects'], 'canonical_member_id');
        if (array_diff($members, $paid) !== []) {
            throw new CampaignSendDenied('campaign_history_changed');
        }
        $keys = array_map(static fn (int $id): string => 'm:'.$id, $members);
        $snapshot = (new BatchSnapshotBuilder)->build($keys, $now, CoreProjection::selectionFor(['facts' => ['membership.active', 'membership.frozen'], 'events' => ['human_requested', 'complaint']]));
        $out = [];
        foreach ($members as $id) {
            $subject = $snapshot->subject('m:'.$id);
            if (! $subject || ! $subject->resolved() || $subject->canonicalKey !== 'm:'.$id || $subject->fact('subject.is_minor') !== false
                || $subject->fact('subject.has_whatsapp_identity') !== true || $subject->phoneRef === null || $subject->fact('conversation.human_in_control') !== false) {
                throw new CampaignSendDenied('campaign_identity_or_adult_unverified');
            }
            if ($requireActiveCanary && $subject->policy('canary.whatsapp') !== true) {
                throw new CampaignSendDenied('campaign_canary_not_active');
            }
            foreach (['lead.consent_denied', 'lead.commercial_opt_out', 'lead.do_not_contact', 'lead.do_not_contact_sibling'] as $negative) {
                if ($subject->policy($negative) !== false) {
                    throw new CampaignSendDenied('campaign_cohort_opted_out');
                }
            }
            if ((app(OfferConsentAuthorization::class)->decision($live, $subject)['consent'] ?? null) !== 'granted') {
                throw new CampaignSendDenied('campaign_offer_consent_missing');
            }
            $person = (new SubjectResolver)->forKeys(['m:'.$id])['m:'.$id] ?? null;
            $legal = OutreachConsentConfig::legalText('commercial', OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
            if (! $person || ! $legal) {
                throw new CampaignSendDenied('campaign_offer_consent_missing');
            }
            $read = OutreachConsentFacts::read(['p' => OutreachConsentFacts::keysOf($person)], ['p' => $subject->phoneRefs ?? []], $legal);
            $grant = $read['own']['p']['commercial'] ?? null;
            $grantUuid = ($grant['kind'] ?? null) === 'granted' ? DB::table('outreach_consents')->where('id', $grant['id'])->value('uuid') : null;
            if (! is_string($grantUuid) || ($grant['phone_ref'] ?? null) !== $subject->phoneRef) {
                throw new CampaignSendDenied('campaign_offer_consent_missing');
            }
            $facts = CoreProjection::snapshot($subject, $live->strategyUuid);
            if (LadderInputBuilder::humanRequestedRecently($facts->events, $now) !== false || LadderInputBuilder::complaintRecently($facts->events, $now, 'commercial') !== false) {
                throw new CampaignSendDenied('campaign_cohort_handoff_or_complaint');
            }
            $wanted = $campaign['audience_membership_status'] ?? null;
            $active = $subject->fact('membership.active');
            if (! in_array($wanted, ['all', 'active', 'inactive'], true) || ($wanted === 'active' && $active !== true) || ($wanted === 'inactive' && $active !== false)) {
                throw new CampaignSendDenied('campaign_membership_scope_changed');
            }
            $destinations = DB::table('outreach_whatsapp_destinations')->where('member_id', $id)->get();
            if (count($destinations) !== 1) {
                throw new CampaignSendDenied('campaign_destination_ambiguous');
            }
            $destination = $destinations[0];
            $lead = DB::table('marketing_leads')->where('id', $destination->lead_id)->first();
            if (! $lead || (int) $lead->member_id !== $id || $lead->channel !== 'whatsapp' || $destination->revoked_at !== null || $destination->phone_ref !== $subject->phoneRef
                || ! WhatsappDestination::hasPreparationProof($destination)
                || WhatsappDestination::hasUnresolvedAcknowledgement($destination)) {
                throw new CampaignSendDenied('campaign_destination_changed');
            }
            $out[] = ['member_id' => $id, 'lead_id' => (int) $lead->id, 'phone_ref' => $subject->phoneRef, 'consent_uuid' => $grantUuid];
        }

        return $out;
    }

    private function offer(int $id): object
    {
        if (app(ApprovedOfferAuthorization::class)->readOffer($id, true) === null) {
            throw new CampaignSendDenied('campaign_approved_offer_missing');
        }
        $offer = DB::table('outreach_approved_offers')->where('id', $id)->where('status', 'approved')->first();
        if (! $offer || $offer->offer_type !== 'TOTAL_ACCESS_2_WEEK_FREE_CLASSES' || $offer->source_key !== self::KEY) {
            throw new CampaignSendDenied('campaign_approved_offer_missing');
        }

        return $offer;
    }

    private function liveForOffer(object $offer, string $part): ?LiveStrategy
    {
        $id = DB::table('ultron_studio_strategy_versions')->where('uuid', $offer->strategy_version_uuid)->value('id');
        if (! $id) {
            return null;
        }

        return app(OutreachPublishedStrategies::class)->liveVersion((int) $id, $part === 'general' ? 'rest' : $part)
            ?? ($part === 'general' ? app(OutreachPublishedStrategies::class)->liveVersion((int) $id, 'canary') : null);
    }

    private function canaryEvidence(LiveStrategy $live): void
    {
        $v = StudioStrategyVersion::find($live->versionId);
        if (! $v) {
            throw new CampaignSendDenied('campaign_canary_evidence_missing');
        }
        $r = StudioStrategyEvidence::measure($v)['record'];
        if (($r['observationBasis'] ?? null) !== 'whatsapp_meta_status_recorded' || ($r['hoursOk'] ?? false) !== true || ($r['touches'] ?? 0) < 3
            || ($r['n1After'] ?? 1) !== 0 || ($r['ambiguousOpen'] ?? 1) !== 0 || ($r['optOuts'] ?? 1) !== 0) {
            throw new CampaignSendDenied('campaign_canary_24h_required');
        }
    }

    private function protocol(array $evidence, LiveStrategy $live, object $authorization): void
    {
        $p = $evidence['protocol_acceptance'] ?? null;
        if (! is_array($p) || ($p['strategy_version_uuid'] ?? null) !== $live->versionUuid || ($p['strategy_content_hash'] ?? null) !== $live->contentHash
            || ! is_string($p['document_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $p['document_sha256'])) {
            throw new CampaignSendDenied('campaign_protocol_scope_required');
        }
        foreach (['reference', 'owner_approval_reference', 'independent_approval_reference', 'test_evidence_reference'] as $k) {
            $this->reference($p[$k] ?? null);
        }
        $approved = $this->utcInput($p['approved_at_utc'] ?? null);
        $complete = $this->utcInput($p['shadow_completed_at_utc'] ?? null);
        if ($approved > $this->now() || $complete > $approved) {
            throw new CampaignSendDenied('campaign_protocol_future');
        }
        $first = DB::table('outreach_decisions')->where('strategy_version_id', $live->versionId)->where('mode', 'shadow')->orderBy('id')->value('created_at');
        if (! $first || $complete < $this->instant($first)) {
            throw new CampaignSendDenied('campaign_own_shadow_missing');
        }
        $last = DB::table('outreach_decisions')->where('strategy_version_id', $live->versionId)->where('mode', 'shadow')->where('created_at', '<=', $this->sql($complete))->max('created_at');
        if ((! $last || $complete->getTimestamp() - $this->instant($last)->getTimestamp() > 3600)
            && ! $this->observedSweep($live, $complete->modify('-1 hour'), $complete)) {
            throw new CampaignSendDenied('campaign_shadow_completion_unobserved');
        }
        $members = $authorization->part === 'canary'
            ? DB::table(self::TARGETS)->where('authorization_id', $authorization->id)->pluck('member_id')->all()
            : DB::table(self::CLAIMS.' as c')->join(self::AUTH.' as a', 'a.id', '=', 'c.authorization_id')->where('a.offer_id', $authorization->offer_id)->where('a.part', 'canary')->where('c.state', 'accepted')->pluck('c.member_id')->all();
        if (count(array_unique($members)) !== 3) {
            throw new CampaignSendDenied('campaign_shadow_three_canaries_required');
        }
        foreach ($members as $member) {
            $simulated = DB::table('outreach_jobs as j')->join('outreach_outcomes as o', 'o.job_id', '=', 'j.id')
                ->where('j.strategy_version_id', $live->versionId)->where('j.content_hash', $live->contentHash)->where('j.subject_key', 'm:'.$member)
                ->where('j.mode', 'shadow')->where('j.channel', 'simulated')->where('j.status', 'simulated')
                ->where('o.outcome', 'not_attempted')->where('o.source', 'simulated')->where('o.deterministic', true)
                ->where('o.created_at', '<=', $this->sql($complete))->exists();
            if (! $simulated) {
                throw new CampaignSendDenied('campaign_own_shadow_simulation_missing');
            }
        }
        if (($p['route'] ?? null) === 'ordinary') {
            if ($complete->getTimestamp() - $this->instant($first)->getTimestamp() < 86400) {
                throw new CampaignSendDenied('campaign_own_shadow_24h_required');
            }
        } elseif (($p['route'] ?? null) === 'formally_approved_exception') {
            $this->reference($p['risk_acceptance_reference'] ?? null);
            $this->reference($p['boundary_evidence_reference'] ?? null);
            $close = $this->utcInput($p['friday_close_observed_at_utc'] ?? null);
            $open = $this->utcInput($p['saturday_open_observed_at_utc'] ?? null);
            $zone = new DateTimeZone('America/Bogota');
            if ($this->instant($first) >= new DateTimeImmutable('2026-12-11T17:00:00-05:00')
                || $close->setTimezone($zone)->format('Y-m-d') !== '2026-12-11' || ($close->setTimezone($zone)->format('H:i:s') < '17:00:00' || $close->setTimezone($zone)->format('H:i:s') >= '18:00:00')
                || $open->setTimezone($zone)->format('Y-m-d') !== '2026-12-12' || ($open->setTimezone($zone)->format('H:i:s') < '10:00:00' || $open->setTimezone($zone)->format('H:i:s') >= '11:00:00')
                || $this->instant($first) > $close || $close >= $open || $open > $complete) {
                throw new CampaignSendDenied('campaign_boundary_observation_missing');
            }
            foreach ([$close, $open] as $boundary) {
                $end = $boundary->modify('+1 hour');
                if ($end > $complete) {
                    $end = $complete;
                }
                if (! DB::table('outreach_decisions')->where('strategy_version_id', $live->versionId)->where('mode', 'shadow')->where('created_at', '>=', $this->sql($boundary))->where('created_at', '<=', $this->sql($end))->exists()
                    && ! $this->observedSweep($live, $boundary, $end)) {
                    throw new CampaignSendDenied('campaign_boundary_observation_missing');
                }
            }
        } else {
            throw new CampaignSendDenied('campaign_protocol_route_unknown');
        }
    }

    /** Un candidato ya inscrito no genera otra decisión: el sweep completado acredita el ciclo. */
    private function observedSweep(LiveStrategy $live, DateTimeImmutable $from, DateTimeImmutable $until): bool
    {
        return DB::table('outreach_runs')->where('strategy_id', $live->strategyId)->where('trigger_key', $live->trigger()['event'] ?? null)
            ->where('kind', 'sweep')->where('mode', 'shadow')->where('status', 'completed')->whereNull('error_code')
            ->where('started_at', '>=', $this->sql($from))->where('finished_at', '<=', $this->sql($until))->whereNotNull('finished_at')->exists();
    }

    private function general(): array
    {
        $s = DB::table('marketing_agent_settings')->where('id', 1)->first(['paused', 'scope', 'version', 'changed_at', 'operations_version', 'general_activated_at']);
        if (! $s) {
            throw new CampaignSendDenied('campaign_general_unreadable');
        }

        return ['paused' => (bool) $s->paused, 'scope' => $s->scope, 'version' => (int) $s->version, 'changed_at' => $s->changed_at, 'operations_version' => (int) $s->operations_version, 'general_activated_at' => $s->general_activated_at];
    }

    private function settle(object $claim, string $state, ?string $receipt): void
    {
        DB::transaction(function () use ($claim, $state, $receipt) {
            $c = DB::table(self::CLAIMS)->where('id', $claim->id)->lockForUpdate()->first();
            if (! $c || $c->state !== 'in_flight') {
                throw new CampaignSendDenied('campaign_claim_consumed');
            }
            DB::table(self::CLAIMS)->where('id', $c->id)->update(['state' => $state, 'provider_message_id' => $receipt, 'updated_at' => $this->sql($this->now())]);
            $this->event((int) $c->authorization_id, 'delivery_'.$state, null, ['message_id' => (int) $c->marketing_message_id, 'claim_id' => (int) $c->id]);
        }, 3);
    }

    private function payloadHash(MarketingMessage $m): string
    {
        return $this->hash(['kind' => data_get($m->metadata, 'kind'), 'template' => data_get($m->metadata, 'template'), 'body' => $m->body,
            'recipient' => PhoneKey::normalize(data_get($m->metadata, 'recipient')), 'job_uuid' => data_get($m->metadata, 'outreach_job_uuid'), 'correlation_id' => $m->correlation_id,
            'conversation_id' => (int) $m->conversation_id, 'sender_type' => $m->sender_type, 'direction' => $m->direction]);
    }

    private function actor(Admin $by, string $permission): array
    {
        if (! $by->isActive() || ! in_array($permission, CrmPermission::forAdmin($by), true)) {
            throw new CampaignSendDenied('campaign_permission_denied');
        }

        return StudioPersonBindings::personOf((int) $by->id) ?? throw new CampaignSendDenied('campaign_person_binding_required');
    }

    private function available(): bool
    {
        foreach ([self::AUTH, self::TARGETS, self::CLAIMS, self::EVENTS] as $t) {
            if (! Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    private function tables(): void
    {
        if (! $this->available()) {
            throw new CampaignSendDenied('campaign_schema_unavailable');
        }
    }

    private function event(?int $id, string $kind, ?int $actor, array $details): void
    {
        DB::table(self::EVENTS)->insert(['authorization_id' => $id, 'kind' => $kind, 'actor_admin_id' => $actor, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => $this->sql($this->now())]);
    }

    private function dto(object $a): array
    {
        return ['uuid' => $a->uuid, 'part' => $a->part, 'status' => $a->status, 'scope_hash' => $a->scope_hash, 'expires_at' => $a->expires_at, 'max_units' => (int) $a->max_units, 'reserved_units' => (int) $a->reserved_units, 'reserved_micros' => (int) $a->reserved_micros, 'budget_micros' => (int) $a->budget_micros];
    }

    private function reference(mixed $s): void
    {
        if (! is_string($s) || strlen(trim($s)) < 10 || strlen($s) > 300 || preg_match('/[\x00-\x1F\x7F]/', $s)) {
            throw new CampaignSendDenied('campaign_authentic_reference_required');
        }
    }

    private function decode(mixed $v): array
    {
        $v = is_string($v) ? json_decode($v, true, 512, JSON_THROW_ON_ERROR) : $v;
        if (! is_array($v)) {
            throw new CampaignSendDenied('campaign_data_unverifiable');
        }

        return $v;
    }

    private function hash(array $v): string
    {
        $sort = static function (&$x) use (&$sort): void {
            if (is_array($x)) {
                if (! array_is_list($x)) {
                    ksort($x);
                } foreach ($x as &$y) {
                    $sort($y);
                }
            }
        };
        $sort($v);

        return hash('sha256', json_encode($v, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function utcInput(mixed $s): DateTimeImmutable
    {
        if (! is_string($s) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $s)) {
            throw new CampaignSendDenied('campaign_utc_required');
        } $d = new DateTimeImmutable($s);
        if ($d->format('Y-m-d\TH:i:s') !== substr($s, 0, 19)) {
            throw new CampaignSendDenied('campaign_utc_invalid');
        }

        return $d;
    }

    private function instant(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('UTC'));
    }

    private function now(): DateTimeImmutable
    {
        return now()->toDateTimeImmutable()->setTimezone(new DateTimeZone('UTC'));
    }

    private function sql(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
