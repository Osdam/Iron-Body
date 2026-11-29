#!/usr/bin/env python3
"""Copia de ENSAYO del flujo S3 para n8n (lead, 29-11-2026). Local y sin red.

Parte del artefacto del repositorio y sustituye cada nodo HTTP saliente (contexto del CRM, los siete «Responses API»,
las dos comprobaciones y el commit) por un Code con el mismo nombre que devuelve datos fijos del caso. Los demás nodos
(todos los Code y los IF) quedan byte a byte como en el artefacto: son los que el ensayo ejecuta de verdad. La copia no
puede llamar a OpenAI ni a Laravel: no lleva nodos HTTP ni credenciales, salvo la del webhook de entrada, que se fija.

  python3 -I construir-copia-ensayo.py <flujo-s3.json> <carpeta del volcado> <salida.json> [id] [sufijo del nombre]

La carpeta del volcado es la que deja volcado-casos-reales.php.txt: decides.json y caso-N.pin.json.
"""
import copy
import hashlib
import json
import sys
import uuid

flujo, carpeta, salida = sys.argv[1], sys.argv[2], sys.argv[3]
ident = sys.argv[4] if len(sys.argv) > 4 else 'PT17C9S3ENe01463'
sufijo = sys.argv[5] if len(sys.argv) > 5 else ' · ENSAYO, no publicar)'

repo = json.load(open(flujo, encoding='utf-8'))
decides = json.load(open(f'{carpeta}/decides.json', encoding='utf-8'))
casos = sorted(decides, key=lambda k: int(k[1:]))
pins = {k: json.load(open(f'{carpeta}/caso-{k[1:]}.pin.json', encoding='utf-8')) for k in casos}

f = copy.deepcopy(repo)
f.pop('_generado', None)
f['id'] = ident
f['name'] = repo['name'].rstrip(')') + sufijo
f['active'] = False
f['versionId'] = str(uuid.uuid4())
# Sin flujo de errores: un fallo del ensayo no avisa a Laravel. Disponible para el MCP: es como se lanza test_workflow.
f['settings'] = {k: v for k, v in f['settings'].items() if k != 'errorWorkflow'}
f['settings']['availableInMCP'] = True


def fijo(nodo, mapa):
    code = ('// ENSAYO: este nodo sustituye a una llamada externa y devuelve datos fijos del caso. No llama a nada.\n'
            'const DATOS = ' + json.dumps(mapa, ensure_ascii=False, separators=(',', ':')) + ';\n'
            'const caso = $("Entrada ULTRON").first().json.body.ensayo;\n'
            'if (!Object.prototype.hasOwnProperty.call(DATOS, caso)) throw new Error("ENSAYO: caso desconocido.");\n'
            'return [{ json: DATOS[caso] }];')
    return {'parameters': {'jsCode': code}, 'id': nodo['id'], 'name': nodo['name'],
            'type': 'n8n-nodes-base.code', 'typeVersion': 2, 'position': nodo['position']}


sustituidos = []
for i, nodo in enumerate(f['nodes']):
    if nodo['type'] != 'n8n-nodes-base.httpRequest':
        continue
    nombre = nodo['name']
    mapa = decides if nombre == 'Pedir Contexto al CRM' else {k: pins[k][nombre][0]['json'] for k in casos}
    f['nodes'][i] = fijo(nodo, mapa)
    sustituidos.append(nombre)
    # Un Code tiene una sola salida: la de error del HTTP original se queda sin arista.
    f['connections'][nombre]['main'] = f['connections'][nombre]['main'][:1]

antes = {n['name']: n for n in repo['nodes']}
ahora = {n['name']: n for n in f['nodes']}
distintos = sorted(k for k in antes if json.dumps(antes[k], sort_keys=True) != json.dumps(ahora[k], sort_keys=True))
assert distintos == sorted(sustituidos), 'solo pueden cambiar los nodos sustituidos'
assert not [n for n in f['nodes'] if n['type'].endswith('.httpRequest')], 'no puede quedar un nodo HTTP saliente'
assert [n['name'] for n in f['nodes'] if n.get('credentials')] == ['Entrada ULTRON'], 'solo el webhook lleva credencial'

open(salida, 'w', encoding='utf-8').write(json.dumps(f, ensure_ascii=False))
for k in casos:
    open(f'{carpeta}/entrada-{k}.json', 'w', encoding='utf-8').write(
        json.dumps({'Entrada ULTRON': pins[k]['Entrada ULTRON']}, ensure_ascii=False))
suma = hashlib.sha256(open(salida, 'rb').read()).hexdigest()
logica = sum(1 for n in f['nodes'] if n['type'] in ('n8n-nodes-base.code', 'n8n-nodes-base.if') and n['name'] not in sustituidos)
print(f'artefacto {hashlib.sha256(open(flujo, "rb").read()).hexdigest()[:16]} · {len(f["nodes"])} nodos · '
      f'{len(sustituidos)} sustituidos por datos fijos · {logica} Code e IF sin tocar · {len(casos)} casos')
print(f'copia de ensayo: {salida} · sha256 {suma}')
print('lo único que se pasa a test_workflow en cada caso es entrada-cN.json (el webhook fijado)')
