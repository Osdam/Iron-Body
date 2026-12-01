# O-U7-1 · cierre formal: corrección de los beneficios de los planes #2 y #4 (AU-12) y su aceptación (01-12-2026 UTC)

Autor: lead. Registra lo hecho el 01-12-2026 (UTC; Bogotá = UTC − 5), con las autorizaciones del propietario de esa conversación. Los datos están en [`o-u7-1-aceptacion/`](o-u7-1-aceptacion/), con sus sumas en [`SHA256SUMS`](o-u7-1-aceptacion/SHA256SUMS). El registro en los contratos es la enmienda **A4-24** del H5 y la fila **L9-140** del H9 (`main` `9bc5263e`), con su manifiesto autorizado en `plans/informes-h9/`.

## Resultado

**O-U7-1 queda ACEPTADA y CERRADA por el propietario.** Literal, 01-12-2026, 23:49 UTC: «ACEPTO FORMALMENTE O-U7-1 y autorizo su cierre documental. Apruebo los resultados de las pruebas reales de los planes #2 y #4, la recuperación de sus beneficios y la conservación del catálogo comercial.»

O-U7-1 era el JSON de beneficios inválido de dos planes vendibles. ULTRON no podía certificar sus beneficios (`catalogue_support_incomplete`), y `benefitsArray()` los troceaba por comas, con comillas y corchetes. Se corrigió **solo el dato**: `plans.benefits` y `updated_at` de los planes #2 y #4, sin código, sin despliegue y sin tocar los demás planes.

**Quién dice qué:**
- **El diagnóstico, la corrección y la verificación:** son del lead, en producción y en solo lectura, salvo la escritura autorizada.
- **La lista del Plan Mensual** (12 beneficios, sin «IRON IA limitada») **y la aceptación del efecto en la voz:** son decisiones del propietario.
- **La aceptación:** es del propietario.

## Diagnóstico (solo lectura)

| Plan | Lo guardado | Por qué era inválido | Fuente de los beneficios |
|---|---|---|---|
| #2 «Plan Semana» ($45.000, 7 días, vendible) | `"Acceso ilimitado al gimnasio", "Zona de pesas y maquinaria"` | Dos cadenas sin corchetes («Extra data» en el carácter 30) | La propia fila, completa e igual en los respaldos del 25-10 y del 01-11 |
| #4 «Plan Mensual» ($80.000, 30 días, vendible) | 12 beneficios con una coma final, sin `]` | «Expecting value» en el carácter 410 | El respaldo semanal del **25-10** lo tenía válido con **13**: los 12 + «IRON IA limitada». El cambio manual del **30-10, 16:46 UTC** (audit_logs #4101, rol Administrativo) quitó el último beneficio y el `]`. Ante esa **duda comercial** se paró antes de escribir, y **decidió el propietario: 12** |

**Cómo se leyeron los respaldos:** de los respaldos automáticos `/root/db-backups/auto/ironbody-2026-10-25_*.dump` y `…2026-11-01_*.dump`, tras comprobar su `.sha256`, con `pg_restore --data-only --table=plans -f -`, que no toca ninguna base.

**Lo que no sirvió:** `audit_logs` registra que `benefits` cambió, pero guarda los valores de antes y de después como `null`.

**Caché:** no hay. ULTRON y `consultar_planes` leen los planes en vivo.

## La corrección (producción, 01-12-2026, 23:36:19 UTC)

- **Respaldo previo** en el servidor, solo para root (`/var/backups/ironbody/au12-planes-20261201-233*`), con los valores originales exactos (base64 y sha1) y el diagnóstico de antes.
- **[`o-u7-1-corregir.php`](o-u7-1-aceptacion/correccion/o-u7-1-corregir.php):** todo en una transacción:
  - bloquea las dos filas (`FOR UPDATE`) y comprueba la sha1 de lo diagnosticado;
  - escribe **solo `benefits` y `updated_at`**;
  - comprueba que el JSON es válido, que `benefitsArray()` lee la lista exacta y que ninguna otra columna cambió.

  Ante cualquier fallo, deshace todo.
- **#2:** `["Acceso ilimitado al gimnasio","Zona de pesas y maquinaria"]` (`60d4c7bc…` → `b7b3f86f…`).
- **#4:** los 12, con el JSON cerrado (`b59c5205…` → `da011707…`).
- **El resto, igual:** precios, nombres, duraciones e ids iguales; los otros 24 planes, con la misma sha1.
- **Vuelta atrás:** [`o-u7-1-revertir.php`](o-u7-1-aceptacion/correccion/o-u7-1-revertir.php), **validada** en modo de solo comprobar y no ejecutada. Devuelve los valores originales exactos solo si los actuales son los de la corrección.

## Validación

