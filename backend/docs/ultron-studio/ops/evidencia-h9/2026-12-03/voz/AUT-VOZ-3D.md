# AUT-VOZ-3D · para firmar el 04-12-2026 (conversación real con Sofía, opción B desplegada)

Base: AUT-VOZ-3C (03-12), el mismo procedimiento ya validado (B-1…B-5, «llame ahora», L-1…L-5 y C-1…C-5, con la sonda de estabilidad de General y WhatsApp antes y después de cada reinicio de colas). Sustituye al borrador `AUT-VOZ-3D_borrador.md`, que era para la opción A. Las diferencias con 3C van marcadas **(3D)**.

> «A3 · **AUT-VOZ-3D** · 04-12-2026. Autorizo **una** llamada saliente de prueba de ULTRON («Sofía») desde el CRM al canario, para validar una conversación real. **(3D)** La del 03-12 se contestó, pero no hubo audio: la detección de contestador de Twilio dio `unknown`, Insights marcó silencio y el teléfono cortó con «Error en la llamada» a los 10 s. Desde el 03-12 está desplegada la **Enmienda 23 del contrato H8** (opción B): la saliente al registro canario va **sin detección de contestador**; el resto de destinos, igual que antes. Condiciones:
> - **Origen:** el número empresarial …5483 (caller ID verificado, cuenta principal de Twilio, compartido con WhatsApp; importado en ElevenLabs solo para salientes y sin agente).
> - **Destino:** exclusivamente mi canario …6026 («Movil prueba 1»), activo y con consentimiento registrado. Sin contactos adicionales.
> - **Agente:** publicación 1, agente 6, huella `2474d9e8821e`, perfil «Sofia Medellin» rev. 3 aprobado por #38. Si cambia la publicación o la huella, no se llama. Acepto, como el 03-12, la actualización de los planes #2 y #4 del 01-12 (O-U7-1).
> - **(3D) Cómo contesto:** contesto con normalidad y **no digo nada**: Sofía debe hablar primero (el aviso de IA y el saludo). Si en 5 s no oigo nada, digo «¿Aló?» una sola vez (solo para diagnosticar) y espero hasta 30 s más antes de colgar. Si Sofía habla, mantengo una conversación natural de 1 a 3 minutos: pregunto por los planes y por cómo empezar, y me despido.
> - **Horario:** 04-12-2026, de 08:00 a 13:15 o de 15:35 a 18:20 (hora de Bogotá), fuera de las oleadas y en las ventanas del monitor.
> - **(3D) Frecuencia:** sé que es la segunda llamada al …6026 en 7 días. Si no sale bien, no habrá otra a este número antes del 10-12-2026.
> - **Una sola llamada:** si no contesto, está ocupado, responde el buzón o falla el proveedor, no se repite.
> - **Duración:** máximo 300 s (el perfil y `VOICE_PER_CALL_MAX_SECONDS`), timbre máximo de 30 s, sin grabación y sin transferencias. Cupo 1 diario. Presupuesto máximo diario US$ 2,00; reserva de US$ 0,9605; Twilio ≈ US$ 0,12/min (hasta ~0,61) más ElevenLabs. **(3D)** Sin la detección, si contestara un buzón la llamada no se colgaría sola: dura como mucho los 300 s, dentro de la reserva.
> - **Saldo de Twilio leído antes de llamar:** US$ ____.
>
> **Ejecución autorizada:**
> 1. **(3D)** Comprobar que el código servido es el de la Enmienda 23 (sonda sin red: el cuerpo al canario sin detección y el de otro destino con ella).
> 2. **(3D)** Soltar desde #27, con nota, el freno de voz `cost_cap:2026-12-03` (#4), echado por diseño al apagar con la reserva comprometida. El `guard_violation` del 03-12 ya lo soltó el propietario el 03-12 para cerrar el incidente #12. Si aparece cualquier otro freno, no se suelta y no se llama.
> 3. `salientes on --cupo=1 --presupuesto=2.00`, solo para el canario.
> 4. La expectativa «llamadas» y el reconocimiento por un Super Admin.
> 5. Los reinicios ordenados de colas que piden esas órdenes, comprobando la estabilidad de ULTRON General y WhatsApp antes y después.
> 6. La llamada, pedida desde el CRM cuando Claude diga «llame ahora».
> 7. **(3D)** Justo después: Claude comprueba en la lista de llamadas de Twilio que la llamada salió **sin detección de contestador** (`answered_by` vacío) y lee la conversación de ElevenLabs: quién habló primero, turnos, transcripción, motivo de fin. Yo leo en la consola de Twilio Insights y los eventos de la llamada: quién colgó, silencio, eventos del Stream y errores.
> 8. Verificación de conexión, audio, que **Sofía habló primero**, conversación, duración, eventos, coste y registros.
> 9. Una petición de comprobación, que debe denegarse sin marcar (solo si no hay ningún freno echado).
> 10. Restaurar los controles temporales: salientes off, presupuesto y cupo a 0, expectativa «fase2» y reconocimiento final. Sé que el freno `cost_cap` del día volverá a echarse por diseño.
>
> **E22-8:** sigue la renovación hasta el 31-12-2026. Claude comprueba justo antes de llamar que solo lo usa el número; si aparece otro uso, no se llama.
>
> **(3D) Lectura del resultado:** si Sofía habla primero y la conversación es natural, la voz queda validada para el canario. Si el silencio se repite **sin** detección de contestador, la detección queda descartada como causa y se pasa al diagnóstico de la integración Twilio↔ElevenLabs (reimportar el número o abrir un caso con ElevenLabs), con autorización aparte.
>
> **No autorizo:** contactos adicionales, entrantes, campañas, subir cupos o presupuesto, modificar el agente o los planes, desplegar código, rotar claves ni alterar ULTRON General, WhatsApp, n8n o el motor comercial (salvo el reinicio ordenado de colas descrito).
>
> Firma: ____ · 04-12-2026»

**Notas para el lead:**

- Antes de B-2, repetir A-1, A-2, A-3, A-5, A-8 y A-9, y `sonda-voz-cuerpo.php` (Enmienda 23 servida).
- Antes de soltar el freno, comprobar con `sonda-voz-estado-1905.php` que solo queda `cost_cap:2026-12-03` y que no se ha abierto otro.
- En L-1/L-2, leer `answered_by` con `sonda-answered-by.php` (con la opción B debe venir vacío) y la conversación con `sonda-conversacion-el.php` (primer turno: el del agente).
- La vigilancia C-5 dura 60 min.
- El coste de Twilio de la llamada del 03-12 sigue sin tarifar (`carrier_cost_micros` nulo a las 19:01 UTC); lo recoge la conciliación y se anota en `ACTA_ACEPTACION_SOFIA_VOICE.md`.
