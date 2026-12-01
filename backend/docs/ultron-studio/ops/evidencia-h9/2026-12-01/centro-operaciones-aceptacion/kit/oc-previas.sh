#!/bin/bash
# Centro de Operaciones de ULTRON STUDIO · comprobaciones previas al PASO 1 (P → N1 por deploy-cierre-lote.sh). devops,
# 01-12-2026, sobre el patrón de u7-previas.sh. NO despliega nada. En producción SOLO LECTURA: git, supervisor, ficheros,
# psql con default_transaction_read_only y sondas PHP dentro de una transacción READ ONLY. No hace git fetch en el
# servidor ni escribe en él (sin carpetas temporales: las sondas van por la entrada estándar).
# Sale con 1 si algo no cuadra: un rojo NO se salta, se estudia. Si TODO cuadra deja $OC_TMP/oc-previas-paso1.ok, que
# oc-desplegar-paso1.sh exige (los mismos P y N1, la misma lista, la pausa y los frenos leídos, de menos de 60 minutos).
# Variables obligatorias: OC_REPO (el clon con P, N1 y N2), OC_TMP (carpeta FUERA del repositorio y fuera de /tmp,
# /private/tmp y /private/var/folders, que se purgan a los 3 días; el LEEME propone
# /Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/operaciones-studio-20261201/despliegue-tmp) y OC_DESDE (desde
# cuándo contar errores y 5xx, «AAAA-MM-DD HH:MM:SS» UTC; por ejemplo, una hora antes). OC_P y OC_N1, opcionales (por
# defecto, los de oc-declaraciones.sh). N1 ya está en origin/main (subido el 01-12, ≈16:12 UTC): aquí se EXIGE.
set -u
export LC_ALL=C
L=${OC_REPO:?pon OC_REPO con el clon que tiene P, N1 y N2}
S=${OC_TMP:?pon OC_TMP con una carpeta fuera del repositorio y fuera de /tmp (LEEME: …/operaciones-studio-20261201/despliegue-tmp)}
DESDE=${OC_DESDE:?pon OC_DESDE con la hora UTC desde la que contar errores (AAAA-MM-DD HH:MM:SS)}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "OC_DESDE no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
AQUI=$(cd "$(dirname "$0")" && pwd -P)
P=$(git -C "$L" rev-parse -q --verify "${OC_P:-eafe5ab1a5ca486e48d67f454a54514034d84623}^{commit}") || { echo "OC_P no es un commit de $L"; exit 2; }
N1=$(git -C "$L" rev-parse -q --verify "${OC_N1:-9b0110387c5ba133be374cecedc867b7ed646b6e}^{commit}") || { echo "OC_N1 no es un commit de $L"; exit 2; }
HUELLA_GUION=7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0
SONDAS=ee847434077efd3c359d331cecf885b418f04c6e      # feat/ultron-studio-h9: estado-antes-despues.sh (solo lectura)
CP=backend/docs/ultron-studio/ops/comprobacion-produccion
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
mkdir -p "$S" || exit 2
SR=$(cd "$S" && pwd -P) || exit 2
case "$SR/" in "$(git -C "$L" rev-parse --show-toplevel)"/*) echo "OC_TMP está dentro del repositorio: usa una carpeta fuera"; exit 2 ;; esac
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "OC_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME (…/operaciones-studio-20261201/despliegue-tmp)"; exit 2 ;; esac
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
c8() { git -C "$L" rev-parse --short=8 "$1"; }
rm -f "$S/oc-previas-paso1.ok"

echo "[1] LOS COMMITS Y LAS DECLARACIONES (local) · $(date -u +%H:%M:%S) UTC · P = $(c8 "$P") (lo que sirve producción) · N1 = $(c8 "$N1") (paso 1)"
git -C "$L" fetch -q origin
om=$(git -C "$L" rev-parse origin/main)
[ "$om" = "$N1" ] && si "origin/main = N1 ($(c8 "$N1")): el push del PASO 1 ya está hecho (01-12, ≈16:12 UTC) y el guion exige origin/main = el nuevo" \
  || no "origin/main es $(c8 "$om"), no N1 ($(c8 "$N1")): el guion lo exige igual al nuevo. Si es N2, se subió antes de tiempo (va justo antes de AU-4): PARAR. Si es otro, otra sesión movió main: rehacer N1 encima con merge, regenerar y revisar las declaraciones"
OC_REPO="$L" OC_P="$P" OC_N1="$N1" bash "$AQUI/oc-declaraciones.sh" validar "$AQUI/declaraciones" > "$S/oc-declaraciones.txt" 2>&1; rc=$?
grep -E '✗|· [0-9]+ ficheros' "$S/oc-declaraciones.txt" | cut -c1-200
[ "$rc" = 0 ] && si "oc-declaraciones.sh validar: código 0 (las declaraciones del kit, byte a byte las que salen de git, y sus comprobaciones)" || no "oc-declaraciones.sh validar salió con $rc ($S/oc-declaraciones.txt)"
cp "$AQUI/declaraciones/paso1/lista.txt" "$S/oc-lista-paso1.txt"

echo "[2] EL SERVIDOR (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"guion: \$(sha256sum /root/deploy-cierre-lote.sh 2>/dev/null | cut -c1-64)\"; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"unidades fallidas: \$(systemctl --failed --no-legend | wc -l)\"; echo \"carpeta del paso 1: \$(ls -1 /root/oc-paso1 2>/dev/null | wc -l) ficheros\"; echo \"disco: \$(df -h / | awk 'NR==2{print \$5\" usado, \"\$4\" libres\"}')\"; echo \"en marcha desde: \$(uptime -s)\"; echo \"opcache del FPM: \$(grep -rhiE '^[[:space:]]*(php_(admin_)?(value|flag)\\[)?opcache\\.(enable|validate_timestamps|revalidate_freq)' /etc/php/*/fpm/ 2>/dev/null | tr -d ' ' | sort -u | paste -sd ' ' -)(fin)\"; echo \"hora: \$(date -u +%H:%M:%S)\"" > "$S/oc-servidor-antes.txt" 2>/dev/null
sed 's/^/   /' "$S/oc-servidor-antes.txt" | cut -c1-200
grep -q "^guion: $HUELLA_GUION" "$S/oc-servidor-antes.txt" && si "el guion del servidor es el de N1 (${HUELLA_GUION:0:8}…, el de la unidad 7)" || no "el guion del servidor no es el revisado ${HUELLA_GUION:0:8}…: oc-desplegar-paso1.sh se negará (NO lo sustituye); PARAR y averiguar quién lo cambió"
grep -q "^sirve: $P\$" "$S/oc-servidor-antes.txt" && si "producción sirve P ($(c8 "$P"))" || no "producción no sirve P: otra sesión desplegó; rehacer la lista con lo que sirve"
grep -q "^cambios con seguimiento: 0" "$S/oc-servidor-antes.txt" && si "sin cambios ajenos en el árbol del servidor" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/oc-servidor-antes.txt" && si "ninguna sesión de tmux (ningún despliegue en marcha)" || no "hay sesiones de tmux"
grep -q "^workers RUNNING: 14 de 14" "$S/oc-servidor-antes.txt" && si "14 de 14 workers en marcha" || no "los workers no están 14 de 14"
grep -q "^unidades fallidas: 0" "$S/oc-servidor-antes.txt" && si "ningún servicio fallido" || no "hay servicios fallidos"
grep -q "^carpeta del paso 1: 0 ficheros" "$S/oc-servidor-antes.txt" && si "/root/oc-paso1 no existe todavía" || echo "   · /root/oc-paso1 ya existe (una pasada anterior del lanzador): el lanzador la sobrescribe"
oc=$(sed -n 's/^opcache del FPM: //p' "$S/oc-servidor-antes.txt"); oc=${oc%(fin)}
printf '%s\n' $oc | grep -qiE 'validate_timestamps\]?=(0|off|false|no)$' && no "OPcache del FPM no revalida ($oc): el FPM no vería el código nuevo sin recargarlo (otra orden)" || si "OPcache del FPM revalida (${oc:-valores por defecto})"

