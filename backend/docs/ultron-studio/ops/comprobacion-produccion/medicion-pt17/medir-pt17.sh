#!/bin/bash
# MEDICIÓN DE ACEPTACIÓN DE PT-17 · compilador 7 · preparada el 23-11-2026 para el martes 24-11-2026 (lead).
# GASTA API del laboratorio de producción (unos US$ 0,81 esperados; tope diario US$ 2,00, que el lanzador comprueba
# antes de CADA ejecución y nunca supera). Por eso NO se ejecuta sin la autorización del propietario de ese día:
# exige AUTORIZADO_PT17=si. No aprueba, no da veredictos y NO publica la versión 4.
#
# Qué hace: abre la sesión de la cuenta técnica (25 minutos como mucho), lanza medir-pt17.cjs con el compilador y la
# huella esperados (si producción no tiene exactamente ese paquete, el lanzador se DETIENE sin gastar) y CIERRA la
# sesión pase lo que pase. Las llaves de idempotencia son NUEVAS (fichero propio): no reutiliza las de la medición del
# compilador 6. Los umbrales de aceptación no cambian (aceptacion-pt17.py los aplica después, sin llamar a nada).
#
# Uso (desde el Mac):  AUTORIZADO_PT17=si bash medir-pt17.sh <carpeta temporal fuera del repositorio>
# Después:             la lectura del día (laboratorio-lectura-del-dia.sql) y aceptacion-pt17.py con
#                      <casos.jsonl> 640421de-6484-4ffa-9ae5-7799068f2f29 $PT17_HUELLA 7
set -u
export LC_ALL=C
[ "${AUTORIZADO_PT17:-}" = "si" ] || { echo "falta AUTORIZADO_PT17=si (la autorización del propietario para medir hoy): no se lanza nada"; exit 2; }
T=${1:?carpeta temporal fuera del repositorio}
[ -d "$T" ] || { echo "la carpeta temporal no existe: $T"; exit 2; }
AQUI=$(cd "$(dirname "$0")" && pwd -P)
U=$(cd "$AQUI/.." && pwd -P)
export PT17_COMPILADOR=7
export PT17_HUELLA=200019e4a89013b9502007622c6d62965bb3178e1359efadb7d79c6193113631
OUT="$T/medicion-pt17-c7-lanzador.txt"
{
  echo "inicio: $(date -u +%H:%M:%S) UTC · día de Bogotá $(TZ=America/Bogota date +%d-%m-%Y) · compilador $PT17_COMPILADOR · huella ${PT17_HUELLA:0:12}…"
  SESION_TECNICA_DIR="$T" bash "$U/sesion-tecnica.sh" abrir 2>&1 | cut -c1-200
  if [ -s "$T/.sesion-tecnica.json" ]; then
    node "$AQUI/medir-pt17.cjs" "$T/.sesion-tecnica.json" "$T/llaves-pt17-c7.json" 2>&1
    echo "código del lanzador: $?"
  else
    echo "no hay sesión técnica: no se lanza nada"
  fi
  SESION_TECNICA_DIR="$T" bash "$U/sesion-tecnica.sh" cerrar 2>&1 | cut -c1-200
  echo "fin: $(date -u +%H:%M:%S) UTC"
} > "$OUT" 2>&1
grep -E "^inicio|^fin|DETENIDO|código del lanzador|estimación|terminó|TOTAL|gastado|quedan" "$OUT" | cut -c1-220
echo "salida completa: $OUT"
