#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): lee de la base de n8n una ejecución del ensayo (datos sintéticos, sin credenciales)
# y la compara con lo esperado del recorrido local.
#   ENSAYO_S3_DIR=<carpeta del volcado> bash leer-ensayo.sh <caso 1..9> [id de ejecución; por defecto, la última]
set -u
CASO="${1:?caso}"; EXID="${2:-}"
E="${ENSAYO_S3_DIR:?carpeta del volcado}"
WF="${ENSAYO_S3_WF:-PT17C9S3ENe01463}"
SSH=(ssh -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=12 ironbody-vps)
LEE='let s = ""; process.stdin.on("data", d => { s += d; }).on("end", () => {
  let parse; try { parse = require("/usr/local/lib/node_modules/n8n/node_modules/flatted").parse; } catch (e) { parse = require("flatted").parse; }
  const d = parse(s.trim()); const r = d.resultData || {}; const run = r.runData || {};
  const orden = Object.entries(run).flatMap(([n, v]) => v.map((x, i) => ({ n, i: x.executionIndex ?? 0, t: x.startTime, e: x.error ? String(x.error.message).slice(0, 200) : null }))).sort((a, b) => (a.i - b.i) || (a.t - b.t));
  const sal = (n) => { const v = run[n]; if (!v || !v[0] || !v[0].data || !v[0].data.main) return null; const m = v[v.length - 1].data.main.find(x => x && x.length); return m ? m[0].json : null; };
  const e = r.error || null;
  console.log(JSON.stringify({ last: r.lastNodeExecuted, error: e ? { node: e.node && e.node.name, name: e.name, message: String(e.message).slice(0, 300), description: String(e.description || "").slice(0, 200) } : null,
    order: orden.map(x => x.n), nodeErrors: orden.filter(x => x.e).map(x => [x.n, x.e]), commit: sal("Preparar Commit"), gateInput: sal("Critic Comercial"), prepare: (sal("Preparar Responses · Critic Comercial") || {}).ultron_request ? sal("Preparar Responses · Critic Comercial").ultron_request.profile : null, respuesta: sal("Responder al CRM") }));
});'
"${SSH[@]}" "export LC_ALL=C; nq() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=15000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -F ' | ' -c \"\$1\"; }
EX='$EXID'; [ -n \"\$EX\" ] || EX=\$(nq \"select max(id) from execution_entity where \\\"workflowId\\\" = '$WF'\")
echo \"META \$(nq \"select id, status, mode, to_char(\\\"startedAt\\\", 'HH24:MI:SS'), coalesce(round(extract(epoch from (\\\"stoppedAt\\\" - \\\"startedAt\\\"))::numeric, 1)::text, 'en curso') from execution_entity where id = \$EX and \\\"workflowId\\\" = '$WF'\")\"
nq \"select data from execution_data where \\\"executionId\\\" = \$EX\" | docker exec -i n8n-n8n-1 node -e '$(printf '%s' "$LEE" | sed "s/'/'\\\\''/g")'" 2>/dev/null | grep -v -E "perl: warning|LANGUAGE|LC_ALL|LC_CTYPE|LANG =|are supported|Falling back" > "$E/leido-$CASO.txt"
python3 -I - "$E" "$CASO" <<'PY'
import json, sys
E, caso = sys.argv[1], sys.argv[2]
lineas = open(f'{E}/leido-{caso}.txt', encoding='utf-8').read().splitlines()
meta = next((l for l in lineas if l.startswith('META ')), 'META ?')
datos = next((l for l in lineas if l.startswith('{')), None)
esp = json.load(open(f'{E}/caso-{caso}.esperado.json', encoding='utf-8'))
print(f'caso {caso} · {esp["label"]}')
print('   ejecución (id | estado | modo | inicio UTC | segundos):', meta[5:])
if not datos: print('   ✗ NO HAY DATOS DE LA EJECUCIÓN'); sys.exit(1)
d = json.loads(datos)
if d['error'] or d['nodeErrors']: print('   ✗ ERROR en', (d['error'] or {}).get('node'), '·', (d['error'] or {}).get('name'), '·', (d['error'] or {}).get('message'), '·', (d['error'] or {}).get('description'), '· errores de nodo:', d['nodeErrors'])
orden = d['order']
PRE = ['Entrada ULTRON', 'Normalizar Evento', 'Pedir Contexto al CRM', 'Mensaje superado?', 'Elegir Prompts']
POST = ['Ejecutar en el CRM', 'Commit OK?', 'Responder al CRM']
ini = orden.index('Preparar Responses · Strategist') if 'Preparar Responses · Strategist' in orden else len(orden)
fin = orden.index('Preparar Commit') + 1 if 'Preparar Commit' in orden else len(orden)
ok_pre, ok_medio, ok_post = orden[:ini] == PRE, orden[ini:fin] == esp['physicalOrder'], orden[fin:] == POST
print('   nodos ejecutados:', len(orden), '· último:', d['last'], '· perfil que deja «Preparar» al revisor:', d['prepare'])
print('   ', '✓' if ok_pre else '✗', 'arranque (entrada → contexto → prompts)', '' if ok_pre else orden[:ini])
print('   ', '✓' if ok_medio else '✗', f'recorrido igual al esperado ({len(esp["physicalOrder"])} nodos)')
if not ok_medio:
    a, b = orden[ini:fin], esp['physicalOrder']
    k = next((i for i, (x, y) in enumerate(zip(a, b)) if x != y), min(len(a), len(b)))
    print('      se separan en la posición', k, '· n8n:', a[max(0, k - 2):k + 3], '· esperado:', b[max(0, k - 2):k + 3])
print('   ', '✓' if ok_post else '✗', 'cierre (commit → respuesta al CRM)', '' if ok_post else orden[fin:])
def difs(a, b, ruta=''):
    if isinstance(a, dict) and isinstance(b, dict):
        out = []
        for k in sorted(set(a) | set(b)):
            if k not in a: out.append(ruta + '.' + k + ' (falta en n8n)')
            elif k not in b: out.append(ruta + '.' + k + ' (sobra en n8n)')
            else: out += difs(a[k], b[k], ruta + '.' + k)
        return out
    if isinstance(a, list) and isinstance(b, list) and len(a) == len(b):
        return [x for i, (p, q) in enumerate(zip(a, b)) for x in difs(p, q, f'{ruta}[{i}]')]
    return [] if a == b else [ruta + f' (n8n {json.dumps(a, ensure_ascii=False)[:70]} · esperado {json.dumps(b, ensure_ascii=False)[:70]})']
c = d['commit']
if c is None: print('    ✗ «Preparar Commit» no dejó salida'); sys.exit(1)
dd = difs(c, esp['commit'])
propias = [x for x in dd if 'execution' in x.lower() or 'latency' in x.lower() or 'elapsed' in x.lower() or 'duration' in x.lower() or '_ms' in x.lower() or '_at' in x.lower()]
otras = [x for x in dd if x not in propias]
print('   ', '✓' if not otras else '✗', 'el commit que arma n8n es el esperado · intento', (c.get('critic') or {}).get('attempt'), '· borrador:', json.dumps((c.get('proposal') or {}).get('reply_draft'), ensure_ascii=False)[:70], '· regeneración:', json.dumps(c.get('regeneration'), ensure_ascii=False)[:150])
if propias: print('      diferencias propias de la ejecución (id o tiempos):', propias[:6])
for x in otras[:12]: print('      ✗', x)
print('    RESULTADO:', 'CORRECTO' if (ok_pre and ok_medio and ok_post and not otras and not d['error'] and not d['nodeErrors'] and meta.split(' | ')[1:2] == ['success']) else 'NO COINCIDE')
PY
