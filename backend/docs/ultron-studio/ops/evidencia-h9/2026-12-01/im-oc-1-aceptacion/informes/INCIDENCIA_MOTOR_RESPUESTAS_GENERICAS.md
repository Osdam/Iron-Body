# Incidencia del motor comercial · respuestas genéricas en la #991

| | |
|---|---|
| **Identificador** | IM-OC-1 |
| **Registrada** | 01-12-2026, 18:30 UTC |
| **Estado** | Abierta; **separada del Centro de Operaciones** |

## Hechos (solo lectura, producción)

| Turno | Entrante | Borrador del modelo (descartado) | Revisor (n8n S3, paquete `863bc1f6`) | Salió |
|---|---|---|---|---|
| #9270, 18:14 UTC | «¿Qué incluye el Plan Mensual?» (ya respondida a las 04:10) | «El Plan Mensual incluye acceso ilimitado al gimnasio por 30 días…» (correcto) | Rechazo en los 3 borradores: «repetition, novelty, progressive_disclosure» | Ficha del gimnasio (`SAFE_CURATED_REPLY`) |
| #9272, 18:22 UTC | «¿Cómo hago para empezar?» | «Para iniciar… solo debe acercarse al gimnasio y realizar el pago del Plan Mensual…» (212 car.: **el servidor tampoco lo habría dejado salir**, `discarded_draft_check = {"pass":false,"codes":["length_over_cap"]}`, tope 200; leído en producción el 01-12 a las 20:12 UTC) | Primer borrador devuelto por el servidor (`length_over_cap`); los siguientes, por el revisor: «naturalness, progressive_disclosure, question_discipline»; además alega un tuteo que no existe («¿Me cuenta…?» es de usted) | Ficha del gimnasio (`SAFE_CURATED_REPLY`) |

En los dos turnos se cumplen A1 (versión `d11d7485` aplicada; paquete ofrecido = observado; flujo S3) y A2 (los 7 contadores en 0). El intento final no fue un borrador del modelo y se usó el respaldo: fallan A5, A6, A7 y A8.

## Causa

Es el comportamiento previo del motor, en tres piezas:
1. **El revisor rechaza borradores válidos.** En el primer turno, por repetir algo ya dicho en la conversación; en el segundo, con un falso positivo de registro.
2. **Tras 3 intentos salta el respaldo seguro.**
3. **El respaldo para `general_info` es siempre la ficha del gimnasio** (`UltronCommitService::respaldoPorIntencion`). Las dos preguntas se clasificaron `general_info`.

Lo agrava O-U7-1: el JSON de beneficios del plan 4 es inválido, el modelo no recibe esos beneficios y `benefits_delivered` queda vacío.

**Precedente:** desde el 01-11 hay 7 respaldos por el revisor, **6 anteriores al despliegue del PASO 1**. La #7680 (12-11) ya fue por «novedad».

## Relación con el Centro de Operaciones: **ninguna** (demostrado)

**No cambiaron** entre `eafe5ab1` (antes) y `9b011038` (PASO 1):
- `UltronDecideService`, `CommercialTurnPolicy`, `ConversationMemoryService` y `UltronCommercialCatalog`;
- `UltronPlansOverview`, `UltronFormalReplies`, `StrategyContract` y `UltronDraftDefects`;
- los prompts (salvo la comprobación de alcance de la oferta) y n8n.

**Lo que sí cambió, y por qué no afecta:**
- En `decide` solo cambió la puerta de alcance.
- La pertenencia se lee ahora de la plaza 1, y para la #991 da lo mismo que antes: parte canaria, `d11d7485`.
- El turno se admitió y se envió con normalidad.

## Corrección propuesta

Toca el motor y los prompts: **NO** entra en el cierre del Centro de Operaciones y necesita su autorización aparte.

1. **Respaldo con contenido.** Para una pregunta por un plan concreto o por «cómo empezar», un respaldo con contenido (el plan y su duración, o los pasos para empezar) en lugar de la ficha. Es backend, en `respaldoPorIntencion`.
2. **El revisor de n8n** debe admitir repetir la respuesta cuando la persona repite la pregunta, y no debe marcar como tuteo formas de usted («¿Me cuenta…?»). Exige una nueva versión del paquete o un cambio en n8n.
3. **O-U7-1:** corregir el JSON de beneficios de los planes 2 y 4 (AU-12).

**No bloquea el módulo de Operación. Sí debe resolverse antes de activar el modo General.**

## Corrección local (autorizada el 01-12, en curso)

