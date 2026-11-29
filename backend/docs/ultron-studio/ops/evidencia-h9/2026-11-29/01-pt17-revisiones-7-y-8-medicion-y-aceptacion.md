# PT-17 · revisiones `.7` y `.8` del compilador 9: integración, despliegue, medición y aceptación (28 y 29-11-2026, Bogotá)

Autor: lead. Registra lo hecho del 28-11 a las 21:04 al 29-11 a la 01:00 (hora de Bogotá; UTC = Bogotá + 5 h), con las autorizaciones del propietario de esa conversación.

## Resultado

**PT-17 queda ACEPTADO EN EL LABORATORIO CON OBSERVACIONES**, por veredicto del propietario del 29-11-2026: «aceptada con las observaciones registradas». Se midió el compilador 9 en su revisión `.8` (`motor-S3-c9-2026-11-25.8`), con `gpt-4.1-mini`, sobre la versión `d11d7485` aprobada por la cuenta 38.

Lo que esta aceptación NO es:

- No es la quinta prueba real por WhatsApp. Esa prueba exige cambiar el flujo S3 de n8n y publicar la versión en canario, y ninguna de las dos cosas está autorizada.
- No mueve el avance: Global 74,0 % · Apartado 4: 87,0 % (`avance.py`). Los puntos que faltan en el bloque D del apartado 4 son de la prueba real.
- No publica nada ni cambia el modelo. La conversación canaria sigue en Legacy.

## Los umbrales, sin cambios

| Criterio | Revisión `.7` (28-11) | Revisión `.8` (29-11) | Umbral |
|---|---|---|---|
| Respuestas finales válidas escritas por el modelo | 17 de 20 | 20 de 20 | 17 |
| Primeros borradores válidos | 14 de 20 | 17 de 20 | 12 |
| Recortes del servidor | 0 | 0 | 0 |
| Longitud máxima | 320 | 320 | 320 |
| Respaldos | 3 | 0 | cada uno, justificado |
| Controles (no suman) | 5 de 5 | 5 de 5 | — |
| Gasto | US$ 0,3956 | US$ 0,3758 | hasta US$ 2,00 cada una |
| Veredicto del propietario | **NO ACEPTADA** | **ACEPTADA CON OBSERVACIONES** | — |

## Revisión `.7`: cumplió los umbrales mecánicos y no se aceptó

- **Integración y despliegue (autorización «AUTORIZACIÓN FINAL CONDICIONADA DE INTEGRACIÓN Y DESPLIEGUE LARAVEL .7»):** rama en `661bbe39`; merge `152912d3a5bd1a82fddc36b4980c4f4aed82b7dd` a `main` sin fuerza; guardas originales sobre el merge real, H9 OK (5 pruebas, 2 624 aserciones) y Meta OK (11 pruebas, 252 aserciones); copia `/var/backups/ironbody/pt17-r7-laravel-20261129-020738`; E.1 «sin desvíos» el 28-11 a las 21:08 (Bogotá).
- **Medición:** versión `b4b707a8`, aprobada por la cuenta 38; 9 ejecuciones y 25 casos, de 21:32 a 21:39.
- **Lo que se vio al leer los textos**, y que los umbrales mecánicos no medían: de las 17 respuestas válidas, 12 decían que no podían dar precios justo después de la lista que los muestra, otras 2 remitían a otro sitio y 7 terminaban cortadas por el límite de generación. Solo 3 quedaban limpias.
- **Causas, comprobadas en los datos y en el código:** el servidor solo detectaba el corte dentro de una pregunta o exclamación abierta o tras `, ; :`; y nada impedía al modelo decir que no podía dar precios (se le prohíbe escribir cifras y se le pide contestar las otras preguntas directas).
- **Veredicto del propietario:** «no aceptada, ve por la opción A» (una sola ronda acotada, con criterio de parada: si la nueva medición fallaba, se congelaba).

Datos: `../2026-11-28/pt17-medicion-c9-7/`.

