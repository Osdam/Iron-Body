#!/usr/bin/env bash
# Corre una batería con nice, memory_limit=2G y JUnit (para los nombres de los rojos).
# Uso: bateria.sh <nombre> <fichero con la lista de rutas, o directorios>...
set -uo pipefail
NOMBRE="$1"; shift
B=/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/pt17-puerta2-c8/Iron-Body/backend
OUT=/private/tmp/claude-501/-Users-alejodev-Documents-Dev-IRON-BODY-Iron-Body-Crm/f97300da-2eb3-4c26-8be8-cf5c85f99353/scratchpad/revfinal/baterias
mkdir -p "$OUT"
cd "$B" || exit 2
RUTAS=()
for a in "$@"; do
  if [ -f "$a" ] && [[ "$a" == *.txt ]]; then
    while IFS= read -r l; do [ -n "$l" ] && RUTAS+=("$l"); done < "$a"
  else
    RUTAS+=("$a")
  fi
done
INICIO=$(date -u +%Y-%m-%dT%H:%M:%SZ)
echo "[$NOMBRE] inicio $INICIO · HEAD $(git rev-parse --short HEAD) · ${#RUTAS[@]} rutas" > "$OUT/$NOMBRE.txt"
caffeinate -i nice -n 10 php -d memory_limit=2G vendor/bin/phpunit --no-progress --log-junit "$OUT/$NOMBRE.xml" "${RUTAS[@]}" >> "$OUT/$NOMBRE.txt" 2>&1
ESTADO=$?
echo "[$NOMBRE] fin $(date -u +%Y-%m-%dT%H:%M:%SZ) · código $ESTADO" >> "$OUT/$NOMBRE.txt"
# Los rojos, por nombre (fallos y errores), desde el JUnit.
python3 -I - "$OUT/$NOMBRE.xml" > "$OUT/$NOMBRE-rojos.txt" <<'PY'
import sys, xml.etree.ElementTree as ET
try:
    raiz = ET.parse(sys.argv[1]).getroot()
except Exception as e:
    print('sin JUnit:', e); sys.exit(0)
n = 0
for tc in raiz.iter('testcase'):
    for tipo in ('failure', 'error'):
        if tc.find(tipo) is not None:
            n += 1
            print(f"{tipo}: {tc.get('class')}::{tc.get('name')}")
print(f'TOTAL ROJOS: {n}')
PY
exit $ESTADO