echo "[3] LO QUE CONDICIONA EL PASO 1 (oc-previa.php y oc-previa-entorno.php, como www-data, solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa.php" > "$S/oc-previa.txt" 2>&1
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa-entorno.php" > "$S/oc-previa-entorno.txt" 2>&1
sed 's/^/   /' "$S/oc-previa.txt" "$S/oc-previa-entorno.txt" | cut -c1-200
F="$S/oc-previa.txt"; E="$S/oc-previa-entorno.txt"
grep -q '^\[1\] marketing.ultron.enabled = true$' "$F" && si "ULTRON encendido en el servidor (el techo)" || no "marketing.ultron.enabled no es true"
grep -q 'canary_conversation_id = 991$' "$F" && grep -q 'payment_canary_conversation_id = 991$' "$F" && si "canaria y canaria de pagos: 991 en la caché" || no "la canaria (o la de pagos) no es 991 en la caché"
grep -q 'payment_links_enabled = false$' "$F" && grep -q 'auto_analyze = false$' "$F" && si "enlaces de pago y análisis automático, apagados" || no "payment_links_enabled o auto_analyze no son false"
grep -q "cache.default = 'database' (driver 'database')" "$F" && si "caché en base de datos (los cerrojos de withoutOverlapping y onOneServer funcionan)" || no "cache.default no es database: los cerrojos de las tareas nuevas no serían los de siempre"
grep -q '^\[2\] ultron_canary_slots=no · ultron_operation_approvals=no · ultron_operation_events=no · marketing_agent_settings.scope=no$' "$F" && si "el esquema nuevo no existe todavía (lo que exige el paso 0 del guion)" || no "alguna tabla o la columna scope YA existe: PARAR y avisar a database-specialist"
PAUSA=$(sed -nE 's/^\[3\] fila 1 de marketing_agent_settings: paused=(true|false)$/\1/p' "$F")
FRENOS=$(sed -n 's/^ *frenos abiertos (ultron_aborts sin released_at): \([0-9]*\)$/\1/p' "$F")
[ "$PAUSA" = false ] && si "pausa: false (se guarda para comparar después)" || no "la pausa no es false (${PAUSA:-ilegible}): decidirlo antes (con la pausa echada el modo efectivo será «off»)"
[ "$FRENOS" = 0 ] && si "frenos de ULTRON abiertos: 0 (se guarda para comparar después)" || no "hay frenos de ULTRON abiertos (${FRENOS:-ilegible}): decidirlo antes"
grep -q '^\[4\] conversación 991: .* estado=open · .* relevo=false · asignada=false · revisión=false$' "$F" && si "la #991 existe, abierta, sin relevo, sin asignar y sin revisión (canal e IA, como se leen en [4])" || no "la #991 no está como se espera (la migración 5 la convierte en la plaza 1): leer [4]"
grep -qE 'último saliente humano: (nunca|hace ([0-9]{5,}|[2-9][0-9]{3}|1[5-9][0-9]{2}|14[4-9][0-9]) min)' "$F" && si "ningún saliente humano en la #991 dentro de la cortesía de 1440 min" || no "hay un saliente humano reciente en la #991: con la cortesía de 1440 min el turno se pararía; decidirlo antes"
sa=$(sed -n 's/^\[5\] cuentas activas con rol Super Admin: \([0-9]*\)$/\1/p' "$F")
[ "${sa:-0}" -ge 2 ] && si "cuentas Super Admin activas: $sa (los cuatro ojos necesitan dos personas)" || no "cuentas Super Admin activas: ${sa:-?} (los cuatro ojos necesitan al menos dos)"
grep -q 'las 10 comprobaciones dan lo esperado' "$F" && si "las 10 expresiones nuevas, iguales en el PCRE del servidor" || no "alguna expresión nueva no se comporta igual en el PCRE del servidor"
grep -q 'en el fichero de entorno: 991 ' "$E" && si "el FICHERO de entorno define la canaria = 991 (lo que leerá la migración 5 con la caché vaciada)" || no "el fichero de entorno NO define MARKETING_ULTRON_CANARY_CONVERSATION_ID=991 (leer [1]): la migración 5 no crearía la plaza 1; PARAR"
grep -q 'llamadas vivas 0 ' "$E" && grep -q 'trabajos en la cola voice: 0$' "$E" && si "ninguna llamada viva ni trabajos de voz en espera" || no "hay llamadas vivas o trabajos de voz, o no se pudo leer: NO desplegar"
grep -q 'freno de voz: ECHADO' "$E" && si "el freno de voz está echado (condición de --llamadas=abiertas)" || no "el freno de voz NO está echado: echarlo antes por su vía (o decidirlo con el propietario); el guion reinicia el worker de la voz"
grep -q 'llaves de llamadas y envíos: CALLS true · SENDS false' "$E" && si "llamadas ABIERTAS en el código y envíos CERRADOS (lo que declara --llamadas=abiertas)" || no "las llaves no son CALLS true · SENDS false"
grep -q '^\[3\] rutas registradas: 1052 · ' "$E" && grep -q 'bajo api/admin/ultron/operations: 0 · órdenes nuevas registradas: 0$' "$E" && si "1052 rutas, ninguna del Centro de Operaciones ni sus órdenes (después: 1072)" || no "las rutas no son 1052 o ya hay rutas u órdenes del Centro de Operaciones"

