#!/bin/bash
# IM-OC-1 · lanzador del despliegue por la vía E.1 (hotfix-backend.sh cc00d2df…): de lo que sirve producción, 290d5007
# (P), al main integrado con IM-OC-1 y su enmienda A4-22 (N). Solo código: merge --ff-only con umask 022 y queue:restart;
# sin migraciones, rutas, configuración ni arranque, y sin tocar cachés. Adaptado del lanzador del PASO 2 del Centro de
# Operaciones (operaciones-studio-20261201/kit-despliegue/oc-desplegar-paso2.sh, usado el 01-12-2026 sin desvíos). Lead.
# ESCRIBE EN PRODUCCIÓN solo con la autorización expresa del propietario para DESPLEGAR IM-OC-1 (AUTORIZADO_IMOC1=si) y
# su aceptación escrita del riesgo residual (IMOC1_RIESGO_ACEPTADO=si). Con IMOC1_SOLO_COMPROBAR=si hace TODAS las
# comprobaciones en solo lectura y se detiene antes de subir nada (no exige las dos variables).
# hotfix-backend.sh no tiene --solo-comprobar: sus comprobaciones abortan SIN TOCAR NADA (producción en P y limpia,
# origin/main = N, avance rápido, la lista exacta, nada de database/routes/config/bootstrap/composer, las constantes de
# llamadas y envíos). Este lanzador las repite ANTES, en solo lectura (git ls-remote, sin fetch en el servidor), más la voz,
# el estado del Centro de Operaciones (oc-posterior.php en verde) y 0 errores desde IMOC1_DESDE; y solo entonces, si el
# arranque y sus 3 minutos caen en ventana (se mira otra vez justo antes de tmux), lo lanza en tmux (sesión imoc1).
# Códigos: 0 sin desvíos y oc-posterior en verde (con IMOC1_SOLO_COMPROBAR=si: todo en verde) · 1 no se lanzó o
# hotfix-backend.sh abortó sin tocar nada · 3 desplegado CON DESVÍOS · 5 no terminó o estado inesperado · 6 desplegado
# sin desvíos y alguna comprobación de después en rojo · 2 uso.
# Variables: IMOC1_N (el main integrado, obligatoria), IMOC1_DESDE (hora UTC desde la que se exigen 0 errores,
# AAAA-MM-DD HH:MM:SS, obligatoria), IMOC1_REPO y IMOC1_TMP (por defecto, los del LEEME), IMOC1_SOLO_COMPROBAR.
set -u
export LC_ALL=C
SOLO=${IMOC1_SOLO_COMPROBAR:-no}
if [ "$SOLO" != "si" ]; then
  [ "${AUTORIZADO_IMOC1:-}" = "si" ] || { echo "falta AUTORIZADO_IMOC1=si (la autorización del propietario para desplegar IM-OC-1): no se hace nada"; exit 2; }
  [ "${IMOC1_RIESGO_ACEPTADO:-}" = "si" ] || { echo "falta IMOC1_RIESGO_ACEPTADO=si (la aceptación escrita del riesgo residual): no se hace nada"; exit 2; }
