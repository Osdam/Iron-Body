#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): estado del freno de ULTRON, del vigía de turnos y de los dos entrantes sin respuesta.
# Se ejecuta EN EL SERVIDOR: ssh ironbody-vps 'bash -s <conversación> <mensaje 1> <mensaje 2>' < estado-freno-vigia.sh
# No escribe nada, no ejecuta el vigía (el vigía sí escribe: suma ocurrencias al incidente) y no imprime teléfonos ni textos.
export LC_ALL=C
CONV="${1:?id de la conversación}"; M1="${2:?mensaje 1}"; M2="${3:?mensaje 2}"
for v in "$CONV" "$M1" "$M2"; do [[ "$v" =~ ^[0-9]+$ ]] || { echo "argumento no numérico"; exit 2; }; done
cd /var/www/api/backend || exit 3
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -F ' | ' -d ironbody -c "$1" 2>&1 | head -40 ); }
echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · $(TZ=America/Bogota date '+%H:%M:%S') en Bogotá · código $(git rev-parse --short=8 HEAD)"
echo "── 1. frenos, toda la historia (id | motivo | lo accionó | puesto UTC | soltado UTC | lo soltó | nota | evidencia)"
q "select id, reason, engaged_by, to_char(engaged_at, 'MM-DD HH24:MI:SS'), coalesce(to_char(released_at, 'MM-DD HH24:MI:SS'), 'PUESTO'), coalesce(released_by, '-'), coalesce(left(release_note, 160), '-'), coalesce(left(evidence::text, 160), '-') from ultron_aborts order by id" | sed 's/^/   /'
echo "── 2. incidentes abiertos o reconocidos (id | clase | estado | gravedad | ocurrencias | primera vez | última vez | reconocido | resuelto)"
q "select id, kind, status, severity, occurrences, to_char(first_seen_at, 'MM-DD HH24:MI'), to_char(last_seen_at, 'MM-DD HH24:MI:SS'), coalesce(to_char(acknowledged_at, 'MM-DD HH24:MI'), '-'), coalesce(to_char(resolved_at, 'MM-DD HH24:MI'), '-') from incidents where status in ('open', 'acknowledged') order by id" | sed 's/^/   /'
echo "── 3. incidentes ya cerrados: cómo se cerraron (id | clase | estado | resuelto | resolución)"
q "select id, kind, status, coalesce(to_char(resolved_at, 'MM-DD HH24:MI'), '-'), coalesce(left(resolution, 140), '-') from incidents where status not in ('open', 'acknowledged') order by id desc limit 12" | sed 's/^/   /'
echo "── 4. quién ha cambiado el estado de un incidente alguna vez (actor | veces | último)"
q "select coalesce(actor, '-'), count(*), to_char(max(created_at), 'MM-DD HH24:MI') from incident_events where kind = 'status' group by 1 order by 2 desc" | sed 's/^/   /'
echo "── 5. evidencia viva del incidente de turnos sin desenlace"
q "select id, occurrences, affected_messages, left(evidence::text, 400), left(correlation_ids::text, 200) from incidents where kind = 'ultron.turn.orphaned'" | sed 's/^/   /'
echo "── 6. los dos entrantes (id | conversación | sentido | quién | estado | hora UTC)"
q "select id, conversation_id, direction, sender_type, status, to_char(created_at, 'MM-DD HH24:MI:SS') from marketing_messages where id in ($M1, $M2) order by id" | sed 's/^/   /'
echo "   salientes posteriores en la conversación: $(q "select count(*) from marketing_messages where conversation_id = $CONV and direction = 'outbound' and id > $M1") · mensajes posteriores de cualquier sentido: $(q "select count(*) from marketing_messages where conversation_id = $CONV and id > $M2")"
echo "── 7. sus eventos hacia ULTRON (id | mensaje | estado | desenlace del decide | creado UTC | error)"
q "select id, message_id, status, coalesce(decide_outcome, '-'), to_char(created_at, 'MM-DD HH24:MI:SS'), coalesce(left(last_error, 80), '-') from marketing_automation_events where message_id in ($M1, $M2) order by id" | sed 's/^/   /'
echo "   salen de la ventana de seis horas del vigía a las: $(q "select string_agg(to_char(created_at + interval '360 minutes', 'HH24:MI:SS'), ' y ' order by id) from marketing_automation_events where message_id in ($M1, $M2)") UTC"
echo "   acciones registradas para esos entrantes (desenlaces): $(q "select count(*) from marketing_ai_actions where source_event_id in ($M1, $M2)")"
echo "── 8. la conversación (id | estado | IA | relevo humano | origen del relevo | cerrada | último mensaje UTC | mensajes)"
q "select c.id, c.status, c.ai_enabled, c.human_takeover, coalesce(c.human_takeover_source, '-'), coalesce(to_char(c.closed_at, 'MM-DD HH24:MI'), '-'), to_char(c.last_message_at, 'MM-DD HH24:MI:SS'), (select count(*) from marketing_messages m where m.conversation_id = c.id) from marketing_conversations c where c.id = $CONV" | sed 's/^/   /'
echo "   conversaciones del mismo prospecto en WhatsApp: $(q "select string_agg('#' || o.id || ' ' || o.status, ', ' order by o.id) from marketing_conversations o join marketing_conversations c on c.lead_id = o.lead_id and c.channel = o.channel where c.id = $CONV")"
echo "── 9. registro desde las 17:00 UTC"
HOY=$(date -u +%Y-%m-%d)
echo "   errores del vigía: $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/' storage/logs/laravel*.log 2>/dev/null | wc -l) · primero y tres últimos (UTC): $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/ {print substr($0,13,8)}' storage/logs/laravel*.log 2>/dev/null | sed -n '1p;$p' | tr '\n' ' ') / $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/ {print substr($0,13,8)}' storage/logs/laravel*.log 2>/dev/null | tail -3 | tr '\n' ' ')"
echo "   otros errores (no del vigía): $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && !/turn-watchdog/' storage/logs/laravel*.log 2>/dev/null | wc -l)"
awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && !/turn-watchdog/ {print "     " substr($0,1,200)}' storage/logs/laravel*.log 2>/dev/null | head -5
echo "── 10. salud"
echo "   failed_jobs: $(q "select count(*) from failed_jobs") · cola: $(q "select coalesce(string_agg(queue || '=' || n, ' '), 'vacía') from (select queue, count(*) n from jobs group by queue) t") · workers: $(supervisorctl status 2>/dev/null | awk '{print $2}' | sort | uniq -c | tr -s ' ' | tr '\n' ' ')"
