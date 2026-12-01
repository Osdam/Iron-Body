#!/bin/bash
# UNIDAD 7 (PT-15) en DOS PASOS · las declaraciones del PASO 2 y su validación, a partir de los dos commits de integración
# (devops, 30-11-2026). NO toca ningún servidor ni ningún árbol: solo LEE objetos de git del clon U7_REPO.
#   N1 = la integración 1 (paso 1, por la vía E.1 / hotfix-backend.sh): la aplicación y sus pruebas. Deja el limitador
#        internal-marketing-ai-check REGISTRADO (AppServiceProvider) sin que ninguna ruta lo nombre. En el paso 2 es el
#        «commit que sirve producción» del guion.
#   N2 = la integración 2 (paso 2): config/automation.php, routes/marketing.php, sus dos pruebas, el guion 7a2fc9e3… y
#        cierre-lotes/pt-15/sin-filas.txt, más documentación. Es el «commit nuevo = origin/main» del guion.
# Uso, en el Mac:
#   U7_REPO=<clon> bash u7-declaraciones.sh proponer <N1> <commit con el paso 2>
#       → imprime el cierre-lotes/pt-15/fuera-de-docs.txt que tiene que llevar el commit del paso 2 (no escribe nada)
#   U7_REPO=<clon> bash u7-declaraciones.sh validar <N1> <N2> <carpeta de salida, fuera del repositorio>
#       → escribe u7-lista.txt (el diff EXACTO N1..N2), u7-fuera-de-docs.txt (calculado) y decl-config.txt,
#         decl-rutas.txt, decl-sin-filas.txt y decl-fuera-de-docs.txt (los de N2, byte a byte), y lo comprueba todo.
# Códigos: 0 todo cuadra · 1 algo no cuadra (un rojo NO se salta: se estudia) · 2 uso.
set -u
export LC_ALL=C
L=${U7_REPO:?pon U7_REPO con el clon que tiene N1 y N2}
BASE=aac0871a785797c2694060115f653d9b0050816c      # lo que servía producción antes del paso 1 (29-11, 22:43:48 UTC)
DCL=backend/docs/ultron-studio/ops/cierre-lotes/pt-15
GUION=backend/docs/ultron-studio/ops/deploy-cierre-lote.sh
HUELLA_GUION=7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0   # el revisado con --llamadas=abiertas
LINEA_CONFIG='automation.rate_limits.marketing_ai_check=60'
LINEA_VOZ='voice_calls status requested,ambiguous,dialing,active'               # NB-1: la línea EXACTA, no «empieza por»
PROVEEDOR=backend/app/Providers/AppServiceProvider.php
BLOB_PROVEEDOR=fc7829c6f2b94660759c22d938ce3928eb7f1994        # con el limitador (= a994b050 = beb29b7a): desde el paso 1
BLOB_PROVEEDOR_BASE=6055f989b6bc51dbdf42b68da750a6e93018fa7e   # el de aac0871a, sin él
# Las 13 rutas de N1 fuera de docs/ (composición definitiva del paso 1, 30-11: 6 de producto y 7 de pruebas), ordenadas
# con LC_ALL=C. Solo se fija el blob del proveedor (arriba); el contenido de las demás lo fijan la revisión y la batería.
PASO1_FUERA='backend/app/Providers/AppServiceProvider.php
backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php
backend/app/Services/Marketing/Ultron/ConversationMemory.php
backend/app/Services/Marketing/Ultron/ConversationMemoryService.php
backend/app/Services/Marketing/Ultron/UltronCommercialDeliveryReceipt.php
backend/app/Services/Marketing/Ultron/UltronCommitService.php
backend/tests/Feature/Marketing/UltronCheckCommitParityTest.php
backend/tests/Feature/Marketing/UltronCommercialAtomicCommitTest.php
backend/tests/Feature/Marketing/UltronCommercialDeliveryReceiptTest.php
backend/tests/Feature/Marketing/UltronContinuidadTrasVariosPlanesTest.php
backend/tests/Feature/Marketing/UltronRecorridoWhatsappSimuladoTest.php
backend/tests/Unit/Marketing/Ultron/CommercialTurnPolicyC1C9Test.php
backend/tests/fixtures/ultron-a4/panorama-c9-pt17.json'
PASO2_FUERA='backend/config/automation.php
backend/routes/marketing.php
backend/tests/Feature/Marketing/InternalSecretAuthoritySurfaceTest.php
backend/tests/Feature/Marketing/LimitadoresInternosTest.php'
# Los cuatro del paso 2, byte a byte los de la rama revisada de PT-15 (a994b050; revisados el 23-11 y otra vez el 30-11).
PASO2_BLOBS='backend/config/automation.php 9e2bdc409b5230bf0f42dfe229c6a8e392e4d78d
backend/routes/marketing.php 62e6e278e5cbb6df40fbc7119ab872a77393ce47
backend/tests/Feature/Marketing/InternalSecretAuthoritySurfaceTest.php efba9218b172e6b295daa1663e97bc1757c16705
backend/tests/Feature/Marketing/LimitadoresInternosTest.php b3854594a4c6cabecdf487a4c71ea691545e0462'
VIVAS='public const LIVE = [self::STATUS_REQUESTED, self::STATUS_AMBIGUOUS, self::STATUS_DIALING, self::STATUS_ACTIVE];'

