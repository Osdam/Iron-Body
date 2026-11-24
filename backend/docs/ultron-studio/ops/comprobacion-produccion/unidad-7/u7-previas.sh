#!/bin/bash
# Comprobaciones previas al despliegue de la UNIDAD 7 (PT-15 con la Enmienda A4-8; lead, 23-11-2026).
# NO despliega nada. SOLO LECTURA en producción (la sonda de expresiones usa una carpeta temporal de /var/tmp que retira
# al acabar). EXIGE, además de esto: la aceptación de PT-17 y la autorización del propietario para esta unidad.
# Sale con 1 si algo no cuadra: un rojo NO se salta, se estudia.
set -u
export LC_ALL=C
P=1a64ed08c955409a654eede304e9946730d75d07
L=${U7_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/lote-2/Iron-Body}   # el clon con la rama despliegue/u7-pt15
N=$(git -C "$L" rev-parse despliegue/u7-pt15)
AQUI=$(cd "$(dirname "$0")" && pwd -P)
H=$(cd "$AQUI/../.." && pwd -P)
D=backend/docs/ultron-studio/ops
S=${U7_TMP:?pon U7_TMP con una carpeta temporal fuera del repositorio}
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=6)
DESDE="2026-11-23 22:36:16"   # el despliegue anterior (unidad 6)
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }

echo "[1] EL COMMIT Y SUS DIFERENCIAS (local) · $(date -u +%H:%M:%S) UTC · N = $N"
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$P" ] && si "origin/main está en 1a64ed08 (la unidad 6, lo que sirve producción)" || no "origin/main no es 1a64ed08: $(git -C "$L" rev-parse --short=8 origin/main)"
git -C "$L" merge-base --is-ancestor "$P" "$N" && si "1a64ed08 es antepasado de N: subirlo sería un avance rápido de main" || no "N no desciende de 1a64ed08"
git -C "$L" merge-base --is-ancestor a994b050 "$N" && si "N contiene la punta revisada de PT-15 (a994b050)" || no "N no contiene a994b050"
git -C "$L" log --format=%B "$P..$N" | grep -q "cherry picked from commit 14a99e69" && si "N trae la prueba de PT-12 (cherry-pick -x de 14a99e69)" || no "N no trae el cherry-pick de PT-12"
echo "   commits de P a N (primer padre): $(git -C "$L" log --first-parent --format='%h %s' "$P..$N" | cut -c1-90 | tr '\n' '|')"
[ "$(git -C "$L" branch -r --contains "$N" | wc -l | tr -d ' ')" = "0" ] && echo "   · N todavía no está en el remoto (se sube con la autorización)" || echo "   · N ya está en el remoto"
git -C "$L" diff --name-only --no-renames "$P" "$N" > "$S/u7-lista.txt"
grep -v '^backend/docs/' "$S/u7-lista.txt" | sort > "$S/u7-fuera-de-docs.txt"
echo "   lista: $(wc -l < "$S/u7-lista.txt" | tr -d ' ') ficheros · fuera de docs: $(wc -l < "$S/u7-fuera-de-docs.txt" | tr -d ' ') (app $(grep -c '^backend/app/' "$S/u7-fuera-de-docs.txt") · config $(grep -c '^backend/config/' "$S/u7-fuera-de-docs.txt") · rutas $(grep -c '^backend/routes/' "$S/u7-fuera-de-docs.txt") · migraciones $(grep -c '^backend/database/' "$S/u7-fuera-de-docs.txt") · bootstrap $(grep -c '^backend/bootstrap/' "$S/u7-fuera-de-docs.txt") · pruebas $(grep -c '^backend/tests/' "$S/u7-fuera-de-docs.txt") · otros $(grep -vcE '^backend/(app|config|routes|database|bootstrap|tests)/' "$S/u7-fuera-de-docs.txt"))"
diff <(cat "$S/u7-fuera-de-docs.txt") <(git -C "$L" show "$N:$D/cierre-lotes/pt-15/fuera-de-docs.txt" | grep -v '^#' | sort) > /dev/null && si "fuera de docs/: exactamente los $(wc -l < "$S/u7-fuera-de-docs.txt" | tr -d ' ') ficheros declarados de la unidad" || no "los ficheros fuera de docs/ NO son los declarados"
prod=$(grep -E '^backend/(app|config|routes|bootstrap|database)/' "$S/u7-fuera-de-docs.txt" | tr '\n' ' ')
[ "$prod" = "backend/app/Providers/AppServiceProvider.php backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php backend/config/automation.php backend/routes/marketing.php " ] && si "producto: exactamente los 4 ficheros previstos (el limitador, la política, su configuración y su ruta)" || no "los ficheros de producto no son los 4 previstos: $prod"
[ "$(git -C "$L" diff --name-only "$P" "$N" -- backend/database backend/bootstrap | wc -l | tr -d ' ')" = "0" ] && si "sin migraciones ni cambios de arranque" || no "hay migraciones o cambios de arranque"
[ "$(git -C "$L" diff --name-only "$P" "$N" -- backend/composer.json backend/composer.lock | wc -l | tr -d ' ')" = "0" ] && si "sin cambios de dependencias" || no "cambian las dependencias"
x=$(grep -ciE 'whatsapp|/meta|inbox|n8n|otp|payment|wompi|factus|billing|invoice|voice|telephony|plancontroller' <(grep -E '^backend/(app|config|routes|bootstrap)/' "$S/u7-fuera-de-docs.txt"))
[ "$x" = "0" ] && si "ningún fichero de producto de la bandeja, n8n, OTP, pagos, facturación, planes ni voz" || no "hay $x ficheros de esas áreas"
k=$(git -C "$L" grep -hE "const (CALLS|SENDS)_ENABLED_IN_CODE = " "$N" -- backend/app | sed -E 's/^[^:]*://; s/^ +//' | tr '\n' ' ')
echo "$k" | grep -q "= true" && no "alguna llave de llamadas o envíos está en true" || si "llamadas y envíos automáticos, CERRADOS en el código del commit"
p=$(for f in backend/app/Providers/AppServiceProvider.php backend/config/automation.php backend/routes/marketing.php; do [ "$(git -C "$L" rev-parse "$N:$f")" = "$(git -C "$L" rev-parse "a994b050:$f")" ] || echo "$f"; done | wc -l | tr -d ' ')
[ "$p" = "0" ] && si "el limitador, su configuración y su ruta son byte a byte los de la rama revisada de PT-15 (a994b050)" || no "$p de esos tres ficheros difieren de la rama revisada"
echo "   · CommercialTurnPolicy.php: el de PT-15 con la Enmienda A4-8 (sha256 $(git -C "$L" show "$N:backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php" | shasum -a 256 | cut -c1-16)…); su revisión independiente es la del commit de la corrección"
[ "$(git -C "$L" show "$N:backend/app/Services/Marketing/Ultron/Prompts/UltronPromptCompiler.php" | shasum -a 256 | cut -c1-64)" = "$(git -C "$L" show "$P:backend/app/Services/Marketing/Ultron/Prompts/UltronPromptCompiler.php" | shasum -a 256 | cut -c1-64)" ] && si "el compilador del asesor no cambia (sigue el 7)" || no "el compilador cambia"
[ "$(git -C "$L" show "$N:$D/deploy-cierre-lote.sh" | shasum -a 256 | cut -c1-64)" = "db4bc1f5d856da8d945c9f305cded769ba6c9d8c14ebc8a4a8672f0bea78547a" ] && si "el guion del commit es el revisado (db4bc1f5…)" || no "el guion del commit no tiene la huella revisada"
for f in config.txt rutas.txt fuera-de-docs.txt; do git -C "$L" show "$N:$D/cierre-lotes/pt-15/$f" > "$S/decl-$f"; done
[ "$(grep -vc '^#' "$S/decl-rutas.txt")" = "0" ] && si "rutas.txt no declara ninguna ruta nueva ni quitada (diferencia vacía)" || no "rutas.txt declara rutas"
[ "$(grep -v '^#' "$S/decl-config.txt" | tr -d '\n')" = "automation.rate_limits.marketing_ai_check=60" ] && si "config.txt declara una sola clave: automation.rate_limits.marketing_ai_check=60" || no "config.txt no declara lo esperado"
echo "   sha256 de la lista: $(shasum -a 256 "$S/u7-lista.txt" | cut -c1-64)"

