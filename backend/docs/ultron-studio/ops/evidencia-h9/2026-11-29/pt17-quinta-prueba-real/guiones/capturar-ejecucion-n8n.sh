#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): guarda un EXTRACTO SANEADO de una ejecución de n8n antes de que n8n la borre.
# Por qué: n8n conserva solo las últimas 10 000 ejecuciones (valor por defecto) y las oleadas de avisos crean más de
# 4 000 por hora: las seis ejecuciones con error de la mañana del 29-11 se borraron solas esa misma tarde.
# Se ejecuta EN EL SERVIDOR: ssh ironbody-vps 'bash -s <id de ejecución> <id del flujo>' < capturar-ejecucion-n8n.sh
# Qué saca: la fila (estado, modo, horas), el orden de los nodos con su duración y su error, y una lista CERRADA de
# campos sin datos personales (códigos HTTP, perfil del turno, modelo, tokens, resultado del commit).
# Qué NO saca: cabeceras del webhook (llevan la credencial), textos de instrucciones, tokens de decide ni teléfonos.
export LC_ALL=C
EX="${1:?id de la ejecución}"; WF="${2:?id del flujo}"
[[ "$EX" =~ ^[0-9]+$ ]] || { echo "id no válido"; exit 2; }
[[ "$WF" =~ ^[A-Za-z0-9]+$ ]] || { echo "flujo no válido"; exit 2; }
nq() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=15000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -F ' | ' -c "$1" < /dev/null; }
LEE=$(cat <<'JS'
let s = ""; process.stdin.on("data", (d) => { s += d; }).on("end", () => {
  let parse; try { parse = require("/usr/local/lib/node_modules/n8n/node_modules/flatted").parse; } catch (e) { parse = require("flatted").parse; }
  if (!s.trim()) { console.log("SIN DATOS: la ejecución ya no tiene datos en n8n"); return; }
  const d = parse(s.trim()); const r = d.resultData || {}; const run = r.runData || {};
  const filas = Object.entries(run).flatMap(([n, v]) => v.map((x, k) => ({ n, k, i: x.executionIndex ?? 0, t: x.startTime, ms: x.executionTime, st: x.executionStatus || (x.error ? "error" : "ok"), e: x.error ? String(x.error.message || x.error.name).slice(0, 160) : null, j: (x.data && x.data.main && (x.data.main.find((m) => m && m.length) || [])[0] || {}).json || null, ramas: x.data && x.data.main ? x.data.main.map((m) => (m ? m.length : 0)) : [] }))).sort((a, b) => (a.i - b.i) || (a.t - b.t));
  const t0 = filas.length ? Math.min(...filas.map((x) => x.t)) : 0;
  const pick = (o, ruta) => ruta.split(".").reduce((a, k) => (a && typeof a === "object" ? a[k] : undefined), o);
  const CAMPOS = ["statusCode", "ultron_request.profile", "ultron_request.body.model", "ultron_request.body.max_output_tokens", "model", "status", "usage.input_tokens", "usage.output_tokens", "ultron_check.rewrite", "ultron_check.codes", "superseded", "rendirse", "ultron_intento3", "body.ok", "body.outcome", "body.fallback_mode", "body.code", "ok", "handled", "crm_status", "outcome", "fallback_mode", "prompt_mode", "studio_prompts.mode", "regeneration.contract", "generation.contract", "prompts.mode", "prompts.flow_rev", "prompts.bundle_hash", "prompts.version"];
  console.log("último nodo:", r.lastNodeExecuted, "· error de la ejecución:", r.error ? JSON.stringify({ nodo: r.error.node && r.error.node.name, clase: r.error.name, mensaje: String(r.error.message).slice(0, 200) }) : "ninguno", "· nodos ejecutados:", filas.length);
  for (const x of filas) {
    const vistos = [];
    if (x.j) for (const c of CAMPOS) { const v = pick(x.j, c); if (v !== undefined && (v === null || typeof v !== "object" || Array.isArray(v))) vistos.push(c + "=" + JSON.stringify(v).slice(0, 70)); }
    console.log(String(x.i).padStart(3), ("+" + (x.t - t0) + "ms").padStart(9), (x.ms + "ms").padStart(8), x.st.padEnd(8), x.n.padEnd(46), "salidas " + JSON.stringify(x.ramas), x.e ? "· ERROR " + x.e : "", vistos.length ? "· " + vistos.join(" ") : "");
  }
});
JS
)
echo "── extracto tomado a las $(date -u '+%Y-%m-%d %H:%M:%S') UTC · ejecución $EX del flujo $WF"
echo "fila (id | flujo | estado | modo | inicio UTC | fin UTC | segundos | reintento de | borrada):"
nq "select e.id, e.\"workflowId\", e.status, e.mode, to_char(e.\"startedAt\", 'YYYY-MM-DD HH24:MI:SS.MS'), coalesce(to_char(e.\"stoppedAt\", 'HH24:MI:SS.MS'), '-'), coalesce(round(extract(epoch from (e.\"stoppedAt\" - e.\"startedAt\"))::numeric, 2)::text, '-'), coalesce(e.\"retryOf\"::text, '-'), coalesce(e.\"deletedAt\"::text, '-') from execution_entity e where e.id = $EX and e.\"workflowId\" = '$WF'" | sed 's/^/   /'
echo "versión del flujo con la que corrió: $(nq "select coalesce(left((d.\"workflowData\"::jsonb ->> 'versionId'), 8), '-') || ' · nombre: ' || coalesce(d.\"workflowData\"::jsonb ->> 'name', '-') from execution_data d where d.\"executionId\" = $EX") · huella md5 de los datos: $(nq "select md5(d.data) from execution_data d where d.\"executionId\" = $EX")"
echo "recorrido (orden | desde el inicio | duración | estado | nodo | elementos por salida | campos de la lista cerrada):"
nq "select data from execution_data where \"executionId\" = $EX" | docker exec -i n8n-n8n-1 node -e "$LEE" 2>&1 | sed 's/^/   /'
