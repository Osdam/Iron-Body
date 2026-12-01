#!/bin/bash
# Centro de Operaciones de ULTRON STUDIO · simulacro de freno (AU-5). Comprobaciones de SOLO LECTURA desde el Mac.
# Uso: bash oc-simulacro-freno.sh echado|suelto "AAAA-MM-DD HH:MM:SS"   (la hora UTC en que se echó el freno)
#   echado: con el freno echado desde la pantalla Operación y el mensaje del propietario ya en la #991:
#           1 freno abierto, al menos 1 entrante, 0 eventos hacia n8n, 0 salientes y 0 llamadas de n8n al asesor
#           (ai/decide, ai/check, ai/commit) desde esa hora.
#   suelto: tras la petición (cuenta A) y la aprobación (cuenta B): 0 frenos abiertos, una petición aprobada por dos
#           personas distintas y oc-posterior.php en verde con pausa=false frenos=0 (lo de antes del simulacro).
# Códigos: 0 en verde · 1 con fallos · 2 mal llamado.
set -u
AQUI=$(cd "$(dirname "$0")" && pwd)
FASE=${1:-}
DESDE=${2:-}
[[ "$FASE" =~ ^(echado|suelto)$ ]] || { echo "fase: echado|suelto"; exit 2; }
[[ "$DESDE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || { echo "la hora: AAAA-MM-DD HH:MM:SS (UTC)"; exit 2; }
mal=0
echo "SIMULACRO DE FRENO · fase $FASE · desde $DESDE UTC · lectura de las $(date -u +%H:%M:%S) UTC"
R=$(ssh -o BatchMode=yes ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data env DESDE='$DESDE' php" < "$AQUI/oc-simulacro-freno.php" 2>&1)
echo "$R"
LL=$(ssh -o BatchMode=yes ironbody-vps "export LC_ALL=C; A=/var/log/nginx/access.log; D=\"[\$(date -u -d '$DESDE' '+%d/%b/%Y:%H:%M:%S')\"; awk -v d=\"\$D\" '\$4 >= d && \$7 ~ /\\/ai\\/(decide|check|commit)/ {n++} END {print n+0}' \$A")
echo "    llamadas de n8n a ai/decide, ai/check o ai/commit desde $DESDE UTC: $LL"
case "$FASE" in
  echado)
    echo "$R" | grep -q '^\[2\] frenos abiertos: 1$' && echo "   ✓ 1 freno abierto" || { echo "   ✗ no hay exactamente 1 freno abierto"; mal=1; }
    echo "$R" | grep -Eq '^\[1\] entrantes: [1-9]' && echo "   ✓ el mensaje del propietario entró en la #991" || { echo "   ✗ no entró ningún mensaje en la #991 desde $DESDE"; mal=1; }
    echo "$R" | grep -q 'eventos hacia n8n: 0 · salientes: 0' && echo "   ✓ 0 eventos hacia n8n y 0 salientes" || { echo "   ✗ hubo eventos hacia n8n o salientes"; mal=1; }
    [ "$LL" = 0 ] && echo "   ✓ 0 llamadas de n8n al asesor" || { echo "   ✗ hubo llamadas de n8n al asesor"; mal=1; }
    ;;
  suelto)
    echo "$R" | grep -q '^\[2\] frenos abiertos: 0$' && echo "   ✓ 0 frenos abiertos" || { echo "   ✗ sigue habiendo frenos abiertos"; mal=1; }
    echo "$R" | grep -q ' approved · .*dos personas distintas' && echo "   ✓ soltado a cuatro ojos (petición aprobada por otra persona)" || { echo "   ✗ no hay una petición aprobada por dos personas distintas"; mal=1; }
    P=$(ssh -o BatchMode=yes ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=false --frenos=0" < "$AQUI/oc-posterior.php" 2>&1)
    echo "$P" | grep -E '✗|frenos abiertos|modo efectivo|conversación 991|RESULTADO' | cut -c1-200
    echo "$P" | grep -q 'RESULTADO: EN VERDE' && echo "   ✓ oc-posterior.php en verde" || { echo "   ✗ oc-posterior.php no está en verde"; mal=1; }
    ;;
esac
[ "$mal" = 0 ] && echo "SIMULACRO ($FASE): EN VERDE" || echo "SIMULACRO ($FASE): CON FALLOS"
exit "$mal"
