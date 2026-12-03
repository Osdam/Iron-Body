#!/bin/bash
# IM-OC-1 (b) · inscripción (02-12-2026) · lanzador del despliegue por la vía E.1 (hotfix-backend.sh cc00d2df…): de lo que
# sirve producción, fb653e44 (P), al main con la corrección y su enmienda A4-27 (N). Cambian 2 ficheros de producto del
# motor (ReferenceResolver y UltronCommitService): el respaldo de general_info reconoce más formas de pedir la
# inscripción y la rama de la política da el proceso escrito en vez de la ficha. Solo código: merge --ff-only con umask 022
# y queue:restart; sin migraciones, rutas, configuración, arranque ni cachés. Adaptado del lanzador de G-1
# (general-20261202/kit-g1/g1-desplegar.sh, desplegado sin desvíos). Lead.
# ESCRIBE EN PRODUCCIÓN solo con la autorización expresa del propietario (AUTORIZADO_IMOC1B=si). Con
# IMOC1B_SOLO_COMPROBAR=si hace TODAS las comprobaciones en solo lectura y se detiene antes de subir nada.
# Códigos: 0 sin desvíos y todo en verde (con IMOC1B_SOLO_COMPROBAR=si: todo en verde) · 1 no se lanzó o hotfix-backend.sh
# abortó sin tocar nada · 3 desplegado CON DESVÍOS · 5 no terminó o estado inesperado · 6 desplegado sin desvíos y alguna
# comprobación de después en rojo · 2 uso.
# Variables: IMOC1B_N (el main integrado, obligatoria), IMOC1B_DESDE (hora UTC desde la que se exigen 0 errores,
# AAAA-MM-DD HH:MM:SS, obligatoria), IMOC1B_REPO y IMOC1B_TMP (por defecto, los del LEEME), IMOC1B_SOLO_COMPROBAR.
set -u
export LC_ALL=C
SOLO=${IMOC1B_SOLO_COMPROBAR:-no}
if [ "$SOLO" != "si" ]; then
  [ "${AUTORIZADO_IMOC1B:-}" = "si" ] || { echo "falta AUTORIZADO_IMOC1B=si (la autorización del propietario para desplegar IM-OC-1 (b)): no se hace nada"; exit 2; }
fi
S=${IMOC1B_TMP:-/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/im-oc-1b-20261202/despliegue-tmp}
SR=$(cd "$S" 2> /dev/null && pwd -P) || { echo "IMOC1B_TMP ($S) no existe"; exit 2; }
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "IMOC1B_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME"; exit 2 ;; esac
L=${IMOC1B_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/im-oc-1b}
DESDE=${IMOC1B_DESDE:?pon IMOC1B_DESDE con la hora UTC desde la que se exigen 0 errores (AAAA-MM-DD HH:MM:SS)}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "IMOC1B_DESDE no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
PF=$(git -C "$L" rev-parse -q --verify "fb653e440724bd69eb2d58e9bcc692d34d58460e^{commit}") || { echo "P (fb653e44) no es un commit de $L"; exit 2; }
NF=$(git -C "$L" rev-parse -q --verify "${IMOC1B_N:?pon IMOC1B_N con el main integrado con IM-OC-1 (b)}^{commit}") || { echo "IMOC1B_N no es un commit de $L"; exit 2; }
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

