**Alcance.** Solo he leído `…/_worktrees/cierre-crm/Iron-Body_Front`. La rama `cierre/crm-planes-voz` apunta a `744dfc2`, comprobado en `.git/refs`. No tengo shell, así que no he podido ver `git status`: si hay cambios sin confirmar en el árbol es [NO VERIFICADO]. Las rutas son relativas a `src/app/`. En producción, `adminApiBaseUrl` vale `https://api.ironbodyneiva.cloud/api/admin` (`environments/environment.prod.ts:12`).

**Discrepancia.** En 744dfc2 el Inbox sigue en el código: la ruta está viva (`app.routes.ts:177-189`, con V2 encendido en `environment.prod.ts:21`) y hay un enlace en `commercial-automation/ca-assisted.ts:125`. Solo falta la entrada del menú (`app.html:120-138`). Lo cito como contrato que ya existe; no propongo reinstalarlo.

## 1. El botón de Mercadeo

Hay un único control global, «Pausar agente / Reactivar agente».

| fichero:línea | qué hace |
|---|---|
| app.routes.ts:171-176 | Ruta `/marketing`, protegida con `marketing.view` |
| modules/marketing.ts:49-52 | Pone `<app-marketing-agent-switch>` en la cabecera |
| modules/components/marketing-agent-switch.ts:173-263 | Plantilla: piloto, título (Comprobando / Activo / Pausado / Desconocido), quién y cuándo, botón (203-215) y confirmación en línea (225-251) |
| …:478-482 | El botón solo aparece con `can_manage === true` del servidor; **no** consulta `marketing.agent.manage` (permissions.enum.ts:174-178) |
| …:570-594 | Pausar pide confirmación; reactivar va directo, sin confirmar |
| …:41-44 | Texto de la confirmación. No pide motivo ni nota |
| …:614-647 | Hace el PUT sin cambio optimista; si falla, vuelve a leer el estado |
| …:58-71 | Nota de alcance, solo lectura: «apagado en el servidor», «freno», «solo canario» |
| …:741-755, 134 | Ignora el clic si el estado cambió justo mientras se pulsaba (1 s de margen) |
| services/marketing-agent.service.ts:60-92, 154-183, 220-267 | Valida la respuesta, hace el GET y el PUT, y abre el SSE |

Llamadas HTTP:
- `GET /admin/marketing/agent` devuelve `data{paused, status, version, changed_at, changed_by_name, can_manage, ultron{enabled, scope:'all'|'canary', brake_engaged}}`.
- `PUT /admin/marketing/agent` con cuerpo `{"paused": true|false}` devuelve `{ok, changed, data}`.
- SSE `…/marketing/agent/stream?ticket=`: el evento `agent{version}` hace releer el GET. El vale sale de `GET /api/admin/stream-ticket?scope=stream` (services/auth.service.ts:77-95).

El control **solo escribe `paused`**. `enabled`, `scope` y el freno no se pueden cambiar desde ningún sitio del CRM.

Controles parecidos:

| fichero:línea | control |
|---|---|
| marketing-inbox-v2/inbox-v2-page.ts:142-147, 934-965 | Por conversación, «Pausar IA / Reanudar IA»: `POST …/inbox/conversations/{id}/takeover {reason?}` y `…/release {}`. Sin confirmación. Se guía por `can_takeover` / `can_release` |
| …:130-140 | «Pausa al responder»: manda `pause_ai` en `POST …/messages` (marketing-inbox.service.ts:444-457) |
| marketing-inbox/inbox-page.ts:154-155 | Lo mismo en el Inbox V1 |
| services/marketing-agent-actions.service.ts:9, 107-116 | El agente propone `pause_ai` / `release_ai`; una persona las aprueba y ejecuta |
| commercial-automation/ca-panel.ts:251-291 | PARADA GLOBAL de las campañas automáticas; no afecta al asesor |

## 2. ULTRON STUDIO

Va detrás de la bandera `ultronStudioPreviewEnabled: true` (environment.prod.ts:24). Todas sus rutas exigen `ultron.view`. Dentro, cada botón sale de `can` / `actions` del servidor (studio-session.ts:350; studio-versions-panel.ts:214-229).

