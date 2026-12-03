# NOTA_ENMIENDA · borrador de enmienda del contrato H8 (opción B: el canario sin detección de contestador)

> **Borrador, no aplicado.** Lo preparó backend en local el 03-12-2026 sobre `22f655d5`, en la rama `fix/voz-amd-canario`, sin commit.
>
> `backend/docs/ultron-studio/ULTRON_STUDIO_H8_CONTRACT.md` **no se ha tocado**. El lead fija el número, el texto final y cuándo se registra. El borrador solo vale con la decisión escrita del propietario sobre [P-10] para el canario.
>
> **Numeración.** La última enmienda del H8 es la 21 (E21-1 a E21-7). Los protocolos de voz AUT-VOZ-3B, 3C y 3D ya citan «E22-8» (el secreto de Twilio en ElevenLabs) y «E22-11» (la suspensión de Twilio del 06-11) con otro sentido. Si esta enmienda se numerara 22, sus ids chocarían con esas citas. Por eso aquí va como **Enmienda NN**, con ids `ENN-1` a `ENN-6`.
>
> **Comentarios del código.** Los comentarios del código dicen «borrador de enmienda de P-10 y E1-8 (03-12-2026)». Hay que cambiarlos por el id final en cinco sitios:
> - `OutboundCallRequest.php`;
> - `ElevenLabsCallStarter.php`, en el docblock de `requestBody()`;
> - `PlaceOutboundVoiceCall.php`, en la línea de `canaryRegistry:`;
> - las dos pruebas nuevas.

---

## Enmienda NN (borrador del 03-12-2026, pendiente de la decisión escrita del propietario): la saliente al registro canario, sin detección de contestador

**Qué pasó en la llamada canaria del 03-12-2026:**
- Se contestó (SIP 200 OK, códec PCMU), pero el propietario no oyó nada.
- La detección de contestador de Twilio dio `answered_by: unknown` e Insights marcó silencio.
- A los 10 s el teléfono cortó con «Error en la llamada».

**Desde cuándo se pide la detección:** desde `4ae91fda`, toda saliente la pide en `ElevenLabsCallStarter::requestBody()`, también la del 24-11. La petición manda `twilio_machine_detection = {mode: enable, actions: [{action: hang_up, answered_by: [fax, machine_start]}]}`.

**Qué dice la documentación de Twilio** (consultada el 03-12-2026):
- Con la detección síncrona, Twilio retiene la llamada hasta tener el veredicto: «Twilio blocks the call. The call resumes when the AMD service completes answering machine detection».
- Si quien contesta calla, el veredicto es `unknown` cuando se agota el silencio inicial (`MachineDetectionSilenceTimeout`, 5000 ms por defecto).

Por eso la detección es **la sospecha principal, pero no una causa demostrada**. Si con esta enmienda el silencio se repite, la detección queda descartada y el diagnóstico pasa a la integración entre Twilio y ElevenLabs, como prevé AUT-VOZ-3D.

**Qué enmienda:**
- **D8-12**, en el punto «Petición a ElevenLabs» (hoy: «`twilio_machine_detection` según [P-10]»);
- la aplicación de **[P-10]** al registro canario;
- **E1-8** («el buzón solo admite `hang_up`»), solo en cómo se aplica a la petición saliente.

`CALLS_ENABLED_IN_CODE` no cambia. Nada se despliega ni se habilita sin su autorización específica (AUT-VOZ-3D: «E.1 y la enmienda del contrato H8»).

