#!/bin/bash
# MEDICIÓN FORMAL DE ACEPTACIÓN DE PT-17 · compilador 9, revisión .7 · preparada el 28-11-2026 (lead).
# GASTA API del laboratorio de producción, hasta US$ 2,00 (decisión 4 del propietario del 28-11-2026). No cambia ningún
# tope. No aprueba, no da veredictos y NO publica ninguna versión. El laboratorio no envía WhatsApp.
#
# Antes de lanzar, el lead tiene que haber comprobado EN LA BASE (solo lectura) que la versión es nueva y que la aprobó la
# cuenta 38, y que producción sirve la revisión .7. Este guion exige además AUTORIZADO_PT17=si.
#
# Uso (desde el Mac):
#   AUTORIZADO_PT17=si PT17_VERSION=<uuid de la versión nueva> bash medir-pt17-c9.sh <carpeta temporal fuera del repositorio>
# Después: la lectura del día (solo lectura) y aceptacion-c9.py y aceptacion-pt17.py sobre los casos.
set -u
export LC_ALL=C
[ "${AUTORIZADO_PT17:-}" = "si" ] || { echo "falta AUTORIZADO_PT17=si: no se lanza nada"; exit 2; }
[[ "${PT17_VERSION:-}" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || { echo "falta PT17_VERSION=<uuid de la versión que se mide>: no se lanza nada"; exit 2; }
export PT17_VERSION
T=${1:?carpeta temporal fuera del repositorio}
[ -d "$T" ] || { echo "la carpeta temporal no existe: $T"; exit 2; }
AQUI=$(cd "$(dirname "$0")" && pwd -P)
U=$(cd "$AQUI/.." && pwd -P)
# El contrato que se mide: compilador 9, revisión .7. La versión de instrucciones sale del código del commit desplegado
# (StudioLabEngineFlow::promptVersion()); el paquete es el del compilador 9 para «profesional · 200».
export PT17_PROMPTS="${PT17_PROMPTS:-motor-S3-c9-2026-11-25.7}"
export PT17_HUELLA="${PT17_HUELLA:-863bc1f617e179a7cd41201ac0cd44cd7b3e7beb1c40eead9d11e3c902ea9505}"
export PT17_GASTO_MAX_MICROS=2000000
OUT="$T/medicion-pt17-c9-7-lanzador.txt"
{
  echo "inicio: $(date -u +%H:%M:%S) UTC · día de Bogotá $(TZ=America/Bogota date +%d-%m-%Y) · versión ${PT17_VERSION:0:8} · instrucciones $PT17_PROMPTS · paquete ${PT17_HUELLA:0:12}…"
  SESION_TECNICA_DIR="$T" bash "$U/sesion-tecnica.sh" abrir 2>&1 | cut -c1-200
  if [ -s "$T/.sesion-tecnica.json" ]; then
    node "$AQUI/medir-pt17-c9.cjs" "$T/.sesion-tecnica.json" "$T/llaves-pt17-c9-7.json" 2>&1
    echo "código del lanzador: $?"
  else
    echo "no hay sesión técnica: no se lanza nada"
  fi
  SESION_TECNICA_DIR="$T" bash "$U/sesion-tecnica.sh" cerrar 2>&1 | cut -c1-200
  echo "fin: $(date -u +%H:%M:%S) UTC"
} > "$OUT" 2>&1
grep -E "^inicio|^fin|DETENIDO|código del lanzador|comprobación previa|TERMINADO|gasto de la medición|MEDICIÓN" "$OUT" | cut -c1-240
echo "salida completa: $OUT"
