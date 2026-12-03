# Sofía Voice · primera llamada real al canario (AUT-VOZ-3C) · preparación

03-12-2026. Se sigue el protocolo vigente `entrega-20261129/voz/PROTOCOLO_AUT-VOZ-3B.md` (B y C), actualizado con las comprobaciones de hoy. **Nada de esto ha tocado producción:** solo lectura.

## 1. Comprobaciones previas de hoy (15:56–15:58 UTC, solo lectura)

Salidas: `A1-A6-previas.txt`, `A7-sonda-voz-previa.txt`, `A7b-sonda-voz-0212-repetida.txt` y `A7c-canario-voz.txt`.

| # | Qué | Resultado | |
|---|---|---|---|
| A-1 | Día y hora | Jueves 03-12, 10:56 Bogotá: horario legal (L–V 07:00–19:00), no es festivo | OK |
| A-2 | Estado de la voz | Ver el detalle debajo de la tabla | OK (bloqueos esperados) |
| A-3 | Doctor de telefonía | Ver el detalle debajo de la tabla | OK |
| A-4 | Twilio (solo GET) | **APTA · cuenta principal**. Caller ID …5483 verificado. La key no lee mensajes (401). 0 llamadas en 7 días y 0 ajenas. La cuenta es la del OTP: el saldo es el mismo que el de los SMS de inicio de sesión. El token de firma está vacío (el aviso de gasto falla cerrado). | OK |
| A-5 | Conciliación en seco | `unknown 0`, `wouldOpenBrake false`, deriva `canary ok`, `costCap false` | OK |
| A-6 | Monitor del H7 | Encendido. Expectativa «fase2» confirmada. | OK |
| A-7 | Publicación, perfil y canario | Ver el detalle debajo de la tabla | OK |
| A-7 | Llamadas | 1 en toda la historia (24-11, `hung_up`). **0 en 7 días** al …6026: hoy cabe 1 (frecuencia 1/día y 2 en 7 días). 0 vivas. Cola `voice` vacía. Hoy comprometido 0. | OK |
| A-7 | Incidentes de voz | #9 `voice_brake` (alto, abierto). #6 y #7 `voice_webhook_unhealthy` (medios, abiertos desde el 18-11). La puerta no mira incidentes. | Se documenta |
| **A-9** | **Planes desde el veredicto (24-11 16:12:52)** | **Cambiaron 2: el #2 y el #4, el 01-12 a las 23:36 UTC**: la corrección de beneficios O-U7-1, aceptada ese día | **DECISIÓN (P-5)** |
| A-8 | Uso del secreto de Twilio en ElevenLabs (E22-8) | No ejecutado. Es un GET a ElevenLabs; se hace justo antes de llamar | Pendiente (B-5) |

**Detalle de A-2.**

- Constante de llamadas **abierta**; código desplegado `22f655d`.
- **Salientes no.** Cupo/día 0. Presupuesto/día 0 US$. Twilio Voice no. Entrantes no.
- **Contactos de voz apagados:** no se puede dar de alta ningún contacto.
- Identidad compartida ADMITIDA.
- Workers 14/0; `ironbody-voice` RUNNING.
- **Freno echado.**

**Detalle de A-3.**

- `callsEnabledInCode=true`.
- Proveedor `valid`: verificado el 30-11, caduca el 30-12.
- Número `verified`: observado a las 15:00 (< 2 h).
- `sharedWithMessaging` admitida.
- Webhook `ok` a las 15:05; secretos de herramientas e iniciación encontrados.
- Publicación `canary ok` seq 1.
- `brakeOpen=true`.
- Límites: 300 s por llamada y 1 concurrente.
- Horario `legal_only`.
- Transferencias: 0.

**Detalle de A-7 (publicación, perfil y canario).**

- **Publicación:** 1, seq 1, canario. Agente 6, huella **`2474d9e8821e…`**.
- **Perfil:** **«Sofia Medellin» rev. 3** aprobado. 300 s, sin grabar llamadas ni voz, 0 transferencias, retención 30 días.
- **Canario:** **un solo canario vivo: el …6026** («Movil prueba 1»), `active`, **consentimiento atestiguado**. Lo registró #27; lo autorizó y activó #38 (QA ULTRON - Revisor) el 24-11.

## 2. Presupuesto exacto

