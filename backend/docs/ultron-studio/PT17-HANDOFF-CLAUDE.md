# PT-17 — Handoff definitivo de Codex a Claude Code

**Continuación prevista: 28 de noviembre de 2026.** Checkpoint preparado el 26-11-2026 UTC / 25-11-2026 en Bogotá. Esta transferencia es documental y local: no incorpora funcionalidades, no autoriza gasto, Git ni producción.

**Estado: implementación local terminada y verificada; NOT READY para integración/publicación.** H9 y Meta conservan FAIL legítimos. PT-17 conserva su aceptación comercial histórica FAIL. Ninguna prueba offline ni probe mínimo constituye aceptación nueva.

## 1. Leer primero y preservar

1. Este documento y `PT17-HANDOFF-CHECKPOINT.json`, en este directorio.
2. `plans/informes-motores/pt17-coherencia-comercial-local.json`: cierre técnico completo, métodos/líneas, causas, resultados y riesgos.
3. `plans/informes-h9/pt17-coherencia-comercial-manifiesto-propuesto.json`: 115 rutas y nueve cambios H9 adicionales **no aprobados documentalmente**.
4. `plans/informes-h9/enmienda-h9-whatsapp-pt17-p1-p4.md`, `ULTRON_STUDIO_H5_CONTRACT.md` (A410-3/A411) y `ULTRON_STUDIO_H9_CONTRACT.md` (L9-125/L9-126).
5. Evidencia final `backend/storage/test-results/pt17-coherencia-comercial-20261125/`.

No reiniciar el diagnóstico, cambiar de arquitectura, crear otro compilador, afinar prompts especulativamente ni repetir baterías masivas por rutina. Leer las pruebas fallidas intermedias junto con sus correcciones y las ejecuciones finales. Conservar todos los archivos sin commit y sin rastrear.

**Precedencia de instrucciones:** la petición del propietario que creó este handoff fija que Valera son **15 entradas durante 30 días, NO acceso ilimitado**. Esto resuelve la ambigüedad comercial que el informe anterior dejaba pendiente; no editar retroactivamente ese informe sellado. El texto contradictorio del CRM y el seeder requieren una autorización posterior específica para modificarlos; esta transferencia no la concede.

## 2. Identidad exacta de Git y del worktree

| Dato | Valor verificado al transferir |
|---|---|
| Repositorio/worktree de trabajo | `/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/pt17-contrato-inicial/Iron-Body` |
| Rama ACTUAL | `fix/pt17-limite-generacion` |
| HEAD | `dcd0f16a9506044f0665f39c9dd02788a55e94c2` |
| `origin/main` LOCAL | `e750dd2c77972a4055dcbd7524d533ed10af84bb` |
| `main` LOCAL | `70e1b17563ca707aaa2327ceb48cad3e437948fd` |
| Integración histórica autorizada y desplegada | `4b7be9dd1780226a0febdc229dbe8f760cc25482` |
| Git común | `/Users/alejodev/Documents/Dev/IRON_BODY/Iron_Body_Crm/Iron-Body/.git` |
| Git de este worktree | `.../.git/worktrees/Iron-Body45` |
| Paquete ANTES de esta transferencia | 115 rutas: **50 modificadas, 65 sin rastrear, 0 en staging** |

El nombre del directorio conserva «contrato-inicial», pero la rama real ya es `fix/pt17-limite-generacion`. No regresar a `fix/pt17-contrato-inicial`, ni abrir el worktree principal de `main` para continuar. Hay otros worktrees; no modificarlos.

`origin/main` es deliberadamente una referencia local histórica. **No equivale al HEAD remoto real ni al despliegue actual.** En esta transferencia no se consultó GitHub ni se hizo fetch. No mover referencias para obtener un PASS. Commit, push (incluido a la rama), merge, auto-merge y deploy requieren nueva autorización: no se ejecutaron para este paquete.

Inventario de 115 verificado antes del handoff:

- SHA canónico de bindings: `dbab28f6b6f20dbf6af429d3edec4e997b4014e3f9a76c756241058b8530f855`.
- SHA del sello `pt17-coherencia-comercial-propuesto.sha256`: `376ccb1b5ab5eeadbe2061a67012d3644be1e0d8dcc1b3021c365fd5f9295ba1`.
- La corrección final de coherencia afecta 26 rutas funcionales/pruebas/artefacto; tiene tres soportes nuevos dentro de esas 115. El manifiesto contiene las huellas anteriores, posteriores y de cada parche.
- Esta transferencia agrega **cuatro soportes separados**: este Markdown, JSON de checkpoint, verificador Python y sello de handoff. Total esperado después: **119 rutas sucias = las 115 intactas + cuatro soportes**. No se amplía la aprobación funcional ni H9.

