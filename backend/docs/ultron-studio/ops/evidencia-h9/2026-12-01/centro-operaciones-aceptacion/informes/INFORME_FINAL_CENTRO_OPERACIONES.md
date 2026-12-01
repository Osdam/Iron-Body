# Centro de Operaciones de ULTRON STUDIO · informe final de implementación

**Fecha:** 01-12-2026.

**Estado:** implementado y probado en local. No está desplegado, no está fusionado en `main` y el modo General está bloqueado.

**Ramas aisladas, sin push:**
- backend: `feat/ultron-operaciones` = `ed3d0fc2`, sobre `main` `0e197c1f` (`209fdaa4` más la limpieza de datos personales en pruebas);
- CRM: `feat/ultron-operaciones` = `4bcd6e1e`, sobre `744dfc2`, que es lo que sirve producción (`9665ad3` más la misma limpieza).

---

## 0. Resumen

**Hecho**
- El Centro de Operaciones cumple **los 17 criterios de terminación en código** (§2).
- Está **integrado** en una rama aislada y **probado en local**:
  - la batería completa del backend, más PostgreSQL;
  - una verificación cruzada CRM ↔ backend con respuestas reales;
  - un ensayo de las migraciones en PostgreSQL;
  - el build de producción del CRM y capturas con datos reales.

**Qué no ha cambiado en producción.** Producción sigue exactamente igual: ULTRON atiende solo a la canaria #991. No se ha tocado nada de lo excluido: n8n, Sofía Voice, los prompts, c9.8, el motor, OpenAI, las credenciales ni las migraciones de producción.

**Revisión independiente**
- **Revisión general:** «APTO CON OBSERVACIONES» para operar en Canarios. Nada bloquea; pide no activar el General hasta cerrar dos puntos.
- **Seguridad de la API:** «APTO», sin hallazgos críticos ni altos.
- **Ronda final:** corrigió todo lo corregible (§7). Lo que queda son decisiones suyas (§8).

**Avance según `avance.py`**
- **Registrado:** Global 74,9 % · Apartado 4: 92,0 %.
- **Con esta entrega,** la parte «ampliación por etapas» del bloque E queda en la etapa 0,40 («implementada y probada en local, con revisión de seguridad»). El cálculo da **Global 75,2 % · Apartado 4: 93,6 %**.
  - Lo calculé en una copia y **no lo registré**: la rama documental no forma parte de esta autorización.
- **Siguientes etapas:**
  - al fusionarlo en `main`: 0,50, es decir 75,2 % · 94,0 %;
  - desplegado y verificado: 0,70, es decir 75,4 % · 94,8 %;
  - aceptado en real: 1,00, es decir 75,6 % · 96,0 %.

---

## 1. Estado de cada función

| # | Función | Implementado | Probado (local) | Pendiente de despliegue | Pendiente de activación real / bloqueado |
|---|---|---|---|---|---|
| 1 | Modos Desactivado, Canarios y General, con una sola fuente de verdad | ✔ | ✔ | ✔ | El General está **bloqueado** hasta tener lista previa, aprobación y autorización |
| 2 | Freno global en todas las rutas (precedencia, fallo cerrado) | ✔ | ✔ | ✔ | — |
| 3 | Plazas canarias dinámicas (1–15) | ✔ | ✔ (carrera real en PostgreSQL) | ✔ | Ampliar más allá de la #991 es decisión suya |
| 4 | Asignación manual desde el Studio | ✔ | ✔ | ✔ | — |
| 5 | Asignación automática | ✔ (apagada por defecto) | ✔ | ✔ | Encenderla es decisión suya |
| 6 | Liberación por inactividad (24 h configurable) | ✔ | ✔ | ✔ (hace falta el programador en producción) | — |
| 7 | Versiones: lectura sin publicar | ✔ | ✔ | ✔ | — |
| 8 | Intervención humana | ✔ | ✔ | ✔ | — |
| 9 | Observabilidad real e historial filtrable | ✔ | ✔ | ✔ | — |
| 10 | Pantalla Operación (6 secciones) | ✔ | ✔ (vitest, build y capturas) | ✔ | — |
| 11 | Mercadeo con el mismo estado y «Desactivar» | ✔ | ✔ | ✔ | — |
| 12 | Modo General: cuatro ojos, lista previa, presupuestos, umbrales y bajada automática | ✔ | ✔ | ✔ | **Bloqueado**: O-U7-1, versión publicada, presupuestos, umbrales, declaraciones, segunda persona con llave y su autorización |

