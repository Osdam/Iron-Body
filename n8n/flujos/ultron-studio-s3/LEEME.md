# S3 · contrato inicial de la lista

Artefacto **local, inactivo y no disponible en MCP** generado desde S2, que permanece intacto. El generador fija explícitamente `active:false` y `settings.availableInMCP:false`, aunque S2 conserve su ajuste histórico. Los siete pasos de modelo usan un Code de preparación, un HTTP Request v4.4 con la referencia de credencial OpenAI existente y un adaptador con el nombre original. El cuerpo explícito comparte las plantillas del cliente PHP del laboratorio. No requiere adivinar cómo una versión del nodo OpenAI transforma roles o `strict`.

El contexto declara `generation_contract: "ultron-list-turn/1"`. La variante del prompt se elige antes de inferir, con el contrato validado del backend. Legacy conserva sus dos mensajes `user`; el turno de lista usa `instructions`, un solo mensaje de datos y esquema estricto. El adaptador rechaza respuestas incompletas, negativas y salidas fuera del esquema; no modifica el texto del modelo.

Desde la raíz del repositorio:

```sh
php backend/docs/ultron-studio/ops/motores/generar-flujo-s3.php --output=n8n/flujos/ultron-studio-s3/flujo-s3.json
node backend/docs/ultron-studio/ops/motores/verificar-flujo-s3.cjs n8n/flujos/ultron-studio-s3/flujo-s3.json
```

Antes de una integración futura, comparar un export **local** de S2 y el export S3 preparado:

```sh
node backend/docs/ultron-studio/ops/motores/verificar-flujo-s3.cjs export-local-s3.json --s2=export-local-s2.json
```

El comparador rechaza cambios en nodos, parámetros, referencias de credenciales, código completo de los cuerpos, conexiones y ajustes del workflow. Exige que `active` y `settings.availableInMCP` sean los booleanos `false`, incluso si la referencia suministrada también es insegura; rechaza ausencia, `null`, `0`, `"false"` y `true`. Solo ignora identificadores y posiciones de nodos y metadatos conocidos del workflow. La fuente S2 se valida con una lista blanca: `pinData`, `staticData` y otros datos fijados o de ejecución se rechazan, sin copiarlos ni mostrarlos. Un resultado local correcto lleva `runtimeVerified:false`: no afirma que la instancia remota tenga estos nodos, credenciales, opciones o versión. No se importa, activa ni publica nada con estos comandos.

Estos ajustes no convierten S3 en un entorno de pruebas ni impiden que un operador lo ejecute manualmente desde el editor. Conserva destinos operativos de OpenAI y Laravel; no debe ejecutarse, reintentarse ni usarse como webhook de prueba sin autorización específica. La validación de esta revisión usa exclusivamente el comparador y la paridad offline con respuestas sintéticas. No modifica el MCP global, credenciales, webhooks ni workflows productivos.

La [revisión local S3/MCP](../../../backend/docs/ultron-studio/plans/informes-motores/pt17-c9-s3-mcp-revision-1.md) conserva las huellas históricas del artefacto anterior; no autoriza esta corrección adicional.

## Restricción formal local de longitud

La revisión local `ultron-list-n8n/4` selecciona explícitamente el perfil
`ultron-list-bounded/3`. El compilador y el bundle firmado histórico c9 se conservan;
el laboratorio distingue esta revisión como `motor-S3-c9-2026-11-25.6` y congela
el perfil y sus huellas. El contrato de renderizado sigue siendo
`ultron-list-turn/1`, que ya contiene el presupuesto necesario.

