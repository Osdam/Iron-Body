# PT-17 P1–P4 — Enmienda documental cerrada H9 y WhatsApp

Identificador: `PT17-P1P4-H9-WA-1`. Registro UTC: `2026-11-26T01:47:27.432562+00:00`. Fecha local: 25-11-2026, America/Bogota.

**Estado: autorización documental registrada y cerrada. H9 y MetaTemplateRoutesTest conservan FAIL. NOT READY para integración o producción.**

## Autoridad, alcance y procedencia

El propietario autorizó expresamente registrar esta enmienda mediante el mensaje «PT-17 — AUTORIZACIÓN DE ENMIENDA DOCUMENTAL H9 Y WHATSAPP». La transcripción completa y su SHA-256 están en `authorization.verbatim` del [registro autorizado](pt17-p1-p4-manifiesto-autorizado.json). La huella autentica integridad de la transcripción; no se atribuye al propietario una firma criptográfica ni un identificador de mensaje no disponible.

Se aplica [H5 A410-3](../../ULTRON_STUDIO_H5_CONTRACT.md), con nuevo registro A4-11/A411 y [H9 L9-126](../../ULTRON_STUDIO_H9_CONTRACT.md). Precedente conservado: A4-10/PT17-C9-H9-1 y L9-125. Las autorizaciones anteriores no se reescriben ni se extienden a este cambio.

Solo reciben autorización documental los **19 cambios H9 y tres WhatsApp** de la matriz. Los otros 79 archivos se inventarían como contexto del paquete y no adquieren una excepción. Cada autorización termina en los bytes, base y parche concretos de su registro: ningún cambio posterior, otra ruta o modificación de esos archivos queda autorizado.

## Paquete de 101 rutas congelado

- Manifiesto original: [pt17-p1-p4-manifiesto-propuesto.json](pt17-p1-p4-manifiesto-propuesto.json), conservado byte a byte.
- 101 rutas: 47 modificadas y 54 nuevas; ninguna omitida ni borrada.
- SHA-256 canónico: `23d57a5906c9ddef5a72439dcdae1aaeebce317d64957b102b37d9ebc10a7221`.
- SHA-256 de los 19 registros H9: `26296447a5e217a3208a5e4996e149971f98838c2514424787d82314528c3078`.
- SHA-256 de los tres registros WhatsApp: `07f0b25b82fd51378e3dcee770e60724742ddc0964f565bd352c7dee57d2a2db`.
- Canonicalización: JSON UTF-8, claves ordenadas, sin espacios separadores ni salto final; `json.dumps(..., ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()`.

El registro autorizado incorpora las 101 entradas completas, las huellas de contenido efectivas de las 101 (incluidos los envelopes), bases/blobs y diffs; y añade, por cada uno de los 22 cambios protegidos, métodos/líneas, justificación, impacto, pruebas y riesgos. El estado `PROPOSED_UNAPPROVED` de los envelopes anteriores sigue siendo histórico; la autorización actual está en este registro nuevo, sin alterar el sello aprobado.

## Referencias e integridad histórica

HEAD local: `dcd0f16a9506044f0665f39c9dd02788a55e94c2`. Referencia `origin/main`: `e750dd2c77972a4055dcbd7524d533ed10af84bb`. Ambas intactas, sin fetch. La base de las entradas es el HEAD dcd0 del inventario; su árbol equivale a la incorporación histórica 4b7be9dd según la comprobación local registrada. No se consultó ahora el main remoto ni producción. H9 usa literalmente origin/main, que además conserva diferencias históricas anteriores: no se confunde ese diff con las 19 modificaciones nuevas aprobadas aquí.

H5 recibe únicamente el bloque A4-11 al final; H9 únicamente la fila L9-126 después de L9-125. El verificador elimina exactamente esas adiciones y obtiene las versiones previas completas, con sus huellas y objetos Git originales. Se conserva todo el contenido anterior, incluidos anexos posteriores de H9. Las otras 41 entradas históricas/de guardas del manifiesto se verifican directamente sin excepción.

**Los verificadores y sellos antiguos no se corrigen.** El verificador histórico de 101 esperaba el conjunto previo exacto; el checksum histórico de c9 incluía H5/H9 completos. Sus comandos directos no describen el conjunto ampliado ni las versiones ahora añadidas. La comprobación nueva valida sus huellas en la vista histórica reconstruida y nunca presenta esos comandos antiguos como PASS sobre los documentos actuales. No es una excepción dentro de ninguna prueba de aislamiento.

## Matriz cerrada de los 22 cambios

