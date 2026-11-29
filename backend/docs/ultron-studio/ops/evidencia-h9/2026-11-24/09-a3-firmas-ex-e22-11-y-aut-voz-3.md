# A3: las firmas de EX-E22-11 y AUT-VOZ-3 (24-11-2026)

Autor: lead.

## 1. Lo que firmó el propietario [P]

Mensaje del 24-11-2026 a las 17:00:22 UTC. Traía dos bloques; se reproducen sin cambios, salvo que del nombre de quien
firma solo se dejan las iniciales:

> Firma: J. A. C. P.
> Fecha: 24-11-2026
>
> He leído y acepto expresamente las condiciones establecidas en este documento, en calidad de responsable autorizado de
> la cuenta de Iron Body.

> Claude, confirmo que las tres condiciones humanas ya fueron cumplidas:
>
> - La persona de la cuenta 38 revisó los planes y están correctos.
> - Las cuentas 27 y 38 corresponden a personas diferentes.
> - Recepción está informada sobre la devolución de llamadas.
>
> Saldo disponible en Twilio: US$ [15,44].
>
> Adjunto en este mensaje EX-E22-11 y AUT-VOZ-3 completos, con mi firma y aceptación.
>
> Procede con las comprobaciones finales. No ejecutes llamadas automáticamente. Cuando todo esté correcto, indícame
> «llama ahora» para realizar personalmente la prueba desde el CRM.

**Lo que no llegó.** Los textos completos no venían en el mensaje, aunque dice «adjunto». En ninguno de los dos mensajes
de esa tarde llegó otra cosa que lo transcrito aquí.

**Cómo se interpreta.** El lead toma la firma como firma de **los dos textos que entregó el mismo 24-11, poco antes de
las 17:00 UTC**, y se lo dice por escrito al propietario: si no es así, que lo pare. Esos textos se reproducen en §2.
El mensaje los nombra a los dos de forma expresa, y son las únicas versiones fechadas el 24-11-2026 con esa ventana.

**El saldo.** US$ 15,44 coincide con la lectura de la madrugada. Hoy se enviaron 5 códigos de inicio de sesión, todos
antes de las 12:00 UTC [C], así que el saldo real puede ser unos céntimos menor. Sobra para una llamada de como mucho
0,61 US$.

## 2. Los textos firmados

### EX-E22-11

> «EX-E22-11 · 24-11-2026 · Excepción a la condición E22-11 de la Enmienda 22. Como responsable de la cuenta, declaro que
> la suspensión de la cuenta principal de Twilio del 06-11-2026 (de 15:35:44 a 15:40:49) se debió a falta de saldo y
> que la cuenta volvió a estar activa después de recargarla.
>
> No aporto el correo de Twilio de ese día, ni el registro del pago, ni una respuesta del soporte, que es lo que pide
> E22-11. Mi declaración no es una prueba documental.
>
> Cierro E22-11 por excepción, con esta declaración y con la evidencia técnica registrada:
> - el propio sistema de Twilio suspendió y reactivó la cuenta en 5 min 5 s, como documenta Twilio para un saldo agotado
>   y recargado;
> - ese día no falló ningún envío de código de inicio de sesión;
> - la cuenta no ha vuelto a suspenderse.
>
> Acepto el riesgo residual: si la causa no hubiera sido el saldo, la primera llamada podría provocar otra suspensión,
> que tumbaría también los SMS del inicio de sesión. Para limitarlo:
> - confirmo el saldo justo antes de llamar;
> - se hace una sola llamada corta a mi canario …6026;
> - después de colgar se vigilan el estado de la cuenta de Twilio y los envíos de códigos.
>
> Si la cuenta se suspende, se apagan las salientes y abro de inmediato un caso con el soporte de Twilio.
>
> Firma: ____ · Fecha: 24-11-2026»

### AUT-VOZ-3

