#!/usr/bin/env bash
# UNIDAD 7, PASO 2: vigilancia a los 15 minutos del despliegue. SOLO LECTURA (la sonda de ai/check anota 1 intento en su cupo). Toma el estado general, el tráfico por grupo
# de rutas (con las llamadas internas del asesor y sus 429 aparte), las respuestas 4xx una por una, la tabla de
# mensajes con el código desplegado y las sondas de fuera. Deja un resumen en $U7_TMP/u7-vigilancia-resumen.txt.
# Uso (desde el Mac):  U7_TMP=<carpeta temporal> bash u7-vigilancia.sh "<hora del despliegue, UTC: AAAA-MM-DD HH:MM:SS>"
set -u
export LC_ALL=C
DESDE=${1:?hora del despliegue en UTC, entre comillas}
S=${U7_TMP:?pon U7_TMP con una carpeta temporal fuera del repositorio}
AQUI=$(cd "$(dirname "$0")" && pwd -P)
H=$(cd "$AQUI/../.." && pwd -P)
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
PHP="export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php"
{
  echo "VIGILANCIA DE LA UNIDAD 7 · lectura de las $(date -u +%H:%M:%S) UTC · despliegue: $DESDE UTC"
  ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" < "$H/comprobacion-produccion/estado-antes-despues.sh" > "$S/u7-vigilancia.txt" 2>/dev/null
  grep -E "sirve:|workers por estado|production.ERROR|failed_jobs|trabajos en espera|publication-check|llave de prompts|decide ofrecería" "$S/u7-vigilancia.txt" | cut -c1-200
  ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" < "$AQUI/u7-vigilancia-servidor.sh" > "$S/u7-vigilancia-extra.txt" 2>&1
  cut -c1-220 "$S/u7-vigilancia-extra.txt"
  echo "── la lista de planes y el cubo de ai/check, con el código desplegado ──"
  ssh "${O[@]}" ironbody-vps "$PHP" < "$AQUI/u7-posterior.php" > "$S/u7-posterior-vigilancia.txt" 2>&1
  grep -E "marketing_ai_check|ai/check:|RESULTADO|compilador|llaves de llamadas|WhatsApp|colas|precios" "$S/u7-posterior-vigilancia.txt" | cut -c1-220
  echo "── ai/check por nginx y FPM, con el secreto y cuerpo vacío (NB-3): 422 y tope 60 ──"
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /tmp && sudo -u www-data php -- 60" < "$AQUI/u7-sonda-ai-check.php" 2>&1 | cut -c1-220
  echo "── desde fuera ──"
  bash "$AQUI/http.sh" > "$S/u7-http-vigilancia.txt" 2>&1
  d=$(diff <(grep -v '^#' "$S/u7-http-antes.txt" 2>/dev/null) <(grep -v '^#' "$S/u7-http-vigilancia.txt"))
  [ -z "$d" ] && echo "   ✓ las sondas de la API y las dos portadas responden igual que antes del despliegue" || { echo "   ✗ HAY DIFERENCIAS (o falta la lectura de antes) →"; echo "$d" | cut -c1-200; }
  echo "fin de la vigilancia: $(date -u +%H:%M:%S) UTC"
} > "$S/u7-vigilancia-resumen.txt" 2>&1
cat "$S/u7-vigilancia-resumen.txt"
