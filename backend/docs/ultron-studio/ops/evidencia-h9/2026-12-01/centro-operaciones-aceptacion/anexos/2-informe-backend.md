# Auditoría de ULTRON: base para el control operativo (solo lectura)

He leído todo en el código de `/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/u7-paso-1/backend/`; las rutas de abajo son relativas a esa carpeta. Lo que no leí va marcado como [NO VERIFICADO].

**Conclusión:** la limitación de «una sola conversación» es la misma comparación `(int)$canario !== (int)$conversation->id`, copiada en 6 puntos de decisión. Además, el freno no es absoluto: hay al menos 4 caminos por los que una respuesta puede salir o un turno avanzar con el freno echado (§3).

## 1. Recorrido de un mensaje entrante

| fichero:línea | qué hace |
|---|---|
| `routes/api.php:650` | `POST webhooks/meta` → `WebhookMetaController@receive` |
| `Http/Controllers/Api/WebhookMetaController.php:79,102,123,134` | Comprueba la firma, guarda el evento al momento (descarta duplicados por hash), contesta 200 al duplicado y encola `ProcessMetaWebhookEvent` |
| `Jobs/ProcessMetaWebhookEvent.php:53-54,254,264` | Cola `whatsapp-high`; `resolveLead` y `ensureConversation` (`Services/Meta/MetaLeadService.php:68-91`: gana la abierta, luego la más reciente, luego el id mayor; si no hay ninguna, crea una `open` con `ai_enabled=true`) |
| `…ProcessMetaWebhookEvent.php:291` | Cerrojo `marketing:conversation:{id}` (30 s, espera hasta 10 s) |
| `Services/Meta/MetaConversationService.php:28-85` | Guarda el mensaje; `meta_message_id` es único; actualiza `last_inbound_at`; **no reabre una conversación cerrada** |
| `Services/Marketing/MarketingInboundMessageRouter.php:55-76,98-116,133` | Aparta lo no legible, procesa la reapertura del consentimiento y llama a `UltronEventEmitter::emit` (si falla, no tumba el mensaje) |
| `Services/Marketing/Ultron/UltronEventEmitter.php:137,156,191,206` | Aplica las puertas, crea `marketing_automation_events` (clave única = wamid), encola `SendUltronEventToN8n` y muestra «escribiendo…» |
| `Jobs/SendUltronEventToN8n.php:44-45,78,94,112-121` | Cola `commercial`; vuelve a mirar el interruptor y la pausa; POST a n8n con bearer y firma HMAC; 3 intentos |
| `routes/marketing.php:44-46,94,96,98,118`; `routes/api.php:1953`; `marketing.php:64` | Middleware `automation.internal` con limitadores propios; rutas `ai/decide`, `ai/commit`, `ai/ultron/incidents` y `ai/check` (este con su propio cubo); `context/{lead}` (con `throttle:120,1`); `ai/doctor` |
| `Http/Controllers/Api/Internal/UltronController.php:106,130,151-155` | Decide: 422 si no es atendible; marca `superseded` si llegó un mensaje más nuevo; ofrece prompts. Llega a `UltronDecideService.php:399`, que emite el token (`:504`, vida de 120 s en `UltronDecideToken.php:27`) |
| `UltronCommitService.php:227,239,249-263,353` | Commit: idempotencia, mismo cerrojo de conversación, ruta atómica (transacción, `lockForUpdate` y envío diferido) y `execute()` |
| `MarketingMessageDispatcher.php:41,172,187-191,209` → `WhatsappOutboxService.php:93` | El saliente se guarda como `queued` antes de ir a la red; en el diferido entra por `deliverPrepared` |
| `routes/console.php:305-308` | `marketing:retry-outbox` corre cada minuto |

## 2. Qué decide hoy si ULTRON atiende una conversación

**Puertas del emisor** (`UltronEventEmitter.php:47-120`), en este orden:

`ultron_disabled` (:47) · `ultron_aborted` (:59) · `agent_paused` (:69) · `not_canary_conversation` (:84-87) · `lead_missing` · `channel_not_supported` · `not_inbound` · `not_from_lead` · `do_not_contact` (:103) · `human_takeover`, solo si el origen es `manual` (:106) · `ai_disabled` (:109) · `reaction_not_actionable` · `no_readable_text` (:118).

