#!/usr/bin/env python3
"""MEDICIÓN DE ACEPTACIÓN DE PT-17 (compilador 6): cuenta lo leído en producción (solo lectura) con
laboratorio-lectura-del-dia.sql y lo compara con los umbrales aprobados. No llama a nada.
Uso: aceptacion-c6.py <casos.jsonl> <uuid de la versión> <huella del paquete> <compilador>"""
import collections
import json
import re
import sys
from datetime import datetime, timedelta

F, VERSION, HUELLA, COMP = sys.argv[1], sys.argv[2], sys.argv[3], int(sys.argv[4])
FRASE = "¿Qué planes tienen y cuánto cuesta la mensualidad?"
COMBINADA = "¿Qué planes tienen y abren los domingos?"
filas = [json.loads(x) for x in open(F, encoding="utf-8") if x.strip().startswith("{")]
motor = [f for f in filas if str(f.get("prompt_version") or "").startswith("motor-")]


def bog(ts):
    return (datetime.fromisoformat(ts) - timedelta(hours=5)).strftime("%H:%M:%S") if ts else "?"


def frase(f):
    t = [x.get("text") for x in ((f.get("scenario_snapshot") or {}).get("turns") or [])]
    return t[-1] if t else None


def de_lista(cods):
    return [c for c in (cods or []) if c.split("/")[0] in ("plans_overview", "policy_plans_overview")]


def plano(s, n=330):
    s = (s or "-").replace("\n", " ")
    return s if len(s) <= n else s[:n] + "…"


def eng(f):
    return f.get("engine") if isinstance(f.get("engine"), dict) else None


def fin(f):
    return (eng(f) or {}).get("final") or {}


def valida(f):
    return fin(f).get("origin") == "model" and not de_lista(fin(f).get("codes"))


def primer(f):
    ds = (eng(f) or {}).get("drafts") or []
    return bool(ds) and (ds[0].get("check") or {}).get("pass") is True


runs = []
for f in sorted(motor, key=lambda x: (x["created_at"], x.get("position") or 0)):
    if f["run8"] not in runs:
        runs.append(f["run8"])
malos = [(f["run8"], f.get("scenario_code")) for f in motor if (f.get("engine_target") or {}).get("version") != VERSION or (f.get("engine_target") or {}).get("bundleHash") != HUELLA or (f.get("engine_target") or {}).get("compiler") != COMP or f.get("model") != "gpt-4.1-mini"]
planes = [f for f in motor if frase(f) == FRASE]
comb = [f for f in motor if frase(f) == COMBINADA]
costes = {}
for f in filas:
    costes[f["run8"]] = (f.get("run_cost") or 0) / 1e6
print(f"A. VALIDEZ · {len(motor)} casos del recorrido del motor en {len(runs)} ejecuciones ({bog(min(f['created_at'] for f in motor))}–{bog(max(f['created_at'] for f in motor))} Bogotá) · todos sobre la versión {VERSION[:8]}, paquete {HUELLA[:8]}, compilador {COMP}, gpt-4.1-mini: {'SÍ' if not malos else 'NO ' + str(malos)}")
print(f"   turno de planes: {len(planes)} muestras ({dict(sorted(collections.Counter(f.get('scenario_code') for f in planes).items()))}) · consulta combinada: {len(comb)} muestras ({sorted(set(f.get('scenario_code') for f in comb))}) · otras: {len(motor) - len(planes) - len(comb)} · coste total US$ {sum(costes.values()):.4f}")


def bloque(nombre, casos):
    n = len(casos)
    con = [c for c in casos if eng(c)]
    v = sum(valida(c) for c in casos)
    p = sum(primer(c) for c in casos)
    cods = collections.Counter(k for c in con for d in eng(c).get("drafts") or [] for k in ((d.get("check") or {}).get("codes") or []))
    hard = sum(1 for c in con for d in eng(c).get("drafts") or [] if (d.get("critic") or {}).get("hardFail") and not de_lista((d.get("check") or {}).get("codes")))
    resp = [c for c in con if fin(c).get("origin") != "model"]
    injust = [c for c in resp if not (fin(c).get("codes") or []) and not any((d.get("critic") or {}).get("hardFail") for d in eng(c).get("drafts") or [])]
    largo = [fin(c).get("chars") or 0 for c in con if fin(c).get("origin") == "model"]
    print(f"   {nombre}: {n} muestras · escritas por el modelo con lista válida {v} ({100 * v / max(1, n):.0f} %) · válidas al primer borrador {p} ({100 * p / max(1, n):.0f} %) · sin resultado {n - len(con)}")
    print(f"      price_written {sum(x for k, x in cods.items() if 'price_written' in k)} · unknown_marker {sum(x for k, x in cods.items() if 'unknown_marker' in k)} · fallo grave del revisor sobre lista válida {hard} · recortadas {sum(1 for c in con if fin(c).get('trimmed'))}"
          f" · longitud final de las del modelo: máx. {max(largo) if largo else '-'} (≤ 320: {sum(x <= 320 for x in largo)} de {len(largo)}) · respaldos {len(resp)} ({dict(collections.Counter(str(fin(c).get('cause')) for c in resp))}) · injustificados (borrador sin defecto del servidor ni fallo grave) {len(injust)}")
    return con


