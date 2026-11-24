# Inventario de pantallas y procesos del CRM publicado (`744dfc2`) · 23-11-2026

**Autor:** agente de exploración de solo lectura, por encargo del lead. Sirve de base al plan de pruebas y capacitación del 24 al 26 y al recorrido de la demostración del 27. Va tal cual lo entregó, salvo su primera nota (no pudo guardar el fichero él mismo).

El árbol está en `744dfc2`, sin cambios locales. Las rutas de fichero son relativas a `Iron-Body_Front/src/app/`.

**Grado de lectura.**
- **Leído con detalle:** rutas, menú, permisos, el tablero del Studio, versiones y publicación, laboratorio, integraciones y voz.
- **Solo búsquedas puntuales:** bandeja, automatizaciones, planes, caja y Configuración. Lo que no comprobé lo marco como «no verificado».

## Banderas que quitan pantallas (en producción)

`environments/environment.prod.ts`:
- **`ultronStudioPreviewEnabled: true`.** Si se pone a `false` desaparecen 5 rutas (Studio, Laboratorio, Integraciones, Voz y Automatizaciones) y 2 entradas del menú.
- **`whatsappInboxV2Enabled: true`.** `/marketing/inbox` sirve la bandeja V2; con `false`, la V1.
- **`production`.** `/marketing/inbox-preview` (banco visual de la V2) solo existe fuera de producción.

El control de acceso de las rutas (`guards/auth.guard.ts`) usa `data.permissions` y basta con uno de los permisos de la lista. `/logs` además pide `superAdminOnly`.

## 1. ULTRON Studio

