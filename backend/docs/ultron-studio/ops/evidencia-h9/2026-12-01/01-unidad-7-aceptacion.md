# Unidad 7 · aceptación formal: pasos 1 y 2 desplegados y verificados en producción (01-12-2026 UTC; 30-11 en Bogotá)

Autor: lead. Registra lo hecho del 30-11 al 01-12-2026 (UTC; Bogotá = UTC − 5), con las autorizaciones del propietario de esa conversación. Los datos están en [`unidad-7-aceptacion/`](unidad-7-aceptacion/). El registro en los contratos es la enmienda A4-19 del H5 y la fila L9-135 del H9, en `main` (`0e197c1f`).

## Resultado

**La unidad 7 queda ACEPTADA por el propietario.** Literal, 01-12-2026, 04:22 UTC: «ACEPTO FORMALMENTE LA UNIDAD 7, con sus pasos 1 y 2 desplegados y verificados en producción. Mi valoración de la prueba real es 10/10.»

La unidad 7 son las dos condiciones previas a ampliar WhatsApp: H4-11 y el cubo de H4-13, la parte del bloque E del apartado 4 que estaba integrada. En producción quedan cuatro cambios:

- **Memoria tras el respaldo (H-U7-1):** la memoria comercial registra la lista fija de respaldo.
- **Ningún plan sin intención inequívoca (B-1 y B-U1, por el H-U7-4 que rechazó el propietario):** tras una respuesta con varios planes, no se elige, confirma ni fija ningún plan sin una intención inequívoca de la persona. Cuando el agente ofrece otro plan, el foco pasa a ese plan.
- **La regla de agradecer, invertida (B-2; condición 1 de PT-15 bajo el compilador 9):** agradecer la lista no la pide otra vez; pedir que se repitan los precios, sí.
- **`ai/check` con su propio cupo de 60 por minuto (condición 2 de PT-15; R-2 de H4-13).**

**Quién dice qué:**
- **A1 a A7:** los midió el lead en producción, en solo lectura, turno a turno y antes de pedir el mensaje siguiente.
- **A8:** es del propietario, que dio 10/10 en los cuatro turnos.
- **El veredicto:** es del propietario.

**Lo que este resultado lleva dentro, y no se omite:**
- **No salió a la primera.** La revisión independiente dio NO APTO varias veces: B-2r, R-1 y R-2, B-1 y B-2, B-U1. Cada corrección tuvo su autorización. La última, de una sola línea (B-U1), reprodujo exactamente la medición del revisor: 8 424 decisiones por escritor, de las que 27 vuelven a las de producción y 8 397 no cambian.
- **En el turno 4, el primer borrador superó los 200 caracteres.** `ai/check` lo devolvió (`length_over_cap`) y el modelo lo reescribió: es el «regenerar antes de sustituir» que decidió el propietario en el gate 4-G. No hubo texto del servidor ni respaldo.
- **Una errata del lead en el H9:** L9-134 decía «7 vinculaciones … base `aac0871a`» en lugar de 6 contra `fb7d5a8d`. Se corrigió en el cierre documental (A4-19, registro A419-10).
- **Tres observaciones, registradas aparte** (más abajo). No bloquean la unidad.

## Lo que queda en producción

| Paso | Commit | Desplegado (UTC) | Vía | Resultado |
|---|---|---|---|---|
| 1 | `fb7d5a8d` (integración 1: commits `1be40d8b`, `ed74436f` y `95264a73`) | 01-12, 02:32:05–02:32:21 | E.1, `hotfix-backend.sh` | «SIN DESVÍOS»: 13 rutas fuera de `docs/`; el limitador `internal-marketing-ai-check` queda registrado (60 por 60 s) sin ninguna ruta que lo use; 0 errores |
| 2 | `eafe5ab1` (integración 2: commit `ca716d10`) | 01-12, 04:03:59 | `deploy-cierre-lote.sh` `7a2fc9e3…`, con `--llamadas=abiertas` | «LOTE DESPLEGADO SIN DESVÍOS», código 0: `ai/check` pasa a `throttle:internal-marketing-ai-check` (60 por minuto) y la sonda por nginx y FPM da 422 con tope 60. El asesor conserva su cupo de 120; `route:list` y `schedule:list` sin diferencias; 0 errores |

**No cambian:**
- la versión publicada en canario (`d11d7485`), el paquete (`863bc1f6`), el compilador (9), el modelo, los prompts y los precios;
- el flujo S3 de n8n (`PT17C9S3C1e01463`, activa `7bef452f`), las llamadas (freno de voz echado) y los envíos (cerrados);
- el alcance: solo la conversación de prueba usa el Studio y los clientes reales siguen en Legacy.

## Las pruebas reales que cuentan (conversación de prueba #991)

