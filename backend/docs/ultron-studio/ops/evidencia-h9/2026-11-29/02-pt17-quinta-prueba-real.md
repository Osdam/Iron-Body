# PT-17 · quinta prueba real por WhatsApp: superada en la repetición, tras dos correcciones (29-11-2026, Bogotá)

Autor: lead. Registra lo hecho el 29-11-2026 de las 11:40 a las 18:10 (hora de Bogotá; UTC = Bogotá + 5 h), con las autorizaciones del propietario de esa conversación. Los datos están en [`pt17-quinta-prueba-real/`](pt17-quinta-prueba-real/).

## Resultado

**La quinta prueba real queda SUPERADA y PT-17, ACEPTADO.** Los tres mensajes reales, enviados por el propietario desde su WhatsApp a una conversación canaria en blanco (#981) con la versión `d11d7485` («Prueba de aceptación 7 · profesional 200 · c9.8») publicada en canario, cumplen los criterios A1 a A8.

Quién dice qué:

- **A1 a A7 los midió el lead** en producción, en solo lectura, turno a turno y antes de pedir el mensaje siguiente.
- **A8 es del propietario**, que valoró cada respuesta al recibirla: «satisfactoria» en los tres turnos.
- **El cierre lo ordenó el propietario, condicionado a esa comprobación** (literal, tras el tercer turno): «Si todo está correcto, procede al cierre formal de la quinta prueba real de PT-17, registra las evidencias y actualiza el avance. Necesito una confirmación explícita: PT-17 ACEPTADO o NO ACEPTADO, con los motivos y pendientes reales. No abras nuevas pruebas si todos los criterios ya están cumplidos.» La confirmación «ACEPTADO» de esta acta es la respuesta del lead a esa orden.
- **El veredicto final es del propietario** (literal, a las 23:10 UTC, al autorizar que esta documentación se registre en el repositorio): «PT-17 queda ACEPTADO y CERRADO.» En el mismo mensaje pidió: «Conserva las observaciones y los incidentes registrados, sin ocultar los fallos anteriores.»

Lo que este resultado lleva dentro, y no se omite:

- **No salió a la primera.** El primer mensaje del día (el «Hola» en Legacy) quedó sin respuesta y, ya con la versión publicada, el turno de planes de la primera tanda salió con el texto de respaldo del servidor. Las dos causas se demostraron y se corrigieron el mismo día, con autorización expresa del propietario cada una; la prueba se repitió entera.
- **Una excepción al criterio A3, decidida por el propietario:** el turno de planes midió 222 caracteres. Vale el tope de 320 del turno de planes aceptado en PT-17, no los 200 del texto original de A3 (literal más abajo). Ninguna otra regla cambia.
- **Se perdió evidencia en n8n:** su retención (conserva las últimas 10 000 ejecuciones) eliminó las seis ejecuciones con error de la mañana y las nueve del ensayo. Queda lo que se había leído de ellas.
- **Lo que se mueve en el avance:** solo el bloque D del apartado 4 (de 9 a 12). Global 74,5 % · Apartado 4: 90,0 % (`avance.py`).

## Los tres turnos que cuentan (conversación #981, repetición)

| | Turno 1 | Turno 2 | Turno 3 |
|---|---|---|---|
| Entrante (UTC) | «Hola, buenas tardes» · 22:47:07 | «¿Qué planes tienen y cuánto cuesta la mensualidad?» · 22:48:50 | «¿Cuál es el horario de atención entre semana?» · 22:53:13 |
| Respuesta | «Buenas tardes [nombre], bienvenido a Iron Body Neiva, que gusto atenderle. Cuénteme, ¿en qué le podemos ayudar hoy?» | «Claro, estos son los planes que ofrecemos actualmente y su duración: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?» | «Le informo que el horario de atención entre semana es de lunes a viernes de 5:00 a. m. a 10:00 p. m. ¿Le cuento más sobre cómo empezar en Iron Body?» |
| Mensajes · acción | 9278 → 9279 · 9073 | 9280 → 9281 · 9075 | 9282 → 9283 · 9077 |
| Ejecución de n8n | `1178862`, 24 nodos, correcta | `1178863`, 24 nodos, correcta | `1178864`, 24 nodos, correcta |
| A1 · aplicada, S3, huella | `applied`, `flowRev S3`, `863bc1f6…9505` ofrecida = observada | igual | igual |
| A2 · contadores mecánicos | los siete en 0 | los siete en 0 | los siete en 0 |
| A3 · longitud y trato | 116 de 200, de usted | 222: tope del turno de planes 320 (`list_cap`), sin recorte, de usted. **Excepción decidida por el propietario** | 148 de 200, de usted |
| A4 · planes del modelo | no aplica | **cumple:** origen `ultron` (`external_draft`), `plans_overview {valid: true, used: [3, 4, 8], shape: server}`; en la memoria, `prices_delivered` de los planes 3, 4 y 8 y `plans_discussed [3, 4, 8]`; nombres y precios iguales a los del CRM | no aplica |
| A5 · borradores | 1, `consistent`, `critic.attempt 1` | 1, `consistent`, `critic.attempt 1` | 1, `consistent`, `critic.attempt 1` |
| A6 · tiempo e intentos | 12 s, 1 intento | 10 s, 1 intento | 11 s, 1 intento |
| A7 · respaldo | no hubo | no hubo | no hubo |
| A8 · propietario | «satisfactoria» | «satisfactoria» | «satisfactoria» |

«[nombre]» sustituye al nombre de pila del contacto canario: el texto real lo llevaba, y los 116 caracteres se midieron con él.

Comprobaciones añadidas: el horario del turno 3 es el del elemento 20 de la base de conocimiento del CRM («Lunes a viernes de 5:00 a. m. a 10:00 p. m.»; hecho entregado `kb:schedule:20`). En los tres turnos: una comprobación del servidor sin reescritura, revisor `pass`, commit 200 `sent`, modelo `gpt-4.1-mini-2025-04-14`. Desde la conversación limpia hasta el final: 3 eventos hacia ULTRON, los tres de la #981; 0 salientes de ULTRON a otras conversaciones; 0 errores; vigía limpio; freno suelto.

**Decisión del propietario sobre A3 (literal):** «Confirmo que para el turno de planes aplica el límite específico de 320 caracteres aceptado en PT-17. Considero cumplido A3 en este turno de 222 caracteres. Deja documentada expresamente esta excepción respecto al criterio original de 200 caracteres, sin modificar otras reglas.»

## Cronología (UTC; Bogotá = UTC − 5)

| Hora | Hecho |
|---|---|
| 16:40:02 | «GO AUTORIZADO PARA LA QUINTA PRUEBA REAL DE ULTRON STUDIO»: solo en la conversación canaria; simulación hasta US$ 0,50; conversación limpia; operaciones de n8n y publicación canaria con sus clics. No autoriza: ULTRON para todos, cambiar el modelo, la voz, más gasto. Objetivo que fija: «Completar la quinta prueba real, obtener evidencia E2E y actualizar el porcentaje global de ULTRON STUDIO conforme a sus criterios originales» |
| 16:44:36 y 16:46:54 | El propietario despublica el primer S3 y publica el S3 revisión `.8` (`PT17C9S3R833ad2c`); verificado cada clic |
| 16:49:14 y 16:50:02 | Dos «Hola» en Legacy (#931, mensajes 9264 y 9265). **Sin respuesta** («no llego», 16:50:30): seis ejecuciones de n8n con error (`1166102`…`1166112`) en el IF «Critic aprueba?»; eventos 205 y 206 en `failed`; dos trabajos fallidos (16:51:08 y 16:51:53); incidente #10 `ultron.critic.unhandled` |
| 16:58:12 | «autorizo el arreglo y su cadena, deja n8n como está» |
| 17:00:14 | El vigía acciona el freno (`ultron_aborts` 3, `orphaned_turn`) y reabre el incidente #4; desde entonces, un error del planificador cada 5 minutos (47 hasta las 20:50:04) |
| 17:35–17:52 | **Corrección 1** (`PT17-R8-N8N-1`, fila L9-130): commit `8af28534`, merge `8c56a868`; copia corregida `PT17C9S3C1e01463` importada inactiva |
| 19:09–19:20 | El propietario aclara que no dispone de Inbox en el CRM y autoriza adelantar la conversación limpia a las 15:50 de Bogotá, «exclusivamente para mi línea canaria y la conversación de prueba #931», conservando las evidencias y sin soltar el freno |
| 20:50:26–20:50:53 | Conversación limpia: se crea la #978 y se cierra la #931. El vigía pasa limpio desde las 20:55. Huella de las evidencias antes y después: solo cambia el estado de la #931 |
| 21:00:41–21:00:57 | Despliegue E.1 `cb04eab` → `8c56a86`, sin desvíos |
| 21:04 y 21:05:11 | El propietario despublica `PT17C9S3R833ad2c` y publica `PT17C9S3C1e01463` (versión `7bef452f`, 53 nodos iguales al fichero `e0146356…`); verificado cada clic |
| 21:07:52 | Se suelta el freno con la autorización expresa y la firma del propietario (su nombre completo consta en la parada 3 de producción) y la nota que aprobó. La parada conserva motivo, hora y evidencia |
| 21:11:27–21:11:40 | «Hola» en Legacy (#978): respuesta en 13 s por el S3 corregido; ejecución `1178859`, 21 nodos, «Critic aprueba?» correcto |
| 21:16–21:25 | Dos simulaciones del Studio (la segunda, autorizada como repetición única): `99e6bbc4` 5/4/2 y `0dfb2e5e` 8/2/1; US$ 0,0507 en total |
| 21:38:12 | Veredicto del propietario (cuenta 27) sobre la segunda: aprobada, reconociendo C-01, C-09 y C-12 |
| 21:43:05 y 21:47:02 | El propietario revierte la versión 3 (entrada 6) y publica `d11d7485` en canario (entrada 7); huella `863bc1f6`; a 20 de 20 conversaciones no canarias, `legacy · out_of_scope` |
| 21:50 | Se detecta que n8n ya no guarda las seis ejecuciones con error; se detiene, se informa y el propietario ordena continuar |
| 21:54:40–21:55:06 | Segunda conversación limpia: #980 |
| 21:58:31 y 22:01:30 | **Primera tanda.** Turno 1, del modelo, correcto. Turno 2: el commit contesta 422 y sale el texto de respaldo (`SAFE_CURATED_REPLY`, `recovery.reason = validation_error`): **A4 no se cumple** y la prueba se detiene |
| 22:12 | El propietario autoriza la opción A: corrección mínima, pruebas, revisión, commit, integración, despliegue y otra conversación limpia |
| 22:14–22:43 | **Corrección 2** (`PT17-R8-ETIQUETA-ESTRATEGIA-1`, A4-15 y L9-131): commit `5e95645d`, merge `aac0871a` |
| 22:43:48–22:44:03 | Despliegue E.1 `8c56a86` → `aac0871`, sin desvíos |
| 22:44:42–22:45:09 | Tercera conversación limpia: #981 |
| 22:47–22:53 | **Repetición:** los tres turnos de la tabla de arriba |

## Las dos causas y sus correcciones

**1. El «Hola» sin respuesta.** La condición del IF «Critic aprueba?» de todos los S3 no era una expresión que n8n pudiera evaluar (se cerraba en el primer `}}` y accedía a prototipos). Ningún S3 había ejecutado un turno real. Corrección en el generador del artefacto; verificada con el analizador y el motor de expresiones de n8n y con nueve ejecuciones de ensayo. Detalle en la fila L9-130 del contrato del H9 y en `n8n/flujos/ultron-studio-s3/LEEME.md` (`main`).

**2. El turno de planes con texto de respaldo.** El modelo escribió un borrador válido (comprobación sin reescritura, revisor `pass`), pero el commit contestó 422 porque `proposal.strategy_goal` traía 75 caracteres («Presentar la lista oficial de planes y responder la consulta sobre precios.») y la regla es `max:60`. Es una etiqueta descriptiva: el prompt compacto del turno de lista no la acota, el esquema la deja como texto libre y es el único campo descriptivo que el flujo no recorta. El laboratorio no lo veía: su recorrido del motor no pasa por la validación del commit ni guarda ese campo. Corrección: el servidor recorta esa etiqueta a 60 antes de validar; ninguna otra validación cambia. En la repetición, n8n volvió a mandar la misma frase de 75 caracteres y el servidor guardó «Presentar la lista oficial de planes y responder la consulta» (60). Detalle en la Enmienda A4-15 del H5 y la fila L9-131 del H9 (`main`).

Revisiones de la corrección 2, una pasada cada una: independiente, aprobado con observaciones; seguridad, satisfactoria con observaciones; sin bloqueantes. Pruebas: el caso real falla sin la corrección con el mismo 422 y pasa con ella; 60 pruebas del archivo, 3 181 de Marketing y 280 de paridad y commit en verde; sobre `main`, 149 guardas estáticas, Meta y la tanda amplia (260) en verde.

## La puerta del laboratorio

La puerta de publicación exige un veredicto sobre una SIMULACIÓN del Studio. Las dos de hoy recibieron exactamente la misma entrada que las del 12, 13, 22 y 23-11 (misma instantánea de la versión, mismos 11 escenarios, mismas instrucciones del laboratorio):

| Ejecución | Modelo del laboratorio | Pasan / revisar / fallan |
|---|---|---|
| 22-11 `b0e8f3b9` (aprobada entonces) | `gpt-6.1-terra` | 10 / 1 / 0 |
| 23-11 `af01a09d` | `gpt-4.1-mini` | 10 / 1 / 0 |
| 29-11 `99e6bbc4` | `gpt-4.1-mini` | 5 / 4 / 2 |
| 29-11 `0dfb2e5e` | `gpt-4.1-mini` | 8 / 2 / 1 |

El caso C-01 (ofrecer planes a quien solo saluda) falló en las dos de hoy; C-08 (dar una visita por agendada), solo en la primera. Con el código exacto de `main`, sin base de datos ni red, el servidor real rechaza con `policy_greeting_sells` los dos borradores de saludo que fallaron, y su guardián de salida caza las confirmaciones falsas de visita. La simulación no usa los prompts ni el compilador de ULTRON. Veredicto del propietario, con su nota: «Aprobación para prueba canaria controlada. Se reconocen C-01, C-09 y C-12 según el análisis técnico documentado. La aceptación final depende de las pruebas reales de WhatsApp».

## Lo que queda abierto

1. **Las siete observaciones de la aceptación en el laboratorio siguen siendo límites conocidos.** Una se vio hoy: el turno 2 anuncia «y su duración» y la lista no la muestra.
2. **La etiqueta `strategy_goal` queda recortada, no corregida en origen.** Acotarla en el prompt compacto cambia el paquete compilado: exige otra versión y otra autorización.
3. **El laboratorio no valida el sobre del commit.** Un recorrido del motor puede dar un turno por válido que el commit real rechazaría.
4. **La puerta de publicación se apoya en una simulación ruidosa con el modelo actual del laboratorio y ciega al compilador.**
5. **n8n conserva solo las últimas 10 000 ejecuciones** y las oleadas de avisos las consumen en dos o tres horas. Se perdieron las seis ejecuciones con error (`1166102`…`1166112`) y las nueve del ensayo (`1166160`–`1166168`); de las seis quedan identificador, estado, horas y huella. De las seis posteriores (`1178859` a `1178864`) hay extracto saneado, tomado en el acto. Cambiar la retención es decisión del propietario.
6. **IRON GUARD:** siguen abiertos siete incidentes (leído a las 23:01 UTC): #4 (grave, 47 ocurrencias de 17:00 a 20:50, el turno huérfano de la mañana), #5 (medio, 4 ocurrencias de 22:05 a 22:20, tras la rendición del turno de las 22:01), #10 (grave, 6 ocurrencias de 16:49 a 16:51) y los anteriores #6 y #7 (18-11) y #8 y #9 (24-11). Ninguno tuvo actividad desde la conversación limpia de las 22:44. Los cierra una persona y el CRM no tiene pantalla para hacerlo.
7. **Trabajos fallidos y eventos de la mañana:** los trabajos 3 y 4 (cola `commercial`, 16:51 UTC) y los eventos 205 y 206 en `failed` son los dos «Hola» sin respuesta: no se reintentan. Los trabajos 1 y 2 son del 17-09 y no tienen que ver con esta prueba.
8. **Seguridad:** una clave de API del laboratorio quedó expuesta en la salida de una orden del lead el 29-11; el propietario pospuso su rotación.
9. **Catálogo:** la evidencia comercial del turno 2 anota, sin ser un defecto (`defects: []`), que el CRM no tiene completos los beneficios de los planes 2 y 4 (`catalogue_support_incomplete`). Es un dato del catálogo anterior a esta prueba; no toca ningún criterio.
10. **Bloque E del apartado 4** (frases prohibidas en real, ampliación por etapas y la unidad 7): no es parte de esta prueba y sigue pendiente. La unidad 7 no se puede desplegar tal como está.
11. **Estado en que queda producción (23:01 UTC):** API `aac0871a`, 14 workers; S3 `PT17C9S3C1e01463` publicado; versión `d11d7485` en canario solo para la conversación #981 (abierta, 6 mensajes); las #931, #978 y #980, cerradas con sus 8, 2 y 4 mensajes; el resto de conversaciones, Legacy; freno suelto (la parada 3 conserva motivo, hora, evidencia y quién la soltó); vigía activo, cuatro pasadas limpias desde las 22:45; 0 errores desde las 22:44.

## Datos

En [`pt17-quinta-prueba-real/`](pt17-quinta-prueba-real/), 102 ficheros en seis carpetas:

| Carpeta | Qué guarda |
|---|---|
| `1-recuperacion-y-s3-corregido/` | Estado del freno y del vigía, primera conversación limpia (#931 → #978) con sus huellas y sus tres verificaciones, pruebas de la corrección 1, importación de la copia corregida, despliegue E.1 a `8c56a86`, los cuatro clics de n8n, la liberación del freno y el «Hola» en Legacy con su ejecución `1178859` |
| `2-simulacion-y-publicacion/` | Las dos simulaciones, su comparación y la historia de las trece anteriores, la sonda de las reglas reales del servidor, el veredicto, la reversión de la versión 3, la publicación de `d11d7485` y la lectura de la poda de ejecuciones de n8n |
| `3-primera-tanda-980/` | Segunda conversación limpia (#978 → #980), los dos turnos de la primera tanda con sus ejecuciones `1178860` y `1178861`, y la causa del 422 del turno 2 |
| `4-correccion-2/` | Rojo y verde de la corrección 2, las tandas de pruebas y guardas, el despliegue E.1 a `aac0871` y su verificación |
| `5-repeticion-981/` | Tercera conversación limpia (#980 → #981) con sus huellas y, por cada uno de los tres turnos, la lectura del turno, el extracto de la ejecución de n8n y la lectura de criterios; además, la etiqueta del turno 2 (75 → 60) y el origen del horario del turno 3 |
| `guiones/` | Los guiones de solo lectura con los que se leyó todo lo anterior, más el de soltar el freno y el lanzador de la simulación |

El estado final de producción se leyó a las 23:01 UTC (`5-repeticion-981/estado-final.txt`).

**Revisión previa al registro en el repositorio (orden del propietario).** Los 103 ficheros pasaron por un buscador de credenciales, tokens, teléfonos, correos, direcciones IP y nombres: ninguna credencial. Son copias saneadas; los originales siguen en producción y en la copia local del lead. Lo que se sustituyó:

- el nombre completo de la firma con que se soltó el freno, por `[firma del propietario]` (consta en la parada 3, `ultron_aborts`);
- el nombre de pila del contacto canario en los textos de los turnos, por `[nombre]` (las longitudes que figuran son las del texto real);
- el nombre de quien revisó y envió el dato del horario en el CRM, por `[persona]`;
- la carpeta de usuario del equipo local en las salidas de las pruebas, por `~`;
- del teléfono de prueba solo figuran las cuatro últimas cifras, y los identificadores de mensaje de WhatsApp van recortados.
