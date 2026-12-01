# ULTRON STUDIO · Control operativo · Plan maestro de implementación incremental

**Fecha:** 01-12-2026. **Autor:** lead. **Estado:** PLAN PARA REVISAR. No autoriza desarrollo y no hay nada implementado.

**Base:**
- La auditoría `ARQUITECTURA_CONTROL_OPERATIVO.md` (aprobada como dirección de diseño, con las precisiones D1–D10 del propietario) y sus anexos.
- El código de producción: API `eafe5ab1`, cuyo contenido es el de `main` `0e197c1f`, y CRM `744dfc2`.

Las rutas del backend son relativas a `backend/`; las del CRM, a `src/app/`.

---

## 0. Las seis condiciones obligatorias y cómo se garantizan

| N.º | Condición del propietario | Mecanismo | Prueba que la fija | Criterio de aceptación |
|---|---|---|---|---|
| 1 | El freno es efectivo en todas las rutas y falla de forma segura | `UltronScope` consultado en las 7 rutas (A.1, A.2); `UltronAbortLatch` falla cerrado | Una prueba por ruta, con el freno echado: nada sale ni se llama al modelo. Con un error de la base, se da por frenado y se abre un incidente | Simulacro de freno en producción (A.4): con el freno echado, 0 eventos a n8n, 0 `decide` atendidos y 0 salientes de IA |
| 2 | Una canaria vacía nunca significa autorización general | `UltronScope`: vacía, 0 o `null` = **nadie** (A.1). Desde B, el alcance es explícito en la base y la variable deja de leerse | Matriz con la variable vacía: los 6 puntos rechazan | Prueba en verde. Además, una guarda estática prohíbe leer `canary_conversation_id` fuera de `UltronScope` y de la migración |
| 3 | El modo General no responde retroactivamente ni invade la atención humana | <ul><li>Solo se admiten entrantes **posteriores** a `general_activated_at` y con menos de N minutos de antigüedad al emitirse.</li><li>Se excluyen las conversaciones con relevo, persona asignada o revisión pendiente.</li><li>Pausa de cortesía tras una respuesta humana reciente.</li></ul> | Una reproducción de un webhook antiguo no genera turno. Una conversación con salida humana reciente no se admite | 0 respuestas a mensajes anteriores a la activación y 0 respuestas en conversaciones de atención humana (auditadas al 100 % las primeras 24 h) |
| 4 | Se reutiliza el motor comercial y las correcciones de la Unidad 7 | **Lista de prohibidos** del motor (§3.1): ningún commit del módulo la toca | Paridad de PT-17 y continuidad de la Unidad 7, sin cambios ni relajaciones | Diff de cada commit sin rutas de la lista; las suites de paridad, en verde |
| 5 | n8n y Sofía Voice quedan fuera | Lista de prohibidos de n8n y de la voz (§3.1) | La puerta de diff del H9: la voz no gana ficheros | Diff sin `n8n/` ni voz; ninguna escritura en n8n |
| 6 | Los bloqueos de seguridad y O-U7-1 se resuelven antes de los clientes generales | Lista previa del modo General (F.2): el servidor **impide** activarlo sin todo en verde | Prueba de la transición: sin la lista en verde, el General da 409 | Lista previa con evidencia guardada en la auditoría |

---

## 1. Cómo se agrupan las nueve fases originales

| Fase original | Va a | ¿Se agrupa? | Por qué |
|---|---|---|---|
| 0 · O-U7-1 | **Frente independiente** (§10) | No | Es un cambio de datos, no de código, y tiene un efecto en Sofía que exige decisión propia |
| 1 · `UltronScope` con la regla de hoy | **A.1** | **Sí, con la 3 (rutas de ULTRON)** | Mismos ficheros, misma enmienda y mismo despliegue. Van en dos commits, primero la paridad y después el endurecimiento, para poder atribuir un fallo |
| 3 · Freno absoluto | **A.1** (ficheros de ULTRON) y **A.2** (outbox y despachador) | **A.1 con la fase 1; A.2 aparte** | A.2 toca los ficheros compartidos por **todo** WhatsApp; necesita su propia ventana y su propia vuelta atrás |
| 2 · Persistencia | **B** | **Sí, con la 4 y con el código de la 6** | Un solo despliegue con migraciones y rutas. Con una plaza y las banderas apagadas no cambia nada visible |
| 4 · API y auditoría | **B** | Sí | Ídem |
| 6 · Automática e inactividad (código) | **B**, con las banderas **apagadas** | Sí | El código entra dormido; encenderlo es el bloque E, con su autorización |
| 5 · Interfaz | **C** | No | Es otro repositorio y otro despliegue |
| 7 · Canarios en real | **D** (manuales) y **E** (automáticos) | No | Riesgos distintos y autorizaciones distintas |
| 8 · Preparación del General | **F** | No | Lleva su propia lista previa y una doble aprobación |

