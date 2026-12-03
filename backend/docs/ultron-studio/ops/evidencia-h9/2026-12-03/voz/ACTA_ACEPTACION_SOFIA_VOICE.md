# Sofía Voice · Acta de aceptación de la primera llamada real (AUT-VOZ-3C)

03-12-2026 · Autor: lead (Claude) · Horas en UTC (Bogotá = UTC − 5). Autorización: AUT-VOZ-3C, firmada por el propietario; resumen en `literal-AUT-VOZ-3C.txt`.

## Veredicto

**LLAMADA TELEFÓNICA RECIBIDA — CONVERSACIÓN FUNCIONAL NO VALIDADA.**

| Ámbito | Resultado |
|---|---|
| **Validación canaria** (1 llamada a 1 canario autorizado) | **Parcial.** La cadena técnica y los controles funcionaron de punta a punta. El teléfono sonó con la identidad correcta. **No hubo audio audible ni conversación.** |
| **Habilitación general de la telefonía** | **NO habilitada ni autorizada.** Contactos de voz apagados, entrantes apagadas, salientes apagadas después de la prueba, cupo y presupuesto a 0, frenos echados. |

## Criterios de la llamada (protocolo §4.1)

| # | Criterio | Resultado |
|---|---|---|
| S-1 | Suena el …6026 | ✅ Sonó unos 11 s y lo contestó el propietario |
| S-2 | Número visible | ✅ «Iron Body Neiva», terminado en 5483 |
| S-3 | Aviso de IA y saludo | ❌ ElevenLabs los **generó** («asistente virtual… un sistema de inteligencia artificial…», turno 0, INTERRUMPIDO), pero el propietario **no oyó nada** |
| S-4 | Conversan y cuelga | ❌ 0 turnos de la persona. Fin a los 10 s: «Error en la llamada» en el iPhone; ElevenLabs: «Call ended by remote party» |
| S-5 | 202 y estados | ✅ 202. `requested → dialing → completed` (sin `active`, porque no se usaron herramientas) |
| S-6 | Post-llamada sin violaciones, con coste | ⚠️ Procesada y sello verificado, pero **1 violación**: `voice_notice_missing` en el turno 0, que quedó cortado antes del «no recibir más llamadas». Coste: ver más abajo |
| S-7 | `planResultBytes` | N/A: no se usó `consultar_planes` |
| S-8/S-9 | Conciliación | ✅ La lista de Twilio ve la llamada (`completed`, 10 s, de …5483 a …6026); en seco, `unknown 0`. Tarifa: pendiente |
| S-10 | Segunda petición denegada | No hecha: P-14 (con el freno echado no cabe ninguna) |
| S-11 | «Completada» y sin freno | ❌ Completada, pero el guardián **echó el freno** `guard_violation`, como manda su diseño de fallo cerrado |
| S-12 | Twilio y códigos de inicio de sesión después | Vigilancia de 60 min: ver el apartado de vigilancia |

## Cronología (UTC)