## 3. Persistencia: código, archivos ignorados y checkpoint

Checkpoint privado fuera de todos los worktrees:

`/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/pt17-handoff-claude-20261126T042533Z/`

Contiene `PRE-HANDOFF-GIT.json`, `WORKTREES.txt`, `CANDIDATES.json`, `CONTENTS.json`, `PT17-CHECKPOINT.tar.gz`, `SHA256SUMS`, los escaneos de secretos y `CHECKPOINT-VERIFICATION.json`. El archivo conserva las 115 rutas, los cuatro soportes del handoff, informes/fixtures/generadores, y evidencias PT-17 seleccionadas con sus rutas y bytes originales. Leer `CONTENTS.json` para el conjunto exacto.

**Los resultados en `backend/storage/test-results/` están ignorados por Git. Un commit o push no los preservará.** No ejecutar `git clean`, reset, stash, checkout restaurador, limpieza de storage ni regeneración sobre evidencias. El checkpoint es una copia local adicional; no es backup remoto ni protección frente a pérdida del disco. Mantenerlo privado.

Exclusiones deliberadas del checkpoint: `.env`, claves privadas, ficheros de credenciales/DB, `.git`, dependencias `vendor/node_modules`, cachés, y el clon auxiliar completo `pt17-c9-main-integracion` (reproducible desde los commits históricos). Ese clon permanece intacto donde estaba. No exportar configuración personal de Claude, SSH, llaveros ni secretos de producción. Se preservan los resultados históricos de integración existentes en las evidencias superiores.

No se vuelca ni migra ninguna base de datos en esta transferencia. El Draft aislado tiene evidencias completas de contenido/contexto; su DB local original se deja intacta, con su identidad documentada más abajo.

## 4. Arquitectura existente y responsabilidades

```mermaid
flowchart TD
  A[CRM: plans y reglas operativas] --> B[Laravel: captura elegible y sello del catálogo]
  B --> C[Hechos canónicos: comunicables, límites, condiciones y conflictos]
  C --> D[Decide / LabContext: contexto mínimo y contrato de generación]
  D --> E[n8n S3 / laboratorio PHP]
  E --> F[OpenAI: Strategist y Composer]
  F --> G[Check determinista Laravel]
  G --> H[Crítico / hasta dos reintentos]
  H --> I[Commit: original y expansión final, catálogo vigente]
  I --> J[Transacción: acción, conversación y outbox]
  J --> K[Despachador: permisos, deduplicación y entrega]
  K --> L[WhatsApp, únicamente si el entorno autorizado lo permite]
```

| Componente real | Responsabilidad |
|---|---|
| `app/Models/Plan.php`, `Services/Membership/PlanAccessRules.php` | Fuente de elegibilidad y acceso operativo: vigencia, entradas, días y franjas. No editados por la corrección final. |
| `Services/Marketing/Ultron/UltronCommercialCatalog.php` | Captura única, procedencia cruda, sello de valores originales, contexto por intención, recomendaciones/comparaciones verificables. |
| `UltronPlanCommercialFacts.php` | Separa texto fuente, beneficios comunicables/cuarentena, límites, condiciones y conflictos. No reescribe el CRM. |
| `UltronCommercialLimitClaims.php` | Gramática determinista acotada por dimensión; no detector universal ni lista de palabras prohibidas. |
| `UltronCommercialEvidence.php` | Distingue datos existentes/autorizados/desarrollados; detecta incoherencia, atribución y límites incompatibles. Soporte operativo atómico evita falsos rechazos sin inventar filas de beneficios. |
| `UltronDecideService.php` / `Services/UltronStudio/StudioLabEngineContext.php` | Misma autoridad de catálogo, selección, presupuesto y proyecciones PHP/laboratorio. |
| `UltronListTurnContract.php` / `UltronListReplySchema.php` | Lista oficial antes de generar, presupuesto exacto de composición, `pattern + maxLength`, marcadores originales. |
| `Prompts/UltronListTurnPrompts.php` | Instrucciones coherentes por turno, prioridades P1–P4, concisión y cierre completo. |
| `UltronDraftCheck.php` / `UltronDraftDefects.php` | Validación del original, nombres fuera del marcador, longitud, cierre, política y factualidad, en todos los intentos. |
| `StudioLabEngineFlow.php` / `StudioLabEngineTransport.php` | Recorrido de siete nodos de rol: Strategist, tres Composers y tres críticos; instrucciones/contexto separados en Responses API. |
| `StudioListN8nFlow.php` | Generador oficial de S3. La semántica comercial determinista está en Laravel; S3 consume check/códigos, no duplica un parser semántico JS. |
| `StudioLabEngineCheck.php` / `StudioLabEngineCase.php` | Gates/juzgamiento determinista; contradicción confirmada no se degrada a warning ni criticAdvisory. |
| `StudioLabPrompts.php::engineJudgeFacts()` | Juez recibe hechos canónicos; `benefits_complete`/`incomplete` explícitos. Accede al motor por puente puro de Flow para respetar la guarda de aislamiento. |
| `UltronCommitService.php` | Token real verificado, captura vigente, rechazo independiente del crítico sobre original y final renderizado. Transacción antes de preparar outbox. |
| `UltronCommercialDeliveryReceipt.php`, `WhatsappOutboxService.php`, `MarketingMessageDispatcher.php` | Recibo/origen, salida durable, revalidación, deduplicación y recuperación segura. |
| `ProcessMetaWebhookEvent.php`, `SendUltronEventToN8n.php` | Eventos, exclusión de replays y recorrido existente hacia n8n. Los cambios compartidos de WhatsApp pertenecen al paquete anterior autorizado documentalmente. |

