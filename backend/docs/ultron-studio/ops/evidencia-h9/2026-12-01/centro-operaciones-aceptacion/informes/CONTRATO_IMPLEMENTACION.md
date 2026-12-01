# Centro de Operaciones de ULTRON STUDIO · contrato de implementación (01-12-2026)

Es la fuente única para los agentes A, B y C. Están en los mismos documentos, si hace falta: `ARQUITECTURA_CONTROL_OPERATIVO.md` (auditoría) y `PLAN_MAESTRO_IMPLEMENTACION.md` (plan). **No se rediseña nada de lo que aquí está fijado.**

## 0. Base y ramas

- **Cimientos ya confirmados:** `db838555`, en la rama `feat/ultron-operaciones`, sobre `main` `0e197c1f`, en el árbol `_worktrees/ultron-ops`.
  - Las migraciones `2026_12_01_100001` a `100005`.
  - Los modelos `UltronCanarySlot`, `UltronOperationApproval`, `UltronOperationEvent` (con `::record()`) y `MarketingAgentSetting` ampliado.
  - `app/Services/Marketing/Ultron/UltronScope.php` y `ScopeDecision.php`.
  - `CanaryAutoAdmission.php`, todavía sin lógica.
  - `tests/Concerns/InteractsWithUltronOperations.php`, con `ultronSoloCanaria()` y `ultronSinAlcance()`, y `TestCase`, que arranca cada prueba en **modo General explícito**.
  - `UltronScopeTest`: 13 pruebas en verde.
- **Árboles de trabajo:**

  | Agente | Árbol | Rama |
  |---|---|---|
  | A (backend, seguridad) | `_worktrees/ultron-ops-a` | `feat/ultron-operaciones-a` |
  | B (backend, operación) | `_worktrees/ultron-ops-b` | `feat/ultron-operaciones-b` |
  | C (CRM) | `_worktrees/ultron-ops-crm` | `feat/ultron-operaciones`, desde `744dfc2` |

- **Pruebas del backend:** desde `backend/`, `python3 -I storage/test-results/pt17-guardas-integracion-20261128/run-tests.py --no-logging <ficheros>`. Usa SQLite en memoria, IA falsa y red solo local.
  - **Una sola PHPUnit por árbol.**
  - Hay PostgreSQL local de pruebas en `127.0.0.1:55432`, usuario `ironbody`, sin contraseña. Cada agente crea **su propia** base: `ultron_ops_a_test` o `ultron_ops_b_test`.
- **Commits:** en su rama, tras pasar sus pruebas, con las líneas `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` y `Claude-Session: https://claude.ai/code/session_01X8FX3k99KGLKfgiKShUNUF`. **Nunca** a `main`, nunca push, nunca despliegue.

## 1. Prohibido a todos

- **El motor comercial:**
  - `CommercialTurnPolicy.php`, `ConversationMemory*.php`;
  - `UltronCommercialCatalog.php`, `UltronCommercialEvidence.php`, `UltronCommercialDeliveryReceipt.php`, `UltronPlansOverview.php`;
  - el compilador y los textos de `Prompts/`. Excepción: la comprobación de alcance de `Prompts/UltronPromptOffer.php`, que es del agente A.
- **n8n:** `n8n/**`.
- **La voz:** `app/Services/Voice/**`, `app/Services/Telephony/**`, `config/voice.php`, `VoiceCallPolicy.php`, `OutreachSendGate.php`.
- **El entorno y los secretos:** ficheros `.env`, credenciales, OpenAI.
- **Las pruebas:**
  - **no se relaja** ninguna aserción, no se marca ninguna como omitida y no se usa un doble que oculte un fallo;
  - si una prueba existente falla, se diagnostica. Si el cambio de comportamiento es el que se buscaba, se adapta **declarando el estado**, con el ayudante, y se explica en el informe.
- **La puerta de diff del H9** (`OutreachIsolationTest`) quedará en rojo en las ramas: es lo esperado. **No se toca la prueba.**
- **Esquema:** si hace falta algo más, en una migración **nueva** que solo añada (`2026_12_01_2000xx_…`), nunca editando las de los cimientos.

