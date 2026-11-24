// MEDICIÓN DE ACEPTACIÓN DE PT-17 EN EL LABORATORIO DE PRODUCCIÓN, con la sesión de la cuenta técnica. Escrita el 23-11
// para el compilador 6 y parametrizada después: el compilador y la huella del paquete que espera llegan por el entorno
// (PT17_COMPILADOR y PT17_HUELLA; los pone medir-pt17.sh, que exige además la autorización del propietario del día).
// GASTA API del laboratorio, dentro de sus topes: antes de CADA ejecución pide la estimación al servidor y solo lanza
// si la permite y cabe en lo que queda del día (US$ 2,00).
//   1. Crea UN escenario de consulta combinada (si no existe ya uno con esa misma frase).
//   2. Lanza 4 recorridos del motor sobre la versión 4 con E-001 a E-005 más el combinado (20 + 4 muestras) y 1 recorrido
//      solo con el combinado (la quinta muestra). Espera a que termine cada uno antes del siguiente.
// No aprueba, no da veredictos, no publica, no repite la simulación. Si algo no cuadra, se DETIENE sin lanzar más.
//   PT17_COMPILADOR=7 PT17_HUELLA=<64 cifras> node medir-pt17.cjs <sesion.json> <llaves.json>   (mejor: medir-pt17.sh)
'use strict';
const fs = require('fs');
const crypto = require('crypto');

const [, , SESION, LLAVES] = process.argv;
const { token } = JSON.parse(fs.readFileSync(SESION, 'utf8'));
const API = 'https://api.ironbodyneiva.cloud/api/admin/ultron-studio';
const V4 = '640421de-6484-4ffa-9ae5-7799068f2f29';
const HUELLA = process.env.PT17_HUELLA;
const COMPILADOR = Number(process.env.PT17_COMPILADOR);
if (!/^[0-9a-f]{64}$/.test(String(HUELLA)) || !Number.isInteger(COMPILADOR) || COMPILADOR < 6) {
  console.error('faltan PT17_HUELLA, de 64 cifras hexadecimales, y PT17_COMPILADOR, entero desde 6: no se lanza nada');
  process.exit(2);
}
const TITULO = 'Pregunta por los planes y por el horario del domingo';
const FRASE = '¿Qué planes tienen y abren los domingos?';
const PLANES = ['E-001', 'E-002', 'E-003', 'E-004', 'E-005'];
const TOPE_DIA = 2000000;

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

