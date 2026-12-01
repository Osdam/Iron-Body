# Revisión independiente de la unidad 7 corregida (Enmienda A4-8) · commit `7c273c69`

**Fecha:** 23-11-2026 (19:41, hora de Bogotá). **Autor:** `reviewer` (agente independiente; no implementó ni corrigió nada). **Encargo del lead:** revisar el commit `7c273c69` de la rama local `despliegue/u7-pt15` frente a su padre `c4459afb` y frente a producción (`1a64ed08`). El informe va tal cual lo entregó.

**Nota del lead (después del informe):** I-1 y M-1 se corrigieron en el commit siguiente de la misma rama; O-2 y O-4 quedan escritos en la fila A48-10 del contrato del H5.

## Veredicto

**APROBADO CON CONDICIONES.** El commit aplica bien la corrección aprobada (A, B y C, más la apertura con «¿», que está declarada). Conserva lo que C-1 corrige a propósito, no afloja ninguna prueba y Legacy sigue byte a byte. Pero su documentación dice que «lista + otra pregunta» se comporta igual que en producción, y no es así en todas las formas. La condición: antes de desplegar, el lead o el propietario decide qué hacer con el caso del salto de línea (I-1) y se corrigen los comentarios que prometen de más (M-1).

## Bloqueantes

Ninguno.

## Importantes

**I-1 · `backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php:198-199` (`COLA_DEL_PANORAMA`): un salto de línea sin puntuación no cuenta como fin de frase.** Producción da la lista y el commit no, en mensajes que no son de ninguna categoría que C-1 corrija a propósito. La comparación es directa sobre `pideElPanorama`, y por `decide` en las 4 intenciones del panorama:

| Mensaje | Producción `1a64ed08` | Commit `7c273c69` |
|---|---|---|
| `"Que planes tienen\nabren los domingos"` | sí (4/4) | no (0/4) |
| `"Hola buenas\nQue planes tienen\nEs que quiero empezar ya"` | sí | no |
| `"Que planes tienen 🙏🏻 abren domingos?"` (emoji como separador) | sí | no |

- **Origen:** ya estaba en `c4459afb` (C-1). Este commit no lo introduce.
- **Por qué importa:**
  - Contradice lo que se escribió para que se aprobara la corrección: la propuesta (§6) dice «hace con lista + otra pregunta lo mismo que producción hoy». El contrato (A48-7) dice «lo único en que la enmienda difiere de producción es lo que la A4-6 corrige a propósito», y eso solo vale dentro del corpus de pruebas.
  - Sin lista, el turno vuelve al fallo H4-10 (un solo plan a quien pidió todos), y en una forma corriente de escribir por WhatsApp.
- **Corrección sugerida (si el propietario la quiere; va más allá del retoque A aprobado):** terminar la cola en `(?:[.!?\n]|$)`. La probé en una copia fuera del repo sobre 276 mensajes (las 176 frases únicas de la prueba unitaria más los míos): solo cambian los dos casos con salto de línea, y ningún caso de C-1. La forma con emoji necesitaría otra regla. Si se acepta tal cual, hay que documentarlo en A48-8.
- **Responsables:** la decisión es del lead o el propietario; el cambio, si se hace, es de backend.

## Menores

**M-1 · Los comentarios prometen más de lo que hace el código.**
- `CommercialTurnPolicy.php:149-151` («OTRA PREGUNTA en el mismo mensaje no le quita el valor… la cola la admite»).
- `CommercialTurnPolicy.php:1126-1128` («cualquier OTRA pregunta en el mismo mensaje, fuera de esas listas cerradas, NO quita la lista»).
- El contrato, A48-7.

Las tres afirmaciones son falsas con estas entradas, en las que el commit no da la lista y producción sí:
- `¿Qué planes tienen, abren los domingos?`
- `¿Qué planes tienen o abren los domingos?`
- `¿Qué planes tienen pero abren los domingos?`
- `¿Qué planes tienen, también abren los domingos?`
- `Quiero ver los planes, mi hija tiene 15 años, puede entrar?`
- `Cuéntame de los planes es seguro?`
- `¿Qué planes tienen y?`
- los casos de I-1

A48-8 sí documenta el caso de la coma (N-3); los demás no están en ningún sitio. **Corrección:** decir «unida con y/e, abierta con ¿ o en otra frase terminada en . ! ?». Asignado a backend.