## 2. De quién es cada fichero

| Agente | Ficheros |
|---|---|
| **A** | `Ultron/UltronEventEmitter.php`, `Ultron/UltronCommitService.php`, `Ultron/UltronPublishedConfig.php`, `Ultron/Prompts/UltronPromptOffer.php` (solo el alcance), `Ultron/UltronAbortLatch.php`, `Jobs/SendUltronEventToN8n.php`, `Http/Controllers/Api/Internal/UltronController.php`, `Http/Controllers/Api/Internal/InternalMarketingController.php`, `Marketing/MarketingManualTakeoverService.php`, `Marketing/WhatsappOutboxService.php`, `Marketing/MarketingMessageDispatcher.php`, los lectores de pantalla (`Commercial/SupervisionService.php`, `UltronStudio/StudioEngineReadings.php`, `StudioCanaryCoherence.php`, `StudioCanaryMeasures.php`, `Console/Commands/MarketingAiDoctor.php`, `Console/Commands/Marketing/UltronPromptTrace.php`), **las pruebas que fijan `canary_conversation_id`** y las que rompa el cableado. Puede corregir un **fallo** de `UltronScope.php` documentándolo; no cambia su semántica |
| **B** | `Ultron/CanaryAutoAdmission.php` (su lógica), servicios nuevos en `app/Services/Marketing/Ultron/Operations/`, `Http/Controllers/Api/Admin/UltronOperationsController.php` (nuevo), `routes/marketing.php` (rutas de administración), `Support/Access/CrmPermission.php`, `Support/Access/AuthorizationMap.php`, `Marketing/MarketingAgentSwitch.php` (solo `present()` y la regla de reanudar), `Http/Controllers/Api/Admin/MarketingAgentController.php`, `Console/Commands/Marketing/UltronTurnWatchdog.php`, las órdenes nuevas y `routes/console.php`, el tema SSE, y sus pruebas |
| **C** | Todo lo nuevo del CRM bajo `src/app/modules/ultron-studio/operations/`, más `studio-operations-page.ts`, `studio-operations-api.service.ts`, `app.routes.ts`, `ultron-studio-page.ts` (la pestaña), `modules/components/marketing-agent-switch.ts`, `services/marketing-agent.service.ts`, `models/permissions.enum.ts` y `services/studio-stream.service.ts` (el tema) |

## 3. Semántica fijada (está en `UltronScope`; no se cambia)

**Precedencia:**

| Orden | Condición | Motivo de denegación |
|---|---|---|
| 1 | El techo (`marketing.ultron.enabled`) está apagado | `ultron_disabled` |
| 2 | El freno está echado | `ultron_aborted` |
| 3 | La pausa (Desactivado) está activa | `agent_paused` |
| 4 | El alcance no incluye la conversación | Ver debajo |

El alcance se decide así:
- **Canarios:** solo con plaza activa y no suspendida (motivo `not_canary_conversation`, o `canary_slot_suspended` si la plaza está suspendida).
- **General:** `scope=general` y `general_activated_at` no nulo.

**Las tres preguntas:**
- **`admitsTurn(conv, inbound)`**, en el emisor: un turno nuevo.
  - En Canarios sin plaza llama a `CanaryAutoAdmission::consider()`.
  - En General sin plaza aplica, en este orden: `human_takeover` (cualquier origen), `assigned_to_human`, `staff_review_pending`, `recent_human_intervention` (`human_cooldown_minutes`), `before_general_activation`, `stale_inbound` (`general_recency_minutes`), `general_budget_unset` y `general_budget_exhausted` (eventos `marketing.message.received` de la última hora o del último día).
  - **Enmienda tras la revisión final (01-12):**
    - **Con plaza activa también rigen las reglas de atención humana** (arquitectura D5/C.3: «igual para asignar y para responder»). El turno se deniega con relevo, con persona asignada o con intervención humana dentro de la cortesía. En las plazas de origen `auto`, también con revisión pendiente.
    - **La antigüedad del entrante** se mide con `min(created_at, metadata.timestamp de Meta)`, para que una cola atascada no lo vuelva «reciente».
