# Revisión independiente · Compilador 7 (PT-17c, Enmienda A4-7)

- Árbol: `_worktrees/lote-2/Iron-Body`, rama `cierre/planes-c7`, HEAD `5f4a44a4` (compilador 6, producción). Cambio entero en el ÍNDICE (38 ficheros), árbol de trabajo = índice (`git diff` vacío).
- Revisor: sin red, sin modelos, sin laboratorio, sin producción. Ni commit, ni push, ni stash.
- Fecha: 2026-11-23.

## Veredicto

**APROBADO CON CONDICIONES.** No hay bloqueantes. El código cumple el encargo: solo cambia el papel del estratega, los valores que prescribe caben en todos los contratos y nada del servidor los penaliza. Las condiciones no son defectos del código, son del proceso:

1. **El texto literal tiene que aprobarlo el propietario.** `STUDIO_MOTORES_PLAN.md` §B.3 «Compilador 7» dice que el texto literal está pendiente de su visto bueno. El encargo está aprobado; el texto, todavía no.
2. **La v4 del canario caerá a Legacy al desplegar.** Ahora está firmada con el 6 (`962902ab…73a4`). Al desplegar el 7 cae a Legacy (`compiler_changed`) hasta que se publique una versión firmada con el 7 (A47-6). Hay que aceptar esa ventana a sabiendas.
3. **No publicar sin medir.** Antes de publicar, hay que medir en el laboratorio frente al motor (A47-9). Ver §F: la evidencia del 6 indica que la mayor parte de los rechazos del revisor no vienen de la estrategia.

## Verificado (ejecutado de verdad)

| Qué | Resultado |
|---|---|
| Compilé los 5 papeles con el compilador 6 (la copia de HEAD, cargada con un autoloader aparte) y con el 7 (índice), para la v4 (`profesional · 200`) y para la línea base | v4: **solo cambia `strategist`**. `composer`, `critic`, `composer_retry` y `critic_retry` son idénticos byte a byte (sha256 65b54d71…, f4f041d3…, db1ba6bc…, 9508e42e…). Línea base: los 5 papeles idénticos; huella Legacy `3f6a5674…c902` igual con el 6 y con el 7 (= `UltronPromptBase::LEGACY_BUNDLE_HASH`) |
| `diff` del estratega compilado, 6 frente a 7 | Una sola línea distinta (l.19, la de la lista tras `QUE PLAN SE COTIZA`) |
| Huella de la v4 | **c7: `c3c302d6ad7ace34b6926ca3223cbc8f27ea7cdc1e99f4626051f02f9fee6646`, 122 576 B, 25 parches**. c6: `962902ab…73a4`, 122 167 B, que es exactamente el `bundleHash` de las 25 ejecuciones de `acept-datos.jsonl` (así sé que reproduje bien el 6) |
| Rejilla de 306 casos (`compile-cases.json`, HEAD frente al índice), recalculada en Python | Solo difiere `strategist`, en 305 casos. `invalid` es igual. Único texto distinto: `engine.plansOverview.strategist`. La huella de los otros cuatro papeles (`5e033ab0…6fd9`) sale igual de HEAD y del índice, y coincide con la constante de N9 |
| Generador de Node, independiente del PHP (`derivar-compile-cases.cjs --comprobar`) | OK: 306 casos, 30 inválidos, Legacy 3f6a5674…. Además exige que el texto esté literal en §B.3 «Compilador 7» |
| Texto nuevo (`UltronPromptCompiler.php:470`) | 1 193 B (tope `MAX_PATCH_BYTES` 1 200), ASCII imprimible, sin llaves, única cifra «160». No contiene ningún ancla (N3/N4 en verde) |
| Fixture `pt17c-borradores-reales-c6.json` frente a `acept-datos.jsonl` | 0 diferencias de texto (25 primeros borradores, 14 finales del modelo, 5 segundos de la combinada); `labChars`, `labCap`, códigos y veredicto del revisor coinciden. Los 14 `finalModel` tienen todos `origin=model` |
| PHPUnit, **de uno en uno**, 23 ficheros | **1 167 pruebas, 1 fallo, el esperado.** El detalle, abajo |
| Árbol al final | Idéntico: mismo sha256 de `status --porcelain -uall`, de `diff --cached --binary`, de `diff --binary` y de `stash list` antes y después |

PHPUnit (`nice -n 10 php -d memory_limit=2G vendor/bin/phpunit --no-logging <fichero>`):

