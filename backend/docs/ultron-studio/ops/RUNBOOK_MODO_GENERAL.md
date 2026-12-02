# Runbook · Modo General de ULTRON STUDIO

Versión 1 · 02-12-2026 · lead. Se apoya en el código que sirve producción (API `4be78386`, CRM `0e8b18f`) y en lecturas de
producción en solo lectura del 02-12 (00:07–00:40 UTC). Todas las horas, en UTC salvo que se diga «Bogotá» (UTC−5).

**Qué es y qué no es.** Este runbook deja el modo General *preparado*: dice cómo llegar a la lista previa en verde, cómo
activarlo, operarlo, pausarlo, bajarlo y frenarlo. **No lo activa.** Activarlo es una decisión del propietario con su
aprobación a cuatro ojos, y hoy está además bloqueada por la rotación de la clave de OpenAI (O-U7-3, aplazada por el
propietario).

---

## 1. Cómo funciona (lo mínimo para operarlo)

- **Modos** (`POST /api/admin/ultron/operations/mode`): `off` (ULTRON apagado), `canary` (Canarios: solo las conversaciones
  con plaza), `general` (todas las elegibles). Precedencia: techo → freno → pausa → alcance.
- **En General, una conversación entra** si: no está en relevo, no tiene persona asignada, no tiene revisión pendiente, no
  hubo atención humana en los últimos `human_cooldown_minutes` (1 440), el mensaje es posterior a la activación y de menos
  de `general_recency_minutes` (15), y queda presupuesto (hora y día). Las conversaciones con plaza siguen por su plaza.
- **La lista previa** (`GET general/readiness`, 11 puntos) se exige al pedir, al aprobar y al reanudar. `unknown` nunca
  cuenta como verde.
- **Activar** exige dos personas distintas con la llave `ultron.mode_general` (hoy la tienen 4 Super Admins): una pide con
  el literal `ACTIVAR MODO GENERAL`, otra aprueba. La solicitud caduca a las 24 h y queda vieja si cambian los parámetros.
- **La guarda** (`OperationsGuard`, cada 5 min) baja sola a Canarios y abre un incidente alto si se supera un umbral por
  hora (turnos mudos, envíos bloqueados, errores de entrega, errores de generación, relevos).
- **Con el General activo**, los límites solo se pueden endurecer (aflojar da 409 `general_limits_require_approval`) y el
  Studio **no puede publicar ni promover**: publicar da 409 `engine_value_mismatch`; promover da 409
  `canary_evidence_insufficient` («la evidencia del canario todavía no basta»), aunque la causa real es la deriva de
  `governance.canaryOnly` (probado en la prueba E2E). Para cambiar la versión hay que bajar a Canarios.
- **El presupuesto** cuenta todos los eventos de entrante creados en la hora o el día (`UltronScope::admittedTurnsSince`),
  también los de las conversaciones con plaza y los que luego quedan `skipped`: es una medida conservadora. Las
  conversaciones con plaza no se quedan sin servicio por él (probado).
- **La atención humana** (cortesía, relevo, asignación) ve lo que pasa por el CRM y, con los ecos suscritos en Meta, lo
  que el equipo escribe desde la app WhatsApp Business o WhatsApp Web (§11). Sin esa suscripción, solo el CRM (§12, G-1).

## 2. Preparación (una sola vez, antes de pedir el General)

La secuencia de la preparación, con sus literales y su orden, está en la carpeta de trabajo del lead
(`_checkpoints/general-20261202/FASE_B_AUTORIZACIONES.md`, fuera del repositorio) y en la enmienda A4-25. Resumen del
orden obligatorio:
1. Versión PUBLISHED para el resto (canario limpio de 24 h y promover), **antes** de activar.
2. Límites (presupuesto y umbrales) y declaraciones en el CRM.
3. Incidentes altos resueltos con evidencia.
4. Lista previa en verde salvo lo que dependa de decisiones del propietario (clave rotada).

## 3. Activar (solo con la autorización expresa del propietario)

1. **Antes (lead, solo lectura):** lista previa en verde (`GET general/readiness` → `ready: true`), 0 frenos, 0 incidentes
   altos, fuera de las oleadas de avisos (18:30, 19:00 y 20:00 UTC) y del monitor de :00/:30.
2. **Persona A** (llave `ultron.mode_general`), CRM → Centro de Operaciones → General → «Pedir el modo General»: motivo
   y el literal `ACTIVAR MODO GENERAL` (`POST approvals` con `kind = mode_general`).
