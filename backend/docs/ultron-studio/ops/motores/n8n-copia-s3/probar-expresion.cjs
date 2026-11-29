// Local, sin red (lead, 29-11-2026). Prepara la carga para evaluar-expresion.cjs: toma la expresión de «Critic aprueba?»
// de uno o varios ficheros de flujo, arma los casos (turno normal, turno de lista, contrato roto) y calcula con Node puro
// lo que cada expresión TIENE que dar (la verdad de referencia: el mismo código JavaScript fuera de n8n).
//   node probar-expresion.cjs <raíz del repo> referencia=fichero [nombre=fichero …]  > carga.json
// El PRIMER par es la referencia: un artefacto cuya condición lleva dentro el lector del contrato (de él salen las
// constantes y el perfil de cada caso). Los siguientes se comparan con ella en todos los casos alcanzables.
'use strict';
const fs = require('fs'), vm = require('vm'), path = require('path');
const [R, ...pares] = process.argv.slice(2);
const N = 'Critic aprueba?';
const exprs = {}; let flow = null;
for (const p of pares) {
  const i = p.indexOf('='); const nombre = p.slice(0, i); const f = JSON.parse(fs.readFileSync(p.slice(i + 1), 'utf8'));
  const nodes = f.nodes || f.activeNodes;
  exprs[nombre] = nodes.find((n) => n.name === N).parameters.conditions.conditions[0].leftValue;
  flow = flow || { nodes: nodes.map((n) => ({ id: n.id, name: n.name, type: n.type, typeVersion: n.typeVersion, position: n.position })), connections: f.connections };
}
const ref = Object.values(exprs)[0];
const num = (re) => { const m = ref.match(re); if (!m) throw new Error('no encuentro ' + re); return Number(m[1]); };
const MAX_CAP = num(/c\.final_limit > (\d+)/), RESERVED = num(/c\.app_links_reserved_chars !== (\d+)/);
const CHECK = ref.match(/b\.contract !== ("[^"]+")/)[1];
const dims = JSON.parse(ref.match(/const dims = (\[[^\]]*\]), veto = (\[[^\]]*\]);/)[1]), veto = JSON.parse(ref.match(/const dims = (\[[^\]]*\]), veto = (\[[^\]]*\]);/)[2]);
const blanda = dims.find((d) => !veto.includes(d));
const fx = (n) => JSON.parse(fs.readFileSync(path.join(R, 'n8n/flujos/ultron-studio-s2/fixtures', n), 'utf8'));
const clon = (x) => JSON.parse(JSON.stringify(x));
const legacy = fx('decide-legacy.json'), studio = fx('decide-studio.json');
const contrato = (final, lista) => { const prosa = final - lista; const conApp = Math.max(0, prosa - RESERVED); return { contract: 'ultron-list-turn/1', slot: '{{LISTA_DE_PLANES}}', placement: 'explicit_slot', final_limit: final, list_chars: lista, prose_budget: prosa, slot_chars: 19, raw_draft_limit: prosa + 19, separator_chars: 0, app_links_reserved_chars: RESERVED, app_links_fits: prosa >= RESERVED, prose_budget_with_app_links: conApp, app_links_slot: '{{APP_LINKS}}', app_links_slot_chars: 13, raw_draft_limit_with_app_links: conApp + 19 + 13 }; };
const lista = clon(studio); lista.context = lista.context || {};
lista.context.commercial_turn_policy = Object.assign({}, lista.context.commercial_turn_policy, { plans_overview: { plans: [{ plan_id: 3 }, { plan_id: 1 }, { plan_id: 7 }], render_contract: contrato(Math.min(400, MAX_CAP), 75) } });
const rota = clon(lista); rota.context.commercial_turn_policy.plans_overview.render_contract.slot = '{{OTRA_COSA}}';
const rota2 = clon(lista); rota2.context.commercial_turn_policy.plans_overview.render_contract.app_links_slot = '{{APP_LINKS} }';
const revisor = (verdict, issues = [], hard = null) => ({ output: [{ content: [{ text: { verdict, score: verdict === 'pass' ? 0.9 : 0.3, issues, notes: '', hard_fail: hard } }] }] });
const chk = (over = {}) => ({ statusCode: 200, statusMessage: 'OK', headers: {}, body: Object.assign({ ok: true, contract: JSON.parse(CHECK), mode: 'studio', attempt: 1, pass: true, defects: [], budget: { reason: 'list_final' } }, over) });
const casos = [
  ['normal (legacy) · revisor pasa', legacy, null, revisor('pass')],
  ['normal (legacy) · revisor falla', legacy, null, revisor('fail', [blanda])],
  ['normal (studio, sin lista) · falla + comprobación', studio, chk(), revisor('fail', [blanda])],
  ['lista · revisor pasa', lista, chk(), revisor('pass')],
  ['lista · fallo blando + lista final → pasa', lista, chk(), revisor('fail', [blanda])],
  ['lista · fallo blando, cuerpo como texto', lista, Object.assign(chk(), { body: JSON.stringify(chk().body) }), revisor('fail', [blanda])],
  ['lista · fallo blando, cuerpo que no es JSON', lista, Object.assign(chk(), { body: '{no es json' }), revisor('fail', [blanda])],
  ['lista · fallo con veto', lista, chk(), revisor('fail', [veto[0] || blanda])],
  ['lista · fallo duro', lista, chk(), revisor('fail', [blanda], 'precio')],
  ['lista · fallo blando sin comprobación', lista, null, revisor('fail', [blanda])],
  ['lista · fallo blando, comprobación con defectos', lista, chk({ pass: false, defects: ['x'] }), revisor('fail', [blanda])],
  ['lista · fallo blando, comprobación 500', lista, Object.assign(chk(), { statusCode: 500 }), revisor('fail', [blanda])],
  ['contrato roto (ranura de la lista)', rota, chk(), revisor('pass')],
  ['contrato roto (ranura de la app con espacio)', rota2, chk(), revisor('pass')],
];
// Verdad de referencia: el cuerpo de la expresión, como JavaScript corriente, con $ y $json de mentira.
const verdad = (expr, decide, check, critic) => {
  const cuerpo = expr.slice(expr.indexOf('{{') + 2, expr.lastIndexOf('}}'));
  const data = { 'Pedir Contexto al CRM': decide }; if (check) data['Comprobar Borrador 1'] = check; const pp = perfil(decide); if (pp !== null) data[PREP] = { ultron_request: { profile: pp, body: {} } };
  const $ = (n) => ({ first: () => { if (!(n in data)) throw new Error('Referenced node is unexecuted'); return { json: clon(data[n]) }; } });
  try { return { value: vm.runInNewContext('(' + cuerpo + ')', { $, $json: clon(critic) }) }; } catch (e) { return { error: String(e.message) }; }
};
const gemelo = ref.slice(ref.indexOf('const listTurn = ') + 'const listTurn = '.length, ref.indexOf('(trusted.context || {}) !== null;'));
const perfil = (decide) => { try { return vm.runInNewContext('(' + gemelo + ')')(clon(decide).context || {}) !== null ? 'ultron-list-bounded/3' : 'n8n-response-values/1'; } catch (e) { return null; } };
const PREP = 'Preparar Responses · Critic Comercial';
let distintas = 0;
const cases = casos.map(([name, decide, check, critic]) => {
  const p = perfil(decide);
  const expected = {};
  for (const [k, e] of Object.entries(exprs)) { try { expected[k] = verdad(e, decide, check, critic); } catch (err) { expected[k] = { error: 'SINTAXIS FUERA DE n8n: ' + String(err.message).slice(0, 60) }; } }
  const runData = { 'Pedir Contexto al CRM': decide }; if (check) runData['Comprobar Borrador 1'] = check; if (p !== null) runData[PREP] = { ultron_request: { profile: p, body: {} } };
  const original = Object.values(expected)[0];
  for (const k of Object.keys(expected).slice(1)) { if (p === null) { delete expected[k]; continue; } if (JSON.stringify(expected[k]) !== JSON.stringify(original)) distintas++; }
  return { name: (p === null ? '(inalcanzable) ' : '') + name, runData, input: critic, expected };
});
process.stderr.write(`constantes leídas de la expresión · tope ${MAX_CAP} · reserva de la app ${RESERVED} · contrato de la comprobación ${CHECK} · dimensión blanda «${blanda}» · veto ${JSON.stringify(veto)}\n`);
for (const c of cases) process.stderr.write(`   verdad · ${c.name.padEnd(48)} ${Object.entries(c.expected).map(([k, v]) => k + '=' + JSON.stringify(v).slice(0, 70)).join(' | ')}\n`);
process.stderr.write(distintas === 0 ? 'FUERA DE n8n: cada candidata da lo mismo que la original en todos los casos alcanzables\n' : `FUERA DE n8n: ${distintas} DIFERENCIAS con la original\n`);
process.stdout.write(JSON.stringify({ flow, activeNode: N, mode: 'webhook', exprs, cases }));
