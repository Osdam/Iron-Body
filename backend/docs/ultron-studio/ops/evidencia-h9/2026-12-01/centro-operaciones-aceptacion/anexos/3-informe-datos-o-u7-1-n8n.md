No he podido enviarlo por SendMessage porque esa herramienta no está en mi sesión, así que la respuesta va aquí. Ha sido solo lectura: no he modificado nada, no he abierto ningún `.env` y no he llamado a ningún servicio.

## 1. O-U7-1: el plan 4 llega con `benefits: []`

**Causa: el decodificador estricto del catálogo c9 devuelve `null` con el texto malformado de los planes 2 y 4. Es el defecto de datos H4-14.**

| fichero:línea | qué hace |
|---|---|
| `UltronCommitService.php:258-262`, `:534` | Toma la captura c9 con `UltronCommercialCatalog::capture()`, que lee la tabla `plans` en vivo (columnas en `UltronCommercialCatalog.php:50-54`; no lee `features` ni `commercial_*_by`). |
| `Plan.php:59-85` | `benefits` no tiene cast, así que llega el texto crudo. |
| `UltronCommercialCatalog.php:640-653` | `benefitLines()`: si `json_decode` falla y el texto empieza por `[`, `{` o `"`, devuelve `null` en vez de trocearlo. Lo fija a propósito `UltronCommercialCatalogTest.php:32` («malformed JSON is not split»). |
| `UltronCommercialCatalog.php:70`, `:85-86` | Ese `null` se convierte en `benefits: []` y `benefits_available: false`. |
| `UltronCommercialEvidence.php:411-412` | Cada fila con `benefits_available ≠ true` produce `catalogue_support_incomplete` con clave `plan_id`. Pasa en **toda** inspección, diga lo que diga el texto; por eso aparece en todos los turnos. |
| `UltronCommercialEvidence.php:164-167`, `:186-187` | Una frase que afirma («incluye…») sobre el plan 4 añade `catalogue_support_incomplete` con `plan_ids:[4]` y `claim_without_literal_catalogue_support`, porque no hay ningún beneficio con el que compararla. |
| `UltronCommitService.php:333`, `:340-343` | `plans[].benefits` **no es el catálogo**: son solo los beneficios que la respuesta desarrolló literalmente con vínculo `explicit_plan`. Aquí ninguno, así que `[]`. |
| `UltronCommercialDeliveryReceipt.php:102-104`, `:127-129` | `confirmed_benefits` cuenta esos beneficios (0). Sin ellos no se llama a `deliverBenefit`, y la memoria no apunta ningún beneficio entregado. |
| `UltronDecideService.php:572-573`, `:656-657` | La información de planes que recibe el modelo sale de la misma captura. En c9 el modelo **no recibe** los beneficios del plan 4. |

Lo que dice la documentación sobre los datos:
- `PT17-HANDOFF-CLAUDE.md:113`: «Semana(id2) y Mensual(id4) tienen texto de beneficios malformado: se conserva `benefits_available=false`».
- `MATRIZ_CIERRE_V2.md:121` (H4-14) y `a4-evidencia/132b…txt:16`: comillas sobrantes y un `["Acceso ilimitado al gimnasio"` en el primer beneficio. Ambos dicen que «se corrige editando esos dos planes en el CRM».

**[NO VERIFICADO] los bytes exactos en producción.** El fixture de `VoiceToolsBenefitsTest.php:74` («así está en producción») es JSON **válido** con fragmentos dentro. Con ese valor `benefitLines` **no** devolvería `null`: solo el primer beneficio quedaría retenido (`UltronCommercialLimitClaims.php:32`). Lo que se ve en producción encaja con JSON inválido, no con el fixture. Para confirmarlo sin tocar nada:
- Mirar en `metadata.commercial_evidence.unresolved` de cualquier turno c9 las entradas `{catalogue_support_incomplete, plan_id: N}`, que dicen qué planes fallan.
- Comprobar si `json_decode` acepta el valor crudo de los planes 2 y 4.