- **`authorizes(conv)`**: para seguir o enviar. Techo, freno, pausa (estado actual) y pertenencia. **No** aplica las exclusiones de admisión.
- **`membership(conv)`**: `canary`, `rest` o `null`. No mira el freno ni la pausa.

**Fallo cerrado:** si no se puede leer el estado, `scope_unavailable`. **La variable de la canaria no se lee nunca.**

**El canario de cobro** (`marketing.ultron.payment_canary_conversation_id`) **no se toca**: es la puerta del dinero.

## 4. Bloque A · seguridad (dos commits: A.1 y A.2)

### A.1: rutas de ULTRON

**Puntos de llamada:**

| Sitio | Cambio |
|---|---|
| Emisor `:84-87` | `admitsTurn`, conservando el orden y los códigos actuales |
| Commit `:397/:421/:450-462` | `authorizes` **después** del cerrojo, con el mismo 403 y el mismo código |
| `UltronPublishedConfig::resolve` y `UltronPromptOffer:142-145` | `membership`: la parte `canary` con plaza y `rest` en General. Equivalencias: el antiguo `studio_config=all` corresponde a `rest`; `canary` sin parte `canary` cae a `rest` como hoy |
| Lectores | `effectiveMode` y `membership`; `governance.canaryOnly` = el alcance es Canarios |

**Huecos que cierra:**
- **H3:** `SendUltronEventToN8n` llama a `authorizes` antes del POST. Si deniega, no envía y marca el evento como `skipped`, con el motivo.
- **H4:** `decide` (`UltronController`) llama a `authorizes` antes de ofrecer los prompts y responde 423 o 403 con el código. No toca `UltronDecideService::ineligibleReason()`, porque el vigía depende de él.
- **H5:** `send-message` con remitente `ai` llama a `authorizes`. **Enmienda (01-12):** en General y sin plaza exige además un turno de ULTRON admitido y reciente, sin relevo, sin persona asignada, sin revisión pendiente y sin intervención humana dentro de la cortesía.
- **H6:** `UltronAbortLatch::engaged()` **falla cerrado** ante cualquier `Throwable` de la base: lo da por frenado, registra un ERROR y abre un incidente de IRON GUARD con `IncidentRecorder`, deduplicado.
- **H7:** el relevo en `MarketingManualTakeoverService` toma `Cache::lock('marketing:conversation:{id}')`, el mismo de la ingesta y el commit.

### A.2: outbox y despachador (ficheros compartidos de WhatsApp)

- **`WhatsappOutboxService`:** a **todo** saliente con `sender_type = ai` le aplica `authorizes` más la pausa (`holdsOutbound`, como hoy), justo antes de la red. Vale para el envío directo y el diferido, para el primer intento y para cada reintento.
  - Si se deniega, el mensaje pasa a un estado final **bloqueado**, con el motivo y sin reintento.
  - Los mensajes de `human` y `system`, las plantillas, los pagos, las notificaciones y los tipos transaccionales (`MarketingAgentSwitch::TRANSACTIONAL_KINDS`) **no cambian**.
  - **Enmienda (01-12):** un `payment_link` con `origin=ultron` sí pasa por el techo y el freno, aunque no por el alcance. Así el freno también detiene los reintentos de un enlace de cobro de ULTRON.
- **`MarketingMessageDispatcher::preparedDeliveryRefusal` (`:269-272`):** pasa a `authorizes`.

### Pruebas de A

