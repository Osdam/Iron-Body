# Centro de Operaciones de ULTRON STUDIO · aceptación formal: PASO 1, PASO 2, CRM y simulacro de freno AU-5 (01-12-2026 UTC)

Autor: lead. Registra lo hecho el 01-12-2026 (UTC; Bogotá = UTC − 5), con las autorizaciones del propietario de esa conversación. Los datos están en [`centro-operaciones-aceptacion/`](centro-operaciones-aceptacion/), con sus sumas en [`SHA256SUMS`](centro-operaciones-aceptacion/SHA256SUMS). El registro en los contratos es la enmienda **A4-21** del H5 y la fila **L9-137** del H9, en `main` (`4c89db56`), con el manifiesto autorizado `plans/informes-h9/oc-despliegue-y-aceptacion-1-manifiesto-autorizado.json`.

## Resultado

**El Centro de Operaciones queda ACEPTADO por el propietario.** Literal, 01-12-2026, 20:44 UTC: «revisé los resultados y ACEPTO FORMALMENTE EL CENTRO DE OPERACIONES DE ULTRON STUDIO. Apruebo los despliegues de los pasos 1 y 2, la interfaz Operación del CRM y el simulacro AU-5, incluyendo la activación del freno, el bloqueo efectivo de respuestas y la liberación a cuatro ojos.»

El Centro de Operaciones es la «ampliación por etapas» del bloque E del apartado 4: el mecanismo para que ULTRON atienda a más de una conversación de forma gobernada. En producción queda:
- **Un único criterio de alcance** (`UltronScope`), leído de la base y que falla cerrado: plazas canarias (1 a 15), modos Canarios y General, pausa y freno, con esta precedencia: tope, freno, pausa y alcance.
- **El freno absoluto** en las siete rutas del asesor. Soltarlo exige a dos personas, y lo comprueban el servidor y la base (CHECK `uoa_four_eyes`).
- **Las aprobaciones a cuatro ojos** para soltar el freno y para activar o aflojar el General. Caducan a las 24 horas.
- **La revalidación de los salientes `ai` justo antes de la red** (A.2), con exenciones para los mensajes legítimos de otros servicios.
- **El vigía de turnos mudos:** un turno mudo suspende la plaza de esa conversación; dos fallos independientes en 30 minutos echan el freno global.
- **La pantalla Operación del CRM:** estado, plazas, freno, peticiones a cuatro ojos, historial y la lista previa del General.

Con la plaza 1 = #991, capacidad 1 y el General y la asignación automática apagados, ULTRON atiende a quien atendía antes.

**Quién dice qué:**
- **Las comprobaciones de producción** las hizo el lead, en solo lectura, con el kit ([`kit/`](centro-operaciones-aceptacion/kit/)).
- **El simulacro** lo hizo el propietario desde la pantalla Operación, con dos cuentas Super Admin.
- **El veredicto** es del propietario.

**Lo que este resultado lleva dentro, y no se omite:**
- **La prueba real del PASO 1 no salió bien en lo comercial.** En los dos turnos (18:14 y 18:22 UTC) salió la ficha genérica del gimnasio. El diagnóstico, en solo lectura, demostró que es un comportamiento anterior del motor comercial: el revisor de n8n rechaza borradores válidos, y el respaldo de `general_info` es la ficha. No tiene relación causal con el módulo. Se registró aparte como **IM-OC-1**. A1 y A2 (versión, paquete, flujo y contadores) se cumplieron en los dos turnos, y el propietario aceptó el PASO 1 en lo técnico.
- **El kit de despliegue se revisó antes de usarse.** La revisión encontró defectos: huellas antiguas, una ventana que no cubría todo el plazo, la voz sin volver a mirar antes de lanzar, la validación de la pausa y de los frenos, y los blobs de A.2. Todos se corrigieron antes del PASO 1.
- **Un dato mal anotado por el lead** en IM-OC-1: se anotó que el borrador del segundo turno pasaba la comprobación del servidor, y no la pasaba (212 caracteres con un tope de 200). Se corrigió con una lectura de producción a las 20:12 UTC. No afecta al módulo.

## Lo que queda en producción

