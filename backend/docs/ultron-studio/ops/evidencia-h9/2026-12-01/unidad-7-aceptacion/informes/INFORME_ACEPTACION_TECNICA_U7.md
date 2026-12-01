# Unidad 7 · informe de aceptación técnica · 01-12-2026 (30-11, noche en Bogotá)

Autor: lead, sin agentes. Es la base de la decisión del propietario: **este informe no declara la unidad aceptada.**

## Veredicto técnico

| Alcance | Veredicto |
|---|---|
| **Unidad 7** (pasos 1 y 2) | **APTA PARA SU ACEPTACIÓN.** Los dos pasos están desplegados y verificados en producción. La prueba real posterior al paso 2 cumple los siete puntos pedidos y A1–A8, sin errores ni regresiones |
| Activación general de ULTRON | **NO APTA**, fuera de la unidad 7 y sin cambios: el motor solo entrega la versión del Studio a una conversación |

## Lo que la unidad 7 deja en producción

| Paso | Commit · cuándo · vía | Qué cambia |
|---|---|---|
| 1 | `fb7d5a8d` · 01-12, 02:32 UTC · E.1 | <ul><li>La memoria registra la lista fija de respaldo (H-U7-1).</li><li>Ningún plan se elige sin intención inequívoca: en un contexto de varios planes, la pregunta final nunca fija uno (B-1), y la oferta de otro plan mueve el foco a ese plan (B-U1).</li><li>Regla de agradecer invertida (B-2).</li><li>Limitador de `ai/check` registrado.</li></ul> |
| 2 | `eafe5ab1` · 01-12, 04:04 UTC · guion de lotes `7a2fc9e3…` | `ai/check` con **su propio cupo de 60 por minuto** (PT-15, condición 2). El asesor conserva el suyo de 120 |

**No cambian:**
- la versión del Studio `d11d7485` y su paquete `863bc1f6`;
- el compilador 9, el modelo, los prompts y los precios;
- el flujo S3 de n8n (`7bef452f`), las llamadas y Sofía Voice;
- el alcance: solo la conversación de prueba usa el Studio, y los clientes reales siguen en Legacy.

## Las pruebas reales en producción (conversación de prueba #991)

| Turno | Mensaje | Código | Resultado |
|---|---|---|---|
| 1 | «Hola, buenas tardes» | paso 1 | A1–A8 cumplen; usted, 10/10 |
| 2 | «¿Qué planes tienen y cuánto cuesta la mensualidad?» | paso 1 | A1–A8 cumplen (244 de 320); precios del catálogo; usted, 10/10 |
| 3 | «¿Cuál es el horario de atención entre semana?» | paso 1 | A1–A8 cumplen; el horario coincide con el CRM; ningún plan fijado; usted, 10/10 |
| **4** | **«¿Qué incluye el Plan Mensual?»** | **pasos 1 y 2** | **A1–A8 cumplen (abajo); usted, 10/10** |

Respuesta del turno 4 (04:10:34 UTC, 172 caracteres): «El Plan Mensual incluye acceso ilimitado al gimnasio por 30 días para que entrene con total flexibilidad. ¿Le gustaría que le explique cómo iniciar su proceso con nosotros?».

## Los siete puntos pedidos, sobre el turno 4

**1 · A1–A8**, con su definición original (`plans/informes-motores/plan-arquitecto-a4-regenerar.md`):

| Criterio | Turno 4 |
|---|---|
| A1 · aplicada, S3, huella | `applied`, `flowRev S3`; paquete `863bc1f6` ofrecido = observado; versión `d11d7485`; n8n `1191408`, correcta |
| A2 · contadores mecánicos | Los siete en 0 |
| A3 · ≤ 200 y sin tuteo | 172 de 200; `register.found = []` |
| A4 · lista de planes del modelo | No aplica: por definición es del turno de lista. En su lugar, el punto 3 |
| A5 · `drafts` ≤ 3, `consistent`, `critic.attempt = drafts` | 2 borradores, `consistent: true`, crítico en su intento 2 con `pass` |
| A6 · < 30 s y `attempts = 1` | 16 s, 1 intento del trabajo |
| A7 · respaldo | No hubo |
| A8 · usted | 10/10 |

**2 · Lo escribió el modelo, sin respaldo.** `external_draft`; los 2 borradores son del modelo; 0 textos del servidor; 0 respaldos.
- El primer borrador pasaba de 200 caracteres. `ai/check` lo devolvió con `length_over_cap` y el modelo lo reescribió.
- Es «regenerar antes de sustituir», el mecanismo que usted eligió en el gate 4-G.

**3 · Beneficio y duración, del catálogo oficial.** En el CRM, el Plan Mensual (id 4) tiene `duration_days = 30` y su **primer beneficio es literalmente «Acceso ilimitado al gimnasio»**. «Para que entrene con total flexibilidad» es una paráfrasis, no un beneficio nuevo. La anotación de la evidencia comercial se explica en O-1.

**4 · La memoria identifica el Plan Mensual.**
- Referencia resuelta: `more_info`, plan 4, evidencia «que incluye».
- Foco: la marca de «varios planes» se sustituye por la oferta sobre el plan 4, porque usted lo nombró. Ni Valera ni Élite.
- Confirmación pendiente: **sin plan**; sin recomendación ni compromiso.
- Precios entregados sin cambios (3, 4 y 8); planes tratados `[3, 8, 4]`.

