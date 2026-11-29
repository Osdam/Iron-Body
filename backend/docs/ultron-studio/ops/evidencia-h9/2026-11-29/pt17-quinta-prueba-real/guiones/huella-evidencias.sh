#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): huella de las evidencias del turno fallido de la quinta prueba real, para comparar
# ANTES y DESPUÉS de mover la canaria a una conversación limpia. No escribe nada y no imprime teléfonos ni textos.
# Se ejecuta EN EL SERVIDOR: ssh ironbody-vps 'bash -s <conversación> <mensaje 1> <mensaje 2> <flujo n8n> "<desde UTC>"' < huella-evidencias.sh
# Cada línea «HUELLA <grupo> <md5>» resume un grupo de filas; dos ejecuciones con la misma huella = filas idénticas.
export LC_ALL=C
CONV="${1:?conversación}"; M1="${2:?mensaje 1}"; M2="${3:?mensaje 2}"; FLUJO="${4:?flujo de n8n}"; DESDE="${5:?desde, UTC}"
for v in "$CONV" "$M1" "$M2"; do [[ "$v" =~ ^[0-9]+$ ]] || { echo "argumento no numérico"; exit 2; }; done
[[ "$FLUJO" =~ ^[A-Za-z0-9]+$ ]] || { echo "flujo no válido"; exit 2; }
[[ "$DESDE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || { echo "fecha no válida"; exit 2; }
cd /var/www/api/backend || exit 3
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -F ' | ' -d ironbody -c "$1" 2>&1 | head -60 ); }
nq() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=8000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -F ' | ' -v ON_ERROR_STOP=1 -c "$1" 2>&1 | head -30; }
echo "── huella tomada a las $(date -u '+%Y-%m-%d %H:%M:%S') UTC"
echo "── A. mensajes de la conversación #$CONV (id | sentido | quién | estado | creado | actualizado | huella de la fila)"
q "select id, direction, sender_type, coalesce(status, ''), to_char(created_at, 'MM-DD HH24:MI:SS'), to_char(updated_at, 'MM-DD HH24:MI:SS'), md5(m::text) from marketing_messages m where conversation_id = $CONV order by id" | sed 's/^/   /'
echo "HUELLA mensajes $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(m::text), ',' order by id), '')) from marketing_messages m where conversation_id = $CONV")"
echo "── B. eventos hacia ULTRON de los dos entrantes (id | mensaje | estado | creado | huella de la fila)"
q "select id, message_id, status, to_char(created_at, 'MM-DD HH24:MI:SS'), md5(e::text) from marketing_automation_events e where message_id in ($M1, $M2) order by id" | sed 's/^/   /'
echo "HUELLA eventos $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(e::text), ',' order by id), '')) from marketing_automation_events e where conversation_id = $CONV")"
echo "── C. acciones del asesor en la conversación"
echo "HUELLA acciones $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(a::text), ',' order by id), '')) from marketing_ai_actions a where conversation_id = $CONV") · de los dos entrantes: $(q "select count(*) from marketing_ai_actions where source_event_id in ($M1, $M2)")"
echo "── D. trabajos fallidos (id | cola | falló | huella de la fila)"
q "select id, queue, to_char(failed_at, 'MM-DD HH24:MI:SS'), md5(f::text) from failed_jobs f order by id" | sed 's/^/   /'
echo "HUELLA trabajos_fallidos $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(f::text), ',' order by id), '')) from failed_jobs f")"
echo "── E. paradas del freno (id | motivo | puesto | soltado | huella de la fila)"
q "select id, reason, to_char(engaged_at, 'MM-DD HH24:MI:SS'), coalesce(to_char(released_at, 'MM-DD HH24:MI:SS'), 'PUESTO'), md5(u::text) from ultron_aborts u order by id" | sed 's/^/   /'
echo "HUELLA freno $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(u::text), ',' order by id), '')) from ultron_aborts u")"
echo "── F. incidentes (id | clase | estado | ocurrencias | primera vez | última vez | huella de la fila)"
q "select id, kind, status, occurrences, to_char(first_seen_at, 'MM-DD HH24:MI:SS'), to_char(last_seen_at, 'MM-DD HH24:MI:SS'), md5(i::text) from incidents i order by id" | sed 's/^/   /'
echo "HUELLA incidentes_salvo_el_4 $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(i::text), ',' order by id), '')) from incidents i where id <> 4")"
echo "HUELLA incidente_4 $(q "select status || ' · ' || occurrences || ' ocurrencias · última vez ' || to_char(last_seen_at, 'HH24:MI:SS') || ' · ' || md5(i::text) from incidents i where id = 4")"
echo "HUELLA incidente_4_evidencia $(q "select md5(coalesce(evidence::text, '') || coalesce(correlation_ids::text, '') || first_seen_at::text || status || severity) from incidents where id = 4")"
echo "HUELLA sucesos_de_incidentes $(q "select count(*) || ' filas ' || md5(coalesce(string_agg(md5(s::text), ',' order by id), '')) from incident_events s")"
echo "── G. n8n: ejecuciones del flujo $FLUJO desde $DESDE (id | estado | modo | inicio | fin)"
nq "select e.id, e.status, e.mode, to_char(e.\"startedAt\", 'HH24:MI:SS'), coalesce(to_char(e.\"stoppedAt\", 'HH24:MI:SS'), '-') from execution_entity e where e.\"workflowId\" = '$FLUJO' and e.\"startedAt\" >= '$DESDE' order by e.id" | sed 's/^/   /'
echo "HUELLA n8n_ejecuciones $(nq "select count(*) || ' filas ' || md5(coalesce(string_agg(e.id::text || e.status || e.mode || e.\"startedAt\"::text || coalesce(e.\"stoppedAt\"::text, ''), ',' order by e.id), '')) from execution_entity e where e.\"workflowId\" = '$FLUJO' and e.\"startedAt\" >= '$DESDE'")"
echo "HUELLA n8n_datos $(nq "select count(*) || ' filas ' || md5(coalesce(string_agg(d.\"executionId\"::text || md5(d.data), ',' order by d.\"executionId\"), '')) from execution_data d join execution_entity e on e.id = d.\"executionId\" where e.\"workflowId\" = '$FLUJO' and e.\"startedAt\" >= '$DESDE'")"
echo "── H. la conversación #$CONV (lo único que el cambio debe tocar: estado y fecha de cierre)"
q "select 'estado ' || status || ' · cerrada ' || coalesce(to_char(closed_at, 'MM-DD HH24:MI:SS'), '-') || ' · IA ' || ai_enabled || ' · relevo ' || human_takeover || ' · fase ' || coalesce(commercial_phase, '-') || ' · último mensaje ' || to_char(last_message_at, 'MM-DD HH24:MI:SS') from marketing_conversations where id = $CONV" | sed 's/^/   /'
echo "HUELLA conversacion_memoria $(q "select md5(coalesce(memory::text, '')) from marketing_conversations where id = $CONV")"
echo "HUELLA conversacion_resto $(q "select md5((to_jsonb(c) - 'status' - 'closed_at' - 'updated_at')::text) from marketing_conversations c where id = $CONV")"
echo "── I. registro de Laravel: errores del vigía de hoy"
HOY=$(date -u +%Y-%m-%d)
echo "HUELLA registro_vigia $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/ {print substr($0,2,19)}' storage/logs/laravel*.log 2>/dev/null | wc -l | tr -d ' ') errores · primero $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/ {print substr($0,13,8); exit}' storage/logs/laravel*.log 2>/dev/null) · último $(awk -v d="$HOY 17:00:00" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/ {u=substr($0,13,8)} END {print u}' storage/logs/laravel*.log 2>/dev/null)"
echo "HUELLA registro_otros_errores $(awk -v d="$HOY 16:45:00" 'substr($0,2,19) >= d && /production.ERROR/ && !/turn-watchdog/' storage/logs/laravel*.log 2>/dev/null | wc -l | tr -d ' ') desde las 16:45"