- **Paridad:** matriz de estados frente a la implementación anterior, conservada **solo en la prueba**, en los seis puntos. Ninguna diferencia con una plaza.
- **Las 7 rutas con el freno echado:** nada sale ni se llama al modelo.
- **La base caída en el freno:** queda frenado.
- **Alcance vacío:** no se crea ningún evento.
- **El outbox:** una respuesta de la IA de una plaza liberada no sale; los salientes de una persona, de pagos y de notificaciones siguen saliendo.
- **Las 66 pruebas con `canary_conversation_id`,** adaptadas con `ultronSoloCanaria`/`ultronSinAlcance`, sin relajar nada.
- **Las suites de paridad de PT-17 y de la Unidad 7,** y las del outbox (`OutboxPostgresConcurrencyTest` en PostgreSQL), en verde.

## 5. Bloque B · operación (un commit o varios, en su rama)

### 5.1 Servicios en `app/Services/Marketing/Ultron/Operations/`

- **`CanarySlots`:**
  - **`assign`:** plaza `slot_no` libre más baja. Usa `pg_advisory_xact_lock` en PostgreSQL y una transacción en SQLite; los índices parciales son la última red. Comprueba la capacidad (`ocupadas < canary_capacity`) y es idempotente por `client_request_id`.
  - **También:** `release`, `pin`, `unpin`, `suspend`, `resume` y `handoff`. `handoff` usa el relevo existente y suspende la plaza con el motivo `human_handoff`.
  - **Bloqueos de la asignación manual:** cerrada, no contactar, relevo y persona asignada. **Avisos** (exigen motivo): revisión pendiente. Cada acción deja un evento y, si es humana, `AuditTrail`.
- **`CanaryAutoAdmission::consider`** (el fichero de los cimientos). Solo actúa si la bandera está encendida. Exige:
  - un prospecto sin membresía vigente;
  - WhatsApp abierta, sin no contactar y con `ai_enabled`;
  - sin relevo, sin persona asignada, sin revisión y sin intervención humana reciente;
  - que no sea el canario de cobro;
  - actividad dentro de `canary_auto_recent_hours` y el entrante con menos de 15 minutos;
  - que el tope por hora y la capacidad lo permitan.

  Es idempotente por mensaje entrante y registra el evento `slot.auto_admitted` o `slot.auto_rejected`, con el motivo y sin duplicar.
- **`OperationsState`:**
  - **Modos:** `off` es la pausa, igual que Mercadeo; `canary` quita la pausa y deja `scope=canary` y `general_activated_at=null`.
  - **El General**, solo con una aprobación `mode_general`. Pide `ultron.mode_general`; decide **otra persona** con `ultron.mode_general`. La lista previa tiene que estar en verde al pedir **y** al aprobar. Entonces: `scope=general`, `general_activated_at=now`, `activated_by` y `approved_by`. **Enmienda (01-12):** aprobar **no quita una pausa**. Si está en pausa, el General queda activado y en pausa hasta reanudarlo.
  - **Reanudar el General** tras una pausa exige `ultron.mode_general` y la lista previa en verde.
  - **Ajustes,** con versión optimista (`operations_version`, 409 si no coincide). **Enmienda (01-12):** con el General activo, sus límites solo se pueden apretar. Aflojarlos se rechaza (409 `general_limits_require_approval`): hay que bajar a Canarios y pedir el General de nuevo.
  - **El freno:** echarlo es inmediato (`ultron.brake_engage`). Soltarlo es una aprobación `brake_release`: pide una persona y decide **otra**, con nota; se niega (409) si el vigía ve huérfanos en su ventana.
  - **Caducidad de las aprobaciones:** 24 horas, comprobada bajo el cerrojo. También caduca la petición obsoleta: la de otro freno, la de otros parámetros, o la de quien ya no está activo o perdió la llave (`stale_requester`).
- **`GeneralReadiness`:** la lista previa (§6.6), calculada en el momento, con su huella.
- **`OperationsReadModel`:** lo que devuelve `GET` (§6), con datos **reales**. Si un indicador no se puede leer, va a `health.unavailable`, nunca inventado.
- **`OperationsGuard`:** bajada automática a Canarios (el evento `general.auto_descent`, más un incidente) si se supera **cualquiera** de los umbrales configurados. Con umbrales vacíos, el General no se puede activar.