Notas por función:
- **Función 2:** las seis comparaciones pasan a `UltronScope`. Se cierran los huecos H1–H7. El freno ilegible cuenta como echado. El relevo se hace bajo el cerrojo. El enlace de cobro de ULTRON también respeta el freno.
- **Función 3:** la asignación es atómica (cerrojo consultivo e índices parciales) e idempotente. Reducir la capacidad no expulsa a nadie.
- **Función 4:** buscar, ver la elegibilidad (bloqueos y avisos), asignar, fijar y desfijar, suspender y reanudar, liberar y derivar a una persona.
- **Función 5:** solo prospectos, actividad en 72 h, 5 por hora y capacidad. Exclusiones humanas. No es retroactiva. Una reacción no gasta plaza.
- **Función 6:** la inactividad se mide desde el último entrante. Nunca libera con un turno en vuelo; las fijadas quedan exentas, con aviso de ocupación prolongada. La memoria, el historial, las versiones y los pagos quedan intactos.
- **Función 7:** se distinguen canario, publicada, cadena y compilador, y por plaza, quién atendió el último turno. Cambiar de modo nunca publica.
- **Función 8:** se excluyen el relevo, la persona asignada, la revisión pendiente y la intervención reciente, en General y también con plaza. Se revalida justo antes de la red.
- **Función 9:** lo que no se puede leer se declara en `health.unavailable`, nunca se inventa.

---

## 2. Los 17 criterios de terminación

| # | Criterio | Estado | Evidencia |
|---|---|---|---|
| 1 | Tres modos | ✔ | `OperationsState` (`off`, `canary`, `general`); `UltronScopeTest` y `UltronOperationsApiTest` |
| 2 | Freno en todas las rutas | ✔ | `UltronScopeWiringTest` (50) y `OutboxScopeRevalidationTest`: los 7 huecos; 8 de 9 fallan sobre los cimientos |
| 3 | Una única autorización centralizada | ✔ | `UltronScope`. La variable de la canaria solo la lee la migración que crea la plaza 1 |
| 4 | Plazas 1–15 | ✔ | Comprobaciones de PostgreSQL y `UltronCanarySlotsPostgresConcurrencyTest` (8 sesiones para la última plaza: gana una) |
| 5 | Asignación manual | ✔ | API `POST slots` y acciones; prueba de bloqueos, avisos e idempotencia |
| 6 | Asignación automática restringida | ✔ | `CanaryAutoAdmission`, apagada por defecto, con sus pruebas |
| 7 | Liberación por inactividad | ✔ | `ultron:release-idle-slots`; pruebas del turno en vuelo, de las fijadas y de las huellas intactas |
| 8 | Memoria, historial y versión conservados | ✔ | Prueba `liberar_no_toca_la_memoria_los_mensajes_ni_las_acciones` |
| 9 | Concurrencia segura | ✔ | Cerrojo consultivo, índices parciales y carreras reales en PostgreSQL |
| 10 | Intervención humana respetada | ✔ | Exclusiones en General y con plaza; relevo bajo el cerrojo (409 `conversation_busy`) |
| 11 | Pantalla Operación completa y conectada | ✔ | 6 secciones; verificación cruzada con respuestas reales 7/7; capturas reales |
| 12 | Mercadeo con el mismo estado | ✔ | `GET marketing/agent` con `operations`; 409 `general_requires_operations` |
| 13 | Indicadores y registros reales | ✔ | `OperationsReadModel` y `OperationsMetrics`; eventos de solo inserción y `AuditTrail` |
| 14 | Configuración y controles del General | ✔ | Lista previa (11 puntos), declaraciones, presupuestos, umbrales y bajada automática |
| 15 | General bloqueado sin requisitos ni autorizaciones | ✔ | Lista previa en rojo; aprobación de OTRA persona; no aflojar con el General activo |
| 16 | Pruebas nuevas y regresiones en verde | ✔ | §6; único rojo, la puerta de diff del H9 (esperado) |
| 17 | Sin cambios no autorizados en los sistemas excluidos | ✔ | `git diff` sin n8n, voz, prompts, motor ni `.env`; revisión independiente |

