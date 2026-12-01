# ULTRON STUDIO · Control operativo: auditoría técnica y arquitectura propuesta

**Fecha:** 01-12-2026 (UTC). **Autor:** lead. **Estado:** PROPUESTA PARA APROBAR. No hay nada implementado, ningún fichero del proyecto se ha modificado y no se ha tocado producción.

**Base del análisis:**
- El código que sirve producción: API `eafe5ab1`, cuyo contenido es el de `main` `0e197c1f`, y CRM `744dfc2`.
- Tres auditorías de código de solo lectura, con fichero y línea (anexos 1 a 3).
- Lecturas de producción en solo lectura, solo agregados (anexo 4).

Las referencias a líneas citan esas auditorías; lo que ninguna verificó va marcado **[NO VERIFICADO]**.

---

## Resumen para decidir

1. **Hoy hay siete palancas dispersas.** Dos viven en la base (la pausa de Mercadeo y el freno), cuatro en el entorno (el interruptor maestro, la conversación canaria, el canario de cobro y la configuración del Studio) y una por conversación. La regla de «una sola conversación» es la misma comparación copiada en **6 puntos de decisión**.
2. **Propuesta:** un único punto de decisión en el backend, `UltronScope`, con el estado guardado en la base: el modo y una tabla de plazas. Los 6 puntos pasan a llamarlo. No se tocan la inteligencia comercial, los prompts ni las correcciones de la Unidad 7.
3. **n8n no necesita cambios para los modos:** no filtra por conversación; todo el filtrado está en el backend.
4. **El freno hoy NO es absoluto:** hay 7 huecos y falla en abierto si la base da error. La propuesta lo hace absoluto y que falle cerrado.
5. **«Desactivado» es la pausa que ya existe en Mercadeo.** No se crea un estado paralelo.
6. **Interfaz:** una página «Operación» dentro de ULTRON STUDIO. La cabecera de Mercadeo pasa a mostrar el modo y conserva solo la acción segura, «Desactivar».
7. **El modo General está bloqueado por 9 condiciones concretas** (apartado G). Dos pesan especialmente:
   - fuera de la canaria hoy se respondería con instrucciones **Legacy**, no con la versión c9.8 aceptada;
   - **O-U7-1**: los beneficios de los planes 2 y 4 son JSON inválido en producción.
8. **Hay 10 decisiones suyas** que fijan el diseño antes de construir (apartado H).

---

## A. Mapa real

### A.1 Recorrido de un mensaje entrante de WhatsApp (anexo 2, §1)

| Paso | Dónde | Qué hace |
|---|---|---|
| 1 | `routes/api.php:650` → `WebhookMetaController@receive` (`:79-134`) | Firma, guardado inmediato, duplicados y encolado de `ProcessMetaWebhookEvent` |
| 2 | `Jobs/ProcessMetaWebhookEvent.php:53-54, 254, 264, 291` | Cola `whatsapp-high`; resuelve el lead y la conversación (`MetaLeadService.php:68-91`); cerrojo `marketing:conversation:{id}` |
| 3 | `MetaConversationService.php:28-85` | Guarda el mensaje (`meta_message_id` único) y `last_inbound_at`. No reabre una conversación cerrada |
| 4 | `MarketingInboundMessageRouter.php:55-133` | Filtra lo no legible y el consentimiento, y llama a `UltronEventEmitter::emit` |
| 5 | `UltronEventEmitter.php:47-120, 137-206` | **Puertas del emisor**; crea `marketing_automation_events` y encola `SendUltronEventToN8n` |
| 6 | `Jobs/SendUltronEventToN8n.php:44-121` | Cola `commercial`; vuelve a mirar el interruptor y la pausa; POST firmado a n8n |
| 7 | n8n S3 (`n8n/flujos/ultron-studio-s3/flujo-s3.json`, anexo 3, §3) | `decide`, de uno a tres borradores con `ai/check`, crítico y `commit`. **No filtra por conversación** |
| 8 | `UltronController` + `UltronDecideService.php:101-147, 399-504` | `decide`: puertas de elegibilidad y token de 120 s |
| 9 | `UltronCommitService.php:227-538` | `commit`: idempotencia, cerrojo, interruptor, freno, canario, elegibilidad, token y catálogo |
| 10 | `MarketingMessageDispatcher.php` → `WhatsappOutboxService.php:93-397` | El saliente queda `queued`; el envío diferido c9 revalida antes de salir |

### A.2 Las siete palancas que deciden hoy si ULTRON responde

