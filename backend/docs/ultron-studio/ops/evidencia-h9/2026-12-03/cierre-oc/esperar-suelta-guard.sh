#!/bin/bash
# SOLO LECTURA. Espera (cada 30 s, hasta 60 min) a que el propietario suelte desde el CRM el freno de voz
# guard_violation del 03-12 17:11:52 UTC (c95bed5b, incidente #12) y lo deja escrito con el estado de todos los frenos.
C=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203
P=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/voz-20261203/sonda-voz-estado-1905.php
FIN=$(( $(date -u +%s) + 3600 ))
while [ "$(date -u +%s)" -lt "$FIN" ]; do
  S=$(ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < "$P" 2>&1)
  if printf '%s\n' "$S" | grep -q 'guard_violation  abierto 2026-12-03T17:11:52+00:00 · suelto true'; then
    { echo "== $(date -u '+%H:%M:%S') UTC · freno guard_violation SUELTO"; printf '%s\n' "$S"; } | tee "$C/12-suelta-guard.txt"
    exit 0
  fi
  perl -e 'select(undef,undef,undef,30)'
done
echo "== $(date -u '+%H:%M:%S') UTC · en 60 min no se soltó el freno guard_violation" | tee "$C/12-suelta-guard.txt"
exit 1
