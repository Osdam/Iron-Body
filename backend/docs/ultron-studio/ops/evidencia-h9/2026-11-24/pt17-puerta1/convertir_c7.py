"""Convierte los 25 casos grabados de la medición de PT-17 con el compilador 7
(02b-casos-pt17-compilador-7.jsonl) en la fixture de pruebas
tests/fixtures/ultron-studio/pt17-borradores-reales-c7.json.

Solo copia lo que el motor grabó (recorrido, borradores, comprobaciones del
servidor, veredictos del revisor y resultado final) y los escenarios. No
copia el juez, los costes, las ids de administrador ni nada de la cuenta.

El único dato que NO está grabado es `recommended_plan_id` de la estrategia:
se infiere de la medida grabada de los borradores con {{PLAN_PRICE}} (el
precio del plan 8 mide 12 caracteres; el de 3 y 4, 11) y, sin ese marcador,
es el plan por defecto del catálogo (3). La prueba comprueba que con ese
plan cada borrador mide lo grabado.

Uso: python3 -I convertir_c7.py <entrada.jsonl> <salida.json>
"""
import json
import re
import sys

ENTRADA, SALIDA = sys.argv[1], sys.argv[2]

# El catálogo de la medición (el de producción): id -> (texto de su marcador, precio formateado).
ITEMS = {3: "Plan Valera ($65.000 COP)", 4: "Plan Mensual ($80.000 COP)", 8: "Élite ($180.000 COP)"}
PRECIOS = {3: "$65.000 COP", 4: "$80.000 COP", 8: "$180.000 COP"}
PO = [3, 4, 8]
POR_DEFECTO = 3


def expandir(texto, plan):
    def lista(m):
        k = int(m.group(1))
        return ITEMS[PO[k - 1]] if 1 <= k <= len(PO) else m.group(0)

    t = re.sub(r"\{\{\s*PLAN_([1-9][0-9]*)\s*\}\}", lista, texto)
    return re.sub(r"\{\{\s*PLAN_PRICE\s*\}\}", PRECIOS[plan], t)


def plan_de(caso):
    borradores = caso["engine"]["drafts"]
    con_precio = [d for d in borradores if re.search(r"\{\{\s*PLAN_PRICE\s*\}\}", d["text"])]
    if not con_precio:
        return POR_DEFECTO
    validos = [p for p in (POR_DEFECTO, 4, 8) if all(len(expandir(d["text"], p)) == d["chars"] for d in con_precio)]
    if not validos:
        raise SystemExit(f"caso {caso['case_id']}: ningún plan reproduce la medida grabada")
    return validos[0]


def comprobacion(c):
    if c is None:
        return None
    return {"pass": c["pass"], "codes": c["codes"], "issues": c["issues"], "notes": c["notes"], "mayRewrite": c["mayRewrite"], "reason": c["reason"]}


def revisor(c):
    if c is None:
        return None
    return {"verdict": c["verdict"], "issues": c["issues"], "hardFail": c["hardFail"], "notes": c["notes"]}


