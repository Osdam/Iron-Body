// MEDICIÓN DE ACEPTACIÓN DE PT-17 EN EL LABORATORIO DE PRODUCCIÓN, con la sesión de la cuenta técnica. Escrita el 23-11
// para el compilador 6 y parametrizada después. Por el entorno llegan la versión que se mide (PT17_VERSION; desde el
// 24-11, la puerta 2, §3.4: la v5) y el compilador y la huella del paquete que espera (PT17_COMPILADOR y PT17_HUELLA).
// Los pone medir-pt17.sh, que exige además la autorización del propietario del día.
// GASTA API del laboratorio, dentro de sus topes: antes de CADA ejecución pide la estimación al servidor y solo lanza
// si la permite y cabe en lo que queda del día (US$ 2,00).
//   1. Crea UN escenario de consulta combinada (si no existe ya uno con esa misma frase).
//   2. Lanza 4 recorridos del motor sobre la versión medida con E-001 a E-005 más el combinado (20 + 4 muestras) y
//      1 recorrido solo con el combinado (la quinta muestra). Espera a que termine cada uno antes del siguiente.
// No aprueba, no da veredictos, no publica, no repite la simulación. Si algo no cuadra, se DETIENE sin lanzar más.
//   PT17_VERSION=<uuid> PT17_COMPILADOR=8 PT17_HUELLA=<64 cifras> node medir-pt17.cjs <sesion.json> <llaves.json>
//   (mejor: medir-pt17.sh)
'use strict';
const fs = require('fs');
const crypto = require('crypto');