- UltronPromptCompiler7Test 12/12 (160 412 aserciones) · UltronPt17cEstrategiaDeListaFlowTest 3/3 (99) · StudioLabEnginePt17cBorradoresRealesTest 4/4 (428)
- UltronPromptCompileCasesTest 647/647 · UltronPromptCompilerTest 59/59 · UltronPromptEnginePatchTest 6/6 · UltronPromptCompilerPhrasesTest 61/61 · UltronPublishedConfigPhrasesTest 25/25 · UltronPromptOfferEngineTest 5/5
- UltronPromptsN8nS2CommandTest 23/23 · UltronPromptsN8nCommandTest 8/8 · StudioLabEngineFlowParityTest 46/46 · UltronCatalogStaticGuardsTest 3/3
- StudioPromptDeclarationTest 64/64 · ExportStudioFixturesCommandTest 3/3 · UltronStudioPublicationPromptsTest 11/11 · UltronStudioPublicationRulePhrasesTest 15/15
- UltronDecidePromptsTest 138/138 · UltronPlansListCapFlowTest 11/11 · UltronPromptsTraceCommandTest 5/5 · UltronStudioLabEngineInvariantsTest 9/9 · UltronStudioStatusCatalogTest 4/4
- OutreachIsolationTest 4/5. Falla `test_la_puerta_de_diff…` y nombra **solo** `backend/app/Services/Marketing/Ultron/Prompts/UltronPromptCompiler.php`. Es el fallo esperado (A47-8).
- No ejecuté la batería completa (la pasa el lead).

## A · ¿Solo cambia el papel del estratega?

Sí. Lo comprobé compilando yo mismo (sección anterior). Lo que cambia en `backend/app`:

- `UltronPromptCompiler.php`: el texto `T_PLANS_STRATEGIST` (l.470), `VERSION = 7` (l.213) y comentarios.
- `StudioLabEngineFlow.php`: `COMPILER = 7` (l.59) y un comentario. Esto hace que `prompt_version` pase a `motor-S2-c7-2026-11-22.1`.

En `n8n/` solo cambian `_generado.compiler`, `huellas.json`, `LEEME.md` y los fixtures `decide-*.json` (texto compilado y huella). Ningún nodo, así que la huella de los nodos no se mueve. Sin migraciones, sin Studio/CRM y sin lógica de servidor.

## B · Los valores que prescribe el texto frente a los contratos

| Valor | Dónde se valida | Resultado |
|---|---|---|
| `next_best_action answer` | Esquema del nodo Strategist (`flujo-s2.json`, `StudioLabEngineFlow::SCHEMA_STRATEGY`): `{"type":"string"}`, sin enum. Commit: `UltronController.php:181`, `max:60`. Validar Estrategia: solo reescribe `ask_discovery` (hot lead) y `recommend_plan` (do_not_sell). El commit solo lo persiste (`UltronCommitService.php:3134`); nadie decide nada con él (lo busqué en `app/` y en los nodos de n8n) | Válido |
| `answer` ∈ `allowed_next_actions` | `CommercialTurnPolicy.php:545-549`: siempre está, salvo en recepción (`greet`, `welcome`, `open_question`) y en memoria. `pideElPanorama()` excluye recepción, memoria y `goal_takes_turn`, así que **todo turno con lista trae `answer`**. `recommend_plan` NO está en el primer `general_info` (y ahí `forbidden_actions` lleva `plan_recommendation`): el 6 iba contra la política en esos turnos. N10 lo prueba con las 4 intenciones × 6 textos | Válido. Corrige una contradicción real del 6 |
| `conversation_goal recommend`, `recommendation_goal compare_plans` | `StrategyContract::CONVERSATION_GOALS` / `RECOMMENDATION_GOALS`, enums del esquema del nodo, `UltronController` (`Rule::in`) | Válidos, igual que en el 6 |
| `information_needed []` | `ASKABLE`, `max:6` | Válido |
| `recommended_plan_id` nunca null | `['integer','null']` en el nodo, `nullable integer min:1` en el commit. Igual que en el 6 | Sin cambio de semántica |
| `response_goal` < 160 caracteres | Validar Estrategia corta a 160 y el commit valida `max:160` (`UltronController.php:236`). `fromProposal()` solo enmascara números largos y precios | Válido |

