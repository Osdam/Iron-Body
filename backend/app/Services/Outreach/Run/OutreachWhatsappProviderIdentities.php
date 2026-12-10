<?php

namespace App\Services\Outreach\Run;

use App\Models\AuditLog;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Meta\MetaAuthService;
use App\Services\Meta\MetaWebhookService;
use App\Services\Outreach\Facts\PhoneKey;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectKey;
use App\Services\Outreach\Facts\SubjectRef;
use App\Services\Outreach\Facts\SubjectResolver;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappSignals;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * H9: identidades OBSERVADAS, nunca deducidas del teléfono. Graph acredita
 * input→wa_id; el ledger de webhooks firmados acredita from/from_user_id.
 * Las negativas y C9 no se modifican: una BAJA conserva su contacto original.
 */
class OutreachWhatsappProviderIdentities
{
    public const TABLE = 'outreach_whatsapp_provider_identities';

    public const META = 'outreach_provider_identity';

    /** Las llamadas antiguas de strings carecen de autoridad para asociar. */
    public function refuseLegacyDuplicate(?string $providerId): void
    {
        if (! is_string($providerId) || preg_match('/\A[0-9]{11,15}\z/D', $providerId) !== 1
            || ! Schema::hasTable(WhatsappDestination::TABLE) || ! Schema::hasColumn(WhatsappDestination::TABLE, 'preparation_mode')) {
            return;
        }
        if (DB::table(WhatsappDestination::TABLE)->where('preparation_mode', 'member_first_contact')
            ->where('phone_ref', PhoneRef::fromRaw($providerId))->exists()) {
            $this->conflict();
        }
    }

    /** Solo lectura; el selector aplica su propia bandera. No revela IDs. */
    public function hasObservedIdentity(int $destinationId, int $leadId, string $phoneRef, string $providerId): bool
    {
        if (! self::validId($providerId) || ! Schema::hasTable(self::TABLE)) {
            return false;
        }
        $row = DB::table(self::TABLE)->where('destination_id', $destinationId)->where('lead_id', $leadId)
            ->where('phone_ref', $phoneRef)->where('business_phone_number_id', $this->businessPhone())
            ->where('waba_id', $this->waba())->where('provider_ref', self::reference($providerId))->first();
        if ($row === null) {
            return false;
        }
        try {
            return hash_equals($providerId, Crypt::decryptString($row->provider_id_encrypted));
        } catch (Throwable) {
            return false;
        }
    }

    /** Captura cifrada en la MISMA escritura que persiste la aceptación Meta. */
    public function acknowledgementMetadata(string $to, array $result): array
    {
        $scope = ['source' => 'graph_ack'];
        try {
            $transportScope = $result['provider_scope'] ?? null;
            $scope += is_array($transportScope) ? [
                'business_phone_number_id' => (string) ($transportScope['business_phone_number_id'] ?? ''),
                'waba_id' => (string) ($transportScope['waba_id'] ?? ''),
            ] : ['business_phone_number_id' => $this->businessPhone(), 'waba_id' => $this->waba()];
            $contacts = $result['provider_contacts'] ?? null;
            if (! is_array($contacts) || count($contacts) !== 1 || ! is_array($contacts[0])) {
                return $scope + ['state' => 'not_observed'];
            }
            $contact = $contacts[0];
            $phone = PhoneKey::normalize($to);
            if ($phone === null || ! is_string($contact['input'] ?? null) || PhoneKey::normalize($contact['input']) !== $phone) {
                return $scope + ['state' => 'unverifiable', 'reason' => 'graph_recipient_mismatch'];
            }
            if (isset($contact['wa_id']) && (! is_string($contact['wa_id']) || preg_match('/\A[0-9]{11,15}\z/D', $contact['wa_id']) !== 1
                || PhoneKey::normalize($contact['wa_id']) !== $phone)) {
                return $scope + ['state' => 'unverifiable', 'reason' => 'graph_recipient_mismatch'];
            }
            $ids = $this->ids($contact['wa_id'] ?? null, $contact['user_id'] ?? null);
            if ($ids === []) {
                return $scope + ['state' => 'not_observed'];
            }

            return $scope + ['state' => 'pending', 'phone_ref' => PhoneRef::fromRaw($phone),
                'observation_encrypted' => Crypt::encryptString(json_encode(['phone' => $phone, 'ids' => $ids], JSON_THROW_ON_ERROR))];
        } catch (Throwable) {
            // La aceptación nunca se convierte en un reenvío por fallar esta captura.
            return $scope + ['state' => 'unverifiable', 'reason' => 'identity_capture_failed'];
        }
    }

