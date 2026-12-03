#!/bin/bash
# CIERRE DEL CENTRO DE OPERACIONES (03-12-2026) · vuelta atrás por la vía E.1: de N (el main con el monitor A4-28 y la voz
# E23 del H8) a 22f655d5 (P, lo que servía antes). Solo código, como el despliegue: MonitorCommand, PlaceOutboundVoiceCall,
# OutboundCallRequest y ElevenLabsCallStarter vuelven a los de P; nada de base de datos, rutas ni configuración. Con P, el
# monitor vuelve a tratar la deriva del General como indebida y el canario vuelve a pedir la detección de contestador.
# Lead, 03-12-2026; adaptada de _checkpoints/im-oc-1b-20261202/kit-despliegue/imoc1b-vuelta-atras.sh.
# ESCRIBE EN PRODUCCIÓN: solo con la autorización expresa del propietario (AUTORIZADO_OCC_VUELTA_ATRAS=si).
# La orden remota va ENCADENADA a su comprobación: si producción no sirve N o el árbol tiene cambios, NO TOCA NADA.
# Con OCC_VUELTA_SOLO_COMPROBAR=si la valida SIN ejecutarla (solo lectura).
# Códigos: 0 vuelta atrás hecha y en verde (o validada) · 1 no se tocó nada · 3 hecha con alguna comprobación en rojo · 2 uso.
set -u
export LC_ALL=C
SOLO=${OCC_VUELTA_SOLO_COMPROBAR:-no}
if [ "$SOLO" != "si" ]; then
  [ "${AUTORIZADO_OCC_VUELTA_ATRAS:-}" = "si" ] || { echo "falta AUTORIZADO_OCC_VUELTA_ATRAS=si (autorización expresa del propietario): no se hace nada"; exit 2; }
fi
S=${OCC_TMP:-/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203/despliegue-tmp}
[ -d "$S" ] || { echo "OCC_TMP ($S) no existe"; exit 2; }
L=${OCC_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/oc-cierre-0312}
PF=$(git -C "$L" rev-parse -q --verify "22f655d5bba80e422f612a7d14419a222e4fd587^{commit}") || { echo "P no es un commit de $L"; exit 2; }
NF=$(git -C "$L" rev-parse -q --verify "${OCC_N:?pon OCC_N con el main integrado con el cierre del Centro de Operaciones}^{commit}") || { echo "OCC_N no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
AQUI=$(cd "$(dirname "$0")" && pwd -P)
IM="$(tr '\n' ' ' < "$AQUI/modificados-app.txt")"
NUEVOS="$(tr '\n' ' ' < "$AQUI/nuevos-app.txt")"
NIM=$(echo $IM | wc -w | tr -d ' ')
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }

if [ "$SOLO" = "si" ]; then
  echo "[0] VALIDACIÓN DE LA VUELTA ATRÁS (solo lectura) · $(date -u +%H:%M:%S) UTC · de N $(git -C "$L" rev-parse --short=8 "$NF") a P $(git -C "$L" rev-parse --short=8 "$PF")"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; git -C /var/www/api cat-file -e $PF^{commit} 2>/dev/null && echo 'P en el repositorio: sí' || echo 'P en el repositorio: NO'; for f in $IM; do git -C /var/www/api cat-file -e $PF:\$f 2>/dev/null && echo \"fichero de P disponible: \$f\" || echo \"FALTA el fichero de P: \$f\"; done" > "$S/occ-vuelta-validacion.txt" 2>/dev/null
  sed 's/^/   /' "$S/occ-vuelta-validacion.txt" | cut -c1-200
  grep -q '^P en el repositorio: sí' "$S/occ-vuelta-validacion.txt" && si "el commit P (22f655d5) está en el repositorio del servidor" || no "el commit P no está en el repositorio del servidor"
  [ "$(grep -c '^fichero de P disponible:' "$S/occ-vuelta-validacion.txt")" = "$NIM" ] && si "los $NIM ficheros de código de P están disponibles" || no "falta algún fichero de P"
  grep -q '^cambios con seguimiento: 0' "$S/occ-vuelta-validacion.txt" && si "árbol del servidor limpio" || no "hay cambios con seguimiento en el servidor"
  grep -q '^tmux: 0' "$S/occ-vuelta-validacion.txt" && si "ninguna sesión de tmux" || no "hay sesiones de tmux"
  if grep -q "^sirve: $NF\$" "$S/occ-vuelta-validacion.txt"; then si "producción sirve N: la vuelta atrás APLICA"
  elif grep -q "^sirve: $PF\$" "$S/occ-vuelta-validacion.txt"; then echo "   · producción sirve P: la vuelta atrás todavía no aplica (no hay nada que revertir)"
  else no "producción no sirve ni N ni P: la vuelta atrás NO se haría (la orden está encadenada a HEAD = N)"; fi
  [ "$mal" = 0 ] && { echo "VUELTA ATRÁS VALIDADA (no se ha tocado nada)"; exit 0; }
  echo "VALIDACIÓN DE LA VUELTA ATRÁS CON FALLOS (arriba; no se ha tocado nada)"; exit 1