echo "[4] LA BASE (sudo -u postgres, default_transaction_read_only): privilegios por defecto, cerrojos y transacciones largas"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -f -" > "$S/oc-bd-antes.txt" 2>&1 <<'SQL'
SELECT 'tablas: ' || coalesce((SELECT string_agg(a.privilege_type, ',' ORDER BY a.privilege_type) FROM pg_default_acl d CROSS JOIN LATERAL aclexplode(d.defaclacl) a JOIN pg_roles o ON o.oid = d.defaclrole JOIN pg_roles r ON r.oid = a.grantee WHERE o.rolname = 'iron' AND r.rolname = 'iron_app' AND d.defaclobjtype = 'r'), '-');
SELECT 'secuencias: ' || coalesce((SELECT string_agg(a.privilege_type, ',' ORDER BY a.privilege_type) FROM pg_default_acl d CROSS JOIN LATERAL aclexplode(d.defaclacl) a JOIN pg_roles o ON o.oid = d.defaclrole JOIN pg_roles r ON r.oid = a.grantee WHERE o.rolname = 'iron' AND r.rolname = 'iron_app' AND d.defaclobjtype = 'S'), '-');
SELECT 'cerrojos de otras sesiones (settings · conversaciones · admins): ' || (SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation WHERE c.relname = 'marketing_agent_settings') || ' · ' || (SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation WHERE c.relname = 'marketing_conversations') || ' · ' || (SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation WHERE c.relname = 'admins');
SELECT 'transacciones de más de 30 s: ' || count(*) FROM pg_stat_activity WHERE datname = current_database() AND state <> 'idle' AND xact_start < now() - interval '30 seconds' AND pid <> pg_backend_pid();
SELECT 'filas de marketing_agent_settings: ' || count(*) FROM marketing_agent_settings;
SQL
sed 's/^/   /' "$S/oc-bd-antes.txt" | cut -c1-200
grep -q '^tablas: DELETE,INSERT,SELECT,UPDATE$' "$S/oc-bd-antes.txt" && si "las tablas nuevas de iron heredarán para iron_app exactamente SELECT, INSERT, UPDATE y DELETE: «rawd», lo declarado" || no "los privilegios por defecto de iron para iron_app en tablas no son DELETE,INSERT,SELECT,UPDATE: el paso 4 volvería atrás; PARAR y avisar a database-specialist"
grep -q '^secuencias: .*USAGE' "$S/oc-bd-antes.txt" && si "y USAGE en sus secuencias (un INSERT no dará 42501)" || no "los privilegios por defecto en secuencias no traen USAGE: PARAR y avisar a database-specialist"
grep -q '^transacciones de más de 30 s: 0$' "$S/oc-bd-antes.txt" && si "ninguna transacción de más de 30 s (las migraciones esperan como mucho 5 s por un cerrojo)" || no "hay transacciones largas: esperar (una migración daría 55P03 y reintentaría)"
grep -q '^filas de marketing_agent_settings: 1$' "$S/oc-bd-antes.txt" && si "marketing_agent_settings tiene la fila única (el ALTER no reescribe nada)" || no "marketing_agent_settings no tiene exactamente una fila"

