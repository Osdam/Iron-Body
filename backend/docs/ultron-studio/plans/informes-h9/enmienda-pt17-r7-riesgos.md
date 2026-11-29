# PT17-R7-RIESGOS-1 — Enmienda documental cerrada: correcciones de riesgo en producción de la revisión `.7`

**Estado: AUTORIZADA** como registro documental y commit en la rama `fix/pt17-limite-generacion`. Registrada por el lead el 28-11-2026 (Bogotá). El merge a `main`, cualquier push adicional, el despliegue y la publicación comercial **no** están autorizados.

## Autoridad, alcance y procedencia

Mensaje expreso del propietario del 28-11-2026. Literal:

> APRUEBO registrar la enmienda documental `PT17-R7-RIESGOS-1`, exclusivamente para los siete archivos identificados por el inventario SHA-256:
>
> `ead89c10d893dc52a226e9b6b1dec666461e98f6de721e9876071336339e7d20`
>
> Cuatro archivos de producto con SHA-256:
>
> `7a40b93be861cf36f05bc0fe62e6c4cb0975fbcc1a83aaa9ec5b1bbb6ce5c09a`
>
> Tomando como base el commit `3fba11cc`.
>
> Autorizo registrar esta aprobación y crear el commit correspondiente en `fix/pt17-limite-generacion`, siempre que los hashes coincidan exactamente y la diferencia de código esté limitada a los siete archivos descritos, además de los documentos necesarios para registrar la enmienda.
>
> Conserva las guardas originales, las evidencias históricas y todas las pruebas.

Su límite, literal, en el mismo mensaje:

> Todavía NO autorizo merge a main, push adicional, despliegue ni publicación comercial.

Se aplican H5 A410-3 y A411-3: «Cualquier diferencia posterior exige nueva revisión y autorización del alcance». Esta enmienda no hereda ni amplía A4-10, A4-11 ni A4-12, y no cubre cambios futuros.

**De dónde salen las correcciones.** La revisión independiente de riesgo en producción del 28-11-2026 (GO con condiciones, sin bloqueantes) encontró tres cambios de comportamiento ante fallos que la revisión `.7` introducía para todo el WhatsApp del CRM, no solo para el asesor. El dictamen del lead está en `ops/evidencia-h9/2026-11-28/01-dictamen-integracion-y-despliegue-r7.md` (rama `feat/ultron-studio-h9`).

## Comprobación previa al registro

Hecha antes de escribir ningún soporte:

- El sello canónico de las siete vinculaciones, recalculado: `ead89c10d893dc52a226e9b6b1dec666461e98f6de721e9876071336339e7d20`. Coincide con el aprobado.
- El sello canónico de las cuatro de producto, recalculado: `7a40b93be861cf36f05bc0fe62e6c4cb0975fbcc1a83aaa9ec5b1bbb6ce5c09a`. Coincide con el aprobado.
- La base es `3fba11ccc2e15763766f0fd1f38db584390f8d8f`. La diferencia del árbol son exactamente los siete ficheros; no hay nada más modificado.
- Cada fichero tiene los bytes de su huella «después»; su huella «antes» es la del objeto Git de la base; cada parche de evidencia existe y coincide.

## Matriz cerrada de los siete cambios

| Fichero | Hallazgo | Huella antes → después | Guarda que lo protege | Qué cambia |
|---|---|---|---|---|
| `app/Console/Commands/RetryWhatsappOutbox.php` | I3 | `9b91606f62da` → `39539b4bd351` | ninguna guarda de diff | Un fallo de recoverReceipts() ya no impide el bucle de reintentos. No se oculta: queda en el log (solo la clase del error) y la orden termina con fallo después de reintentar. |
| `app/Jobs/ProcessMetaWebhookEvent.php` | I2 | `adeb2c61182c` → `ce7bf3168615` | MetaTemplateRoutesTest | El cerrojo WithoutOverlapping caduca a los 100 s: más que el --timeout de 60 s del worker de whatsapp y menos que su retry_after de 120 s, para que el reintento tras la muerte de un worker lo encuentre libre. |
| `app/Jobs/SendUltronEventToN8n.php` | I2 | `f3cdfcbffa74` → `895ecbc17ec4` | OutreachIsolationTest (H9) | El cerrojo caduca a los 280 s: más que el --timeout de 120 s del worker commercial y menos que su retry_after de 300 s. |
| `app/Services/Marketing/WhatsappOutboxService.php` | I1 | `31596a6be930` → `fafb618560dc` | MetaTemplateRoutesTest | El tratamiento «resultado desconocido, sin reintento» queda solo para el camino diferido del asesor (metadata.outbox_deferred). Cualquier otro saliente conserva el comportamiento de producción: un fallo de transporte se reintenta con recordFailure() y una excepción llega a quien llamó. |
| `tests/Feature/Marketing/OutboxConcurrencyRecoveryTest.php` | pruebas | `dd7c1291676e` → `69475ca33693` | ninguna guarda de diff | Pruebas de las tres correcciones: cada una cae sin el cambio y pasa con él. |
| `tests/Feature/Marketing/OutboxDeliveryTest.php` | pruebas | `de70424ad030` → `ed43ca90186c` | ninguna guarda de diff | Pruebas de las tres correcciones: cada una cae sin el cambio y pasa con él. |
| `tests/Unit/Marketing/Ultron/UltronDeliveryJobExclusionTest.php` | pruebas | `bbae0d7da411` → `f8a94a39314d` | ninguna guarda de diff | Pruebas de las tres correcciones: cada una cae sin el cambio y pasa con él. |