| Palanca | Dónde vive | Cómo se cambia hoy | Qué hace | Estado en producción (01-12) |
|---|---|---|---|---|
| Interruptor maestro | `MARKETING_ULTRON_ENABLED` (`config/marketing.php:35`) | Editar el entorno, recachear la configuración y reiniciar las colas | `ultron_disabled` en el emisor; 403 en el commit | Encendido |
| Pausa del agente | `marketing_agent_settings.paused`: fila única con versión, que audita en `audit_logs` | CRM, Mercadeo, «Pausar / Reactivar» (`PUT admin/marketing/agent`, llave `marketing.agent.manage`) | `agent_paused` en el emisor, en `decide` y en el outbox. **Falla cerrada** | `paused=false` (último cambio, 07-10) |
| Freno | `ultron_aborts`: una fila sin soltar significa frenado | El vigía lo echa por un turno mudo de la canaria; la consola lo echa y lo suelta con firma (`ultron:abort`) | `ultron_aborted` en el emisor; 403 en el commit. **Falla en abierto** (`UltronAbortLatch.php:37-49`) | Suelto: 3 históricos, 0 abiertos |
| Conversación canaria | `MARKETING_ULTRON_CANARY_CONVERSATION_ID` (`config/marketing.php:83-86`) | Entorno, recachear y reiniciar | Las 6 comparaciones de A.3. **Si queda vacía, vale `null`, que significa «sin restricción»** | #991 |
| Canario de cobro | `MARKETING_ULTRON_PAYMENT_CANARY_CONVERSATION_ID` (`:49`) | Entorno | Enlaces de pago solo ahí (`SalesPaymentReadinessService.php:77-98`) | #991 |
| Configuración del Studio | `MARKETING_ULTRON_STUDIO_CONFIG` (`off`/`canary`/`all`) y `…_STUDIO_PROMPTS` (`off`/`canary`) | Entorno | Qué parte de la publicación (`canary` o `rest`) recibe cada conversación | `canary` / `canary` |
| Por conversación | `ai_enabled`, `human_takeover` y su origen, `status` de la conversación; `do_not_contact` del lead | Rutas del Inbox: código vivo en el CRM, sin entrada en el menú | Puertas del emisor, de `decide` y del commit | 989 con IA activada; 3 en relevo humano |

### A.3 Dónde está la regla de «una sola conversación» (anexo 2, §2)

Es la misma comparación `(int)$canario !== (int)$conversation->id`, en seis sitios:

| Sitio | Efecto |
|---|---|
| `UltronEventEmitter.php:84-87` | No se crea el evento: n8n ni se entera |
| `UltronCommitService.php:450-462` | 403 `not_canary_conversation` |
| `MarketingMessageDispatcher.php:269-272` | `not_canary`, solo en el envío diferido |
| `UltronPublishedConfig.php:504-519` | La canaria recibe la parte `canary`, o la `rest` si aquella está vacía; las demás reciben `rest` solo con `studio_config=all`; si no, `out_of_scope` |
| `Prompts/UltronPromptOffer.php:142-145` | Fuera de la canaria: Legacy con motivo `out_of_scope` |
| `UltronTurnWatchdog.php:166, 181-196` | El vigía solo vigila la canaria, y un turno mudo **frena todo ULTRON** |

Además la leen, solo para mostrarla: `SupervisionService`, `MarketingAgentSwitch::present()`, `StudioEngineReadings:196`, `StudioCanaryCoherence`, `StudioCanaryMeasures`, `MarketingAiDoctor` y `UltronPromptTrace`.

### A.4 Revalidación antes de enviar, y los 7 huecos del freno (anexo 2, §3)

**El commit** sigue este orden: idempotencia; cerrojo y `lockForUpdate`; relectura; interruptor, freno y canario (403); sello del Studio; elegibilidad; relevo por un mensaje más nuevo; token; catálogo.

**El outbox**, al enviar, comprueba:
- el cerrojo de 300 s y que no se reenvíe nada ya enviado;
- **solo en el envío diferido c9**, `preparedDeliveryRefusal`: no contactar, interruptor, freno, canario, elegibilidad, catálogo y relevo;
- el relevo humano manual, para lo que escribe la IA;
- la pausa, juzgada por la fecha de creación del mensaje;
- el reclamo con el protocolo `whatsapp-outbox/2`.

**Los huecos:**

| N.º | Hueco | Consecuencia |
|---|---|---|
| H1 | El envío directo, el de todo turno Legacy, se reintenta sin volver a mirar el interruptor, el freno ni el canario | Con el modo General hoy, todo lo que no es canaria iría por aquí |
| H2 | Entre las puertas del commit y el envío síncrono, un freno echado en esos segundos no se ve | — |
| H3 | `SendUltronEventToN8n` no mira el freno ni el canario | Se gasta modelo aunque el commit pare |
| H4 | `ai/decide` no mira el interruptor, el freno ni el canario | Puede llamar al modelo |
| H5 | La ruta interna `send-message` (`InternalMarketingController.php:170-258`) envía como `ai` sin interruptor, freno ni canario | — |
| H6 | El freno falla en abierto ante un error de la base | La pausa, en cambio, falla cerrada |
| H7 | El relevo humano se guarda sin el cerrojo de la conversación | El outbox lo cubre, salvo un envío que ya esté en vuelo |

`OutreachSendGate` no está en el camino de ULTRON.

### A.5 El control de Mercadeo (anexos 1, §1, y 2, §4)

- **CRM:** `modules/components/marketing-agent-switch.ts` es un único control global, «Pausar agente / Reactivar agente», en la cabecera de `/marketing`.
  - Llama a `GET` y `PUT /admin/marketing/agent` y escucha el SSE `marketing/agent/stream`.
  - Pausar pide confirmación, sin motivo; reactivar no la pide.
  - El botón solo aparece con `can_manage` del servidor.
- **Backend:** `MarketingAgentController` y `MarketingAgentSwitch::set`:
  - bloquea la fila, sube la versión y escribe en `audit_logs` (`marketing.agent.state_changed`) en la misma transacción;
  - `present()` también devuelve, **solo para leer**, `ultron{enabled, scope, brake_engaged}`.
- **Desde el CRM no se puede cambiar ni el freno ni el alcance.**
- **Controles parecidos:**
  - por conversación, `takeover` / `release` / `release-to-ai` / `assign` (rutas del Inbox: `routes/marketing.php:172-181`);
  - la PARADA GLOBAL de las campañas, que se echa con nota y se suelta a cuatro ojos (`ca-panel.ts:251-291`): es el mejor patrón para el freno.
