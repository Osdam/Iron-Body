<?php

namespace App\Services\Outreach\Run\Canary;

use App\Models\Admin;
use App\Models\MarketingMessage;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Meta\MetaAuthService;
use App\Services\Outreach\Core\ContactCalendar;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\PhoneKey;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Run\LadderInputBuilder;
use App\Services\Outreach\Run\LiveStrategy;
use App\Services\Outreach\Run\OutreachConfig;
use App\Services\Outreach\Run\OutreachConsentConfig;
use App\Services\Outreach\Run\OutreachPublishedStrategies;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\Outreach\Run\WhatsappPreparationConsent;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Support\Access\CrmPermission;
use App\Support\Privacy\PhoneFingerprint;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Autoridad del único ejercicio canario. No envía ni gira ninguna bandera. */
final class CanaryAuthorization
{
    public const AUTHORIZATIONS = 'outreach_canary_authorizations';

    public const TARGETS = 'outreach_canary_targets';

    public const CLAIMS = 'outreach_canary_claims';

    public const EVENTS = 'outreach_canary_events';

    public const STRATEGY_UUID = '2f1c4f3e-426e-4537-ad13-a17ee93b1712';

    public const COST_MICROS = 12500;

    public const BUDGET_MICROS = 40000;

    public const MAX_MESSAGES = 3;

    private const EARLIEST = '2026-12-12T18:00:15+00:00';

    private const LATEST = '2026-12-12T19:00:00+00:00';

    private static int $fenceDepth = 0;

    private readonly CanaryScope $scope;

    private readonly Closure $gate;

    /** Dobles privados de pruebas por DI; no existe override de perfil en configuración o API. */
    public function __construct(?CanaryScope $scope = null, ?Closure $sendsEnabled = null)
    {
        $this->scope = $scope ?? new ProductionCanaryScope;
        $this->gate = $sendsEnabled ?? OutreachSendGate::sendsEnabledInCode(...);
    }

    public function enabled(): bool
    {
        return config('outreach.canary_authorization.enabled', false) === true;
    }

    public function prepare(Admin $by, DateTimeImmutable $expiresAt, array $evidence, string $requestUuid): array
    {
        $person = $this->actor($by, 'ultron.canary_manage');
        $now = $this->now();
        $this->reference($evidence['reference'] ?? null);
        if (! Str::isUuid($requestUuid)) {
            throw new CanaryAuthorizationDenied('canary_request_invalid');
        }
        if ($expiresAt <= max($now, new DateTimeImmutable(self::EARLIEST)) || $expiresAt > new DateTimeImmutable(self::LATEST)) {
            throw new CanaryAuthorizationDenied('canary_expiry_invalid');
        }
        $this->tablesOrThrow();

        return $this->withEmergencyFence(function () use ($by, $person, $now, $expiresAt, $evidence, $requestUuid) {
            return DB::transaction(function () use ($by, $person, $now, $expiresAt, $evidence, $requestUuid) {
                $p = $this->scope->profile();
                $setting = $this->general();
                if (! $setting || ! $setting->paused || $setting->scope !== 'general') {
                    throw new CanaryAuthorizationDenied('canary_general_state_invalid');
                }
                $scope = $p + ['general_version' => (int) $setting->version, 'general_changed_at' => $setting->changed_at, 'general_operations_version' => (int) $setting->operations_version, 'general_activated_at' => $setting->general_activated_at];
                $hash = $this->digest($scope);
                $old = DB::table(self::AUTHORIZATIONS)->where('exercise_key', $p['exercise_key'])->orWhere('request_uuid', $requestUuid)->lockForUpdate()->first();
                if ($old) {
                    if ($old->request_uuid !== $requestUuid || $old->scope_hash !== $hash || (int) $old->prepared_by_admin_id !== (int) $by->id || $old->expires_at !== $this->sql($expiresAt) || $this->digest($this->decode($old->preparation_evidence)) !== $this->digest($evidence)) {
                        throw new CanaryAuthorizationDenied('canary_exercise_already_exists');
                    }

                    return $this->dto($old, true);
                }
                $this->assertLegal($scope);
                $this->versionAndTemplate($scope);
                $targets = $this->currentTargets($scope);
                $id = DB::table(self::AUTHORIZATIONS)->insertGetId([
                    'uuid' => (string) Str::uuid(), 'exercise_key' => $p['exercise_key'], 'request_uuid' => $requestUuid, 'scope_hash' => $hash, 'scope_json' => json_encode($scope, JSON_THROW_ON_ERROR),
                    'status' => 'prepared', 'prepared_by_admin_id' => $by->id, 'prepared_by_identity_id' => $person['identityId'],
                    'preparation_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'not_before' => $this->sql(new DateTimeImmutable(self::EARLIEST)),
                    'expires_at' => $this->sql($expiresAt), 'prepared_at' => $this->sql($now), 'created_at' => $this->sql($now), 'updated_at' => $this->sql($now),
                ]);
                foreach ($targets as $t) {
                    DB::table(self::TARGETS)->insert(['authorization_id' => $id] + $t + ['created_at' => $this->sql($now)]);
                }
                $this->event($id, 'prepared', (int) $by->id, ['scope_hash' => $hash, 'members' => $p['member_ids']], $now);

                return $this->dto(DB::table(self::AUTHORIZATIONS)->find($id));
            }, 3);
        });
    }

