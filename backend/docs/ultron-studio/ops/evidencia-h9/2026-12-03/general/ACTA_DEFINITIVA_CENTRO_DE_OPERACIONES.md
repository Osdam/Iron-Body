# ULTRON STUDIO · Acta definitiva del Centro de Operaciones

**Fecha:** 03-12-2026. **Redacta:** el lead (Claude), con evidencia en solo lectura salvo las escrituras que se citan, todas autorizadas.
**Base:** el [acta de cierre definitivo del General](ACTA_CIERRE_DEFINITIVO_ULTRON_STUDIO.md) (activación 15:42:25 UTC, supervisión 15:42–15:57, pausa 17:44:19). Esta acta cierra lo que aquella dejó abierto para el Centro de Operaciones: M-13 (el monitor), los incidentes #11 y #12, la lista previa y la reanudación del General, y la regularización de los cuatro ojos (M-0).
**Autoridad:** los mensajes del propietario del 03-12-2026 (≈18:45 y ≈18:58 UTC) y sus cuatro respuestas (≈19:20 UTC), copiados literalmente en `../oc-cierre-20261203/literal-autorizacion.txt`.

**Estado del acta: DEFINITIVA EN LO TÉCNICO.** Condiciones técnicas 1 a 12 cumplidas. El propietario confirmó el cierre técnico satisfactorio el 03-12-2026, hacia las 21:10 UTC: «Confirmo el cierre TÉCNICO satisfactorio: General activo, monitor corregido, 11/11 requisitos, supervisión de 15 minutos aprobada y versión íntegra».

**Queda PENDIENTE un punto ADMINISTRATIVO, no técnico: la condición 13 (M-0, los cuatro ojos).** No se declara cumplida una aprobación independiente que no ocurrió (§2).

El General estuvo activo de las 20:40:04 a las 21:11:04 UTC (supervisión de 15 minutos aprobada). **A las 21:11:04 UTC la cuenta #27 lo puso en pausa** (modo `off`, evento 14), con el motivo «listo ya trabajo lo que era». La aprobación `6bebb588` se conserva y la lista previa sigue en 11/11 (21:19 UTC). Se reanuda desde el CRM (Operación → Modo → General) con la autorización de una persona con `ultron.mode_general`. Sofía Voice queda desplegada, verificada y con su freno `cost_cap` echado hasta AUT-VOZ-3D (04-12-2026).

**Conversaciones que esperan a una persona** (ULTRON no responde en ellas, por las reglas de atención humana o porque entraron en pausa): #796, #655 y #1031 (entrantes durante la pausa) y #113 y #263 (revisión del personal pendiente).

## 1. Condiciones de aceptación