Las rutas cortas de la tabla son relativas a `backend/app/`. Métodos y líneas exactas están en `responsibilitiesAndMethods` del informe final; usar su manifiesto para las huellas, no números de línea copiados de informes anteriores.

S3 local: `n8n/flujos/ultron-studio-s3/flujo-s3.json`, **53 nodos, `active:false`, `settings.availableInMCP:false`**. Generador único: `backend/docs/ultron-studio/ops/motores/generar-flujo-s3.php`. No regenerarlo por rutina durante el handoff: el test de generación comprueba equivalencia sin necesidad de modificar el archivo sellado.

S2 local: `n8n/flujos/ultron-studio-s2/flujo-s2.json`, SHA `860aecfa7344ba335c23e16ac00645bdf84665644c39fd41c718906e87e93c27`. Intacto. Gates y detector histórico, `UltronPromptBase`, compilador 9, `Plan`, reglas de acceso y seeder tienen evidencia de preservación en `unchanged-contracts-final.json`.

## 5. Causas ya resueltas: no volver a investigarlas desde cero

1. **c8 no comunicaba el contrato inicial completo.** Composer recibía instrucciones contradictorias de cotización individual/lista, desconocía presupuesto de la expansión oficial; transporte mezclaba instrucciones y contexto. C9 creó una ruta especializada conservando Gates y comportamiento histórico firmado.
2. **c9 comunicaba una cota sin imponerla al esquema.** Se analizaron 53 borradores reales; los 15 casos principales ejecutados fallaron por longitud. El corpus incluye un control válido de 316 caracteres: no afirmar que los 53 excedieron el contrato. Se conservaron presupuestos exactos y se impuso `pattern + maxLength`; una expresión de10.990 bytes produjo HTTP500 en pruebas. No insistir con esa expresión ni repetirla sin diagnóstico nuevo.
3. **Cierre incompleto y relleno editorial.** Se separó máximo técnico de objetivo orientativo, se hizo opcional la pregunta/CTA y se añadió rechazo conservador de frases inconclusas, sin recortar/completar/puntuar automáticamente.
4. **Datos existentes no equivalen a datos desarrollados.** Anunciar «beneficios principales» seguido sólo de nombres/precios es incoherencia editorial; comparar la respuesta original con hechos autorizados, no suponer que la lista expande beneficios.
5. **Fuente contradictoria de Valera.** `access_mode=entries`, `entry_credits=15`, `duration_days=30`, junto con primer beneficio «Acceso ilimitado al gimnasio». Se transmitía texto literal incompatible sin precedencia; no era una invención sin origen en CRM. El seeder contiene la misma frase genérica en `BENEFITS_LITE` y conserva una vigencia histórica de15 días para Valera. No se ejecutó ni editó. La migración `2026_09_29_000001_add_access_rules_to_plans_table.php` explica15 entradas dentro de un mes. Autores de edición están NULL: no atribuir la escritura a una persona o ejecución concreta.
6. **Fugas adicionales de contexto:** `active_plans`, `commercial_facts`, `plans_overview`, `novelty`, juez y prosa heredada de `base_decision.reply`. Ahora se proyectan hechos coherentes y necesarios, y se excluye esa prosa del payload C9 actual.
7. **Comparación/frecuencia leía claves inexistentes:** `access_days/access_windows` frente al contrato normalizado `days/windows`. Corregido y probado; no reconstruir reglas de acceso.
8. **Commit final calculaba evidencia sin vetar todos sus defectos.** Ahora original y cuerpo final son rechazados dentro de la transacción antes del envío.
9. **Casos adversarios corregidos:** citas propias frente a citas del cliente, negaciones locales, sujetos coordinados/excepciones, rangos de días/horas, duración de app/rutina frente a membresía y alcance ambiguo no respaldado.
10. **Falso positivo de soporte literal:** acceso ilimitado operativo verdadero puede afirmarse aunque no esté duplicado como beneficio textual. Se admite sólo hecho operacional atómico verificado, nunca un beneficio compuesto. `UltronBenefitAttribution` histórico sigue intacto; sus callers C9 firmados usan un filtro estrecho. El commit utiliza `$token['extra']['sp']` real y la captura interna C9, no una variable inexistente ni otra lectura legacy del catálogo.

