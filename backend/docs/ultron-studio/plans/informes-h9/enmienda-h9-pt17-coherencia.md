# PT17-COHERENCIA-H9-1 — Enmienda documental cerrada de H9

**Estado: AUTORIZADA, solo como registro documental.** Registrada por el lead el 28-11-2026 (Bogotá). La integración en `main`, el despliegue y la publicación comercial **no** están autorizados por esta enmienda.

## Autoridad, alcance y procedencia

Mensaje expreso del propietario del 28-11-2026, «CLAUDE CODE — DECISIÓN DE CONTINUIDAD Y LIBERACIÓN CONTROLADA DE ULTRON STUDIO». Su decisión 1, literal:

> 1. APRUEBO registrar formalmente la enmienda documental `PT17-COHERENCIA-H9-1`, exclusivamente para los nueve archivos identificados por el inventario SHA-256:
>
> `f53835a82cac269c37b08adb727832e72b51e0a861c0aa669f037abcdb022539`
>
> Vinculada al paquete de 115 rutas:
>
> `dbab28f6b6f20dbf6af429d3edec4e997b4014e3f9a76c756241058b8530f855`
>
> La aprobación se limita exactamente a ese contenido. Comprueba nuevamente los hashes antes de registrarla. No amplíes el alcance ni alteres las guardas.

Sus límites, literales, en el mismo mensaje:

> 2. Quiero integrar la rama `fix/pt17-limite-generacion` en `main`, pero NO ejecutes el merge todavía. Primero recibe los informes finales de los agentes `reviewer` y `devops`, verifica los riesgos, el diff exacto y las automatizaciones que podría activar la integración. Preséntame el GO/NO-GO y el commit exacto antes de ejecutarlo.

> 3. Quiero desplegar la revisión .7 de Laravel y S3, conservando Legacy como versión comercial activa. No ejecutes todavía el despliegue. Termina primero la revisión independiente, el guion operativo, backups, compatibilidad, rollback y criterios de verificación. Después presenta un GO/NO-GO para mi autorización final.

> No hagas merge, despliegue ni publicación comercial hasta mi autorización final basada en ese dictamen.

Se aplica H5 A410-3: «Cualquier diferencia posterior exige nueva revisión y autorización del alcance». Esta enmienda no hereda ni amplía PT17-C9-H9-1 (A4-10) ni PT17-P1P4-H9-WA-1 (A4-11), y no cubre cambios futuros.

## Comprobación previa al registro

Hecha antes de escribir ningún soporte, como pidió el propietario («Comprueba nuevamente los hashes antes de registrarla»):

- El sello canónico de las nueve vinculaciones, recalculado: `f53835a82cac269c37b08adb727832e72b51e0a861c0aa669f037abcdb022539`. Coincide con el aprobado.
- El sello canónico del paquete de 115 rutas, recalculado: `dbab28f6b6f20dbf6af429d3edec4e997b4014e3f9a76c756241058b8530f855`. Coincide con el aprobado.
- Los nueve ficheros tienen, en el árbol y en el commit `d3d4c7fe`, exactamente los bytes de su huella «después». Cada parche de evidencia existe y coincide con su huella.
- Las 113 vinculaciones de contenido del paquete coinciden byte a byte.

## Matriz cerrada de los nueve cambios

Las rutas son relativas a `backend/app/Services/Marketing/Ultron/`. La vinculación completa de cada uno (huellas antes y después, bytes, parche y justificación) está en [el registro autorizado](pt17-coherencia-h9-1-manifiesto-autorizado.json).

| Fichero protegido | Huella antes → después | Justificación e impacto | Prueba registrada | Riesgo que queda |
|---|---|---|---|---|
| `Prompts/UltronListTurnPrompts.php` | `a8ae9775a3d7` → `4c69c27d0d96` | Precedencia de límites y contexto pertinente; cuarentena explícita. | Siete payloads/guía de redacción. | No certifica comportamiento comercial real. |
| `UltronCommercialCatalog.php` | `40b02ce6db22` → `e53ab56990cc` | Captura única y procedencia cruda; proyección coherente y claves days/windows correctas. | Snapshot/PG10 tests146aserciones. | Locks no eliminan phantoms ni ventanas externas. |
| `UltronCommercialEvidence.php` | `7a97bff70ad7` → `96a225190e1c` | No autorizar copia en cuarentena; sujetos verificados y soporte operativo atómico. | Componente130/833 y coherencia23/737. | Gramática acotada; ausencia de defectos no prueba verdad universal. |
| `UltronCommercialLimitClaims.php` | `nuevo` → `8aa8e8e4fd22` | Comparación por entradas/vigencia/días/horas; citas, negaciones y productos separados. | Componente130/833, revisión27/27. | Paráfrasis o alcance desconocidos conservan incertidumbre. |
| `UltronCommitService.php` | `51318218bf15` → `6a7915c0a0a2` | Veto original/final, misma captura, token verificado y rollback antes de outbox. | Coherencia23/737; PGcommit/outbox3/68. | No exactly-once externo ni inferencia única garantizada. |
| `UltronDecideService.php` | `7948a1cb3b8d` → `96c9fde63f7d` | No reexponer texto conflictivo por active_plans/overview/novelty. | Snapshot y payloadsLaravel/laboratorio. | Depende de elegibilidad y catálogo vigente. |
| `UltronDraftDefects.php` | `30397b5fe1d6` → `a11f91fc0f5f` | Veto factualC9 en todo intento; detectorc8/Legacy intacto. | Coherencia23/737, tercer intento y criticPASS. | Semántica deliberadamente acotada. |
| `UltronPlanCommercialFacts.php` | `nuevo` → `a141065b1cb8` | Separar fuente, comunicables, límites, condiciones, conflictos y ambigüedad. | Canónicas16/177; replay12planes. | No corrige datos comerciales; puede requerir intervención humana. |
| `UltronRegenerationNotes.php` | `5eb308a16ad7` → `997254034ac9` | commercial_limit_conflict sólo en vocabularioC9. | RegenerationNotes y paridadFlow. | Cambios futuros requieren nueva revisión/versionado. |