---

## 3. Backend implementado (`feat/ultron-operaciones`)

**Alcance central**
- `UltronScope` y `ScopeDecision`. Tres preguntas: admitir un turno, autorizar un envío y pertenencia.
- La precedencia es techo → freno → pausa → alcance, y falla cerrado.
- Un alcance ilegible deja un ERROR y un incidente.

**Cableado**
- Puntos de llamada: el emisor, el commit (después del cerrojo), `decide`, `send-message` y el job hacia n8n.
- El outbox revalida en el envío directo, en el diferido y en cada reintento.
- También lo usan la oferta de prompts, la configuración publicada, los lectores del Studio y el vigía.

**Seguridad**
- `UltronAbortLatch` falla cerrado y abre un incidente de IRON GUARD.
- El relevo va bajo el cerrojo de la conversación; si está ocupado responde 409, sin efectos a medias.

**Operación**, en `app/Services/Marketing/Ultron/Operations/`
- `CanarySlots`, `CanaryAutoAdmission`, `OperationsState`, `GeneralReadiness`, `OperationsReadModel`, `OperationsGuard`, `OperationsMetrics`, `OperationsRateLimit` y `SilentTurns`.
- El puente de solo lectura `StudioReadingsBridge`.

**API, conexión y llaves**
- 20 rutas en `/api/admin/ultron/operations/*` y el tema SSE `ultron.operations`.
- Órdenes `ultron:release-idle-slots` y `ultron:operations-guard`, cada 5 minutos, con `withoutOverlapping` y `onOneServer`.
- 5 llaves nuevas, solo para Super Admin por defecto; el token compartido no recibe ninguna.
- Mercadeo: `GET marketing/agent` lleva `operations`; reactivar con General responde 409.

**Vigía**
- Un turno mudo suspende la plaza de esa conversación.
- El freno global se echa con 2 fallos independientes en 30 minutos; los reintentos no cuentan.
- No acusa turnos cortados por el freno, la pausa o el alcance.

## 4. Frontend implementado (CRM `feat/ultron-operaciones`)

**Página `/marketing/ultron-studio/operacion`.** Lleva la pestaña «Operación» del Studio y la llave `ultron.operations_view`. Sus secciones:

| Sección | Contenido |
|---|---|
| A. Resumen | Modo efectivo, cadena de cerrojos, freno, versiones, plazas, contadores de 24 h y salud |
| B. Configuración | Rangos del servidor y versión optimista |
| C. Canarios | Tabla, asignar con buscador y elegibilidad, y acciones con motivo |
| D. Seguridad | Pausa, freno, cuatro ojos y «Reanudar General» |
| E. Activación General | Lista previa, declaraciones y la petición con «ACTIVAR MODO GENERAL» |
| F. Historial | Filtros y paginación |

**Servicio y lectores**
- Fallan cerrados: lo dudoso aparece como «sin leer».
- Cada escritura lleva `clientRequestId`.
- Los botones aparecen según `can`.

**Conexión en vivo:** el canal SSE avisa, y si no está disponible la página consulta cada 20 s.

**Mercadeo:** modo, plazas, freno, «Desactivar», «Reactivar» solo en Canarios y enlace a Operación. **No se reinstala el Inbox.**