Las pruebas referidas son corridas locales ya registradas, incluidas PostgreSQL y simuladores; no se ejecutaron de nuevo en esta ronda y no son mediciones del modelo comercial. Sus clases completas constan PASS; no se atribuye un conteo agregado a cada archivo. Los detalles de resultados y hashes de JUnit están en el JSON.

| Id | Ruta y métodos/líneas | Justificación e impacto | Pruebas registradas | Riesgo y límite | SHA-256 del contenido autorizado |
|---|---|---|---|---|---|
| H9-01 | `backend/app/Http/Controllers/Api/Internal/UltronController.php`<br>decide:89, commit:166, check:382 | Admitir el contrato inicial y vocabulario C9 de trazas sin cambiar rutas, autenticación ni permisos.<br>Impacto: El DTO conserva códigos válidos de Laravel/S3; una traza no concede autoridad comercial. | `Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCheckEndpointTest` (PASS registrado) | El transporte de metadatos no certifica la veracidad del modelo; códigos desconocidos continúan rechazados. | `fef28ef8ccd346d317eb87996dbece6360b33bade58f2ec092ed6378bbc90d50` |
| H9-02 | `backend/app/Jobs/SendUltronEventToN8n.php`<br>uniqueId:49, middleware:54, handle:59 | Evitar solapamientos locales del mismo evento y preservar la deduplicación ya existente.<br>Impacto: Se conserva exclusión por evento y reentrega segura del trabajo, sin cambiar workflow productivo ni activar tráfico. | `Tests\Unit\Marketing\Ultron\UltronDeliveryJobExclusionTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronTransportTimeoutSemanticsTest` (PASS registrado) | Un timeout puede repetir inferencia remota aunque conserve la clave y no duplique negocio local; no hay garantía de coste único. | `f3cdfcbffa740becebf18033ae194348c810491bd1b3d70a8317d9f04b1801c1` |
| H9-03 | `backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php`<br>decide:333, withCommercialPolicy:655, confirmedNeedText:723, withOfferedPlans:741, commercialDefects:764, pideElPanorama:1341 | Aplicar las decisiones expresas P1–P4 solo en el opt-in C9, con límites y autoridad sensible intactos.<br>Impacto: Recomendaciones por necesidades verificables, comparaciones oficiales y cobertura honesta; bloquea contradicciones demostradas antes del crítico. | `Tests\Unit\Marketing\Ultron\CommercialTurnPolicyC9Test` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | Los parsers y validaciones son conservadores: ambigüedades y paráfrasis no demostradas no quedan certificadas; no modifica la clasificación histórica de Gate 2. | `c0f65383122d97e798f07d4f0c8653a3cf829ebc66fc074021d3613d183894cb` |
| H9-04 | `backend/app/Services/Marketing/Ultron/ConversationMemoryService.php`<br>recordSentTurn:146 | Aprender hechos realmente aceptados para entrega desde el journal, en vez de beneficios del catálogo posterior.<br>Impacto: El parámetro interno acceptedPlans permite mantener memoria ligada al texto entregado y al catálogo de la aceptación. | `Tests\Feature\Marketing\UltronCommercialDeliveryReceiptTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialAtomicCommitTest` (PASS registrado) | Memoria redactada o truncada puede no ser fuente completa; C9 no la reutiliza como necesidad verificada sin las condiciones conservadoras. | `c76fa0b939d2fbaa6ed7d0365ca525c9b117bc8b8a4c118775f8bc65bdc3d931` |
| H9-05 | `backend/app/Services/Marketing/Ultron/LeadProfileService.php`<br>absorb:347, episodiosDe:501 | No atribuir al perfil comercial beneficios o planes que la respuesta aceptada nunca explicó.<br>Impacto: El aprendizaje utiliza hechos aceptados y deltas de memoria después del recibo; no adopta otro catálogo por una relectura tardía. | `Tests\Feature\Marketing\UltronCommercialDeliveryReceiptTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialAtomicCommitTest` (PASS registrado) | No se afirma aislamiento universal frente a todos los escritores históricos de metadata ni veracidad de inferencias del modelo. | `9931840dc7db9d429f5f378be7a501edfc647c1685c131a89976ec18b61efe55` |
| H9-06 | `backend/app/Services/Marketing/Ultron/Prompts/UltronListTurnPrompts.php`<br>selectForExecution:64, generalRuntimeDefinition:196, forExecution:225, executionJavascript:285 | Separar instrucciones de datos y retirar contradicciones de prioridad comercial/CTA en la proyección actual.<br>Impacto: Primer Composer, reintentos, estratega y crítico comparten P1–P4; bundle firmado histórico y selección c8/Legacy se conservan. | `Tests\Unit\Marketing\Ultron\Prompts\UltronListWritingGuidanceTest` (PASS registrado)<br>`Tests\Feature\UltronStudio\StudioCommercialGeneralRuntimeTest` (PASS registrado)<br>`Tests\Feature\UltronStudio\StudioCommercialPoliciesRuntimeTest` (PASS registrado) | Las instrucciones coherentes no garantizan calidad real del modelo; requiere una prueba pagada expresamente autorizada y aceptación posterior. | `a8ae9775a3d776aa258703a93d0602c376b229bd1e11fccc8825a945e957b79e` |
| H9-07 | `backend/app/Services/Marketing/Ultron/UltronCommercialCatalog.php`<br>capture:40, fromRows:58, hash:108, forPrompt:171, decisionFacts:224, comparisonScope:402, compareTotalPrices:440 | Capturar una sola fuente oficial elegible por canal y derivar hechos de beneficios, presupuesto y comparación sin divulgar precios al modelo.<br>Impacto: El hash de valores liga lista, referencias y validación; beneficios malformados son no disponibles, no hechos inventados. | `Tests\Unit\Marketing\Ultron\UltronCommercialCatalogTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialCatalogSnapshotTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialCatalogPgConsistencyTest` (PASS registrado) | Los locks protegen filas existentes, no inserciones fantasma ni cambios posteriores al último check; el catálogo vigente debe congelarse de nuevo para aceptación. | `40b02ce6db2213a870a6fb6366c4830b267a17f955e645ba4972f4a1e57da817` |
| H9-08 | `backend/app/Services/Marketing/Ultron/UltronCommercialDeliveryReceipt.php`<br>reconcile:29, hasNewerRecordedTurn:135, readContext:158 | Reconocer aceptación durable y reconciliar memoria/perfil sin reenviar ni consultar otro catálogo.<br>Impacto: Solo enseña hechos del journal y cuerpo aceptado; un recibo tardío no hace retroceder un turno posterior. | `Tests\Feature\Marketing\UltronCommercialDeliveryReceiptTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialAtomicCommitTest` (PASS registrado) | Una aceptación del proveedor y un recibo local pueden quedar temporalmente pendientes; no se afirma exactly-once externo. | `fb417584cd2d512539d532c8da517dc06934f43e2ecae364d73bbaa5d029df93` |
| H9-09 | `backend/app/Services/Marketing/Ultron/UltronCommercialEvidence.php`<br>inspect:52, targets:270, announcesBenefits:320, visibleProse:365 | Distinguir hechos existentes, autorizados y realmente desarrollados; detectar anuncios ausentes y atribuciones incorrectas con evidencia.<br>Impacto: Defectos comerciales demostrados tienen veto determinista; preguntas/citas/URLs no se convierten automáticamente en afirmaciones. | `Tests\Unit\Marketing\Ultron\UltronCommercialEvidenceTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | Detector conservador de familias verificables; ausencia de defecto no equivale a verificación semántica universal. | `7a97bff70ad7b9c7252b64bdc024a17f7f137e04e7fcf2b236ffd9fe3f922ac4` |
| H9-10 | `backend/app/Services/Marketing/Ultron/UltronCommitService.php`<br>commit:220, executeWithCommercialTransaction:244, stageCommercialDelivery:289, execute:338, resolvePlan:3324, finalise:4851 | Mantener catálogo/decisión coherentes y respuesta pura C9 atómica antes del POST, rechazando contradicciones incluso con crítico pass.<br>Impacto: Acción, estado, outbox y journal se preparan en transacción; proveedor se invoca después; conserva guardas de plan, herramientas y pagos. | `Tests\Feature\Marketing\UltronCommercialAtomicCommitTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronIndividualPlanBindingTest` (PASS registrado) | La atomicidad nueva se limita a respuestas puras C9 con APP opcional; envío externo y costes de inferencia no son exactly-once. | `51318218bf15cd431936f4a7b29b1a8837e7b14146f5480dec20790703da5bfc` |
| H9-11 | `backend/app/Services/Marketing/Ultron/UltronDecideService.php`<br>politicaDelTurno:252, listaDelPanorama:320, decide:397 | Construir presupuesto y contexto autorizado desde la misma captura, antes de inferir, con política P1–P4 y token ligado al catálogo.<br>Impacto: Laravel decide elegibilidad, alcance y ranura oficial; el modelo recibe hechos pertinentes sin cifras monetarias reservadas. | `Tests\Feature\Marketing\UltronCommercialCatalogSnapshotTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | El contexto es válido respecto de la captura, no una garantía perpetua ante cambios posteriores; requiere detección de deriva en check/commit. | `7948a1cb3b8dfd43c16741b65f8779521aa8f4a94d2b2ddb3dd2613e5a692d3d` |
| H9-12 | `backend/app/Services/Marketing/Ultron/UltronDraftCheck.php`<br>inspect:201, individualPlanId:282, individualPlanDefect:298, expandido:339 | Compartir validación determinista de contrato, catálogo y vínculo de cotización individual en la comprobación de solo lectura.<br>Impacto: C9 con CC no rellena marcadores individuales con plan por defecto ni relee un precio fuera del snapshot; no vinculado permanece literal e inválido. | `Tests\Feature\Marketing\UltronIndividualPlanBindingTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCheckCommitParityTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCheckEndpointTest` (PASS registrado) | El commit conserva sus 422; una predicción fallback del laboratorio significa no entregable, no acredita un respaldo realmente enviado. Histórico sin CC conserva su contrato. | `a3da942cf0fd6cb13788822be060f9b23fbe4183f21def9829fdbb5c306cbd35` |
| H9-13 | `backend/app/Services/Marketing/Ultron/UltronDraftDefects.php`<br>of:100, commercialDefects:223, incompleteEnding:250, ofPolicy:292, isListFinal:364 | Reunir defectos de longitud, cierre, hechos y cobertura antes del arbitraje de lista firme y del tope de transporte.<br>Impacto: Un defecto confirmado impide que Gate 2 convierta el candidato en éxito por aviso blando, incluso en el tercer intento. | `Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado)<br>`Tests\Unit\Marketing\Ultron\UltronDraftDefectsTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronIndividualPlanBindingTest` (PASS registrado) | Mantiene ocho defectos máximos y clasificación histórica; detección conservadora no reemplaza revisión comercial de respuestas reales. | `30397b5fe1d67acabbe416b98f6747361473eac45dd785e32aad455a55c13376` |
| H9-14 | `backend/app/Services/Marketing/Ultron/UltronListReplySchema.php`<br>schema:47, javascript:93, strategyRequiresApp:120 | Restringir formalmente un reply_draft completo con patrones simples y maxLength derivado del presupuesto exacto.<br>Impacto: La prosa anterior y posterior comparte un límite; conserva marcador original y reserva APP, con paridad PHP/JavaScript. | `Tests\Unit\Marketing\Ultron\UltronListReplySchemaTest` (PASS registrado)<br>`Tests\Unit\UltronStudio\StudioLabEngineBoundedTransportTest` (PASS registrado) | El contador comercial excluye URLs y no equivale a320 caracteres físicos; la aceptación real y calidad no se deducen de pruebas offline. | `0e4c38dae51ab0a7ee3f14e4aae6cafae9ade47d0653b46c25783e8d736eea5a` |
| H9-15 | `backend/app/Services/Marketing/Ultron/UltronRegenerationNotes.php`<br>explicitListNote:350, merge:425, entrada:496 | Comunicar los mismos límites, sintaxis y códigos cerrados a los reintentos sin instrucciones comerciales contrapuestas.<br>Impacto: Distingue vocabulario histórico S2 y actual C9; mensajes de regeneración conservan lista completa y presupuesto. | `Tests\Unit\Marketing\Ultron\UltronRegenerationNotesTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | Notas limitadas a500 caracteres son diagnóstico, no reparación del borrador ni prueba de éxito del modelo. | `5eb308a16ad7cba61b1c6e389a8b02b4fa109ad163cdb2baa5a4d73d7386746e` |
| H9-16 | `backend/app/Services/Marketing/Ultron/UltronRegenerationTrace.php`<br>forMetadata:59, reescrituras:82 | Conservar en las trazas los defectos actuales y reintentos sin perder causalidad en el DTO de commit.<br>Impacto: Los códigos nuevos no desaparecen al registrar la decisión; no modifican permisos ni decisiones del backend. | `Tests\Unit\Marketing\Ultron\UltronRegenerationTraceTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | Una traza incompleta o histórica no certifica coste único ni veracidad comercial; no se reescriben resultados anteriores. | `549c17202cd5064add65263afebf173d7e0e33e9c0599a16e9cb6b4f874394e7` |
| H9-17 | `backend/app/Services/Marketing/Ultron/UltronReplyEnding.php`<br>defect:34, javascript:139 | Detectar cierres evidentemente inconclusos como la pregunta fallida, sin completar ni puntuar automáticamente.<br>Impacto: Rechaza familias conservadoras en PHP y JavaScript y acepta mensajes completos sin pregunta o punto cuando corresponde. | `Tests\Unit\Marketing\Ultron\UltronReplyEndingTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronIncompleteEndingFlowTest` (PASS registrado) | No es un verificador gramatical universal ni asegura naturalidad de generación real. | `449219365bca0dafe10019ebbbaa119cd056a336bb3d8846285080c3c0c60348` |
| H9-18 | `backend/app/Services/Marketing/Ultron/UltronReplyOrigin.php`<br>classify:169, modelCalls:234, comprobacionDelDescartado:312, codigos:335 | Clasificar procedencia sin atribuir al modelo inserciones, recortes, respaldos o candidatos rechazados.<br>Impacto: Preserva los códigos y comprobación del original para cómputos auditables; las métricas no fabrican éxito. | `Tests\Unit\Marketing\Ultron\UltronReplyOriginTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | Clasificar origen no demuestra que un proveedor haya enviado el mensaje ni que la inferencia se ejecutara exactamente una vez. | `75616a3162156555d41f42491ff961c6f5a92fb96189098ec0708391010ee732` |
| H9-19 | `backend/app/Services/Marketing/Ultron/UltronTurnPolicyReader.php`<br>read:63 | Leer la política actual con opt-in C9 interno y el mismo catálogo, conservando el comportamiento histórico por defecto.<br>Impacto: La comprobación de solo lectura usa la autoridad que el commit calcularía; el texto del cliente no habilita el flag. | `Tests\Feature\Marketing\UltronCheckEndpointTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCheckCommitParityTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialContractFlowTest` (PASS registrado) | Depende de un caller autenticado y CC válido; nunca debe inferirse autoridad de JSON o instrucciones del cliente. | `3979e3d90b748dde16b2ce3a6f42592b08fc64f6fed55ad5d6abb1846da6b5e0` |
| WHATSAPP-01 | `backend/app/Jobs/ProcessMetaWebhookEvent.php`<br>uniqueId:61, middleware:66, handle:74, process:125 | Conservar exclusión de ejecución sin el tombstone de ShouldBeUnique que impedía recuperar eventos pendientes.<br>Impacto: El mismo evento no procesa efectos en paralelo y puede recuperarse cuando el primer job no llegó a ejecutarse. | `Tests\Feature\Marketing\MetaWebhookReplayExclusionTest` (PASS registrado)<br>`Tests\Unit\Marketing\Ultron\UltronDeliveryJobExclusionTest` (PASS registrado) | Es un cambio compartido de WhatsApp, separado de H9; reentrega externa exige deduplicación durable y no constituye exactly-once. | `adeb2c61182c2d82c0a06f8b9271dac75d55c69b3bfe726f1b4ac1e25a602326` |
| WHATSAPP-02 | `backend/app/Services/Marketing/MarketingMessageDispatcher.php`<br>dispatchWhatsapp:41, deliverPrepared:209, preparedDeliveryRefusal:236 | Separar preparación transaccional y envío de respuestas C9, manteniendo la comprobación de permisos y estado antes de entregar.<br>Impacto: Outbox/acción quedan durables antes de contactar Meta y la entrega preparada revalida las condiciones actuales. | `Tests\Feature\Marketing\UltronCommercialAtomicCommitTest` (PASS registrado)<br>`Tests\Feature\Marketing\OutboxConcurrencyRecoveryTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialDeliveryReceiptTest` (PASS registrado) | El camino compartido mantiene soporte histórico; no cubre atomicidad universal de herramientas o respuestas ajenas a la transacción pura C9. | `f3301eeb8e3813c9d9980b0533a5c30ec5ad1c529807546a03f453735b8c4f4b` |
| WHATSAPP-03 | `backend/app/Services/Marketing/WhatsappOutboxService.php`<br>deliver:91, deliverLocked:111, claim:343, reconcileReceipt:315, unknown:402, recoverReceipts:574 | Reclamar de forma persistida, no reenviar aceptados y recuperar recibos sin repetir POST ni reintentar masivamente backlog.<br>Impacto: Se distingue queued/in-flight/unknown/aceptado, con lease y recuperación acotada del protocolo actual. | `Tests\Feature\Marketing\OutboxConcurrencyRecoveryTest` (PASS registrado)<br>`Tests\Feature\Marketing\OutboxPostgresConcurrencyTest` (PASS registrado)<br>`Tests\Feature\Marketing\UltronCommercialDeliveryReceiptTest` (PASS registrado) | Timeout ambiguo queda unknown y puede requerir intervención; TTL no prueba rechazo del proveedor y no se afirma entrega exactly-once. | `31596a6be93006c3a41d7ff7a392238c5d296096d9ef1da8629e1734052e0f61` |

