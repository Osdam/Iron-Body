# Revisión final independiente · PT-17b / compilador 6
Reviewer · 23-11-2026 · árbol `_worktrees/lote-2/Iron-Body`, rama `cierre/planes-c6`, HEAD `cabc4138`; todo el cambio en el ÍNDICE (`git diff --cached`: 54 ficheros, +3329/−985). Se juzga contra el contrato del propietario que pasó el lead (puntos 1 a 7).

## Veredicto
**APROBADO CON CONDICIONES**: hay un bloqueante (B1). Mientras siga abierto, la tarea no está terminada. Todo lo demás cumple el contrato y está probado, con mutaciones incluidas.

## Verificado (ejecutado, de uno en uno, `nice -n 10 php -d memory_limit=2G vendor/bin/phpunit --no-logging`)
| Fichero | Resultado |
|---|---|
| tests/Unit/Marketing/Ultron/UltronPlansListCapTest.php (nuevo) | OK 22 tests / 63 aserciones |
| tests/Unit/Marketing/Ultron/Prompts/UltronPromptCompiler6Test.php (nuevo) | OK 8 / 63 933 |
| tests/Feature/Marketing/UltronPlansListCapFlowTest.php (nuevo) | OK 7 / 54 |
| tests/Unit/UltronStudio/StudioLabEnginePlansListCapTest.php (nuevo) | OK 3 / 277 |
| tests/Feature/Marketing/UltronCheckEndpointTest.php (tocado) | OK 61 / 454 |
| tests/Feature/Marketing/UltronCheckCommitParityTest.php (tocado) | OK 47 / 319 |
| tests/Feature/Marketing/StudioLabEngineCheckParityTest.php (tocado) | OK 55 / 292 |
| tests/Feature/Marketing/UltronA4NotasDelServidorTest.php (tocado) | OK 6 / 111 |
| tests/Unit/Marketing/Ultron/Prompts/UltronPromptCompilerTest.php (doradas) | OK 59 / 18 880 |
| tests/Unit/Marketing/Ultron/Prompts/UltronPromptEnginePatchTest.php | OK 6 / 16 199 |
| UltronA4LongitudYPreciosTest / UltronA4RegistroYPanoramaTest / UltronA4ListaDelModeloTest (instantáneas de Legacy y de la lista, SIN tocar) | OK 101/1175 · 125/1512 · 41/390 |
| tests/Feature/UltronStudio/OutreachIsolationTest.php | 1 fallo, el ESPERADO: la puerta de diff nombra exactamente los 6 ficheros de `app/` que cede A46-10 |
| `verificar-flujo.cjs` S1 y `--rev=S2` (solo lectura) | OK 121 y OK 226 |

Sondas propias (scripts en mi scratchpad, sin tocar el árbol): `probe320.php` (rolesFor + plansListCap con 160/200/320/480), `textos*.php` (los textos del motor frente a §B.3 y al diseño).
Estado final del árbol: `git status --porcelain | grep -v png | wc -l` = 54 antes y después; `git diff --stat` vacío; HEAD `cabc4138`; stash sin tocar.

## Bloqueantes
1. **`backend/app/Services/Marketing/Ultron/UltronReplyFitter.php:161-166` (junto con `UltronPromptOffer.php:204-207`, `StudioPromptBundle.php:309-311` y `UltronCommitService.php:5559-5567`): la fila «320 → 320» del contrato no se cumple en el flujo real, y el revisor queda exento de juzgar una longitud que nadie mide.**
   - **Causa.** `decide` (y `rolesFor()` en el laboratorio) solo firma `sp.n` si el tope publicado es distinto del de la línea base (`BASELINE[maxChars]` = 320). `plansListCap()` exige `cap($sp['n'])` y devuelve null sin él. El commit tampoco mide nada con `turno.tope` null.
   - **Ejecutado** (`probe320.php`, «profesional» + tope 320):
     - `sp` = `{"m":"studio","t":"profesional","o":1,"k":6}`, sin `n`, y `plansListCap(...)` da `NULL`;
     - pero al redactor se le dice «no pasa de 320 caracteres… unas 35 palabras»;
     - y el revisor recibe `T_PLANS_CRITIC_CHECKED` («la longitud ya la comprueba el backend… no falles») y «su longitud, que el backend mide».
   - **Escenario de fallo.** Se publica una versión «profesional · 320». Alguien pide los planes y el modelo escribe una lista de 450 caracteres con `{{PLAN_1..3}}`:
     - el revisor no puede fallarla por longitud;
     - `ai/check` no da `length_over_cap` (tope null);
     - el commit no mide (`if ($turno['tope'] !== null)`, :1680);
     - resultado: salen 450 caracteres. El contrato dice que el tope es 320. Con el compilador 5 al menos quedaba la regla de ~900 del revisor (`critic.txt:40`), y ahora tampoco.
   - **Prueba que no prueba.** En `UltronPlansListCapTest::topes()`, la fila «320 → 320» usa un `sp` con `n` = 320 que `decide` nunca firma. El caso real (sin `n`) está fijado a null en `fueraDeLaRegla()` («sin tope firmado (320 en la línea base)»). Es decir, la suite afirma lo contrario del contrato para el único token alcanzable.
   - **Corrección (dos salidas; la elige el lead con el propietario):**
     - (a) con `sp.m` = studio y `sp.k` ≥ 6 sin `n`, tratar el tope como `BASELINE[maxChars]` en `plansListCap()`, y dejar que el paso de longitud del commit (:1680) y `antesDeEnviar()` (:5683) corran cuando `$topeDeLista !== null` aunque `turno.tope` sea null. Haría falta una prueba de flujo con una versión publicada a 320 (decide → check → commit).
     - (b) que el propietario acepte por escrito que «320 publicado = sin medir». Entonces hay que quitar o renombrar la fila 320 → 320 y decirlo en A46-4. Ojo: con (b), lo que afirma el texto del revisor es falso para esa configuración.
   - **Asignado a:** backend (y decisión del propietario a través del lead).

