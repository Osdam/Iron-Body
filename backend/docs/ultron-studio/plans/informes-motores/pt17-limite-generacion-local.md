# PT-17 — Restricción formal de generación local

Estado: **READY técnico para solicitar una prueba mínima de compatibilidad con OpenAI**. No autoriza ejecutarla, integrar ni desplegar. La medición c9 permanece FAIL y cerrada; los lotes 7–9 siguen cancelados. No hay nuevas llamadas pagadas, publicaciones ni cambios de producción.

## Alcance y trazabilidad

Rama local `fix/pt17-limite-generacion`, desde `dcd0f16a9506044f0665f39c9dd02788a55e94c2` (árbol del paquete c9 incorporado como `4b7be9dd1780226a0febdc229dbe8f760cc25482`). No se modificaron otros worktrees, refs remotas, credenciales o límites configurados. Sin commit, push, merge o deploy.

El compilador sigue en 9. Sus instrucciones y bundle medidos siguen reproducibles; `UltronListTurnContract`, catálogo, renderizador y Gates no se reconstruyen. `StudioLabEngineTransport::body()` conserva por defecto el perfil histórico `ultron-list-instructions/1`. El runtime local nuevo elige expresamente `ultron-list-bounded/1` mediante `forExecution()`. El texto entrante no puede elegir ni degradar ese perfil. La nueva revisión se identifica como `motor-S3-c9-2026-11-25.1`; no se atribuye a la medición `motor-S3-c9-2026-11-24.1`.

Las nuevas ejecuciones congelan perfil/nodesHash/revisión. El runner rechaza snapshots antiguos o incompatibles antes del estratega y juez, con coste 0 y sin alterar sus filas históricas. El método nodesHash actual identifica la revisión nueva; no se afirma que recalcule el hash de la implementación antigua. Los valores históricos permanecen en las evidencias originales.

## Restricción formal e invariante

`UltronListReplySchema` proyecta el contrato ya validado sobre el mismo campo string `reply_draft`. El modelo sigue generando toda la prosa y los marcadores. No se añade el marcador, no se reemplaza su prosa por plantillas y no se recorta una salida para contar un éxito.

Para el perfil PT-17: lista 75, ranura 19, prosa 245, límite 320. Sea C un carácter fuera de llaves y P(n) el lenguaje `C{i} SLOT C{0,n-i}`, para todo i entre 0 y n. Cada alternativa impone una suma conjunta ≤n; no da 245 a cada lado. APP es literal y terminal. Usa prosa 199 con la reserva histórica 46 y queda forzado si la estrategia pide app_links_send.

La unión básica `P(245) | P(199) APP` tenía 23.481 bytes. La factorización exacta elegida es:

```text
P(199) (APP | C{0,46}) | C{200} P(45)
```

La primera rama cubre APP y todos los mensajes sin APP con prefijo ≤199. La segunda cubre los prefijos ≥200. Ambas conservan todas las posiciones de SLOT y el límite combinado. El patrón final mide **10.990 bytes**, reducción **53,20%**, con el átomo histórico sencillo `[^{}]`. No necesita lookarounds, backreferences, allOf, maxLength o vocabulario nuevo del esquema. Un intento con rangos escalares Unicode explícitos falló por tamaño de PCRE en presupuestos altos; se descartó, no se disminuyeron los topes para ocultarlo.

En Unicode válido decodificado, PHP /u y JS /u cuentan un astral como un carácter. PHP rechaza JSON inválido por su decoder; el adaptador S3 nuevo rechaza sustitutos huérfanos en strings, sin normalizarlos. Se prueban astrales, NFC/NFD, ZWJ, LF/CRLF y terminadores. El patrón compila también para los presupuestos extremos 430 y 479. El contrato histórico admite otros perfiles con límite 480: el invariante general usa contract.final_limit; el perfil PT-17 mantiene exactamente 320. No se recortan los límites de otros perfiles.

Con el catálogo que originó el contrato:

```text
sin APP: prosa + lista <= 245 +75 =320
con APP: prosa + lista + reemplazo APP <=199 +75 +46 =320
```

Los encabezados/separadores escritos por el modelo consumen prosa. La medida oficial conserva la exclusión histórica de URLs; se informa también la longitud Unicode completa en el replay. Si cambia el catálogo durante la llamada, el backend vuelve a medir contra los datos actuales y rechaza el exceso. La nueva regresión prueba lista 75→86, render 320→331, length_over_cap y ausencia de recorte. No se promete inmunidad a datos que cambian después del presupuesto ni se congela un precio antiguo para fabricar un pase.

## Transporte, presupuesto e historial

Primer Composer y ambos reintentos materializan el patrón antes de enviar el cuerpo Responses API. Se mantienen modelo/parámetros e instrucciones c9, instructions separado de input y strict:true. El generador oficial S3 usa la misma fábrica JS; las pruebas ejecutan los Code reales del artefacto local y comparan todos los cuerpos con PHP. S2 permanece idéntico; S3 se exporta active:false y availableInMCP:false. Esto no describe ni modifica el workflow remoto.

