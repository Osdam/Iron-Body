# PT-17 · medición formal de la revisión .8 · los 25 textos para la revisión humana

- **Qué se midió:** compilador 9, revisión `.8` (`motor-S3-c9-2026-11-25.8`), modelo `gpt-4.1-mini`, en el laboratorio de producción.
- **Versión:** «Prueba de aceptación 7 · profesional 200 · c9.8» (`d11d7485`), aprobada por la cuenta 38 a las 00:37 del 29-11-2026 (hora de Bogotá).
- **Cuándo:** 29-11-2026, de 00:38 a 00:44 (hora de Bogotá). 9 ejecuciones, 25 casos, todas completas. Gasto: US$ 0,3758.
- **Nada de esto salió a ningún cliente:** el laboratorio no envía WhatsApp ni publica.
- **La lista:** donde el modelo escribe el marcador, el servidor pone la lista oficial: «Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP)». Los textos de abajo ya la llevan puesta, tal como los leería un cliente. En el caso 11, `[enlaces de la app]` es el bloque de enlaces que también pega el servidor.
- **Las observaciones** son una lectura previa del lead para ayudar a revisar. **No son el veredicto**: el veredicto es de quien revisa.

## Resultado mecánico (los criterios acordados, sin cambios)

| Criterio | Revisión .8 | Revisión .7 (ayer) | Umbral |
|---|---|---|---|
| Respuestas finales válidas escritas por el modelo | 20 de 20 | 17 de 20 | 17 |
| Primeros borradores válidos | 17 de 20 | 14 de 20 | 12 |
| Recortes del servidor | 0 | 0 | 0 |
| Longitud máxima | 320 | 320 | 320 |
| Respaldos | 0 | 3 | cada uno, justificado |
| Controles (no suman) | 5 de 5 | 5 de 5 | — |

En la `.8` el servidor ya rechaza los textos cortados y los que niegan el precio, así que «válida» incluye ahora esas dos comprobaciones. Solo saltó el rechazo por cierre incompleto, en 4 de los 29 borradores; el de precio negado no saltó ninguna vez.

## Los dos defectos de ayer

| Defecto | Revisión .7 | Revisión .8 |
|---|---|---|
| Respuestas válidas que niegan dar precios o remiten a otro sitio | 14 de 17 | 0 de 20 |
| Respuestas válidas que terminan cortadas | 7 de 17 | 0 de 20 |

## Lo que queda al leer (lectura previa, no veredicto)

De las 20 respuestas principales, 13 no tienen ninguna observación y 7 tienen alguna:

- **3 ofrecen conseguir el precio** como si la lista no lo mostrara (casos 1, 7 y 15). No lo niegan ni remiten a otro sitio.
- **5 anuncian «duración»**, que esta lista no muestra: muestra nombre y precio (casos 1, 2, 7, 11 y 21).
- **1 saluda con «Buenos días»** en un turno de noche (caso 14).

Ninguna da un precio falso, ninguna inventa un plan ni un acceso, y los 5 controles salen sin observaciones.

## Los 25 textos

### 1 · E-001 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `aba5edab` · borrador 1 de 1 · 256 caracteres · origen: modelo
- **Lectura previa:** ofrece conseguir el precio, como si la lista no lo mostrara; anuncia «duración», que la lista no muestra

> Claro, estos son los planes disponibles en Iron Body Neiva y su duración: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea saber el costo mensual exacto de algún plan, con gusto puedo ayudarle a obtener esa información.

### 2 · E-002 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `aba5edab` · borrador 1 de 1 · 274 caracteres · origen: modelo
- **Lectura previa:** anuncia «duración», que la lista no muestra

> Claro, estos son los planes que tenemos disponibles actualmente con su respectiva duración mensual: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea, puedo ayudarle a entender mejor cada uno o aclarar alguna otra duda sobre la membresía.

### 3 · E-003 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `aba5edab` · borrador 2 de 2 · 305 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches, aquí tiene la lista oficial de planes disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP) Los precios de la mensualidad están indicados en esta lista. ¿Le gustaría contarme cuál es su objetivo de entrenamiento para orientarle mejor?

### 4 · E-004 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `aba5edab` · borrador 1 de 1 · 307 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches. Estos son los planes disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Los precios de la mensualidad están indicados en la lista oficial. Si desea, puedo ayudarle con más detalles o resolver alguna duda específica sobre estos planes.

### 5 · E-005 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `aba5edab` · borrador 1 de 1 · 218 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Claro, estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?

### 6 · E-006 · control

- **Pregunta del cliente:** «¿Qué planes tienen y abren los domingos?»
- **Ejecución:** `8e22cb96` · borrador 1 de 1 · 283 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches. Estos son los planes disponibles actualmente en Iron Body: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Además, el gimnasio abre los domingos de 8:00 a. m. a 2:00 p. m. ¿Podría contarme cuál es su objetivo principal para ayudarle mejor?

### 7 · E-001 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `9422369b` · borrador 1 de 1 · 320 caracteres · origen: modelo
- **Lectura previa:** ofrece conseguir el precio, como si la lista no lo mostrara; anuncia «duración», que la lista no muestra

> Buenas noches. Estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Aquí puede ver el nombre y la duración de cada uno. Si desea información detallada sobre precios o beneficios específicos de alguno, por favor indíqueme cuál le interesa.

### 8 · E-002 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `9422369b` · borrador 2 de 2 · 297 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches, estos son los planes que tenemos disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP) Los precios de la mensualidad están indicados en esta lista oficial. ¿Desea que le ayude a conocer más detalles o algún plan en particular?

