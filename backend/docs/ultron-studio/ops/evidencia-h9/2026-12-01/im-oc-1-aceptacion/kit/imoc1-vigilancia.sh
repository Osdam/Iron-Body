#!/bin/bash
# IM-OC-1 · vigilancia tras el despliegue (a los ~5 y a los 15 minutos). SOLO LECTURA. Las mismas sondas que la vigilancia
# del Centro de Operaciones (comprobacion-produccion de ee847434: estado-antes-despues.sh y unidad-7/u7-vigilancia-servidor.sh)
# y oc-posterior.php con el estado aceptado (pausa=false, frenos=0). Deja el resumen en $IMOC1_TMP/imoc1-vigilancia-<hora>.txt.
# Uso: bash imoc1-vigilancia.sh "<hora del despliegue, UTC: AAAA-MM-DD HH:MM:SS>"
set -u
export LC_ALL=C
DESDE=${1:-}
[[ "$DESDE" =~ ^20[0-9]{2}-[01][0-9]-[0-3][0-9]\ [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$ ]] || { echo "uso: bash imoc1-vigilancia.sh \"AAAA-MM-DD HH:MM:SS\" (UTC)"; exit 2; }
S=${IMOC1_TMP:-/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/im-oc-1-20261201/despliegue-tmp}
L=${IMOC1_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/ultron-ops-main}
AQUI=$(cd "$(dirname "$0")" && pwd -P)
SONDAS=ee847434077efd3c359d331cecf885b418f04c6e
CP=backend/docs/ultron-studio/ops/comprobacion-produccion
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
R="$S/imoc1-vigilancia-$(date -u +%H%M%S).txt"
{
  echo "VIGILANCIA DE IM-OC-1 · lectura de las $(date -u +%H:%M:%S) UTC · despliegue: $DESDE UTC"
  git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/imoc1-vigilancia-estado.txt" 2>/dev/null
  grep -E "sirve:|workers por estado|production.ERROR|failed_jobs|trabajos en espera|publication-check|decide ofrecería" "$S/imoc1-vigilancia-estado.txt" | cut -c1-200
  grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/imoc1-vigilancia-estado.txt" && echo "   ✓ 0 errores y 0 respuestas 5xx desde el despliegue" || echo "   ✗ HAY errores o 5xx desde el despliegue: mirarlos (clase y fichero:línea, nunca el mensaje)"
  grep -qE "workers por estado: +14 RUNNING$" "$S/imoc1-vigilancia-estado.txt" && echo "   ✓ 14 workers en RUNNING" || echo "   ✗ los workers no están 14 en RUNNING (o no se pudo leer)"
  echo "── tráfico desde el despliegue y las llamadas internas del asesor ──"
  git -C "$L" show "$SONDAS:$CP/unidad-7/u7-vigilancia-servidor.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" 2>&1 | cut -c1-220
  echo "── oc-posterior.php (solo lectura; el estado aceptado del Centro de Operaciones: pausa=false frenos=0) ──"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" > "$S/imoc1-vigilancia-posterior.txt" 2>&1
  grep -E '✗|frenos abiertos|modo efectivo|conversación 991|RESULTADO' "$S/imoc1-vigilancia-posterior.txt" | cut -c1-220
  echo "fin de la vigilancia: $(date -u +%H:%M:%S) UTC"
} > "$R" 2>&1
cat "$R"
grep -q '✗' "$R" && exit 1
exit 0
