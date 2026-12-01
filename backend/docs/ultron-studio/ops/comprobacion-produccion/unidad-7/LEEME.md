# Unidad 7 (PT-15) · kit de despliegue del PASO 2

**Fecha:** 23-11-2026 (lead); **en dos pasos desde el 30-11-2026** (devops). **Estado:** listo y **sin ejecutar**.
Ficha del lote: `ops/DEPLOY_CIERRE_LOTES.md`, «Unidad 7» (la de `N2`). Plan: el de integración y despliegue de la unidad 7
del 30-11 (entrega del cierre).

## Los dos pasos

| Paso | Commit | Qué lleva | Vía | Este kit |
| --- | --- | --- | --- | --- |
| 1 | `N1`, la integración 1 | La memoria tras el respaldo, el «Sí» suelto, la regla de agradecer y el limitador `internal-marketing-ai-check` **registrado** (`AppServiceProvider.php`) **sin que ninguna ruta lo nombre**. 13 ficheros fuera de `docs/`: 6 de `app/` y 7 de pruebas | `hotfix-backend.sh` (E.1) | No lo despliega: exige que producción ya sirva `N1` |
| 2 | `N2`, la integración 2 | `config/automation.php` (la clave, 60) y `routes/marketing.php` (`ai/check` en su grupo, con ese limitador), sus dos pruebas, el guion `7a2fc9e3…` y `cierre-lotes/pt-15/sin-filas.txt`, más documentación. **4 ficheros** fuera de `docs/`, **2 de producto** | `deploy-cierre-lote.sh … --config --rutas --sin-filas --llamadas=abiertas` | Sí |

**Por qué dos.** Con todo junto, entre el `merge` y el final de `route:cache` una petición podía cargar las rutas nuevas
(que nombran `internal-marketing-ai-check`) con el `AppServiceProvider` anterior todavía en OPcache: 500
(`MissingRateLimiterException`) y el guion terminaba con **3, «DESVÍO»** (banco, 29-11: 1 de 4 despliegues con tráfico
continuo). En el paso 2 el proveedor **ya registra** el limitador y **no cambia** (idéntico en `N1` y `N2`): no hay
ningún instante en que una ruta nombre un limitador que el código servido no tenga. Lo comprueban las previas [3] y [4].

## No se despliega sin (las siete condiciones de la revisión de seguridad, para el paso 2)

1. **Autorización expresa del propietario para el paso 2**, que cubra que `u7-desplegar.sh` sustituye
   `/root/deploy-cierre-lote.sh` en el servidor aunque luego no se despliegue: `AUTORIZADO_U7_PASO_2=si` (y `PT17_ACEPTADA=si`).
2. **`reviewer` sobre el guion `7a2fc9e3…45b0`** (hecho el 30-11, apto). Un byte distinto invalida la revisión y la huella.
3. **`N2` real con su batería en verde**, `PuertasInternasSecretoAntesDelCupoTest`, `LimitadoresInternosTest` e
   `InternalSecretAuthoritySurfaceTest` incluidas; y el paso 1 desplegado y verificado (`verificacion-tras-e1.sh`).
4. **`u7-previas.sh` en verde justo antes**, con el mismo `U7_TMP`, `N1` y `N2`: deja `u7-previas.ok`, que el lanzador exige
   (misma lista, menos de 60 minutos). Es lo que fija el contenido de `sin-filas.txt` (NB-1), junto con el lanzador.
5. **Freno de voz echado** desde las previas hasta que el guion termine; 0 llamadas vivas; cola `voice` vacía. No se
   solapa con la suelta del freno para la llamada de Sofía: primero una cosa y después la otra.
6. **Canaria en silencio** desde un minuto antes de lanzar hasta que el guion termine.
7. **`--solo-comprobar` = 0 en el servidor** (lo ejecuta el lanzador), dentro de las ventanas y en tmux.

## Los ficheros

