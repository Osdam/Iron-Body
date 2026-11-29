# PT17-COHERENCIA-H9-1 — propuesta de enmienda específica y preparación Git

**BORRADOR NO APROBADO. H9 y Meta siguen FAIL. NOT READY para commit/push/integración.**

La autorización actual permite preparar esta propuesta, no atribuir aprobación del propietario a los nueve cambios protegidos. Se aplica H5 A410-3: «Cualquier diferencia posterior exige nueva revisión y autorización del alcance». No se han añadido registros de cierre a H5/H9 ni modificado guardas, referencias o enmiendas históricas.

## Alcance cerrado a aprobar

- Paquete funcional/documental115 intacto: bindingscanónicos `dbab28f6b6f20dbf6af429d3edec4e997b4014e3f9a76c756241058b8530f855`.
- Nueve registros exactos: SHAcanónico `f53835a82cac269c37b08adb727832e72b51e0a861c0aa669f037abcdb022539`.
- Siete archivos con preimagen del checkpoint106 y dos nuevos. JSON adjunto conserva cada SHAantes/después/parche, justificación, pruebas e impacto; no se concede permiso por directorio ni cambios futuros.
- Handoff119 intacto; esta preparación añade sólo tres soportes (Markdown/JSON/sello): **122rutas**, cero cambios funcionales nuevos. Los tres archivos compartidos WhatsApp siguen iguales a la enmienda anterior.
- DecisiónValera vigente:15entradas/30días, NO ilimitado. No hay autorización de escritura de catálogo.

| Archivo protegido exacto | Justificación/impacto | Prueba REGISTRADA, no repetida | Riesgo |
|---|---|---|---|
| `backend/app/Services/Marketing/Ultron/Prompts/UltronListTurnPrompts.php` | Precedencia de límites y contexto pertinente; cuarentena explícita. | Siete payloads/guía de redacción. | No certifica comportamiento comercial real. |
| `backend/app/Services/Marketing/Ultron/UltronCommercialCatalog.php` | Captura única y procedencia cruda; proyección coherente y claves days/windows correctas. | Snapshot/PG10 tests146aserciones. | Locks no eliminan phantoms ni ventanas externas. |
| `backend/app/Services/Marketing/Ultron/UltronCommercialEvidence.php` | No autorizar copia en cuarentena; sujetos verificados y soporte operativo atómico. | Componente130/833 y coherencia23/737. | Gramática acotada; ausencia de defectos no prueba verdad universal. |
| `backend/app/Services/Marketing/Ultron/UltronCommercialLimitClaims.php` | Comparación por entradas/vigencia/días/horas; citas, negaciones y productos separados. | Componente130/833, revisión27/27. | Paráfrasis o alcance desconocidos conservan incertidumbre. |
| `backend/app/Services/Marketing/Ultron/UltronCommitService.php` | Veto original/final, misma captura, token verificado y rollback antes de outbox. | Coherencia23/737; PGcommit/outbox3/68. | No exactly-once externo ni inferencia única garantizada. |
| `backend/app/Services/Marketing/Ultron/UltronDecideService.php` | No reexponer texto conflictivo por active_plans/overview/novelty. | Snapshot y payloadsLaravel/laboratorio. | Depende de elegibilidad y catálogo vigente. |
| `backend/app/Services/Marketing/Ultron/UltronDraftDefects.php` | Veto factualC9 en todo intento; detectorc8/Legacy intacto. | Coherencia23/737, tercer intento y criticPASS. | Semántica deliberadamente acotada. |
| `backend/app/Services/Marketing/Ultron/UltronPlanCommercialFacts.php` | Separar fuente, comunicables, límites, condiciones, conflictos y ambigüedad. | Canónicas16/177; replay12planes. | No corrige datos comerciales; puede requerir intervención humana. |
| `backend/app/Services/Marketing/Ultron/UltronRegenerationNotes.php` | commercial_limit_conflict sólo en vocabularioC9. | RegenerationNotes y paridadFlow. | Cambios futuros requieren nueva revisión/versionado. |

## Evidencias y verificaciones realizadas

Se leyó `backend/docs/ultron-studio/PT17-HANDOFF-CLAUDE.md` y el verificador del handoff dioPASS antes de estas tres adiciones. Se mantienen las115rutas y cuatro soportes anteriores bytea byte. La lista exacta de122y las huellas están en JSON/sello adjuntos. Los scripts históricos de115/119 siguen describiendo sus snapshots: ahora detectarán tres soportes adicionales; no modificarlos ni borrar documentos para producirPASS.

