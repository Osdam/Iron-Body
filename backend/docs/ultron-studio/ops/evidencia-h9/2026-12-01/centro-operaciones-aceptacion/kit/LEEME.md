# Centro de Operaciones de ULTRON STUDIO · kit de despliegue

**Fecha:** 01-12-2026. **Autor:** `devops`. **Estado:** PREPARADO y SIN EJECUTAR; ajustado tras la revisión independiente (01-12, ≈16:40 UTC). Ni en la preparación ni en el ajuste se usó `ssh`, hubo push, commits ni despliegue.
**Marcas:** **[C]** comprobado en local (abajo, §8) · **[L]** leído (documento, memoria o la lectura de producción del lead) · **[S]** supuesto.

**Commits oficiales** (rama `integracion/centro-operaciones` del clon `_worktrees/ultron-ops-main`; el kit va fijado a ellos):

| Commit | Qué es | Estado |
|---|---|---|
| `P` = `eafe5ab1` | Lo que sirve producción | — |
| `b5d6e771` | Fusión de `feat/ultron-operaciones` (`ed3d0fc2`) sobre `0e197c1f` | En `main` |
| `7ffbca47` | Enmienda A4-20 y fila L9-136 (solo `backend/docs`) | En `main` |
| `N1` = `9b011038` | PASO 1 | **Subido: es `origin/main` desde el 01-12, ≈16:12 UTC** [L] lead |
| `N2` = `290d5007` | PASO 2 | Preparado, **sin subir**: se sube justo antes de AU-4 |

Los candidatos anteriores (`d0f1a12f`/`52b314b2`, con la fusión `784bd638`) quedan descartados. Su código fuera de `docs/` es idéntico al de los oficiales; solo cambian los dos contratos de `backend/docs` (H5 y H9) [C]. Si hubiera que rehacerlos: `OC_N1`/`OC_N2` y `oc-declaraciones.sh generar` sobre una carpeta nueva.

## 0. En seis líneas

1. **PASO 1**: `P` = `eafe5ab1` → `N1` = `9b011038` (ya en `origin/main`). Lleva todo menos A.2. Va por `deploy-cierre-lote.sh` `7a2fc9e3…` con:
   - 5 migraciones (rol dueño, `--orden=migracion-primero`);
   - 20 rutas (`--rutas`) y 2 tareas (`--programador`);
   - `--sin-filas` de voz y `--llamadas=abiertas`.
2. **PASO 2**: `N1` → `N2` = `290d5007`. Lleva A.2: `WhatsappOutboxService` y `MarketingMessageDispatcher`, con sus pruebas. Va por E.1 (`hotfix-backend.sh` `cc00d2df…`), **en su propia ventana y con el PASO 1 ya aceptado**.
3. **PASO 3**: el CRM `feat/ultron-operaciones`, por `deploy-crm.sh` (build sellado, `rsync` sin `--delete`). Es independiente.
4. **Vuelta atrás**:
   - **siempre el paso 2 antes que el 1** (el guion se niega solo si producción está en `N2`);
   - el CRM vuelve por su cuenta;
   - las migraciones **solo añaden y se conservan**.
5. **`MARKETING_ULTRON_CANARY_CONVERSATION_ID=991` se queda en el fichero de entorno hasta aceptar todo.** Tiene dos funciones:
   - la migración 5 lo lee para crear la plaza 1;
   - el código de `eafe5ab1`, si se vuelve atrás, sigue atendiendo a la #991 por esa variable.
6. **El guion no tiene tipo para una migración de datos (la 5).** Tampoco comprueba entera una migración con columnas con defecto, llaves y CHECK (la 1). Las dos se declaran con lo que el guion admite, y la parte que el guion no ve la comprueba `oc-posterior.php`, que es **obligatorio** (código 6). Ver §2. Consecuencia: **si falla la migración 3, la 4 o la 5, el guion sale con 5 (PARAR) y no se relanza** (§4, «Si sale 5»).

## 1. Entorno y punto de partida

| Qué | Valor | Fuente |
|---|---|---|
| Entorno | **PRODUCCIÓN**. `ironbody-vps`, `/var/www/api` (Laravel 12.58), `www-data`. Base PostgreSQL 14: la aplicación entra como `iron_app` (solo DML) y las migraciones van con el dueño `iron` mediante `/usr/local/bin/ironbody-migrate` | [L] `DEPLOY_CIERRE_LOTES.md` §1 |
| Qué sirve hoy | `eafe5ab1` (HEAD suelto). Es el mismo código que `0e197c1f`; solo difiere `backend/docs`. `origin/main` ya es `N1` = `9b011038` (subido el 01-12, ≈16:12 UTC) | [L] lead · [C] la referencia local del clon |
| Programador y colas | cron de root con `schedule:run` como `www-data`. 14 programas de supervisor. `cache.default=database` (los cerrojos de `withoutOverlapping` y `onOneServer` funcionan) | [L] lead |
| Banderas | `marketing.ultron.enabled=true` · canaria y canaria de pagos `991` · `payment_links_enabled=false` · `inbound.auto_analyze=false` | [L] lead |
| Estado | Pausa `false` · 0 frenos · la #991 abierta, sin relevo, sin asignar, sin revisión y sin saliente humano · 4 Super Admin activos · PCRE 10.39 con las 10 expresiones nuevas en verde | [L] lead |
| Llamadas | **Abiertas en el código** desde A1 (24-11), en P, N1 y N2. Por eso el guion va con `--llamadas=abiertas` y `--sin-filas` de voz | [C] `oc-declaraciones.sh` |
| Privilegios por defecto de `iron` para `iron_app` | `arwd` en tablas y `rwU` en secuencias. Leído el 19-10 y verificado el 13-11. `oc-previas.sh` lo vuelve a leer | [L] `ULTRON_STUDIO_BACKEND_REPORT.md`, memoria `migraciones-produccion-rol-dueno` |
| Guion de lotes | `7a2fc9e3…45b0`, igual en P, N1 y N2. Revisado el 30-11 por reviewer y security. Ya está en `/root` desde la unidad 7 [S: lo comprueban las previas y el lanzador]. **Si el del servidor no es ese, el lanzador aborta antes de subir nada; no lo sustituye** | [C] |

