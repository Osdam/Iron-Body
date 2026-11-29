#!/usr/bin/env bash
# Corre las pruebas nuevas o cambiadas de la revisión final en un árbol (el de trabajo o la copia sin el cambio)
# y lista cada caso con su resultado, desde el JUnit.
# Uso: nuevas.sh <ruta del backend> <nombre de la salida>
set -uo pipefail
B="$1"; NOMBRE="$2"
OUT=/private/tmp/claude-501/-Users-alejodev-Documents-Dev-IRON-BODY-Iron-Body-Crm/f97300da-2eb3-4c26-8be8-cf5c85f99353/scratchpad/revfinal/nuevas
mkdir -p "$OUT"
cd "$B" || exit 2
F='test_respaldo_de_precios_entero_nunca_suelta_un_plan|test_verify_con_la_lista_del_servidor_sigue_la_tabla_de_1_3|test_verify_ve_un_plan_que_ya_no_se_vende|test_place_absorbe_una_llave_pegada_a_cada_lado|test_con_la_insercion_sin_ranura_apagada|test_i1a_|test_i1b_|test_i1c_|test_i3_las_notas|test_menor1_|test_menor2_|test_e10_con_herramientas|test_t4b_la_prediccion_del_texto_final_es_la_del_commit|test_con_el_compilador_8_'
: > "$OUT/$NOMBRE.txt"
i=0
for f in tests/Unit/Marketing/Ultron/UltronReplyFitterTest.php tests/Unit/Marketing/Ultron/UltronPlansOverviewComposeTest.php tests/Feature/Marketing/UltronListaDelServidorTest.php tests/Feature/Marketing/UltronCheckCommitParityTest.php tests/Feature/Marketing/StudioLabEngineCheckParityTest.php tests/Feature/Marketing/UltronA4LongitudYPreciosTest.php; do
  i=$((i+1))
  nice -n 10 php -d memory_limit=2G vendor/bin/phpunit --no-progress --filter "/$F/" --log-junit "$OUT/$NOMBRE-$i.xml" "$f" > /dev/null 2>&1
  python3 -I - "$OUT/$NOMBRE-$i.xml" >> "$OUT/$NOMBRE.txt" <<'PY'
import sys, xml.etree.ElementTree as ET
raiz = ET.parse(sys.argv[1]).getroot()
for tc in raiz.iter('testcase'):
    estado = 'OK'
    for tipo in ('failure', 'error'):
        nodo = tc.find(tipo)
        if nodo is not None:
            primera = (nodo.text or '').strip().splitlines()
            motivo = next((l for l in primera if l.strip() and not l.startswith('Tests\\')), '')
            estado = f"{tipo.upper()}: {motivo[:160]}"
    clase = tc.get('class', '').rsplit('\\', 1)[-1]
    print(f"{estado:<12.200} | {clase}::{tc.get('name')}")
PY
done
echo "TOTAL: $(grep -c '' "$OUT/$NOMBRE.txt") casos · OK $(grep -c '^OK ' "$OUT/$NOMBRE.txt") · rojos $(grep -vc '^OK ' "$OUT/$NOMBRE.txt")" >> "$OUT/$NOMBRE.txt"
