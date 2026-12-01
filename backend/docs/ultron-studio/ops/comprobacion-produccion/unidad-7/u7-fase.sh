#!/usr/bin/env bash
# UNIDAD 7, PASO 2 (la clave y la ruta de ai/check): las lecturas de ANTES y de DESPUÉS del despliegue. TODO de SOLO
# LECTURA, salvo la sonda de ai/check, que anota 1 intento en su cupo (u7-sonda-ai-check.php dice por qué no tiene
# efectos). No despliega, no envía mensajes, no llama a ningún proveedor y no concede permisos. Sin migraciones: el
# respaldo es el del propio guion de despliegue (código, cachés y declaraciones) más la copia completa diaria.
# Uso (desde el Mac):  U7_TMP=<carpeta temporal fuera del repositorio> bash u7-fase.sh antes|despues "<desde, UTC>"
#   «desde» = la hora del paso 1 (antes) o la de este despliegue (despues), para contar errores. Sin ella, U7_DESDE.
set -u
export LC_ALL=C
F=${1:?antes o despues}
case "$F" in antes) TOPE=120 ;; despues) TOPE=60 ;; *) echo "fase desconocida: $F"; exit 2 ;; esac
DESDE=${2:-${U7_DESDE:-}}
RE_DESDE='^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$'
[[ "$DESDE" =~ $RE_DESDE ]] || { echo "falta «desde» (AAAA-MM-DD HH:MM:SS, UTC): la hora del paso 1 en «antes», la de este despliegue en «despues»"; exit 2; }
S=${U7_TMP:?pon U7_TMP con una carpeta temporal fuera del repositorio}
AQUI=$(cd "$(dirname "$0")" && pwd -P)
H=$(cd "$AQUI/../.." && pwd -P)
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
PSQL="export LC_ALL=C; cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=30000' psql -X -Atq -d ironbody -f -"
PHP="export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php"
echo "######## unidad 7, paso 2 · fase «$F» · $(date -u +%H:%M:%S) UTC · errores contados desde $DESDE UTC"

ssh "${O[@]}" ironbody-vps "$PSQL" < "$AQUI/bd-estado.sql" > "$S/u7-bd-$F.txt" 2> "$S/u7-bd-$F.err"
echo "[BASE DE DATOS Y HUELLAS] errores: $(wc -c < "$S/u7-bd-$F.err" | tr -d ' ') bytes"; grep -E "^servidor|^sesiones|^esperas|^filas|^HUELLA|^migraciones" "$S/u7-bd-$F.txt" | sed 's/^/   /' | cut -c1-220

ssh "${O[@]}" ironbody-vps "$PHP" < "$AQUI/u7-posterior.php" > "$S/u7-posterior-$F.txt" 2>&1
echo "[EL CUBO DE ai/check Y LA LISTA DE PLANES, con el código que sirve producción]"; grep -E "marketing_ai_check|ai/check:|limitador|rutas registradas|RESULTADO|compilador|llaves de llamadas|voz:|precios" "$S/u7-posterior-$F.txt" | sed 's/^ */   /' | cut -c1-220

ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php artisan route:list -v --path=internal/marketing/ai/check 2>&1 | grep -E 'ai/check|throttle|automation.internal' | sed 's/^ */   /' | cut -c1-170" > "$S/u7-ruta-$F.txt" 2>&1
echo "[route:list -v de ai/check]"; cat "$S/u7-ruta-$F.txt"

ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /tmp && sudo -u www-data php -- $TOPE" < "$AQUI/u7-sonda-ai-check.php" > "$S/u7-sonda-ai-check-$F.txt" 2>&1
echo "[ai/check POR nginx Y FPM, con el secreto y cuerpo vacío: 422 y tope $TOPE (NB-3)]"; cut -c1-210 "$S/u7-sonda-ai-check-$F.txt"

