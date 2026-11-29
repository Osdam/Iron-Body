# PT-17 · diagnóstico estructural y arquitectura propuesta · 24-11-2026

**Autor:** agente `architect`, en solo lectura y sin red ni modelo, por encargo del lead tras la orden del propietario:
«no quiero otro compilador construido por ensayo y error… Propón una solución de arquitectura verificable, con pruebas
deterministas antes de volver a gastar en mediciones LLM… No modifiques código todavía.»

**Base:** el código de producción `1a64ed08` (árbol lote-2; los ficheros citados son idénticos, salvo
`CommercialTurnPolicy.php`, que no interviene); la versión 4 compilada en local con la huella `200019e4…3631`, la
misma que se midió; y los 25 casos de la medición del 24-11 (`02b-casos-pt17-compilador-7.jsonl`).

**Marcas:** [C] calculado o ejecutado en local · [L] leído en el código · [H] hipótesis. Cuando el texto dice
«composer:N», «critic:N» o «strategist:N», se refiere a líneas del paquete compilado.

**PT-17 sigue NO ACEPTADO.** Este documento no cambia código ni umbrales.

## 1. Causas estructurales demostradas

### C1 · El primer borrador recibe dos contratos opuestos y ninguna comprobación previa
- **Qué escribió el modelo [C].** De los primeros borradores, 0 de 20 son válidos, igual que con los compiladores 5 y 6:
  - 9 describen UN plan y usan `{{PLAN_1}}` como precio;
  - 7 cotizan un plan con `{{PLAN_PRICE}}`;
  - 3 escriben los nombres a mano;
  - 1 es una lista de 476 caracteres;
  - los 20 cierran con una pregunta de experiencia u objetivo.
- **El compilador 7 empeoró los primeros borradores sin tocar su texto [C].** Solo cambió el estratega, y los primeros
  borradores con lista de 3 marcadores bajaron de 8 de 20 a 1 de 20 (Fisher bilateral, p ≈ 0,02).
- **Órdenes contradictorias al redactor [L]:**
  - recomendar UN plan (composer:4 y :33);
  - el marcador de precio de un plan concreto (:52);
  - «dentro del objetivo de la estrategia» (:90);
  - un tope de 200 (:46);
  - y, al final, una lista que «manda sobre lo anterior» (:107).
  
  Sin `suggested_question` (StrategyContract.php:276), composer:5 manda preguntar, mientras que el revisor solo exime
  «una pregunta corta para elegir» (critic:67).
- **El servidor contradice la lista ante el estratega [L].** Toda `pricing_question` produce `price_engagement`
  (CustomerIntelligenceService.php:310-311), que pone `should_recommend_now=true` (StrategyContract.php:244-261). El
  estratega lee «PISTAS… síguelas» (strategist:50) y «should_recommend_now true: … single_plan» (:58). El texto del
  compilador 7 (:19) dice lo contrario y prescribe un `next_best_action answer` que no está entre los permitidos (:93).
- **Por qué es estructural.** Dos piezas del servidor dan órdenes opuestas y se deja al modelo que arbitre. La
  precedencia se resuelve con prosa («esto manda sobre lo anterior»), que no es un mecanismo.

### C2 · Cuatro topes distintos en el mismo turno
- **Redactor [L]:** «límite 200… unos 160, 25 palabras, 3 frases» (composer:46) y, a la vez, «no pasa de 320» (:107).
- **Servidor [L]:** un borrador sin dos marcadores se mide contra 200 (UltronReplyFitter.php:176-178;
  UltronDraftDefects.php:98), y su nota también calcula sobre 160: «quedan 89 de 160» (:113, :149, :266-272).
- **Revisor [L]:** «más de ~200 falla por progressive_disclosure aunque se haya pedido detalle» (critic:21, :42), frente
  a «la longitud la comprueba el backend» (:66).
- **Laboratorio [L]:** el aviso de longitud mide contra 200 con los marcadores sin expandir (StudioLabChecks.php:15). Sale
  en 22 de 25 casos.
