# Carreras del cobro del piso — PostgreSQL real

Lo que PHPUnit con `RefreshDatabase` no puede ver (una sola conexión, una
transacción, SQLite compila `lockForUpdate()` a nada): peticiones al cobro del
piso en **procesos separados** contra PostgreSQL 14, cada una por el kernel HTTP
real de Laravel (`worker.php`, el mismo de `CorreccionesAdministrativas`). No es
parte de la suite de PHPUnit. Contrato: `docs/ops/VENCIMIENTOS-PERSONALIZADOS.md`
§5 y, para el pago mixto, el plan de `comisiones-mixto-20261209`.

## El fallo que cierra `cobro_doble_del_mes`

La migración `2026_10_09_000005` quitó el índice único `(agreement_id, period)`
para poder volver a cobrar un mes anulado, y la invariante «un cobro vigente por
acuerdo y mes» quedó solo en `TrainerCommissions::charge()`, que miraba el mes
**sin cerrojo**. Dos peticiones a la vez pasaban las dos la comprobación y
dejaban dos cobros vigentes del mismo mes y, con medio de pago, **dos abonos**:
el mismo mes cobrado dos veces.

Ahora `charge()` bloquea la fila del acuerdo (`FOR UPDATE`) dentro de la
transacción y vuelve a mirar el mes ya bloqueado: la segunda petición espera,
lo ve cobrado y responde 422.

## El pago mixto (12-2026)

El cobro del piso acepta `method: "mixed"` con `splits` y una `client_request_id`
cuya huella es acuerdo + mes + importe. Deuda, cobro, abono y partes se escriben
en una sola transacción, bajo el cerrojo compartido del turno del gimnasio
(`lockOpen`) y el del acuerdo. Los escenarios nuevos fijan lo que solo se ve con
procesos de verdad:

- la misma clave dos veces a la vez → un cobro y su réplica, nunca dos;
- claves distintas → sigue mandando «un cobro por mes», sin deudas huérfanas;
- la misma clave en dos acuerdos a la vez → el tercer momento de la clave (el
  choque en el índice único del abono) acaba en conflicto, no en un 500 ni en una
  deuda a medias;
- un fallo de la base a mitad del abono → nada escrito, sin SQL en la respuesta,
  y el reintento con la misma clave cobra una vez;
- el cobro contra el cierre de caja → sin interbloqueo: o el cierre congela el
  cobro entero, o el cobro no escribe nada.

## Cómo garantiza el solapamiento

En una carrera, `race.php` retiene `FOR UPDATE` sobre las filas que diga el
escenario (la del acuerdo, las de dos acuerdos, o la del turno) y solo las suelta
cuando `pg_blocking_pids` ve bloqueadas TODAS las peticiones (o vence
`RACE_DEADLINE`, 8 s por defecto). Las peticiones salen escalonadas 40 ms.

- Con la corrección se bloquean en el `SELECT … FOR UPDATE` del acuerdo (o en el
  `FOR SHARE` del turno), antes de mirar el mes.
- Sin ella, ya habiendo visto el mes libre: en el `INSERT` del cobro, cuya llave
  foránea pide `FOR KEY SHARE` sobre la misma fila.

`fallo_a_mitad` no es una carrera: es secuencial (`"mode": "sequential"`).

Reglas de todos los escenarios: ningún proceso muere y ninguna respuesta lleva
SQL (`SQLSTATE`, `insert into`…; `run.sh` corre con `APP_DEBUG=false`). En una
carrera, además, ninguna responde 5xx.

Código de salida de cada corrida: 0 invariantes cumplidas, 1 violación, 2
escenario mal escrito o base no desechable, 3 sin solapamiento y sin violación
(la carrera no cuenta).