    /** Reparación local idempotente. NUNCA hace otro POST a Graph. */
    public function reconcileAcknowledgement(MarketingMessage $message): void
    {
        if (! WhatsappDestination::preparationEnabled() || data_get($message->metadata, self::META.'.state') !== 'pending') {
            return;
        }
        $observation = data_get($message->metadata, self::META);
        if (! OutreachTemplateMessage::isTemplate($message->metadata) || $message->direction !== 'outbound'
            || $message->status !== 'sent' || ! is_string($message->meta_message_id) || $message->meta_message_id === ''
            || ($observation['source'] ?? null) !== 'graph_ack' || ($observation['business_phone_number_id'] ?? null) !== $this->businessPhone()
            || ($observation['waba_id'] ?? null) !== $this->waba() || $this->businessPhone() === '' || $this->waba() === '') {
            $this->conflict();
        }
        $raw = json_decode(Crypt::decryptString($observation['observation_encrypted']), true, 8, JSON_THROW_ON_ERROR);
        $phone = $raw['phone'] ?? null;
        if (! is_string($phone) || PhoneRef::fromRaw($phone) !== ($observation['phone_ref'] ?? null)
            || PhoneKey::normalize((string) data_get($message->metadata, 'recipient')) !== $phone) {
            $this->conflict();
        }
        $job = DB::table(OutreachTables::JOBS.' as j')->join(OutreachTables::ENROLLMENTS.' as e', 'e.id', '=', 'j.enrollment_id')
            ->where('j.uuid', $message->correlation_id)->where('e.purpose', 'commercial')->first(['j.uuid', 'j.phone_ref']);
        $leadId = $message->conversation?->lead_id;
        $destination = $leadId === null ? null : DB::table(WhatsappDestination::TABLE)->where('lead_id', $leadId)->first();
        if ($job === null || $job->uuid !== data_get($message->metadata, 'outreach_job_uuid') || $job->phone_ref !== $observation['phone_ref'] || $destination === null) {
            $this->conflict();
        }
        $this->attach($destination, (array) ($raw['ids'] ?? []), $phone, 'graph_ack', (int) $message->id, function () use ($message): void {
            $fresh = MarketingMessage::query()->whereKey($message->id)->lockForUpdate()->firstOrFail();
            if ($fresh->meta_message_id !== $message->meta_message_id) {
                $this->conflict();
            }
            $metadata = (array) $fresh->metadata;
            $metadata[self::META]['state'] = 'bound';
            unset($metadata[self::META]['last_error_code']);
            $fresh->forceFill(['metadata' => $metadata])->save();
        });
        $message->refresh();
    }

