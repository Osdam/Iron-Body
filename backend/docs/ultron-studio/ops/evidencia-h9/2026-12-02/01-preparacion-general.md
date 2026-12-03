# Preparación del modo General · acta de ejecución (02-12-2026 UTC)

Autor: lead. Registra lo ejecutado el 02-12-2026 (UTC; Bogotá = UTC − 5) con las órdenes expresas del propietario de esa
conversación (≈00:15, 01:22 y 02:14 UTC; literales completos en los registros autorizados de A4-25 y A4-26). Nada de lo
aquí registrado activa el General ni amplía canarios. Evidencias anonimizadas en
[`preparacion-general/`](preparacion-general/), con sus sumas en `SHA256SUMS`.

## 1. Desplegado y verificado en producción

| Qué | Cómo | Verificación |
|---|---|---|
| Carril `agent` para el turno de ULTRON y envíos bloqueados sin `superseded` (A4-25, main `2c3eeaaa`) | E.1, 01:50 UTC, 15 ficheros, sin desvíos | Errores 3326 → 3326; workers 14 → 14; caché de rutas igual; Centro de Operaciones en verde; vigilancia a los 2 y 15 min: 0 errores, 0 5xx, 0 429, 0 fallidos |
| G-1 (ecos de la app WhatsApp Business en coexistencia), el freno de voz por coste aparte en la lista previa y `human_replied` en las métricas (A4-26, main `7c8fc263`) | E.1, 03:32 UTC, 15 ficheros, sin desvíos | Errores 3326 → 3326; workers 14 → 14; caché de rutas igual; Centro de Operaciones en verde; vuelta atrás validada en solo lectura; la lista previa ya deja aparte el #9 y lo dice |

Entre los dos, otra sesión desplegó `d12c81e5` (baja laboral y transferencia de entrenadores; fusión de `main`, sin
tocar ULTRON) y el CRM `e7dec27`.

**Revisión independiente (A4-26):** primer pase del freno de voz NO APTO (el motor nombraba la voz: protección 5; una
carrera entre dos consultas; el texto; pruebas; Pint) → corregido con el puente `VoiceBrakeReadingsBridge`, fuera del
motor → APTO. G-1 y `human_replied`: APTO sin bloqueantes.

## 2. Configuración de producción ejecutada