| Escenario | Qué compite | Barrera | Invariante |
|---|---|---|---|
| `cobro_doble_del_mes` | dos `POST …/agreements/{id}/charge` del mismo mes con `method=cash` | el acuerdo | un 201 y un 422; UN cobro vigente del mes, UN abono aplicado por el importe del mes |
| `mixto_misma_clave` | dos cobros mixtos (efectivo 30.000 + Nequi 20.000) con la MISMA clave | el acuerdo | 201 y 200 `idempotent_replay` con el MISMO cobro; 1 cobro, 1 deuda, 1 abono `mixed`, 2 partes (cash, nequi) |
| `mixto_claves_distintas` | dos cobros mixtos del mismo mes con claves distintas | el acuerdo | 201 y 422 «ya está cobrado»; 1 cobro, 1 deuda, 1 abono, 2 partes; ninguna deuda sin cobro |
| `clave_en_otro_acuerdo` | la misma clave en dos acuerdos distintos | los dos acuerdos | 201 y 422 `client_request_id_conflict` con solo `{code, message, ok}`; el acuerdo perdedor sin cobros; 1 deuda en toda la base |
| `fallo_a_mitad` | secuencial: un disparador de la base desechable rompe la 2.ª parte; luego se borra y se reintenta con la misma clave | — | 1.º 5xx sin SQL y 0 filas; 2.º 201 con 1/1/1/2 filas |
| `cierre_concurrente` | un cobro mixto contra `POST /api/admin/caja/shift/close` `{"type":"gym"}`; en las corridas pares sale antes el cierre | el turno | el cierre 200 y el turno cerrado; o el cobro 201 y el cierre congela efectivo 30.000 + transferencia 20.000 en 1 operación, o el cobro 422 «caja» sin filas ni dinero congelado |

## Los escenarios

Cada uno es un fichero `escenarios/<nombre>.json`; `run.sh` los descubre solos.
`setup.php` prepara lo que pide (`agreements`: cuántos acuerdos de 50.000
pagados por el entrenador; la caja del gimnasio siempre abierta) y copia la
definición en el fichero preparado. `race.php` es solo el motor:

- **Marcadores** en URIs, cuerpos e invariantes: `{period}`, `{amount}`,
  `{shift}`, `{agreement:N}` (el N-ésimo acuerdo, desde 0) y `{uuid:X}` (una
  clave nueva por corrida; el mismo `X` es la misma clave).
- **Carrera**: `barrier` (`table`: `trainer_commission_agreements` o
  `cash_shifts`; `ids`), `watch` (patrones `ILIKE` de las sentencias que cuentan
  como bloqueadas), `requests` (`label`, `agreement`, `method`, `uri`, `body`),
  `expected_statuses` (las listas ordenadas de códigos admitidas) y, opcional,
  `expected_blocked` y `alternate_order`.
- **Secuencial**: `steps`, cada uno `sql` (solo en la base desechable) o
  `request` con `expect_status` (`min`/`max`) y `expect_totals`.
- **Invariantes** (`checks`), lista cerrada: `agreement_rows` (por `agreement`
  o por la petición que respondió `of_status`), `totals`, `no_orphan_receivables`,
  `response` (`json`, `message_contains`, `only_keys`, `same_charge_as_status`)
  y `close_vs_charge`. Una comprobación desconocida sale con 2.

## Uso

```bash
createdb -h 127.0.0.1 -p 55432 -U ironbody subs_bea_race   # o ultron_studio_*
RACE_DB=subs_bea_race RACE_RUNS=4 tests/Concurrency/CobroDelPiso/run.sh cobro_doble_del_mes
RACE_DB=subs_bea_race RACE_RUNS=4 tests/Concurrency/CobroDelPiso/run.sh all
```