    /**
     * Solo se llama desde handleMessage del ledger firmado, tras filtros del
     * número esperado. null significa que no hay evidencia de un destino H9;
     * un destino H9 conflictivo lanza: jamás cae a crear otro lead.
     */
    public function resolveAuthenticatedInbound(MetaWebhookEvent $event, array $parsed): ?MarketingLead
    {
        if (($parsed['channel'] ?? null) !== 'whatsapp' || ! Schema::hasTable(WhatsappDestination::TABLE)) {
            return null;
        }
        $ids = $this->ids($parsed['wa_id'] ?? null, $parsed['provider_user_id'] ?? null);
        $phone = is_string($parsed['wa_id'] ?? null) && preg_match('/\A[0-9]{11,15}\z/D', $parsed['wa_id']) === 1
            ? PhoneKey::normalize($parsed['wa_id']) : null;
        $holdDestinations = [];
        $authenticated = false;
        try {
            $candidates = [];
            if ($ids !== [] && Schema::hasTable(self::TABLE)) {
                foreach (DB::table(self::TABLE)->where('business_phone_number_id', $this->businessPhone())->where('waba_id', $this->waba())
                    ->whereIn('provider_ref', array_map(self::reference(...), array_values($ids)))->get(['destination_id']) as $alias) {
                    $candidates[(int) $alias->destination_id] = true;
                }
            }
            if ($phone !== null) {
                foreach (DB::table(WhatsappDestination::TABLE)->where('phone_ref', PhoneRef::fromRaw($phone))->get(['id']) as $destination) {
                    $candidates[(int) $destination->id] = true;
                    $holdDestinations[(int) $destination->id] = true;
                }
            }
            $quoted = data_get($parsed, 'context.quoted_meta_message_id');
            if (is_string($quoted) && $quoted !== '') {
                $outbound = MarketingMessage::query()->where('meta_message_id', $quoted)->where('direction', 'outbound')->first();
                if ($outbound !== null && OutreachTemplateMessage::isTemplate($outbound->metadata)) {
                    if (! in_array($outbound->status, ['sent', 'delivered', 'read'], true)
                        || data_get($outbound->metadata, self::META.'.source') !== 'graph_ack'
                        || data_get($outbound->metadata, self::META.'.business_phone_number_id') !== $this->businessPhone()
                        || data_get($outbound->metadata, self::META.'.waba_id') !== $this->waba()) {
                        $this->conflict();
                    }
                    $destination = DB::table(WhatsappDestination::TABLE)->where('lead_id', $outbound->conversation?->lead_id)->first();
                    if ($destination === null) {
                        $this->conflict();
                    }
                    $candidates[(int) $destination->id] = true;
                    if ($holdDestinations === []) {
                        $holdDestinations[(int) $destination->id] = true;
                    }
                }
            }
            if ($candidates === []) {
                return null;
            }
            $this->assertAuthenticatedEvent($event, $parsed);
            $authenticated = true;
            if (count($candidates) !== 1) {
                $this->conflict();
            }
            if ($ids === []) {
                $this->conflict();
            }
            $destination = DB::table(WhatsappDestination::TABLE)->where('id', array_key_first($candidates))->first();
            if ($destination === null) {
                $this->conflict();
            }
            // Compatibilidad de destinos antiguos ya conocidos: no crear aliases ni
            // ampliar su autoridad sin la prueba explícita del nuevo registro.
            if (! WhatsappDestination::hasPreparationProof($destination)) {
                $known = MarketingLead::query()->find($destination->lead_id);
                if ($destination->revoked_at === null && $known !== null && in_array($known->meta_user_id, $ids, true)) {
                    return null;
                }
                $this->conflict();
            }
            $phone ??= PhoneKey::normalize(DB::table('marketing_leads')->where('id', $destination->lead_id)->value('phone'));
            if ($phone === null) {
                $this->conflict();
            }

            return $this->attach($destination, $ids, $phone, 'signed_webhook', (int) $event->id, function () use ($parsed, $destination): void {
                $previous = MarketingMessage::query()->where('meta_message_id', $parsed['message_id'])->first();
                if ($previous !== null && ($previous->direction !== 'inbound' || (int) $previous->conversation?->lead_id !== (int) $destination->lead_id
                    || $previous->body !== ($parsed['text'] ?? null))) {
                    $this->conflict();
                }
            }, WhatsappDestination::preparationEnabled());
        } catch (OutreachException $error) {
            if ($error->errorCode === 'provider_identity_unverifiable' && count($holdDestinations) === 1) {
                // attach() ya revirtió cualquier escritura. Solo una fuente
                // auténtica puede invalidar el destino explícito identificado
                // por su teléfono/contexto; nunca el otro dueño de un alias.
                if (! $authenticated) {
                    $this->assertAuthenticatedEvent($event, $parsed);
                }
                $this->holdAuthenticatedConflict((int) array_key_first($holdDestinations), $event);
            }
            throw $error;
        }
    }

