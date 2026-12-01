#!/bin/bash
# Comprobaciones previas al PASO 2 de la UNIDAD 7 (PT-15, condición 2: ai/check en su propio cubo). Lead, 23-11-2026;
# en DOS PASOS desde el 30-11-2026 (devops): el paso 1 (N1, por hotfix-backend.sh) desplegó la aplicación y dejó el
# limitador internal-marketing-ai-check REGISTRADO sin que ninguna ruta lo nombre; el paso 2 (N2, con
# deploy-cierre-lote.sh 7a2fc9e3…) trae la clave (config/automation.php) y la ruta (routes/marketing.php).
# NO despliega nada. SOLO LECTURA en producción (la sonda de expresiones usa una carpeta temporal de /var/tmp que retira
# al acabar). EXIGE, además de esto: la aceptación de PT-17 y la autorización del propietario para el paso 2.
# Sale con 1 si algo no cuadra: un rojo NO se salta, se estudia. Si TODO cuadra deja $U7_TMP/u7-previas.ok, que
# u7-desplegar.sh exige (el mismo N1, el mismo N2, la misma lista y de menos de 60 minutos).
# Variables, todas obligatorias: U7_REPO (el clon con N1 y N2), U7_N1 (la integración 1: lo que sirve producción tras el
# paso 1), U7_N2 (la integración 2), U7_TMP (carpeta temporal fuera del repositorio) y U7_DESDE (la hora UTC del
# despliegue del paso 1, «AAAA-MM-DD HH:MM:SS»: desde ahí se cuentan los errores).
set -u
export LC_ALL=C
L=${U7_REPO:?pon U7_REPO con el clon que tiene N1 y N2}
N1=$(git -C "$L" rev-parse -q --verify "${U7_N1:?pon U7_N1 con la integración 1 (el paso 1, lo que sirve producción)}^{commit}") || { echo "U7_N1 no es un commit de $L"; exit 2; }
N2=$(git -C "$L" rev-parse -q --verify "${U7_N2:?pon U7_N2 con la integración 2 (el paso 2)}^{commit}") || { echo "U7_N2 no es un commit de $L"; exit 2; }
DESDE=${U7_DESDE:?pon U7_DESDE con la hora UTC del despliegue del paso 1 (AAAA-MM-DD HH:MM:SS)}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "U7_DESDE no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
BASE=aac0871a785797c2694060115f653d9b0050816c   # lo que servía producción antes del paso 1
# El guion que admite las llamadas abiertas declaradas (la misma huella que u7-declaraciones.sh y u7-desplegar.sh).
HUELLA_GUION=7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0
HUELLA_GUION_ANTERIOR=db4bc1f5d856da8d945c9f305cded769ba6c9d8c14ebc8a4a8672f0bea78547a
PROVEEDOR=backend/app/Providers/AppServiceProvider.php
BLOB_PROVEEDOR=fc7829c6f2b94660759c22d938ce3928eb7f1994   # con el limitador: el de N1 (y de N2), ya desplegado en el paso 1
VCP=backend/app/Services/Voice/VoiceCallPolicy.php
OSG=backend/app/Services/Outreach/Run/OutreachSendGate.php
CTP=backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php
CMP=backend/app/Services/Marketing/Ultron/Prompts/UltronPromptCompiler.php
AQUI=$(cd "$(dirname "$0")" && pwd -P)
H=$(cd "$AQUI/../.." && pwd -P)
D=backend/docs/ultron-studio/ops
S=${U7_TMP:?pon U7_TMP con una carpeta temporal fuera del repositorio}
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
c8() { git -C "$L" rev-parse --short=8 "$1"; }
rm -f "$S/u7-previas.ok"