**Puertas de decide, commit y vigía** (`UltronDecideService.php:101-147`):

`lead_missing` · `message_not_in_conversation` · `message_not_inbound` · `message_not_from_lead` · `conversation_closed` (:117) · `do_not_contact` · `human_takeover` · `ai_disabled` · `agent_paused` (la última, :142).

- Estas puertas **no miran el interruptor, el freno ni el canario**.
- El emisor, a la inversa, **no mira si la conversación está cerrada**: una cerrada genera evento y decide responde 422.

**Configuración**

- `enabled` sale de `config/marketing.php:35`.
- `payment_canary_conversation_id` (:49) es un entero; 0 significa que no hay canario de cobro. Se aplica en `SalesPaymentReadinessService.php:77-98`.
- `canary_conversation_id` (:83-86): **si está vacío vale `null`, y `null` significa sin restricción**.
- Las dos claves de canario salen del entorno. Cambiarlas exige recachear la configuración y reiniciar la cola (`database/migrations/2026_09_20_050000_create_ultron_aborts_table.php:10-14`).

**Dónde está la limitación de «una conversación»**

| fichero:línea | efecto |
|---|---|
| `UltronEventEmitter.php:84-87` | No nace el evento |
| `UltronCommitService.php:450-462` | 403 `not_canary_conversation` |
| `MarketingMessageDispatcher.php:269-272` | `not_canary`, solo en el envío diferido |
| `UltronPublishedConfig.php:504-519` | La canaria recibe la parte `canary` (o `rest` si esa está vacía); las demás reciben `rest` solo si `studio_config=all`; si no, `out_of_scope` |
| `Prompts/UltronPromptOffer.php:142-145` | Fuera de la canaria: Legacy con motivo `out_of_scope` |
| `Console/Commands/Marketing/UltronTurnWatchdog.php:166,181-196` | El vigía solo echa el freno por turnos mudos de la canaria |

Además la leen, solo para mostrarla: `Commercial/SupervisionService.php:95-105,133,191`, `MarketingAgentSwitch.php:229`, `StudioEngineReadings.php:196`, `StudioCanaryCoherence.php:169-171`, `StudioCanaryMeasures.php:274`, `MarketingAiDoctor.php:77-78` y `UltronPromptTrace.php:41`.

## 3. Revalidación antes de enviar

**Orden de comprobaciones en el commit** (`UltronCommitService.php`):
1. Idempotencia (:227, :363).
2. Cerrojo `marketing:conversation:{id}` (:239); en la ruta atómica, además `lockForUpdate` de la conversación (:259).
3. Relectura del estado (:373).
4. Interruptor → 403 (:397); freno → 403 (:421); canario → 403 (:450).
5. Sello del Studio (:484), que no es una puerta.
6. `ineligibleReason`: si falla, deja una fila `blocked` (:487).
7. Relevo por un mensaje más nuevo (:493).
8. Token: fase, transiciones y versión de la base de conocimiento; si no cuadra, 422 `stale_decision` (:503-519).
9. Catálogo (:525-538) y autorización de la derivación a una persona (:720-729).

**Orden de comprobaciones en el outbox** (`WhatsappOutboxService.php`):
1. Cerrojo de caché de 300 s (:95).
2. Si ya tiene `meta_message_id`, no se reenvía nunca (:116); si está `dead`, tampoco (:131).
3. **Solo si `outbox_deferred`**: `preparedDeliveryRefusal` (:136 → `MarketingMessageDispatcher.php:236-295`). Revisa no contactar, números hermanos, cambio de destinatario, interruptor, freno, canario, `ineligibleReason`, catálogo y relevo.
4. Relevo humano manual, solo para mensajes con `sender=ai` (:151, :449-460).
5. Pausa del agente, juzgada por la fecha de creación del mensaje (:179).
6. Reclamo dentro de una transacción con el protocolo `whatsapp-outbox/2` (:254, :353-397). Si el reclamo caduca, el mensaje queda `unknown` y no se reenvía.