| Fichero | Qué hace | Escribe en producción |
| --- | --- | --- |
| `u7-declaraciones.sh` | `validar <N1> <N2> <carpeta>`: la lista exacta `N1..N2`, las cuatro declaraciones de `N2` y la composición de los dos commits. `proponer <N1> <commit>`: el `fuera-de-docs.txt` del commit del paso 2. Solo git, sin ssh | No |
| `u7-previas.sh` | Las comprobaciones previas: las declaraciones, las dos constantes, el PCRE del servidor, el servidor (sirve `N1`; **el limitador en el código servido**: el blob en disco, OPcache, la caché de rutas sin nombrarlo), el paso 0 del guion y la voz | No |
| `u7-fase.sh antes` | Línea base: base y huellas, el cubo, la tabla de 15 mensajes, **`ai/check` por nginx y FPM (422, tope 120)**, pagos, HTTP, Legacy, n8n y el estado general | No (la sonda gasta 1 del cupo) |
| `u7-desplegar.sh` | NB-1 y las declaraciones otra vez, sube el guion de `N2`, la lista y las declaraciones, compara huellas, `--solo-comprobar` y, solo si da 0 y en ventana, el guion en tmux; después **NB-3: `ai/check` 422 con tope 60** | **Sí** (con las dos condiciones) |
| `u7-fase.sh despues` | Lo mismo que «antes» (tope 60), más `auth:coverage --unmapped` y las comparaciones | No |
| `u7-vigilancia.sh` | La lectura de los 15 minutos, con la sonda de `ai/check` | No |
| `u7-sonda-ai-check.php` y las de siempre | Las sondas que usan los de arriba | No |

## El orden, el día del paso 2

Desde el Mac, en la raíz `Iron-Body/` de la rama de documentación, con una carpeta temporal fuera del repositorio:

```bash
export U7_TMP=<carpeta temporal>  U7_REPO=<clon con N1 y N2>
export U7_N1=<integración 1: lo que sirve producción>  U7_N2=<integración 2>
export U7_DESDE="<hora UTC del despliegue del paso 1, AAAA-MM-DD HH:MM:SS>"
K=backend/docs/ultron-studio/ops/comprobacion-produccion/unidad-7
bash $K/u7-previas.sh                                 # todas en verde → u7-previas.ok; un rojo se estudia y NO se sigue
bash $K/u7-fase.sh antes "$U7_DESDE"                  # la línea base
git -C "$U7_REPO" push origin "$U7_N2":refs/heads/main    # en su propia orden, sin forzar (avance rápido de N1)
PT17_ACEPTADA=si AUTORIZADO_U7_PASO_2=si bash $K/u7-desplegar.sh
bash $K/u7-fase.sh despues "<hora del despliegue, UTC>"
bash $K/u7-vigilancia.sh "<hora del despliegue, UTC>"   # a los 15 minutos
```

**Ventanas:** fuera de las oleadas de avisos (18:25–18:52, 18:55–19:22 y 19:55–20:22 UTC) y de las pasadas de bienestar
(11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05 UTC), y de :02 a :25 o de :32 a :55 (el monitor del H7 pasa a :00
y a :30). Las previas lo comprueban y el lanzador se niega fuera de ellas.

## Lo que tiene que cambiar, y nada más

- `automation.rate_limits.marketing_ai_check`: de ausente a `60` (el paso 0 del guion exige «ausente» y el 4, `60`).
- `POST api/internal/marketing/ai/check`: de `throttle:internal-marketing-ai` a `throttle:internal-marketing-ai-check`;
  la sonda pasa de **422 con tope 120** a **422 con tope 60**. Ninguna ruta nueva ni quitada (1052 → 1052).
- El limitador `internal-marketing-ai-check`: **registrado antes y después** (lo trajo el paso 1).
- La tabla de 15 mensajes de `u7-posterior.php`: **no cambia** («antes» 15 de 15 en las dos lecturas).
- Todo lo demás (base, precios, permisos, pagos, Factus, Legacy, n8n, el compilador 9 y la voz), igual.

## Si no sale 0

- **3 («DESVÍO»)**: con el orden en dos pasos no debería salir por `ai/check`. Si sale con
  `MissingRateLimiterException`, el FPM no tenía el proveedor del paso 1 (contradice las previas [3] y [4]): mirar la
  sonda de `ai/check` (abajo, «6»). Cualquier otra clase: §6 de `DEPLOY_CIERRE_LOTES.md`.
- **6**: el guion dio 0 y la sonda de `ai/check` no dio 422 con tope 60 tras tres intentos. **429**: el cupo nuevo está
  agotado por tráfico real; repetir la sonda pasado un minuto. **500**: la ruta nombra un limitador que el FPM no sirve;
  todo `ai/check` falla cerrado (n8n no reescribe): vuelta atrás del paso 2, sin esperar.