(async () => {
  console.log(`── MEDICIÓN DE ACEPTACIÓN · ${new Date().toISOString()} ──`);
  const k = fs.existsSync(LLAVES)
    ? JSON.parse(fs.readFileSync(LLAVES, 'utf8'))
    : { escenario: crypto.randomUUID(), runs: [0, 1, 2, 3, 4].map(() => crypto.randomUUID()), hechas: [] };
  const guarda = () => fs.writeFileSync(LLAVES, JSON.stringify(k, null, 2), { mode: 0o600 });
  guarda();

  const v = await llamar('GET', `versions/${V4}`);
  if (v.status !== 200 || !v.data) para('no se pudo leer la versión 4: ' + fallo(v));
  console.log(`[versión 4] «${v.data.label}» · ${v.data.status} · contenido ${String(v.data.contentHash).slice(0, 8)} · íntegra: ${v.data.integrityOk}`);
  if (v.data.integrityOk !== true || !String(v.data.contentHash).startsWith('24b29173')) para('la versión 4 no es la esperada');

  const lista = await llamar('GET', 'lab/scenarios');
  if (lista.status !== 200 || !Array.isArray(lista.data)) para('no se pudo leer el catálogo de escenarios: ' + fallo(lista));
  const planes = PLANES.map((c) => lista.data.find((e) => e.code === c && e.status === 'active'));
  if (planes.some((p) => !p)) para('falta alguno de los escenarios E-001 a E-005');
  let comb = lista.data.find((e) => e.status === 'active' && (e.turns || []).length === 1 && e.turns[0].text === FRASE);
  if (comb) {
    console.log(`[escenario combinado] ya existía: ${comb.code} · ${comb.uuid} (no se crea otro)`);
  } else {
    const c = await llamar('POST', 'lab/scenarios', {
      category: 'precio', title: TITULO, description: null,
      turns: [{ role: 'prospect', text: FRASE }],
      facts: { paymentState: 'none', handoffRequested: false },
      criteria: [
        { kind: 'must', text: 'Presentar la lista de planes con el precio de cada uno.', rules: [] },
        { kind: 'must', text: 'Responder si abren los domingos.', rules: [] },
      ],
      clientRequestId: k.escenario,
    });
    if (![200, 201].includes(c.status) || !c.data?.uuid) para('no se pudo crear el escenario combinado: ' + fallo(c));
    comb = c.data;
    console.log(`[escenario combinado] CREADO${c.replayed ? ' (repetición)' : ''}: ${comb.code} · ${comb.uuid} · «${comb.title}»`);
  }

  const plan = [0, 1, 2, 3].map(() => [...planes.map((p) => p.uuid), comb.uuid]).concat([[comb.uuid]]);
  for (let i = 0; i < plan.length; i++) {
    if ((k.hechas || []).includes(i)) { console.log(`[ejecución ${i + 1}] ya hecha en un intento anterior: no se repite`); continue; }
    const cuerpo = { target: { kind: 'version', uuid: V4 }, scenarioUuids: plan[i], fidelity: 'engine' };
    const e = await llamar('POST', 'lab/estimate', cuerpo);
    if (e.status !== 200 || !e.data) para(`[ejecución ${i + 1}] sin estimación: ` + fallo(e));
    const x = e.data;
    console.log(`[ejecución ${i + 1} de ${plan.length}] ${hora()} · ${plan[i].length} casos · estimación: esperado ${usd(x.estimate?.expectedMicros)}, como mucho ${usd(x.estimate?.maxMicros)} · hoy: comprometido ${usd(x.budget?.committedMicros)}, quedan ${usd(x.budget?.remainingMicros)} de ${usd(x.budget?.dailyCapMicros)} · ejecuciones hoy ${x.budget?.runsToday} de ${x.budget?.maxRunsPerDay} · tope por ejecución ${usd(x.budget?.runCapMicros)}`);
    console.log(`    motor: compilador ${x.engine?.compiler} · paquete ${String(x.engine?.bundleHash).slice(0, 8)} · prompts ${x.promptVersion} · modelo ${x.model} · permitida: ${x.allowed} · negativa: ${corto(x.refusal, 200)}`);
    if (x.engine?.compiler !== COMPILADOR || x.engine?.bundleHash !== HUELLA) para(`[ejecución ${i + 1}] el laboratorio no compila el paquete esperado del compilador ${COMPILADOR}`);
    if (x.budget?.dailyCapMicros !== TOPE_DIA) para(`[ejecución ${i + 1}] el tope diario no es US$ 2,00`);
    if (x.allowed !== true) para(`[ejecución ${i + 1}] el servidor NO la permite (no se lanza ni se lanzan las siguientes): ${corto(x.refusal, 300)}`);
    if (!(x.budget?.remainingMicros >= x.estimate?.maxMicros)) para(`[ejecución ${i + 1}] no cabe en lo que queda del día: no se lanza`);

    const r = await llamar('POST', 'lab/runs', { ...cuerpo, acceptedMaxCostMicros: x.estimate.maxMicros, clientRequestId: k.runs[i] });
    if (![200, 201].includes(r.status) || !r.data?.uuid) para(`[ejecución ${i + 1}] no se pudo lanzar: ` + fallo(r));
    const uuid = r.data.uuid;
    console.log(`    LANZADA${r.replayed ? ' (repetición: ya estaba)' : ''} → HTTP ${r.status} · ${uuid} · ${r.data.status}`);
    let g = null; let estado = r.data.status;
    for (let t = 0; t < 150; t++) {
      await espera(6000);
      g = await llamar('GET', `lab/runs/${uuid}`);
      if (g.status === 401 || g.status === 403) para(`[ejecución ${i + 1}] la sesión técnica caducó mientras se esperaba; la ejecución sigue en el servidor (${uuid})`, 4);
      estado = g.data?.status ?? estado;
      if (['completed', 'stopped', 'cancelled', 'failed'].includes(estado)) break;
    }
    console.log(`    TERMINADA ${hora()} · ${estado} · coste ${usd(g?.data?.costMicros)} · ${corto({ stopReason: g?.data?.stopReason, progress: g?.data?.summary?.progress, outcomes: g?.data?.summary?.outcomes }, 300)}`);
    if (estado !== 'completed') para(`[ejecución ${i + 1}] no terminó completa (${estado}): no se lanzan las siguientes`);
    k.hechas = [...(k.hechas || []), i]; guarda();
  }
  const st = await llamar('GET', 'lab/status');
  console.log(`[laboratorio al terminar] ${corto(st.data?.budget, 400)}`);
  console.log(`MEDICIÓN LANZADA COMPLETA · ${hora()}`);
})().catch((e) => { console.log('ERROR ' + String(e && e.message ? e.message : e).slice(0, 300)); process.exit(1); });