print("\nB. TURNO DE PLANES CONTRA LOS UMBRALES (≥ 17 de 20 del modelo; ≥ 12 de 20 al primer borrador; 0; 0; 0; ≤ 320; 0 recortes; 0 respaldos injustificados)")
previstas = [c for c in planes if c["run8"] in runs[:4]]
bloque("las 20 previstas (cuatro primeras ejecuciones)", previstas)
con = bloque(f"todas las de planes ({len(planes)})", planes)

print("\nC. DÓNDE SE PIERDEN (turno de planes, casos con detalle)")
d1 = collections.Counter(); borr = collections.Counter(); mot = collections.Counter(); est = collections.Counter(); ver = collections.Counter(); dfin = collections.Counter(); marc = collections.Counter(); preg = 0
for c in con:
    ds = eng(c).get("drafts") or []
    borr[len(ds)] += 1
    est[(eng(c).get("strategy") or {}).get("nextState")] += 1
    for k in (ds[0].get("check") or {}).get("codes") or []:
        d1[k] += 1
    for k in fin(c).get("codes") or []:
        dfin[k] += 1
    u = ds[-1]
    marc[len(set(re.findall(r"\{\{PLAN_[123]\}\}", u.get("text") or "")))] += 1
    preg += "¿" in (u.get("text") or "")
    for d in ds:
        cr = d.get("critic") or {}
        if cr.get("verdict"):
            ver[f"borrador {d.get('n')}: {cr.get('verdict')}"] += 1
            if cr.get("verdict") == "fail":
                for x in cr.get("issues") or []:
                    mot[x] += 1
l1 = sorted(d.get("chars") or 0 for c in con for d in (eng(c).get("drafts") or [])[:1])
print(f"   borradores usados: {dict(sorted(borr.items()))} · etapa del estratega: {dict(est)} · primer borrador: mediana {l1[len(l1) // 2] if l1 else '-'} caracteres, máx. {l1[-1] if l1 else '-'}")
print(f"   defectos del primer borrador: {dict(d1.most_common()) or 'ninguno'} · defectos del texto final: {dict(dfin.most_common()) or 'ninguno'}")
print(f"   veredictos del revisor: {dict(sorted(ver.items()))} · motivos de sus rechazos: {dict(mot.most_common()) or 'ninguno'}")
print(f"   planes con marcador en el último borrador: {dict(sorted(marc.items(), reverse=True))} · últimos borradores con pregunta de cierre: {preg} de {len(con)}")

print("\nD. CONSULTA COMBINADA («¿Qué planes tienen y abren los domingos?»)")
bloque("combinada", comb)
for c in sorted(comb, key=lambda x: x["created_at"]):
    e = eng(c)
    if not e:
        print(f"   {c['run8']} · sin resultado ({c.get('error_code')})"); continue
    ds = e.get("drafts") or []
    u = ds[-1]
    print(f"   {c['run8']} · {len(ds)} borrador(es) · saldría: {fin(c).get('origin')} ({fin(c).get('cause') or '-'}) · {fin(c).get('chars')} caracteres · códigos {fin(c).get('codes') or '-'} · revisor {((u.get('critic') or {}).get('verdict')) or '-'} {((u.get('critic') or {}).get('issues')) or ''}")
    print(f"      texto: {plano(u.get('text'))}")

print("\nE. CINCO RESPUESTAS DEL TURNO DE PLANES (para leer su naturalidad; los marcadores los sustituye el servidor por nombre y precio)")
for c in [x for x in con if fin(x).get("origin") == "model"][:5] or con[:5]:
    u = (eng(c).get("drafts") or [])[-1]
    print(f"   {c['run8']} · {c.get('scenario_code')} · borrador {u.get('n')} · {fin(c).get('chars')} caracteres · {fin(c).get('origin')}: {plano(u.get('text'))}")
if any(fin(c).get("origin") != "model" for c in con):
    print("\nF. TRES DE LAS QUE ACABARÍAN EN RESPALDO (último borrador y nota del revisor)")
    for c in [x for x in con if fin(x).get("origin") != "model"][:3]:
        u = (eng(c).get("drafts") or [])[-1]
        cr = u.get("critic") or {}
        print(f"   {c['run8']} · {c.get('scenario_code')} · {fin(c).get('chars')} caracteres · causa {fin(c).get('cause')} · códigos {fin(c).get('codes') or '-'}: {plano(u.get('text'), 260)}")
        print(f"      revisor {cr.get('verdict')} {cr.get('issues') or ''}: {plano(cr.get('notes'), 240)}")