ssh "${O[@]}" ironbody-vps "$PHP" < "$AQUI/pagos.php" > "$S/u7-pagos-$F.txt" 2>&1
echo "[PAGOS, PRECIOS, WOMPI, FACTUS]"; grep -E "v2_enabled|suma de precios|cobros de hoy por estado|facturas electrónicas por estado|rutas registradas" "$S/u7-pagos-$F.txt" | sed 's/^/   /' | cut -c1-220

bash "$AQUI/http.sh" > "$S/u7-http-$F.txt" 2>&1
echo "[HTTP DESDE FUERA]"; grep -v '^#' "$S/u7-http-$F.txt" | cut -c1-170

ssh "${O[@]}" ironbody-vps "$PHP" < "$H/comprobacion-produccion/sonda-paquete-y-oferta.php" > "$S/u7-paquete-$F.txt" 2>/dev/null
echo "[LEGACY, STUDIO Y PUBLICACIONES]"; grep -E "CANARIA|cliente real|^\[3\]|versiones por estado" "$S/u7-paquete-$F.txt" | cut -c1-200 | sed 's/^ */   /'

ssh "${O[@]}" ironbody-vps "$PHP" < "$H/comprobacion-produccion/sonda-puertas-internas-autorizadas.php" > "$S/u7-puertas-$F.txt" 2>&1
echo "[LAS PUERTAS INTERNAS QUE USA n8n]"; grep -E "CON el secreto|RESULTADO" "$S/u7-puertas-$F.txt" | cut -c1-210

ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" < "$H/comprobacion-produccion/estado-antes-despues.sh" > "$S/u7-estado-$F.txt" 2>/dev/null
echo "[ESTADO GENERAL]"; grep -E "sirve:|workers por estado|production.ERROR|failed_jobs|trabajos en espera|publication-check|decide ofrecería" "$S/u7-estado-$F.txt" | cut -c1-190 | sed 's/^ */   /'

if [ "$F" = despues ]; then
  ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php artisan auth:coverage --unmapped 2>&1 | tail -4 | cut -c1-200" > "$S/u7-cobertura-despues.txt" 2>&1
  echo "[auth:coverage --unmapped: tiene que salir vacío]"; sed 's/^/   /' "$S/u7-cobertura-despues.txt"
  echo "[COMPARACIONES ANTES/DESPUÉS]"
  for p in bd pagos http paquete; do
    quita='^#|^20[0-9]{2}-|^\[0\]|^servidor:|^sesiones:|^esperas|^bloqueos|^tamaño|última factura|cobros registrados hoy|cobros de hoy por estado|facturas electrónicas por estado|trabajos en espera'
    d=$(diff <(grep -vE "$quita" "$S/u7-$p-antes.txt") <(grep -vE "$quita" "$S/u7-$p-despues.txt"))
    [ -z "$d" ] && echo "   ✓ $p: igual antes y después" || { echo "   ✗ $p: HAY DIFERENCIAS →"; echo "$d" | sed 's/^/      /' | cut -c1-220; }
  done
  echo "   · lo que SÍ tiene que cambiar: en u7-posterior, la clave pasa de NULL a 60 y ai/check pasa a throttle:internal-marketing-ai-check;"
  echo "     la sonda de ai/check pasa del tope 120 al 60. El limitador ya estaba registrado antes (paso 1): «sí» en las dos lecturas."
  echo "     La tabla de mensajes NO cambia en el paso 2 («antes 15 de 15» en las dos lecturas: la regla de agradecer entró con el paso 1"
  echo "     y solo toca la rama del compilador 9, no la histórica que mide esta tabla):"
  grep -E "RESULTADO" "$S/u7-posterior-antes.txt" "$S/u7-posterior-despues.txt" 2>/dev/null | sed 's#.*/u7-posterior-##; s/^/     /' | cut -c1-170
fi
echo "######## fin de la fase «$F» · $(date -u +%H:%M:%S) UTC"