En el menú lateral aparecen dos entradas bajo «Mercadeo»: **ULTRON Studio** y **Campañas automáticas**. Las dos exigen la bandera y `ultron.view` (`app.html:117-128`).

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Tablero de las 10 capas | `/marketing/ultron-studio` | `modules/ultron-studio/ultron-studio-page.ts` | • Elegir qué se ve: «Mi borrador», línea base (solo lectura) o una versión<br>• Releer las lecturas del motor; inspector por capa y conexión<br>• Validar; Guardar borrador; Descartar; Crear versión (etiqueta y nota)<br>• Deshacer y rehacer; resolver un conflicto de revisión<br>• Importar un borrador local antiguo<br>• Enlaces a Laboratorio, Integraciones y Voz | • `ultron.view` para ver; `ultron.edit_draft` para guardar y crear<br>• El botón «Publicar» solo aparece, y siempre deshabilitado, si `status.engine.readsVersions` no es true<br>• El aviso del motor cambia según `engine.prompts.key === 'canary'` |
| Barra de publicación | dentro del tablero | `studio-publication-bar.ts` | Qué rige (canario, todas o Legacy), la llave del motor, el sello o la deriva. Botones: Historial, «Turnos de la canaria», «Volver a Legacy» (con motivo), releer | • No se pinta si el servidor no manda `publication`<br>• «Volver a Legacy» exige `can().rollback` y que no esté ya en Legacy<br>• La deriva bloquea promover |
| Turnos de la canaria | diálogo de la barra | `studio-prompts-trace.ts` | Tabla con declarado, ofrecido, observado y estado; releer | Aparece si llega `engine.prompts` |
| Panel Versiones | botón «Versiones» del tablero | `studio-versions-panel.ts` | • Filtros (Todas, Mías…)<br>• Enviar a revisión; Aprobar (reconociendo avisos); Rechazar<br>• Abrir en el tablero; «Probar en el laboratorio»<br>• Comparar con la línea base, mi borrador u otra versión | • Cada botón sale de `d.actions.*.allowed` (lo decide el servidor)<br>• **Cuatro ojos:** nadie aprueba lo que creó<br>• «Probar en el laboratorio» se deshabilita si `integrityOk` es false |
| Publicar, promover o revertir | panel Versiones | `studio-publication-dialog.ts`, `studio-canary-evidence.ts`, `studio-publication-history.ts` | • «Publicar en canario» (estado APPROVED), con requisitos y parámetros que deben coincidir<br>• «Promover a todas» (estado CANARY), con la tabla de evidencia del canario; actualizar tiene un límite de 10 por minuto<br>• «Revertir» (CANARY o PUBLISHED) | • Solo en «modo publicación»: `engine.readsVersions === true`; si no, sale un «Publicar» con candado<br>• Llaves: `ultron.publish` (publicar y promover) y `ultron.rollback`; ninguna llega por defecto al Administrador<br>• Cuatro ojos: hace falta un veredicto «Aprobada» del laboratorio dado por alguien que no creó la versión, y la publica alguien que no la creó |
| Comparación | Versiones › «Comparar» | `studio-compare-view.ts` | Diferencias en frases (configuración, conexiones, reglas, avisos); marca «Huella alterada» | `ultron.view` |
| Panel Reglas | botón «Reglas» | `studio-rules-panel.ts`, `studio-conditions-editor.ts` | Ver reglas y su historial; crear, editar y archivar reglas del Studio, con análisis de contradicciones | `ultron.manage_rules`. Las reglas del código son de solo lectura (`editable(r)`) |
| Panel Auditoría | botón «Auditoría» | `studio-audit-panel.ts` | Libro de eventos filtrable y paginado | `ultron.view` |
| Laboratorio | `/marketing/ultron-studio/laboratorio` (admite `?version=<uuid>`) | `studio-lab-page.ts` | Pestañas «Escenarios» y «Ejecuciones». Muestra el modo (fake u OpenAI) y el presupuesto | • Ruta: `ultron.view`<br>• Estados de la página: `disabled` (apagado en el servidor), `forbidden`, «no configurado» (se puede estimar pero no lanzar) |
| Escenarios | pestaña | `studio-lab-scenarios.ts`, `studio-lab-scenario-editor.ts` | Lista activos o archivados; ficha con guion y criterios; crear, editar y archivar | `ultron.lab_manage`. Los escenarios del catálogo (C-…) son de solo lectura |
| Lanzador | pestaña Ejecuciones | `studio-lab-launcher.ts` | • Objetivo: versión, borrador o línea base<br>• Escenarios: «Todo el catálogo» o «Ninguno»<br>• Modo: «Simulación del Studio» o «Recorrido del motor»<br>• Estimar; «Ejecutar (máx. US$ …)» | `ultron.lab_run` (gasta dinero; no llega por defecto al Administrador). Topes diarios y por ejecución |
| Ejecución abierta | pestaña Ejecuciones | `studio-lab-run-view.ts`, `-case.ts`, `-transcript.ts`, `-engine-walk.ts`, `-compare.ts`, `-history.ts` | Una celda por caso, progreso (se sondea cada 5 s), transcripción, recorrido del motor (quién escribe y por qué nodos), comparar con la línea base, historial | `ultron.view` |
| Veredicto | dentro de la ejecución | `studio-lab-verdict.ts` | Aprobada, Necesita cambios o Rechazada. Para aprobar hay que reconocer cada caso que falló; la nota es obligatoria salvo al aprobar | • `ultron.approve`<br>• Solo ejecuciones completas, con OpenAI y sobre una versión<br>• Cuatro ojos; el servidor lo dice en `actions.verdict`<br>• En modo fake no hay veredicto |
| Integraciones | `/marketing/ultron-studio/integraciones` (`?pestana=`) | `studio-integrations-page.ts` | Pestañas Estado, Campañas de Meta, Números canarios, Twilio, Voz. Es un registro del Studio: no escribe en Meta ni llama a nadie | • `ultron.view`<br>• Estado `unavailable` si el backend no tiene el H6 (404) |
| Estado | pestaña | `studio-integrations-status.ts` | Estado de cada área con su evidencia | `ultron.view` |
| Campañas de Meta | pestaña | `studio-meta-campaigns.ts`, `studio-campaign-link-dialog.ts` | Asociar una campaña a la línea base o a una versión; Sustituir; Desactivar; Historial; Ver todas | `ultron.campaigns_manage` |
| Números canarios | pestaña | `studio-canary-numbers.ts`, `studio-canary-register-dialog.ts` | • Registrar<br>• Filtros: vivos, pendientes, autorizados, activos, revocados, todos<br>• Autorizar, activar, fijar la versión esperada<br>• Desactivar y revocar (con motivo) | • Botones según `n.actions[a].allowed`<br>• `ultron.canary_manage`<br>• Autorizar exige `ultron.canary_authorize` y cuatro ojos: nadie activa ni autoriza lo que registró |
| Twilio | pestaña | `studio-twilio-panel.ts`, `studio-config-drift.ts` | OTP, coste del día, credenciales (solo huellas), comprobación de solo lectura, «Ver las llamadas», reconocer la configuración autorizada | `ultron.integrations_manage` más la bandera de la sonda; enfriamiento y cupo (429) |
| Voz (integración) | pestaña | `studio-voice-panel.ts` | Configuración autorizada de la voz y su deriva; reconocerla | `ultron.integrations_manage` |