Siete tienen preimagen en el paquete de 106 rutas de la enmienda anterior y dos son nuevos. Los tres ficheros compartidos de WhatsApp (`ProcessMetaWebhookEvent.php`, `WhatsappOutboxService.php` y `MarketingMessageDispatcher.php`) siguen siendo los de A4-11, sin cambios.

## Paquete y commit

Las 115 rutas del paquete, los 4 soportes de la transferencia de Codex y los 3 de la propuesta (122 en total) están confirmados sin cambios en el commit `d3d4c7fe3c7349b33e1859ef3f036e317ee42b30` de la rama `fix/pt17-limite-generacion`, subida al remoto por orden del propietario del 28-11-2026. Ese commit **no integra en `main`**: el `main` remoto y producción siguen en `4b7be9dd1780226a0febdc229dbe8f760cc25482`.

## Cinco soportes documentales separados

1. La adición A4-12 a `ULTRON_STUDIO_H5_CONTRACT.md`.
2. La fila L9-127 de `ULTRON_STUDIO_H9_CONTRACT.md`.
3. Esta acta.
4. El registro `pt17-coherencia-h9-1-manifiesto-autorizado.json`.
5. El sello `pt17-coherencia-h9-1-enmienda.sha256`.

Son documentación de la autorización, no cambios funcionales. La propuesta (`propuesta-enmienda-h9-pt17-coherencia.*`) conserva su estado anterior y no se reescribe; tampoco las actas, manifiestos y sellos de las enmiendas anteriores. Las preimágenes de H5 y H9 son los objetos Git del commit `d3d4c7fe`: se reconstruyen quitando exclusivamente las dos adiciones de esta enmienda. Los sellos históricos describen sus estados y dejarán de coincidir con H5 y H9 enmendados; eso es lo esperado.

## Guardas y estado

- Ninguna guarda, lista de permitidos ni referencia se ha modificado.
- **Meta** (`MetaTemplateRoutesTest`): PASA sobre el commit real `d3d4c7fe` (11 pruebas, 252 aserciones). Compara los ficheros compartidos de WhatsApp con el último commit.
- **H9** (`OutreachIsolationTest`): sigue en FAIL. Compara las zonas protegidas con `origin/main` y solo puede pasar tras la integración real y autorizada en `main`.
- Aceptación comercial de PT-17: FAIL histórico (c8, 12 de 20; c9, 0 de 15). La revisión `.7` no se ha medido.

## Lo que esta enmienda NO autoriza

Merge a `main`, despliegue, cambios del n8n productivo o de Legacy, publicación comercial, cambio de modelo ni gasto. La medición formal de PT-17 tiene su propia autorización de gasto, condicionada, en el mismo mensaje del propietario (decisión 4).

## Procedimiento siguiente

1. El lead presenta al propietario un dictamen técnico con el GO/NO-GO y el commit exacto de la integración.
2. Con su autorización final: merge real en `main` y ejecución de las guardas originales. No se presume ningún PASS.
3. Despliegue coordinado de Laravel y S3, con su propio GO/NO-GO y autorización final.

## Comprobación reproducible, sin escrituras

```sh
shasum -a 256 -c backend/docs/ultron-studio/plans/informes-h9/pt17-coherencia-h9-1-enmienda.sha256
python3 -I - <<'PY'
import hashlib, json
r = json.load(open('backend/docs/ultron-studio/plans/informes-h9/pt17-coherencia-h9-1-manifiesto-autorizado.json'))
v = [x['binding'] for x in r['protectedChanges']]
h = hashlib.sha256(json.dumps(v, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
assert h == 'f53835a82cac269c37b08adb727832e72b51e0a861c0aa669f037abcdb022539', h
for b in v:
    assert hashlib.sha256(open(b['path'], 'rb').read()).hexdigest() == b['afterSha256'], b['path']
print('nueve vinculaciones y bytes: coinciden')
PY
```

Es integridad de contenido y transcripción de la autorización; no es un PASS de H9 ni una aceptación comercial.
