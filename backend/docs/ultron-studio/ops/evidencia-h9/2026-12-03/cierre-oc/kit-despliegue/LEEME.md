# Cierre del Centro de Operaciones · kit de despliegue por E.1 y su vuelta atrás (03-12-2026)

**Qué desplegó:** `b00d21d1` (el monitor del H7, A4-28/L9-144, y la Enmienda 23 del H8) sobre `22f655d5`, **sin desvíos**, el 03-12-2026 a las 19:44 UTC. Las salidas están en `../5-despliegue-lanzador.txt` y `../despliegue-tmp/`.

**El árbol de integración `_worktrees/oc-cierre-0312` ya no existe:** se quitó en la limpieza autorizada del 03-12, con su trabajo en `main`. Los lanzadores solo necesitan un árbol cualquiera del mismo repositorio para leer los commits. Hay que pasárselo con `OCC_REPO`, por ejemplo el árbol principal:

```bash
K=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/oc-cierre-20261203/kit-despliegue
R=/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/pt17-contrato-inicial/Iron-Body/backend/storage/test-results/pt17-c9-main-integracion
OCC_REPO=$R OCC_VUELTA_SOLO_COMPROBAR=si OCC_N=b00d21d1 bash $K/occ-vuelta-atras.sh                 # validada el 03-12 tras la limpieza: «APLICA»
OCC_REPO=$R AUTORIZADO_OCC_VUELTA_ATRAS=si OCC_N=b00d21d1 bash $K/occ-vuelta-atras.sh             # solo ante una desviación crítica (E.1)
```

**Qué hace la vuelta atrás:**
- pasa de N a P (`22f655d5`) con umask 022 y `queue:restart`;
- el monitor vuelve a tratar la deriva del General como indebida;
- el canario vuelve a pedir la detección de contestador.

No toca la base, ni la configuración, ni el modo del General.

**Ficheros:**
- `occ-desplegar.sh`: el lanzador.
- `occ-vuelta-atras.sh`: la vuelta atrás.
- `errores-desde.sh`: el contador con la exclusión estrecha aprobada (P2).
- `oc-posterior.php`: el estado del Centro de Operaciones con el General aprobado.
- `oc-previa-entorno.php` y `latido.php`: comprobaciones previas.
- `lista.txt`, `esperados-app.txt` y `modificados-app.txt`.