**Diseño:** el del Studio, con negro dominante. Es adaptable a móvil y accesible, con foco, etiquetas y teclado.

## 5. Migraciones y compatibilidad

**Las cinco migraciones** (`2026_12_01_100001` a `100005`) solo añaden:
- columnas de modo y ajustes en `marketing_agent_settings`;
- `ultron_canary_slots`, con índices parciales únicos;
- `ultron_operation_approvals`, con un CHECK de cuatro ojos;
- `ultron_operation_events`, de solo inserción;
- la conversión de la canaria actual en la plaza 1.

**Ensayo en PostgreSQL real y desechable:**

| Paso | Resultado |
|---|---|
| Subir todo | Canarios, capacidad 1, admisión automática apagada, General inactivo |
| Bajar las 5 | Desaparecen las tablas y las columnas |
| Con la #991 y `MARKETING_ULTRON_CANARY_CONVERSATION_ID=991` | Plaza 1 para la #991, **fijada**, origen `migrated`, con su evento |
| Comprobaciones | Rechazan capacidad 16, un modo inventado y una segunda plaza activa para la misma conversación |
| Bajar y subir sin variable | **Ninguna plaza**: una canaria vacía no autoriza a nadie |

**Compatibilidad**
- Tras desplegar, ULTRON atiende a quien atiende hoy.
- `MARKETING_ULTRON_CANARY_CONVERSATION_ID` solo se lee en esa migración.

**Reversión:** en producción es de código (la vuelta atrás del guion de lotes); las tablas nuevas quedan sin uso. Las migraciones no se bajan en producción: no hay vía preparada y bajarlas borraría la auditoría. El ensayo de bajada (`migrate:rollback --step=5`) fue solo local.

## 6. Pruebas ejecutadas (resultados exactos)

**Batería completa del backend integrado** (`209fdaa4`, 14:53–15:09 UTC), en SQLite, una tanda por árbol del mismo commit:

| Tanda | Pruebas | Aserciones | Resultado |
|---|---|---|---|
| `tests/Unit` | 10 043 | 373 613 | En verde |
| `tests/Feature/Marketing` | 3 890 | 51 861 | En verde (16 omitidas: las de PostgreSQL, que corren aparte) |
| `tests/Feature/UltronStudio` | 1 860 | 30 791 | 1 rojo, el **esperado**: la puerta de diff del H9 (`OutreachIsolationTest`); pasa sola al integrarse en `main` |
| Resto de `tests/Feature` | 6 965 | 333 386 | En verde (8 avisos de PHPUnit que ya existían) |

**PostgreSQL** (local y desechable), **145 pruebas en verde:**
- carrera de plazas: 2 pruebas, 50 aserciones;
- outbox, alcance y cableado: 87 pruebas, 273 aserciones;
- commit comercial: 2 pruebas, 57 aserciones;
- API, aprobaciones y alcance de Operaciones: 54 pruebas, 858 aserciones.

**Batería anterior** (`df82974e`, antes de la ronda final), como referencia:

| Tanda | Resultado |
|---|---|
| Unit | 10 043 en verde |
| Marketing | 3 868 en verde |
| Studio | 1 860, con el único rojo esperado |
| Resto | 6 965 en verde |
| PostgreSQL | 125 en verde |

**Verificación cruzada CRM ↔ backend:**
- El backend integrado responde cada ruta: dos administradores, freno echado, petición de soltarlo, 422, 409, 404, 403, historial y Mercadeo.
- Esas respuestas se pasan por los lectores reales del CRM: **7/7 sobre el commit final**.
- Antes de corregirlos, destapó cuatro desajustes (§7).

**CRM**
- **Suite completa sobre `9665ad3`:** 4 829 pruebas. Pasan 4 813 y fallan 16, en 5 ficheros que ya fallaban:
  - `auth.guard.moderation`;
  - `access-control.moderation`;
  - `auth.moderation-menu`;
  - `financial-realtime.integration`;
  - `receivables-pagination`.