El primer Composer y ambos reintentos reciben patrones simples y `maxLength`
para el mismo campo `reply_draft`. Sin APP, el máximo bruto PT-17 es 264; con
APP es 231. Se derivan de `UltronListTurnContract`, sin imponer esos números
a otros perfiles. Solo la variante con APP opcional usa `anyOf` dentro del campo,
nunca en la raíz. La suma de prosa antes y después de la lista comparte una sola
cuota; APP_LINKS, cuando aparece, es explícito y terminal y consume su reserva.
No se insertan marcadores ausentes ni se recorta el texto para obtener un pase.
El adaptador comparte el validador con PHP, cuenta escalares Unicode en
`maxLength` y rechaza sustitutos huérfanos sin normalizarlos. Valida todas las
ramas y rechaza palabras clave desconocidas antes de aceptar una salida.

Esta revisión sustituye el patrón de 10.990 bytes del experimento anterior;
sus payloads, los errores HTTP 500 y los sellos permanecen como evidencia
histórica. La primera prueba real del contrato simplificado aceptó el esquema
y produjo 320 caracteres comerciales, pero terminó una pregunta sin completarla.
La segunda solicitud no se ejecutó. Ese resultado no aprueba la calidad ni PT-17.

## Corrección local de redacción completa

El transporte actual sustituye solo la guía editorial del bundle histórico:
objetivo orientativo de prosa de 180 caracteres sin APP y 170 con APP, adaptado
al presupuesto con una reserva orientativa de 20 caracteres. Puede escribir
menos o superar ese objetivo dentro del límite técnico. Prioriza la consulta
y la lista oficial; como mucho una pregunta útil, completa y opcional. Si no
cabe, debe omitirla antes de empezarla. El mismo contrato rige los tres Composers.

El backend valida el borrador original y el commit final, incluso tras el tercer
intento y con crítico `pass`. Rechaza preguntas/exclamaciones abiertas y ciertos
delimitadores terminales evidentes; respeta URLs, citas y marcadores. No añade
puntuación ni repara la salida. Un fallback continúa siendo fallback. Los lectores
de comprobación y Preparar Commit de S3 conservan el código `incomplete_ending`;
el export S2 no se modifica. Laboratorio, crítico y juez actual comparten estas
prioridades. La heurística conservadora no certifica gramática ni eficacia comercial.

## Refinamiento editorial previo (conservado como antecedente)

La guía de ejecución `ultron-list-writing/2` y el juez actual revisan la
correspondencia entre lo anunciado y el contenido de la respuesta completa.
Una consulta directa de planes pide la lista sin preámbulos redundantes ni
cierres genéricos sin utilidad. No se deben anunciar beneficios, características
o explicaciones ausentes. Los detalles pedidos y sustentados siguen permitidos;
un encabezado cordial o una pregunta pertinente no se rechazan por una lista de
palabras prohibidas. El esquema, los máximos 264/231, los presupuestos y el
detector conservador de cierres no cambian.

El crítico señala la incoherencia con evidencia como `relevance`, sin inventar
un `hard_fail`. El juez aplica los criterios y reglas existentes. Gate 2 mantiene
su arbitraje: un rechazo editorial sin fallo duro sobre una lista limpia puede
ser solo una observación. Este ajuste no añade un veto semántico al backend.
Las pruebas offline no demuestran que el modelo vaya a producir prosa mejor.

El [informe del refinamiento editorial](../../../backend/docs/ultron-studio/plans/informes-motores/pt17-refinamiento-editorial-local.json)
registra el alcance, las pruebas, las huellas históricas y H9 como bloqueo separado.

Las comprobaciones son offline. Que el patrón compile en PHP y JavaScript no
certifica su aceptación o coste en OpenAI; la prueba mínima requiere otra
autorización. Este archivo local no describe el estado del S3 publicado. La
medición c9 anterior permanece FAIL y cerrada, sin reanudar los lotes 7–9.

El [informe de la revisión anterior](../../../backend/docs/ultron-studio/plans/informes-motores/pt17-limite-generacion-local.md)
conserva el diagnóstico y las validaciones del patrón grande; no sustituye la
verificación de esta revisión con `pattern` y `maxLength`.

