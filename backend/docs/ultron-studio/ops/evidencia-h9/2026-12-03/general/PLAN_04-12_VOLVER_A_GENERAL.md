# 04-12-2026 · Volver a General (desde la pausa del 03-12)

## Estado al pausar (03-12 17:47 UTC, solo lectura)

- **Modo:** `off` (pausado a las 17:44:19). La **aprobación del General se conserva**: `general_activated_at` = 15:42:25, `mode_general/approved`.
- **Studio:** `5c6acd6c` PUBLISHED, íntegra, cabeza seq 10 con firma válida; paquete `863bc1f6`. 0 respuestas automáticas desde la pausa.
- **Lista previa: 10/11.** `no_serious_incidents` falla por **2 incidentes**:
  - **#11 `publication_drift`** (alto): lo abre el monitor del H7 en cada pasada (:00 y :30) por la deriva `governance.canaryOnly`, que es propia del General. Es un falso positivo del monitor.
  - **#12 `voice_brake`** (alto): freno `guard_violation` de la llamada de Sofía del 03-12.
  - El #9 (`cost_cap` de voz) queda aparte por diseño.
- **Respuesta real durante el General:** 1, a las 17:29:16 en la conversación #1028 («para averiguar los planes» → pregunta por el objetivo, de usted). Correcta.
- **Pendiente humano:** un entrante sin atender, el #9775 (17:44:55) de la conversación #796.

## Preparado en local, sin commit ni despliegue (verificado por el lead el 03-12 a las 18:30 UTC)

**Corrección del monitor** · `_worktrees/monitor-deriva-general` · rama `fix/monitor-deriva-general`, sobre 22f655d5.

- **Qué cambia:** solo `MonitorCommand.php`. Si la deriva es EXACTAMENTE `{governance.canaryOnly, true, false}` y el General sigue en vigor (lo vuelve a leer el propio motor, con lectura disponible y `false`), la publicación cuadra. La salida lo dice: «deriva esperada del General: governance.canaryOnly».
- **Qué sigue alarmando:** cualquier otra deriva, la de `canaryOnly` sin el General y cualquier lectura caída.
- **Qué no se toca:** las puertas de publicar y promover, `drift()`, `GeneralReadiness` y `StudioCanaryEvidence`.
- **Pruebas:** 12 en verde (271 aserciones) con el cambio. Sobre 22f655d5 fallan 8 de 12: el fallo de producción queda reproducido.
- **Enmienda:** borrador en `NOTA_ENMIENDA.md` (A4-28/L9-144).

**Opción B de voz** · `_worktrees/voz-amd-canario` · rama `fix/voz-amd-canario`, sobre 22f655d5.

- **Qué cambia:** solo las salientes al registro canario dejan de pedir la detección de contestador. 3 ficheros y 3 líneas de lógica; el resto de destinos, idénticos.
- **Pruebas:** 33 en verde con el cambio; sobre 22f655d5 fallan las 2 nuevas.
- **Enmienda:** borrador de la del contrato H8 (P-10 y E1-8) en `NOTA_ENMIENDA.md`.

## Reanudar: lo que exige el código

`OperationsState::changeMode(general)` pide:

- **una persona** con `ultron.mode_general`;
- el General ya aprobado: sí, se conserva;
- la **lista previa en verde**.

**No** hace falta otra aprobación a cuatro ojos.

## Pasos y aprobaciones (en este orden)

| # | Paso | Quién | Aprobación |
|---|---|---|---|
| 1 | Desplegar la corrección del monitor, preparada y probada en `_worktrees/monitor-deriva-general` (rama `fix/monitor-deriva-general`). Con la enmienda A4-28/L9-144, por E.1, en una ventana segura. Sin ella, el #11 se reabre en cada pasada y no se puede cerrar con evidencia | Lead | **Literal de despliegue** (como IM-OC-1B) |
| 2 | Comprobar que el monitor en seco dice «publication: cuadra (deriva esperada del General)» | Lead (solo lectura) | — |
| 3 | Soltar el freno de voz #3 `guard_violation`. Su causa está entendida: el aviso se cortó por la caída de la llamada. Va dentro de AUT-VOZ-3D o aparte. Las salientes siguen apagadas, así que no permite llamadas | Propietario (#27, CRM → Studio → Voz → Estado) | AUT-VOZ-3D o una nota aparte |
| 4 | Cerrar #11 y #12 con evidencia: guion `general-20261202/incidentes/resolver-incidentes.php` adaptado. Falla cerrado y comprueba en vivo; primero `SOLO_COMPROBAR` | Lead, firmando como `lead:orden-del-propietario` | **Orden expresa** de cerrar #11 y #12 |
| 5 | Lista previa en **11/11** | Lead (solo lectura) | — |
| 6 | **Reanudar:** Operación → modo **General** | Propietario (#27) | La suya, en el acto |
| 7 | Supervisión de 15 min, solo lectura, con la sonda de estabilidad. Sin repetir pruebas cerradas | Lead | — |

**Si no se autoriza el despliegue del paso 1:** el #11 no se puede cerrar con el guion, porque su condición sigue en vivo. Quedaría cerrarlo «a mano» sin evidencia y reanudar antes de la siguiente pasada. Se volvería a abrir en la pasada siguiente, sin afectar al servicio, pero bloquearía las próximas reanudaciones. **No lo recomiendo.**

**Sigue pendiente, sin bloquear la reanudación:** M-0, regularizar la aprobación del 03-12 (operación delegada en #39). Por ejemplo, que el titular de #39 la ratifique por escrito.

**Orden con Sofía:** reanudar el General **antes** de la prueba de voz. Si la llamada de mañana vuelve a echar un `guard_violation`, se abriría otro incidente que pondría la lista en rojo, aunque eso no detiene un General que ya esté activo.
