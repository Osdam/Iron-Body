# Enmienda P9-11-A · Aceptación acelerada de Campañas automáticas

**Fecha de elaboración:** 09-12-2026. **Ámbito:** Hito 9, primera estrategia de vencimientos por WhatsApp. **Estado:** preparada para ratificación en el paquete de aprobación del primer canario; no acredita observaciones ni autoriza envíos. Referencia de código de partida: backend `98cbadfd`.

## 1. Mandato y alcance contractual

El propietario solicita sustituir el requisito interno de siete días de sombra por una ruta acelerada, preferentemente de 24 horas, con pruebas intensivas, contactos autorizados, revisión independiente y aprobación previa del contenido, destinatarios, cupos y estado de Meta. La autorización del 09-12-2026 permite **preparar** la enmienda, configuración, código necesario, pruebas y revisión. La presentación a Meta de una plantilla y los envíos reales quedan sujetos a las aprobaciones humanas específicas indicadas por el propietario.

Esta enmienda añade una alternativa a P9-11 del [contrato H9, §14 y decisiones previas a cada fase](../../ULTRON_STUDIO_H9_CONTRACT.md). No cambia las observaciones, fechas, aprobaciones o resultados históricos de ese contrato, del [plan de activación](../../ULTRON_STUDIO_ACTIVACION_POR_ETAPAS.md) ni del [runbook](../../ops/RUNBOOK_H9.md). El texto histórico de siete días permanece como ruta ordinaria. Cuando se acepte expresamente esta enmienda para una versión identificada, la alternativa siguiente sustituye **solo** esa duración de sombra.

Quedan fuera ULTRON General, Sofía Voice, sus versiones publicadas, los canales de voz y cualquier apertura general de campañas. La declaración de un canal como implementado no equivale a su apertura.

## 2. Cláusula alternativa de P9-11

Se admite pasar de la sombra a la preparación del primer canario automático cuando concurran **todas** estas condiciones:

1. Al menos **24 horas reales y continuas de sombra supervisada** de la versión aprobada y publicada de la primera estrategia, con programador y monitor operativos, trazas contrastables y ningún contacto real causado por esa ejecución.
2. Matriz intensiva de pruebas de §4 completa, incluidos los escenarios que una sola jornada no permite observar, sin fallos críticos ni casos omitidos que afecten al primer envío.
3. Revisión independiente favorable sobre identidad, consentimiento, dinero, duplicados, concurrencia, envío, cancelación y parada. La autora de una estrategia o plantilla no actúa como su propia aprobadora mediante otra cuenta.
4. Prerrequisitos de §5 resueltos y evidencia sellada de §6, ratificados en la aprobación final del canario por el propietario y por la persona independiente que corresponda al gobierno existente.

**La reducción a 24 horas es técnicamente aceptable como una aceptación con alcance reducido y riesgo residual reconocido.** Las simulaciones amplían la cobertura de reglas; no producen siete días de observación de tráfico real ni demuestran por sí mismas salud de Meta o aceptación de los destinatarios. No se declarará una equivalencia temporal o estadística inexistente. Cualquier fallo crítico impide usar esta alternativa hasta corregirlo y verificarlo; si no puede justificarse el riesgo residual, se mantiene la ruta ordinaria o una observación más larga acordada expresamente.

No se reduce la observación real del canario posterior: **mínimo otras 24 horas**, según §7. No se reducen los mínimos de contactos ni se debilitan los frenos para hacer pasar la aceptación.

## 3. Reloj y validez de la sombra

El acta de inicio fijará `shadow_started_at` con hora UTC real del servidor y su representación en `America/Bogota`, commit desplegado, identificador y hash de la versión, plantilla, actor y revisora. El reloj empieza cuando esa versión identificada está publicada, se verifica el modo `shadow` y comienza a evaluarse por las tareas previstas. **No empieza por la fecha de creación de un borrador, por un reloj sintético ni porque una bandera lleve semanas encendida.** Una ejecución sin estrategia o sin decisiones contrastables no acredita esta aceptación.

La bitácora conservará las pasadas, decisiones, inscripciones/trabajos simulados cuando procedan, frenos, incidencias, volumen y verificaciones al inicio, al final y durante la jornada. Debe permitir contrastar la cadencia real con la del programador, incluyendo cierre y apertura de la ventana cuando sucedan. No se fabrican filas, se retrofechan trabajos, se editan fechas ni se transforma un `deny` en un contacto exitoso.

