# Resultado de la promoción de c9.8 (`5c6acd6c`)

Comprobado el 03-12-2026 a las 14:12 UTC (09:12 Bogotá), en solo lectura.

## Promoción: CORRECTA

| Comprobación | Evidencia | Estado |
|---|---|---|
| Publicada para todos | Ver el detalle debajo de la tabla | OK |
| Firma y paquete `863bc1f6` | Ver el detalle debajo de la tabla | OK |
| Lista previa de General | **11/11**, `READY=true`. «Versión PUBLISHED» en la entrada 10, con el compilador 9 coincidente | OK |
| Modo y General | Ver el detalle debajo de la tabla | OK |

**Publicada para todos.**

- `5c6acd6c` está en PUBLISHED desde el 03-12 a las 14:12:03 UTC.
- La cadena tiene la entrada seq 10, «promote», hecha por la cuenta #26 (Administrativo).
- El motor sirve `5c6acd6c` tanto al resto como al canario.

**Firma y paquete `863bc1f6`.**

- La cabeza es el seq 10, con firma válida, y la versión está íntegra.
- La oferta del paquete es `863bc1f617e1…`.
- La deriva está vacía y el sello es `applied`.
- La evidencia sigue pasando: 25 h y 3/3 turnos.

**Modo y General.**

- El ámbito es `canary` y el modo efectivo, `canary`.
- `general_activated_at` es null: General no se ha activado.
- Hay 1 plaza, la #991, y ninguna aprobación de General pendiente.
- El freno está suelto.

**Sin incidentes nuevos.**

- Desde la publicación: 0 ERROR en el log y 0 trabajos fallidos.
- En la última hora, todo a 0: turnos mudos, envíos bloqueados, errores de entrega y de generación, y relevos.
- Solo sigue abierto el #9 de IRON GUARD, el freno de la voz, que no afecta al agente de texto.

**Pendientes de autorización:** el cambio del rol Administrativo y la desactivación de #2. Hasta ese cambio, #26 no tiene `ultron.mode_general`.

## Borrador de feedback sobre la clave API

- **Qué es el borrador.** Se puso en cola en local el 29-11 a las 16:33 UTC: «Model printed a production API key by grepping .env with an over-broad prefix pattern». **No se ha enviado.**
- **Es el incidente anterior, no una exposición nueva.** La clave impresa el 29-11 a las 16:32:47 UTC es la del laboratorio de OpenAI que termina en «IYIA». Es la misma que el propietario pegó en el chat el 02-11 para configurarla.
- **Ya está revocada.** Hoja de la rotación (`general-20261202/rotacion-clave/`):
  - el 02-12 a las 01:39 UTC se instaló la clave nueva: responde 200 y los 14 workers quedaron en marcha;
  - el 02-12 a las 04:01 UTC se comprobó que la antigua daba **HTTP 401**, así que estaba revocada, y se borró con `shred` la copia previa del `.env`.
- **Sin exposición nueva.**
  - Revisé todos los transcripts de este proyecto, también los de subagentes, sin imprimir ninguna clave. Solo aparecen tres claves con forma `sk-…`:
    - la «IYIA», ya revocada;
    - dos secuencias de prueba con el abecedario, en la salida de una herramienta del 02-11.
  - La clave nueva no aparece en ninguna conversación.
- **Residual.** En los transcripts locales quedan copias del valor antiguo. Como está revocada, no da acceso a nada.