**Resultado:** nueve fases pasan a seis bloques, más el frente de O-U7-1, con **5 despliegues de código**: A.1, A.2, B, C (CRM) y los ajustes de F si hacen falta. D y E son operación, sin código.

**Agrupación posible, pero no recomendada:** A.1 y A.2 en un solo despliegue. Ahorra una ventana, pero un fallo del outbox paralizaría todo WhatsApp justo cuando también cambia ULTRON.

---

## 2. Autorizaciones independientes necesarias (en orden)

| N.º | Autorización | Cubre | No cubre |
|---|---|---|---|
| AU-1 | Desarrollo del bloque A, en local | Código, pruebas y revisiones de A.1 y A.2 | Commit y despliegue |
| AU-2 | Commit e integración de A en `main` | Commits, enmienda del H9 (A4-20/L9-136) y subida sin forzar | Despliegue |
| AU-3 | Despliegue de A.1 | Vía E.1, en ventana | A.2 |
| AU-4 | Despliegue de A.2 | Vía E.1, en ventana propia | — |
| AU-5 | Simulacro de freno en producción | Echar el freno, comprobar las 7 rutas y soltarlo a cuatro ojos | — |
| AU-6 | Desarrollo del bloque B | Migraciones, API, plazas y auditoría | — |
| AU-7 | Commit e integración de B | Enmienda del H9 (A4-21/L9-137) | — |
| AU-8 | Despliegue de B | Guion de lotes con migraciones declaradas (rol dueño) | Encender la automática |
| AU-9 | Desarrollo, commit y despliegue del CRM (C) | Página Operación y cabecera de Mercadeo | — |
| AU-10 | Cada escalón de capacidad manual (D) | 1 → 3 → 5 → 15, cada uno con su lista de conversaciones | — |
| AU-11 | Encender la asignación automática y cada subida de capacidad (E) | — | — |
| AU-12 | **O-U7-1:** edición de los datos de los planes 2 y 4 | Corregir el JSON en el CRM | Republicar la voz, que es una autorización aparte y posterior |
| AU-13 | Promover c9.8 a PUBLISHED en el Studio (gobierno del Studio, cuatro ojos) | — | — |
| AU-14 | Seguridad | Rotación de la clave de OpenAI (procedimiento propio), revisión de los incidentes de IRON GUARD e investigación del 400 del MCP de n8n, **en solo lectura** | — |
| AU-15 | **Activación General** | Petición de una persona más aprobación de otra, con la lista previa en verde | — |

Además, cada commit que toque la zona del H9 lleva **su enmienda y el literal de su autorización**: A4-20 y siguientes.

---

## 3. Guardas de regresión comunes a todos los bloques

### 3.1 Listas de prohibidos: un commit del módulo no puede tocarlas

- **Motor comercial (condición 4):**
  - `app/Services/Marketing/Ultron/CommercialTurnPolicy.php`, `ConversationMemory.php`, `ConversationMemoryService.php`;
  - `UltronCommercialCatalog.php`, `UltronCommercialEvidence.php`, `UltronCommercialDeliveryReceipt.php`, `UltronPlansOverview.php`;
  - el compilador y los textos de `Prompts/`. **Excepción:** la comprobación de alcance de `Prompts/UltronPromptOffer.php`, que se limita a llamar a `UltronScope`.
- **n8n y voz (condición 5):** `n8n/**`, `app/Services/Voice/**`, `app/Services/Telephony/**`, `config/voice.php`, `VoiceCallPolicy.php`, `OutreachSendGate.php` y los ficheros de la voz del Studio.

**Comprobación:** `git diff --name-only <base>..<commit>` cruzado con estas listas, ejecutado por el lead antes de cada commit y registrado en el informe del bloque.

### 3.2 Suites que deben quedar en verde en cada bloque

- **Batería completa en 4 tandas** (Unit, Marketing, UltronStudio y el resto), sobre el commit real.
- **Paridad de PT-17 y de la Unidad 7:**
  - `StudioLabEngine*ParityTest`;
  - `CommercialTurnPolicyC9Test`, `CommercialTurnPolicyC1C9Test`;
  - `UltronContinuidadTrasVariosPlanesTest`, `UltronCheckCommitParityTest`, `UltronCommercialAtomicCommitTest`, `UltronCommercialDeliveryReceiptTest`, `UltronRecorridoWhatsappSimuladoTest`.
- **Puertas y alcance actuales:**
  - `UltronCommitTest`, `UltronPresenceTest`, `UltronZeroSilentTurnsTest`, `UltronTurnWatchdogTest`;
  - `MarketingAgentPauseTest`, `MarketingAgentSwitchEndpointTest`;
  - `PaymentCanaryGateTest`, `PaymentIntentRoutingTest`, `CanariosNoDivergenTest`;
  - `UltronPromptOfferEngineTest`, `UltronPublishedConfig*Test`, las de publicación del Studio;
  - `SupervisionStateTruthTest`.
