#!/bin/bash
# Centro de Operaciones de ULTRON STUDIO · lanzador del PASO 1 (P → N1: todo menos A.2) por deploy-cierre-lote.sh
# 7a2fc9e3… con --migraciones (rol dueño, migración primero), --rutas, --programador, --sin-filas y --llamadas=abiertas.
# devops, 01-12-2026, sobre el patrón de u7-desplegar.sh. ESCRIBE EN PRODUCCIÓN: solo con la autorización del propietario
# para el PASO 1, dada en la conversación, que cubra también subir a /root/oc-paso1 la lista, las declaraciones y el
# lanzador. Por eso exige AUTORIZADO_OC_PASO_1=si. NO sustituye /root/deploy-cierre-lote.sh: si su huella no es la
# revisada (7a2fc9e3…), aborta sin subir nada.
# Antes: oc-previas.sh en verde (deja oc-previas-paso1.ok: los mismos P y N1, la misma lista, de menos de 60 minutos). El
# push de N1 a main ya está hecho (01-12, ≈16:12 UTC): aquí se exige origin/main = N1.
# Antes de subir NADA: oc-declaraciones.sh validar otra vez (las declaraciones del kit, byte a byte las de git), la línea
# EXACTA de sin-filas.txt (NB-1) y la huella del guion del servidor. Después sube, compara huellas local/servidor, ejecuta
# --solo-comprobar y, SOLO si sale 0, repite oc-previa-entorno.php (voz) y, si el arranque y sus 20 minutos de plazo caen
# en ventana, lanza el guion dentro de tmux (sesión ocp1) y espera. Al terminar, oc-posterior.php.
# Códigos: los del guion (0 bien · 1 aborta · 3 desvío · 4 vuelta atrás automática · 5 PARAR) · 6 el guion dio 0 y
# oc-posterior.php no está en verde (LEEME, «Si sale 6») · 1 o 2 si no llega a lanzar.
# Variables: OC_REPO, OC_TMP (los mismos de las previas); OC_P y OC_N1, opcionales (los de oc-declaraciones.sh).
set -u
export LC_ALL=C
[ "${AUTORIZADO_OC_PASO_1:-}" = "si" ] || { echo "falta AUTORIZADO_OC_PASO_1=si (la autorización del propietario para el PASO 1, dada en la conversación): no se hace nada"; exit 2; }
S=${OC_TMP:?pon OC_TMP con la MISMA carpeta que usaron las previas}
SR=$(cd "$S" 2> /dev/null && pwd -P) || { echo "OC_TMP ($S) no existe: es la carpeta de las previas"; exit 2; }
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "OC_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME y repite las previas"; exit 2 ;; esac
L=${OC_REPO:?pon OC_REPO con el clon que tiene P, N1 y N2}
PF=$(git -C "$L" rev-parse -q --verify "${OC_P:-eafe5ab1a5ca486e48d67f454a54514034d84623}^{commit}") || { echo "OC_P no es un commit de $L"; exit 2; }
N1F=$(git -C "$L" rev-parse -q --verify "${OC_N1:-9b0110387c5ba133be374cecedc867b7ed646b6e}^{commit}") || { echo "OC_N1 no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
P=$(git -C "$L" rev-parse --short=8 "$PF")
N=$(git -C "$L" rev-parse --short=8 "$N1F")
AQUI=$(cd "$(dirname "$0")" && pwd -P)
DC="$AQUI/declaraciones/paso1"
HUELLA_GUION=7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0
LINEA_VOZ='voice_calls status requested,ambiguous,dialing,active'
G=backend/docs/ultron-studio/ops/deploy-cierre-lote.sh
util() { tr -d '\r' | sed -e '/^[[:space:]]*#/d' -e 's/[[:space:]]*$//' -e '/^$/d'; }   # = decl() del guion

# Las previas de ESTE P y ESTE N1, en verde y recientes.
[ -s "$S/oc-previas-paso1.ok" ] || { echo "falta $S/oc-previas-paso1.ok: oc-previas.sh no ha salido en verde con este OC_TMP: no se hace nada"; exit 1; }
read -r ok1 ok2 ok3 ok4 ok5 ok6 < "$S/oc-previas-paso1.ok"
{ [ "$ok1" = "P=$PF" ] && [ "$ok2" = "N1=$N1F" ]; } || { echo "oc-previas-paso1.ok es de otro P o de otro N1: repetir las previas con estos: no se hace nada"; exit 1; }
[ "$ok3" = "LISTA=$(shasum -a 256 "$DC/lista.txt" | cut -c1-64)" ] || { echo "la lista del kit cambió desde las previas: no se hace nada"; exit 1; }
# Van a una orden remota (php -- --pausa=… --frenos=…): formato estricto ANTES de usarlos, o no se hace nada.
{ [[ "$ok4" =~ ^PAUSA=(true|false)$ ]] && [[ "$ok5" =~ ^FRENOS=[0-9]{1,4}$ ]]; } || { echo "oc-previas-paso1.ok no tiene la forma «PAUSA=true|false FRENOS=<número>» en sus campos 4 y 5: no se hace nada"; exit 1; }
PAUSA=${ok4#PAUSA=}; FRENOS=${ok5#FRENOS=}
case "$PAUSA $FRENOS" in "false 0") ;; *) echo "las previas leyeron pausa=$PAUSA y frenos=$FRENOS (se esperaba false y 0): no se hace nada"; exit 1 ;; esac
t=${ok6#HORA=}; case "$t" in ''|*[!0-9]*) t=0 ;; esac
[ $(( $(date +%s) - t )) -le 3600 ] || { echo "oc-previas-paso1.ok tiene más de 60 minutos: repetir oc-previas.sh justo antes: no se hace nada"; exit 1; }
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$N1F" ] || { echo "origin/main no es N1 ($N), y N1 se subió el 01-12 (≈16:12 UTC): si es N2, se subió antes de tiempo; si es otro, otra sesión movió main. PARAR: no se hace nada"; exit 1; }
# Antes de subir nada: las declaraciones del kit, byte a byte las de git (oc-declaraciones.sh) y la línea EXACTA de voz.
OC_REPO="$L" OC_P="$PF" OC_N1="$N1F" bash "$AQUI/oc-declaraciones.sh" validar "$AQUI/declaraciones" > "$S/oc-declaraciones-lanzador.txt" 2>&1 \
  || { echo "oc-declaraciones.sh validar no da 0 ahora ($S/oc-declaraciones-lanzador.txt): NO SUBO NADA"; exit 1; }
[ "$(util < "$DC/sin-filas.txt")" = "$LINEA_VOZ" ] || { echo "NB-1: sin-filas.txt no declara exactamente «$LINEA_VOZ»: NO SUBO NADA"; exit 1; }
echo "   ✓ declaraciones del kit = las de git ($P..$N) · sin-filas.txt exactamente «$LINEA_VOZ»"
# El guion: el DE N1 y, en el servidor, el revisado (lo dejó la unidad 7). Si el del servidor es otro, NO se sustituye:
# se aborta ANTES de subir nada y se averigua quién lo cambió.
[ "$(git -C "$L" show "$N1F:$G" | shasum -a 256 | cut -c1-64)" = "$HUELLA_GUION" ] || { echo "el guion de $N no tiene la huella ${HUELLA_GUION:0:8}…: NO SUBO NADA"; exit 1; }
hs=$(ssh "${O[@]}" ironbody-vps "sha256sum /root/deploy-cierre-lote.sh 2>/dev/null | cut -c1-64")
[ "$hs" = "$HUELLA_GUION" ] || { echo "   ✗ /root/deploy-cierre-lote.sh del servidor tiene la huella «${hs:0:16}…», no la revisada ${HUELLA_GUION:0:16}…: NO SUBO NADA ni lo sustituyo (PARAR: averiguar quién lo cambió)"; exit 1; }
echo "   ✓ deploy-cierre-lote.sh: ${hs:0:16}… igual en N1 y en el servidor (el revisado)"
# La ventana, para el ARRANQUE y para TODO su plazo: ningún minuto de [arranque, arranque + PLAZO_S] puede caer en una
# oleada de avisos, en una pasada de bienestar ni a menos de 5 minutos de la pasada del monitor del H7 (:00 y :30). Con
# los 20 minutos que se espera al guion, el arranque cabe de :02 a :05 o de :32 a :35, fuera de las franjas.
PLAZO_S=1200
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
D=/root/oc-paso1
B="--migraciones=$D/migraciones.txt --orden=migracion-primero --rutas=$D/rutas.txt --programador=$D/programador.txt --sin-filas=$D/sin-filas.txt --llamadas=abiertas"
( umask 077; cat > "$S/oc-lanzar-paso1.sh" <<LANZ
#!/bin/bash
# Lanzador del PASO 1 del Centro de Operaciones: en el servidor, como root, DENTRO de tmux. Previo $P, nuevo $N.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > $D/salida.log )
bash /root/deploy-cierre-lote.sh $P $N $D/lista.txt $B >> $D/salida.log 2>&1
echo "CÓDIGO DE SALIDA DEL GUION: \$?" >> $D/salida.log
LANZ
)
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
for f in lista.txt migraciones.txt rutas.txt programador.txt sin-filas.txt fuera-de-docs.txt; do ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/$f" < "$DC/$f"; done
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/oc-lanzar-paso1.sh"
mal=0
for par in "$DC/lista.txt:lista.txt" "$DC/migraciones.txt:migraciones.txt" "$DC/rutas.txt:rutas.txt" "$DC/programador.txt:programador.txt" "$DC/sin-filas.txt:sin-filas.txt" "$DC/fuera-de-docs.txt:fuera-de-docs.txt" "$S/oc-lanzar-paso1.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE"; mal=1; }
done
[ "$mal" = 0 ] || { echo "ALGÚN FICHERO NO COINCIDE: NO DESPLIEGO"; exit 1; }