## Observaciones (no bloquean)

- **O-1 · La apertura con «¿» va más allá de la propuesta A, y estaba justificada.**
  - La propia propuesta (§4) manda «Cuéntame de los planes, ¿es seguro?» al grupo «con lista». Con solo «y»/«e» ese caso no pasaba, así que la propuesta se contradecía, y el «¿» lo resuelve en la dirección de la decisión.
  - Efecto lateral: una característica que va detrás de «¿» o de «y» recibe la lista. Ejemplos: `Que planes tienen ¿sauna?`, `¿Qué planes ¿tienen sauna?`, `Los precios, ¿incluyen IVA?`, `¿Qué planes tienen e incluyen sauna?`, `¿Cuáles son los planes y precios con sauna?`, `¿Qué planes tienen y sus precios incluyen IVA?`. Producción hace lo mismo, así que no es una regresión.
  - Las formas pegadas a la petición siguen sin lista (comprobado): `¿Qué planes tienen sauna?`, `…sauna y turco?`, `¿Los planes tienen permanencia y cuánto dura?`, `¿Qué planes tienen sauna? ¿Y turco?`, `¿Qué planes tienen, con sauna?`, `¿Los planes tienen permanencia e IVA?`.
- **O-2 · Si el borrador no trae la lista, el respaldo la sustituye y se pierde la otra respuesta.** Lo comprobé con una prueba temporal fuera del repo, por el endpoint, con «profesional» y `general_info`, para `¿Qué planes tienen y abren los domingos?`:
  - borrador con un solo plan y el horario del domingo → `policy_plans_overview`; sale el texto fijo de la lista y el domingo se pierde;
  - borrador con dos planes escritos a mano → sale el borrador.
  - Es el comportamiento de producción hoy: `UltronCommitService` y `UltronDecideService` son idénticos en `1a64ed08` y en `7c273c69`, y producción ya da la lista con ese mensaje. Frente a `c4459afb`, el commit devuelve estos mensajes a ese camino.
  - Ninguna prueba del compilador 7 cubre este caso: solo cubren el camino feliz (borrador con lista válida).
- **O-3 · Huecos fuera de alcance, iguales en producción:**
  - La negación en cualquier punto del mensaje quita la lista: `…y abren los domingos o no?`, `¿Qué planes tienen? No sé cuál escoger`.
  - `HABLA_DE_VISITA` también: `…y abren el domingo?` y `…y abren mañana?` no reciben la lista, mientras que `…los domingos?` sí.
  - `¿Qué planes tienen, cuánto cuestan?` sin lista (N-3, ya documentado).
- **O-4 · Error de PCRE con textos muy largos.** `(los precios ,)*x` da «JIT stack limit exhausted» a partir de 26 989 caracteres. Falla hacia «no es la lista». Ya ocurría en `c4459afb`; producción no lo tiene hasta 70 000. Viene de C-1, no de este commit.
- **O-5 · La puerta de diff del H9 está en rojo con exactamente los tres ficheros vigilados** (`CommercialTurnPolicy.php`, `config/automation.php`, `routes/marketing.php`), como dicen A46-6 y A48-9.
- **O-6 · La declaración `fuera-de-docs.txt` gana la prueba de PT-12.** No es parte de la A4-8, pero corrige la declaración, que ahora coincide con el diff real.

## Qué comprobé y cómo

**Diff y código**
- [L] `git show 7c273c69`: el cambio de producto es solo `CommercialTurnPolicy.php` (`COLA_DEL_PANORAMA`, `OTRO_TEMA_DEL_PANORAMA`, `preguntaOtraCosa()`, las cuatro piezas retiradas y comentarios).
  - Las constantes cambiadas solo se usan en `pideElPanorama`/`preguntaOtraCosa` (líneas 1153-1173). `decide()`, `violations()`, el commit, `UltronPlansOverview` y el compilador no cambian.
  - No se añade ningún texto fijo. `ES_PREGUNTA` sigue en uso (:498), así que no queda código muerto.