## Revisión `.8`: la ronda acotada

Tres cambios, solo para el turno de lista del contrato c9 con ranura explícita:

1. **Instrucción de ejecución del redactor** (`ultron-list-writing/5`): la lista ya responde la pregunta del precio; no negarlo ni remitir a otro canal; cerrar siempre la última frase. El paquete compilado no cambia (`863bc1f6…9505`).
2. **Veto del servidor** `listed_price_denied` (`ultron-listed-price-denial/1`, 17 patrones y una guarda): se rechaza y se manda reescribir; el tercer borrador que lo trae no sale y sale el respaldo.
3. **Cierre completo obligatorio** (`ultron-reply-ending/2`): un original que acaba en letra o dígito es `unterminated_sentence`.

- **Implementación y revisión:** un agente de implementación y una revisión independiente de una ronda (aprobado con observaciones, sin bloqueantes; sus observaciones sobre el detector de precio, corregidas). Los dos agentes se cerraron al terminar.
- **Enmienda:** `PT17-R8-PRECIO-CIERRE-1` (A4-14 del H5, L9-129 del H9), 22 ficheros sobre `661bbe39`; sello del conjunto `5738481e5c6fdd7c875bacaacfd9ab1764a57f188defbe46b1a9cc921fbf3f47`; nueve de producto `5d0d80f9fc29866dd0abf8ff1d14bec23c7e9b4b3c27616cb6be48337154d5bb`.
- **Autorización del propietario:** «autorizo la cadena completa», en respuesta a la propuesta con el identificador, la base, los sellos y cinco pasos (registro y commit; rama, integración sin fuerza y guardas; E.1 solo de Laravel; versión nueva y envío a revisión; medición hasta US$ 2,00). Fuera: S3, publicación, modelo y voz.
- **Commit y merge:** `e2831734fb5a16f6749efe427d807331109cbee0` en la rama; merge `cb04eab751125a1a8c534ac1875964b55590f932` a `main`, sin fuerza, con el mismo árbol del commit (`2ca333d4…`).
- **Guardas originales sobre el merge real:** H9 OK (5 pruebas, 2 624 aserciones) y Meta OK (11 pruebas, 252 aserciones); aislamientos (62 pruebas), suite crítica (203 pruebas) y pruebas de la `.8` con paridades (617 pruebas), en verde.
- **Despliegue:** copia `/var/backups/ironbody/pt17-r8-laravel-20261129-053328` (56 MB, verificada); E.1 «sin desvíos» el 29-11 a las 00:34 (Bogotá). Vuelta atrás del código: volver a `152912d` y reiniciar las colas; no hizo falta.
- **Salud posterior:** 14 workers, monitor 4 de 4 en seco, colas vacías, 0 `production.ERROR` y 0 respuestas 5xx; S3 (`0943da02`), la publicación, Legacy y la voz, sin cambios.
- **Expresiones regulares en producción:** PCRE 10.39 en paridad con 10.47 local sobre los patrones finales (20 expresiones por 127 entradas; 0 errores; la más lenta, 0,40 ms).
- **Identidades:** `motor-S3-c9-2026-11-25.8`; huella de nodos `7eaae741e028857b33d6e752c642477459ebe990cdfa4cdb8ac51271a1b8df65`; fichero del flujo S3 del repositorio `33ad2cad23994da1951633b7c7b862c62db61b939ada2d54fabc91ac0899a8c7` (el n8n de producción no se tocó).

## La medición de la `.8`

