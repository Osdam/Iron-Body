<?php

namespace App\Services\Outreach\Run\Offers;

use App\Models\Admin;
use App\Models\MarketingMessage;
use App\Models\UltronStudio\StudioMessageTemplate;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Outreach\Core\CanonicalJson;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\DatedCampaignSource;
use App\Services\Outreach\Run\LiveStrategy;
use App\Services\UltronStudio\StudioMessageTemplates;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Services\UltronStudio\StudioStrategyConfig;
use App\Support\Access\CrmPermission;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Business-source R-02 exception only. No method opens Gate, grants LIVE or changes General. */
final class ApprovedOfferAuthorization
{
    public const TABLE = 'outreach_approved_offers';

    public const EVENTS = 'outreach_approved_offer_events';

    public const TYPE = 'TOTAL_ACCESS_2_WEEK_FREE_CLASSES';

    public const SOURCE_KEY = 'total-access-clases-2-semanas-20261214';

    public function enabled(): bool
    {
        return config('outreach_offers.enabled', false) === true;
    }

    public function prepare(Admin $by, string $requestUuid, array $proposal): array
    {
        $person = $this->actor($by, StudioStrategyConfig::EDIT);
        $this->schema();
        if (! Str::isUuid($requestUuid)) {
            throw new ApprovedOfferDenied('approved_offer_request_invalid');
        }
        $proposalHash = CanonicalJson::hash($proposal);
        $previous = DB::table(self::TABLE)->where('request_uuid', strtolower($requestUuid))->first();
        if ($previous) {
            if ((int) $previous->prepared_by_admin_id !== (int) $by->id || $previous->proposal_hash !== $proposalHash) {
                throw new ApprovedOfferDenied('approved_offer_request_reused');
            }

            return $this->dto($previous);
        }
        $now = $this->now();
        $start = $this->publicInstant($proposal['not_before_utc'] ?? null);
        $end = $this->publicInstant($proposal['expires_at_utc'] ?? null);
        if ($end <= max($start, $now)) {
            throw new ApprovedOfferDenied('approved_offer_validity_invalid');
        }
        $this->reference($proposal['source_reference'] ?? null);
        $this->reference($proposal['content_reference'] ?? null);
        $terms = $this->terms($proposal['terms'] ?? null, $now);
        $content = StudioMessageTemplates::offerProposalContent($proposal['content'] ?? null);
        if ($content['canonical'] === null) {
            throw new ApprovedOfferDenied('approved_offer_content_invalid');
        }
        $termsJson = CanonicalJson::encode($terms);
        $evidence = ['source_reference' => $proposal['source_reference'], 'content_reference' => $proposal['content_reference']];

        return app(CanaryAuthorization::class)->withEmergencyFence(function () use ($by, $person, $requestUuid, $termsJson, $content, $start, $end, $evidence, $now, $proposalHash): array {
            return DB::transaction(function () use ($by, $person, $requestUuid, $termsJson, $content, $start, $end, $evidence, $now, $proposalHash): array {
                $old = DB::table(self::TABLE)->where('request_uuid', strtolower($requestUuid))->first();
                if ($old) {
                    if ((int) $old->prepared_by_admin_id !== (int) $by->id || $old->proposal_hash !== $proposalHash) {
                        throw new ApprovedOfferDenied('approved_offer_request_reused');
                    }

                    return $this->dto($old);
                }
                $revision = (int) DB::table(self::TABLE)->where('source_key', self::SOURCE_KEY)->max('source_version') + 1;
                $id = DB::table(self::TABLE)->insertGetId([
                    'uuid' => strtolower((string) Str::uuid()), 'request_uuid' => strtolower($requestUuid), 'source_key' => self::SOURCE_KEY, 'source_version' => $revision, 'proposal_hash' => $proposalHash,
                    'offer_type' => self::TYPE, 'terms_json' => $termsJson, 'terms_hash' => hash('sha256', $termsJson),
                    'content_json' => $content['json'], 'content_hash' => $content['hash'], 'not_before' => $this->sql($start), 'expires_at' => $this->sql($end),
                    'status' => 'prepared', 'prepared_by_admin_id' => $by->id, 'prepared_by_identity_id' => $person['identityId'],
                    'preparation_evidence' => CanonicalJson::encode($evidence), 'created_at' => $this->sql($now), 'updated_at' => $this->sql($now),
                ]);
                $this->event($id, 'prepared', (int) $by->id, ['terms_hash' => hash('sha256', $termsJson), 'content_hash' => $content['hash']]);

                return $this->dto(DB::table(self::TABLE)->where('id', $id)->first());
            });
        });
    }