La [validación de la revisión simplificada](../../../backend/docs/ultron-studio/plans/informes-motores/pt17-contrato-simplificado-local.json)
registra las pruebas locales y sus límites. El [estado separado de H9](../../../backend/docs/ultron-studio/plans/informes-h9/estado-pt17-contrato-simplificado-local.json)
conserva el FAIL original; no modifica la guarda ni amplía la enmienda anterior.

La revisión de redacción se registra aparte en
[su informe local](../../../backend/docs/ultron-studio/plans/informes-motores/pt17-redaccion-completa-local.json)
y [su estado H9](../../../backend/docs/ultron-studio/plans/informes-h9/estado-pt17-redaccion-completa-local.json).

## Estado local actual: políticas P1–P4

El recorrido `motor-S3-c9-2026-11-25.6` conserva compilador 9, bundle histórico,
`pattern + maxLength`, presupuestos y marcadores. La proyección actual usa
`ultron-commercial-policy/1` calculado por Laravel desde la misma captura
autorizada y firmada del catálogo. Las consultas mixtas conservan sus necesidades;
las recomendaciones se acotan por hechos del cliente y no por ingresos ni insignia.
Sin adecuación verificable se reconoce el dato pendiente, con una pregunta útil
cuando corresponde. La comparación distingue precio total, duración, entradas y
condiciones; no convierte alcances diferentes en equivalentes ni inventa un ranking
por mes o entrada. No se afirma cobertura completa si solo se muestran algunas opciones.

El contrato se propaga al estratega, los tres Composers, los críticos y el juez
del laboratorio. La validación conservadora del backend rechaza contradicciones
comerciales demostradas antes del arbitraje del crítico, incluido el último intento.
Por ello esos defectos no pueden convertirse en avisos de Gate 2. Las mejoras de
estilo opcionales conservan su tratamiento anterior; las paráfrasis inciertas no
se declaran automáticamente verdaderas ni falsas. La validación de estrategia
actual descarta una referencia de plan sin adecuación comprobada, sin reescribir
la prosa del modelo. El commit revalida; la respuesta pura C9 prepara outbox y
registro dentro de la transacción y hace el POST después de confirmarla.

Esta sección sustituye la descripción anterior de la revisión editorial sin veto
semántico; no altera sus evidencias históricas. S2 permanece idéntico. El artefacto
S3 local permanece inactivo y `availableInMCP:false`; no describe ni modifica la
instancia publicada. Los cambios requieren nueva revisión formal H9/WhatsApp,
autorización Git y aceptación comercial real antes de una publicación.

## Revisión local `.8`: precio negado junto a la lista y cierre completo

El recorrido pasa a `motor-S3-c9-2026-11-25.8`. Compilador 9, bundle histórico
(`863bc1f6…9505`), perfil `ultron-list-bounded/3`, presupuestos, máximos 264/231 y
marcadores no cambian. La medición de aceptación de la `.7` cumplió los umbrales
mecánicos y no se aceptó al leer los textos: de las 17 respuestas válidas, 12 decían
que no podían dar precios y otras 2 remitían a otro sitio, junto a la lista oficial
que los muestra; y 7 llegaron cortadas por el límite sin que el backend lo viera.

Cambia tres cosas, las tres sobre el borrador ORIGINAL y sin repararlo:

- La guía de ejecución de los tres Composers es `ultron-list-writing/5`: la lista
  ya responde la pregunta del precio y se presenta como la respuesta; no se niega
  el precio ni se remite a otro canal; la última frase se cierra con punto o signo.
- El backend veta el precio negado junto a la lista con el código
  `listed_price_denied` (`relevance`). Es un detector determinista de formas
  evidentes dentro de una misma frase, no un juez semántico: una paráfrasis que no
  reconoce queda sin marcar.
- El detector de cierres es `ultron-reply-ending/2`: además de las preguntas o
  exclamaciones abiertas y los delimitadores finales, un original que acaba en una
  letra o un dígito es `incomplete_ending`. Acabar en la ranura, en una URL, en un
  literal entre comillas o en cualquier otro signo sigue sin ser defecto, y la
  pregunta de cierre sigue siendo opcional.