- **Discrepancia:** el Inbox sigue en el código del CRM (la ruta está viva y V2 encendido), pero no tiene entrada en el menú. **No se propone reinstalarlo:** solo se reutilizarán sus rutas del backend.

### A.6 Studio: versiones, publicaciones y partes (anexo 2, §5)

- **Estados de una versión:** llegan hasta APPROVED y siguen con CANARY, PUBLISHED, RETIRED y ROLLED_BACK. Como mucho hay una CANARY y una PUBLISHED a la vez (índices únicos parciales).
- **`ultron_studio_publications`:** solo admite inserciones, va numerada por `seq` y está firmada (`effective_json` con las partes `canary` y `rest`, más `signature`). Acciones: publicar en canario, promover a todas, revertir y volver a Legacy.
- **El motor** (`UltronPublishedConfig`) lee la cabeza, la verifica con HMAC y elige la parte. `UltronPromptOffer` exige que el compilador firmado coincida con el desplegado; si no, entrega Legacy.
- **`ultron-studio:publication-check`** detecta deriva frente a `StudioEngineReadings`, donde `governance.canaryOnly` vale «canario distinto de `null`».
- **Producción:** 9 versiones y 7 publicaciones. La cabeza tiene **`d11d7485` en canario**; nada está promovido para el resto.

### A.7 Tablas (columnas reales leídas en producción, anexo 4)

- **`marketing_conversations`:**
  - estado y canal: `status`, `channel`;
  - IA y relevo: `ai_enabled`, `human_takeover`, `human_takeover_source`, `manual_takeover_at/by`;
  - asignación a una persona: `assigned_to_admin_id`, `assigned_at`, `assigned_by`;
  - revisión: `staff_review_pending` (+ motivo y resolución);
  - actividad: `last_inbound_at`, `last_outbound_at`, `closed_at`, `snooze_until`;
  - comercial: `commercial_phase`, `recommended_plan_id`, **`memory` (json)**.
- **`marketing_messages`**, **`marketing_ai_actions`** (con `metadata.studio`, el sello de la versión de cada turno) y **`marketing_automation_events`** (`idempotency_key` único, `decide_outcome`).
- **Control:**
  - `marketing_agent_settings`: fila única con `paused` y `version`;
  - `ultron_aborts`;
  - `ultron_studio_canary_numbers`: registro **por teléfono**, con cuatro ojos, tope de 1 a 10 por canal y teléfono cifrado. En producción solo tiene **1 número, de voz**, y **el motor de WhatsApp no lo lee**.
- **Auditoría:** `audit_logs` (vía `AuditTrail::record`, que exige persona) y `ultron_studio_audit_events` (actor, estados, diferencias, IP; 84 eventos).
- **Freno con alcance ya existente:** `outreach_brakes`, el de las campañas, a cuatro ojos y con incidente.
- **No hay anclaje de versión por conversación:** cada turno resuelve la versión vigente. **Liberar una plaza no pierde memoria, historial ni el sello de versión de lo ya atendido** (anexo 3, §2).

### A.8 n8n (anexo 3, §3)

- **Flujo S3:** webhook `POST iron-body-ultron`, `decide`, de uno a tres borradores con `ai/check`, el crítico, `commit` y la rendición.
- **Ningún IF mira la conversación ni el canario:** los modos y las plazas no exigen cambiar n8n.
- **Lo que sí cambia con el modo General es la carga:**
  - más ejecuciones;
  - la retención de 10 000 ejecuciones se agota antes y se pierde evidencia;
  - más gasto de modelo.

### A.9 CRM: pantallas, sistema visual y patrones (anexo 1)

- **ULTRON STUDIO** (`/marketing/ultron-studio`, más laboratorio, integraciones y voz):
  - va tras la bandera `ultronStudioPreviewEnabled`, con la llave `ultron.view`;
  - los botones salen de `can` / `actions` del servidor;
  - todas las escrituras llevan `clientRequestId`.
- **Confirmaciones existentes:**
  - casillas obligatorias más `previewHash` (publicar);
  - evidencia más nota (promover);
  - `ib-reason-dialog` con motivo de 5 a 500 caracteres (revertir y volver a Legacy).
  - **No existe confirmación por texto tecleado, ni firma, ni PIN.**
- **Visual:**
  - tokens `--us-*` en el Studio y `--ib-*` en Mercadeo;
  - kits `ig-*` y `lab-*`;
  - `ib-dialog`, `us-live-indicator` y los seis estados de `activation-state`;
  - **no hay un interruptor compartido**.
- **Tiempo real:** SSE con vale de un solo uso. El Studio tiene un canal por temas, con sondeo de respaldo cada 60 s.
- **No hay pantalla de IRON GUARD:** el tema SSE `monitor.incidents` está declarado, pero nada lo escucha.

### A.10 Producción hoy (anexo 4)

- **Conversaciones de WhatsApp:** 975 abiertas.
  - Con entrante en 24 h, 29; en 7 días, 96; en 30 días, 313.
  - **Revisión pendiente: 370.** Asignadas a una persona: 0. En relevo humano: 3.
