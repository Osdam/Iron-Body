#!/bin/bash
# SOLO LECTURA. En el servidor: cuenta los production.ERROR de laravel.log desde una hora UTC y separa los que tienen la
# firma EXACTA del ERROR del monitor del H7 (la exclusión estrecha que aprobó el propietario el 03-12-2026, P2). Imprime
# hasta 5 de los OTROS (los primeros 160 caracteres) para verlos. No escribe nada.
# Uso: ssh ironbody-vps "bash -s '<AAAA-MM-DD HH:MM:SS>'" < errores-desde.sh
export LC_ALL=C
D="$1"
F=/var/www/api/backend/storage/logs/laravel.log
FIRMA="production.ERROR: Scheduled command ['/usr/bin/php8.3' 'artisan' ultron-studio:monitor] failed with exit code [1]."
LINEAS=$(awk -v d="[$D" 'substr($0, 1, 1) == "[" && substr($0, 1, 20) >= d' "$F" | grep -F '] production.ERROR:')
if [ -z "$LINEAS" ]; then
  T=0; K=0
else
  T=$(printf '%s\n' "$LINEAS" | grep -c .)
  K=$(printf '%s\n' "$LINEAS" | grep -c -F "$FIRMA")
fi
echo "errores desde $D UTC: total $T · del monitor (firma exacta) $K · otros $((T - K))"
[ "$K" -gt 0 ] && printf '%s\n' "$LINEAS" | grep -F "$FIRMA" | cut -c1-21 | tr '\n' ' ' | sed 's/^/horas del monitor: /' && echo
[ $((T - K)) -gt 0 ] && printf '%s\n' "$LINEAS" | grep -v -F "$FIRMA" | cut -c1-160 | head -5 | sed 's/^/otro: /'
exit 0
