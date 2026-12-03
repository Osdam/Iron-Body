# AUT-VOZ-3D · borrador para firmar (próxima llamada canaria de Sofía)

Base: AUT-VOZ-3C (03-12), con las diferencias marcadas **(3D)**. Es el mismo procedimiento validado hoy: B-1…B-5, «llame ahora», L-1…L-5 y C-1…C-5, con la sonda de estabilidad de General y WhatsApp antes y después de cada reinicio de colas.

> «A3 · **AUT-VOZ-3D** · 04-12-2026. Autorizo **una** llamada saliente de prueba de ULTRON («Sofía») desde el CRM, tercer intento al canario. **(3D)** El del 03-12 se contestó, pero no hubo audio: la detección de contestador de Twilio dio `unknown`, Insights marcó silencio y el teléfono cortó con «Error en la llamada» a los 10 s. Condiciones:
> - **Origen:** el número empresarial …5483 (caller ID verificado, cuenta principal de Twilio, compartido con WhatsApp; importado en ElevenLabs solo para salientes y sin agente).
> - **Destino:** exclusivamente mi canario …6026 («Movil prueba 1»), activo y con consentimiento registrado. Sin contactos adicionales.
> - **Agente:** publicación 1, agente 6, huella `2474d9e8821e`, perfil «Sofia Medellin» rev. 3 aprobado por #38. Si cambia la publicación o la huella, no se llama. Acepto, como el 03-12, la actualización de los planes #2 y #4 del 01-12 (O-U7-1).
> - **(3D) Cómo contesto (opción A):** contesto y digo «¿Aló?» en el primer segundo; después escucho en silencio al menos 5 s. Si no oigo nada, no cuelgo: espero a que la llamada termine sola o hasta 30 s, y entonces cuelgo yo.
> - **Horario:** 04-12-2026, de 08:00 a 13:15 o de 15:35 a 18:20 (hora de Bogotá), fuera de las oleadas y en las ventanas del monitor.
> - **(3D) Frecuencia:** sé que es la segunda llamada al …6026 en 7 días. Si no sale bien, no habrá otra a este número antes del 10-12-2026.
> - **Una sola llamada:** si no contesto, está ocupado, responde el buzón o falla el proveedor, no se repite.
> - **Duración:** máximo 300 s, timbre máximo de 30 s, sin grabación y sin transferencias. Cupo 1 diario. Presupuesto máximo diario US$ 2,00; reserva de US$ 0,9605; Twilio ≈ US$ 0,12/min (hasta ~0,61) más ElevenLabs.
> - **Saldo de Twilio leído antes de llamar:** US$ ____.
>
> **Ejecución autorizada:**
> 1. **(3D)** Soltar desde #27, con nota, los DOS frenos de voz del 03-12. Su causa está entendida y documentada:
>    - #3 `guard_violation`: el aviso se cortó por la caída de la llamada; no fue una frase indebida.
>    - #4 `cost_cap:2026-12-03`: echado por diseño al apagar con la reserva comprometida.
> 2. `salientes on --cupo=1 --presupuesto=2.00`, solo para el canario.
> 3. La expectativa «llamadas» y el reconocimiento por un Super Admin.
> 4. Los reinicios ordenados de colas que piden esas órdenes, comprobando la estabilidad de ULTRON General y WhatsApp antes y después.
> 5. La llamada, pedida desde el CRM cuando Claude diga «llame ahora».
> 6. **(3D)** Justo después: Claude lee el resultado de la detección de contestador (`answered_by`) en la lista de llamadas de Twilio. Yo leo en la consola de Twilio Insights y los eventos de la llamada: quién colgó, silencio, eventos del Stream y errores.
> 7. Verificación de conexión, audio, conversación, duración, coste y registros.
> 8. Una petición de comprobación, que debe denegarse sin marcar (solo si no hay ningún freno echado).
> 9. Salientes off, presupuesto y cupo a 0, expectativa «fase2» y reconocimiento final. Sé que el freno `cost_cap` del día volverá a echarse por diseño.
>
> **E22-8:** sigue la renovación hasta el 31-12-2026. Claude comprueba justo antes de llamar que solo lo usa el número; si aparece otro uso, no se llama.
>
> **(3D) Opción B** (detección de contestador apagada solo para el canario): queda preparada en local y **NO se despliega con esta autorización**. Desplegarla antes de la llamada exigiría otra autorización (E.1 y la enmienda del contrato H8).
>
> **No autorizo:** contactos adicionales, entrantes, campañas, subir cupos o presupuesto, modificar el agente o los planes, desplegar código, rotar claves ni alterar ULTRON General, WhatsApp, n8n o el motor comercial (salvo el reinicio ordenado de colas descrito).
>
> Firma: ____ · 04-12-2026»

**Notas para el lead:**

- Antes de B-2, repetir A-1, A-2, A-3, A-5, A-8 y A-9.
- Antes de soltar los frenos, comprobar que no se ha abierto otro.
- En L-1/L-2, leer `answered_by` con `sonda-answered-by.php` y la conversación con `sonda-conversacion-el.php`.
- La vigilancia C-5 dura 60 min.
- Si el silencio se repite con `answered_by = human`, la AMD queda descartada y se pasa al diagnóstico de la integración Twilio↔ElevenLabs (reimportar el número o abrir un caso con ElevenLabs), con autorización aparte.