echo "######## --solo-comprobar · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /root && bash /root/deploy-cierre-lote.sh $P $N $D/lista.txt $B --solo-comprobar" > "$S/oc-solo-comprobar-paso1.txt" 2>&1
rc=$?
grep -E 'producción|migración |privilegios por defecto|pendientes|sin filas vivas|route:list|plan:|AVISO|ABORTA|COMPROBACIONES' "$S/oc-solo-comprobar-paso1.txt" | cut -c1-230
echo "código de --solo-comprobar: $rc"
[ "$rc" = 0 ] || { echo "LA COMPROBACIÓN PREVIA DEL GUION FALLÓ: NO DESPLIEGO"; exit 1; }
grep -q 'privilegios por defecto de iron para iron_app en tablas nuevas: \[DELETE,INSERT,SELECT,UPDATE\]' "$S/oc-solo-comprobar-paso1.txt" \
  || { echo "el paso 0 no imprime los privilegios por defecto DELETE,INSERT,SELECT,UPDATE (lo declarado es rawd): NO DESPLIEGO"; exit 1; }

# Justo antes de abrir tmux, otra vez la voz (como el PASO 2): el guion reinicia también el worker de la voz. Y el fichero
# de entorno con la canaria = 991, que es lo que leerá la migración 5.
echo "######## oc-previa-entorno.php, justo antes de lanzar (solo lectura) · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/oc-previa-entorno.php" > "$S/oc-entorno-paso1.txt" 2>&1
grep -E 'fichero de entorno|voz:|freno de voz' "$S/oc-entorno-paso1.txt" | cut -c1-200 | sed 's/^ */   /'
grep -q 'llamadas vivas 0 ' "$S/oc-entorno-paso1.txt" && grep -q 'trabajos en la cola voice: 0$' "$S/oc-entorno-paso1.txt" && grep -q 'freno de voz: ECHADO' "$S/oc-entorno-paso1.txt" \
  || { echo "   ✗ voz: hay llamadas vivas o trabajos en la cola voice, el freno de voz no está echado, o no se pudo leer ($S/oc-entorno-paso1.txt): NO DESPLIEGO"; exit 1; }