echo "[1] LOS DOS COMMITS Y LAS DECLARACIONES (local) · $(date -u +%H:%M:%S) UTC · N1 = $(c8 "$N1") (paso 1, lo que sirve producción) · N2 = $(c8 "$N2") (paso 2)"
git -C "$L" fetch -q origin
om=$(git -C "$L" rev-parse origin/main)
if [ "$om" = "$N1" ]; then si "origin/main está en N1: N2 se sube después, en su propia orden y sin forzar"
elif [ "$om" = "$N2" ]; then si "origin/main ya está en N2 (subido)"
else no "origin/main es $(c8 "$om"): ni N1 ni N2 (¿otra sesión movió main? rehacer N2 sobre lo que sirve producción)"; fi
bash "$AQUI/u7-declaraciones.sh" validar "$N1" "$N2" "$S" > "$S/u7-declaraciones.txt" 2>&1; rc=$?
grep -E '✓|✗|^      [-+]|· lista' "$S/u7-declaraciones.txt" | sed 's/^ */      /' | cut -c1-200
[ "$rc" = 0 ] && si "u7-declaraciones.sh validar: código 0 (la lista, las cuatro declaraciones de N2 y la composición de N1 y N2)" || no "u7-declaraciones.sh validar salió con $rc (arriba)"
echo "   commits de N1 a N2 (primer padre): $(git -C "$L" log --first-parent --format='%h %s' "$N1..$N2" | cut -c1-90 | tr '\n' '|')"
[ "$(git -C "$L" branch -r --contains "$N2" | wc -l | tr -d ' ')" = "0" ] && echo "   · N2 todavía no está en el remoto (se sube con la autorización)" || echo "   · N2 ya está en el remoto"
[ "$(git -C "$L" diff --name-only "$N1" "$N2" -- backend/database backend/bootstrap backend/composer.json backend/composer.lock backend/vendor | wc -l | tr -d ' ')" = "0" ] && si "sin migraciones, ni arranque, ni dependencias" || no "hay migraciones, cambios de arranque o de dependencias"
# Las llamadas están ABIERTAS en el código desde A1 (24-11): tienen que estarlo en los DOS lados y sin tocar su fichero (el
# guion lo exige con --llamadas=abiertas y nunca las abre ni las cierra). Los envíos, CERRADOS en los dos y sin tocar.
est() { git -C "$L" show "$1:$2" 2>/dev/null | grep -cE "^[[:space:]]*public const $3 = $4;[[:space:]]*\$"; }
if [ "$(est "$N1" "$VCP" CALLS_ENABLED_IN_CODE true)$(est "$N2" "$VCP" CALLS_ENABLED_IN_CODE true)" = "11" ] && [ "$(git -C "$L" rev-parse "$N1:$VCP")" = "$(git -C "$L" rev-parse "$N2:$VCP")" ]; then si "llamadas: ABIERTAS en el código en N1 y en N2 y VoiceCallPolicy.php idéntico (el guion va con --llamadas=abiertas)"; else no "la constante de llamadas no está abierta en N1 y en N2, o VoiceCallPolicy.php cambia: este despliegue no la toca"; fi
if [ "$(est "$N1" "$OSG" SENDS_ENABLED_IN_CODE false)$(est "$N2" "$OSG" SENDS_ENABLED_IN_CODE false)" = "11" ] && [ "$(git -C "$L" rev-parse "$N1:$OSG")" = "$(git -C "$L" rev-parse "$N2:$OSG")" ]; then si "envíos automáticos: CERRADOS en el código en N1 y en N2 y OutreachSendGate.php idéntico"; else no "la constante de envíos no está cerrada en N1 y en N2, o OutreachSendGate.php cambia"; fi
x=$(git -C "$L" log --format=%s "$N1..$N2" | grep -cE '^(voice\(calls-open\)|outreach\(sends-open\)):')
[ "$x" = "0" ] && si "ningún commit de N1 a N2 se titula voice(calls-open): ni outreach(sends-open):" || no "$x commits de N1 a N2 abren llamadas o envíos"
git -C "$L" diff --quiet "$N1" "$N2" -- "$CTP" && si "CommercialTurnPolicy.php: el de N1 (la regla de agradecer entró con el paso 1); el paso 2 no lo toca" || no "CommercialTurnPolicy.php cambia en el paso 2: no es lo revisado"
[ "$(git -C "$L" rev-parse "$N2:$CMP")" = "$(git -C "$L" rev-parse "$N1:$CMP")" ] && [ "$(git -C "$L" rev-parse "$N1:$CMP")" = "$(git -C "$L" rev-parse "$BASE:$CMP")" ] && si "el compilador del asesor no cambia en ninguno de los dos pasos (sigue el 9)" || no "el compilador cambia"
echo "   · el guion de N1: sha256 $(git -C "$L" show "$N1:$D/deploy-cierre-lote.sh" | shasum -a 256 | cut -c1-16)… · el de N2: $(git -C "$L" show "$N2:$D/deploy-cierre-lote.sh" | shasum -a 256 | cut -c1-16)… (el que se sube y se ejecuta)"
echo "   sha256 de la lista: $(shasum -a 256 "$S/u7-lista.txt" | cut -c1-64)"

