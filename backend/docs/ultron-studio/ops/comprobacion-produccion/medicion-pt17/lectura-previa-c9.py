#!/usr/bin/env python3
"""LECTURA PREVIA de una medición de PT-17 (compilador 9) · sin red y sin escribir nada · lead, 29-11-2026 (UTC).

Complementa a aceptacion-c9.py. NO es el veredicto ni cambia los umbrales: ayuda a la revisión humana marcando, sobre
los casos leídos de la base (una línea JSON por caso), dos defectos que la medición de la revisión .7 dejó pasar:
  - el texto termina CORTADO (el último carácter no es un cierre);
  - el texto NIEGA dar precios, o REMITE a otro sitio para consultarlos, junto a la lista oficial que ya los muestra.
Comprueba además que la lista oficial que se le pasa reproduce la longitud que registró el motor en cada caso.

Uso: lectura-previa-c9.py <casos.jsonl> "<lista oficial tal como la escribe el servidor>"
"""
import collections
import json
import re
import sys

F, LISTA = sys.argv[1], sys.argv[2]
SLOT = "{{LISTA_DE_PLANES}}"
TERMINAL = (".", "?", "!", "…")
PRINCIPALES = {"E-001", "E-002", "E-003", "E-004", "E-005"}
NIEGA = re.compile(
    r"(no (?:le |les )?(?:puedo|podemos|puede|debo|debemos|incluyo|incluimos|se incluyen?|se detallan?|comparto|compartimos|se comparten?|doy|damos|indico|informo|informamos|manejo|manejamos|tengo|tenemos)"
    r"[^.?!]{0,90}(?:cifra|precio|valor|costo|tarifa)|prefier[oe]\w* no (?:dar|compartir|indicar|mencionar)[^.?!]{0,40}(?:cifra|precio|valor|costo))", re.I)
POLITICA = re.compile(r"por pol[ií]ticas?", re.I)
REMITE = re.compile(
    r"(consult[ae]r?(?:los)?[^.?!]{0,60}(?:app|gimnasio)|c[oó]mo (?:puede |podr[ií]a )?(?:obtener|acceder a|conocer|consultar)[^.?!]{0,40}(?:informaci[oó]n|precios))", re.I)

filas = [json.loads(x) for x in open(F, encoding="utf-8") if x.strip().startswith("{")]
tot = collections.Counter()
concuerda = 0
print(" n · ejec.    · esc.  · origen   · borr. · cierre   · precios")
for n, f in enumerate(filas, 1):
    e = f["engine"]
    fin = e["final"]
    d = e["drafts"][fin["draft"] - 1]
    t = d["text"]
    concuerda += len(t.replace(SLOT, LISTA)) == fin.get("chars")
    fuera = t.replace(SLOT, " ")
    cortado = t.rstrip()[-1:] not in TERMINAL
    niega = bool(NIEGA.search(fuera))
    remite = bool(REMITE.search(fuera)) and not niega
    precios = ("NIEGA dar precios" + (" + «política»" if POLITICA.search(fuera) else "")) if niega else ("remite a otro sitio" if remite else "coherente")
    print("%2d · %s · %s · %-8s · %d/%d   · %-8s · %s" % (n, f["run8"], f["scenario_code"], fin["origin"], fin["draft"], len(e["drafts"]), "CORTADO" if cortado else "completo", precios))
    if f["scenario_code"] in PRINCIPALES:
        valida = fin["origin"] == "model" and not fin.get("codes")
        d1 = e["drafts"][0]
        p1 = (d1.get("check") or {}).get("pass") is True
        f1 = d1["text"].replace(SLOT, " ")
        tot["principales"] += 1
        tot["finales válidas (criterio mecánico)"] += valida
        tot["  de ellas, cortadas"] += valida and cortado
        tot["  de ellas, niegan dar precios"] += valida and niega
        tot["  de ellas, remiten a otro sitio"] += valida and remite
        tot["  de ellas, sin ninguna marca"] += valida and not cortado and not niega and not remite
        tot["primeros borradores que el servidor da por buenos"] += p1
        tot["  de ellos, sin ninguna marca"] += p1 and d1["text"].rstrip()[-1:] in TERMINAL and not NIEGA.search(f1) and not REMITE.search(f1)
        tot["respaldos"] += fin["origin"] == "fallback"
    else:
        tot["controles"] += 1
        tot["controles sin ninguna marca"] += not cortado and not niega and not remite
print()
print("la lista dada reproduce la longitud registrada por el motor en %d de %d casos%s" % (concuerda, len(filas), "" if concuerda == len(filas) else "  ← NO es la lista de esta medición: las marcas de arriba siguen valiendo, las longitudes no"))
for k, v in tot.items():
    print("  ", k, ":", v)
