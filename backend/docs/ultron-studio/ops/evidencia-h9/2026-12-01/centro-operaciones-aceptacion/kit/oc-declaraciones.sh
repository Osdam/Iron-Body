#!/bin/bash
# Centro de Operaciones de ULTRON STUDIO · las declaraciones de los dos pasos del backend, sacadas SOLO de git (devops,
# 01-12-2026). NO toca ningún servidor ni ningún árbol de trabajo: solo LEE objetos de git del clon OC_REPO y escribe en
# la carpeta que se le da (fuera de cualquier repositorio).
#   P  = lo que sirve producción hoy (eafe5ab1; el mismo código que 0e197c1f, solo difiere backend/docs).
#   N1 = PASO 1 (todo menos A.2), 9b011038, ya en origin/main (subido el 01-12, ≈16:12 UTC): por deploy-cierre-lote.sh
#        7a2fc9e3… con --migraciones (rol dueño, migración primero), --rutas, --programador, --sin-filas y --llamadas=abiertas.
#   N2 = PASO 2 (A.2: WhatsappOutboxService y MarketingMessageDispatcher y sus pruebas), 290d5007, SIN subir (se sube justo
#        antes de AU-4): por hotfix-backend.sh (E.1).
#   Los commits oficiales (rama integracion/centro-operaciones): fusión b5d6e771 · enmienda A4-20 7ffbca47 · N1 · N2.
# Uso, en el Mac:
#   OC_REPO=<clon> bash oc-declaraciones.sh generar <carpeta>   → escribe paso1/ y paso2/ y después las valida
#   OC_REPO=<clon> bash oc-declaraciones.sh validar <carpeta>   → las regenera aparte y exige que sean byte a byte las
#                                                                  de la carpeta, más las comprobaciones de abajo
# Los commits salen de OC_P, OC_N1 y OC_N2 (por defecto, los del 01-12: abajo). Si main se movió y hubo que rehacer N1 o
# N2, se pasan los nuevos y TODO se vuelve a revisar (las huellas fijadas de abajo dicen si el contenido es el revisado).
# Códigos: 0 todo cuadra · 1 algo no cuadra (un rojo NO se salta: se estudia) · 2 uso.
set -u
export LC_ALL=C
L=${OC_REPO:?pon OC_REPO con el clon que tiene P, N1 y N2}
P0=${OC_P:-eafe5ab1a5ca486e48d67f454a54514034d84623}
N10=${OC_N1:-9b0110387c5ba133be374cecedc867b7ed646b6e}
N20=${OC_N2:-290d5007b9b9b398f407f3abe4529b8567e31b1e}
# Lo revisado: el guion de lotes (con --llamadas=abiertas, revisado el 30-11), la vía E.1, los dos ficheros de rutas
# (PASO 1) y los dos ficheros de A.2 (PASO 2: en P y en N1, los de main; en N2, los revisados).
HUELLA_GUION=7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0
HUELLA_HOTFIX=cc00d2df103f41d4560db692e1a55dc015fc8a752386886affdd82e99c3f3730
BLOB_MARKETING_P=62e6e278e5cbb6df40fbc7119ab872a77393ce47
BLOB_MARKETING_N1=fe178f76e68a0f71fc8421f43b3798a8ab08a0b7
BLOB_CONSOLE_P=e6d08d84664a2303c59df4df56b96e354171e356
BLOB_CONSOLE_N1=e1ae32264c79b244bcbc872fc2b02faf2d161661
BLOB_OUTBOX_N1=92ac4cbc1b1676d9605754b608f4e8ecb73d408e        # WhatsappOutboxService.php en P y en N1
BLOB_OUTBOX_N2=62c6f7f4f255897d2b0afb3ebf11f3ef8a63bf40        # … en N2 (A.2)
BLOB_DESPACHADOR_N1=a53fc16755e9bb969914e9ba004ab10c226ea72e   # MarketingMessageDispatcher.php en P y en N1
BLOB_DESPACHADOR_N2=2d274f6dc95ab5541f4c4a8c5e1a190d51233ed9   # … en N2 (A.2)
A2_OUTBOX=backend/app/Services/Marketing/WhatsappOutboxService.php
A2_DESPACHADOR=backend/app/Services/Marketing/MarketingMessageDispatcher.php
GUION=backend/docs/ultron-studio/ops/deploy-cierre-lote.sh
HOTFIX=backend/docs/ultron-studio/ops/hotfix-backend.sh
VCP=backend/app/Services/Voice/VoiceCallPolicy.php
OSG=backend/app/Services/Outreach/Run/OutreachSendGate.php
DIR_MIG=backend/database/migrations
LINEA_VOZ='voice_calls status requested,ambiguous,dialing,active'
VIVAS='public const LIVE = [self::STATUS_REQUESTED, self::STATUS_AMBIGUOUS, self::STATUS_DIALING, self::STATUS_ACTIVE];'
PREFIJO_RUTAS=admin/ultron/operations
# Las expresiones del guion 7a2fc9e3… (deploy-cierre-lote.sh, «Lo fijo del guion»), copiadas tal cual.
RE_NOM_MIG='^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]{1,120}$'
RE_ID='^[a-z_][a-z0-9_]{0,62}$'
RE_TIPO_COL='^[a-z][a-z0-9_]{0,30}$'
RE_PRIV='^(-|r?a?w?d?D?x?t?)$'
RE_RUTA='^[+-][A-Z|]+ [^ ]+( @[^ ]+)?$'
RE_PROG='^([+-].+|(ausente|presente) .+)$'
RE_SIN_FILAS='^[a-z_][a-z0-9_]{0,62} [a-z_][a-z0-9_]{0,62} [a-z_][a-z0-9_]{0,30}(,[a-z_][a-z0-9_]{0,30})*$'