`run.sh` hace `migrate:fresh` en `RACE_DB` (debe empezar por `ultron_studio_` o
`subs_bea_`) antes de CADA corrida, y prepara el escenario con los endpoints
reales (`setup.php`). Antes de tocar la base pasa `guardia.php`: la app tiene que
apuntar de verdad a esa base en 127.0.0.1 (con `bootstrap/cache/config.php`
Laravel ignoraría `DB_DATABASE`) y cargar `App\` de su propio árbol (un `vendor/`
enlazado carga el de otra copia).

Variables: `RACE_APP` (backend a probar; por defecto este árbol), `RACE_DB`,
`RACE_RUNS` (corridas por escenario, 1 por defecto; pide 4), `RACE_DEADLINE`,
`PG_PORT` (55432). Si la copia no tiene `.env`, `run.sh` usa una `APP_KEY`
efímera.

## Demostrar el fallo en una versión anterior

```bash
mkdir -p /ruta/base && git -C <worktree> archive <commit> backend | tar -x -C /ruta/base
cp -cR backend/vendor /ruta/base/backend/vendor      # clonado, nunca enlazado
RACE_APP=/ruta/base/backend RACE_DB=subs_bea_race RACE_RUNS=4 tests/Concurrency/CobroDelPiso/run.sh cobro_doble_del_mes
```

Resultado medido el 2026-11-17:

- base `7f9219d5`: `max_blocked_seen = 2`, las dos peticiones 201, 2 cobros
  vigentes del mes, 2 abonos aplicados, 100.000 cobrados por un mes de 50.000
  (salida 1);
- con la corrección: `max_blocked_seen = 2`, un 201 y un 422 «Ese mes ya está
  cobrado…», 1 cobro, 1 abono, 50.000 (salida 0, cuatro de cuatro corridas).

Resultado medido el 2026-12-09, con el arnés ya movido a `escenarios/` y contra
una copia aislada de `04e4cdbf` (sin pago mixto): `cobro_doble_del_mes` cuatro de
cuatro corridas con salida 0, `max_blocked_seen = 2`, un 201 y un 422 en los dos
órdenes, 1 cobro, 1 deuda, 1 abono, 50.000.

Los escenarios del pago mixto no se han corrido todavía contra el backend nuevo.

## Canal de dinero en tiempo real (`canal.sh`)

De punta a punta con el canal SSE (`GET /api/admin/earnings/stream`): levanta
`php artisan serve --no-reload` con `PHP_CLI_SERVER_WORKERS=8` sobre una copia
AISLADA contra una base desechable, y hace de dos pestañas con dos `curl -N`.
Comprueba:

1. que un admin con SOLO `commissions.view` + `commissions.charge` abre el
   canal, y uno con solo `commissions.view` también (P3);
2. que un admin sin `commissions.view` ni los otros 5 permisos del canal recibe
   403, con un vale válido (el vale lo consigue cualquier sesión);
3. que el cobro mixto responde 201 con un abono `mixed` de 2 partes (el backend
   viejo también da 201, pero guarda `other` sin partes) y que tras él las dos
   pestañas reciben `event: earnings` con la misma firma;
4. que la réplica con la misma clave (200 `idempotent_replay`, el mismo cobro) no
   produce ningún evento en 3 ticks enteros;
5. que al reconectar no llega ningún evento en 3 ticks y que la firma actual del
   servidor es la del último evento.

El canal no envía su línea base: la toma en silencio en el primer tick y solo
emite cuando cambia. Por eso «la firma inicial coincide con la actual» se
comprueba así: ningún evento tras reconectar, y `canal.php firma` (la misma
`EarningsController::financialSignature()`) igual a la del último evento. El
reloj son los ticks del canal: cada uno acaba en `: ping` (2 s).

```bash
SRC=<worktree>/backend; DEST=/ruta/canal/backend
mkdir -p "$DEST"
rsync -a --exclude .env --exclude '.env.*' --exclude vendor/ --exclude node_modules/ \
  --exclude 'storage/logs/*' --exclude 'storage/framework/*/*' --exclude 'bootstrap/cache/*.php' "$SRC/" "$DEST/"
cp -cR "$SRC/vendor" "$DEST/vendor"
createdb -h 127.0.0.1 -p 55432 -U ironbody subs_bea_canal
CANAL_APP="$DEST" CANAL_DB=subs_bea_canal tests/Concurrency/CobroDelPiso/canal.sh
```

Variables: `CANAL_APP` (obligatoria; no admite el árbol de trabajo), `CANAL_DB`,
`CANAL_PORT` (8792), `CANAL_VISOR` (`ver_cobrar` por defecto; `super` solo para
probar el propio script contra una versión sin P3), `PG_PORT`. Sale con 0 si todo
se cumple, 1 si algo no, 2 si no se pudo preparar. Al salir para el servidor y
borra las sesiones del fichero preparado.
