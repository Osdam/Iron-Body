#!/usr/bin/env python3
"""Dos recuentos que faltan en aceptacion-c6.py: recortes por origen y forma del último borrador de los respaldos.
Uso: acept-detalle.py <casos.jsonl>"""
import collections
import json
import re
import sys

FRASE = "¿Qué planes tienen y cuánto cuesta la mensualidad?"
filas = [json.loads(x) for x in open(sys.argv[1], encoding="utf-8") if x.strip().startswith("{")]
planes = [f for f in filas if isinstance(f.get("engine"), dict) and [t.get("text") for t in ((f.get("scenario_snapshot") or {}).get("turns") or [])][-1:] == [FRASE]]
rec = collections.Counter()
forma = collections.Counter()
con_lista = collections.Counter()
for f in planes:
    e = f["engine"]
    fin = e.get("final") or {}
    u = (e.get("drafts") or [])[-1]
    k = len(set(re.findall(r"\{\{PLAN_[123]\}\}", u.get("text") or "")))
    if fin.get("trimmed"):
        rec[f"{fin.get('origin')} · {k} marcador(es)"] += 1
    con_lista[f"{'lista (2 o 3 planes)' if k >= 2 else 'un solo plan o ninguno'} → {fin.get('origin')}"] += 1
    if fin.get("origin") != "model":
        forma[f"{k} marcador(es) · causa {fin.get('cause')} · códigos {','.join(fin.get('codes') or []) or '-'}"] += 1
print("recortes de la pregunta final, por origen y forma:", dict(rec) or "ninguno")
print("último borrador → qué saldría:", dict(con_lista))
print("los respaldos, por forma del último borrador:", dict(forma))