| Criterio | Resultado |
|---|---|
| Lectura desde el backend | JSON válido; `benefitsArray()` lee 2 y 12, limpios |
| Contexto de ULTRON (`UltronCommercialCatalog::capture` + `planFacts`) | #2 y #4: `benefits_available` y `benefits_complete` en `true`, 2 y 12 comunicables, 0 en cuarentena, nada sin resolver. Los demás planes vendibles, como estaban |
| Integridad del catálogo | Respecto de antes, solo cambian #2 y #4. Tras la prueba real, los 26 planes siguen igual que tras la corrección |
| Voz | El catálogo publicado da `changed` solo en los planes 2 y 4 (informativo: sin red y sin freno; aceptado por el propietario) |
| Regresión | 469 pruebas locales sobre el código de producción (catálogo, planes y permisos de texto comercial; lista y paridad del PT-17; IM-OC-1; Legacy) y 10/10 de consistencia del catálogo en PostgreSQL |
| Producción | 0 `production.ERROR`, 0 5xx y 0 trabajos fallidos desde las 23:36 UTC; 14/14 workers; `decide` sigue ofreciendo la versión `d11d7485` |

## Prueba real (#991, 23:38–23:39 UTC)

| | Turno 1 (#9305) | Turno 2 (#9307) |
|---|---|---|
| Entrante | «¿Qué beneficios tiene el Plan Semana?» | «¿Qué beneficios tiene el Plan Mensual?» |
| Respuesta | «Le explico: el Plan Semana le ofrece acceso ilimitado al gimnasio durante 7 días, incluyendo zona de pesas y maquinaria. ¿Le interesa que le guíe para iniciar su proceso con este plan?» | «El Plan Mensual (un mes) cuesta $80.000 COP. Incluye acceso ilimitado al gimnasio y zona de pesas y maquinaria. ¿Quiere que le cuente los demás?» |
| Quién la escribió | El modelo (revisor `pass` 0,95, intento 1) | **El respaldo con el dato del plan de IM-OC-1** (primera actuación real): los 3 borradores del modelo superaban el tope (207 > 200) y el servidor los devolvió; el revisor falló solo por estilo, pero con la comprobación en rojo el levantamiento no aplica |
| A1 | `applied`, flujo S3, `863bc1f6` | Igual |
| A2 | Los siete contadores en 0 | Los siete en 0, incluido «precios que no son del catálogo» |
| A3 | 184 de 200, de usted | 144 de 200, de usted |
| A5 y A6 | 1 borrador; 14 s, 1 intento | 3 borradores; 16 s, 1 intento |
| A7 | Sin respaldo | Respaldo (el de IM-OC-1, diseñado para este caso) |
| Evidencia comercial | 0 defectos; `literal_authorised_catalogue_fact`; nada sin resolver | Igual |

Antes de la corrección, cada turno anotaba `catalogue_support_incomplete` para los planes 2 y 4.

**El precio de $80.000 COP:**
- es el del plan #4 en el catálogo del CRM, resuelto con el marcador `{{PLAN_PRICE}}` (R-01: «el precio solo sale del catálogo»);
- el contador de precios fuera del catálogo está en 0;
- ninguna de las 12 reglas del Studio (R-01 a R-12) prohíbe darlo para un plan que la persona nombra: R-08 dice «a quien pide información, primero se le informa», y R-09, «el plan que nombra la persona manda».

## Observaciones que siguen documentadas (no bloquean; fuera de AU-12)

1. **Borradores largos:** con los 12 beneficios disponibles, el modelo tiende a enumerarlos y a superar el tope de 200. El servidor lo frena y sale el respaldo.
2. **El precio antes que los beneficios:** el respaldo del plan de IM-OC-1 empieza por el precio aunque la pregunta sea por los beneficios. Cumple las reglas, pero se puede mejorar comercialmente (un ajuste de redacción, con autorización aparte).
3. **Validación del JSON en el CRM:** el formulario deja guardar a mano un JSON de beneficios inválido, que es la causa de origen del 30-10. Una validación evitaría que se repita.
4. **Plan #3 «Plan Valera»:** `benefits_complete = false` (1 beneficio en cuarentena). Es anterior y ajeno a AU-12.
5. **Plan #25 «PLAN DÍA»** (activo y vendible): guarda texto plano en lugar de JSON, aunque se lee bien. Lo mismo el #24 y varios inactivos.

## Estado final

- Producción: `4be78386` (sin cambios de código).
- `main`: `9bc5263e` (solo documentación por delante).
- Una plaza (la #991), capacidad 1, General y asignación automática apagados, 0 frenos.
- **Avance sin cambios:** Global 75,6 % · Apartado 4: 96,0 %.

## Evidencias ([`o-u7-1-aceptacion/`](o-u7-1-aceptacion/))

- **`diagnostico/`:** el diagnóstico de antes, los datos de `plans` extraídos de los respaldos del 25-10 y del 01-11, y la sonda.
- **`correccion/`:** los valores originales y nuevos, el respaldo del servidor, el guion de corrección y su salida, y el guion de vuelta atrás con su validación.
- **`validacion/`:** el diagnóstico de después, el contexto de ULTRON y de la voz, los errores y la regresión.
- **`prueba-real/`:** los turnos, los criterios con el acta del canario, la integridad tras la prueba y los errores.

**Anonimización:**
- Los identificadores de mensaje de WhatsApp (que codifican el teléfono) y el teléfono público del gimnasio están enmascarados.
- No contienen nombres de personas, IP ni secretos.
- Los volcados de `plans` son datos comerciales.

## No concede

- Cambios funcionales o despliegues.
- Corregir otros planes.
- Ampliar canarios, encender la asignación automática o activar el modo General.
- Cambios en n8n, c9.8, Sofía Voice o el Centro de Operaciones.