### 5.2 Órdenes programadas (`routes/console.php`, con `withoutOverlapping` y `onOneServer`)

- **`ultron:release-idle-slots`, cada 5 minutos.**
  - **Inactividad:** se mide desde `max(conversación.last_inbound_at, plaza.assigned_at)`; los salientes no cuentan.
  - **Qué no libera:** las plazas fijadas, ni una plaza con un turno en vuelo (eventos `pending`/`processing`/`sent` sin desenlace en los últimos 30 minutos, o salientes `ai` en `queued` o enviándose).
  - **Cómo libera:** bajo `Cache::lock('marketing:conversation:{id}')`, con el motivo `idle_timeout`.
  - **Ocupación prolongada:** marca `long_occupancy_warned_at` una sola vez, con su evento.
- **`ultron:operations-guard`, cada 5 minutos:** `OperationsGuard`.

### 5.3 El vigía

**`UltronTurnWatchdog`:**
- vigila las conversaciones con `membership ≠ null`;
- un turno mudo **suspende la plaza** (`silent_turn`);
- echa el freno global **con 2 fallos independientes en 30 minutos**, con mensajes entrantes distintos. Los reintentos del mismo turno no cuentan.

### 5.4 Llaves y Mercadeo

- **Llaves nuevas** (`CrmPermission`, `AuthorizationMap`): `ultron.operations_view`, `ultron.operations_manage`, `ultron.brake_engage`, `ultron.brake_release` y `ultron.mode_general`. Por defecto, solo superadministración y propietario. El token compartido no recibe ninguna.
- **Mercadeo:**
  - `GET marketing/agent` añade `data.operations = {effective_mode, scope, capacity, occupied, brake_engaged, general_active}`;
  - `PUT marketing/agent {paused:false}` con `scope=general` responde **409 `general_requires_operations`**. Pausar sigue igual.

## 6. API (bajo `/api/admin`; la implementa B y la consume C)

Todas las respuestas llevan la forma `{data: …}`. Los errores, `{message, code, details?}`, con los códigos HTTP 403 (sin la llave), 404, 409 (conflicto o regla) y 422 (validación).

| Método | Ruta | Llave | Cuerpo |
|---|---|---|---|
| GET | `ultron/operations` | `operations_view` | — |
| GET | `ultron/operations/slots?status=active\|released\|all&page=` | `operations_view` | — |
| GET | `ultron/operations/candidates?q=` | `operations_view` | Por id, por las 4 últimas cifras o por el nombre |
| POST | `ultron/operations/slots` | `operations_manage` | `{conversation_id, pinned, reason, client_request_id}` |
| POST | `ultron/operations/slots/{uuid}/release\|pin\|unpin\|suspend\|resume\|handoff` | `operations_manage` | `{reason, client_request_id}` |
| PUT | `ultron/operations/settings` | `operations_manage` | `{operations_version, reason, …campos}` |
| POST | `ultron/operations/mode` | `operations_manage` (para `off` vale también `marketing.agent.manage`) | `{mode: "off"\|"canary", reason, client_request_id}` |
| POST | `ultron/operations/brake/engage` | `brake_engage` | `{reason, client_request_id}` |
| GET | `ultron/operations/approvals?status=pending\|all` | `operations_view` | — |
| POST | `ultron/operations/approvals` | `brake_release` / `mode_general` | `{kind: "brake_release"\|"mode_general", reason, confirmation_text?, client_request_id}`. El General exige `confirmation_text = "ACTIVAR MODO GENERAL"` |
| POST | `ultron/operations/approvals/{uuid}/decide` | La misma llave, otra persona | `{decision: "approve"\|"reject", note}` |
| POST | `ultron/operations/approvals/{uuid}/cancel` | Quien pidió | — |
| GET | `ultron/operations/general/readiness` | `operations_view` | — |
| POST | `ultron/operations/general/declarations` | `mode_general` | `{key: "openai_key_rotated"\|"iron_guard_reviewed"\|"forbidden_phrases_evaluated", note, evidence_ref}` |
| GET | `ultron/operations/events?event=&conversation_id=&from=&to=&page=` | `operations_view` | — |
| SSE | El canal del Studio, tema `ultron.operations` | `operations_view` | `{operations_version, at}`, para releer. Si no es viable, C sondea cada 20 s y se avisa |