**¿Puede el commit penalizar una lista con esta estrategia?** No. `violations()` (`CommercialTurnPolicy.php:658-760`) mira el texto frente a `required_plan_id` / `forbidden_plan_ids` de la POLÍTICA, no la estrategia. Con la lista válida, el plan propuesto no toca el texto, porque los marcadores ya están expandidos antes de `resolvePlan()`. `recommended_plan_id` es igual que con el 6, así que las ramas de «la política pisa el plan» y de realineación se comportan igual. Lo comprueba de punta a punta `UltronPt17cEstrategiaDeListaFlowTest`: sin `policy_violations`, la lista válida y la estrategia guardada tal cual, con `recommended_plan_id` 3 y 8.

**¿Puede empeorar los turnos sin `plans_overview`?** Viendo el código, no. Todo el texto está bajo «si … plans_overview trae planes … Si plans_overview no viene, nada de esto aplica», la misma guarda que en el 6. La anulación de «la lista de next_best_action» de la base (`strategist.txt:92`, donde no figura `answer`) dice expresamente «En ese turno». El único riesgo es que el modelo arrastre `answer` a otros turnos, y eso es inocuo: nada decide con ese valor. Solo se puede medir. Coste: +409 B de prompt en el estratega de todo paquete no base.

**Señales contradictorias que quedan.** No las meto en el código como defecto; las anoto como hipótesis a medir:

- `conversation_goal recommend` junto a «no recomienda un solo plan». No hay un valor mejor en el enum (`understand` es descubrir).
- `recommended_plan_id` «nunca null». Con la regla de abajo («el PRIMERO de active_plans») puede ser un plan que NO está en `po`. El texto lo rebaja con «no es un plan que destacar». Viene del 6, no es nuevo.

## C · Frases fijas y convención

- No hay frases fijas ni respuestas predefinidas. `response_goal` se describe («con tus palabras… se presentan… se contesta… cabe una pregunta»), no se dicta. N11 lo cubre en toda la rejilla: sin comillas, sin «?», sin piezas de plantilla.
- Convención: ASCII, sin llaves, una línea, ≤ 1 200 B (1 193), no contiene ningún ancla, la única cifra es 160 (no del catálogo). Sigue en su ancla `QUE PLAN SE COTIZA`, con la misma operación y el mismo orden (N1, EnginePatch).

## D · Mutaciones

Un fichero cada vez, con copia previa y restauración verificada por sha256. Las 6 restauradas «OK».

| # | Mutación | Qué cae |
|---|---|---|
| M1 | `UltronPromptCompiler.php`: `next_best_action answer (de allowed_next_actions)` → `recommend_plan` | Compiler7Test N1, N4, N9 (3 fallos) · Pt17cEstrategiaDeListaFlowTest `test_decide…` |
| M2 | `UltronPromptCompiler.php`: se quita la frase «PLAN_k es la posicion k…» | Compiler7Test N1, N4, N9 · EnginePatchTest (3 fallos) |
| M3 | `CommercialTurnPolicy.php:546`: se quita `answer` de la política del primer `general_info` (mutación de servidor, semántica) | Compiler7Test **N10**. El FlowTest **no** cae (solo usa turnos `pricing_question`) |
| M4 | `UltronReplyFitter.php:49`: `PLANS_LIST_SINCE_COMPILER` 6 → 8 (la regla «tope de lista» dejaría de valer con el 7) | BorradoresReales R1, R2, R3 · FlowTest, los 2 de commit |
| M5 | Fixture `pt17c-borradores-reales-c6.json`: se añade `length_over_cap` a los códigos de 39/178/E-004 | BorradoresReales R2 (los códigos se calculan, no se copian) |
| M6 | `UltronPromptCompiler.php`: un cambio mínimo en el texto del **revisor** («si reply_draft» → «si el reply_draft») | Compiler7Test N1, N3, N4 y **N9** (la guarda «redactores y revisores byte a byte del 6» funciona) |

Las aserciones semánticas de N10/N11/N12 recaen sobre la COPIA a mano del texto que hay en la prueba. Que esa copia sea el texto del compilador lo atan N1, N4 y N9 (igualdad exacta). Es el diseño «copiado a mano» del proyecto: sirve, pero conviene saberlo. Con M1, N10 no cae; cae N1.

## E · Alcance

- Dentro del encargo. Todas las pruebas que solo fijan versión o huella cambian SOLO eso: 6→7, `962902ab`→`c3c302d6`, bytes +409, `motor-S2-c7`. Lo revisé con `--word-diff`; en `publication-cases-v2.json` solo cambian huellas (comprobado enmascarando los sha256).
- Además se añaden aserciones coherentes con el encargo: lo firmado con el 6 cae a `compiler_changed` o `bundle_mismatch`, y `assertNotSame` frente a las huellas del 6.
- Nada fuera del encargo, salvo un espacio perdido en `parches-m1.cjs` (`for (const f of FORMULAS)if (`), sin efecto.