| Qué | Cuándo (UTC) | Evidencia |
|---|---|---|
| Clave del laboratorio (`ULTRON_STUDIO_LAB_OPENAI_API_KEY`) rotada: la nueva la dejó el propietario en un fichero del servidor; el guion la instaló sin imprimirla (copia previa, caché, worker del laboratorio) | 01:39 | OpenAI → 200 con la nueva; configuración efectiva con la nueva: sí; 14/14 workers. La antigua (`sk-proj-…IYIA`, proyecto `proj_BEfg6MDtiTUheXULdw7jeiNp`) la revocó el propietario en OpenAI y a las 04:01 UTC responde **401**; la nueva (`…5mUA`) sigue en **200**; la copia previa que guardaba la antigua se borró con `shred` y en `/root` no queda ninguna copia de claves. **O-U7-3 técnicamente cerrada**; falta la declaración «Clave de OpenAI rotada» del propietario en el CRM |
| Llave del motor `MARKETING_ULTRON_STUDIO_CONFIG` de `canary` a `all` (`h5-engine-scope.sh all canary`), requisito para promover | 01:53 | 14 workers, 0 BACKOFF; status 401; publication-check 0; el Centro de Operaciones sigue igual (solo la #991) |
| IRON GUARD #4, #8 y #10 resueltos con evidencia (guion fail-closed: estado, ocurrencias y última vez exactos y la condición comprobada en vivo) | 02:28 | Actor `lead:orden-del-propietario-2026-12-02` (el CRM no tiene pantalla para resolver y el propietario no tiene cuenta del CRM con su correo); siguen resueltos tras las pasadas siguientes del vigía y del monitor |

## 3. Evaluaciones y comprobaciones (solo lectura)

- **Frases prohibidas:** 84 patrones con fuente (guardas, prompts c9.8 del redactor y del revisor, reglas R-01 a R-12)
  contra 313 mensajes reales de la IA y 41 borradores: 54 infracciones, todas entre el 29-06 y el 07-10; desde el 08-10,
  ninguna; 0 precios fuera del catálogo.
- **Límites:** simulación con 30 días reales: presupuesto 30/h y 200/día suficiente; umbrales 1/5/3/3/5 (bloqueos sin
  `superseded` ni `human_replied`). La guarda y el vigía pasan cada 5 minutos; medidas de la última hora, todas en 0.
- **Meta:** `smb_message_echoes` NO está suscrito en la app `…9342`, que recibe los eventos de la cuenta `…7733`; de
  3 450 eventos guardados, 0 ecos. Lo suscribe el cliente; G-1 no se da por validado hasta comprobar un eco real.
- **Voz (#9):** freno `bfd40a04` echado por coste el 24-11; voz apagada en todas sus vías (Twilio, salientes y entrantes
  desactivados; topes 0; presupuesto 0; número sin entrantes). Sigue echado y el #9 sigue abierto; la lista previa lo
  deja aparte mientras su propia apertura siga echada.
- **Promoción de `d11d7485`:** imposible (la evidencia del canario cuenta el freno del simulacro AU-5 desde que entró en
  canario). Camino: versión nueva desde el borrador del administrador #32 (rev. 6), con la misma huella `24b29173` y el
  mismo paquete `863bc1f6`; 24 h de canario limpio; promover.

## 4. Lista previa del General en producción (03:33 UTC)

| Verde (6) | Pendiente (5) |
|---|---|
| Freno suelto · Sin huérfanos · Beneficios del catálogo · Incidentes graves (con el #9 aparte) · Reglas humanas · Código de operaciones | Versión publicada (24 h de canario) · Presupuesto y umbrales (CRM) · Declaraciones de seguridad (clave revocada + IRON GUARD) · Frases evaluadas (CRM) |

## 4 bis. Studio: la versión nueva (02-12-2026, 04:24–04:47 UTC)

- **Por qué no la cuenta #32:** el borrador idéntico a `d11d7485` era el de «Studio smoke (temporal)» (#32), una cuenta
  técnica de las pruebas automáticas, desactivada y sin permisos; «Crear versión» usa siempre el borrador de quien tiene
  la sesión y el CRM no carga versiones en el borrador.
- **Copia del contenido, por orden del propietario** («Procede a respaldar el borrador de #27 y preparar la copia exacta
  de d11d7485, verificando huella y paquete»): el lead respaldó el borrador de Desarrolladores (#27, revisión 3) en
  `/root` (600) y lo guardó con la definición, la configuración y la disposición de `d11d7485` por el mismo camino que el
  CRM (`StudioDrafts::save`, revisión 4; agente de usuario «lead (servidor) por orden del propietario»). Comprobado de
  forma independiente: el borrador daría la huella `24b29173` y el paquete `863bc1f6`; el borrador de #32, intacto.
- **Separación de funciones:** Desarrolladores (#27) creó la versión **`5c6acd6c`** «c9.8 · republicada tras el
  simulacro AU-5» (validada y enviada a revisión; huella `24b29173`, paquete `863bc1f6`, íntegra) y lanzó el laboratorio
  **`87148fdd`** sobre la versión (real, 11 escenarios C-01–C-10 y C-12, 0,025 US$); QA ULTRON Revisor (#38) la
  **aprobó** y registró el veredicto **«aprobada»**. Frente a la ejecución `0dfb2e5e` que aprobó `d11d7485`: 10 de 11
  escenarios iguales; C-05 pasa de «aprobado» a «revisar» sin comprobaciones en rojo (el juez duda de R-09 con el mismo
  contenido).
- **Estado a las 04:47 UTC:** `APPROVED`, puerta del laboratorio en verde; publicar exige la ventana (07:00–19:00 Bogotá)
  y revertir antes `d11d7485`, que ocupa el canario.
- **Incidencia del lead:** a las 04:29:54 UTC una sonda de solo lectura del lead consultó una columna inexistente
  (`version_id` en `ultron_studio_lab_runs`) y dejó **1 ERROR** en `laravel.log`, sin efecto en la plataforma; la sonda
  se corrigió (columna `target_version_id` y lecturas dentro de try/catch).

## 4 ter. Paso 5: `d11d7485` revertida y `5c6acd6c` publicada en canario (02-12-2026, 13:06–13:07 UTC)

Lo ejecutó la administradora (#26) desde su cuenta del CRM, dentro de la ventana; el propietario lo avisó con «publicada».
Verificado por el lead **en solo lectura** a las 13:10–13:11 UTC con `preparacion-general/studio/sonda-publicada.php`
(transacción READ ONLY explícita, un punto de guardado por bloque; salida en `studio/6-publicada.txt`).

- **Cadena:** seq 8 `rollback` de `d11d7485` por #26 a las **13:06:45 UTC**; seq 9 `publish` de `5c6acd6c` por #26 a
  las **13:07:36 UTC**. Cuatro ojos: la creó #27, la aprobó #38 y la publicó #26.
- **Versiones:** `d11d7485` → `ROLLED_BACK`; `5c6acd6c` → `CANARY`; las dos íntegras.
- **Lo que lee el motor:** llave `all`, prompts `canary`, cabeza seq 9 con firma verificada, canario = `5c6acd6c`, resto
  = Legacy, deriva `[]`, sello `applied`. La oferta de prompts a la canaria (#991) es `5c6acd6c` con el paquete
  **`863bc1f6`**, el mismo que servía `d11d7485` (contenido idéntico, como se pretendía).
- **Operación:** techo encendido, freno suelto, modo Canarios; plaza 1 = #991, fijada, sin suspender.
- **Evidencia del canario de `5c6acd6c`:** `since` = **2026-12-02T13:07:36Z** (inicio de las 24 h); 0 h, 0 turnos,
  0 frenos, acta salida 0 y total 0, deriva `[]`, firma correcta; falla solo en `hours` y `turns`.
- **Salud:** ningún trabajo fallido desde la publicación; ningún ERROR nuevo en `laravel.log` (el único del día sigue
  siendo el de la sonda de las 04:29:54, §4 bis).
- **Promover:** no antes del **03-12-2026 a las 13:07:36 UTC (08:07 Bogotá)**, dentro de la ventana, con al menos 3 turnos
  sellados con `5c6acd6c`, cero frenos, acta limpia, sin deriva y firma correcta; la promueve una persona con
  `ultron.publish` distinta de quien la creó (#27).

## 4 quater. Primeras pruebas reales con `5c6acd6c` (#991, 13:15–13:17 UTC)

El propietario envió tres preguntas nuevas seguidas. Verificado por el lead en solo lectura a las 13:30–13:32 UTC
(`preparacion-general/studio/sonda-pruebas-c98.php` y `sonda-turno3-c98.php`; salidas `7-pruebas-c98.txt` y
`8-turno3-c98.txt`).

| Turno | Pregunta | Texto enviado | Revisor | Comprobación del servidor |
|---|---|---|---|---|
| 1 (13:15:27 → 13:15:47) | «Hola, estoy empezando a entrenar. ¿Qué plan me recomendarías?» | del modelo (`beginner_fear`) | pass 0,9, intento 1 | 1 borrador, sin reescrituras |
| 2 (13:16:24 → 13:16:48) | «¿Qué horarios tienen los domingos?» | del modelo (`schedule_question`) | pass 0,95, intento 2 | 1 reescritura pedida por longitud (`length_over_cap`) y corregida |
| 3 (13:17:19 → 13:17:39) | «¿Cómo puedo inscribirme si es mi primera vez en Iron Body?» | **respaldo del servidor: la ficha** (`general_info`) | pass 0,95, intento 3 | 2 reescrituras por longitud; el tercer borrador (207 caracteres de texto, 237 con el bloque de enlaces de la app) superó el tope de 200 → `policy_length_exceeded` → reemplazado |

- **Los tres:** sello `applied` de `5c6acd6c` (seq 9, parte canario); prompts ofrecidos y observados `863bc1f6`, flujo S3;
  `SendUltronEventToN8n` solo en `worker-agent.log` (20–24 s cada uno; 0 líneas en los demás workers); eventos `sent` en
  el primer intento; trato de usted; ningún trabajo fallido ni ERROR nuevo. Las filas `inbound_skipped` son del cerebro
  legado (`auto_analyze_disabled`), no un bloqueo.
- **Horario del domingo:** correcto. Fuente oficial (ítem activo #20 de la base de conocimiento, categoría `schedule`):
  «Domingos de 8:00 a. m. a 2:00 p. m.», ventana `domingo 08:00–14:00`.
- **Turno 3, causa:** el borrador del modelo explicaba bien la inscripción (app, cuenta, contrato digital, pago) y pedía
  enviar los enlaces de la app, pero no cupo en 200 caracteres en tres intentos. El respaldo de IM-OC-1 (b) solo da el
  proceso documentado si el resolutor clasifica `HOW_TO_START`, y su patrón (`ReferenceResolver::COMO_EMPIEZO`) reconoce
  «cómo me inscribo», «cómo hago», «cómo empiezo»… pero **no «cómo puedo inscribirme»** (`reference_resolution = none`
  en el turno): salió la ficha. **No es una regresión:** esos ficheros no cambian desde el cierre de IM-OC-1 (38ac140d) y
  su respaldo nunca se ejercitó en real (acta de IM-OC-1, línea 34). Es un hueco de cobertura que aflora al combinarse
  con el tope de 200.
- **Evidencia del canario:** 3 turnos, 3 sellados, 3 `applied`; 0 frenos; acta salida 0 y total 0; 0 recuperaciones;
  deriva `[]`; firma correcta; falla solo en `hours`. **Las 24 h siguen desde 2026-12-02T13:07:36Z.**

## 4 quinquies. G-1: suscripción de los ecos y primer eco real (02-12-2026, 13:44 UTC)

El propietario suscribió `smb_message_echoes` v27.0 en la app de Meta …9342 a las 13:44 UTC (08:44 Bogotá). Verificado por
el lead en solo lectura a las 13:47–13:49 UTC (`preparacion-general/g1/`: `sonda-suscripcion-ecos-2.php`,
`sonda-eco-999.php`, `sonda-numero-canal.php` y sus salidas; GET a Graph con las credenciales del servidor, sin
imprimirlas, y la base en transacción READ ONLY).

- **Suscripción:** `GET /…9342/subscriptions` → objeto `whatsapp_business_account`, activo, callback
  `api.ironbodyneiva.cloud/api/webhooks/meta`, campos de siempre en v25.0 y **`smb_message_echoes@v27.0`**.
  `GET /…7733/subscribed_apps` → la app …9342 recibe los eventos de la WABA (sin `override_callback_uri`).
- **Primer eco real:** evento #11534 a las 13:44:30 UTC, `smb_message_echoes`, un texto de 141 caracteres (no es la
  muestra del panel de Meta) enviado desde la app con el número del canal (integración #1: WABA …7733,
  `phone_number_id` …7717, número …5483) a un contacto terminado en …4076. Guardado como saliente humano #9562
  (`origin: business_app`, estado `sent`); `meta.echo.saved` en `channel-2026-12-02.log`; 0 `meta_message_id`
  duplicados; 0 trabajos fallidos; ningún ERROR nuevo.
- **Efecto por diseño:** el contacto no existía en el CRM, así que el eco creó el lead #983 y la conversación #999
  (`resolveLead` + `ensureConversation`, como un entrante). Desde ahora, cada contacto nuevo al que se escriba desde la
  app aparece en el CRM.
- **Estado de atención de #999:** intervención humana dentro de la cortesía (1440 min) → excluida de ULTRON hasta el
  03-12 a las 13:44 UTC; sin plaza canaria.
- **Canaria intacta:** 0 salientes humanos en #991 desde la publicación; sin cortesía activa allí.
- **Lo que este eco NO demuestra:** que ULTRON se abstenga. En Canarios no atiende a #999 en ningún caso. Falta la prueba
  de la abstención (`human_replied` del turno en vuelo y `recent_human_intervention` de la admisión) con un contacto
  controlado y, de extremo a extremo, una conversación donde ULTRON sí respondería.

## 4 sexies. Plan de cierre de G-1 y bloqueos del General (02-12-2026, 13:55 UTC)

Plan del propietario: hoy, G-1 con un contacto controlado distinto de la #991; la #991 intacta hasta las 24 h; mañana,
después de promover, la abstención real en la #991 todavía en Canarios; con G-1 aceptado, la lista previa 11/11 y la
petición del General a dos personas. Revisado contra el código de `main` y en solo lectura
(`preparacion-general/diag-bloqueos-general.php` y su salida).

- **Validez del plan (código):** la admisión de una conversación con plaza pasa por `UltronScope::slotExclusion()`, que
  niega el turno con `recent_human_intervention` si hay un saliente humano en los últimos 1440 min (`UltronScope.php:404-418`);
  el emisor entonces no crea evento y solo anota `ultron.event.skipped` (`UltronEventEmitter.php:69-71`, `:124-134`); el
  vigía solo mira eventos sin desenlace (`SilentTurns.php:58-76`), así que la abstención no produce turnos mudos, ni
  suspensión de la plaza, ni freno. La prueba de hoy demuestra recepción y, sobre filas reales, `human_replied`
  (`UltronDecideService::ineligibleReason`) y `recent_human_intervention`; la de mañana, la abstención real.
- **Ajustes:** Canarios, capacidad 1, asignación automática apagada, cortesía 1440 min, presupuesto 30/200: un contacto
  controlado fuera de la #991 no entra en ULTRON (`not_canary_conversation`).
- **Lista previa:** 10/11; solo falta `published_version` (se cumple al promover).
- **Llave `ultron.mode_general` (pedir y aprobar el General):** #2 Admin, #27 Desarrolladores, #31 Fredy y #39
  OscarPajoy, los cuatro Super Admin. La administradora (#26) no la tiene.
- **Seguridad administrativa:**
  - La cuenta **#2 «Admin»** es la del bloque «Credenciales de prueba» del login: **Super Admin activo** con
    `mode_general`, `brake_release`, `publish`, `rollback` y `approve`; último acceso 2026-09-30. No se comprobó si su
    contraseña sigue siendo la que enseña el login. La #1 (la otra cuenta del bloque) existe y está inactiva.
  - El rol «Administrativo» recibe por filas de `role_permissions` 26 llaves de ULTRON y de la automatización (entre
    ellas `publish`, `rollback`, `voice_publish`, `lab_run`, `strategies_publish`); hoy solo una cuenta activa (#26).
  - `TRAINER_OTP_DEV_BYPASS=true` sigue en producción (acceso de entrenadores sin segundo factor, visto el 10-10).

## 5. Pendiente

- **Hecho después (04:00–04:47 UTC):** clave antigua revocada (401) y copia borrada; presupuesto 30/200 y umbrales
  1/5/3/3/5 guardados; las tres declaraciones registradas (lista previa 10/11); versión `5c6acd6c` creada, aprobada y con el
  laboratorio aprobado (§4 bis).
- **Hecho (13:06–13:07 UTC):** `d11d7485` revertida y `5c6acd6c` publicada en canario por #26 (§4 ter).
- **Propietario:** 24 h de canario limpio con al menos 3 preguntas nuevas a la #991 (sin contestar desde la app WhatsApp
  Business en esa conversación); promover desde el 03-12 a las 08:07 Bogotá.
- **Cliente (Meta):** suscribir `smb_message_echoes`; después, un eco real comprobado.
- **Activación:** con la lista previa en verde, aprobación de dos personas (runbook §3).