`OutreachSendGate` (`Services/Outreach/Run/OutreachSendGate.php:36`) **no está en el camino de ULTRON**; solo lo usan los canales de Outreach.

**Huecos encontrados** (por ellos el freno no es absoluto):
1. El envío diferido solo se usa si el turno es del Studio con compilador ≥9, sin pago y sin otras herramientas (`UltronCommercialCatalog.php:30-34`; `UltronCommitService.php:249-252`). Todo turno Legacy usa el envío directo (:2397-2404, :3058, :3277, :3883). **Sus reintentos no vuelven a mirar el interruptor, el freno ni el canario.** En modo General, todos los no canarios serían Legacy.
2. Entre las puertas (:397-462) y el envío síncrono del mismo commit, un freno echado en esos segundos no se ve.
3. `SendUltronEventToN8n` no mira el freno ni el canario (:78, :94). Un evento nacido antes del freno sigue a n8n; el gasto de modelo ocurre aunque el commit lo pare.
4. `ai/decide` no mira el interruptor, el freno ni el canario, y puede llamar al modelo (`UltronController.php:85`).
5. `internal/marketing/send-message` (`routes/api.php:1950`, `InternalMarketingController.php:170-258`) envía como `ai` sin interruptor, freno ni canario.
6. El freno falla abierto: ante cualquier `QueryException`, ULTRON se da por «no frenado» (`UltronAbortLatch.php:37-49`). La pausa, en cambio, falla cerrada (`MarketingAgentSwitch.php:72-85`).
7. El relevo humano (takeover) se guarda sin el cerrojo de conversación (`MarketingManualTakeoverService.php:80-88`). El outbox lo cubre, salvo un envío que ya esté en vuelo.

## 4. El control que usa el CRM en «Mercadeo»

- **Rutas:** `GET/PUT admin/marketing/agent` y su canal en vivo (SSE) en `routes/marketing.php:342-346`.
- **Controlador:** `MarketingAgentController.php:39-60`; el PUT exige sesión de una persona (:45).
- **Qué persiste:** `MarketingAgentSwitch::set` (:157-205) guarda en `marketing_agent_settings` (fila única, sin caché). Bloquea la fila, sube la versión y escribe en `audit_logs` dentro de la misma transacción, con el evento `marketing.agent.state_changed`.
- **Permisos:** cambiarlo pide `marketing.agent.manage`; leerlo, `marketing.view` (`AuthorizationMap.php:338`).
- **Qué no puede cambiar el CRM:** `present()` (:213-233) muestra el interruptor, el alcance y el freno, pero solo para leer. El freno solo se echa o se suelta por consola con `ultron:abort --engage/--release --by=` (`UltronAbortCommand.php:22-63`).
- **Por conversación:** el Inbox tiene `takeover`, `release`, `release-to-ai` y `status` (`routes/marketing.php:172-181`; `MarketingInboxController.php:290-360,436-456`). La constancia del takeover queda en `marketing_ai_actions` (`MarketingManualTakeoverService.php:90-97`), no en `audit_logs`. La auditoría del `release` está [NO VERIFICADO].

## 5. Versiones y publicaciones del Studio

