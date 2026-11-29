// LANZA la ejecución de SIMULACIÓN del Studio que exige la puerta de publicación (lead, 29-11-2026; quinta prueba real).
// Autorización del propietario: «Autorizo la ejecución de simulación con un gasto máximo de US$0,50.»
// Hace, en este orden y parándose al primer desvío: (1) relee los escenarios guardados por estimar-simulacion.cjs y
// comprueba que siguen activos; (2) vuelve a pedir la estimación SIN GASTO; (3) exige que sea la SIMULACIÓN del Studio
// (no el recorrido del motor), que el servidor la permita y que el máximo quepa en US$ 0,50; (4) lanza UNA ejecución
// aceptando como tope ese máximo. No aprueba, no da veredicto y no publica.
//   node lanzar-simulacion.cjs <sesion.json> estimar            solo los pasos 1 a 3 (sin gasto)
//   node lanzar-simulacion.cjs <sesion.json> lanzar             los cuatro pasos
//   node lanzar-simulacion.cjs <sesion.json> leer <uuid>        estado, coste y recuento de la ejecución
// No imprime el portador, teléfonos ni textos de instrucciones: solo estados, huellas cortas, recuentos y costes.
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const [, , SESION, MODO, ARG] = process.argv;
if (!SESION || !['estimar', 'lanzar', 'leer'].includes(MODO)) { console.log('uso: node lanzar-simulacion.cjs <sesion.json> estimar|lanzar|leer [uuid]'); process.exit(2); }
const { token } = JSON.parse(fs.readFileSync(SESION, 'utf8'));
const DIR = path.dirname(SESION);
const API = 'https://api.ironbodyneiva.cloud/api/admin/ultron-studio';
const TOPE = 500000; // US$ 0,50 en millonésimas: el máximo autorizado
const corto = (v, n = 600) => { const s = typeof v === 'string' ? v : JSON.stringify(v); return s === undefined ? 'undefined' : (s.length > n ? s.slice(0, n) + '…' : s); };
const usd = (m) => (typeof m === 'number' ? 'US$ ' + (m / 1e6).toFixed(4) : '?');
async function api(metodo, ruta, cuerpo) {
  const r = await fetch(`${API}/${ruta}`, { method: metodo, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` }, body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo) });
  let j = null;
  try { j = await r.json(); } catch { /* sin cuerpo */ }
  return { status: r.status, json: j, data: j && j.data !== undefined ? j.data : null };
}
const paro = (que, r) => { console.log(`PARO · ${que}`, r ? `→ ${r.status} ${corto({ code: r.json?.code, message: r.json?.message, errors: r.json?.errors }, 600)}` : ''); process.exit(1); };

(async () => {
  if (MODO === 'leer') {
    if (!/^[0-9a-f-]{36}$/.test(String(ARG || ''))) paro('falta el uuid de la ejecución');
    const r = await api('GET', `lab/runs/${ARG}`);
    if (r.status !== 200) paro('leer la ejecución', r);
    const d = r.data?.run || r.data;
    console.log('ejecución:', corto({ uuid: d.uuid, status: d.status, mode: d.mode, model: d.model, promptVersion: d.promptVersion, coste: usd(d.costMicros ?? d.cost?.micros), resultsHash: String(d.resultsHash || '').slice(0, 8), revisable: d.reviewable, noRevisable: d.notReviewableReason, objetivo: d.target?.label ?? d.target, veredicto: d.verdict }, 900));
    const casos = d.cases || r.data?.cases || [];
    const cuenta = {};
    for (const c of casos) { const k = c.outcome ?? c.status ?? c.result; cuenta[k] = (cuenta[k] || 0) + 1; }
    console.log('  casos:', casos.length, corto(cuenta));
    for (const c of casos) console.log('   ', c.position ?? '', '·', c.outcome ?? c.status ?? c.result, '·', corto(c.scenario?.code ?? c.code ?? '', 10), corto(c.scenario?.label ?? c.label ?? c.scenarioLabel ?? '', 60));
    return;
  }

  const guardado = JSON.parse(fs.readFileSync(path.join(DIR, 'simulacion-escenarios.json'), 'utf8'));
  const { version, scenarioUuids, codes } = guardado;
  if (!/^[0-9a-f-]{36}$/.test(String(version)) || !Array.isArray(scenarioUuids) || scenarioUuids.length < 1 || scenarioUuids.length > 12) paro('el fichero de escenarios guardado no es válido');
  console.log('versión:', String(version).slice(0, 8), '· escenarios guardados:', scenarioUuids.length, '·', (codes || []).join(','));

  // 1. Los escenarios guardados siguen existiendo y activos, y son exactamente los del catálogo (C-…).
  const esc = await api('GET', 'lab/scenarios?per_page=50');
  if (esc.status !== 200) paro('leer los escenarios', esc);
  const todos = esc.data?.data || esc.data?.items || esc.data || [];
  const cat = todos.filter((e) => (e.status ?? 'active') === 'active' && /^C-\d+$/.test(String(e.code || ''))).map((e) => e.uuid).sort();
  if (JSON.stringify(cat) !== JSON.stringify([...scenarioUuids].sort())) paro(`los escenarios activos del catálogo (${cat.length}) ya no son los guardados (${scenarioUuids.length}): vuelve a estimar`);
  console.log('1. escenarios: los', cat.length, 'del catálogo siguen activos y son los guardados');

  // 2 y 3. Estimación sin gasto, familia y tope.
  const objetivo = { kind: 'version', uuid: version };
  const est = await api('POST', 'lab/estimate', { target: objetivo, scenarioUuids });
  if (est.status !== 200 || !est.data) paro('estimar', est);
  const d = est.data;
  const maximo = d.estimate?.maxMicros;
  console.log('2. estimación SIN GASTO:', corto({ permitida: d.allowed, negativa: d.refusal, maximo: usd(maximo), esperado: usd(d.estimate?.expectedMicros), modelo: d.model, promptVersion: d.promptVersion, topeEjecucion: usd(d.budget?.runCapMicros), quedaHoy: usd(d.budget?.remainingTodayMicros ?? d.budget?.dayRemainingMicros) }, 700));
  if (!Number.isInteger(maximo)) paro('no encuentro el coste máximo en la estimación (no lanzo a ciegas)');
  if (d.allowed === false) paro(`el servidor no permite la ejecución: ${corto(d.refusal, 200)}`);
  if (/^motor-/.test(String(d.promptVersion))) paro('la estimación es del recorrido del motor, no de la SIMULACIÓN del Studio');
  if (maximo > TOPE) paro(`el máximo estimado (${usd(maximo)}) supera el tope autorizado de US$ 0,50`);
  console.log('3. familia: SIMULACIÓN del Studio · máximo', usd(maximo), '≤ US$ 0,50');
  if (MODO === 'estimar') { console.log('(solo estimación: no se ha lanzado nada)'); return; }

  // 4. Una sola ejecución, con el máximo estimado como tope aceptado.
  const run = await api('POST', 'lab/runs', { target: objetivo, scenarioUuids, acceptedMaxCostMicros: maximo, clientRequestId: crypto.randomUUID() });
  if (![200, 201, 202].includes(run.status)) paro('lanzar la ejecución', run);
  const r = run.data?.run || run.data;
  console.log('4. ejecución lanzada:', corto({ uuid: r.uuid, status: r.status, mode: r.mode, casos: r.casesTotal ?? r.cases?.length, topeAceptado: usd(maximo) }, 500));
  fs.writeFileSync(path.join(DIR, 'simulacion.ejecucion'), String(r.uuid), { mode: 0o600 });
})().catch((e) => { console.log('ERROR', String(e && e.message ? e.message : e).slice(0, 300)); process.exit(1); });