3. **Persona B** (otra persona con la misma llave) aprueba la solicitud pendiente con una nota
   (`POST approvals/{uuid}/decide`, `decision = approve`). Si la misma persona intenta aprobar: 403. Si la lista previa
   dejó de estar en verde entre medias: se rechaza.
4. **Después (lead, 15 min):** el primer turno de una conversación sin plaza sale con la parte `rest` (traza del turno), el
   presupuesto restante baja, la #991 sigue por su plaza, 0 envíos bloqueados y 0 errores. Si algo no cuadra: §6.

## 4. Operar

- **Qué mirar** (Centro de Operaciones y IRON GUARD): turnos admitidos por hora y día frente al presupuesto, envíos
  bloqueados, errores de entrega y de generación, relevos, turnos mudos (el vigía, cada 5 min) e incidentes nuevos.
- **Primeras 48 h:** revisión humana de una muestra de respuestas de conversaciones sin plaza (una por hora en horario de
  atención), y cada mañana el acta del día (`ultron:canary-report` y los contadores de operación).
- **Endurecer** un límite durante el General: CRM → Ajustes (`PUT settings`), con motivo. **Aflojar** exige bajar a
  Canarios y volver a pedir el General.
- **Cambiar la versión del Studio:** bajar a Canarios (§6) → publicar en canario → evidencia → promover → volver a pedir.

## 5. Pausar y reanudar

- **Pausar** (`mode = off`): ULTRON deja de atender a todos; la aprobación del General se conserva.
- **Reanudar** (`mode = general`): solo si el General ya estaba aprobado y pausado; exige la llave y la lista previa en
  verde.

## 6. Bajar a Canarios

- **A mano** (`mode = canary`): borra la activación; conserva plazas y sesiones. Las respuestas ya encoladas para
  conversaciones sin plaza no salen (la puerta del commit las bloquea al enviar). Volver al General exige una aprobación
  nueva a cuatro ojos.
- **Sola** (la guarda): igual que a mano, y además abre un incidente alto que bloquea volver a pedir el General hasta
  resolverlo con evidencia.

## 7. Freno (parar todo de inmediato)

- **Echar** (`POST brake/engage`, una persona, inmediato): ninguna conversación crea eventos ni envía, ni con plaza.
- **Soltar**: a cuatro ojos (`POST approvals` con `kind = brake_release`, y otra persona aprueba). Antes de soltar:
  causa entendida y anotada.
- Ojo: un freno echado mientras hay una versión en canario **invalida la evidencia de esa versión para promoverla**
  (la evidencia exige cero frenos desde que entró en canario). Por eso el simulacro AU-5 del 01-12 obliga a repetir el
  canario (ver la fase B).

## 8. Ampliar canarios (2–3 supervisados) · AU-10, NO ejecutado

Solo con la autorización expresa del propietario y sin activar el General:
1. CRM → Ajustes: `canary_capacity` de 1 a 2 o 3 (motivo). La asignación automática sigue apagada.
2. CRM → Plazas → asignar a mano cada conversación elegida (`POST slots`), una a una, con su motivo.
3. Supervisión: cada respuesta de las conversaciones nuevas se revisa en las primeras 24 h; cualquier fallo → liberar
   la plaza (`slots/{uuid}/release`) o echar el freno.
4. Vuelta atrás: liberar las plazas añadidas y devolver `canary_capacity` a 1.

## 9. Incidentes durante el General

| Señal | Qué hacer |
|---|---|
| Bajada automática a Canarios | No volver a pedir el General: leer el incidente, causa raíz, corregir, resolver con evidencia y pedir otra vez. |
| Turno mudo (vigía) | Mirar la traza del turno; si se repite en la hora, freno. |
| Envíos bloqueados o errores de entrega | Ver la puerta del commit y Meta; si suben de 3 en la hora, bajar a Canarios. |
| Respuesta inadecuada vista por una persona | Freno si es grave; si no, bajar a Canarios y corregir en el Studio. |
| Error 5xx o worker caído | `queue:health`; si afecta a los turnos, freno. |

## 10. Vuelta atrás de los cambios de preparación