- **Estados** (`StudioVersionStatus.php:26-35`): llegan hasta APPROVED y siguen con CANARY, PUBLISHED, RETIRED y ROLLED_BACK. Como mucho hay una CANARY y una PUBLISHED a la vez, por índices únicos parciales (:20-22).
- **Tabla `ultron_studio_publications`** (migración `2026_10_25_100001`): solo admite inserciones; `seq` es único y la cabeza es el `seq` máximo. Guarda `client_request_id` (único), `action`, `effective_json` (los bytes firmados), `effective_hash` y `signature`.
- **Acciones** (`StudioPublications.php`): publicar (:176) pasa APPROVED→CANARY; promover (:293); revertir (:406); volver a Legacy (:509).
- **Lectura del motor** (`UltronPublishedConfig.php`): lee la cabeza (:361-374), verifica (:382-397) con una firma HMAC derivada de la `APP_KEY` (:309-312, :576-587) y elige la parte en `resolve` (:504-519). Cada parte declara `governance.canaryOnly` y `governance.enabled` (:166-171).
- **Compilador y huella** (`UltronPromptOffer.php:168-187`): exige que la base y la versión del compilador firmadas coincidan con las del código, recompila y compara `bundleHash`. Lo que se ofreció viaja firmado en el token, en el campo `sp` (:212-254).
- **Cómo se elige la versión de la canaria:** por la clave `MARKETING_ULTRON_STUDIO_CONFIG` (`off`, `canary` o `all`) y la de prompts (`off` o `canary`). La canaria recibe la parte `canary` de la cabeza; si no cuadra el compilador, recibe Legacy.
- **`ultron-studio:publication-check`** (`PublicationCheckCommand.php:31-79`): sale con error si la cabeza no verifica o si hay deriva respecto a `StudioEngineReadings.php:186-222`. Ahí `governance.canaryOnly` vale «canario distinto de `null`» (:196). Solo se programa si está activo el monitor (`routes/console.php:414-432`).

## 6. Mecanismos reutilizables

- **Banderas en base de datos, sin caché:**
  - `marketing_agent_settings`: el interruptor de pausa.
  - `ultron_aborts`: una fila abierta significa «parado»; soltarlo es siempre humano.
  - `outreach_brakes` (`Outreach/Run/OutreachStop.php:17-128`): un freno abierto por alcance (`obrk_one_open`), cuatro ojos y abre incidente.
- **Ya existe un registro de canarios**, `ultron_studio_canary_numbers` (`StudioCanaryNumbers.php:22-50,188-320`). No sirve tal cual (§7):
  - Tiene estados pendiente → autorizado → activo → revocado, con cuatro ojos y transiciones condicionadas (`StudioCanaryNumber.php:145-160`).
  - Su tope usa un cerrojo consultivo (`StudioIntegrations.php:147-153`) y **está limitado a 1–10** (:113-118).
  - Va por teléfono, no por conversación, y **el motor no lo lee**.
- **Auditoría:** `audit_logs` vía `AuditTrail::record` (`AuditTrail.php:46-71`), que exige persona; `ultron_studio_audit_events`; `marketing_ai_actions`.
- **Permisos:** la base está en `CrmPermission::byRole()` y `role_permissions` la ajusta encima (`CrmPermission.php:276-283`). Las rutas se mapean a llaves en `AuthorizationMap` (:316-338 y :713-801). El token compartido no recibe nada de `ultron` (`CrmPermission.php:274`).
- **Concurrencia:** cerrojo de conversación (ingesta :291, commit :239); `lockForUpdate` (`UltronCommitService.php:259`, `MarketingAgentSwitch.php:160`, `WhatsappOutboxService.php:356`, `IncidentRecorder.php:37`); `pg_advisory_xact_lock` (`StudioIntegrations.php:151`); `ShouldBeUnique` + `WithoutOverlapping` (`SendUltronEventToN8n.php:28,60`).
- **Tareas programadas** (`routes/console.php`): vigía cada 5 min (:382-388), retry-outbox cada minuto (:305), replay-webhooks cada 5 min (:284) e `iron-guard:scan` cada 5 min (:328).
- **IRON GUARD:** `IncidentRecorder.php:29-51` agrupa por clase de problema; ULTRON alimenta incidentes desde `UltronController.php:439-508` y desde el vigía (:111, :137).
- **«Libro de autorizaciones»:** existe `Models/WorkforceAuthorizationCode.php` [NO VERIFICADO].

## Tablas y columnas implicadas

- `marketing_conversations`: `status`, `ai_enabled`, `human_takeover`, `human_takeover_source`, `manual_takeover_at/by`, `last_inbound_at`, `last_outbound_at`, `last_message_at`, `memory`, `summary`, `assigned_to_admin_id`.
- `marketing_messages`: `direction`, `sender_type`, `meta_message_id`, `status`, `send_attempts`, `next_attempt_at`, `metadata` (`outbox_deferred`, `ai_action_id`, `origin`, `outbox_delivery`).
- `marketing_automation_events`: `status`, `idempotency_key` (único), `decide_outcome`.
- `marketing_ai_actions`: `source_type`, `source_event_id`, `status`, `metadata`.
- Además: `marketing_agent_settings`, `ultron_aborts`, `ultron_studio_versions`, `ultron_studio_publications`, `ultron_studio_canary_numbers`, `ultron_studio_audit_events`, `audit_logs`, `incidents`, `role_permissions`, `outreach_brakes`.

