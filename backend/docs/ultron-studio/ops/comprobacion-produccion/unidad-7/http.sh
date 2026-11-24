#!/usr/bin/env bash
# SOLO LECTURA. Sondas HTTP desde fuera, SIN credenciales y sin datos, antes y después de la unidad 6: la API responde
# con los mismos códigos en planes, pagos, Wompi, WhatsApp, voz y salud, y el CRM y la web siguen sirviendo el mismo
# paquete. Las líneas no llevan hora para poder comparar la salida de antes con la de después con diff.
# Uso: bash u6-http.sh
set -u
API=https://api.ironbodyneiva.cloud
sonda() { # <método> <ruta> <qué es>
  c=$(curl -s -o /dev/null -m 20 -w '%{http_code}' -X "$1" -H 'Accept: application/json' "$API$2" 2>/dev/null)
  aviso=""
  if [ "${c:0:1}" = "5" ] || [ "$c" = "000" ] || [ -z "$c" ]; then aviso="  ✗ FALLO DEL SERVIDOR O SIN RESPUESTA"; fi
  echo "   $(printf '%-5s' "$1") $2 ($3) → $c$aviso"
}
echo "# tomada a las $(date -u +%H:%M:%S) UTC"
echo "── la API, sin credenciales, desde fuera ──"
sonda GET  /up "salud de la aplicación"
sonda GET  /api/admin/plans/stats "resumen de planes del CRM, sin sesión"
sonda GET  /api/plans/features "funciones de los planes, sin sesión"
sonda PUT  /api/plans/1 "editar un plan, sin sesión y sin datos"
sonda POST /api/plans "crear un plan, sin sesión y sin datos"
sonda POST /api/plans/1/reactivate "reactivar un plan, sin sesión"
sonda GET  /api/payments "cobros del CRM, sin sesión"
sonda POST /api/payments "registrar un cobro, sin sesión y sin datos"
sonda GET  /api/payments/wompi/config "pagos en línea, sin sesión de socio"
sonda GET  /api/webhooks/meta "verificación de Meta, sin parámetros"
sonda GET  /api/admin/voice/status "estado de la voz, sin sesión"
echo "── el CRM y la web (la portada y el nombre de su paquete principal) ──"
for h in ironbodyneiva.cloud web.ironbodyneiva.cloud; do
  t=$(curl -s -m 20 -w '\n%{http_code}' "https://$h/" 2>/dev/null)
  c=$(printf '%s' "$t" | tail -1)
  p=$(printf '%s' "$t" | grep -oE 'main-[A-Z0-9a-z]+\.js' | sort -u | head -1)
  echo "   https://$h/ → $c · paquete: ${p:--} · huella de la portada: $(printf '%s' "$t" | sed '$d' | shasum -a 256 | cut -c1-12)"
done