## 2. Lo que el guion de lotes no admite tal cual, y cómo se resuelve (decisión del lead)

| # | Límite del guion `7a2fc9e3…` | Cómo va en este kit | Lo que cubre la diferencia |
|---|---|---|---|
| 1 | **No hay tipo para una migración de DATOS.** La 5 (`seed_ultron_canary_slot_from_env`) solo hace `UPDATE scope` y dos `INSERT`. Toda migración del diff tiene que declararse con un tipo: `check`, `transicion`, `tabla` o `columna` | Se declara `tabla ultron_canary_slots - - rawd conservar`, es decir, como la tabla en la que escribe. El guion comprueba que **queda registrada** y que esa tabla sigue con sus privilegios. **No mira la plaza** | `oc-posterior.php` [4] y [5]: una sola plaza, la 1, de la #991, fijada, activa, migrada, y su evento `slot.migrated`. Si el guion da 0 y esto no cuadra, el lanzador sale con **6**. Antes, `oc-previa-entorno.php` [1] exige que el **fichero de entorno** diga `991`, porque la migración corre con la caché vaciada por `ironbody-migrate`. **Efecto lateral** [C, leído en el guion]: la tabla la crea la 2, así que en cuanto la 2 está aplicada la 5 «parece» hecha sin estar registrada. Por eso un fallo de la 3, la 4 o la 5 acaba en **5 (PARAR)** y no en 4, y no se puede relanzar (§4, «Si sale 5») |
| 2 | **El tipo `columna` mira UNA columna nula y sin defecto.** La 1 añade 17 columnas (casi todas con defecto), 2 llaves a `admins` y 2 CHECK, todo en una transacción | Se declara `columna marketing_agent_settings general_declarations json - conservar`, la única de esa forma que el tipo admite. Es el mismo criterio que la unidad 6 con PT-14 | Por atomicidad: la migración entera es una transacción. Además, `oc-posterior.php` [2] comprueba las 17 columnas, los 2 CHECK, las 2 llaves (`admins`, `ON DELETE n`, validadas), los índices únicos parciales y los CHECK de las tablas nuevas |
| 3 | **El paso 0 solo mira los cerrojos de las tablas declaradas.** No mira `marketing_conversations` ni `admins`, y las llaves foráneas de las migraciones 1 a 3 las bloquean con SHARE ROW EXCLUSIVE | Sin cambio en el guion | `oc-previas.sh` [4] lee los cerrojos de esas tres tablas y las transacciones de más de 30 s. Ante un cerrojo retenido: `lock_timeout` de 5 s del envoltorio y 55P03. **El guion solo reintenta (hasta 3 intentos, 15 s entre ellos) si el esquema de esa migración sigue «antes»**: la 1 a la 4, sí; **la 5, no**, porque su tabla ya existe. Si se agotan: la 1 o la 2 → **4** (vuelta atrás automática limpia); la 3, la 4 o la 5 → **5** (§4, «Si sale 5») |
| 4 | `--programador`: **el formato sí se admite** | `+*/5 * * * * php artisan ultron:operations-guard` y `…ultron:release-idle-slots`, más tres `presente` (el vigía sigue programado). `withoutOverlapping` y `onOneServer` no salen en la línea | [C] Calculado con `schedule:list --json` de Laravel 12.58 en P y en N1 y con la función `tareas_canon` del propio guion (§8) |
| 5 | **Enmienda que lo cerraría** (un tipo `datos` y un tipo `columna_fk`, ya propuesto en `informe-ops-orden.md`): **no está hecha** | Hacerla cambia la huella del guion y obliga a revisarla otra vez (reviewer y security). No compensa para este lote | — |

**Hallazgo aparte (afecta también a sondas anteriores) [C].** En Laravel 12.58, `SET default_transaction_read_only = on` **no impide escribir**:
- `LostConnectionDetector` trata el error `SQLSTATE[25006] Read only sql transaction` como una conexión perdida;
- fuera de una transacción, **reconecta y repite la orden** en una sesión nueva que sí escribe.

Lo demostré en una copia local desechable: un `DELETE` pasó.

- Las cinco sondas PHP de este kit leen dentro de una transacción `READ ONLY` explícita: `oc-posterior.php`, `oc-previa-entorno.php`, `oc-previa.php` (la del lead, que ya la lleva), `oc-salientes-ai.php` y `oc-salientes-ai-detalle.php`. Ahí Laravel no reintenta y el `DELETE` sale rechazado con 25006, comprobado.
- `u7-posterior.php` y `u7-previa.php` de la unidad 7 siguen solo con el `SET` [C: `git show ee847434`]. Solo hacen lecturas, así que no escriben, pero su cabecera promete más de lo que garantiza. Para security, si se quiere corregir: son 3 líneas por sonda.