| # | Condición | Resultado | Evidencia |
|---|---|---|---|
| 1 | Enmiendas aprobadas formalmente (A4-28/L9-144 y Enmienda 23 del H8) | ✅ «Apruebo las dos (Recomendado)», ≈19:20 UTC | `literal-autorizacion.txt` [3]; manifiestos en `plans/informes-h9` y `plans/informes-h8` |
| 2 | Revisión independiente sin bloqueantes | ✅ Las dos: APTO CON OBSERVACIONES, ninguna bloqueante; observaciones incorporadas a las enmiendas | A428-8, E23-5 |
| 3 | Batería y guardas | ✅ 22 959 pruebas; único rojo, de tiempo bajo carga (`UltronStudioHardeningTest`, 153,6 ms frente a 150), que aislado pasa 3 de 3. Guardas 150/150; pruebas cambiadas 45/45 | `bateria-integracion-*.txt`, `bateria-hardening-aislada.txt`, `2-guardas.txt`, `3-pruebas-cambiadas.txt` |
| 4 | Despliegue controlado por E.1 | ✅ `b00d21d1` desplegado **sin desvíos** a las 19:44 UTC: 14→14 workers, 0 ERROR nuevos en la ventana estricta, caché de rutas igual, Centro de Operaciones y línea del General sin cambios. Vía E.1 aprobada (P2): exclusión estrecha del ERROR del monitor en la comprobación previa (4 líneas, todas con la firma exacta; 0 otras) | `4-solo-comprobar.txt`, `5-despliegue-lanzador.txt` |
| 5 | El monitor deja de tratar el General como deriva indebida | ✅ En seco con el código servido: «publication: OK · deriva esperada del General: governance.canaryOnly … El Studio cuadra», código 0 (antes «NO CUADRA», 1). **Pasada programada de las 20:00:56** (la primera tras el despliegue): el programador la registra («Running … ultron-studio:monitor 414.60ms DONE»); a diferencia de las de 19:00:57 y 19:30:06, **no dejó** ni el ERROR «failed with exit code [1]» ni el WARNING `ultron_studio.monitor`, y el #11 no sumó ocurrencia (8, la última a las 19:30:07). En producción el nivel de registro es `warning`, así que una pasada correcta (que registra en `info`) no deja línea | `6-monitor-en-seco-despues.txt`, `9-pasada-2000.txt`, `storage/logs/schedule.log` |
| 6 | …y sigue detectando desviaciones reales | ✅ Por prueba: cualquier otro parámetro, `canaryOnly` sin el General, una lectura caída o una confirmación ilegible siguen abriendo `publication_drift` (6 pruebas y 6 mutantes muertos); las puertas de publicar y promover no cambian | A428-6, A428-7 |
| 7 | Sofía: corrección desplegada y verificada sin llamar ni soltar sus frenos por ella | ✅ Con el código servido, el cuerpo al canario sale sin detección de contestador y el de otro destino con ella; el resto, idéntico: «ENMIENDA 23 SERVIDA». Worker de la voz reiniciado a las 19:44:11. Tope por llamada 300 s; salientes apagadas, cupo 0 | `7-voz-cuerpo-despues.txt` |
| 8 | Incidentes #11 y #12 resueltos correctamente | ✅ Guion de cierre que falla cerrado (`resolver-incidentes-11-12.php`: fila exacta, condición comprobada EN VIVO, una transacción por incidente, solo cambian estado/resolución), primero en `SOLO_COMPROBAR`; firmante `lead:orden-del-propietario-2026-12-03`, con la nota y la evidencia en cada uno. **#12** (freno de voz `guard_violation` `c95bed5b`), 19:55:18 UTC: el propietario soltó ese freno desde #27 a las 19:54:32, por su decisión P3; comprobado: suelto, ningún otro `guard_violation` abierto, salientes apagadas y cupo 0. **#11** (`publication_drift`), 20:03:43 UTC: comprobado el monitor en seco con código 0, sin problemas y `expectedDrift = [governance.canaryOnly]`, tras la primera pasada limpia | `13-` a `16-resolver-*.txt` |
| 9 | Lista previa completa (11/11) sin desactivar protecciones | ✅ **11/11, `READY=true`** (20:03 UTC). El #9 (freno `cost_cap` de la voz, del 03-12) sigue abierto y la lista lo deja aparte por diseño. El freno `cost_cap` de la voz sigue echado, las salientes apagadas, el cupo a 0 y el monitor alarmando ante cualquier deriva real: no se desactivó ninguna protección | `17-lista-previa-tras-incidentes.txt` |
| 10 | General reanudado desde el CRM con las autorizaciones exigidas | ✅ **Reanudado por #27 a las 20:40:04 UTC** (evento 13 `mode.changed`), con la lista previa en 11/11 y la aprobación `6bebb588` conservada: lo que exige `OperationsState::changeMode(general)` (una persona con `ultron.mode_general`; sin nueva aprobación a cuatro ojos). T0 (20:40:19): modo efectivo `general`, pausa quitada, `operations_version` 9, presupuesto 30/200, freno de ULTRON suelto, 0 errores | `18-supervision-T0.txt`, `20-eventos-reanudacion.txt` |
| 11 | Supervisión de 15 minutos | ✅ T0 20:40:19, T+5 20:45:14, T+10 20:50:12 y T+15 20:55:10, contando desde la reanudación. En las cuatro: modo efectivo `general`, sin pausa, freno de ULTRON suelto, 0 frenos echados, medidas de bajada a 0 (turnos mudos 0), 0 ERROR, 0 5xx, 0 429, 0 trabajos fallidos y colas vacías. **Entrantes:** 6 en 3 conversaciones (#1035, #113, #263); **ULTRON no respondió a ninguno y estaba bien**: el motor dejó su motivo (`ultron.event.skipped` en el registro del canal) y todos son reglas de atención humana: `recent_human_intervention` (#1035, saliente humano a las 20:29) y `staff_review_pending` (#113 y #263, revisión del personal pendiente). G-1: 0 salientes de ULTRON en conversaciones con atención humana. La sonda tuvo un fallo de lectura propio en su bloque [8] a T+15 (25P02 en su transacción de solo lectura; no dejó ERROR en producción); el freno de ULTRON lo cubren su bloque [1] y la lista previa de las 21:01 | `18-supervision-T0.txt`, `21-supervision-T5/T10/T15.txt`, `23-motivos-abstencion.txt` |
| 12 | Estabilidad: WhatsApp, API, workers, versión y paquete | ✅ **WhatsApp:** los entrantes llegan, se guardan y se enrutan (`meta.message.saved`/`routed` en el registro del canal) con normalidad antes y después. **API:** 0 respuestas 5xx desde la reanudación (y desde el despliegue). **Workers:** 14 de 14 en marcha. **Versión:** `5c6acd6c` PUBLISHED, íntegra, cabeza 10 con firma válida, sin cambios. **Paquete:** `863bc1f6`; la comprobación `prompts` del monitor salió bien en las pasadas de 20:00, 20:30 y 21:00 (sin WARNING) y el último turno de ULTRON (17:29:16, #1028) va sellado con `5c6acd6c` y `863bc1f6`; tras la reanudación no hubo turno admitido que sellar. **Pasada del monitor de las 21:00:10 con el General activo:** sin ERROR ni WARNING; #11 sigue resuelto; lista previa 11/11 (21:01) | `21-supervision-*.txt`, `22-pasada-2100-general-activo.txt`, `11-sello-turnos-general-tarde.txt` |
| 13 | Cuatro ojos documentados fielmente y regularizados | ⚠️ **Documentado fielmente. La regularización queda PENDIENTE ADMINISTRATIVA.** Según la declaración del propietario, Óscar dio su autorización personalmente y de forma verbal. **No hubo aprobación independiente:** la operación de #39 la ejecutó el propietario. No existe ratificación escrita. No se declara cumplida | §2 y `../oc-cierre-20261203/literal-autorizacion.txt` |

## 2. Los cuatro ojos del General (M-0): constancia fiel

- **Lo que registra el sistema:** la solicitud de General la hizo #27 (Super Admin) a las 15:31:48 UTC y la aprobó #39 (Super Admin) a las 15:42:25 UTC (aprobación `6bebb588`). Las dos sesiones, desde el **mismo navegador y la misma red**.
- **Lo que pasó:** la aprobación desde #39 **la ejecutó el propietario**, con autorización expresa de Óscar, titular de #39. **No fue una aprobación independiente** de una segunda persona: una sola persona hizo las dos partes, con el consentimiento de la segunda.
- **Regularización elegida por el propietario (P4, ≈19:20 UTC):** la ratificación escrita de Óscar, citada aquí junto al registro de #39. No cambia nada en el sistema; el registro de #39 no se toca, porque es inmutable.
- **Declaración del propietario (03-12-2026, ≈21:10 UTC), literal:** «La autorización de Óscar fue otorgada personalmente y de forma verbal; registra esa declaración y la operación delegada con transparencia. No declares cumplida una aprobación independiente que no ocurrió y deja el punto administrativo documentado como pendiente, sin reabrir las verificaciones técnicas.»
- **Constancia:**
  - Óscar autorizó **verbalmente y en persona**, según el propietario.
  - **El propietario ejecutó** la aprobación desde #39.
  - **No hubo aprobación independiente** de una segunda persona.
  - **No existe ratificación escrita.**
- **Punto administrativo PENDIENTE (M-0):** regularizar el control de cuatro ojos. Hay dos vías:
  - la ratificación escrita de Óscar;
  - en una próxima activación, una aprobación hecha personalmente por otra persona con credenciales que solo ella conozca.
  
  No afecta al funcionamiento técnico ni reabre las verificaciones.
- **La reanudación de hoy** no exige otra aprobación a cuatro ojos: `OperationsState::changeMode(general)` reanuda con la aprobación conservada, una persona con `ultron.mode_general` y la lista previa en verde. Por eso la regularización de M-0 es documental, no técnica.

## 3. Constancias del lead

- Hacia las 19:56 UTC, una orden del lead ejecutó en producción `php artisan tinker --execute="echo 1;"`, un resto de una orden de consulta. No escribe nada ni dejó ningún ERROR (comprobado: 0 desde las 19:44). Va contra la regla de no usar `tinker` en producción, y queda anotado.
- El fallo de lectura de la sonda de supervisión en su bloque [8] a T+15 fue de la propia sonda (25P02 en su transacción de solo lectura) y no afectó a producción.

## 4. Lo que queda fuera de esta acta

- **Sofía Voice:** la validación funcional (conversación real) es AUT-VOZ-3D, el 04-12-2026 (`../voz-20261203/AUT-VOZ-3D.md`). Hoy no hubo llamadas.
- **Campañas automáticas:** segunda etapa independiente, por decisión del propietario.
- **Pendientes de mantenimiento** del acta del General: M-1 a M-12, sin cambios salvo los que se citan aquí.