### 6.1 `GET ultron/operations` → `data`

```json
{
  "mode": {"effective": "ceiling_off|brake|off|canary|general|unavailable", "scope": "canary|general", "paused": false,
           "ceiling_enabled": true, "general_active": false},
  "brake": {"engaged": false, "reason": null, "engaged_at": null, "engaged_by": null, "pending_release": null},
  "versions": {"canary": {"version8": "d11d7485", "label": "…", "status": "CANARY"} , "published": null,
               "head_seq": 7, "compiler_ok": true, "unavailable_reason": null},
  "settings": {"operations_version": 0, "canary_capacity": 1, "canary_auto_assign": false, "canary_auto_max_per_hour": 5,
               "canary_auto_recent_hours": 72, "canary_idle_minutes": 1440, "canary_long_occupancy_minutes": 4320,
               "human_cooldown_minutes": 1440, "general_recency_minutes": 15, "general_budget_turns_per_hour": null,
               "general_budget_turns_per_day": null, "general_descent_thresholds": null},
  "slots": {"capacity": 1, "occupied": 1, "available": 0, "pinned": 1, "suspended": 0, "expiring_soon": 0,
            "overdue": 0, "long_occupancy": 0, "over_capacity": false},
  "counters_24h": {"turns": 0, "admissions": 0, "auto_rejections": 0, "releases": 0, "handoffs": 0, "blocked_sends": 0,
                   "generation_errors": 0, "delivery_errors": 0, "suspensions": 0},
  "health": {"watchdog_last_run_at": null, "orphans_in_window": 0, "queue_pending": 0, "failed_jobs_24h": 0,
             "unavailable": []},
  "can": {"view": true, "manage": true, "brake_engage": true, "brake_release": true, "mode_general": true,
          "pause": true, "me_admin_id": 1},
  "generated_at": "2026-12-01T00:00:00Z"
}
```

### 6.2 `GET ultron/operations/slots` → `data: [slot]`, más `meta` de paginación

```json
{"uuid": "…", "slot_no": 1, "status": "active|suspended|released", "pinned": true, "origin": "manual|auto|migrated",
 "conversation": {"id": 991, "lead_name": "Prospecto S.", "phone_last4": "0101", "status": "open",
                  "last_inbound_at": "…", "last_outbound_at": "…", "human_takeover": false,
                  "assigned_to_human": false, "staff_review_pending": false},
 "assigned_at": "…", "assigned_by": "Sistema|Nombre", "reason": "…", "idle_expires_at": "…|null",
 "long_occupancy": false, "suspended_at": null, "suspend_reason": null, "released_at": null, "release_reason": null,
 "served": {"version8": "d11d7485", "part": "canary", "mode": "studio|legacy", "at": "…"} ,
 "last_turn": {"at": "…", "outcome": "sent|blocked|failed|…"} }
```

`lead_name`: el nombre de pila y la inicial del apellido. **Nunca** el teléfono completo.

### 6.3 `GET ultron/operations/candidates?q=` → `data: [candidate]`

```json
{"id": 123, "lead_name": "…", "phone_last4": "1234", "status": "open", "last_inbound_at": "…", "has_slot": false,
 "eligibility": {"eligible": true, "blockers": ["closed|do_not_contact|human_takeover|assigned_to_human|already_assigned|capacity_full|over_capacity"],
                 "warnings": ["staff_review_pending"]}}
```

### 6.4 `GET ultron/operations/events` → `data: [event]`, más `meta`

```json
{"uuid": "…", "event": "slot.assigned", "mode": "canary", "slot_id": 1, "conversation_id": 991,
 "actor": {"type": "admin|system", "name": "…"}, "reason": "…", "data": {}, "created_at": "…"}
```