**Qué entiende `UltronCommercialEvidence` por «respaldo literal del catálogo»** (`:388-438`, `:136-157`, `:530-544`, `:568-588`):
- Solo cuentan los beneficios de la captura que el llamante autoriza, con `benefits_available === true` y comunicables según `UltronPlanCommercialFacts::fromPlan`. Los demás se retienen.
- Cada beneficio se normaliza a palabras `[a-z0-9]+` sin tildes.
- Hay respaldo si la secuencia completa de palabras del beneficio aparece seguida dentro de una misma frase. No reconoce paráfrasis.
- Las frases se cortan en `. ; ! ? ¡ ¿` y en los saltos de línea.
- El vínculo es `explicit_plan` solo si esa misma frase nombra el plan, es universal o coordina varios sujetos. Si no, queda `catalogue_support_only`.

**Sofía (PT-14) usa la misma columna, pero otra lectura y otro control:**
- `VoiceTools.php:416-504`, `:538-589`: lee con `Plan::benefitsArray()` (`Plan.php:277-296`), que trocea el JSON inválido, y luego limpia el defecto H4-14 con `benefitText()` (`:600-614`).
- Después filtra por coincidencia exacta (`:561`) contra el catálogo **publicado** de la voz. Ese catálogo se captura al publicar (`StudioVoicePublishing.php:1204-1214`), se lee con `Plan::readCommercialCatalog()` (`Plan.php:436-471`) y requiere aprobación a cuatro ojos.
- WhatsApp c9 no usa ese catálogo publicado. Por eso Sofía dice los beneficios del plan 4 y WhatsApp no.

**Opciones de corrección (ninguna implementada)**

- **A. Corregir el dato** (la que indica la documentación): editar los planes 2 y 4 en el CRM; `PlanController.php:928-933` guardaría JSON válido.
  - Voz: el catálogo publicado guarda las cadenas crudas. Tras la edición dejan de coincidir y Sofía deja de decir esos beneficios hasta republicar la voz con cuatro ojos; quien edite queda como autor del texto.
  - Cambia el hash del catálogo c9: un turno en vuelo recibe una vez `stale_decision`/`catalog_changed` (`UltronCommitService.php:535-537`).
  - PT-17: la lista fija y los precios no cambian (`UltronPlansOverview.php:435-446` solo usa nombre, duración y precio). Lo que cambia es que los planes 2 y 4 dejan de tener respaldo desconocido (`Evidence:65`, `:166`). Una afirmación universal o mal atribuida sobre ellos pasaría a ser defecto y saldría el respaldo de lista fija, que es comportamiento aceptado.
  - «Acceso ilimitado» se comprobará contra las reglas de acceso del plan 4 [NO VERIFICADO].
- **B. Cambiar el código:** que `benefitLines` acepte el formato heredado H4-14 reutilizando `benefitText`. Riesgo alto: revierte una decisión deliberada de fallar cerrado que fija una prueba, y afecta a todo lo que usa la captura c9. Necesita decisión del propietario. No toca la voz.
- **C. Problema latente, aparte de A y B:** con los datos ya bien, una respuesta en viñetas («El Plan Mensual incluye:\n- Zona de pesas…») deja `catalogue_support_only` en las viñetas (`Evidence:144-146`). Seguiría saliendo `benefits: []` (`UltronCommitService.php:333`). Solo debe tocarse si una prueba lo demuestra.

**Pruebas que lo demostrarían**
1. Unidad: `fromRows` con los bytes reales de los planes 2 y 4 da `benefits_available=false` (en rojo); con JSON limpio da `true`.
2. Feature c9 (arnés de `UltronCommercialDeliveryReceiptTest`/`AtomicCommitTest`) con «El Plan Mensual incluye zona de pesas y maquinaria.»:
   - con el dato malformado: `plans[4].benefits=[]` y `confirmed_benefits=0`;
   - con el dato limpio: `['Zona de pesas y maquinaria']`, `1` y el beneficio en `memory.benefits_delivered`.