## 2. Voz y telefonía («Sofía»)

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Voz y telefonía | `/marketing/ultron-studio/voz` (`?pestana=`) | `studio-voice-page.ts` | Pestañas Estado, Perfil de voz, Publicación, Llamadas, Costes y métricas, Contactos, Laboratorio hablado | • `ultron.view`<br>• Aviso fijo si `flags().callsEnabledInCode` es false<br>• `unavailable` sin el backend del H8 |
| Estado | pestaña | `studio-voice-status.ts`, `studio-voice-activation.ts` | La línea de cerrojos, puertas, número, cupos, banderas, publicación vigente, deriva, freno («Soltar el freno», con nota), activación de las 6 funciones | • Soltar el freno: `ultron.voice_publish`<br>• Algunas partes piden `telephony.view` |
| Perfil de voz | pestaña | `studio-voice-profiles.ts`, `studio-voice-profile-dialog.ts` | «Nuevo perfil» o revisión nueva (voz, saludos, destinos de transferencia, herramientas, privacidad); enviar a revisión; aprobar o rechazar; previsualizar la compilación | • `ultron.voice_manage`<br>• Aprobar: `ultron.approve` con cuatro ojos |
| Publicación | pestaña | `studio-voice-publications.ts` | • «Lo que rige ahora» (`:88`), con la huella del catálogo y su deriva<br>• Publicar en canario, promover, revertir, apagar<br>• PT-14: el catálogo de planes que dirá Sofía se muestra en el diálogo de publicar | `ultron.voice_publish` (no llega por defecto al Administrador) y la bandera `ULTRON_STUDIO_VOICE_PUBLISHING_ENABLED` |
| Llamadas | pestaña | `studio-voice-calls.ts`, `studio-voice-call-dialog.ts` | Registro sin números (alias y 4 últimos dígitos), eventos, sello, coste; «Pedir una llamada» (a un canario activo o, con el alcance `contacts`, a un contacto); «Cortar la llamada» | • Ver: `telephony.view`<br>• Pedir y cortar: `telephony.call_place` |
| Costes y métricas | pestaña | `studio-voice-costs.ts` | El día (hora de Bogotá) frente a sus techos, presupuesto, salud, recuentos | `telephony.view` |
| Contactos | pestaña | `studio-voice-contacts.ts`, `studio-voice-contact-dialog.ts` | «Dar de alta», cargar el consentimiento y que lo confirme otra cuenta, revocar, excluir, consulta al RNE | • `telephony.contacts_manage`<br>• Cuatro ojos (403 `four_eyes_required`)<br>• Mientras el alcance de las salientes sea `canary`, no se llaman |
| Laboratorio hablado | pestaña | `studio-voice-lab.ts`, `studio-voice-lab-conversation.ts` | Ver los cerrojos y el presupuesto; abrir (pide el micrófono); hablar, silenciar, «Colgar», «Contar lo que pasó»; veredicto Aprobar o Rechazar | • `ultron.voice_lab_run` (gasta)<br>• Veredicto: `ultron.approve` y `actions.verdict`<br>• Bandera `VOICE_LAB_ENABLED` |