echo "[2] EXPRESIONES REGULARES DEL PASO 2 EN EL MOTOR DEL SERVIDOR (PCRE más antiguo que el local)"
T="$S/clases-u7"; rm -rf "$T"; mkdir -p "$T"
FICH=$(git -C "$L" diff --name-only --diff-filter=AM "$N1" "$N2" -- backend/app backend/config backend/routes backend/bootstrap backend/database | grep '\.php$')
git -C "$L" archive "$N2" $FICH | tar -x -C "$T"
CLASES="$T" php "$AQUI/sonda-regex.php" > "$S/u7-regex-local.txt" 2>&1; echo "código de salida: $?" >> "$S/u7-regex-local.txt"
# NB-4 (revisión de seguridad del 30-11): ya no es la ruta fija /var/tmp/sonda-u7, que otro usuario local podía crear o
# cambiar por un enlace entre el rm y el mkdir, el tar, el cat o el chmod -R de root. mktemp -d la crea root con 700, con
# un nombre aleatorio y fallando si ya existe: nadie más puede crearla antes ni escribir dentro. Su nombre se valida antes
# de ponerlo en las órdenes. Si no se puede crear, la comprobación queda en rojo (y sin la lectura de una pasada anterior).
RE_TD='^/var/tmp/sonda-u7[.][A-Za-z0-9]{10}$'
TD=$(ssh "${O[@]}" ironbody-vps "mktemp -d /var/tmp/sonda-u7.XXXXXXXXXX" 2>/dev/null)
if [[ "$TD" =~ $RE_TD ]]; then
  git -C "$L" archive "$N2" $FICH | ssh "${O[@]}" ironbody-vps "tar -x -C $TD"
  ssh "${O[@]}" ironbody-vps "cat > $TD/sonda.php" < "$AQUI/sonda-regex.php"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; chmod -R a+rX $TD; cd /tmp && sudo -u www-data env CLASES=$TD php $TD/sonda.php; echo \"código de salida: \$?\"; echo \"sintaxis PHP del servidor: \$(find $TD/backend -name '*.php' -print0 | xargs -0 -n1 php -l 2>&1 | grep -vc 'No syntax errors') ficheros con error\"; php -r 'echo \"PCRE del servidor: \", PCRE_VERSION, PHP_EOL;'; rm -r $TD && echo 'carpeta temporal retirada'" > "$S/u7-regex-servidor.txt" 2>/dev/null
else
  : > "$S/u7-regex-servidor.txt"; no "no se pudo preparar la carpeta temporal del servidor (mktemp -d)"