En12 planes elegibles de la captura, Valera fue el único conflicto de acceso demostrado. Semana(id2) y Mensual(id4) tienen texto de beneficios malformado: se conserva `benefits_available=false`, sin repararlo ni ocultar sus precios elegibles.

## 6. Contrato comercial vigente y decisiones del propietario

- **P1, consultas mixtas:** responder necesidades expresadas, priorizar lo solicitado, no omitir preguntas importantes ni inventar para cubrir todo.
- **P2, recomendaciones:** necesidades, preferencias, presupuesto y frecuencia verificables; nunca por mayores ingresos. Pregunta breve si falta un dato esencial.
- **P3, precios:** datos oficiales, duración, entradas, total, unidad y condiciones. No equiparar alcances distintos ni inventar cuotas o rankings de valor.
- **P4, cobertura/límites:** respuesta natural y precisa; no anunciar contenido ausente. Reconocer límites sin recortar, reparar, dividir mensajes ni ampliar criterios silenciosamente.
- **Valera:15 entradas/30 días, NO ilimitado**, decisión reiterada expresamente en la petición de transferencia. Mantener la cuarentena del texto contradictorio. No volver a pedir al propietario que elija entre acceso ilimitado y15 entradas; sí pedir autorización separada si se propone limpiar datos comerciales en producción.

Elegibilidad existente: `Plan::sellable/isSellable` exige activo, vendible, sin archivar, precio>0 y vigencia>0. `visible_in_app` pertenece a app; `counter_sellable` a recepción. Una característica registrada no concede por sí sola autorización a WhatsApp. No exponer planes internos, de prueba, archivados, no elegibles ni precios reservados.

Técnica preservada: compilador9; `pattern + maxLength`; máximos brutos de referencia 264 sin APP / 231 con APP para la lista revisada, con presupuesto dinámico exacto de `UltronListTurnContract`. Límite comercial de lista 320; objetivos orientativos de prosa 180 sin APP / 170 con APP, adaptados a lo disponible. No son mínimos: no llenar exactamente 320ni forzar CTA/preguntas. En turno de lista, conservar `{{LISTA_DE_PLANES}}` generado por el modelo y prohibición de nombres escritos fuera del marcador. APP sólo según contrato/cupo vigente.

**Límite conocido del contador:** el contador comercial existente excluyeURLs. Codepoints, grafemas visibles yUTF16 difieren. No afirmar una garantía universal de320caracteres visibles incluyendo todos los enlaces ni cambiar esta política sin decisión versionada.

## 7. Versiones, Draft aislado y gasto: no confundir estados

| Elemento | Estado |
|---|---|
| Compilador | 9, no crear10 |
| Runtime local corregido | `motor-S3-c9-2026-11-25.7` |
| Canonical facts | `ultron-plan-commercial-facts/1` |
| Evidence | `ultron-commercial-evidence/2` |
| Limit claims | `ultron-commercial-limit-claims/1` |
| Draft aislado anterior | `1a4ebc54-21d8-4adf-bc63-66c66d32a522`, DRAFT, contrato `.6` |
| Autor de ese Draft | Desarrolladores, ID27; permisos verificados entonces; revisor distinto disponible, **sin aprobación simulada** |
| Hash contenido de ese Draft | `24b29173560672a766571b9edd5718e26f3305c4049e7f65ee68ceacd8f12122` |
| Base local de ese entorno | `pt17_aceptacion_20261125_2d7c11a0ed`, PostgreSQL local 127.0.0.1:55432 |

**Nunca ejecutar refresh/migrate/tests contra esa DB congelada.** Las pruebas concurrentes crearon sus propias DB desechables con prefijos `ultron_studio_pt17_catalog_coherence_...` y `ultron_studio_pt17_commit_coherence_...`; identidades en `test-postgres-databases.json` del cierre.