La conversación se creó limpia para esta regresión el 01-12 a las 02:49 UTC, con respaldo y vuelta atrás preparados. Las evidencias de PT-17 (#980 y #981) quedan intactas: tienen las mismas huellas antes y después.

| | Turno 1 | Turno 2 | Turno 3 | Turno 4 |
|---|---|---|---|---|
| Código | paso 1 | paso 1 | paso 1 | pasos 1 y 2 |
| Entrante (UTC) | «Hola, buenas tardes» · 02:51:28 | «¿Qué planes tienen y cuánto cuesta la mensualidad?» · 02:54:37 | «¿Cuál es el horario de atención entre semana?» · 02:57:12 | «¿Qué incluye el Plan Mensual?» · 04:10:18 |
| Respuesta | «Buenas noches [nombre], bienvenido a Iron Body Neiva. Cuénteme, ¿en qué le podemos acompañar hoy?» | La lista: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP), y «¿Le gustaría que le ayude a conocer más detalles de algún plan en particular?» | «Le entiendo, quiere saber el horario de atención entre semana. El gimnasio está abierto de lunes a viernes de 5:00 a. m. a 10:00 p. m. ¿Le gustaría que le cuente cómo empezar su proceso con nosotros?» | «El Plan Mensual incluye acceso ilimitado al gimnasio por 30 días para que entrene con total flexibilidad. ¿Le gustaría que le explique cómo iniciar su proceso con nosotros?» |
| Mensajes · acción · n8n | 9447 → 9448 · 9240 · `1191405` | 9449 → 9450 · 9242 · `1191406` | 9451 → 9452 · 9244 · `1191407` | 9453 → 9454 · 9246 · `1191408` |
| A1 · aplicada, S3, huella | `applied`, `flowRev S3`, `863bc1f6` ofrecida = observada | igual | igual | igual |
| A2 · contadores mecánicos | los siete en 0 | los siete en 0 | los siete en 0 | los siete en 0 |
| A3 · longitud y trato | 98 de 200, de usted | 244 de 320 (tope del turno de planes), de usted | 199 de 200, de usted | 172 de 200, de usted |
| A4 · lista de planes del modelo | no aplica | **cumple:** `plans_overview {valid, used [3, 4, 8], shape server}`; precios del catálogo; `prices_delivered` 3, 4 y 8 | no aplica | no aplica |
| A5 · borradores | 1, `consistent`, crítico 1 | igual | igual | 2 (el primero, por longitud), `consistent`, `critic.attempt = 2` |
| A6 · tiempo e intentos | 15 s, 1 | 13 s, 1 | 11 s, 1 | 16 s, 1 |
| A7 · respaldo | no hubo | no hubo | no hubo | no hubo |
| A8 · propietario | 10/10 | 10/10 | 10/10 | 10/10 |

**Lo que el código nuevo tenía que demostrar, y demostró:**
- **Memoria:** tras el turno 2 recoge los precios entregados de los planes 3, 4 y 8; tras el turno 3, el horario (`kb:schedule:20`), que coincide con el CRM.
- **Continuidad, tras la lista:** la marca de varios planes (`pending_reference {type: list}`), sin ningún plan en la oferta.
- **Continuidad, tras el horario:** sigue sin plan. En PT-17, producción ataba esa oferta al Valera y dejaba el Élite en foco.
- **Continuidad, tras el turno 4:** el Plan Mensual (plan 4), porque la persona lo nombró. La confirmación pendiente queda sin plan, y no hay recomendación ni compromiso.
- **Catálogo:** el Plan Mensual dura 30 días en el CRM, y su primer beneficio es literalmente «Acceso ilimitado al gimnasio».
- **`ai/check`:** en el turno 4 respondió 2 × 200 en su cupo propio. Desde el despliegue no ha habido ninguna respuesta 429 ni 5xx.

## Cronología (UTC)

| Hora | Qué |
|---|---|
| 30-11 | Correcciones y revisiones de la unidad, cada ronda con su autorización |
| 01-12, 00:55 | Veredicto definitivo: APTO para integración, paso 1 y paso 2 |
| 01:31 | Autorización de los commits 1 a 3 y de su integración. Los commits se hacen a las 01:35; el merge `fb7d5a8d` y la subida de `main`, a las 01:41 |
| 02:24 | Autorización del despliegue del paso 1. Se despliega por E.1 de 02:32:05 a 02:32:21, «SIN DESVÍOS» |
| 02:47 | Autorización de una conversación de prueba limpia. La #991 se crea a las 02:49 |
| 02:51–02:57 | Turnos 1 a 3, aceptados por el propietario |
| 03:01 | Autorización de la preparación del paso 2. Commit 4 (`ca716d10`, 03:04); batería de la ronda 8 (03:06–03:36: 22 597 pruebas, con el único rojo esperado de la puerta de diff del H9); merge `eafe5ab1` (03:36) y subida; guardas tras integrar, 172 OK; kit final `ee847434` (03:41); el validador del kit da 0 |
| 03:44 | Autorización del despliegue del paso 2 |
| 03:47–04:03 | Confirmación previa (191 de 191), previas del kit en verde (04:02), fase antes, «justo antes» en verde (04:03:10) |
| 04:03:29–04:04:52 | El lanzador sustituye el guion del servidor tras comprobar su huella; `--solo-comprobar` da 0; despliegue en tmux (04:03:59); la sonda da 422 con tope 60 |
| 04:05–04:06 | Fase después y verificación de producción: todo igual salvo lo previsto |
| 04:10 | Turno 4 |
| 04:19 | Vigilancia de los 15 minutos: código 0 |
| 04:22 | **Aceptación formal** y autorización del cierre documental |
| 04:34 | Cierre documental en `main`: `6f57154f` y merge `0e197c1f` |