fi
echo "   local:    $(grep -E '^ficheros:|^HUELLA|^código de salida' "$S/u7-regex-local.txt" | tr '\n' ' ') (PCRE $(php -r 'echo PCRE_VERSION;'))"
echo "   servidor: $(grep -E '^ficheros:|^HUELLA|^código de salida|^sintaxis PHP|^PCRE del servidor|carpeta temporal' "$S/u7-regex-servidor.txt" | tr '\n' ' ')"
hl=$(grep '^HUELLA' "$S/u7-regex-local.txt"); hs=$(grep '^HUELLA' "$S/u7-regex-servidor.txt")
if [ -n "$hl" ] && [ "$hl" = "$hs" ] && grep -q '^código de salida: 0' "$S/u7-regex-local.txt" && grep -q '^código de salida: 0' "$S/u7-regex-servidor.txt" && grep -q '^sintaxis PHP del servidor: 0 ' "$S/u7-regex-servidor.txt"; then si "los ficheros del paso 2 compilan en el PHP del servidor y sus expresiones, igual que en local"; else no "los ficheros o sus expresiones NO compilan igual en el servidor: $(grep 'NO COMPILA' "$S/u7-regex-servidor.txt" | head -3 | tr '\n' ' ')"; fi

echo "[3] EL SERVIDOR, ANTES (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"guion: \$(sha256sum /root/deploy-cierre-lote.sh | cut -c1-64)\"; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"en marcha desde: \$(uptime -s)\"; echo \"carpeta de la unidad: \$(ls -1 /root/cierre-pt-15 2>/dev/null | tr '\n' ' ')(fin)\"; echo \"disco: \$(df -h / | awk 'NR==2{print \$5\" usado, \"\$4\" libres\"}')\"; echo \"unidades fallidas: \$(systemctl --failed --no-legend | wc -l)\"; echo \"hora: \$(date -u +%H:%M:%S)\"" > "$S/u7-servidor-antes.txt" 2>/dev/null
sed 's/^/   /' "$S/u7-servidor-antes.txt"
if grep -q "^guion: $HUELLA_GUION" "$S/u7-servidor-antes.txt"; then si "el guion de despliegue del servidor ya es el de N2 (${HUELLA_GUION:0:8}…)"; elif grep -q "^guion: $HUELLA_GUION_ANTERIOR" "$S/u7-servidor-antes.txt"; then si "el guion del servidor es el anterior revisado (db4bc1f5…): u7-desplegar.sh sube el de N2 y compara su huella antes de usarlo"; else no "el guion del servidor no es ni el anterior revisado ni el de N2"; fi
grep -q "^sirve: $N1" "$S/u7-servidor-antes.txt" && si "producción sirve N1 ($(c8 "$N1")): el paso 1 está desplegado" || no "producción no sirve N1: sin el paso 1 desplegado (o si otra sesión desplegó), el paso 2 NO va"
grep -q "^cambios con seguimiento: 0" "$S/u7-servidor-antes.txt" && si "sin cambios ajenos en el árbol del servidor" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/u7-servidor-antes.txt" && si "ningún despliegue en marcha" || no "hay sesiones de tmux"
grep -q "^workers RUNNING: 14 de 14" "$S/u7-servidor-antes.txt" && si "14 de 14 workers en marcha" || no "los workers no están 14 de 14"
grep -q "^unidades fallidas: 0" "$S/u7-servidor-antes.txt" && si "ningún servicio fallido" || no "hay servicios fallidos"
echo "   · en marcha desde: $(grep '^en marcha' "$S/u7-servidor-antes.txt" | cut -d' ' -f4-) (el último reinicio conocido fue el 23-11 a las 19:19:05 UTC)"
# Lo que hace que la ventana del 500 de ai/check NO exista en el paso 2 (DEPLOY_CIERRE_LOTES.md, unidad 7, «3 · DESVÍO»): el
# AppServiceProvider que sirve el FPM ya registra internal-marketing-ai-check. Se mira en el disco (el blob), cuánto lleva
# sin cambiar frente a la revalidación de OPcache del FPM (sin recargar nada, el FPM lo ve pasado revalidate_freq), y que
# la caché de rutas de hoy todavía no lo nombra. Solo se leen líneas «opcache.» (también las php_admin_value de un pool).
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; f=/var/www/api/backend/app/Providers/AppServiceProvider.php; echo \"proveedor en disco: \$(git -C /var/www/api hash-object \$f)\"; echo \"proveedor, segundos sin cambiar: \$(( \$(date +%s) - \$(stat -c %Y \$f) ))\"; echo \"opcache del FPM: \$(grep -rhiE '^[[:space:]]*(php_(admin_)?(value|flag)\\[)?opcache\\.(enable|validate_timestamps|revalidate_freq)' /etc/php/*/fpm/ 2>/dev/null | tr -d ' ' | sort -u | paste -sd ' ' -)(fin)\"; echo \"caché de rutas, menciones de internal-marketing-ai-check: \$(grep -c internal-marketing-ai-check /var/www/api/backend/bootstrap/cache/routes-v7.php)\"" > "$S/u7-limitador-servido.txt" 2>/dev/null
sed 's/^/   /' "$S/u7-limitador-servido.txt" | cut -c1-200
grep -q "^proveedor en disco: $BLOB_PROVEEDOR\$" "$S/u7-limitador-servido.txt" && si "el AppServiceProvider en disco es el de N1 (${BLOB_PROVEEDOR:0:12}: registra internal-marketing-ai-check)" || no "el AppServiceProvider en disco no es el de N1"
oc=$(sed -n 's/^opcache del FPM: //p' "$S/u7-limitador-servido.txt"); oc=${oc%(fin)}
rf=2; for v in $(printf '%s\n' $oc | grep -i 'revalidate_freq' | sed -E 's/^[^=]*=//; s/;.*//'); do case "$v" in ''|*[!0-9]*) rf=x; break ;; esac; [ "$v" -le "$rf" ] || rf=$v; done
seg=$(sed -n 's/^proveedor, segundos sin cambiar: //p' "$S/u7-limitador-servido.txt")
if printf '%s\n' $oc | grep -qiE 'validate_timestamps\]?=(0|off|false|no)$'; then no "el FPM tiene la revalidación de OPcache apagada ($oc): sin recargarlo no vería el proveedor del paso 1; PARAR"
elif [ "$rf" = x ] || [ "$rf" -gt 300 ]; then no "opcache.revalidate_freq del FPM no es un número de como mucho 300 s ($oc)"
elif [ -n "$seg" ] && [ "$seg" -gt $((rf + 30)) ] 2>/dev/null; then si "el FPM revalida cada $rf s y el proveedor lleva $seg s sin cambiar: el FPM ya sirve el limitador, sin recargar nada"
else no "el proveedor cambió hace ${seg:-?} s (revalidate_freq $rf s): esperar $((rf + 30)) s desde el paso 1 y repetir"; fi
grep -q "^caché de rutas, menciones de internal-marketing-ai-check: 0\$" "$S/u7-limitador-servido.txt" && si "la caché de rutas de hoy no nombra el limitador nuevo (ai/check sigue en el cubo del asesor): el estado de partida del paso 2" || no "la caché de rutas ya nombra internal-marketing-ai-check (o no se pudo leer): ¿el paso 2 ya está desplegado?"
hm=$(date -u +%H%M)
case "$hm" in 182[5-9]|183*|184*|185[0-2]|185[5-9]|190*|191*|192[0-2]|195[5-9]|200*|201*|202[0-2]|235[5-9]|000[0-5]|115[5-9]|120[0-5]|155[5-9]|160[0-5]) no "estamos dentro de una oleada de avisos o de una pasada de bienestar ($hm UTC): esperar" ;; *) si "fuera de las oleadas de avisos y de las pasadas de bienestar ($hm UTC)" ;; esac
# El monitor del H7 (ultron-studio:monitor) pasa a :00 y a :30 UTC: el despliegue se lanza justo después de una pasada.
case "${hm:2:2}" in 0[2-9]|1[0-9]|2[0-5]|3[2-9]|4[0-9]|5[0-5]) si "lejos de la pasada del monitor del H7 (minuto ${hm:2:2}; se lanza de :02 a :25 o de :32 a :55)" ;; *) no "demasiado cerca de la pasada del monitor del H7 (:00 y :30 UTC; ahora minuto ${hm:2:2}): esperar a :02 o a :32" ;; esac
ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" < "$H/comprobacion-produccion/estado-antes-despues.sh" > "$S/u7-estado-antes.txt" 2>/dev/null
grep -E "production.ERROR|failed_jobs|trabajos en espera|publication-check|decide ofrecería" "$S/u7-estado-antes.txt" | cut -c1-170 | sed 's/^ */   /'
grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/u7-estado-antes.txt" && si "0 errores y 0 respuestas 5xx desde el paso 1 ($DESDE UTC)" || no "hay errores o 5xx desde el paso 1"
grep -q "publication-check → salida 0" "$S/u7-estado-antes.txt" && si "las publicaciones verifican" || no "publication-check no da 0"

