<?php

namespace App\Services\Outreach\Facts;

use App\Services\Outreach\Run\OutreachConsentConfig;
use App\Services\Outreach\Run\OutreachWhatsappProviderIdentities;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Selector de SOLO LECTURA compartido por identidad, destinatario y C9.
 * Un número a secas nunca acredita destino: hilo real ya registrado, o alta
 * explícita y auditada H9 para la pareja socio/lead y el número actual.
 */
final class WhatsappDestination
{
    public const TABLE = 'outreach_whatsapp_destinations';

    public static function enabled(): bool
    {
        return config('outreach.whatsapp.verified_destinations_enabled', false) === true
            && OutreachConsentConfig::requiresConfirmedCommercialWhatsapp();
    }

    public static function preparationEnabled(): bool
    {
        return config('outreach.whatsapp.contact_preparation_enabled', false) === true;
    }

    /** Incluye retirados/obsoletos: una designación explícita no cae silenciosamente a otro contacto. */
    public static function verified(array $leadIds, array $memberIds = []): array
    {
        return self::enabled() ? self::registered($leadIds, $memberIds) : [];
    }

    /** Solo lectura de identidad histórica: disponible sin habilitar elegibilidad/envíos. */
    public static function registered(array $leadIds, array $memberIds = []): array
    {
        if (($leadIds === [] && $memberIds === []) || ! Schema::hasTable(self::TABLE)) {
            return [];
        }
        $rows = [];
        foreach (DB::table(self::TABLE.' as d')->leftJoin('members as m', 'm.id', '=', 'd.member_id')
            ->where(function ($q) use ($leadIds, $memberIds): void {
                $q->whereIn('d.lead_id', $leadIds)->orWhereIn('d.member_id', $memberIds);
            })->get(['d.*', 'm.phone as current_member_phone']) as $row) {
            $rows[(int) $row->lead_id] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<int,object>  $leads
     * @param  array<int,true>  $whatsappLeads
     * @param  array<int,object>  $verified
     */
    public static function lead(Subject $subject, array $leads, array $whatsappLeads, array $verified = []): ?int
    {
        $chosen = null;
        $ids = array_map('intval', $subject->leadIds);
        sort($ids);
        $designated = array_filter($verified, static fn (object $row): bool => in_array((int) $row->member_id, $subject->memberIds, true)
            || in_array((int) $row->lead_id, $ids, true));
        if (count($designated) > 1) {
            return null;
        }
        foreach ($ids as $id) {
            $lead = $leads[$id] ?? null;
            $phone = $lead === null ? null : PhoneKey::normalize($lead->phone);
            if ($phone === null) {
                continue;
            }
            $verifiedRow = $verified[$id] ?? null;
            $explicit = $verifiedRow !== null
                && $verifiedRow->revoked_at === null
                && ! self::hasUnresolvedAcknowledgement($verifiedRow)
                && ($lead->channel ?? null) === 'whatsapp'
                && self::providerReady($verifiedRow, $lead, $phone)
                && PhoneKey::normalize($verifiedRow->current_member_phone) === $phone
                && in_array((int) $verifiedRow->member_id, $subject->memberIds, true)
                && (int) ($lead->member_id ?? 0) === (int) $verifiedRow->member_id
                && hash_equals((string) $verifiedRow->phone_ref, (string) PhoneRef::fromRaw($phone));
            if ($explicit || ($designated === [] && isset($whatsappLeads[$id]))) {
                $chosen = $id;
            }
        }

        return $chosen;
    }

    /** Prueba histórica: una retirada posterior de C9 no borra la identidad de una BAJA real. */
    public static function hasPreparationProof(object $row): bool
    {
        if (($row->preparation_mode ?? null) !== 'member_first_contact' || ! is_string($row->preparation_request_hash ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $row->preparation_request_hash) !== 1
            || ! is_string($row->consent_uuid ?? null) || (int) $row->verified_by_admin_id < 1 || (int) $row->verified_by_identity_id < 1) {
            return false;
        }
        $key = SubjectKey::member((int) $row->member_id);
        $subject = (new SubjectResolver)->forKeys([$key])[$key] ?? null;
        if ($subject === null || ! $subject->resolved()) {
            return false;
        }

        return DB::table(OutreachConsentFacts::TABLE)->where('uuid', $row->consent_uuid)->where('kind', 'granted')
            ->where('purpose', 'commercial')->where('channel', 'whatsapp')->whereNotNull('confirmed_by_admin_id')
            ->whereColumn('confirmed_by_admin_id', '<>', 'recorded_by_admin_id')
            ->whereIn('subject_key', OutreachConsentFacts::keysOf($subject))->where('phone_ref', $row->phone_ref)->whereNotNull('request_uuid')
            ->whereNull('redacted_at')->where('created_at', '<=', $row->verified_at)->exists();
    }

    public static function providerKnown(object $row, object $lead, string $phone): bool
    {
        $id = $lead->meta_user_id ?? null;
        if (! is_string($id) || trim($id) === '') {
            return false;
        }
        if (preg_match('/^[0-9]{11,15}$/D', $id) === 1 && PhoneKey::normalize($id) === $phone) {
            return true;
        }

        return class_exists(OutreachWhatsappProviderIdentities::class)
            && app(OutreachWhatsappProviderIdentities::class)->hasObservedIdentity((int) $row->id, (int) $lead->id, (string) $row->phone_ref, $id);
    }

    /** La aceptación Meta no autoriza otro trabajo mientras su identidad esté en revisión. */
    public static function hasUnresolvedAcknowledgement(object $row): bool
    {
        if (($row->preparation_mode ?? null) !== 'member_first_contact') {
            return false;
        }
        $messages = DB::table('marketing_messages as m')->join('marketing_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.lead_id', (int) $row->lead_id)->where('m.direction', 'outbound')->whereNotNull('m.meta_message_id')->get(['m.metadata']);
        foreach ($messages as $message) {
            $metadata = is_string($message->metadata) ? json_decode($message->metadata, true) : $message->metadata;
            if (! is_array($metadata) || ($metadata['kind'] ?? null) !== 'outreach_template') {
                continue;
            }
            $observation = $metadata['outreach_provider_identity'] ?? null;
            if (is_array($observation) && in_array($observation['state'] ?? null, ['pending', 'unverifiable'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function providerReady(object $row, object $lead, string $phone): bool
    {
        if (self::providerKnown($row, $lead, $phone)) {
            return true;
        }

        // Las filas anteriores conservan el criterio 992: no se habilita un
        // pendiente legado sin prueba de la nueva preparación explícita.
        return empty($lead->meta_user_id) && self::hasPreparationProof($row);
    }
}