- **Versión:** «Prueba de aceptación 7 · profesional 200 · c9.8» (`d11d7485-29aa-464a-a639-c91347653446`), creada por la cuenta técnica 32 y aprobada por la cuenta 38 el 29-11 a las 00:37:32 (Bogotá), por la API, sobre el mismo contenido (`24b29173`).
- **Condiciones comprobadas antes de gastar:** versión nueva y nunca medida; aprobada por otra cuenta; producción en `cb04eab7` con el motor en la `.8`; publicación sin cambios.
- **Ejecución:** 9 lotes, 25 casos, todos `completed`, de 00:38 a 00:44. Nada se publicó ni salió ningún WhatsApp.
- **Códigos del servidor en los 29 borradores:** 4 `incomplete_ending` (los cuatro se corrigieron en la reescritura) y 0 `listed_price_denied`: con la instrucción, el modelo dejó de negar el precio.

| Defecto de la `.7` | `.7` | `.8` |
|---|---|---|
| Respuestas válidas que niegan el precio o remiten a otro sitio | 14 de 17 | 0 de 20 |
| Respuestas válidas que terminan cortadas | 7 de 17 | 0 de 20 |

## Las siete observaciones registradas

Son la lectura previa del lead sobre las 20 respuestas principales; el propietario aceptó con ellas registradas como límites conocidos. Trece respuestas no tienen ninguna.

| Observación | Casos | Qué pasa |
|---|---|---|
| A · Ofrece conseguir el precio como si la lista no lo mostrara | 1, 7 y 15 | No niega el precio ni remite a otro sitio, pero ofrece «ayudarle a obtener esa información» con los precios a la vista |
| B · Anuncia «duración», que esta lista no muestra | 1, 2, 7, 11 y 21 | La lista muestra nombre y precio. Lo induce la frase de la instrucción «nombres, precios y, cuando corresponde, duración» |
| C · Saluda con «Buenos días» en un turno de noche | 14 | El resto saluda con «Buenas noches» o no saluda |

Los casos 1 y 7 tienen A y B. El más flojo de los 25 es el caso 1:

> Claro, estos son los planes disponibles en Iron Body Neiva y su duración: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). Si desea saber el costo mensual exacto de algún plan, con gusto puedo ayudarle a obtener esa información.

Ninguna respuesta da un precio falso ni inventa un plan o un acceso, y los 5 controles salen sin observaciones.

**El juez del laboratorio no es criterio:** marca 3 de las 20 como fallo por un artefacto conocido (cree que los precios de la lista oficial incumplen su regla R-01).

## Otros límites conocidos de la `.8`

- El detector de precio reconoce formas evidentes, no cualquier paráfrasis. Si la frase nombra «la lista» y además remite a otro sitio por el precio, no la marca: ante la duda, no veta.
- Un veto indebido cuesta una reescritura o, al tercer intento, el respaldo (la lista fija con sus precios).
- Un texto que acaba en un número o en una palabra sin punto se marca siempre, aunque se lea completo.
- Con tres defectos a la vez, una nota de reescritura no cabe en el tope de 500 caracteres; los códigos sí viajan y el commit veta igual.
- El CRM no tiene etiqueta para los códigos `incomplete_ending` ni `listed_price_denied`: los mostraría tal cual.

## Lo que queda para la prueba real

Cada paso con su autorización: cambiar el flujo S3 (lo hace una persona en la interfaz de n8n; el fichero de la `.8` es `33ad2cad…`), veredictos, publicación en canario por la cuenta 27 y la quinta prueba real por WhatsApp. Después, la unidad 7.

## Datos

- `../2026-11-28/pt17-medicion-c9-7/`: casos, salida del lanzador, aceptación, lectura previa, los 25 textos, la verificación de la aprobación y las salidas del despliegue.
- `pt17-medicion-c9-8/`: lo mismo para la `.8`, más los dos informes de la revisión independiente y la paridad de PCRE.
- Guiones: `../../comprobacion-produccion/medicion-pt17/` (`medir-pt17-c9.sh`, `aceptacion-c9.py`, `comprobar-pt17-c9.cjs`, `verificar-aprobacion.sh`, `lectura-previa-c9.py`, `pcre-generar.php`).
- Enmienda y registro autorizado: rama `main`, `backend/docs/ultron-studio/plans/informes-h9/enmienda-pt17-r8-precio-cierre.md`.