echo "[1] LOCAL · $(date -u +%H:%M:%S) UTC · P = $P7 (lo que sirve producción) · N = $N7 (main con IM-OC-1 (b) y la enmienda A4-27)"
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$NF" ] && si "origin/main = N (subido)" || no "origin/main no es N: el main integrado no está subido, o main avanzó (fetch y revisar)"
git -C "$L" merge-base --is-ancestor "$PF" "$NF" && si "N desciende de P (avance rápido)" || no "N no desciende de P"
git -C "$L" diff --name-only "$PF" "$NF" | sort > "$S/imoc1b-diff.txt"
sort "$AQUI/lista.txt" | cmp -s - "$S/imoc1b-diff.txt" && si "lista.txt = git diff P..N ($(wc -l < "$S/imoc1b-diff.txt" | tr -d ' ') ficheros)" || no "lista.txt no es el diff P..N (ver $S/imoc1b-diff.txt)"
grep -E '^backend/(database|routes|config|bootstrap)/|^backend/composer\.' "$S/imoc1b-diff.txt" > /dev/null && no "el diff toca database/routes/config/bootstrap/composer: no es para E.1" || si "el diff no toca database, routes, config, bootstrap ni composer"
[ "$(git -C "$L" diff --name-only "$PF" "$NF" -- backend/app | sort | tr '\n' ' ')" = "$(echo $IM | tr ' ' '\n' | sort | tr '\n' ' ')" ] && si "de backend/app cambian exactamente los ficheros de esperados-app.txt" || no "backend/app no cambia exactamente lo de esperados-app.txt"
[ "$(git -C "$L" show "$NF:$HF" | shasum -a 256 | cut -c1-64)" = "$HUELLA_HOTFIX" ] && si "hotfix-backend.sh de N: ${HUELLA_HOTFIX:0:16}…" || no "hotfix-backend.sh de N no tiene la huella ${HUELLA_HOTFIX:0:16}…"
git -C "$L" show "$NF:$HF" > "$S/imoc1b-hotfix-backend.sh"
( umask 077; cat > "$S/imoc1b-lanzar.sh" <<LANZ
#!/bin/bash
# Lanzador de IM-OC-1 (b): en el servidor, como root, DENTRO de tmux. Vía E.1, previo $P7, nuevo $N7.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/imoc1b/salida.log )
mapfile -t F < /root/imoc1b/lista.txt
bash /root/imoc1b/hotfix-backend.sh $P7 $N7 "\${F[@]}" >> /root/imoc1b/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: \$?" >> /root/imoc1b/salida.log
LANZ
)

