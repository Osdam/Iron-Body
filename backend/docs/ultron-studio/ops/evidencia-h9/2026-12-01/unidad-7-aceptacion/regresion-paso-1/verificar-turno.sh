#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): lectura de los turnos de la conversación canaria desde una hora, para la quinta
# prueba real. Se ejecuta EN EL SERVIDOR (bash -s <id de la conversación> "<AAAA-MM-DD HH:MM:SS UTC>" [id del flujo]).
# Imprime los textos de la conversación de prueba del propietario (son el objeto de la prueba); no imprime teléfonos.
export LC_ALL=C
CONV="${1:?id de la conversación}"; DESDE="${2:?desde, UTC}"; FLUJO="${3:-PT17C9S3R833ad2c}"
[[ "$CONV" =~ ^[0-9]+$ ]] || { echo "id de conversación no válido"; exit 2; }
cd /var/www/api/backend || exit 3
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -F ' | ' -d ironbody -c "$1" 2>&1 | head -40 ); }
nq() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=8000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -F ' | ' -v ON_ERROR_STOP=1 -c "$1" 2>&1 | head -12; }
ISO="${DESDE/ /T}"
echo "── $(date -u '+%H:%M:%S') UTC · $(TZ=America/Bogota date '+%H:%M:%S') en Bogotá · conversación #$CONV desde $DESDE UTC"
echo "── 1. mensajes (id | sentido | quién | estado | hora UTC | caracteres | intentos | error)"
q "select id, direction, sender_type, status, to_char(created_at, 'HH24:MI:SS'), char_length(coalesce(body, '')), send_attempts, coalesce(last_error_code::text, '-') from marketing_messages where conversation_id = $CONV and created_at >= '$DESDE' order by id" | sed 's/^/   /'
echo "── 2. textos"
q "select '   [' || id || ' · ' || direction || ' · ' || to_char(created_at, 'HH24:MI:SS') || '] ' || replace(coalesce(body, ''), E'\n', ' ⏎ ') from marketing_messages where conversation_id = $CONV and created_at >= '$DESDE' order by id"
echo "── 3. de dónde salió cada respuesta (metadatos de los salientes)"
q "select '   [' || id || '] claves: ' || coalesce((select string_agg(k, ',' order by k) from jsonb_object_keys(coalesce(metadata::jsonb, '{}'::jsonb)) k), '-') from marketing_messages where conversation_id = $CONV and created_at >= '$DESDE' and direction = 'outbound' order by id"
q "select '   [' || id || '] ' || left(coalesce((metadata::jsonb - 'outbox' - 'phone' - 'to' - 'wa_id' - 'recipient')::text, '{}'), 1500) from marketing_messages where conversation_id = $CONV and created_at >= '$DESDE' and direction = 'outbound' order by id"
echo "── 4. traza de las instrucciones (últimos turnos)"
sudo -u www-data php artisan ultron:prompt-trace --last=4 --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); c = d.get('current') or {}
print('   ahora: modo', c.get('mode'), '· motivo', c.get('reason'), '· versión', str(c.get('version'))[:8], '· paquete', str(c.get('bundleHash'))[:8], '· compilador', d.get('compiler'))
for t in (d.get('lastTurns') or [])[:4]:
    if str(t.get('at', '')) >= sys.argv[1][:16].replace(' ', 'T'):
        print('   turno', t.get('at'), '· declarado', t.get('declared'), '· ofrecido', t.get('offered'), '· observado', t.get('observed'), '· estado', t.get('state'))
" "$DESDE"
echo "── 5. informe de origen de la conversación desde esa hora"
sudo -u www-data php artisan ultron:origin-report --conversation="$CONV" --since="$ISO" --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); a = d.get('ai') or {}
print('   respuestas:', d.get('total'), '· trazadas:', d.get('traced'), '· escritas por el modelo:', a.get('written_count'), '· al primer intento:', (a.get('first_attempt') or {}).get('count'), '· regeneradas:', (a.get('regenerated') or {}).get('count'), '· recortadas:', a.get('trimmed'), '· texto del servidor:', (a.get('server_text') or {}).get('count'))
print('   reescrituras:', json.dumps(d.get('rewrites'), ensure_ascii=False), '· respaldos:', json.dumps(d.get('fallbacks'), ensure_ascii=False)[:300])
print('   latencia (s):', json.dumps(d.get('latency_s')), '· llamadas al modelo:', json.dumps(d.get('model_calls')), '· comprobaciones del servidor:', json.dumps(d.get('server_checks')), '· trabajo:', json.dumps(d.get('job')), '· fuera:', len(d.get('outside') or []))
"
echo "── 6. n8n: ejecuciones del flujo publicado desde esa hora (id | estado | modo | inicio UTC | segundos)"
nq "select e.id, e.status, e.mode, to_char(e.\"startedAt\", 'HH24:MI:SS'), coalesce(round(extract(epoch from (e.\"stoppedAt\" - e.\"startedAt\")))::text, 'en curso') from execution_entity e where e.\"workflowId\" = '$FLUJO' and e.\"startedAt\" >= '$DESDE' order by e.id" | sed 's/^/   /'
echo "   dueño del webhook: $(nq "select coalesce(string_agg(\"workflowId\", ','), '(ninguno)') from webhook_entity where \"webhookPath\" = 'iron-body-ultron'") · ejecuciones con error del flujo desde esa hora: $(nq "select count(*) from execution_entity e where e.\"workflowId\" = '$FLUJO' and e.\"startedAt\" >= '$DESDE' and e.status not in ('success', 'running', 'new', 'waiting')")"
echo "── 7. salud"
echo "   errores nuevos: $(awk -v d="$DESDE" 'substr($0,2,19) >= d && /production.ERROR/' storage/logs/laravel*.log 2>/dev/null | wc -l) · failed_jobs: $(q "select count(*) from failed_jobs") (nuevos: $(q "select count(*) from failed_jobs where failed_at >= '$DESDE'")) · cola: $(q "select coalesce(string_agg(queue || '=' || n, ' '), 'vacía') from (select queue, count(*) n from jobs group by queue) t") · workers: $(supervisorctl status 2>/dev/null | awk '{print $2}' | sort | uniq -c | tr -s ' ' | tr '\n' ' ')"