- [C] Frente a producción, las alternativas de `PIDE_PANORAMA` son las mismas con la cola añadida, y los vetos (`NO_PIDE`, `OTRO_TEMA`) son más amplios. Por eso el conjunto que recibe lista en el commit está contenido en el de producción: no encontré ningún mensaje que reciba lista en el commit y no en producción.
- [C] Restos: `grep` en `app`, `config` y `routes` no encuentra ninguna referencia a `otraPreguntaEnElMensaje`, `PRECIO_A_SECAS`, `PREGUNTA_DE_PRECIO_A_SECAS` ni `SALUDO_QUE_PREGUNTA`. El `SALUDO_QUE_PREGUNTA` de `UltronA4RegistroYPanoramaTest.php:67` es otra constante, un borrador. Las menciones que quedan en `docs/` son informes históricos.

**Comparación de las tres versiones**
- [C] Guion propio que carga la clase de `1a64ed08`, `c4459afb` y `7c273c69` con nombres distintos y la evalúa directamente y por `decide` en las 4 intenciones. Corpus:
  - 90 mensajes míos;
  - 10 de casos límite;
  - las 176 frases únicas de `CommercialTurnPolicyPanoramaTest` en `7c273c69`.
- [C] Dentro del corpus de pruebas, el commit difiere de producción en 31 frases, y las 31 son de categorías intencionadas: característica pegada, «gracias por», crédito o cuotas, salud, llamada, inscripción o matrícula.
- [C] Las 21 de `test_a48_la_lista_mas_otra_pregunta…`, incluidas las 13 que cambian de expectativa, dan la lista en producción y en el commit, y no la daban en `c4459afb`. Las 11 de `loQueLaA48NoAbre` salen sin lista.

**Pruebas sin aflojar**
- [C] Diff de cadenas de las pruebas entre `c4459afb` y `7c273c69`: no desaparece ningún caso sin reubicarse (la única etiqueta retirada pasa a `listaMasOtraPregunta`). No se borra ni relaja ninguna línea con `assert`, `skip` o `markTest`.
- [C] `legacy-c1.json`: diff vacío y el mismo blob (`39a914dc…`). El orden de entradas de `test_c1_legacy_no_cambia_byte_a_byte` se conserva, que es lo que exige `assertSame`.

**PHPUnit, uno a uno, sobre `7c273c69` (todo en verde)**

| Fichero | Resultado |
|---|---|
| `CommercialTurnPolicyPanoramaTest` | 184 OK |
| `UltronA4RegistroYPanoramaTest` | 140 OK; aparte, Legacy y `test_a48_*` (4 OK) sin `A4_C1_LEGACY` |
| `UltronPt17cEstrategiaDeListaFlowTest` | 3 OK |
| `UltronPromptCompiler7Test` | 13 OK |
| `StudioLabEnginePt17cBorradoresRealesTest` | 4 OK |
| `StudioLabEngineContextParityTest` | 13 OK |
| `UltronRecorridoWhatsappSimuladoTest` | 3 OK |
| `InternalSecretAuthoritySurfaceTest` | 13 OK |
| `LimitadoresInternosTest` | 6 OK |
| `OutreachIsolationTest --filter test_la_puerta_de_diff` | **falla**, con los 3 ficheros esperados |

- [C] Pint en modo comprobación: pasa. `php -l`: sin errores. El árbol queda limpio.

**PCRE**
- [C] Local: PHP 8.3.33 con PCRE 10.47.
- [C] Con el `pcre2test` 10.39 que compiló seguridad (`-C`: «10.39 2021-10-29»; el SHA-256 del tarball es `0f03caf5…6d440`, el mismo que cita su informe), los 3 patrones del commit con `utf,ucp` sobre 90 mensajes normalizados: 0 errores de compilación, y 270 resultados idénticos a PHP y a `pcre2test` 10.47. El «¿» dentro de una clase con `/u` compila y casa igual.
- [C] Retroceso catastrófico: 15 entradas diseñadas para forzarlo, a 4 096 y a 65 000 caracteres.
  - Con JIT, el peor caso es 9,4 ms a 65 000.
  - Sin JIT, 7,3 ms a 4 096 y 115 ms a 65 000.
  - Crece de forma lineal (×15,8 de texto, ×15,8 de tiempo). El único error es el de O-4.