echo "[2] EL SERVIDOR, ANTES (solo lectura; git ls-remote, sin fetch)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"origin/main remoto: \$(git -C /var/www/api ls-remote origin refs/heads/main 2>/dev/null | cut -c1-40)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"workers agent RUNNING: \$(supervisorctl status | grep '^ironbody-agent:' | grep -c RUNNING)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/imoc1b-servidor-antes.txt" 2>/dev/null
sed 's/^/   /' "$S/imoc1b-servidor-antes.txt" | cut -c1-200
grep -q "^sirve: $PF\$" "$S/imoc1b-servidor-antes.txt" && si "producción sirve P ($P7)" || no "producción no sirve P: si otra sesión desplegó, IM-OC-1 (b) NO va"
grep -q "^origin/main remoto: $NF\$" "$S/imoc1b-servidor-antes.txt" && si "el servidor ve origin/main = N" || no "el servidor no ve origin/main = N"
grep -q "^cambios con seguimiento: 0" "$S/imoc1b-servidor-antes.txt" && si "árbol del servidor limpio" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/imoc1b-servidor-antes.txt" && si "ninguna sesión de tmux" || no "hay sesiones de tmux"
grep -q "^workers RUNNING: 14 de 14" "$S/imoc1b-servidor-antes.txt" && si "14 de 14 workers" || no "los workers no están 14 de 14"
grep -q "^workers agent RUNNING: 4$" "$S/imoc1b-servidor-antes.txt" && si "los 4 workers del carril agent (los turnos de ULTRON) en marcha" || no "los workers del carril agent no están 4 de 4"
for f in $MODIF; do b=$(git -C "$L" rev-parse "$PF:$f"); grep -q "^en disco: $b $f\$" "$S/imoc1b-servidor-antes.txt" && si "$(basename "$f") en disco = el de P (${b:0:12})" || no "$(basename "$f") en disco no es el de P"; done
RC0=$(sed -n 's/^caché de rutas: //p' "$S/imoc1b-servidor-antes.txt")
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa-entorno.php" > "$S/imoc1b-entorno.txt" 2>&1
grep -q 'llamadas vivas 0 ' "$S/imoc1b-entorno.txt" && grep -q 'trabajos en la cola voice: 0$' "$S/imoc1b-entorno.txt" && grep -q 'freno de voz: ECHADO' "$S/imoc1b-entorno.txt" \
  && si "voz: 0 llamadas vivas, cola voice vacía y freno ECHADO (queue:restart reinicia también el worker de la voz)" || no "voz: hay llamadas vivas o trabajos, o el freno no está echado: no se lanza"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" > "$S/imoc1b-posterior-antes.txt" 2>&1 \
  && si "oc-posterior.php en verde: el Centro de Operaciones sigue como se aceptó (una plaza, la #991; General y automática apagados; 0 frenos)" || no "oc-posterior.php no está en verde (ver $S/imoc1b-posterior-antes.txt)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/latido.php" > "$S/imoc1b-latido-antes.txt" 2>&1
grep -q 'SendUltronEventToN8n fallidos en la última hora: 0$' "$S/imoc1b-latido-antes.txt" && [ "$(grep -c 'de ellos, turnos de ULTRON: 0)' "$S/imoc1b-latido-antes.txt")" = 2 ] \
  && si "ningún turno de ULTRON esperando (carriles agent y commercial) y 0 fallidos en la última hora" || no "hay turnos de ULTRON en cola o fallidos (ver $S/imoc1b-latido-antes.txt): esperar a que se vacíe"
git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/imoc1b-estado-antes.txt" 2>/dev/null
grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/imoc1b-estado-antes.txt" && si "0 errores y 0 respuestas 5xx desde $DESDE UTC" || no "hay errores o 5xx desde $DESDE UTC: hotfix-backend.sh compara el recuento total; aclararlos antes"
ventana "$PLAZO_S" && si "en ventana: arranque $HM UTC y fin del plazo de $((PLAZO_S / 60)) min $HMF UTC" \
  || no "fuera de ventana: arranque $HM UTC y fin del plazo $HMF UTC (oleada, pasada de bienestar o el monitor de :00/:30); el arranque cabe de :02 a :22 o de :32 a :52"
if [ "$SOLO" = "si" ]; then
  [ "$mal" = 0 ] && { echo "SOLO COMPROBAR: TODO EN VERDE (no se ha subido ni lanzado nada)"; exit 0; }
  echo "SOLO COMPROBAR: HAY FALLOS (arriba; no se ha subido ni lanzado nada)"; exit 1
fi
[ "$mal" = 0 ] || { echo "HAY FALLOS: NO SE LANZA IM-OC-1 (b) (no se ha subido nada)"; exit 1; }

echo "[3] SUBIDA Y LANZAMIENTO · $(date -u +%H:%M:%S) UTC"
D=/root/imoc1b
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lista.txt" < "$AQUI/lista.txt"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/hotfix-backend.sh" < "$S/imoc1b-hotfix-backend.sh"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/imoc1b-lanzar.sh"
for par in "$AQUI/lista.txt:lista.txt" "$S/imoc1b-hotfix-backend.sh:hotfix-backend.sh" "$S/imoc1b-lanzar.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE: NO DESPLIEGO"; exit 1; }
done
ventana "$PLAZO_S" || { echo "FUERA DE VENTANA justo antes de lanzar: arranque $HM UTC y fin del plazo $HMF UTC: NO SE LANZA (lo subido a $D no toca producción)"; exit 1; }
echo "   ✓ en ventana: arranque $HM UTC y fin del plazo $HMF UTC"
echo "   · desde ahora y hasta que termine: NO escribir a la #991 ni soltar el freno de voz"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s imoc1b 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
for i in $(seq 1 $((PLAZO_S / 6))); do
  perl -e 'select(undef,undef,undef,6)'
  fin=$(ssh "${O[@]}" ironbody-vps "grep -c 'CÓDIGO DE SALIDA DE hotfix-backend.sh' $D/salida.log 2>/dev/null")
  [ "${fin:-0}" != "0" ] && break