| ruta (app.routes.ts) | componente y contenido |
|---|---|
| 240-244 `/marketing/ultron-studio` | ultron-studio-page.ts: tablero de 10 capas, Versiones / Reglas / Auditoría (197-205), barra de publicación (266) |
| 249-253 `…/laboratorio` | studio-lab-page.ts: escenarios, lanzador, ejecuciones y presupuesto |
| 259-263 `…/integraciones` | studio-integrations-page.ts:107-111: estado, Meta, canarios, Twilio, voz |
| 270-274 `…/voz` | studio-voice-page.ts:137-143: estado y freno, perfil, publicación, llamadas, costes, contactos, laboratorio |
| 285-289 `/marketing/automatizaciones` | commercial-automation-page.ts:178-187 |

**Monitor / IRON GUARD: no tiene pantalla en el CRM.** El tema SSE `monitor.incidents` está declarado (services/studio-stream.service.ts:19) pero ningún componente lo escucha. Solo aparece en textos (ca-panel.ts:170; supervision-page.ts:206).

Cómo se confirma cada acción sensible:

| acción | fichero:línea | cómo |
|---|---|---|
| Publicar en canario | studio-publication-dialog.ts:83-216 | El servidor calcula una vista previa con requisitos y una tabla «declara / lee el motor». Hay **una casilla por cada elemento sin efecto** y hay que marcarlas todas (155-177). Nota opcional con aviso de datos personales (180-186). Envía `previewHash`; si la vista previa cambia, se borra lo ya marcado (87-92) |
| Promover a todas | studio-canary-evidence.ts:35-113, 226 | Muestra la evidencia del canario y envía `evidenceHash` más una nota |
| Revertir / Rechazar | studio-versions-panel.ts:355-370 | `ib-reason-dialog` con motivo obligatorio |
| Volver a Legacy | studio-publication-bar.ts:88-90, 132-138 | El mismo diálogo, en tono de peligro; exige `can.rollback` |
| Aprobar | studio-versions-panel.ts:307-346 | Diálogo en el que se aceptan los avisos |
| Soltar el freno de voz | studio-voice-status.ts:150, 176-177 | Nota obligatoria |

En ninguna acción hay que teclear un texto de confirmación, y no existe firma ni PIN. Todas las escrituras llevan `clientRequestId` para que repetirlas no duplique nada. Los cuatro ojos los aplica el servidor.

Claves de permiso (models/permissions.enum.ts:172-178 y 264-393):
- **Studio:** `ultron.{view, edit_draft, manage_rules, approve, publish, rollback, lab_manage, lab_run, campaigns_manage, canary_manage, canary_authorize, integrations_manage, voice_manage, voice_publish, voice_lab_run, strategies_edit|publish|rollback, person_bindings_manage, meta_templates_submit}`.
- **Telefonía:** `telephony.{view, call_place, contacts_manage}`.
- **Campañas automáticas:** `commercial_automation.{view, simulate_real, timeline_view, assisted_work, stop, release, consents_*, complaints_*}`.
- **Mercadeo:** `marketing.{view, manage, agent.manage}`.

## 3. Sistema visual

| fichero:línea | qué contiene |
|---|---|
| src/styles.css:4-38 | Tokens del CRM `--ib-*`: fondo #0f0f0f, panel #1c1b1b, línea #353534, dorado #f5c518, colores de éxito / aviso / peligro / información, márgenes y tamaños de letra adaptables (`clamp`) |
| ultron-studio/ultron-studio.scss:26-51 | Tokens del Studio `--us-*`: violeta, azul, cian, magenta, el degradado `--us-iris`, ok / warn / bad, radio de 14 px, tipografías Inter, Lexend y monoespaciada |
| …:148, 215, 237-256, 275-282 | `.us-orb`, `.us-chip`, `.us-btn` (`.is-primary`, `.is-danger`, `.is-ghost`), `.us-badge`, `.us-strip` (`.is-warn`) |
| studio-lab-kit.scss:5-43 | `lab-btn`, `lab-alert` (`.is-warn/info/ok`), `lab-state[data-tone=ok|warn|bad|live|idle]`, `lab-chip`, `lab-empty` |
| studio-integrations-kit.scss:32-63 | `ig-stack`, `ig-section`, `ig-h2`, `ig-dl`, `ig-rows`, `ig-row`, `ig-meta`, `ig-reason`, `ig-must`, `ig-tabs` |
| shared/components/ib-dialog/ib-dialog.ts:27-41 | Modal accesible: gestiona el foco y Escape, se bloquea mientras hay un envío, tamaños sm / md / lg |
| shared/components/reason-dialog/reason-dialog.ts:8-78 | Confirmación con motivo de 5 a 500 caracteres, tono de peligro o principal |
| studio-live-indicator.ts:13-40 | Chip «En vivo / Sondeo» |
| activation-state.ts:39-58 | Los seis estados de activación, más el panel `us-activation-panel` |
| shared/components/paginator | Paginador |

