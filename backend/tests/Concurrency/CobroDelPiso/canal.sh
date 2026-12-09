#!/usr/bin/env bash
# Canal de dinero en tiempo real (SSE) con el cobro del piso, de punta a punta
# (T4 del plan; ver README.md, «Canal de dinero en tiempo real»).
#
# Levanta `php artisan serve` sobre una copia AISLADA del backend, contra una
# base PG desechable, y hace de dos pestañas con dos `curl -N` al canal:
#   1. quien solo tiene commissions.view + commissions.charge abre el canal
#      (200), y también quien solo tiene commissions.view (P3);
#   2. sin commissions.view ni los otros 5 permisos del canal → 403, con un vale
#      válido (el vale lo consigue cualquier sesión);
#   3. cobro mixto (201 con abono `mixed` y 2 partes) → las dos pestañas
#      reciben `event: earnings` con la misma firma, en pocos ticks;
#   4. réplica con la misma clave (200, idempotent_replay, el mismo cobro) →
#      ningún evento nuevo en 3 ticks enteros;
#   5. reconexión → ningún evento en 3 ticks, y la firma actual del servidor es
#      la del último evento. El canal NO envía su línea base (la toma en
#      silencio al conectar), así que se lee aparte con `canal.php firma`.
#
# El reloj son los ticks del canal: cada tick acaba en «: ping» (cada 2 s), así
# que contar pings es contar ticks. Compatible con el bash 3.2 de macOS.
#
# Uso: canal.sh
# Variables:
#   CANAL_APP    copia AISLADA del backend con su vendor/ CLONADO (obligatoria;
#                nunca el árbol de trabajo: artisan serve escribe ahí sus logs)
#   CANAL_DB     base PG desechable ultron_studio_* o subs_bea_*
#                (por defecto subs_bea_canal_comisiones)
#   CANAL_PORT   puerto de artisan serve (por defecto 8792)
#   CANAL_VISOR  ver_cobrar (por defecto) | super: quién escucha en 3–5.
#                «super» solo sirve para probar ESTE script contra una versión
#                sin P3, donde ver_cobrar recibe 403 en el paso 1.
#   PG_PORT      puerto del PostgreSQL local (por defecto 55432)
#
# Cada ejecución hace migrate:fresh en CANAL_DB. Sale con 0 si todo se cumple,
# 1 si algo no, 2 si no se pudo preparar.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ARBOL="$(cd "$HERE/../../.." && pwd -P)"
: "${CANAL_APP:?CANAL_APP = copia aislada del backend (ver README.md)}"
APP="$(cd "$CANAL_APP" 2>/dev/null && pwd -P)" || { echo "no existe CANAL_APP: $CANAL_APP" >&2; exit 2; }
DB="${CANAL_DB:-subs_bea_canal_comisiones}"
PORT="${CANAL_PORT:-8792}"
VISOR="${CANAL_VISOR:-ver_cobrar}"
PHP="${PHP:-php}"
URL="http://127.0.0.1:${PORT}"
case "$DB" in ultron_studio_*|subs_bea_*) ;; *) echo "base no permitida: $DB" >&2; exit 2;; esac
case "$VISOR" in ver_cobrar|super) ;; *) echo "CANAL_VISOR es ver_cobrar o super" >&2; exit 2;; esac
[ "$APP" != "$ARBOL" ] || { echo "CANAL_APP es el árbol de trabajo: usa una copia aislada" >&2; exit 2; }
if lsof -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then echo "el puerto $PORT ya está ocupado" >&2; exit 2; fi

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="${PG_PORT:-55432}" DB_DATABASE="$DB" DB_USERNAME=ironbody DB_PASSWORD= DB_URL=
# El vale se emite en una petición y se canjea en otra, quizá en otro worker: la
# caché tiene que ser compartida, y la base desechable ya tiene su tabla.
export APP_ENV=testing CACHE_STORE=database QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array SESSION_DRIVER=array
export FACTUS_ENABLED=false LOG_CHANNEL=single APP_DEBUG=false
# Sin .env no hay APP_KEY: una efímera, la misma para el servidor y la CLI.
if [ -z "${APP_KEY:-}" ] && [ ! -f "$APP/.env" ]; then
  APP_KEY="base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));')"
  export APP_KEY