g() { git -C "$L" "$@"; }
commit() { g rev-parse -q --verify "$1^{commit}" 2> /dev/null; }
util() { tr -d '\r' | sed -e '/^[[:space:]]*#/d' -e 's/[[:space:]]*$//' -e '/^$/d'; }   # = decl() del guion
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
uso() { sed -n '11,17p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

[ "$#" = 2 ] || uso
MODO=$1; OUT=$2
case "$MODO" in generar|validar) ;; *) uso ;; esac
P=$(commit "$P0") || { echo "P «$P0» no es un commit de $L"; exit 2; }
N1=$(commit "$N10") || { echo "N1 «$N10» no es un commit de $L"; exit 2; }
N2=$(commit "$N20") || { echo "N2 «$N20» no es un commit de $L"; exit 2; }
[ "$MODO" = generar ] && mkdir -p "$OUT"
[ -d "$OUT" ] || { echo "no existe la carpeta $OUT"; exit 2; }
OUTR=$(cd "$OUT" && pwd -P); TOP=$(g rev-parse --show-toplevel 2> /dev/null || echo /nada)
case "$OUTR/" in "$TOP"/*) echo "la carpeta está dentro del repositorio ($TOP): usa una fuera"; exit 2 ;; esac

# ── Las declaraciones, calculadas desde git ──────────────────────────────────────────────────────────────────────────────
escribe() { # <carpeta> → paso1/{lista,migraciones,rutas,programador,sin-filas,fuera-de-docs}.txt y paso2/lista.txt
  local d=$1
  mkdir -p "$d/paso1" "$d/paso2"
  g diff --name-only --no-renames "$P" "$N1" > "$d/paso1/lista.txt"
  g diff --name-only --no-renames "$N1" "$N2" > "$d/paso2/lista.txt"
  {
    echo "# Centro de Operaciones · PASO 1 ($(g rev-parse --short=8 "$P") → $(g rev-parse --short=8 "$N1")): los ficheros del diff FUERA de backend/docs/, exactos"
    echo "# (git diff --name-only --no-renames, ordenados con LC_ALL=C). Lo genera oc-declaraciones.sh; la documentación puede variar, esto no."
    g diff --name-only --no-renames "$P" "$N1" | grep -v '^backend/docs/' | sort
  } > "$d/paso1/fuera-de-docs.txt"
  cat > "$d/paso1/migraciones.txt" <<'MIG'
# Centro de Operaciones · PASO 1 · --migraciones de deploy-cierre-lote.sh (7a2fc9e3…), con --orden=migracion-primero (el
# código nuevo lee las columnas, las tablas y la plaza; el de eafe5ab1 no las ve). «nombre tipo tabla objeto marca
# privilegios vuelta», en el orden de los nombres. TODAS «conservar»: solo añaden, y la vuelta atrás del guion devuelve el
# código y las cachés y deja el esquema y sus filas (LEEME, «Vuelta atrás»). El guion nunca hace migrate:rollback.
# Privilegios: los de iron_app en cada tabla nueva, uno a uno. Ninguna migración hace GRANT ni REVOKE: los hereda de los
# privilegios por defecto de iron para iron_app (arwd en tablas y rwU en secuencias: leído el 19-10-2026 y verificado el
# 13-11), es decir «rawd» y USAGE en su secuencia. oc-previas.sh los vuelve a leer en producción: si no son esos, PARAR.
# 1) 17 columnas en marketing_agent_settings, 2 llaves a admins y 2 CHECK, en UNA transacción (lock_timeout 5 s del
#    envoltorio). El tipo «columna» mira UNA columna NULA y SIN DEFECTO: general_declarations (json). Las otras 16, las
#    llaves y los CHECK quedan por atomicidad y los comprueba oc-posterior.php (obligatorio después, como la unidad 6).
2026_12_01_100001_add_operations_to_marketing_agent_settings columna marketing_agent_settings general_declarations json - conservar
# 2) a 4) Tres tablas nuevas, nacidas completas (llaves, índices únicos parciales y CHECK), sin funciones propias.
2026_12_01_100002_create_ultron_canary_slots_table tabla ultron_canary_slots - - rawd conservar
2026_12_01_100003_create_ultron_operation_approvals_table tabla ultron_operation_approvals - - rawd conservar
2026_12_01_100004_create_ultron_operation_events_table tabla ultron_operation_events - - rawd conservar
# 5) De DATOS: scope=canary en la fila 1 y la plaza 1 (fijada, origen migrated) para la conversación de
#    MARKETING_ULTRON_CANARY_CONVERSATION_ID (991), con su evento slot.migrated. El guion NO tiene tipo para una migración
#    de datos: se declara como la tabla en la que escribe, así que el guion solo comprueba que quedó REGISTRADA y que la
#    tabla sigue con sus privilegios. La plaza (991, fijada, activa, ninguna otra) la exige oc-posterior.php: el lanzador
#    sale con 6 si el guion da 0 y la plaza no es esa.
2026_12_01_100005_seed_ultron_canary_slot_from_env tabla ultron_canary_slots - - rawd conservar
MIG
  {
    echo "# Centro de Operaciones · PASO 1 · --rutas: la diferencia EXACTA de route:list (Laravel 12.58), 20 rutas nuevas y ninguna"
    echo "# quitada, todas bajo api/$PREFIJO_RUTAS (routes/marketing.php). Calculada por oc-declaraciones.sh desde el diff de"
    echo "# routes/marketing.php y comprobada el 01-12 con route:list --json sobre eafe5ab1 y N1 (1052 → 1072). Las 6 GET sin"
    echo "# parámetros las sondea el guion sin token: 401 después y 404 tras la vuelta atrás (en local: 6 de 6)."
    rutas_del_diff
  } > "$d/paso1/rutas.txt"
  {
    echo "# Centro de Operaciones · PASO 1 · --programador: la diferencia EXACTA de schedule:list («expresión orden», la forma del"
    echo "# paso 0), dos tareas nuevas cada cinco minutos (withoutOverlapping(10) y onOneServer no salen en la línea). Calculada"
    echo "# por oc-declaraciones.sh desde el diff de routes/console.php y comprobada el 01-12 con schedule:list --json sobre"
    echo "# eafe5ab1 y N1. Las «presente» las mira el paso 4 en la lista de después: el vigía sigue programado."
    tareas_del_diff
    echo "presente */5 * * * * php artisan ultron:turn-watchdog"
    echo "presente php artisan ultron:release-idle-slots"
    echo "presente php artisan ultron:operations-guard"
  } > "$d/paso1/programador.txt"
  {
    echo "# Centro de Operaciones · PASO 1 con las llamadas ABIERTAS en el código (--llamadas=abiertas) · --sin-filas: ninguna"
    echo "# llamada viva mientras se despliega. Los cuatro estados de VoiceCall::LIVE (app/Models/Voice/VoiceCall.php). El paso 0,"
    echo "# y otra vez justo antes del primer cambio, exigen 0 filas. Si hay alguna: esperar a que termine y repetir; nunca"
    echo "# quitar la línea. La exactitud de la línea la exige este kit (NB-1 de la unidad 7), no el guion."
    echo "$LINEA_VOZ"
  } > "$d/paso1/sin-filas.txt"
}
# Las rutas añadidas en routes/marketing.php: Route::prefix('…') y Route::get|post|put|patch|delete('…'). Sin quitadas.
rutas_del_diff() {
  g diff -U0 "$P" "$N1" -- backend/routes/marketing.php | awk -v pre="$PREFIJO_RUTAS" '
    /^\+/ && match($0, /Route::prefix\(\047[^\047]*\047\)/) { p = substr($0, RSTART + 15, RLENGTH - 17) }
    /^\+/ && match($0, /Route::(get|post|put|patch|delete)\(\047[^\047]*\047/) {
      s = substr($0, RSTART + 7, RLENGTH - 7); i = index(s, "("); m = substr(s, 1, i - 1); u = substr(s, i + 2); sub(/\047$/, "", u)
      if (p != pre) { print "PREFIJO INESPERADO " p; next }
      mm = (m == "get") ? "GET|HEAD" : toupper(m)
      print "+" mm " api/" p (u == "/" ? "" : "/" u)
    }' | sort
}
# Las tareas añadidas en routes/console.php: Schedule::command('…') con ->everyFiveMinutes(); otra frecuencia, a mano.
tareas_del_diff() {
  g diff -U0 "$P" "$N1" -- backend/routes/console.php | awk '
    /^\+/ && match($0, /Schedule::command\(\047[^\047]*\047\)/) { c = substr($0, RSTART + 19, RLENGTH - 21); next }
    /^\+/ && c != "" && /->everyFiveMinutes\(\)/ { print "+*/5 * * * * php artisan " c; c = ""; next }
    /^\+/ && c != "" && /->(every|daily|hourly|weekly|monthly|cron|at|twice|yearly|quarterly)/ { print "FRECUENCIA DESCONOCIDA " c; c = "" }' | sort
}

if [ "$MODO" = generar ]; then
  escribe "$OUT"
  echo "escritas en $OUT: paso1/ ($(ls "$OUT/paso1" | tr '\n' ' ')) y paso2/ ($(ls "$OUT/paso2" | tr '\n' ' '))"
fi
T=$(mktemp -d "${TMPDIR:-/tmp}/oc-decl.XXXXXXXX") || { echo "no se pudo crear una carpeta temporal"; exit 2; }
trap 'rm -rf "$T"' EXIT
escribe "$T"

echo "DECLARACIONES DEL CENTRO DE OPERACIONES · P = $(g rev-parse --short=8 "$P") · N1 = $(g rev-parse --short=8 "$N1") · N2 = $(g rev-parse --short=8 "$N2") · $(date -u +%H:%M:%S) UTC"
echo "[a] los commits y los guiones"
[ "$P" != "$N1" ] && g merge-base --is-ancestor "$P" "$N1" && si "N1 desciende de P: el paso 1 es un avance rápido ($(g rev-list --count "$P..$N1") commits)" || no "N1 no desciende de P"
[ "$N1" != "$N2" ] && g merge-base --is-ancestor "$N1" "$N2" && si "N2 desciende de N1: el paso 2 es un avance rápido ($(g rev-list --count "$N1..$N2") commit)" || no "N2 no desciende de N1"
for c in "$N1" "$N2"; do
  h=$(g show "$c:$GUION" 2> /dev/null | shasum -a 256 | cut -c1-64)
  [ "$h" = "$HUELLA_GUION" ] && si "deploy-cierre-lote.sh en $(g rev-parse --short=8 "$c"): ${HUELLA_GUION:0:16}… (el revisado con --llamadas=abiertas)" || no "deploy-cierre-lote.sh en $(g rev-parse --short=8 "$c"): ${h:0:16}…, no ${HUELLA_GUION:0:16}…"
done
h=$(g show "$N2:$HOTFIX" 2> /dev/null | shasum -a 256 | cut -c1-64)
[ "$h" = "$HUELLA_HOTFIX" ] && si "hotfix-backend.sh en N2: ${HUELLA_HOTFIX:0:16}… (la vía E.1 de siempre)" || no "hotfix-backend.sh en N2: ${h:0:16}…, no ${HUELLA_HOTFIX:0:16}…"
est() { g show "$1:$2" 2> /dev/null | grep -cE "^[[:space:]]*public const $3 = $4;[[:space:]]*\$"; }
[ "$(est "$P" "$VCP" CALLS_ENABLED_IN_CODE true)$(est "$N1" "$VCP" CALLS_ENABLED_IN_CODE true)$(est "$N2" "$VCP" CALLS_ENABLED_IN_CODE true)" = 111 ] \
  && g diff --quiet "$P" "$N2" -- "$VCP" && si "llamadas: ABIERTAS en el código en P, N1 y N2 y VoiceCallPolicy.php sin cambios (--llamadas=abiertas)" || no "la constante de llamadas no está abierta en los tres, o VoiceCallPolicy.php cambia"
[ "$(est "$P" "$OSG" SENDS_ENABLED_IN_CODE false)$(est "$N1" "$OSG" SENDS_ENABLED_IN_CODE false)$(est "$N2" "$OSG" SENDS_ENABLED_IN_CODE false)" = 111 ] \
  && g diff --quiet "$P" "$N2" -- "$OSG" && si "envíos automáticos: CERRADOS en P, N1 y N2 y OutreachSendGate.php sin cambios" || no "la constante de envíos no está cerrada en los tres, o OutreachSendGate.php cambia"
x=$(g log --format=%s "$P..$N2" | grep -cE '^(voice\(calls-open\)|outreach\(sends-open\)):')
[ "$x" = 0 ] && si "ningún commit de P a N2 se titula voice(calls-open): ni outreach(sends-open):" || no "$x commits de P a N2 abren llamadas o envíos"

echo "[b] PASO 1: la lista y las zonas (lo que admite el guion)"
F1=$(grep -v '^backend/docs/' "$T/paso1/lista.txt")
cuenta() { printf '%s\n' "$F1" | grep -cE "$1"; }
echo "   · $(wc -l < "$T/paso1/lista.txt" | tr -d ' ') ficheros: $(cuenta '^backend/app/') de app · $(cuenta '^backend/config/') de config · $(cuenta '^backend/routes/') de routes · $(cuenta "^$DIR_MIG/") migraciones · $(cuenta '^backend/bootstrap/') de bootstrap · $(cuenta '^backend/tests/') de tests · $(grep -c '^backend/docs/' "$T/paso1/lista.txt") de docs · $(printf '%s\n' "$F1" | grep -cvE '^backend/(app|config|routes|database|bootstrap|tests)/') otros"
[ "$(cuenta '^backend/(config|bootstrap)/|composer\.|^backend/vendor/')" = 0 ] && si "ni config/, ni bootstrap/, ni composer ni vendor (ni --config ni --bootstrap)" || no "el paso 1 trae config/, bootstrap/ o dependencias"
[ "$(printf '%s\n' "$F1" | grep '^backend/routes/' | tr '\n' ' ')" = "backend/routes/console.php backend/routes/marketing.php " ] && si "routes/: console.php (--programador) y marketing.php (--rutas), nada más" || no "routes/ no son exactamente console.php y marketing.php"
[ "$(printf '%s\n' "$F1" | grep '^backend/database/' | grep -vc "^$DIR_MIG/")" = 0 ] && si "de backend/database/ solo migraciones" || no "el paso 1 trae ficheros de backend/database/ que no son migraciones"
[ "$(printf '%s\n' "$F1" | grep -cvE '^backend/(app|routes|database|tests)/')" = 0 ] && si "fuera de docs/, solo app/, routes/, database/migrations y tests/" || no "fuera de docs/ hay ficheros de otras zonas: $(printf '%s\n' "$F1" | grep -vE '^backend/(app|routes|database|tests)/' | head -3 | tr '\n' ' ')"
for f in "$VCP" "$OSG"; do grep -qxF "$f" "$T/paso1/lista.txt" && no "el paso 1 trae $f"; done
[ "$(g rev-parse "$P:backend/routes/marketing.php") $(g rev-parse "$N1:backend/routes/marketing.php")" = "$BLOB_MARKETING_P $BLOB_MARKETING_N1" ] && si "routes/marketing.php: ${BLOB_MARKETING_P:0:8} → ${BLOB_MARKETING_N1:0:8} (lo revisado)" || no "routes/marketing.php no es el revisado en P o en N1"
[ "$(g rev-parse "$P:backend/routes/console.php") $(g rev-parse "$N1:backend/routes/console.php")" = "$BLOB_CONSOLE_P $BLOB_CONSOLE_N1" ] && si "routes/console.php: ${BLOB_CONSOLE_P:0:8} → ${BLOB_CONSOLE_N1:0:8} (lo revisado)" || no "routes/console.php no es el revisado en P o en N1"
q=$(g diff -U0 "$P" "$N1" -- backend/routes/marketing.php backend/routes/console.php | grep -cE '^-[^-]|^-$')
[ "$q" = 0 ] && si "los dos ficheros de rutas solo AÑADEN líneas (ninguna ruta ni tarea quitada o cambiada)" || no "los ficheros de rutas quitan o cambian $q líneas: revisar la diferencia a mano"

echo "[c] PASO 1: --migraciones"
MIGS=$(g diff --name-status --no-renames "$P" "$N1" -- "$DIR_MIG/" | awk -F '\t' '{print $1 " " $2}')
[ -z "$(printf '%s\n' "$MIGS" | grep -v '^A ' | sed '/^$/d')" ] && si "todas las migraciones del diff son NUEVAS (A): ninguna desplegada se toca" || no "el diff modifica o borra migraciones: $(printf '%s\n' "$MIGS" | grep -v '^A ' | head -3 | tr '\n' ' ')"
nombres=$(printf '%s\n' "$MIGS" | sed -n "s#^A $DIR_MIG/\\(.*\\)\\.php\$#\\1#p" | sort)
[ "$(util < "$T/paso1/migraciones.txt" | awk '{print $1}')" = "$nombres" ] && si "migraciones.txt declara exactamente las $(printf '%s\n' "$nombres" | grep -c .) del diff, en el orden de sus nombres" || no "migraciones.txt no declara exactamente las del diff"
n=0; ant=""
while read -r nom tipo tabla obj marca priv vuelta resto; do
  n=$((n + 1)); ok=1
  [ -n "${vuelta:-}" ] && [ -z "${resto:-}" ] && [[ "$nom" =~ $RE_NOM_MIG ]] && [[ "$tabla" =~ $RE_ID ]] && [ "$vuelta" = conservar ] || ok=0
  case "$tipo" in
    columna) [[ "$obj" =~ $RE_ID ]] && [[ "$marca" =~ $RE_TIPO_COL ]] && [ "$priv" = - ] || ok=0 ;;
    tabla) [ "$obj" = - ] && [ "$marca" = - ] && [[ "$priv" =~ $RE_PRIV ]] || ok=0 ;;
    *) ok=0 ;;
  esac
  [ -z "$ant" ] || [[ "$ant" < "$nom" ]] || ok=0
  ant=$nom
  src=$(g show "$N1:$DIR_MIG/$nom.php" 2> /dev/null)
  case "$tipo:$nom" in
    columna:*)
      # La columna declarada es NULA y SIN DEFECTO en el código de la migración (json → «json» en PostgreSQL).
      l=$(printf '%s\n' "$src" | grep -F -- "->$marca('$obj')")
      [ "$(printf '%s\n' "$l" | grep -c .)" = 1 ] && printf '%s\n' "$l" | grep -qF -- "->$marca('$obj')->nullable()" && ! printf '%s\n' "$l" | grep -q 'default(' \
        && printf '%s\n' "$src" | grep -qF "Schema::table('$tabla'" || ok=0 ;;
    tabla:*seed*)
      printf '%s\n' "$src" | grep -qF "DB::table('$tabla')->insert(" && ! printf '%s\n' "$src" | grep -q 'Schema::' || ok=0 ;;
    tabla:*)
      printf '%s\n' "$src" | grep -qF "Schema::create('$tabla'" || ok=0 ;;
  esac
  printf '%s\n' "$src" | grep -qiE 'GRANT |REVOKE |CREATE (OR REPLACE )?FUNCTION' && ok=0
  [ "$ok" = 1 ] && si "$nom: $tipo $tabla $obj $marca $priv $vuelta (forma del guion y contenido de la migración)" || no "$nom: la línea no tiene la forma del guion o no corresponde a la migración"
