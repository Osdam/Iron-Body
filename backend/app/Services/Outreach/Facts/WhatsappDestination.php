<?php

namespace App\Services\Outreach\Facts;

use App\Services\Outreach\Run\OutreachConsentConfig;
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

    /** Incluye retirados/obsoletos: una designación explícita no cae silenciosamente a otro contacto. */
    public static function verified(array $leadIds, array $memberIds = []): array
    {
        if (($leadIds === [] && $memberIds === []) || ! self::enabled() || ! Schema::hasTable(self::TABLE)) {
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
                && ($lead->channel ?? null) === 'whatsapp'
                && PhoneKey::normalize($lead->meta_user_id ?? null) === $phone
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
}