echo "[2] EXPRESIONES REGULARES DE LA UNIDAD EN EL MOTOR DEL SERVIDOR (PCRE más antiguo que el local)"
T="$S/clases-u7"; rm -rf "$T"; mkdir -p "$T"
FICH=$(git -C "$L" diff --name-only --diff-filter=AM "$P" "$N" -- backend/app backend/config backend/routes backend/bootstrap backend/database | grep '\.php$')
git -C "$L" archive "$N" $FICH | tar -x -C "$T"
CLASES="$T" php "$AQUI/sonda-regex.php" > "$S/u7-regex-local.txt" 2>&1; echo "código de salida: $?" >> "$S/u7-regex-local.txt"
ssh "${O[@]}" ironbody-vps "rm -rf /var/tmp/sonda-u7 && mkdir -p /var/tmp/sonda-u7 && chmod 755 /var/tmp/sonda-u7" || no "no se pudo preparar la carpeta temporal del servidor"
git -C "$L" archive "$N" $FICH | ssh "${O[@]}" ironbody-vps "tar -x -C /var/tmp/sonda-u7"
ssh "${O[@]}" ironbody-vps "cat > /var/tmp/sonda-u7/sonda.php" < "$AQUI/sonda-regex.php"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; chmod -R a+rX /var/tmp/sonda-u7; cd /tmp && sudo -u www-data env CLASES=/var/tmp/sonda-u7 php /var/tmp/sonda-u7/sonda.php; echo \"código de salida: \$?\"; echo \"sintaxis PHP del servidor: \$(find /var/tmp/sonda-u7/backend -name '*.php' -print0 | xargs -0 -n1 php -l 2>&1 | grep -vc 'No syntax errors') ficheros con error\"; php -r 'echo \"PCRE del servidor: \", PCRE_VERSION, PHP_EOL;'; rm -r /var/tmp/sonda-u7 && echo 'carpeta temporal retirada'" > "$S/u7-regex-servidor.txt" 2>/dev/null
echo "   local:    $(grep -E '^ficheros:|^HUELLA|^código de salida' "$S/u7-regex-local.txt" | tr '\n' ' ') (PCRE $(php -r 'echo PCRE_VERSION;'))"
echo "   servidor: $(grep -E '^ficheros:|^HUELLA|^código de salida|^sintaxis PHP|^PCRE del servidor|carpeta temporal' "$S/u7-regex-servidor.txt" | tr '\n' ' ')"
hl=$(grep '^HUELLA' "$S/u7-regex-local.txt"); hs=$(grep '^HUELLA' "$S/u7-regex-servidor.txt")
if [ -n "$hl" ] && [ "$hl" = "$hs" ] && grep -q '^código de salida: 0' "$S/u7-regex-local.txt" && grep -q '^código de salida: 0' "$S/u7-regex-servidor.txt" && grep -q '^sintaxis PHP del servidor: 0 ' "$S/u7-regex-servidor.txt"; then si "los ficheros de la unidad compilan en el PHP del servidor y sus expresiones, igual que en local"; else no "los ficheros o sus expresiones NO compilan igual en el servidor: $(grep 'NO COMPILA' "$S/u7-regex-servidor.txt" | head -3 | tr '\n' ' ')"; fi

