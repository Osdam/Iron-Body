# IM-OC-1 · cierre formal: corrección desplegada, prueba real y aceptación del propietario (01-12-2026 UTC)

Autor: lead. Registra lo hecho el 01-12-2026 (UTC; Bogotá = UTC − 5), con las autorizaciones del propietario de esa conversación. Los datos están en [`im-oc-1-aceptacion/`](im-oc-1-aceptacion/), con sus sumas en [`SHA256SUMS`](im-oc-1-aceptacion/SHA256SUMS). El registro en los contratos son las enmiendas **A4-22** (integración, L9-138, `main` `4be78386`) y **A4-23** (despliegue y aceptación, L9-139, `main` `63501b58`), con sus manifiestos autorizados en `plans/informes-h9/`.

## Resultado

**IM-OC-1 queda ACEPTADO y CERRADO por el propietario.** Literal, 01-12-2026, 22:58 UTC: «ACEPTO formalmente A8. Ambas respuestas son claras, pertinentes, comerciales y mantienen correctamente el trato de usted. Autorizo el CIERRE FORMAL DE IM-OC-1».

**La incidencia** (01-12, 18:14 y 18:22 UTC, tras el PASO 1 del Centro de Operaciones): dos preguntas concretas de la #991 recibieron la ficha genérica del gimnasio:
- «¿Qué incluye el Plan Mensual?»;
- «¿Cómo hago para empezar?».

No tenía relación causal con el Centro de Operaciones, y se registró aparte.

**La causa:**
1. Todo rechazo del revisor de n8n, salvo el aviso del turno de lista del PT-17, iba al respaldo, aunque la comprobación del servidor del mismo borrador estuviera en verde.
2. El respaldo de `general_info` era siempre la ficha (`respaldoSemantico()` → `respuestaConHechos()`).

**La corrección** (2 ficheros: `CriticContract.php` y `UltronCommitService.php`; solo en turnos del Studio):
- **Rechazo solo de estilo:** un rechazo solo de estilo, con la comprobación del servidor en verde, deja salir el borrador por el camino normal, con todas sus guardas. La repetición solo se levanta si la persona repite una pregunta suya.
- **Respaldo según la intención:**
  - si la pregunta nombra un plan vendible que la persona no rechaza, sale el dato de ese plan del catálogo, con los beneficios del lector estricto del c9;
  - si pregunta cómo empezar, sale el proceso documentado;
  - en otro caso, la ficha.
- **Sin cambios:** Legacy, el turno de lista, n8n, c9.8, Sofía Voice y el Centro de Operaciones.

**Quién dice qué:**
- **A1–A7:** los midió el lead en producción, en solo lectura.
- **A8:** es del propietario.
- **El veredicto:** es del propietario.

## Lo que este resultado lleva dentro, y no se omite

- **Las pruebas reales no activaron el mecanismo nuevo.** En los dos turnos el revisor aprobó el borrador (0,95 en el intento 1 y 0,9 en el intento 2), así que ni el levantamiento por estilo ni el respaldo según la intención llegaron a actuar. La prueba real demuestra el resultado esperado (respuestas concretas, no la ficha) y que no hay regresión. La **validación diferencial** de IM-OC-1 proviene de las pruebas automatizadas: `CriticStyleOnlyOverrideTest`, con 11 en rojo y 9 en verde sobre el código anterior (`290d5007`) y 20/20 sobre la corrección (`38ac140d`) ([`antes-despues/`](im-oc-1-aceptacion/antes-despues/1-clase-nueva-antes-y-despues.txt)). En real se verá cuando el revisor rechace por estilo: la fila llevará `critic_override` y el indicador `critic_style_override`.
- **No salió a la primera.** La revisión independiente dio NO APTO (B1: el respaldo de un plan habría sacado restos del JSON roto de O-U7-1) y, después, APTO CON OBSERVACIONES, con dos casos de texto equivocado (O1 y O2). Todo se corrigió antes de integrar ([`REVISIONES.md`](im-oc-1-aceptacion/informes/REVISIONES.md)).
- **Dos errores del lead, corregidos:**
  - anotó que el borrador del turno de las 18:22 pasaba la comprobación del servidor, y no la pasaba (212 caracteres, con un tope de 200);
  - dio un recuento de antes y después («11 y 7») que era de la versión de 18 pruebas.

  Los dos se corrigieron con datos.

## Integración, despliegue y vigilancia

| Paso | Commit | Hora (UTC) | Resultado |
|---|---|---|---|
| Integración (autorización de las 21:26) | fusión `eca106af` (código = `38ac140d`) + A4-22 `4be78386` | 21:47 | Batería completa sobre la fusión: Unit 10 043, Marketing 3 910, resto 6 965 y UltronStudio 1 860, con el único rojo esperado de la puerta de diff del H9 antes de subir; PostgreSQL 145 + 24. Guardas: 154/154 en `main` tras subir |
| Despliegue E.1 (autorización de las 21:51, con el riesgo residual aceptado por escrito) | `4be78386` | 22:32:18–22:32:49 | «CORRECCIÓN DESPLEGADA SIN DESVÍOS»: 9 ficheros, 2 de producto; caché de rutas igual; de 14 a 14 workers; recuento de errores sin cambios. Antes de lanzar, el kit volvió a comprobar la versión de producción, la ventana sin oleadas, la voz y el Centro de Operaciones |
| Vigilancia | — | 22:37, 22:47 y 22:55 | En verde: 0 errores, 0 5xx, 0 429 y 0 trabajos fallidos; el Centro de Operaciones, intacto |
| Vuelta atrás a `290d5007` | — | 21:52 y 22:33 | Validada sin ejecutarse: P y sus dos ficheros, en el servidor; aplica con N servido |
| Registro documental | `63501b58` (A4-23) y esta acta | después de la aceptación | Solo documentación; las guardas, en verde |