| Paso | Commit | Desplegado (UTC) | Vía | Resultado |
|---|---|---|---|---|
| PASO 1 | `9b011038`: alcance, plazas, modos, cuatro ojos, freno, vigía y API (A.1 y B) | 17:32:24–17:33:24 | `deploy-cierre-lote.sh` `7a2fc9e3…`, con las 5 migraciones (rol dueño), las rutas y el programador declarados | «LOTE DESPLEGADO SIN DESVÍOS»: rutas de 1052 a 1072; programador de 53 a 55 tareas; plaza 1 = #991; respaldo `cierre-lote-20261201-173229` |
| PASO 2 | `290d5007`: revalidación de los salientes (A.2) | 19:32:23–19:32:54 | E.1, `hotfix-backend.sh` `cc00d2df…` | «CORRECCIÓN DESPLEGADA SIN DESVÍOS»: 10 ficheros, 2 de ellos de producto |
| CRM | `0e8b18f`: la página Operación | 19:33:13–19:33:30 | build sellado y `deploy-crm.sh` `b8c22a45…` | «CRM PUBLICADO Y VERIFICADO»; respaldo `crm-pre-0e8b18f-20261201-193313` |

**Vigilancias:** del PASO 1 a las 17:37, 17:47 y 18:20 UTC, y del PASO 2 a las 19:38 y 19:47 UTC, todas en verde: 0 errores, 0 5xx, 0 429, 0 trabajos fallidos y 14 de 14 workers.

**No cambian:**
- la versión publicada en canario (`d11d7485`), el paquete (`863bc1f6`), el compilador (9), el modelo, los prompts y los precios;
- el flujo S3 de n8n, Sofía Voice y las llamadas (`CALLS true · SENDS false`, como antes);
- el alcance: solo la #991 usa el Studio.

## El simulacro de freno AU-5 (en real, desde la pantalla Operación)

