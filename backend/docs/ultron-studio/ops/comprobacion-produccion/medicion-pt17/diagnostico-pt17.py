#!/usr/bin/env python3
"""Diagnóstico focalizado de PT-17 con las 25 muestras ya guardadas de la medición del compilador 6 (sin red):
qué hace el primer borrador según la etapa que eligió el estratega, qué le dijo el servidor, y la consulta combinada.
Uso: diag-pt17.py <acept-datos.jsonl>"""
import collections
import json
import re
import sys

FRASE = "¿Qué planes tienen y cuánto cuesta la mensualidad?"
filas = [json.loads(x) for x in open(sys.argv[1], encoding="utf-8") if x.strip().startswith("{") and isinstance(json.loads(x).get("engine"), dict)]
MARC = re.compile(r"\{\{PLAN_[123]\}\}")
UNO = re.compile(r"encaja|recomiendo|le recomendar|destacad|ideal para usted|el plan que mejor", re.I)


def frase(f):
    return [t.get("text") for t in ((f.get("scenario_snapshot") or {}).get("turns") or [])][-1]


def corta(s, n):
    s = (s or "-").replace("\n", " ")
    return s if len(s) <= n else s[:n] + "…"


planes = [f for f in filas if frase(f) == FRASE]
comb = [f for f in filas if frase(f) != FRASE]
print("1. ESTRATEGA · intención y etapa:", dict(collections.Counter(f"{(f['engine'].get('strategy') or {}).get('intent')} / {(f['engine'].get('strategy') or {}).get('nextState')}" for f in planes)), "· combinada:", dict(collections.Counter(f"{(f['engine'].get('strategy') or {}).get('intent')} / {(f['engine'].get('strategy') or {}).get('nextState')}" for f in comb)))
print("   claves de engine.strategy:", sorted((planes[0]['engine'].get('strategy') or {}).keys()), "· correcciones:", collections.Counter(len((f['engine'].get('strategy') or {}).get('corrections') or []) for f in filas))

print("\n2. EL PRIMER BORRADOR (turno de planes, 20)")
t = collections.Counter(); todos = collections.Counter(); pregs = collections.Counter(); bcod = collections.Counter()
for f in planes:
    ds = f["engine"]["drafts"]
    d = ds[0]
    k = len(set(MARC.findall(d.get("text") or "")))
    cods = (d.get("check") or {}).get("codes") or []
    t[f"{k} marcador(es) · {'recomienda UNO' if UNO.search(d.get('text') or '') else 'no recomienda uno'} · etapa {(f['engine'].get('strategy') or {}).get('nextState')}"] += 1
    m = re.findall(r"¿[^?]*\?", d.get("text") or "")
    pregs["cierra con pregunta de descubrimiento" if m and re.search(r"lograr|objetivo|experiencia|entrenad|primera vez|busca", m[-1], re.I) else ("otra pregunta" if m else "sin pregunta")] += 1
    for x in ds:
        for c in (x.get("check") or {}).get("codes") or []:
            todos[f"borrador {x.get('n')}: {c}"] += 1
            if "benefit" in c:
                bcod[c] += 1
for k, v in sorted(t.items(), key=lambda x: -x[1]):
    print(f"   {v:>2} × {k}")
print("   cierre del primer borrador:", dict(pregs))
print("   defectos del servidor por borrador:", dict(sorted(todos.items())))
print("   códigos de beneficio mal atribuido en cualquier borrador (planes y combinada):", dict(bcod) or "ninguno", "·", sum(1 for f in filas for x in f['engine']['drafts'] for c in ((x.get('check') or {}).get('codes') or []) if 'benefit' in c))
solo_largo = [f for f in planes if ((f["engine"]["drafts"][0].get("check") or {}).get("codes") or []) == ["length_over_cap"]]
print(f"   primeros borradores cuyo ÚNICO defecto fue la longitud: {len(solo_largo)} · sus longitudes: {sorted(f['engine']['drafts'][0].get('chars') or 0 for f in solo_largo)} · tope que les aplicó el servidor: {sorted(set(str((f['engine']['drafts'][0]).get('cap')) for f in solo_largo))}")
ej = next((f for f in planes if len(set(MARC.findall(f['engine']['drafts'][0].get('text') or ''))) <= 1), None)
if ej:
    d = ej["engine"]["drafts"][0]
    print("   ejemplo de primer borrador con un solo plan:", corta(d.get("text"), 300))
    print("   lo que le contestó el servidor:", corta((d.get("check") or {}).get("notes"), 330))
ej2 = next((f for f in planes if len(set(MARC.findall(f['engine']['drafts'][0].get('text') or ''))) >= 2), None)
if ej2:
    d = ej2["engine"]["drafts"][0]
    print("   ejemplo de primer borrador CON lista:", f"({d.get('chars')} caracteres, códigos {(d.get('check') or {}).get('codes')})", corta(d.get("text"), 330))

print("\n3. LA CONSULTA COMBINADA (5), borrador a borrador")
for f in sorted(comb, key=lambda x: x["created_at"]):
    ds = f["engine"]["drafts"]
    print("   " + f["run8"] + " · " + " → ".join(f"b{d.get('n')}: {len(set(MARC.findall(d.get('text') or '')))} marc., {d.get('chars')} car., {','.join((d.get('check') or {}).get('codes') or []) or 'sin defecto'}" for d in ds))
d = sorted(comb, key=lambda x: x["created_at"])[0]["engine"]["drafts"][0]
print("   primer borrador de la primera:", corta(d.get("text"), 300))
print("   nota del servidor:", corta((d.get("check") or {}).get("notes"), 360))