No hay un interruptor compartido; el único `role="switch"` es local (studio-param-row.ts:72).

**Jerarquía del Studio**, de arriba abajo:
1. Cabecera `us-top`: orbe, chips de estado, pestañas, enlaces y acciones.
2. Franja fija `us-demo` que dice qué hace el motor con lo publicado (ultron-studio-page.ts:254-264).
3. Barra de publicación.
4. Cuerpo en tres columnas: biblioteca de capas, tablero e inspector.
5. Avisos flotantes y diálogos.

Las subpáginas siguen un esquema más simple: cabecera, pestañas `ig-tabs` y secciones `ig-section`. Mercadeo usa los tokens `--ib-*`, no `--us-*` (marketing.ts:126-231; el interruptor en :265-414 del suyo).

## 4. Lo que ya existe

| tema | fichero:línea | estado |
|---|---|---|
| Freno de ULTRON en WhatsApp | marketing-agent-switch.ts:63-65; supervision.service.ts:21-24 | Solo lectura (`brake_engaged`, `status='brake'`). No hay acción para echarlo ni soltarlo |
| PARADA GLOBAL de campañas | ca-panel.ts:251-291, 634-647; commercial-automation-api.service.ts:423-439 | Se echa con nota; la suelta otra persona (cuatro ojos) |
| Freno de voz | studio-voice-status.ts:129-177 | Lectura y soltar con nota |
| Relevo manual | marketing-inbox.service.ts:14-35, 224-234, 502-512 | Campos `human_takeover`, `human_takeover_source`, `assigned_to`; acciones takeover / release / assign |
| Listas de conversaciones | marketing-inbox.service.ts:401-426 | Filtros `ai=active|paused`, `assigned`, `status`, `unread` |
| Recuentos de atención | supervision.service.ts:55-65 | `attended_by_agent`, `handled_by_ai`, `handled_by_human`, `paused` |
| Plazas canarias | studio-canary-numbers.ts:75-108, 140-142 | Registro con cuatro ojos, topes por canal y marca `isEngineCanary`. Según un comentario del CRM, el motor no lee este registro (permissions.enum.ts:305-306) [en el backend, NO VERIFICADO] |
| Tiempo real | auth.service.ts:152-221; studio-stream.service.ts:12-33, 249-258; ca-live-indicator.ts:6; supervision-page.ts:609 | SSE con vale de un solo uso. El Studio tiene un canal único por temas y, si cae, sondea cada 60 s. Campañas sondea cada 30 s; Supervisión, cada 30 s. El Inbox V2 no tiene tiempo real |

## Endpoints (todos bajo `/api/admin`)

- **Interruptor de Mercadeo** (marketing-agent-switch): `marketing/agent` GET y PUT; `marketing/agent/stream` (SSE).
- **Vale de los SSE** (todos los streams): `stream-ticket?scope=stream` GET.
- **Inbox V1 / V2:** `marketing/inbox/{capabilities, metrics, tags, conversations}` GET; `conversations/{id}` GET; `conversations/{id}/{takeover, release, assign, messages, notes, tags, staff-review/resolve}` POST; `conversations/{id}/status` PATCH.
- **Supervisión** (supervision-page): `marketing/supervision/{capabilities, state, activity, decisions, approvals, opportunities, revenue, incidents, alerts}` GET; `alerts/{id}/decide` y `approvals/{id}/decide` POST.
- **Acciones del agente** (agent-actions-page): `marketing/agent-actions` y `marketing/agent-actions/capabilities` GET; `marketing/agent-actions/recommend` POST; `marketing/agent-actions/{id}/{approve, reject, execute, cancel}` POST.
- **Studio** (studio-api.service.ts:225-481):
  - GET: `status`, `catalog`, `draft`, `versions`, `versions/{u}`, `versions/{u}/{publication-preview, canary-evidence}`, `rules`, `audit`, `engine/readings`, `compare`, `publications`.
  - PUT: `draft`.
  - POST: `draft/discard`, `versions`, `versions/{u}/{validate, submit, approve, reject, publish, promote, rollback}`, `rules`, `rules/{u}/archive`, `publications/legacy`.
  - PATCH: `rules/{u}`.
