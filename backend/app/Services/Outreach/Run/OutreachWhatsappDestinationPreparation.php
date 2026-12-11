<?php

namespace App\Services\Outreach\Run;

use App\Models\AuditLog;
use App\Models\MarketingLead;
use App\Services\Audit\AuditTrail;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneKey;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappSignals;
use App\Support\Access\TrainerMemberScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Alta/vínculo humano explícito. C9 real antes de escribir; cero mensajes o hilos. */
final class OutreachWhatsappDestinationPreparation
{
    public function __construct(
        private readonly WhatsappPreparationConsent $consents = new WhatsappPreparationConsent,
        private readonly AuditTrail $audit = new AuditTrail,
    ) {}

    public function status(Request $request, int $memberId, ?string $legalProfile = null): array
    {
        $access = OutreachAccess::require($request, OutreachAccess::VIEW);
        $this->assertVisible($access, $memberId);
        $state = $this->consents->forMember($memberId, $legalProfile);
        $member = $state['member'];
        $subject = $state['subject'];
        $rows = $this->matchingLeads($state['phone']);
        $destination = DB::table(WhatsappDestination::TABLE)->whereIn('member_id', $subject->memberIds)->first();
        $blockers = [];
        if (! WhatsappDestination::preparationEnabled()) {
            $blockers[] = self::blocker('contact_preparation_disabled');
        }
        if (($reason = $this->adultReason($member)) !== null) {
            $blockers[] = self::blocker($reason);
        }
        if (! $state['confirmed']) {
            $blockers[] = self::blocker($state['reason']);
        }
        if ($destination !== null) {
            $blockers[] = self::blocker('destination_already_registered');
        }
        if ($this->sharedMember($state['phone'], $subject->memberIds)) {
            $blockers[] = self::blocker('destination_ambiguous');
        }
        foreach ($rows as $lead) {
            if (($lead->member_id !== null && (int) $lead->member_id !== $memberId)
                || ($lead->channel !== 'whatsapp' && ! in_array((int) ($lead->member_id ?? 0), $subject->memberIds, true))) {
                $blockers[] = self::blocker('destination_ambiguous');
                break;
            }
        }
        $wa = array_values(array_filter($rows, static fn (object $row): bool => $row->channel === 'whatsapp'));
        $conversations = $wa === [] ? [] : DB::table('marketing_conversations')->whereIn('lead_id', array_map(static fn ($l) => $l->id, $wa))
            ->where('channel', 'whatsapp')->distinct()->pluck('lead_id')->map(static fn ($id): int => (int) $id)->all();
        $contacts = array_map(static fn (object $lead): array => [
            'id' => (int) $lead->id, 'label' => trim((string) $lead->name) !== '' ? $lead->name : 'Contacto #'.$lead->id,
            'phoneMasked' => self::masked(PhoneKey::normalize($lead->phone)), 'linkedMemberId' => $lead->member_id === null ? null : (int) $lead->member_id,
            'providerIdentity' => self::providerState($destination, $lead, $state['phone']),
            'hasWhatsappConversation' => in_array((int) $lead->id, $conversations, true),
        ], $wa);
        $destinationLead = $destination === null ? null : DB::table('marketing_leads')->where('id', $destination->lead_id)->first();

        return [
            'ok' => true, 'can' => ['prepare' => $this->canPrepare($access)],
            'member' => ['id' => $memberId, 'label' => $member->full_name, 'phoneMasked' => self::masked($state['phone']), 'phoneRef' => $state['phoneRef']],
            'consent' => ['status' => $state['status'], 'confirmed' => $state['confirmed']] + ($legalProfile === null ? [] : ['legalProfile' => $legalProfile, 'grantUuid' => $state['grantUuid'], 'requestUuid' => $state['requestUuid']]),
            'destination' => $destination === null ? null : [
                'uuid' => $destination->uuid, 'leadId' => (int) $destination->lead_id, 'revoked' => $destination->revoked_at !== null,
                'providerIdentity' => $destinationLead === null ? 'pending' : self::providerState($destination, $destinationLead, $state['phone']),
            ],
            'existingContacts' => $contacts, 'canCreate' => $state['phone'] !== null && $wa === [] && ! $this->sharedMember($state['phone'], $subject->memberIds),
            'blockers' => array_values(array_unique($blockers, SORT_REGULAR)),
        ];
    }

