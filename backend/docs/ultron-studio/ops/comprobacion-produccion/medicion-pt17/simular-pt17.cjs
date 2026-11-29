// SIMULACIÓN DEL STUDIO (paso H7 de PT-17, especificación de la puerta 2, §3.6), con la sesión de la cuenta técnica.
// Escrita el 24-11-2026. Solo se lanza si la medición de aceptación SUPERÓ los umbrales.
// Los escenarios son los 11 del catálogo, los mismos de la simulación de la v4 (ejecución 33): C-01 a C-10 y C-12. No
// se usan todos los activos, porque los E-001 a E-006 de la medición los llevan a 17 y una ejecución admite como mucho 12.
// GASTA API del laboratorio (unos US$ 0,08; máximo unos 0,20). Antes de lanzar pide la estimación y solo lanza si el
// servidor la permite, si cabe en lo que queda del día y si el máximo no pasa del tope por ejecución (US$ 0,50).
// No da el veredicto (eso es de una persona: 27 o 38) y no publica.
//   PT17_VERSION=<uuid> node simular-pt17.cjs <sesion.json> <llaves.json>
'use strict';
const fs = require('fs');
const crypto = require('crypto');

const [, , SESION, LLAVES] = process.argv;
const VERSION = process.env.PT17_VERSION;
if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(String(VERSION))) {
  console.error('falta PT17_VERSION (uuid): no se lanza nada');
  process.exit(2);
}
const { token } = JSON.parse(fs.readFileSync(SESION, 'utf8'));
const API = 'https://api.ironbodyneiva.cloud/api/admin/ultron-studio';
const CODIGOS = ['C-01', 'C-02', 'C-03', 'C-04', 'C-05', 'C-06', 'C-07', 'C-08', 'C-09', 'C-10', 'C-12'];
const usd = (m) => (typeof m === 'number' ? 'US$ ' + (m / 1e6).toFixed(4) : '?');
const corto = (v, n = 400) => { const s = typeof v === 'string' ? v : JSON.stringify(v); return s === undefined ? 'undefined' : (s.length > n ? s.slice(0, n) + '…' : s); };
const espera = (ms) => new Promise((r) => setTimeout(r, ms));
const hora = () => new Date().toISOString().slice(11, 19) + ' UTC';
const para = (m, c = 3) => { console.log(`DETENIDO (${hora()}): ${m}`); process.exit(c); };

async function llamar(metodo, ruta, cuerpo) {
  const r = await fetch(`${API}/${ruta}`, {
    method: metodo,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo),
  });
  let j = null;
  try { j = await r.json(); } catch { /* sin cuerpo */ }
  return { status: r.status, json: j, data: j && j.data !== undefined ? j.data : null, replayed: !!(j && j.replayed) };
}
const fallo = (r) => `HTTP ${r.status} · ${corto({ code: r.json?.code ?? r.json?.error ?? null, message: r.json?.message ?? null }, 400)}`;

(async () => {
  console.log(`── SIMULACIÓN DEL STUDIO · ${new Date().toISOString()} ──`);
  const k = fs.existsSync(LLAVES) ? JSON.parse(fs.readFileSync(LLAVES, 'utf8')) : { run: crypto.randomUUID() };
  fs.writeFileSync(LLAVES, JSON.stringify(k, null, 2), { mode: 0o600 });

  const v = await llamar('GET', `versions/${VERSION}`);
  if (v.status !== 200 || !v.data) para('no se pudo leer la versión: ' + fallo(v));
  console.log(`[versión ${VERSION.slice(0, 8)}] «${v.data.label}» · ${v.data.status} · contenido ${String(v.data.contentHash).slice(0, 8)} · íntegra: ${v.data.integrityOk}`);
  if (v.data.status !== 'APPROVED' || v.data.integrityOk !== true || !String(v.data.contentHash).startsWith('24b29173')) para('la versión no es la esperada (APPROVED, contenido 24b29173)');

  const lista = await llamar('GET', 'lab/scenarios');
  if (lista.status !== 200 || !Array.isArray(lista.data)) para('no se pudo leer el catálogo de escenarios: ' + fallo(lista));
  const elegidos = CODIGOS.map((c) => lista.data.find((e) => e.code === c && e.status === 'active'));
  if (elegidos.some((e) => !e)) para('falta alguno de los 11 escenarios del catálogo (C-01 a C-10 y C-12)');
  const cuerpo = { target: { kind: 'version', uuid: VERSION }, scenarioUuids: elegidos.map((e) => e.uuid) };

  const e = await llamar('POST', 'lab/estimate', cuerpo);
  if (e.status !== 200 || !e.data) para('sin estimación: ' + fallo(e));
  const x = e.data;
  console.log(`[estimación] ${hora()} · ${cuerpo.scenarioUuids.length} casos · esperado ${usd(x.estimate?.expectedMicros)}, como mucho ${usd(x.estimate?.maxMicros)} · hoy: tope ${usd(x.budget?.dailyCapMicros)}, queda ${usd(x.budget?.remainingMicros)} · prompts ${x.promptVersion} · permitida: ${x.allowed} · negativa: ${corto(x.refusal, 200)}`);
  if (x.allowed !== true) para('el servidor NO la permite: ' + corto(x.refusal, 300));
  if (!(x.estimate?.maxMicros <= 500000)) para('el máximo pasa del tope por ejecución (US$ 0,50)');
  if (!(x.budget?.remainingMicros >= x.estimate?.maxMicros)) para('no cabe en lo que queda del día: no se lanza');

  const r = await llamar('POST', 'lab/runs', { ...cuerpo, acceptedMaxCostMicros: x.estimate.maxMicros, clientRequestId: k.run });
  if (![200, 201, 202].includes(r.status) || !r.data?.uuid) para('no se pudo lanzar: ' + fallo(r));
  const uuid = r.data.uuid;
  console.log(`    LANZADA${r.replayed ? ' (repetición: ya estaba)' : ''} → HTTP ${r.status} · ${uuid} · ${r.data.status}`);
  let g = null; let estado = r.data.status;
  for (let t = 0; t < 150; t++) {
    await espera(6000);
    g = await llamar('GET', `lab/runs/${uuid}`);
    if (g.status === 401 || g.status === 403) para(`la sesión técnica caducó mientras se esperaba; la ejecución sigue en el servidor (${uuid})`, 4);
    estado = g.data?.status ?? estado;
    if (['completed', 'stopped', 'cancelled', 'failed'].includes(estado)) break;
  }
  console.log(`    TERMINADA ${hora()} · ${estado} · coste ${usd(g?.data?.costMicros)} · propuesta de la IA: ${corto(g?.data?.aiRecommendation ?? g?.data?.ai_recommendation ?? null, 60)} · ${corto({ outcomes: g?.data?.summary?.outcomes, progress: g?.data?.summary?.progress }, 300)}`);
  console.log(`SIMULACIÓN ${estado === 'completed' ? 'COMPLETA' : 'NO COMPLETA'} · ejecución ${uuid} · el veredicto lo da una persona (27 o 38), no este guion`);
})().catch((e) => { console.log('ERROR ' + String(e && e.message ? e.message : e).slice(0, 300)); process.exit(1); });
