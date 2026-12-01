# Unidad 7 · PASO 2 · procedimiento exacto para autorizar y ejecutar el último despliegue

Autor: lead, 01-12-2026, 03:45 UTC (30-11, 22:45 en Bogotá). **Nada de esto se ha ejecutado.** Es la hoja `despliegue-final/PASO_2_LISTA_DE_COMPROBACION.md` (revisada, sha256 `de8e1c2d…`) con los valores reales del 01-12 ya puestos. Solo cambia una cosa: `main` ya está en `N2`, así que la subida del punto 3 de la hoja pasa a ser una comprobación. Las previas aceptan las dos situaciones («origin/main ya está en N2 (subido)»), y el lanzador exige `origin/main` = `N2`.

## Valores

| | |
|---|---|
| `N1` (lo que sirve producción, paso 1) | `fb7d5a8d9a0a72e126d42f9dfe3e6da304f4c4ad` · desplegado el 01-12-2026 a las 02:32:05 UTC (vía E.1) |
| `N2` (merge del commit 4 en `main`) | `eafe5ab1a5ca486e48d67f454a54514034d84623` |
| Guion de lotes, en `N2` | `backend/docs/ultron-studio/ops/deploy-cierre-lote.sh`, sha256 `7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0` |
| Guion hoy en el servidor | `/root/deploy-cierre-lote.sh`, sha256 `db4bc1f5…`; el lanzador lo guarda como `.anterior-db4bc1f5` |
| Kit | rama `feat/ultron-studio-h9` en ``~/Documents/Dev/IRON_BODY/_worktrees/ultron-h8/Iron-Body` (commit `ee847434`, subido)` (parche final `9207a34f…`), carpeta `backend/docs/ultron-studio/ops/comprobacion-produccion/unidad-7/` |
| Clon con `N1` y `N2` | `~/Documents/Dev/IRON_BODY/_worktrees/u7-paso-1` |

## 1 · Lo que tiene que cubrir su autorización

Para que se cumpla la condición 1, la autorización tiene que decir expresamente:
1. el despliegue del **paso 2** en producción desde `main` `eafe5ab1`, con el kit final;
2. que el lanzador **sustituya `/root/deploy-cierre-lote.sh`** por el guion revisado `7a2fc9e3…` tras comprobar su huella, aunque después no se despliegue;
3. **cuándo**: una hora concreta o «en la próxima ventana segura»;
4. **qué recuperación se permite sin volver a preguntarle**. Recomendado: «si una comprobación crítica falla, solo la vuelta atrás del paso 2». La vuelta del paso 1 queda fuera salvo que usted la autorice aparte.

## 2 · Cuándo (UTC; Bogotá = UTC − 5)

- **Sí:** de :02 a :25 y de :32 a :55, porque el monitor del H7 pasa a :00 y a :30. Por ejemplo, 13:05–13:25 UTC (08:05–08:25 en Bogotá) o 14:02–14:25 UTC (09:02–09:25).
- **No:**
  - `logrotate`, de 00:00 a 01:00, con retardo aleatorio (el 01-12 fue a las 00:13);
  - `cron.daily`, a las 06:25;
  - pasadas de bienestar: 11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05;
  - oleadas de avisos: 18:25–18:52, 18:55–19:22 y 19:55–20:22.
- **Nunca a la vez que la llamada de Sofía.** El 01-12 no hay ninguna programada ni autorizada.
- **Su número de prueba en silencio** desde un minuto antes hasta que el lead confirme el final: unos 20 minutos, más 15 de vigilancia en los que puede escribir.

## 3 · La secuencia (la ejecuta el lead, en el Mac, desde la raíz `Iron-Body/` de la rama de documentación)

```bash
export U7_TMP=$(mktemp -d) U7_REPO=~/Documents/Dev/IRON_BODY/_worktrees/u7-paso-1
export U7_N1=fb7d5a8d9a0a72e126d42f9dfe3e6da304f4c4ad U7_N2=eafe5ab1a5ca486e48d67f454a54514034d84623 U7_DESDE="2026-12-01 02:32:05"
K=backend/docs/ultron-studio/ops/comprobacion-produccion/unidad-7
bash $K/u7-previas.sh                                   # 1 · «TODAS EN VERDE», código 0 → u7-previas.ok (vale 60 min)
bash $K/u7-fase.sh antes "$U7_DESDE"                    # 2 · línea base
git -C "$U7_REPO" fetch -q origin && [ "$(git -C "$U7_REPO" rev-parse origin/main)" = "$U7_N2" ] && echo "main = N2"   # 3 · ya integrado: solo se comprueba
ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < ~/Documents/Dev/IRON_BODY/_checkpoints/entrega-20261129/unidad-7/cierre/despliegue-paso-1/u7-previa.php
#   3 bis · justo antes de lanzar (NB-6), solo lectura: «freno de voz: ECHADO», «llamadas vivas 0», «cola voice: 0». Si no, NO se lanza
PT17_ACEPTADA=si AUTORIZADO_U7_PASO_2=si bash $K/u7-desplegar.sh      # 4 · código 0
bash $K/u7-fase.sh despues "<hora del despliegue, UTC>"  # 5
bash $K/u7-vigilancia.sh "<hora del despliegue, UTC>"    # 6 · a los 15 minutos
```