- **Entrantes:** de 15 a 152 al día, con puntas de **39 por hora y 8 por minuto**.
- **Salientes de los últimos 7 días:** solo 10, todos de la IA en la canaria. Fuera de la canaria nadie contesta hoy desde el sistema.
- **Coste:** un turno c9 hace de 3 a 4 llamadas al modelo, con 30 000 a 63 000 tokens de entrada (turnos de la #991).

---

## B. Arquitectura propuesta

### B.1 Principios

1. **Una sola fuente de verdad** para «¿ULTRON atiende esta conversación?»: `UltronScope`, en el backend, con su estado en la base. No hay copias del estado en el CRM, en n8n ni en el entorno, salvo un techo que solo puede apagar.
2. **Lo nuevo envuelve, no sustituye:**
   - la pausa de Mercadeo es el modo «Desactivado»;
   - el freno sigue siendo `ultron_aborts`;
   - el Studio sigue gobernando qué versión se entrega.
3. **El freno manda sobre todo y falla cerrado.**
4. **Nada de la inteligencia comercial cambia:** ni los prompts, ni el compilador, ni la memoria, ni la regla de agradecer, ni la continuidad de la Unidad 7.
5. **Todo cambio de estado es auditado, idempotente y concurrente-seguro.**

### B.2 Precedencia del estado efectivo (de mayor a menor)

```
1. Techo del entorno apagado (MARKETING_ULTRON_ENABLED=false) → APAGADO (no se cambia desde el CRM)
2. Freno echado (ultron_aborts abierto)                        → FRENADO (prioridad absoluta)
3. Pausa (marketing_agent_settings.paused = true)             → DESACTIVADO
4. Alcance = canary                                            → CANARIOS: solo conversaciones con plaza activa
5. Alcance = general                                           → GENERAL: toda conversación elegible
```

**El significado de las plazas en los dos modos activos:**
- **En CANARIOS**, una plaza **admite** la conversación, que recibe la parte `canary`, como hoy la #991.
- **En GENERAL**, admite todo lo elegible. La plaza decide **qué versión** se recibe: la parte `canary` (una versión nueva a prueba) frente a la `rest` (la PUBLISHED). Es el sentido clásico de un canario, y el Studio ya tiene esas dos partes.

### B.3 Persistencia: cambios mínimos

| Cambio | Tipo | Detalle |
|---|---|---|
| `marketing_agent_settings` | Columnas nuevas en la fila existente | Ver el desglose debajo |
| `ultron_canary_slots` | Tabla nueva | Ver el desglose debajo |
| `ultron_studio_audit_events` | Reutilizada | La línea de tiempo de la operación. Admite `actor_type` y `subject_uuid`. **[NO VERIFICADO]** que acepte un actor de sistema sin adaptar nada |
| `audit_logs` | Reutilizada | Lo que hace una persona (modo, freno, capacidad, plazas), como ya hace la pausa |
| `MARKETING_ULTRON_CANARY_CONVERSATION_ID` | Se retira como fuente | Al desplegar, su valor se migra a la plaza 1 (origen `migrated`). Desde entonces `UltronScope` no la lee, y una prueba lo vigila. Se cierra así el riesgo de «vacía = sin restricción» |
| `MARKETING_ULTRON_ENABLED` | Se queda | Como techo: solo puede apagar |
| `MARKETING_ULTRON_STUDIO_CONFIG` y `…_PROMPTS` | Se sustituyen por el modo | La parte que se entrega sale de `UltronScope` |
| `…_PAYMENT_CANARY_…` | **No se toca** | Es la puerta del dinero y sigue separada de las plazas |

**Columnas nuevas de `marketing_agent_settings`:**
- `scope`: `canary` o `general`;
- `canary_capacity`: de 1 a 15;
- `canary_auto_assign`: sí o no;
- `canary_idle_minutes`;
- `general_activated_at`, `general_activated_by`.

Usan el mismo bloqueo de fila, la misma versión y la misma auditoría en una transacción que la pausa.

**Tabla `ultron_canary_slots`:**
- columnas: `id`, `uuid`, `slot_no` (de 1 a 15), `conversation_id` (FK), `lead_id`, `origin` (`manual`, `auto` o `migrated`), `pinned`, `assigned_by` (persona o sistema), `assigned_at`, `reason`, `suspended_at` y su motivo, `released_at`, `released_by`, `release_reason`, `client_request_id` (único), `version`;
- índices únicos parciales sobre `conversation_id` y sobre `slot_no` cuando `released_at IS NULL`;
- las filas no se borran: son la historia.

### B.4 `UltronScope`: un único criterio

- **Firma:** `UltronScope::decide(conversation, ?forUpdate): ScopeDecision{admitted, reason, mode, slot, part}`.
  - Lee la base **sin caché**, como la pausa y el freno, para que un cambio surta efecto en el siguiente turno sin recachear ni reiniciar.
  - **Motivos:** `ultron_disabled`, `ultron_aborted`, `agent_paused`, `no_canary_slot`, `slot_suspended` y `admitted_general`.
- **Sustituye a las 6 comparaciones de A.3** y alimenta a los 7 lectores de pantalla.
- **Requisito del código actual** (`UltronPublishedConfig.php:498-500`): el commit y el lector deben usar el mismo criterio.
- **Frontera:** vive en `Services/Marketing/Ultron`, sin importar nada del Studio (`UltronPublishedConfig.php:23-29`).
- **Coherencia con el Studio:** `governance.canaryOnly` y `publication-check` pasan a derivarse del modo, para que no salte una deriva falsa.

### B.5 Freno absoluto

| Hueco | Corrección propuesta |
|---|---|
| H3 | `SendUltronEventToN8n` consulta `UltronScope` (freno incluido) antes de enviar a n8n |
| H4 | `ai/decide` consulta `UltronScope` antes de llamar al modelo |
| H5 | La ruta interna `send-message` con remitente `ai` consulta `UltronScope` |
| H1 y H2 | El outbox revalida con `UltronScope` **todo** saliente con remitente `ai`, también el envío directo y sus reintentos, justo antes de ir a la red. Queda un residuo inevitable: una petición ya entregada a Meta no se puede retirar |
| H6 | `UltronAbortLatch` falla cerrado: si no puede leer, se considera frenado, se registra un ERROR y se abre un incidente |
| H7 | El relevo humano toma el cerrojo `marketing:conversation:{id}` |

**Desde el CRM:**
- **echar el freno:** con motivo, efecto inmediato;
- **soltarlo:** a cuatro ojos y con nota, como la PARADA GLOBAL de las campañas. También puede seguir siendo solo por consola con firma (decisión D3).
- Soltar el freno **no** cambia el modo: vuelve al que había.

### B.6 Relevo humano y revalidación

- **Se mantienen las puertas actuales:** relevo manual, `ai_enabled`, conversación cerrada y no contactar.
- **Puertas nuevas propuestas, a decidir (D5):**
  - una conversación asignada a una persona (`assigned_to_admin_id`) no es elegible;
  - si la revisión pendiente bloquea (hoy hay 370 conversaciones con ella).
- **Relevo desde la página Operación**, con las rutas existentes (`takeover` / `release`), sin reinstalar el Inbox.
- **Revalidación en el último momento:** la del outbox (B.5), con el mismo `UltronScope`.

### B.7 Observabilidad

- **`GET admin/ultron/operations`**, que devuelve:
  - estado efectivo, techo, freno, pausa, alcance y capacidad;
  - plazas, en cada estado y una a una;
  - versión y parte servidas;
  - salud: última pasada del vigía, huérfanos, cola, errores y trabajos fallidos;
  - turnos de la última hora y del día, por desenlace.
- **`GET admin/ultron/operations/events`**: la línea de tiempo, paginada y filtrable.
- **Tema SSE `ultron.operations`** en el canal del Studio, con sondeo de respaldo de 60 s, como ya hace el Studio.

### B.8 Studio y modo General

- **En CANARIOS:** las conversaciones con plaza reciben la parte `canary`, igual que hoy la #991.
- **En GENERAL:** el resto recibe la parte `rest`. **Hoy esa parte no tiene c9.8 promovida.** Activar General sin promover entregaría Legacy a todos los demás, y eso no es lo aceptado.
- **El módulo no duplica la gobernanza del Studio:** exige como condición previa que exista una PUBLISHED verificada, con el compilador desplegado (G2). Para conseguirla se usa el flujo «Promover a todas», con su evidencia.

### B.9 Qué se reutiliza y qué es nuevo

| Se reutiliza | Es nuevo |
|---|---|
| La fila, el bloqueo, la versión, la auditoría y el SSE de la pausa de Mercadeo | Las columnas de alcance, capacidad, automática e inactividad |
| `ultron_aborts` y `ultron:abort` | Echar el freno desde el CRM, soltarlo a cuatro ojos y el fallo cerrado |
| El cerrojo de conversación, `lockForUpdate`, `pg_advisory_xact_lock` y los índices parciales | `ultron_canary_slots` y el cerrojo de la reserva de plazas |
| Las rutas `takeover` / `release` / `assign` | La acción de relevo en la página Operación |
| Las partes `canary` / `rest`, «Promover» y `publication-check` | La derivación de `governance.canaryOnly` a partir del modo |
| `ultron_studio_audit_events`, `audit_logs` e IRON GUARD (`IncidentRecorder`) | `GET admin/ultron/operations` y el tema SSE |
| `ib-dialog`, `ib-reason-dialog`, `us-live-indicator`, `activation-state`, kits `ig-*` y `lab-*` y el patrón de `ca-panel` | La página «Operación» y la confirmación por texto tecleado |
| El planificador (`withoutOverlapping`, `onOneServer`) y el vigía | La tarea de liberación por inactividad y el vigía por plaza |

---

## C. Modelo de estados y reglas

### C.1 Estado global

```
                 echar freno (cualquier estado, motivo)
   ┌───────────────────────────────────────────────────────────────┐
   │                                                               ▼
DESACTIVADO ⇄ CANARIOS ⇄ GENERAL                                FRENADO
  (pausa)     (plazas)   (todas las elegibles)       soltar (cuatro ojos y nota) →
                                                     vuelve al modo anterior
```

| Transición | Requisito |
|---|---|
| Cualquiera → FRENADO | Llave `ultron.brake_engage` y motivo. Inmediata |
| FRENADO → el modo anterior | Llave `ultron.brake_release`, otra persona, nota y 0 huérfanos en la ventana del vigía (si no, el vigía lo vuelve a echar) |
| DESACTIVADO ⇄ CANARIOS | `ultron.operations_manage` y motivo |
| CANARIOS → GENERAL | `ultron.mode_general`, la lista previa en verde (G), motivo, texto tecleado y, opcionalmente, una segunda persona (D9) |
| GENERAL → CANARIOS o DESACTIVADO | Siempre permitida, con motivo e inmediata: rebajar el alcance nunca se bloquea |

### C.2 Estado de una plaza

```
LIBRE ──asignar (manual / auto)──► OCUPADA ──► LIBERADA (historia)
                                     │  ▲
                        suspender    ▼  │  reanudar
                    (vigía o persona) SUSPENDIDA ──► LIBERADA
```

- Una plaza puede estar **fijada**: no caduca por inactividad. Pensada para las pruebas reales de WhatsApp del propietario.
- **Liberar solo cierra la fila de la plaza.** La conversación, su `memory`, sus mensajes y las acciones con su sello de versión quedan intactos, y la conversación puede volver a recibir plaza.

### C.3 Elegibilidad de una conversación, igual para asignar y para responder

- Canal WhatsApp y conversación abierta.
- Lead existente, no «no contactar» y con el consentimiento en regla.
- `ai_enabled = true`.
- Sin relevo humano.
- Sin persona asignada y sin revisión pendiente, si así se decide (D5).
- Nunca la conversación del canario de cobro por asignación automática.

### C.4 Asignación manual

- **Quién:** con `ultron.operations_manage`.
- **Cómo busca:** por número de conversación o por las últimas 4 cifras del teléfono.
- **Antes de asignar** se muestra la lista de elegibilidad de C.3 en verde y rojo.
- **Requisitos:** motivo y `clientRequestId`.
- Puede asignarse **fijada**.

### C.5 Asignación automática (apagada por defecto)

- **Cuándo:** con el modo en CANARIOS, la automática activada y una plaza libre.
- **Dónde ocurre:** en `emit()`, que ya corre bajo el cerrojo de la conversación, ante un entrante de una conversación elegible y sin plaza.
- **Reglas de seguridad propuestas** (D6):
  - solo prospectos (lead sin membresía vigente);
  - primer entrante en las últimas X horas;
  - sin queja ni incidente abierto;
  - tope de N asignaciones por hora;
  - nunca con el freno soltado hace menos de M minutos.
- **Clave de idempotencia:** el identificador del mensaje entrante.

### C.6 Liberación

| Causa | Cuándo |
|---|---|
| Inactividad | Pasados `canary_idle_minutes` desde la última actividad (el máximo de `last_inbound_at`, `last_outbound_at` y `assigned_at`), si la plaza no está fijada **y no hay ningún turno en vuelo**. Turno en vuelo: un evento `pending` o `sent` sin desenlace, o un saliente `queued` o en vuelo. La tarea pasa cada 5 minutos, con `withoutOverlapping` y `onOneServer`, bajo el cerrojo de la conversación |
| Manual | Una persona, con motivo |
| La conversación se cierra, pasa a no contactar o entra en relevo humano | En el siguiente paso de la tarea o en el siguiente turno. Si el relevo libera la plaza o solo la suspende, lo decide D5 |
| Turno mudo (vigía) | **Suspende esa plaza**, no frena todo. Si hay varios en una ventana, por ejemplo 2 en 30 minutos, frena todo (D4) |
| Bajar la capacidad | **No libera a la fuerza:** bloquea las asignaciones nuevas hasta bajar del tope (D8) |
| Pasar a DESACTIVADO | **No libera:** las plazas son configuración y se conservan para reanudar |

### C.7 Concurrencia

- **Reserva de plazas:** `pg_advisory_xact_lock` de una clave fija. Dentro, se cuentan las activas, se comprueba que son menos que la capacidad, se toma el `slot_no` libre más bajo y se inserta. Los índices únicos parciales son la última red. En SQLite, un cerrojo equivalente para las pruebas, como ya hace `StudioIntegrations`.
- **Conversación:** asignar, liberar, el relevo, la ingesta y el commit usan el mismo cerrojo, `marketing:conversation:{id}`.
- **Ajustes:** `lockForUpdate` sobre la fila y versión creciente. El CRM descarta las respuestas con una versión vieja (patrón actual).
- **Sin ventana:** el commit y el outbox consultan `UltronScope` **después** de tomar el cerrojo, así que nada cambia entre la comprobación y el uso.
- **Advertencia de las pruebas:** en SQLite, añadir una FK a una tabla existente reconstruye sus índices y pierde el `WHERE` de los parciales. La tabla nueva debe nacer completa y probarse también en PostgreSQL.

---

## D. Diseño funcional de las pantallas

### D.1 Dónde viven

- **Página nueva** `/marketing/ultron-studio/operacion`: pestaña «Operación» del Studio, con los tokens `--us-*` y los kits `ig-*` y `lab-*`.
- **Cabecera de Mercadeo:** el componente actual pasa a mostrar el estado efectivo (por ejemplo, «Canarios 3/15 · Freno suelto»). Conserva **solo** la acción segura, «Desactivar», y un enlace a Operación.
- **Un solo estado en el servidor** y dos vistas.

### D.2 Operación: franja de estado, siempre visible

- **El estado efectivo**, con su color:

  | Estado | Color |
  |---|---|
  | FRENADO | Rojo |
  | DESACTIVADO | Gris |
  | CANARIOS n/15 | Violeta |
  | GENERAL | Verde |

- **Detalle:** el techo del entorno (solo lectura), la versión y la parte servidas, la salud (vigía, huérfanos, cola y errores) y el indicador «En vivo / Sondeo».
- **Acciones:** «Cambiar modo» (diálogo), «Echar freno» (peligro, con motivo) y «Soltar freno» (cuatro ojos, con nota). Cada botón aparece según el `can` del servidor; si falta permiso, se nombra la llave que falta, como en `ca-panel`.

### D.3 Plazas canarias

- **Medidor:** ocupadas, libres, por vencer en menos de 1 hora y suspendidas.
- **Tabla:**

  | Plaza | Conversación | Origen | Desde | Última actividad | Vence en | Estado | Versión servida | Último turno | Acciones |
  |---|---|---|---|---|---|---|---|---|---|
  | n.º | #id, nombre abreviado y últimas 4 cifras | manual, automática o migrada | | | | | | desenlace | Liberar, Fijar, Suspender o Reanudar, Relevo humano |

- **Ajustes:** capacidad de 1 a 15; automática sí o no, con sus reglas; minutos de inactividad.

### D.4 Asignar una conversación (diálogo)

- Buscador.
- Ficha de la candidata, con la lista de elegibilidad en verde y rojo.
- Casilla «fijada», motivo y confirmar.

### D.5 Eventos

- **Una línea de tiempo filtrable** con hora, tipo, plaza o conversación, actor (persona o sistema) y motivo.
- **Qué recoge:** asignar, liberar, caducar, suspender, cambiar de modo, la capacidad, el freno y la lista previa.

### D.6 Activación General

- **La lista previa de G**, con el estado en vivo de cada condición y el enlace a su evidencia.
- **El botón solo se habilita con todo en verde.**
- **Confirmación:** motivo, la frase «ACTIVAR MODO GENERAL» tecleada y una segunda persona, si D9 lo pide.
- **Siempre visible:** el botón de bajar a Canarios.

### D.7 Llaves nuevas

| Llave | Para qué |
|---|---|
| `ultron.operations_view` | Ver la página |
| `ultron.operations_manage` | Plazas, capacidad y los modos Canarios y Desactivado |
| `ultron.mode_general` | Activar el modo General |
| `ultron.brake_engage` | Echar el freno |
| `ultron.brake_release` | Soltar el freno |

La pausa sigue con `marketing.agent.manage`.

---

## E. Plan incremental, pruebas y vuelta atrás

| Fase | Qué | Pruebas | Despliegue | Vuelta atrás |
|---|---|---|---|---|
| 0 · O-U7-1 (frente aparte) | Corregir el dato de los planes 2 y 4 en el CRM y republicar el catálogo de voz a cuatro ojos | Las 5 del anexo 3 (catálogo, recibo, viñetas, no regresión de PT-17 y voz) | Sin código: edición en el CRM y republicación de la voz | Restaurar el texto anterior desde el respaldo |
| 1 · `UltronScope` con la regla de hoy | Sustituir las 6 comparaciones; el comportamiento no cambia | Paridad: la tabla de decisiones de hoy contra la nueva, con las mismas respuestas en las 6. Paridad de PT-17 y continuidad de la Unidad 7 | E.1 (sin migraciones) | E.1 a la anterior |
| 2 · Persistencia | Columnas, `ultron_canary_slots` y la migración de la canaria a la plaza 1. `UltronScope` lee la base | Migración en SQLite y PostgreSQL; con 1 plaza todo debe ser idéntico a hoy | Guion de lotes con migraciones declaradas | Desactivar la lectura de la base (bandera) y volver a la anterior. Las migraciones solo añaden |
| 3 · Freno absoluto | Cerrar H1 a H7 y el fallo cerrado | Una prueba por hueco: freno echado entre el commit y el envío; reintento del envío directo; `decide`; `send-message`; error de la base en el freno; relevo con turno en vuelo | **Toca ficheros compartidos de WhatsApp:** batería completa, pruebas en PostgreSQL y ventana | Vuelta atrás del lote |
| 4 · API y auditoría | `GET/PUT` de modo, capacidad, plazas y freno; eventos; SSE; llaves | Permisos por ruta; idempotencia; auditoría en la misma transacción | Lotes | Lotes |
| 5 · CRM | La página Operación y la cabecera de Mercadeo | Componentes y recorrido de extremo a extremo con la API interceptada | Despliegue del CRM | El paquete anterior |
| 6 · Automática e inactividad | Asignación en `emit()` y tarea de liberación (apagadas por defecto) | Concurrencia en PostgreSQL con barreras (100 asignaciones simultáneas, nunca más de la capacidad); no liberar con un turno en vuelo | Lotes | Banderas apagadas |
| 7 · Canarios en real | Capacidad 1, luego 3, 5 y 15, con pruebas reales suyas en cada escalón | A1–A8 por plaza; vigía por plaza | Operación, sin código | Bajar la capacidad o desactivar |
| 8 · Preparación del General | Lista previa (G); promoción de c9.8 a PUBLISHED con evidencia; vigía para el General; presupuesto | Simulación de carga con la punta real (8 por minuto) | Lotes y autorización propia | Bajar a Canarios, inmediato |

**En todas las fases:**
- la paridad de PT-17 (`StudioLabEngine*ParityTest`, `CommercialTurnPolicyC9Test`) y la continuidad de la Unidad 7;
- las guardas estáticas;
- la puerta de diff del H9: cada fichero de la zona protegida exige su enmienda y la autorización del propietario.

**Freno de mano en todas las fases:** `MARKETING_ULTRON_ENABLED=false` (el techo) y el freno.

---

## F. Complejidad y riesgos (sobre el código inspeccionado)

| Riesgo | Nivel | Por qué | Mitigación |
|---|---|---|---|
| Tocar el outbox y el despachador | **Alto** | Son ficheros compartidos por **todo** WhatsApp, no solo por ULTRON | Fase aislada (3), batería completa y pruebas en PostgreSQL, en ventana, con vuelta atrás ensayada |
| Dos fuentes para el alcance durante la migración | Medio | El entorno y la base podrían contradecirse | La migración copia, y una prueba prohíbe leer el entorno desde `UltronScope` |
| `null` = «sin restricción» | Medio (latente hoy) | Un entorno mal escrito abre a todos | Desaparece con la fase 2: el alcance es explícito |
| Deriva del Studio (`publication-check`) | Medio | `canaryOnly` sale hoy del entorno | Derivarlo del modo en la misma fase que el cambio |
| El vigía con varias plazas | Medio | Hoy un turno mudo frena todo | Suspender la plaza (D4); frenar solo ante varios |
| Concurrencia de las plazas | Medio | Puede haber sobreasignación con entrantes simultáneos | Cerrojo consultivo, índices parciales y pruebas con barreras en PostgreSQL |
| Gasto y cupos en General | Medio | De 3 a 4 llamadas al modelo por turno y de 30 000 a 63 000 tokens de entrada; unos 100 a 150 entrantes al día | Los cupos alcanzan (40 llamadas por minuto en punta frente a 120 y 60), pero hace falta un presupuesto y una alerta (G7) |
| La retención de n8n | Medio | 10 000 ejecuciones se agotan antes | Guardar la evidencia en el backend, que ya lo hace |
| O-U7-1 | Bajo a medio | Al corregir el dato, Sofía deja de decir esos beneficios hasta republicar; un turno en vuelo recibe una vez `stale_decision` | Hacerlo en ventana y republicar la voz a cuatro ojos |

**Tamaño estimado:**
- fases 1 y 2, medianas;
- fase 3, grande, por el riesgo más que por el código;
- fases 4 y 6, medianas;
- fase 5, grande, por la interfaz;
- fase 8, grande, porque incluye la promoción y la carga.

En orden de magnitud son **de 8 a 12 jornadas de trabajo, más las pruebas reales escalonadas**. Es una estimación, no una medida.

---

## G. Bloqueos concretos para permitir el modo General

| N.º | Bloqueo | Evidencia | Cómo se levanta |
|---|---|---|---|
| G1 | El freno no es absoluto (H1–H7) y falla en abierto | A.4 | Fase 3 |
| G2 | Fuera de la canaria se entregaría **Legacy**: no hay c9.8 promovida a la parte `rest` | A.6, B.8 | Promover con evidencia en el Studio, con el compilador desplegado igual |
| G3 | **O-U7-1:** los beneficios de los planes 2 y 4 son JSON inválido y el modelo no los recibe | Anexo 4; anexo 3, §1 | Fase 0 |
| G4 | La canaria vacía significa «todos» | A.2 | Fase 2 |
| G5 | El vigía solo vigila la canaria | A.3 | Vigía para todas las conversaciones admitidas, con suspensión por conversación y umbral global |
| G6 | No hay criterio para la revisión pendiente (370) ni para las asignadas a una persona, y no hay pantalla para el relevo sin Inbox | A.7, A.10, B.6 | D5, y el relevo desde Operación (fase 5) |
| G7 | Faltan el presupuesto de modelo y la alerta de gasto | A.10 | Tope diario con alerta y bajada automática a Canarios |
| G8 | Pendientes de seguridad y operación: la rotación de la clave de OpenAI expuesta (O-U7-3), los incidentes abiertos de IRON GUARD y el 400 del MCP de n8n (O-U7-2) | Acta de la Unidad 7 | Cada uno con su autorización |
| G9 | Del bloque E quedan las frases prohibidas vistas en real | `MATRIZ_CIERRE_V2.md` §10 | Medición en real en el modo Canarios con varias plazas (fase 7) |

---

## H. Decisiones que necesito del propietario antes de construir

| N.º | Decisión | Recomendación |
|---|---|---|
| D1 | ¿«Desactivado» es la pausa actual de Mercadeo, sin un estado nuevo? | Sí |
| D2 | ¿La pantalla va en el Studio («Operación») o en Mercadeo? | Studio; Mercadeo queda con un resumen y «Desactivar» |
| D3 | ¿Cómo se suelta el freno? | Desde el CRM, a cuatro ojos y con nota; la consola se queda como respaldo |
| D4 | ¿Un turno mudo frena todo? | No: suspende su plaza; frena todo con 2 en 30 minutos |
| D5 | ¿Son elegibles las conversaciones asignadas a una persona o con revisión pendiente? ¿El relevo libera o suspende la plaza? | Asignadas, no. Revisión pendiente, a decidir (hay 370). El relevo suspende |
| D6 | Reglas de la automática | Solo prospectos, primer entrante en 72 h, tope de 5 por hora; apagada al principio |
| D7 | Inactividad por defecto y plazas fijadas | 24 horas; las plazas manuales pueden fijarse |
| D8 | Bajar la capacidad por debajo de lo ocupado | Bloquear las nuevas, sin liberar a la fuerza |
| D9 | ¿El modo General exige una segunda persona? | Sí |
| D10 | ¿O-U7-1 se arregla corrigiendo el dato en el CRM (opción A) y republicando la voz? | Sí. La opción B, cambiar el código, revierte una decisión de fallar cerrado |

---

## Anexos (en `anexos/`)

1. `1-informe-crm.md`: el CRM, que es el control de Mercadeo, el Studio, el sistema visual y los patrones.
2. `2-informe-backend.md`: el recorrido, las puertas, la revalidación, los huecos del freno, Mercadeo, el Studio y lo reutilizable.
3. `3-informe-datos-o-u7-1-n8n.md`: O-U7-1, la persistencia por conversación y el contrato con n8n.
4. `4-produccion-solo-lectura.md`: columnas, estado y volúmenes de producción (agregados), y la validez del JSON de los beneficios.