## 3. Los ficheros

| Fichero | Qué hace | Escribe en producción |
|---|---|---|
| `oc-declaraciones.sh` | `generar <carpeta>` y `validar <carpeta>`. Solo git: las declaraciones de los dos pasos y sus comprobaciones. Fija las huellas del guion y de E.1, los blobs de los dos ficheros de rutas (P y N1) y los de los dos de A.2 (`WhatsappOutboxService` `92ac4cbc…` → `62c6f7f4…`, `MarketingMessageDispatcher` `a53fc167…` → `2d274f6d…`: los de main en P y N1, los revisados en N2). En `validar`, la carpeta tiene que ser byte a byte la que sale de git | No |
| `declaraciones/paso1/` | `lista.txt` (diff `P..N1`, 151 ficheros) · `migraciones.txt` · `rutas.txt` (20) · `programador.txt` · `sin-filas.txt` · `fuera-de-docs.txt` (138) | — |
| `declaraciones/paso2/lista.txt` | Diff `N1..N2`: 10 ficheros, 2 de `app/` y 8 de pruebas. Son también los argumentos de `hotfix-backend.sh` | — |
| `oc-previa.php` | La sonda del lead: configuración, esquema ausente, pausa y frenos, la #991, Super Admin y PCRE. Lee dentro de una transacción `READ ONLY` explícita | No |
| `oc-previa-entorno.php` | El fichero de entorno define la canaria = 991 (imprime solo la forma); la voz; los recuentos de partida | No |
| `oc-previas.sh` | Las previas del PASO 1: locales, servidor, las dos sondas, privilegios por defecto, cerrojos, errores y ventana. Si todo está en verde, deja `oc-previas-paso1.ok` (válido 60 min) | No |
| `oc-desplegar-paso1.sh` | `AUTORIZADO_OC_PASO_1=si`. Valida las declaraciones otra vez y la huella del guion del servidor (si no es la revisada, aborta sin subir nada). Sube a `/root/oc-paso1`, compara huellas, `--solo-comprobar` = 0, repite `oc-previa-entorno.php` (voz y canaria 991), exige la ventana del arranque y de sus 20 minutos, tmux `ocp1`, espera y `oc-posterior.php` | **Sí** |
| `oc-desplegar-paso2.sh` | `AUTORIZADO_OC_PASO_2=si` y `OC_PASO_1_ACEPTADO=si`. Repite en solo lectura las comprobaciones de E.1, más voz, estado y la ventana del arranque y de sus 3 minutos (otra vez justo antes de tmux). Sube a `/root/oc-paso2`, tmux `ocp2`, y después hace sus comprobaciones y `oc-posterior.php` | **Sí** |
| `oc-posterior.php` | Lo que tiene que verse tras el PASO 1 (y sigue valiendo tras el 2). Sale con 0 o 1 | No |
| `oc-vigilancia.sh` | La lectura de los 15 minutos: estado general, tráfico, 5xx de `/api/admin/ultron/operations` y `oc-posterior.php` | No |
| `oc-salientes-ai.php` | Sonda del lead, a mano (ningún guion la usa). Salientes con remitente `ai` de 7 y 30 días, por tipo, estado y destino (la canaria o el resto), y si A.2 los gobernaría. Solo recuentos. **El 01-12 confirmó que ningún cliente real recibe respuestas de la IA** [L] lead | No |
| `oc-salientes-ai-detalle.php` | Sonda del lead, a mano. Las respuestas `ai` de 30 días que no fueron a la canaria: a qué conversación, cuándo, si llevan sello del Studio u origen `ultron`, y si es el mismo contacto que la canaria (canarias anteriores). Imprime ids de conversación, fechas y booleanos; compara el teléfono, pero no lo imprime | No |

Las sondas generales (`estado-antes-despues.sh` y `u7-vigilancia-servidor.sh`) se toman **del commit `ee847434`** (`feat/ultron-studio-h9`) con `git show`, fijadas por commit. No están en `main`.

**`OC_TMP`**, la carpeta local de las previas, los lanzadores y la vigilancia: `/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/operaciones-studio-20261201/despliegue-tmp/` (fuera de cualquier repositorio; la crea `oc-previas.sh`). Los cuatro guiones **se niegan** a usar `/tmp`, `/private/tmp` o `/private/var/folders`, que se purgan a los 3 días (memoria `scratchpad-tmp-se-purga`). Ahí queda la evidencia del despliegue.

## 4. PASO 1 · `eafe5ab1` → `9b011038` (guion de lotes)

**Autorización que lo cubre.** El plan preveía A.1 por E.1 (AU-3) y B por el guion (AU-8). Ahora **A.1 va junto con B en el PASO 1**, así que hace falta una orden del propietario en la conversación que diga eso y que cubra:
- subir a `/root/oc-paso1` la lista, las declaraciones y el lanzador;
- las 5 migraciones con el rol dueño.

**Ya hecho, fuera de este lanzador:** el push de `N1` a `main` (01-12, ≈16:12 UTC; `origin/main` = `9b011038`) [L] lead.

**El lanzador no sustituye `/root/deploy-cierre-lote.sh`:** si su huella no es la revisada `7a2fc9e3…`, aborta antes de subir nada.

**No cubre**: A.2, el CRM, encender la asignación automática, subir la capacidad ni el modo General.