echo "[5] ERRORES, VENTANA Y ESTADO GENERAL"
git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/oc-estado-antes.txt" 2>/dev/null
grep -E "production.ERROR|failed_jobs|trabajos en espera|publication-check" "$S/oc-estado-antes.txt" | cut -c1-170 | sed 's/^ */   /'
grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/oc-estado-antes.txt" && si "0 errores y 0 respuestas 5xx desde $DESDE UTC" || no "hay errores o 5xx desde $DESDE UTC: el guion los contaría como desvío; aclararlos antes"
grep -q "publication-check → salida 0" "$S/oc-estado-antes.txt" && si "las publicaciones del Studio verifican" || no "publication-check no da 0"
hm=$(date -u +%H%M)
case "$hm" in 182[5-9]|183*|184*|185[0-2]|185[5-9]|190*|191*|192[0-2]|195[5-9]|200*|201*|202[0-2]|235[5-9]|000[0-5]|115[5-9]|120[0-5]|155[5-9]|160[0-5]) no "dentro de una oleada de avisos o de una pasada de bienestar ($hm UTC): esperar" ;; *) si "fuera de las oleadas de avisos y de las pasadas de bienestar ($hm UTC)" ;; esac
case "${hm:2:2}" in 0[2-9]|1[0-9]|2[0-5]|3[2-9]|4[0-9]|5[0-5]) si "lejos de la pasada del monitor del H7 (minuto ${hm:2:2})" ;; *) no "cerca de la pasada del monitor del H7 (:00 y :30; minuto ${hm:2:2}): esperar a :02 o a :32" ;; esac

echo
if [ "$mal" = 0 ]; then
  ( umask 077; printf 'P=%s N1=%s LISTA=%s PAUSA=%s FRENOS=%s HORA=%s\n' "$P" "$N1" "$(shasum -a 256 "$S/oc-lista-paso1.txt" | cut -c1-64)" "$PAUSA" "$FRENOS" "$(date +%s)" > "$S/oc-previas-paso1.ok" )
  echo "COMPROBACIONES PREVIAS DEL PASO 1: TODAS EN VERDE · $(date -u +%H:%M:%S) UTC (falta la autorización del propietario; oc-previas-paso1.ok vale 60 minutos)"
else
  echo "COMPROBACIONES PREVIAS DEL PASO 1: HAY FALLOS → NO DESPLEGAR"; exit 1
fi