Resultados locales anteriores preservados:4068unitariasPASS;5016Feature con2FAILoriginales y292omitidas;178críticasPASS;23coherenciaPASS;13PostgreSQLPASS;27/27casos adversarios. No se ha repetido ninguna suite. Aceptación comercialFAIL, lotes7–9 revocados.

Evidencia de esta preparación fuera del árbolGit:
`/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/pt17-h9-preflight-20261126/`.
Incluye `prestate-119.json`, `ls-remote.json`, `local-trigger-check.json`, consultasAPIresumidas, `COMMIT-PATHS.nul`, `COMMIT-MESSAGE.txt`, `verify-preflight.py` y comprobación final.

## Base real y automatizaciones: bloqueo operativo de push

GitSSHreal: `main=4b7be9dd1780226a0febdc229dbe8f760cc25482`; `fix/pt17-limite-generacion` NO existe en remoto. Crear esa rama puede emitir eventos de creación y push.

HEADlocal=`dcd0f16a9506044f0665f39c9dd02788a55e94c2`; origin/mainlocal=`e750dd2c77972a4055dcbd7524d533ed10af84bb`; no se actualizaron. El objeto4b no está en este clon; la igualdad de su árbol conHEAD se verificó mediante lectura del clon auxiliar existente `backend/storage/test-results/pt17-c9-main-integracion`, sin fetch ni tocarlo.

No hay workflows bajo `.github/workflows`, hooks locales activos ni hooksPath personalizado; destinos fetch/push coinciden. **Esto no garantiza ausencia de automatizaciones externas.**

`gh api` requiere autenticación (`gh auth login`, exit4); no se crearon credenciales. No se pudieron inspeccionar Actions, webhooks, rulesets ni protecciónmain. La sesión del navegador no suministra credencialesCLI. No hacer push hasta verificar desde el acceso web existente:

1. GitHub `Osdam/Iron-Body` → Actions: workflows habilitados y disparadores aplicables a push/creación de rama y workflows requeridos por organización.
2. Settings → Webhooks: eventos push/create, filtros reales y destinos; revisar sin copiar secretos o URLs con tokens, sin redelivery.
3. Settings → Integrations/GitHubApps y paneles de aplicaciones instaladas: despliegues/preview de cualquier rama, servicios externos y permisos. Los hooks deGitHubApps no quedan descartados por una lista vacía dewebhooks ordinarios.
4. Settings → Rules/Branches: reglas para la rama y main, firmas, checks, permisos y restricciones inesperadas. No omitirlas.
5. Registrar quién/cuándo verificó y la configuración efectiva de cada integración. Un disparador desconocido o que pueda modificar producción bloquea el push hasta decisión expresa; no desactivarlo automáticamente.

Enlaces de lectura: https://github.com/Osdam/Iron-Body/actions y https://github.com/Osdam/Iron-Body/settings/hooks . No se garantiza una ausencia global de automatización ni que lo observado siga igual después de la comprobación.

## Aprobación documental que falta

Texto de decisión propuesto para el propietario:

> APRUEBO registrar la enmienda documental PT17-COHERENCIA-H9-1 exclusivamente para los nueve registros SHA-256 f53835a82cac269c37b08adb727832e72b51e0a861c0aa669f037abcdb022539, vinculados al paquete115 dbab28f6b6f20dbf6af429d3edec4e997b4014e3f9a76c756241058b8530f855. Autoriza sólo registrar la trazabilidad en H5/H9, conservando historia, guardas y referencias. No autoriza commit, push, merge, gasto ni producción.

Tras recibirla, registrar una NUEVA acta autorizada y sus huellas, adición H5/fila H9 según el siguiente número disponible (actualmente A4-12/L9-127 serían candidatos, todavía NO registrados), transcripción exacta y sello independiente. Preservar preimágenes deH5/H9 desde el checkpoint119. No modificar los manifiestos/sellos propuestos o autorizados anteriores; no ampliar la excepción. Mantener ambosFAIL. Volver a congelar el inventario final porque esos soportes cambiarán el conjunto y los bytes documentales. Se necesita autorizaciónGit separada para ejecutar commit/push.

## Commit limpio y push: secuencia condicionada, NO ejecutada

La lista `COMMIT-PATHS.nul` enumera122rutas revisadas para preparación. **No es una lista final aprobada:** habrá que emitir una listaNUL nueva tras registrar la autorización y sus soportes, revisar/sellar el alcance definitivo y completar el preflight de automatizaciones. No usar `git add .` ni `git add -A`.

1. Verificar bytes/ref/rama y ausencia de staging inesperado; cerrar aprobación documental y revisar el nuevo inventario. Conservar evidencias ignoradas en el checkpoint privado.
2. Revalidar remoto por operación de lectura:

```sh
git ls-remote --heads origin main fix/pt17-limite-generacion
```