**Condiciones previas** (las comprueba `oc-previas.sh`; un rojo no se salta):
1. Producción en `eafe5ab1` y limpia; ningún tmux; 14 de 14 workers; ningún servicio fallido; OPcache revalidando; `/root/deploy-cierre-lote.sh` = `7a2fc9e3…`.
2. `origin/main` = `N1` (`9b011038`): el guion exige que el nuevo sea `origin/main`. Si ya es `N2`, se subió antes de tiempo: PARAR. Si es otro, otra sesión movió `main`: rehacer `N1` con merge (no rebase), regenerar y revisar las declaraciones.
3. `oc-declaraciones.sh validar` = 0.
4. Pausa `false`, 0 frenos, la #991 abierta, sin relevo, sin asignar, sin revisión y sin saliente humano dentro de 1440 min; ≥ 2 Super Admin.
5. El fichero de entorno dice `991` (el lanzador lo vuelve a mirar justo antes de abrir tmux).
6. Voz: 0 llamadas vivas, cola `voice` vacía y **freno de voz ECHADO** (también justo antes de abrir tmux, como en el PASO 2: el guion reinicia el worker de la voz).
7. Privilegios por defecto `DELETE,INSERT,SELECT,UPDATE` y `USAGE` en secuencias. Ninguna transacción de más de 30 s.
8. 0 `production.ERROR` y 0 respuestas 5xx desde `OC_DESDE`.
9. La canaria, en silencio desde un minuto antes hasta que el guion termine.

**Ventanas** (las de la unidad 7):
- fuera de las oleadas de avisos: 18:25–18:52, 18:55–19:22 y 19:55–20:22 UTC;
- fuera de las pasadas de bienestar: 11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05 UTC;
- y de :02 a :25 o de :32 a :55, porque el monitor del H7 pasa a :00 y a :30.

**Cuentan para el arranque y para todo el plazo.** El lanzador exige que **cada minuto desde el arranque hasta arranque + 20 min** (lo que espera al guion) cumpla las tres. En la práctica:
- el PASO 1 solo arranca de **:02 a :05** o de **:32 a :35**;
- a las 18 h, solo de 18:02 a 18:04;
- nunca a las 12:0x, 16:0x, 18:3x, 19:0x, 20:0x ni 00:0x, porque los 20 minutos pisan una franja.

El lanzador sube los ficheros y ejecuta `--solo-comprobar` antes de mirar la ventana: conviene lanzarlo hacia :00–:01 o :30–:31. Si llega fuera del hueco, se niega con código 1 sin tocar producción, y se repite en el siguiente. Las previas solo miran el minuto en que corren, como en la unidad 7: la ventana que cuenta es la del lanzador. Comprobado con relojes simulados (§8).

Con `caffeinate` en segundo plano (memoria `mac-se-suspende-caffeinate`).

**Órdenes, en este orden** (desde el Mac, cada una por separado; **el push de N1 ya está hecho**):

```bash
K=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/operaciones-studio-20261201/kit-despliegue
export OC_REPO=/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/ultron-ops-main
export OC_TMP=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/operaciones-studio-20261201/despliegue-tmp
export OC_DESDE="<hora UTC desde la que contar errores, p. ej. una hora antes>"
bash $K/oc-previas.sh                                              # todo en verde → oc-previas-paso1.ok (exige origin/main = N1)
AUTORIZADO_OC_PASO_1=si bash $K/oc-desplegar-paso1.sh              # hacia :00–:01 o :30–:31 → --solo-comprobar = 0 → voz → ventana (+20 min) → tmux ocp1 → oc-posterior.php
bash $K/oc-vigilancia.sh paso1 "<hora UTC del despliegue>"         # a los ~5 min y a los 15 min
```

Lo que lanza en el servidor, dentro de `tmux` (`ocp1`):

```bash
bash /root/deploy-cierre-lote.sh eafe5ab1 9b011038 /root/oc-paso1/lista.txt --migraciones=/root/oc-paso1/migraciones.txt \
  --orden=migracion-primero --rutas=/root/oc-paso1/rutas.txt --programador=/root/oc-paso1/programador.txt \
  --sin-filas=/root/oc-paso1/sin-filas.txt --llamadas=abiertas [--solo-comprobar]
```

**Qué cambia (impacto):**
- **Ningún corte.** Las 5 migraciones van una a una. Cada una deja la aplicación 1–3 s sin caché de configuración (`ironbody-migrate`: funciona más lenta, no se rompe).
- Durante la ventana se rehace `route:cache` y se reinician los 14 workers (también el de voz: por eso el freno echado).
- **El alcance real no cambia.** Antes lo decidía la variable; ahora lo decide la plaza 1 = #991, creada por la migración 5. Para la #991, `UltronScope` admite el turno (`admitted_canary_slot`); para cualquier otra, no.
- Aparecen **20 rutas** `api/admin/ultron/operations/*` (1052 → 1072), con sus llaves `ultron.*`, que por defecto solo tiene Super Admin.
- Aparecen **2 tareas cada 5 minutos**:
  - `ultron:release-idle-slots`: nunca libera una plaza fijada;
  - `ultron:operations-guard`: con el modo General inactivo, no hace nada.
- Cambia el código del vigía `ultron:turn-watchdog` (sigue programado igual).
- Automática apagada; General inactivo y sin cifras.

**Bloqueos:**