## Cinco soportes documentales separados

Las 101 rutas anteriores quedan inmutables. Este registro agrega exactamente cinco rutas de soporte, sin cambios funcionales: H5 (solo adición), H9 (solo fila), esta acta, el registro JSON y el sello. El conjunto local esperado es **101 + 5 = 106**, no un nuevo paquete funcional autorizado de 106.

- `backend/docs/ultron-studio/ULTRON_STUDIO_H5_CONTRACT.md`
- `backend/docs/ultron-studio/ULTRON_STUDIO_H9_CONTRACT.md`
- `backend/docs/ultron-studio/plans/informes-h9/enmienda-h9-whatsapp-pt17-p1-p4.md`
- `backend/docs/ultron-studio/plans/informes-h9/pt17-p1-p4-manifiesto-autorizado.json`
- `backend/docs/ultron-studio/plans/informes-h9/pt17-p1-p4-enmienda.sha256`

El JSON no intenta contener su propia huella. El fichero SHA-256 sella los otros cuatro documentos y no se incluye a sí mismo. Las preimágenes y la evidencia de comprobación están en `backend/storage/test-results/pt17-enmienda-documental-20261125/`, fuera del conjunto versionado, con las mismas huellas que los objetos Git originales.

## Guardas, pruebas y prohibiciones

