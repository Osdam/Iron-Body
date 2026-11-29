<?php

namespace App\Services\Marketing\Ultron;

use App\Services\Marketing\SalesAgentDecisionSchema;

/**
 * Pure, deliberately bounded interpretation of commercial limit assertions.
 * The caller supplies ONE authorised plan and its operative access rules.
 * This neither repairs prose nor decides catalogue/channel eligibility.
 */
final class UltronCommercialLimitClaims
{
    public const VERSION = 'ultron-commercial-limit-claims/1';

    public const CONFLICT = 'commercial_limit_conflict';

    private const QUOTES = ['«' => '»', '“' => '”', '‘' => '’', '"' => '"', "'" => "'"];

    /** @return array{version:string,claims:list<array>,defects:list<array>,unresolved:list<array>} */
    public static function inspect(string $raw, array $plan, array $context = []): array
    {
        $out = ['version' => self::VERSION, 'claims' => [], 'defects' => [], 'unresolved' => []];
        $id = $plan['id'] ?? null;
        if (! is_int($id) || $id <= 0 || ! mb_check_encoding($raw, 'UTF-8')) {
            $out['unresolved'][] = ['reason' => 'invalid_limit_claim_input'];

            return $out;
        }
        [$visible, $opaque] = self::visibleProse($raw);
        $sourceFact = in_array($context['scope'] ?? null, ['catalogue_benefit', 'catalogue_condition'], true);
        if ($sourceFact && array_filter($opaque, static fn (array $span): bool => $span['kind'] !== 'asserted_quote') !== [] && self::claims($raw, self::words($raw)) !== []) {
            $out['unresolved'][] = ['reason' => 'catalogue_limit_fact_contains_nonasserted_text', 'plan_id' => $id];
        }
        foreach (self::segments($visible) as $segment) {
            $text = $segment['text'];
            $normal = self::words($text);
            if ($normal === '') {
                continue;
            }
            $candidates = self::claims($text, $normal);
            if ($candidates === []) {
                if (! self::otherAccessObject($normal) && preg_match('/\b(?:acceso|entradas?|ingresos?|vigencia|duracion)\b.*\b(?:ilimitad[oa]s?|sin limites?|sin topes?|indefinid[oa]|sin vencimiento)\b/', $normal) === 1) {
                    $out['unresolved'][] = ['reason' => 'limit_claim_dimension_unresolved', 'plan_id' => $id];
                }

                continue;
            }
            if (self::notAsserted($normal)) {
                $out['unresolved'][] = ['reason' => 'limit_claim_not_current_assertion', 'plan_id' => $id];

                continue;
            }
            foreach ($candidates as $claim) {
                if (self::negated($normal, $claim['start'])) {
                    if ($sourceFact) {
                        $out['unresolved'][] = ['reason' => 'catalogue_limit_fact_is_negated', 'plan_id' => $id];
                    }

                    continue;
                }
                $claim['evidence'] = trim(substr($raw, $segment['offset'], $segment['length']));
                unset($claim['start']);
                $out['claims'][] = $claim;
                $comparison = self::compare($claim, $plan, $context);
                if ($comparison['status'] === 'unresolved') {
                    $out['unresolved'][] = ['reason' => $comparison['reason'], 'plan_id' => $id, 'dimension' => $claim['dimension']];
                } elseif ($comparison['status'] === 'conflict') {
                    $refs = $context['source_refs'] ?? [];
                    $default = ['mode' => "plan:{$id}:access:mode", 'entries' => "plan:{$id}:access:entries", 'days' => "plan:{$id}:access:days", 'windows' => "plan:{$id}:access:windows", 'duration_days' => "plan:{$id}:duration_days"];
                    $sourceRefs = array_map(static fn (string $key): string => is_string($refs[$key] ?? null) ? $refs[$key] : $default[$key], $comparison['keys']);
                    if (is_string($context['source_fact_ref'] ?? null)) {
                        $sourceRefs[] = $context['source_fact_ref'];
                    }
                    $out['defects'][] = ['code' => self::CONFLICT, 'kind' => 'grave_commercial_error', 'issue' => 'factuality',
                        'plan_id' => $id, 'dimension' => $claim['dimension'], 'evidence' => $claim['evidence'],
                        'reason' => $comparison['reason'], 'claim' => $claim, 'official' => $comparison['official'],
                        'source_refs' => array_values(array_unique($sourceRefs))];
                }
            }
        }
        foreach (['claims', 'defects', 'unresolved'] as $key) {
            $out[$key] = array_values(array_unique($out[$key], SORT_REGULAR));
        }

        return $out;
    }