| Migración | Cerrojo | A quién frena |
|---|---|---|
| 1 | ACCESS EXCLUSIVE sobre `marketing_agent_settings` (una fila; no se reescribe) | A quien lee la pausa |
| 1, 2 y 3 | SHARE ROW EXCLUSIVE sobre `admins` (la 1 y la 3, dos llaves cada una; la 2, `assigned_by_admin_id` y `released_by_admin_id`) | A quien escribe en `admins` |
| 2 | SHARE ROW EXCLUSIVE sobre `marketing_conversations` | Frena las **escrituras** en conversaciones (cada entrante) |
| 5 | La fila 1 de `marketing_agent_settings` (`UPDATE scope`) y FOR KEY SHARE sobre la fila de la #991 (la llave de la plaza) [S: semántica de PostgreSQL] | A quien escriba la fila 1 de ajustes o bloquee la #991 con FOR UPDATE |

Cada cerrojo dura milisegundos [S: tiempos del banco, no medidos en producción]. Si una transacción lo retiene, la migración espera hasta 5 s (`lock_timeout` del envoltorio) y da 55P03.

El guion la reintenta (hasta 3 intentos, 15 s entre ellos) **solo si el esquema de esa migración sigue «antes»** [C: leído en `migra`]:
- **la 1 a la 4:** se reintentan;
- **la 5:** no, porque su tabla, la que crea la 2, ya existe.

Si los intentos se agotan:
- **la 1 o la 2** → 4 (vuelta atrás automática limpia);
- **la 3, la 4 o la 5** → **5** (abajo, «Si sale 5»).

**Verificación posterior:**
- El paso 4 del guion:
  - las 5 registradas;
  - `[1 json null -]` y `presente iron rawd 0` con `USAGE` en las secuencias;
  - `route:list` +20 exactas y `schedule:list` +2 exactas, más las tres `presente`;
  - `auth:coverage --unmapped` vacío;
  - las 6 GET nuevas sin token → 401;
  - 0 errores nuevos.
- Después, **`oc-posterior.php` en verde**: el esquema completo; la plaza 1 = #991 fijada, activa y la única; `scope=canary`, `canary_auto_assign=false`, General inactivo y las 7 cifras nulas; pausa y freno como antes; modo efectivo `canary`; la #991 admitida; las 20 rutas y las 3 tareas.

**Vigilancia (15 min, solo lectura):** `oc-vigilancia.sh` a los ~5 minutos (la primera pasada de las dos tareas) y a los 15. Exige:
- 0 errores, 0 5xx y 14 RUNNING;
- tráfico normal y ningún 5xx en `/api/admin/ultron/operations`;
- `oc-posterior.php` en verde.

**Aceptación:** un **mensaje real del propietario en la #991 con A1–A8**, que debe salir **idéntico a hoy**. Además, la API, los permisos, la auditoría y el SSE comprobados en solo lectura, y las banderas apagadas (plan §5 B.5).

**Si no sale 0:**

| Código | Qué hacer |
|---|---|
| 1 | Abortó sin tocar nada: leer el motivo |
| 3 | DESVÍO: errores ajenos al diff; decide el lead con la clase y el fichero:línea |
| 4 | Vuelta atrás automática hecha: diagnosticar con el respaldo. En las migraciones, solo sale si falla la 1 o la 2; si falló la 2, la 1 queda registrada y conservada, y relanzar es una reanudación |
| 5 | PARAR (`DEPLOY_CIERRE_LOTES.md` §6). **No relanzar.** Si fue una migración, ver «Si sale 5», debajo |
| **6** | El guion dio 0 y `oc-posterior.php` no: leer los ✗. Si falta la plaza 1, o no es la #991, **ULTRON no atiende a la canaria**: vuelta atrás del PASO 1 (abajo), que devuelve el alcance a la variable. No se crea la plaza a mano sin autorización |

**Si sale 5 porque falló la migración 3, la 4 o la 5** [C: leído en `migra`, `revertir_auto`, `va_esquema` y el paso 0 de `7a2fc9e3…`; no ensayado contra una base].

*Por qué sale 5.* La migración que falla no deja nada: cada una va en su transacción. Las anteriores sí quedan registradas. El guion intenta la vuelta atrás automática y, al repasar el esquema, encuentra la 5 sin registrar pero con su tabla (`ultron_canary_slots`, de la 2) ya creada. No es ni el estado de antes ni el de después, así que da la vuelta por «no limpia» y sale con **5**.

*Cómo queda producción* (confirmarlo en la salida y en el respaldo):
- **en P**: con `--orden=migracion-primero` el código no se había movido; HEAD = `eafe5ab1`, con las cachés del respaldo, y los workers reiniciados;
- **el esquema aplicado se conserva**: como mínimo la 1 y la 2 quedan registradas, y sin código que las use;
- **el alcance no cambia**: lo sigue decidiendo la variable, #991.

*Qué no se hace:*
- **relanzar el guion**: con estas declaraciones el paso 0 **aborta** (código 1, sin tocar nada), porque la 5 no está registrada y su esquema de partida ya no es «antes»;
- **`--vuelta-atras`**: vuelve a dar 5 por lo mismo, y no hay nada más que devolver;
- **migrar a mano, tocar `migrations` ni crear la plaza.**

*La salida la decide `database-specialist`*, con autorización del propietario:
- o un procedimiento suyo para terminar o bajar lo aplicado;
- o una enmienda del guion con un tipo `datos` (ya propuesta, §2 fila 5). Cambia la huella del guion y obliga a revisarlo otra vez (reviewer y security).

## 5. PASO 2 · `9b011038` → `290d5007` (E.1, en su propia ventana)

**Autorización:** AU-4, la del propietario para A.2. Exige además el PASO 1 **aceptado** (`OC_PASO_1_ACEPTADO=si`).