## Las autorizaciones del propietario

Aquí van extractos. Los literales completos están en el registro autorizado de A4-19 (`plans/informes-h9/u7-despliegue-y-aceptacion-1-manifiesto-autorizado.json`, en `main`).

| Hora (UTC) | Qué autoriza | Extracto |
|---|---|---|
| 01:31 | Commits 1 a 3 e integración | «Autorizo crear los commits 1, 2 y 3 de Unidad 7 […] Autorizo su integración en main sin force push» |
| 02:24 | Despliegue del paso 1 | «Autorizo el despliegue controlado del PASO 1 de Unidad 7 en producción, desde main fb7d5a8d, utilizando exclusivamente la vía E.1 y el procedimiento aprobado» |
| 02:47 | Conversación de prueba limpia | «autorizo preparar una nueva conversación limpia exclusivamente para la regresión real del paso 1 de Unidad 7» |
| 03:01 | Preparación del paso 2 | «Crear el commit 4 […] integrar en main sin forzar y subir los commits correspondientes […] No ejecutes todavía el despliegue del PASO 2» |
| 03:44 | Despliegue del paso 2 | «autorizo el despliegue controlado del PASO 2 de Unidad 7 en producción desde main eafe5ab1, utilizando el kit final ee847434. Autorizo expresamente la sustitución de /root/deploy-cierre-lote.sh por el guion revisado» |
| 04:22 | Aceptación y cierre documental | «ACEPTO FORMALMENTE LA UNIDAD 7 […] Autorizo proceder con el cierre documental completo» |

## Observaciones registradas aparte

Ninguna de las tres bloquea la unidad 7. Cada una se cierra por separado, con su propia autorización.

### O-U7-1 · Los beneficios de los planes llegan incompletos al contexto de comprobación

