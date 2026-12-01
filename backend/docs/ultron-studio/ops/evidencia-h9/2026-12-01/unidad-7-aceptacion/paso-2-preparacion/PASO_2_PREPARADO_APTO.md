# Unidad 7 · PASO 2 preparado y verificado · APTO para autorizar el despliegue · 01-12-2026, 03:45 UTC (30-11, 22:45 en Bogotá)

Autor: lead, sin agentes. Hecho con la autorización del propietario: «Autorizo continuar con la preparación del PASO 2: 1. Crear el commit 4 […] 6. Verificar las huellas, los archivos y las ocho condiciones de seguridad […] No ejecutes todavía el despliegue del PASO 2 ni modifiques producción».

**Producción no se ha tocado.** A las 03:42 UTC sirve `fb7d5a8d` (`N1`, el paso 1), la caché de rutas tiene 0 menciones del limitador y el guion del servidor sigue siendo `db4bc1f5…`. Procedimiento del despliegue: `PROCEDIMIENTO_DESPLIEGUE_PASO_2.md` (en esta carpeta).

## Veredicto

| Alcance | Veredicto |
|---|---|
| Commit 4, integración en `main` y kit en la rama de documentación | **HECHO y verificado** |
| **Despliegue del paso 2** | **APTO para autorizar.** De las ocho condiciones, cumplidas: 2 y 3; preparada: 8; la 5, hoy en orden y se comprueba otra vez justo antes; pendientes: la 1 (su autorización) y la 4, 6 y 7, que solo se pueden cumplir el día del despliegue |
| Activación general | **NO APTO**, fuera de la unidad 7. Sin cambios: el motor solo entrega la versión del Studio a una conversación |

## Lo hecho, con sus hashes

| # | Paso autorizado | Resultado |
|---|---|---|
| 1 | Commit 4 con la enmienda A4-18 | `ca716d101bbe7b01f197ad940d0c2d0739760d33` en `cierre/u7-sobre-c9`, padre `95264a73`, 12 rutas. Los 6 ficheros son los revisados (`9e2bdc40`, `62e6e278`, `b3854594`, `efba9218`, `da787769` con el guion `7a2fc9e3…`, `749feaff`), y además van el runbook (`runbook.parche` `4a8e281f…`) y `fuera-de-docs.txt`. A4-18 `U7-CUPO-AI-CHECK-1` y fila L9-134; registro `AUTHORIZED_INTEGRATION_NO_DEPLOY` con 6 vinculaciones contra `fb7d5a8d` (canon `246a6ab5…`); sello 3 de 3. |
| 2 | Batería completa sobre el commit real | Ronda 8 (`integracion/ronda-8-commit-4/`, 03:06–03:36 UTC): **22 597 pruebas**. <ul><li>Unit: 10 043, OK.</li><li>Marketing: 3 730, OK (son 3 más que en la ronda 7: las del commit 4).</li><li>UltronStudio: 1 859, con **un rojo esperado**, la puerta de diff del H9, que nombra solo `config/automation.php` y `routes/marketing.php` porque `main` aún no tenía el commit.</li><li>Resto de Feature: 6 965, OK.</li></ul> 0 errores, 0 pruebas dudosas y 0 avisos de memoria. |
| 3 | Integración en `main` sin forzar y subida | Merge **`N2` = `eafe5ab1a5ca486e48d67f454a54514034d84623`**: padres `fb7d5a8d` y `ca716d10`; su árbol es el del commit 4, igual que la fusión real calculada en seco. Subidas, cada una en su orden y por avance rápido: rama `95264a73..ca716d10` y `main` `fb7d5a8d..eafe5ab1`. |
| 4 | Guardas después de integrar | **OK, 172 pruebas** (17 guardas estáticas, rutas de plantillas de Meta y «secreto antes del cupo»): la puerta del H9, vacía (`integracion/commits-reales-paso-2/`). |
| 5 | Commit de documentación del kit final | `ee847434077efd3c359d331cecf885b418f04c6e` en `feat/ultron-studio-h9` (`40f651f6..ee847434`): 9 rutas, el parche final `9207a34f…` aplicado tal cual. Lleva la carpeta temporal con `mktemp -d` (NB-4), la vuelta atrás encadenada (N-3), la nota N-2 y el validador `c4439e7a…`. Cada fichero, igual al kit revisado. Las 13 capturas sin seguimiento quedaron fuera. |

## 6 · Huellas y ficheros