| Hora (UTC) | Qué | Comprobación, en solo lectura |
|---|---|---|
| 20:32:14 | La cuenta A echa el freno (#4, `manual`) | 1 freno abierto |
| 20:33:01 | El propietario escribe «Prueba de freno» a la #991; ULTRON no responde | 1 entrante; **0 eventos hacia n8n; 0 llamadas a `ai/decide`, `ai/check` o `ai/commit`; 0 salientes**; solo la fila de sistema `inbound_skipped`; 0 errores y 0 5xx |
| 20:37:27 | La cuenta A pide soltarlo, con el motivo «Fin del simulacro» | petición #1, pendiente |
| 20:39:41 | Otra cuenta Super Admin (B) lo aprueba | petición #1 `approved` por otra persona; freno #4 soltado; **0 frenos, modo `canary` y la #991 admitida en su plaza**; en el historial, `brake.engaged`, `brake.release_requested` y `brake.released`, uno de cada |

Con el freno echado antes del mensaje, `UltronEventEmitter::emit()` no crea evento. Así, el vigía no ve ningún turno mudo, y soltar el freno no hace que se vuelva a echar.

## Estado final (20:40 UTC)

| | |
|---|---|
| Plazas | 1: la #991, fijada, origen `migrated`, sin suspender |
| Capacidad | 1 |
| Modo | `canary`; General inactivo, con presupuestos y umbrales nulos |
| Asignación automática | apagada |
| Pausa y frenos | sin pausa; 0 frenos |
| Variable de la canaria | 991; solo la lee la migración `2026_12_01_100005` |
| Llamadas y envíos | `CALLS true · SENDS false`, como antes |
| Enlaces de pago | apagados |
| Rutas y programador | 20 rutas bajo `api/admin/ultron/operations`; `ultron:release-idle-slots`, `ultron:operations-guard` y `ultron:turn-watchdog`, cada 5 minutos |

## Cronología (UTC, 01-12-2026)

| Hora | Qué |
|---|---|
| Hasta ≈16:00 | Implementación local de los bloques A a F; revisiones (general «APTO CON OBSERVACIONES» y seguridad de la API «APTO»); rondas F1 y F2 |
| ≈16:09 | AU-2: integración en `main` (fusión `b5d6e771`, enmienda A4-20 `7ffbca47` y PASO 1 `9b011038`); batería sobre `main` con 0 fallos |
| 16:42 | AU-3: autorización del PASO 1 |
| 17:32–17:33 | PASO 1 desplegado; vigilancias a las 17:37, 17:47 y 18:20 en verde |
| 18:14 y 18:22 | Dos turnos reales en la #991: A1 y A2 se cumplen; sale la ficha genérica → IM-OC-1 |
| 18:30 | El propietario acepta el PASO 1 en lo técnico y autoriza AU-4, AU-9 y AU-5 |
| 19:31 | `main` sube a `290d5007` |
| 19:32–19:33 | PASO 2 y CRM desplegados; vigilancias a las 19:38 y 19:47 en verde |
| 20:32–20:39 | Simulacro de freno AU-5 |
| 20:41 | Veredicto de aceptación técnica del lead |
| 20:44 | Aceptación formal del propietario |
| Después | Cierre documental: `main` `4c89db56` (A4-21 y L9-137) y esta acta, con sus evidencias, las matrices y el avance |

## Vuelta atrás (preparada, no ejecutada; cada una con autorización expresa)

1. **Primero el PASO 2**, con la orden encadenada a HEAD = N2: `( cd /var/www/api && umask 022 && git checkout -q --detach 9b01103 ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart`.
2. **Después el PASO 1:** `bash /root/deploy-cierre-lote.sh eafe5ab1 9b011038 /root/oc-paso1/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-20261201-173229`. Las migraciones quedan, porque solo añaden.
3. **El CRM:** reponer `index.html` y `version.json` del respaldo `/var/backups/ironbody/crm-pre-0e8b18f-20261201-193313`.

## Observaciones y pendientes (no bloquean el módulo)

- **IM-OC-1 · Respuestas genéricas del motor comercial.** Hay una corrección local en `fix/im-oc-1`, sin integrar. Su revisión independiente dio NO APTO por un bloqueante (beneficios con restos del JSON roto en el respaldo de un plan), y las correcciones están en curso. Integrarla exigirá autorización, la enmienda A4-22/L9-138 y la aceptación escrita de su riesgo residual. Registro en [`informes/INCIDENCIA_MOTOR_RESPUESTAS_GENERICAS.md`](centro-operaciones-aceptacion/informes/INCIDENCIA_MOTOR_RESPUESTAS_GENERICAS.md).
- **O-U7-1:** el JSON de beneficios de los planes 2 y 4, que hay que corregir antes de la activación general (AU-12).
- **O-U7-2:** el 400 del servidor MCP de n8n, visto otra vez de 20:31 a 20:34 UTC. Es ajeno a la API.
- **O-U7-3:** la rotación de la clave de OpenAI del laboratorio.
- **Antes de activar el General,** además de IM-OC-1 y O-U7-1:
  - la lista previa del General en verde;
  - la parte del bloque E que queda: las frases prohibidas vistas en una prueba real;
  - las oleadas de avisos que comparten la cola `commercial` con el turno del asesor.
- **La limpieza de ramas locales antiguas y de árboles temporales** va aparte, con su autorización.

## Avance (`ops/herramientas-lead/avance.py`)

La «ampliación por etapas» del bloque E queda aceptada: 1,00 × 4 = 4,0. El bloque E queda en 8,0 de 12, y el avance en **Apartado 4: 96,0 % · Global 75,6 %** (exacto 75,60). Antes estaba en 92,0 % y 74,9 %. Del bloque E queda la parte de las frases prohibidas vistas en una prueba real (4 puntos).

## Evidencias ([`centro-operaciones-aceptacion/`](centro-operaciones-aceptacion/))

- **`informes/`:**
  - el informe final de la implementación;
  - la revisión de entrega, integración y despliegue;
  - el contrato de implementación, el plan maestro y la arquitectura;
  - el registro de IM-OC-1.
- **`anexos/`:** los informes de CRM, backend, datos y producción en solo lectura.
- **`kit/`:** el kit de despliegue y sus sondas, todas con una transacción READ ONLY explícita. Incluye `oc-simulacro-freno.sh` y `oc-simulacro-freno.php`.
- **`despliegue-paso-1/` y `despliegue-paso-2/`:** las previas, las declaraciones, la salida del lanzador y del guion, la sonda posterior y las vigilancias.
- **`crm/`:** el build sellado, el despliegue y las rutas de la página sin sesión.
- **`simulacro-au5/`:**
  - las pruebas en vacío de la comprobación;
  - las fases «echado» y «suelto»;
  - el servidor con el freno echado;
  - la sonda posterior completa;
  - los errores después de soltarlo.

**Anonimización:** se revisaron los 72 ficheros de origen en busca de teléfonos, correos, direcciones IP, nombres, documentos y secretos, sin ningún hallazgo. Las únicas coincidencias fueron el correo genérico del pie de commit, la dirección local de la base de pruebas, y números dentro de huellas y de una marca de tiempo. Las salidas no imprimen identificadores de cuentas ni textos de terceros. Las capturas de pantalla (PNG, con datos sintéticos) se quedan fuera del repositorio, en `_checkpoints/operaciones-studio-20261201/capturas/`, como las demás capturas de evidencia.

## No concede

- Ampliar plazas o la capacidad, encender la asignación automática o activar el modo General.
- Integrar o desplegar la corrección de IM-OC-1.
- Cualquier cambio en n8n, en los prompts o en c9.8, y cualquier llamada de Sofía Voice.
- Borrar las ramas antiguas o los árboles temporales.