H9/OutreachIsolationTest:374 y MetaTemplateRoutesTest:388 siguen **FAIL** según la validación funcional congelada: 20.656 casos, 757.180 aserciones, 19.958 aprobados, dos fallos, cero errores y 696 omisiones. Las pruebas originales y sus referencias permanecen intactas. Meta compara el HEAD local; no consulta el commit desplegado en el VPS. Una enmienda documental no convierte ninguno de estos FAIL en PASS. No se omite una prueba ni se introduce tolerancia o allowlist.

No se repite la suite ni se realiza una medición por esta ronda documental. Se preservan como evidencia histórica las corridas PostgreSQL (125/1.559) y E2E con proveedor simulado (1/79), ambas PASS, sin reutilizarlas como respuestas reales del modelo. S2 y S3 no cambian; S3 local continúa inactivo y con MCP deshabilitado. No se infiere el estado del n8n remoto de un artefacto local.

Esta autorización no incluye commit, push, merge, llamadas pagadas, nueva aceptación, deploy, cambios productivos, n8n, Legacy, publicaciones, tráfico, límites de gasto ni criterios. Se mantienen el FAIL de las mediciones históricas y los umbrales: 17/20 finales válidos del modelo, 12/20 primeros válidos, 320 caracteres comerciales y cero graves, recortes o fallbacks injustificados. Inserciones, reparaciones y fallbacks no cuentan como éxitos del LLM.