Banderas de la voz que la pantalla enseña (`studio-voice-text.ts:154-161`): `CALLS_ENABLED_IN_CODE`, `ELEVENLABS_ENABLED`, `TWILIO_VOICE_ENABLED`, `VOICE_INBOUND_ENABLED`, `VOICE_OUTBOUND_ENABLED`, `ULTRON_STUDIO_VOICE_PUBLISHING_ENABLED`, `VOICE_LAB_ENABLED`, `VOICE_MONITOR_ENABLED`.

## 3. Bandeja de WhatsApp y marketing

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Mercadeo | `/marketing` | `modules/marketing.ts` | No leído en detalle | `marketing.view` |
| Bandeja V2 | `/marketing/inbox` | `modules/marketing-inbox-v2/inbox-v2-page.ts`, `conversation-list.ts`, `chat-thread.ts`, `message-composer.ts`, `context-panel.ts` | • Lista de conversaciones; hilo («Reintentar envío»); escribir<br>• **«Pausar IA» / «Reanudar IA»:** es lo que equivale a «tomar el control»<br>• «Resolver revisión»; diálogo «¿Era una queja?» | • `marketing.view`<br>• No verifiqué qué permiso pide «Pausar IA» |
| ¿Era una queja? | diálogo de la bandeja | `marketing-inbox-v2/staff-review-complaint.ts` | Sin indicar; «Sí, era una queja» (frena 30 días); «No era una queja» (suelta el freno); Otra cosa | • Solo con una revisión pendiente marcada como queja (`resolverQueja`)<br>• «No era una queja» exige `commercial_automation.complaints_dismiss` |
| Registrar una queja o ver autorizaciones | panel de contexto de la bandeja | `marketing-inbox-v2/context-panel.ts:105-107, 689` | Registrar una queja; ver las autorizaciones de contacto | Solo si el contacto tiene `lead_id`. `puedeQueja` también depende de si es socio; la lógica exacta no la leí |
| Supervisión del agente | `/marketing/supervision` | `modules/supervision/supervision-page.ts` | No leído | `marketing.view` |
| Analítica de pautas | `/marketing/analytics` | `modules/marketing-analytics/analytics-page.ts` | No leído | `marketing.view` |
| Citas | `/marketing/appointments` | `modules/marketing-appointments/appointments-page.ts` | No leído | `marketing.view` |
| Acciones del agente | `/marketing/agent-actions` | `modules/marketing-agent-actions/agent-actions-page.ts` | No leído | `marketing.view` |

Ojo para la demostración: bandeja, supervisión, analítica, citas y acciones del agente **no tienen entrada en el menú lateral**. En `marketing.ts` no encontré ningún enlace estático `routerLink="/marketing/…"`. Puede que se llegue por navegación desde código; no lo verifiqué, así que conviene tener las URL a mano.

## 4. Campañas automáticas (estrategias, autorizaciones y quejas)

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Campañas automáticas | `/marketing/automatizaciones` | `modules/commercial-automation/commercial-automation-page.ts` | Diez pestañas (`:50-59`), detalladas abajo | • Bandera del Studio y `ultron.view`<br>• Con el gobierno apagado, la sección lo dice (409)<br>• Las pestañas marcadas `gobierno: true` dependen de él; las `porEstrategia` piden una estrategia elegida (es mi lectura de los indicadores, no lo verifiqué) |

Pestañas de Campañas automáticas:

| Pestaña | Fichero | Qué se puede hacer | Permiso |
|---|---|---|---|
| Panel | `ca-panel.ts`, `ca-governance.ts` | Frenos y parada global | `commercial_automation.view`; frenos: `.stop`; soltarlos: `.release` (cuatro ojos) |
| Estrategias | `ca-strategies.ts` | No detallé los botones | `ultron.strategies_edit`, `ultron.strategies_publish`, `ultron.strategies_rollback` |
| Constructor | `ca-builder.ts`, `ca-sequence-flow.ts`, `ca-conditions-editor.ts` | No detallé los botones | `ultron.strategies_edit` |
| Simulación | `ca-simulation.ts` | Sintética; sobre una muestra real solo con `commercial_automation.simulate_real` | `ultron.strategies_edit` |
| Plantillas | `ca-templates.ts`, `ca-tpl-editor.ts`, `ca-tpl-detail.ts`, `ca-wa-preview.ts` | Plantillas de WhatsApp. Enviarlas a Meta y comprobar su estado pide `ultron.meta_templates_submit` (aprobadas por otra persona; no llega por defecto al Administrador). Esto sale del catálogo de permisos; no verifiqué los botones | `ultron.strategies_edit` |
| Gobierno | `ca-governance.ts` | Publicar, promover o reanudar (cuatro ojos: quien aprueba no publica); pausar o revertir | `ultron.strategies_publish`; pausar y revertir: `ultron.strategies_rollback` |
| Bandeja asistida | `ca-assisted.ts` | Reclamar casos y registrar resultados | `commercial_automation.assisted_work` |
| Historial por persona | `ca-timeline.ts` | Contactos automáticos de una persona por su seudónimo | `commercial_automation.timeline_view` |
| Autorizaciones de contacto | `ca-consents.ts` | Ver autorizaciones, Pedir autorización, Confirmar, Rechazar, Retirar, Releer | `consents_record` / `consents_confirm`, cuatro ojos, solo Super Admin por defecto |
| Vínculos de personas | `ca-bindings.ts` | Vínculos de personas con estrategias | `ultron.person_bindings_manage` (solo Super Admin por defecto) |

**Quejas:** no hay una pestaña propia en Campañas automáticas. Se registran desde el panel de contexto de la bandeja (`complaints_record`) y se confirman o descartan en el diálogo «¿Era una queja?» de la bandeja.

## 5. Planes

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Planes | `/plans` | `modules/plans.ts` | Crear, editar, duplicar, cambiar el estado, eliminar (`:1524-1633`); archivar y reactivar con motivo (`:406-475`) | • Ver: `plans.view`<br>• Crear, editar, duplicar, cambiar el estado, eliminar: `plans.manage`<br>• Archivar y reactivar: `plans.archive` |
| Editor de plan | modal | `modules/components/edit-plan-modal.ts` | Campos del plan; funciones de IA del plan con dos controles de potencia, `ai_nutrition_power` y `ai_routine_power`; candado «Nombre y beneficios» | • El candado se muestra si el servidor manda, para ese plan, `commercial_text_locked` (`api.service.ts:691-697`; `commercialTextLocked()` en el modal, `:102`)<br>• El servidor responde 403 `plan_commercial_text_forbidden`, y `plans.ts:89-98` explica qué llave falta<br>• Llave `plans.commercial_text`, solo Super Admin por defecto; el CRM no la pregunta |
| Traslados de plan | `/plans/transfers` | `modules/plan-transfers/plan-transfers-page.ts` | Mover un grupo de socios a otro plan sin cobrar | `plans.transfer` |

## 6. Usuarios, roles y permisos

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Configuración › Usuarios y roles | `/settings` (pestaña `roles`) | `modules/settings.ts:324-336` | Aquí se dan las llaves. El catálogo de permisos por grupos está en `services/access-control.service.ts` (p. ej. `:470` para PT-14) | `roles.manage`, `users.view`, `users.manage`. A `/settings` entra cualquier sesión; cada pestaña tiene su permiso |
| Otras pestañas de Configuración | `/settings` | `modules/settings.ts` | General, Gimnasio, Caja de Gimnasio, Preferencias, Notificaciones, Integraciones, Seguridad | Una búsqueda no mostró las líneas 327-328 y 332-334: puede haber más pestañas |

