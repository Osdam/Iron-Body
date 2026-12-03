#!/bin/bash
# SOLO LECTURA. Espera (cada 20 s, hasta 45 min) a que el propietario reanude el General desde el CRM (paused=false con el
# General en vigor) y en cuanto lo ve hace la primera lectura de la supervisión (T0) con la sonda de la reanudación.
C=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203
FIN=$(( $(date -u +%s) + 2700 ))
while [ "$(date -u +%s)" -lt "$FIN" ]; do
  S=$(ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < "$C/sonda-supervision-reanudacion.php" 2>&1)
  if printf '%s\n' "$S" | head -1 | grep -q 'pausado: no · cuenta desde la REANUDACIÓN'; then
    { echo "== $(date -u '+%H:%M:%S') UTC · GENERAL REANUDADO (T0 de la supervisión)"; printf '%s\n' "$S"; } > "$C/18-supervision-T0.txt"
    head -3 "$C/18-supervision-T0.txt"
    exit 0
  fi
  perl -e 'select(undef,undef,undef,20)'
done
echo "== $(date -u '+%H:%M:%S') UTC · en 45 min no se reanudó el General"
exit 1