3. La misma prueba con viñetas, para decidir si hace falta C.
4. No regresión PT-17 con el catálogo de 12 planes: bytes de la lista fija y precios idénticos. Pasar `StudioLabEngine*ParityTest`, `CommercialTurnPolicyC9Test` y `UltronCommercialCatalogTest`, en SQLite y en PostgreSQL.
5. Voz (`VoiceToolsBenefitsTest`): catálogo publicado crudo y dato vigente limpio dan `benefitsUnpublished>0`.

## 2. Persistencia por conversación

**`marketing_conversations`**
- Base (`2026_06_02_000005:13-20`): `id`, `lead_id` (FK con borrado en cascada), `channel`, `status`, `last_message_at`, `human_takeover`, `ai_enabled`, `timestamps`.
- `summary`, `detected_objective`, `lead_score`, `lead_stage`, `primary_intent`, `last_intent` (`2026_06_29_000001:18-23`).
- `human_takeover_source` (`2026_06_30_000001:19`).
- Asignación, lectura y revisión (`2026_06_30_000002:23-50`): `assigned_to_admin_id`, `assigned_at`, `assigned_by`, `unread_count`, `last_read_at`, `last_inbound_at`, `last_outbound_at`, `first_response_at`, `staff_review_pending`, `staff_review_reason`, `staff_review_resolved_at`, `staff_review_resolved_by`, `manual_takeover_at`, `manual_takeover_by`, `closed_at`, `snooze_until`.
- `commercial_phase`, `main_barrier`, `recommended_plan_id` (FK a `plans`, se pone a null si se borra el plan) (`2026_09_16_000001:26-40`).
- `memory` json (`2026_09_17_060000:20`). Sus claves están en `ConversationMemory.php:62-117`: precios, beneficios y hechos entregados, planes tratados, última pregunta, referencia pendiente, etc.

**`marketing_messages`**
- Base (`000006:16-24`): `id`, `conversation_id` (FK con borrado en cascada), `direction`, `sender_type`, `body`, `meta_message_id` (único), `status`, `metadata` jsonb, `timestamps`.
- `sender_user_id` (`2026_06_30_000003:18`).
- `send_attempts`, `next_attempt_at`, `last_error_code`, `last_error_message`, `correlation_id` (`2026_08_05_000004:31-46`).

**`marketing_ai_actions`**
- Base (`000007:13-21`): `lead_id`, `conversation_id` (se pone a null si se borra), `action_type`, `reason`, `confidence`, `status`, `metadata` jsonb.
- `source_type`, `source_event_id`, `idempotency_key` (único) (`2026_09_16_000002:35-48`).
- Claves de `metadata` (`UltronCommitService.php:3497-3529`): entre otras `commercial_catalog`, `commercial_evidence`, `studio`, `studio_prompts`, `regeneration`, más `commercial_delivery_context` y `commercial_delivery_receipt`.
- `metadata.studio` lleva 9 claves: `v`, `env`, `state`, `entry`, `seq`, `part`, `version`, `contentHash`, `reason` (`UltronPublishedConfig.php:537-547`).

**`marketing_automation_events`**
- `event_type`, `lead_id`, `conversation_id` (sin FK), `message_id`, `payload_json`, `status`, `idempotency_key` (único), `attempts`, `last_error`, `correlation_id`, `processed_at` (`2026_09_16_000003:28-41`).
- `decide_outcome` (`2026_10_02_000002:28`).

**Tablas del Studio**
- `ultron_studio_versions` (`2026_10_18_100001:67-100`): `uuid`, `status`, `content`, `content_hash`, `catalog_version`, `catalog_hash`, `created_by_*`, `last_validation`.
- `ultron_studio_publications`, solo inserción (`2026_10_25_100001:80-121`): `seq` (único; la publicación vigente es la de `max(seq)`), `action`, `version_id`, `effective_json` (con las partes `canary` y `rest`), `effective_hash`, `signature`, `lab_gate`, `evidence`, `actor_*`.

