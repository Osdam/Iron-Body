#!/bin/bash
# SOLO LECTURA (lead, 28-11-2026): verificación de producción tras desplegar Laravel .7 por E.1 (152912d3).
# No escribe nada. El único mando que ejecuta lógica nueva es `marketing:retry-outbox --dry-run`, que no envía ni concilia.
export LC_ALL=C
DESDE="${1:?hora UTC del despliegue, AAAA-MM-DD HH:MM:SS}"
cd /var/www/api/backend || exit 3
nq() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=5000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -v ON_ERROR_STOP=1 -c "$1" 2>&1 | head -8; }
lq() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -c "$1" 2>&1 | head -8 ); }
desde() { awk -v d="$DESDE" 'substr($0,2,19) >= d' "$@" 2>/dev/null; }
echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · desde $DESDE"
echo "── 1. SHA desplegado: $(git -C /var/www/api rev-parse HEAD) · árbol $(git -C /var/www/api rev-parse 'HEAD^{tree}') · limpio: $([ -z "$(git -C /var/www/api status --porcelain --untracked-files=no)" ] && echo sí || echo NO)"
echo "   revisión del motor: $(grep -o -E "VERSION = '[0-9.-]+'" app/Services/UltronStudio/StudioLabEngineFlow.php | head -1) · compilador $(grep -o -E 'VERSION = [0-9]+' app/Services/Marketing/Ultron/Prompts/UltronPromptCompiler.php | head -1) · ficheros que no lee www-data: $(sudo -u www-data find app -name '*.php' ! -readable 2>/dev/null | wc -l)"
echo "── 2. workers"
supervisorctl status 2>/dev/null | awk '{print $2}' | sort | uniq -c | sed 's/^/   /'
supervisorctl status 2>/dev/null | awk '{print $NF}' | sort | uniq -c | sort -rn | head -3 | sed 's/^/   tiempo en marcha: /'
echo "── 3. monitor del H7 en seco"
sudo -u www-data php artisan ultron-studio:monitor --dry-run 2>&1 | grep -E '^(publication|integrations|queues|prompts):' | cut -c1-150 | sed 's/^/   /'
echo "── 4. colas y trabajos fallidos"
lq "select 'colas: ' || coalesce(string_agg(queue || '=' || total || '/' || reservados, ' '), 'vacías') from (select queue, count(*) total, count(*) filter (where reserved_at is not null) reservados from jobs group by queue) t" | sed 's/^/   /'
lq "select 'failed_jobs: ' || count(*) || ' · posteriores al despliegue: ' || count(*) filter (where failed_at >= '$DESDE') || ' · con MaxAttemptsExceeded tras el despliegue: ' || count(*) filter (where failed_at >= '$DESDE' and exception like '%MaxAttemptsExceeded%') from failed_jobs" | sed 's/^/   /'
echo "── 5. reintentos de WhatsApp y consultas del outbox (lógica NUEVA contra la base real, sin enviar)"
sudo -u www-data php artisan marketing:retry-outbox --dry-run > /tmp/.retry-dry.$$ 2>&1; echo "   marketing:retry-outbox --dry-run → código $?"; tail -4 /tmp/.retry-dry.$$ | cut -c1-200 | sed 's/^/      /'; rm -f /tmp/.retry-dry.$$
echo "   el planificador desde el despliegue (retry-outbox, replay-webhooks, process-reminders):"
desde storage/logs/schedule.log | grep -E 'retry-outbox|replay-webhooks' | sed -E 's/^ +//' | awk '{k=($0 ~ /retry-outbox/ ? "retry-outbox" : "replay-webhooks"); r=($0 ~ /DONE/ ? "DONE" : ($0 ~ /FAIL/ ? "FAIL" : "otro")); c[k" "r]++} END {for (x in c) print "      " x ": " c[x]}'
echo "   tareas programadas fallidas desde el despliegue: $(desde storage/logs/schedule.log | grep -c -E 'FAIL')"
echo "── 6. recuperación de mensajes y cerrojos"
lq "select 'salientes por estado desde el despliegue: ' || coalesce((select string_agg(status || '=' || n, ' ') from (select status, count(*) n from marketing_messages where direction = 'outbound' and created_at >= '$DESDE' group by status) x), 'ninguno')" | sed 's/^/   /'
lq "select 'salientes muertos (dead) creados o tocados desde el despliegue: ' || count(*) from marketing_messages where direction = 'outbound' and status = 'dead' and updated_at >= '$DESDE'" | sed 's/^/   /'
lq "select 'eventos de webhook en processing con más de 10 min: ' || count(*) from meta_webhook_events where status = 'processing' and updated_at < now() - interval '10 minutes'" | sed 's/^/   /'
lq "select 'cerrojos en cache_locks: ' || count(*) || ' · de outbox/overlap/unique: ' || count(*) filter (where key like '%marketing:outbox:%' or key like '%laravel-queue-overlap:%' or key like '%laravel_unique_job:%') || ' · de esos, caducados hace más de 10 min: ' || count(*) filter (where (key like '%marketing:outbox:%' or key like '%laravel-queue-overlap:%' or key like '%laravel_unique_job:%') and expiration < extract(epoch from now())::int - 600) from cache_locks" | sed 's/^/   /'
echo "── 7. errores nuevos"
echo "   production.ERROR desde el despliegue: $(desde storage/logs/laravel*.log | grep -c 'production.ERROR')"
f=$(ls -t storage/logs/channel-*.log 2>/dev/null | head -1); echo "   registro del canal ($(basename "$f")): errores y avisos nuevos desde el despliegue:"
desde "$f" | grep -o -E '(ERROR|WARNING|CRITICAL): [a-z_.]+' | sort | uniq -c | sort -rn | head -8 | sed 's/^/      /'
echo "      (sin líneas = ninguno)"
echo "── 8. componentes compartidos del CRM (HTTP)"
echo "   nginx desde el despliegue (api): $(awk -v d="$(date -u -d "$DESDE" '+%d/%b/%Y:%H:%M:%S')" '{t=substr($4,2); if (t >= d) c[substr($9,1,1)"xx"]++} END {for (k in c) printf "%s=%d ", k, c[k]}' /var/log/nginx/access.log 2>/dev/null)"
for u in "https://api.ironbodyneiva.cloud/up" "https://api.ironbodyneiva.cloud/api/admin/voice/status" "https://api.ironbodyneiva.cloud/api/admin/ultron-studio/versions"; do echo "   $(curl -s -o /dev/null -m 10 -w '%{http_code}' "$u") ← $(echo "$u" | sed 's#https://api.ironbodyneiva.cloud##')"; done
echo "── 9. lo que NO debía cambiar: S3, Legacy y la publicación"
nq "SELECT id || ' · activo=' || active || ' · activa=' || coalesce(left(\"activeVersionId\"::text, 8), 'null') || ' · guardada=' || coalesce(left(\"versionId\"::text, 8), 'null') || ' · mcp=' || coalesce(settings::jsonb->>'availableInMCP', 'null') || ' · actualizado ' || to_char(\"updatedAt\", 'YYYY-MM-DD HH24:MI') FROM workflow_entity WHERE name ILIKE '%ULTRON - Commercial%' ORDER BY \"updatedAt\" DESC LIMIT 2;" | sed 's/^/   /'
nq "SELECT 'dueño del webhook: ' || method || ' ' || \"webhookPath\" || ' → ' || \"workflowId\" FROM webhook_entity WHERE \"webhookPath\" = 'iron-body-ultron';" | sed 's/^/   /'
sudo -u www-data php artisan ultron-studio:publication-check --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); p = d.get('publication') or {}
print('   publication-check: ok =', d.get('ok'), '· problemas:', d.get('problems'), '· cabeza seq', (p.get('head') or {}).get('seq'), '· canaria', str((p.get('canary') or {}).get('versionUuid'))[:8])"
sudo -u www-data php artisan ultron:prompt-trace --last=1 --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); c = d.get('current') or {}
print('   asesor: modo', c.get('mode'), '· motivo', c.get('reason'), '· canaria configurada:', d.get('canaryConfigured'), '· compilador', d.get('compiler'))"
echo "── 10. la voz (no debía cambiar)"
( cd /root && bash /root/h8-voice-scope.sh estado 2>&1 | grep -E 'salientes:|voice:doctor' | cut -c1-150 | sed 's/^/   /' )
