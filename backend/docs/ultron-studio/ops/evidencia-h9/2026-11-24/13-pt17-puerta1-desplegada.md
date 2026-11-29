# PT-17 · la puerta 1 (L2, L3 y L4) en producción (24-11-2026)

Autor: lead. Base: el diagnóstico (evidencia 04), las decisiones del propietario P-1 A, P-2 A y P-3 A y las evidencias del
implementador en `pt17-puerta1/`.

## Revisión independiente (agente `reviewer`): APROBADO CON CONDICIONES, 0 bloqueantes

**Incorporado por el lead antes del commit:**
- **Importante 1.** `CriticContract::isSoftFail()`: una lista de `MAX_ISSUES` (8) o más no es blanda. n8n corta los issues
  a 8 sin ordenarlos y podía llevarse la dimensión de veto. Tiene una fila nueva en `CriticContractVetoDimensionsTest`.
- **Menor 2.** `UltronPlansListCapTest`: sin el tercer argumento que `plansListCap()` ya no recibe, y con etiquetas
  honestas.
- **Menor 3.** `StudioLabEnginePt17cBorradoresRealesTest`: cuenta los códigos que devuelve la comprobación. El total
  esperado (9 de longitud, 14 de lista que falta y 10 de nombre a mano) se sacó de los datos de la fixture, sin mirar la
  salida de la prueba.

**No incorporado** (fuera del alcance de PT-17, sin efecto en los umbrales): que los informes de origen y del canario
cuenten `critic_advisory`. Tampoco la cota con la fixture del compilador 6: no tiene recorridos completos.

**Interpretación aplicada de P-1 A.** «Política» son las reglas que el propio servidor comprueba antes de dar una lista
por firme: `customer_fit`, `phase_alignment` y `relevance` quedan blandas. Se le dijo al propietario. Si `customer_fit`
vetara, la reproducción daría 17 de 20.

## Pruebas [C]
- **Lo cambiado por el lead:**
  - `CriticContractVetoDimensionsTest` OK (24); `UltronPlansListCapTest` OK (24);
    `StudioLabEnginePt17cBorradoresRealesTest` OK (4);
  - las nuevas de la puerta 1: `CriticListTurnVetoTest` (4), `StrategyHintsListTurnTest` (3),
    `StudioLabEnginePt17C7ReplayTest` (3), `UltronCheckListFinalTest` (2) y `UltronListTurnCapTest` (5), todas OK;
  - paridades: `StudioLabEngineCheckParityTest` (57), `StudioLabEngineContextParityTest` (13),
    `StudioLabEngineFlowParityTest` (46) y `UltronCheckCommitParityTest` (47), OK;
  - `UltronReplyOriginTest` (44) y `UltronCheckEndpointTest` (61), OK.
- **Batería del implementador**, con todo salvo las correcciones de la revisión: Marketing + UltronStudio dio 10 964 pruebas
  y 1 fallo, `OutreachIsolationTest`.
- **`OutreachIsolationTest` con la puerta 1 ya en `main`:** OK (5 pruebas, 2 624 aserciones).

## Commit, integración y despliegue [C]
- **Commit `eae5c32e`** (31 ficheros, todos de `backend/app` y `backend/tests`; +5 256/−133). **Merge** de `origin/main`
  (`3be8cffb`, la alerta #9) sin rebase: `20cd3647`.
- **Push:** `3be8cffb..20cd3647` → main.
- **E.1** (`hotfix-backend.sh`, 20:01:07–20:01:29 UTC, sin elegir ventana):
  - `3be8cff` → `20cd364`, 31 ficheros;
  - la constante de llamadas, abierta y sin cambios; la de envíos, cerrada;
  - workers 14 → 14; 401; `production.ERROR` 3272 → 3272;
  - resultado: **«CORRECCIÓN DESPLEGADA SIN DESVÍOS»**;
  - vuelta atrás: `checkout --detach 3be8cff` y `queue:restart`.
- **Nota:** el despliegue cayó en la oleada comercial de las 20:00 UTC. El `queue:restart` de E.1 es ordenado y no hubo
  efecto: colas OK y 0 tareas fallidas.

## Después del despliegue (20:01:46 UTC) [C]
- **Monitor del H7 en seco:** `publication`, `integrations`, `queues` (7 carriles) y `prompts` OK; 0 turnos de la canaria;
  `legacy_drift` 0; `mismatch` 0.
- **Errores:** 0 `production.ERROR` y 0 tareas programadas fallidas desde las 20:00. El lote de las 20:00 terminó normal
  (monitor, `voice:reconcile --numbers`, outreach).
- **Workers y voz:** 14 RUNNING. La voz sigue igual: constante abierta, salientes no, `canary:ok` y el freno echado (la
  alerta #9, como debe).
- **Para el cliente:** inerte en WhatsApp hasta publicar una versión con el compilador vigente, porque la canaria v3 va
  por Legacy (revisión, nota 9). En el laboratorio del Studio, que ve el personal, ya actúa.

## Copias de trabajo cerradas
Se quitaron `_worktrees/pt17-puerta1` y `_worktrees/voz-costcap`: estaban limpias y sus commits ya están en `main`. Las
ramas se conservan.