    public function prepare(Request $request, array $in): array
    {
        $access = OutreachAccess::require($request, OutreachAccess::CONSENTS_CONFIRM);
        $this->assertVisible($access, (int) ($in['memberId'] ?? 0));
        if (! $this->canPrepare($access)) {
            throw OutreachException::forbidden('ultron.person_bindings_manage');
        }
        if (! WhatsappDestination::preparationEnabled()) {
            throw OutreachException::conflict('contact_preparation_disabled', self::blocker('contact_preparation_disabled')['message']);
        }
        $errors = OutreachConsents::evidenceErrors($in['evidence'] ?? null);
        if (! in_array($in['mode'] ?? null, ['create', 'reuse'], true)
            || ! is_int($in['memberId'] ?? null) || $in['memberId'] < 1
            || ! is_string($in['phoneRef'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $in['phoneRef']) !== 1
            || ! Str::isUuid($in['clientRequestId'] ?? '')
            || ($in['identityAttested'] ?? false) !== true || ($in['numberOwnershipAttested'] ?? false) !== true
            || (($in['mode'] ?? '') === 'reuse' && (! is_int($in['leadId'] ?? null) || $in['leadId'] < 1))
            || (($in['mode'] ?? '') === 'create' && array_key_exists('leadId', $in))) {
            $errors['destination'] = ['explicit_verified_identity_required'];
        }
        if (! is_string($in['authorizationReference'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9 .:_\/-]{9,179}$/D', $in['authorizationReference']) !== 1
            || self::obviousContactReference($in['authorizationReference'])) {
            $errors['authorizationReference'] = ['invalid'];
        }
        if (array_diff(array_keys($in), ['mode', 'memberId', 'leadId', 'phoneRef', 'clientRequestId', 'authorizationReference', 'evidence', 'identityAttested', 'numberOwnershipAttested', 'legalProfile']) !== []) {
            $errors['destination'] = ['unsupported_fields'];
        }
        if ($errors !== []) {
            throw OutreachException::invalid($errors);
        }
        if (($in['legalProfile'] ?? null) !== null && $in['legalProfile'] !== OutreachConsentConfig::TOTAL_ACCESS_PROFILE) {
            throw OutreachException::invalid(['legalProfile' => ['invalid']]);
        }
        $person = (new OutreachPublishedStrategies)->personOf($access->id());
        $requestHash = hash('sha256', json_encode([
            'actor' => $access->id(), 'person' => $person['identityId'], 'mode' => $in['mode'], 'member' => $in['memberId'],
            'lead' => $in['leadId'] ?? null, 'phoneRef' => $in['phoneRef'], 'reference' => $in['authorizationReference'], 'evidence' => $in['evidence'],
        ] + (($in['legalProfile'] ?? null) === null ? [] : ['legalProfile' => $in['legalProfile']]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        try {
            return DB::transaction(function () use ($request, $access, $person, $in, $requestHash): array {
                // Un mismo número y sus operaciones se serializan antes de member→lead→destino.
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['outreach-whatsapp-prepare:'.$in['phoneRef']]);
                }
                $member = DB::table('members')->where('id', $in['memberId'])->lockForUpdate()->first();
                if ($member === null) {
                    throw OutreachException::notFound('member');
                }
                $state = $this->consents->forMember($in['memberId'], $in['legalProfile'] ?? null);
                if (! hash_equals((string) $state['phoneRef'], $in['phoneRef'])) {
                    throw OutreachException::conflict('destination_phone_changed', self::blocker('destination_phone_changed')['message']);
                }
                if (! $state['confirmed']) {
                    throw OutreachException::conflict($state['reason'], self::blocker($state['reason'])['message']);
                }
                if (($reason = $this->adultReason($member)) !== null) {
                    throw OutreachException::conflict($reason, self::blocker($reason)['message']);
                }
                $previous = DB::table(WhatsappDestination::TABLE)->where('client_request_id', strtolower($in['clientRequestId']))->first();
                if ($previous !== null) {
                    if ($previous->preparation_request_hash !== $requestHash || $previous->revoked_at !== null
                        || (int) $previous->member_id !== $in['memberId'] || $previous->phone_ref !== $in['phoneRef']) {
                        throw OutreachException::conflict('destination_idempotency_conflict', 'La referencia corresponde a otra operación o ya no está vigente.');
                    }
                    $lead = MarketingLead::query()->whereKey($previous->lead_id)->lockForUpdate()->first();
                    if ($lead === null || (int) $lead->member_id !== $in['memberId'] || $lead->channel !== 'whatsapp'
                        || PhoneKey::normalize($lead->phone) !== $state['phone'] || ! $lead->canReplyReactively()) {
                        throw OutreachException::conflict('destination_identity_changed', 'La pareja de socio y contacto cambió; requiere revisión humana.');
                    }

                    return ['http' => 200, 'ok' => true, 'prepared' => self::present($previous, $lead, $state['phone']), 'replayed' => true] + $this->consentProof($previous, $in['legalProfile'] ?? null);
                }
                if (DB::table(WhatsappDestination::TABLE)->whereIn('member_id', $state['subject']->memberIds)->orWhere('phone_ref', $in['phoneRef'])->exists()) {
                    throw OutreachException::conflict('destination_already_registered', self::blocker('destination_already_registered')['message']);
                }
                if ($this->sharedMember($state['phone'], $state['subject']->memberIds)) {
                    throw OutreachException::conflict('destination_ambiguous', self::blocker('destination_ambiguous')['message']);
                }
                $matches = $this->matchingLeads($state['phone']);
                $lead = null;
                if ($in['mode'] === 'reuse') {
                    $lead = MarketingLead::query()->whereKey($in['leadId'])->lockForUpdate()->first();
                    if ($lead === null || $lead->channel !== 'whatsapp' || PhoneKey::normalize($lead->phone) !== $state['phone']) {
                        throw OutreachException::conflict('destination_contact_mismatch', 'El contacto elegido no corresponde al número verificado.');
                    }
                    if ($lead->member_id !== null && (int) $lead->member_id !== $in['memberId']) {
                        throw OutreachException::conflict('destination_linked_elsewhere', 'El contacto ya pertenece a otra ficha; no se reasigna.');
                    }
                } elseif (array_filter($matches, static fn (object $row): bool => $row->channel === 'whatsapp') !== []) {
                    throw OutreachException::conflict('destination_contact_exists', 'Ya hay contactos para revisar: elige explícitamente su ID.');
                }
                foreach ($matches as $other) {
                    if (($lead !== null && (int) $other->id === (int) $lead->id) || in_array((int) $other->id, $state['subject']->leadIds, true)) {
                        continue;
                    }
                    throw OutreachException::conflict('destination_ambiguous', self::blocker('destination_ambiguous')['message']);
                }
                if ($lead !== null && (! $lead->canReplyReactively() || (new WhatsappSignals)->everPossiblyOptedOut([(int) $lead->id]))) {
                    throw OutreachException::conflict('destination_contact_blocked', self::blocker('destination_contact_blocked')['message']);
                }
                $linkBefore = $lead?->member_id;
                $linkChanged = $lead === null || $lead->member_id === null;
                if ($lead === null) {
                    // Alta comercial real: sin actividad, identidad Meta o consentimiento legado inventados.
                    $lead = MarketingLead::create([
                        'channel' => 'whatsapp', 'source' => 'outreach_verified', 'member_id' => $in['memberId'], 'name' => $member->full_name,
                        'phone' => $state['phone'], 'meta_user_id' => null, 'status' => MarketingLead::STATUS_NEW,
                        'temperature' => MarketingLead::STATUS_COLD, 'consent_status' => MarketingLead::CONSENT_UNKNOWN,
                        'do_not_contact' => false, 'first_message_at' => null, 'last_message_at' => null,
                    ]);
                } elseif ($lead->member_id === null) {
                    $lead->forceFill(['member_id' => $in['memberId']])->save();
                }
                $uuid = (string) Str::uuid();
                DB::table(WhatsappDestination::TABLE)->insert([
                    'uuid' => $uuid, 'client_request_id' => strtolower($in['clientRequestId']), 'member_id' => $in['memberId'], 'lead_id' => $lead->id,
                    'phone_ref' => $in['phoneRef'], 'verified_by_admin_id' => $access->id(), 'verified_by_identity_id' => $person['identityId'],
                    'authorization_reference' => $in['authorizationReference'], 'evidence' => $in['evidence'], 'verified_at' => now(), 'revoked_at' => null,
                    'preparation_mode' => 'member_first_contact', 'consent_uuid' => $state['grantUuid'], 'preparation_request_hash' => $requestHash,
                ]);
                // C9 puede retirarse mientras se verifica: si ya llegó su retirada, se revierte toda el alta.
                $current = $this->consents->forMember($in['memberId'], $in['legalProfile'] ?? null);
                if (! $current['confirmed'] || $current['phoneRef'] !== $in['phoneRef']) {
                    throw OutreachException::conflict('consent_changed', 'La autorización cambió durante la operación. No se guardó la preparación.');
                }
                $this->audit->record($request, [
                    'action' => 'create', 'module' => 'commercial_automation', 'entity' => 'whatsapp_destination', 'entity_id' => $uuid,
                    'summary' => $in['mode'] === 'create' ? 'Contacto WhatsApp creado y vinculado explícitamente; sin mensajes.' : 'Destino WhatsApp de contacto existente preparado explícitamente; sin mensajes.',
                    'changes' => $linkChanged ? [['field' => 'member_id', 'from' => $linkBefore, 'to' => (string) $in['memberId']]] : [],
                    'metadata' => ['mode' => $in['mode'], 'member_id' => $in['memberId'], 'lead_id' => $lead->id, 'phone_ref' => $in['phoneRef'],
                        'consent_uuid' => $state['grantUuid'], 'authorization_reference' => $in['authorizationReference']] + (($in['legalProfile'] ?? null) === null ? [] : ['legal_profile' => $in['legalProfile']]),
                ]);
                $row = DB::table(WhatsappDestination::TABLE)->where('uuid', $uuid)->first();

                return ['http' => 201, 'ok' => true, 'prepared' => self::present($row, $lead, $state['phone']), 'replayed' => false] + $this->consentProof($row, $in['legalProfile'] ?? null);
            }, 3);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23505', '23000'], true)) {
                throw OutreachException::conflict('destination_registration_conflict', 'Otra operación ya utilizó el destino o la referencia. No se duplicó el contacto.');
            }
            throw $e;
        }
    }

    private function assertVisible(OutreachAccess $access, int $memberId): void
    {
        if (! $access->actor->isActive()) {
            throw OutreachException::forbidden(OutreachAccess::VIEW);
        }
        foreach (['members.view', 'marketing.view'] as $permission) {
            if (! $access->can($permission)) {
                throw OutreachException::forbidden($permission);
            }
        }
        if ($access->actor->isScopedTrainer() && ! app(TrainerMemberScope::class)->allowsMember($memberId)) {
            throw OutreachException::notFound('member');
        }
    }

    private function consentProof(object $destination, ?string $profile): array
    {
        if ($profile === null) {
            return [];
        }
        $metadata = AuditLog::query()->where('entity', 'whatsapp_destination')->where('entity_id', $destination->uuid)->where('action', 'create')->value('metadata');
        $grant = DB::table(OutreachConsentFacts::TABLE)->where('uuid', $destination->consent_uuid)->where('kind', 'granted')->first(['uuid', 'request_uuid']);
        if (! is_array($metadata) || ($metadata['legal_profile'] ?? null) !== $profile
            || ($metadata['consent_uuid'] ?? null) !== $destination->consent_uuid || $grant === null || $grant->request_uuid === null) {
            throw OutreachException::conflict('destination_consent_proof_missing', 'No se pudo comprobar el alcance auditado de esta preparación.');
        }

        return ['consentProof' => ['legalProfile' => $profile, 'grantUuid' => $grant->uuid, 'requestUuid' => $grant->request_uuid]];
    }

    private function canPrepare(OutreachAccess $access): bool
    {
        return $access->actor->isActive() && $access->can(OutreachAccess::CONSENTS_CONFIRM) && $access->can('ultron.person_bindings_manage')
            && (new OutreachPublishedStrategies)->personOf($access->id()) !== null;
    }

    private function adultReason(object $member): ?string
    {
        $birth = is_string($member->birth_date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $member->birth_date) === 1
            ? Carbon::createFromFormat('!Y-m-d', $member->birth_date) : null;

        return $member->status === 'active' && in_array($member->is_minor, [false, 0, '0'], true)
            && $birth !== null && $birth->format('Y-m-d') === $member->birth_date && $birth->age >= 18 ? null : 'adult_identity_required';
    }

    private function sharedMember(?string $phone, array $ownIds): bool
    {
        if ($phone === null) {
            return false;
        }
        foreach (DB::table('members')->whereNotNull('phone')->get(['id', 'phone']) as $member) {
            if (! in_array((int) $member->id, $ownIds, true) && PhoneKey::normalize($member->phone) === $phone) {
                return true;
            }
        }

        return false;
    }

    private function matchingLeads(?string $phone): array
    {
        return $phone === null ? [] : DB::table('marketing_leads')->whereNotNull('phone')->orderBy('id')
            ->get(['id', 'name', 'phone', 'channel', 'member_id', 'meta_user_id'])
            ->filter(static fn ($row): bool => PhoneKey::normalize($row->phone) === $phone)->values()->all();
    }

    private static function masked(?string $phone): ?string
    {
        return $phone === null ? null : '•••• '.substr($phone, -4);
    }

    private static function providerState(?object $destination, object $lead, ?string $phone): string
    {
        if ($phone === null) {
            return 'pending';
        }
        $row = $destination !== null && (int) $destination->lead_id === (int) $lead->id ? $destination : (object) ['id' => 0, 'phone_ref' => ''];

        return WhatsappDestination::providerKnown($row, $lead, $phone) ? 'known' : 'pending';
    }

    private static function present(object $row, object $lead, string $phone): array
    {
        return ['uuid' => $row->uuid, 'memberId' => (int) $row->member_id, 'leadId' => (int) $row->lead_id,
            'phoneMasked' => self::masked($phone), 'providerIdentity' => self::providerState($row, $lead, $phone)];
    }

    private static function blocker(string $code): array
    {
        $messages = [
            'contact_preparation_disabled' => 'La preparación del canal está deshabilitada; requiere activación técnica aprobada.',
            'destination_phone_required' => 'Completa y verifica primero el WhatsApp de la ficha del socio.',
            'destination_phone_changed' => 'El número cambió; vuelve a comprobar la ficha y su autorización.',
            'consent_legal_text_missing' => 'Falta configurar el texto comercial C9 aprobado.',
            'consent_required' => 'Registra y confirma la autorización comercial C9 real para el número actual.',
            'consent_revoked' => 'La autorización de contacto está retirada.',
            'consent_phone_changed' => 'La autorización confirmada corresponde a otro número.',
            'destination_contact_blocked' => 'Hay una negativa, baja o dato de permiso no reconocido. No se prepara el contacto.',
            'adult_identity_required' => 'Se requiere un socio adulto activo con edad comprobada.',
            'destination_already_registered' => 'El destino ya tiene una preparación; revisa su historial en lugar de crear otro.',
            'destination_ambiguous' => 'El número tiene una asociación ambigua que debe resolver una persona.',
        ];

        return ['code' => $code, 'message' => $messages[$code] ?? 'Revisa el requisito pendiente antes de preparar el contacto.'];
    }

    /** Bloquea teléfonos/documentos obvios sin confundir fechas ISO o UUID de expediente. */
    private static function obviousContactReference(string $value): bool
    {
        if (Str::isUuid($value)) {
            return false;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            return false;
        }
        $compact = preg_replace('/[ .:_\/-]/', '', $value);

        return (is_string($compact) && preg_match('/^[0-9]{7,}$/D', $compact) === 1)
            || preg_match('/^(?:tel(?:efono)?|cel(?:ular)?|whatsapp|wa|cc|ce|ti|doc(?:umento)?)[ .:_\/-]*[0-9 .:_\/-]{7,}$/iD', $value) === 1;
    }
}