| Hora | Qué |
|---|---|
| 16:20:24 | Freno `cost_cap` del 24-11 soltado por #27 (B-1) |
| 16:31:32–56 | `salientes on --cupo=1 --presupuesto=2.00` aplicado (B-2): workers 14/0 y errores 3330 → 3330 |
| 16:32:19–42 | `expectativa llamadas` aplicada (B-3) |
| ≈16:35 | Reconocimiento de la configuración por #27 (B-4): integraciones OK |
| 16:36 | Comprobaciones previas en verde. **E22-8: lo usa solo el número** |
| 17:11:27 | Petición desde el CRM (#27) → 202 |
| 17:11:28 | ElevenLabs/Twilio la inician (HTTP 200) |
| 17:11:39 | Contestada. Stream de medios abierto (`stream_sid`). Sofía, turno 0, en t = 0 s |
| 17:11:49 | Fin de la llamada (10 s); iPhone: «Error en la llamada» |
| 17:11:52 | Post-llamada: sello verificado, 1 violación → **freno `guard_violation`** (incidente #12) |
| 17:15:09–36 | `salientes off` aplicado (C-1) |
| 17:15:47–16:14 | `expectativa fase2` aplicada (C-2) |
| ≈17:17 | Reconocimiento por #27 (C-3): integraciones OK, sin `config_drift:voice` |
| 17:20:06 | La conciliación echa `cost_cap:2026-12-03` por diseño (reabre el #9) |

**Estabilidad de General y WhatsApp:** comprobada antes y después de los 4 reinicios de colas (E2–E7). Siempre General activo, Meta sin fallos, colas vacías, 14/14 workers y API 200.

## Causa: lo comprobado y lo que falta

**Comprobado:**

- **La señalización funcionó.** Twilio la da por `completed` a los 10 s, y ElevenLabs por `answered`, con el stream de medios abierto y sin error ni avisos.
- **Hubo audio de Sofía generado** (texto del turno 0), **pero no se oyó**. Tampoco llegó audio de la persona: 0 turnos transcritos.
- **No es una decisión del propietario.** No colgó; el iPhone mostró «Error en la llamada».
- **Se descartan con evidencia:**
  - el formato de audio: el agente está en `ulaw_8000` en los dos sentidos;
  - nuestros webhooks: post-llamada 200, sin fallos;
  - E22-8;
  - presupuesto, cupo y frenos, que estaban como se acordó;
  - la identidad del número, que se vio bien.
- **El 24-11 ocurrió lo mismo:** contestada, 0 turnos de la persona y «Call ended by remote party». La hipótesis del filtro del iPhone queda **muy debilitada**: el patrón es sistemático.

**Hipótesis principal, no demostrada:**

- Entre Twilio y ElevenLabs no fluyó audio por el stream, en ningún sentido.
- Al no recibir medios, la red del operador cortó la llamada por inactividad a los ≈10 s, y por eso el iPhone mostró «Error en la llamada».

**Por qué no se puede demostrar desde el servidor:** la API key restringida de voz lista llamadas, pero devuelve **401** al pedir el detalle de la llamada, sus Notifications (códigos de error), sus Events (el stream) o Voice Insights.

## Diagnóstico actualizado (≈17:35 UTC)

Evidencia nueva:

- **Twilio Insights, leído por el propietario en la consola:**
  - Who Hung Up: **callee**.
  - **Silence Detected: true**.
  - Last SIP Response: **200 OK**.
  - Packet loss, jitter y high PDD: **false**.
  - Códec **PCMU**. Duración 10 s. Origen Claro, destino Movistar.
- **Lista de llamadas de Twilio, leída por el lead con el recurso de la conciliación** (`L5-answered-by.txt`): **`answered_by: "unknown"`**.
- **Código:**
  - Nuestro servidor activa en cada saliente la detección de contestador de Twilio: `twilio_machine_detection: {mode: enable, actions: hang_up si fax o machine_start}`, en `ElevenLabsCallStarter::requestBody`.
  - Lleva ahí desde el 03-11 (`4ae91fda`), así que **también estaba en la llamada del 24-11**.

**Concluido con evidencia:**

1. **La llamada se estableció con normalidad.** SIP 200 OK; códec PCMU, el mismo `ulaw_8000` del agente.
2. **El transporte no degradó el audio.** Sin pérdida, sin jitter y sin retardo de marcación: no es un problema de calidad en la ruta Claro → Movistar.
3. **El silencio fue real durante toda la llamada.** Lo dicen Insights y el propietario.
4. **La AMD estaba activa y no pudo clasificar** (`unknown`).
5. **La desconexión se señalizó desde el lado del destino a los 10 s**, con «Error en la llamada» en el iPhone. Es una liberación de la red o del terminal: «callee» indica de qué lado vino la señal, no que el propietario colgara, y él no pulsó «Colgar».
6. **Nuestra parte funcionó:** petición, sello, post-llamada y controles. ElevenLabs no registró errores.

**Sigue sin demostrarse:**

- **Si ElevenLabs llegó a enviar audio a Twilio.** El turno 0 es el primer mensaje fijo, que se anota al empezar aunque no se oiga. No hay grabación, por diseño, y la key no lee los eventos del Stream.
- **Cuándo terminó la AMD y cuándo arrancó el Stream.** Se ve en la consola: eventos de la llamada o Request Inspector.
- **La causa exacta de la liberación en Movistar.** No hay Q.850 visible.
- **Si el silencio se repite sin AMD, o con otro operador o terminal.**

**Hipótesis principal, la mejor sostenida:**

- La AMD retuvo la llamada en análisis: el destino oye silencio mientras Twilio decide si es una persona o un contestador.
- Al no clasificar, el audio de Sofía no llegó a reproducirse.
- La red o el terminal de destino cortaron la llamada con error a los ≈10 s.

Encaja con:

- el silencio que marca Insights;
- la AMD en `unknown`;
- 0 turnos de la persona;
- el turno 0 «interrumpido»;
- el 24-11 (24 s mudos hasta el corte desde el CRM).

**Aclaración del propietario (≈17:40 UTC):**

- Contestó y **esperó en silencio** a oír a Sofía.
- Casi al final dijo «¿Aló?», y enseguida apareció «Error en la llamada».
- No colgó.

**Encaja con el comportamiento de la AMD de Twilio en modo `Enable`:**

- con silencio inicial, devuelve `unknown` tras el `MachineDetectionSilenceTimeout`, que por defecto es de ≈5 s;
- el «¿Aló?» final explica que el turno 0 figure como «interrumpido».

Explica el `unknown`, **pero no demuestra que la AMD causara el silencio** ni el corte con error.

**Lo que cuesta cada opción y a qué afecta:**

| | A · «¿Aló?» al contestar | B · AMD apagada solo para el canario |
|---|---|---|
| Cambios en producción | **Ninguno** | Código en 3 ficheros: `PlaceOutboundVoiceCall` marca el destino canario; `OutboundCallRequest` lo transporta; `ElevenLabsCallStarter` manda la AMD `disable`. Más la prueba `ElevenLabsCallStarterTest`, la enmienda del contrato (P-10 y E1-8: «el buzón solo admite `hang_up`») y un despliegue E.1 |
| A quién afecta | A nadie | Solo a las salientes de Sofía a `canary_registry`: no toca clientes (contactos de voz apagados), ni ULTRON General, ni WhatsApp. El despliegue E.1 reinicia las colas, como los mandos de voz de hoy |
| Qué demuestra | `answered_by` = `human` y Sofía se oye → causa confirmada (AMD con un destino que calla). `human` y silencio → **la AMD queda descartada**: el problema está en el audio Twilio↔ElevenLabs | Sofía se oye → la AMD era la causa. Silencio → AMD descartada |
| Coste añadido | 0 | Desarrollo, revisión y despliegue (≈1–2 h) |
| Efecto secundario | Ninguno | En el canario, un buzón ya no se cuelga solo: Sofía hablaría hasta 300 s (≤ US$ 0,61 + ElevenLabs) |

**Recomendación del lead:**

- **A para la próxima prueba:** contestar con «¿Aló?» en el primer segundo y esperar unos 5 s en silencio.
- **B, preparada en local y sin desplegar**, solo para el caso de que la AMD vuelva a dar `unknown` aunque se hable al contestar.

**Para cualquier habilitación general futura:** la AMD hay que revisarla igualmente, porque hay clientes que contestan callados.

**Restricción de calendario:** la frecuencia al …6026 es de 1 al día y 2 en 7 días.

- Si la próxima prueba es el 04-12, será **la última hasta el 10-12**.
- La alternativa es un segundo canario de otro titular y otro operador, que sustituiría al …6026, porque solo puede haber uno activo.

## Corrección mínima para la próxima prueba autorizada (sin reconstruir nada)

**A · Sin ningún cambio.** Es la recomendada para la siguiente prueba.

1. Al contestar, decir **«¿Aló?» de inmediato** y esperar: la AMD reconoce a una persona en 2–3 s.
2. Después, leer en la consola de Twilio `answered_by` (debe salir `human`) y los eventos del Stream.
3. Si Sofía se oye, la causa queda confirmada: la AMD frente a un destino que calla.

**B · Un parámetro.**

- Desactivar la AMD **solo para las llamadas al registro canario** (`target_source = canary_registry`): en el teléfono del propietario no hay buzón que filtrar.
- Es una línea en `ElevenLabsCallStarter::requestBody`, con enmienda de contrato (E1-8), pruebas y despliegue E.1.
- **Exige autorización.** Procede si con A sigue el silencio, o si se quiere que el canario no dependa de cómo se conteste.

**Complemento, con autorización aparte:** permiso de **solo lectura** de los eventos y errores de la llamada para la API key de voz, para que el servidor vea la causa sin consultar la consola.

**Nota de diseño para cualquier habilitación general futura** (no es un pendiente de hoy): con la AMD en `enable`, el cliente que conteste callado oirá silencio. Antes de llamar a contactos reales hay que revisar su modo (por ejemplo, asíncrono o `detect_message_end`) y el texto del aviso.

## Siguiente paso mínimo (sin llamar y sin cambiar nada)

1. **El propietario, en la consola de Twilio:** Monitor → Logs → Calls → la llamada de las 12:11:39 de Bogotá (…5483 → …6026, 10 s). Leer o capturar:
   - **Voice Insights → Call Summary:** quién desconectó, respuesta SIP / Q.850, avisos de silencio o de audio en un solo sentido;
   - **Events:** inicio, parada o **error del Stream**;
   - **Notifications/Errors:** códigos 31xxx.
2. **En ElevenLabs:** Conversations → `conv_9401…` → cualquier error de telefonía.
3. **Alternativa** (otra autorización): dar a la API key de voz permiso de **solo lectura** del detalle de llamadas, Notifications y Insights, para que el servidor lo lea.

## Corrección mínima según lo que se encuentre

**A · Error del Stream (31920–31951) o ElevenLabs no envía audio.** Es un problema de la integración ElevenLabs↔Twilio. Sin código nuevo:

- volver a importar el número en ElevenLabs con la API key restringida de voz. Coincide con la solución de E22-8 (13.4), con autorización aparte;
- abrir un caso con ElevenLabs, con `conv_9401…` y el SID.

**B · Twilio envía medios y el operador o el terminal cortan** (SIP 4xx/5xx, Q.850 41/127…). Es un problema de interconexión con el caller ID verificado:

- probar con un segundo canario de otro operador;
- o, con decisión del propietario, usar un número comprado en Twilio.

**C · Audio solo de ida (sale de Twilio, el teléfono no lo reproduce).** Probar con otro terminal canario.

**Además, a considerar y sin urgencia:** el saludo dura ≈18–20 s y el «no recibir más llamadas» va al final. Cualquier corte o interrupción antes de esa frase hace saltar `voice_notice_missing`. Adelantarlo es un cambio del perfil de voz, con laboratorio, veredicto y publicación.

**Próximo intento:** como pronto el 04-12, por la frecuencia de 1 al día al …6026. Exige:

- una autorización nueva (AUT-VOZ-3D);
- soltar los frenos #3 (`guard_violation`, causa entendida) y #4 (`cost_cap` del 03-12);
- y el procedimiento de siempre.

## Costes

| Concepto | Importe |
|---|---|
| Reserva de la puerta (no es un cargo) | US$ 0,9605 |
| ElevenLabs | **US$ 0,0128** (70 créditos; `cost_fiat`) |
| Twilio | Pendiente de tarifar: ver la vigilancia |
| Tope del día | US$ 2,00 (no se superó) |

## Estado seguro final (verificado a las 17:16–17:24)

- **Salientes apagadas.** Cupo 0, presupuesto 0, Twilio Voice apagado, expectativa «fase2», configuración reconocida.
- **Frenos de voz echados:** #3 `guard_violation` y #4 `cost_cap:2026-12-03`. Incidentes #12 y #9 abiertos, como se esperaba.
- **0 llamadas vivas.**
- **General y WhatsApp** funcionando, sin cambios de configuración. El #11 `publication_drift` (M-13) es ajeno a la voz.

## Vigilancia de 60 min (C-5): COMPLETADA

Cortes de las 17:46 y las 18:16 UTC, en `C5-vigilancia-1746.txt` y `C5-vigilancia-1816.txt`.

- **Cuenta de Twilio:** `h8-twilio-check` da **APTA · cuenta principal**. En la cuenta hay 1 llamada, la nuestra, `completed`, y **0 ajenas**.
- **Conciliación:**
  - `known 1` y `unknown 0`: **ve la llamada (S-9)**;
  - `wouldOpenBrake false`;
  - `costCap true`, que es el freno del día, esperado.
- **Códigos de inicio de sesión:** 0 errores de Twilio, Verify, OTP o SMS en el log.
  - En las dos ventanas nadie pidió un código; el último fue el de un socio a las 14:46, verificado.
  - No se pudo observar ningún envío real durante la vigilancia.
- **Frenos de voz:** #3 (`guard_violation`) y #4 (`cost_cap:2026-12-03`) siguen echados.
- **General** (en pausa desde las 17:44:19) **y WhatsApp:**
  - estables;
  - eventos de Meta procesados sin fallos;
  - colas vacías y 0 errores;
  - 14/14 workers y API 200.

**Coste de Twilio:** a las 18:16 UTC todavía sin tarifar (`price` null en Twilio; `carrier_cost_micros` null). Lo recogerá la conciliación en una pasada posterior. Referencia: ≈ US$ 0,12 por el minuto facturado.

## Evidencias (en `_checkpoints/voz-20261203/`)

| Ficheros | Contenido |
|---|---|
| `A1-A6-previas.txt`, `A7*`, `A8-e22-8.txt`, `B5*` | Comprobaciones previas |
| `B1-freno-tras-soltar.txt` | Freno soltado |
| `B2-salientes-on.txt`, `B3-expectativa-llamadas.txt` | Encendido |
| `C1-salientes-off.txt`, `C2-expectativa-fase2.txt` | Apagado |
| `E0`–`E7` | Estabilidad |
| `L0-llamada-linea-de-tiempo.txt` | La llamada |
| `L1-post-llamada.txt` | Eventos y registro de voz |
| `L2-conversacion-elevenlabs.txt` | Turno 0 y motivo del fin |
| `L3*-causa-silencio.txt` | Twilio 401, lista de la conciliación, metadatos de ElevenLabs y formatos del agente |
| `L4-ack-registros-webhooks.txt` | Reconocimiento, registros y webhooks |

**Errores del lead:**

- A las 16:10:39, una consulta en línea dejó un ERROR en el log de producción. Está anotado en el acta de General.
- Un bucle de vigilancia esperó mal en zsh durante la supervisión de General. Se corrigió.
