#!/bin/bash
# Centro de Operaciones de ULTRON STUDIO · lanzador del PASO 2 (N1 → N2: A.2, la revalidación en el último momento en
# WhatsappOutboxService y MarketingMessageDispatcher) por la vía E.1, hotfix-backend.sh cc00d2df…: solo código (merge
# --ff-only con umask 022 y queue:restart), sin migraciones, rutas, configuración ni arranque, y sin tocar cachés. Va en
# su PROPIA ventana, después del PASO 1 desplegado Y ACEPTADO. devops, 01-12-2026.
# ESCRIBE EN PRODUCCIÓN: solo con la autorización del propietario para el PASO 2 (AU-4), dada en la conversación:
# AUTORIZADO_OC_PASO_2=si; y con el PASO 1 aceptado por el propietario (mensaje real en la #991 con A1–A8):
# OC_PASO_1_ACEPTADO=si.
# hotfix-backend.sh no tiene --solo-comprobar: sus comprobaciones abortan SIN TOCAR NADA (producción en N1 y limpia,
# origin/main = N2, avance rápido, la lista exacta, nada de database/routes/config/bootstrap/composer, las constantes de
# llamadas y envíos). Este lanzador las repite ANTES, en solo lectura (y con git ls-remote, sin fetch en el servidor),
# más las de la voz y el estado del paso 1 (oc-posterior.php en verde); y solo entonces, si el arranque y sus 3 minutos de
# plazo caen en ventana (se mira otra vez justo antes de tmux), lo lanza en tmux.
# Antes: `git push origin <N2>:refs/heads/main` (avance rápido desde N1, en su propia orden, sin forzar), justo antes de AU-4.
# Códigos: 0 sin desvíos y oc-posterior en verde · 1 no se lanzó o hotfix-backend.sh abortó sin tocar nada · 3 desplegado
# CON DESVÍOS (errores nuevos: decide el lead) · 5 no terminó o estado inesperado · 6 desplegado sin desvíos y
# oc-posterior.php no está en verde · 2 uso.
# Variables: OC_REPO, OC_TMP (los de las previas: lee oc-previas-paso1.ok para «pausa y freno como antes»), OC_DESDE (la
# hora UTC del despliegue del PASO 1, AAAA-MM-DD HH:MM:SS: desde ahí, 0 errores); OC_N1 y OC_N2, opcionales.
set -u
export LC_ALL=C
[ "${AUTORIZADO_OC_PASO_2:-}" = "si" ] || { echo "falta AUTORIZADO_OC_PASO_2=si (la autorización del propietario para el PASO 2, AU-4): no se hace nada"; exit 2; }
[ "${OC_PASO_1_ACEPTADO:-}" = "si" ] || { echo "falta OC_PASO_1_ACEPTADO=si (el PASO 1 aceptado por el propietario: mensaje real en la #991 con A1–A8): no se hace nada"; exit 2; }
S=${OC_TMP:?pon OC_TMP con la carpeta de las previas del paso 1}
SR=$(cd "$S" 2> /dev/null && pwd -P) || { echo "OC_TMP ($S) no existe: es la carpeta de las previas del paso 1"; exit 2; }
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "OC_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME"; exit 2 ;; esac
L=${OC_REPO:?pon OC_REPO con el clon que tiene N1 y N2}
DESDE=${OC_DESDE:?pon OC_DESDE con la hora UTC del despliegue del PASO 1 (AAAA-MM-DD HH:MM:SS)}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "OC_DESDE no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
N1F=$(git -C "$L" rev-parse -q --verify "${OC_N1:-9b0110387c5ba133be374cecedc867b7ed646b6e}^{commit}") || { echo "OC_N1 no es un commit de $L"; exit 2; }
N2F=$(git -C "$L" rev-parse -q --verify "${OC_N2:-290d5007b9b9b398f407f3abe4529b8567e31b1e}^{commit}") || { echo "OC_N2 no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
P7=$(git -C "$L" rev-parse --short=7 "$N1F"); N7=$(git -C "$L" rev-parse --short=7 "$N2F")
AQUI=$(cd "$(dirname "$0")" && pwd -P)
DC="$AQUI/declaraciones/paso2"
HUELLA_HOTFIX=cc00d2df103f41d4560db692e1a55dc015fc8a752386886affdd82e99c3f3730
HF=backend/docs/ultron-studio/ops/hotfix-backend.sh
SONDAS=ee847434077efd3c359d331cecf885b418f04c6e
CP=backend/docs/ultron-studio/ops/comprobacion-produccion
A2="backend/app/Services/Marketing/MarketingMessageDispatcher.php backend/app/Services/Marketing/WhatsappOutboxService.php"
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
[ -s "$S/oc-previas-paso1.ok" ] || { echo "falta $S/oc-previas-paso1.ok (las previas del paso 1): sin él no se sabe «pausa y freno como antes»"; exit 1; }
read -r _ _ _ ok4 ok5 _ < "$S/oc-previas-paso1.ok"
# Van a una orden remota (php -- --pausa=… --frenos=…): formato estricto ANTES de usarlos, o no se hace nada.
{ [[ "$ok4" =~ ^PAUSA=(true|false)$ ]] && [[ "$ok5" =~ ^FRENOS=[0-9]{1,4}$ ]]; } || { echo "oc-previas-paso1.ok no tiene la forma «PAUSA=true|false FRENOS=<número>» en sus campos 4 y 5: no se hace nada"; exit 1; }
PAUSA=${ok4#PAUSA=}; FRENOS=${ok5#FRENOS=}
# La ventana, para el ARRANQUE y para TODO su plazo (lo que se espera a hotfix-backend.sh): ningún minuto de [arranque,
# arranque + PLAZO_S] en una oleada, en una pasada de bienestar ni a menos de 5 minutos de :00 y :30. Con 3 minutos, el
# arranque cabe de :02 a :22 o de :32 a :52, fuera de las franjas.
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

echo "[1] LOCAL · $(date -u +%H:%M:%S) UTC · N1 = $P7 (lo que sirve producción) · N2 = $N7"
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$N2F" ] && si "origin/main = N2 (subido)" || no "origin/main no es N2: falta el push (git push origin $N7:refs/heads/main, en su propia orden y sin forzar)"
OC_REPO="$L" OC_N1="$N1F" OC_N2="$N2F" bash "$AQUI/oc-declaraciones.sh" validar "$AQUI/declaraciones" > "$S/oc-declaraciones-paso2.txt" 2>&1 \
  && si "oc-declaraciones.sh validar: 0 (la lista N1..N2 del kit = la de git; E.1 la admite: solo app/ y tests/)" || no "oc-declaraciones.sh validar no da 0 ($S/oc-declaraciones-paso2.txt)"
[ "$(git -C "$L" show "$N2F:$HF" | shasum -a 256 | cut -c1-64)" = "$HUELLA_HOTFIX" ] && si "hotfix-backend.sh de N2: ${HUELLA_HOTFIX:0:16}…" || no "hotfix-backend.sh de N2 no tiene la huella ${HUELLA_HOTFIX:0:16}…"
git -C "$L" show "$N2F:$HF" > "$S/oc-hotfix-backend.sh"
( umask 077; cat > "$S/oc-lanzar-paso2.sh" <<LANZ
#!/bin/bash
# Lanzador del PASO 2 del Centro de Operaciones: en el servidor, como root, DENTRO de tmux. Vía E.1, previo $P7, nuevo $N7.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/oc-paso2/salida.log )
mapfile -t F < /root/oc-paso2/lista.txt
bash /root/oc-paso2/hotfix-backend.sh $P7 $N7 "\${F[@]}" >> /root/oc-paso2/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: \$?" >> /root/oc-paso2/salida.log
LANZ
)

echo "[2] EL SERVIDOR, ANTES (solo lectura; git ls-remote, sin fetch)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"origin/main remoto: \$(git -C /var/www/api ls-remote origin refs/heads/main 2>/dev/null | cut -c1-40)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; for f in $A2; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/oc-servidor-antes-paso2.txt" 2>/dev/null
sed 's/^/   /' "$S/oc-servidor-antes-paso2.txt" | cut -c1-200
grep -q "^sirve: $N1F\$" "$S/oc-servidor-antes-paso2.txt" && si "producción sirve N1 (el paso 1)" || no "producción no sirve N1: sin el paso 1 desplegado (o si otra sesión desplegó), el paso 2 NO va"
grep -q "^origin/main remoto: $N2F\$" "$S/oc-servidor-antes-paso2.txt" && si "el servidor ve origin/main = N2" || no "el servidor no ve origin/main = N2"
grep -q "^cambios con seguimiento: 0" "$S/oc-servidor-antes-paso2.txt" && si "árbol del servidor limpio" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/oc-servidor-antes-paso2.txt" && si "ninguna sesión de tmux" || no "hay sesiones de tmux (¿el paso 1 sigue abierto? tmux kill-session -t ocp1 solo si terminó)"
grep -q "^workers RUNNING: 14 de 14" "$S/oc-servidor-antes-paso2.txt" && si "14 de 14 workers" || no "los workers no están 14 de 14"
for f in $A2; do b=$(git -C "$L" rev-parse "$N1F:$f"); grep -q "^en disco: $b $f\$" "$S/oc-servidor-antes-paso2.txt" && si "$(basename "$f") en disco = el de N1 (${b:0:12}: A.2 todavía no)" || no "$(basename "$f") en disco no es el de N1"; done
RC0=$(sed -n 's/^caché de rutas: //p' "$S/oc-servidor-antes-paso2.txt")
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa-entorno.php" > "$S/oc-entorno-paso2.txt" 2>&1
grep -q 'llamadas vivas 0 ' "$S/oc-entorno-paso2.txt" && grep -q 'trabajos en la cola voice: 0$' "$S/oc-entorno-paso2.txt" && grep -q 'freno de voz: ECHADO' "$S/oc-entorno-paso2.txt" \
  && si "voz: 0 llamadas vivas, cola voice vacía y freno ECHADO (queue:restart reinicia también el worker de la voz)" || no "voz: hay llamadas vivas o trabajos, o el freno no está echado: no se lanza"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=$PAUSA --frenos=$FRENOS" < "$AQUI/oc-posterior.php" > "$S/oc-posterior-antes-paso2.txt" 2>&1 \
  && si "oc-posterior.php en verde: el estado del paso 1 sigue como se aceptó" || no "oc-posterior.php no está en verde antes del paso 2 (ver $S/oc-posterior-antes-paso2.txt)"
git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/oc-estado-antes-paso2.txt" 2>/dev/null
grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/oc-estado-antes-paso2.txt" && si "0 errores y 0 respuestas 5xx desde el paso 1 ($DESDE UTC)" || no "hay errores o 5xx desde el paso 1: hotfix-backend.sh compara el recuento total y saldría CON DESVÍOS; aclararlos antes"
ventana "$PLAZO_S" && si "en ventana: arranque $HM UTC y fin del plazo de $((PLAZO_S / 60)) min $HMF UTC (se vuelve a mirar justo antes de lanzar)" \
  || no "fuera de ventana: arranque $HM UTC y fin del plazo $HMF UTC (oleada, pasada de bienestar o el monitor de :00/:30); el arranque cabe de :02 a :22 o de :32 a :52"
[ "$mal" = 0 ] || { echo "HAY FALLOS: NO SE LANZA EL PASO 2 (no se ha subido nada)"; exit 1; }

echo "[3] SUBIDA Y LANZAMIENTO · $(date -u +%H:%M:%S) UTC"
D=/root/oc-paso2
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lista.txt" < "$DC/lista.txt"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/hotfix-backend.sh" < "$S/oc-hotfix-backend.sh"
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/oc-lanzar-paso2.sh"
for par in "$DC/lista.txt:lista.txt" "$S/oc-hotfix-backend.sh:hotfix-backend.sh" "$S/oc-lanzar-paso2.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE: NO DESPLIEGO"; exit 1; }
done
ventana "$PLAZO_S" || { echo "FUERA DE VENTANA justo antes de lanzar: arranque $HM UTC y fin del plazo $HMF UTC: NO SE LANZA (lo subido a $D no toca producción). El arranque cabe de :02 a :22 o de :32 a :52, fuera de las franjas"; exit 1; }
echo "   ✓ en ventana: arranque $HM UTC y fin del plazo $HMF UTC"
echo "   · desde ahora y hasta que termine: NO escribir a la #991 ni soltar el freno de voz"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s ocp2 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
for i in $(seq 1 $((PLAZO_S / 6))); do
  perl -e 'select(undef,undef,undef,6)'
  fin=$(ssh "${O[@]}" ironbody-vps "grep -c 'CÓDIGO DE SALIDA DE hotfix-backend.sh' $D/salida.log 2>/dev/null")
  [ "${fin:-0}" != "0" ] && break
done
ssh "${O[@]}" ironbody-vps "cat $D/salida.log" > "$S/oc-despliegue-paso2.txt" 2>/dev/null
cut -c1-220 "$S/oc-despliegue-paso2.txt"
grep -q 'CÓDIGO DE SALIDA DE hotfix-backend.sh' "$S/oc-despliegue-paso2.txt" || { echo "hotfix-backend.sh NO HA TERMINADO en $((PLAZO_S / 60)) minutos: tmux attach -t ocp2 en el servidor"; exit 5; }
grep -q 'ABORTA (no se ha tocado nada)' "$S/oc-despliegue-paso2.txt" && { echo "hotfix-backend.sh ABORTÓ SIN TOCAR NADA: producción sigue en N1"; exit 1; }

echo "[4] DESPUÉS (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; for f in $A2; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/oc-servidor-despues-paso2.txt" 2>/dev/null
sed 's/^/   /' "$S/oc-servidor-despues-paso2.txt" | cut -c1-200
grep -q "^sirve: $N2F\$" "$S/oc-servidor-despues-paso2.txt" && si "producción sirve N2" || no "producción NO sirve N2"
grep -q "^caché de rutas: $RC0\$" "$S/oc-servidor-despues-paso2.txt" && si "la caché de rutas no cambió (E.1 no la toca; N1 y N2 tienen las mismas rutas)" || no "la caché de rutas cambió"
for f in $A2; do b=$(git -C "$L" rev-parse "$N2F:$f"); grep -q "^en disco: $b $f\$" "$S/oc-servidor-despues-paso2.txt" && si "$(basename "$f") en disco = el de N2 (${b:0:12})" || no "$(basename "$f") en disco no es el de N2"; done
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=$PAUSA --frenos=$FRENOS" < "$AQUI/oc-posterior.php" > "$S/oc-posterior-paso2.txt" 2>&1; s=$?
grep -E '✗|RESULTADO' "$S/oc-posterior-paso2.txt" | cut -c1-220
[ "$s" = 0 ] && si "oc-posterior.php en verde con N2" || no "oc-posterior.php no está en verde con N2"
if grep -q 'CORRECCIÓN DESPLEGADA SIN DESVÍOS' "$S/oc-despliegue-paso2.txt"; then
  [ "$mal" = 0 ] && { echo "PASO 2 DESPLEGADO SIN DESVÍOS · vigilancia: bash oc-vigilancia.sh paso2 \"<esta hora UTC>\""; exit 0; }
  echo "hotfix-backend.sh dio SIN DESVÍOS pero alguna comprobación de después está en rojo (arriba): código 6 (LEEME, «Si sale 6»)"; exit 6
fi
grep -q 'CON DESVÍOS' "$S/oc-despliegue-paso2.txt" && { echo "PASO 2 DESPLEGADO CON DESVÍOS (arriba: workers, 401 o errores): decide el lead; la vuelta atrás, en el LEEME («Vuelta atrás», paso 2)"; exit 3; }
echo "SALIDA INESPERADA de hotfix-backend.sh: PARAR y leer $S/oc-despliegue-paso2.txt"; exit 5
