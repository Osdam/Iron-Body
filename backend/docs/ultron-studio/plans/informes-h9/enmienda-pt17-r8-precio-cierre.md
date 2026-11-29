# PT17-R8-PRECIO-CIERRE-1 — Enmienda documental cerrada: precio negado junto a la lista y cierre completo (revisión `.8`)

**Estado: AUTORIZADA**, con la cadena completa de cinco pasos y la condición de detenerse ante cualquier fallo. Registrada por el lead el 29-11-2026 (Bogotá). Quedan fuera S3, la publicación comercial, el cambio de modelo y la voz.

## Autoridad, alcance y procedencia

Mensaje expreso del propietario del 29-11-2026. Literal:

> autorizo la cadena completa

Responde a la propuesta del lead de esa misma conversación, que daba el identificador `PT17-R8-PRECIO-CIERRE-1`, la base `661bbe39`, los 22 ficheros, el sello del conjunto `5738481e5c6fdd7c875bacaacfd9ab1764a57f188defbe46b1a9cc921fbf3f47`, el sello de los nueve de producto `5d0d80f9fc29866dd0abf8ff1d14bec23c7e9b4b3c27616cb6be48337154d5bb` y esta cadena, con las mismas condiciones del 28-11-2026 y deteniéndose si cualquiera falla:

1. Registrar la enmienda y crear el commit en la rama, solo si los sellos coinciden.
2. Subir la rama e integrarla en main sin fuerza; ejecutar las guardas originales.
3. Desplegar solo Laravel por E.1, con copia previa y verificación posterior.
4. Crear la versión nueva y enviarla a revisión. Aprobarla con la cuenta 38 sigue siendo del propietario.
5. Lanzar la medición formal con gpt-4.1-mini, hasta US$ 2,00.

La misma propuesta dejaba fuera S3, la publicación, el modelo y la voz, y fijaba el criterio de parada: si esta medición no pasa, se congela, sin más rondas.

Se aplican H5 A410-3 y A411-3: «Cualquier diferencia posterior exige nueva revisión y autorización del alcance». Esta enmienda no hereda ni amplía A4-10, A4-11, A4-12 ni A4-13, y no cubre cambios futuros.

**De dónde sale.** La medición formal de aceptación de la revisión `.7` (28-11-2026, versión `b4b707a8`, 25 casos) cumplió los umbrales mecánicos, pero al leer los textos, de las 17 respuestas válidas 12 negaban dar precios junto a la lista que los muestra, otras 2 remitían a otro sitio y 7 terminaban cortadas. El propietario la declaró NO ACEPTADA y ordenó una sola ronda acotada.

## Comprobación previa al registro

Hecha antes de escribir ningún soporte:

- El sello canónico de las 22 vinculaciones, recalculado: `5738481e5c6fdd7c875bacaacfd9ab1764a57f188defbe46b1a9cc921fbf3f47`. Coincide con el propuesto y autorizado.
- El sello canónico de las nueve de producto, recalculado: `5d0d80f9fc29866dd0abf8ff1d14bec23c7e9b4b3c27616cb6be48337154d5bb`. Coincide.
- La base es `661bbe39be26db45e7b5e7786b7d8126d4f807a7`. La diferencia del árbol son exactamente los 22 ficheros; no hay nada más modificado.
- Cada fichero tiene los bytes de su huella «después»; su huella «antes» es la del objeto Git de la base; cada parche de evidencia existe y coincide.

## Matriz cerrada de los 22 cambios

