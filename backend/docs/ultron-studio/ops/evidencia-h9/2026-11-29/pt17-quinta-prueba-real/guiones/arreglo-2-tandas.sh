#!/bin/bash
# Tandas de regresión del arreglo 2 (etiqueta strategy_goal), UNA cada vez, en el árbol de la rama.
set -u
export LC_ALL=C
S=$1
cd ~/Documents/Dev/IRON_BODY/_worktrees/pt17-contrato-inicial/Iron-Body/backend || exit 1
R="python3 -I storage/test-results/pt17-coherencia-comercial-20261125/run-tests.py --no-logging"
correr() { local n=$1; shift; echo "######## $n · empieza $(date -u +%H:%M:%S) UTC · $# fichero(s)" > "$S/arreglo-2-$n.txt"; $R "$@" >> "$S/arreglo-2-$n.txt" 2>&1; local rc=$?; echo "######## $n · termina $(date -u +%H:%M:%S) UTC · código $rc" >> "$S/arreglo-2-$n.txt"; echo "$n: código $rc · $(grep -E '^(OK|Tests:|FAILURES|ERRORS)' "$S/arreglo-2-$n.txt" | tr '\n' ' ')" >> "$S/arreglo-2-resumen.txt"; }
: > "$S/arreglo-2-resumen.txt"
correr marketing tests/Feature/Marketing
correr guardas $(find tests -name "*Isolation*Test.php" -o -name "*ReadOnly*Test.php" -o -name "*StaticGuards*Test.php" -o -name "SecretExposure*Test.php" | sort)
correr paridad-y-studio $(find tests -name "StudioLabEngine*ParityTest.php" -o -name "StudioListN8nFlowTest.php" -o -name "UltronCommit*Test.php" | sort)
echo "fin · $(date -u +%H:%M:%S) UTC" >> "$S/arreglo-2-resumen.txt"