    private function holdAuthenticatedConflict(int $destinationId, MetaWebhookEvent $event): void
    {
        $candidate = DB::table(WhatsappDestination::TABLE)->where('id', $destinationId)->first();
        if ($candidate === null) {
            return;
        }
        DB::transaction(function () use ($candidate, $event): void {
            $member = DB::table('members')->where('id', $candidate->member_id)->lockForUpdate()->first();
            $lead = MarketingLead::query()->whereKey($candidate->lead_id)->lockForUpdate()->first();
            $row = DB::table(WhatsappDestination::TABLE)->where('id', $candidate->id)->lockForUpdate()->first();
            if ($member === null || $lead === null || $row === null || $row->revoked_at !== null
                || ! WhatsappDestination::hasPreparationProof($row) || (int) $lead->member_id !== (int) $member->id
                || (int) $row->member_id !== (int) $member->id || (int) $row->lead_id !== (int) $lead->id
                || $lead->channel !== 'whatsapp' || PhoneRef::fromRaw($member->phone) !== $row->phone_ref
                || PhoneRef::fromRaw($lead->phone) !== $row->phone_ref) {
                return;
            }
            DB::table(WhatsappDestination::TABLE)->where('id', $row->id)->update(['revoked_at' => now()]);
            AuditLog::create(['action' => 'status', 'module' => 'commercial_automation', 'entity' => 'whatsapp_destination_identity_hold',
                'entity_id' => (string) $row->id, 'actor_id' => null, 'actor_name' => 'Meta verificado · H9', 'actor_role' => 'system',
                'summary' => 'Destino retenido por conflicto autenticado de identidad; requiere revisión humana. No se modificó C9.',
                'metadata' => ['destination_id' => $row->id, 'member_id' => $member->id, 'lead_id' => $lead->id,
                    'phone_ref' => $row->phone_ref, 'source_event_id' => $event->id, 'reason' => 'authenticated_provider_identity_conflict'],
                'created_at' => now()]);
        }, 3);
    }

