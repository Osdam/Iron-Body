# PT-17 · puerta 2 · revisión final independiente (24-11-2026)

**Quién y sobre qué:**
- La hizo el agente `reviewer`, en una sola ronda y en solo lectura.
- Diff `20cd3647..e698cb8b` (67 ficheros): el compilador 8 (`523b1688`), el merge con la puerta 1 (`5f9a5967`) y L1 (`e698cb8b`).
- Ejecutó 10 ficheros de prueba sueltos y 7 sondas con las clases reales (S1–S7).

**Veredicto: APROBADO CON CONDICIONES, 0 bloqueantes.**

## Lo que el revisor verificó
- **Lo que trae el merge:** su parche es idéntico al de `523b1688`. No pisa la puerta 1.
- **Textos aprobados:** los siete textos del motor, el sufijo y las siete notas coinciden byte a byte con lo aprobado (H0).
- **Generados de n8n:** solo cambia el compilador.
- **Expresiones regulares:** ningún `\p{…}` nuevo.
- **Logs:** el único log nuevo no lleva texto.
- **La voz:** ni `Voice` ni `Telephony` importan ninguna clase cambiada. La publicación de Sofía queda intacta.
- **La batería de los implementadores** corrió sobre el árbol final.

## Las seis comprobaciones del propietario, según el revisor
| # | Comprobación | Lectura |
|---|---|---|
| 1 | Ningún marcador sin resolver | Se cumple. Solo quedaba una llave simple en un turno con herramientas (menor 1, que no es un marcador) |
| 2 | Nombres, precios y orden del catálogo | La lista se cumple. **Excepciones: los importantes 1 y 2** |
| 3 | La lista entera o nada | Se cumple, también con tope 160. Con herramientas, una forma A parcial sale tal cual (anterior a la puerta 2) |
| 4 | La publicación de Sofía, intacta | Sí |
| 5 | Las correcciones de la puerta 1 se mantienen | Sí (L2 y L4). Con k = 8, el alcance de L4 crecía (importante 1) |
| 6 | Pruebas antiguas solo donde la regla cambió | Sí, con la reserva del importante 3 |

## Hallazgos y qué se decidió (lead)
El revisor pedía cerrarlos antes de publicar la v5. **El lead los cierra antes del DESPLIEGUE**, porque el propietario pidió verificar la comprobación 2 «antes del despliegue».

| Id | Hallazgo | Decisión |
|---|---|---|
| I1 | En la forma B sin ranura, la prosa salía con un plan que no es de la lista. S3: un plan que no se vende, con un rechazo blando convertido en aviso. S6: un plan inventado con el revisor en `pass`. Con k = 7, los dos daban la lista fija | **Se corrige en tres partes:**<ul><li>(a) la forma B da `name_written` con cualquier plan del catálogo nombrado a mano;</li><li>(b) «lista final» (el aviso de L4 y `list_final`) solo con la forma A válida o con la forma B CON ranura;</li><li>(c) la constante de §6 que apaga la inserción sin ranura, encendida por defecto como en la especificación.</li></ul>**Lo que queda:** un nombre INVENTADO que no está en el catálogo, con el revisor en `pass`, solo lo para el revisor (veto por `factuality`). Es el riesgo declarado. También existía con k ≤ 7, en una lista válida con prosa inventada |
| I2 | Con herramientas y k = 8, el laboratorio predecía un respaldo donde el commit envía el texto del modelo (S1 y S1b) | **El laboratorio pasa a predecir lo que hace producción.** El commit en turnos con herramientas no cambia: es anterior a la puerta 2. **El propietario debe saberlo:** en un turno de lista en que el modelo pide una herramienta, las reglas de la lista no son fatales, como antes |
| I3 | Las pruebas fijadas a k = 7 dejaban sin cubrir comportamientos que cambian con k = 8 | **Pruebas gemelas con k = 8:**<ul><li>las reglas de I1;</li><li>las dos filas de tope 160, sin soltar ningún plan y dentro del tope;</li><li>las notas del servidor por el endpoint;</li><li>`pricingLayout(..., true)`.</li></ul> |
| m1 | `{{{LISTA_DE_PLANES}}}` con herramientas salía con llaves simples alrededor de la lista | **Se corrige:** la sustitución absorbe la llave pegada. `verify()` sigue dando `mixed` |
| m2 | M2 solo corregía la traza: la lista fija seguía sacando U+202E en el nombre | **Se corrige:** la lista fija quita esos caracteres del nombre sin soltar el plan, con un aviso con `plan_ids` |
| m3 | Faltaba la constante de §6 | Es I1-c |

**Las siete decisiones del implementador, según el revisor:**
- **Aprobadas:**
  - 2: la lista fija, primero en el tope publicado. El propietario tiene que volver a aprobar las dos filas de tope 160 antes de publicar una versión con ese tope; la v5 es de tope 200 y no cambia.
  - 3, 4a, 4b, 5a, 6 y 7.
- **Con reservas o con condición:**
  - 1: las pruebas fijadas a k = 7 (es I3).
  - 5b: un borrador limpio sin marcas como lista final (es I1-b).

**Criterio de parada:** no hay otra ronda completa de revisión. El lead comprueba las correcciones con las pruebas dirigidas de cada una y con las tres baterías.
