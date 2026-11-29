#!/bin/bash
# MEDICIÓN DE ACEPTACIÓN DE PT-17 · compilador 8 · preparada el 24-11-2026 para medir la v5 (lead). La del compilador 7
# se hizo el 24-11 con la v4: esta usa llaves y salida propias y no reutiliza nada de aquella.
# GASTA API del laboratorio de producción (unos US$ 0,78 esperados; con la simulación de la puerta de publicar, unos
# US$ 0,86 el día; tope diario US$ 2,00, que el lanzador comprueba antes de CADA ejecución y nunca supera). Por eso NO
# se ejecuta sin la autorización del propietario de ese día (paso H4): exige AUTORIZADO_PT17=si. No aprueba, no da
# veredictos y NO publica la versión 5.
#
# Qué hace: abre la sesión de la cuenta técnica (25 minutos como mucho), lanza medir-pt17.cjs con la versión, el
# compilador y la huella esperados (si producción no tiene exactamente ese paquete, el lanzador se DETIENE sin gastar) y
# CIERRA la sesión pase lo que pase. Las llaves de idempotencia son NUEVAS (fichero propio, por compilador). Los
# umbrales de aceptación no cambian (aceptacion-pt17.py los aplica después, sin llamar a nada).
#
# La huella es la de N1 en la especificación de la puerta 2: la v5 (profesional · 200) con el compilador 8, la misma en
# PHP y en Node, y la afirma UltronPromptCompiler8Test.
#
# Uso (desde el Mac):  AUTORIZADO_PT17=si PT17_VERSION=<uuid de la v5> bash medir-pt17.sh <carpeta temporal fuera del repositorio>
# Después:             la lectura del día (laboratorio-lectura-del-dia.sql) y aceptacion-pt17.py con
#                      <casos.jsonl> $PT17_VERSION $PT17_HUELLA 8
set -u
export LC_ALL=C
[ "${AUTORIZADO_PT17:-}" = "si" ] || { echo "falta AUTORIZADO_PT17=si (la autorización del propietario para medir hoy): no se lanza nada"; exit 2; }
[[ "${PT17_VERSION:-}" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || { echo "falta PT17_VERSION=<uuid de la versión que se mide>: no se lanza nada"; exit 2; }
export PT17_VERSION
T=${1:?carpeta temporal fuera del repositorio}
[ -d "$T" ] || { echo "la carpeta temporal no existe: $T"; exit 2; }
AQUI=$(cd "$(dirname "$0")" && pwd -P)
U=$(cd "$AQUI/.." && pwd -P)
# El tope diario autorizado para el día (micro-US$). Por defecto, US$ 2,00; el 24-11-2026, US$ 2,70 (AUT-PT17-HOY).
export PT17_TOPE_DIA_MICROS="${PT17_TOPE_DIA_MICROS:-2000000}"
export PT17_COMPILADOR=8
export PT17_HUELLA=8200e50e3da7f6fe7cfb0e21d1d93705d8eb824fb5e1cb7887ee3c2e557d3caa
OUT="$T/medicion-pt17-c${PT17_COMPILADOR}-lanzador.txt"
{
  echo "inicio: $(date -u +%H:%M:%S) UTC · día de Bogotá $(TZ=America/Bogota date +%d-%m-%Y) · versión ${PT17_VERSION:0:8} · compilador $PT17_COMPILADOR · huella ${PT17_HUELLA:0:12}…"
  SESION_TECNICA_DIR="$T" bash "$U/sesion-tecnica.sh" abrir 2>&1 | cut -c1-200
  if [ -s "$T/.sesion-tecnica.json" ]; then
    node "$AQUI/medir-pt17.cjs" "$T/.sesion-tecnica.json" "$T/llaves-pt17-c${PT17_COMPILADOR}.json" 2>&1
    echo "código del lanzador: $?"
  else
    echo "no hay sesión técnica: no se lanza nada"
  fi
  SESION_TECNICA_DIR="$T" bash "$U/sesion-tecnica.sh" cerrar 2>&1 | cut -c1-200
  echo "fin: $(date -u +%H:%M:%S) UTC"
} > "$OUT" 2>&1
grep -E "^inicio|^fin|DETENIDO|código del lanzador|estimación|terminó|TOTAL|gastado|quedan" "$OUT" | cut -c1-220
echo "salida completa: $OUT"