Evidencias de preparación `.6`: `backend/storage/test-results/pt17-aceptacion-aislada-20261125/` (`resultado-preparacion.json`, `created-version.json`, `prepared/verification.json`, `SHA256SUMS-ACEPTACION-AISLADA`). Sus54 archivos están congelados. Los payloads y reservas viejas `.6` **no representan `.7`**. No reutilizarlos ni crear otro Draft sin autorización. Una futura prueba requiere identidad/trazabilidad propias, fuentes/payloads congelados y presupuesto nuevo, manteniendo publicación vigente y Legacy.

No hay autorización de gasto transferida. Las autorizaciones anteriores de dos probes se agotaron/cerraron o se detuvieron según condiciones; no conceden solicitudes restantes automáticas. No preparar ni ejecutar probes o25casos por iniciativa del siguiente agente.

## 8. Aceptación PT-17 e historia real: FAIL no reescribible

Criterios oficiales sin cambios:20 casos principales+5 controles; mínimo **17/20 finales válidas del modelo**, **12/20 primeros borradores válidos**, máximo320según contrato comercial vigente, cero errores graves, cero recortes y cero fallbacks injustificados. No contar expansión automática reparadora, fallback o fixture como éxito del modelo. Los probes mínimos no suman al numerador.

| Evidencia real | Resultado y cierre |
|---|---|
| c8, versión 5/compilador 8 |12/20 listas finales,0/20 primeros, omisión de marcador13/20 y mediana357 contra 320. FAIL. |
| c9, UUID `12df16e2-6f7d-45fc-8abf-9ca6bf4caef5` |18/25 casos ejecutados:15 principales,0/15 primeros y0/15 finales;53 borradores,17 fallbacks por longitud;107 llamadas, coste calculadoUS$0,385711 (no factura confirmada del proveedor). FAIL matemático. |
| Cierre de esa medición |`pt17-c9-forense-longitud-20261125/cierre-definitivo-medicion.json`: `TERMINATED_BY_USER`, lotes 7–9 revocados definitivamente. **No continuar** aunque un informe de jornada anterior diga «pendiente/autorización persiste». |
| Compatibilidad/editorial posteriores |Contrato simplificado técnicamente compatible; hubo fallos de cierre/editoriales y luego incoherencia comercial. No son aceptación oficial nueva. |
| Último probe `.6` |HTTP200/completed,264 caracteres crudos/320 expandidos: PASS técnico, FAIL comercial por Valera/nombre fuera de marcador. Request`req_7bd95a4d6e8a4b1caf23df746551454a`, coste estimadoUS$0,004577. Segundo APP no ejecutado; gasto cerrado. |

Fuentes exactas:

- c8 fuente ORIGINAL en otro worktree, sólo lectura: `/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/ultron-h8/Iron-Body/backend/docs/ultron-studio/ops/evidencia-h9/2026-11-24/pt17-medicion-c8/`.
- `casos-c8.jsonl` SHA `335d8fe19c6fc2775dd0d4a96062ff7134a440cd68693191a7e51a25cb51cd88`. Copia de sus cuatro archivos en `external-evidence/pt17-medicion-c8/` dentro del checkpoint; no se modificó el otro worktree.
- Fixtures portables: `backend/tests/fixtures/ultron-studio/pt17-borradores-reales-c8.json`, `pt17-borradores-reales-c9.json` y susREADME. El replay de53 borradores es offline, no nuevas respuestas.
- c9 medición: `backend/storage/test-results/pt17-c9-medicion-real-20261125/resultado-parcial-jornada-1.json` y su directorio completo.
- Forense: `backend/storage/test-results/pt17-c9-forense-longitud-20261125/`.
- Últimos probes: `backend/storage/test-results/pt17-probes-p1p4-20261125/resultado-probes.json`, `financial-close.json`, `SHA256SUMS-PROBES-P1P4` (43 archivos).
- Historial de alternativas: directorios `pt17-compatibilidad-openai-20261125`, `pt17-diagnostico-comparativo-20261125`, `pt17-compatibilidad-simplificada-20261125`, `pt17-calidad-real-20261125`, `pt17-validacion-editorial-real-20261125`, bajo `backend/storage/test-results/`.

No sumar costes de autorizaciones/estimaciones como consumo real. No atribuir un HTTP500 definitivamente al esquema o a transitoriedad sin evidencia adicional. No repetir los experimentos grandes.

## 9. Resultados locales finales ya aprobados técnicamente

Base de todas las rutas siguientes: `backend/storage/test-results/pt17-coherencia-comercial-20261125/`.