- **Laboratorio** (studio-lab-api.service.ts:130-249), bajo `ultron-studio/lab/`:
  - GET: `status`, `scenarios`, `runs`, `runs/{u}`, `events`.
  - POST: `scenarios`, `scenarios/{u}/archive`, `runs`, `runs/{u}/{cancel, verdict}`, `estimate`.
  - PATCH: `scenarios/{u}`.
- **Integraciones** (studio-integrations-api.service.ts:147-357), bajo `ultron-studio/integrations/`:
  - GET: `status`, `meta/campaigns`, `meta/links`, `canaries`, `twilio`, `twilio/calls`, `voice`, `config`.
  - POST: `meta/links`, `meta/links/{u}/deactivate`, `canaries`, `canaries/{u}/{authorize, activate, deactivate, revoke, expectation}`, `twilio/probe`, `config/acknowledge`.
- **Voz en el Studio** (studio-voice-api.service.ts:173-450), bajo `ultron-studio/`:
  - GET: `integrations/voice`, `voice/profiles`, `voice/profiles/{u}`, `voice/publications`, `voice/canary-evidence`, `voice/brakes`, `voice-lab/status`, `voice-lab/sessions`, `voice-lab/sessions/{u}`.
  - POST: `voice/profiles`, `voice/profiles/{u}/{submit, approve, reject}`, `voice/compile-preview`, `voice/{publish, promote, rollback, off}`, `voice/brakes/{u}/release`, `voice-lab/sessions`, `voice-lab/sessions/{u}/{end, verdict}`.
- **Telefonía** (studio-voice-api.service.ts:454-617), bajo `voice/`:
  - GET: `status`, `calls`, `calls/{u}`, `metrics`, `contacts`.
  - POST: `calls`, `calls/{u}/hangup`, `contacts`, `contacts/{u}/consents`, `contacts/{u}/consents/confirm`, `contacts/{u}/revoke`, `exclusions`, `rne-checks`.
- **Canal del Studio** (StudioStreamService): `ultron-studio/stream?topics=&after=` (SSE).
- **Campañas automáticas** (commercial-automation-api.service.ts:206-505): `ultron-studio/strategies/**`; `ultron-studio/outreach/{status, metrics, enrollments, decisions, jobs, brakes, brakes/{u}/release, people/{ref}/timeline, assisted/queue, assisted/{job}/claim, assisted/{job}/outcome}`; `commercial-automation/consents/**`. Además, `commercial-automation/complaints` desde complaint-record.ts:272.

## Qué se puede reutilizar para el módulo nuevo

1. **`MarketingAgentService` y su componente.** El servidor manda, no hay cambio optimista, se ignoran versiones viejas, el SSE solo avisa y se relee, y se protege el clic mientras cambia el estado. Lo natural es ampliar `GET/PUT marketing/agent` con un `mode`, que ya tiene vocabulario: `scope 'all'|'canary'` y `EngineGovernanceState 'off'|'canary'|'all'` (studio-api.types.ts:237).
2. **El patrón de la PARADA GLOBAL** (ca-panel.ts:251-291): sección siempre visible con quién, cuándo y motivo; se suelta con cuatro ojos y nota; si falta permiso, `ig-reason` nombra la llave que falta.
3. **`ib-reason-dialog` e `ib-dialog`** para cambiar de modo y echar el freno, junto con `clientRequestId` y los `can` / `actions` del servidor.
4. **`StudioStreamService`** con un tema nuevo y `refreshes(topic, {pollMs})`, más el indicador `us-live-indicator`.
5. **`us-canary-numbers`** como base de las plazas canarias: cuatro ojos, topes por canal y coherencia con el canario del motor.
6. **El contrato de relevo del Inbox** (`takeover`, `release`, `assign`, `human_takeover`, `assigned_to`, filtro `ai=`) para la asignación manual, sin reinstalar la pantalla.
7. **Los seis estados de activación** (activation-state.ts) con `us-activation-panel`, y los estados `agent.status` que ya devuelve Supervisión (`ultron_canary`, `ultron_all`, `brake`, `paused`…).
8. **Los kits `lab-*` / `ig-*` con los tokens `--us-*`** si la pantalla vive dentro del Studio; **`--ib-*`** si vive en Mercadeo.

No tenía disponible la herramienta SendMessage, así que el informe va como respuesta directa.