done
ssh "${O[@]}" ironbody-vps "cat $D/salida.log" > "$S/imoc1b-despliegue.txt" 2>/dev/null
cut -c1-220 "$S/imoc1b-despliegue.txt"
grep -q 'CÓDIGO DE SALIDA DE hotfix-backend.sh' "$S/imoc1b-despliegue.txt" || { echo "hotfix-backend.sh NO HA TERMINADO en $((PLAZO_S / 60)) minutos: tmux attach -t imoc1b en el servidor"; exit 5; }
grep -q 'ABORTA (no se ha tocado nada)' "$S/imoc1b-despliegue.txt" && { echo "hotfix-backend.sh ABORTÓ SIN TOCAR NADA: producción sigue en P"; exit 1; }

echo "[4] DESPUÉS (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; echo \"workers agent RUNNING: \$(supervisorctl status | grep '^ironbody-agent:' | grep -c RUNNING)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/imoc1b-servidor-despues.txt" 2>/dev/null
sed 's/^/   /' "$S/imoc1b-servidor-despues.txt" | cut -c1-200
grep -q "^sirve: $NF\$" "$S/imoc1b-servidor-despues.txt" && si "producción sirve N" || no "producción NO sirve N"
grep -q "^caché de rutas: $RC0\$" "$S/imoc1b-servidor-despues.txt" && si "la caché de rutas no cambió (E.1 no la toca; P y N tienen las mismas rutas)" || no "la caché de rutas cambió"
grep -q "^workers agent RUNNING: 4$" "$S/imoc1b-servidor-despues.txt" && si "los 4 workers del carril agent en marcha" || no "los workers del carril agent no están 4 de 4 (mirar de nuevo en un minuto)"
for f in $IM; do b=$(git -C "$L" rev-parse "$NF:$f"); grep -q "^en disco: $b $f\$" "$S/imoc1b-servidor-despues.txt" && si "$(basename "$f") en disco = el de N (${b:0:12})" || no "$(basename "$f") en disco no es el de N"; done
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" > "$S/imoc1b-posterior-despues.txt" 2>&1; s=$?
grep -E '✗|RESULTADO' "$S/imoc1b-posterior-despues.txt" | cut -c1-220
[ "$s" = 0 ] && si "oc-posterior.php en verde con N (el Centro de Operaciones no cambia)" || no "oc-posterior.php no está en verde con N"
h0=$(grep 'huella de umbrales y declaraciones del General' "$S/imoc1b-posterior-antes.txt"); h1=$(grep 'huella de umbrales y declaraciones del General' "$S/imoc1b-posterior-despues.txt")
[ -n "$h0" ] && [ "$h0" = "$h1" ] && si "umbrales y declaraciones del General sin cambios (${h1##*: })" || no "la huella de umbrales y declaraciones del General cambió o falta"
if grep -q 'CORRECCIÓN DESPLEGADA SIN DESVÍOS' "$S/imoc1b-despliegue.txt"; then
  [ "$mal" = 0 ] && { echo "IM-OC-1 (b) DESPLEGADO SIN DESVÍOS · vigilancia a los 5 y 15 minutos y la sonda del canario"; exit 0; }
  echo "hotfix-backend.sh dio SIN DESVÍOS pero alguna comprobación de después está en rojo (arriba): código 6; decide el lead (vuelta atrás en el LEEME)"; exit 6
fi
grep -q 'CON DESVÍOS' "$S/imoc1b-despliegue.txt" && { echo "IM-OC-1 (b) DESPLEGADO CON DESVÍOS (arriba: workers, 401 o errores): decide el lead; la vuelta atrás, en el LEEME"; exit 3; }
echo "SALIDA INESPERADA de hotfix-backend.sh: PARAR y leer $S/imoc1b-despliegue.txt"; exit 5