fi
# macOS: sin esto los workers de php -S mueren en GSSAPI tras el fork.
export PGGSSENCMODE=disable

TRABAJO="$(mktemp -d)"
NFALLOS=0
FALLOS=""
CURLS=""
fallo() { NFALLOS=$((NFALLOS + 1)); FALLOS="${FALLOS}  - $1"$'\n'; echo "  ✗ $1"; }
bien() { echo "  ✓ $1"; }
nota() { echo "  · $1"; }

serve_pids() { pgrep -f "artisan serve --no-reload --host=127.0.0.1 --port=${PORT}"; }
parar() {
  for p in $CURLS; do kill "$p" 2>/dev/null; done
  # Matar solo al padre deja huérfanos escuchando: nietos, hijo y padre por PID.
  for p in $(serve_pids); do
    for c in $(pgrep -P "$p"); do kill $(pgrep -P "$c") 2>/dev/null; kill "$c" 2>/dev/null; done
    kill "$p" 2>/dev/null
  done
  sleep 1
  # El puerto estaba libre al empezar: lo que escuche ahora es de este script.
  for w in $(lsof -tiTCP:"$PORT" -sTCP:LISTEN 2>/dev/null); do kill "$w" 2>/dev/null; done
  # Las sesiones son de una base desechable, pero no se dejan en disco.
  rm -f "$TRABAJO/preparado.json"
}
# Los avisos «Terminated» de los procesos parados no aportan nada.
trap 'parar 2>/dev/null' EXIT

resultado() {
  echo "── resultado (escucha: $VISOR · capturas y log del servidor en $TRABAJO)"
  if [ "$NFALLOS" -eq 0 ]; then echo "  todo se cumple"; exit 0; fi
  printf '%s' "$FALLOS"
  exit 1
}

# dato <fichero.json> <a.b.c>: el valor en esa ruta (true/false, escalar o JSON); vacío si no está.
dato() {
  "$PHP" -r '$d = json_decode((string) @file_get_contents($argv[1]), true);
    foreach (explode(".", $argv[2]) as $k) { $d = is_array($d) ? ($d[$k] ?? null) : null; }
    echo is_bool($d) ? ($d ? "true" : "false") : (is_scalar($d) ? $d : ($d === null ? "" : json_encode($d)));' "$1" "$2"
}

# vale <token>: deja el vale en VALE y el código de la petición en VALE_HTTP.
vale() {
  VALE_HTTP="$(curl -sS -o "$TRABAJO/vale.json" -w '%{http_code}' -H "Authorization: Bearer $1" -H 'Accept: application/json' "$URL/api/admin/stream-ticket?scope=stream")"
  VALE="$(dato "$TRABAJO/vale.json" data.ticket)"
}

# sondear <vale>: el código con el que responde el canal (corta a los 3 s).
sondear() { curl -sS -o /dev/null -w '%{http_code}' --max-time 3 --get --data-urlencode "ticket=$1" "$URL/api/admin/earnings/stream" 2>/dev/null; }

# abrir <n> <vale>: la pestaña n. Con -i las cabeceras van al mismo fichero que
# el flujo, que -N escribe según llega.
abrir() {
  : > "$TRABAJO/c$1.txt"
  curl -sS -N -i --get --data-urlencode "ticket=$2" -o "$TRABAJO/c$1.txt" --max-time 60 "$URL/api/admin/earnings/stream" 2>/dev/null &
  eval "PID_$1=$!"
  CURLS="$CURLS $!"
}
cerrar() { local v="PID_$1"; kill "${!v}" 2>/dev/null; wait "${!v}" 2>/dev/null; }