**E.1 lo admite** [C]:
- solo `backend/app/` (los 2 de A.2) y `backend/tests/` (8);
- ni migraciones, ni rutas, ni configuración, ni arranque, ni composer;
- constantes sin tocar;
- `routes/`, `config/`, `database/` y `bootstrap/` idénticos en N1 y N2, así que la caché de rutas del PASO 1 sigue valiendo.

**Condiciones:**
- producción en `N1` y limpia; el servidor ve `origin/main` = `N2` (por `ls-remote`, sin `fetch`); ningún tmux; 14 de 14;
- los dos ficheros en disco = los de N1;
- en git, los blobs de A.2 son los **fijados** en `oc-declaraciones.sh` (`validar` lo exige): `WhatsappOutboxService` `92ac4cbc…` en N1 → `62c6f7f4…` en N2; `MarketingMessageDispatcher` `a53fc167…` → `2d274f6d…`;
- voz: 0 llamadas vivas, cola vacía y freno echado. `queue:restart` también reinicia la voz;
- `oc-posterior.php` en verde;
- 0 errores desde el PASO 1. `hotfix-backend.sh` compara el recuento total: un error cualquiera lo deja «CON DESVÍOS»;
- canaria en silencio;
- ventana, **para el arranque y sus 3 minutos de plazo** (las mismas franjas y pasadas que el PASO 1). El arranque cabe de **:02 a :22** o de **:32 a :52**. El lanzador la mira en [2] y otra vez justo antes de abrir tmux.

**Órdenes** (las mismas `K`, `OC_REPO` y `OC_TMP` del PASO 1):

```bash
git -C "$OC_REPO" push origin 290d5007b9b9b398f407f3abe4529b8567e31b1e:refs/heads/main   # justo antes de AU-4; su propia orden; sin forzar; avance rápido desde N1
OC_DESDE="<hora UTC del despliegue del PASO 1>" AUTORIZADO_OC_PASO_2=si OC_PASO_1_ACEPTADO=si bash $K/oc-desplegar-paso2.sh
bash $K/oc-vigilancia.sh paso2 "<hora UTC del despliegue del PASO 2>"
```

En el servidor, en tmux `ocp2`: `bash /root/oc-paso2/hotfix-backend.sh 9b01103 290d500 <los 10 ficheros de lista.txt>`. Hace un `merge --ff-only` con umask 022 y `queue:restart`. No toca cachés.

**Impacto:** sin corte. El envío por el buzón de salida y el despachador revalida el alcance en el último momento. La #991 se sigue atendiendo igual.

**Verificación:**
- «CORRECCIÓN DESPLEGADA SIN DESVÍOS»;
- HEAD = N2; los dos blobs en disco = los de N2 (`62c6f7f4…` y `2d274f6d…`); caché de rutas sin cambios;
- `oc-posterior.php` en verde;
- después, la vigilancia de 15 minutos.

Códigos: 0 · 1 (abortó sin tocar nada) · 3 (con desvíos) · 5 · 6 (como en el paso 1).

**Aceptación:**
1. Un mensaje real del propietario en la #991 con A1–A8.
2. Después, **el simulacro de freno (AU-5)**, con su propia autorización:
   - se echa el freno (`brake/engage` o `ultron:abort`);
   - el propietario escribe a la #991 y se comprueba en el registro: 0 eventos, 0 `decide` y 0 salientes;
   - el freno se suelta **a cuatro ojos** por la API de aprobaciones: una persona lo pide y **otra** lo aprueba (la base impide que sea la misma: `uoa_four_eyes`);
   - `oc-posterior.php` tiene que volver a dar 0 frenos [S: la forma exacta de las peticiones, en el contrato del Centro de Operaciones].

## 6. PASO 3 · el CRM (independiente)

**Autorización:** AU-9.

**Estado del repositorio [C]:**
- Árbol: `_worktrees/ultron-ops-crm`, rama `feat/ultron-operaciones`. Su punta es hoy **`4bcd6e1`** («datos sintéticos en las pruebas de Operación»), encima de `9665ad3`, que es el commit que cita el informe final. **Decidir cuál se despliega.**
- `origin/main` del CRM = `744dfc2`, lo que sirve producción, y es antecesor de la rama: la fusión es un avance rápido.

**Orden recomendado:** después del PASO 1 aceptado. Con el CRM antes, la página Operación pediría rutas que todavía no existen (404).

```bash
# en el árbol del CRM, limpio, con la rama integrada en main por merge (autorizado) y subida en su propia orden
npm run build:prod                     # stamp → ng build → stamp:dist: dist/frontend/browser/version.json con el commit y dirty=false
bash <ops>/deploy-crm.sh <commit corto del build> 744dfc2 /Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/ultron-ops-crm
```

`deploy-crm.sh` está en `backend/docs/ultron-studio/ops/`, huella `b8c22a45…`. **El tercer argumento es obligatorio**: sin él usa el árbol de `thermal-receipts`.

**Qué comprueba:**
- el sello del build y que producción sigue en `744dfc2`;
- `origin/main` = el build;
- respalda `index.html` y `version.json`;
- `rsync` sin `--delete`;
- verificación pública: `version.json`, el `main-*.js` nuevo y el viejo en 200, y `/marketing/ultron-studio` en 200.

**Vuelta atrás:** reponer `index.html` y `version.json` del respaldo `crm-pre-<commit>-<fecha>`. Los fragmentos viejos siguen en el servidor porque el `rsync` va sin `--delete`. Escribe en producción, así que lleva su autorización.