- **La aritmética no cuadra [C].** Los tres planes expandidos ocupan 71 caracteres. La lista con «para quién es»,
  apertura y pregunta, que es lo que pide la propia nota (UltronRegenerationNotes.php:169), mide 225: no cabe ni en
  160 ni en 200. La lista real más corta del día midió 229.
- **Efecto [C].** Seis primeros borradores de un solo plan recibieron solo «NOMBRE DUPLICADO» y «si no caben, dos
  planes», nunca «falta la lista» (precedencia de `verify()`, UltronPlansOverview.php:371-379). Sus segundos borradores
  siguieron con UN plan.

### C3 · El modelo tiene que fabricar la parte que lleva el dinero
- Una lista válida exige al menos dos `PLAN_k` distintos, una vez cada uno, sin `PLAN_PRICE` ni `PLAN_NAME`, sin
  nombres ni cifras (UltronPlansOverview.php:345-383).
- Pero el modelo recibe los nombres dos veces (:247), la base le exige `{{PLAN_PRICE}}` (composer:51-52) y conviven dos
  sistemas de marcadores [L].
- Resultado [C]: 10 nombres escritos y 10 listas ausentes en los primeros borradores. Los dos respaldos que sobreviven a
  cualquier regla del servidor son `PLAN_PRICE` metido dentro de la lista.
- **Por qué es estructural:** son cinco restricciones duras sobre texto libre. El servidor puede verificarlas pero no
  producirlas.

### C4 · El revisor veta lo que el servidor ya dio por bueno y aprueba lo que rechaza
- **Sobre listas que el servidor aceptaba [C]:** 11 rechazos y ningún fallo grave.
  - Los 11 marcan naturalidad; 10 alegan mezcla de tú y usted, cuando el detector determinista encontró 0 marcas de
    tuteo en los 67 borradores.
  - 10 dicen «planes sin que la persona haya pedido todos» ante «¿Qué planes tienen…?».
- **Aprobaciones indebidas [C]:** tres borradores de un solo plan y uno con `PLAN_PRICE` de 365 caracteres.
- **Sus notas desmontan la lista [C]:** de 7 segundos borradores válidos que rechazó, 5 pasaron a UN plan en el tercero
  y acabaron en respaldo.
- **Por qué es estructural:**
  1. Su prompt atribuye precedencias opuestas (critic:9, :11, :21, :36, :42 y :61 frente a :66-67).
  2. No recibe `plans_overview` (StudioLabEngineFlow.php:154).
  3. Juzga lo que el servidor ya mide.
  4. Su rechazo blando es un veto absoluto: `isFail()` (CriticContract.php:92-97) lleva al respaldo
     (UltronCommitService.php:471-473) sin mirar el borrador.
  5. El respaldo es la lista fija (:2420-2423), que tiene los mismos «defectos».

### C5 · Recortes y respaldos injustificados son síntomas de C2 y C4
- **Los 4 recortes [C]:** el último borrador no era una lista, se midió contra 200 y se le quitó la pregunta
  (StudioLabEngineCheck.php:182-188 → UltronReplyFitter.php:366-374). Los cuatro acaban en respaldo, así que ese texto
  no sale nunca. Una lista nunca se recorta (UltronReplyFitter.php:190-193).
- **Los 4 respaldos injustificados [C]:** el último borrador era una lista de tres válida, sin códigos, con un rechazo
  blando del revisor. El respaldo sale por :471.
- **Agravante [L]:** el tercer borrador no pasa por `ai/check` (A43-3) y el commit solo recibe el último
  (StudioLabEngineFlow.php:614-622). Un segundo borrador bueno se pierde si el tercero empeora.
- **Reproducción determinista con los 20 recorridos grabados [C]:**

| Regla aplicada | Escritas por el modelo con lista válida | Respaldos | Recortes |
|---|---|---|---|
| Hoy | 9 de 20 (cuadra con la medición) | 11 | 4 |
| Un rechazo blando no veta una lista limpia | 13 de 20 | 7 | – |
| Además, sin tercer borrador tras un segundo limpio | 18 de 20 (máx. 308 caracteres) | 2, ambos justificados | 0 |

