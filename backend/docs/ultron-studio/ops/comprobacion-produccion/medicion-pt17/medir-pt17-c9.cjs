// MEDICIÓN FORMAL DE ACEPTACIÓN DE PT-17 · compilador 9, revisión .7 · laboratorio de producción, sesión de la cuenta técnica.
// Escrita el 28-11-2026 a partir de medir-pt17.cjs (el del compilador 8, que no se toca: es evidencia del 24-11).
//
// Autorización del propietario del 28-11-2026 (decisión 4): medición con gpt-4.1-mini y un gasto máximo de US$ 2,00, SOLO si
// la versión candidata es nueva, está aprobada por la cuenta 38, corresponde a la revisión .7 y la medición no publica
// respuestas a clientes. Este lanzador comprueba lo que puede ver por la API y se DETIENE sin gastar si algo no cuadra:
//   - la versión está APPROVED, es íntegra y tiene el contenido esperado (que la aprobó la 38 se comprueba aparte, en la base);
//   - el laboratorio compila el compilador, el paquete y la versión de instrucciones esperados, con el modelo esperado;
//   - el tope diario y el tope por ejecución son los de siempre (US$ 2,00 y US$ 0,50): no se cambia ningún tope;
//   - el PEOR caso de los 9 lotes cabe en lo que queda del día Y en el gasto autorizado; si no, no se lanza NINGUNO.
// Los 25 casos de siempre, en los 9 lotes de la medición del c9 (para no pasar del tope por ejecución): cuatro grupos de
// E-001 a E-005 (los 20 principales) seguidos cada uno de su control E-006, y un control final (5 controles).
// El laboratorio no envía WhatsApp ni publica nada. Este guion no aprueba, no da veredictos y no publica.
//   PT17_VERSION=<uuid> PT17_HUELLA=<64 hex> PT17_PROMPTS=<versión de instrucciones> node medir-pt17-c9.cjs <sesion.json> <llaves.json>
'use strict';
const fs = require('fs');
const crypto = require('crypto');

const [, , SESION, LLAVES] = process.argv;
const { token } = JSON.parse(fs.readFileSync(SESION, 'utf8'));
const API = 'https://api.ironbodyneiva.cloud/api/admin/ultron-studio';
const VERSION = process.env.PT17_VERSION;
const HUELLA = process.env.PT17_HUELLA;
const PROMPTS = process.env.PT17_PROMPTS;
const COMPILADOR = 9;
const MODELO = 'gpt-4.1-mini';
const CONTENIDO = '24b29173';
const TOPE_DIA = 2000000;
const TOPE_EJECUCION = 500000;
const GASTO_MAX = Number(process.env.PT17_GASTO_MAX_MICROS || 2000000);
if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(String(VERSION)) || !/^[0-9a-f]{64}$/.test(String(HUELLA))
  || !/^motor-S3-c9-\d{4}-\d{2}-\d{2}\.\d+$/.test(String(PROMPTS)) || !Number.isInteger(GASTO_MAX) || GASTO_MAX < 1 || GASTO_MAX > 2000000) {
  console.error('faltan PT17_VERSION (uuid), PT17_HUELLA (64 hex) y PT17_PROMPTS (motor-S3-c9-AAAA-MM-DD.N), o PT17_GASTO_MAX_MICROS pasa de lo autorizado (2000000): no se lanza nada');
  process.exit(2);
}
const FRASE = '¿Qué planes tienen y abren los domingos?';
const PLANES = ['E-001', 'E-002', 'E-003', 'E-004', 'E-005'];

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
const fallo = (r) => `HTTP ${r.status} · ${corto({ code: r.json?.code ?? r.json?.error ?? null, message: r.json?.message ?? null, errors: r.json?.errors ?? null }, 500)}`;
const comprometido = (b) => b?.committedMicros ?? ((b?.spentMicros ?? 0) + (b?.reservedMicros ?? 0));

// Lo que tiene que cumplir CADA estimación antes de lanzar: el contrato exacto y los topes de siempre.
function exige(x, etiqueta) {
  if (x.engine?.compiler !== COMPILADOR) para(`${etiqueta}: el laboratorio no usa el compilador ${COMPILADOR} (dice ${x.engine?.compiler})`);
  if (x.engine?.bundleHash !== HUELLA) para(`${etiqueta}: el paquete de instrucciones no es el esperado (dice ${String(x.engine?.bundleHash).slice(0, 12)}…)`);
  if (x.promptVersion !== PROMPTS) para(`${etiqueta}: la versión de instrucciones no es ${PROMPTS} (dice ${x.promptVersion}): la versión medida no corresponde a la revisión esperada`);
  if (x.model !== MODELO) para(`${etiqueta}: el modelo no es ${MODELO} (dice ${x.model})`);
  if (x.budget?.dailyCapMicros !== TOPE_DIA) para(`${etiqueta}: el tope diario no es ${usd(TOPE_DIA)} (dice ${usd(x.budget?.dailyCapMicros)}); no se cambia ningún tope`);
  if (x.budget?.runCapMicros !== TOPE_EJECUCION) para(`${etiqueta}: el tope por ejecución no es ${usd(TOPE_EJECUCION)}`);
  if (!(x.estimate?.maxMicros <= TOPE_EJECUCION)) para(`${etiqueta}: el máximo estimado (${usd(x.estimate?.maxMicros)}) pasa del tope por ejecución`);
}

