#!/bin/bash
# CIERRE DEL CENTRO DE OPERACIONES (03-12-2026) · lanzador del despliegue por la vía E.1 (hotfix-backend.sh cc00d2df…): de
# lo que sirve producción, 22f655d5 (P), al main con las DOS correcciones y sus enmiendas (N): el monitor del H7 da por
# esperada la deriva del General (A4-28 / L9-144; MonitorCommand) y la saliente al registro canario va sin detección de
# contestador (Enmienda 23 del H8; PlaceOutboundVoiceCall, OutboundCallRequest y ElevenLabsCallStarter). Solo código:
# merge --ff-only con umask 022 y queue:restart (el worker de la voz carga el job); sin migraciones, rutas, configuración,
# arranque ni cachés. Adaptado del lanzador de IM-OC-1 (b) (_checkpoints/im-oc-1b-20261202/kit-despliegue, sin desvíos). Lead.
# EXCLUSIÓN ESTRECHA APROBADA (P2 del propietario, ≈19:20 UTC, literal en ../literal-autorizacion.txt): en la comprobación
# previa de «0 errores desde OCC_DESDE» NO cuentan solo las líneas con la firma EXACTA del ERROR del monitor
# («production.ERROR: Scheduled command ['/usr/bin/php8.3' 'artisan' ultron-studio:monitor] failed with exit code [1].»),
# que es el fallo que corrige este despliegue; cualquier otro ERROR para. La ventana de hotfix-backend.sh sigue estricta.
# ESCRIBE EN PRODUCCIÓN solo con la autorización expresa del propietario (AUTORIZADO_OCC=si). Con
# OCC_SOLO_COMPROBAR=si hace TODAS las comprobaciones en solo lectura y se detiene antes de subir nada.
# Códigos: 0 sin desvíos y todo en verde (con OCC_SOLO_COMPROBAR=si: todo en verde) · 1 no se lanzó o hotfix-backend.sh
# abortó sin tocar nada · 3 desplegado CON DESVÍOS · 5 no terminó o estado inesperado · 6 desplegado sin desvíos y alguna
# comprobación de después en rojo · 2 uso.
# Variables: OCC_N (el main integrado, obligatoria), OCC_DESDE (hora UTC desde la que se exigen 0 errores,
# AAAA-MM-DD HH:MM:SS, obligatoria), OCC_REPO y OCC_TMP (por defecto, los del LEEME), OCC_SOLO_COMPROBAR.
set -u
export LC_ALL=C
SOLO=${OCC_SOLO_COMPROBAR:-no}
if [ "$SOLO" != "si" ]; then
  [ "${AUTORIZADO_OCC:-}" = "si" ] || { echo "falta AUTORIZADO_OCC=si (la autorización del propietario para desplegar el cierre del Centro de Operaciones): no se hace nada"; exit 2; }
fi
S=${OCC_TMP:-/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203/despliegue-tmp}
SR=$(cd "$S" 2> /dev/null && pwd -P) || { echo "OCC_TMP ($S) no existe"; exit 2; }
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "OCC_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME"; exit 2 ;; esac
L=${OCC_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/oc-cierre-0312}
DESDE=${OCC_DESDE:?pon OCC_DESDE con la hora UTC desde la que se exigen 0 errores (AAAA-MM-DD HH:MM:SS)}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "OCC_DESDE no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
PF=$(git -C "$L" rev-parse -q --verify "22f655d5bba80e422f612a7d14419a222e4fd587^{commit}") || { echo "P (22f655d5) no es un commit de $L"; exit 2; }
NF=$(git -C "$L" rev-parse -q --verify "${OCC_N:?pon OCC_N con el main integrado con el cierre del Centro de Operaciones}^{commit}") || { echo "OCC_N no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
P7=$(git -C "$L" rev-parse --short=7 "$PF"); N7=$(git -C "$L" rev-parse --short=7 "$NF")
AQUI=$(cd "$(dirname "$0")" && pwd -P)
HUELLA_HOTFIX=cc00d2df103f41d4560db692e1a55dc015fc8a752386886affdd82e99c3f3730
HF=backend/docs/ultron-studio/ops/hotfix-backend.sh
SONDAS=ee847434077efd3c359d331cecf885b418f04c6e
CP=backend/docs/ultron-studio/ops/comprobacion-produccion
IM="$(tr '\n' ' ' < "$AQUI/esperados-app.txt")"
MODIF="$(tr '\n' ' ' < "$AQUI/modificados-app.txt")"
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
# La ventana, para el ARRANQUE y para TODO su plazo: ningún minuto de [arranque, arranque + PLAZO_S] en una oleada de
# avisos, en una pasada de bienestar ni a menos de 5 minutos de :00 y :30 (la misma regla que IM-OC-1).
PLAZO_S=180
hhmm() { perl -e '@t = gmtime($ARGV[0]); printf "%02d%02d\n", $t[2], $t[1]' "$1"; }
minuto_ok() { # <HHMM UTC>
  case "$1" in 182[5-9]|183*|184*|185[0-2]|185[5-9]|190*|191*|192[0-2]|195[5-9]|200*|201*|202[0-2]|235[5-9]|000[0-5]|115[5-9]|120[0-5]|155[5-9]|160[0-5]) return 1 ;; esac
  case "${1:2:2}" in 0[2-9]|1[0-9]|2[0-5]|3[2-9]|4[0-9]|5[0-5]) return 0 ;; esac
  return 1
}
ventana() { # <plazo en s> → 0 si el arranque (ahora) y cada minuto hasta el fin del plazo están en ventana; deja HM y HMF
  local t k
  t=$(date +%s); HM=$(hhmm "$t"); HMF=$(hhmm $((t + $1)))
  for ((k = 0; k <= $1; k += 60)); do minuto_ok "$(hhmm $((t + k)))" || return 1; done
  minuto_ok "$HMF"
}