> «A3 · AUT-VOZ-3 · 24-11-2026. Autorizo **una** llamada saliente de prueba de ULTRON («Sofía») desde el CRM, con estas
> condiciones:
> - **Origen:** el número empresarial …5483, que es el identificador de llamada verificado en la cuenta principal de
>   Twilio y el mismo que se ve en WhatsApp. Está importado en ElevenLabs como solo saliente y sin agente
>   (`phnum_7001m85v3p76erpb31haf8z2gd0w`, vigente hoy) con el Account SID y el Auth Token principal: riesgo aceptado en
>   A0, y de forma temporal hasta el 30-11-2026 en A1. La identidad compartida está admitida por el servidor. Twilio no
>   garantiza en Colombia que mi teléfono vea ese número.
> - **Destino:** mi teléfono registrado como canario de voz, el …6026, que registró la cuenta 27 y autorizó y activó la
>   38. Ningún otro número.
> - **Agente:** el publicado en canario («Iron Body · voz · publication · 2474d9e8821e»), compilado con la versión
>   «Prueba de aceptación 3 · profesional 200» y el perfil «Sofia Medellin» rev. 3, con el veredicto «aprobado» que dio
>   la cuenta 38 sobre la sesión d2294e47, con esa misma huella.
> - **Cuándo:** hoy, martes 24-11-2026, entre las 12:30 y las 18:30 (hora de Bogotá), fuera de la franja de 13:25 a
>   15:30. Es horario legal: de lunes a viernes de 07:00 a 19:00.
> - **Si no contesto** (no contesta, ocupado, buzón o fallo del proveedor), **hoy no se repite**: la frecuencia de la
>   Ley 2300 vale también para el canario. Otro intento necesitará otra autorización.
> - **Duración máxima:** 300 s, con corte automático. 30 s de timbre. Si contesta un buzón, cuelga. Sin grabación ni
>   audio guardado.
> - **Cupo:** 1 llamada al día. **Presupuesto del día:** US$ 2,00. **Reserva previa:** US$ 0,9605 a un móvil colombiano
>   (+573…) y US$ 1,1220 en cualquier otro caso. **Coste real esperado:** unos US$ 0,12 por minuto, como mucho unos 0,61,
>   del mismo saldo que los SMS del inicio de sesión.
> - **Resultado esperado:** suena mi teléfono; Sofía da el aviso de IA y el saludo; conversamos y cuelga. En el CRM queda
>   «completada», con su post-llamada sin violaciones, su coste y sin freno.
> - **Cómo se corta:** cuelgo yo; o «Colgar» en el CRM; o `sudo -u www-data php artisan voice:hangup --all --confirm`;
>   y después `salientes off`.
>
> **Autorizo también:**
> - después de colgar, una segunda petición de comprobación al mismo canario, que el cupo y la frecuencia tienen que
>   denegar sin marcar;
> - al terminar, `bash /root/h8-voice-scope.sh salientes off` y devolver la expectativa del monitor del H7 a «fase2», en
>   la misma ventana del monitor, con un nuevo reconocimiento de la configuración de la voz por una cuenta Super Admin.
>
> **Dejo constancia de que:**
> - E22-11 se cierra por la excepción EX-E22-11, que firmo junto con esta autorización;
> - acepto el FALLO del smoke 4a («el número no es de WhatsApp») como explicado por la Enmienda 20: la identidad
>   compartida está declarada y admitida por el servidor;
> - publicó la cuenta 27, que no cambió nombres ni beneficios del catálogo pero reactivó «Evolution» el 16-10, antes de
>   PT-14, y acepto esa excepción a la regla «ni puesto a la venta»;
> - la persona de la cuenta 38 leyó lo que Sofía dirá de los planes, y las cuentas 27 y 38 las usan dos personas
>   distintas;
> - recepción sabe que una devolución de la llamada suena en la línea del gimnasio;
> - justo antes de llamar se comprueban otra vez el uso del secreto de Twilio en ElevenLabs, el número verificado, el
>   horario y el saldo, y ante cualquier anomalía no se llama.
>
> Firma: ____ · Fecha: 24-11-2026»

## 3. Consecuencias

- **E22-11:** CERRADA por la excepción EX-E22-11, firmada el 24-11-2026, sin prueba documental de Twilio (Enmienda 22,
  «Añadido (4)»).
- **A3:** autorizada para hoy, de 12:30 a 13:25 y de 15:30 a 18:30, hora de Bogotá. El lead **no llama**: comprueba
  justo antes y le dice al propietario «llama ahora», y el propietario la pide en persona desde el CRM.