(async () => {
  console.log(`── MEDICIÓN FORMAL PT-17 · c9 · ${PROMPTS} · ${new Date().toISOString()} ──`);
  const k = fs.existsSync(LLAVES) ? JSON.parse(fs.readFileSync(LLAVES, 'utf8')) : { runs: Array.from({ length: 9 }, () => crypto.randomUUID()), hechas: [], costes: {} };
  const guarda = () => fs.writeFileSync(LLAVES, JSON.stringify(k, null, 2), { mode: 0o600 });
  guarda();

  const v = await llamar('GET', `versions/${VERSION}`);
  if (v.status !== 200 || !v.data) para('no se pudo leer la versión medida: ' + fallo(v));
  console.log(`[versión ${VERSION.slice(0, 8)}] «${v.data.label}» · ${v.data.status} · contenido ${String(v.data.contentHash).slice(0, 8)} · íntegra: ${v.data.integrityOk}`);
  if (v.data.status !== 'APPROVED') para(`la versión no está aprobada (${v.data.status}): la medición formal exige una versión aprobada por otra cuenta`);
  if (v.data.integrityOk !== true || !String(v.data.contentHash).startsWith(CONTENIDO)) para(`la versión medida no es la esperada (contenido ${CONTENIDO}…)`);

  const lista = await llamar('GET', 'lab/scenarios');
  if (lista.status !== 200 || !Array.isArray(lista.data)) para('no se pudo leer el catálogo de escenarios: ' + fallo(lista));
  const planes = PLANES.map((c) => lista.data.find((e) => e.code === c && e.status === 'active'));
  if (planes.some((p) => !p)) para('falta alguno de los escenarios E-001 a E-005');
  const comb = lista.data.find((e) => e.status === 'active' && (e.turns || []).length === 1 && e.turns[0].text === FRASE);
  if (!comb) para('no existe el escenario de control (la consulta combinada E-006): no se crea ninguno en la medición formal');
  console.log(`[escenarios] principales: ${planes.map((p) => p.code).join(', ')} · control: ${comb.code}`);

  const principales = planes.map((p) => p.uuid);
  const plan = [0, 1, 2, 3].flatMap(() => [principales, [comb.uuid]]).concat([[comb.uuid]]);
  const estimar = async (escenarios) => {
    const r = await llamar('POST', 'lab/estimate', { target: { kind: 'version', uuid: VERSION }, scenarioUuids: escenarios, fidelity: 'engine' });
    if (r.status !== 200 || !r.data) para('sin estimación: ' + fallo(r));
    return r.data;
  };

  // COMPROBACIÓN PREVIA, SIN GASTO: el contrato exacto y el peor caso de los 9 lotes (o de los que falten).
  const e5 = await estimar(plan[0]);
  const e1 = await estimar(plan[1]);
  exige(e5, 'comprobación previa (5 principales)');
  exige(e1, 'comprobación previa (control)');
  const inicio = k.inicioComprometido ?? comprometido(e5.budget);
  if (k.inicioComprometido === undefined) { k.inicioComprometido = inicio; k.inicioEjecuciones = e5.budget?.runsToday; guarda(); }
  const faltan = plan.map((p, i) => i).filter((i) => !(k.hechas || []).includes(i));
  const peor = faltan.reduce((s, i) => s + (plan[i].length === 5 ? e5.estimate.maxMicros : e1.estimate.maxMicros), 0);
  const gastado = comprometido(e5.budget) - inicio;
  const queda = e5.budget?.remainingMicros;
  console.log(`[comprobación previa] ${hora()} · compilador ${e5.engine?.compiler} · paquete ${String(e5.engine?.bundleHash).slice(0, 12)}… · instrucciones ${e5.promptVersion} · modelo ${e5.model}`);
  console.log(`[comprobación previa] máximo por lote de 5: ${usd(e5.estimate.maxMicros)} (esperado ${usd(e5.estimate.expectedMicros)}) · por control: ${usd(e1.estimate.maxMicros)} · lotes que faltan: ${faltan.length} de 9 · peor caso de lo que falta: ${usd(peor)}`);
  console.log(`[comprobación previa] hoy: tope ${usd(e5.budget?.dailyCapMicros)}, comprometido ${usd(comprometido(e5.budget))}, queda ${usd(queda)} · ejecuciones ${e5.budget?.runsToday} de ${e5.budget?.maxRunsPerDay} · gastado por esta medición: ${usd(gastado)} · gasto autorizado: ${usd(GASTO_MAX)}`);
  if (!(queda >= peor)) para(`el peor caso (${usd(peor)}) NO cabe en lo que queda hoy (${usd(queda)}): no se lanza ningún lote`);
  if (!(gastado + peor <= GASTO_MAX)) para(`lo gastado más el peor caso (${usd(gastado + peor)}) pasa del gasto autorizado (${usd(GASTO_MAX)}): no se lanza ningún lote`);
  if (!((e5.budget?.runsToday ?? 0) + faltan.length <= (e5.budget?.maxRunsPerDay ?? 0))) para('no quedan ejecuciones suficientes hoy para los lotes que faltan');
  console.log('[comprobación previa] la medición completa CABE en el peor caso, dentro del gasto autorizado: se lanza');

  for (let i = 0; i < plan.length; i++) {
    const nombre = `lote ${i + 1} de ${plan.length} (${plan[i].length === 5 ? '5 principales' : 'control'})`;
    if ((k.hechas || []).includes(i)) { console.log(`[${nombre}] ya hecho en un intento anterior: no se repite`); continue; }
    const cuerpo = { target: { kind: 'version', uuid: VERSION }, scenarioUuids: plan[i], fidelity: 'engine' };
    const x = await estimar(plan[i]);
    exige(x, nombre);
    const ya = comprometido(x.budget) - inicio;
    console.log(`[${nombre}] ${hora()} · máximo ${usd(x.estimate?.maxMicros)} · gastado por la medición ${usd(ya)} · queda hoy ${usd(x.budget?.remainingMicros)} · permitida: ${x.allowed} · negativa: ${corto(x.refusal, 200)}`);
    if (x.allowed !== true) para(`[${nombre}] el servidor NO lo permite: ${corto(x.refusal, 300)}`);
    if (!(x.budget?.remainingMicros >= x.estimate?.maxMicros)) para(`[${nombre}] no cabe en lo que queda del día`);
    if (!(ya + x.estimate.maxMicros <= GASTO_MAX)) para(`[${nombre}] pasaría del gasto autorizado (${usd(GASTO_MAX)})`);

    const r = await llamar('POST', 'lab/runs', { ...cuerpo, acceptedMaxCostMicros: x.estimate.maxMicros, clientRequestId: k.runs[i] });
    if (![200, 201].includes(r.status) || !r.data?.uuid) para(`[${nombre}] no se pudo lanzar: ` + fallo(r));
    const uuid = r.data.uuid;
    console.log(`    LANZADO${r.replayed ? ' (repetición: ya estaba)' : ''} → HTTP ${r.status} · ${uuid} · ${r.data.status}`);
    let g = null; let estado = r.data.status;
    for (let t = 0; t < 150; t++) {
      await espera(6000);
      g = await llamar('GET', `lab/runs/${uuid}`);
      if (g.status === 401 || g.status === 403) para(`[${nombre}] la sesión técnica caducó mientras se esperaba; la ejecución sigue en el servidor (${uuid})`, 4);
      estado = g.data?.status ?? estado;
      if (['completed', 'stopped', 'cancelled', 'failed'].includes(estado)) break;
    }
    console.log(`    TERMINADO ${hora()} · ${estado} · ${corto({ stopReason: g?.data?.stopReason, outcomes: g?.data?.summary?.outcomes }, 300)}`);
    if (estado !== 'completed') para(`[${nombre}] no terminó completo (${estado}): no se lanzan los siguientes`);
    k.hechas = [...(k.hechas || []), i]; k.costes[uuid] = true; guarda();
  }
  const st = await llamar('GET', 'lab/status');
  const fin = comprometido(st.data?.budget);
  console.log(`[laboratorio al terminar] ${corto(st.data?.budget, 400)}`);
  console.log(`[gasto de la medición] ${usd(fin - inicio)} de ${usd(GASTO_MAX)} autorizados · ejecuciones del día: ${st.data?.budget?.runsToday} (al empezar, ${k.inicioEjecuciones})`);
  console.log(`MEDICIÓN LANZADA COMPLETA · 9 lotes · ${hora()}`);
})().catch((e) => { console.log('ERROR ' + String(e && e.message ? e.message : e).slice(0, 300)); process.exit(1); });