| Suite/evidencia | Resultado final registrado |
|---|---|
| `unit-sealed-final.xml` / `.log` |4.068 tests,270.252 aserciones,0 errores,0 fallos,0 omitidos |
| `feature-sealed-full.xml` / `.log` |5.016 tests,61.558 aserciones,0 errores,**2 FAIL(H9/Meta)**,292 omitidos |
| `feature-sealed-critical.xml` |178 tests / 3.032 aserciones, PASS |
| `coherence-final-verified.xml` |23 tests / 737 aserciones, PASS: APIcheck, lab, crítico y commit |
| `pg-catalogue.xml` |10 tests / 146 aserciones, PASS: dos lectores y nueve dimensiones de cambio |
| `pg-commit-outbox-sealed.xml` |3 tests / 68 aserciones, PASS: commits duplicados, clientes distintos y outbox con procesosPG reales |
| `unrelated-commercial-regressions.xml` |358 tests / 3.191 aserciones;0 fallos,10 omitidos |
| `lab-freeze-regressions-final.xml` |36 tests / 567 aserciones;0 fallos,1 omitido |
| `isolation-original-final.xml` |27 tests / 4.625 aserciones;**2 FAIL originales**, resto pasa |
| `independent-final-review-v2.json` |Revisión independiente cerrada;23 pruebas completas y18 casos adversarios, sin defecto confirmado abierto |
| `cross-review-limits-sealed-assessment.json` |27/27 casos establecidos con resultado esperado; no semántica universal |
| `syntax-final.json`, `pint-sealed-final.log` |25 archivos PHP con sintaxis/Pint PASS |
| `s3-structure-final.json`, `unchanged-contracts-final.json` |S2, Gates y contratos preservados; S3 inactivo / MCP false; diezCode nodes derivados, conexiones/credenciales/webhooks sin cambios |

Paridad PHP/JS real ejecutada con Node, transporte Responses completo, esquema, corpus histórico, APP/Unicode/URLs y generación S3 están incluidos en las suites. Las suites se solapan: **no sumar sus cantidades**. Omitidos no equivalen a PASS. No hay E2E comercial real autorizado nuevo.

Fugas y falsos positivos descubiertos durante implementación tienen logs FAIL intermedios conservados. No eliminar esos registros porque ahora exista un PASS.

Concurrencia verificada: hash de captura, sharedlocks sobre filas, cambio de catálogo entre generación/commit, mismo cliente con inbound posterior/superseded y redelivery, mismo evento/commit duplicado, clientes distintos, recuperación/outbox/timeouts. Límites abiertos: no exactly-once externo, timeout puede duplicar inferencia/coste, rowlocks no garantizan ausencia de phantom inserts, y persiste una ventana entre última comprobación y aceptación por proveedor.

## 10. H9 y Meta: bloqueo formal vigente

- H9: `backend/tests/Feature/UltronStudio/OutreachIsolationTest.php:374`. Compara zonas protegidas contra **`origin/main`** y comprueba archivos nuevos. No modificar guarda, allowlist o referencia para limpiar el diff.
- Meta: `backend/tests/Feature/UltronStudio/MetaTemplates/MetaTemplateRoutesTest.php:388`. Compara archivos compartidos WhatsApp contra **HEAD local**; su mensaje dice «desplegado», pero no consulta el VPS.
- `UltronEngineIsolationTest` y `StudioLabIsolationTest` conservados; la dependencia del juez al motor fue corregida por el adaptador existente, sin cambiar sus pruebas de aislamiento.

Enmiendas anteriores:

1. `PT17-C9-H9-1`: A4-10/A410, L9-125,14 archivos protegidos para el paquete c9 histórico. `plans/informes-motores/enmienda-h9-pt17-c9.md` y manifiestos/sellos c9 contiguos; revisión S3/MCPdocumentada separadamente.
2. `PT17-P1P4-H9-WA-1`: A4-11/A411, L9-126. Autorización del paquete101, SHA `23d57a5906c9ddef5a72439dcdae1aaeebce317d64957b102b37d9ebc10a7221`,19 cambios H9 y3 WhatsApp; cinco soportes → 106. Registro `plans/informes-h9/pt17-p1-p4-manifiesto-autorizado.json`. Sus bytes/historia están conservados.
3. Corrección `.7`: propuesta vigente de115 rutas, **nueve cambios protegidos adicionales sin autorización documental**. No reutilizar las autorizaciones anteriores como excepción general.

Los nueve cambios exactos (prefijo `backend/app/Services/Marketing/Ultron/`):

```text
Prompts/UltronListTurnPrompts.php
UltronCommitService.php
UltronDecideService.php
UltronDraftDefects.php
UltronRegenerationNotes.php
UltronCommercialCatalog.php
UltronCommercialEvidence.php
UltronCommercialLimitClaims.php
UltronPlanCommercialFacts.php
```

