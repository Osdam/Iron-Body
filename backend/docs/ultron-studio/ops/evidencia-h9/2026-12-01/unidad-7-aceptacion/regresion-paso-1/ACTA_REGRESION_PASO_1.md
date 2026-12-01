# Unidad 7 · regresión real del paso 1 en producción · conversación #991 · 01-12-2026 (30-11, noche en Bogotá)

Autor: lead. Producción en `fb7d5a8d` (paso 1 desplegado a las 02:32 UTC por E.1, sin desvíos). La conversación de prueba limpia #991 se creó a las 02:49 UTC con `canaria-limpia.sh`, con respaldo en `/root/respaldos/canaria-20261201-024925` y vuelta atrás `revertir 991 981`. Las evidencias de PT-17 están intactas: las huellas de los mensajes y de las acciones de #980 y #981 son iguales antes y después, y solo cambió el estado de #981, de abierta a cerrada. Lecturas en esta carpeta (`t1-*`, `t2-*`, `t3-*`), con los guiones de solo lectura del 29-11.

## Resultado: los tres turnos cumplen A1–A8; no hay regresiones de memoria, precios ni continuidad

| | Turno 1 | Turno 2 | Turno 3 |
|---|---|---|---|
| Entra | «Hola, buenas tardes» | «¿Qué planes tienen y cuánto cuesta la mensualidad?» | «¿Cuál es el horario de atención entre semana?» |
| Sale | «Buenas noches [nombre], bienvenido a Iron Body Neiva. Cuénteme, ¿en qué le podemos acompañar hoy?» | La lista: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP), y «¿Le gustaría que le ayude a conocer más detalles de algún plan en particular?» | «Le entiendo, quiere saber el horario de atención entre semana. El gimnasio está abierto de lunes a viernes de 5:00 a. m. a 10:00 p. m. ¿Le gustaría que le cuente cómo empezar su proceso con nosotros?» |
| A1 · aplicada, S3, huella | `applied`, `d11d7485`, paquete `863bc1f6` ofrecido = observado; n8n 1191405 | igual; n8n 1191406 | igual; n8n 1191407 |
| A2 · contadores mecánicos | los siete en 0 | los siete en 0 | los siete en 0 |
| A3 · longitud y trato | 98 de 200, de usted | 244 de 320 (tope del turno de planes), sin recorte, de usted | 199 de 200, de usted |
| A4 · planes del modelo | no aplica | cumple: origen `ultron` (`external_draft`), `plans_overview {valid: true, used: [3, 4, 8], shape: server}`; precios = catálogo | no aplica |
| A5 · borradores | 1, consistente, crítico al primer intento | igual | igual |
| A6 · tiempo e intentos | 15 s, 1 intento | 13 s, 1 intento | 11 s, 1 intento |
| A7 · respaldo | no hubo | no hubo | no hubo |
| A8 · propietario | 10/10 | 10/10 | 10/10 |

## Lo que el backend nuevo tenía que demostrar

- **Memoria:**
  - tras el turno 2, `prices_delivered` de los planes 3, 4 y 8 y `plans_discussed [3, 4, 8]`;
  - tras el turno 3, además el hecho del horario (`kb:schedule:20`), que coincide con el CRM: «Lunes a viernes de 5:00 a. m. a 10:00 p. m.».
- **Continuidad:**
  - tras la lista, `pending_reference = {type: list, plan_ids: [3, 4, 8]}`, y la oferta del agente queda sin plan (`plan_details`, `plan_id: null`);
  - tras el horario, la marca sigue igual y la nueva oferta tampoco tiene plan (`explain_how_to_start`, `plan_id: null`);
  - en ningún momento hay recomendación ni compromiso.
  - En PT-17, producción ataba la oferta del turno 2 al Valera y dejaba el Élite en foco tras el turno 3 (el defecto H-U7-4): ya no ocurre.
- **Salud:** 0 errores nuevos, 0 trabajos fallidos nuevos, colas vacías y 14 workers en los tres turnos. Los tres mensajes se entregaron y se leyeron.

La redacción no es idéntica a la de PT-17 («buenas noches», otra pregunta de cierre). El propietario la valoró como comercialmente correcta, que era el criterio acordado.