done < <(util < "$T/paso1/migraciones.txt")
[ "$n" = 5 ] || no "migraciones.txt declara $n migraciones (esperadas 5)"

echo "[d] PASO 1: --rutas, --programador, --sin-filas y fuera de docs/"
R=$(util < "$T/paso1/rutas.txt")
[ "$(printf '%s\n' "$R" | grep -c .)" = 20 ] && [ -z "$(printf '%s\n' "$R" | grep -vE "$RE_RUTA")" ] && [ -z "$(printf '%s\n' "$R" | grep -v "^+[A-Z|]* api/$PREFIJO_RUTAS")" ] \
  && si "rutas.txt: 20 líneas «+MÉTODO api/$PREFIJO_RUTAS…» con la forma del guion, ninguna quitada" || no "rutas.txt no son 20 rutas añadidas bajo api/$PREFIJO_RUTAS con la forma del guion: [$(printf '%s\n' "$R" | grep -vE "^[+][A-Z|]+ api/$PREFIJO_RUTAS" | head -3 | paste -sd '|' -)]"
echo "   · GET sin parámetros que el guion sondea sin token (401 después, 404 tras volver): $(printf '%s\n' "$R" | sed -n 's#^+GET[^ ]* \(api/[^ {]*\)$#\1#p' | grep -c .)"
Pg=$(util < "$T/paso1/programador.txt")
[ -z "$(printf '%s\n' "$Pg" | grep -vE "$RE_PROG")" ] && [ "$(printf '%s\n' "$Pg" | grep '^[+-]' | tr '\n' '|')" = "+*/5 * * * * php artisan ultron:operations-guard|+*/5 * * * * php artisan ultron:release-idle-slots|" ] \
  && si "programador.txt: +2 tareas (*/5: ultron:operations-guard y ultron:release-idle-slots) y 3 «presente», con la forma del guion" || no "programador.txt no es la diferencia esperada: [$(printf '%s\n' "$Pg" | paste -sd '|' -)]"