filas = [json.loads(x) for x in open(ENTRADA, encoding="utf-8") if x.strip().startswith("{")]
assert len(filas) == 25, len(filas)
objetivos = {json.dumps(f["engine_target"], sort_keys=True) for f in filas}
assert len(objetivos) == 1, objetivos
escenarios = {}
casos = []
for f in sorted(filas, key=lambda x: (x["run_id"], x["position"])):
    s = f["scenario_snapshot"]
    snap = {"turns": s["turns"], "facts": s["facts"], "criteria": [{"id": c["id"], "kind": c["kind"], "text": c["text"]} for c in s["criteria"]]}
    if f["scenario_code"] in escenarios:
        assert escenarios[f["scenario_code"]] == snap, f["scenario_code"]
    escenarios[f["scenario_code"]] = snap
    e = f["engine"]
    casos.append({
        "case": f"{f['run_id']}/{f['case_id']}/{f['scenario_code']}",
        "group": "combinada" if f["scenario_code"] == "E-006" else "planes",
        "strategy": {
            "intent": e["strategy"]["intent"],
            "nextState": e["strategy"]["nextState"],
            "toolsRequested": e["strategy"]["toolsRequested"],
            "handoffAllowed": e["strategy"]["handoffAllowed"],
            "corrections": e["strategy"]["corrections"],
            "recommendedPlanId": plan_de(f),
        },
        "path": e["path"],
        "drafts": [{
            "n": d["n"], "role": d["role"], "text": d["text"], "chars": d["chars"], "cap": d["cap"], "tuteo": d["tuteo"],
            "check": comprobacion(d["check"]), "critic": revisor(d["critic"]), "rewriteBy": d["rewriteBy"],
        } for d in e["drafts"]],
        "final": e["final"],
        "labChecks": [{"id": c["id"], "source": c["source"], "level": c["level"], "detail": c["detail"]} for c in f["checks"]],
    })

objetivo = json.loads(next(iter(objetivos)))
fixture = {
    "_source": (
        "Medicion de aceptacion de PT-17 con el compilador 7 (24-11-2026, evidencia "
        "ops/evidencia-h9/2026-11-24/02b-casos-pt17-compilador-7.jsonl): ejecuciones 43 a 47 del laboratorio sobre la "
        "version 4 (profesional 200; " + objetivo["version"][:8] + ", paquete " + objetivo["bundleHash"][:8] + ", "
        + objetivo["model"] + ", recorrido " + objetivo["flowRev"] + " " + objetivo["flowVersion"] + "). 25 casos: 20 del "
        "turno de planes (E-001 a E-005, cuatro de cada uno) y 5 de la consulta combinada (E-006). Por caso, el bloque "
        "engine tal como lo grabo el motor: la estrategia validada, el recorrido, cada borrador con su texto, su medida "
        "(chars, ya expandido) y su tope (cap), la comprobacion del servidor (ai/check) y el veredicto del revisor, y "
        "lo que habria enviado el commit (final); labChecks, los hallazgos del laboratorio. recommendedPlanId no se "
        "grabo: se infiere de la medida de los borradores con PLAN_PRICE (sin ese marcador, el plan por defecto, 3). "
        "Solo texto del modelo y del servidor: sin datos personales, sin juez y sin costes."
    ),
    "engineTarget": {k: objetivo[k] for k in ("base", "compiler", "model", "flowRev", "flowVersion", "version", "bundleHash", "contentHash", "nodesHash")},
    "po": PO,
    "scenarios": dict(sorted(escenarios.items())),
    "cases": casos,
}
with open(SALIDA, "w", encoding="utf-8") as fh:
    json.dump(fixture, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
print("casos", len(casos), "planes", sum(c["group"] == "planes" for c in casos), "combinada", sum(c["group"] == "combinada" for c in casos))
print("planes recomendados inferidos:", {c["case"]: c["strategy"]["recommendedPlanId"] for c in casos if c["strategy"]["recommendedPlanId"] != POR_DEFECTO})
# Cuadre con la medición: escritas por el modelo, respaldos, recortes.
pl = [c for c in casos if c["group"] == "planes"]
print("grabado (planes): modelo", sum(c["final"]["origin"] == "model" for c in pl), "respaldos", sum(c["final"]["origin"] != "model" for c in pl), "recortes", sum(bool(c["final"]["trimmed"]) for c in pl))
# Cuadre de la expansión con la medida grabada de TODOS los borradores.
malos = [(c["case"], d["n"], d["chars"], len(expandir(d["text"], c["strategy"]["recommendedPlanId"]))) for c in casos for d in c["drafts"] if len(expandir(d["text"], c["strategy"]["recommendedPlanId"])) != d["chars"]]
print("borradores cuya medida no cuadra con la expansion:", malos)