El paquete tiene21 rutas H9 protegidas en total; nueve tienen bytes nuevos respecto del checkpoint anterior aprobado. Los tres archivos compartidos WhatsApp siguen iguales a la revisión P1–P4: `ProcessMetaWebhookEvent.php`, `WhatsappOutboxService.php`, `MarketingMessageDispatcher.php`.

Procedimiento pendiente: presentar las nueve vinculaciones exactas (antes/después/parches/pruebas/riesgos), obtener autorización documental cerrada y registrarla según H5 A410-3 **sin tocar guardas ni alterar enmiendas anteriores**. Una enmienda documental por sí sola no hace PASS. Posteriormente, con autorización Git separada, commit real y limpio permite reejecutar Meta; incorporación real autorizada a main y actualización legítima de origin/main permiten reejecutar H9. Conservar FAIL anteriores y detenerse si surge otro fallo. No crear un clon con una referencia artificial para fingir cierre.

## 11. Producción: último estado demostrado, no actualidad asumida

No se conectó al VPS/n8n durante esta transferencia. **No se afirma el estado vigente el28de noviembre.**

- Última observación operativa completa: `backend/storage/test-results/pt17-c9-medicion-real-20261125/resultado-parcial-jornada-1.json`, final `2026-11-25T06:26:16Z`. Registra Laravel en `4b7be9dd1780226a0febdc229dbe8f760cc25482`,14 procesos Supervisor RUNNING y Legacy con `reason=compiler_changed`; publicaciones/tablas protegidas conservadas y sin cambios S3 / envíos WhatsApp de esa operación.
- Publicación S3 y webhook: `backend/storage/test-results/pt17-c9-reanudacion-20261125/resultado-reanudacion.json`, final `2026-11-25T05:16:56Z`, y `estabilidad-v2-salida.json`. S2 despublicado / S3 publicado, MCP false, un único propietario de `POST iron-body-ultron`. Versión activa S3 `0943da02-cf64-4b0b-912d-9a8b5b8c9f2a`; borrador autoguardado distinto `aa037a79-9968-48be-ab3f-69a97583d7c8`. **NO republicar ese borrador.** Son IDs de versión, no confundir con UUID de Draft de ULTRON STUDIO.
- Observación de reanudación:178,7 segundos, sin tráfico comercial real; acredita estabilidad inicial, no rendimiento sostenido de clientes reales.
- Las comparaciones protegidas de los probes posteriores acreditan ausencia de determinadas modificaciones; no sustituyen un nuevo healthcheck deLaravel/Supervisor/n8n.
- El código local `.7` NO está desplegado ni aprobado comercialmente. No cambiar Legacy al motor nuevo ni liberar tráfico. Las dos facturas fallidas históricas son incidencias preexistentes: no reintentarlas ni modificarlas.

Para una futura operación productiva: aceptación comercial e integración satisfactorias, nueva inspección autorizada, backups verificados, contrato Laravel/S3 coordinado, colas/drenaje, un solo webhook, rollback, publicación/revisión con identidades reales y confirmación final expresa. Nada de esto está autorizado por el handoff.

## 12. Verificación mínima reproducible para el28

Desde el worktree correcto, **sólo lectura**, sin llamadas al modelo ni bootstrap deLaravel:

```sh
pwd
git branch --show-current
git rev-parse HEAD origin/main main
git status --short
python3 backend/docs/ultron-studio/PT17-HANDOFF-VERIFY.py
shasum -a 256 -c backend/docs/ultron-studio/PT17-HANDOFF.sha256
shasum -a 256 -c backend/docs/ultron-studio/plans/informes-h9/pt17-coherencia-comercial-propuesto.sha256
```

El verificador nuevo comprueba las115 rutas intactas, las cuatro adiciones documentales exactas, referencias/guardas, evidencias seleccionadas y checksum externo del checkpoint. El directorio externo del checkpoint es un requisito: si falta, el verificador se detiene sin reconstruir ni sobrescribir nada. **PASS de integridad no es PASS H9/Meta ni comercial.**

Advertencia: `backend/storage/test-results/pt17-coherencia-comercial-20261125/verify-final-package.py` histórico exige exactamente115 rutas sucias; después del handoff detectará las cuatro adiciones documentales y fallará por conjunto adicional. No borrarlas ni editar ese verificador para producirPASS. El snapshot115 fue verificado antes de esta transferencia; el nuevo verificador conserva la comprobación de sus bytes y registra el incremento documental separado. Tampoco ejecutar `build-closure-report.py`: reconstruiría un informe que ya está sellado.