| Punto | Lo que tiene que salir |
|---|---|
| 1 · previas | Lo que tiene que salir: <ul><li>«DECLARACIONES DEL PASO 2: EN VERDE»: los 13 ficheros del paso 1 y, en `N1..N2`, 4 fuera de `docs/`, de ellos 2 de producto;</li><li>`sin-filas.txt` = `voice_calls status requested,ambiguous,dialing,active`;</li><li>`sirve: fb7d5a8d`;</li><li>el proveedor `fc7829c6…`;</li><li>0 menciones del limitador en la caché de rutas;</li><li>limitador registrado, 60 por 60 s;</li><li>la clave y la variable ausentes;</li><li>compilador 9;</li><li>`CALLS true · SENDS false`;</li><li>0 llamadas vivas;</li><li>freno ECHADO.</li></ul> |
| 2 · fase antes | `ai/check` por nginx y FPM: **422, tope 120**; mensajes «antes 15 de 15». |
| 4 · lanzador | Lo que tiene que salir, en orden: <ol><li>`✓ NB-1`;</li><li>6 huellas iguales;</li><li>guion `7a2fc9e3…` en el servidor, con el anterior en `.anterior-db4bc1f5`;</li><li>`--solo-comprobar` = 0 (`producción fb7d5a8d limpia · origin/main eafe5ab1 · 2 commit(s)`, llamadas `ABIERTA … declarada con --llamadas=abiertas`, `sin filas vivas … 0`);</li><li>«LOTE DESPLEGADO SIN DESVÍOS», con `route:list` sin diferencias, `marketing_ai_check 60` y 14 de 14 workers;</li><li>NB-3: `→ 422 (esperado 422) · tope 60 (esperado 60)`.</li></ol> |
| 5 · fase después | `ai/check` **422, tope 60**; las comparaciones con `✓`; mensajes igual que antes. |

**Si el lanzador no sale con 0:**

| Código | Qué significa | Qué hace el lead |
|---|---|---|
| 1 | No se tocó nada | Leer el motivo |
| 3 | Desvío | Mirar las clases |
| 4 | El guion ya hizo la vuelta atrás automática | Verificarla |
| 5 | PARAR | Runbook §6 |
| 6 | El guion dio 0 y la sonda no | Con **429**: repetirla pasado un minuto. Con **500**: vuelta atrás del paso 2, ya |
| 99 | El guion puede seguir dentro de tmux (NB-7) | `tmux attach -t u7p2`; ninguna vuelta atrás hasta ver su código |

**Después**, para que el avance cuente:
- un mensaje real suyo en la conversación #991, para que `ai/check` trabaje con el cupo nuevo, verificado con A1–A8;
- 0 errores nuevos, voz y n8n sin cambios.

## 4 · Vuelta atrás (preparada; SIEMPRE primero el paso 2)

```bash
# Paso 2, en el servidor, como root, en tmux new -s u7p2-vuelta, sin --llamadas ni ninguna otra declaración:
bash /root/deploy-cierre-lote.sh fb7d5a8d eafe5ab1 /root/cierre-pt-15/lista.txt \
  --vuelta-atras=/var/backups/ironbody/cierre-lote-<fecha UTC que imprimió el guion>    # «VUELTA ATRÁS HECHA», código 0
# Resultado: ai/check → 422 con tope 120; el limitador sigue registrado, sin ruta que lo use (como tras el paso 1).

# Paso 1, SOLO si hace falta, con su autorización y con el paso 2 ya vuelto. Esperar antes revalidate_freq + 30 s, que
# las previas imprimen (NB-10). N1 con 8 cifras exactas (NB-9). Leer el TEXTO de la salida, no el código: la negativa sale con 0.
if [ "$(git -C /var/www/api rev-parse --short=8 HEAD)" = "fb7d5a8d" ] \
   && [ "$(grep -c internal-marketing-ai-check /var/www/api/backend/bootstrap/cache/routes-v7.php)" = 0 ]; then
  ( cd /var/www/api && umask 022 && git checkout -q --detach aac0871 ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart
else
  echo "NO SE VUELVE EL PASO 1: HEAD no es N1 o la caché de rutas nombra internal-marketing-ai-check → antes, la vuelta del paso 2"
fi
# Nunca la vuelta que imprime hotfix-backend.sh: no mira la caché de rutas.
# En main, cada uno en su orden y sin reescribir: git revert -m 1 eafe5ab1   y, si se volvió el paso 1:   git revert -m 1 fb7d5a8d
```

Al revés no: volver el paso 1 con el paso 2 desplegado hace que **todo `ai/check` dé 500**. La caché de rutas nombraría un limitador que `aac0871a` no registra (ensayado el 30-11).

## 5 · Lo que el paso 2 no toca

- n8n (S3 `7bef452f`), la versión del Studio en canario (`d11d7485`), el compilador (9), el modelo, los prompts y los precios;
- la configuración de llamadas (`VoiceCallPolicy.php` y `OutreachSendGate.php` fuera del diff) y Sofía Voice;
- el fichero de entorno, nginx y FPM;
- la activación general: ULTRON sigue atendiendo solo la conversación de prueba.
