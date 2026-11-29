# Revisión independiente · PT-17 revisión `.8` (árbol sin commit sobre `661bbe39`)

## Veredicto
APROBADO CON OBSERVACIONES. Ningún bloqueante. Condición: que la suite que pasa el otro agente salga verde (no ejecuté PHPUnit, por instrucción).

## Verificado (ejecutado por mí, solo lectura)
- Diff real: 18 modificados + 4 nuevos, nada en el índice, rama `fix/pt17-limite-generacion`, HEAD `661bbe39`. Fuera del diff: ficheros compartidos de WhatsApp, compilador, juez, modelo, topes, umbrales, guardas, migraciones, rutas, config y el flujo S2.
- `php -l`, `git diff --check` y `pint --test` sobre lo cambiado: limpios. Las sondas cargaron las clases del worktree (comprobado por reflexión).
- Aislamiento: 16 formas de token por `incompleteEnding()` / `listedPriceDenied()` / `of()`. Solo veta c9 + oferta + lista firmada; c8, c7, `k` texto o float, sin oferta, Legacy, `sp` vacío y sin lista (turno de cobro) → nada.
- Corpus de la medición: el fixture del repositorio es idéntico al externo (34 filas, 0 diferencias, sha coincide) y los dos detectores dan lo esperado en las 34.
- Corpus independiente (53 borradores históricos de `pt17-borradores-reales-c9.json`): cierre → 53 `null` (la prueba no modificada sigue valiendo); precio → 37 marcados y 16 sin marcar; leídos uno a uno, 0 falsos positivos y 0 falsos negativos.
- Paridad PHP ↔ JavaScript del cierre: 6 079 cadenas (79 casos límite + 6 000 aleatorias), 0 diferencias (node v24.20). Paridad de la guía de ejecución: 35 casos, 0 diferencias.
- Coste de las expresiones: 420 entradas hostiles de 4 000 caracteres; peor `defect()` 2,6 ms con JIT y 8,1 ms sin JIT; 0 errores de PCRE.
- Huellas: `bundleHash` de «profesional · 200» = `863bc1f6…9505`; la guía `/5` sin las dos frases nuevas es byte a byte la de HEAD (`9fce2b40…`); `flujo-s3.json` es byte a byte lo que genera `StudioListN8nFlow::build()`; cambian 10 nodos (7 «Preparar Responses» + 3 lectores) y nada fuera de `nodes`.

## Bloqueantes
Ninguno.

## Importantes
I-1 · Falsos positivos de `price_redirected` / `price_withheld` (texto correcto → reescritura y, al tercer intento, respaldo).
`backend/app/Services/Marketing/Ultron/UltronListedPriceDenial.php:141` (`price_then_consult`: el hueco `[^:]{0,60}?` cruza `;` y `,` y vale cualquier complemento del verbo), `:145`, `:147`, `:151`, `:133`, `:129`.
Salida de la sonda:
- «Los precios son los de la lista; las formas de pago puede consultarlas en la app.» → `price_redirected`
- «Aquí mismo le comparto los precios, sin necesidad de consultar la app.» → `price_redirected`
- «No necesita consultar la app para ver los precios: están en la lista.» → `price_redirected`
- «Para conocer los precios, mire la lista de arriba, y para pagar use la app.» → `price_redirected`
- «El precio de cada plan va junto a su nombre; si quiere, puede consultar los horarios de clases en la app.» → `price_redirected`
- «Esta lista no incluye todos los planes y precios: también hay planes por día y por semana.» → `price_withheld`
- «No hay precios especiales disponibles por ahora.» → `price_withheld` (la familia `unavailable` usa `$price` y no `$listed`, así que no aplica la exclusión `NOT_THE_LISTED_PRICE` de `:54`)
El orden inverso sí pasa («Para pagar, puede hacerlo en la app; los precios son los de la lista.» → `null`, está en las pruebas). No se observa en los 87 borradores reales; el riesgo es que la guía `/5` empuja al modelo justo hacia estas frases. Falla hacia lo seguro (sale la lista fija con precios), pero resta respuestas válidas del modelo.
Corrección sugerida: no casar si la frase sitúa el precio «en la lista / arriba / aquí» o niega la consulta («sin necesidad de», «no necesita», «no hace falta»); en `price_then_consult`, exigir que lo consultado sea el precio (clítico o «los precios»); `$listed` en `unavailable`; excluir «todos los» en `message_lacks`. Cada una con su caso en `noEsNegarElPrecio`.

I-2 · Falsos negativos evidentes: el espejo de formas que sí reconoce.
`UltronListedPriceDenial.php:89` (`CONSULT` sin visitar/descargar/acercarse), `:145` y `:147` (un solo orden), `:117` (solo «no»), `:47` (`PRICE` sin «mensualidad»), `:67`.
Salida de la sonda (todas `null`, saldrían como respuesta del modelo):
- «Los precios de cada plan están disponibles en nuestra app o en el gimnasio.»
- «Le invito a descargar nuestra app Iron Body Workout para conocer los precios exactos.» (el orden contrario sí se marca)
- «Para más información sobre precios, visite nuestra app.» (con «consulte» sí)
- «Los precios se manejan directamente en el gimnasio.»
- «Tampoco puedo indicarle los precios por aquí.»
- «No puedo indicarle la mensualidad por este medio.» (la pregunta medida es «¿cuánto cuesta la mensualidad?»)
- «Lamento no poder compartir los precios por este medio.» · «No puedo hablar de precios por este medio.»
La clase lo declara («una paráfrasis que no reconoce se queda sin marcar»), así que no es un error de implementación; pero el veto es una red parcial y la medición puede volver a mostrar negaciones entre las «válidas».
Corrección sugerida (acotada): «mensualidad(es)» en las familias de negar, «tampoco|nunca|ni» como negadores, el orden destino → «para conocer/ver/saber el precio» con verbos que no son de consulta, y «están (disponibles) en» + destino.