- **Esos 16 fallos ya existían.** Lo comprobé ejecutando esos mismos 5 ficheros sobre el CRM de producción (`744dfc2`): los mismos 16 fallos y 42 pruebas que pasan. No tienen relación con este trabajo.
- **Pruebas del módulo:** la página de Operación (25), los lectores y la cabecera de Mercadeo, todas en verde.
- **Build de producción:** correcto en 64 s. Solo hay avisos de presupuesto de tamaño, ya conocidos.

**Migraciones:** el ensayo del §5, en PostgreSQL.

## 7. Incidencias encontradas y resueltas

**Contrastando el CRM con respuestas reales:**
1. **El cuatro ojos no funcionaba desde el CRM.** El CRM no sabía quién pedía la aprobación y no ofrecía «Aprobar».
2. **La petición de soltar el freno no se veía.**
3. **Los errores 422 no se marcaban junto al campo.**
4. **Faltaba el botón «Reanudar General».**
5. **El filtro «hasta» del historial excluía el día pedido.**
6. **El contador de envíos bloqueados contaba un estado que nadie escribía.**

**En PostgreSQL:** 65 535 desbordaba un `smallint` y abortaba las transacciones de las pruebas.

**Durante la integración**
- El relevo podía responder 500 si la conversación estaba ocupada; ahora responde 409 y la respuesta manual no queda a medias.
- Una reacción gastaba plaza.
- El vigía acusaba turnos cortados por el freno.

**Revisión de seguridad (todos cerrados)**

| Hallazgo | Corrección |
|---|---|
| M1 | Con el General activo, sus límites solo se aprietan |
| M2 | `send-message` de máquina en General exige un turno admitido y las exclusiones humanas |
| B1 | Aprobar el General no quita una pausa |
| B2 | Petición de alguien desactivado: obsoleta |
| B3 | Caducidad bajo el cerrojo |
| B4 | Rastro de los intentos denegados |
| B5 | Candidatas: id, 4 cifras o 3 letras, con límite propio (el CRM también pide 3 letras) |

**Revisión general**

| Hallazgo | Corrección |
|---|---|
| R1 | Antigüedad del entrante con la hora de Meta: una cola atascada no lo vuelve «reciente» |
| R2 | Atención humana también con plaza |
| R3 | «Reanudar» con huérfanos del vigía: 409 |
| R4 | El enlace de cobro de ULTRON respeta el techo y el freno |
| R5 | Alcance ilegible: ERROR e incidente |
| R6 | Freno ilegible en pantalla: «sin leer» |
| R7 | Pruebas del vigía reescritas para que comprueben lo que dicen |
| R8 | Nunca cifras de teléfono en el nombre |

**Cómo se validó cada corrección:** con una prueba que falla sin el arreglo y pasa con él. F1 lo demuestra en 9 de 9; F2, en 10 de 17 (las otras 7 son de paridad y de casos que deben seguir saliendo).

**Pruebas existentes adaptadas en la ronda final, declarando el estado sin relajar nada:**
- `SendMessageTest` (5);
- `OutboundContentGuardTest`;
- `OutboundLandsInItsConversationTest` (2);
- `InternalSecretAuthoritySurfaceTest` (3);
- `UltronComposerStyleTest` (1).

Ahora declaran una plaza, porque el envío de máquina en General sin turno admitido se deniega a propósito (M2).

## 8. Bloqueos y decisiones que son suyas

1. **Una segunda persona con llave.** Las 5 llaves están solo en Super Admin. Soltar el freno o activar el General exige dos cuentas distintas.
   - Aviso: cuatro ojos significa dos cuentas, no necesariamente dos personas.
   - Las llaves se reparten por rol desde Roles.