Esperado actualmente:main4b y rama nueva inexistente. Si difiere, detenerse antes de staging/push. Confirmar automatizaciones verificadas y autorización explícita para Git.

3. Con la NUEVA listaNUL aprobada y todos los controles anteriores cerrados, ejecutar (sustituir la ruta por la lista final emitida, no la propuesta122):

```sh
git add --pathspec-from-file=/RUTA_ABSOLUTA/LISTA_FINAL_APROBADA.nul --pathspec-file-nul
git diff --cached --check
git diff --cached --stat
# Verificar ruta por ruta el índice contra hashes del manifiesto FINAL aprobado.
git commit -F /Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/pt17-h9-preflight-20261126/COMMIT-MESSAGE.txt
git status --porcelain=v1 -uall
```

Verificar que el índice/árbol del commit tienen exactamente los bytes aprobados, que los nuevos archivos están incluidos, que no hay diferencias funcionales adicionales ni secretos y que el árbol está limpio. No `--no-verify`, no deshabilitar firma/hook/protección. Ante hook/firma/rechazo inesperado, detenerse. No ejecutar estos comandos con marcadores sin resolver.

4. En ese HEAD legítimo, ejecutar sólo Meta (SQLiteenmemoria, valla de red y sin proveedor real):

```sh
python3 backend/storage/test-results/pt17-coherencia-comercial-20261125/run-tests.py tests/Feature/UltronStudio/MetaTemplates/MetaTemplateRoutesTest.php
```

Meta compara `git diff HEAD --` sobre sus archivos compartidos. Un commit real incorporando sus bytes permite que el diff sea vacío; aun así, sólo la prueba ejecutada podrá declararPASS. No cambiar guardas, saltar tests o crear un HEAD/referencia artificial. Conservar el FAILactual.

5. Si Meta y verificación de árbol pasan, remoto no cambió, automatizaciones están aclaradas y existe autorizaciónGit:

```sh
git push origin HEAD:refs/heads/fix/pt17-limite-generacion
git ls-remote --heads origin fix/pt17-limite-generacion main
```

Comparar SHAremoto de la rama con el commit local. Nunca forzar ni empujar main. Esta preparación no creaPR ni activaauto-merge. No presumir que el push es seguro por la sola ausencia deworkflows locales.

## PASS definitivo H9: sólo después de integración real autorizada

Un commit/push de la rama NOcierraH9. Requiere autorización separada para integrar enmain, las protecciones satisfechas y preflight actualizado. Después del merge real, en un clon de integración limpio que haya incorporado realmente elSHAremoto autorizado (sin tocar este worktree sucio u otrosworktrees):

```sh
git fetch --no-tags origin refs/heads/main:refs/remotes/origin/main
git rev-parse HEAD origin/main
git status --porcelain=v1 -uall
python3 backend/storage/test-results/pt17-coherencia-comercial-20261125/run-tests.py tests/Feature/UltronStudio/OutreachIsolationTest.php tests/Feature/UltronStudio/UltronEngineIsolationTest.php tests/Feature/UltronStudio/MetaTemplates/MetaTemplateRoutesTest.php
```

HEADy origin/main deben corresponder al merge real, árbol limpio y fuente verificada. Ejecutar el runner allí sólo si se ha preservado/verificado su copia y valla; esos scripts están ignorados porGit, no aparecen automáticamente en un clon nuevo. No `update-ref`, no fetch artificial para mover la base antes del merge, no checkout/reset sobre trabajo ajeno. Si el clon está en otra ruta, usar una copia revisada del runner con DBtesting y bloqueo de proveedores; nunca bootstrap productivo.

Conservar los nuevosJUnit/logs sin sobrescribir FAILhistóricos. Si una guarda falla, parar y diagnosticar el cambio concreto. Estos pasos no autorizan deploy, activaciónS3, publicación, tráfico ni aceptación comercial.

## Verificación mínima de esta propuesta y continuación

```sh
python3 /Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/pt17-h9-preflight-20261126/verify-preflight.py
shasum -a 256 -c backend/docs/ultron-studio/plans/informes-h9/propuesta-enmienda-h9-pt17-coherencia.sha256
```

Entrada de continuidad adicional al handoff: este documento. Los verificadores históricos115/119 siguen intactos y detectarán las adiciones documentales122; no cambiarlos para forzarPASS. El verificador nuevo verifica los bytes de ambos snapshots más estas tres adiciones y no concede aprobación H9/Meta.

**Falta: aprobación documental exacta, registro formal, revisión web de automatizaciones/protecciones y autorizaciónGit separada. H9FAIL, MetaFAIL, aceptación comercialFAIL. Ningún commit/push/merge/deploy/SSH aVPS o gasto se ejecutó.**