const [, , SESION, LLAVES] = process.argv;
const { token } = JSON.parse(fs.readFileSync(SESION, 'utf8'));
const API = 'https://api.ironbodyneiva.cloud/api/admin/ultron-studio';
// La versión medida: la v5 (puerta 2, §3.2) tiene el MISMO contenido que la v4 (640421de-…), `24b29173`.
const VERSION = process.env.PT17_VERSION;
const CONTENIDO = '24b29173';
const HUELLA = process.env.PT17_HUELLA;
const COMPILADOR = Number(process.env.PT17_COMPILADOR);
if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(String(VERSION))
  || !/^[0-9a-f]{64}$/.test(String(HUELLA)) || !Number.isInteger(COMPILADOR) || COMPILADOR < 6) {
  console.error('faltan PT17_VERSION (uuid), PT17_HUELLA (64 cifras hexadecimales) y PT17_COMPILADOR (entero desde 6): no se lanza nada');
  process.exit(2);
}
const TITULO = 'Pregunta por los planes y por el horario del domingo';
const FRASE = '¿Qué planes tienen y abren los domingos?';
const PLANES = ['E-001', 'E-002', 'E-003', 'E-004', 'E-005'];
// El tope diario que el propietario autorizó para el día de la medición (micro-US$): por defecto, US$ 2,00. El 24-11-2026
// autorizó US$ 2,70 solo para ese día (AUT-PT17-HOY). Si el servidor tiene otro, el lanzador se DETIENE sin gastar.
const TOPE_DIA = Number(process.env.PT17_TOPE_DIA_MICROS || 2000000);
if (!Number.isInteger(TOPE_DIA) || TOPE_DIA < 2000000 || TOPE_DIA > 2700000) {
  console.error('PT17_TOPE_DIA_MICROS fuera de lo autorizado (de 2000000 a 2700000): no se lanza nada');
  process.exit(2);
}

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

  const v = await llamar('GET', `versions/${VERSION}`);
  if (v.status !== 200 || !v.data) para('no se pudo leer la versión medida: ' + fallo(v));
  console.log(`[versión ${VERSION.slice(0, 8)}] «${v.data.label}» · ${v.data.status} · contenido ${String(v.data.contentHash).slice(0, 8)} · íntegra: ${v.data.integrityOk}`);
  if (v.data.integrityOk !== true || !String(v.data.contentHash).startsWith(CONTENIDO)) para(`la versión medida no es la esperada (contenido ${CONTENIDO}…)`);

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

  // COMPROBACIÓN PREVIA DEL PEOR CASO (24-11-2026, petición del propietario: «verifica que el presupuesto disponible
  // cubra el peor escenario permitido»). No gasta nada: lab/estimate solo calcula. Si ninguna ejecución se ha hecho
  // todavía, el peor caso que admite el servidor es que las 5 cuesten su máximo estimado. Si no cabe entero en lo que
  // queda del día, no se lanza NINGUNA, para que la medición no quede a medias. La simulación del Studio (H7) se informa
  // aparte: solo se lanza si la medición supera los umbrales, y su admisión la decide el servidor con el gasto real.
  if ((k.hechas || []).length === 0) {
    const previa = async (escenarios, fidelidad) => {
      const r = await llamar('POST', 'lab/estimate', { target: { kind: 'version', uuid: VERSION }, scenarioUuids: escenarios, ...(fidelidad ? { fidelity: fidelidad } : {}) });
      if (r.status !== 200 || !r.data) para('comprobación previa sin estimación: ' + fallo(r));
      return r.data;
    };
    const e6 = await previa(plan[0], 'engine');
    const e1 = await previa(plan[4], 'engine');
    if (e6.engine?.compiler !== COMPILADOR || e6.engine?.bundleHash !== HUELLA) para('comprobación previa: el laboratorio no compila el paquete esperado');
    if (e6.budget?.dailyCapMicros !== TOPE_DIA) para(`comprobación previa: el tope diario no es el autorizado (${usd(TOPE_DIA)})`);
    const peor = 4 * e6.estimate.maxMicros + e1.estimate.maxMicros;
    const queda = e6.budget?.remainingMicros;
    console.log(`[comprobación previa] ${hora()} · máximo por ejecución de ${plan[0].length} casos ${usd(e6.estimate.maxMicros)} y la de 1 caso ${usd(e1.estimate.maxMicros)} · peor caso de las 5: ${usd(peor)} · queda hoy ${usd(queda)} (tope ${usd(e6.budget?.dailyCapMicros)}, comprometido ${usd(e6.budget?.committedMicros ?? ((e6.budget?.spentMicros ?? 0) + (e6.budget?.reservedMicros ?? 0)))})`);
    if (!(queda >= peor)) para(`comprobación previa: el peor caso de la medición (${usd(peor)}) NO cabe en lo que queda hoy (${usd(queda)}): no se lanza ninguna ejecución`);
    // La simulación del Studio (H7) NO se estima aquí: su juego de escenarios es otro (el 24-11 un intento de estimarla con
    // todos los activos dio 422, «no más de 12», y paró el lanzador ANTES de lanzar nada, sin gasto). Solo se informa con
    // el máximo de las simulaciones anteriores de 11 escenarios (199 953 micros); su admisión la decide el servidor.
    const SIMULACION_ANTERIOR = 199953;
    const conSimulacion = peor + SIMULACION_ANTERIOR;
    console.log(`[comprobación previa] simulación del Studio (informativo, máximo de las anteriores ${usd(SIMULACION_ANTERIOR)}) · peor caso de medición y simulación ${usd(conSimulacion)} → ${queda >= conSimulacion ? 'cabe' : 'NO cabe en el peor caso (se decidiría con el gasto real)'}`);
    console.log('[comprobación previa] la medición completa CABE en el peor caso: se lanza');
  }

  for (let i = 0; i < plan.length; i++) {
    if ((k.hechas || []).includes(i)) { console.log(`[ejecución ${i + 1}] ya hecha en un intento anterior: no se repite`); continue; }
    const cuerpo = { target: { kind: 'version', uuid: VERSION }, scenarioUuids: plan[i], fidelity: 'engine' };
    const e = await llamar('POST', 'lab/estimate', cuerpo);
    if (e.status !== 200 || !e.data) para(`[ejecución ${i + 1}] sin estimación: ` + fallo(e));
    const x = e.data;
    console.log(`[ejecución ${i + 1} de ${plan.length}] ${hora()} · ${plan[i].length} casos · estimación: esperado ${usd(x.estimate?.expectedMicros)}, como mucho ${usd(x.estimate?.maxMicros)} · hoy: comprometido ${usd(x.budget?.committedMicros)}, quedan ${usd(x.budget?.remainingMicros)} de ${usd(x.budget?.dailyCapMicros)} · ejecuciones hoy ${x.budget?.runsToday} de ${x.budget?.maxRunsPerDay} · tope por ejecución ${usd(x.budget?.runCapMicros)}`);
    console.log(`    motor: compilador ${x.engine?.compiler} · paquete ${String(x.engine?.bundleHash).slice(0, 8)} · prompts ${x.promptVersion} · modelo ${x.model} · permitida: ${x.allowed} · negativa: ${corto(x.refusal, 200)}`);
    if (x.engine?.compiler !== COMPILADOR || x.engine?.bundleHash !== HUELLA) para(`[ejecución ${i + 1}] el laboratorio no compila el paquete esperado del compilador ${COMPILADOR}`);
    if (x.budget?.dailyCapMicros !== TOPE_DIA) para(`[ejecución ${i + 1}] el tope diario no es el autorizado (${usd(TOPE_DIA)})`);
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
