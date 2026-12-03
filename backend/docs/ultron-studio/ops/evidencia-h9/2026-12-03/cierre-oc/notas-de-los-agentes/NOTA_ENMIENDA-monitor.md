# BORRADOR · Enmienda A4-28 / L9-144 (monitor del H7 y deriva esperada del General)

> **Borrador para el lead. No es texto final.** Faltan el literal de autorización del propietario, la revisión
> independiente y la batería completa. **No se ha generado** el manifiesto ni el sello: dependen del literal.
> Rama `fix/monitor-deriva-general` sobre `22f655d5` (= `origin/main`, comprobado el 03-12-2026 a las 18:24 UTC),
> **sin commit**.
>
> **Corrección a lo previsto:** la puerta de diff del H9 (`OutreachIsolationTest::test_la_puerta_de_diff…`) **NO** se
> pone en rojo con este cambio. `app/Console/Commands/UltronStudio/MonitorCommand.php` no está en `DIFF_GATE`
> (`OutreachIsolationTest.php:160-165`). Ejecutada en el árbol: 1/1 en verde. La enmienda la pide el gobierno del H9
> (cada cambio de producción con la autorización del propietario), no la puerta.

---

## 1. Texto propuesto para `backend/docs/ultron-studio/ULTRON_STUDIO_H5_CONTRACT.md` (al final, tras A4-27)

## Enmienda A4-28 · El monitor del H7 y la deriva esperada del General (03-12-2026)

**Identificador:** `MONITOR-DERIVA-GENERAL-1`.
**Estado:** `‹PENDIENTE: AUTHORIZED_INTEGRATION_AND_DEPLOY cuando exista el literal›`.
**Autoridad:** `‹literal completo del propietario, con fecha y hora UTC›`, con sus literales completos en el
[registro autorizado](plans/informes-h9/monitor-deriva-general-1-manifiesto-autorizado.json).