## 7. Vuelta atrás encadenada

**1. Primero el PASO 2**, si está desplegado. La orden va **encadenada a su comprobación**: HEAD = N2; si no, no toca nada. No hace falta mirar la caché de rutas, al contrario que en la unidad 7: `routes/`, `config/` y `bootstrap/` son idénticos en N1 y N2 [C], así que la caché del PASO 1 vale para los dos.

```bash
if [ "$(git -C /var/www/api rev-parse HEAD)" = "290d5007b9b9b398f407f3abe4529b8567e31b1e" ]; then
  ( cd /var/www/api && umask 022 && git checkout -q --detach 9b0110387c5ba133be374cecedc867b7ed646b6e ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart
else echo "NO SE VUELVE EL PASO 2: producción no está en N2"; fi
```

Después, `oc-posterior.php` en verde, porque N1 tiene el mismo esquema, rutas y tareas.

**2. Después, y solo si hace falta, el PASO 1** con el guion, dentro de `tmux new -s ocp1-vuelta` y **sin más declaraciones**:

```bash
bash /root/deploy-cierre-lote.sh eafe5ab1 9b011038 /root/oc-paso1/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-<fecha UTC que imprimió>
```

- **Se niega si producción está en N2**, porque no es ni el nuevo ni el previo: dice «otra sesión desplegó; no se toca» y sale con 5 **sin cambiar nada**. Esa es la red del orden (leído en `vuelta_atras_ejecuta`, no ensayado con estos commits).
- Repone las cachés del respaldo byte a byte (o regenera la de configuración si el fichero de entorno cambió después: C3) y hace `checkout --detach eafe5ab1` y `queue:restart`.
- Las 5 migraciones **SE CONSERVAN**.
- El código de `eafe5ab1` vuelve a decidir el alcance por la variable (#991). **Por eso la variable no se toca hasta aceptar todo.**

**Lo que no se deshace:**
- las 3 tablas y las 17 columnas;
- la plaza 1 y el evento `slot.migrated`;
- lo que se haya escrito por la API (plazas, aprobaciones, historial, ajustes);
- la fila en `migrations`.

El código previo no lo ve. Volver a desplegar después de una vuelta atrás **con las 5 registradas** es una **reanudación**: no repite migraciones ya registradas. **No lo es** tras un 5 por la migración 3, la 4 o la 5: ahí el paso 0 aborta (§4, «Si sale 5»).

**Bajar las migraciones (`migrate:rollback --step=5`)** no forma parte de la vuelta atrás:
- está ensayado en local, en el ensayo de las migraciones del lead (pasos 2 y 6);
- en producción **no hay vía preparada**: `ironbody-migrate` solo ejecuta `migrate`, y el guion y `DEPLOY_CIERRE_LOTES.md` §6 dicen «nunca `migrate:rollback`»;
- **borra la auditoría** (`ultron_operation_events`) y las aprobaciones.

Solo con decisión del propietario y un procedimiento de `database-specialist`. **No lo recomiendo.**

**En `main`:** nunca reescribir. Revertir en este orden, cada uno en su orden y con autorización:
1. `git revert 290d5007` (solo si `N2` llegó a subirse);
2. `git revert 9b011038`;
3. `git revert -m 1 b5d6e771`.

La enmienda A4-20 (`7ffbca47`) solo toca `backend/docs` y no está en la lista: es el registro de lo que se autorizó. La fusión `b5d6e771` no toca los dos contratos, así que revertirla no choca con la enmienda [C: `git diff 0e197c1f b5d6e771` sobre esos ficheros, vacío]. Los tres `revert` no están ensayados [S].

**El CRM:** su respaldo, aparte (§6).

## 8. Lo validado, y cómo [C]

**Declaraciones:**
- `oc-declaraciones.sh generar` y `validar` con los **commits oficiales** (P `eafe5ab1`, N1 `9b011038`, N2 `290d5007`; los valores por defecto), sobre el clon, sin `fetch`: **EN VERDE** (código 0), el 01-12 a las 16:26 UTC. Incluye los blobs fijados de A.2.
- Frente a las de los candidatos descartados (`d0f1a12f`/`52b314b2`), **solo cambia la cabecera de `paso1/fuera-de-docs.txt`** (`→ d0f1a12f` pasa a `→ 9b011038`).
- Las dos listas (`paso1/lista.txt`, 151 ficheros, y `paso2/lista.txt`, 10) son **idénticas byte a byte**. Los dos contratos que cambia la enmienda (`ULTRON_STUDIO_H5_CONTRACT.md` y `…_H9_CONTRACT.md`) ya estaban en `P..N1`, porque P ya difería de `0e197c1f` en ellos (A4-19/L9-135). Cambia su contenido, no los nombres.
- Las comprobaciones con artisan de abajo se hicieron sobre el `N1` descartado. Siguen valiendo: fuera de `backend/docs`, `d0f1a12f` y `9b011038` no difieren en ningún fichero (`git diff --stat`: solo los dos contratos).
- Con `rutas.txt` alterado → 1. Con la carpeta dentro del repositorio → 2.
- Las declaraciones pasan por **las funciones del propio guion** `7a2fc9e3…` (`lee_migraciones`, `valida_rutas`, `valida_programador`, `valida_sin_filas`), extraídas literalmente: todas «bien», `NM=5`, 6 GET sondeables.

**La diferencia exacta, calculada con artisan:**
- `route:list --json` y `schedule:list --json` de Laravel 12.58 sobre el árbol de `eafe5ab1` (exportado con `git archive`) y sobre N1, canonicalizados con `rutas_canon` y `tareas_canon` del guion.
- Rutas: **+20, −0** (1052 → 1072; las 1052 coinciden con producción).
- Tareas: **+2, −0**.
- `rutas.txt` y `programador.txt` son, byte a byte, esa diferencia.

**Las 6 GET nuevas sin token**, por el núcleo HTTP:
- **401** con N1 y **404** con P (lo que exigen el paso 4 y la vuelta);
- `auth:coverage --unmapped` vacío en N1.

**El esquema:** con la migración 5 ejecutada con la variable = 991, `estado_mig` de la columna da `1 json null -`, la forma «después» declarada.

**`oc-posterior.php`**, en una copia propia y desechable de `ultron_ops_mig_test`. La copia se borró al terminar; la base original solo se leyó y sigue con 0 plazas y 359 migraciones.

| Caso | Resultado |
|---|---|
| Con el rol de aplicación `h5_app` (con `rawd` y `USAGE`) | **EN VERDE** |
| Como dueño | En verde. Los privilegios no se comprueban: la sesión es el dueño |
| Base sin plaza | 3 rojos |
| `--pausa=true` | 3 rojos |
| Código de P | 4 rojos |
| `TRUNCATE` de más y sin `USAGE` | 2 rojos |
| `auto_analyze` sin emular | 1 rojo: detecta el valor local por defecto |

**`oc-previa-entorno.php`:** `991`, `otro valor`, `repetida (2 líneas)` y `ausente`, sin imprimir otra cosa del fichero de entorno.

**`oc-previa.php`:** corre en local contra la base original.

**Lanzadores:**
- `bash -n` en los cinco guiones (bash 3.2 del Mac); `php -l` en las cinco sondas.
- Con un `ssh` simulado que anota cada llamada (preparación):
  - sin autorización → 2;
  - sin previas, con la lista cambiada, con las previas caducadas o con la pausa echada → 1;
  - **0 llamadas a `ssh`** en todos.
- Con un `ssh` simulado y un `git` cuyo `fetch` no hace nada, sin salir del Mac (ajuste del 01-12, ≈16:34 UTC):

| Caso | Resultado |
|---|---|
| PASO 2 con `OC_TMP` en `/private/tmp` | 2 · 0 `ssh` |
| PASO 2 con `PAUSA=false;id` | 1 · 0 `ssh` |
| Vigilancia con ``FRENOS=0$(id)`` | 2 · 0 `ssh` |
| Vigilancia con `OC_TMP=/tmp` | 2 · 0 `ssh` |
| PASO 1 con `false` sin el prefijo `PAUSA=` | 1 · 0 `ssh` |
| PASO 1 con el guion del servidor distinto | 1 · **una sola** llamada (la huella) · **0 ficheros subidos** |
| PASO 1 con el freno de voz suelto | 1 · **sin tmux** |
| PASO 1 con todo en verde y en ventana real (16:34 → 16:54 UTC) | Llega a tmux (el simulado se niega → 1) |

- **La ventana con plazo**: las funciones del lanzador, con relojes simulados.
  - PASO 1 (1200 s): sí a :02:00, :05:59, :32:00 y :35:59, y a 18:04:59, 19:32 y 23:32. No a :01:59, :06:00, :31:59, :36:00, 18:05, 18:32, 19:02, 20:02, 11:35, 12:02, 15:35 ni 23:35.
  - PASO 2 (180 s): sí a :02:00, :22:59, :52:59 y 18:21:59. No a :01:59, :23:00, :53:00, 18:22, 18:53, 19:22 ni 23:52:59.
- `shellcheck` no está instalado.

## 9. Lo que no se pudo verificar (sin servidor) y lo que queda

**Solo en el servidor** (lo ven `oc-previas.sh` y el `--solo-comprobar`):
- bash 5 y mawk;
- los privilegios por defecto reales de hoy;
- el `schedule:list` real (53 tareas; la diferencia se calculó en local, con 27);
- OPcache del FPM;
- los cerrojos y la duración real de las 5 migraciones con el dueño `iron`;
- que el fichero de entorno tenga `991`;
- el tráfico real de la #991 durante la ventana.

**El build del CRM:** no lo ejecuté.

**Riesgos residuales:**
- las declaraciones de las migraciones 1 y 5 dependen de `oc-posterior.php` (límite del guion, §2);
- un fallo de la migración 3, la 4 o la 5 deja producción en P con parte del esquema aplicado y **sin relanzamiento posible** con estas declaraciones (§4, «Si sale 5»). Es el precio de declarar la 5 sobre la tabla de la 2 sin un tipo `datos`;
- mientras la migración 2 espera su cerrojo, las escrituras en `marketing_conversations` pueden quedar en cola hasta 5 s;
- **si `main` se mueve encima de `N1` antes del PASO 1 o del push de `N2`**: el PASO 1 exige `origin/main` = `N1` y el push de `N2` dejaría de ser un avance rápido. Rehacer con merge, `oc-declaraciones.sh generar` sobre una carpeta nueva y revisar. Las huellas y los blobs fijados lo delatan;
- el hueco de arranque del PASO 1 es de 4 minutos por media hora (:02–:05, :32–:35): la exigencia del plazo de 20 min lo estrecha a propósito.

**Sin drift**: no se hizo ningún cambio manual. **Ningún secreto** se imprimió ni hay que rotarlo: la clave de las pruebas locales es sintética.