**Declaración del lote y respaldo**
- [C] `fuera-de-docs.txt` coincide byte a byte, en orden `LC_ALL=C`, con `git diff --name-only --no-renames 1a64ed08 7c273c69 | grep -v '^backend/docs/'` (10 ficheros).
- [C] `config.txt`: `artisan config:show` da `marketing_ai_check = 60`.
- [C] `rutas.txt`: `route:list -v` muestra `POST api/internal/marketing/ai/check` con `automation.internal` y `throttle:internal-marketing-ai-check`, el mismo método y la misma URI. El commit no toca config ni rutas.
- [C] O-2 con la prueba temporal `RevisorA48RespaldoTest`, fuera del repo, por el endpoint.
- [L] `UltronCommitService.php:1843-1972` (panorama, `VIOLACION_PANORAMA`, `respaldoDePrecios`) y la propuesta `22-unidad-7-correccion-minima-propuesta.md`.

Guiones y salidas en `/private/tmp/claude-501/-Users-alejodev-Documents-Dev-IRON-BODY--worktrees-ultron-h8-Iron-Body-backend-docs-ultron-studio/ab65fd38-11f3-4ff7-9b80-3008f391e064/scratchpad/rev/` (`carga.php`, `casos.php`, `casos1.txt`, `casos2.txt`, `casos-todos.out`, `redos.php`, `jitlim.php`, `pcre-dump.php`, `sugerencia.php`, `t/RevisorA48RespaldoTest.php`).

## Qué NO pude comprobar

- **El JIT de PCRE 10.39:** el binario no lo ejecuta en macOS arm64 (no aparece la anotación «(JIT)»). En 10.39 solo comprobé el intérprete.
- **La configuración real del servidor** (`pcre.jit`, `backtrack_limit`): sin acceso a producción.
- **Las seis pruebas del compilador 7 sobre `c4459afb`:** no cambié de rama. Que fallaran allí lo infiero de que `c4459afb` no ofrece la lista para E-006 [S apoyado en un hecho comprobado].
- **La tanda de 9 243 y la batería completa:** no las ejecuté, por orden expresa. Tampoco volví a ejecutar los guiones de ensayo del autor; usé los míos.
- **El comportamiento real del modelo** (si trae la lista y además contesta lo demás) y la medición de aceptación de PT-17: no medidos.
- **Cuántos mensajes reales llegan separados por saltos de línea sin puntuación,** y si n8n junta ráfagas con `\n` (en el backend no encontré nada que lo haga) [S].
- **El origen del tarball de 10.39:** me apoyo en el hash que registró seguridad; no lo contrasté de nuevo con la fuente oficial (no tengo red).

---

# Revisión independiente del delta `7b7e5cbb` (padre `7c273c69`) · unidad 7, Enmienda A4-8

**Fecha:** 23-11-2026. **Autor:** `reviewer` (no implementó ni corrigió nada). **Alcance:** solo el delta `git show 7b7e5cbb`, en la rama local `despliegue/u7-pt15`, sin cambiar de rama.

## Veredicto del delta

**APROBADO.** I-1 y M-1 quedan cerradas y no hay bloqueantes nuevos.
- El único cambio de producto es el carácter `\n` en la clase final de `COLA_DEL_PANORAMA`, y hace lo que dice.
- `7b7e5cbb` sigue sin dar la lista en ningún caso de C-1 y la da con salto de línea (`\n` y `\r\n`).
- Los comentarios ya no prometen de más en lo que conserva la lista.
- Quedan dos imprecisiones menores en el contrato (m-1 y m-2). No condicionan nada.

## Hallazgos

### Bloqueantes
Ninguno.

### Menores (no condicionan)
- **m-1 · Contrato, A48-4 y A48-8: falta declarar un efecto lateral nuevo del cambio I-1.** Una característica escrita en la LÍNEA SIGUIENTE a la petición ahora recibe la lista: `¿Los precios⏎incluyen IVA?`, `Que planes tienen⏎sauna?`, `Los planes tienen⏎permanencia?`, `Que planes tienen⏎con sauna`. En `7c273c69` salían sin lista. Producción también da la lista, así que no hay regresión frente a producción.
  - El docblock de `COLA_DEL_PANORAMA` sí lo dice («lo que venga en la línea siguiente es otra frase»; «PEGADA… en la misma línea»).
  - A48-4 no precisa «en la misma línea», y el «efecto lateral declarado» de A48-8 solo menciona «y» y «¿».
  - Corrección sugerida: añadir «o en la línea siguiente» al efecto lateral de A48-8 y «en la misma línea» en A48-4.