- **WhatsApp:** `OutboxDeliveryTest`, `OutboxConcurrencyRecoveryTest`, **`OutboxPostgresConcurrencyTest`** (en PostgreSQL), `SendMessageTest`, `HumanTakeoverHandoverTest`, `OutboxTemplateRetryRecheckTest`.
- **Guardas:** las 17 estáticas (`*Isolation*`, `*ReadOnly*`, `*StaticGuards*`, `SecretExposure*`), `MetaTemplateRoutesTest`, `PuertasInternasSecretoAntesDelCupoTest`, la **puerta de diff del H9** (`OutreachIsolationTest`) y `AssistedQueueLadderParityTest`.
- **PostgreSQL:** toda migración y toda prueba de concurrencia nueva se pasa también en PostgreSQL. SQLite no ve lo que PostgreSQL rechaza, y pierde el `WHERE` de los índices parciales si se añade una FK a una tabla ya existente.
- **Expresiones regulares nuevas:** sonda en el PCRE 10.39 del servidor, en solo lectura.

### 3.3 Las 66 pruebas que fijan la canaria por configuración

66 pruebas hacen `config(['marketing.ultron.canary_conversation_id' => …])`.
- **En A** siguen igual: `UltronScope` lee esa clave.
- **En B** se adaptan con un ayudante de pruebas (`InteractsWithUltronCanary::concederPlaza($conversacion)`), que crea la plaza. Es un cambio mecánico que **no relaja ninguna aserción**. Un registro aparte compara las aserciones antes y después.

### 3.4 En producción, después de cada despliegue de código

- El guion de despliegue sale «SIN DESVÍOS».
- La verificación de solo lectura y la vigilancia de 15 minutos salen limpias.
- **Un mensaje real suyo en la conversación de prueba, con A1–A8.**

---

## 4. Bloque A · Correcciones críticas de seguridad

**Objetivo:** que el freno pare de verdad todas las rutas y falle cerrado, y que la canaria vacía no abra nada. **El comportamiento de producción no cambia mientras el freno esté suelto y la canaria sea la #991.**

### A.1 · Alcance explícito y freno absoluto en las rutas de ULTRON (zona del H9)

| Fichero | Cambio |
|---|---|
| `app/Services/Marketing/Ultron/UltronScope.php` (**nuevo**) | `decide(conversation, ?forUpdate): ScopeDecision`. En A **lee la configuración actual** (interruptor, freno, pausa y canaria) con una sola regla: **canaria vacía, 0 o `null` = nadie**. Se queda en `Services/Marketing/Ultron`, sin importar nada del Studio |
| `app/Services/Marketing/Ultron/UltronEventEmitter.php` | La comparación de `:84-87` pasa a `UltronScope`. Las demás puertas, igual |
| `app/Services/Marketing/Ultron/UltronCommitService.php` | `:397/:421/:450-462` pasan a `UltronScope`, **después** del cerrojo. Mismos códigos 403 |
| `app/Services/Marketing/Ultron/UltronPublishedConfig.php` | `resolve` (`:504-519`) elige la parte según `UltronScope`. Mismo resultado con la #991 |
| `app/Services/Marketing/Ultron/Prompts/UltronPromptOffer.php` | `:142-145` pasa a `UltronScope`. **Solo esa comprobación**: el resto de `Prompts/` queda intacto |
| `app/Services/Marketing/Ultron/UltronAbortLatch.php` | **Falla cerrado** (`:37-49`): ante un error de lectura se da por frenado, se registra un ERROR y se abre un incidente de IRON GUARD (`IncidentRecorder`) |
| `app/Jobs/SendUltronEventToN8n.php` (zona) | Consulta `UltronScope` antes del POST (H3): con el freno echado, 0 peticiones a n8n |
| `app/Http/Controllers/Api/Internal/UltronController.php` (zona) | `decide` consulta `UltronScope` antes de ofrecer los prompts (H4). **No** se toca `UltronDecideService::ineligibleReason()`, porque cambiaría lo que el vigía considera atendible |
| `app/Http/Controllers/Api/Internal/InternalMarketingController.php` (zona) | `send-message` con remitente `ai` consulta `UltronScope` (H5) |
| `app/Services/Marketing/MarketingManualTakeoverService.php` | El relevo toma el cerrojo `marketing:conversation:{id}` (H7) |
| `app/Console/Commands/Marketing/UltronTurnWatchdog.php` | `:166/:181-196` pasan a `UltronScope`. Mismo comportamiento: un turno mudo frena todo hasta el bloque B |
| Lectores de pantalla: `app/Services/Commercial/SupervisionService.php` (zona), `app/Services/UltronStudio/StudioEngineReadings.php`, `StudioCanaryCoherence.php`, `StudioCanaryMeasures.php`, `app/Console/Commands/MarketingAiDoctor.php`, `app/Console/Commands/Marketing/UltronPromptTrace.php` | Leen `UltronScope`. `governance.canaryOnly` sale del alcance |

