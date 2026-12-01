#!/bin/bash
# Centro de Operaciones de ULTRON STUDIO · vigilancia de 15 minutos tras el PASO 1 o el PASO 2. SOLO LECTURA (devops,
# 01-12-2026, sobre el patrón de u7-vigilancia.sh): el estado general (errores, 5xx, colas, workers, publicaciones), el
# tráfico por grupo de rutas y las llamadas internas del asesor con sus 429 aparte, y oc-posterior.php con el código
# servido. Se lanza dos veces: a los ~5 minutos (la primera pasada de las dos tareas nuevas, que corren cada 5) y a los 15.
# Deja el resumen en $OC_TMP/oc-vigilancia-<paso>-<hora>.txt.
# Uso (desde el Mac):  OC_REPO=<clon> OC_TMP=<carpeta de las previas> bash oc-vigilancia.sh paso1|paso2 "<hora del despliegue, UTC: AAAA-MM-DD HH:MM:SS>"
set -u
export LC_ALL=C
PASO=${1:?paso1 o paso2}
case "$PASO" in paso1|paso2) ;; *) echo "paso desconocido: $PASO"; exit 2 ;; esac
DESDE=${2:?hora del despliegue en UTC, entre comillas}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "la hora no tiene la forma AAAA-MM-DD HH:MM:SS: $DESDE"; exit 2; }
L=${OC_REPO:?pon OC_REPO con el clon}
S=${OC_TMP:?pon OC_TMP con la carpeta de las previas}
SR=$(cd "$S" 2> /dev/null && pwd -P) || { echo "OC_TMP ($S) no existe: es la carpeta de las previas"; exit 2; }
case "$SR/" in /tmp/*|/private/tmp/*|/private/var/folders/*) echo "OC_TMP ($SR) está en una carpeta que se purga a los 3 días: usa la del LEEME"; exit 2 ;; esac
AQUI=$(cd "$(dirname "$0")" && pwd -P)
SONDAS=ee847434077efd3c359d331cecf885b418f04c6e
CP=backend/docs/ultron-studio/ops/comprobacion-produccion
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
[ -s "$S/oc-previas-paso1.ok" ] || { echo "falta $S/oc-previas-paso1.ok: sin él no se sabe «pausa y freno como antes»"; exit 2; }
read -r _ _ _ ok4 ok5 _ < "$S/oc-previas-paso1.ok"
# Van a una orden remota (php -- --pausa=… --frenos=…): formato estricto ANTES de usarlos, o no se hace nada.
{ [[ "$ok4" =~ ^PAUSA=(true|false)$ ]] && [[ "$ok5" =~ ^FRENOS=[0-9]{1,4}$ ]]; } || { echo "oc-previas-paso1.ok no tiene la forma «PAUSA=true|false FRENOS=<número>» en sus campos 4 y 5: no se hace nada"; exit 2; }
PAUSA=${ok4#PAUSA=}; FRENOS=${ok5#FRENOS=}
R="$S/oc-vigilancia-$PASO-$(date -u +%H%M%S).txt"
{
  echo "VIGILANCIA DEL CENTRO DE OPERACIONES ($PASO) · lectura de las $(date -u +%H:%M:%S) UTC · despliegue: $DESDE UTC"
  git -C "$L" show "$SONDAS:$CP/estado-antes-despues.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" > "$S/oc-vigilancia-estado.txt" 2>/dev/null
  grep -E "sirve:|workers por estado|production.ERROR|failed_jobs|trabajos en espera|publication-check|decide ofrecería" "$S/oc-vigilancia-estado.txt" | cut -c1-200
  grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/oc-vigilancia-estado.txt" && echo "   ✓ 0 errores y 0 respuestas 5xx desde el despliegue" || echo "   ✗ HAY errores o 5xx desde el despliegue: mirarlos (clase y fichero:línea en laravel.log, nunca el mensaje)"
  grep -qE "workers por estado: +14 RUNNING$" "$S/oc-vigilancia-estado.txt" && echo "   ✓ 14 workers en RUNNING" || echo "   ✗ los workers no están 14 en RUNNING (o no se pudo leer)"
  echo "── tráfico desde el despliegue, por grupo de rutas (incluye /api/admin/ultron/operations), y las internas del asesor ──"
  git -C "$L" show "$SONDAS:$CP/unidad-7/u7-vigilancia-servidor.sh" | ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" 2>&1 | cut -c1-220
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; A=/var/log/nginx/access.log; D=\"[\$(date -u -d '$DESDE' '+%d/%b/%Y:%H:%M:%S')\"; awk -v d=\"\$D\" '\$4 >= d && \$7 ~ /^\\/api\\/admin\\/ultron\\/operations/ {n++; if (\$9 ~ /^5/) c++} END {print \"   /api/admin/ultron/operations desde el despliegue: \" n+0 \" peticiones · 5xx: \" c+0}' \$A" 2>&1
  echo "── oc-posterior.php con el código servido (solo lectura; como antes: pausa=$PAUSA frenos=$FRENOS) ──"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php -- --pausa=$PAUSA --frenos=$FRENOS" < "$AQUI/oc-posterior.php" > "$S/oc-vigilancia-posterior.txt" 2>&1
  grep -E '✗|eventos por tipo|aprobaciones:|plaza |modo efectivo|conversación 991|RESULTADO' "$S/oc-vigilancia-posterior.txt" | cut -c1-220
  echo "   (pasadas de las tareas nuevas: no dejan filas si no hay nada que liberar ni el General está activo; un fallo saldría como production.ERROR arriba)"
  echo "fin de la vigilancia: $(date -u +%H:%M:%S) UTC"
} > "$R" 2>&1
cat "$R"
