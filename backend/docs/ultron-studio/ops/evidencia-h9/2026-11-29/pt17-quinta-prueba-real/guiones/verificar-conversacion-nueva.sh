#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): comprueba que la conversación canaria NUEVA quedó asociada al mismo número que la
# anterior y que el vigía dejó de fallar. No escribe nada. Del teléfono solo imprime las cuatro últimas cifras.
# Se ejecuta EN EL SERVIDOR: ssh ironbody-vps 'bash -s <anterior> <nueva> "<hora UTC del cambio>"' < verificar-conversacion-nueva.sh
export LC_ALL=C
ANT="${1:?conversación anterior}"; NUE="${2:?conversación nueva}"; DESDE="${3:?hora UTC del cambio}"
M1="${4:?mensaje 1}"; M2="${5:?mensaje 2}"; MENSAJES="${6:?mensajes que tenía la anterior}"
ENTRANTES="${7:-2}"; PARADAS="${8:-1}"   # cuántos de M1/M2 son entrantes del prospecto · paradas del freno que deben seguir abiertas
for v in "$ANT" "$NUE" "$M1" "$M2" "$MENSAJES" "$ENTRANTES" "$PARADAS"; do [[ "$v" =~ ^[0-9]+$ ]] || { echo "argumento no numérico"; exit 2; }; done
[[ "$DESDE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || { echo "fecha no válida"; exit 2; }
cd /var/www/api/backend || exit 3
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -F ' | ' -d ironbody -c "$1" 2>&1 | head -40 ); }
FALLOS=0
ok() { echo "   CORRECTO · $1"; }
mal() { echo "   FALLA    · $1"; FALLOS=$((FALLOS+1)); }
es() { [ "$1" = "$2" ] && ok "$3 ($1)" || mal "$3: se esperaba «$2» y hay «$1»"; }
echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · $(TZ=America/Bogota date '+%H:%M:%S') en Bogotá · anterior #$ANT · nueva #$NUE · cambio a las $DESDE UTC"
echo "── 1. la conversación nueva es del mismo número"
PA=$(q "select lead_id from marketing_conversations where id = $ANT"); PN=$(q "select lead_id from marketing_conversations where id = $NUE")
[ -n "$PN" ] && [ "$PA" = "$PN" ] && ok "mismo prospecto en las dos conversaciones (prospecto #$PN)" || mal "prospecto de la anterior «$PA», de la nueva «$PN»"
echo "   teléfono del prospecto: $(q "select length(regexp_replace(coalesce(phone, ''), '\\D', '', 'g')) || ' cifras, termina en ' || right(regexp_replace(coalesce(phone, ''), '\\D', '', 'g'), 4) || ' · id de WhatsApp termina en ' || right(regexp_replace(coalesce(meta_user_id, ''), '\\D', '', 'g'), 4) || ' · canal ' || channel || ' · no contactar: ' || do_not_contact from marketing_leads where id = ${PN:-0}")"
es "$(q "select count(*) from marketing_messages where conversation_id = $ANT and direction = 'inbound' and sender_type <> 'lead'")" "0" "entrantes de la anterior que no son del propio prospecto"
es "$(q "select count(*) from marketing_messages where id in ($M1, $M2) and conversation_id = $ANT and direction = 'inbound' and sender_type = 'lead'")" "$ENTRANTES" "entrantes indicados que son de ese prospecto y siguen en la anterior"
es "$(q "select count(*) from marketing_leads where regexp_replace(coalesce(phone, ''), '\\D', '', 'g') = (select regexp_replace(coalesce(phone, ''), '\\D', '', 'g') from marketing_leads where id = ${PN:-0})")" "1" "prospectos con ese número"
es "$(q "select do_not_contact::text from marketing_leads where id = ${PN:-0}")" "false" "el prospecto admite respuesta (no contactar)"
echo "── 2. la conversación nueva está en blanco y lista"
es "$(q "select status from marketing_conversations where id = $NUE")" "open" "estado"
es "$(q "select channel from marketing_conversations where id = $NUE")" "whatsapp" "canal"
es "$(q "select ai_enabled::text || '/' || human_takeover::text from marketing_conversations where id = $NUE")" "true/false" "IA encendida y sin relevo humano"
es "$(q "select commercial_phase from marketing_conversations where id = $NUE")" "NEW_LEAD" "fase comercial"
es "$(q "select count(*) from marketing_messages where conversation_id = $NUE")" "0" "mensajes en la nueva"
es "$(q "select count(*) from marketing_ai_actions where conversation_id = $NUE")" "0" "acciones del asesor en la nueva"
es "$(q "select count(*) from marketing_automation_events where conversation_id = $NUE")" "0" "eventos en la nueva"
echo "   memoria comercial de la nueva: $(q "select (select count(*) from jsonb_each(memory::jsonb) kv where kv.value not in ('null'::jsonb, '[]'::jsonb, '{}'::jsonb) and kv.key <> 'version') || ' claves con contenido · claves: ' || (select count(*) from jsonb_object_keys(memory::jsonb)) from marketing_conversations where id = $NUE")"
es "$(q "select count(*) from jsonb_each((select memory::jsonb from marketing_conversations where id = $NUE)) kv where kv.value not in ('null'::jsonb, '[]'::jsonb, '{}'::jsonb) and kv.key <> 'version'")" "0" "claves de memoria con contenido"
echo "── 3. la anterior quedó cerrada y la nueva es la única abierta de ese número"
es "$(q "select status from marketing_conversations where id = $ANT")" "closed" "estado de la anterior"
es "$(q "select string_agg(id::text, ',' order by id) from marketing_conversations where lead_id = ${PN:-0} and channel = 'whatsapp' and status = 'open'")" "$NUE" "conversaciones abiertas de ese número en WhatsApp"
es "$(q "select max(id) from marketing_conversations where lead_id = ${PN:-0} and channel = 'whatsapp'")" "$NUE" "la más reciente de ese número (donde caerá el próximo mensaje)"
es "$(q "select count(*) from marketing_messages where conversation_id = $ANT")" "$MENSAJES" "mensajes que conserva la anterior"
echo "── 4. la canaria apunta a la nueva (configuración que usan la API y los workers; se leen dos claves exactas)"
clave() { sudo -u www-data php artisan config:show "$1" --no-ansi 2>/dev/null | grep -F "$1" | grep -o -E '[0-9]+[[:space:]]*$' | tr -d '[:space:]'; }
es "$(clave marketing.ultron.canary_conversation_id)" "$NUE" "canaria en la configuración en caché"
es "$(clave marketing.ultron.payment_canary_conversation_id)" "$NUE" "canaria de pago en la configuración en caché"
es "$(stat -c '%U:%G %a' bootstrap/cache/config.php 2>/dev/null)" "www-data:www-data 600" "dueño y permisos de la configuración en caché"
echo "── 5. el freno no cambia (este guion no lo toca)"
es "$(q "select count(*) from ultron_aborts where released_at is null")" "$PARADAS" "paradas abiertas"
echo "   última parada: $(q "select 'parada ' || id || ' · ' || reason || ' · puesta ' || to_char(engaged_at, 'MM-DD HH24:MI:SS') || ' · soltada: ' || coalesce(to_char(released_at, 'MM-DD HH24:MI:SS'), 'no') from ultron_aborts order by id desc limit 1")"
echo "── 6. el vigía desde el cambio"
echo "   pasadas del planificador desde el cambio:"
awk -v d="$DESDE" '/turn-watchdog\]/ && substr($0,3,19) >= d {print "      " substr($0,3,19) "  " ($0 ~ /DONE/ ? "terminada" : "sin terminar")}' storage/logs/schedule.log 2>/dev/null | tail -8
PAS=$(awk -v d="$DESDE" '/turn-watchdog\]/ && substr($0,3,19) >= d' storage/logs/schedule.log 2>/dev/null | wc -l | tr -d ' ')
ERR=$(awk -v d="$DESDE" 'substr($0,2,19) >= d && /production.ERROR/ && /turn-watchdog/' storage/logs/laravel*.log 2>/dev/null | wc -l | tr -d ' ')
OTR=$(awk -v d="$DESDE" 'substr($0,2,19) >= d && /production.ERROR/ && !/turn-watchdog/' storage/logs/laravel*.log 2>/dev/null | wc -l | tr -d ' ')
echo "   pasadas: $PAS · errores del vigía: $ERR · otros errores: $OTR · último error del vigía de hoy: $(awk '/production.ERROR/ && /turn-watchdog/ {u=substr($0,2,19)} END {print u}' storage/logs/laravel*.log 2>/dev/null) UTC"
[ "$PAS" -ge 1 ] && ok "el vigía ha pasado $PAS vez/veces desde el cambio" || mal "el vigía todavía no ha pasado desde el cambio"
es "$ERR" "0" "errores del vigía desde el cambio"
es "$OTR" "0" "otros errores desde el cambio"
echo "   incidente 4: $(q "select status || ' · ' || occurrences || ' ocurrencias · última vez ' || to_char(last_seen_at, 'HH24:MI:SS') from incidents where id = 4") (no debe avanzar después del cambio)"
es "$(q "select count(*) from incidents where last_seen_at >= '$DESDE'")" "0" "incidentes con ocurrencias nuevas desde el cambio"
echo "── 7. salud"
echo "   workers: $(supervisorctl status 2>/dev/null | awk '{print $2}' | sort | uniq -c | tr -s ' ' | tr '\n' ' ') · cola: $(q "select coalesce(string_agg(queue || '=' || n, ' '), 'vacía') from (select queue, count(*) n from jobs group by queue) t") · failed_jobs: $(q "select count(*) from failed_jobs")"
es "$(supervisorctl status 2>/dev/null | awk '$2!="RUNNING"' | wc -l | tr -d ' ')" "0" "workers que no están RUNNING"
echo "── RESULTADO: $([ "$FALLOS" = 0 ] && echo 'TODO CORRECTO' || echo "$FALLOS COMPROBACIÓN(ES) FALLIDA(S)")"
exit "$FALLOS"
