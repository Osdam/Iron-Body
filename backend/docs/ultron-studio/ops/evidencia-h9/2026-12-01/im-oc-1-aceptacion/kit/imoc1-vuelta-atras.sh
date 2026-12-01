#!/bin/bash
# IM-OC-1 · vuelta atrás por la vía E.1: de N (el main integrado con IM-OC-1) a 290d5007 (P, lo que servía antes). Solo
# código, como el despliegue: los dos ficheros de IM-OC-1 vuelven a los de P; nada de base de datos, rutas ni
# configuración (P y N tienen las mismas rutas y la misma configuración). Lead, 01-12-2026.
# ESCRIBE EN PRODUCCIÓN: solo con la autorización expresa del propietario (AUTORIZADO_IMOC1_VUELTA_ATRAS=si).
# La orden remota va ENCADENADA a su comprobación: si producción no sirve N o el árbol tiene cambios, NO TOCA NADA.
# Después (solo lectura): producción en P, los dos ficheros en disco = los de P, la caché de rutas igual, 14/14 workers
# y oc-posterior.php en verde (el Centro de Operaciones no cambia).
# Códigos: 0 vuelta atrás hecha y en verde · 1 no se tocó nada · 3 hecha con alguna comprobación en rojo · 2 uso.
# Variables: IMOC1_N (el main integrado), IMOC1_REPO e IMOC1_TMP (por defecto, los del LEEME).
set -u
export LC_ALL=C
# Con IMOC1_VUELTA_SOLO_COMPROBAR=si valida la vuelta atrás SIN ejecutarla (solo lectura): qué sirve producción, el árbol
# limpio, que el commit P y los dos ficheros de P estén en el repositorio del servidor y que no haya tmux abierto.
SOLO=${IMOC1_VUELTA_SOLO_COMPROBAR:-no}
if [ "$SOLO" != "si" ]; then
  [ "${AUTORIZADO_IMOC1_VUELTA_ATRAS:-}" = "si" ] || { echo "falta AUTORIZADO_IMOC1_VUELTA_ATRAS=si (autorización expresa del propietario): no se hace nada"; exit 2; }
fi
S=${IMOC1_TMP:-/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/im-oc-1-20261201/despliegue-tmp}
[ -d "$S" ] || { echo "IMOC1_TMP ($S) no existe"; exit 2; }
L=${IMOC1_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/ultron-ops-main}
PF=$(git -C "$L" rev-parse -q --verify "290d5007b9b9b398f407f3abe4529b8567e31b1e^{commit}") || { echo "P no es un commit de $L"; exit 2; }
NF=$(git -C "$L" rev-parse -q --verify "${IMOC1_N:?pon IMOC1_N con el main integrado con IM-OC-1}^{commit}") || { echo "IMOC1_N no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
AQUI=$(cd "$(dirname "$0")" && pwd -P)
IM="backend/app/Services/Marketing/Ultron/CriticContract.php backend/app/Services/Marketing/Ultron/UltronCommitService.php"
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }

if [ "$SOLO" = "si" ]; then
  echo "[0] VALIDACIÓN DE LA VUELTA ATRÁS (solo lectura) · $(date -u +%H:%M:%S) UTC · de N $(git -C "$L" rev-parse --short=8 "$NF") a P $(git -C "$L" rev-parse --short=8 "$PF")"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; git -C /var/www/api cat-file -e $PF^{commit} 2>/dev/null && echo 'P en el repositorio: sí' || echo 'P en el repositorio: NO'; for f in $IM; do git -C /var/www/api cat-file -e $PF:\$f 2>/dev/null && echo \"fichero de P disponible: \$f\" || echo \"FALTA el fichero de P: \$f\"; done" > "$S/imoc1-vuelta-validacion.txt" 2>/dev/null
  sed 's/^/   /' "$S/imoc1-vuelta-validacion.txt" | cut -c1-200
  grep -q '^P en el repositorio: sí' "$S/imoc1-vuelta-validacion.txt" && si "el commit P (290d5007) está en el repositorio del servidor" || no "el commit P no está en el repositorio del servidor"
  [ "$(grep -c '^fichero de P disponible:' "$S/imoc1-vuelta-validacion.txt")" = 2 ] && si "los dos ficheros de P están disponibles" || no "falta algún fichero de P"
  grep -q '^cambios con seguimiento: 0' "$S/imoc1-vuelta-validacion.txt" && si "árbol del servidor limpio" || no "hay cambios con seguimiento en el servidor"
  grep -q '^tmux: 0' "$S/imoc1-vuelta-validacion.txt" && si "ninguna sesión de tmux" || no "hay sesiones de tmux"
  if grep -q "^sirve: $NF\$" "$S/imoc1-vuelta-validacion.txt"; then si "producción sirve N: la vuelta atrás APLICA"
  elif grep -q "^sirve: $PF\$" "$S/imoc1-vuelta-validacion.txt"; then echo "   · producción sirve P: la vuelta atrás todavía no aplica (no hay nada que revertir)"
  else no "producción no sirve ni N ni P: la vuelta atrás NO se haría (la orden está encadenada a HEAD = N)"; fi
  [ "$mal" = 0 ] && { echo "VUELTA ATRÁS VALIDADA (no se ha tocado nada)"; exit 0; }
  echo "VALIDACIÓN DE LA VUELTA ATRÁS CON FALLOS (arriba; no se ha tocado nada)"; exit 1