| Cambio | Vuelta atrás |
|---|---|
| Carril `agent` (E.1) | `carril-vuelta-atras.sh` (E.1 a `4be78386`, encadenada a su comprobación; validada en solo lectura el 02-12, 00:40 y 01:10). |
| Llave del motor `all` | `bash h5-engine-scope.sh canary all` en el servidor (copia previa del `.env`, caché regenerada y comprobada). |
| Versión promovida | CRM → Studio → «Revertir» la PUBLISHED (sin llaves ni ventana): el resto vuelve a Legacy. |
| Presupuesto y umbrales | CRM → Ajustes (con el General apagado, sin restricción). |
| Incidentes resueltos | Se reabren solos si la condición vuelve (IRON GUARD por huella). |
| Declaraciones | No se retiran (diseño): una declaración falsa obliga a parar el General y abrir incidente. |
| Métrica de bloqueos (`superseded` fuera) | La misma vuelta atrás E.1 del carril (los dos cambios van juntos). |
| G-1, el freno de voz en la lista previa y `human_replied` en la métrica (A4-26) | `g1-vuelta-atras.sh` (E.1 a la versión anterior, encadenada a su comprobación). |

## 11. Las respuestas del equipo desde la app WhatsApp Business (G-1)

- **Qué hace:** con el campo `smb_message_echoes` suscrito en la app de Meta del cliente, cada mensaje que el equipo envía
  desde la app WhatsApp Business o WhatsApp Web llega como «eco» y se guarda como respuesta humana en la conversación.
  Desde ese momento ULTRON no contesta esa conversación durante la cortesía (`human_cooldown_minutes`, 1 440 min) y un
  turno que ya estaba en marcha no sale (`human_replied`).
- **Lo que el equipo debe saber:** contestar desde la app a un prospecto deja a ULTRON 24 h fuera de esa conversación,
  también en la canaria (no contestar desde la app a la #991 durante sus 24 h de observación). WhatsApp para Windows y
  WearOS no generan eco: usar la app del teléfono o WhatsApp Web. Editar o borrar un mensaje en la app no cambia lo
  guardado. Una reacción (👍) enviada desde la app, si llega como eco, también cuenta como respuesta humana. Un turno
  cortado así llega a n8n como `422 not_eligible`, igual que un relevo.
- **Validación en producción:** pendiente de que el cliente suscriba el campo. Después, una persona del equipo responde
  una vez desde la app a una conversación de prueba y se comprueba que el eco queda guardado como respuesta humana (log
  `meta.echo.saved`). Hasta entonces G-1 no se da por validado en producción.

## 12. Impedimentos conocidos para activar el General (02-12-2026)

| Id | Impedimento | Evidencia | Qué lo resuelve | Decide |
|---|---|---|---|---|
| G-1 | **El CRM no veía al personal.** El número está en coexistencia: el personal contesta desde la app WhatsApp Business y esas respuestas no entraban al CRM. **Desarrollado, probado y desplegado (A4-26);** falta la suscripción de `smb_message_echoes` por el cliente y comprobar un eco real (§11). | 30 días: 2 680 entrantes de prospectos en 314 conversaciones y 0 salientes humanos en el CRM; 3 450 eventos de Meta, 0 ecos; el campo no está suscrito en la app `…9342` (comprobado en solo lectura el 02-12). | El cliente suscribe el campo; se comprueba un eco real. | Cliente |
| G-2 | **Tasas de fallo medidas con muy pocos turnos.** Con las tasas de la canaria (39 turnos del propietario, con el episodio del 29-11), los umbrales de turnos mudos (1/h) y de errores de generación (3/h) bajarían el General con alta probabilidad. | Simulación del 02-12 (`limites/INFORME.md`). | Medir con ≥100 turnos en 2–3 canarios supervisados antes de activar (su propia estrategia). | Propietario |
| G-3 | **Revisión pendiente sin resolver.** 163 de 314 conversaciones tienen revisión pendiente y nunca se ha resuelto ninguna: en General quedan excluidas para siempre (conservador; reduce la cobertura a la mitad). | Misma simulación. | Resolver las revisiones en el CRM o aceptarlo. | Propietario |
| — | `openai_key_rotated` (O-U7-3) | Clave nueva instalada y verificada el 02-12 (01:39 UTC); falta revocar la antigua en OpenAI. | Revocar la antigua, comprobar que da 401 (`verificar-revocacion.sh`) y declararlo. | Propietario |
| — | Incidente #9 (freno de voz por coste) | Sigue abierto con el freno echado y la voz apagada. **Ya no bloquea el General de texto** (A4-26): la lista previa lo deja aparte y lo dice, solo mientras su propia apertura siga echada. | Nada para el General; Sofía se reactiva aparte. | — |