grep -q 'DESCONOCIDA\|INESPERADO' "$T/paso1/rutas.txt" "$T/paso1/programador.txt" && no "hay una ruta con otro prefijo o una tarea con una frecuencia que este guion no sabe traducir: a mano"
[ "$(util < "$T/paso1/sin-filas.txt")" = "$LINEA_VOZ" ] && [[ "$LINEA_VOZ" =~ $RE_SIN_FILAS ]] && si "sin-filas.txt: exactamente «$LINEA_VOZ» (NB-1)" || no "sin-filas.txt no es exactamente «$LINEA_VOZ»"
g show "$N1:backend/app/Models/Voice/VoiceCall.php" 2> /dev/null | grep -qF "$VIVAS" && si "esos cuatro estados son VoiceCall::LIVE en N1" || no "VoiceCall::LIVE de N1 ya no son esos cuatro estados: rehacer sin-filas.txt"
[ "$(util < "$T/paso1/fuera-de-docs.txt")" = "$(printf '%s\n' "$F1" | sort)" ] && si "fuera-de-docs.txt: los $(printf '%s\n' "$F1" | grep -c .) ficheros de fuera de docs/, ordenados" || no "fuera-de-docs.txt no es el calculado"

echo "[e] PASO 2 (N1 → N2) por E.1 (hotfix-backend.sh: solo código, sin migraciones, rutas, configuración ni arranque)"
F2=$(cat "$T/paso2/lista.txt")
echo "   · $(printf '%s\n' "$F2" | grep -c .) ficheros: $(printf '%s\n' "$F2" | grep -c '^backend/app/') de app · $(printf '%s\n' "$F2" | grep -c '^backend/tests/') de tests · $(printf '%s\n' "$F2" | grep -cvE '^backend/(app|tests)/') otros"
[ -z "$(printf '%s\n' "$F2" | grep -vE '^backend/(app|tests)/')" ] && si "solo backend/app/ y backend/tests/: E.1 lo admite (aborta con database/, routes/, config/, composer.* o bootstrap/)" || no "el paso 2 trae ficheros fuera de app/ y tests/: E.1 no lo admite"
[ "$(printf '%s\n' "$F2" | grep '^backend/app/' | tr '\n' ' ')" = "backend/app/Services/Marketing/MarketingMessageDispatcher.php backend/app/Services/Marketing/WhatsappOutboxService.php " ] \
  && si "producto: los DOS ficheros de A.2 (MarketingMessageDispatcher y WhatsappOutboxService)" || no "el producto del paso 2 no son los dos ficheros de A.2"