fi
S=${IMOC1_TMP:-/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/im-oc-1-20261201/despliegue-tmp}
SR=$(cd "$S" 2> /dev/null && pwd -P) || { echo "IMOC1_TMP ($S) no existe"; exit 2; }
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "IMOC1_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME"; exit 2 ;; esac
L=${IMOC1_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/ultron-ops-main}
DESDE=${IMOC1_DESDE:?pon IMOC1_DESDE con la hora UTC desde la que se exigen 0 errores (AAAA-MM-DD HH:MM:SS)}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "IMOC1_DESDE no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
PF=$(git -C "$L" rev-parse -q --verify "290d5007b9b9b398f407f3abe4529b8567e31b1e^{commit}") || { echo "P (290d5007) no es un commit de $L"; exit 2; }
NF=$(git -C "$L" rev-parse -q --verify "${IMOC1_N:?pon IMOC1_N con el main integrado con IM-OC-1 (A4-22)}^{commit}") || { echo "IMOC1_N no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
P7=$(git -C "$L" rev-parse --short=7 "$PF"); N7=$(git -C "$L" rev-parse --short=7 "$NF")
AQUI=$(cd "$(dirname "$0")" && pwd -P)
HUELLA_HOTFIX=cc00d2df103f41d4560db692e1a55dc015fc8a752386886affdd82e99c3f3730
HF=backend/docs/ultron-studio/ops/hotfix-backend.sh
SONDAS=ee847434077efd3c359d331cecf885b418f04c6e
CP=backend/docs/ultron-studio/ops/comprobacion-produccion
IM="backend/app/Services/Marketing/Ultron/CriticContract.php backend/app/Services/Marketing/Ultron/UltronCommitService.php"
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
# La ventana, para el ARRANQUE y para TODO su plazo: ningún minuto de [arranque, arranque + PLAZO_S] en una oleada de
# avisos, en una pasada de bienestar ni a menos de 5 minutos de :00 y :30. Con 3 minutos, el arranque cabe de :02 a :22 o
# de :32 a :52, fuera de las franjas.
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

echo "[1] LOCAL · $(date -u +%H:%M:%S) UTC · P = $P7 (lo que sirve producción) · N = $N7 (main con IM-OC-1)"
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$NF" ] && si "origin/main = N (subido)" || no "origin/main no es N: el main integrado no está subido, o main avanzó (fetch y revisar)"
git -C "$L" merge-base --is-ancestor "$PF" "$NF" && si "N desciende de P (avance rápido)" || no "N no desciende de P"
git -C "$L" diff --name-only "$PF" "$NF" | sort > "$S/imoc1-diff.txt"
sort "$AQUI/lista.txt" | cmp -s - "$S/imoc1-diff.txt" && si "lista.txt = git diff P..N ($(wc -l < "$S/imoc1-diff.txt" | tr -d ' ') ficheros)" || no "lista.txt no es el diff P..N (ver $S/imoc1-diff.txt)"
grep -E '^backend/(database|routes|config|bootstrap)/|^backend/composer\.' "$S/imoc1-diff.txt" > /dev/null && no "el diff toca database/routes/config/bootstrap/composer: no es para E.1" || si "el diff no toca database, routes, config, bootstrap ni composer"
[ "$(git -C "$L" diff --name-only "$PF" "$NF" -- backend/app | sort | tr '\n' ' ')" = "$(echo $IM | tr ' ' '\n' | sort | tr '\n' ' ')" ] && si "de backend/app solo cambian los 2 ficheros de IM-OC-1" || no "backend/app cambia algo distinto de los 2 ficheros de IM-OC-1"
[ "$(git -C "$L" show "$NF:$HF" | shasum -a 256 | cut -c1-64)" = "$HUELLA_HOTFIX" ] && si "hotfix-backend.sh de N: ${HUELLA_HOTFIX:0:16}…" || no "hotfix-backend.sh de N no tiene la huella ${HUELLA_HOTFIX:0:16}…"
git -C "$L" show "$NF:$HF" > "$S/imoc1-hotfix-backend.sh"
( umask 077; cat > "$S/imoc1-lanzar.sh" <<LANZ
#!/bin/bash
# Lanzador de IM-OC-1: en el servidor, como root, DENTRO de tmux. Vía E.1, previo $P7, nuevo $N7.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/imoc1/salida.log )
mapfile -t F < /root/imoc1/lista.txt
bash /root/imoc1/hotfix-backend.sh $P7 $N7 "\${F[@]}" >> /root/imoc1/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: \$?" >> /root/imoc1/salida.log
LANZ
)

echo "[2] EL SERVIDOR, ANTES (solo lectura; git ls-remote, sin fetch)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"origin/main remoto: \$(git -C /var/www/api ls-remote origin refs/heads/main 2>/dev/null | cut -c1-40)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/imoc1-servidor-antes.txt" 2>/dev/null
sed 's/^/   /' "$S/imoc1-servidor-antes.txt" | cut -c1-200
grep -q "^sirve: $PF\$" "$S/imoc1-servidor-antes.txt" && si "producción sirve P ($P7)" || no "producción no sirve P: si otra sesión desplegó, IM-OC-1 NO va"
grep -q "^origin/main remoto: $NF\$" "$S/imoc1-servidor-antes.txt" && si "el servidor ve origin/main = N" || no "el servidor no ve origin/main = N"
grep -q "^cambios con seguimiento: 0" "$S/imoc1-servidor-antes.txt" && si "árbol del servidor limpio" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/imoc1-servidor-antes.txt" && si "ninguna sesión de tmux" || no "hay sesiones de tmux"
grep -q "^workers RUNNING: 14 de 14" "$S/imoc1-servidor-antes.txt" && si "14 de 14 workers" || no "los workers no están 14 de 14"
for f in $IM; do b=$(git -C "$L" rev-parse "$PF:$f"); grep -q "^en disco: $b $f\$" "$S/imoc1-servidor-antes.txt" && si "$(basename "$f") en disco = el de P (${b:0:12})" || no "$(basename "$f") en disco no es el de P"; done
RC0=$(sed -n 's/^caché de rutas: //p' "$S/imoc1-servidor-antes.txt")
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa-entorno.php" > "$S/imoc1-entorno.txt" 2>&1
grep -q 'llamadas vivas 0 ' "$S/imoc1-entorno.txt" && grep -q 'trabajos en la cola voice: 0$' "$S/imoc1-entorno.txt" && grep -q 'freno de voz: ECHADO' "$S/imoc1-entorno.txt" \
  && si "voz: 0 llamadas vivas, cola voice vacía y freno ECHADO (queue:restart reinicia también el worker de la voz)" || no "voz: hay llamadas vivas o trabajos, o el freno no está echado: no se lanza"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" > "$S/imoc1-posterior-antes.txt" 2>&1 \
  && si "oc-posterior.php en verde: el Centro de Operaciones sigue como se aceptó (una plaza, la #991; General y automática apagados; 0 frenos)" || no "oc-posterior.php no está en verde (ver $S/imoc1-posterior-antes.txt)"
git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/imoc1-estado-antes.txt" 2>/dev/null
grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/imoc1-estado-antes.txt" && si "0 errores y 0 respuestas 5xx desde $DESDE UTC" || no "hay errores o 5xx desde $DESDE UTC: hotfix-backend.sh compara el recuento total; aclararlos antes"
ventana "$PLAZO_S" && si "en ventana: arranque $HM UTC y fin del plazo de $((PLAZO_S / 60)) min $HMF UTC" \
  || no "fuera de ventana: arranque $HM UTC y fin del plazo $HMF UTC (oleada, pasada de bienestar o el monitor de :00/:30); el arranque cabe de :02 a :22 o de :32 a :52"
if [ "$SOLO" = "si" ]; then
  [ "$mal" = 0 ] && { echo "SOLO COMPROBAR: TODO EN VERDE (no se ha subido ni lanzado nada)"; exit 0; }
  echo "SOLO COMPROBAR: HAY FALLOS (arriba; no se ha subido ni lanzado nada)"; exit 1
fi
[ "$mal" = 0 ] || { echo "HAY FALLOS: NO SE LANZA IM-OC-1 (no se ha subido nada)"; exit 1; }

echo "[3] SUBIDA Y LANZAMIENTO · $(date -u +%H:%M:%S) UTC"
D=/root/imoc1
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lista.txt" < "$AQUI/lista.txt"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/hotfix-backend.sh" < "$S/imoc1-hotfix-backend.sh"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/imoc1-lanzar.sh"
for par in "$AQUI/lista.txt:lista.txt" "$S/imoc1-hotfix-backend.sh:hotfix-backend.sh" "$S/imoc1-lanzar.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE: NO DESPLIEGO"; exit 1; }
done
ventana "$PLAZO_S" || { echo "FUERA DE VENTANA justo antes de lanzar: arranque $HM UTC y fin del plazo $HMF UTC: NO SE LANZA (lo subido a $D no toca producción)"; exit 1; }
echo "   ✓ en ventana: arranque $HM UTC y fin del plazo $HMF UTC"
echo "   · desde ahora y hasta que termine: NO escribir a la #991 ni soltar el freno de voz"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s imoc1 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
for i in $(seq 1 $((PLAZO_S / 6))); do
  perl -e 'select(undef,undef,undef,6)'
  fin=$(ssh "${O[@]}" ironbody-vps "grep -c 'CÓDIGO DE SALIDA DE hotfix-backend.sh' $D/salida.log 2>/dev/null")
  [ "${fin:-0}" != "0" ] && break
done
ssh "${O[@]}" ironbody-vps "cat $D/salida.log" > "$S/imoc1-despliegue.txt" 2>/dev/null
cut -c1-220 "$S/imoc1-despliegue.txt"
grep -q 'CÓDIGO DE SALIDA DE hotfix-backend.sh' "$S/imoc1-despliegue.txt" || { echo "hotfix-backend.sh NO HA TERMINADO en $((PLAZO_S / 60)) minutos: tmux attach -t imoc1 en el servidor"; exit 5; }
grep -q 'ABORTA (no se ha tocado nada)' "$S/imoc1-despliegue.txt" && { echo "hotfix-backend.sh ABORTÓ SIN TOCAR NADA: producción sigue en P"; exit 1; }

echo "[4] DESPUÉS (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/imoc1-servidor-despues.txt" 2>/dev/null
sed 's/^/   /' "$S/imoc1-servidor-despues.txt" | cut -c1-200
grep -q "^sirve: $NF\$" "$S/imoc1-servidor-despues.txt" && si "producción sirve N" || no "producción NO sirve N"
grep -q "^caché de rutas: $RC0\$" "$S/imoc1-servidor-despues.txt" && si "la caché de rutas no cambió (E.1 no la toca; P y N tienen las mismas rutas)" || no "la caché de rutas cambió"
for f in $IM; do b=$(git -C "$L" rev-parse "$NF:$f"); grep -q "^en disco: $b $f\$" "$S/imoc1-servidor-despues.txt" && si "$(basename "$f") en disco = el de N (${b:0:12})" || no "$(basename "$f") en disco no es el de N"; done
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" > "$S/imoc1-posterior-despues.txt" 2>&1; s=$?
grep -E '✗|RESULTADO' "$S/imoc1-posterior-despues.txt" | cut -c1-220
[ "$s" = 0 ] && si "oc-posterior.php en verde con N (el Centro de Operaciones no cambia)" || no "oc-posterior.php no está en verde con N"
if grep -q 'CORRECCIÓN DESPLEGADA SIN DESVÍOS' "$S/imoc1-despliegue.txt"; then
  [ "$mal" = 0 ] && { echo "IM-OC-1 DESPLEGADO SIN DESVÍOS · vigilancia: bash imoc1-vigilancia.sh \"<esta hora UTC>\" a los 5 y a los 15 minutos"; exit 0; }
  echo "hotfix-backend.sh dio SIN DESVÍOS pero alguna comprobación de después está en rojo (arriba): código 6; decide el lead (vuelta atrás en el LEEME)"; exit 6
fi
grep -q 'CON DESVÍOS' "$S/imoc1-despliegue.txt" && { echo "IM-OC-1 DESPLEGADO CON DESVÍOS (arriba: workers, 401 o errores): decide el lead; la vuelta atrás, en el LEEME"; exit 3; }
echo "SALIDA INESPERADA de hotfix-backend.sh: PARAR y leer $S/imoc1-despliegue.txt"; exit 5