fi

echo "[1] VUELTA ATRÁS · $(date -u +%H:%M:%S) UTC · de N $(git -C "$L" rev-parse --short=8 "$NF") a P $(git -C "$L" rev-parse --short=8 "$PF")"
RC0=$(ssh "${O[@]}" ironbody-vps "sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64")
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; H=\$(git -C /var/www/api rev-parse HEAD); if [ \"\$H\" != \"$NF\" ]; then echo \"NO SE TOCA NADA: producción sirve \$H, no N\"; exit 1; fi; if [ -n \"\$(git -C /var/www/api status --porcelain --untracked-files=no)\" ]; then echo 'NO SE TOCA NADA: el árbol desplegado tiene cambios'; exit 1; fi; ( cd /var/www/api && umask 022 && git checkout -q --detach $PF ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart && echo \"VUELTA ATRÁS HECHA: HEAD=\$(git -C /var/www/api rev-parse HEAD)\"" > "$S/occ-vuelta-atras.txt" 2>&1; s=$?
cut -c1-200 "$S/occ-vuelta-atras.txt"
[ "$s" = 0 ] || { echo "LA VUELTA ATRÁS NO SE HIZO (no se tocó nada): leer $S/occ-vuelta-atras.txt"; exit 1; }

echo "[2] DESPUÉS (solo lectura; 15 s para que los workers se reinicien)"
perl -e 'select(undef,undef,undef,15)'
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/occ-servidor-tras-vuelta.txt" 2>/dev/null
sed 's/^/   /' "$S/occ-servidor-tras-vuelta.txt" | cut -c1-200
grep -q "^sirve: $PF\$" "$S/occ-servidor-tras-vuelta.txt" && si "producción sirve P (22f655d5)" || no "producción NO sirve P"
grep -q "^caché de rutas: $RC0\$" "$S/occ-servidor-tras-vuelta.txt" && si "la caché de rutas no cambió" || no "la caché de rutas cambió"
grep -q "^workers RUNNING: 14 de 14" "$S/occ-servidor-tras-vuelta.txt" && si "14 de 14 workers" || no "los workers no están 14 de 14 (mirar de nuevo en un minuto)"
for f in $IM; do b=$(git -C "$L" rev-parse "$PF:$f"); grep -q "^en disco: $b $f\$" "$S/occ-servidor-tras-vuelta.txt" && si "$(basename "$f") en disco = el de P" || no "$(basename "$f") en disco no es el de P"; done
for f in $NUEVOS; do ssh "${O[@]}" ironbody-vps "test ! -e /var/www/api/$f" && si "$(basename "$f") ya no está (no existe en P)" || no "$(basename "$f") sigue en disco"; done
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=true --frenos=0" < "$AQUI/oc-posterior.php" > "$S/occ-posterior-tras-vuelta.txt" 2>&1 \
  && si "oc-posterior.php en verde (el Centro de Operaciones no cambia)" || no "oc-posterior.php no está en verde (ver $S/occ-posterior-tras-vuelta.txt)"
[ "$mal" = 0 ] && { echo "VUELTA ATRÁS HECHA Y EN VERDE: producción en 22f655d5"; exit 0; }
echo "VUELTA ATRÁS HECHA CON ALGUNA COMPROBACIÓN EN ROJO (arriba): decide el lead"; exit 3