La admisión estima el cuerpo completo materializado, incluido el patrón, y usa las instrucciones seleccionadas, no el sobre de alternativas. La liquidación sin usage incluye también ese cuerpo y el overhead del estimador. Los registros de coste antiguos no se recalculan. Un fallo local de esquema conserva cualquier llamada anterior ya realizada: una prueba con APP imposible retiene exactamente el coste del estratega y no llama a Composer/juez.

La fixture versionada copia 53 raw y bloques engine sin reparaciones. Sus huellas de textos/casos y fuente sellada se comprueban. El esquema nuevo rechaza 52 largos y conserva intacto el control 261/n2 de 316; ello no transforma los fallos históricos en nuevos éxitos. La medición sigue en 18/25, principales 0/15 primeros y 0/15 finales, denominador previsto 20. Los sellos históricos de 64 y 29 archivos permanecen íntegros.

## Validación local

| Bloque | Casos distintos | Resultado |
|---|---:|---|
| Unit UltronStudio y Marketing/Ultron |3.628|3.628 PASS|
| Feature UltronStudio Laravel |1.825|1.546 PASS, 278 omitidos, 1 FAIL H9|
| Gates/longitud y paridad de contexto/check |105|105 PASS|
| Total |5.558|5.279 PASS, 278 omitidos, 1 FAIL H9|

Total 299.693 aserciones. No son 5.558 llamadas al modelo ni certifican aceptación comercial. Los unitarios se consolidan por identidad de testcase desde la corrida ampliada y 94 revalidaciones afectadas; ambos XML completos se conservan. No se suman las repeticiones como pruebas distintas ni se eliminan fallos del inventario. La primera corrida excedió la memoria CLI 128 MB; el repositorio ya prescribe 2G para la suite. Las revalidaciones usan ese límite de prueba y una clave sintética efímera para las firmas en SQLite, sin modificar configuración ni credenciales reales. Los errores iniciales de entorno y las fallas corregidas se conservan en sus rastros.

Los 278 omitidos incluyen pruebas PostgreSQL/concurrencia y el E2E que requiere entorno/worker opt-in. No se afirma que hayan sido ejecutados. Pint, sintaxis PHP y verificación PHP/Node del artefacto S3 pasan. La revisión independiente no deja defectos críticos abiertos para solicitar la prueba de compatibilidad.

**H9 permanece FAIL**, en `OutreachIsolationTest:374`, contra `origin/main=e750dd2c77972a4055dcbd7524d533ed10af84bb`. Detecta la diferencia comercial histórica antes de llegar al control de nuevos ficheros. El núcleo nuevo también debe revisarse documentalmente para cualquier integración. No se modificó la guarda, su referencia ni la enmienda PT17-C9-H9-1; esa autorización anterior no se extiende a estos cambios. La guarda de aislamiento del laboratorio pasó tras mantener la dependencia del motor dentro de su adaptador existente, sin ampliar su lista permitida.

## Compatibilidad con OpenAI pendiente

Las propiedades del esquema usan el subconjunto existente: objeto cerrado, campos requeridos, tipos y pattern. La compilación local de regex no demuestra que el proveedor acepte su tamaño o complejidad, que use las mismas anclas, que complete dentro del timeout ni cuánto facturará. No se ha probado esa aceptación.

Se prepararon dos cuerpos JSON completos, sin credenciales, en `storage/test-results/pt17-limite-generacion-20261125/compatibilidad-request-*.json`: lista con APP opcional y lista con APP obligatorio. Son contextos sintéticos de compatibilidad, no nuevos casos del corpus cerrado. El plan tiene executable:false, no hay reserva ni autorización de pago y ningún comando de envío se ejecutó. La estimación de referencia de ambos es 17.191 microUSD (US$0,017191) con los precios congelados del laboratorio; no es una garantía de factura ni una ampliación de límites.

Una autorización posterior debe aprobar el consumo y su mecanismo de reserva dentro de los topes vigentes, revalidar saldo/modelo/precios y mantener store:false, timeout y ausencia de reintentos automáticos. Debe registrar cuerpo/hash, esquema/hash, respuesta original, usage y latencia; error de esquema/refusal/incomplete/timeout no cuentan como éxito. No debe crear un run de los lotes cancelados, publicar la versión, llamar a n8n o enviar WhatsApp.

## Dictamen y pendientes

**READY técnico para solicitar esa prueba mínima de compatibilidad, separadamente autorizada.** Pendiente confirmar aceptación y funcionamiento del esquema en OpenAI. No equivale a READY para integración o producción: H9/base real, cobertura PostgreSQL omitida y procedimiento coordinado siguen pendientes para esas fases. Tampoco garantiza semántica ni tasas 17/20 y 12/20. Cualquier nueva aceptación comercial requiere su propia versión/identidad de ejecución y autorización; la medición fallida cerrada no se reanuda ni se recalifica.

Inventario, huellas, revisión independiente, payloads y resultados XML: `storage/test-results/pt17-limite-generacion-20261125/`. No hubo commit, push, merge, deploy, publicación ni llamadas pagadas.