echo "[1] LOCAL · $(date -u +%H:%M:%S) UTC · P = $P7 (lo que sirve producción) · N = $N7 (main con el monitor A4-28 y la voz E23)"
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$NF" ] && si "origin/main = N (subido)" || no "origin/main no es N: el main integrado no está subido, o main avanzó (fetch y revisar)"
git -C "$L" merge-base --is-ancestor "$PF" "$NF" && si "N desciende de P (avance rápido)" || no "N no desciende de P"
git -C "$L" diff --name-only "$PF" "$NF" | sort > "$S/occ-diff.txt"
sort "$AQUI/lista.txt" | cmp -s - "$S/occ-diff.txt" && si "lista.txt = git diff P..N ($(wc -l < "$S/occ-diff.txt" | tr -d ' ') ficheros)" || no "lista.txt no es el diff P..N (ver $S/occ-diff.txt)"
grep -E '^backend/(database|routes|config|bootstrap)/|^backend/composer\.' "$S/occ-diff.txt" > /dev/null && no "el diff toca database/routes/config/bootstrap/composer: no es para E.1" || si "el diff no toca database, routes, config, bootstrap ni composer"
[ "$(git -C "$L" diff --name-only "$PF" "$NF" -- backend/app | sort | tr '\n' ' ')" = "$(echo $IM | tr ' ' '\n' | sort | tr '\n' ' ')" ] && si "de backend/app cambian exactamente los ficheros de esperados-app.txt" || no "backend/app no cambia exactamente lo de esperados-app.txt"
[ "$(git -C "$L" show "$NF:$HF" | shasum -a 256 | cut -c1-64)" = "$HUELLA_HOTFIX" ] && si "hotfix-backend.sh de N: ${HUELLA_HOTFIX:0:16}…" || no "hotfix-backend.sh de N no tiene la huella ${HUELLA_HOTFIX:0:16}…"
git -C "$L" show "$NF:$HF" > "$S/occ-hotfix-backend.sh"
( umask 077; cat > "$S/occ-lanzar.sh" <<LANZ
#!/bin/bash
# Lanzador de el cierre del Centro de Operaciones: en el servidor, como root, DENTRO de tmux. Vía E.1, previo $P7, nuevo $N7.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/occ/salida.log )
mapfile -t F < /root/occ/lista.txt
bash /root/occ/hotfix-backend.sh $P7 $N7 "\${F[@]}" >> /root/occ/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: \$?" >> /root/occ/salida.log
LANZ
)