Los dos vetos se aplican solo al contrato c9 de lista explícita, en `ai/check`, en
su espejo del laboratorio y en el commit, incluido el tercer intento con crítico
`pass`. Un fallback continúa siendo fallback: sale la lista fija, con sus precios.

En este artefacto cambian diez nodos: los siete «Preparar Responses», que llevan
la guía nueva, y los lectores «Leer Comprobación 1», «Leer Comprobación 2» y
«Preparar Commit», cuyo vocabulario cerrado admite `listed_price_denied`. Un lector
generado antes de esta revisión no conoce el código: pide la misma reescritura con
la misma nota y solo lo pierde en la traza; el veto del commit no depende de él.
S2 permanece idéntico. Las pruebas son offline y no demuestran que el modelo vaya
a escribir mejor: eso lo dice una medición nueva, que requiere otra autorización.

## Corrección 1 de la revisión `.8` · la condición de «Critic aprueba?» (29-11-2026)

Ningún flujo S3 había completado un turno dentro de n8n. El primero (29-11-2026, 16:49 UTC,
conversación canaria en Legacy) murió en «Critic aprueba?» con `ExpressionExtensionError:
invalid syntax`. La condición de un IF es una **expresión de n8n**, no un Code, y la que
generaba este artefacto rompía dos de sus reglas:

- n8n cierra el código de la expresión en el **primer** `}}`. La condición llevaba dentro el
  lector del contrato, con los literales `'{{LISTA_DE_PLANES}}'` y `'{{APP_LINKS}}'`, y la
  puerta del revisor, con un `}}` de código.
- El entorno de expresiones de n8n no permite acceder a prototipos (`Cannot access
  "prototype" due to security concerns`), y el lector usa `Object.prototype.hasOwnProperty`.

El defecto estaba desde el primer S3 (publicado el 25-11-2026) y no dependía de la revisión
`.8`. No lo vieron el comparador ni la paridad offline: `recorrer-s3-lab.cjs` evaluaba las
expresiones como JavaScript corriente.

Cambia un solo nodo, «Critic aprueba?». S2, los otros 52 nodos, las conexiones, los ajustes,
los dos gemelos JavaScript y `nodesHash` no cambian:

- La condición ya no lleva el lector del contrato. Lee el perfil que «Preparar Responses ·
  Critic Comercial» dejó en `ultron_request.profile`, que ese Code calcula con el mismo lector
  y el mismo contexto firmado, en la misma ejecución: `ultron-list-bounded/3` equivale a «hay
  contrato de lista». Un contrato mal formado sigue deteniendo el turno, y antes: en el primer
  «Preparar Responses».
- La puerta `UltronListCriticGate::javascript()` viaja igual, con sus llaves contiguas
  separadas por `StudioListN8nFlow::expressionCode()`, que detiene la generación ante lo que
  no puede probar inocuo (un delimitador dentro de un literal, plantillas, comentarios,
  expresiones regulares).
- El generador se niega a emitir la condición si queda un `{{`, un `}}` o un acceso a
  prototipos.
- `recorrer-s3-lab.cjs` aplica ahora esas dos reglas a toda expresión: con el generador
  anterior, el recorrido completo falla en «Critic aprueba?», como en producción.

Esas dos reglas son una réplica parcial, no el motor de n8n. Antes de publicar un S3 nuevo,
además del comparador, se ejecutan las comprobaciones **dentro de n8n** de
[`n8n-copia-s3`](../../../backend/docs/ultron-studio/ops/motores/n8n-copia-s3/LEEME.md): todas
las expresiones por el analizador del propio n8n, la condición por su motor de expresiones y
un ensayo sobre una copia inactiva que no puede llamar a nada. Ahí está el resultado del
29-11-2026 (24 expresiones sin error, 12 casos de la condición y nueve ejecuciones de ensayo
con el recorrido y el commit esperados).