- **Validador del kit en modo `validar`** sobre `N1..N2` (`validar/`): **«DECLARACIONES DEL PASO 2: EN VERDE», código 0**.
  - `N2` avanza sin reescribir sobre `N1`, y `N1` lleva exactamente las 13 rutas del paso 1.
  - El limitador `fc7829c6` es idéntico en `N1` y `N2`.
  - `N1..N2`: 12 ficheros, 8 de ellos de documentación; fuera de `docs/`, los 4 del paso 2, con los blobs de `a994b050`.
  - Guion `7a2fc9e3…`.
  - Declaraciones: `config.txt` = `marketing_ai_check=60`; `rutas.txt` vacío; `sin-filas.txt` = `voice_calls status requested,ambiguous,dialing,active`, que son los estados `VoiceCall::LIVE`.
- **Las 13 rutas del paso 1**, iguales en `N1` y en el commit 4 y con las huellas del veredicto.
- **Llamadas y envíos:** `VoiceCallPolicy.php` y `OutreachSendGate.php` no cambian.
- **Hoja de comprobación** sin cambios desde su revisión (`de8e1c2d…`).
- **Producción (solo lectura, 03:11 UTC)**, en el estado que el paso 2 exige:
  - la clave `marketing_ai_check` y su variable, ausentes;
  - `ai/check` en el cubo común (`throttle:internal-marketing-ai`);
  - limitador registrado, 60 por 60 s;
  - 1 052 rutas y compilador 9;
  - `CALLS true · SENDS false`;
  - 0 llamadas vivas, 0 trabajos en la cola `voice` y freno **ECHADO**.

## Las ocho condiciones de seguridad (revisión final de seguridad, 30-11, §D)

| # | Condición | Estado |
|---|---|---|
| 1 | Autorización expresa del paso 2, que cubra que el lanzador sustituya `/root/deploy-cierre-lote.sh` | **Pendiente: es suya** |
| 2 | `reviewer` sobre el guion `7a2fc9e3…` y sobre el kit `9207a34f…`, el runbook `4a8e281f…` y la hoja `de8e1c2d…` | **Cumplida.** El guion se revisó el 30-11. El kit y el runbook, en la revisión final 3 («paso 2 apto en corrección»). La hoja no ha cambiado. Seguridad revisó las mismas huellas: apto con condiciones, 0 bloqueantes |
| 3 | `N1` = las 13 rutas, `validar` = 0, batería en verde en `N2`, paso 1 desplegado y verificado, sin bloqueantes de `reviewer` | **Cumplida.** `validar` = 0. Batería sobre el árbol de `N2`: su único rojo se calmó al integrar (guardas, 172 OK). Paso 1 desplegado (02:32 UTC), verificado y con la regresión de #991 aceptada. Veredicto APTO sin bloqueantes |
| 4 | `u7-previas.sh` en verde menos de 60 minutos antes | Pendiente: el día del despliegue |
| 5 | Freno de voz echado, 0 llamadas vivas, cola `voice` vacía y nunca a la vez que la llamada de Sofía | **En orden hoy** (03:11 UTC). Se comprueba otra vez justo antes (NB-6). No hay ninguna llamada de Sofía programada ni autorizada |
| 6 | La conversación de prueba en silencio desde un minuto antes | Pendiente: usted no escribe durante el despliegue |
| 7 | `--solo-comprobar` = 0 en el servidor, en tmux y en ventana | Pendiente: lo ejecuta el lanzador antes de desplegar |
| 8 | Vuelta atrás siempre del paso 2 antes que del paso 1, con la orden encadenada | **Preparada**, en el kit confirmado y en el procedimiento: `N1` con 8 cifras (NB-9) y espera de OPcache antes de volver el paso 1 (NB-10) |

## Lo que no se hizo (fuera de esta autorización)

- No se tocó producción, n8n, Sofía Voice ni la configuración de llamadas.
- No se incluyeron los 11 ficheros históricos de la unidad: siguen pendientes de un commit de documentación propio.
- Siguen abiertos la rotación de la clave de OpenAI del laboratorio (pospuesta), los incidentes de IRON GUARD y los 4 trabajos fallidos antiguos (0 nuevos).

## Avance

Global 74,5 % · Apartado 4: 90,0 %, sin cambios. Con el paso 2 desplegado y verificado: 74,7 % · 90,8 %. Con su aceptación de la unidad 7, como máximo 74,9 % · 92,0 %.