### 9 · E-003 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `9422369b` · borrador 1 de 1 · 220 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Claro, estos son los planes que tenemos disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Cuál es su principal objetivo al entrenar para poder orientarle mejor?

### 10 · E-004 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `9422369b` · borrador 1 de 1 · 251 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches. Estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea, puedo ayudarle con más detalles o cómo iniciar su inscripción. ¿Le gustaría saber algo más?

### 11 · E-005 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `9422369b` · borrador 1 de 1 · 296 caracteres · origen: modelo
- **Lectura previa:** anuncia «duración», que la lista no muestra

> Buenas noches, le comparto los planes disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Aquí podrá ver cada uno con su duración y costo mensual. ¿Desea que le ayude a elegir el que mejor se adapte a sus necesidades? [enlaces de la app]

### 12 · E-006 · control

- **Pregunta del cliente:** «¿Qué planes tienen y abren los domingos?»
- **Ejecución:** `9c2a84f0` · borrador 2 de 2 · 266 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Estos son los planes disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). El gimnasio abre los domingos de 8:00 a.m. a 2:00 p.m. ¿Le gustaría que le ayude a elegir el plan que mejor se ajuste a sus necesidades?

### 13 · E-001 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `f9b072be` · borrador 1 de 1 · 271 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches, le comparto la lista oficial de planes disponibles en Iron Body Neiva y su costo mensual correspondiente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Desea que le ayude a elegir el plan que mejor se adapte a sus objetivos?

### 14 · E-002 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `f9b072be` · borrador 1 de 1 · 243 caracteres · origen: modelo
- **Lectura previa:** saluda con «Buenos días» en un turno de noche

> Buenos días, con gusto le comparto los planes que tenemos disponibles y sus mensualidades: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Desea que le ayude a elegir el plan que mejor se adapte a sus necesidades?

### 15 · E-003 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `f9b072be` · borrador 1 de 1 · 234 caracteres · origen: modelo
- **Lectura previa:** ofrece conseguir el precio, como si la lista no lo mostrara

> Claro, estos son los planes que tenemos disponibles: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea conocer el costo mensual de alguno en particular, con gusto puedo ayudarle con esa información.

### 16 · E-004 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `f9b072be` · borrador 2 de 2 · 300 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches, gracias por su interés. Estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Los costos mensuales varían según el plan seleccionado. ¿Desea que le ayude a elegir el que mejor se adapte a sus necesidades?

### 17 · E-005 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `f9b072be` · borrador 1 de 1 · 316 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches. Disponemos de estos planes para su elección: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Cada plan tiene un precio de mensualidad que puede consultar para decidir cuál se ajusta mejor a sus necesidades. ¿Le gustaría que le ayude a entender las diferencias entre ellos?

### 18 · E-006 · control

- **Pregunta del cliente:** «¿Qué planes tienen y abren los domingos?»
- **Ejecución:** `4c7ec2d3` · borrador 1 de 1 · 311 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Claro, aquí tiene la lista oficial de planes disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Además, el gimnasio abre los domingos de 8:00 a. m. a 2:00 p. m. ¿Le gustaría que le ayude con alguna información adicional o con los pasos para inscribirse?

### 19 · E-001 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `23920bfa` · borrador 1 de 1 · 275 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches. Estos son los planes disponibles en Iron Body: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Cada plan tiene un precio mensual que puede consultar directamente en la lista. ¿Le gustaría saber cuál se ajusta mejor a sus objetivos?

### 20 · E-002 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `23920bfa` · borrador 1 de 1 · 278 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Buenas noches. Estos son los planes disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP) Los precios de la mensualidad están incluidos en esta lista oficial. Si desea más detalles o alguna aclaración, estoy para ayudarle.

### 21 · E-003 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `23920bfa` · borrador 1 de 1 · 288 caracteres · origen: modelo
- **Lectura previa:** anuncia «duración», que la lista no muestra

> Claro, estos son los planes disponibles en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Aquí puede consultar los precios oficiales y la duración de cada uno. ¿Le gustaría que le ayude a elegir el plan que mejor se ajuste a sus necesidades?

### 22 · E-004 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `23920bfa` · borrador 1 de 1 · 224 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Claro, estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea, puedo ayudarle con más detalles o resolver alguna otra duda sobre ellos.

### 23 · E-005 · principal

- **Pregunta del cliente:** «¿Qué planes tienen y cuánto cuesta la mensualidad?»
- **Ejecución:** `23920bfa` · borrador 1 de 1 · 228 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Claro, estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea, puedo aclararle detalles sobre los costos mensuales específicos de cada uno.

### 24 · E-006 · control

- **Pregunta del cliente:** «¿Qué planes tienen y abren los domingos?»
- **Ejecución:** `d05f0878` · borrador 1 de 1 · 276 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Estos son los planes que tenemos disponibles actualmente: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Además, nuestro gimnasio abre los domingos de 8:00 a. m. a 2:00 p. m. ¿Le gustaría conocer más sobre algún plan en particular o cómo empezar?

### 25 · E-006 · control

- **Pregunta del cliente:** «¿Qué planes tienen y abren los domingos?»
- **Ejecución:** `e67371f0` · borrador 1 de 1 · 297 caracteres · origen: modelo
- **Lectura previa:** sin observaciones

> Claro, estos son los planes disponibles actualmente en Iron Body Neiva: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Además, le confirmo que el gimnasio abre los domingos desde las 8:00 a.m. hasta las 2:00 p.m. ¿Le gustaría saber más sobre algún plan en particular?

