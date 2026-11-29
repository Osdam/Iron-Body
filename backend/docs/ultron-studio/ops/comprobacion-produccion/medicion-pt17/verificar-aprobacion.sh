#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026 UTC): las condiciones del propietario ANTES de gastar en la medición formal de PT-17
# (decisión 4 del 28-11): la versión candidata es NUEVA, la aprobó LEGÍTIMAMENTE la cuenta 38, corresponde a la revisión
# .7 y medir no publica nada. No escribe nada. Termina con 0 solo si TODAS se cumplen.
#   ssh ironbody-vps 'bash -s <uuid de la versión> "<AAAA-MM-DD HH:MM:SS UTC del despliegue>"' < verificar-aprobacion.sh
export LC_ALL=C
V="${1:?uuid de la versión}"
DESPLIEGUE="${2:?hora UTC del despliegue}"
COMMIT="${3:-152912d3a5bd1a82fddc36b4980c4f4aed82b7dd}"   # el commit integrado y desplegado que se mide
REVISION="${4:-2026-11-25.7}"                              # la revisión del motor que se mide
[[ "$COMMIT" =~ ^[0-9a-f]{40}$ && "$REVISION" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\.[0-9]+$ ]] || { echo "commit o revisión no válidos"; exit 2; }
[[ "$V" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || { echo "uuid no válido"; exit 2; }
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -v ON_ERROR_STOP=1 -c "$1" 2>&1 | head -12 ); }
F='YYYY-MM-DD HH24:MI:SS'
malas=0
mira() { if [ "$2" = "sí" ]; then echo "   sí · $1"; else echo "   NO · $1 ($2)"; malas=$((malas + 1)); fi; }
echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · versión ${V:0:8}"
echo "[1] la versión"
q "select '   «' || label || '» · ' || status || ' · contenido ' || left(content_hash, 8) || ' · creada ' || to_char(created_at, '$F') || ' por la cuenta ' || created_by_admin_id || ' (' || created_by_role || ') · enviada ' || coalesce(to_char(submitted_at, '$F'), '—') || ' · último cambio de estado ' || coalesce(to_char(status_changed_at, '$F'), '—') from ultron_studio_versions where uuid = '$V'"
mira "está APPROVED" "$(q "select case when status = 'APPROVED' then 'sí' else status end from ultron_studio_versions where uuid = '$V'")"
mira "contenido 24b29173" "$(q "select case when left(content_hash, 8) = '24b29173' then 'sí' else left(content_hash, 8) end from ultron_studio_versions where uuid = '$V'")"
mira "es NUEVA: creada después del despliegue de la revisión que se mide ($DESPLIEGUE UTC)" "$(q "select case when created_at > '$DESPLIEGUE' then 'sí' else to_char(created_at, '$F') end from ultron_studio_versions where uuid = '$V'")"
mira "nunca se ha medido: 0 ejecuciones del laboratorio sobre ella" "$(q "select case when count(*) = 0 then 'sí' else count(*)::text || ' ejecuciones' end from ultron_studio_lab_runs r join ultron_studio_versions v on v.id = r.target_version_id where v.uuid = '$V'")"
echo "[2] la aprobación"
q "select '   ' || r.decision || ' · cuenta ' || r.reviewer_admin_id || ' (' || r.reviewer_role || ') · ' || to_char(r.created_at, '$F') || ' UTC · contenido revisado ' || left(r.content_hash, 8) from ultron_studio_version_reviews r join ultron_studio_versions v on v.id = r.version_id where v.uuid = '$V' order by r.id"
mira "una sola revisión, 'approved', de la cuenta 38" "$(q "select case when count(*) = 1 and bool_and(r.decision = 'approved' and r.reviewer_admin_id = 38) then 'sí' else count(*)::text || ' revisiones: ' || coalesce(string_agg(r.decision || '/' || r.reviewer_admin_id, ','), 'ninguna') end from ultron_studio_version_reviews r join ultron_studio_versions v on v.id = r.version_id where v.uuid = '$V'")"
mira "quien aprueba no es quien la creó (cuatro ojos)" "$(q "select case when count(*) > 0 and bool_and(r.reviewer_admin_id <> v.created_by_admin_id) then 'sí' else 'misma cuenta o sin revisión' end from ultron_studio_version_reviews r join ultron_studio_versions v on v.id = r.version_id where v.uuid = '$V'")"
mira "revisó el mismo contenido que tiene la versión" "$(q "select case when count(*) > 0 and bool_and(r.content_hash = v.content_hash) then 'sí' else 'contenido distinto o sin revisión' end from ultron_studio_version_reviews r join ultron_studio_versions v on v.id = r.version_id where v.uuid = '$V'")"
mira "la aprobación es posterior al envío a revisión" "$(q "select case when count(*) > 0 and bool_and(r.created_at >= v.submitted_at) then 'sí' else 'anterior al envío o sin revisión' end from ultron_studio_version_reviews r join ultron_studio_versions v on v.id = r.version_id where v.uuid = '$V'")"
mira "la cuenta 38 existe, está activa y es de revisión (no es la técnica)" "$(q "select case when status = 'active' and id <> 32 then 'sí' else status end from admins where id = 38")"
echo "   la cuenta 38 hoy: $(q "select 'rol ' || coalesce(role, '?') || ' · ' || status from admins where id = 38")"
echo "   peticiones a la API sobre esta versión (hora UTC · método · final de la ruta · código), sin direcciones:"
grep -h "ultron-studio/versions/$V" /var/log/nginx/access.log 2>/dev/null | awk '{ n = split($7, p, "/"); print "      " substr($4, 2) " · " substr($6, 2) " · " (p[n] ~ /^[0-9a-f-]{36}/ ? "(la versión)" : p[n]) " · " $9 }' | sed -E 's/\?[^ ]*//' | tail -12
a=$(grep -h "ultron-studio/versions/$V" /var/log/nginx/access.log 2>/dev/null | awk '$6 == "\"POST" && $7 ~ /\/approve(\?|$)/ && $9 ~ /^20/' | wc -l)
mira "la aprobación entró por la API pública (POST …/approve con 200)" "$([ "$a" -ge 1 ] && echo sí || echo "$a peticiones")"
echo "[3] corresponde a la revisión $REVISION"
H=$(git -C /var/www/api rev-parse HEAD)
mira "producción sirve el commit integrado y desplegado (${COMMIT:0:8}), limpio" "$([ "$H" = "$COMMIT" ] && [ -z "$(git -C /var/www/api status --porcelain --untracked-files=no)" ] && echo sí || echo "$H")"
R=$(grep -o -E "VERSION = '[0-9.-]+'" /var/www/api/backend/app/Services/UltronStudio/StudioLabEngineFlow.php | head -1)
mira "el motor del laboratorio es la revisión $REVISION" "$([ "$R" = "VERSION = '$REVISION'" ] && echo sí || echo "$R")"
U=$(git -C /var/www/api reflog -1 --date=iso --format='%H · %gd' 2>/dev/null)
mira "el último movimiento del código en el servidor es el despliegue de esa revisión (${U:43:32})" "$([ "${U:0:40}" = "$COMMIT" ] && echo sí || echo "${U:0:12}")"
echo "[4] medir no publica"
P=$(cd /var/www/api/backend && sudo -u www-data php artisan ultron-studio:publication-check --json 2>/dev/null | python3 -c "
import json, sys
d = json.load(sys.stdin); p = d.get('publication') or {}
print(str(d.get('ok')) + ' ' + str((p.get('head') or {}).get('seq')) + ' ' + str((p.get('canary') or {}).get('versionUuid'))[:8])")
mira "la publicación sigue igual (ok, cabeza 5, canaria 39cfae9f) y la versión nueva no está publicada" "$([ "$P" = "True 5 39cfae9f" ] && echo sí || echo "$P")"
echo "   laboratorio hoy (día de Bogotá $(TZ=America/Bogota date +%d-%m)): $(q "select count(*) || ' ejecuciones · gasto ' || coalesce(sum(cost_micros), 0) || ' micros' from ultron_studio_lab_runs where created_at >= (date_trunc('day', now() at time zone 'America/Bogota') at time zone 'America/Bogota')")"
echo "   colas: $(q "select coalesce(string_agg(queue || '=' || n, ' '), 'vacías') from (select queue, count(*) n from jobs group by queue) t") · workers: $(supervisorctl status 2>/dev/null | awk '{print $2}' | sort | uniq -c | tr -s ' ' | tr '\n' ' ')"
[ "$malas" = 0 ] && echo "CONDICIONES: TODAS SE CUMPLEN" || echo "CONDICIONES: $malas NO se cumplen: NO se lanza la medición"
exit "$malas"