La combinada sale 5 de 5 en los tres casos. **El primer borrador sigue en 0 de 20: ninguna regla del servidor lo
cambia.**

## 2. Arquitectura propuesta: la lista es del servidor, la prosa es del modelo

**Opciones:**
- **A · Solo reglas del servidor (L2 a L4).** Unos 2-3 días, sin compilador nuevo ni republicación. Cumple tres
  umbrales por construcción y da 18 de 20 en la reproducción. El primer borrador queda como hoy.
- **B · A, más la lista compuesta por Laravel (L1) y un compilador 8 que solo describa ese contrato (L5).** Unos 5-8
  días, una versión nueva (v5) y UNA medición. Es la única opción que, sin tocar n8n ni la base firmada, le quita al
  modelo la tarea que falla en el primer borrador.
- **C · Salida estructurada del redactor en n8n.** Es la más fuerte para el primer borrador, pero rompe «Legacy byte a
  byte» salvo que lleve nodos aparte.

**Recomendación del arquitecto: B en dos puertas.** La puerta 1 es A, desplegable y medible sola; la puerta 2 añade L1 y
L5. Si la puerta 2 no llega a 12 de 20 al primer borrador, la siguiente palanca es C, por decisión del propietario, y no
otro texto de prompt.

**Las piezas:**
- **L1 · La lista la compone el servidor** (solo con compilador 8 o posterior). Dos formas válidas en un turno con
  lista y sin cobro:
  - **A:** la de hoy, verificada por `verify()`.
  - **B:** prosa sin marcadores. Laravel compone la lista de todos los planes ofrecidos, en orden y una vez cada uno, con
    el formato aprobado «Nombre ($precio COP)», donde el modelo escriba `{{LISTA_DE_PLANES}}` o antes de la pregunta
    final.
  - Una función pura, `UltronPlansOverview::compose()`, para `ai/check`, el commit y el laboratorio.
  - n8n no ve vocabulario nuevo.
- **L2 · Un solo tope por turno.** Un borrador con lista se mide contra 320, sin recorte; las notas usan el mismo tope.
  Si el borrador habla de un solo plan, la nota dice «falta la lista». Un borrador que se va a sustituir no pasa por el
  recorte.
- **L3 · Pistas coherentes.** Con lista ofrecida: `should_recommend_now=false`, `question_budget=0`, `may_ask=[]` y
  `suggested_question=null`. Lo hace el servidor, no el prompt (UltronDecideService.php:465;
  StudioLabEngineContext.php:182).
- **L4 · Veto acotado del revisor y «lista firme».**
  - En un turno de lista, un rechazo sin fallo grave sobre un borrador que el servidor aprueba no produce respaldo:
    sale el texto del modelo, anotado como `critic_advisory`.
  - `ai/check` responde `may_rewrite=false` (motivo `list_final`) a un borrador limpio, así que no se lanza el tercero.
    Sin tocar n8n.
- **L5 · Compilador 8 derivado del contrato:** un solo número de longitud, la forma B y, para el revisor, «la lista la
  pone el backend: juzga la prosa». Ninguna garantía depende de que el modelo obedezca.

**Quién decide qué:**
- **Laravel:** si es turno de lista, qué planes, el texto y la posición de la lista, el tope, si el borrador vale, si
  se reescribe y si el veredicto del revisor bloquea.
- **Estratega:** la intención, la fase y las herramientas.
- **Redactor:** toda la prosa y, si quiere, la lista.
- **Revisor:** bloquea con un fallo grave; lo demás es nota.

## 3. Pruebas deterministas antes de volver a gastar en el modelo
- **Paso 0 (tester):** convertir en fixture los 25 casos de hoy (`02b-casos-pt17-compilador-7.jsonl`) →
  `tests/fixtures/ultron-studio/pt17-borradores-reales-c7.json`.
