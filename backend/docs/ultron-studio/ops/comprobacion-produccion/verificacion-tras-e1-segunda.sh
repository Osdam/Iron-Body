#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026 UTC): segunda lectura de producción tras un despliegue E.1, después de la primera
# pasada REAL del monitor del H7 con el código nuevo. Uso: bash -s "<AAAA-MM-DD HH:MM:SS UTC del despliegue>" [uuid de la versión nueva] No escribe nada y no ejecuta ningún mando de la aplicación
# salvo las lecturas `ultron-studio:publication-check --json` y `ultron:prompt-trace --json`.
export LC_ALL=C
DESDE="${1:?hora UTC del despliegue, AAAA-MM-DD HH:MM:SS}"
VERSION="${2:-}"
[ -z "$VERSION" ] || [[ "$VERSION" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || { echo "uuid de versión no válido"; exit 2; }
cd /var/www/api/backend || exit 3
lq() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -c "$1" 2>&1 | head -12 ); }
nq() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=5000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -v ON_ERROR_STOP=1 -c "$1" 2>&1 | head -6; }
desde() { awk -v d="$DESDE" 'substr($0,2,19) >= d' "$@" 2>/dev/null; }
HM=${DESDE:11:8}
plan() { awk -v h="$HM" 'match($0, /2026-11-29 [0-9:]{8}/) { t = substr($0, RSTART + 11, 8); if (t >= h) print }' storage/logs/schedule.log; }
echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · desde $DESDE ($(( ($(date -u +%s) - $(date -u -d "$DESDE" +%s)) / 60 )) min con el código nuevo)"
echo "── 1. SHA desplegado: $(git -C /var/www/api rev-parse HEAD) · limpio: $([ -z "$(git -C /var/www/api status --porcelain --untracked-files=no)" ] && echo sí || echo NO)"
echo "── 2. workers: $(supervisorctl status 2>/dev/null | awk '{print $2}' | sort | uniq -c | tr -s ' ' | tr '\n' ' ') · el que menos lleva en marcha: $(supervisorctl status 2>/dev/null | awk '{print $NF}' | sort | head -1) · el que más: $(supervisorctl status 2>/dev/null | awk '{print $NF}' | sort | tail -1)"
echo "── 3. monitor del H7: pasadas REALES desde el despliegue"
plan | grep -E 'ultron-studio:monitor' | grep -E 'DONE|FAIL' | sed -E 's/^ +//; s/ \.+ / … /' | cut -c1-120 | sed 's/^/   /'
echo "   incidentes (los cuatro últimos: id · tipo · estado · abierto):"
lq "select '      ' || (to_jsonb(i)->>'id') || ' · ' || coalesce(to_jsonb(i)->>'kind', to_jsonb(i)->>'type', to_jsonb(i)->>'code', to_jsonb(i)->>'check', '?') || ' · ' || coalesce(to_jsonb(i)->>'status', to_jsonb(i)->>'state', '?') || ' · ' || coalesce(to_jsonb(i)->>'opened_at', to_jsonb(i)->>'created_at', '?') from incidents i order by id desc limit 4"
lq "select '   incidentes creados desde el despliegue: ' || count(*) from incidents i where coalesce((to_jsonb(i)->>'opened_at')::timestamp, (to_jsonb(i)->>'created_at')::timestamp) >= '$DESDE'"
lq "select '   eventos de incidente desde el despliegue: ' || count(*) from incident_events e where (to_jsonb(e)->>'created_at')::timestamp >= '$DESDE'"
echo "   monitor en seco ahora:"
sudo -u www-data php artisan ultron-studio:monitor --dry-run 2>&1 | grep -E '^(publication|integrations|queues|prompts):' | cut -c1-110 | sed 's/^/      /'
echo "── 4. colas y trabajos fallidos"
lq "select '   colas: ' || coalesce(string_agg(queue || '=' || total || '/' || reservados, ' '), 'vacías') from (select queue, count(*) total, count(*) filter (where reserved_at is not null) reservados from jobs group by queue) t"
lq "select '   failed_jobs: ' || count(*) || ' · posteriores al despliegue: ' || count(*) filter (where failed_at >= '$DESDE') from failed_jobs"
echo "── 5. planificador desde el despliegue"
plan | grep -E 'DONE|FAIL' | awk '{ if ($0 ~ /retry-outbox/) k="marketing:retry-outbox"; else if ($0 ~ /replay-webhooks/) k="marketing:replay-webhooks"; else if ($0 ~ /ultron-studio:monitor/) k="ultron-studio:monitor"; else k="otras tareas"; r=($0 ~ /DONE/ ? "DONE" : "FAIL"); c[k" · "r]++ } END { for (x in c) print "   " x ": " c[x] }' | sort
echo "   la más lenta de retry-outbox: $(plan | grep -E "retry-outbox\]" | grep -o -E '[0-9.]+(ms|s) DONE' | sort -n | tail -1) · de replay-webhooks: $(plan | grep -E "replay-webhooks\]" | grep -o -E '[0-9.]+(ms|s) DONE' | sort -n | tail -1)"
echo "── 6. mensajes de WhatsApp desde el despliegue"
lq "select '   salientes por estado: ' || coalesce((select string_agg(status || '=' || n, ' ') from (select status, count(*) n from marketing_messages where direction = 'outbound' and created_at >= '$DESDE' group by status) x), 'ninguno')"
lq "select '   entrantes: ' || count(*) from marketing_messages where direction = 'inbound' and created_at >= '$DESDE'"
lq "select '   eventos de webhook de Meta por estado: ' || coalesce((select string_agg(status || '=' || n, ' ') from (select status, count(*) n from meta_webhook_events where created_at >= '$DESDE' group by status) x), 'ninguno')"
lq "select '   salientes muertos (dead) tocados desde el despliegue: ' || count(*) from marketing_messages where direction = 'outbound' and status = 'dead' and updated_at >= '$DESDE'"
lq "select '   cerrojos de outbox/overlap/unique: ' || count(*) filter (where key like '%marketing:outbox:%' or key like '%laravel-queue-overlap:%' or key like '%laravel_unique_job:%') || ' · caducados hace más de 10 min: ' || count(*) filter (where (key like '%marketing:outbox:%' or key like '%laravel-queue-overlap:%' or key like '%laravel_unique_job:%') and expiration < extract(epoch from now())::int - 600) from cache_locks"
echo "── 7. errores nuevos"
echo "   production.ERROR desde el despliegue: $(desde storage/logs/laravel*.log | grep -c 'production.ERROR')"
f=$(ls -t storage/logs/channel-*.log 2>/dev/null | head -1)
echo "   registro del canal ($(basename "$f")) desde el despliegue, por nivel y evento:"
desde "$f" | grep -o -E '\.(ERROR|WARNING|CRITICAL|INFO): [a-z_.]+' | sort | uniq -c | sort -rn | head -10 | sed 's/^/      /'
echo "      (sin líneas = ninguno)"
echo "── 8. API compartida con el CRM y la app (nginx desde el despliegue)"
awk -v d="$(date -u -d "$DESDE" '+%d/%b/%Y:%H:%M:%S')" '{t=substr($4,2); if (t >= d) { c[substr($9,1,1)"xx"]++; n++; if (substr($9,1,1) == "5") print "   5xx: " $9 " " $6 " " substr($7,1,80) } } END { printf "   peticiones: %d · ", n; for (k in c) printf "%s=%d ", k, c[k]; print "" }' /var/log/nginx/access.log 2>/dev/null
echo "── 9. lo que NO debía cambiar"
nq "SELECT '   S3 ' || id || ' · activo=' || active || ' · activa=' || coalesce(left(\"activeVersionId\"::text, 8), 'null') || ' · guardada=' || coalesce(left(\"versionId\"::text, 8), 'null') || ' · actualizado ' || to_char(\"updatedAt\", 'YYYY-MM-DD HH24:MI') FROM workflow_entity WHERE id = 'PT17C9S3cebafe46';"
sudo -u www-data php artisan ultron-studio:publication-check --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); p = d.get('publication') or {}
print('   publication-check: ok =', d.get('ok'), '· problemas:', d.get('problems'), '· cabeza seq', (p.get('head') or {}).get('seq'), '· canaria', str((p.get('canary') or {}).get('versionUuid'))[:8])"
sudo -u www-data php artisan ultron:prompt-trace --last=1 --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); c = d.get('current') or {}
print('   asesor: modo', c.get('mode'), '· motivo', c.get('reason'), '· compilador', d.get('compiler'))"
( cd /root && bash /root/h8-voice-scope.sh estado 2>&1 | grep -E 'salientes:' | cut -c1-120 | sed 's/^/   voz · /' )
echo "── 10. la versión nueva y la cuenta técnica"
[ -z "$VERSION" ] || lq "select '   ' || left(uuid::text, 8) || ' · ' || status || ' · contenido ' || left(content_hash, 8) || ' · creada ' || to_char(created_at, 'YYYY-MM-DD HH24:MI:SS') || ' UTC por la cuenta ' || created_by_admin_id from ultron_studio_versions where uuid = '$VERSION'"
lq "select '   cuenta técnica 32: ' || status || ' · sesiones: ' || (select count(*) from admin_sessions where admin_id = 32) from admins where id = 32"
lq "select '   laboratorio hoy (día de Bogotá): ejecuciones ' || count(*) from ultron_studio_lab_runs where created_at >= (date_trunc('day', now() at time zone 'America/Bogota') at time zone 'America/Bogota')"