g() { git -C "$L" "$@"; }
commit() { g rev-parse -q --verify "$1^{commit}" 2> /dev/null; }
util() { tr -d '\r' | sed -e '/^[[:space:]]*#/d' -e 's/[[:space:]]*$//' -e '/^$/d'; }   # = decl() del guion
fuera_de_docs() { g diff --name-only --no-renames "$1" "$2" | grep -v '^backend/docs/' | sort; }
mal=0
no() { echo "   ✗ $1"; mal=1; }
si() { echo "   ✓ $1"; }
uso() { sed -n '9,15p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

[ "$#" -ge 3 ] || uso
MODO=$1
N1=$(commit "$2") || { echo "N1 «$2» no es un commit de $L"; exit 2; }
case "$MODO" in
  proponer)
    C=$(commit "$3") || { echo "«$3» no es un commit de $L"; exit 2; }
    F=$(fuera_de_docs "$N1" "$C")
    echo "# Unidad 7 (pt-15), PASO 2: los ficheros del diff N1..N2 FUERA de backend/docs/, exactos (git diff --name-only"
    echo "# --no-renames, ordenados con LC_ALL=C). N1 = la integración 1 (paso 1, por hotfix-backend.sh); N2 = la integración 2."
    echo "# Lo genera comprobacion-produccion/unidad-7/u7-declaraciones.sh proponer. La documentación puede variar; esto, no."
    printf '%s\n' "$F"
    [ "$F" = "$PASO2_FUERA" ] || { echo "AVISO: no son los cuatro del paso 2 previstos: revisar la composición antes de confirmar" >&2; exit 1; }
    exit 0 ;;
  validar) [ "$#" = 4 ] || uso ;;
  *) uso ;;