**Commits:**
1. Paridad: `UltronScope` y los 6 puntos, con el mismo comportamiento.
2. Endurecimiento: H3, H4, H5, H6 y H7, más la canaria vacía.
3. Enmienda **A4-20** del H5 y **L9-136** del H9, con el literal de AU-2, el registro y el sello.

### A.2 · Revalidación en el último momento (ficheros compartidos de WhatsApp)

| Fichero | Cambio |
|---|---|
| `app/Services/Marketing/WhatsappOutboxService.php` | Revalida **todo** saliente con remitente `ai` contra `UltronScope`, el freno y la pausa **justo antes de la red**: el envío directo y el diferido, el primer intento y cada reintento (H1 y H2). Si lo rechaza, el mensaje queda en un estado final `blocked`, con el motivo y **sin reintento**: una respuesta vieja nunca sale tarde. Los salientes de personas y de plantillas no cambian |
| `app/Services/Marketing/MarketingMessageDispatcher.php` | `preparedDeliveryRefusal` (`:269-272`) pasa a `UltronScope` |

Queda un residuo inevitable: una petición ya entregada a Meta no se puede retirar. Se documenta.

### A.3 · Pruebas nuevas de A

1. **Paridad:** tabla de decisiones (conversación × interruptor × freno × pausa × canaria × estado) con la implementación anterior, conservada **solo en la prueba**, frente a `UltronScope`, en los 6 puntos. Ninguna diferencia con la canaria definida.
2. **Canaria vacía, 0 o `null`:** los 6 puntos rechazan, y el emisor no crea ningún evento.
3. **Una prueba por hueco:**
   - H1: reintento del envío directo con el freno echado → no sale;
   - H2: freno echado entre el commit y el envío → no sale;
   - H3: job con el freno → `Http::assertNothingSent`;
   - H4: `decide` con el freno → rechaza antes de ofrecer los prompts;
   - H5: `send-message` como `ai` con el freno → rechaza;
   - H6: error de la base en el freno → frenado más incidente;
   - H7: relevo y commit concurrentes, en PostgreSQL con barreras.
4. **A.2:** las de A.3.3 sobre el outbox, más `OutboxPostgresConcurrencyTest` y `OutboxDeliveryTest` sin cambios. Los salientes de personas y plantillas no se tocan.

### A.4 · Despliegue, reversión y aceptación

- **Despliegue:** A.1 por E.1, en ventana. Después A.2 por E.1, en otra ventana. Sin migraciones, rutas ni configuración.
- **Vuelta atrás:** E.1 a la versión anterior. **Si los dos están desplegados, siempre A.2 antes que A.1**, porque A.2 usa `UltronScope`.
- **Simulacro de freno (AU-5):** se echa el freno; usted envía un mensaje a la conversación de prueba; se comprueba en el registro que hay 0 eventos, 0 `decide` y 0 salientes; se suelta a cuatro ojos (por consola, hasta que exista B).
- **Aceptación de A:**
  - todas las pruebas nuevas y existentes en verde;
  - batería completa y guardas en verde;
  - despliegues «SIN DESVÍOS»;
  - simulacro superado;
  - un mensaje real con A1–A8.

---

## 5. Bloque B · Backend de estados, autorización y plazas