- **4** (vuelta atrás automática) y **5** (PARAR): §6 de `DEPLOY_CIERRE_LOTES.md`.

## Vuelta atrás: SIEMPRE el paso 2 antes que el paso 1

1. **Paso 2**, dentro de `tmux new -s u7p2-vuelta`, **sin** `--llamadas` ni ninguna otra declaración (código 2 si se pasan):
   `bash /root/deploy-cierre-lote.sh <N1, 8 cifras> <N2, 8 cifras> /root/cierre-pt-15/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-<fecha UTC que imprimió el guion>`.
   Repone las dos cachés del respaldo byte a byte, `git checkout --detach <N1>` y `queue:restart`: `ai/check` vuelve al
   cubo del asesor (sonda: 422 con tope 120). El limitador sigue registrado, sin ruta que lo use (como tras el paso 1).
2. **Paso 1, solo si hace falta y solo con el paso 2 ya vuelto.** La orden va **encadenada a su comprobación de solo
   lectura**: `HEAD` = `N1` y **0** menciones de `internal-marketing-ai-check` en la caché de rutas. Si no se cumple, no
   toca nada y lo dice (también si falta la caché: `grep` no da `0`). Es la vuelta de la vía E.1, **no** la que imprime
   `hotfix-backend.sh` al terminar, que no mira la caché:

   ```bash
   if [ "$(git -C /var/www/api rev-parse --short=8 HEAD)" = "<N1, 8 cifras>" ] \
      && [ "$(grep -c internal-marketing-ai-check /var/www/api/backend/bootstrap/cache/routes-v7.php)" = 0 ]; then
     ( cd /var/www/api && umask 022 && git checkout -q --detach aac0871 ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart
   else
     echo "NO SE VUELVE EL PASO 1: HEAD no es N1 o la caché de rutas nombra internal-marketing-ai-check → antes, la vuelta del paso 2"
   fi
   ```

   **Al revés no:** con el paso 2 desplegado, la caché de rutas nombra `internal-marketing-ai-check` y el
   `AppServiceProvider` de `aac0871a` no lo registra; `hotfix-backend.sh` no toca cachés: **todo** `ai/check` daría 500
   hasta rehacer la caché de rutas.
   **Con marcas ya guardadas** (revisión final 2, N-2): las conversaciones que guardaron la marca nueva de la memoria
   (`pending_reference = {type: list}`) la conservan tras la vuelta. El código de `aac0871a` la lee sin error, pero hasta
   el siguiente turno del agente «Ese» y «Quiero ese» pueden elegir el último plan listado. Solo afecta a la conversación
   canaria.
3. En `main`, en este orden y cada uno en su orden: `git revert -m 1 <N2>` y, si se vuelve también el paso 1,
   `git revert -m 1 <N1>`. Nunca reescribir.

Límites: HEAD queda suelto en `N1` y `main` del servidor en `N2`; no toca el fichero de entorno, n8n, nginx ni FPM; no
comprueba llamadas vivas (con el freno suelto, la misma cautela que al desplegar); el paso 2 no deja datos que deshacer
(el paso 1, las marcas de arriba).

## Con la voz

A1 se hizo el 24-11: la constante de llamadas está **abierta** en el código. El guion revisado anterior (`db4bc1f5…`) se
niega en ese estado; el paso 2 va con el `7a2fc9e3…`, que lo admite **solo declarado** (`--llamadas=abiertas`), igual en
los dos lados, con `VoiceCallPolicy.php` fuera del diff, sin ningún commit `voice(calls-open):` y con `--sin-filas`
exactamente `voice_calls status requested,ambiguous,dialing,active` (mirado dos veces por el guion; la línea exacta la
exigen `u7-declaraciones.sh` y el lanzador, porque el guion solo exige una línea que empiece por `voice_calls`: NB-1).
El guion reinicia el worker de la voz con los demás: por eso las previas exigen **el freno de voz echado**. Con el freno
suelto se despliega fuera del horario de llamadas o se decide con el propietario; no se salta la comprobación.

## Con el asesor (la conversación canaria)

En el paso 2 la ventana del 500 de `ai/check` no existe (arriba). La canaria sigue **en silencio** desde un minuto antes
hasta que el guion termine (condición 6): las dos cachés se rehacen y los 14 workers se reinician, y un turno a medias lo
notaría. Solo n8n llama a `ai/check`, y solo en un turno del Studio (hoy, la canaria).