Vocabulario de eventos:
- **Modo y ajustes:** `mode.changed`, `settings.changed`.
- **Plazas:** `slot.assigned`, `slot.migrated`, `slot.auto_admitted`, `slot.auto_rejected`, `slot.released`, `slot.pinned`, `slot.unpinned`, `slot.suspended`, `slot.resumed`, `slot.handoff`, `slot.long_occupancy`.
- **Freno:** `brake.engaged`, `brake.release_requested`, `brake.released`, `brake.release_rejected`.
- **General:** `general.requested`, `general.approved`, `general.rejected`, `general.activated`, `general.auto_descent`, `general.declaration`.
- **Aprobaciones:** `approval.expired`, `approval.cancelled`.

### 6.5 Rangos que valida el servidor (422 fuera de rango)

| Campo | Rango |
|---|---|
| `canary_capacity` | 1–15 |
| `canary_auto_max_per_hour` | 1–60 |
| `canary_auto_recent_hours` | 1–168 |
| `canary_idle_minutes` | 30–10 080 |
| `canary_long_occupancy_minutes` | 60–43 200 |
| `human_cooldown_minutes` | 0–10 080 |
| `general_recency_minutes` | 1–240 |
| `general_budget_turns_per_hour/day` | `null` o 1–100 000 |
| `general_descent_thresholds` | `null` u objeto con las claves `max_silent_turns_per_hour`, `max_blocked_sends_per_hour`, `max_delivery_errors_per_hour`, `max_generation_errors_per_hour` y `max_handoffs_per_hour`, cada una un entero de 0 a 10 000 |

**No se inventan valores por defecto** para los presupuestos ni para los umbrales.

### 6.6 `GET ultron/operations/general/readiness` → `data`

```json
{"ready": false, "hash": "sha256…",
 "items": [{"key": "brake_released|no_orphans|published_version|catalog_benefits|budgets_configured|descent_thresholds_configured|security_declarations|forbidden_phrases_evaluated|no_serious_incidents|human_rules_active|operations_code",
            "status": "ok|fail|unknown", "label": "texto en español", "detail": "…"}]}
```

- **`published_version`:** hay una versión PUBLISHED, la parte `rest` verifica y el compilador coincide. Se lee del Studio **sin modificarlo**.
- **`catalog_benefits`:** la captura c9 da `benefits_available=true` en todos los planes vendibles. Es O-U7-1, y **hoy falla**.
- **`security_declarations`:** `openai_key_rotated` e `iron_guard_reviewed` declarados.

## 7. Bloque C · CRM

**Página:** `/marketing/ultron-studio/operacion`, con la llave `ultron.operations_view` y una pestaña «Operación» en la cabecera del Studio. Sus secciones:

| Sección | Contenido |
|---|---|
| A. Resumen | Modo efectivo, freno, versiones, estado y contadores |
| B. Configuración | Ajustes con validación y versión |
| C. Canarios | Tabla de plazas, asignar (con buscador y elegibilidad), liberar, fijar, suspender, reanudar y derivar a una persona |
| D. Seguridad | Pausa, freno (echar al instante; pedir y aprobar soltarlo) y aprobaciones pendientes |
| E. Activación General | Lista previa, declaraciones, presupuesto y umbrales; petición con «ACTIVAR MODO GENERAL» y aprobación de otra persona |
| F. Historial | Eventos con filtros y paginación |

**Pautas:**
- tokens `--us-*` y los kits `ig-*` y `lab-*`;
- negro dominante; el color solo con significado;
- adaptable y accesible;
- estados de carga, error, vacío y éxito;
- `ib-dialog` y `ib-reason-dialog`;
- `clientRequestId` en cada escritura;
- los botones según `can`;
- nada simulado: si la API falla, se dice.

**Mercadeo:** muestra `operations`; conserva «Desactivar»; «Reactivar» solo con `scope=canary` (el servidor da 409 si no); enlace a Operación. **No se reinstala el Inbox.**

**Pruebas:** vitest con clases reales y el build de producción.
