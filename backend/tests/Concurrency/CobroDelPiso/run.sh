#!/usr/bin/env bash
# Carreras reales del cobro del piso contra PostgreSQL (ver README.md).
#
# Uso: run.sh <escenario>|all
#      (los escenarios son los ficheros de escenarios/: cobro_doble_del_mes,
#       mixto_misma_clave, mixto_claves_distintas, clave_en_otro_acuerdo,
#       fallo_a_mitad, cierre_concurrente)
#
# Variables:
#   RACE_APP   backend a probar (por defecto, el de este árbol). Para demostrar el
#              fallo en una versión anterior, apúntalo a una copia de esa versión
#              con su vendor CLONADO (cp -cR, no un enlace) y, si quiere, un .env
#              con solo APP_KEY (sin secretos).
#   RACE_DB    base PG desechable; debe empezar por ultron_studio_ o subs_bea_
#              (por defecto ultron_studio_cobro_piso_race)
#   RACE_RUNS  corridas por escenario (por defecto 1; el README pide 4)
#   PG_PORT    puerto del PostgreSQL local (por defecto 55432)
#
# Cada corrida hace migrate:fresh en RACE_DB. Código de salida: 0 todo bien,
# 1 alguna violación, 2 algún escenario no se pudo preparar, 3 alguna carrera
# sin solapamiento (y ninguna violación).
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
APP="${RACE_APP:-$(cd "$HERE/../../.." && pwd)}"
DB="${RACE_DB:-ultron_studio_cobro_piso_race}"
RUNS="${RACE_RUNS:-1}"
PHP="${PHP:-php}"
case "$DB" in ultron_studio_*|subs_bea_*) ;; *) echo "base no permitida: $DB" >&2; exit 2;; esac

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="${PG_PORT:-55432}" DB_DATABASE="$DB" DB_USERNAME=ironbody DB_PASSWORD= DB_URL=
export APP_ENV=testing CACHE_STORE=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array SESSION_DRIVER=array
export FACTUS_ENABLED=false LOG_CHANNEL=single
# Como en producción: un fallo no se pinta con su traza (el arnés comprueba que
# ninguna respuesta lleve SQL).
export APP_DEBUG=false
# Sin .env no hay APP_KEY: una efímera para esta ejecución, la MISMA para el
# setup y para cada proceso de la carrera. Nunca se copia un .env real.
if [ -z "${APP_KEY:-}" ] && [ ! -f "$APP/.env" ]; then
  APP_KEY="base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));')"
  export APP_KEY
fi
# macOS: libpq con GSSAPI falla en procesos hijos; no hace falta para una base local.
export PGGSSENCMODE=disable

ESCENARIOS=()
for f in "$HERE"/escenarios/*.json; do ESCENARIOS+=("$(basename "$f" .json)"); done

correr() {
  local sc="$1" run="$2" out
  out="$(mktemp -d)/escenario.json"
  (cd "$APP" && "$PHP" artisan migrate:fresh --force >/dev/null 2>&1) || { echo "migrate:fresh falló"; return 2; }
  "$PHP" "$HERE/setup.php" "$APP" "$sc" "$out" >/dev/null || return 2
  RACE_RUN="$run" "$PHP" "$HERE/race.php" "$APP" "$out" "$DB"
}

objetivo="${1:-}"
if [ "$objetivo" = all ]; then
  pedidos=("${ESCENARIOS[@]}")
elif [ -n "$objetivo" ] && [ -f "$HERE/escenarios/$objetivo.json" ]; then
  pedidos=("$objetivo")
else
  echo "uso: run.sh <escenario>|all — escenarios: ${ESCENARIOS[*]}" >&2
  exit 2
fi

# Antes de cualquier migrate:fresh: la app apunta a esta base desechable (no a
# una configuración cacheada) y carga App\ desde su propio árbol. Se exige la
# marca «ok», no solo el código: un arranque fallido de Laravel sale con 0.
guardia="$("$PHP" "$HERE/guardia.php" "$APP" "$DB")" && [[ "$guardia" == "ok "* ]] || { echo "guardia: no se toca la base" >&2; exit 2; }
echo "guardia: $guardia"

violacion=0 preparacion=0 sin_solape=0
resumen=()
for sc in "${pedidos[@]}"; do
  for run in $(seq 1 "$RUNS"); do
    echo "── $sc · corrida $run/$RUNS ──"
    correr "$sc" "$run"
    rc=$?
    resumen+=("$sc#$run=$rc")
    case $rc in 0) ;; 1) violacion=1 ;; 3) sin_solape=1 ;; *) preparacion=1 ;; esac
  done
done

echo "── resumen: ${resumen[*]}"
if [ $violacion -eq 1 ]; then exit 1; fi
if [ $preparacion -eq 1 ]; then exit 2; fi
if [ $sin_solape -eq 1 ]; then exit 3; fi
exit 0