La tramitación de Meta y la recogida de autorizaciones pueden avanzar en paralelo. Si un bloqueo externo limita la sombra, se declara expresamente en la bitácora: una denegación por plantilla pendiente no demuestra el camino positivo de envío. Ese camino debe probarse con proveedores falsos en el banco y reevaluarse con el estado real de Meta antes de autorizar el canario. Una sombra vacía, ilegible o con lagunas sin explicar no se da por superada por el mero paso del tiempo.

Un cambio material de contenido, audiencia, finalidad, plantilla, política, límites o implementación de envío exige nueva simulación y revisión; se abre una ventana de sombra para la versión modificada en lugar de heredar horas de otra versión. Si una incidencia compromete la validez de la observación, la corrección y el reinicio de la ventana quedan fechados en el acta.

## 4. Matriz intensiva complementaria

Se reutilizan las suites y los bancos existentes; no se reconstruye el motor. Cada bloque debe registrar comando, entorno, commit, casos/aserciones, resultado y fecha reales. Los relojes adelantados se identifican como **simulación**, nunca como observación de producción. Los proveedores se falsifican y la red no prevista se niega; los datos son sintéticos o una consulta autorizada de solo lectura y seudonimizada.

| Control | Comprobaciones necesarias para la ruta acelerada |
|---|---|
| Elegibilidad y exclusiones | Vencimiento y renovación en los límites de fecha; audiencia que deja de calificar; sin datos; menor; solicitud humana; queja; supresión; baja; cartera y conflicto de finalidad; ningún contacto comercial sin consentimiento confirmado para finalidad y canal. |
| Identidad y duplicados | Socio y lead de una misma persona, teléfono compartido, varios contactos/registros, estrategias que compiten, repetición del barrido, reintento y reinicio. Una misma operación no produce dos envíos. |
| Frecuencia y calendario | Día operativo de Bogotá, apertura/cierre, fin de semana y cambios de día; límites diarios/semanales, intervalo entre contactos y elección de canal. Simular toda la semana no sustituye el reloj real. |
| Cupos y dinero | Precio ausente/cero, agotamiento y borde exacto de cupo/presupuesto, dos workers que reservan simultáneamente, liberación/conciliación y respuesta ambigua. El gasto se reserva antes de enviar y nunca se excede por una carrera. |
| Consentimiento y cuatro ojos | Revocación entre planificación y despacho o reintento, incluido un reintento del outbox tras un 429; parada, cancelación o cambio de contexto antes del reintento; prueba ausente; misma persona con dos cuentas; permisos insuficientes; aprobaciones independientes y vínculos verificados. |
| Meta y plantilla | Plantilla no aprobada, idioma/categoría/mapeo incorrectos, revisión/cambio posterior, restricciones y errores del proveedor. No se sustituye una categoría ni un canal para eludir restricciones. |
| Cancelación y parada | Pausar o revertir la estrategia durante planificación/despacho; parada global y de canal; freno activo; petición humana y baja; cancelación del seguimiento; trabajo ambiguo sin reenvío ciego. |
| Concurrencia y persistencia | Reserva y exclusión entre procesos PostgreSQL reales, idempotencia persistente tras reintentos, reconciliación y ausencia de duplicados en jobs/outbox/mensajes. SQLite por sí solo no acredita las carreras. |
| Auditoría y límites de ámbito | Cadena de publicación y evidencias verificables, estados y huellas, monitor/SSE y recuperación; sombra sin tráfico saliente, sin cambios en General/Sofía ni sus versiones. |

Referencias reutilizables: `tests/Unit/Outreach/Core/`, `tests/Feature/Outreach/{Facts,Guards,Run,W9,B9Cierre,Schema}/` y `tests/Feature/UltronStudio/Strategies/`. Entre las guardas concretas están `H9ShadowNeverRunsLiveTest`, `OutreachStopAndGateTest`, `H9IdempotencyRaceTest`, `OutreachRaceTest`, `OutboxTemplateRetryRecheckTest`, `OptOutAcrossMediaTest`, `OutreachFourEyesGuardTest` y las de simulación/cuatro ojos de estrategias. El acta final diferencia resultados actuales de resultados históricos reutilizados y explica qué verifican las omisiones.

## 5. Condiciones previas que se conservan