## F · Lo que este cambio NO puede garantizar (límite honesto)

1. Que el estratega, el redactor y el revisor obedezcan. Ninguna prueba unitaria lo dice; solo el laboratorio frente al motor.
2. **Los datos del 6 apuntan a que la estrategia no es la causa principal de los rechazos del revisor.** Reclasifiqué los 15 rechazos del revisor a borradores con lista (≥2 marcadores) que el servidor daba por buenos (`acept-datos.jsonl`):
   - `progressive_disclosure` en 15/15 y `naturalness` en 14/15. En 13/15 la nota dice que «presenta tres planes sin que la persona haya pedido todos». En 13/15 cita el registro (usted/tuteo/«formal»).
   - Solo 2/15 citan la estrategia, y 0/15 citan PLAN_3. (Las notas que leían PLAN_3 como «el plan 3» están en los respaldos, no aquí.)
   - Son conductas que el texto del revisor del 6 ya declara como NO defecto para la lista, y el revisor sigue sin recibir `plans_overview` (`StudioLabEngineFlow::CRITIC_POLICY_KEYS`, l.154). El 7 no toca nada de eso, por encargo.
   - Consecuencia: el 7 es seguro y quita una contradicción real, pero puede no mover lo suficiente la tasa de rechazos. Si la medición no supera los umbrales, el siguiente paso apunta al revisor (su entrada o su texto), y eso es decisión del propietario / **architect**.
3. Las pruebas nuevas de servidor (BorradoresReales R1–R4 y el FlowTest de commit) pasarían igual con la estrategia del 6, porque el servidor no cambia y `next_best_action` solo se persiste. Prueban compatibilidad y que el servidor no castiga lo que no debe (lo que pedía el punto 6 del encargo). No prueban que el 7 mejore nada. Sus docblocks lo dicen.

## Hallazgos

### Bloqueantes
Ninguno.

### No bloqueantes
1. **Cliente (`do_not_sell`) en un turno con lista: Validar Estrategia ya no corrige.** `StudioLabEngineFlow.php:476` y el nodo de n8n solo corrigen `recommend_plan`. Con el 7 (`answer`), a un socio en un turno con lista la estrategia se queda en `recommend` / `compare_plans`; con el 6 se reescribía a `check_in` / `none`. El efecto en la salida parece mínimo: la lista la decide el servidor (`pideElPanorama()` no mira `do_not_sell`), y el `customer_fit` del revisor se basa en `strategy_hints.renewal_plan_id`, no en las etiquetas. N10 (`UltronPromptCompiler7Test.php:787`) lo documenta como deliberado. Que el propietario lo sepa. Si no quiere listas a socios, la decisión es de servidor y queda fuera de este encargo.
2. **El FlowTest no cubre el primer `general_info`**, que es justo donde el 6 chocaba con la política. Solo lo cubre N10 (lo demostró M3). Es suficiente, pero esa cobertura está en una sola prueba.
3. **Ambigüedad menor en `response_goal`.** «sin cifras» junto a «cada uno con su marcador» (y `PLAN_1` lleva un dígito). Inocua: nada rechaza ese dígito en `response_goal`.
4. **Quedan 7 B de margen** frente a `MAX_PATCH_BYTES` (1 193/1 200). Si el propietario retoca el literal (condición 1), casi seguro habrá que recortar. Además el texto vive literal en el compilador, en tres constantes de prueba, en `parches-m1.cjs`, en §B.3, en el contrato H5 y en los fixtures.
5. Tensión que ya traía el 6: «recommended_plan_id nunca null» frente a `strategist.txt:61` (`do_not_sell`: solo si pregunta por otro plan o hay renovación). No es nueva.

## Lo que NO pude verificar

- El comportamiento del modelo: sin red, sin modelos, sin laboratorio.
- La batería completa (la pasa el lead).
- El flujo de n8n de producción (29de5119) en ejecución. Solo leí las copias del repositorio (`flujo-s2.json`; el S1 tiene el mismo código de Validar Estrategia, comprobado con grep).
- El catálogo de producción (los beneficios del fixture salen de `PlansSeeder`, como dice la nota).
- Si el propietario ya dio el visto bueno al texto literal: el plan dice que está pendiente.