**Si una conversación deja de ser la canaria no se pierde nada:** la memoria, los mensajes y cada acción con su sello de versión se quedan donde están. Lo que cambia son los turnos siguientes:
- Si el canario pasa a otra conversación, esta queda bloqueada al crear el evento (`UltronEventEmitter.php:84`) y en el commit (`UltronCommitService.php:450-462`).
- Si se quita el canario (`null`): con `studio_config=canary`, esta conversación sale `out_of_scope` y va en Legacy; con `all`, recibe la parte `rest` (`UltronPublishedConfig.php:504-518`).
- Los prompts del Studio solo se ofrecen al canario (`UltronPromptOffer.php:142`). Sin ellos no hay modo c9 ni acuse de entrega c9.
- Qué camino atiende a esa conversación después: [NO VERIFICADO].

**Anclaje de versión por conversación: no existe.** La versión se resuelve en cada commit a partir de la configuración y de la publicación vigente (`UltronCommitService.php:484`). El token de `decide` firmado (`sp`) solo une el `decide` y el commit de un mismo turno (`:503-510`, `:582`).

## 3. Contrato con n8n (S3)

El artefacto exportado no está en `backend/docs/ultron-studio/`, sino en `n8n/flujos/ultron-studio-s3/flujo-s3.json` (`"active": false`). El procedimiento está en `docs/ultron-studio/ops/motores/n8n-copia-s3/LEEME.md`. El JSON lleva referencias a tres credenciales (webhook, API interna, OpenAI); solo constato que existen. [NO VERIFICADO] que sea idéntico al S3 publicado: el propio LEEME del flujo dice que no describe la instancia publicada.

| flujo-s3.json:línea | qué hace |
|---|---|
| `:6-27` | Webhook `POST iron-body-ultron` con autenticación por cabecera. |
| `:31` | Normaliza el evento. Exige `conversation_id` y `message_id`; `idempotency_key` = `meta_message_id` o `msg:{id}`. |
| `:45-50` | 1.º `POST /api/internal/marketing/ai/decide` con `{conversation_id, message_id, prompt_contract, generation_contract}`. Si falla, responde «sin contexto». |
| `:86` | IF «Mensaje superado?» (`superseded`): responde 200 con `handled:false`. |
| `:762`, `:893` | IF «¿Comprobar 1/2?»: solo si `decide` devolvió `regeneration.contract === 'ultron-regen/1'`. |
| `:788-793`, `:919` | `POST /ai/check` (intentos 1 y 2) con `decide_token` y el borrador. |
| `:845`, `:976` | IF «¿Reescribir 1/2?» (`ultron_check.rewrite`): lanza el reintento del redactor. |
| `:346-351` | IF «Critic aprueba?»: veredicto `pass` y perfil del turno de lista (LEEME `:169-199`). |
| `:1037` | IF «¿Intento 3?»: tercer borrador. |
| `:384-389` | 2.º `POST /ai/commit` con el cuerpo que arma «Preparar Commit». |
| `:615-620` | IF «Commit OK?» (`statusCode < 300`): responde al CRM. |
| `:662` | IF «Rendirse?»: «Preparar Rendición» y nuevo commit (conexiones `:1399-1432`). |

**n8n no filtra ni por conversación ni por canario:** ningún IF mira `conversation_id`. El filtrado es solo del backend: al crear el evento, en el commit, en la oferta de prompts, en `UltronPublishedConfig` y en `MarketingMessageDispatcher.php:269`. En `UltronDecideService` no encontré ninguna comprobación de `canary_conversation_id`.

**Ficheros esenciales:**
- `UltronCommercialCatalog.php`
- `UltronCommercialEvidence.php`
- `UltronCommitService.php:293-350`
- `UltronCommercialDeliveryReceipt.php`
- `VoiceTools.php:416-614`
- `UltronPublishedConfig.php:496-547`
- `n8n/flujos/ultron-studio-s3/flujo-s3.json`