grep -q 'en el fichero de entorno: 991 ' "$S/oc-entorno-paso1.txt" || { echo "   ✗ el fichero de entorno ya no define la canaria = 991 (la migración 5 no crearía la plaza 1): NO DESPLIEGO"; exit 1; }
echo "   ✓ voz: 0 llamadas vivas, cola voice vacía y freno ECHADO · el fichero de entorno define la canaria = 991"
ventana "$PLAZO_S" || { echo "FUERA DE VENTANA: arranque $HM UTC y fin del plazo de $((PLAZO_S / 60)) min $HMF UTC; algún minuto de ese intervalo pisa una oleada de avisos o una pasada de bienestar, o queda a menos de 5 minutos de la pasada del monitor de :00 y :30: NO DESPLIEGO. Con este plazo, el arranque cabe de :02 a :05 o de :32 a :35, fuera de las franjas (repetir el lanzador para que llegue aquí en ese hueco)"; exit 1; }
echo "   ✓ en ventana: arranque $HM UTC y fin del plazo $HMF UTC, sin pisar franjas ni las pasadas de :00 y :30"
echo "   · desde ahora y hasta que el guion termine: NO escribir a la #991, no soltar el freno de voz ni tocar la pausa (LEEME, condiciones)"
echo "######## despliegue del paso 1 dentro de tmux (sesión ocp1) · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s ocp1 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
# Hasta PLAZO_S (20 minutos): cinco migraciones (cada una con su config:clear y config:cache y hasta 3 intentos de 5 s +
# 15 s por un 55P03) y un worker que tarde (90 + 300 s, con sus márgenes) caben.
for i in $(seq 1 $((PLAZO_S / 8))); do
  perl -e 'select(undef,undef,undef,8)'
  fin=$(ssh "${O[@]}" ironbody-vps "grep -c 'CÓDIGO DE SALIDA DEL GUION' $D/salida.log 2>/dev/null")
  [ "${fin:-0}" != "0" ] && break