echo "[4] LO QUE EXIGE EL PASO 0 DEL GUION PARA EL PASO 2 (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/u7-previa.php" > "$S/u7-previa.txt" 2>&1
sed 's/^/   /' "$S/u7-previa.txt" | cut -c1-200
grep -q "marketing_ai_check en la caché de configuración: ausente" "$S/u7-previa.txt" && si "la clave nueva no existe hoy en la configuración (lo que exige el guion)" || no "la clave nueva YA existe: PARAR y preguntar"
grep -q "MARKETING_AI_CHECK_RATE_LIMIT_PER_MINUTE en el entorno: ausente" "$S/u7-previa.txt" && si "la variable de entorno no existe (si existiera: PARAR y preguntar)" || no "la variable de entorno YA existe: PARAR y preguntar"
grep -q "ai/check hoy: middleware .*throttle:internal-marketing-ai\b" "$S/u7-previa.txt" && ! grep -q "throttle:internal-marketing-ai-check" "$S/u7-previa.txt" && si "ai/check está hoy en el cubo común del asesor (throttle:internal-marketing-ai)" || no "ai/check no está en el cubo esperado"
grep -q "limitador internal-marketing-ai-check registrado hoy: SÍ · 60 por 60 s · clave internal-marketing-ai-check" "$S/u7-previa.txt" && si "el limitador nuevo YA está registrado en el código que sirve producción (paso 1), con 60 por minuto y su propia clave" || no "el limitador internal-marketing-ai-check no está registrado (o no vale 60 por minuto): sin él, la ruta nueva daría 500; el paso 2 NO va"
grep -q "compilador del asesor en producción: 9" "$S/u7-previa.txt" && si "producción sigue con el compilador 9" || no "el compilador de producción no es el 9"
grep -q "llaves de llamadas y envíos: CALLS true · SENDS false" "$S/u7-previa.txt" && si "en producción: llamadas ABIERTAS en el código y envíos CERRADOS (lo que declara --llamadas=abiertas)" || no "las llaves de producción no son CALLS true · SENDS false"
grep -q "voz: llamadas vivas 0 " "$S/u7-previa.txt" && grep -q "trabajos en la cola voice: 0\$" "$S/u7-previa.txt" && si "ninguna llamada viva (requested, ambiguous, dialing, active) ni trabajos de voz en espera" || no "hay llamadas vivas o trabajos de voz en espera, o no se pudo leer: NO desplegar"
grep -q "freno de voz: ECHADO" "$S/u7-previa.txt" && si "el freno de voz está echado: no puede empezar ninguna llamada mientras se despliega" || no "el freno de voz NO está echado: podría empezar una llamada entre la comprobación y el reinicio de los workers; decidirlo antes (LEEME, «Con la voz»)"

echo
if [ "$mal" = "0" ]; then
  ( umask 077; printf 'N1=%s N2=%s LISTA=%s HORA=%s\n' "$N1" "$N2" "$(shasum -a 256 "$S/u7-lista.txt" | cut -c1-64)" "$(date +%s)" > "$S/u7-previas.ok" )
  echo "COMPROBACIONES PREVIAS DEL PASO 2: TODAS EN VERDE · $(date -u +%H:%M:%S) UTC (faltan la aceptación de PT-17 y la autorización del propietario; u7-previas.ok vale 60 minutos)"
else
  echo "COMPROBACIONES PREVIAS DEL PASO 2: HAY FALLOS → NO DESPLEGAR"; exit 1
fi