## Claves de configuración (solo nombres)

- Entorno: `MARKETING_ULTRON_ENABLED`, `MARKETING_ULTRON_CANARY_CONVERSATION_ID`, `MARKETING_ULTRON_PAYMENT_CANARY_CONVERSATION_ID`, `MARKETING_ULTRON_PAYMENT_LINKS_ENABLED`, `MARKETING_ULTRON_WEBHOOK_URL`, `MARKETING_ULTRON_TIMEOUT`, `MARKETING_ULTRON_STUDIO_CONFIG`, `MARKETING_ULTRON_STUDIO_PROMPTS`, `MARKETING_INBOUND_AUTO_ANALYZE`, `MARKETING_AGENT_ENABLED`, `WHATSAPP_OUTBOX_*`.
- Config de Laravel: `automation.webhook_secret`, `automation.internal_secret`, `ultron_studio.integrations.canary.max_active`, `ultron_studio.monitor.enabled`.

## 7. Dónde se enchufaría un conjunto de plazas canarias con el menor cambio

1. **Un solo criterio para «tiene plaza».** Crear algo como `UltronScope::admits($conversationId)` dentro de `Services/Marketing/Ultron`, sin importar nada del Studio para respetar la frontera de `UltronPublishedConfig.php:23-29`. Sustituiría la comparación en los 6 puntos de §2. El propio código ya exige que commit y lector usen el mismo criterio (`UltronPublishedConfig.php:498-500`).
2. **Guardar el estado en la base, sin caché**, con el patrón de `MarketingAgentSwitch`: una fila de modo (`off`, `canary` o `general`) con versión y auditoría en la misma transacción, y una tabla de plazas. Para la tabla: `conversation_id` único entre las vivas, número de plaza del 1 al 15 único, origen (manual o automático) y los campos de liberación. Así un cambio no exige recachear ni reiniciar. `MARKETING_ULTRON_ENABLED` quedaría como techo que solo puede apagar.
3. **Freno con prioridad absoluta.** Añadirlo en `SendUltronEventToN8n` (:78-106), en `decide`, en `send-message` y en los reintentos del envío no diferido (hueco 1). Hacer que falle cerrado (`UltronAbortLatch.php:37-49`).
4. **Asignación automática** dentro de `emit()`, que ya corre bajo el cerrojo de la conversación. El cupo de 15 se controla con cerrojo consultivo, recuento e índice único, como en `StudioCanaryNumbers.php:195-199`.
5. **Liberación por inactividad** con una tarea `withoutOverlapping(10)->onOneServer()` que use `last_inbound_at` y `last_outbound_at`. Debe tomar el mismo cerrojo de conversación y no liberar con un turno en vuelo (eventos `pending` o `sent` sin desenlace, salientes `queued` o en vuelo). Liberar solo marca la plaza: `memory` (`ConversationMemoryService.php:114,258`), `summary` y el historial quedan intactos.
6. **Relevo humano:** ya lo respetan `ineligibleReason` y el outbox. Falta decidir si una plaza en relevo humano ocupa cupo.
7. **Studio:** `resolve` y `UltronPromptOffer` pasarían a «tiene plaza». `governance.canaryOnly` debe reflejar el modo; si no, `publication-check` dará deriva. El registro `ultron_studio_canary_numbers` no sirve directamente: va por teléfono y su tope máximo es 10, no 15.
8. **No mezclar el canario de cobro** con las plazas: es la puerta del dinero.
9. **El vigía hoy frena todo ULTRON** por un turno mudo de la canaria (:181-196). Con 15 plazas hay que decidir si un turno mudo frena todo o solo suspende su plaza.