Llaves relevantes (`models/permissions.enum.ts:53-393`):
- **`ultron.*`:** `view`, `edit_draft`, `manage_rules`, `approve`, `publish`, `rollback`, `lab_manage`, `lab_run`, `campaigns_manage`, `canary_manage`, `canary_authorize`, `integrations_manage`, `voice_manage`, `voice_publish`, `voice_lab_run`, `strategies_edit`, `strategies_publish`, `strategies_rollback`, `person_bindings_manage`, `meta_templates_submit`.
- **`telephony.*`:** `view`, `call_place`, `contacts_manage`.
- **`commercial_automation.*`:** `view`, `simulate_real`, `timeline_view`, `assisted_work`, `stop`, `release`, `consents_record`, `consents_confirm`, `complaints_record`, `complaints_dismiss`.
- **`plans.*`:** `view`, `manage`, `archive`, `commercial_text`, `transfer`.
- **Marketing:** `marketing.view`, `marketing.manage`, `marketing.agent.manage`.

Según los comentarios del enum:
- **No llegan por defecto al Administrador:** `publish`, `rollback`, `lab_run`, `canary_authorize`, `integrations_manage`, `voice_publish`, `voice_lab_run`, `call_place`, `contacts_manage`, `meta_templates_submit`.
- **Solo Super Admin por defecto:** `person_bindings_manage`, `simulate_real`, `release`, `consents_*`, `complaints_*`, `plans.commercial_text`.

## 7. Caja, cobros y facturación

| Pantalla | Ruta | Fichero | Qué se puede hacer | Permiso o condición |
|---|---|---|---|---|
| Caja de Gimnasio | `/payments` | `modules/payments.ts` | Registrar pagos: efectivo, transferencia, tarjeta, PSE, Nequi/Daviplata, otro, mixto (`:3037-3046`). Anular, corregir, devolver, fechar hacia atrás, exportar | `payments.view`, `.create`, `.cancel`, `.correct`, `.refund`, `.backdate`, `.export` |
| Caja de Cafetería | `/caja` | `modules/caja.ts` | Ventas y cierres de caja; «Corregir medio» y «Devolver» (`:2125-2128`) | `cash.products.*` o `cash.gym.*` (basta uno) |
| Facturación electrónica | `/electronic-invoices` | `modules/electronic-invoices.ts` | No leído en detalle | `billing.view`, `billing.manage` |
| Comisiones | `/commissions` | `modules/commissions.ts` | No leído | `commissions.*` |
| Exportaciones | `/exports` | `modules/exports.ts` | No leído | `members.export` o `payments.export` |

## Procesos de extremo a extremo

