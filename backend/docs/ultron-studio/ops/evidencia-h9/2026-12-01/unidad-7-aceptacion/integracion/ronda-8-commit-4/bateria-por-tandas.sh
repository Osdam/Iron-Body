#!/usr/bin/env bash
# La suite ENTERA de la candidata integrada, en CUATRO procesos (la corrida en un solo proceso agotó los 2 GB de memoria
# al 99 %: 21 176 pruebas ya no caben de una vez). Unit · Feature/Marketing · Feature/UltronStudio · el resto de Feature.
# RONDA 8 (01-12): el commit 4 real (paso 2) sobre la rama cierre/u7-sobre-c9, ANTES de integrarlo en main.
# Se espera un único rojo: la puerta de diff del H9, que solo se calma cuando main contiene el commit.
# Entre las cuatro tandas se ejecuta cada fichero de tests/ exactamente una vez.
set -u
export LC_ALL=C
W=~/Documents/Dev/IRON_BODY/_worktrees/u7-paso-1/backend
S=~/Documents/Dev/IRON_BODY/_checkpoints/entrega-20261129/unidad-7/cierre/integracion/ronda-8-commit-4
cd "$W" || exit 3
[ "$(pgrep -f phpunit | wc -l | tr -d ' ')" = 0 ] || { echo "hay PHPUnit en marcha"; exit 4; }
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "árbol con cambios"; exit 5; }
R="python3 -I storage/test-results/pt17-guardas-integracion-20261128/run-tests.py --no-logging"
correr() { n=$1; shift; echo "== $n · $(date -u '+%H:%M:%S') UTC" | tee -a "$S/resumen-tandas.txt"; $R "$@" > "$S/tanda-$n.txt" 2>&1; echo "   código $? · $(grep -E '^OK|^Tests:' "$S/tanda-$n.txt" | tail -1)" | tee -a "$S/resumen-tandas.txt"; grep -E '^[0-9]+\) ' "$S/tanda-$n.txt" | cut -c1-230 | sed 's/^/   /' | tee -a "$S/resumen-tandas.txt"; grep -c -E 'Allowed memory size' "$S/tanda-$n.txt" | sed 's/^/   avisos de memoria: /' | tee -a "$S/resumen-tandas.txt"; }
: > "$S/resumen-tandas.txt"
echo "árbol: $(git -C "$W" rev-parse --abbrev-ref HEAD) · HEAD $(git -C "$W" rev-parse --short=8 HEAD) · commit $(git -C "$W" rev-parse HEAD) · limpio · $(date -u '+%Y-%m-%d %H:%M:%S') UTC" | tee -a "$S/resumen-tandas.txt"
RESTO=$(find tests/Feature -mindepth 1 -maxdepth 1 ! -name Marketing ! -name UltronStudio | sort)
echo "ficheros de prueba: Unit $(find tests/Unit -name '*Test.php' | wc -l | tr -d ' ') · Marketing $(find tests/Feature/Marketing -name '*Test.php' | wc -l | tr -d ' ') · UltronStudio $(find tests/Feature/UltronStudio -name '*Test.php' | wc -l | tr -d ' ') · resto de Feature $(find $RESTO -name '*Test.php' | wc -l | tr -d ' ') · Concurrency $(find tests/Concurrency -name '*Test.php' | wc -l | tr -d ' ') · total $(find tests -name '*Test.php' | wc -l | tr -d ' ')" | tee -a "$S/resumen-tandas.txt"
correr d1-unit tests/Unit
correr d2-marketing tests/Feature/Marketing
correr d3-ultronstudio tests/Feature/UltronStudio
correr d4-resto-de-feature $RESTO
# tests/Concurrency no está en phpunit.xml (exige PostgreSQL y barreras): no forma parte de la suite.
echo "== fin · $(date -u '+%H:%M:%S') UTC" | tee -a "$S/resumen-tandas.txt"
