#!/bin/bash
# Batería completa del árbol de integración del cierre del Centro de Operaciones (03-12-2026), en CUATRO procesos
# (en uno solo se agotan los 2 GB): Unit, Marketing, UltronStudio y el resto. Usa bin/suite (archiva junit y log y
# compara con la línea base). Solo lee el árbol; escribe sus salidas en el directorio de este guion.
# Uso: bash bateria.sh <etiqueta>
set -u
ARBOL=/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/oc-cierre-0312/backend
OUT=$(cd "$(dirname "$0")" && pwd)
ETQ=${1:-integracion}
cd "$ARBOL" || exit 2
export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
export MEM=2G
RESTO=$( { echo tests/Concurrency; ls -d tests/Feature/* | grep -v -E '^tests/Feature/(Marketing|UltronStudio)$'; } | tr '\n' ' ')
echo "resto: $(echo $RESTO | wc -w | tr -d ' ') rutas" > "$OUT/bateria-$ETQ-resto.txt"
date -u '+inicio %H:%M:%S UTC' > "$OUT/bateria-$ETQ-inicio.txt"
nice -n 10 bash bin/suite tests/Unit > "$OUT/bateria-$ETQ-Unit.txt" 2>&1 &
P1=$!
nice -n 10 bash bin/suite tests/Feature/Marketing > "$OUT/bateria-$ETQ-Marketing.txt" 2>&1 &
P2=$!
nice -n 10 bash bin/suite tests/Feature/UltronStudio > "$OUT/bateria-$ETQ-UltronStudio.txt" 2>&1 &
P3=$!
# shellcheck disable=SC2086
nice -n 10 bash bin/suite $RESTO >> "$OUT/bateria-$ETQ-resto.txt" 2>&1 &
P4=$!
wait $P1; R1=$?
wait $P2; R2=$?
wait $P3; R3=$?
wait $P4; R4=$?
date -u '+fin %H:%M:%S UTC' >> "$OUT/bateria-$ETQ-inicio.txt"
echo "códigos: Unit=$R1 Marketing=$R2 UltronStudio=$R3 resto=$R4" | tee -a "$OUT/bateria-$ETQ-inicio.txt"
for f in Unit Marketing UltronStudio resto; do
  echo "== $f: $(grep -E '^(OK|Tests:)|sin fallos|FALLOS|fallos nuevos' "$OUT/bateria-$ETQ-$f.txt" | tail -3 | tr '\n' ' ')"
done | tee -a "$OUT/bateria-$ETQ-inicio.txt"