fi

echo "[1] VUELTA ATRÁS · $(date -u +%H:%M:%S) UTC · de N $(git -C "$L" rev-parse --short=8 "$NF") a P $(git -C "$L" rev-parse --short=8 "$PF")"
RC0=$(ssh "${O[@]}" ironbody-vps "sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64")
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; H=\$(git -C /var/www/api rev-parse HEAD); if [ \"\$H\" != \"$NF\" ]; then echo \"NO SE TOCA NADA: producción sirve \$H, no N\"; exit 1; fi; if [ -n \"\$(git -C /var/www/api status --porcelain --untracked-files=no)\" ]; then echo 'NO SE TOCA NADA: el árbol desplegado tiene cambios'; exit 1; fi; ( cd /var/www/api && umask 022 && git checkout -q --detach $PF ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart && echo \"VUELTA ATRÁS HECHA: HEAD=\$(git -C /var/www/api rev-parse HEAD)\"" > "$S/imoc1-vuelta-atras.txt" 2>&1; s=$?
cut -c1-200 "$S/imoc1-vuelta-atras.txt"
[ "$s" = 0 ] || { echo "LA VUELTA ATRÁS NO SE HIZO (no se tocó nada): leer $S/imoc1-vuelta-atras.txt"; exit 1; }

echo "[2] DESPUÉS (solo lectura; 15 s para que los workers se reinicien)"
perl -e 'select(undef,undef,undef,15)'
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"caché de rutas: \$(sha256sum /var/www/api/backend/bootstrap/cache/routes-v7.php | cut -c1-64)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; for f in $IM; do echo \"en disco: \$(git -C /var/www/api hash-object /var/www/api/\$f) \$f\"; done" > "$S/imoc1-servidor-tras-vuelta.txt" 2>/dev/null
sed 's/^/   /' "$S/imoc1-servidor-tras-vuelta.txt" | cut -c1-200
grep -q "^sirve: $PF\$" "$S/imoc1-servidor-tras-vuelta.txt" && si "producción sirve P (290d5007)" || no "producción NO sirve P"
grep -q "^caché de rutas: $RC0\$" "$S/imoc1-servidor-tras-vuelta.txt" && si "la caché de rutas no cambió" || no "la caché de rutas cambió"
grep -q "^workers RUNNING: 14 de 14" "$S/imoc1-servidor-tras-vuelta.txt" && si "14 de 14 workers" || no "los workers no están 14 de 14 (mirar de nuevo en un minuto)"
for f in $IM; do b=$(git -C "$L" rev-parse "$PF:$f"); grep -q "^en disco: $b $f\$" "$S/imoc1-servidor-tras-vuelta.txt" && si "$(basename "$f") en disco = el de P" || no "$(basename "$f") en disco no es el de P"; done
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" > "$S/imoc1-posterior-tras-vuelta.txt" 2>&1 \
  && si "oc-posterior.php en verde (el Centro de Operaciones no cambia)" || no "oc-posterior.php no está en verde (ver $S/imoc1-posterior-tras-vuelta.txt)"
[ "$mal" = 0 ] && { echo "VUELTA ATRÁS HECHA Y EN VERDE: producción en 290d5007"; exit 0; }
echo "VUELTA ATRÁS HECHA CON ALGUNA COMPROBACIÓN EN ROJO (arriba): decide el lead"; exit 3