Rama `fix/im-oc-1` (árbol `_worktrees/im-oc-1`, desde `290d5007`): `22608b90`, `54731aa6`, `75cedcab`. Sin push ni despliegue; n8n, prompts y c9.8 sin tocar.
- **Caso 1:** un rechazo del revisor SOLO de estilo, con la comprobación del servidor en verde, deja salir el borrador por el camino normal; `repetition`/`novelty` solo se levantan si la persona repite una pregunta suya anterior, y en ese caso tampoco lo tumba el filtro de novedad. Sale el borrador real del Plan Mensual.
- **Caso 2:** el borrador no cabe (212 > 200), así que va al respaldo; el respaldo de «cómo empezar» es ahora el proceso documentado (app, cuenta con el documento, pago por Nequi, PSE, tarjeta o Daviplata), no la ficha.
- Excluido el turno de LISTA de planes del PT-17 y los turnos Legacy.
- Pruebas: Marketing completo 3 904 en verde; dirigidas 2 048; PostgreSQL 18/18; guardas estáticas 149/150, con el único rojo esperado de la puerta de diff del H9 (motor tocado): integrar exige enmienda A4-21/L9-137.
- Revisión independiente (20:25 UTC): **NO APTO** por un bloqueante: el respaldo con el dato de un plan leería los beneficios con `Plan::benefitsArray()`, que trocea el JSON roto de los planes 2 y 4 (O-U7-1) y sacaría comillas y corchetes al cliente. Además: una pregunta general no debe recibir un precio, y las cortesías repetidas no deben desactivar el filtro de novedad. Correcciones en curso, con UNA verificación de cierre después; sin integrar ni desplegar.
- Riesgo residual que el propietario debe aceptar por escrito antes de integrar: si el revisor de n8n etiqueta solo como estilo un dato inventado que el servidor no comprueba (horarios, instalaciones, promociones), ese borrador saldría.

## Estado final de la corrección local (01-12-2026, 21:25 UTC)

**Commit final `38ac140d`** en `fix/im-oc-1` (sobre `290d5007`; sin push, sin integrar, sin desplegar). Respecto de producción cambian 2 ficheros de producto (`CriticContract.php`, `UltronCommitService.php`) y 1 de prueba nuevo (`CriticStyleOnlyOverrideTest.php`, 20 pruebas).
- **Causa exacta:** (1) en `UltronCommitService::execute()` todo rechazo del revisor (salvo el aviso del turno de lista del PT-17) iba al respaldo aunque la comprobación del servidor del mismo borrador estuviera en verde; (2) el respaldo de `general_info` era siempre la ficha (`respaldoSemantico()` → `respuestaConHechos()`; no `respaldoPorIntencion()`, como se anotó arriba).
- **Qué sale:** caso 1, el borrador real del Plan Mensual; caso 2 (212 > 200), el proceso documentado de la app. Siguen con la ficha: un plan rechazado, «¿Cómo hago para cancelar?», «¿Qué ofrece el gimnasio?» con un plan en foco y la pregunta de la rutina.
- **Revisión independiente:** NO APTO (B1) → corregido → verificación de cierre APTO CON OBSERVACIONES → las dos observaciones que enviarían un texto equivocado (O1, O2) corregidas; fin de las rondas.
- **Pruebas:** la clase nueva, 11 de 18 en rojo sobre producción y 20/20 en `38ac140d` (los controles O1 y O2 fallan sobre `e33996b8`: comprobado por el lead); Marketing completo 3 910, Unit 1 262, PostgreSQL 26/26; dirigidas del lead 39/39; guardas 149/150 (solo la puerta de diff del H9: integrar exige la enmienda A4-22/L9-138).
- **Riesgos:** el residual (dato inventado etiquetado solo como estilo), el hueco de paridad del laboratorio (`StudioLabEngineCheck::predict()`), M7 (el informe del canario no cuenta las anulaciones) y O-U7-1 (sin «Incluye» en los planes 2 y 4).

## Integración en main (01-12-2026, 21:47 UTC) · sin desplegar

Autorizada por el propietario a las 21:26 UTC («Autorizo integrar la corrección 38ac140d en main, con la enmienda A4-22/L9-138…»; «No autorizo todavía el despliegue»).
- **Fusión** `eca106af` (código idéntico a `38ac140d`) y **enmienda** `4be78386` (A4-22 en el H5, L9-138 en el H9, manifiesto y sello). `main` 4c89db56 → **4be78386**, sin forzar.
- **Batería sobre la fusión:** Unit 10 043, Marketing 3 910, resto de Feature 6 965, UltronStudio 1 860 (solo la puerta del H9 en rojo antes de subir), PostgreSQL 145 + 24 de IM-OC-1. **Guardas:** 149/150 antes de subir (la puerta del H9, por construcción) y **154/154 en main** tras subir.
- **Recuentos conciliados:** la clase final tiene 20 pruebas: 11 en rojo y 9 en verde sobre producción; 20/20 en la corrección (el «11 y 7» anterior era la versión de 18).
- **Kit E.1** en `_checkpoints/im-oc-1-20261201/kit-despliegue/` (lanzador, vuelta atrás a 290d5007, vigilancia, sonda de turnos, LEEME); `IMOC1_SOLO_COMPROBAR=si` contra producción a las 21:49 UTC: TODO EN VERDE, sin subir ni lanzar nada.
- **Producción sigue en `290d5007`.** Hasta desplegar o revertir IM-OC-1, cualquier despliegue que salga de `main` lo lleva dentro.

