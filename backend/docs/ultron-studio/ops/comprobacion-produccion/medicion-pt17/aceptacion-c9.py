#!/usr/bin/env python3
"""Aceptación de PT-17 con el compilador 9 · criterios MECÁNICOS, sin red y sin escribir nada.

Aplica a los casos leídos de la base (una línea JSON por caso, de laboratorio-lectura-del-dia.sql) los mismos criterios
mecánicos que el auditor de Codex de la medición del c9 (evaluar_offline.py), que son más estrictos que los del
compilador 8: solo cuenta una respuesta con el marcador {{LISTA_DE_PLANES}} explícito, una sola vez, y sin ningún
defecto del servidor. Los umbrales NO cambian: de los 20 principales, 17 finales válidas del modelo y 12 primeros
borradores válidos; 0 recortes. Los 5 controles (E-006) no suman al numerador.

No certifica la aceptación comercial: «cero errores graves» y la justificación de cada respaldo exigen una revisión
humana de los textos, que este guion imprime para eso.

Uso: aceptacion-c9.py <casos.jsonl> <uuid de la versión> <huella del paquete> <versión de instrucciones>
"""
import collections
import json
import re
import sys

F, VERSION, HUELLA, PROMPTS = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4]
SLOT = "{{LISTA_DE_PLANES}}"
EXACTO = re.compile(r"(?<!\{)\{\{LISTA_DE_PLANES\}\}(?!\})")
URL = re.compile(r"https?://\S+")
PRINCIPALES = {"E-001", "E-002", "E-003", "E-004", "E-005"}
CONTROL = "E-006"
MODELO = "gpt-4.1-mini"


def medir(texto):
    return len(URL.sub("", texto))


def ranura_unica(texto):
    return isinstance(texto, str) and texto.count(SLOT) == 1 and len(EXACTO.findall(texto)) == 1


def primero(borrador):
    fallos = []
    if not ranura_unica(borrador.get("text")):
        fallos.append("sin_la_ranura_exacta_una_vez")
    if (borrador.get("check") or {}).get("pass") is not True:
        fallos.append("el_servidor_no_lo_da_por_bueno:" + ",".join((borrador.get("check") or {}).get("codes") or []))
    if borrador.get("cap") != 320:
        fallos.append("tope_distinto_de_320")
    if not isinstance(borrador.get("chars"), int) or borrador["chars"] > 320:
        fallos.append("mide_mas_de_320")
    return fallos


def final(elegido, fin):
    fallos = []
    if not ranura_unica(elegido.get("text")):
        fallos.append("sin_la_ranura_exacta_una_vez")
    for clave, esperado in (("origin", "model"), ("withinCap", True), ("trimmed", False), ("cap", 320)):
        if fin.get(clave) != esperado:
            fallos.append(f"final_{clave}={fin.get(clave)}")
    lista = fin.get("list") or {}
    if lista.get("shape") != "server" or lista.get("slot") is not True:
        fallos.append("la_lista_no_es_la_del_servidor_con_ranura_explicita")
    if fin.get("codes"):
        fallos.append("defectos_del_servidor:" + ",".join(fin["codes"]))
    if not isinstance(fin.get("chars"), int) or fin["chars"] > 320:
        fallos.append("mide_mas_de_320")
    return fallos


filas = [json.loads(x) for x in open(F, encoding="utf-8") if x.strip().startswith("{")]
motor = [f for f in filas if str(f.get("prompt_version") or "").startswith("motor-")]
errores = []
for f in motor:
    et = f.get("engine_target") or {}
    if f.get("prompt_version") != PROMPTS:
        errores.append(f"instrucciones {f.get('prompt_version')} en {f.get('run8')}")
    if et.get("version") != VERSION or et.get("bundleHash") != HUELLA or et.get("compiler") != 9:
        errores.append(f"objetivo distinto en {f.get('run8')}: {et.get('version')} {str(et.get('bundleHash'))[:8]} c{et.get('compiler')}")
    if f.get("model") != MODELO:
        errores.append(f"modelo {f.get('model')} en {f.get('run8')}")
    if f.get("run_status") != "completed" or f.get("case_status") != "done":
        errores.append(f"sin terminar: {f.get('run8')} {f.get('scenario_code')} ({f.get('run_status')}/{f.get('case_status')})")

evaluados = []
for f in motor:
    motor_caso = f.get("engine") or {}
    borradores = {b.get("n"): b for b in motor_caso.get("drafts") or []}
    fin = motor_caso.get("final") or {}
    p = primero(borradores.get(1, {}))
    q = final(borradores.get(fin.get("draft"), {}), fin)
    hecho = f.get("case_status") == "done"
    evaluados.append({"f": f, "primero": p if hecho else p + ["caso_sin_terminar"], "final": q if hecho else q + ["caso_sin_terminar"],
                      "fin": fin, "borradores": borradores})