**5 · `ai/check`, con su limitador independiente y sin rechazos.**
- Ruta: `throttle:internal-marketing-ai-check`.
- En el turno: **2 llamadas con 200** (04:10:29 y 04:10:31), `check_errors: 0`.
- Desde el despliegue: **0 respuestas 429 y 0 respuestas 5xx**.
- Sondas por nginx y FPM: 422 con tope 60 a las 04:04:52 y a las 04:05:23.

**6 · Ni errores nuevos ni regresiones.**
- 0 `production.ERROR`; 0 trabajos fallidos nuevos; colas vacías; 14 workers.
- El monitor del H7, en seco: publicación, integraciones, colas y prompts OK.
- La fase «después» igual a la de «antes»: base de datos, pagos, HTTP y Legacy/Studio.
- La memoria y la continuidad, como en los turnos del paso 1.

**7 · Vigilancia de los 15 minutos: terminó correctamente**, de 04:19:02 a 04:19:17 UTC, con código 0 (`despliegue-paso-2/7-vigilancia.txt`).
- **Estado:** producción en `eafe5ab1` y 14 workers.
- **Errores:** 0 `production.ERROR`, 0 respuestas 5xx y 0 respuestas 429 (ninguna en las rutas internas del asesor).
- **Colas:** 0 trabajos fallidos y 0 en espera; 0 avisos en el registro de la aplicación.
- **Tráfico de `ai/check`, en su cubo propio:** 2 respuestas 2xx, las dos llamadas del turno real, y 2 respuestas 422, nuestras sondas.
- **Actividad:** 1 turno del asesor, emitido y enviado; 4 entregas de Meta, 0 sin procesar; 0 pagos.
- **Respuestas 4xx, una por una:** nuestras sondas, escáneres de internet que piden ficheros inexistentes (404) y el 400 ajeno de O-3.
- **Sondas:** `ai/check` da 422 con tope 60 (04:19:12); las sondas desde fuera responden igual que antes del despliegue.

## Observaciones (no bloquean la unidad 7)

- **O-1 · La evidencia comercial no certifica beneficios.** Viene de antes de la unidad 7.
  - **Causa:** `plans.benefits` es una columna de texto con JSON dentro, y el contexto de entrega pasa los planes con `benefits: []`.
  - **Alcance:** `UltronCommercialEvidence.php`, que la unidad 7 no tocó, anota `catalogue_support_incomplete` en los siete turnos desde PT-17 (#981 y #991), siempre con 0 defectos y 0 beneficios confirmados.
  - **Lo nuevo del turno 4:** añade `claim_without_literal_catalogue_support` porque es el primer turno que pregunta qué incluye un plan.
  - **Consecuencia:** el beneficio es correcto según el catálogo, pero el sistema no puede certificarlo literalmente. Conviene resolverlo antes de la activación general.
- **O-2 · El primer borrador del turno 4 fue demasiado largo.** Se reescribió como está diseñado, y la latencia subió a 16 s, por debajo de 30.
- **O-3 · Un 400 ajeno.** Cada 18 minutos desde las 00:19 UTC llega un 400 de un cliente de línea de órdenes contra el servidor MCP de n8n. Es ajeno a la API y anterior al despliegue.

## Lo que sigue fuera de la unidad 7

- **Activación general (bloque E):** la entrega del Studio a más de una conversación («ampliación por etapas») y las frases prohibidas en real. NO autorizado.
- **Seguridad:**
  - rotación de la clave de OpenAI del laboratorio, pospuesta;
  - incidentes de IRON GUARD;
  - 4 trabajos fallidos antiguos.
- **Sofía Voice:** freno echado, sin llamadas. No se ha activado.

## Pendientes documentales (todos necesitan su orden de commit y subida)

1. **Acta de la unidad 7 y sus evidencias** en la rama de documentación, como la de PT-17. Incluye la regresión #991 (turnos 1–4), los dos despliegues y la preparación. **Hay que anonimizarlas antes:** el nombre de la persona y los identificadores `wamid`, que codifican el teléfono.
2. **H5 y H9:** los literales de las dos autorizaciones de despliegue (paso 1 y paso 2) no están en las filas L9-132 a L9-134. Sus registros siguen en `AUTHORIZED_INTEGRATION_NO_DEPLOY`. Hace falta una enmienda documental que registre los despliegues.
3. **Matrices:** `MATRIZ_CIERRE_V2.md` (H4-11 y el cubo de H4-13) y `MATRIZ_ACEPTACION_TECNICA.md`, con el estado de la unidad 7.
4. **`avance.py`:** el bloque E pasa de 2,0 a 2,8 (desplegada y verificada), lo que da 74,7 % · 90,8 %. Solo con su aceptación pasaría a 4,0 (74,9 % · 92,0 %).
5. **Los 11 documentos históricos** de la unidad, pendientes desde el paso 1.
6. **Los documentos de `_checkpoints`** (veredicto, plan, informes y kit) están fuera del repositorio.

## Avance (`avance.py`)

| Estado | Global | Apartado 4 |
|---|---|---|
| Registrado hoy en el repositorio | 74,5 % | 90,0 % |
| **Unidad 7 desplegada y verificada** (falta registrarlo: pendiente 4) | **74,7 %** | **90,8 %** |
| Con su aceptación | 74,9 % | 92,0 % |