| Registro | Alcance y condición |
|---|---|
| A428-1 | **Qué entra:** `fix/monitor-deriva-general` (`‹commit›`) sobre `22f655d5`, que es lo que sirve producción y es `origin/main`. |
| A428-2 | **Ficheros:** uno de aplicación, fuera de la zona del H9: `app/Console/Commands/UltronStudio/MonitorCommand.php`. Prueba ampliada: `tests/Feature/UltronStudio/UltronStudioMonitorDriftAndFailuresH7Test.php`, con 8 pruebas nuevas. Ninguna prueba existente cambia. La puerta de diff del H9 sigue vacía. |
| A428-3 | **Causa.** El General se aprobó el 03-12-2026 a las 15:42:25 UTC (aprobación `6bebb588`). Desde entonces el motor lee `governance.canaryOnly = false` (`StudioEngineReadings.php:199-204`: `! UltronScope::generalActive()`, que es `scope = general` con `general_activated_at`, `UltronScope.php:395-398`). La versión publicada `5c6acd6c` declara `true`. La deriva del servicio es `[{"param":"governance.canaryOnly","declared":true,"engine":false}]`: la documentada del General (RUNBOOK_MODO_GENERAL §1). El monitor (`ultron-studio:monitor`, a :00 y :30) la trataba como cualquier deriva: imprimía «publication: NO CUADRA (drift)», salía con 1 (el programador deja un ERROR) y abría el #11 `publication_drift` (alto). Con eso, `no_serious_incidents` queda en rojo y la lista previa en 10/11: no se puede reanudar el General ni volver a pedirlo. La pausa no lo arregla. `mode off` solo pone `paused` y conserva `scope = general` y `general_activated_at` (`OperationsState.php:131-135`), y la lectura no mira la pausa. |
| A428-4 | **Qué cambia (solo en el monitor):** la comprobación `publication` da la deriva por cuadrada cuando se cumplen dos condiciones. (1) Es exactamente esa entrada, sola. (2) El General sigue en vigor al decidir, con el criterio del motor releído por su lector: `governance.canaryOnly` disponible y `false`. La pausa y el freno no retiran el General; bajar a Canarios, a mano o por la guarda, sí. Entonces sale con 0 y lo deja escrito: la nota «deriva esperada del General: governance.canaryOnly» en texto, `expectedDrift` en JSON y `expected_drift` en la línea `ultron_studio.monitor` del registro. `driftParams` sigue nombrando la deriva. |
| A428-5 | **Qué NO cambia:** `StudioPublications::drift()` y `state()`. Las puertas de publicar y promover (`publishRefusal`, `promoteGated`, `promoteStateRefusal`, `promoteEvidenceRefusal`): con el General, publicar sigue dando 409 `engine_value_mismatch` y promover sigue parado por la deriva. `StudioCanaryEvidence` y `GeneralReadiness`. `publication-check`, que sigue saliendo con 1: es la verdad entera para quien opere. Las demás comprobaciones del monitor, el motor, n8n, el modo, el freno y la versión `5c6acd6c`. El monitor sigue sin cerrar incidentes: el #11 lo resuelve una persona con nota. |
| A428-6 | **Sigue alarmando (falla cerrado):** (a) cualquier otro parámetro en la deriva, aunque venga junto al de `canaryOnly`; la evidencia lleva la deriva entera. (b) La deriva de `canaryOnly` sin el General en vigor: una versión que declara `false` con el motor en Canarios, o una bajada a Canarios entre la lectura de la deriva y la confirmación. (c) Una lectura caída (`engine: null`), también si al confirmar el General vuelve a leerse en vigor, y una confirmación que no se puede leer. |
| A428-7 | **Pruebas, todas en local.** `UltronStudioMonitorDriftAndFailuresH7Test` 12/12 (8 nuevas), en SQLite y en PostgreSQL 14. Sobre `22f655d5`, las 8 nuevas en rojo: las 2 del caso corregido por el código de salida (1 en vez de 0, el fallo de producción reproducido con el General activo y en pausa) y las 6 que fijan lo que sigue alarmando solo en su última aserción (`expectedDrift`, el campo nuevo; la alarma ya pasaba). Seis mutantes del arreglo, todos muertos: subconjunto, sin confirmar el General, solo el nombre, la pausa retira el General, sin la nota y sin la traza en el registro. Suites relacionadas: monitor 34/34; publicación, promoción y deriva (19 ficheros) 645, con 46 omitidas que ya lo estaban (solo PostgreSQL); `UltronOperationsApiTest` 21/21, `UltronOperationsApprovalsTest` 19/19, `UltronGeneralModeEndToEndTest` 9/9. Guardas estáticas (17 ficheros) más `StudioPlainTextInvisiblesTest` y `UltronStudioLabNoEngineEffectsTest`: 168/168, con la puerta de diff del H9 en verde. Batería completa: `‹PENDIENTE›`. |
| A428-8 | **Revisión independiente:** `‹PENDIENTE›`. |
| A428-9 | **Riesgo residual (documentado):** (1) la excepción vive en el monitor y no en `publication-check`: quien lo ejecute a mano con el General verá «NO cuadra», que es cierto (es lo que bloquea publicar y promover). La prueba de paridad del monitor no cubre el General; la divergencia queda fijada en la prueba nueva. (2) Solo cuando la deriva es exactamente la del General, el monitor relee una vez más la fila de ajustes por pasada; es la misma consulta que hace el motor en cada turno. (3) Con el General en vigor, la deriva de `canaryOnly` deja de alertar por el monitor. Un General activado sin querer lo delatan el Centro de Operaciones (cuatro ojos, auditoría, eventos), no el monitor. (4) El #11 sigue abierto hasta que una persona lo resuelva. |
| A428-10 | **Despliegue:** por E.1 (`hotfix-backend.sh` `cc00d2df…`). Lista permitida: el comando, la prueba y los documentos de esta enmienda; sin migraciones, rutas ni configuración. Fuera de :00 y :30 (de :01 a :25 o de :31 a :55) y de las oleadas de 18:30, 19:00 y 20:00 UTC. Antes y después, en solo lectura: `php artisan ultron-studio:monitor --check=publication --dry-run` (antes «NO CUADRA» y 1; después «OK · deriva esperada del General: governance.canaryOnly» y 0). Después: la siguiente pasada programada sin ERROR ni ocurrencia nueva en el #11; una persona resuelve el #11 con nota y se comprueba la lista previa en 11/11. Vuelta atrás por E.1 a `22f655d5`. |
| A428-11 | **No concede:** reanudar el General, cambiar la versión `5c6acd6c`, publicar o promover, tocar las puertas, la evidencia del canario ni la lista previa, ni cerrar el #11 sin nota. |

**Sello:** [sumas de los documentos](plans/informes-h9/monitor-deriva-general-1-enmienda.sha256).

---

## 2. Fila propuesta para `backend/docs/ultron-studio/ULTRON_STUDIO_H9_CONTRACT.md` (tabla «Decisiones del lead», tras L9-143)

```
| L9-144 | Propietario, el monitor del H7 y la deriva esperada del General (A4-28): «‹LITERAL PENDIENTE›» (03-12-2026, ‹hh:mm› UTC). Literales completos en `monitor-deriva-general-1-manifiesto-autorizado.json` |
```

---

## 3. Pendiente (no generado aquí)

- **Manifiesto:** `backend/docs/ultron-studio/plans/informes-h9/monitor-deriva-general-1-manifiesto-autorizado.json`, con el literal completo del propietario.
- **Sello:** `backend/docs/ultron-studio/plans/informes-h9/monitor-deriva-general-1-enmienda.sha256`, con las sumas de los documentos, una vez fijado el texto.
- **Opcional (decide el lead):** una línea en `backend/docs/ultron-studio/ops/RUNBOOK_MODO_GENERAL.md` §1, tras «Para cambiar la versión hay que bajar a Canarios.»: «El monitor del H7 la da por esperada (`publication: OK · deriva esperada del General: governance.canaryOnly`, salida 0); cualquier otra deriva, o esta sin el General en vigor, sigue abriendo `publication_drift`.»