## No bloqueantes
- N1 · `UltronCommitService.php:690` frente a :1102-1111 y :5211. «Es una lista» se decide sobre el borrador SIN expandir, no sobre el texto que sale. Si antes del paso de longitud un guard pone un texto del servidor (`ultimoRecurso` por repetición o reventa, o `sinExcusasDePrecio` vacío), ese texto se mediría contra 320. Hoy no se puede observar: todas las variantes de `lastResorts()` miden < 160 (`SalesConversationReplyService.php:455-512`). Sugerencia: anular `$topeDeLista` cuando `$replyFinal` deja de ser la lista, igual que ya se hace en `antesDeEnviar()` con la fuga de marcador.
- N2 · Interpretación de «marcadores válidos». Cuentan como válidos los marcadores distintos y dentro de rango, aunque la lista sea inválida (`mixed`, `name_written`, `not_sellable`); p. ej. `UltronCheckEndpointTest` 'mezcla' → «quedan 179 de 250». El commit la sustituye igual. Está documentado en el anexo; lo valida el lead.
- N3 · Cifras contradictorias en la reescritura de una lista `missing` (0 o 1 marcador). La nota del servidor usa el tope publicado («quedan 89 de 160», `UltronDraftDefects.php:98-115`) y la guía del redactor dice ≤ 320 / 35 palabras. Es más restrictivo, no incumple nada, pero resta para que salga «a la primera» en el reintento.
- N4 · 13.ter (`UltronCommitService.php:2030-2035`): la frase que retoma la visita se mide con el tope publicado. Una lista de 200 a 320 nunca la lleva. Es conservador; solo lo dejo anotado.
- N5 · La exención de registro del revisor descansa en la lista cerrada de `UltronRegisterDetector`. Un tuteo fuera de esa lista en la parte «combinada» de una respuesta con lista pasaría el revisor y Laravel. Lo aceptó el propietario (A.2); queda como riesgo residual.
- N6 · La guía del redactor (con «320») va al final de TODO redactor del Studio. Puede filtrarse a turnos de precio de un plan, sin lista (diseño §6.2). Laravel lo para (200: `length_over_cap` o recorte), pero hay que vigilarlo en el laboratorio.
- N7 · En Legacy, `studio_prompts.compiler` pasa de 5 a 6 en la respuesta de `decide`. Pasa en cada subida de compilador; los flujos de n8n no leen `.compiler` (lo comprobé con grep en flujo-s1/s2). Solo informativo.
- N8 · Pruebas: no hay prueba de flujo (commit) para un borrador de un solo marcador ni para un turno de cobro con lista; la mutación M3 sobrevive a la prueba de flujo y solo la mata la unitaria. Es menor, porque el commit sustituye esa lista igual.