done
ssh "${O[@]}" ironbody-vps "cat $D/salida.log" > "$S/oc-despliegue-paso1.txt" 2>/dev/null
echo "líneas de la salida del guion: $(wc -l < "$S/oc-despliegue-paso1.txt" | tr -d ' ') · $(date -u +%H:%M:%S) UTC"
grep -nE "^[0-9MCK]\.|aplicada|esquema de|privilegios|LOTE DESPLEGADO|DESV|VUELTA|ABORTA|PARAR|ERROR|respaldo|route:list|schedule:list|auth:coverage|sin token|vuelta atrás|CÓDIGO DE SALIDA" "$S/oc-despliegue-paso1.txt" | cut -c1-240 | tail -40
c=$(grep 'CÓDIGO DE SALIDA DEL GUION' "$S/oc-despliegue-paso1.txt" | grep -oE '[0-9]+$')
[ -n "${c:-}" ] || { echo "EL GUION NO HA TERMINADO en $((PLAZO_S / 60)) minutos: tmux attach -t ocp1 en el servidor y seguir leyendo (DEPLOY_CIERRE_LOTES.md §6)"; exit 5; }
[ "$c" = 5 ] && echo "PARAR (código 5): NO relanzar el guion sin decidirlo (LEEME §4, «Si sale 5»). Si falló la migración 3, 4 o 5, producción quedó en $P con el esquema ya aplicado conservado, y un relanzamiento abortaría en el paso 0: decide database-specialist"
s=0
if [ "$c" = 0 ] || [ "$c" = 3 ]; then
  echo "######## después: oc-posterior.php (solo lectura) · como antes: pausa=$PAUSA frenos=$FRENOS"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=$PAUSA --frenos=$FRENOS" < "$AQUI/oc-posterior.php" > "$S/oc-posterior-paso1.txt" 2>&1; s=$?
  grep -E '✗|RESULTADO|plaza |modo efectivo|conversación 991|rutas registradas' "$S/oc-posterior-paso1.txt" | cut -c1-220
fi
[ "$c" = 0 ] && [ "$s" != 0 ] && { echo "EL GUION DIO 0 Y oc-posterior.php NO ESTÁ EN VERDE: código 6 (LEEME, «Si sale 6»)"; exit 6; }
exit "$c"
