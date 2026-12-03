#!/bin/bash
# SOLO LECTURA. Supervisión de 15 minutos del General reanudado el 03-12-2026 a las 20:40:04 UTC (por #27, evento 13).
# Lecturas a T+5, T+10 y T+15: la sonda de supervisión (cuenta desde la reanudación), errores/5xx/workers/colas desde la
# reanudación (estado-antes-despues.sh de ee847434) y el sello de versión y paquete de cada turno nuevo. Después, la pasada
# del monitor de las 21:00 (la primera con el General activo, no en pausa): programador, ERROR/WARNING, #11 y lista previa.
C=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203
R=/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/oc-cierre-0312
DESDE='2026-12-03 20:40:04'
O=(-o BatchMode=yes -o ConnectTimeout=20)
esperar() { local t; t=$(date -j -u -f '%Y-%m-%d %H:%M:%S' "$1" +%s); while [ "$(date -u +%s)" -lt "$t" ]; do perl -e 'select(undef,undef,undef,10)'; done; }
lectura() { # <etiqueta>
  {
    echo "== $1 · $(date -u '+%H:%M:%S') UTC"
    ssh "${O[@]}" ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < "$C/sonda-supervision-reanudacion.php" 2>&1
    git -C "$R" show ee847434:backend/docs/ultron-studio/ops/comprobacion-produccion/estado-antes-despues.sh | ssh "${O[@]}" ironbody-vps "bash -s '$DESDE'" 2>/dev/null | head -14
    ssh "${O[@]}" ironbody-vps "cd /var/www/api/backend && sudo -u www-data env DESDE='$DESDE' php" < "$C/sonda-sello-turnos.php" 2>&1
  } > "$C/21-supervision-$1.txt" 2>&1
}
esperar '2026-12-03 20:45:10'; lectura T5
esperar '2026-12-03 20:50:10'; lectura T10
esperar '2026-12-03 20:55:10'; lectura T15
esperar '2026-12-03 21:01:40'
{
  echo "== pasada de las 21:00 con el General activo · $(date -u '+%H:%M:%S') UTC"
  ssh "${O[@]}" ironbody-vps 'grep "ultron-studio:monitor\]" /var/www/api/backend/storage/logs/schedule.log | grep "2026-12-03 21:0" | cut -c1-110; grep "production.WARNING: ultron_studio.monitor" /var/www/api/backend/storage/logs/laravel.log | grep "^\[2026-12-03 21:0" | cut -c1-160'
  ssh "${O[@]}" ironbody-vps "bash -s '2026-12-03 19:44:00'" < "$C/kit-despliegue/errores-desde.sh"
  ssh "${O[@]}" ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < /Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/general-20261202/incidentes/sonda-incidentes.php 2>&1 | grep -E "#(9|11|12) \[|altos_o_criticos"
  ssh "${O[@]}" ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < /Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/general-20261203/permisos/diag-readiness.php 2>&1 | grep -E "^ITEM|^READY"
} > "$C/22-pasada-2100-general-activo.txt" 2>&1
for f in T5 T10 T15; do echo "--- $f"; grep -E "^\[0\]|modo efectivo|^\[4\] contadores|presupuesto:|guarda|^\[5\]|sello de los|^\[6\]|^\[7\]|trabajos fallidos|^\[8\]|^\[9\]|workers por estado|production.ERROR desde|failed_jobs|en espera|^\[2\] con sello" "$C/21-supervision-$f.txt" | cut -c1-200; done
cat "$C/22-pasada-2100-general-activo.txt" | cut -c1-200