## Mutaciones (un fichero cada vez, con copia previa; sha256 restaurado y comprobado en las 7)
| # | Fichero | Mutación | Resultado |
|---|---|---|---|
| M1 | UltronReplyFitter | sin la condición `sp.m` = studio | MUERTA: unitaria, 2 fallos («Legacy con un sp de más», «sin modo»). La de flujo sigue en verde (en el flujo real Legacy nunca lleva `k`: es defensa en profundidad) |
| M2 | UltronReplyFitter | sin el sello `sp.k` ≥ 6 | MUERTA: unitaria, 4 fallos; flujo, 2 (ai/check y commit con el sello del 5) |
| M3 | UltronReplyFitter | basta 1 marcador | MUERTA: unitaria, 5 fallos; flujo en verde (ver N8) |
| M4 | UltronPromptCompiler | `PLANS_LIST_MIN_CHARS` de 320 a 300 | MUERTA: unitaria, 3 fallos; Compiler6Test, 4 |
| M5 | UltronReplyFitter | `plansListDraft()` vuelve a quitar la pregunta | MUERTA: unitaria, 1; flujo, 1 (la de 332) |
| M6 | UltronCommitService | el commit mide con `draft(tope publicado)` | MUERTA: flujo, 2 (303 entera; sello del 5) |
| M7 | UltronPromptOffer | `decide` deja de firmar `sp.k` | MUERTA: flujo, 4 fallos + 1 error |

## Contrato, punto por punto
1. Tope de lista: se cumple en 160, 200 y 480. En 320 NO (B1).
2. Se mide sobre el texto expandido: sí, en las tres sedes (`of()`, el commit sobre `$replyFinal` tras `listaDelModelo()` y `predict()`).
3. Sin recortar la pregunta:
   - por encima del tope de lista, en `ai/check` sale `length_over_cap` con la nota de N = 320 y M = 250;
   - en el commit, se descarta con `policy_length_exceeded`, sale el respaldo de precios de hoy y la metadata lleva `list_cap`;
   - `MAX_DRAFTS` y el recorrido del flujo no cambian (el diff de `StudioLabEngineFlow` es solo `COMPILER`; el de `UltronDraftCheck`, una línea).
4. Solo Studio + compilador 6. Sin `m` = studio, `of()` y `ofPolicy()` devuelven [] y el commit no tiene lista. Sin `k`, todo igual que hoy (M2 y la prueba con el token re-firmado). Las instantáneas de Legacy no tocadas siguen en verde.
5. Libertad conversacional:
   - la guía no lleva frase modelo ni cierre fijo; lo prueba N5 en toda la rejilla, y comprobé el texto frente a §B.3 byte a byte, normalizando `<L>` y `<W>`;
   - el texto pide responder también la consulta combinada;
   - nada de nombres ni cifras a mano.
6. Revisor:
   - solo inserciones al final; N1 prueba que lo gobernado más las dos líneas es exactamente el prompt, con las líneas de HARD_FAIL y «FALLA TAMBIEN» intactas;
   - las exenciones solo aplican con `PLAN_1..3`, y en un turno sin lista eso es `no_list` o un 422 (lab L3);
   - `T_PLANS_CRITIC` es el de §2 al byte, y `T_PLANS_CRITIC_CHECKED` el de §B.3.
7. No se toca:
   - n8n: solo `_generado` y las fixtures, y los dos comprobadores dan OK;
   - ni BD ni migraciones;
   - la respuesta de `decide` a n8n conserva sus claves (lo prueba la de flujo);
   - `sp.k` va dentro del token firmado con HMAC (`UltronDecideToken.php:202`, `app.key`): quien llama no puede falsificarlo.

## Seguridad (lo que miré; no sustituye la pasada de `security`)
- Al modelo no le llega ningún dato nuevo: `<L>` y `<W>` se calculan del tope gobernado, que ya conocía por `T_MAX_COMPOSER`.
- El precio sigue saliendo solo del servidor (`verify()` y el validador, sin cambios).
- Las exenciones del revisor no producen salida en un turno sin lista.

## No pude verificar
- La batería completa (la pasa el lead).
- Los generadores de Node que escriben las doradas (`derivar-compile-cases.cjs`, `ultron:prompts-n8n`): no los ejecuté porque escriben ficheros. La paridad PHP/Node solo la comprobé de forma indirecta, por `UltronPromptCompilerTest` en verde.
- La conducta del modelo con la guía nueva (laboratorio, red, producción): fuera de alcance.
- Que `labGate` acepte la v4 con `motor-S2-c6-…` sin crear una v5 (la H del diseño §8).

---

## Revisión del delta de B1 (23-11-2026, segunda y última ronda)
**VEREDICTO DEFINITIVO: APROBADO.** B1 queda cerrado en el flujo real y no hay bloqueantes abiertos.