Para consultar resultados basta leer losJUnit y sus hashes; no repetir4.068/5.016 pruebas. Si más tarde un cambio justifica una prueba acotada autorizada, el runner existente `backend/storage/test-results/pt17-coherencia-comercial-20261125/run-tests.py` fijaSQLite en memoria oDB PG propia y usa una valla OS que sólo permitelocalhost:55432; Meta/OpenAI están deshabilitados/falsificados. No lanzarPHPUnit normal con `.env` productivo. Los scripts de provisión/lanzadores antiguos son evidencia, **no instrucciones para ejecutarse automáticamente**.

## 13. Pendientes y autorizaciones, por orden

| Estado | Siguiente acción legítima |
|---|---|
| Implementado/probado |Mantener código, Gates, contratos y evidencias. Verificación de bytes únicamente al retomar. |
| Definición Valera decidida |15 entradas/30 días; no ilimitado. Cuarentena vigente. Cualquier limpieza delCRM/seeder requiere propuesta y autorización específica; no realizarla en la transferencia. |
| Aprobación documental pendiente |Tramitar las nueve vinculaciones H9 de`.7`, sin registrar aprobación ficticia. |
| Integración pendiente |Nuevo preflight de base remota/disparadores, autorización decommit/push/merge, guardas originales. No ejecutar con la autorización antigua deotrocommit. |
| Aceptación comercial pendiente |Nueva identidad/versionado/congelación autorizada para`.7`, autor/revisorreales, aislamientoWhatsApp, presupuesto vigente y autorización expresa de gasto. No reutilizar `.6` ni reabrir c9 cerrada. |
| Producción pendiente |Aceptación e integración satisfactorias más confirmación final de conmutación, respaldo yrollback; no alterarLegacy/n8nni publicar agente sin autorización. |

Riesgos que siguen abiertos: gramática semántica acotada, contador que excluyeURLs, inferencias repetidas/coste ante timeout, garantías parciales de locks y entrega externa, beneficios malformados y datos fuente por corregir con autorización. No ocultarlos en el dictamen.

## 14. Arrancar Claude Code y primer prompt

El binario de Claude Code existe localmente en `/Users/alejodev/.local/bin/claude`. No fue iniciado para realizar inferencias durante esta transferencia. Los settings del proyecto sólo muestran claves de permisos, sin hooks ni env; sus allowlists antiguas no sustituyen autorización de tarea. No usar opciones que omitan permisos.

```sh
cd /Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/pt17-contrato-inicial/Iron-Body
claude
```

Pegar este primer prompt:

```text
Retoma PT-17 desde backend/docs/ultron-studio/PT17-HANDOFF-CLAUDE.md y su checkpoint. Estamos en fix/pt17-limite-generacion, HEAD dcd0f16a9506044f0665f39c9dd02788a55e94c2. Conserva las115 rutas funcionales/documentales previas más los4soportes del handoff; no reconstruyas la arquitectura ni reinicies auditorías o baterías masivas.

Primero lee el handoff, el informe final de coherencia, el manifiesto propuesto y las enmiendas H5/H9. Ejecuta únicamente PT17-HANDOFF-VERIFY.py y comprobaciones Git de sólo lectura. Si no coinciden bytes, rama o referencias, detente y muestra diferencias sin restaurar nada. No intentes hacer pasar el verificador histórico115 eliminando documentos.

La implementación local es motor-S3-c9-2026-11-25.7; el Draft1a4ebc54... y sus payloads .6 son históricos. Valera tiene15 entradas durante30 días y NO acceso ilimitado: esta condición ya está decidida. Mantén su texto conflictivo en cuarentena; no modifiques datos productivos. P1–P4, pattern+maxLength, marcadores, Gates y criterios17/20+12/20siguen intactos.

H9 y Meta siguenFAIL; nueve cambios protegidos necesitan autorización documental nueva. La aceptaciónc9estáTERMINATED_BY_USER: no continuar lotes 7–9, no reutilizar pruebas mínimas como aceptación, ni gastar autorizaciones pasadas.

No hagas llamadas pagadas, SSH, cambios deproducción/n8n/Legacy, nuevasversionesDraft, commit, push, merge odeploy sin nueva autorización expresa. Tu primera entrega debe confirmar integridad, distinguir implementado/probado/aprobado/pendiente y proponer la siguiente acción concreta del cierre con su autorización necesaria. No declaresREADYcomercialni productivo por pruebasoffline.
```

Fin del checkpoint de continuidad. Los hashes acreditan integridad local; no constituyen firma del propietario, nueva aprobación documental ni autorización de integración.