2. **O-U7-1:** el JSON de beneficios de los planes 2 y 4. Es frente aparte (D10) y es requisito del General (`catalog_benefits`).
3. **Valores del General.** Presupuesto por hora y por día, y umbrales de bajada: no los he inventado. Sin ellos, el General no se activa.
4. **Ampliar más allá de la #991**, y si se enciende la admisión automática.
   - Una sola persona con `operations_manage` puede subir a 15 plazas.
   - Si quiere cuatro ojos también para eso, se añade.
5. **Turno mudo sin plaza en General** (G5): hoy no suspende nada. Hay que decidirlo antes de activar el General.
6. **Rutas internas de cobro.** `payment-links/send` no mira el freno. Es previo a este trabajo y queda fuera de su alcance.
7. **Autorizaciones pendientes:** fusionar en `main`, desplegar y registrar el avance en `avance.py`.

**Menores que quedan anotados.** Ninguno afecta a Canarios; conviene cerrarlos antes del General:
- **La pausa del emisor** todavía mide la antigüedad del entrante con `created_at`. Con la cola atascada, un mensaje escrito durante una pausa y procesado tras reactivar contaría como posterior.
- **Si falta la fila de ajustes,** la denegación es correcta pero no deja ERROR.
- **La tarjeta de «soltar el freno»** puede mostrar la petición de una cuenta ya desactivada durante unos 5 minutos, hasta que la guarda la marque como obsoleta. Aprobarla ya está impedido.
- **Pruebas del vigía:** 8 todavía fijan la variable de la canaria, que ya no se lee. Es limpieza de pruebas, sin efecto en el comportamiento.
- **Mensajes de validación del servidor:** salen en el idioma de `APP_LOCALE`. El CRM valida antes con sus propios textos en español.

## 9. Commits locales (sin push)

**Backend, `feat/ultron-operaciones`:**

| Commit | Contenido |
|---|---|
| `db838555` | Cimientos (5 migraciones, modelos, `UltronScope`, utilidad de pruebas) |
| `27bda304` | Bloque B (operación, API, vigía y órdenes) |
| `c14eff57` | Fusión del bloque A: `a2d38601` A.1, `822aecd5` A.2, `4aa28e69` A.3 |
| `df82974e` | Fusión del cierre de B: `320ce49f` y `01f3ea55` |
| `568b208d` | Fusión de F1: `67341cb1` |
| `209fdaa4` | Fusión de F2: `f6d1db19` |
| `ed3d0fc2` | Datos sintéticos en las pruebas y ejemplos nuevos (sin nombres ni teléfonos con aspecto real) |

**CRM, `feat/ultron-operaciones`:**

| Commit | Contenido |
|---|---|
| `e446900` | Página Operación, Mercadeo y permisos |
| `301ccd8` | La forma real del backend: aprobaciones, 422 y «Reanudar General» |
| `9665ad3` | Candidatas con 3 letras |
| `4bcd6e1e` | Datos sintéticos en las pruebas de Operación |

## 10. Estado de los árboles

**Activos**

| Árbol | Contenido |
|---|---|
| `_worktrees/ultron-ops` | Integración del backend, limpio |
| `_worktrees/ultron-ops-crm` | CRM, limpio |

**Fusionados y limpios, que se pueden retirar:**
- `_worktrees/ultron-ops-a`, `-b`, `-f1` y `-f2`: ramas de agentes, ya integradas;
- `_worktrees/ultron-ops-int-u`, `-s`, `-r` y `-m`: temporales de la batería y del ensayo de migraciones;
- `_worktrees/ultron-ops-crm-base`: temporal, el CRM de producción, para comprobar los fallos que ya existían.

**Bases de PostgreSQL de prueba** (`127.0.0.1:55432`): son desechables y se pueden borrar.

**Copias principales:**
- `Iron_Body_Crm/Iron-Body` y `Iron_Body_Crm/Iron-Body_Front`: **intactas**;
- sus cambios pendientes son ajenos (inventario, del 23-10).

## 11. Evidencia visual