estado() { awk 'NR == 1 { print $2; exit }' "$TRABAJO/c$1.txt" 2>/dev/null; }
es_sse() { grep -qi '^content-type: text/event-stream' "$TRABAJO/c$1.txt" 2>/dev/null; }
pings() { local n; n="$(grep -c '^: ping' "$TRABAJO/c$1.txt" 2>/dev/null)"; echo "${n:-0}"; }
eventos() { local n; n="$(grep -c '^event: earnings' "$TRABAJO/c$1.txt" 2>/dev/null)"; echo "${n:-0}"; }
firma() {
  grep -A1 '^event: earnings' "$TRABAJO/c$1.txt" 2>/dev/null | grep '^data: ' | tail -1 | cut -c7- \
    | "$PHP" -r 'echo json_decode(stream_get_contents(STDIN), true)["sig"] ?? "";'
}
con_pings() { [ "$(pings "$1")" -ge "$2" ]; }
con_eventos() { [ "$(eventos "$1")" -ge "$2" ]; }
# hasta <segundos> <condición…>: sondea la condición cada 0,1 s hasta el tope.
hasta() { local fin=$((SECONDS + $1)); shift; until "$@"; do [ "$SECONDS" -ge "$fin" ] && return 1; sleep 0.1; done; }

# ── Preparar ────────────────────────────────────────────────────────────────

echo "── preparar: $DB con $APP"
# Antes del migrate:fresh: la app apunta a esta base desechable y carga App\ de
# su propio árbol. Se exige la marca «ok»: un arranque fallido sale con 0.
guardia="$("$PHP" "$HERE/guardia.php" "$APP" "$DB")" && [[ "$guardia" == "ok "* ]] || { echo "guardia: no se toca la base" >&2; exit 2; }
(cd "$APP" && "$PHP" artisan migrate:fresh --force >/dev/null 2>&1) || { echo "migrate:fresh falló" >&2; exit 2; }
"$PHP" "$HERE/canal.php" preparar "$APP" "$TRABAJO/preparado.json" >/dev/null || exit 2
P="$TRABAJO/preparado.json"
ACUERDO="$(dato "$P" agreement_id)"
PERIODO="$(dato "$P" period)"
T_VISOR="$(dato "$P" "tokens.$VISOR")"
T_VER_COBRAR="$(dato "$P" tokens.ver_cobrar)"
T_SOLO_VER="$(dato "$P" tokens.solo_ver)"
T_SIN_DINERO="$(dato "$P" tokens.sin_dinero)"
CLAVE="$("$PHP" -r '$b = random_bytes(16); $b[6] = chr(ord($b[6]) & 0x0F | 0x40); $b[8] = chr(ord($b[8]) & 0x3F | 0x80); echo vsprintf("%s%s-%s-%s-%s-%s%s%s", str_split(bin2hex($b), 4));')"
CUERPO="{\"period\":\"$PERIODO\",\"method\":\"mixed\",\"splits\":[{\"method\":\"cash\",\"amount\":30000},{\"method\":\"nequi\",\"amount\":20000,\"reference\":\"NQ-4471\"}],\"client_request_id\":\"$CLAVE\"}"
# cobrar <fichero_respuesta>: el cobro mixto, SIEMPRE con la sesión de ver_cobrar; imprime el código.
cobrar() {
  curl -sS -o "$1" -w '%{http_code}' -X POST -H "Authorization: Bearer $T_VER_COBRAR" -H 'Content-Type: application/json' \
    -H 'Accept: application/json' --data "$CUERPO" "$URL/api/admin/commissions/agreements/$ACUERDO/charge"
}