echo "[2] EL SERVIDOR, ANTES (solo lectura; git ls-remote, sin fetch)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"origin/main remoto: \$(git -C /var/www/api ls-remote origin refs/heads/main 2>/dev/null | cut -c1-40)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"workers agent RUNNING: \$(supervisorctl status | grep '^ironbody-agent:' | grep -c RUNNING)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/occ-servidor-antes.txt" 2>/dev/null
sed 's/^/   /' "$S/occ-servidor-antes.txt" | cut -c1-200
grep -q "^sirve: $PF\$" "$S/occ-servidor-antes.txt" && si "producción sirve P ($P7)" || no "producción no sirve P: si otra sesión desplegó, el cierre del Centro de Operaciones NO va"
grep -q "^origin/main remoto: $NF\$" "$S/occ-servidor-antes.txt" && si "el servidor ve origin/main = N" || no "el servidor no ve origin/main = N"
grep -q "^cambios con seguimiento: 0" "$S/occ-servidor-antes.txt" && si "árbol del servidor limpio" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/occ-servidor-antes.txt" && si "ninguna sesión de tmux" || no "hay sesiones de tmux"
grep -q "^workers RUNNING: 14 de 14" "$S/occ-servidor-antes.txt" && si "14 de 14 workers" || no "los workers no están 14 de 14"
grep -q "^workers agent RUNNING: 4$" "$S/occ-servidor-antes.txt" && si "los 4 workers del carril agent (los turnos de ULTRON) en marcha" || no "los workers del carril agent no están 4 de 4"
for f in $MODIF; do b=$(git -C "$L" rev-parse "$PF:$f"); grep -q "^en disco: $b $f\$" "$S/occ-servidor-antes.txt" && si "$(basename "$f") en disco = el de P (${b:0:12})" || no "$(basename "$f") en disco no es el de P"; done
RC0=$(sed -n 's/^caché de rutas: //p' "$S/occ-servidor-antes.txt")
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa-entorno.php" > "$S/occ-entorno.txt" 2>&1
grep -q 'llamadas vivas 0 ' "$S/occ-entorno.txt" && grep -q 'trabajos en la cola voice: 0$' "$S/occ-entorno.txt" && grep -q 'freno de voz: ECHADO' "$S/occ-entorno.txt" \
  && si "voz: 0 llamadas vivas, cola voice vacía y freno ECHADO (queue:restart reinicia también el worker de la voz)" || no "voz: hay llamadas vivas o trabajos, o el freno no está echado: no se lanza"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=true --frenos=0" < "$AQUI/oc-posterior.php" > "$S/occ-posterior-antes.txt" 2>&1 \
  && si "oc-posterior.php en verde: el Centro de Operaciones sigue como está (General aprobado y en pausa; una plaza, la #991; automática apagada; 0 frenos)" || no "oc-posterior.php no está en verde (ver $S/occ-posterior-antes.txt)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/latido.php" > "$S/occ-latido-antes.txt" 2>&1
grep -q 'SendUltronEventToN8n fallidos en la última hora: 0$' "$S/occ-latido-antes.txt" && [ "$(grep -c 'de ellos, turnos de ULTRON: 0)' "$S/occ-latido-antes.txt")" = 2 ] \
  && si "ningún turno de ULTRON esperando (carriles agent y commercial) y 0 fallidos en la última hora" || no "hay turnos de ULTRON en cola o fallidos (ver $S/occ-latido-antes.txt): esperar a que se vacíe"
git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/occ-estado-antes.txt" 2>/dev/null
grep -q "production.ERROR desde $DESDE UTC: [0-9]* · 5xx: 0" "$S/occ-estado-antes.txt" && si "0 respuestas 5xx desde $DESDE UTC" || no "hay respuestas 5xx desde $DESDE UTC (ver $S/occ-estado-antes.txt)"
ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" < "$AQUI/errores-desde.sh" > "$S/occ-errores-antes.txt" 2>&1
sed 's/^/   /' "$S/occ-errores-antes.txt" | cut -c1-200
grep -q " · otros 0$" "$S/occ-errores-antes.txt" && si "0 ERROR desde $DESDE UTC fuera de la firma exacta del monitor (exclusión estrecha aprobada; los del monitor se cuentan aparte)" || no "hay ERROR desde $DESDE UTC que NO son la firma exacta del monitor (arriba): no se lanza"
ventana "$PLAZO_S" && si "en ventana: arranque $HM UTC y fin del plazo de $((PLAZO_S / 60)) min $HMF UTC" \
  || no "fuera de ventana: arranque $HM UTC y fin del plazo $HMF UTC (oleada, pasada de bienestar o el monitor de :00/:30); el arranque cabe de :02 a :22 o de :32 a :52"
if [ "$SOLO" = "si" ]; then
  [ "$mal" = 0 ] && { echo "SOLO COMPROBAR: TODO EN VERDE (no se ha subido ni lanzado nada)"; exit 0; }
  echo "SOLO COMPROBAR: HAY FALLOS (arriba; no se ha subido ni lanzado nada)"; exit 1
fi
[ "$mal" = 0 ] || { echo "HAY FALLOS: NO SE LANZA el cierre del Centro de Operaciones (no se ha subido nada)"; exit 1; }

echo "[3] SUBIDA Y LANZAMIENTO · $(date -u +%H:%M:%S) UTC"
D=/root/occ
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lista.txt" < "$AQUI/lista.txt"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/hotfix-backend.sh" < "$S/occ-hotfix-backend.sh"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/occ-lanzar.sh"
for par in "$AQUI/lista.txt:lista.txt" "$S/occ-hotfix-backend.sh:hotfix-backend.sh" "$S/occ-lanzar.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE: NO DESPLIEGO"; exit 1; }
done
ventana "$PLAZO_S" || { echo "FUERA DE VENTANA justo antes de lanzar: arranque $HM UTC y fin del plazo $HMF UTC: NO SE LANZA (lo subido a $D no toca producción)"; exit 1; }
echo "   ✓ en ventana: arranque $HM UTC y fin del plazo $HMF UTC"
echo "   · desde ahora y hasta que termine: NO escribir a la #991 ni soltar el freno de voz"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s occ 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
for i in $(seq 1 $((PLAZO_S / 6))); do
  perl -e 'select(undef,undef,undef,6)'
  fin=$(ssh "${O[@]}" ironbody-vps "grep -c 'CÓDIGO DE SALIDA DE hotfix-backend.sh' $D/salida.log 2>/dev/null")
  [ "${fin:-0}" != "0" ] && break