La vinculación completa de cada uno (huellas, bytes y parche) está en [el registro autorizado](pt17-r7-riesgos-1-manifiesto-autorizado.json).

## Qué corrige cada hallazgo

- **I1.** Con la `.7`, un fallo de transporte hacia Meta dejaba cualquier saliente `dead` con resultado desconocido y sin reintento. Ahora ese tratamiento es solo del camino diferido del asesor; el resto del tráfico se reintenta como en producción.
- **I2.** El cerrojo de los dos jobs duraba 300 s, más que el reintento de su cola: tras la muerte de un worker, un entrante tardaba de 10 a 15 minutos en recuperarse. Ahora caduca antes del reintento (100 s y 280 s) y después del `--timeout` del worker (60 s y 120 s).
- **I3.** Un fallo de la conciliación de recibos abortaba toda la orden de reintento de cada minuto. Ahora los reintentos se hacen igual, el fallo queda en el log (solo la clase del error) y la orden termina con error.

## Verificación registrada

- Cada corrección tiene una prueba que cae sin el cambio y pasa con él.
- Suite crítica sellada, con las correcciones: 180 pruebas y 3 045 aserciones, en verde. 33 ficheros de pruebas vecinos, en verde.
- PostgreSQL 14: `due()`, `receiptsDue()` y `marketing:retry-outbox --dry-run` ejecutados en la base desechable del lanzador; mismas filas y mismo orden que en SQLite.
- Producción, en solo lectura: el entorno no sobrescribe los `retry_after`; los workers reales son `whatsapp --timeout=60 --tries=3` y `commercial --timeout=120 --tries=3`.

## Lo que queda distinto de producción

- Reintentar tras un timeout puede duplicar un mensaje si Meta ya lo había aceptado. Es el comportamiento actual de producción, que se conserva a propósito.
- En el tráfico no diferido, un intento que expira en vuelo queda «desconocido» a los 300 s; en producción quedaba atascado.
- El caso de `SendUltronEventToN8n` se verificó con la prueba de configuración, no con una cola real.

## Soportes documentales

1. La adición A4-13 a `ULTRON_STUDIO_H5_CONTRACT.md`.
2. La fila L9-128 de `ULTRON_STUDIO_H9_CONTRACT.md`.
3. Esta acta.
4. El registro `pt17-r7-riesgos-1-manifiesto-autorizado.json`.
5. El sello `pt17-r7-riesgos-1-enmienda.sha256`.
6. La propuesta `propuesta-enmienda-pt17-r7-riesgos.json`, que conserva su estado anterior a la autorización.

Los parches de evidencia están en `backend/storage/test-results/pt17-r7-riesgos-20261128/`, que Git ignora: un commit no los conserva. Las actas, manifiestos, propuestas y sellos anteriores no se reescriben. Las preimágenes de H5 y H9 son los objetos Git de `3fba11cc`.

## Guardas

Ninguna guarda, lista de permitidos ni referencia se ha modificado. Meta (`MetaTemplateRoutesTest`) compara los ficheros compartidos de WhatsApp con el último commit: se ejecuta tras el commit de esta enmienda. H9 (`OutreachIsolationTest`) sigue en FAIL hasta la integración real en `main`. No se presume ningún PASS.

## Lo que esta enmienda NO autoriza

Merge a `main`, push adicional, despliegue, cambios del n8n productivo, publicación comercial ni gasto.

## Comprobación reproducible, sin escrituras

```sh
shasum -a 256 -c backend/docs/ultron-studio/plans/informes-h9/pt17-r7-riesgos-1-enmienda.sha256
python3 -I - <<'PY'
import hashlib, json
r = json.load(open('backend/docs/ultron-studio/plans/informes-h9/pt17-r7-riesgos-1-manifiesto-autorizado.json'))
v = r['productChanges'] + r['testChanges']
h = hashlib.sha256(json.dumps(v, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
assert h == 'ead89c10d893dc52a226e9b6b1dec666461e98f6de721e9876071336339e7d20', h
for b in v:
    assert hashlib.sha256(open(b['path'], 'rb').read()).hexdigest() == b['afterSha256'], b['path']
print('siete vinculaciones y bytes: coinciden')
PY
```