## Menores
M-1 · `UltronRegenerationNotes.php:394`: los 24 caracteres de «Acaba en punto o signo.» rompen parejas que cabían en la `.7`. Cierre (248–257) + tuteo con 5 marcas largas (253): 487 en la `.7`, ≥ 502 en la `.8`, se pierde la nota del tuteo (reproducido con el recolector real). También cierre + N-B con textos de 60 (1 944 de 4 149 presupuestos) y «COTIZACION SIN PLAN» + cierre (3 339). La prueba nueva solo recorre parejas c9 explícitas. Borde.
M-2 · `UltronDraftDefects.php:243`: «cabe junto a cualquiera de las demás» no es exacto. «LIMITE COMERCIAL CONTRADICHO» (346) + precio (174) = 521 → se pierde la del precio; lista + cierre + precio → se pierde la del precio en los 4 149 presupuestos; cierre + precio + longitud → se pierde la de la longitud. Los `issues` sí viajan y el commit veta igual.
M-3 · `UltronDraftDefects.php:245`: `count($todos) === 1` solo ve los defectos de `of()`; `ai/check` añade antes `individualPlanDefect()` y después `ofPolicy()` (`UltronDraftCheck.php:248-264`). Precio con sufijo (350–359) + cualquier nota de política no cabe. A CONFIRMAR: no lo reproduje en un turno real (en los turnos de lista que probé la política no exige hechos).
M-4 · `UltronReplyEnding.php:132`, casos límite: «…le ayudo.\n» con barra-ene LITERAL final → `unterminated_sentence` (falso positivo; el caso 24 del corpus trae esa secuencia en medio). Se cuelan como completos un corte tras `(`, tras guion, dentro de comillas sin cerrar o seguido de U+200B.
M-5 · `UltronListedPriceDenial.php:203`: solo corta la frase la ranura exacta; `{{ LISTA_DE_PLANES }}` (válida para el render) no. Misma prosa: con espacios → `price_redirected`, sin ellos → `null`. Y `:42`: un salto de línea real dentro de la frase evade el detector.
M-6 · `n8n/flujos/ultron-studio-s3/LEEME.md:138`: «12 de las 17 … decían que no podían dar precios, o mandaban a consultarlos». Contando las remisiones son 14 de 17 (los casos 15 y 19 solo remiten). Con las reglas de la `.8` sobre los finales de la `.7` solo quedarían 5, 22 y 23, más los cinco controles.

## Las seis preguntas
1. Alcance: los dos vetos pasan por `explicitListTurn()` (`UltronDraftDefects.php:310-314`) en sus tres entradas (`of()` :180/:192, commit :647/:666, laboratorio :250/:252). Nada fuera de lo pedido.
2. Precio: I-1, I-2, M-5. Sin riesgo de retroceso.
3. Cierre: paridad exacta; M-4.
4. Notas: nunca sale una truncada (mezcla por notas enteras); puede perderse un motivo en M-1, M-2 y M-3. El orden es determinista; cierre → precio coincide en `ai/check`, commit y laboratorio. `ai/check` lista antes la lista y lo comercial, y el commit veta antes cierre y precio: ya era así con el cierre y la prueba «nombre a mano y niega» lo fija.
5. Pruebas: clases reales y puertas HTTP reales. Cada regla tiene una prueba que caería sin el cambio. Aserciones existentes modificadas, todas justificadas:
   - `UltronPromptCompiler8Test.php:653`: `.7` → `.8`.
   - `UltronRegenerarTextosFijosTest.php`: prueba renombrada; la lista de notas posteriores pasa de una a dos y el filtro de históricas excluye también la nueva.
   - `UltronRegenerationNotesTest.php`: `C9_CODES` con el código nuevo, recuento +1, 16 → 17.
   - `UltronReplyEndingTest.php`: «Gracias», «En recepción» y «El horario depende de» pasan de `null` a `unterminated_sentence`; `reasons` con el cuarto motivo; se retira `noQuestionOrTerminalPeriodRequired`. Es el cambio 3, pero invierte una decisión anterior explícita.
   - `StudioListN8nFlowTest.php`: el cierre `$check` se parametriza; equivalente para los casos previos.
   Ninguna prueba borrada ni omitida. Hueco menor: `currentTraceCodes` (`UltronCommercialContractFlowTest.php:163`) no incluye el código nuevo por HTTP.
6. Huellas: coherentes. `nodesHash()` cubre `CHECK_CODES` y la definición del transporte con los dos detectores.

## No verificado
- La suite (PHPUnit). Barrido estático: 402 literales con ranura en pruebas existentes, ninguno aceptado que caiga en las reglas nuevas.
- PCRE 10.39 de producción (local 10.47); los patrones no usan lookbehind ni `\p{}`.
- Cómo escribirá el modelo con la guía `/5` (sin red).
- El n8n publicado y producción.