done
ssh "${O[@]}" ironbody-vps "cat $D/salida.log" > "$S/occ-despliegue.txt" 2>/dev/null
cut -c1-220 "$S/occ-despliegue.txt"
grep -q 'CÓDIGO DE SALIDA DE hotfix-backend.sh' "$S/occ-despliegue.txt" || { echo "hotfix-backend.sh NO HA TERMINADO en $((PLAZO_S / 60)) minutos: tmux attach -t occ en el servidor"; exit 5; }
grep -q 'ABORTA (no se ha tocado nada)' "$S/occ-despliegue.txt" && { echo "hotfix-backend.sh ABORTÓ SIN TOCAR NADA: producción sigue en P"; exit 1; }

echo "[4] DESPUÉS (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; echo \"workers agent RUNNING: \$(supervisorctl status | grep '^ironbody-agent:' | grep -c RUNNING)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/occ-servidor-despues.txt" 2>/dev/null
sed 's/^/   /' "$S/occ-servidor-despues.txt" | cut -c1-200
grep -q "^sirve: $NF\$" "$S/occ-servidor-despues.txt" && si "producción sirve N" || no "producción NO sirve N"
grep -q "^caché de rutas: $RC0\$" "$S/occ-servidor-despues.txt" && si "la caché de rutas no cambió (E.1 no la toca; P y N tienen las mismas rutas)" || no "la caché de rutas cambió"
grep -q "^workers agent RUNNING: 4$" "$S/occ-servidor-despues.txt" && si "los 4 workers del carril agent en marcha" || no "los workers del carril agent no están 4 de 4 (mirar de nuevo en un minuto)"
for f in $IM; do b=$(git -C "$L" rev-parse "$NF:$f"); grep -q "^en disco: $b $f\$" "$S/occ-servidor-despues.txt" && si "$(basename "$f") en disco = el de N (${b:0:12})" || no "$(basename "$f") en disco no es el de N"; done
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=true --frenos=0" < "$AQUI/oc-posterior.php" > "$S/occ-posterior-despues.txt" 2>&1; s=$?
grep -E '✗|RESULTADO' "$S/occ-posterior-despues.txt" | cut -c1-220
[ "$s" = 0 ] && si "oc-posterior.php en verde con N (el Centro de Operaciones no cambia)" || no "oc-posterior.php no está en verde con N"
h0=$(grep 'huella de umbrales y declaraciones del General' "$S/occ-posterior-antes.txt"); h1=$(grep 'huella de umbrales y declaraciones del General' "$S/occ-posterior-despues.txt")
[ -n "$h0" ] && [ "$h0" = "$h1" ] && si "umbrales y declaraciones del General sin cambios (${h1##*: })" || no "la huella de umbrales y declaraciones del General cambió o falta"
g0=$(grep 'línea del General' "$S/occ-posterior-antes.txt"); g1=$(grep 'línea del General' "$S/occ-posterior-despues.txt")
[ -n "$g0" ] && [ "$g0" = "$g1" ] && si "la línea del General no cambió (${g1#*: })" || no "la línea del General cambió o falta"
if grep -q 'CORRECCIÓN DESPLEGADA SIN DESVÍOS' "$S/occ-despliegue.txt"; then
  [ "$mal" = 0 ] && { echo "el cierre del Centro de Operaciones DESPLEGADO SIN DESVÍOS · vigilancia a los 5 y 15 minutos y la sonda del canario"; exit 0; }
  echo "hotfix-backend.sh dio SIN DESVÍOS pero alguna comprobación de después está en rojo (arriba): código 6; decide el lead (vuelta atrás en el LEEME)"; exit 6
fi
grep -q 'CON DESVÍOS' "$S/occ-despliegue.txt" && { echo "el cierre del Centro de Operaciones DESPLEGADO CON DESVÍOS (arriba: workers, 401 o errores): decide el lead; la vuelta atrás, en el LEEME"; exit 3; }
echo "SALIDA INESPERADA de hotfix-backend.sh: PARAR y leer $S/occ-despliegue.txt"; exit 5