    /** Baja segura de una lista cerrada y un mensaje auténtico; jamás opt-in. */
    public function recordAuthenticatedOptOut(MetaWebhookEvent $event, array $parsed, MarketingLead $lead, MarketingMessage $message): void
    {
        if (! WhatsappSignals::isOptOutText($message->body) || $message->direction !== 'inbound') {
            return;
        }
        $destination = DB::table(WhatsappDestination::TABLE)->where('lead_id', $lead->id)->first();
        if ($destination === null || ! WhatsappDestination::hasPreparationProof($destination)) {
            return;
        }
        $this->assertAuthenticatedEvent($event, $parsed);
        if ($message->meta_message_id !== ($parsed['message_id'] ?? null) || $message->body !== ($parsed['text'] ?? null)
            || (int) $message->conversation?->lead_id !== (int) $lead->id) {
            $this->conflict();
        }
        DB::transaction(function () use ($destination, $lead, $event, $message): void {
            $member = DB::table('members')->where('id', $destination->member_id)->lockForUpdate()->first();
            $fresh = MarketingLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $row = DB::table(WhatsappDestination::TABLE)->where('id', $destination->id)->lockForUpdate()->first();
            if ($member === null || $row === null || $row->revoked_at !== null || (int) $fresh->member_id !== (int) $member->id
                || ! WhatsappDestination::hasPreparationProof($row) || PhoneRef::fromRaw($member->phone) !== $row->phone_ref
                || PhoneRef::fromRaw($fresh->phone) !== $row->phone_ref) {
                $this->conflict();
            }
            $clientId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'ironbody:h9:signed-opt-out:'.$message->id.':commercial')->toString();
            if (DB::table('outreach_consents')->where('client_request_id', $clientId)->exists()) {
                return;
            }
            DB::table('outreach_consents')->insert(['uuid' => Uuid::uuid4()->toString(), 'client_request_id' => $clientId,
                'subject_key' => SubjectKey::member((int) $member->id), 'member_id' => $member->id, 'lead_id' => null,
                'purpose' => 'commercial', 'channel' => 'whatsapp', 'kind' => 'revoked', 'request_uuid' => null,
                'source' => 'member_request', 'evidence' => 'Baja explícita recibida por WhatsApp; mensaje firmado conservado en el historial.',
                'legal_version' => null, 'legal_hash' => null, 'phone_ref' => $row->phone_ref, 'actor_type' => 'system',
                'recorded_by_admin_id' => null, 'recorded_by_name' => 'Meta verificado · H9 (BAJA)', 'recorded_by_role' => null,
                'confirmed_by_admin_id' => null, 'confirmed_by_name' => null, 'confirmed_by_role' => null,
                'redacted_at' => null, 'created_at' => now()]);
            AuditLog::create(['action' => 'status', 'module' => 'commercial_automation', 'entity' => 'whatsapp_signed_opt_out',
                'entity_id' => (string) $row->id, 'actor_id' => null, 'actor_name' => 'Meta verificado · H9', 'actor_role' => 'system',
                'summary' => 'Retirada comercial expresa registrada desde un mensaje WhatsApp firmado; sin modificar autorizaciones anteriores.',
                'metadata' => ['destination_id' => $row->id, 'member_id' => $member->id, 'lead_id' => $fresh->id,
                    'phone_ref' => $row->phone_ref, 'source_event_id' => $event->id, 'source_message_id' => $message->id], 'created_at' => now()]);
        }, 3);
    }

    private function assertAuthenticatedEvent(MetaWebhookEvent $event, array $parsed): void
    {
        $fresh = MetaWebhookEvent::query()->find($event->id);
        if ($fresh === null || $fresh->object !== 'whatsapp_business_account' || $fresh->payload_hash !== $event->payload_hash
            || $this->businessPhone() === '' || $this->waba() === '' || ($parsed['phone_number_id'] ?? null) !== $this->businessPhone()) {
            $this->conflict();
        }
        $matched = false;
        foreach ((array) ($fresh->payload['entry'] ?? []) as $entry) {
            if (($entry['id'] ?? null) !== $this->waba()) {
                continue;
            }
            foreach (app(MetaWebhookService::class)->parseEvents(['object' => 'whatsapp_business_account', 'entry' => [$entry]]) as $original) {
                if ($original === $parsed && ($original['kind'] ?? null) === 'message' && is_string($original['message_id'] ?? null) && $original['message_id'] !== '') {
                    $matched = true;
                }
            }
        }
        if (! $matched) {
            $this->conflict();
        }
    }

    private function attach(object $destination, array $ids, string $phone, string $source, int $sourceId, callable $after, bool $observe = true): MarketingLead
    {
        if (($observe && ! WhatsappDestination::preparationEnabled()) || $ids === [] || $this->businessPhone() === '' || $this->waba() === '') {
            $this->conflict();
        }
        foreach ($ids as $kind => $id) {
            if (! in_array($kind, ['wa_id', 'user_id'], true) || ! self::validId($id)) {
                $this->conflict();
            }
        }

        return DB::transaction(function () use ($destination, $ids, $phone, $source, $sourceId, $after, $observe): MarketingLead {
            $refs = array_map(self::reference(...), array_values($ids));
            sort($refs);
            if (DB::getDriverName() === 'pgsql') {
                foreach ($refs as $ref) {
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['h9-provider:'.$this->businessPhone().':'.$ref]);
                }
            }
            $member = DB::table('members')->where('id', $destination->member_id)->lockForUpdate()->first();
            $lead = MarketingLead::query()->whereKey($destination->lead_id)->lockForUpdate()->first();
            $row = DB::table(WhatsappDestination::TABLE)->where('id', $destination->id)->lockForUpdate()->first();
            $ref = PhoneRef::fromRaw($phone);
            if ($member === null || $lead === null || $row === null || $row->revoked_at !== null || ! WhatsappDestination::hasPreparationProof($row)
                || (int) $row->member_id !== (int) $member->id || (int) $row->lead_id !== (int) $lead->id || (int) $lead->member_id !== (int) $member->id
                || $lead->channel !== 'whatsapp' || $ref === null || $row->phone_ref !== $ref
                || PhoneKey::normalize($member->phone) !== $phone || PhoneKey::normalize($lead->phone) !== $phone) {
                $this->conflict();
            }
            // La comprobación valida una pareja ya verificada, no busca ni
            // enlaza miembros por coincidencia de teléfono.
            $key = SubjectKey::member((int) $member->id);
            $subject = (new SubjectResolver)->forKeys([$key])[$key];
            foreach (DB::table('members')->whereNotNull('phone')->get(['id', 'phone']) as $other) {
                if (! in_array((int) $other->id, $subject->memberIds, true) && PhoneKey::normalize($other->phone) === $phone) {
                    $this->conflict();
                }
            }
            foreach (MarketingLead::query()->where('channel', 'whatsapp')->whereKeyNot($lead->id)->get(['id', 'phone', 'meta_user_id']) as $other) {
                if ((! in_array((int) $other->id, $subject->leadIds, true) && PhoneKey::normalize($other->phone) === $phone) || in_array($other->meta_user_id, $ids, true)) {
                    $this->conflict();
                }
            }
            if ($lead->meta_user_id !== null && $lead->meta_user_id !== '' && ! in_array($lead->meta_user_id, $ids, true)
                && ! $this->hasObservedIdentity((int) $row->id, (int) $lead->id, $ref, $lead->meta_user_id)) {
                $this->conflict();
            }
            $created = [];
            foreach ($ids as $kind => $id) {
                $providerRef = self::reference($id);
                $existing = DB::table(self::TABLE)->where('business_phone_number_id', $this->businessPhone())->where('provider_ref', $providerRef)->first();
                if ($existing !== null) {
                    if ((int) $existing->destination_id !== (int) $row->id || (int) $existing->lead_id !== (int) $lead->id
                        || $existing->phone_ref !== $ref || $existing->waba_id !== $this->waba()) {
                        $this->conflict();
                    }

                    continue;
                }
                if (! $observe) {
                    $this->conflict();
                }
                DB::table(self::TABLE)->insert(['destination_id' => $row->id, 'member_id' => $member->id, 'lead_id' => $lead->id,
                    'business_phone_number_id' => $this->businessPhone(), 'waba_id' => $this->waba(), 'provider_kind' => $kind,
                    'provider_ref' => $providerRef, 'provider_id_encrypted' => Crypt::encryptString($id), 'phone_ref' => $ref,
                    'source_kind' => $source, 'source_id' => $sourceId, 'created_at' => now()]);
                $created[] = $providerRef;
            }
            $filled = $observe && ($lead->meta_user_id === null || $lead->meta_user_id === '');
            if ($filled) {
                $lead->forceFill(['meta_user_id' => $ids['wa_id'] ?? $ids['user_id']])->save();
            }
            $after();
            if ($created !== [] || $filled) {
                AuditLog::create(['action' => 'update', 'module' => 'commercial_automation', 'entity' => 'whatsapp_provider_identity',
                    'entity_id' => (string) $row->id, 'actor_id' => null, 'actor_name' => 'Meta verificado · H9', 'actor_role' => 'system',
                    'summary' => 'Identidad del proveedor observada y vinculada al destino previamente verificado; sin conceder consentimiento.',
                    'metadata' => ['destination_id' => $row->id, 'member_id' => $member->id, 'lead_id' => $lead->id,
                        'phone_ref' => $ref, 'provider_refs' => $created, 'source_kind' => $source, 'source_id' => $sourceId,
                        'business_phone_number_id' => $this->businessPhone(), 'waba_id' => $this->waba()], 'created_at' => now()]);
            }

            return $lead;
        }, 3);
    }

    private function ids(mixed $waId, mixed $userId): array
    {
        $ids = [];
        if (is_string($waId) && self::validId($waId)) {
            $ids['wa_id'] = $waId;
        }
        if (is_string($userId) && preg_match('/\A[A-Z]{2}\.(?:ENT\.)?[A-Za-z0-9]{1,128}\z/D', $userId) === 1) {
            $ids['user_id'] = $userId;
        }

        return $ids;
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A(?:[0-9]{5,32}|[A-Z]{2}\.(?:ENT\.)?[A-Za-z0-9]{1,128})\z/D', $id) === 1;
    }

    private static function reference(string $id): string
    {
        return hash_hmac('sha256', 'outreach-wa-provider/1|'.$id, SubjectRef::appKey());
    }

    private function businessPhone(): string
    {
        return (string) app(MetaAuthService::class)->phoneNumberId();
    }

    private function waba(): string
    {
        return (string) app(MetaAuthService::class)->wabaId();
    }

    private function conflict(): never
    {
        throw OutreachException::conflict('provider_identity_unverifiable', 'La identidad del proveedor requiere revisión; se conserva el evento original sin crear otro contacto.');
    }
}