| Concepto | Cifra |
|---|---|
| Tope del día en la puerta (no se puede superar) | **US$ 2,00** |
| Cupo | **1 llamada** al día, solo el …6026 |
| Reserva de la llamada (peor caso de 300 s a un móvil colombiano) | **US$ 0,9605**, que es la que reservó la puerta el 24-11 |
| Coste real esperado en Twilio | ≈ US$ 0,12 por minuto: **≤ US$ 0,61** en 5 min, ≈ 0,25–0,40 en 2–3 min. Sale del saldo de los SMS de inicio de sesión. |
| ElevenLabs | Minutos del agente con cargo al plan de ElevenLabs. Referencia: una sesión de laboratorio costó US$ 0,22 el 24-11 |
| Duración | **Máx. 300 s** con corte automático; 30 s de timbre; buzón → cuelga; sin grabación |

## 3. Aprobaciones obligatorias antes de tocar producción

1. **Firma de AUT-VOZ-3C**, pegando el texto completo (apartado 5).
2. **Decisión P-5:** aceptar por escrito el cambio de los planes #2 y #4 (O-U7-1), o repetir el paso 11. Repetirlo supone una sesión de laboratorio nueva, el veredicto de #38 y una publicación nueva de la voz.
3. **E22-8:** renovar con fecha la aceptación temporal del Auth Token principal de Twilio en ElevenLabs, que caducó el 30-11, o resolverlo con otra autorización.
4. **Condiciones humanas:**
   - filtro de llamadas no deseadas del iPhone desactivado, sin «No molestar» ni modo de concentración;
   - recepción avisada;
   - saldo de Twilio leído en la consola (se recomienda ≥ US$ 10).
5. **Impacto aceptado en General y WhatsApp.**
   - Cada mando hace `config:cache` + `queue:restart`. Son 4: salientes on, expectativa llamadas, salientes off y expectativa fase2.
   - Reinicia de forma ordenada los 14 workers, también el carril de ULTRON y los de WhatsApp, **sin cambiar su configuración**.
   - Va fuera de las oleadas (18:25–20:30 UTC) y con 0 trabajos en cola.

Después, en la ejecución:

- **B-1, soltar el freno #9** (persona con `ultron.voice_publish`, usted con #27): ULTRON STUDIO → Voz → Estado → el freno → «Soltar», con una nota sin datos personales.
- **B-4 y C-3, reconocer la configuración de la voz dos veces** (Super Admin, #27): CRM → Studio → Integraciones → Voz → reconocer.

## 4. Secuencia (en ventanas del monitor :01–:25 o :31–:55)

Franjas de hoy (UTC): hasta las **18:20** y de **20:35 a 23:25**, todo antes de las 19:00 de Bogotá.

| Paso | Quién | Qué |
|---|---|---|
| B-5 + A-8 | Lead | Repetir A-1, A-2, A-3 y A-5; GET del uso del secreto (E22-8) |
| B-1 | Propietario | Soltar el freno #9 |
| B-2, B-3 | Lead | `salientes on --cupo=1 --presupuesto=2.00` y `expectativa llamadas` |
| B-4 | Propietario (SA) | Reconocer la configuración |
| — | Lead | «**Llame ahora**» |
| Llamada | Propietario | ULTRON STUDIO → Voz → Llamadas → «Pedir una llamada» → …6026. Conversar 2–3 min: planes y beneficios, y horario |
| L-1 a L-5 | Lead | Fila y eventos, post-llamada, conciliación (ve la llamada; `known ≥ 1`), coste, freno |
| L-3 | Propietario | Segunda petición: tiene que denegarse sin marcar |
| C-1, C-2 | Lead | `salientes off` y `expectativa fase2` |
| C-3 | Propietario (SA) | Reconocer la configuración |
| C-4, C-5 | Lead | Comprobaciones finales y 60 min de vigilancia de Twilio y del OTP |

**Estado seguro final (el del 24-11):**

- salientes apagadas; cupo 0; presupuesto 0; Twilio Voice apagado; expectativa «fase2»;
- la conciliación **vuelve a echar `cost_cap`** de hoy, con su incidente, por diseño (D-8 a);
- General, WhatsApp, n8n y el motor comercial, sin cambios de configuración.

## 5. Texto de AUT-VOZ-3C (para firmar)

Ver la respuesta del lead del 03-12. Este fichero lo recoge cuando se firme.