# El 2>/dev/null de fuera solo calla el «Terminated» del subshell al pararlo;
# lo que diga el servidor va a serve.log.
(cd "$APP" && PHP_CLI_SERVER_WORKERS=8 nohup "$PHP" artisan serve --no-reload --host=127.0.0.1 --port="$PORT" > "$TRABAJO/serve.log" 2>&1 &) 2>/dev/null
arriba=""
for _ in $(seq 1 80); do
  if [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/up")" = 200 ]; then arriba=1; break; fi
  sleep 0.25
done
[ -n "$arriba" ] || { echo "artisan serve no responde en $URL (ver $TRABAJO/serve.log)" >&2; exit 2; }
if grep -qi "unable to respect" "$TRABAJO/serve.log"; then echo "artisan serve atiende en serie (falta --no-reload)" >&2; exit 2; fi
echo "  servidor en $URL, acuerdo #$ACUERDO, periodo $PERIODO"

# ── 1. Quién abre el canal ──────────────────────────────────────────────────

echo "── 1. abrir el canal con los permisos de Comisiones"
for quien in ver_cobrar solo_ver; do
  if [ "$quien" = ver_cobrar ]; then vale "$T_VER_COBRAR"; else vale "$T_SOLO_VER"; fi
  if [ "$VALE_HTTP" != 200 ] || [ -z "$VALE" ]; then fallo "$quien no obtiene vale ($VALE_HTTP)"; continue; fi
  codigo="$(sondear "$VALE")"
  if [ "$codigo" = 200 ]; then bien "$quien abre el canal: 200"; else fallo "$quien recibe $codigo en el canal (P3: commissions.view tiene que bastar)"; fi
done

# ── 2. Sin ningún permiso del canal ─────────────────────────────────────────

echo "── 2. sin commissions.view ni los otros 5 permisos del canal"
vale "$T_SIN_DINERO"
if [ "$VALE_HTTP" != 200 ] || [ -z "$VALE" ]; then
  fallo "sin_dinero no obtiene vale ($VALE_HTTP): el 403 del canal no se puede distinguir"
else
  codigo="$(sondear "$VALE")"
  if [ "$codigo" = 403 ]; then bien "sin_dinero recibe 403 en el canal"; else fallo "sin_dinero recibe $codigo en el canal (esperado 403)"; fi
fi

# ── 3. Dos pestañas y el cobro mixto ────────────────────────────────────────

echo "── 3. dos pestañas ($VISOR) y el cobro mixto"
vale "$T_VISOR"; V1="$VALE"
vale "$T_VISOR"; V2="$VALE"
if [ -z "$V1" ] || [ -z "$V2" ]; then fallo "$VISOR no obtiene vales ($VALE_HTTP)"; resultado; fi
abrir 1 "$V1"
abrir 2 "$V2"
# La línea base se toma en el primer tick: hasta su ping no se cobra.
if ! hasta 10 con_pings 1 1 || ! hasta 10 con_pings 2 1; then
  fallo "las pestañas no abren el canal: $(estado 1) / $(estado 2)"
  resultado
fi
if [ "$(estado 1)" = 200 ] && [ "$(estado 2)" = 200 ] && es_sse 1 && es_sse 2; then
  bien "dos pestañas abiertas: 200, text/event-stream"
else
  fallo "pestañas: $(estado 1) / $(estado 2) sin text/event-stream"
fi

c1=$(pings 1); c2=$(pings 2)
codigo="$(cobrar "$TRABAJO/cobro.json")"
COBRO="$(dato "$TRABAJO/cobro.json" charge.id)"
MEDIO="$(dato "$TRABAJO/cobro.json" charge.payments.0.method)"
PARTES="$(dato "$TRABAJO/cobro.json" charge.payments.0.splits | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN), true) ?: []);')"
# Un 201 no basta: el backend sin pago mixto también responde 201, pero guarda
# el abono como «other» sin partes (el riesgo de despliegue del plan).
if [ "$codigo" = 201 ] && [ -n "$COBRO" ] && [ "$MEDIO" = mixed ] && [ "$PARTES" = 2 ]; then
  bien "cobro mixto: 201, cobro #$COBRO, abono «mixed» con 2 partes"