## La prueba real (#991, 22:49–22:50 UTC)

| | Turno 1 | Turno 2 |
|---|---|---|
| Entrante | «¿Qué incluye el Plan Mensual?» (por tercera vez en la conversación) | «¿Cómo hago para empezar?» |
| Respuesta | «Le confirmo que el Plan Mensual incluye acceso ilimitado al gimnasio durante 30 días para que entrene cuando quiera. ¿Le gustaría que le cuente cómo iniciar su proceso con nosotros?» | «Para empezar con el Plan Mensual, debe elegir su forma de pago y hacer el pago en el gimnasio o desde la app Iron Body Workout. ¿Le interesa que le explique cómo continuar?» |
| A1 · aplicada, S3, huella | `applied`, flujo S3, `863bc1f6` ofrecido = observado | Igual |
| A2 · contadores mecánicos | Los siete en 0 | Los siete en 0 |
| A3 · longitud y trato | 181 de 200, de usted | 172 de 200, de usted |
| A4 · lista de planes | No aplica | No aplica |
| A5 · borradores | 1, coherente; revisor `pass` 0,95, intento 1 | 2 (el primero lo devolvió el servidor, `length_over_cap`), coherentes; revisor `pass` 0,9, intento 2 |
| A6 · tiempo e intentos | 13 s, 1 | 20 s, 1 |
| A7 · respaldo | No hubo | No hubo |
| A8 · propietario | **Aceptado** | **Aceptado** |

**La afirmación comercial del turno 2, verificada en la fuente autorizada.** «hacer el pago en el gimnasio o desde la app» está respaldado por:
- el ítem **#22 «Cómo se paga»** de la base de conocimiento (`payment_policy`, origen `seeder`, revisión `approved`, activo): «La persona paga por sí misma de dos formas: (1) desde la app Iron Body Workout […]; (2) en el gimnasio, al venir»;
- `GymFactsProvider::businessInfo()`, que entrega ese hecho al modelo;
- `paymentPendingReply()`.

Evidencia: [`prueba-real/imoc1-fuentes-pago.txt`](im-oc-1-aceptacion/prueba-real/imoc1-fuentes-pago.txt).

## Riesgos y observaciones que siguen documentados

1. **Riesgo residual,** aceptado por escrito a las 21:51 UTC: si el revisor de n8n etiqueta solo como estilo un borrador con un dato inventado que el servidor no comprueba, ese borrador sale.
2. **Diferencia del laboratorio:** `StudioLabEngineCheck::predict()` sigue prediciendo el respaldo ante un rechazo solo de estilo. No rompe la paridad; se corrige aparte.
3. **M7:** el informe de origen del canario no cuenta las anulaciones por separado.
4. **La nota del revisor en el turno 2** recomienda «evitar mezclar tuteo y usted» sobre un texto entero de usted, con la comprobación de registro en verde. Es un falso positivo del consejo, no del veredicto.
5. **O-U7-1, pendiente independiente** (AU-12): JSON de beneficios inválido en los planes 2 y 4. En el turno 1, la evidencia comercial anota `claim_without_literal_catalogue_support` para el plan 4, aunque el dato es cierto en el CRM.
6. **O-U7-2:** el 400 del servidor MCP de n8n, ajeno.

## Estado final

- Producción: `4be78386`.
- `main`: `63501b58` (solo documentación por delante).
- Una plaza, la #991; capacidad 1; General y asignación automática apagados; 0 frenos.
- **Avance sin cambios:** Global 75,6 % · Apartado 4: 96,0 %. IM-OC-1 no es una función del modelo de avance.

## Evidencias ([`im-oc-1-aceptacion/`](im-oc-1-aceptacion/))

- **`informes/`:** el registro de la incidencia y el resumen de las revisiones.
- **`kit/`:**
  - el lanzador E.1, la vuelta atrás y la vigilancia;
  - las sondas, con una transacción READ ONLY explícita;
  - `leer-criterios.sh` del PT-17 y el `LEEME`.
- **`integracion/`:** la batería completa sobre `eca106af`, PostgreSQL y las guardas.
- **`antes-despues/`:** la clase nueva sobre el código anterior y sobre la corrección.
- **`despliegue/`:** la consola, el servidor antes y después, la sonda posterior, las vigilancias y la validación de la vuelta atrás.
- **`prueba-real/`:** los turnos, los criterios con el acta del canario, y las fuentes de pago.

**Anonimización:**
- Las salidas enmascaran las series de 10 o más cifras y los identificadores de mensajes de WhatsApp.
- Se enmascaró el teléfono público del gimnasio.
- No contienen identificadores de cuentas, nombres ni secretos.
- Los textos de los mensajes son los de la conversación de prueba del propietario.

## No concede

- Nuevas modificaciones funcionales o despliegues.
- Ampliar canarios, encender la asignación automática o activar el modo General.
- Cambios en n8n, c9.8, Sofía Voice o el Centro de Operaciones.
