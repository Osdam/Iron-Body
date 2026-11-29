// COMPROBACIÓN PREVIA, SIN GASTO, de la medición formal de PT-17 (compilador 9, revisión .7) · lead, 29-11-2026 (UTC).
// Solo LEE la versión y el catálogo de escenarios y pide las dos ESTIMACIONES que el lanzador pide antes de gastar.
// No lanza ninguna ejecución, no aprueba, no da veredictos y no publica. Sirve para saber, ANTES de pedir la aprobación,
// si el laboratorio de producción compila el contrato esperado y si el peor caso de los 9 lotes cabe en lo autorizado.
//   node comprobar-pt17-c9.cjs <sesion.json> <uuid de la versión>
'use strict';
const fs = require('fs');
const [, , SESION, VERSION] = process.argv;
const { token } = JSON.parse(fs.readFileSync(SESION, 'utf8'));
const API = 'https://api.ironbodyneiva.cloud/api/admin/ultron-studio';
// La versión de instrucciones esperada se puede dar por entorno (PT17_PROMPTS); por defecto, la de la revisión .7.
const ESPERADO = { compiler: 9, bundleHash: '863bc1f617e179a7cd41201ac0cd44cd7b3e7beb1c40eead9d11e3c902ea9505', promptVersion: process.env.PT17_PROMPTS || 'motor-S3-c9-2026-11-25.7', model: 'gpt-4.1-mini', contenido: '24b29173', topeDia: 2000000, topeEjecucion: 500000, gastoMax: 2000000 };
if (!/^motor-S3-c9-\d{4}-\d{2}-\d{2}\.\d+$/.test(ESPERADO.promptVersion)) { console.error('PT17_PROMPTS no tiene la forma motor-S3-c9-AAAA-MM-DD.N'); process.exit(2); }
const FRASE = '¿Qué planes tienen y abren los domingos?';
const PLANES = ['E-001', 'E-002', 'E-003', 'E-004', 'E-005'];
if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(String(VERSION))) { console.error('uso: node comprobar-pt17-c9.cjs <sesion.json> <uuid>'); process.exit(2); }
const usd = (m) => (typeof m === 'number' ? 'US$ ' + (m / 1e6).toFixed(4) : '?');
const corto = (v, n = 400) => { const s = typeof v === 'string' ? v : JSON.stringify(v); return s === undefined ? 'undefined' : (s.length > n ? s.slice(0, n) + '…' : s); };
async function llamar(metodo, ruta, cuerpo) {
  const r = await fetch(`${API}/${ruta}`, { method: metodo, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` }, body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo) });
  let j = null;
  try { j = await r.json(); } catch { /* sin cuerpo */ }
  return { status: r.status, json: j, data: j && j.data !== undefined ? j.data : null };
}
const fallo = (r) => `HTTP ${r.status} · ${corto({ code: r.json?.code ?? r.json?.error ?? null, message: r.json?.message ?? null, errors: r.json?.errors ?? null }, 500)}`;
const comprometido = (b) => b?.committedMicros ?? ((b?.spentMicros ?? 0) + (b?.reservedMicros ?? 0));
let malas = 0;
const mira = (que, vale, dice) => { if (!vale) malas++; console.log(`   ${vale ? 'sí' : 'NO'} · ${que}${vale ? '' : ' (dice ' + dice + ')'}`); };

(async () => {
  console.log(`── comprobación previa SIN GASTO · ${new Date().toISOString()} ──`);
  const v = await llamar('GET', `versions/${VERSION}`);
  if (v.status !== 200 || !v.data) { console.log('no se pudo leer la versión: ' + fallo(v)); process.exit(1); }
  console.log(`[versión ${VERSION.slice(0, 8)}] «${v.data.label}» · ${v.data.status} · contenido ${String(v.data.contentHash).slice(0, 8)} · íntegra: ${v.data.integrityOk} · creada ${v.data.createdAt ?? '?'}`);
  mira('contenido 24b29173 e íntegra', v.data.integrityOk === true && String(v.data.contentHash).startsWith(ESPERADO.contenido), String(v.data.contentHash).slice(0, 8));
  const lista = await llamar('GET', 'lab/scenarios');
  if (lista.status !== 200 || !Array.isArray(lista.data)) { console.log('no se pudo leer el catálogo de escenarios: ' + fallo(lista)); process.exit(1); }
  const planes = PLANES.map((c) => lista.data.find((e) => e.code === c && e.status === 'active'));
  const comb = lista.data.find((e) => e.status === 'active' && (e.turns || []).length === 1 && e.turns[0].text === FRASE);
  mira('escenarios E-001 a E-005 activos', planes.every(Boolean), planes.map((p) => (p ? p.code : 'falta')).join(','));
  mira('escenario de control (consulta combinada) activo', !!comb, 'no existe');
  if (!planes.every(Boolean) || !comb) process.exit(1);
  console.log(`[escenarios] principales: ${planes.map((p) => p.code).join(', ')} · control: ${comb.code}`);
  const estimar = async (escenarios) => {
    const r = await llamar('POST', 'lab/estimate', { target: { kind: 'version', uuid: VERSION }, scenarioUuids: escenarios, fidelity: 'engine' });
    if (r.status !== 200 || !r.data) { console.log('sin estimación: ' + fallo(r)); process.exit(1); }
    return r.data;
  };
  const e5 = await estimar(planes.map((p) => p.uuid));
  const e1 = await estimar([comb.uuid]);
  console.log('[contrato que compila el laboratorio de producción]');
  for (const [n, x] of [['lote de 5', e5], ['control', e1]]) {
    mira(`${n}: compilador ${ESPERADO.compiler}`, x.engine?.compiler === ESPERADO.compiler, x.engine?.compiler);
    mira(`${n}: paquete ${ESPERADO.bundleHash.slice(0, 12)}…`, x.engine?.bundleHash === ESPERADO.bundleHash, String(x.engine?.bundleHash).slice(0, 12) + '…');
    mira(`${n}: instrucciones ${ESPERADO.promptVersion}`, x.promptVersion === ESPERADO.promptVersion, x.promptVersion);
    mira(`${n}: modelo ${ESPERADO.model}`, x.model === ESPERADO.model, x.model);
    mira(`${n}: tope diario ${usd(ESPERADO.topeDia)} y por ejecución ${usd(ESPERADO.topeEjecucion)}`, x.budget?.dailyCapMicros === ESPERADO.topeDia && x.budget?.runCapMicros === ESPERADO.topeEjecucion, `${usd(x.budget?.dailyCapMicros)} / ${usd(x.budget?.runCapMicros)}`);
    mira(`${n}: el máximo estimado cabe en el tope por ejecución`, x.estimate?.maxMicros <= ESPERADO.topeEjecucion, usd(x.estimate?.maxMicros));
  }
  console.log(`   otros datos del motor: ${corto({ flow: e5.engine?.flow ?? e5.engine?.flowRev ?? null, nodesHash: String(e5.engine?.nodesHash ?? '').slice(0, 12) || null, fidelity: e5.fidelity ?? null, claves: Object.keys(e5.engine || {}) }, 400)}`);
  const peor = 4 * e5.estimate.maxMicros + 5 * e1.estimate.maxMicros;
  const esperado = 4 * (e5.estimate.expectedMicros ?? 0) + 5 * (e1.estimate.expectedMicros ?? 0);
  const queda = e5.budget?.remainingMicros;
  console.log('[presupuesto]');
  console.log(`   por lote de 5: máximo ${usd(e5.estimate.maxMicros)}, esperado ${usd(e5.estimate.expectedMicros)} · por control: máximo ${usd(e1.estimate.maxMicros)}, esperado ${usd(e1.estimate.expectedMicros)}`);
  console.log(`   los 9 lotes (4 × 5 principales + 5 controles): PEOR CASO ${usd(peor)} · esperado ${usd(esperado)}`);
  console.log(`   hoy: tope ${usd(e5.budget?.dailyCapMicros)} · comprometido ${usd(comprometido(e5.budget))} · queda ${usd(queda)} · ejecuciones ${e5.budget?.runsToday} de ${e5.budget?.maxRunsPerDay}`);
  mira(`el peor caso cabe en lo que queda hoy`, queda >= peor, `${usd(peor)} frente a ${usd(queda)}`);
  mira(`el peor caso cabe en el gasto autorizado (${usd(ESPERADO.gastoMax)})`, peor <= ESPERADO.gastoMax, usd(peor));
  mira('quedan ejecuciones para los 9 lotes', (e5.budget?.runsToday ?? 0) + 9 <= (e5.budget?.maxRunsPerDay ?? 0), `${e5.budget?.runsToday} + 9 > ${e5.budget?.maxRunsPerDay}`);
  mira('el servidor permitiría el lote de 5 y el control', e5.allowed === true && e1.allowed === true, corto({ lote5: e5.refusal ?? e5.allowed, control: e1.refusal ?? e1.allowed }, 300));
  console.log(malas === 0 ? 'COMPROBACIÓN PREVIA: TODO COINCIDE (no se ha lanzado ni gastado nada)' : `COMPROBACIÓN PREVIA: ${malas} condición(es) NO se cumplen (no se ha lanzado ni gastado nada)`);
  process.exit(malas === 0 ? 0 : 3);
})().catch((e) => { console.log('ERROR ' + String(e && e.message ? e.message : e).slice(0, 300)); process.exit(1); });