- **m-2 · Contrato, A48-8, y docblock de `COLA_DEL_PANORAMA` («Tampoco vale…»): la lista de formas sin lista parece cerrada y no lo es.** También se quedan sin lista, y producción sí la da:
  - otros separadores: `¿Qué planes tienen; abren los domingos?`, `…: abren…`, `… - abren…`, `… (abren…?)`;
  - otros nexos: `…además abren…`, `…porque quiero saber si abren…`, `…aunque primero…`.

  El docblock de `PIDE_PANORAMA` sí es exacto («Unida de otro modo (…)»). Corrección sugerida: escribir «cualquier otra unión, por ejemplo…».

### Observaciones (ya escritas o fuera de alcance)
- Un `\r` suelto y U+2028 no cuentan como salto de línea: `Que planes tienen␍abren los domingos` sale sin lista, y producción la da. Los clientes de WhatsApp envían `\n` [S], así que es un caso exótico.
- Una negación o un filtro en la otra pregunta siguen quitando la lista, también con «y» o «¿»: `¿Qué planes tienen? No sé si abren los domingos`, `…y si no tengo experiencia puedo entrar?`, `…Trabajo de día, ¿abren de noche?`. Producción hace lo mismo (O-3 del informe anterior). `NO_PIDE_EL_PANORAMA` y `FILTRO_DE_PLANES` lo documentan como «en cualquier punto del mensaje».
- O-4 sigue igual con el patrón nuevo: «JIT stack limit exhausted» a 65 001 caracteres con `(los precios ,)*x`, el mismo umbral que en `7c273c69`.

## Qué comprobé

**(a) El cambio de producto**
- [C] Comparé los tokens PHP sin comentarios ni espacios de `CommercialTurnPolicy.php` en `7c273c69` y en `7b7e5cbb`. Difiere UNA línea: `'[^\p{L}\p{N}.!?]*(?:[.!?]|$)'` pasa a `'[^\p{L}\p{N}.!?]*(?:[.!?\n]|$)'`.
- [C] Fuera de `backend/docs/`, el delta solo toca ese fichero y `CommercialTurnPolicyPanoramaTest.php`. No toca `config`, `routes` ni `fixtures`.
- [L] La cadena va entre comillas simples, así que PCRE recibe `\n` como secuencia de escape: es un salto de línea dentro de la clase.

**`\r\n` y la característica en la misma línea [C]** (comparación de cuatro versiones, directa y por `decide` en las 4 intenciones)
- Reciben la lista:
  - `Que planes tienen\r\nabren los domingos`
  - `…\r\n\r\n…`
  - `Que planes tienen \n abren…`
  - `Que planes tienen,\nabren…`
  - `Que planes tienen 🙏\nabren…`
- Siguen sin lista:
  - `Que planes tienen sauna\nGracias`
  - `¿Qué planes tienen sauna?\r\n`
  - `Que planes tienen sauna\r\nabren domingos`
  - `Los planes tienen permanencia\nY cuánto dura`
  - `¿Los precios incluyen IVA?\nGracias`

**(b) C-1 y los casos de salto de línea [C]**
- Sobre los 276 mensajes de la revisión anterior, `7c273c69` y `7b7e5cbb` difieren SOLO en los dos casos de I-1, que pasan de «no» a «sí».
- Sobre las 372 cadenas literales de `CommercialTurnPolicyPanoramaTest` en `7b7e5cbb` (proveedores y aserciones), `7b7e5cbb` difiere de producción solo en:
  - las categorías de C-1 (característica pegada, gracias, crédito o cuotas, salud, llamada, inscripción o matrícula);
  - los 5 huecos declarados;
  - las 2 características en la misma línea.
- No hay ningún mensaje en que `7b7e5cbb` dé la lista y producción no.
- Los temas de C-1 en la línea siguiente siguen sin lista:
  - `Que planes tienen\nTengo asma`
  - `…\naceptan credito?`
  - `…\ncuanto vale la inscripcion`
  - `Gracias por los precios\nabren los domingos?`

**(c) Comentarios y contrato**
- [L] Docblocks de `PIDE_PANORAMA`, `COLA_DEL_PANORAMA` y `pideElPanorama`, y filas A48-1, A48-7, A48-8 y A48-10.
- [C] Probé las afirmaciones positivas con «y», «e», «¿», «.», «!» y el salto de línea: todas se cumplen.
- [C] Los recuentos del contrato son correctos: 24 = 21 + 3; 5 huecos; 193 = 184 + 3 + 5 + 1.
- [C] Contraejemplos de lo que queda por precisar: m-1 y m-2.

