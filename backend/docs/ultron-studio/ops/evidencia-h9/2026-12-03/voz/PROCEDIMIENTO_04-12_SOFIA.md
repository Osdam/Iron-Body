# Sofía Voice · procedimiento de la prueba telefónica final (04-12-2026)

Es la misma secuencia validada el 03-12 con AUT-VOZ-3C (`PLAN_AUT-VOZ-3C.md` §4), con los cambios de AUT-VOZ-3D (`AUT-VOZ-3D.md`, el texto que se firma).

**Estado del que se parte (03-12, 21:10 UTC):**
- **Opción B (Enmienda 23 del H8):** desplegada y verificada sin llamar. El canario va sin detección de contestador.
- **Voz parada:** salientes apagadas, cupo 0, freno `cost_cap:2026-12-03` echado (incidente #9).
- **General:** activo desde las 20:40:04 UTC.

## 1. Antes de empezar (usted)

1. **Firme AUT-VOZ-3D** pegando el texto completo del recuadro de `AUT-VOZ-3D.md`, con el saldo de Twilio leído en la consola.
2. **Prepare el iPhone:** llamadas de números desconocidos permitidas, sin «No molestar» ni modos de concentración. Avise a recepción.
3. **Elija la hora:** de 08:00 a 13:15 o de 15:35 a 18:20 de Bogotá. Cada orden que cambia la voz va en una ventana del monitor (:01–:25 o :31–:55).

## 2. Secuencia

| Paso | Quién | Qué |
|---|---|---|
| P-1 | Lead (solo lectura) | Repetir A-1, A-2, A-3, A-5, A-8 y A-9. `sonda-voz-cuerpo.php`: «ENMIENDA 23 SERVIDA». `sonda-voz-estado-1905.php`: solo queda echado `cost_cap:2026-12-03`. Estabilidad del General y de WhatsApp (`oc-cierre-20261203/sonda-supervision-reanudacion.php`) |
| P-2 | Lead | E22-8: comprobar, justo antes, que el secreto de Twilio en ElevenLabs solo lo usa el número. Si hay otro uso, no se llama |
| B-1 | **Usted (#27)** | ULTRON Studio → Voz → Estado → el freno `cost_cap` del 03-12 → «Soltar», con nota. Si aparece cualquier otro freno, no se suelta y no se llama |
| B-2, B-3 | Lead | `salientes on --cupo=1 --presupuesto=2.00` y `expectativa llamadas`, con la estabilidad del General y de WhatsApp antes y después del reinicio de colas |
| B-4 | **Usted (Super Admin)** | CRM → Studio → Integraciones → Voz → reconocer la configuración |
| — | Lead | «**Llame ahora**» |
| Llamada | **Usted** | Pedirla desde el CRM al canario …6026. Contestar con normalidad y **no decir nada**: Sofía debe hablar primero (aviso de IA y saludo). Si en 5 s no oye nada, diga «¿Aló?» una vez y espere hasta 30 s más. Si Sofía habla, converse 1–3 min (planes, cómo empezar) y despídase |
| L-1 a L-5 | Lead | Fila y eventos, post-llamada, conciliación (`known ≥ 1`), coste y frenos. **`answered_by` vacío en Twilio** (llamada sin detección) y la conversación de ElevenLabs (primer turno del agente, transcripción, motivo de fin) |
| L-3 | **Usted** | Segunda petición desde el CRM: debe denegarse sin marcar |
| C-1, C-2 | Lead | `salientes off` (cupo y presupuesto a 0) y `expectativa fase2` |
| C-3 | **Usted (Super Admin)** | Reconocer la configuración |
| C-4, C-5 | Lead | Comprobaciones finales y 60 min de vigilancia: Twilio, códigos de inicio de sesión, General y WhatsApp |

## 3. Cómo se lee el resultado

| Resultado | Lectura |
|---|---|
| **Sofía habla primero y la conversación es natural** | Voz validada para el canario. Se completa `ACTA_ACEPTACION_SOFIA_VOICE.md` con audio, eventos, duración y coste |
| Silencio otra vez, con `answered_by` vacío | La detección de contestador queda descartada como causa. Siguiente diagnóstico, con autorización aparte: la integración entre Twilio y ElevenLabs (reimportar el número o abrir un caso con ElevenLabs) |
| Falla el proveedor, no contesta o responde el buzón | No se repite (una sola llamada; frecuencia 2 en 7 días). Siguiente intento, no antes del 10-12 |

**No se hace mañana:** contactos adicionales, entrantes, campañas, subir cupos o presupuesto, cambiar el agente o los planes, desplegar código ni tocar ULTRON General, WhatsApp, n8n o el motor comercial (salvo el reinicio ordenado de colas).