1. **Versión con cuatro ojos.** Tablero: editar capas → Validar → Guardar borrador → Crear versión → Versiones › Enviar a revisión → **otra cuenta**: Aprobar o Rechazar.
2. **Laboratorio de una versión.** Versiones › «Probar en el laboratorio» (`?version=`) → Ejecuciones: Simulación del Studio o Recorrido del motor → Estimar → Ejecutar → casos, transcripción y recorrido del motor → Comparar con la línea base → **otra cuenta**: Veredicto.
3. **Publicar en canario.** Versión aprobada con veredicto «Aprobada» → Versiones › Publicar en canario (diálogo de requisitos) → barra de publicación (vigente, llave, sello) → «Turnos de la canaria». Solo si `readsVersions` es true.
4. **Promover o revertir.** Versiones › Promover a todas (evidencia del canario) → o Revertir → o la barra › «Volver a Legacy». La deriva bloquea promover.
5. **Comparar.** Versiones › «Comparar con…» (línea base, borrador u otra versión); en el laboratorio, «Comparar con la línea base».
6. **Reglas y auditoría.** Panel Reglas: crear, editar o archivar con análisis de contradicciones → panel Auditoría.
7. **Número canario.** Integraciones › Números canarios: Registrar (cuenta A) → Autorizar (cuenta B) → Activar → versión esperada → Desactivar o Revocar con motivo.
8. **Campaña de Meta y configuración.** Integraciones › Campañas de Meta: Asociar, Sustituir, Desactivar → Twilio: comprobación y Reconocer la configuración → pestaña Voz: Reconocer.
9. **Voz de Sofía.** Voz › Perfil: Nuevo perfil → enviar a revisión → **otra cuenta** aprueba → Publicación: publicar en canario (catálogo de planes PT-14) → «Lo que rige ahora» → Estado: freno y soltarlo.
10. **Laboratorio hablado.** Voz › Laboratorio hablado: ver cerrojos y presupuesto → abrir (micrófono) → conversar → Colgar → «Contar lo que pasó» → **otra cuenta**: Aprobar o Rechazar.
11. **Llamada saliente de prueba.** Voz › Estado (puertas) → Llamadas: «Pedir una llamada» a un canario activo → eventos y sello → «Cortar la llamada» → Costes y métricas.
12. **Contacto de voz (fase 4b).** Voz › Contactos: Dar de alta → cargar el consentimiento → **otra cuenta** confirma → excluir o RNE. Solo se llaman con el alcance `contacts`.
13. **Bandeja y toma de control.** `/marketing/inbox` → elegir conversación → «Pausar IA» → responder → «Reanudar IA» → «Resolver revisión».
14. **Queja.** Panel de contexto de la bandeja: registrar queja → el diálogo «¿Era una queja?» confirma (freno de 30 días) o «No era una queja» → efecto en Campañas automáticas › Panel e Historial por persona.
15. **Autorización de contacto y campaña automática.** Campañas automáticas › Autorizaciones: Pedir (cuenta A) → Confirmar o Rechazar (cuenta B) → Retirar. Después: Estrategias → Constructor → Simulación → Plantillas (enviar a Meta) → Gobierno (publicar con cuatro ojos) → Panel (frenos y parada global) → Bandeja asistida.

Procesos adicionales que conviene cubrir en la capacitación:
- **Planes:** editar un plan publicado → cambiar nombre o beneficios → candado y 403 PT-14 → lo hace Super Admin → archivar o reactivar → `/plans/transfers`.
- **Cobro:** Caja de Gimnasio (pago) → Facturación electrónica.
- **Llaves:** Configuración › Usuarios y roles, antes de la demostración, para preparar las dos cuentas de los cuatro ojos.

## Lo que NO encontré

- **Base de conocimiento:** ni ruta ni pantalla en `app.routes.ts`. Si existe, sería una capa dentro del tablero; no lo verifiqué.
- **Monitor o supervisión dentro del Studio:** no tiene ruta propia. Existe `/marketing/supervision` (fuera del Studio) y la bandera `VOICE_MONITOR_ENABLED` de la voz.
- **Una ruta o pestaña de «Versiones e instrucciones» o de «Compilador»:** no existe como pantalla aparte. Las versiones son un panel lateral del tablero; las instrucciones solo aparecen como el dato «Prompts: base y compilador» en la estimación del recorrido del motor.
- **Menú lateral sin entrada** para la bandeja, supervisión, analítica, citas y acciones del agente.
- **Desenrutados a propósito:** `/attendance` y `/face-point`. `/finanzas` está vivo pero fuera del menú.
- **Una pestaña de «Quejas»:** no existe; las quejas se gestionan desde la bandeja.
- **No verificado:** el permiso exacto de «Pausar IA», la lógica de `puedeQueja`, los botones de Estrategias, Constructor, Gobierno y Plantillas, y el contenido de supervisión, analítica, citas, acciones del agente, facturación y comisiones.

NO GUARDADO: el modo de solo lectura me impide crear el fichero.