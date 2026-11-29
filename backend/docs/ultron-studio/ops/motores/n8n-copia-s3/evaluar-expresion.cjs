// SOLO LECTURA (lead, 29-11-2026). Corre DENTRO del contenedor de n8n (node -e "$(cat)") y evalúa expresiones con el
// motor de expresiones del propio n8n (n8n-workflow: analizador, extensiones, saneadores y evaluador), con datos fijos.
// No ejecuta ningún flujo, no toca la base de n8n y no llama a nada. La entrada llega por la entrada estándar:
//   { flow: {nodes, connections}, activeNode, exprs: {nombre: expresión}, cases: [{name, runData: {nodo: json}, input: json, expected: {nombre: valor|{error}}}] }
let s = ''; process.stdin.on('data', (d) => { s += d; }).on('end', () => {
  const base = '/usr/local/lib/node_modules/n8n/node_modules/n8n-workflow';
  let W; try { W = require(base); } catch (e) { console.log('no encuentro n8n-workflow:', String(e.message).slice(0, 160)); return; }
  let version = '?'; try { version = require(base + '/package.json').version; } catch (_) { /* sin versión */ }
  const input = JSON.parse(s);
  const stub = { description: { displayName: 'x', name: 'x', group: ['transform'], version: 1, description: '', defaults: {}, inputs: ['main'], outputs: ['main'], properties: [] } };
  const nodeTypes = { getByName: () => stub, getByNameAndVersion: () => stub, getKnownTypes: () => ({}) };
  let wf;
  try {
    wf = new W.Workflow({ id: 'ensayo', name: 'ensayo', nodes: input.flow.nodes.map((n) => ({ id: n.id, name: n.name, type: n.type, typeVersion: n.typeVersion, position: n.position || [0, 0], parameters: {} })), connections: input.flow.connections, active: false, nodeTypes, settings: {} });
  } catch (e) { console.log('no pude construir el Workflow:', String(e && e.message).slice(0, 300)); return; }
  console.log('n8n-workflow', version, '· nodos', Object.keys(wf.nodes).length, '· nodo activo:', input.activeNode, '· modo:', input.mode || 'webhook');
  const item = (json) => [{ json, pairedItem: { item: 0 } }];
  const run = (json) => [{ startTime: 1, executionTime: 1, executionIndex: 0, executionStatus: 'success', source: [null], data: { main: [item(json)] } }];
  const igual = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  let mal = 0, total = 0;
  for (const [nombre, expr] of Object.entries(input.exprs)) {
    console.log('══', nombre, '·', expr.length, 'caracteres');
    for (const c of input.cases) {
      const runData = {}; for (const [k, v] of Object.entries(c.runData)) runData[k] = run(v);
      const red = { startData: {}, resultData: { runData, pinData: {}, lastNodeExecuted: Object.keys(runData).pop() }, executionData: { contextData: {}, nodeExecutionStack: [], metadata: {}, waitingExecution: {}, waitingExecutionSource: {} } };
      let got;
      try { got = { value: wf.expression.getParameterValue(expr, red, 0, 0, input.activeNode, item(c.input), input.mode || 'webhook', {}, undefined, false) }; }
      catch (e) { got = { error: (e && e.constructor && e.constructor.name) + ' · ' + String(e && e.message).slice(0, 170) + (e && e.description ? ' · ' + String(e.description).slice(0, 120) : '') }; }
      const exp = c.expected ? c.expected[nombre] : undefined;
      total++;
      let marca = '  ';
      if (exp !== undefined) {
        const ok = exp && typeof exp === 'object' && 'error' in exp ? ('error' in got && got.error.includes(exp.error)) : ('value' in got && igual(got.value, exp.value));
        marca = ok ? '✓ ' : '✗ '; if (!ok) mal++;
      }
      console.log('  ', marca + c.name.padEnd(46), '→', 'value' in got ? JSON.stringify(got.value) : 'ERROR ' + got.error, exp !== undefined ? '· esperado ' + JSON.stringify(exp).slice(0, 90) : '');
    }
  }
  console.log(mal === 0 ? `TODO COINCIDE (${total} evaluaciones)` : `NO COINCIDEN ${mal} de ${total}`);
});