- **Puerta 1** (en rojo hoy, en verde con L2 a L4):
  - `StudioLabEnginePt17C7ReplayTest`: 18 de 20 escritas por el modelo, respaldo solo en los dos casos justificados,
    0 recortes, 0 respaldos injustificados, máximo 320 y combinada 5 de 5. Con la fixture del compilador 6, 14.
  - `CriticListTurnVetoTest`, `UltronListTurnCapTest`, `UltronCheckListFinalTest` (más el comprobador de S2) y
    `StrategyHintsListTurnTest`, con paridad entre `decide` y el laboratorio.
- **Puerta 2:** `UltronPlansOverviewComposeTest` (propiedades), `UltronListTurnShapesTest` (los 67 borradores
  grabados) y `UltronPromptCompiler8Test`.
- **Siempre:** las pruebas de paridad, `legacy-c1.json` y `compile(base) === base`.
- **Qué se puede demostrar sin modelo:**
  - **por construcción:** longitud ≤ 320, 0 recortes y 0 respaldos injustificados;
  - **como cota con los borradores grabados:** 17 de 20 o más escritas por el modelo (18 en la reproducción);
  - **solo con la medición real:** 12 de 20 o más al primer borrador, precio escrito y marcador desconocido en 0, y
    ningún fallo grave.

## 4. Alcance, riesgos y esfuerzo
- **Ficheros:** de Marketing/Ultron, `UltronPlansOverview`, `UltronReplyFitter`, `UltronDraftDefects`,
  `UltronDraftCheck`, `UltronCommitService`, `CriticContract`, `UltronReplyOrigin`, `StrategyContract`,
  `UltronDecideService`, `UltronRegenerationNotes`, `UltronDraftPlaceholders` y `Prompts/UltronPromptCompiler`; de
  UltronStudio, `StudioLabEngineCheck`, `StudioLabEngineContext`, `StudioLabEngineFlow` y `StudioLabEngineCase`; y la
  enmienda A4-9 del contrato H5.
- **Lo que no cambia:** los umbrales, la base `n8n-29de5119`, Legacy (`3f6a5674…c902`), los nodos de n8n, qué planes
  se eligen, las guardas de dinero y de marcadores, tres borradores y 25 s, y la base de datos (sin migraciones).
- **Riesgos:**
  - R1 · El primer borrador sigue dependiendo del modelo.
  - R2 · El revisor ya no mejora la prosa de una lista limpia.
  - R3 · Si el revisor 1 rechaza un primer borrador limpio, todavía se escribe un segundo.
  - R4 · El revisor ve la ranura, no la lista.
  - R5 · `may_rewrite` cambia de significado dentro de `ultron-regen/1`.
- **Esfuerzo:** puerta 1, 2-3 días de agente; puerta 2, 3-5 días; más los pasos del propietario. El punto de no retorno
  es publicar la v5.

## 5. Hipótesis
- H1 · `should_recommend_now=true` en este escenario se dedujo del código, no se ejecutó.
- H2 · Que la forma B suba el primer borrador a 12 de 20: plausible, sin medir.
- H3 · La reproducción usa los textos de hoy; con el contrato nuevo el modelo escribirá otros.
- H4 · Las «dos preguntas» del revisor pueden venir de `questions_asked`, que no se graba.
- H5 · Que hoy no haya versión del Studio en vivo se leyó, no se consultó.

## 6. Preguntas para el propietario (sin respuesta; nada se implementa sin ellas)
- **P-1.** En el turno de lista, ¿solo un fallo grave del revisor o un defecto del servidor dan respaldo, y el revisor
  no puede pedir reescribir un borrador limpio? Toca su condición D1 («veto intacto»). Sin esto, «0 respaldos
  injustificados» no se puede garantizar.
- **P-2.** ¿Se cambia A43-5 («la lista la redacta el modelo») por «la compone Laravel y el modelo puede seguir
  escribiéndola»? ¿Solo nombre y precio, o una línea por plan sacada del CRM?
- **P-3.** ¿Se mide la puerta 1 sola (sin republicar; unos US$ 0,8) o se va directo a la v5?