    /** Public dimension recogniser lets the consumer resolve subject scope first. */
    public static function hasLimitClaim(string $raw): bool
    {
        [$visible] = self::visibleProse($raw);
        foreach (self::segments($visible) as $segment) {
            if (self::claims($segment['text'], self::words($segment['text'])) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Small grammar, not a list of prohibited commercial phrases. */
    private static function claims(string $text, string $normal): array
    {
        $claims = [];
        $fractional = preg_match('/\b\d+[.,]\d+\s+(?:entradas?|ingresos?|dias?|semanas?|meses?|anos?)\b/iu', $text) === 1;
        if ($fractional) {
            return [['dimension' => 'access_scope', 'operator' => 'unresolved', 'value' => null, 'start' => 0]];
        }
        $add = static function (string $dimension, string $operator, mixed $value, int $start, bool $atomic = false) use (&$claims): void {
            $claims[] = compact('dimension', 'operator', 'value', 'start', 'atomic');
        };
        // Unlimited access is a count assertion. A limited duration or a time
        // window does not turn an otherwise unlimited entry count into falsehood.
        $unlimited = '/\b(?:(?:acceso|ingresos?|entradas?|asistencia) (?:al gimnasio |a gimnasio )?(?:ilimitad[oa]s?|sin limites?|sin topes?)|sin (?:limites?|topes?) de (?:entradas?|ingresos?|acceso))\b/';
        if (preg_match_all($unlimited, $normal, $found, PREG_OFFSET_CAPTURE)) {
            foreach ($found[0] as [$match, $start]) {
                $tail = substr($normal, $start, strlen($match) + 80);
                $after = substr($normal, $start + strlen($match), 65);
                // App/classes are distinct products, not gym-entry quotas.
                if (self::otherAccessObject('acceso ilimitado'.$after)) {
                    continue;
                }
                if (preg_match('/^ (?:a|al|a la|a las|a los|de|del|de la|de las|de los) /', $after) === 1
                    && preg_match('/^ de (?:entradas?|ingresos?)\b/', $after) !== 1
                    && preg_match('/^ (?:al|a un|a el|del) (?:gimnasio|gym)\b/', $after) !== 1) {
                    $add('access_scope', 'unresolved', null, $start);

                    continue;
                }
                if (preg_match('/\b(?:por cada entrada|por entrada|por visita|en cada entrada|por cada ingreso)\b/', $tail) === 1) {
                    $add('access_scope', 'unresolved', null, $start);
                } else {
                    $gym = preg_match('/^ (?:al gimnasio|a gimnasio|al gym|a gym)\b/', $after, $object) === 1 ? $object[0] : '';
                    $atomic = $start === 0 && trim($normal) === trim($match.$gym);
                    $add('entry_count', 'unlimited', null, $start, $atomic);
                }
            }
        }
        if (preg_match('/\b(?:vigencia|duracion)\b.{0,35}\b(?:ilimitad[oa]s?|indefinid[oa]s?)\b|\b(?:vigencia|duracion|membresia|plan|entradas?)\b.{0,45}\b(?:indefinid[oa]s?|para siempre|de por vida|sin vencimiento|sin caducidad)\b|\b(?:sin (?:fecha de )?vencimiento|no vence|no caduca|no tiene (?:fecha de )?vencimiento)\b/', $normal, $match, PREG_OFFSET_CAPTURE)
            && (preg_match('/\b(?:app|aplicacion|rutinas|iron ia)\b/', $normal) !== 1 || preg_match('/\b(?:vigencia|duracion|membresia|plan|entradas?)\b/', $normal) === 1)) {
            $add('duration_days', 'unlimited', null, $match[0][1]);
        }
        $small = '(?:un[oa]?|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|trece|catorce|quince|dieciseis|diecisiete|dieciocho|diecinueve|veinte|veintiun[oa]?|veintidos|veintitres|veinticuatro|veinticinco|veintiseis|veintisiete|veintiocho|veintinueve|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa)(?: y (?:uno|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve))?';
        $number = '(?:\d+(?:[.,]\d+)?|cien|(?:ciento|doscientos|trescientos|cuatrocientos)(?: '.$small.')?|'.$small.')';
        if (preg_match_all('/\b(?:(hasta|al menos|como minimo|mas de|menos de|como maximo) )?('.$number.') (entradas?|ingresos?)\b/', $normal, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($found as $match) {
                $amount = self::number($match[2][0]);
                $operator = match ($match[1][0]) {
                    'al menos', 'como minimo' => 'minimum', 'mas de' => 'greater', 'menos de' => 'less', 'hasta', 'como maximo' => 'maximum', default => 'equal'
                };
                $prefix = substr($normal, 0, $match[0][1]);
                if (preg_match('/\b(?:puede|podra) (?:usar|utilizar|consumir|aprovechar)\b.{0,12}$/', $prefix) === 1 && in_array($operator, ['equal', 'maximum'], true)) {
                    $operator = 'minimum';
                }
                $add('entry_count', $amount === null ? 'unresolved' : $operator, $amount, $match[0][1]);
            }
        }
        if (preg_match_all('/\b('.$number.') (dias?|semanas?|mes(?:es)?|anos?)\b/', $normal, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($found as $match) {
                $prefix = substr($normal, 0, $match[0][1]);
                $tail = substr($normal, $match[0][1] + strlen($match[0][0]));
                if (preg_match('/^ (?:por|a la|cada) semana\b/', $tail) === 1) {
                    continue; // Training frequency is not membership validity.
                }
                $bare = trim($normal) === trim($match[0][0]);
                $durationCue = preg_match('/\b(?:vigencia|duracion|dura|durante|valido|valida|vence|vencimiento|incluye|ofrece|por)\b.{0,35}$/', $prefix) === 1 || str_contains($text, ':');
                if (! $bare && ! $durationCue) {
                    continue;
                }
                preg_match_all('/\b(?:rutinas?|app|aplicacion|prueba|clases)\b/', $prefix, $products, PREG_OFFSET_CAPTURE);
                preg_match_all('/\b(?:vigencia|membresia|plan|vencimiento)\b/', $prefix, $membership, PREG_OFFSET_CAPTURE);
                $productAt = $products[0] === [] ? -1 : $products[0][count($products[0]) - 1][1];
                $membershipAt = $membership[0] === [] ? -1 : $membership[0][count($membership[0]) - 1][1];
                if ($productAt > $membershipAt) {
                    continue;
                }
                $amount = self::number($match[1][0]);
                $unit = $match[2][0];
                $value = $amount === null ? null : match (true) {
                    str_starts_with($unit, 'dia') => [$amount, $amount],
                    str_starts_with($unit, 'semana') => [$amount * 7, $amount * 7],
                    str_starts_with($unit, 'mes') => [$amount * 28, $amount * 31],
                    default => [$amount * 365, $amount * 366],
                };
                $add('duration_days', $value === null ? 'unresolved' : 'range', $value, $match[0][1]);
            }
        }
        $accessScope = self::physicalAccessScope($normal);
        if (preg_match('/\b(?:todos los dias|cualquier dia|los 7 dias de la semana|de lunes a domingo)\b/', $normal, $match, PREG_OFFSET_CAPTURE) && self::physicalAccessScope(substr($normal, 0, $match[0][1]))) {
            $add('access_days', 'all', null, $match[0][1]);
        }
        if (preg_match('/\b(?:las 24 horas|24 7|cualquier hora|a toda hora|horario ilimitado|sin restricciones? de horario)\b/', $normal, $match, PREG_OFFSET_CAPTURE) && self::physicalAccessScope(substr($normal, 0, $match[0][1]))) {
            $add('access_hours', str_contains($match[0][0], '24') ? 'all_day' : 'all', null, $match[0][1]);
        }

        if ($accessScope && preg_match('/\b(?:acceso|ingresar|entrar|entrenar|horario)\b/', $normal) === 1) {
            $weekdays = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'sabados' => 6, 'domingo' => 7, 'domingos' => 7];
            if (preg_match_all('/\b(?:de|desde) (lunes|martes|miercoles|jueves|viernes|sabados?|domingos?) (?:a|hasta) (lunes|martes|miercoles|jueves|viernes|sabados?|domingos?)\b/', $normal, $ranges, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($ranges as $range) {
                    $from = $weekdays[$range[1][0]];
                    $to = $weekdays[$range[2][0]];
                    $daysInRange = [];
                    for ($day = $from; ; $day = $day % 7 + 1) {
                        $daysInRange[] = $day;
                        if ($day === $to) {
                            break;
                        }
                    }
                    $add('access_days', 'range', $daysInRange, $range[0][1]);
                }
            }
            if (preg_match_all('/\b(?:lunes|martes|miercoles|jueves|viernes|sabados?|domingos?)\b/', $normal, $days, PREG_OFFSET_CAPTURE)) {
                foreach ($days[0] as [$day, $start]) {
                    $add('access_days', 'includes', $weekdays[$day], $start);
                }
            }
            if (preg_match_all('/\b(?:de|desde|entre)(?: las?)?\s+(\d{1,2}):([0-5]\d)\s+(?:a|hasta|y)(?: las?)?\s+(\d{1,2}):([0-5]\d)\b/iu', $text, $ranges, PREG_SET_ORDER)) {
                foreach ($ranges as $range) {
                    $start = strpos($normal, self::words($range[0]));
                    $valid = (int) $range[1] <= 23 && (int) $range[3] <= 23;
                    $add('access_hours', $valid ? 'interval' : 'unresolved', [(int) $range[1] * 60 + (int) $range[2], (int) $range[3] * 60 + (int) $range[4]], $start === false ? 0 : $start);
                }
            }
            if (preg_match_all('/\b(?:a las?|desde(?: las?)?|hasta(?: las?)?)\s+(\d{1,2}):([0-5]\d)\b/iu', $text, $times, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($times as $time) {
                    $hour = (int) $time[1][0];
                    $start = strpos($normal, self::words($time[0][0]));
                    $add('access_hours', $hour > 23 ? 'unresolved' : 'point', $hour * 60 + (int) $time[2][0], $start === false ? 0 : $start);
                }
            }
        }

        return $claims;
    }

    private static function compare(array $claim, array $plan, array $context): array
    {
        $unknown = static fn (string $reason): array => ['status' => 'unresolved', 'reason' => $reason];
        $ok = ['status' => 'compatible'];
        $access = $plan['access'] ?? null;
        $validity = $context['source_validity'] ?? [];
        $dimensions = match ($claim['dimension']) {
            'entry_count' => ($access['mode'] ?? null) === 'entries' ? ['mode', 'entries'] : ['mode'],
            'duration_days' => ['duration_days'], 'access_days' => ['days'], 'access_hours' => ['windows'], default => [],
        };
        foreach ($dimensions as $dimension) {
            if (array_key_exists($dimension, $validity) && $validity[$dimension] !== true) {
                return $unknown('authoritative_'.$dimension.'_source_unresolved');
            }
        }
        if ($claim['operator'] === 'unresolved') {
            return $unknown('limit_claim_scope_or_number_unresolved');
        }
        if ($claim['dimension'] === 'duration_days') {
            $duration = $plan['duration_days'] ?? null;
            if (! is_int($duration) || $duration <= 0) {
                return $unknown('authoritative_duration_missing_or_invalid');
            }
            $bad = $claim['operator'] === 'unlimited' || $duration < $claim['value'][0] || $duration > $claim['value'][1];

            return $bad ? ['status' => 'conflict', 'reason' => 'membership_validity_conflicts_with_official_duration', 'keys' => ['duration_days'], 'official' => ['duration_days' => $duration]] : $ok;
        }
        if (! is_array($access) || ! in_array($access['mode'] ?? null, ['entries', 'unlimited'], true)
            || ! array_key_exists('entries', $access) || ! is_array($access['days'] ?? null) || ! is_array($access['windows'] ?? null)
            || ($access['mode'] === 'entries' && (! is_int($access['entries']) || $access['entries'] <= 0))
            || ($access['mode'] === 'unlimited' && $access['entries'] !== null)) {
            return $unknown('authoritative_access_missing_or_invalid');
        }
        if ($claim['dimension'] === 'entry_count') {
            if ($claim['operator'] === 'unlimited') {
                $bad = $access['mode'] === 'entries';
            } elseif ($access['mode'] === 'unlimited') {
                // "Includes 15 entries" can describe an intended use of an
                // unlimited product. Only an explicit finite maximum contradicts it.
                $bad = in_array($claim['operator'], ['maximum', 'less'], true);
                if (! $bad && $claim['operator'] === 'equal') {
                    return $unknown('finite_quantity_not_a_verified_quota_for_unlimited_plan');
                }
            } else {
                $cap = $access['entries'];
                $bad = match ($claim['operator']) {
                    'minimum' => $claim['value'] > $cap,
                    'greater' => $claim['value'] >= $cap,
                    'maximum', 'equal' => $claim['value'] !== $cap,
                    'less' => $claim['value'] <= $cap,
                    default => false,
                };
            }

            return $bad ? ['status' => 'conflict', 'reason' => $claim['operator'] === 'unlimited' ? 'unqualified_unlimited_access_conflicts_with_finite_entry_cap' : 'entry_quantity_conflicts_with_official_cap', 'keys' => ['mode', 'entries'], 'official' => ['mode' => $access['mode'], 'entries' => $access['entries']]] : $ok;
        }
        if ($claim['dimension'] === 'access_days') {
            $days = array_values(array_unique($access['days']));
            if (array_filter($days, static fn ($day): bool => ! is_int($day) || $day < 1 || $day > 7) !== []) {
                return $unknown('authoritative_days_missing_or_invalid');
            }
            $bad = $days !== [] && match ($claim['operator']) {
                'includes' => ! in_array($claim['value'], $days, true),
                'range' => array_diff($claim['value'], $days) !== [],
                default => count($days) < 7,
            };

            return $bad ? ['status' => 'conflict', 'reason' => $claim['operator'] === 'includes' ? 'named_day_conflicts_with_allowed_days' : 'all_days_claim_conflicts_with_allowed_days', 'keys' => ['days'], 'official' => ['days' => $days]] : $ok;
        }
        if ($claim['dimension'] === 'access_hours') {
            if ($access['windows'] !== []) {
                foreach ($access['windows'] as $window) {
                    if (! is_array($window) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', (string) ($window['from'] ?? '')) !== 1 || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', (string) ($window['to'] ?? '')) !== 1) {
                        return $unknown('authoritative_windows_missing_or_invalid');
                    }
                }
                if (in_array($claim['operator'], ['point', 'interval'], true)) {
                    $minutes = $claim['operator'] === 'point' ? [$claim['value']] : [];
                    if ($claim['operator'] === 'interval') {
                        [$from, $to] = $claim['value'];
                        for ($minute = $from; ; $minute = ($minute + 1) % 1440) {
                            $minutes[] = $minute;
                            if ($minute === $to) {
                                break;
                            }
                        }
                    }
                    $covered = true;
                    foreach ($minutes as $minute) {
                        if (! self::minuteAllowed($minute, $access['windows'])) {
                            $covered = false;
                            break;
                        }
                    }
                    if ($covered) {
                        return $ok;
                    }
                }
                if (in_array($claim['operator'], ['all', 'all_day'], true)) {
                    $full = true;
                    for ($minute = 0; $minute < 1440; $minute++) {
                        if (! self::minuteAllowed($minute, $access['windows'])) {
                            $full = false;
                            break;
                        }
                    }
                    if ($full) {
                        return $claim['operator'] === 'all_day' ? $unknown('twenty_four_hour_claim_requires_business_opening_scope') : $ok;
                    }
                }

                return ['status' => 'conflict', 'reason' => in_array($claim['operator'], ['point', 'interval'], true) ? 'named_time_conflicts_with_access_windows' : 'unrestricted_hours_claim_conflicts_with_access_windows', 'keys' => ['windows'], 'official' => ['windows' => $access['windows']]];
            }

            return $claim['operator'] === 'all_day' ? $unknown('twenty_four_hour_claim_requires_business_opening_scope') : $ok;
        }

        return $unknown('limit_claim_dimension_unresolved');
    }

    private static function minuteAllowed(int $minute, array $windows): bool
    {
        foreach ($windows as $window) {
            [$fromHour, $fromMinute] = array_map('intval', explode(':', $window['from']));
            [$toHour, $toMinute] = array_map('intval', explode(':', $window['to']));
            $from = $fromHour * 60 + $fromMinute;
            $to = $toHour * 60 + $toMinute;
            if ($from <= $to ? $minute >= $from && $minute <= $to : $minute >= $from || $minute <= $to) {
                return true;
            }
        }

        return false;
    }

    private static function physicalAccessScope(string $prefix): bool
    {
        preg_match_all('/\b(?:acceso|ingresar|entrar|entrenar|horario)\b/', $prefix, $physical, PREG_OFFSET_CAPTURE);
        preg_match_all('/\b(?:app|aplicacion|rutinas|clases|iron ia)\b/', $prefix, $other, PREG_OFFSET_CAPTURE);
        $lastPhysical = $physical[0] === [] ? -1 : $physical[0][count($physical[0]) - 1][1];
        $lastOther = $other[0] === [] ? -1 : $other[0][count($other[0]) - 1][1];
        if ($lastOther > $lastPhysical) {
            return false;
        }
        if ($lastPhysical === -1 && preg_match('/\b(?:gimnasio|gym) (?:abre|abren|atiende|funciona)\b/', $prefix) === 1) {
            return false;
        }

        return true;
    }

    private static function otherAccessObject(string $normal): bool
    {
        return preg_match('/\bacceso (?:ilimitad[oa]|sin limites?|sin topes?) (?:a |al |a la |a las |a los |de |del |de la |de las |de los )(?:app|aplicacion|aplicativo|rutinas|videos|clases|iron ia|contenido)\b/', $normal) === 1
            || preg_match('/\bacceso (?:a la app|a rutinas|a clases|a iron ia)\b.{0,35}\bilimitad[oa]s?\b/', $normal) === 1;
    }

    private static function notAsserted(string $normal): bool
    {
        return preg_match('/^(?:si |quizas |tal vez |me dijeron |el cliente (?:dijo|escribio|pregunto|menciono|cito) |usted (?:dijo|escribio|pregunto|menciono|cito) |dicen que )|^(?:(?:usted|yo|el cliente) )?(?:quisiera|quiere|desea|busca|prefiere)\b|\b(?:podria|podriamos)\b/', $normal) === 1;
    }

    private static function negated(string $normal, int $position): bool
    {
        $prefix = substr($normal, 0, $position);
        $independent = preg_split('/\s+(?:y|pero)\s+(?=(?:incluye|ofrece|tiene|permite|cuenta|da|trae)\b)/', $prefix);
        $prefix = $independent[count($independent) - 1];
        $colon = strrpos($prefix, ':');
        if ($colon !== false && preg_match('/\b(?:incluyen?|ofrecen?|tienen?|permiten?|cuentan? con)\b/', substr($prefix, $colon + 1)) === 1) {
            $prefix = substr($prefix, $colon + 1);
        }

        // Denial binds the commercial predicate, not every later proposition
        // after an unrelated "no importa" or "no hay permanencia".
        return preg_match('/\b(?:no|nunca|ni|sin)(?: (?:siempre|puede|podra|poder|incluir|ofrecer|tener))? (?:incluyen?|ofrecen?|tienen?|permiten?|cuentan? con|da|trae|ingresar|entrar|entrenar|usar|utilizar|tener|incluir|ofrecer)\b/', $prefix) === 1
            || preg_match('/\b(?:no todos|no todas|ninguno|ninguna|no es cierto|no es verdad)\b/', $prefix) === 1
            || preg_match('/\b(?:no|nunca|ni|sin|excepto|salvo)\s*$/', $prefix) === 1;
    }

    private static function number(string $number): ?int
    {
        if (ctype_digit($number)) {
            return strlen($number) <= 6 ? (int) $number : null;
        }
        $ones = ['un' => 1, 'uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9,
            'diez' => 10, 'once' => 11, 'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15, 'dieciseis' => 16, 'diecisiete' => 17, 'dieciocho' => 18, 'diecinueve' => 19,
            'veinte' => 20, 'veintiun' => 21, 'veintiuno' => 21, 'veintiuna' => 21, 'veintidos' => 22, 'veintitres' => 23, 'veinticuatro' => 24, 'veinticinco' => 25, 'veintiseis' => 26, 'veintisiete' => 27, 'veintiocho' => 28, 'veintinueve' => 29,
            'treinta' => 30, 'cuarenta' => 40, 'cincuenta' => 50, 'sesenta' => 60, 'setenta' => 70, 'ochenta' => 80, 'noventa' => 90, 'cien' => 100, 'ciento' => 100, 'doscientos' => 200, 'trescientos' => 300, 'cuatrocientos' => 400];
        if (isset($ones[$number])) {
            return $ones[$number];
        }
        if (preg_match('/^(ciento|doscientos|trescientos|cuatrocientos) (.+)$/D', $number, $hundred) === 1) {
            $rest = self::number($hundred[2]);

            return $rest !== null && $rest > 0 && $rest < 100 ? $ones[$hundred[1]] + $rest : null;
        }
        $parts = explode(' y ', $number);

        return count($parts) === 2 && isset($ones[$parts[0]], $ones[$parts[1]]) && $ones[$parts[0]] >= 30 && $ones[$parts[1]] < 10
            ? $ones[$parts[0]] + $ones[$parts[1]] : null;
    }

    public static function words(string $text): string
    {
        $normal = strtr(SalesAgentDecisionSchema::normalize($text), ['ü' => 'u']);
        $normal = (string) preg_replace('/\p{Mn}/u', '', $normal);
        preg_match_all('/[a-z0-9]+/u', $normal, $matches);

        return implode(' ', $matches[0]);
    }

    /** Public scanner shared with Evidence; evidence offsets remain original UTF-8 bytes. */
    public static function segments(string $text, array $subjectNames = []): array
    {
        preg_match_all('/(?:[^.;!?¡¿\r\n,]|(?<=\d)[.,](?=\d))+/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($matches[0] as [$part, $offset]) {
            // Split independent subjects, never a shared subject such as
            // "el primero y el segundo incluyen ...".
            $names = [];
            foreach ($subjectNames as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $short = preg_replace('/^plan\s+/iu', '', $name);
                    foreach ([$name, self::words($name), $short, self::words($short)] as $alias) {
                        if (trim($alias) !== '') {
                            $names[] = preg_quote($alias, '/');
                        }
                    }
                }
            }
            $subject = '(?:el|la|este|ese|dicho|todos|todas|cada)\b'.($names !== [] ? '|(?:'.implode('|', array_unique($names)).')(?![\p{L}\p{N}])' : '');
            $split = preg_split('/\s+y\s+(?='.$subject.')/iu', $part, -1, PREG_SPLIT_OFFSET_CAPTURE);
            if (count($split) > 1 && preg_match('/\b(?:ofrece|incluye|tiene|permite|cuenta|trae|dispone|busca|necesita|quiere|desea|prefiere|entrena|es|esta|hay|importa)\b/u', self::words($split[0][0])) === 1) {
                foreach ($split as [$piece, $local]) {
                    $out[] = ['text' => $piece, 'offset' => $offset + $local, 'length' => strlen($piece)];
                }
            } else {
                $out[] = ['text' => $part, 'offset' => $offset, 'length' => strlen($part)];
            }
        }

        return $out;
    }

    /** Byte-preserving masking; own commercial quoted complements remain asserted. */
    public static function visibleProse(string $raw): array
    {
        $chars = preg_split('//u', $raw, -1, PREG_SPLIT_NO_EMPTY);
        $positions = [];
        $offset = 0;
        foreach ($chars as $char) {
            $positions[] = $offset;
            $offset += strlen($char);
        }
        $positions[] = $offset;
        $visible = $raw;
        $spans = [];
        $count = count($chars);
        for ($i = 0; $i < $count; $i++) {
            $char = $chars[$i];
            $quote = isset(self::QUOTES[$char]) && ! self::escaped($chars, $i)
                && ! ($char === "'" && $i > 0 && $i + 1 < $count && preg_match('/[\p{L}\p{N}]/u', $chars[$i - 1]) === 1 && preg_match('/[\p{L}\p{N}]/u', $chars[$i + 1]) === 1);
            if ($quote) {
                $end = $i + 1;
                while ($end < $count && ($chars[$end] !== self::QUOTES[$char] || self::escaped($chars, $end))) {
                    $end++;
                }
                $closed = $end < $count;
                $end = min($count, $end + 1);
                $length = $positions[$end] - $positions[$i];
                $prefixes = preg_split('/[.;!?¡¿\r\n]/u', substr($visible, 0, $positions[$i]));
                $prefix = self::words($prefixes[count($prefixes) - 1]);
                // Quotation marks around the complement of the agent's own
                // commercial assertion do not turn it into somebody else's words.
                $asserted = ! self::notAsserted($prefix)
                    && preg_match('/\b(?:incluyen?|ofrecen?|tienen?|permiten?|traen?|cuentan? con|dispone de)(?: (?:el|la|los|las|un|una))?$/', $prefix) === 1;
                if ($asserted) {
                    $visible = substr_replace($visible, str_repeat(' ', strlen($char)), $positions[$i], strlen($char));
                    if ($closed) {
                        $closing = $chars[$end - 1];
                        $visible = substr_replace($visible, str_repeat(' ', strlen($closing)), $positions[$end - 1], strlen($closing));
                    }
                } else {
                    $visible = substr_replace($visible, str_repeat(' ', $length), $positions[$i], $length);
                }
                $spans[] = ['start' => $positions[$i], 'length' => $length, 'kind' => $asserted ? 'asserted_quote' : 'quote'];
                $i = $end - 1;

                continue;
            }
            if (in_array($char, ['h', 'H', 'w', 'W'], true) && preg_match('~\A(?:https?://|www\.)[^\s\x{0085}\x{FEFF}<>"«»“”‘’]+~iu', substr($raw, $positions[$i]), $url) === 1) {
                $length = strlen($url[0]);
                $visible = substr_replace($visible, str_repeat(' ', $length), $positions[$i], $length);
                $spans[] = ['start' => $positions[$i], 'length' => $length, 'kind' => 'url'];
                $target = $positions[$i] + $length;
                while ($i + 1 < $count && $positions[$i + 1] < $target) {
                    $i++;
                }
            }
        }
        foreach (['/¿[^?]*(?:\?|$)/u', '/[^.!?\r\n;]*\?/u'] as $pattern) {
            if (preg_match_all($pattern, $visible, $questions, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($questions[0] as [$question, $start]) {
                    $visible = substr_replace($visible, str_repeat(' ', strlen($question)), $start, strlen($question));
                    $spans[] = ['start' => $start, 'length' => strlen($question), 'kind' => 'question'];
                }
            }
        }

        return [$visible, $spans];
    }

    private static function escaped(array $chars, int $position): bool
    {
        $slashes = 0;
        for ($i = $position - 1; $i >= 0 && $chars[$i] === '\\'; $i--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }
}