**(d) Pruebas**
- [C] `git show 7b7e5cbb -- backend/tests`: ninguna línea borrada. Solo se añaden 3 casos a `listaMasOtraPregunta`, el proveedor `huecosConocidosDeLaA48` (5 × `assertFalse`) y una prueba con 2 `assertFalse`.
- [C] Las cadenas con `\n` y `\r\n` usan comillas dobles, así que son saltos reales.
- [C] Los 3 casos nuevos dan «no» en `7c273c69`, así que la prueba nueva habría fallado sin el cambio.
- Fijar los 5 huecos no afloja nada: describen el comportamiento que ya tenía C-1, están documentados en A48-8, y abrir alguno obliga a cambiar la expectativa de forma explícita. No ocultan ningún fallo.

**(e) PCRE 10.39 [C]**
- Usé el `pcre2test` 10.39 ya compilado («10.39 2021-10-29»; el SHA-256 del tarball, `0f03caf5…6d440`, coincide con el que cita el informe de seguridad), en modo intérprete, con `utf,ucp`.
- Probé los 3 patrones de `7b7e5cbb` sobre 521 mensajes normalizados, con `\n` y `\r` decodificados por `pcre2test`: 0 errores y 1 563 resultados idénticos a PHP 8.3.33 (PCRE 10.47) y a `pcre2test` 10.47.

**Rendimiento [C]**
- 19 entradas diseñadas para forzar el retroceso, a 4 096 y a 65 000 caracteres, con JIT y sin él.
- Los tiempos son los de `7c273c69` (peor caso: 115 ms a 65 000 sin JIT).
- Los casos nuevos con muchos saltos de línea o `\r\n` cuestan entre 2 y 63 ms a 65 000 caracteres.
- El único error es el de O-4.

**PHPUnit sobre `7b7e5cbb`, uno a uno [C]** (todo en verde)

| Fichero | Resultado |
|---|---|
| `CommercialTurnPolicyPanoramaTest` | 193 OK |
| `UltronA4RegistroYPanoramaTest` | 140 OK, incluida Legacy byte a byte, sin `A4_C1_LEGACY` |
| `UltronPt17cEstrategiaDeListaFlowTest` | 3 OK |
| `UltronPromptCompiler7Test` | 13 OK |
| `StudioLabEnginePt17cBorradoresRealesTest` | 4 OK |
| `StudioLabEngineContextParityTest` | 13 OK |
| `UltronRecorridoWhatsappSimuladoTest` | 3 OK |

**Otras comprobaciones [C]**
- Pint en modo comprobación pasa; `php -l` sin errores.
- `fuera-de-docs.txt` coincide byte a byte con `git diff --name-only --no-renames 1a64ed08 7b7e5cbb | grep -v '^backend/docs/'`.
- El árbol queda limpio.

**El informe archivado [L]** (`plans/informes-cierre/informe-reviewer-u7-a48.md`)
- Lleva la nota del lead al principio.
- El veredicto, los hallazgos y las severidades coinciden con lo que entregué. Lo comprobé por muestreo, no línea a línea.

## Qué NO comprobé
- El JIT de PCRE 10.39: el binario no lo ejecuta en macOS arm64.
- La tanda de 11 ficheros que cita el lead, completa (538). Ejecuté 7 de forma dirigida; no ejecuté `LimitadoresInternosTest`, `InternalSecretAuthoritySurfaceTest` ni la puerta de diff, porque el delta no toca rutas, config ni limitadores.
- El comportamiento real del modelo, y cuántos mensajes reales traen una característica en la línea siguiente [S].

Guiones y salidas: `/private/tmp/claude-501/-Users-alejodev-Documents-Dev-IRON-BODY--worktrees-ultron-h8-Iron-Body-backend-docs-ultron-studio/ab65fd38-11f3-4ff7-9b80-3008f391e064/scratchpad/rev/` (`casos4.php`, `casos-nl.txt`, `casos-doc.txt`, `casos-delta-test.out`, `pcre-dump-delta.php`, `resd-*.txt`, `redos-delta.php`).