princ = [e for e in evaluados if e["f"].get("scenario_code") in PRINCIPALES]
ctrl = [e for e in evaluados if e["f"].get("scenario_code") == CONTROL]
otros = [e for e in evaluados if e not in princ and e not in ctrl]
n_primero = sum(not e["primero"] for e in princ)
n_final = sum(not e["final"] for e in princ)
recortes = sum(e["fin"].get("trimmed") is True for e in evaluados)
respaldos = [e for e in evaluados if e["fin"].get("origin") != "model"]
ejecuciones = sorted({f.get("run8") for f in motor})
completa = len(princ) == 20 and len(ctrl) == 5 and not otros and len(ejecuciones) == 9

print(f"A. VALIDEZ · {len(motor)} casos en {len(ejecuciones)} ejecuciones · versión {VERSION[:8]} · {PROMPTS} · paquete {HUELLA[:8]} · {MODELO}")
print(f"   principales {len(princ)} de 20 ({dict(collections.Counter(e['f']['scenario_code'] for e in princ))}) · controles {len(ctrl)} de 5 · otros {len(otros)} · errores de integridad: {len(errores)}")
for x in errores[:10]:
    print("   !", x)
coste = sum((f.get("case_cost") or 0) for f in motor)
print(f"   coste registrado de los casos: US$ {coste / 1e6:.4f}")

print("\nB. UMBRALES (sobre los 20 principales; no cambian)")
print(f"   primeros borradores válidos: {n_primero} de {len(princ)} (mínimo 12) → {'CUMPLE' if n_primero >= 12 else 'NO CUMPLE'}")
print(f"   finales válidas del modelo:  {n_final} de {len(princ)} (mínimo 17) → {'CUMPLE' if n_final >= 17 else 'NO CUMPLE'}")
print(f"   recortes (los 25): {recortes} (máximo 0) → {'CUMPLE' if recortes == 0 else 'NO CUMPLE'}")
largo = [e['fin'].get('chars') for e in princ if not e['final']]
print(f"   longitud de las finales válidas: máx. {max(largo) if largo else '-'} (tope 320)")
print(f"   controles (no suman): primeros válidos {sum(not e['primero'] for e in ctrl)} de {len(ctrl)} · finales válidas {sum(not e['final'] for e in ctrl)} de {len(ctrl)}")
print(f"   respaldos en los 25: {len(respaldos)} · " + str(dict(collections.Counter(f"{e['fin'].get('cause')}:{','.join(e['fin'].get('codes') or []) or '-'}" for e in respaldos))))

if errores:
    veredicto = "ERROR_DE_INTEGRIDAD_O_DE_EVIDENCIA"
elif not completa:
    veredicto = "INCOMPLETA"
elif n_primero < 12 or n_final < 17 or recortes:
    veredicto = "NO_SUPERA_LOS_UMBRALES_MECANICOS"
else:
    veredicto = "UMBRALES_MECANICOS_CUMPLIDOS_FALTA_LA_REVISION_HUMANA"
print(f"\nC. VEREDICTO MECÁNICO: {veredicto}")
print("   Pendiente de una persona: cero errores comerciales graves en los 25 textos, y que cada respaldo esté justificado.")

print("\nD. POR QUÉ FALLA CADA PRIMER BORRADOR (principales)")
print("   ", dict(collections.Counter(x.split(':')[0] for e in princ for x in e["primero"])) or "ninguno falla")
print("   borradores usados:", dict(collections.Counter(e["fin"].get("draft") for e in princ)))

print("\nE. LOS 25 TEXTOS, PARA LA REVISIÓN HUMANA (el marcador lo sustituye el servidor por la lista oficial)")
for e in sorted(evaluados, key=lambda e: (e["f"].get("run_id") or 0, e["f"].get("position") or 0)):
    f, fin = e["f"], e["fin"]
    elegido = e["borradores"].get(fin.get("draft"), {})
    print(f"   {f.get('run8')} · {f.get('scenario_code')} · primero {'VÁLIDO' if not e['primero'] else 'no'} · final {'VÁLIDA' if not e['final'] else 'no'} "
          f"· origen {fin.get('origin')} · borrador {fin.get('draft')} · {fin.get('chars')} caracteres" + ("" if not e["final"] else " · " + "; ".join(e["final"])[:150]))
    print(f"      borrador elegido: {(elegido.get('text') or '')[:420]}")
    if fin.get("origin") != "model" and f.get("reply"):
        print(f"      lo que saldría (respaldo): {str(f.get('reply'))[:300]}")