    public function approve(Admin $by, string $uuid, array $evidence): array
    {
        $person = $this->actor($by, StudioStrategyConfig::APPROVE);
        foreach (['owner_reference', 'commercial_text_reference', 'independent_review_reference', 'conditions_reference'] as $key) {
            $this->reference($evidence[$key] ?? null);
        }
        if (($evidence['conditions_and_text_approved'] ?? null) !== true) {
            throw new ApprovedOfferDenied('approved_offer_approval_required');
        }
        $this->schema();

        return app(CanaryAuthorization::class)->withEmergencyFence(function () use ($by, $person, $uuid, $evidence): array {
            return DB::transaction(function () use ($by, $person, $uuid, $evidence): array {
                $row = DB::table(self::TABLE)->where('uuid', $uuid)->lockForUpdate()->first();
                if (! $row) {
                    throw new ApprovedOfferDenied('approved_offer_missing');
                }
                $this->assertIntegrity($row, false);
                if ((int) $row->prepared_by_admin_id === (int) $by->id || (int) $row->prepared_by_identity_id === (int) $person['identityId']) {
                    throw new ApprovedOfferDenied('approved_offer_four_eyes_required');
                }
                if ($row->status === 'approved' && (int) $row->approved_by_admin_id === (int) $by->id && CanonicalJson::hash($this->decode($row->approval_evidence)) === CanonicalJson::hash($evidence)) {
                    return $this->dto($row);
                }
                if ($row->status !== 'prepared') {
                    throw new ApprovedOfferDenied('approved_offer_invalid_transition');
                }
                if (DB::table(self::TABLE)->where('source_key', self::SOURCE_KEY)->where('status', 'approved')->where('id', '<>', $row->id)->exists()) {
                    throw new ApprovedOfferDenied('approved_offer_revoke_previous_revision_first');
                }
                DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'approved', 'approved_by_admin_id' => $by->id, 'approved_by_identity_id' => $person['identityId'], 'approval_evidence' => CanonicalJson::encode($evidence), 'approved_at' => $this->sql($this->now()), 'updated_at' => $this->sql($this->now())]);
                $this->event((int) $row->id, 'approved', (int) $by->id, ['terms_hash' => $row->terms_hash, 'content_hash' => $row->content_hash]);

                return $this->dto(DB::table(self::TABLE)->where('id', $row->id)->first());
            });
        });
    }

    public function bindTemplate(StudioMessageTemplate $template): void
    {
        if (! in_array(StudioMessageTemplates::R02_DISCOUNT, StudioMessageTemplates::violationsOf($this->decode($template->content_json)), true)) {
            return;
        }
        $row = $this->rowForContent((string) $template->channel, (string) $template->purpose, $this->decode($template->content_json));
        if ($row) {
            $row = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $this->assertIntegrity($row, true);
        }
        if (! $row || ($row->template_uuid !== null && $row->template_uuid !== $template->uuid)) {
            throw new ApprovedOfferDenied('approved_offer_template_binding_denied');
        }
        DB::table(self::TABLE)->where('id', $row->id)->whereNull('template_uuid')->update(['template_uuid' => $template->uuid, 'template_hash' => $template->content_hash, 'updated_at' => $this->sql($this->now())]);
        $this->event((int) $row->id, 'template_bound', null, ['template_uuid' => $template->uuid, 'template_hash' => $template->content_hash]);
    }

    /** Called inside the template review transaction, source row before template rows. */
    public function assertTemplateForApproval(StudioMessageTemplate $template): void
    {
        $content = $this->decode($template->content_json);
        if (! in_array(StudioMessageTemplates::R02_DISCOUNT, StudioMessageTemplates::violationsOf($content), true)) {
            return;
        }
        $row = $this->rowForContent((string) $template->channel, (string) $template->purpose, $content);
        $row = $row ? DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first() : null;
        if (! $row) {
            throw new ApprovedOfferDenied('approved_offer_unavailable');
        }
        $this->assertIntegrity($row, true);
        if ($row->template_uuid !== $template->uuid || $row->template_hash !== $template->content_hash) {
            throw new ApprovedOfferDenied('approved_offer_template_binding_denied');
        }
    }

    public function bindStrategy(Admin $by, string $uuid, string $versionUuid): array
    {
        $this->actor($by, StudioStrategyConfig::EDIT);
        $this->schema();

        return app(CanaryAuthorization::class)->withEmergencyFence(function () use ($by, $uuid, $versionUuid): array {
            return DB::transaction(function () use ($by, $uuid, $versionUuid): array {
                $row = DB::table(self::TABLE)->where('uuid', $uuid)->lockForUpdate()->first();
                if (! $row) {
                    throw new ApprovedOfferDenied('approved_offer_missing');
                }
                $this->assertIntegrity($row, true);
                $v = DB::table('ultron_studio_strategy_versions as v')->join('ultron_studio_strategies as s', 's.id', '=', 'v.strategy_id')->where('v.uuid', $versionUuid)->first(['v.*', 's.uuid as strategy_uuid']);
                $content = $v ? $this->decode($v->content_json) : [];
                $refs = array_column((array) ($content['sequence'] ?? []), 'templates');
                $matching = array_filter($refs, fn ($refs): bool => ($refs['whatsapp_template']['uuid'] ?? null) === $row->template_uuid && ($refs['whatsapp_template']['hash'] ?? null) === $row->template_hash);
                if (! $v || ! hash_equals($v->content_hash, hash('sha256', $v->content_json)) || ($content['purpose'] ?? null) !== 'commercial' || ($content['trigger']['event'] ?? null) !== 'campaign.scheduled_paid_plan_cohort' || ($content['trigger']['params']['offer_id'] ?? null) !== (int) $row->id || count($refs) !== 1 || count($matching) !== 1 || ($content['canary']['channel'] ?? null) !== 'whatsapp' || ($content['limits']['maxTouches'] ?? null) !== 1 || ($content['sequence'][0]['channels'] ?? null) !== ['whatsapp_template'] || array_keys($refs[0] ?? []) !== ['whatsapp_template']) {
                    throw new ApprovedOfferDenied('approved_offer_strategy_binding_denied');
                }
                if ($row->strategy_version_uuid !== null && ($row->strategy_version_uuid !== $versionUuid || $row->strategy_content_hash !== $v->content_hash)) {
                    throw new ApprovedOfferDenied('approved_offer_binding_immutable');
                }
                if ($row->strategy_version_uuid === null) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['strategy_uuid' => $v->strategy_uuid, 'strategy_version_uuid' => $v->uuid, 'strategy_content_hash' => $v->content_hash, 'updated_at' => $this->sql($this->now())]);
                    $this->event((int) $row->id, 'strategy_bound', (int) $by->id, ['strategy_uuid' => $v->strategy_uuid, 'version_uuid' => $v->uuid, 'content_hash' => $v->content_hash]);
                }

                return $this->dto(DB::table(self::TABLE)->where('id', $row->id)->first());
            });
        });
    }

    public function revoke(Admin $by, string $uuid, string $reason): array
    {
        $this->actor($by, 'commercial_automation.stop');
        $this->reference($reason);
        $this->schema();
        // Publish the terminal decision BEFORE waiting for an in-flight HTTP.
        DB::transaction(function () use ($by, $uuid, $reason): void {
            $row = DB::table(self::TABLE)->where('uuid', $uuid)->lockForUpdate()->first();
            if (! $row) {
                throw new ApprovedOfferDenied('approved_offer_missing');
            }
            if ($row->status !== 'revoked') {
                DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'revoked', 'revoked_at' => $this->sql($this->now()), 'revocation_reason' => $reason, 'updated_at' => $this->sql($this->now())]);
                $this->event((int) $row->id, 'revoked', (int) $by->id, ['reason' => $reason]);
            }
        });

        return app(CanaryAuthorization::class)->withEmergencyFence(fn (): array => $this->readByUuid($uuid, false) ?? throw new ApprovedOfferDenied);
    }

    public function readOffer(int $id, bool $approvedOnly = false): ?array
    {
        try {
            if (($approvedOnly && ! $this->enabled()) || ! Schema::hasTable(self::TABLE)) {
                return null;
            }
            $row = DB::table(self::TABLE)->where('id', $id)->first();
            if (! $row) {
                return null;
            }
            if ($approvedOnly) {
                $this->assertIntegrity($row, true);
            }

            return $this->dto($row);
        } catch (Throwable) {
            return null;
        }
    }

    public function approved(string $uuid): ?array
    {
        return $this->readByUuid($uuid, true);
    }

    public function contextForContent(string $channel, string $purpose, array $raw): ?ApprovedOfferContext
    {
        return ApprovedOfferContext::resolve($this, $channel, $purpose, $raw);
    }

    public function approvedClaimsForContent(string $channel, string $purpose, array $raw): ?array
    {
        try {
            $row = $this->rowForContent($channel, $purpose, $raw);

            return $row ? ['uuid' => $row->uuid, 'contentHash' => $row->content_hash, 'content' => $this->decode($row->content_json)] : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function templateIsOffer(string $uuid): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('template_uuid', $uuid)->exists();
        } catch (Throwable) {
            return true;
        }
    }

    public function violationsForTemplate(string $uuid, string $hash, string $channel, string $purpose, array $content): array
    {
        $context = $this->contextForTemplate($uuid, $hash, $channel, $purpose, $content);
        $violations = StudioMessageTemplates::violationsOf($content, $context);
        if ($context === null && $this->templateIsOffer($uuid)) {
            $violations[] = StudioMessageTemplates::R02_DISCOUNT;
        }
        $violations = array_values(array_unique($violations));
        sort($violations);

        return $violations;
    }

    public function contextForTemplate(string $uuid, string $hash, string $channel, string $purpose, array $raw): ?ApprovedOfferContext
    {
        try {
            $row = $this->rowForContent($channel, $purpose, $raw);
            if (! $row || $row->template_uuid !== $uuid || $row->template_hash !== $hash) {
                return null;
            }

            return $this->contextForContent($channel, $purpose, $raw);
        } catch (Throwable) {
            return null;
        }
    }

    /** Freeze may precede strategy binding; business source and exact template cannot. */
    public function validationRefusal(array $content): ?string
    {
        $isCampaign = ($content['trigger']['event'] ?? null) === 'campaign.scheduled_paid_plan_cohort';
        $usesOffer = false;
        foreach ((array) ($content['sequence'] ?? []) as $step) {
            foreach ((array) ($step['templates'] ?? []) as $ref) {
                $usesOffer = $usesOffer || (is_string($ref['uuid'] ?? null) && $this->templateIsOffer($ref['uuid']));
            }
        }
        if (! $isCampaign && ! $usesOffer) {
            return null;
        }
        $id = $content['trigger']['params']['offer_id'] ?? null;
        $source = is_int($id) ? app(DatedCampaignSource::class)->approved($id) : null;
        $ref = $content['sequence'][0]['templates']['whatsapp_template'] ?? [];
        if (! $isCampaign || $source === null || ($content['purpose'] ?? null) !== 'commercial'
            || count((array) ($content['sequence'] ?? [])) !== 1
            || ($content['sequence'][0]['channels'] ?? null) !== ['whatsapp_template']
            || array_keys($content['sequence'][0]['templates'] ?? []) !== ['whatsapp_template']
            || ($content['canary']['channel'] ?? null) !== 'whatsapp' || ($content['limits']['maxTouches'] ?? null) !== 1
            || ($source['bindings']['templateUuid'] ?? null) !== ($ref['uuid'] ?? null)
            || ($source['bindings']['templateHash'] ?? null) !== ($ref['hash'] ?? null)) {
            return 'approved_offer_unavailable';
        }

        return null;
    }

    public function publicationRefusal(string $strategyUuid, string $versionUuid, string $hash, array $content): ?string
    {
        $reason = $this->validationRefusal($content);
        if ($reason !== null) {
            return $reason;
        }
        try {
            $row = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->where('strategy_version_uuid', $versionUuid)->first() : null;
            if (($content['trigger']['event'] ?? null) !== 'campaign.scheduled_paid_plan_cohort' && $row === null) {
                return null;
            }
            if ($row === null || ! $this->enabled()) {
                return 'approved_offer_binding_changed';
            }
            $this->assertIntegrity($row, true);

            return $row->strategy_uuid === $strategyUuid && $row->strategy_content_hash === $hash && hash_equals($hash, CanonicalJson::hash($content))
                && ($content['trigger']['params']['offer_id'] ?? null) === (int) $row->id ? null : 'approved_offer_binding_changed';
        } catch (Throwable) {
            return 'approved_offer_unverifiable';
        }
    }

    public function permitsStrategy(LiveStrategy $live, string $templateUuid, string $templateHash): bool
    {
        try {
            if (! $this->enabled() || ! Schema::hasTable(self::TABLE)) {
                return false;
            }
            $row = DB::table(self::TABLE)->where('template_uuid', $templateUuid)->first();
            if (! $row) {
                return false;
            }
            $this->assertIntegrity($row, true);

            return $row->template_hash === $templateHash && $row->strategy_uuid === $live->strategyUuid && $row->strategy_version_uuid === $live->versionUuid && $row->strategy_content_hash === $live->contentHash;
        } catch (Throwable) {
            return false;
        }
    }

    /** Persisted binding survives OFF and revocation; it never becomes a generic commercial scope. */
    public function strategyIsOffer(LiveStrategy $live): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('strategy_uuid', $live->strategyUuid)->exists();
        } catch (Throwable) {
            return true;
        }
    }

    public function requiresJob(string $jobUuid): bool
    {
        try {
            if (! Str::isUuid($jobUuid) || ! Schema::hasTable('outreach_jobs') || ! Schema::hasTable('ultron_studio_message_templates')) {
                return false;
            }
            $job = DB::table('outreach_jobs as j')->join('ultron_studio_strategy_versions as v', 'v.id', '=', 'j.strategy_version_id')->leftJoin('ultron_studio_message_templates as t', 't.id', '=', 'j.template_version_id')->where('j.uuid', $jobUuid)->first(['t.uuid as template_uuid', 'v.uuid as version_uuid', 't.content_json']);

            if (! $job) {
                return false;
            }
            if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where(function ($q) use ($job): void {
                $q->where('strategy_version_uuid', $job->version_uuid);
                if ($job->template_uuid !== null) {
                    $q->orWhere('template_uuid', $job->template_uuid);
                }
            })->exists()) {
                return true;
            }

            return $job->content_json !== null && in_array(StudioMessageTemplates::R02_DISCOUNT, StudioMessageTemplates::violationsOf($this->decode($job->content_json)), true);
        } catch (Throwable) {
            return true;
        }
    }

    public function requiresMessage(MarketingMessage $message): bool
    {
        $uuid = app(CampaignSendAuthorization::class)->jobUuidForMessage($message);

        return $uuid !== null && $this->requiresJob($uuid);
    }

    /** Final readonly guard, including the stored resolved body and exact parameter list. */
    public function jobRefusal(string $jobUuid, ?MarketingMessage $message = null): ?string
    {
        if (! $this->requiresJob($jobUuid)) {
            return null;
        }
        try {
            $j = DB::table('outreach_jobs as j')->join('ultron_studio_strategy_versions as v', 'v.id', '=', 'j.strategy_version_id')->join('ultron_studio_strategies as s', 's.id', '=', 'v.strategy_id')->join('ultron_studio_message_templates as t', 't.id', '=', 'j.template_version_id')->where('j.uuid', $jobUuid)->first(['j.*', 'v.uuid as version_uuid', 'v.content_hash as strategy_hash', 's.uuid as strategy_uuid', 't.uuid as template_uuid', 't.content_json', 't.channel as template_channel', 't.purpose as template_purpose', 't.content_hash as current_template_hash']);
            if (! $j || ! $this->enabled() || ! Schema::hasTable(self::TABLE)) {
                return 'approved_offer_unavailable';
            }
            $row = DB::table(self::TABLE)->where('template_uuid', $j->template_uuid)->first();
            if (! $row) {
                return 'approved_offer_unavailable';
            }
            $this->assertIntegrity($row, true);
            if ($row->template_hash !== $j->template_hash || $row->template_hash !== $j->current_template_hash || ! hash_equals($row->content_hash, hash('sha256', $j->content_json)) || $row->strategy_uuid !== $j->strategy_uuid || $row->strategy_version_uuid !== $j->version_uuid || $row->strategy_content_hash !== $j->strategy_hash) {
                return 'approved_offer_binding_changed';
            }
            if ($message !== null) {
                $ctx = $this->contextForTemplate($j->template_uuid, $j->template_hash, $j->template_channel, $j->template_purpose, $this->decode($j->content_json));
                $parameters = data_get($message->metadata, 'template.parameters');
                $content = $this->decode($j->content_json);
                $stored = OutreachTemplateMessage::fromStored($message->metadata, $message->body);
                $leadId = (int) ($message->conversation?->lead_id ?? 0);
                $markers = $leadId > 0 ? app(WhatsappRecipient::class)->markers((string) $j->subject_key, $leadId, ['first_name'], $this->now(), '') : null;
                if (! $ctx || ! $stored || $message->correlation_id !== $jobUuid || data_get($message->metadata, 'outreach_job_uuid') !== $jobUuid
                    || $stored->name !== $content['metaName'] || $stored->language !== $content['language'] || $stored->category !== 'marketing' || $stored->templateHash !== $j->template_hash
                    || ! is_array($parameters) || $parameters !== [($markers['values']['first_name'] ?? null)] || ! $ctx->permitsRendered((string) $message->body, $parameters)) {
                    return 'approved_offer_render_changed';
                }
            }

            return null;
        } catch (Throwable) {
            return 'approved_offer_unverifiable';
        }
    }

    public function status(): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false, 'offers' => []];
        }

        return ['enabled' => true, 'schema' => Schema::hasTable(self::TABLE), 'offers' => Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->orderBy('id')->get()->map(fn ($row): array => $this->dto($row))->all() : []];
    }

    private function rowForContent(string $channel, string $purpose, array $raw): ?object
    {
        if (! $this->enabled() || $channel !== 'whatsapp' || $purpose !== 'commercial' || ! Schema::hasTable(self::TABLE)) {
            return null;
        }
        $content = StudioMessageTemplates::offerProposalContent($raw);
        if ($content['canonical'] === null) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('content_hash', $content['hash'])->where('status', 'approved')->orderByDesc('source_version')->first();
        if ($row) {
            $this->assertIntegrity($row, true);
        }

        return $row;
    }

    private function readByUuid(string $uuid, bool $approvedOnly): ?array
    {
        try {
            if (($approvedOnly && ! $this->enabled()) || ! Schema::hasTable(self::TABLE)) {
                return null;
            }
            $row = DB::table(self::TABLE)->where('uuid', $uuid)->first();
            if (! $row) {
                return null;
            }
            if ($approvedOnly) {
                $this->assertIntegrity($row, true);
            }

            return $this->dto($row);
        } catch (Throwable) {
            return null;
        }
    }

    private function assertIntegrity(object $row, bool $approved): void
    {
        if ($row->offer_type !== self::TYPE || $row->source_key !== self::SOURCE_KEY || $row->terms_hash !== CanonicalJson::hash($this->decode($row->terms_json)) || $row->content_hash !== CanonicalJson::hash($this->decode($row->content_json)) || $this->instant($row->expires_at) <= $this->now()) {
            throw new ApprovedOfferDenied('approved_offer_scope_changed');
        }
        $creator = Admin::find($row->prepared_by_admin_id);
        $cp = $creator && $creator->isActive() ? StudioPersonBindings::personOf((int) $creator->id) : null;
        if (! $cp || (int) $cp['identityId'] !== (int) $row->prepared_by_identity_id) {
            throw new ApprovedOfferDenied('approved_offer_identity_changed');
        }
        if ($approved) {
            $approver = $row->approved_by_admin_id ? Admin::find($row->approved_by_admin_id) : null;
            $ap = $approver && $approver->isActive() ? StudioPersonBindings::personOf((int) $approver->id) : null;
            if ($row->status !== 'approved' || $this->instant($row->not_before) > $this->now() || ! $ap || (int) $ap['identityId'] !== (int) $row->approved_by_identity_id || (int) $approver->id === (int) $creator->id || (int) $ap['identityId'] === (int) $cp['identityId']) {
                throw new ApprovedOfferDenied('approved_offer_approval_unavailable');
            }
        }
    }

    private function terms(mixed $terms, DateTimeImmutable $now): array
    {
        if (! is_array($terms) || ($terms['offer_type'] ?? null) !== self::TYPE || ($terms['duration']['quantity'] ?? null) !== 2 || ($terms['duration']['unit'] ?? null) !== 'weeks') {
            throw new ApprovedOfferDenied('approved_offer_terms_required');
        }
        foreach (['classes_included', 'benefit_start_rule', 'redemption_instructions', 'additional_conditions'] as $key) {
            if (! is_string($terms[$key] ?? null) || trim($terms[$key]) === '' || mb_strlen($terms[$key]) > 2000 || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $terms[$key])) {
                throw new ApprovedOfferDenied('approved_offer_terms_required');
            }
        }
        $terms['campaign'] = app(DatedCampaignSource::class)->prepareDefinition((array) ($terms['campaign'] ?? []), $now);

        return $terms;
    }

    private function actor(Admin $by, string $permission): array
    {
        if (! $by->isActive() || ! in_array($permission, CrmPermission::forAdmin($by), true)) {
            throw new ApprovedOfferDenied('approved_offer_permission_denied');
        }

        return StudioPersonBindings::personOf((int) $by->id) ?? throw new ApprovedOfferDenied('approved_offer_person_binding_required');
    }

    private function schema(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasTable(self::EVENTS)) {
            throw new ApprovedOfferDenied('approved_offer_schema_unavailable');
        }
    }

    private function reference(mixed $ref): void
    {
        if (! is_string($ref) || strlen(trim($ref)) < 10 || strlen($ref) > 300 || preg_match('/[\x00-\x1F\x7F]/', $ref)) {
            throw new ApprovedOfferDenied('approved_offer_authentic_reference_required');
        }
    }

    private function event(int $id, string $kind, ?int $actor, array $details): void
    {
        DB::table(self::EVENTS)->insert(['offer_id' => $id, 'kind' => $kind, 'actor_admin_id' => $actor, 'details' => CanonicalJson::encode($details), 'created_at' => $this->sql($this->now())]);
    }

    private function dto(object $row): array
    {
        return ['id' => (int) $row->id, 'uuid' => $row->uuid, 'status' => $row->status, 'sourceKey' => $row->source_key, 'sourceVersion' => (int) $row->source_version, 'offerType' => $row->offer_type, 'terms' => $this->decode($row->terms_json), 'termsHash' => $row->terms_hash, 'contentHash' => $row->content_hash,
            'notBefore' => $row->not_before, 'expiresAt' => $row->expires_at, 'bindings' => ['templateUuid' => $row->template_uuid, 'templateHash' => $row->template_hash, 'strategyUuid' => $row->strategy_uuid, 'versionUuid' => $row->strategy_version_uuid, 'contentHash' => $row->strategy_content_hash]];
    }

    private function decode(mixed $value): array
    {
        $data = is_string($value) ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : $value;
        if (! is_array($data)) {
            throw new ApprovedOfferDenied;
        }

        return $data;
    }

    private function now(): DateTimeImmutable
    {
        return now()->toDateTimeImmutable()->setTimezone(new DateTimeZone('UTC'));
    }

    private function publicInstant(mixed $at): DateTimeImmutable
    {
        if (! is_string($at) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $at) !== 1) {
            throw new ApprovedOfferDenied('approved_offer_time_required');
        }
        $value = new DateTimeImmutable($at);
        if ($value->format('Y-m-d\TH:i:s') !== substr($at, 0, 19)) {
            throw new ApprovedOfferDenied('approved_offer_time_invalid');
        }

        return $value;
    }

    private function instant(mixed $at): DateTimeImmutable
    {
        if (! is_string($at)) {
            throw new ApprovedOfferDenied('approved_offer_time_required');
        }

        return new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    private function sql(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