| Bloqueo | Evidencia exigida antes de un envío real |
|---|---|
| Personas y permisos | Dos personas reales distintas, vínculo verificado cuenta → identidad; bootstrap trazable por el mecanismo existente. Identidad o facultad no se deduce de un nombre técnico ni se fabrica para cumplir cuatro ojos. Llaves mínimas y responsabilidad de bandeja según P9-12; nadie comparte una contraseña. |
| Estrategia | Una estrategia de vencimientos, versión/hash identificados, simulación requerida, aprobación independiente y publicación exclusivamente `CANARY`. Sin promoción anticipada a la audiencia general. |
| Plantilla | Texto exacto, variables y ejemplos, finalidad, categoría e idioma aprobados humanamente **antes** del envío a Meta; dictamen de Meta y correspondencia exacta con la versión del Studio antes de usarla. No se fuerza una plantilla comercial como `utility`. |
| Meta | Consulta actual del número, WABA, restricciones, capacidad/calidad y estado de plantilla. Se adjunta evidencia posterior al incidente del 08-12-2026. Ausencia de errores en logs o calidad verde, por sí solas, no prueban ausencia de restricciones. `LIMITED` no implica por sí solo bloqueo absoluto: puede aceptarse si las restricciones conocidas y el cupo efectivo permiten los tres canarios autorizados. Estado ambiguo o bloqueo aplicable al alcance: no enviar, investigar o esperar la decisión de Meta. El incidente del 08-12-2026 requiere revisión humana y no se declara resuelto sin evidencia. |
| Consentimiento y cumplimiento | Texto vigente aprobado, evidencia verificable y confirmada por el mecanismo existente para cada canario y finalidad/canal; bajas, supresiones y exclusiones vigentes. Esta ruta exige `OUTREACH_CONSENT_REQUIRE_CONFIRMED_WHATSAPP_COMMERCIAL=true`: el `granted` histórico de un lead no sustituye C9 confirmado para el mismo teléfono y las negativas prevalecen, también al reintentar. P9-15 y P9-22 siguen aplicando; la autorización empresarial general no sustituye el permiso del contacto ni el visto bueno requerido. No se reutilizan contactos comerciales del incidente sin consentimiento confirmado. |
| Canarios | Lista explícita de destinatarios, identidad y canal, motivo de elegibilidad, prueba de consentimiento y aprobación independiente. Solo canarios activos del canal, dentro de la capacidad existente; no se desplaza ni altera el canario de voz para liberar cupos. |
| Costes y gobierno | Precios actuales positivos y verificables, cupos de canal/estrategia/inscripción y presupuesto conservador aprobados por el propietario; horario, frecuencia, encargado de respuesta y parada, monitoreo y reversión ensayados. Ningún cero se presenta como coste gratuito. |
| Puerta de envío | `OutreachSendGate` continúa cerrado durante la preparación. La apertura requiere el commit específico `outreach(sends-open):` con autorización citada, revisión y despliegue E.1 compatible; no se agrupa con una apertura de voz ni se usa una edición temporal en producción. Las banderas, modo, canales, credenciales, consentimiento, presupuesto y demás guardas siguen siendo independientes. |

La primera propuesta limita la fase inicial a **tres personas canarias reales y distintas**, con consentimiento confirmado y elegibilidad verificada. El paquete preparado propone una estrategia `membership.expiring_window`, finalidad `commercial`, exclusivamente por plantilla WhatsApp, un paso y sin seguimiento comercial; una ventana de tres días antes del vencimiento se somete a la validación del parámetro del catálogo. Propone cupo de tres mensajes al día, presupuesto máximo de **US$0.10 al día**, lunes a viernes de 10:00 a 17:00 y sábado de 10:00 a 14:00 en Bogotá, sin domingos ni festivos. No se inventan vencimientos de las personas canarias para que califiquen. Los reintentos técnicos conservan la idempotencia y las reservas existentes; no crean un segundo contacto comercial.

Estos valores están **propuestos, no aprobados ni aplicados**. Las tarifas actuales de Meta y cualquier coste aplicable deben verificarse antes de aceptar el presupuesto; un techo insuficiente bloquea, no se amplía automáticamente. El acta de aprobación fijará los destinatarios exactos, identificadores y hashes, cupos, presupuesto, tarifas y horario; si los mínimos del canario no caben en esos límites, se alarga la observación o se solicita otra decisión formal, sin bajar los mínimos silenciosamente.

## 6. Paquete de aprobación y prohibiciones de ejecución

Se distinguen tres actos que no se sustituyen: aprobar el contenido interno y la versión de estrategia para su sombra; aprobar el texto exacto y autorizar su presentación a Meta; y autorizar el canario real cuando se haya superado la sombra y estén resueltos los requisitos de envío. La presentación a Meta puede avanzar en paralelo con la sombra, después de su aprobación humana específica; no exige esperar a la aceptación final del canario. No autoriza mensajes a contactos.

La aprobación final del canario debe ser concreta: esta enmienda, versión/hash de estrategia, texto y versión de plantilla, categoría/idioma y estado de Meta fechados, destinatarios canarios, consentimiento de cada uno, cupos, presupuesto/tarifas, horario, personas responsables, revisión independiente, evidencias de sombra/pruebas y procedimiento de parada/reversión. Los documentos pueden estar preparados en paralelo; una casilla pendiente sigue siendo pendiente.