blobs() { echo "$(g rev-parse "$P:$1" 2> /dev/null) $(g rev-parse "$N1:$1" 2> /dev/null) $(g rev-parse "$N2:$1" 2> /dev/null)"; }
[ "$(blobs "$A2_OUTBOX")" = "$BLOB_OUTBOX_N1 $BLOB_OUTBOX_N1 $BLOB_OUTBOX_N2" ] \
  && si "WhatsappOutboxService.php: ${BLOB_OUTBOX_N1:0:8} en P y en N1 (el paso 1 no lo toca) → ${BLOB_OUTBOX_N2:0:8} en N2 (lo revisado)" || no "WhatsappOutboxService.php no es el revisado en P, N1 o N2"
[ "$(blobs "$A2_DESPACHADOR")" = "$BLOB_DESPACHADOR_N1 $BLOB_DESPACHADOR_N1 $BLOB_DESPACHADOR_N2" ] \
  && si "MarketingMessageDispatcher.php: ${BLOB_DESPACHADOR_N1:0:8} en P y en N1 (el paso 1 no lo toca) → ${BLOB_DESPACHADOR_N2:0:8} en N2 (lo revisado)" || no "MarketingMessageDispatcher.php no es el revisado en P, N1 o N2"
for f in "$VCP" "$OSG"; do grep -qxF "$f" <<< "$F2" && no "el paso 2 trae $f"; done
g diff --quiet "$N1" "$N2" -- backend/routes backend/config backend/database backend/bootstrap && si "routes/, config/, database/ y bootstrap/ idénticos en N1 y N2 (la caché de rutas del paso 1 sigue valiendo)" || no "N1 y N2 difieren en rutas, configuración, base o arranque"

if [ "$MODO" = validar ]; then
  echo "[f] la carpeta $OUT, byte a byte la que sale ahora de git"
  for f in paso1/lista.txt paso1/migraciones.txt paso1/rutas.txt paso1/programador.txt paso1/sin-filas.txt paso1/fuera-de-docs.txt paso2/lista.txt; do
    if cmp -s "$T/$f" "$OUT/$f"; then si "$f ($(shasum -a 256 "$OUT/$f" | cut -c1-16)…)"; else no "$f no es el que sale ahora de git (o falta)"; fi
  done
fi
echo
[ "$mal" = 0 ] && { echo "DECLARACIONES: EN VERDE"; exit 0; }
echo "DECLARACIONES: HAY FALLOS → NO DESPLEGAR"; exit 1