esac
N2=$(commit "$3") || { echo "N2 «$3» no es un commit de $L"; exit 2; }
OUT=$4
[ -d "$OUT" ] || { echo "no existe la carpeta de salida $OUT"; exit 2; }
OUTR=$(cd "$OUT" && pwd -P); TOP=$(g rev-parse --show-toplevel 2> /dev/null || echo /nada)
case "$OUTR/" in "$TOP"/*) echo "la carpeta de salida está dentro del repositorio ($TOP): usa una temporal fuera"; exit 2 ;; esac

echo "DECLARACIONES DEL PASO 2 · N1 = $(g rev-parse --short=8 "$N1") · N2 = $(g rev-parse --short=8 "$N2") · $(date -u +%H:%M:%S) UTC"
echo "[a] los dos commits"
g merge-base --is-ancestor "$BASE" "$N1" && si "N1 desciende de ${BASE:0:8} (lo que servía producción antes del paso 1)" || no "N1 no desciende de ${BASE:0:8}"
[ "$N1" != "$N2" ] && g merge-base --is-ancestor "$N1" "$N2" && si "N2 desciende de N1: el paso 2 es un avance rápido" || no "N2 no desciende de N1 (o es el mismo commit)"
d=$(diff <(fuera_de_docs "$BASE" "$N1") <(printf '%s\n' "$PASO1_FUERA"))
[ -z "$d" ] && si "N1 frente a ${BASE:0:8}, fuera de docs/: exactamente los 13 ficheros del paso 1" || { no "N1 no es el paso 1 (fuera de docs/, - lo que trae N1 · + lo previsto):"; printf '%s\n' "$d" | grep '^[<>]' | sed 's/^</      -/; s/^>/      +/'; }

echo "[b] el limitador: registrado en N1 (paso 1) e idéntico en N2"
b1=$(g rev-parse -q --verify "$N1:$PROVEEDOR" 2> /dev/null || echo -); b2=$(g rev-parse -q --verify "$N2:$PROVEEDOR" 2> /dev/null || echo -)
[ "$b1" = "$BLOB_PROVEEDOR" ] && si "AppServiceProvider.php en N1 = ${BLOB_PROVEEDOR:0:12} (el revisado, con internal-marketing-ai-check)" || no "AppServiceProvider.php en N1 es ${b1:0:12}, no ${BLOB_PROVEEDOR:0:12}"
[ "$b2" = "$b1" ] && si "AppServiceProvider.php idéntico en N1 y en N2: el paso 2 no lo toca" || no "AppServiceProvider.php cambia de N1 a N2 (${b1:0:12} → ${b2:0:12})"
[ "$(g rev-parse "$BASE:$PROVEEDOR")" = "$BLOB_PROVEEDOR_BASE" ] && echo "   · en ${BASE:0:8} era ${BLOB_PROVEEDOR_BASE:0:12}, sin el limitador: lo trajo el paso 1"
n=$(g show "$N1:$PROVEEDOR" 2> /dev/null | grep -c "RateLimiter::for('internal-marketing-ai-check'")
[ "$n" = 1 ] && si "N1 registra RateLimiter::for('internal-marketing-ai-check', …) una vez" || no "N1 registra internal-marketing-ai-check $n veces (esperado 1)"

echo "[c] el diff del paso 2 (N1..N2)"
g diff --name-only --no-renames "$N1" "$N2" > "$OUT/u7-lista.txt"
fuera_de_docs "$N1" "$N2" > "$OUT/u7-fuera-de-docs.txt"
echo "   · lista: $(wc -l < "$OUT/u7-lista.txt" | tr -d ' ') ficheros ($(grep -c '^backend/docs/' "$OUT/u7-lista.txt") de docs) · sha256 $(shasum -a 256 "$OUT/u7-lista.txt" | cut -c1-64)"
d=$(diff "$OUT/u7-fuera-de-docs.txt" <(printf '%s\n' "$PASO2_FUERA"))
[ -z "$d" ] && si "fuera de docs/: exactamente los 4 del paso 2 (config/automation.php, routes/marketing.php y sus dos pruebas)" || { no "fuera de docs/ no son los 4 del paso 2 (- lo que trae · + lo previsto):"; printf '%s\n' "$d" | grep '^[<>]' | sed 's/^</      -/; s/^>/      +/'; }
p=$(grep -E '^backend/(app|config|routes|bootstrap|database)/' "$OUT/u7-fuera-de-docs.txt" | tr '\n' ' ')
[ "$p" = "backend/config/automation.php backend/routes/marketing.php " ] && si "producto: DOS ficheros (la clave y la ruta); el limitador ya está desplegado" || no "el producto del paso 2 no son los dos previstos: $p"
while read -r f b; do
  [ "$(g rev-parse -q --verify "$N2:$f" 2> /dev/null)" = "$b" ] && si "$(basename "$f") en N2 = ${b:0:12} (el de a994b050)" || no "$f en N2 no es ${b:0:12} (el revisado)"
done <<< "$PASO2_BLOBS"

echo "[d] el guion y las declaraciones de N2"
h=$(g show "$N2:$GUION" 2> /dev/null | shasum -a 256 | cut -c1-64)
[ "$h" = "$HUELLA_GUION" ] && si "deploy-cierre-lote.sh en N2: sha256 ${HUELLA_GUION:0:16}… (el revisado con --llamadas=abiertas)" || no "deploy-cierre-lote.sh en N2: sha256 ${h:0:16}…, no ${HUELLA_GUION:0:16}…"
for f in config rutas sin-filas fuera-de-docs; do
  g show "$N2:$DCL/$f.txt" > "$OUT/decl-$f.txt" 2> /dev/null || { no "N2 no trae $DCL/$f.txt"; : > "$OUT/decl-$f.txt"; }
done
[ "$(util < "$OUT/decl-config.txt")" = "$LINEA_CONFIG" ] && si "config.txt: una sola línea útil, $LINEA_CONFIG" || no "config.txt no declara exactamente $LINEA_CONFIG"
[ -z "$(util < "$OUT/decl-rutas.txt")" ] && si "rutas.txt: ninguna línea útil (la diferencia de route:list es vacía)" || no "rutas.txt declara rutas"
# NB-1 (revisión de seguridad del 30-11): el guion solo exige UNA línea que empiece por «voice_calls »; la exactitud la pone
# el kit, aquí y otra vez en u7-desplegar.sh antes de subir nada. Con las mismas reglas que decl() del guion.
[ "$(util < "$OUT/decl-sin-filas.txt")" = "$LINEA_VOZ" ] && si "sin-filas.txt: exactamente «$LINEA_VOZ» (NB-1)" || no "sin-filas.txt no es exactamente «$LINEA_VOZ»: [$(util < "$OUT/decl-sin-filas.txt" | paste -sd '|' -)]"
[ "$(util < "$OUT/decl-fuera-de-docs.txt" | sort)" = "$(cat "$OUT/u7-fuera-de-docs.txt")" ] && si "fuera-de-docs.txt de N2 = el calculado (4 ficheros)" || no "fuera-de-docs.txt de N2 no es el calculado: rehacerlo con «proponer»"
g show "$N2:backend/app/Models/Voice/VoiceCall.php" 2> /dev/null | grep -qF "$VIVAS" && si "esos cuatro estados son VoiceCall::LIVE en N2" || no "VoiceCall::LIVE de N2 ya no son esos cuatro estados: rehacer sin-filas.txt"

echo
[ "$mal" = 0 ] && { echo "DECLARACIONES DEL PASO 2: EN VERDE (en $OUT)"; exit 0; }
echo "DECLARACIONES DEL PASO 2: HAY FALLOS → NO DESPLEGAR"; exit 1