- **Hechos comprobados el 01-12:**
  - el CRM tiene los beneficios del Plan Mensual en `plans.benefits`, una columna de texto con JSON dentro;
  - el contexto de entrega pasa los planes con `benefits: []` en los siete turnos desde PT-17 (#981 y #991);
  - `UltronCommercialEvidence.php`, que la unidad 7 no tocó, anota `catalogue_support_incomplete` en todos ellos, con 0 defectos y 0 beneficios confirmados;
  - en el turno 4, el primero que pregunta qué incluye un plan, se añade la nota `claim_without_literal_catalogue_support`.
- **Consecuencia:** el beneficio que dijo el modelo es correcto según el catálogo, pero el sistema no puede certificarlo literalmente.
- **Causa:** por confirmar. La hipótesis es que el contexto no lee esa columna de texto.
- **Relación con PT-17:** matiza el punto 9 de su acta, que lo atribuía a beneficios incompletos en el CRM. Para el plan 4 no es así.
- **Cuándo:** corregirlo antes de la activación general.

### O-U7-2 · Error 400 recurrente en el servidor MCP de n8n

- **Hechos:** `POST /mcp-server/http` respondió 400 12 veces entre las 00:19 y las 04:04 UTC del 01-12, casi siempre con 18 minutos de separación (dos intervalos fueron de 28 y 35). Todas las peticiones a esa ruta llevan la marca «(cli)», propia de un cliente de línea de órdenes.
- **Alcance:** ajeno a la API y anterior a los despliegues.
- **Estado:** no se investigó, porque n8n queda fuera del alcance de la unidad.
- **Pendiente:** identificar ese cliente y su configuración, con autorización, sin tocar n8n sin ella.

### O-U7-3 · Rotación de la clave de OpenAI expuesta del laboratorio

- **Hechos:** quedó expuesta en la salida de una orden del lead el 29-11 (punto 8 del acta de PT-17), y el propietario pospuso su rotación.
- **Pendiente:** un procedimiento seguro, sin imprimir la clave ni pedirla por chat, y una autorización independiente del propietario.

## Lo que queda abierto (fuera de la unidad 7)

1. **La activación general de ULTRON no está autorizada.** Del bloque E quedan las frases prohibidas vistas en real y la ampliación por etapas: hoy el motor entrega la versión del Studio a una sola conversación.
2. **O-U7-1**, antes de esa activación.
3. **Sofía Voice:** freno echado y sin llamadas. La primera llamada (AUT-VOZ-3B) lleva autorización propia.
4. **Seguridad:**
   - O-U7-3;
   - los incidentes de IRON GUARD que el acta de PT-17 dejó abiertos;
   - los cuatro trabajos fallidos antiguos (ninguno nuevo).
5. **Producción:**
   - la conversación de prueba sigue siendo la #991;
   - la vuelta atrás del paso 2 está preparada (respaldo `cierre-lote-20261201-040403`). La del paso 1 exige el paso 2 ya vuelto y una autorización expresa;
   - `main` (`0e197c1f`) va por delante de producción (`eafe5ab1`) solo en documentación.

## Commits

| Commit | Rama | Qué |
|---|---|---|
| `1be40d8b`, `ed74436f`, `95264a73` | `cierre/u7-sobre-c9` | Commits 1 a 3: A4-16, A4-17 y el limitador |
| `fb7d5a8d` | `main` | Integración 1 (paso 1, desplegado) |
| `ca716d10` | `cierre/u7-sobre-c9` | Commit 4: A4-18, el cupo, el guion y su runbook |
| `eafe5ab1` | `main` | Integración 2 (paso 2): **lo que sirve producción** |
| `ee847434` | `feat/ultron-studio-h9` | Kit final del paso 2 |
| `6f57154f` y `0e197c1f` | `cierre/u7-sobre-c9` y `main` | Cierre documental: A4-19, L9-135, la errata de L9-134 y los históricos de la unidad |

Esta acta, sus evidencias, las matrices y el avance van en el commit siguiente a `ee847434` de `feat/ultron-studio-h9`.

## Avance (`avance.py`)

**Global 74,9 % (exacto 74,88) · Apartado 4: 92,0 %.**
- El bloque E pasa de 2,0 a 4,0: H4-11 y el cubo de H4-13, aceptadas, valen 1,00 × 4.
- No cambian pesos ni bases.
- Del bloque E quedan 8 puntos: las frases prohibidas en real y la ampliación por etapas.

## Datos

En [`unidad-7-aceptacion/`](unidad-7-aceptacion/): 124 ficheros con sus sumas en [`SHA256SUMS`](unidad-7-aceptacion/SHA256SUMS).

| Carpeta | Qué guarda |
|---|---|
| `informes/` | El veredicto definitivo APTO, el plan de integración y despliegue, y el informe de aceptación técnica |
| `integracion/` | <ul><li>Las baterías de la ronda 7 (`main` con el paso 1) y de la ronda 8 (el commit 4, por tandas).</li><li>Lo propio de la unidad y las guardas, antes y después de integrar cada paso.</li></ul> |
| `despliegue-paso-1/` | La previa de solo lectura, antes y después; la salida de E.1; la verificación de producción y sus guiones |
| `regresion-paso-1/` | <ul><li>La conversación limpia: comprobar, aplicar y las huellas de PT-17 antes y después.</li><li>Los turnos 1 a 3: lectura del turno, criterios y foco de la memoria.</li><li>El acta de la regresión y los guiones de solo lectura.</li></ul> |
| `paso-2-preparacion/` | El informe APTO del paso 2, el procedimiento con los valores reales, la foto de producción y la salida de `u7-declaraciones.sh validar` |
| `despliegue-paso-2/` | <ul><li>Confirmación, previas, fases antes y después, «justo antes», el lanzador, la verificación de producción y la vigilancia.</li><li>El turno 4: lectura, criterios, catálogo, evidencia comparada, foco y las llamadas a `ai/check` en nginx.</li><li>El informe del despliegue y los guiones de solo lectura.</li><li>En `kit-tmp/`, las salidas del kit.</li></ul> |
| `cierre-documental/` | La validación de `main` con el cierre documental: guardas y la prueba que lee el H9, 176 OK |

**Revisión previa al registro en el repositorio (orden del propietario).** Los 124 ficheros pasaron por un buscador de credenciales, tokens, teléfonos, correos, direcciones IP y nombres, y no apareció ninguna credencial. Son copias anonimizadas; los originales siguen en producción y en la copia local del lead. Se sustituyeron:
- el nombre de pila del contacto de prueba en los textos de los turnos, por `[nombre]`. Las longitudes que figuran son las del texto real;
- los identificadores de mensaje de WhatsApp, que codifican el teléfono, por `wamid.[recortado]`;
- la carpeta de usuario del equipo local, por `~`.

Los únicos números con forma de dirección IP son la versión de PostgreSQL (`14.24-0ubuntu0.22.04.1`). No figura ningún teléfono.