| Id | Qué | Decisión / hecho |
|---|---|---|
| ENN-1 | D8-12 y [P-10]: la saliente al **registro canario** va sin detección de contestador | **Qué cambia en la petición.** Si la fila sellada dice `target_source = canary_registry` (`VoiceCallContext::SOURCE_CANARY_REGISTRY`), la petición **omite** `telephony_call_config.twilio_machine_detection`. No se manda ni `null` ni un valor `disable`. Ese valor no existe: según la referencia oficial de ElevenLabs (`POST /v1/convai/twilio/outbound-call`, consultada el 03-12-2026), `mode` solo admite `enable` o `detect_message_end`, y la detección se apaga así: «Omit or set to null to disable it». **Qué no cambia:** el resto del cuerpo (`call_recording_enabled = false`, `twilio_call_recording_enabled = false`, `ringing_timeout_secs` [P-10] y `conversation_initiation_client_data`, con `user_id = call_ref` y las cuatro variables). Cualquier otro destino, `voice_contacts` o cualquier otro, sigue llevando la detección igual que hoy. **Cómo se construye:** `OutboundCallRequest::$canaryRegistry` es un booleano, `false` por defecto. Lo pone `PlaceOutboundVoiceCall::request()` con el origen sellado, el mismo que ya decide de dónde se descifra el número. Lo lee `ElevenLabsCallStarter::requestBody()`, que es el único sitio que construye la clave. **Criterio: el destino sellado, no quién pide la llamada.** Por eso también entra la saliente de una estrategia (V9) cuyo destino es un canario de voz activo: la parte canaria en alcance `canary`, de `OutboundGate::strategyTarget()`. Hoy esa saliente no puede salir, porque `OutreachSendGate::SENDS_ENABLED_IN_CODE = false`. Si el propietario quiere que conserve la detección, basta una condición más en el job (`requested_by_type`) y su prueba |
| ENN-2 | E1-8 no cambia como regla | El compilador y la especificación del agente siguen admitiendo solo `hang_up` (`VoiceAgentSpec::VOICEMAIL_POLICIES` y `StudioVoiceCompiler::VOICEMAIL_POLICIES`). No hay política de buzón nueva. No cambia ninguna huella de agente ni `compiler-cases.json`. La petición al canario sigue diciendo `voicemailPolicy = hang_up`, pero sin detección esa política no llega a dispararse |
| ENN-3 | El efecto que se acepta | **En el canario, si contesta un buzón, la llamada ya no se cuelga sola.** Sofía habla (el aviso de IA y el saludo) hasta que pase una de tres cosas: el otro lado cuelga; el agente usa `end_call` (su descripción es solo «Termina la llamada» y la plantilla no tiene ninguna regla de buzón); o se agota `max_duration_seconds` del perfil, que es de 300 s en la publicación vigente (techo de 600 s). El buzón puede grabar el aviso. **El gasto sigue acotado (protección 12).** La reserva de cada llamada ya se calcula con la duración máxima. La fórmula de `VoiceCostGuard::reserveMicros()` es `ceil(segundos máximos / 60) × (ElevenLabs + tramo de Twilio + Media Streams)`. La reserva cuenta dentro del cupo y del presupuesto del día. Con Twilio a ≈ US$ 0,12/min, son unos US$ 0,61 por 5 min, más ElevenLabs. Sin detección, Twilio tampoco retiene la llamada a la espera de un veredicto |
| ENN-4 | Lo que no cambia | <ul><li>La ruta y los hosts.</li><li>`ElevenLabsCallStarter` sigue siendo el único fichero que nombra la ruta (guarda de SEC8 en `VoiceIsolationTest`).</li><li>La grabación apagada [P-7], el timbre y las variables.</li><li>Los conjuntos cerrados: buzón, orígenes y motivos.</li><li>La puerta, la política y las cerraduras del job (DF-G9).</li><li>El fixture `outbound-gate-cases.json` y su generador `sec_gate.py`. El fixture no afirma ningún valor de `twilio_machine_detection`: lo lista en `configurablePaths` («P-10, tipo por confirmar») y no en `bodyAssertions`. Su caso `job[0]`, que es un canario, sigue valiendo.</li><li>El simulador del banco: `sim-elevenlabs.cjs` ya admite una petición sin la clave; en ese caso no manda `MachineDetection` a Twilio.</li><li>La puerta de diff del H9 (`OutreachIsolationTest::DIFF_GATE`): no incluye ningún fichero del cambio, y la voz no gana ficheros nuevos. Su prueba está en verde con el cambio (03-12-2026).</li></ul> |
| ENN-5 | Pruebas | <ul><li>**`ElevenLabsCallStarterTest::test_el_registro_canario_va_sin_deteccion_de_contestador_y_el_resto_del_cuerpo_no_cambia`.** Prueba el cuerpo puro: el canario va sin la clave y sin un valor inventado; otro destino la lleva igual que hoy, también sin indicarlo; el resto es idéntico y va en el mismo orden.</li><li>**`PlaceOutboundVoiceCallRecheckTest::test_con_todo_en_regla_el_canario_sale_sin_deteccion_de_contestador_y_otro_destino_con_ella`.** Usa el job y el iniciador de verdad, y solo finge la red. El POST del canario sale sin la clave y el del contacto, con ella.</li></ul>**Sobre `22f655d5` las dos fallan:** la primera con `Unknown named parameter $canaryRegistry`; la segunda, porque el POST del canario lleva `twilio_machine_detection`. **Con el cambio pasan las dos:** 2 pruebas, 22 aserciones. Las suites de voz siguen en verde (las cifras están en el informe de backend) |
| ENN-6 | Despliegue y vuelta atrás | **Qué se despliega:** solo código, tres ficheros de `app/`. Sin migraciones, sin configuración y sin variables nuevas. **La cola:** la petición se construye al marcar, así que una saliente que ya esté en la cola sale con el código del worker que la tome. Por eso, tras desplegar, `queue:restart`: el worker `ironbody-voice` es el que carga el job. **Vuelta atrás:** revertir el commit; el canario vuelve a pedir la detección. **Antes de desplegar:** la decisión escrita del propietario sobre [P-10] para el canario, la revisión independiente y la autorización de despliegue |
