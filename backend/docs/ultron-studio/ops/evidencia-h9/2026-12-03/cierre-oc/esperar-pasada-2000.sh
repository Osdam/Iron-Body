#!/bin/bash
# SOLO LECTURA. Espera a que pase la pasada programada del monitor de las 20:00 UTC (la primera tras el despliegue de
# b00d21d1, 19:44 UTC) y la comprueba: ERROR desde el despliegue (con la firma del monitor aparte), la línea
# `ultron_studio.monitor` de esa pasada (ok, expected_drift) y el #11 (ocurrencias y última vez: no debe sumar).
C=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203
OBJ=$(date -j -u -f '%Y-%m-%d %H:%M:%S' '2026-12-03 20:02:00' +%s)
while [ "$(date -u +%s)" -lt "$OBJ" ]; do perl -e 'select(undef,undef,undef,15)'; done
{
  echo "== $(date -u '+%H:%M:%S') UTC · pasada de las 20:00 (primera tras el despliegue)"
  ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps "bash -s '2026-12-03 19:44:00'" < "$C/kit-despliegue/errores-desde.sh"
  ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps 'grep "ultron_studio.monitor" /var/www/api/backend/storage/logs/laravel.log | grep "^\[2026-12-03 20:0" | cut -c1-420'
  ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < /Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/general-20261202/incidentes/sonda-incidentes.php 2>&1 | grep -E "#(11|12) \[|altos_o_criticos"
  ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < "$C/sonda-voz-cuerpo.php" 2>&1 | grep -E "^\[F\]"
} > "$C/9-pasada-2000.txt" 2>&1
cat "$C/9-pasada-2000.txt"