Riesgos no dispensados: el contador comercial excluye URLs; un timeout puede repetir inferencia aunque no duplique efectos locales; la validación semántica es conservadora; los locks existentes no garantizan ausencia de phantoms ni exactly-once externo. Esta acta no cambia ni aprueba silenciosamente otra política.

## Procedimiento técnico siguiente

1. Conservar este cierre y su verificación. Solicitar autorización Git separada; la presente no la concede.
2. Antes de cualquier incorporación futura, comprobar main remoto y disparadores de despliegue mediante el preflight autorizado. Comparar con la base revisada y detenerse ante cambios no evaluados.
3. Incorporar legítimamente el paquete exacto y sus registros, según las protecciones. Un commit limpio autorizado permite ejecutar la comparación Meta contra su HEAD; el cierre H9 exige incorporación real autorizada a main y actualización legítima de origin/main. Ejecutar entonces las guardas originales; no presumir PASS ni manipular la referencia para producirlo. Mantener los resultados rojos previos.
4. Preparar la candidata de aceptación en un entorno aislado/local que ejecute el PHP revisado, con identidad Draft persistida y autor/revisor legítimos, snapshot oficial vigente y presupuesto completo congelados. La identidad local preparada `2407f9b7-1726-471f-a049-8bea5f8b4d2e` no se presenta como UUID backend. No enviar las nueve plantillas al laboratorio productivo antiguo ni desplegar anticipadamente para habilitar la aceptación.
5. Solicitar gasto explícito y acotado para compatibilidad/calidad mínima y, separadamente, para los 20 principales + cinco controles en nueve lotes originales. No reciclar importes/autorizaciones, elevar límites, reintentar automáticamente ni reabrir la medición cerrada.
6. Solo tras aceptación real e integración satisfactoria, preparar preflight productivo, backups, par Laravel/S3 compatible, drenaje y propietario único de webhook; obtener la confirmación final antes de producción. Esta ronda no ejecuta ninguna de esas operaciones.