else
  fallo "cobro mixto: $codigo $(dato "$TRABAJO/cobro.json" message) — abono «${MEDIO}» con ${PARTES} partes (esperado 201 «mixed» con 2)"
fi
if hasta 12 con_eventos 1 1 && hasta 12 con_eventos 2 1; then
  bien "las dos pestañas reciben earnings (en $(( $(pings 1) - c1 )) y $(( $(pings 2) - c2 )) ticks)"
else
  fallo "tras el cobro: $(eventos 1) y $(eventos 2) eventos en $(( $(pings 1) - c1 )) ticks"
fi
# Dos ticks más para asentar, por si el cobro moviera la firma en dos tiempos.
hasta 8 con_pings 1 $(( $(pings 1) + 2 ))
hasta 8 con_pings 2 $(( $(pings 2) + 2 ))
E1=$(eventos 1); E2=$(eventos 2)
F1="$(firma 1)"; F2="$(firma 2)"
if [ -n "$F1" ] && [ "$F1" = "$F2" ]; then bien "las dos pestañas tienen la misma firma"; else fallo "firmas vacías o distintas: «${F1}» / «${F2}»"; fi
if [ "$E1" != 1 ] || [ "$E2" != 1 ]; then nota "el cobro produjo $E1 y $E2 eventos (con un único commit se espera uno por pestaña)"; fi

# ── 4. Réplica con la misma clave ───────────────────────────────────────────

echo "── 4. réplica con la misma clave"
codigo="$(cobrar "$TRABAJO/replica.json")"
if [ "$codigo" = 200 ] && [ "$(dato "$TRABAJO/replica.json" idempotent_replay)" = true ] && [ "$(dato "$TRABAJO/replica.json" charge.id)" = "$COBRO" ]; then
  bien "réplica: 200 idempotent_replay con el cobro #$COBRO"
else
  fallo "réplica: $codigo $(dato "$TRABAJO/replica.json" message) (esperado 200 idempotent_replay con el cobro #$COBRO)"
fi
# Tres pings DESPUÉS de la respuesta: el primero pudo calcularse antes del commit.
p1=$(pings 1); p2=$(pings 2)
if hasta 12 con_pings 1 $((p1 + 3)) && hasta 12 con_pings 2 $((p2 + 3)); then
  if [ "$(eventos 1)" = "$E1" ] && [ "$(eventos 2)" = "$E2" ]; then
    bien "ningún evento nuevo en 3 ticks"
  else
    fallo "la réplica movió la firma: $(( $(eventos 1) - E1 )) y $(( $(eventos 2) - E2 )) eventos nuevos"
  fi
else
  fallo "las pestañas dejaron de latir tras la réplica ($(pings 1)/$(pings 2) pings)"
fi
ULTIMA="$(firma 1)"

# ── 5. Reconexión ───────────────────────────────────────────────────────────

echo "── 5. reconexión"
cerrar 1
cerrar 2
vale "$T_VISOR"
abrir 3 "$VALE"
if hasta 15 con_pings 3 4; then
  if [ "$(eventos 3)" = 0 ]; then bien "reconectada: ningún evento en 3 ticks (línea base estable)"; else fallo "reconectada, la firma se movió sin cambios: $(eventos 3) eventos"; fi
else
  fallo "la pestaña reconectada no late: $(estado 3), $(pings 3) pings"
fi
ACTUAL="$("$PHP" "$HERE/canal.php" firma "$APP")"
if [ -n "$ACTUAL" ] && [ "$ACTUAL" = "$ULTIMA" ]; then
  bien "la firma actual del servidor es la del último evento"
else
  fallo "la firma actual («${ACTUAL}») no es la del último evento («${ULTIMA}»)"
fi
cerrar 3

resultado