**Qué cambió** (índice: 54 ficheros, +3568/−992; en `app/` solo cambian `UltronReplyFitter.php` y `UltronCommitService.php`):
- `plansListCap()`: sin `n`, el tope es `BASELINE[maxChars]` (320); con un `n` presente pero inválido, null.
- En el commit:
  - (1) el paso de longitud corre con tope publicado O con tope de lista (:1684);
  - (2) `antesDeEnviar()` solo se salta el control si no hay tope ni `list_cap` (:5697), y el control usa `$topeDelTexto ?? $tope`;
  - (3) 13.ter usa `$turno['tope'] ?? $topeDelTexto` (:2044); `$topeDelTexto` se calcula ahora antes de 13.ter, lo que da lo mismo porque 13.quater solo puede pasar la acción de 'fit' a 'trimmed', y las dos están en el conjunto;
  - (4) el acta tras un descarte por longitud (:1989).

**1. ¿Queda cerrado B1?** Sí:
- `decide` con «profesional · 320» firma el `sp` sin `n` y con `k` = 6;
- `ai/check`: la lista de 310 pasa y la de 450 da `length_over_cap` con «el limite publicado es 320»;
- commit: la de 310 sale entera, con la traza `cap` null y `list_cap` 320; la de 450 da `policy_length_exceeded`, sale el respaldo y la traza lleva `list_cap` 320;
- laboratorio: L4 da lo mismo;
- la fila «320 → 320» de la unitaria usa ahora el `sp` real, sin `n`.

**2. Turnos sin lista, Legacy y sello del 5.** Los cuatro cambios dependen de `$topeDeLista`, y ese valor es null en los tres casos:
- Legacy: `$listaOfrecida` = [] y `m` ≠ studio;
- sello del 5: sin `k`;
- sin lista, o con menos de dos marcadores: null.

Con `$topeDeLista` null:
- (1) y (4) se reducen a la condición anterior;
- (3) se queda en `$turno['tope']`, como antes;
- (2) no lleva `list_cap`, así que el retorno temprano y `fits(..., $tope)` son los de antes.

El ayudante de paridad (`list_cap ?? cap ?? null`) es equivalente al anterior en los turnos sin lista. Las instantáneas de Legacy, sin tocar, siguen en verde.

**3. ¿Un turno sin lista con el tope de base sigue sin medirse?** Sí:
- `test_con_320_un_turno_sin_lista_de_450_va_como_hoy`: sale entero, sin `length` en la fila, sin violación, y igual con el sello del 6 que con el del 5;
- L4 en el laboratorio: `cap` null y sin `length_over_cap`;
- la unitaria: «línea base: sin lista» y «un marcador» dan null.

**Ejecutado** (de uno en uno, todo en verde):

| Prueba | Tests / aserciones |
|---|---|
| UltronPlansListCapTest | 27 / 76 |
| UltronPlansListCapFlowTest | 11 / 98 |
| StudioLabEnginePlansListCapTest | 4 / 288 |
| UltronCheckCommitParityTest | 47 / 319 |
| StudioLabEngineCheckParityTest | 55 / 292 |
| UltronA4LongitudYPreciosTest | 101 / 1175 |
| UltronA4RegistroYPanoramaTest | 125 / 1512 |
| UltronA4ListaDelModeloTest | 41 / 390 |
| UltronA4NotasDelServidorTest | 6 / 111 |
| UltronCheckEndpointTest | 61 / 454 |

**Mutaciones del delta** (un fichero cada vez; el sha256 volvió al original en las 5):

| # | Mutación | Resultado |
|---|---|---|
| MB1 | sin `n` → null | MUERTA: unitaria, 2 fallos; flujo, 2 fallos + 1 error |
| MB2 | el paso de longitud, solo con tope publicado | MUERTA: flujo, 1 fallo + 1 error |
| MB3 | `antesDeEnviar` vuelve a salir sin tope | MUERTA: flujo, 2 errores |
| MB4 | 13.ter, solo con el tope publicado | MUERTA: la prueba de la visita |
| MB5 | el acta, solo con el tope publicado | **SOBREVIVE**: el cambio (4) no tiene prueba |

**No bloqueantes nuevos:**
- D1 · `UltronCommitService.php:1989`: el cambio (4) (el acta tras un descarte por longitud con el tope de la base) no tiene prueba; MB5 sobrevive. Solo afecta a listas de la base que pasan de 320 en un turno con una cortesía registrada. Falta una prueba de flujo.
- D2 · 13.ter es asimétrico. Con un tope publicado de 160 o 200, la frase que retoma la visita se mide contra el publicado (sigue N4); con la base, contra 320. Es conservador y no incumple el contrato.

Siguen valiendo N1–N8 de la primera ronda.

**Estado del árbol:** 54 entradas sin png antes y después, `git diff --stat` vacío, HEAD `cabc4138`.

**No verificado:** la batería completa (la pasa el lead), los generadores de Node, y el laboratorio y el modelo.