## Comprobación reproducible sin escrituras

Desde la raíz del repositorio, comprobar los cuatro documentos sellados:

```sh
shasum -a 256 -c backend/docs/ultron-studio/plans/informes-h9/pt17-p1-p4-enmienda.sha256
```

El siguiente verificador comprueba el paquete original, los 22 cambios, la aditividad, historia, pruebas citadas, conjunto exacto de 106 y referencias. No inicializa Laravel, no llama a proveedores ni actualiza Git. Se aplica al estado local anterior a una integración futura; después se requiere el nuevo preflight autorizado, no alterar estos parámetros para fabricar PASS.

```python
"""Read-only verification of the approved 101 files and five documentary records.

Run from the repository root, before any separately authorised Git integration.
No provider, Laravel bootstrap, reference update, source write or guard bypass.
"""
from pathlib import Path
import hashlib
import json
import subprocess

REGISTRY = 'backend/docs/ultron-studio/plans/informes-h9/pt17-p1-p4-manifiesto-autorizado.json'
EXPECTED_PACKAGE = '23d57a5906c9ddef5a72439dcdae1aaeebce317d64957b102b37d9ebc10a7221'
EXPECTED_H9 = '26296447a5e217a3208a5e4996e149971f98838c2514424787d82314528c3078'
EXPECTED_WHATSAPP = '07f0b25b82fd51378e3dcee770e60724742ddc0964f565bd352c7dee57d2a2db'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def canonical(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()


def git(*args):
    return subprocess.check_output(['git', *args])


m = json.loads(Path(REGISTRY).read_text())
assert m['amendmentId'] == 'PT17-P1P4-H9-WA-1'
assert m['status'] == 'CLOSED_DOCUMENTARY_APPROVAL_ONLY'
assert m['authorization']['ownerApproved'] is True
assert m['authorization']['verbatimSha256'] == sha(m['authorization']['verbatim'].encode())
assert m['authorization']['scope']['packageCanonicalSha256'] == EXPECTED_PACKAGE
assert m['authorization']['futureChangesAuthorized'] is False
assert m['authorization']['otherPackageFilesGrantedException'] is False
assert not any(m['authorization']['operationsAuthorized'].values())
assert m['guardState']['H9'] == m['guardState']['MetaTemplateRoutesTest'] == 'FAIL'
assert m['guardState']['newGuardExecutionClaimed'] is False
assert m['commercialAcceptance']['historicalStatus'] == 'FAIL'
assert m['commercialAcceptance']['newMeasurementExecuted'] is False

source_info = m['sourceFrozenManifest']
assert sha(Path(source_info['path']).read_bytes()) == source_info['sha256']
frozen = json.loads(Path(source_info['path']).read_text())
assert m['packageManifest'] == frozen['entries']
assert len(m['packageManifest']) == 101
assert sha(canonical(m['packageManifest'])) == EXPECTED_PACKAGE
assert m['counts'] == frozen['counts']
assert len(m['protectedChanges']) == 19
assert len(m['sharedWhatsappChanges']) == 3
assert [x['binding'] for x in m['protectedChanges']] == frozen['protectedChanges']
assert [x['binding'] for x in m['sharedWhatsappChanges']] == frozen['sharedWhatsappChanges']
assert sha(canonical(frozen['protectedChanges'])) == EXPECTED_H9
assert sha(canonical(frozen['sharedWhatsappChanges'])) == EXPECTED_WHATSAPP
for change in m['protectedChanges'] + m['sharedWhatsappChanges']:
    assert change['justification'] and change['impact'] and change['risks'] and change['tests'] and change['methods']
    for test in change['tests']:
        assert Path(test['path']).is_file()
        assert sha(Path(test['path']).read_bytes()) == test['sha256']
    for method in change['methods']:
        lines = Path(change['binding']['path']).read_text().splitlines()
        assert 'function ' + method['method'] + '(' in lines[method['line'] - 1]

bindings = m['packageContentBindings']
assert len(bindings) == 101 and len({x['path'] for x in bindings}) == 101
assert {x['path'] for x in bindings} == {x['path'] for x in frozen['entries']}
for entry in bindings:
    data = Path(entry['path']).read_bytes()
    assert sha(data) == entry['sha256'] and len(data) == entry['bytes'], entry['path']
for entry in frozen['entries']:
    if entry['currentSha256'] is not None:
        assert sha(Path(entry['path']).read_bytes()) == entry['currentSha256']
    if entry['baseSha256'] is not None:
        assert sha(git('show', m['references']['HEAD'] + ':' + entry['path'])) == entry['baseSha256']

restored = {}
for addition in m['documentarySupport']['additiveChanges']:
    data = Path(addition['path']).read_bytes()
    added = addition['addedText'].encode()
    assert sha(data) == addition['afterSha256']
    if addition['mode'] == 'append_at_end':
        assert data.endswith(added)
        before = data[:-len(added)]
    else:
        assert addition['mode'] == 'insert_single_row_after_anchor'
        anchor = addition['anchorText'].encode()
        assert data.count(anchor + added) == 1 and data.count(added) == 1
        before = data.replace(anchor + added, anchor, 1)
    assert sha(before) == addition['beforeSha256']
    assert before == git('show', m['references']['HEAD'] + ':' + addition['path'])
    restored[addition['path']] = before
assert len(restored) == 2
for entry in m['guardAndHistoricalRecordIntegrity']:
    data = restored[entry['path']] if entry['path'] in restored else Path(entry['path']).read_bytes()
    assert sha(data) == entry['sha256'], entry['path']

# Historical seal is unchanged. Verify it against the preserved historical
# view; do not claim its direct checksum command matches amended H5/H9 now.
historical = m['historicalDocumentSeal']
assert sha(Path(historical['path']).read_bytes()) == historical['sha256']
old_seal_count = 0
for line in Path(historical['path']).read_text().splitlines():
    expected, name = line.split(None, 1)
    name = name.strip().lstrip('*')
    data = restored[name] if name in restored else Path(name).read_bytes()
    assert sha(data) == expected, name
    old_seal_count += 1

checksum_path = m['documentarySupport']['checksumPath']
checksum_lines = Path(checksum_path).read_text().splitlines()
expected_documents = set(m['documentarySupport']['additionalPaths']) - {checksum_path}
checked_documents = set()
for line in checksum_lines:
    expected, name = line.split(None, 1)
    name = name.strip().lstrip('*')
    assert sha(Path(name).read_bytes()) == expected, name
    checked_documents.add(name)
assert checked_documents == expected_documents and len(checked_documents) == 4
assert sha(Path(m['documentarySupport']['actaPath']).read_bytes()) == m['documentarySupport']['actaSha256']

for ref, expected in m['references'].items():
    assert git('rev-parse', ref).decode().strip() == expected
actual = {x.decode() for x in git('diff', '--name-only', '-z', 'HEAD').split(b'\0') if x}
actual |= {x.decode() for x in git('ls-files', '--others', '--exclude-standard', '-z').split(b'\0') if x}
assert actual == {x['path'] for x in bindings} | set(m['documentarySupport']['additionalPaths'])
assert len(actual) == 106
workflow = json.loads(Path('n8n/flujos/ultron-studio-s3/flujo-s3.json').read_text())
assert workflow['active'] is False and workflow['settings']['availableInMCP'] is False
assert sha(Path('backend/tests/Feature/UltronStudio/OutreachIsolationTest.php').read_bytes()) == sha(git('show', 'HEAD:backend/tests/Feature/UltronStudio/OutreachIsolationTest.php'))
assert sha(Path('backend/tests/Feature/UltronStudio/MetaTemplates/MetaTemplateRoutesTest.php').read_bytes()) == sha(git('show', 'HEAD:backend/tests/Feature/UltronStudio/MetaTemplates/MetaTemplateRoutesTest.php'))
print(json.dumps({'result': 'PASS_DOCUMENTARY_AMENDMENT_INTEGRITY_ONLY',
    'amendmentId': m['amendmentId'], 'approvedPackageFilesVerified': 101,
    'protectedH9Changes': 19, 'sharedWhatsappChanges': 3, 'additionalDocumentaryPaths': 5,
    'currentPaths': 106, 'historicalRecordsVerified': len(m['guardAndHistoricalRecordIntegrity']),
    'historicalDocumentChecksumsVerifiedInPreservedView': old_seal_count,
    'priorContractBytesReconstructedExactly': True, 'guardsUnchanged': True,
    'referencesUnchanged': True, 'guardState': m['guardState'],
    'paidCalls': 0, 'productionWrites': 0, 'gitMutations': 0,
    'readyForGitIntegration': False, 'readyForProduction': False}, ensure_ascii=False, indent=2))
```

**Cierre:** enmienda documental registrada; H9 y Meta FAIL; aceptación real pendiente; NOT READY para integración o producción.