**Objetivo:** el alcance pasa de la configuración a la base y se añaden el modo, las plazas, las aprobaciones a cuatro ojos, la API, la auditoría y el tiempo real. **Con una plaza (#991) y las banderas apagadas, producción se comporta igual que hoy.**

### B.1 · Migraciones (solo añaden; se pasan en SQLite y PostgreSQL)

| Migración | Contenido |
|---|---|
| `…_add_operations_to_marketing_agent_settings` | Ver el desglose debajo |
| `…_create_ultron_canary_slots` | Ver el desglose debajo |
| `…_create_ultron_operation_approvals` | Cuatro ojos para soltar el freno y para el modo General. Ver el desglose debajo |
| `…_seed_canary_slot_from_env` (datos) | Si la variable de la canaria está definida: plaza 1, origen `migrated`, fijada, con la conversación de la variable. Alcance `canary` y capacidad 1 |

**Columnas que añade a `marketing_agent_settings`:**
- `scope` (`canary`, `general`; por defecto `canary`);
- `canary_capacity` (smallint, de 1 a 15 con CHECK; por defecto 1);
- `canary_auto_assign` (sí o no; por defecto no);
- `canary_auto_rate_per_hour` (por defecto 5);
- `canary_idle_minutes` (por defecto 1 440);
- `canary_long_occupancy_minutes` (aviso; por defecto 4 320);
- `general_activated_at`, `general_activated_by`, `general_approved_by`.

**Tabla `ultron_canary_slots`:**
- la tabla **nace completa**, con sus FKs;
- columnas: `id`, `uuid`, `slot_no` (CHECK de 1 a 15), `conversation_id` (FK), `lead_id`, `origin` (`manual`, `auto` o `migrated`), `pinned`, `assigned_by_type` (`admin` o `system`), `assigned_by_admin_id`, `assigned_at`, `reason`, `suspended_at`, `suspend_reason`, `released_at`, `released_by_type`, `released_by_admin_id`, `release_reason`, `client_request_id` (único), `version`, `timestamps`;
- **índices únicos parciales** sobre `(conversation_id)` y sobre `(slot_no)` cuando `released_at IS NULL`.

**Tabla `ultron_operation_approvals`:**
- `kind` (`brake_release` o `mode_general`), `requested_by`, `requested_at`, `reason`, `evidence` (json; para el General, la lista previa con su huella), `decided_by`, `decided_at`, `decision`, `expires_at`, `client_request_id` (único);
- **CHECK `decided_by <> requested_by`**.

**En producción:** las migraciones con el **rol dueño** (`ironbody-migrate --path`), como exige el runbook. La aplicación (`iron_app`) solo hace DML.

### B.2 · Código

| Fichero | Cambio |
|---|---|
| `app/Services/Marketing/Ultron/UltronScope.php` | Lee el modo y las plazas de la base, **sin caché**. La variable de la canaria deja de leerse. Admite en General solo entrantes posteriores a la activación y recientes (condición 3) |
| `app/Services/Marketing/Ultron/CanarySlots.php` (**nuevo**) | `assign`, `release`, `suspend`, `resume` y `pin`. Cerrojo `pg_advisory_xact_lock` de la reserva, más el de la conversación, más los índices parciales. Idempotencia por `client_request_id` |
| `app/Services/Marketing/Ultron/OperationsState.php` (**nuevo**) | Transiciones de modo (C.1 de la auditoría), cuatro ojos (`ultron_operation_approvals`) y la lista previa del General (F.2). Auditoría en la **misma transacción** |
| `app/Services/Marketing/MarketingAgentSwitch.php` | `present()` devuelve el modo efectivo, la capacidad y la ocupación. La pausa sigue igual (D1) |
| `app/Http/Controllers/Api/Admin/MarketingAgentController.php` | Expone esos campos, sin cambiar el contrato actual: solo añade |
| `app/Http/Controllers/Api/Admin/UltronOperationsController.php` (**nuevo**) | Ver las rutas debajo |
| `routes/marketing.php` (zona) | Las rutas de arriba, con su limitador de administración |
| `app/Support/Access/CrmPermission.php`, `app/Support/Access/AuthorizationMap.php` | Llaves nuevas (§5.4) y mapa de rutas. El token compartido no recibe ninguna |
| `app/Services/Marketing/Ultron/UltronEventEmitter.php` | Asignación automática (D6) **solo si** la bandera está encendida: prospectos, actividad reciente, exclusiones de D5 y tope de 5 por hora. Idempotente por mensaje entrante |
| `app/Console/Commands/Marketing/UltronReleaseIdleSlots.php` (**nuevo**) y `routes/console.php` | Cada 5 minutos, `withoutOverlapping` y `onOneServer`. Libera por inactividad (D7) solo sin un turno en vuelo; las plazas fijadas, nunca. Marca las ocupaciones prolongadas |
| `app/Console/Commands/Marketing/UltronTurnWatchdog.php` | D4: un turno mudo **suspende su plaza**; dos fallos **independientes** en 30 minutos echan el freno global, contando conversación y mensaje distintos, nunca un reintento del mismo turno |
| `app/Console/Commands/Marketing/UltronAbortCommand.php` | La consola sigue como respaldo; soltar por consola también deja constancia en las aprobaciones |
| `StudioEngineReadings.php` | `governance.canaryOnly` se deriva del modo, sin deriva en `publication-check` |
| Pruebas | El ayudante `InteractsWithUltronCanary` y la adaptación de las 66 pruebas (§3.3) |

**Rutas de `UltronOperationsController`:**
- `GET admin/ultron/operations` (estado, plazas, salud y contadores);
- `GET …/operations/events`;
- `POST …/slots` (asignar), `…/slots/{uuid}/{release,pin,unpin,suspend,resume}`;
- `PUT …/settings` (capacidad, automática, inactividad);
- `POST …/mode` (Canarios o Desactivado; General solo con la aprobación);
- `POST …/brake/engage`;
- `POST …/approvals` (pedir: soltar el freno o el General) y `POST …/approvals/{uuid}/decide`;
- tema SSE `ultron.operations`.

### B.3 · Pruebas nuevas de B

1. **Migraciones:** suben y bajan en SQLite y PostgreSQL. Los índices parciales existen en los dos motores: se compara `pg_indexes` y `sqlite_master`.
2. **Siembra:** con la variable = 991, plaza 1 = #991 y **todas las decisiones idénticas a A** (la paridad de A, ahora desde la base).
3. **Concurrencia en PostgreSQL con barreras:** 100 asignaciones simultáneas nunca superan la capacidad; la misma conversación dos veces da una sola plaza; asignar contra liberar no deja dos plazas vivas.
4. **Cuatro ojos:** la misma persona no puede aprobar su propia petición (CHECK y servicio); las peticiones caducan; la aprobación es idempotente.
5. **Transiciones:** el General sin la lista o sin la aprobación da 409. Bajar de modo siempre funciona. Soltar el freno con huérfanos en la ventana da 409.
6. **Permisos:** 403 sin la llave en cada ruta; el token compartido, 403.
7. **Auditoría:** cada acción humana deja una fila en `audit_logs` o en `ultron_studio_audit_events`, en la misma transacción. Una acción fallida no deja auditoría de éxito.
8. **Inactividad:** no libera con un turno en vuelo; las fijadas no caducan; los avisos de ocupación prolongada; la memoria, los mensajes y las acciones quedan intactos (comparación de huellas antes y después).
9. **Automática:**
   - apagada por defecto;
   - tope de 5 por hora;
   - **exclusiones:** asignada a una persona, revisión pendiente (D5), relevo, no contactar, cerrada, canario de cobro y no prospecto;
   - idempotente.
10. **Vigía:** suspensión por plaza; freno global con dos fallos independientes en 30 minutos; un reintento duplicado no cuenta.
11. **No retroactividad:** un entrante anterior a la activación o más viejo que N minutos no se admite en el General; la reproducción de webhooks antiguos no genera turno.

### B.4 · Llaves nuevas

| Llave | Para qué | Por defecto la tiene |
|---|---|---|
| `ultron.operations_view` | Ver Operación | Propietario y superadministración |
| `ultron.operations_manage` | Plazas, capacidad, automática y los modos Canarios y Desactivado | Propietario y superadministración |
| `ultron.brake_engage` | **Echar** el freno: inmediato (D3) | Propietario, superadministración y quien usted designe |
| `ultron.brake_release` | Pedir o aprobar soltar el freno, siempre con dos personas distintas | Propietario y superadministración |
| `ultron.mode_general` | Pedir o aprobar el General, siempre con dos personas distintas (D9) | Solo el propietario y una segunda persona que usted designe |

La pausa (Desactivado) sigue con `marketing.agent.manage`.

### B.5 · Despliegue, reversión y aceptación

- **Despliegue:** guion de lotes con las **migraciones declaradas**, `--rutas`, la tarea programada nueva declarada en `schedule:list` y `--llamadas=abiertas`.
- **Vuelta atrás:** la del guion (código y cachés). Las migraciones solo añaden: las tablas quedan sin uso y no hay que bajarlas. **La variable de la canaria se mantiene en el entorno** hasta aceptar B, para que volver a A siga funcionando.
- **Aceptación de B:**
  - con la plaza 1 (#991), un mensaje real con A1–A8, idéntico a hoy;
  - la API, los permisos, la auditoría y el SSE, comprobados en producción en solo lectura;
  - las banderas, apagadas;
  - batería completa, suites de PostgreSQL y guardas en verde.

---

## 6. Bloque C · Interfaz profesional en ULTRON STUDIO

| Fichero del CRM | Cambio |
|---|---|
| `modules/ultron-studio/studio-operations-page.ts` (**nuevo**) y su `.scss` | Página `/marketing/ultron-studio/operacion` con los tokens `--us-*` y los kits `ig-*` y `lab-*` |
| `modules/ultron-studio/operations/*.ts` (**nuevos**) | Ver las piezas debajo |
| `modules/ultron-studio/studio-operations-api.service.ts` (**nuevo**) | Patrón de `MarketingAgentService`: el servidor manda, se descartan las versiones viejas y el SSE avisa para releer |
| `app.routes.ts` | La ruta nueva, con la guarda `ultron.operations_view` |
| `modules/ultron-studio/ultron-studio-page.ts` | La pestaña «Operación» en la cabecera |
| `modules/components/marketing-agent-switch.ts` y `services/marketing-agent.service.ts` | Muestran el modo efectivo y el freno; conservan **solo** «Desactivar» más el enlace a Operación |
| `models/permissions.enum.ts` | Las llaves de B.4 |
| `services/studio-stream.service.ts` | El tema `ultron.operations`, con sondeo de respaldo de 60 s |

**Piezas de `modules/ultron-studio/operations/`:**
- franja de estado;
- tabla de plazas;
- diálogo de asignar, con la elegibilidad en verde y rojo;
- línea de tiempo de eventos;
- panel del freno: echar al instante, con motivo; soltar como petición más aprobación;
- la lista previa y la petición del General: el texto «ACTIVAR MODO GENERAL», el motivo y la aprobación de una segunda persona;
- ajustes: capacidad de 1 a 15, automática, inactividad y aviso de ocupación.

**Se reutilizan:** `ib-dialog`, `ib-reason-dialog`, `us-live-indicator`, `activation-state`, `clientRequestId` y los `can` del servidor, más el patrón de `ca-panel` (cuando falta una llave, la nombra).

**No se reinstala el Inbox.** El relevo se hace desde la tabla de plazas con las rutas `takeover` y `release` existentes.

**Pruebas:**
- vitest de componentes con clases reales;
- recorrido de extremo a extremo con la API interceptada (el interceptor responde los `OPTIONS` con CORS);
- accesibilidad: foco, etiquetas y teclado;
- diseño adaptable;
- capturas en el build de producción.

**Despliegue y reversión:** build sellado en el Mac y `deploy-crm.sh` (rsync sin `--delete`). Para volver, el paquete anterior.

**Aceptación de C:**
- revisión visual por usted;
- cada acción funciona según su permiso;
- echar el freno es inmediato;
- soltarlo y el General exigen a una segunda persona;
- el botón del General está deshabilitado hasta tener la lista previa en verde;
- la cabecera de Mercadeo es coherente con Operación.

---

## 7. Bloque D · Pruebas con canarios manuales (operación, sin código)

| Escalón | Qué | Prueba | Duración | Aceptación |
|---|---|---|---|---|
| D.0 | Plaza 1 = #991 (migrada) | Un mensaje suyo con A1–A8 | — | Idéntico a hoy |
| D.1 | Capacidad 3: dos conversaciones de prueba más, que usted elige, fijadas | Sus mensajes en las tres, sin mezclarse; simulacro de freno con 3 plazas | 24–48 h | A1–A8 en cada una; 0 cruces de memoria; 0 turnos mudos; el freno para las tres |
| D.2 | Capacidad 5: conversaciones reales elegidas por usted (prospectos), sin fijar | Inactividad real (24 h): la plaza se libera y la memoria queda intacta | 48 h | Liberación correcta; huellas de memoria iguales; avisos de ocupación |
| D.3 | Capacidad hasta 15, manual | Muestra de turnos valorada por usted; gasto por turno | 72 h | Los umbrales de F.3 (gasto, errores, turnos mudos) |

Cada escalón necesita **su autorización (AU-10)** y la lista de conversaciones. Si algo falla: bajar la capacidad, desactivar o echar el freno.

---

## 8. Bloque E · Pruebas con canarios automáticos (operación, sin código)

| Escalón | Qué | Duración | Aceptación |
|---|---|---|---|
| E.1 | La automática encendida (AU-11), con capacidad 5 y tope de 5 por hora; prospectos con actividad reciente; las exclusiones de D5 | 72 h | Auditoría del **100 %** de las admisiones: 0 no elegibles, 0 sobreasignaciones, liberación correcta, suspensiones del vigía correctas |
| E.2 | Capacidad 15 | 72 h | Lo mismo, más el gasto y la carga dentro de los umbrales; las frases prohibidas medidas en real (G9) |

Si algo falla: se apaga la automática y las plazas automáticas se liberan sin tocar las manuales.

---

## 9. Bloque F · Preparación y activación General

### F.1 · Requisitos previos, cada uno con su autorización

| Bloqueo | Cómo se levanta | Autorización |
|---|---|---|
| G1, el freno | Bloque A aceptado, con el simulacro | AU-3 a AU-5 |
| G2, Legacy fuera de la canaria | Promover c9.8 a PUBLISHED, la parte `rest`, con evidencia y el compilador igual | AU-13 |
| G3, O-U7-1 | §10 | AU-12 |
| G4, la canaria vacía | Bloques A y B | — |
| G5, el vigía | B (por conversación) más el umbral global para el General | — |
| G6, la atención humana | Exclusiones (D5), pausa de cortesía tras una respuesta humana y relevo desde Operación | — |
| G7, el gasto | Tope diario y alerta; **bajada automática a Canarios** si se supera | Fijar las cifras |
| G8, la seguridad | Rotación de la clave, incidentes de IRON GUARD e investigación del 400 de n8n | AU-14 |
| G9, las frases prohibidas | Medición en D y E | — |

### F.2 · Lista previa que el servidor exige para activar el General

Se calcula en el momento y se guarda con su huella en la aprobación. El servidor exige:
- freno suelto y 0 huérfanos;
- PUBLISHED verificada, con `publication-check` en 0;
- el catálogo con `benefits_available` en todos los planes vendibles;
- la versión del código con A y B;
- el vigía activo en el modo General;
- el tope de gasto configurado;
- 0 incidentes graves abiertos;
- la llave rotada (hecho declarado por usted y registrado);
- los últimos 7 días de canarios sin turnos mudos.

### F.3 · La activación y la primera etapa

- **Petición:** la persona 1 hace la petición, con el texto, el motivo y la lista en verde. La **persona 2 aprueba**. Entonces el modo pasa a General, se audita, se guarda `general_activated_at` y se avisa por SSE.
- **Recomendación: un General escalonado.**
  - **F.3a**, solo las conversaciones **nuevas**, cuyo primer entrante es posterior a la activación;
  - **F.3b**, después, todas las elegibles, en su siguiente entrante.

  En ninguno de los dos se responde nada anterior (condición 3).
- **Umbrales de las primeras 24 h, con bajada automática a Canarios:** turnos mudos, errores 5xx, respaldos, gasto por hora y relevos.
- **Aceptación de F:** 24 h dentro de los umbrales; auditoría del 100 % de las primeras 50 conversaciones; 0 respuestas retroactivas; 0 en atención humana.

---

## 10. Frente independiente · O-U7-1

**Causa verificada:** el texto de `plans.benefits` es JSON inválido.
- **Plan 2:** le falta el `[`.
- **Plan 4:** está truncado al final.

`UltronCommercialCatalog::benefitLines()` falla cerrado a propósito, y el modelo no recibe esos beneficios.

**Pasos:**
1. Respaldo en solo lectura de las dos filas.
2. Corregir los dos textos con el editor de planes del CRM, que guarda JSON válido (`PlanController.php:928-933`).
3. Comprobar en solo lectura que la captura c9 da `benefits_available=true` para los planes 2 y 4.
4. El siguiente turno de la conversación de prueba sin `catalogue_support_incomplete` para ellos.

**Pruebas (código, con la autorización de desarrollo de A o B):**
- `fromRows` con los bytes reales en rojo y con los limpios en verde;
- un turno c9 que dice un beneficio del Plan Mensual: lo confirma y lo guarda en la memoria;
- la variante en viñetas, para decidir si hace falta tocar algo más;
- la no regresión de PT-17: la lista y los precios, idénticos.

**Efecto que debe conocer: Sofía.**
- El catálogo **publicado** de la voz guarda las cadenas antiguas, y Sofía compara por coincidencia exacta.
- Tras la corrección, **Sofía dejará de decir los beneficios de los planes 2 y 4 hasta que se republique la voz**, cosa que usted no autoriza ahora (D10).
- Falla en el lado seguro, porque dice menos, no algo falso. Hoy no hay llamadas, con el freno de voz echado, así que el efecto es latente.
- **Necesito que lo tenga en cuenta al autorizar AU-12.**

**Otros efectos:**
- un turno en vuelo recibirá una vez `stale_decision`/`catalog_changed`, solo en las conversaciones con plaza;
- la lista fija y los precios no cambian.

---

## 11. Orden, dependencias y calendario orientativo

```
O-U7-1 (AU-12) ───────────────────────────────────────────────────────┐
Seguridad (AU-14: clave, IRON GUARD, 400 de n8n) ─────────────────────┤
A.1 → A.2 → simulacro → B → C → D (1→3→5→15) → E (5→15) → F (lista previa, AU-13, AU-15)
```

| Bloque | Trabajo | Observación en real |
|---|---|---|
| A | 2–3 jornadas | 1 día, con el simulacro |
| B | 3–4 jornadas | 1 día |
| C | 2–3 jornadas | Su revisión visual |
| D | — | 1–2 semanas |
| E | — | 1 semana |
| F | 1–2 jornadas de lista previa y ajustes | 24 h de umbrales |

Son estimaciones.

**Equipo para la implementación** (cuando lo autorice), con **como máximo 3 agentes a la vez**:
- `backend` y `database-specialist` para A y B;
- `api-security-specialist` y `security` para revisar A y B;
- `frontend` para C;
- `tester` en todos los bloques;
- `reviewer` como puerta final;
- `devops` para los despliegues.

---

## 12. Lo que queda abierto en este plan

1. **Sofía y O-U7-1:** ¿acepta que Sofía deje de decir los beneficios de los planes 2 y 4 hasta una republicación futura de la voz, o prefiere aplazar O-U7-1 hasta autorizar esa republicación? Si se aplaza, el General sigue bloqueado.
2. **A.1 y A.2:** ¿por separado (recomendado) o en un solo despliegue?
3. **El General escalonado (F.3a y F.3b):** ¿lo adopta?
4. **Las cifras de G7:** tope de gasto diario y por hora, y los umbrales de bajada automática.
5. **Quién tiene cada llave nueva:** la segunda persona para soltar el freno y para el General.
