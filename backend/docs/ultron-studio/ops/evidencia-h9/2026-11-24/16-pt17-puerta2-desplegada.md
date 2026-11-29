# PT-17 · la puerta 2 (L1 y L5) en producción (24-11-2026)

Autor: lead.

**Base:**
- la especificación (evidencia 12, con las desviaciones del lead anotadas en §1.3 y §1.4);
- la revisión de seguridad anticipada (14) y la revisión final (15);
- la Enmienda A4-9 del contrato H5, subida con este despliegue.

## Qué se desplegó
| Commit | Qué |
|---|---|
| `523b1688` | L5 · compilador 8, con los textos aprobados por el propietario (H0) |
| `5f9a5967` | merge de `main` (la puerta 1) sin rebase |
| `e698cb8b` | L1 · la lista la compone Laravel (`{{LISTA_DE_PLANES}}`), las correcciones de seguridad y la prueba de 111 borradores |
| `e750dd2c` | las condiciones de la revisión final, cerradas antes del despliegue (I1-a acotado, I1-b, I1-c, I2, I3 y las menores 1 y 2), y la Enmienda A4-9 |

## Antes de subir [C]
- **Pruebas dirigidas del lead**, sobre el árbol final: `UltronListaDelServidorTest` 51, `UltronPlansOverviewComposeTest` 88, `UltronListTurnShapesTest` 6, `UltronCheckCommitParityTest` 58, `StudioLabEngineCheckParityTest` 80 y `UltronReplyFitterTest` 28. Todas OK.
- **La prueba de 111 borradores cae con dos mutantes:** el laboratorio sin la lista del servidor y la lista colocada dos veces. Los dos ficheros se restauraron con la misma huella.
- **Baterías del implementador**, después de la última corrección y de una en una:
  - Marketing + UltronStudio: 11 152 pruebas, 1 roja (la puerta de diff);
  - compilador y prompts: 1 706, 0 rojas;
  - paridad, Legacy y base: 1 271, 0 rojas.
- **I1-a acotado:** de 10 frases corrientes, ninguna salta por la regla nueva. Solo salta «de élite», que ya saltaba antes porque Élite está en la lista.

## Subida y despliegue [C]
- **Push** `20cd3647..e750dd2c` → `main`, avance rápido; `main` no se había movido.
- **`OutreachIsolationTest` con la puerta 2 en `main`:** OK (5 pruebas, 2 624 aserciones).
- **E.1** (`hotfix-backend.sh`, de 23:10:43 a 23:11:23 UTC, sin elegir ventana):
  - `20cd364` → `e750dd2`, 70 ficheros, 0 en rutas que E.1 veta;
  - la constante de llamadas, abierta y sin cambios; la de envíos, cerrada → cerrada;
  - workers 14 → 14; 401; `production.ERROR` 3272 → 3272;
  - resultado: **«CORRECCIÓN DESPLEGADA SIN DESVÍOS»**;
  - vuelta atrás: `git checkout -q --detach 20cd364` y `queue:restart`.

## Después del despliegue (23:12 UTC) [C]
- **Código servido:** `e750dd2c`, con `UltronPromptCompiler::VERSION = 8`, `StudioLabEngineFlow::COMPILER = 8` e `INSERT_WITHOUT_SLOT = true`. Leído con `grep` en el servidor, sin ejecutar nada.
- **Monitor del H7 en seco:**
  - `publication` OK: llave del motor canary, `applied`, cabeza 5 verifica;
  - `integrations` OK;
  - `queues` OK (7 carriles);
  - `prompts` OK: 0 turnos de la canaria, `legacy_drift` 0 y `mismatch` 0.
- **Errores:** 0 `production.ERROR` y 0 tareas fallidas desde las 23:10. 14 workers RUNNING.
- **La voz sigue igual:** constante abierta, salientes no, `canary:ok` y el freno #9 echado. La publicación de Sofía, intacta: ni `Voice` ni `Telephony` cambian.
- **La canaria de WhatsApp sigue por Legacy** [D, por construcción]: la v3 está firmada con el compilador 4 y el código es el 8, así que `decide` ofrece Legacy (`compiler_changed`, `UltronPromptOffer.php`). El monitor no ve deriva. No se ejecutó la sonda de la oferta, para no arriesgar un ERROR en producción por una sonda.

## Copias de trabajo
Se quita `_worktrees/pt17-puerta2-c8` (limpia; sus commits están en `main`). La rama se conserva.

## Siguiente: la v5 (especificación §3.6)
- **H1 y H2:** los hace la cuenta técnica 32, después de comprobar en solo lectura que su borrador da el contenido `24b29173`.
- **H3:** la aprobación, de la cuenta 27 o la 38.
- **H4:** la autorización del gasto, del propietario.
- **H5:** la medición, con el kit ya preparado para el compilador 8.
