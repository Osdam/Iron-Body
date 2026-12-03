# Verificación previa a la promoción de c9.8 (`5c6acd6c`)

Fecha: 03-12-2026, 13:57 UTC (08:57 Bogotá). Todo en solo lectura: no se promovió la versión ni se activó el General. Las sondas no dejaron ningún ERROR ni WARNING en el log de producción.

## Resultado: **APTA PARA PROMOVER**

| Criterio | Evidencia | Estado |
|---|---|---|
| 24 h desde el 02-12 08:07:36 Bogotá | `since` = 2026-12-02T13:07:36Z; `hours` = 24; la puerta pasa | OK |
| Los tres turnos reales válidos | Ver el detalle debajo de la tabla | OK |
| Firma y paquete `863bc1f6` íntegros | Ver el detalle debajo de la tabla | OK |
| Sin incidentes que invaliden la observación | Ver el detalle debajo de la tabla | OK |

**Los tres turnos.**

- Tres turnos en la #991, a las 13:15, 13:16 y 13:17 UTC del 02-12. Los tres están sellados como `applied` con `5c6acd6c`, el paquete `863bc1f6` y el flujo S3.
- No hay ningún otro turno en la ventana.
- No hay ningún turno en respaldo, fuera de alcance, sin sello ni legacy.
- El acta mecánica da `exitCode` 0 y 0 hallazgos en sus 7 categorías. `recoveries` es 0.

**La firma y el paquete.**

- La cabeza de la cadena es el seq 9: la publicación de `5c6acd6c` por #26 el 02-12 a las 13:07:36. Su firma es válida y no hay entradas nuevas desde entonces.
- La versión es íntegra.
- La oferta actual del paquete es `863bc1f617e1…`.
- La deriva está vacía y el sello es `applied`.

**Incidentes.**

- Frenos desde la publicación: 0. Abiertos: 0.
- ERROR en el log desde la publicación: 0. Trabajos fallidos: 0.
- El vigía y la guarda siguen en marcha; su última pasada fue a las 13:55 UTC.
- En la última hora, todo a 0: turnos mudos, envíos bloqueados y errores.
- IRON GUARD solo tiene abierto el #9, el freno de la voz por coste del 24-11. Es de voz: no afecta al agente de texto ni a la evidencia.

**Puertas de la promoción.** Se calcularon con el mismo código que usa el botón:

- **Estado:** llave del motor `all`, versión en CANARY e integridad correcta. PASA.
- **Evidencia, freno y ventana:** freno suelto y ventana de 07:00 a 19:00 Bogotá abierta. PASA.
- **Cuatro ojos:** pueden promover #26, #31, #39 y #2. #27 no puede, porque es la creadora.

**Huella de la evidencia:** `a42034f5…`, la misma que ayer. No ha entrado nada nuevo en la ventana.

**Lista previa del General: 10 de 11.** Solo falla «versión PUBLISHED», que es justo lo que resuelve la promoción.

**Nota.** El despliegue del backend IM-OC-1B (`22f655d5`, 02-12 a las 16:34 UTC) cayó dentro de la ventana. No es un incidente:

- no cambió la versión ni el paquete;
- la evidencia no depende de los despliegues;
- los tres turnos son anteriores a ese despliegue.

## Ficheros

| Fichero | Contenido |
|---|---|
| `1-sonda-publicada.txt` | Cadena, estado del motor, oferta de prompts, turnos, evidencia, ERROR y trabajos fallidos |
| `2-diag-promocion-5c6acd6c.txt` | Puertas de la promoción. El bloque de los cuatro ojos falló por una transacción ya abortada y se repitió aparte en el fichero 6 |
| `3-diag-frenos-canario.txt` | Frenos desde el 02-12 a las 13:07:36 UTC |
| `4-diag-incidentes.txt` | Incidentes de IRON GUARD |
| `5-diag-readiness.txt` | Lista previa del General |
| `6-diag-cuatro-ojos.txt` | Quién puede promover |