| Fichero | Cambio | Huella antes → después | Guarda que lo protege |
|---|---|---|---|
| `app/Services/Marketing/Ultron/Prompts/UltronListTurnPrompts.php` | 1 · instrucción | `4c69c27d0d96` → `359c94f7f0b8` | guarda H9 (zona app/Services/Marketing/Ultron) |
| `app/Services/Marketing/Ultron/UltronCommitService.php` | 2 · veto | `6a7915c0a0a2` → `339dd4cc99be` | guarda H9 (zona app/Services/Marketing/Ultron) |
| `app/Services/Marketing/Ultron/UltronDraftDefects.php` | 2 · veto | `a11f91fc0f5f` → `cfea10f246d7` | guarda H9 (zona app/Services/Marketing/Ultron) |
| `app/Services/Marketing/Ultron/UltronListedPriceDenial.php` | 2 · veto | `nuevo` → `3ee2cba32d8f` | guarda H9 (zona app/Services/Marketing/Ultron) |
| `app/Services/Marketing/Ultron/UltronRegenerationNotes.php` | 2 · veto y 3 · cierre | `997254034ac9` → `b9c17952570d` | guarda H9 (zona app/Services/Marketing/Ultron) |
| `app/Services/Marketing/Ultron/UltronReplyEnding.php` | 3 · cierre | `449219365bca` → `34949d5443e8` | guarda H9 (zona app/Services/Marketing/Ultron) |
| `app/Services/UltronStudio/StudioLabEngineCheck.php` | 2 · veto | `80a714f9fec1` → `3f6210e98a74` | ninguna guarda de diff |
| `app/Services/UltronStudio/StudioLabEngineFlow.php` | revisión | `5bf1c8f575ec` → `1edb55dd2513` | ninguna guarda de diff |
| `app/Services/UltronStudio/StudioLabEngineTransport.php` | 2 · veto | `7dd96868844d` → `e393a6fc2115` | ninguna guarda de diff |
| `tests/Feature/Marketing/UltronListedPriceDeniedFlowTest.php` | pruebas | `nuevo` → `926bf599d4e0` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/Prompts/UltronListWritingGuidanceTest.php` | pruebas | `13e2447c66c6` → `63667066d684` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/Prompts/UltronPromptCompiler8Test.php` | pruebas | `6d0e7cc9a156` → `70ea3f17b917` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/Pt17MedicionC97.php` | pruebas | `nuevo` → `acf212e5957e` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/UltronDraftDefectsTest.php` | pruebas | `695367280bbb` → `8aa8ad6d18d9` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/UltronListedPriceDenialTest.php` | pruebas | `nuevo` → `c7027ef7b55f` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/UltronRegenerarTextosFijosTest.php` | pruebas | `88beec9867de` → `dc6cbb3899dd` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/UltronRegenerationNotesTest.php` | pruebas | `cbc115d46c62` → `be5c28321923` | ninguna guarda de diff |
| `tests/Unit/Marketing/Ultron/UltronReplyEndingTest.php` | pruebas | `bfe4f65bc373` → `7b7e08820830` | ninguna guarda de diff |
| `tests/Unit/UltronStudio/StudioLabEngineTransportTest.php` | pruebas | `116c0a1311ad` → `3e198b96dc2c` | ninguna guarda de diff |
| `tests/Unit/UltronStudio/StudioListN8nFlowTest.php` | pruebas | `5f0ee398ddea` → `6f52ba04d7ca` | ninguna guarda de diff |
| `n8n/flujos/ultron-studio-s3/LEEME.md` | revisión | `de08e34fffab` → `8d05761df258` | ninguna guarda de diff |
| `n8n/flujos/ultron-studio-s3/flujo-s3.json` | revisión | `037595accf7d` → `33ad2cad2399` | ninguna guarda de diff |

La vinculación completa de cada uno (huellas, bytes, parche y justificación) está en [el registro autorizado](pt17-r8-precio-cierre-1-manifiesto-autorizado.json).

## Qué cambia

- **1 · Instrucción al redactor.** En el texto de ejecución del turno de lista (`COMPOSER_WRITING`, `ultron-list-writing/5`): la lista oficial ya responde la pregunta del precio; no se puede negar el precio ni remitir a otro canal, y la última frase se cierra siempre. El paquete compilado no cambia (`863bc1f617e1…`): no se abre otro compilador.
- **2 · Veto del servidor.** Código nuevo `listed_price_denied` (`ultron-listed-price-denial/1 (17 patrones y una guarda)`): el borrador que niega los precios o manda a consultarlos a otro sitio se rechaza y se manda reescribir; el tercero, si lo trae, no sale y sale el respaldo. El texto nunca se repara.
- **3 · Cierre completo obligatorio.** `ultron-reply-ending/2`: un original que acaba en una letra o un dígito es `unterminated_sentence`.
- **Revisión del motor:** `motor-S3-c9-2026-11-25.8`; huella de nodos `7eaae741e028857b33d6e752c642477459ebe990cdfa4cdb8ac51271a1b8df65`; el fichero del flujo S3 del REPOSITORIO se regenera (`33ad2cad2399…`). El n8n de producción no se toca.

Los dos vetos solo actúan con el contrato c9 de lista explícita. Los dos vetos solo actúan con el contrato c9 de lista explícita (oferta firmada, ranura obligatoria y lista firmada). La conversación canaria está en Legacy y los clientes reales no pasan por el asesor: en producción ninguno de los tres cambios altera un turno hasta que se publique una versión del Studio. No cambian los ficheros compartidos de WhatsApp, rutas, configuración, migraciones ni dependencias. El n8n publicado no se toca: un lector que no conoce el código nuevo pide la misma reescritura y solo pierde el código en la traza.

## Verificación registrada

- Lead, sobre el árbol final: suite crítica sellada, 203 pruebas, 3 135 aserciones, OK; pruebas nuevas y modificadas, 10 ficheros: 372 pruebas, 169 016 aserciones, OK; guarda Meta, OK (11 pruebas, 252 aserciones); aislamiento y paridades, 7 ficheros: 266 pruebas, 7 309 aserciones, OK.
- Agente de implementación: 171 ficheros en serie con el lanzador obligatorio sobre el árbol final: 170 en verde; el único rojo es la guarda H9. Cada regla nueva falla sin su cambio (comprobaciones restaurando solo el fichero de producción correspondiente a su versión de HEAD).
- Revisión independiente: Agente reviewer, solo lectura, una ronda: APROBADO CON OBSERVACIONES, sin bloqueantes. Sus dos observaciones importantes sobre el detector de precio (vetaba textos correctos y dejaba pasar negaciones evidentes) se corrigieron en una única pasada, con sus 15 frases como pruebas. En la confirmación, el revisor dio por corregidas I-1, I-2, M-1 y M-2 y encontró una regresión de la propia corrección (R-1: una familia vetaba frases correctas que abren por el tema del precio); se aplicó exactamente el cambio de una línea que él mismo probó en memoria. Su otra observación (R-2, probabilidad baja) queda como límite conocido.
- Producción, en solo lectura: PCRE 10.39 de producción frente a 10.47 local, con los patrones FINALES: 20 expresiones regulares por 127 entradas (corpus de la medición, adversarias, las 19 frases del revisor y 6 hostiles de hasta 4 000 caracteres): 0 errores, 0 diferencias; la comparación más lenta, 0,40 ms. Sonda autónoma de solo lectura, 2026-11-29 05:14 UTC.
- Corpus real: Los 34 borradores de la medición de la .7: los 7 cortados que la .7 dio por buenos dan incomplete_ending; 26 dan listed_price_denied; los 5 controles y los finales de los casos 5, 22 y 23 quedan limpios. Segundo corpus real (53 borradores): 37 marcados y 16 sin marcar, sin falsos positivos ni negativos al leerlos; ninguno con defecto de cierre.

## Expectativas existentes que cambian a propósito

- UltronReplyEndingTest: «Gracias», «En recepción» y «El horario depende de» pasan de completos (null) a unterminated_sentence. Es la regla 3 e invierte una decisión anterior explícita (antes no se exigía cierre).
- UltronReplyEndingTest: la definición del artefacto tiene cuatro motivos y ya no declara noQuestionOrTerminalPeriodRequired.
- UltronRegenerationNotesTest y UltronRegenerarTextosFijosTest: hay un código y una nota más (listed_price_denied); los recuentos suben en uno y el documento aprobado de textos fijos sigue byte a byte.
- UltronPromptCompiler8Test: la revisión del motor esperada pasa de .7 a .8.
- StudioListN8nFlowTest: una rama y una fila más para el código nuevo; las filas anteriores dan los mismos valores.
- Ninguna prueba borrada, ninguna omitida, ninguna aserción relajada.

## Límites conocidos

- El detector de precio es conservador: reconoce formas evidentes, no cualquier paráfrasis. Una negación con un inciso entre comas o repartida en dos frases puede pasar sin marcar.
- R-2 del revisor: si la frase nombra «la lista», «arriba» o «aquí le presento…» y además remite a otro sitio por el precio, no se marca. Ante la duda, el detector no veta.
- La familia de «para más información sobre precios…» exige una coma tras el tema: sin coma, esa remisión no se marca. Son frases construidas; ningún borrador real depende de ello.
- Un falso positivo cuesta una reescritura o, al tercer intento, el respaldo (la lista fija con sus precios).
- Un texto que acaba en un número o en una palabra sin punto se marca siempre, aunque se lea completo: es la regla.
- Casos límite del cierre no corregidos (M-4 del revisor): una barra-ene literal al final, y cortes tras paréntesis abierto, guion, comillas sin cerrar o un espacio de ancho cero.
- Con tres defectos a la vez, una de las notas de reescritura no cabe en el tope de 500 caracteres; los códigos sí viajan y el commit veta igual.
- Lo que estas pruebas no pueden decir: cómo escribirá el modelo con la instrucción nueva. Eso lo dirá la medición.

## Soportes documentales

1. La adición A4-14 a `ULTRON_STUDIO_H5_CONTRACT.md`.
2. La fila L9-129 de `ULTRON_STUDIO_H9_CONTRACT.md`.
3. Esta acta.
4. El registro `pt17-r8-precio-cierre-1-manifiesto-autorizado.json`.
5. El sello `pt17-r8-precio-cierre-1-enmienda.sha256`.
6. La propuesta `propuesta-enmienda-pt17-r8-precio-cierre.json`, que conserva su estado anterior a la autorización.

Los parches de evidencia están en `backend/storage/test-results/pt17-r8-precio-cierre-20261128/`, que Git ignora: un commit no los conserva. Las actas, manifiestos, propuestas y sellos anteriores no se reescriben. Las preimágenes de H5 y H9 son los objetos Git de `661bbe39`.

## Guardas

Ninguna guarda, lista de permitidos ni referencia se ha modificado. Meta (`MetaTemplateRoutesTest`) se ejecuta tras el commit de esta enmienda. H9 (`OutreachIsolationTest`) sigue en FAIL hasta la integración real en `main`. No se presume ningún PASS.

## Lo que esta enmienda NO autoriza

Tocar o publicar S3, la publicación comercial, el cambio de modelo ni las llamadas de voz. Tampoco da por aceptado PT-17: lo decide la medición y la revisión humana de sus textos.

## Comprobación reproducible, sin escrituras

```sh
shasum -a 256 -c backend/docs/ultron-studio/plans/informes-h9/pt17-r8-precio-cierre-1-enmienda.sha256
python3 -I - <<'PY'
import hashlib, json
r = json.load(open('backend/docs/ultron-studio/plans/informes-h9/pt17-r8-precio-cierre-1-manifiesto-autorizado.json'))
v = r['productChanges'] + r['testChanges'] + r['repositoryFlowChanges']
h = hashlib.sha256(json.dumps(v, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
assert h == '5738481e5c6fdd7c875bacaacfd9ab1764a57f188defbe46b1a9cc921fbf3f47', h
for b in v:
    assert hashlib.sha256(open(b['path'], 'rb').read()).hexdigest() == b['afterSha256'], b['path']
print('22 vinculaciones y bytes: coinciden')
PY
```