    public function approve(string $uuid, Admin $by, array $evidence): array
    {
        $person = $this->actor($by, 'ultron.canary_authorize');
        $now = $this->now();
        if (! $this->enabled()) {
            throw new CanaryAuthorizationDenied('canary_authorization_disabled');
        }
        foreach (['approval_reference', 'independent_review_reference', 'shadow_acceptance_reference', 'meta_checked_reference', 'funding_reference', 'restrictions_reference', 'protocol_acceptance_reference'] as $ref) {
            $this->reference($evidence[$ref] ?? null);
        }
        $completed = $this->evidenceInstant($evidence['shadow_completed_at_utc'] ?? null);
        $approved = $this->evidenceInstant($evidence['approved_at_utc'] ?? null);
        if (($evidence['prerequisites_confirmed'] ?? null) !== true || $completed < new DateTimeImmutable(self::EARLIEST) || $approved < $completed || $approved > $now || $now < new DateTimeImmutable(self::EARLIEST)) {
            throw new CanaryAuthorizationDenied('canary_prerequisites_missing');
        }

        return $this->withEmergencyFence(function () use ($uuid, $by, $person, $evidence, $now) {
            return DB::transaction(function () use ($uuid, $by, $person, $evidence, $now) {
                $a = DB::table(self::AUTHORIZATIONS)->where('uuid', $uuid)->lockForUpdate()->first();
                if (! $a) {
                    throw new CanaryAuthorizationDenied('canary_authorization_missing');
                }
                if ((int) $a->prepared_by_admin_id === (int) $by->id || (int) $a->prepared_by_identity_id === $person['identityId']) {
                    throw new CanaryAuthorizationDenied('canary_four_eyes_required');
                }
                if ($a->status === 'approved') {
                    if ((int) $a->approved_by_admin_id !== (int) $by->id || $this->digest($this->decode($a->approval_evidence)) !== $this->digest($evidence)) {
                        throw new CanaryAuthorizationDenied('canary_approval_conflict');
                    }

                    return $this->dto($a, true);
                }
                if ($a->status !== 'prepared' || $this->instant($a->expires_at) <= $now) {
                    throw new CanaryAuthorizationDenied('canary_authorization_expired_or_revoked');
                }
                $scope = $this->decode($a->scope_json);
                $this->scopeCurrent($a, $scope, $now, false);
                $this->versionAndTemplate($scope);
                $this->assertTargetsCurrent($a, $scope);
                DB::table(self::AUTHORIZATIONS)->where('id', $a->id)->update(['status' => 'approved', 'approved_by_admin_id' => $by->id, 'approved_by_identity_id' => $person['identityId'], 'approved_at' => $this->sql($now), 'approval_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'updated_at' => $this->sql($now)]);
                $this->event($a->id, 'approved', (int) $by->id, ['scope_hash' => $a->scope_hash], $now);

                return $this->dto(DB::table(self::AUTHORIZATIONS)->find($a->id));
            }, 3);
        });
    }

    public function allowsPlanning(LiveStrategy $live, SubjectFacts $subject, string $channel, DateTimeImmutable $now): bool
    {
        try {
            if ($channel !== 'whatsapp_template' || ! $subject->resolved()) {
                return false;
            }
            $p = $this->scope->profile();
            if ($live->versionUuid !== $p['version_uuid'] || $live->contentHash !== $p['content_hash'] || $live->part !== 'canary') {
                return false;
            }
            $a = $this->active($now);
            $scope = $this->decode($a->scope_json);
            $this->versionAndTemplate($scope);
            $this->assertTargetsCurrent($a, $scope);
            $target = DB::table(self::TARGETS)->where('authorization_id', $a->id)->where('subject_key', $subject->canonicalKey ?? $subject->key)->first();

            return $target !== null && $subject->phoneRef === $target->phone_ref && ! DB::table(self::CLAIMS)->where('target_id', $target->id)->exists()
                && (int) $a->reserved_units < self::MAX_MESSAGES && (int) $a->reserved_micros + self::COST_MICROS <= self::BUDGET_MICROS;
        } catch (Throwable) {
            return false;
        }
    }

    public function allowsJob(string $jobUuid, ?string $to, ?string $templateHash, ?int $messageId, DateTimeImmutable $now): bool
    {
        try {
            $this->jobContext($jobUuid, $to, $templateHash, $messageId, $now);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function allowsMessage(MarketingMessage $message, string $to): bool
    {
        try {
            $job = $this->messageJob($message);
            if ($job === null) {
                return false;
            }
            $claim = DB::table(self::CLAIMS)->where('job_uuid', $job)->where('marketing_message_id', $message->id)->first();
            if (! $claim) {
                return false;
            }
            [, $target] = $this->jobContext($job, $to, (string) data_get($message->metadata, 'template.hash'), (int) $message->id, $this->now());
            $this->assertMessage($message, $job, $target);
            $stored = MarketingMessage::query()->find($message->id);

            return $stored !== null && hash_equals($claim->payload_hash, $this->payloadHash($message)) && hash_equals($claim->payload_hash, $this->payloadHash($stored));
        } catch (Throwable) {
            return false;
        }
    }

    /** Recuperar una aceptación inequívoca no es un permiso para otro HTTP. */
    public function acceptedReceipt(MarketingMessage $message): ?string
    {
        try {
            if (! Schema::hasTable(self::CLAIMS)) {
                return null;
            }
            $c = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->where('state', 'accepted')->whereNotNull('provider_message_id')->first();
            if (! $c || ! is_string($c->provider_message_id) || $c->provider_message_id === '') {
                return null;
            }
            if (! hash_equals($c->payload_hash, $this->payloadHash($message))) {
                Log::warning('outreach.canary.accepted_payload_changed', ['message_id' => $message->id, 'claim_id' => $c->id]);
            }

            return $c->provider_message_id;
        } catch (Throwable) {
            return null;
        }
    }

    /** Sólo fuerza más restricción: metadatos jamás conceden la autorización. */
    public function requiresMessageAuthorization(MarketingMessage $message): bool
    {
        if (data_get($message->metadata, 'canary_authorization_required') === true) {
            return true;
        }
        try {
            $job = $this->messageJob($message);
            if (Schema::hasTable(self::CLAIMS) && DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->when($job, fn ($q) => $q->orWhere('job_uuid', $job))->exists()) {
                return true;
            }
            if ($job !== null && $this->requiresJobAuthorization($job)) {
                return true;
            }

            return Str::isUuid((string) $message->correlation_id) && $this->requiresJobAuthorization((string) $message->correlation_id);
        } catch (Throwable) {
            return data_get($message->metadata, 'kind') === 'outreach_template' || Str::isUuid((string) $message->correlation_id);
        }
    }

    /** Se llama sólo desde la transacción del despachador que crea el mensaje. */
    public function bindMessage(string $jobUuid, MarketingMessage $message, string $to, DateTimeImmutable $now): bool
    {
        try {
            return $this->withEmergencyFence(function () use ($jobUuid, $message, $to, $now) {
                return DB::transaction(function () use ($jobUuid, $message, $to, $now) {
                    [$a,$target,$job] = $this->jobContext($jobUuid, $to, (string) data_get($message->metadata, 'template.hash'), null, $now);
                    $this->assertMessage($message, $jobUuid, $target);
                    $a = DB::table(self::AUTHORIZATIONS)->where('id', $a->id)->lockForUpdate()->first();
                    $target = DB::table(self::TARGETS)->where('id', $target->id)->lockForUpdate()->first();
                    $old = DB::table(self::CLAIMS)->where('target_id', $target->id)->orWhere('job_uuid', $jobUuid)->orWhere('marketing_message_id', $message->id)->lockForUpdate()->first();
                    if ($old) {
                        return $old->job_uuid === $jobUuid && (int) $old->marketing_message_id === (int) $message->id && hash_equals($old->payload_hash, $this->payloadHash($message));
                    }
                    if ((int) $a->reserved_units >= self::MAX_MESSAGES || (int) $a->reserved_micros + self::COST_MICROS > self::BUDGET_MICROS) {
                        throw new CanaryAuthorizationDenied('canary_total_exhausted');
                    }
                    DB::table(self::CLAIMS)->insert(['authorization_id' => $a->id, 'target_id' => $target->id, 'job_uuid' => $jobUuid, 'marketing_message_id' => $message->id, 'payload_hash' => $this->payloadHash($message), 'state' => 'reserved', 'cost_micros' => self::COST_MICROS, 'created_at' => $this->sql($now), 'updated_at' => $this->sql($now)]);
                    DB::table(self::AUTHORIZATIONS)->where('id', $a->id)->update(['reserved_units' => (int) $a->reserved_units + 1, 'reserved_micros' => (int) $a->reserved_micros + self::COST_MICROS, 'updated_at' => $this->sql($now)]);
                    $this->event($a->id, 'message_reserved', null, ['job_uuid' => $jobUuid, 'message_id' => $message->id, 'member_id' => $target->member_id], $now);

                    return true;
                }, 3);
            });
        } catch (Throwable) {
            return false;
        }
    }

    /** Serializa los tres HTTP con las paradas. Nunca mantiene una transacción durante la red. */
    public function withHttpFence(MarketingMessage $message, string $to, Closure $send): array
    {
        return $this->withEmergencyFence(function () use ($message, $to, $send) {
            $jobUuid = $this->messageJob($message);
            $now = $this->now();
            if (! $jobUuid || ! $this->allowsMessage($message, $to)) {
                $this->revokeAll('canary_guard_denied');
                throw new CanaryAuthorizationDenied;
            }
            $claim = DB::table(self::CLAIMS)->where('marketing_message_id', $message->id)->first();
            if (! $claim || $claim->state !== 'reserved') {
                if ($claim && in_array($claim->state, ['in_flight', 'unknown'], true)) {
                    $this->revokeAll('canary_delivery_ambiguous');
                }
                throw new CanaryAuthorizationDenied('canary_claim_consumed');
            }
            $job = DB::table('outreach_jobs')->where('uuid', $jobUuid)->first();
            $safety = app(WhatsappRetrySafety::class);
            $refusal = $job->status === 'dispatching' ? $safety->beforeFirst($jobUuid, $to, $now) : $safety->refusal($jobUuid, (int) $message->id, $to, $now);
            if ($refusal !== null) {
                $this->revokeAll($refusal);
                throw new CanaryAuthorizationDenied($refusal);
            }
            DB::transaction(function () use ($claim, $now) {
                $changed = DB::table(self::CLAIMS)->where('id', $claim->id)->where('state', 'reserved')->update(['state' => 'in_flight', 'updated_at' => $this->sql($now)]);
                if ($changed !== 1) {
                    throw new CanaryAuthorizationDenied('canary_claim_consumed');
                }
            });
            try {
                $result = $send();
            } catch (Throwable) {
                $this->settleClaim($claim, 'unknown', null);
                $this->revokeAll('canary_delivery_ambiguous');
                throw new CanaryAuthorizationDenied('canary_delivery_ambiguous');
            }
            if (! is_array($result) || ! is_bool($result['ok'] ?? null)) {
                $this->settleClaim($claim, 'unknown', null);
                $this->revokeAll('canary_delivery_ambiguous');
                throw new CanaryAuthorizationDenied('canary_delivery_ambiguous');
            } elseif (($result['ok'] ?? false) === true && is_string($result['message_id'] ?? null) && trim($result['message_id']) !== '') {
                $this->settleClaim($claim, 'accepted', $result['message_id']);
            } elseif (($result['reason'] ?? null) === 'transport_error' || ($result['ok'] ?? false) === true) {
                $this->settleClaim($claim, 'unknown', null);
                $this->revokeAll('canary_delivery_ambiguous');
                throw new CanaryAuthorizationDenied('canary_delivery_ambiguous');
            } elseif (($result['message_id'] ?? null) === null && ((int) ($result['http_status'] ?? 0) === 429 || in_array((int) ($result['error_code'] ?? 0), [429, 130429, 131056], true))) {
                $this->settleClaim($claim, 'reserved', null);
            } else {
                $this->settleClaim($claim, 'rejected', null);
                $this->revokeAll('canary_delivery_rejected');
            }

            return $result;
        });
    }

    public function requiresJobAuthorization(string $jobUuid): bool
    {
        try {
            if (Schema::hasTable(self::CLAIMS) && DB::table(self::CLAIMS)->where('job_uuid', $jobUuid)->exists()) {
                return true;
            }
            if (! $this->enabled() && (! Schema::hasTable(self::AUTHORIZATIONS) || ! DB::table(self::AUTHORIZATIONS)->where('exercise_key', $this->scope->profile()['exercise_key'])->exists())) {
                return false;
            }

            return DB::table('outreach_jobs as j')->join('ultron_studio_strategy_versions as v', 'v.id', '=', 'j.strategy_version_id')
                ->where('j.uuid', $jobUuid)->where('v.uuid', $this->scope->profile()['version_uuid'])->exists();
        } catch (Throwable) {
            return true;
        }
    }

    /** Freno exclusivo, reentrante; ACK de parada siempre posterior al HTTP ya iniciado. */
    public function withEmergencyFence(Closure $stop): mixed
    {
        if (self::$fenceDepth > 0) {
            self::$fenceDepth++;
            try {
                return $stop();
            } finally {
                self::$fenceDepth--;
            }
        }
        // Una migración incompleta jamás veta PARAR. Con la bandera ON el
        // fence existe aunque sus tablas todavía no; la autoridad deniega.
        if (! $this->enabled() && ! Schema::hasTable(self::AUTHORIZATIONS)) {
            return $stop();
        }
        $connection = DB::connection();
        $pgsql = $connection->getDriverName() === 'pgsql';
        $locked = false;
        try {
            if ($pgsql) {
                $deadline = microtime(true) + 30;
                do {
                    $value = $connection->selectOne('SELECT pg_try_advisory_lock(20261212,913) AS locked')->locked;
                    $locked = in_array($value, [true, 1, '1', 't'], true);
                    if ($locked) {
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        throw new CanaryAuthorizationDenied('canary_fence_busy');
                    }
                    usleep(20000);
                } while (true);
            }
            self::$fenceDepth = 1;

            return $stop();
        } finally {
            self::$fenceDepth = 0;
            if ($pgsql && $locked) {
                $connection->selectOne('SELECT pg_advisory_unlock(20261212,913)');
            }
        }
    }

    public function revokeAll(string $reason, ?int $actorId = null): int
    {
        $count = $this->requestEmergency($reason, $actorId);

        return $this->withEmergencyFence(fn () => $count);
    }

    /** Publica intención de parada antes de esperar el HTTP que ya estaba en vuelo. */
    public function requestEmergency(string $reason, ?int $actorId = null): int
    {
        if (! Schema::hasTable(self::AUTHORIZATIONS)) {
            return 0;
        }
        $reason = preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $reason) === 1 ? $reason : 'canary_emergency';

        return DB::transaction(function () use ($reason, $actorId) {
            $rows = DB::table(self::AUTHORIZATIONS)->whereIn('status', ['prepared', 'approved'])->lockForUpdate()->get();
            $now = $this->now();
            foreach ($rows as $a) {
                DB::table(self::AUTHORIZATIONS)->where('id', $a->id)->update(['status' => 'revoked', 'revoked_at' => $this->sql($now), 'revocation_reason' => $reason, 'epoch' => (int) $a->epoch + 1, 'updated_at' => $this->sql($now)]);
                if (Schema::hasTable(self::EVENTS)) {
                    $this->event($a->id, 'revoked', $actorId, ['reason' => $reason, 'epoch' => (int) $a->epoch + 1], $now);
                } else {
                    Log::warning('outreach.canary.emergency_audit_table_missing', ['authorization_id' => $a->id, 'reason' => $reason]);
                }
            }

            return count($rows);
        }, 3);
    }

    public function revokeForScope(string $scope, ?string $scopeRef, string $reason, ?int $actorId = null): int
    {
        $count = $this->requestEmergencyForScope($scope, $scopeRef, $reason, $actorId);

        return $this->withEmergencyFence(fn () => $count);
    }

    public function requestEmergencyForScope(string $scope, ?string $scopeRef, string $reason, ?int $actorId = null): int
    {
        if ($scope === 'global' || ($scope === 'channel' && $scopeRef === 'whatsapp_template')) {
            return $this->requestEmergency($reason, $actorId);
        }
        if ($scope !== 'strategy' || $scopeRef === null || ! $this->tablesAvailable()) {
            return 0;
        }
        $uuid = DB::table('ultron_studio_strategy_versions as v')->join('ultron_studio_strategies as s', 's.id', '=', 'v.strategy_id')
            ->where('v.uuid', $this->scope->profile()['version_uuid'])->value('s.uuid');

        return is_string($uuid) && hash_equals($uuid, $scopeRef) ? $this->requestEmergency($reason, $actorId) : 0;
    }

    public function revoke(string $uuid, Admin $by, string $reason = 'operator_stop'): int
    {
        $this->actor($by, 'commercial_automation.stop');
        if (! DB::table(self::AUTHORIZATIONS)->where('uuid', $uuid)->where('exercise_key', $this->scope->profile()['exercise_key'])->exists()) {
            throw new CanaryAuthorizationDenied('canary_authorization_missing');
        }

        return $this->revokeAll($reason, (int) $by->id);
    }

    public function status(): array
    {
        if (! $this->tablesAvailable()) {
            return ['enabled' => $this->enabled(), 'schema' => false, 'authorizations' => []];
        }

        return ['enabled' => $this->enabled(), 'schema' => true, 'authorizations' => DB::table(self::AUTHORIZATIONS)->where('exercise_key', $this->scope->profile()['exercise_key'])->orderBy('id')->get()->map(fn ($a) => $this->dto($a))->all()];
    }

    /** Sólo las rutas MUTADORAS de ejecución llaman esto; las consultas de permiso son puras. */
    public function enforceCohortSafety(): void
    {
        if (! $this->enabled() || ! Schema::hasTable(self::AUTHORIZATIONS)) {
            return;
        }
        $a = DB::table(self::AUTHORIZATIONS)->where('exercise_key', $this->scope->profile()['exercise_key'])->where('status', 'approved')->first();
        if (! $a) {
            return;
        }
        try {
            $this->assertTargetsCurrent($a, $this->decode($a->scope_json));
        } catch (Throwable) {
            $this->requestEmergency('canary_cohort_no_longer_safe');
        }
    }

    private function active(DateTimeImmutable $now): object
    {
        if (! $this->enabled() || ! OutreachConfig::isLive() || ($this->gate)() !== true || ! OutreachConfig::whatsappEnabled()) {
            throw new CanaryAuthorizationDenied('canary_authorization_disabled');
        }
        $this->tablesOrThrow();
        $a = DB::table(self::AUTHORIZATIONS)->where('exercise_key', $this->scope->profile()['exercise_key'])->where('status', 'approved')->first();
        if (! $a) {
            throw new CanaryAuthorizationDenied('canary_authorization_missing');
        }
        $this->scopeCurrent($a, $this->decode($a->scope_json), $now, true);
        if (DB::table(self::CLAIMS)->where('authorization_id', $a->id)->whereIn('state', ['in_flight', 'unknown'])->exists()) {
            throw new CanaryAuthorizationDenied('canary_delivery_ambiguous');
        }

        return $a;
    }

    /** Sólo datos actuales: ni metadatos ni decisiones históricas sustituyen esta relación. */
    private function jobContext(string $uuid, ?string $to, ?string $hash, ?int $messageId, DateTimeImmutable $now): array
    {
        $a = $this->active($now);
        $scope = $this->decode($a->scope_json);
        $this->versionAndTemplate($scope);
        $this->assertTargetsCurrent($a, $scope);
        $j = DB::table('outreach_jobs')->where('uuid', $uuid)->first();
        $e = $j ? DB::table('outreach_enrollments')->where('id', $j->enrollment_id)->first() : null;
        if (! $j || ! $e || $j->mode !== 'live' || $j->channel !== 'whatsapp_template' || $j->part !== 'canary' || $e->mode !== 'live' || $e->purpose !== 'commercial'
            || ! in_array($j->status, ['dispatching', 'started'], true) || ! in_array($e->status, ['active', 'waiting'], true) || $e->ended_at !== null
            || $j->content_hash !== $scope['content_hash'] || $e->content_hash !== $scope['content_hash'] || $j->template_hash !== $scope['template_hash']
            || ($hash !== null && ! hash_equals($scope['template_hash'], $hash)) || $this->instant($j->expires_at) <= $now || $this->instant($e->window_ends_at) <= $now
            || (int) $j->reserved_units !== 1 || (int) $j->reserved_micros !== self::COST_MICROS || $j->budget_released_at !== null) {
            throw new CanaryAuthorizationDenied('canary_job_invalid');
        }
        $v = DB::table('ultron_studio_strategy_versions')->where('id', $j->strategy_version_id)->first(['uuid']);
        if (! $v || $v->uuid !== $scope['version_uuid'] || (int) $j->strategy_version_id !== (int) $e->strategy_version_id) {
            throw new CanaryAuthorizationDenied('canary_job_invalid');
        }
        $target = DB::table(self::TARGETS)->where('authorization_id', $a->id)->where('subject_key', $j->subject_key)->first();
        if (! $target || (int) $target->member_id !== (int) $e->member_id || $j->phone_ref !== $target->phone_ref
            || ($to !== null && PhoneRef::fromRaw($to) !== $target->phone_ref)) {
            throw new CanaryAuthorizationDenied('canary_recipient_changed');
        }
        if ($messageId !== null && $messageId > 0) {
            $claim = DB::table(self::CLAIMS)->where('job_uuid', $uuid)->where('marketing_message_id', $messageId)->first();
            if (! $claim || (int) $claim->target_id !== (int) $target->id || (int) $claim->authorization_id !== (int) $a->id
                || ($j->status === 'started' && (int) $j->marketing_message_id !== $messageId)) {
                throw new CanaryAuthorizationDenied('canary_message_unbound');
            }
        }

        return [$a, $target, $j];
    }

    private function scopeCurrent(object $a, array $scope, DateTimeImmutable $now, bool $runtime): void
    {
        foreach ($this->scope->profile() as $k => $v) {
            if (($scope[$k] ?? null) !== $v) {
                throw new CanaryAuthorizationDenied('canary_scope_changed');
            }
        }
        if (! hash_equals($a->scope_hash, $this->digest($scope)) || $this->instant($a->expires_at) <= $now || $this->instant($a->not_before) > $now) {
            throw new CanaryAuthorizationDenied('canary_authorization_expired');
        }
        $s = $this->general();
        if (! $s || $s->paused !== true || $s->scope !== 'general' || (int) $s->version !== (int) $scope['general_version'] || $s->changed_at !== $scope['general_changed_at'] || (int) $s->operations_version !== (int) $scope['general_operations_version'] || $s->general_activated_at !== $scope['general_activated_at']) {
            throw new CanaryAuthorizationDenied('canary_general_state_changed');
        }
        $this->assertLegal($scope);
        $meta = app(MetaAuthService::class);
        if ($meta->wabaId() !== $scope['waba_id'] || $meta->phoneNumberId() !== $scope['phone_number_id']) {
            throw new CanaryAuthorizationDenied('canary_meta_binding_changed');
        }
        if (app(UltronAbortLatch::class)->engaged()) {
            throw new CanaryAuthorizationDenied('ultron_abort_latch');
        }
        $v = DB::table('ultron_studio_strategy_versions as v')->join('ultron_studio_strategies as s', 's.id', '=', 'v.strategy_id')->where('v.uuid', $scope['version_uuid'])->first(['s.uuid']);
        if (! $v) {
            throw new CanaryAuthorizationDenied('canary_scope_changed');
        }
        $brakes = OutreachStop::ladderBrakes(app(OutreachStop::class)->openScopes(), $v->uuid, 'whatsapp_template');
        if (in_array(true, $brakes, true)) {
            throw new CanaryAuthorizationDenied('outreach_brake_active');
        }
        if (config('commercial.autonomy_enabled') === true) {
            throw new CanaryAuthorizationDenied('legacy_autonomy_on');
        }
        $version = DB::table('ultron_studio_strategy_versions')->where('uuid', $scope['version_uuid'])->first(['id']);
        $live = $version ? app(OutreachPublishedStrategies::class)->liveVersion((int) $version->id, 'canary') : null;
        if (! $live || ! ContactCalendar::allows($now, OutreachConfig::ownHours(), $live->schedule())) {
            throw new CanaryAuthorizationDenied('outside_strategy_schedule');
        }
        if ($runtime && ((int) $a->reserved_units > self::MAX_MESSAGES || (int) $a->reserved_micros > self::BUDGET_MICROS
            || OutreachConfig::whatsappDailyCap() < 1 || OutreachConfig::whatsappDailyCap() > 3
            || OutreachConfig::whatsappDailyBudgetMicros() < self::COST_MICROS || OutreachConfig::whatsappDailyBudgetMicros() > self::BUDGET_MICROS
            || OutreachConfig::whatsappPriceMicros('marketing') !== self::COST_MICROS)) {
            throw new CanaryAuthorizationDenied('canary_budget_configuration_changed');
        }
        $creator = Admin::find($a->prepared_by_admin_id);
        $approver = $a->approved_by_admin_id ? Admin::find($a->approved_by_admin_id) : null;
        $cp = $creator && $creator->isActive() ? StudioPersonBindings::personOf((int) $creator->id) : null;
        if (! $cp || (int) $cp['identityId'] !== (int) $a->prepared_by_identity_id) {
            throw new CanaryAuthorizationDenied('canary_approval_identity_changed');
        }
        if ($runtime) {
            $ap = $approver && $approver->isActive() ? StudioPersonBindings::personOf((int) $approver->id) : null;
            if (! $ap || (int) $ap['identityId'] !== (int) $a->approved_by_identity_id || (int) $approver->id === (int) $creator->id || $ap['identityId'] === $cp['identityId']) {
                throw new CanaryAuthorizationDenied('canary_approval_identity_changed');
            }
        }
    }

    private function versionAndTemplate(array $scope): void
    {
        $v = DB::table('ultron_studio_strategy_versions')->where('uuid', $scope['version_uuid'])->first();
        if (! $v || $v->status !== 'CANARY' || (int) $v->number !== 1 || $v->content_hash !== $scope['content_hash'] || hash('sha256', $v->content_json) !== $scope['content_hash']) {
            throw new CanaryAuthorizationDenied('canary_strategy_changed');
        }
        $bridge = app(OutreachPublishedStrategies::class);
        $live = $bridge->liveVersion((int) $v->id, 'canary');
        if (! $live || ! $live->runnable() || $live->paused() || $live->part !== 'canary' || count($live->content['sequence'] ?? []) !== 1 || $live->limit('maxTouches', 0) !== 1) {
            throw new CanaryAuthorizationDenied('canary_strategy_changed');
        }
        $step = $live->step(0);
        $ref = $step['templates']['whatsapp_template'] ?? [];
        if (($step['channels'] ?? []) !== ['whatsapp_template'] || ($ref['uuid'] ?? null) !== $scope['template_uuid'] || ($ref['hash'] ?? null) !== $scope['template_hash']) {
            throw new CanaryAuthorizationDenied('canary_template_changed');
        }
        $state = $bridge->templateState($ref, 'whatsapp_template', 'commercial');
        if (! $state['approved'] || ! $state['categoryMatches'] || $state['violations'] !== [] || $state['category'] !== 'marketing') {
            throw new CanaryAuthorizationDenied('canary_template_not_approved');
        }
        $templateId = DB::table('ultron_studio_message_templates')->where('uuid', $scope['template_uuid'])->value('id');
        $approved = $templateId ? $bridge->approvedWhatsappTemplate((int) $templateId, $scope['template_hash'], 'commercial') : null;
        if (! $approved || ! $bridge->metaApproved($approved)) {
            throw new CanaryAuthorizationDenied('canary_template_not_approved');
        }
    }

    private function currentTargets(array $scope): array
    {
        $out = [];
        $memberIds = $scope['member_ids'];
        $canaryIds = $scope['canary_ids'];
        if (count($memberIds) !== 3 || count(array_unique($memberIds)) !== 3 || count($canaryIds) !== 3) {
            throw new CanaryAuthorizationDenied('canary_scope_invalid');
        }
        foreach ($memberIds as $i => $memberId) {
            $state = (new WhatsappPreparationConsent)->forMember((int) $memberId);
            if (! $state['confirmed'] || $state['status'] !== 'confirmed' || ! is_string($state['grantUuid'])) {
                throw new CanaryAuthorizationDenied('no_consent_for_purpose_channel');
            }
            $grant = DB::table('outreach_consents')->where('uuid', $state['grantUuid'])->first(['legal_version', 'legal_hash']);
            if (! $grant || $grant->legal_version !== $scope['legal_version'] || $grant->legal_hash !== $scope['legal_hash']) {
                throw new CanaryAuthorizationDenied('canary_c9_configuration_changed');
            }
            $rows = DB::table(WhatsappDestination::TABLE)->where('member_id', $memberId)->get();
            if (count($rows) !== 1) {
                throw new CanaryAuthorizationDenied('canary_destination_ambiguous');
            }$d = $rows[0];
            $lead = DB::table('marketing_leads')->where('id', $d->lead_id)->first();
            if (! $lead || $d->revoked_at !== null || (int) $lead->member_id !== (int) $memberId || $lead->channel !== 'whatsapp'
                || $d->consent_uuid !== $state['grantUuid'] || $d->phone_ref !== $state['phoneRef'] || PhoneKey::normalize($lead->phone) !== $state['phone']
                || ! WhatsappDestination::hasPreparationProof($d) || WhatsappDestination::hasUnresolvedAcknowledgement($d)) {
                throw new CanaryAuthorizationDenied('canary_destination_changed');
            }
            $c = DB::table('ultron_studio_canary_numbers')->where('id', $canaryIds[$i])->first();
            if (! $c || $c->status !== 'active' || $c->channel !== 'whatsapp' || ! $c->consent_attested || $c->phone_hash !== PhoneFingerprint::of('+'.$state['phone'])) {
                throw new CanaryAuthorizationDenied('canary_recipient_not_active');
            }
            $out[] = ['member_id' => (int) $memberId, 'subject_key' => 'm:'.$memberId, 'lead_id' => (int) $lead->id, 'destination_id' => (int) $d->id, 'destination_uuid' => $d->uuid, 'phone_ref' => $d->phone_ref, 'consent_uuid' => $state['grantUuid'], 'canary_id' => (int) $c->id];
        }
        $active = DB::table('ultron_studio_canary_numbers')->where('channel', 'whatsapp')->where('status', 'active')->pluck('id')->map(fn ($x) => (int) $x)->all();
        sort($active);
        sort($canaryIds);
        if ($active !== $canaryIds) {
            throw new CanaryAuthorizationDenied('canary_registry_changed');
        }

        return $out;
    }

    private function assertTargetsCurrent(object $a, array $scope): void
    {
        $expected = $this->currentTargets($scope);
        $actual = DB::table(self::TARGETS)->where('authorization_id', $a->id)->orderBy('id')->get();
        if (count($actual) !== 3) {
            throw new CanaryAuthorizationDenied('canary_scope_invalid');
        }
        foreach ($expected as $i => $t) {
            foreach ($t as $k => $v) {
                if ((string) $actual[$i]->$k !== (string) $v) {
                    throw new CanaryAuthorizationDenied('canary_recipient_changed');
                }
            }
        }
        $this->assertCohortSignals($scope);
    }

    private function assertCohortSignals(array $scope): void
    {
        $version = DB::table('ultron_studio_strategy_versions')->where('uuid', $scope['version_uuid'])->first(['id']);
        $live = $version ? app(OutreachPublishedStrategies::class)->liveVersion((int) $version->id, 'canary') : null;
        if (! $live) {
            throw new CanaryAuthorizationDenied('canary_scope_changed');
        }
        $now = $this->now();
        $keys = array_map(fn ($id) => 'm:'.$id, $scope['member_ids']);
        $batch = app(BatchSnapshotBuilder::class)->build($keys, $now, CoreProjection::selectionFor($live->uses(), true));
        foreach ($keys as $key) {
            $subject = $batch->subject($key);
            if (! $subject || ! $subject->resolved()) {
                throw new CanaryAuthorizationDenied('canary_cohort_unknown');
            }
            $policy = CoreProjection::policyInput($subject, 'commercial', $batch->global);
            if (! $policy['subject']['known'] || $policy['subject']['isMinor'] !== false || $policy['consent']['whatsapp'] !== 'granted'
                || $policy['optOut']['commercial'] !== false || $policy['optOut']['doNotContact'] !== false || $policy['optOut']['siblingDoNotContact'] !== false
                || $policy['conversation']['humanInControl'] !== false || $policy['brakes']['ultronAbortLatch']) {
                throw new CanaryAuthorizationDenied('canary_cohort_blocked');
            }
            $facts = CoreProjection::snapshot($subject, $live->strategyUuid);
            if (LadderInputBuilder::humanRequestedRecently($facts->events, $now) !== false || LadderInputBuilder::complaintRecently($facts->events, $now, 'commercial') !== false) {
                throw new CanaryAuthorizationDenied('canary_cohort_blocked');
            }
        }
    }

    private function assertLegal(array $scope): void
    {
        $legal = OutreachConsentConfig::legalText('commercial');
        if (! OutreachConsentConfig::requiresConfirmedCommercialWhatsapp() || ! is_array($legal) || $legal['version'] !== ($scope['legal_version'] ?? null) || $legal['hash'] !== ($scope['legal_hash'] ?? null)) {
            throw new CanaryAuthorizationDenied('canary_c9_configuration_changed');
        }
    }

    private function messageJob(MarketingMessage $m): ?string
    {
        $uuid = data_get($m->metadata, 'outreach_job_uuid');

        return is_string($uuid) && Str::isUuid($uuid) ? $uuid : null;
    }

    private function assertMessage(MarketingMessage $m, string $jobUuid, object $target): void
    {
        $lead = DB::table('marketing_conversations')->where('id', $m->conversation_id)->value('lead_id');
        if (! $m->exists || $m->sender_type !== MarketingMessage::SENDER_AI || $m->direction !== 'outbound'
            || $m->correlation_id !== $jobUuid || $this->messageJob($m) !== $jobUuid || (int) $lead !== (int) $target->lead_id
            || data_get($m->metadata, 'kind') !== 'outreach_template' || data_get($m->metadata, 'canary_authorization_required') !== true
            || data_get($m->metadata, 'template.hash') !== $this->scope->profile()['template_hash']) {
            throw new CanaryAuthorizationDenied('canary_message_unbound');
        }
        $parsed = OutreachTemplateMessage::fromStored($m->metadata, $m->body);
        $template = DB::table('ultron_studio_message_templates')->where('uuid', $this->scope->profile()['template_uuid'])->first(['content_json']);
        if (! $parsed || ! $template) {
            throw new CanaryAuthorizationDenied('canary_payload_changed');
        }
        $content = $this->decode($template->content_json);
        $vars = array_values(array_filter((array) ($content['variables'] ?? []), 'is_string'));
        $brand = config('legal.brand');
        $markers = app(WhatsappRecipient::class)->markers($target->subject_key, (int) $target->lead_id, $vars, $this->now(), is_string($brand) ? $brand : '');
        if ($markers['missing'] !== []) {
            throw new CanaryAuthorizationDenied('canary_payload_changed');
        }
        $params = array_map(fn ($name) => (string) $markers['values'][$name], $vars);
        $body = preg_replace_callback('/\{\{(\d+)\}\}/u', fn ($match) => $params[(int) $match[1] - 1] ?? $match[0], (string) ($content['bodyPreview'] ?? ''));
        if ($parsed->name !== ($content['metaName'] ?? null) || $parsed->language !== ($content['language'] ?? null) || $parsed->category !== ($content['category'] ?? null) || $parsed->parameters !== $params || $parsed->body !== $body) {
            throw new CanaryAuthorizationDenied('canary_payload_changed');
        }
    }

    private function payloadHash(MarketingMessage $m): string
    {
        return $this->digest(['kind' => data_get($m->metadata, 'kind'), 'template' => data_get($m->metadata, 'template'), 'body' => $m->body,
            'recipient' => PhoneKey::normalize(data_get($m->metadata, 'recipient')), 'job_uuid' => $this->messageJob($m), 'correlation_id' => $m->correlation_id,
            'conversation_id' => (int) $m->conversation_id, 'sender_type' => $m->sender_type, 'direction' => $m->direction, 'required' => data_get($m->metadata, 'canary_authorization_required')]);
    }

    private function settleClaim(object $claim, string $state, ?string $provider): void
    {
        DB::transaction(function () use ($claim, $state, $provider) {
            $current = DB::table(self::CLAIMS)->where('id', $claim->id)->lockForUpdate()->first();
            if (! $current || $current->state !== 'in_flight') {
                throw new CanaryAuthorizationDenied('canary_claim_consumed');
            }
            if ($provider !== null && DB::table(self::CLAIMS)->where('provider_message_id', $provider)->where('id', '<>', $claim->id)->exists()) {
                $state = 'unknown';
                $provider = null;
            }
            DB::table(self::CLAIMS)->where('id', $claim->id)->update(['state' => $state, 'provider_message_id' => $provider, 'updated_at' => $this->sql($this->now())]);
            $this->event($claim->authorization_id, 'delivery_'.$state, null, ['claim_id' => $claim->id, 'message_id' => $claim->marketing_message_id], $this->now());
        });
        $fresh = DB::table(self::CLAIMS)->where('id', $claim->id)->first();
        if ($fresh?->state === 'unknown') {
            $this->revokeAll('canary_delivery_ambiguous');
            throw new CanaryAuthorizationDenied('canary_delivery_ambiguous');
        }
        if ($state === 'accepted' && DB::table(self::CLAIMS)->where('authorization_id', $claim->authorization_id)->where('state', 'accepted')->count() >= self::MAX_MESSAGES) {
            $this->revokeAll('canary_completed');
        }
    }

    private function actor(Admin $by, string $permission): array
    {
        if (! $by->isActive() || ! in_array($permission, CrmPermission::forAdmin($by), true)) {
            throw new CanaryAuthorizationDenied('canary_permission_denied');
        }

        return StudioPersonBindings::personOf((int) $by->id) ?? throw new CanaryAuthorizationDenied('canary_person_binding_required');
    }

    private function general(): ?object
    {
        $s = DB::table('marketing_agent_settings')->where('id', 1)->first(['paused', 'scope', 'version', 'changed_at', 'operations_version', 'general_activated_at']);
        if ($s) {
            $s->paused = (bool) $s->paused;
        }

        return $s;
    }

    private function tablesAvailable(): bool
    {
        foreach ([self::AUTHORIZATIONS, self::TARGETS, self::CLAIMS, self::EVENTS] as $t) {
            if (! Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    private function tablesOrThrow(): void
    {
        if (! $this->tablesAvailable()) {
            throw new CanaryAuthorizationDenied('canary_schema_unavailable');
        }
    }

    private function event(?int $id, string $kind, ?int $actor, array $details, DateTimeImmutable $now): void
    {
        DB::table(self::EVENTS)->insert(['authorization_id' => $id, 'kind' => $kind, 'actor_admin_id' => $actor, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => $this->sql($now)]);
    }

    private function dto(object $a, bool $replayed = false): array
    {
        return ['uuid' => $a->uuid, 'status' => $a->status, 'replayed' => $replayed, 'scopeHash' => $a->scope_hash, 'expiresAt' => $a->expires_at,
            'reservedUnits' => (int) $a->reserved_units, 'reservedMicros' => (int) $a->reserved_micros,
            'targets' => DB::table(self::TARGETS)->where('authorization_id', $a->id)->orderBy('id')->pluck('member_id')->map(fn ($v) => (int) $v)->all()];
    }

    private function reference(mixed $value): void
    {
        if (! is_string($value) || strlen(trim($value)) < 10 || strlen($value) > 300 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new CanaryAuthorizationDenied('canary_authentic_reference_required');
        }
    }

    private function decode(mixed $json): array
    {
        $v = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : $json;
        if (! is_array($v)) {
            throw new CanaryAuthorizationDenied('canary_authorization_unverifiable');
        }

        return $v;
    }

    private function digest(array $value): string
    {
        $sort = static function (&$v) use (&$sort): void {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v);
                }foreach ($v as &$item) {
                    $sort($item);
                }
            }
        };
        $sort($value);

        return hash('sha256', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function now(): DateTimeImmutable
    {
        return now()->toDateTimeImmutable()->setTimezone(new DateTimeZone('UTC'));
    }

    private function sql(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function instant(mixed $at): DateTimeImmutable
    {
        if (! is_string($at) || trim($at) === '') {
            throw new CanaryAuthorizationDenied('canary_time_invalid');
        }

        return new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    private function evidenceInstant(mixed $at): DateTimeImmutable
    {
        if (! is_string($at) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $at)) {
            throw new CanaryAuthorizationDenied('canary_time_invalid');
        }
        $parsed = new DateTimeImmutable($at);
        if ($parsed->format('Y-m-d\TH:i:s') !== substr($at, 0, 19)) {
            throw new CanaryAuthorizationDenied('canary_time_invalid');
        }

        return $parsed;
    }
}
