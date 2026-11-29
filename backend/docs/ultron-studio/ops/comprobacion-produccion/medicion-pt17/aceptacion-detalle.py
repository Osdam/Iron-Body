#!/usr/bin/env python3
"""Recuentos que faltan en aceptacion-pt17.py: recortes por origen, forma del último borrador de los respaldos y, con el
compilador 8 (puerta 2, §3.5 y §6 de la especificación), la forma de la lista de cada respuesta. Hay tres formas:
- A: los marcadores {{PLAN_k}};
- B con ranura: {{LISTA_DE_PLANES}};
- B sin ranura: la lista la inserta el servidor.
Las tres salen de `final.list` = {shape: markers|server, slot}. Antes del compilador 8 no hay `final.list`.
Solo informa; los umbrales los aplica aceptacion-pt17.py y no cambian.
Uso: aceptacion-detalle.py <casos.jsonl>"""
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
formas = collections.Counter()
sin_ranura_del_modelo = 0


def forma_de_la_lista(fin):
    lista = fin.get("list")
    if not isinstance(lista, dict):
        return "sin lista del servidor (compilador 7 o anterior)"
    if lista.get("shape") == "markers":
        return "forma A (marcadores)"
    return "forma B con ranura" if lista.get("slot") else "forma B sin ranura"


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
    nombre = forma_de_la_lista(fin)
    formas[f"{nombre} → {fin.get('origin')}"] += 1
    if nombre == "forma B sin ranura" and fin.get("origin") == "model":
        sin_ranura_del_modelo += 1
print("recortes de la pregunta final, por origen y forma:", dict(rec) or "ninguno")
print("último borrador → qué saldría:", dict(con_lista))
print("los respaldos, por forma del último borrador:", dict(forma))
print("forma de la lista de la respuesta (compilador 8, §3.5), por origen:", dict(formas))
print(f"forma B sin ranura escritas por el modelo: {sin_ranura_del_modelo} de {len(planes)}"
      + (" · PASA DE 3: según §6, la inserción sin ranura se apaga ANTES de publicar (decisión del propietario)"
         if sin_ranura_del_modelo > 3 else " · dentro del límite de §6 (3)"))