Se registrarán en el mismo expediente, sin inventarlos:

- `prepared_at`, `approved_at`, autora y aprobadora con personas verificadas;
- `shadow_started_at`, `shadow_completed_at`, hashes y referencias de observación;
- resultados reales de pruebas y revisión, incidencias y resolución;
- `meta_checked_at`, dictamen de plantilla y fuente de las tarifas;
- `live_authorized_at`, inicio/fin del canario real y decisión posterior de promoción.

Hasta contar con la aprobación específica de contenido y presentación no se presenta la plantilla a Meta. Hasta la aprobación final del canario no se abre el envío, no se cambia a una ejecución real ni se manda un mensaje de prueba a un contacto. La preparación de parches y comandos no equivale a su ejecución en producción.

## 7. Canario real y promoción posterior

Tras superar la sombra acelerada y recibir la aprobación específica, se inicia únicamente la versión `CANARY` a los destinatarios autorizados y dentro de la ventana. El tiempo de observación real empieza con la **primera confirmación de envío real de ese canario observada por el servidor**, y se exigen al menos **24 horas reales desde ese instante** antes de promover. Las horas de publicación consumidas en sombra no satisfacen este requisito adicional.

El cómputo existente de `StudioStrategyEvidence` usa la fecha de publicación y filtra contactos `live`; por ello, la guarda adicional de esta ruta para WhatsApp debe medir otra ancla: un trabajo único `live` de parte `canary`, de la versión publicada, con resultado cuya fuente sea `meta_status` y cuyo estado sea `sent`, `delivered` o `read`. La fecha que inicia las 24 horas es `created_at`, la recepción real registrada de esa confirmación; no una fecha del proveedor retroactiva. Tanto la fecha del evento (`occurred_at`) como su fecha de registro deben encontrarse entre la publicación y el instante actual de medición. `queued`, una intención de envío, `will_retry`, un resultado simulado o una fecha futura no acreditan esta ancla. Varios estados del mismo trabajo no son contactos adicionales.

La revisión de promoción debe comprobar ese inicio real y su trazabilidad, además de las condiciones existentes, con pruebas de separación sombra/canario, sin alterar hechos históricos. Este endurecimiento se limita a la ruta WhatsApp; no cambia el funcionamiento ni las versiones de voz/Sofía. No se modifica un mínimo existente para superar una medición insuficiente.

Para promover se conservan la evidencia verificable de P9-19/P9-20, el umbral vigente de contactos (por defecto tres), cero negativas N1 posteriores, cero trabajos ambiguos sin resolver, tasa de baja dentro del umbral y los restantes controles existentes. En esta primera fase, cualquier queja o baja de un canario provoca pausa y revisión humana antes de continuar, aunque otro umbral general todavía no se haya superado. El criterio de observación de al menos 24 horas solo podría variar por una evaluación nueva y autorización formal, ausentes en esta preparación.

La promoción no es automática al vencer el reloj. Exige decisión humana independiente, estado de Meta actualizado y lista/audiencia elegible con consentimiento confirmado. La primera promoción conserva tres contactos al día y un techo de US$0.10, sin incremento automático. Un aumento, por ejemplo a diez contactos al día, requiere otra propuesta y autorización humana. Se mantiene vigilancia de calidad, fallos, bajas, ambigüedad y gasto; ningún socio entra solo por aparecer en la base o haber recibido mensajes anteriores. Un bloqueo o restricción de Meta incompatible con el alcance autorizado, una degradación que requiera revisión, un fallo de consentimiento, un duplicado, una brecha de presupuesto o una ambigüedad no resuelta detiene el avance.

## 8. Calendario honesto y reversión

Si todos los demás requisitos están resueltos, la hora más temprana para autorizar el primer canario es posterior a `shadow_started_at + 24 h` y a la aprobación específica, dentro del horario permitido. La hora más temprana de promoción es posterior a la primera confirmación real registrada más 24 horas y a la evidencia/decisión de §7. Meta y las aprobaciones humanas pueden desplazar ambos hitos; no se promete una fecha fija ni se computan periodos inexistentes.

La parada usa los mandos, frenos y cancelaciones ya desplegados; se conserva la auditoría y no se borran trabajos, resultados ni decisiones. El rollback de código/configuración sigue E.1 y sus respaldos, sin reactivar trabajos caducados ni reproducir mensajes ambiguos. La preparación de esta ruta no abre otras funcionalidades ni altera versiones publicadas de ULTRON General o Sofía Voice.
