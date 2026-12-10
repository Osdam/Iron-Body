<?php

namespace App\Services\Outreach\Run;

use App\Models\MarketingLead;
use App\Services\Audit\AuditTrail;
use App\Services\Outreach\Facts\PhoneKey;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectKey;
use App\Services\Outreach\Facts\SubjectResolver;
use App\Services\Outreach\Facts\WhatsappDestination;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Preparación EXPLÍCITA por un responsable identificado; sin endpoint público,
 * sin alta automática, sin mensajes y sin inferir identidad por teléfono.
 * El vínculo member_id debe haberse confirmado/auditado antes. Esto acredita
 * el destino, NUNCA el consentimiento: el envío exige C9 aparte.
 */
final class OutreachWhatsappDestinations
{
    public function __construct(private readonly AuditTrail $audit = new AuditTrail) {}

    /**
     * @param  array{memberId:int,leadId:int,phoneRef:string,clientRequestId:string,authorizationReference:string,evidence:string,identityAttested:bool,numberOwnershipAttested:bool,providerIdentityAttested:bool}  $in
     * @return array{uuid:string,replayed:bool}
     */
    public function verify(Request $request, array $in): array
    {
        $access = OutreachAccess::require($request, OutreachAccess::CONSENTS_CONFIRM);
        if (! $access->actor->isActive() || ! $access->can('ultron.person_bindings_manage')) {
            throw OutreachException::forbidden('ultron.person_bindings_manage');
        }
        $person = (new OutreachPublishedStrategies)->personOf($access->id());
        if ($person === null) {
            throw new OutreachException('Se requiere la persona verificada de quien confirma.', 'person_binding_required', 403);
        }
        $errors = OutreachConsents::evidenceErrors($in['evidence'] ?? null);
        $reference = $in['authorizationReference'] ?? null;
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9][A-Za-z0-9 .:_\/-]{9,179}$/D', $reference) !== 1) {
            $errors['authorizationReference'] = ['invalid'];
        }
        if (! Str::isUuid($in['clientRequestId'] ?? '') || ! is_string($in['phoneRef'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $in['phoneRef']) !== 1
            || ! is_int($in['memberId'] ?? null) || $in['memberId'] < 1 || ! is_int($in['leadId'] ?? null) || $in['leadId'] < 1
            || ($in['identityAttested'] ?? false) !== true || ($in['numberOwnershipAttested'] ?? false) !== true
            || ($in['providerIdentityAttested'] ?? false) !== true) {
            $errors['destination'] = ['explicit_verified_identity_required'];
        }
        if ($errors !== []) {
            throw OutreachException::invalid($errors);
        }

        try {
            return DB::transaction(function () use ($request, $access, $person, $in): array {
                // Orden fijo en TODAS las operaciones de este registro.
                $member = DB::table('members')->where('id', $in['memberId'])->lockForUpdate()->first();
                $lead = MarketingLead::query()->whereKey($in['leadId'])->lockForUpdate()->first();
                if ($member === null || $lead === null || (int) $lead->member_id !== $in['memberId'] || $lead->channel !== 'whatsapp') {
                    throw OutreachException::conflict('destination_link_required', 'Confirma primero la pareja exacta de socio y contacto mediante el vínculo auditado.');
                }
                $birth = is_string($member->birth_date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $member->birth_date) === 1
                    ? Carbon::createFromFormat('!Y-m-d', $member->birth_date) : null;
                if ($member->status !== 'active' || ! in_array($member->is_minor, [false, 0, '0'], true) || $birth === null || $birth->format('Y-m-d') !== $member->birth_date || $birth->age < 18) {
                    throw OutreachException::conflict('adult_identity_required', 'Se requiere un socio adulto activo con edad comprobada.');
                }
                $phone = PhoneKey::normalize($lead->phone);
                if ($phone === null || $phone !== PhoneKey::normalize($member->phone) || ! hash_equals($in['phoneRef'], (string) PhoneRef::fromRaw($phone))) {
                    throw OutreachException::conflict('destination_phone_changed', 'El destino actual no coincide con el número verificado.');
                }
                if (PhoneKey::normalize($lead->meta_user_id) !== $phone) {
                    throw OutreachException::conflict('provider_identity_required', 'Se requiere el identificador WhatsApp auténtico ya conocido; no se deduce ni se inventa.');
                }
                if (! $lead->canReplyReactively()) {
                    throw OutreachException::conflict('destination_contact_blocked', 'El contacto tiene una negativa o un estado no reconocido.');
                }
                $subject = (new SubjectResolver)->forKeys([SubjectKey::member($in['memberId'])])[SubjectKey::member($in['memberId'])];
                // Teléfono compartido con OTRA persona/contacto no resuelto: no se adivina.
                foreach (DB::table('members')->whereNotNull('phone')->get(['id', 'phone']) as $other) {
                    if (! in_array((int) $other->id, $subject->memberIds, true) && PhoneKey::normalize($other->phone) === $phone) {
                        throw OutreachException::conflict('destination_ambiguous', 'El número está compartido y requiere resolución humana.');
                    }
                }
                foreach (DB::table('marketing_leads')->whereNotNull('phone')->get(['id', 'phone']) as $other) {
                    if (! in_array((int) $other->id, $subject->leadIds, true) && PhoneKey::normalize($other->phone) === $phone) {
                        throw OutreachException::conflict('destination_ambiguous', 'Hay otro contacto no vinculado para ese número.');
                    }
                }
                $previous = DB::table(WhatsappDestination::TABLE)->where('client_request_id', strtolower($in['clientRequestId']))->first();
                if ($previous !== null) {
                    $same = (int) $previous->member_id === $in['memberId'] && (int) $previous->lead_id === $in['leadId']
                        && $previous->phone_ref === $in['phoneRef'] && (int) $previous->verified_by_admin_id === $access->id()
                        && $previous->authorization_reference === $in['authorizationReference'] && $previous->evidence === $in['evidence']
                        && $previous->revoked_at === null;
                    if (! $same) {
                        throw OutreachException::conflict('destination_idempotency_conflict', 'La referencia ya corresponde a otra operación.');
                    }

                    return ['uuid' => $previous->uuid, 'replayed' => true];
                }
                if (DB::table(WhatsappDestination::TABLE)->where('member_id', $in['memberId'])->orWhere('lead_id', $in['leadId'])->orWhere('phone_ref', $in['phoneRef'])->exists()) {
                    throw OutreachException::conflict('destination_already_registered', 'El destino ya está registrado; revisa su historial antes de cambiarlo.');
                }
                $uuid = (string) Str::uuid();
                DB::table(WhatsappDestination::TABLE)->insert([
                    'uuid' => $uuid, 'client_request_id' => strtolower($in['clientRequestId']),
                    'member_id' => $in['memberId'], 'lead_id' => $in['leadId'], 'phone_ref' => $in['phoneRef'],
                    'verified_by_admin_id' => $access->id(), 'verified_by_identity_id' => $person['identityId'],
                    'authorization_reference' => $in['authorizationReference'], 'evidence' => $in['evidence'],
                    'verified_at' => now(), 'revoked_at' => null,
                ]);
                $this->audit->record($request, [
                    'action' => 'create', 'module' => 'commercial_automation', 'entity' => 'whatsapp_destination', 'entity_id' => $uuid,
                    'summary' => 'Destino WhatsApp verificado explícitamente; sin envío ni consentimiento nuevo.',
                    'metadata' => ['member_id' => $in['memberId'], 'lead_id' => $in['leadId'], 'phone_ref' => $in['phoneRef'],
                        'authorization_reference' => $in['authorizationReference'], 'verified_by_identity_id' => $person['identityId']],
                ]);

                return ['uuid' => $uuid, 'replayed' => false];
            }, 3);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23505', '23000'], true)) {
                throw OutreachException::conflict('destination_registration_conflict', 'Otra operación ya registró ese destino o esa referencia.');
            }
            throw $e;
        }
    }

    /** Retirar identidad es seguro y conserva el registro y la auditoría. */
    public function revoke(Request $request, string $uuid, string $reason): void
    {
        $access = OutreachAccess::require($request, OutreachAccess::CONSENTS_CONFIRM);
        if (! $access->actor->isActive() || OutreachConsents::evidenceErrors($reason) !== []) {
            throw OutreachException::invalid(['reason' => ['invalid']]);
        }
        DB::transaction(function () use ($request, $uuid, $reason): void {
            $row = DB::table(WhatsappDestination::TABLE)->where('uuid', strtolower($uuid))->lockForUpdate()->first();
            if ($row === null) {
                throw OutreachException::notFound('whatsapp_destination');
            }
            if ($row->revoked_at !== null) {
                return;
            }
            DB::table(WhatsappDestination::TABLE)->where('id', $row->id)->update(['revoked_at' => now()]);
            $this->audit->record($request, ['action' => 'update', 'module' => 'commercial_automation', 'entity' => 'whatsapp_destination',
                'entity_id' => $row->uuid, 'summary' => 'Destino WhatsApp revocado.', 'metadata' => ['reason' => $reason]]);
        }, 3);
    }
}