echo "[3] EL SERVIDOR, ANTES (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; echo \"guion: \$(sha256sum /root/deploy-cierre-lote.sh | cut -c1-64)\"; echo \"sirve: \$(git -C /var/www/api rev-parse HEAD)\"; echo \"cambios con seguimiento: \$(git -C /var/www/api status --porcelain --untracked-files=no | wc -l)\"; echo \"tmux: \$(tmux ls 2>/dev/null | wc -l)\"; echo \"workers RUNNING: \$(supervisorctl status | grep -c RUNNING) de \$(supervisorctl status | wc -l)\"; echo \"en marcha desde: \$(uptime -s)\"; echo \"carpeta de la unidad: \$(ls -1 /root/cierre-pt-15 2>/dev/null | tr '\n' ' ')(fin)\"; echo \"disco: \$(df -h / | awk 'NR==2{print \$5\" usado, \"\$4\" libres\"}')\"; echo \"unidades fallidas: \$(systemctl --failed --no-legend | wc -l)\"; echo \"hora: \$(date -u +%H:%M:%S)\"" > "$S/u7-servidor-antes.txt" 2>/dev/null
sed 's/^/   /' "$S/u7-servidor-antes.txt"
grep -q "^guion: db4bc1f5d856da8d945c9f305cded769ba6c9d8c14ebc8a4a8672f0bea78547a" "$S/u7-servidor-antes.txt" && si "el guion de despliegue del servidor es el revisado" || no "el guion del servidor no tiene la huella esperada"
grep -q "^sirve: $P" "$S/u7-servidor-antes.txt" && si "producción sirve 1a64ed08 (la unidad 6)" || no "producción no sirve 1a64ed08"
grep -q "^cambios con seguimiento: 0" "$S/u7-servidor-antes.txt" && si "sin cambios ajenos en el árbol del servidor" || no "hay cambios con seguimiento en el servidor"
grep -q "^tmux: 0" "$S/u7-servidor-antes.txt" && si "ningún despliegue en marcha" || no "hay sesiones de tmux"
grep -q "^workers RUNNING: 14 de 14" "$S/u7-servidor-antes.txt" && si "14 de 14 workers en marcha" || no "los workers no están 14 de 14"
grep -q "^unidades fallidas: 0" "$S/u7-servidor-antes.txt" && si "ningún servicio fallido" || no "hay servicios fallidos"
echo "   · en marcha desde: $(grep '^en marcha' "$S/u7-servidor-antes.txt" | cut -d' ' -f4-) (el último reinicio conocido fue el 23-11 a las 19:19:05 UTC)"
hm=$(date -u +%H%M)
case "$hm" in 182[5-9]|183*|184*|185[0-2]|185[5-9]|190*|191*|192[0-2]|195[5-9]|200*|201*|202[0-2]|235[5-9]|000[0-5]|115[5-9]|120[0-5]|155[5-9]|160[0-5]) no "estamos dentro de una oleada de avisos o de una pasada de bienestar ($hm UTC): esperar" ;; *) si "fuera de las oleadas de avisos y de las pasadas de bienestar ($hm UTC)" ;; esac
ssh "${O[@]}" ironbody-vps "bash -s \"$DESDE\"" < "$H/comprobacion-produccion/estado-antes-despues.sh" > "$S/u7-estado-antes.txt" 2>/dev/null
grep -E "production.ERROR|failed_jobs|trabajos en espera|publication-check|decide ofrecería" "$S/u7-estado-antes.txt" | cut -c1-170 | sed 's/^ */   /'
grep -q "production.ERROR desde $DESDE UTC: 0 · 5xx: 0" "$S/u7-estado-antes.txt" && si "0 errores y 0 respuestas 5xx desde el último despliegue" || no "hay errores o 5xx desde el último despliegue"
grep -q "publication-check → salida 0" "$S/u7-estado-antes.txt" && si "las publicaciones verifican" || no "publication-check no da 0"

echo "[4] LO QUE EXIGE EL PASO 0 DEL GUION PARA ESTA UNIDAD (solo lectura)"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < "$AQUI/u7-previa.php" > "$S/u7-previa.txt" 2>&1
sed 's/^/   /' "$S/u7-previa.txt" | cut -c1-200
grep -q "marketing_ai_check en la caché de configuración: ausente" "$S/u7-previa.txt" && si "la clave nueva no existe hoy en la configuración (lo que exige el guion)" || no "la clave nueva YA existe: PARAR y preguntar"
grep -q "MARKETING_AI_CHECK_RATE_LIMIT_PER_MINUTE en el entorno: ausente" "$S/u7-previa.txt" && si "la variable de entorno no existe (si existiera: PARAR y preguntar)" || no "la variable de entorno YA existe: PARAR y preguntar"
grep -q "ai/check hoy: middleware .*throttle:internal-marketing-ai\b" "$S/u7-previa.txt" && ! grep -q "throttle:internal-marketing-ai-check" "$S/u7-previa.txt" && si "ai/check está hoy en el cubo común del asesor (throttle:internal-marketing-ai)" || no "ai/check no está en el cubo esperado"
grep -q "compilador del asesor en producción: 7" "$S/u7-previa.txt" && si "producción sigue con el compilador 7" || no "el compilador de producción no es el 7"

echo
[ "$mal" = "0" ] && echo "COMPROBACIONES PREVIAS DE LA UNIDAD 7: TODAS EN VERDE · $(date -u +%H:%M:%S) UTC (faltan la aceptación de PT-17 y la autorización del propietario)" || { echo "COMPROBACIONES PREVIAS DE LA UNIDAD 7: HAY FALLOS → NO DESPLEGAR"; exit 1; }