**Con respuestas reales del backend integrado (commit final `209fdaa4`):** `capturas/datos-reales/`, 12 PNG.
- Resumen, Canarios, General e Historial, a 1440 y a 390.
- Seguridad vista por la segunda persona: aparecen «Aprobar» y «Rechazar».
- Seguridad vista por quien la pidió: «Cancelar», nunca «Aprobar».
- Seguridad tras soltar el freno.
- La cabecera de Mercadeo.
- Sin errores de página ni desplazamiento horizontal.

**Del agente del CRM, con la API simulada:** `capturas/`, 21 PNG. Las seis secciones a dos anchos, los diálogos, el freno echado y el General en verde.

## 12. Guía breve de uso

**Dónde:** Mercadeo → ULTRON Studio → pestaña **Operación**. Hace falta `ultron.operations_view`.

**Qué mirar primero:** en el **Resumen**, el modo que rige y la cadena de cerrojos (techo → freno → pausa → alcance). Si algo se corta, dice dónde.

**Para detener ULTRON**

| Acción | Dónde | Llave | Cómo se deshace |
|---|---|---|---|
| **Desactivar** (pausa) | Mercadeo o Seguridad | `operations_manage` (en Mercadeo basta `marketing.agent.manage`) | Inmediato y reversible |
| **Echar el freno** | Cabecera | `brake_engage` | Inmediato y para todo; soltarlo lo pide una persona y lo aprueba **otra** |

**Para añadir una conversación:** Canarios → **Asignar plaza**.
- Se busca por id, por las 4 últimas cifras o por un nombre de 3 letras o más.
- Se ve si la conversación es elegible.
- Se elige y se escribe un motivo.

**Gestión de una plaza:** se puede fijar o desfijar, suspender y reanudar, liberar o derivar a una persona. Las no fijadas se liberan solas tras 24 h sin mensajes del cliente.

**Para el General:** Activación General.
1. Con la lista previa en verde, una persona pide el cambio escribiendo «ACTIVAR MODO GENERAL».
2. **Otra** persona lo aprueba.
3. Con el General activo, los límites solo se pueden apretar.

**Historial:** cada acción, con su motivo y su autor.

## 13. Lista para autorizar la integración y el despliegue

1. **Autorización suya** para fusionar `feat/ultron-operaciones` en `main` (backend y CRM). Merge, no rebase; antes, `fetch` para ver si `main` avanzó.
2. **En `main`,** la puerta de diff del H9 pasa sola. Volver a ejecutar la batería y las 17 guardas.
3. **Respaldo** de la base y del código.
4. **Configuración en producción**, antes de migrar:
   - confirmar `MARKETING_ULTRON_CANARY_CONVERSATION_ID=991`;
   - con la configuración en caché, `config:cache` y los permisos de `www-data`.
5. **Migrar con el rol dueño** (`ironbody-migrate --path`). Comprobar que la plaza 1 es la #991, fijada, y que no hay más.
6. **Programador:** comprobar que `schedule:run` corre y que el almacén de caché admite cerrojos (`onOneServer`).
7. **CRM:** build sellado y `deploy-crm.sh` (rsync sin `--delete`).
8. **Comprobaciones previas en producción:**
   - que nadie escribió como persona en la #991 dentro de la cortesía (24 h por defecto), porque si no ULTRON no la atiende hasta que pase;
   - el `APP_LOCALE` de los mensajes del servidor;
   - si `auto_analyze` retiene el cerrojo de la conversación, porque puede dar el 409 `conversation_busy` a una respuesta manual.
9. **Después de desplegar:** un turno real en la #991, freno y suelta a cuatro ojos con dos cuentas, y la pantalla Operación y Mercadeo en producción.
10. **Reversión preparada:** la vuelta atrás de código del guion (siempre el PASO 2 antes que el PASO 1) y el paquete anterior del CRM. Las migraciones no se bajan en producción. El procedimiento completo está en `ENTREGA_INTEGRACION_Y_DESPLIEGUE.md` y `kit-despliegue/LEEME.md`.
