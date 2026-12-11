# Preparación histórica de TOTAL ACCESS

Este parche permite previsualizar una cohorte real y una fecha. **No es una estrategia operativa ni añade un disparador al motor.** No autoriza LIVE, abre Gate, modifica planes, crea conversaciones, consentimientos, eventos, oportunidades, trabajos o claims.

`OUTREACH_CAMPAIGN_PREPARATION_ENABLED=false` es el defecto. Tanto el servicio de preparación como su CLI retornan desactivados antes de consultar la base. El catálogo, su versión/hash, los dominios vendibles y el replay de v1 permanecen idénticos, incluso cuando se habilita esta preparación local.

## Fuente histórica y datos desconocidos

`HistoricalPaidPlanAudience` lee únicamente `payments` en los estados cobrados oficiales de `PaymentController::PAID_STATUSES`, con fecha efectiva `COALESCE(paid_at,created_at)` no posterior a `as_of_utc`. Un pago fallido, pendiente, anulado, revertido o reembolsado no acredita la cohorte. Las fechas nulas/futuras no se reemplazan por fechas inventadas; no se requiere ni se altera una factura fiscal.

Los IDs se validan en `HistoricalPlanDomains`, separado del dominio de productos vendibles. Un plan histórico puede estar inactivo, no vendible o archivado: no se reactiva para leer su historia. Se normalizan los IDs como enteros positivos únicos ordenados. Para esta preparación los IDs auténticos identificados son15 y22, sujetos a confirmar el alcance comercial de ambos.

Se resuelven las relaciones auténticas del pago tanto por miembro como por usuario mediante `SubjectResolver`. Ambas deben resolver a la misma persona si están presentes; una contradicción o relación ilegible se excluye y se cuenta. Se deduplica por identidad/usuario y clave canónica; compartir un teléfono nunca une personas. La etiqueta actual del plan no sustituye una compra histórica.

La previsualización conserva por separado adulto/menor/edad desconocida, preparación WhatsApp y política C9 actual. **La política C9 actual no demuestra que su texto legal cubra la nueva oferta.** `offer_consent_verified=false` expresa que este preparador no ha verificado un consentimiento individual para la oferta. No registra ni concede autorizaciones. La intersección de los canarios913/5846/6431 con la cohorte también se informa explícitamente, sin presumirla.

## CLI oficial de previsualización

Ejemplo futuro/local, sólo con bandera de preparación habilitada y una cuenta auténtica verificada con `ultron.strategies_edit` y `members.view`:

```sh
php artisan outreach:campaign-preparation --by=27 \
  --campaign-key=total-access-clases-20261214 --on=2026-12-14 --plans=15,22
```

La consulta PostgreSQL se ejecuta en `REPEATABLE READ READ ONLY` y termina con rollback. Usa caché en memoria durante la consulta para no escribir permisos en una caché persistente. No admite `as_of` futuro desde CLI: usa el instante real del servidor. `as_of_utc` identifica la referencia de los datos y `generated_at_utc` la generación del resultado; no acreditan observación de sombra ni aprobación.

Por defecto no exporta personas ni pagos fuente. `--include-ids` incluye únicamente IDs internos y pagos que permiten revisar la trazabilidad: conservar el resultado en un archivo privado, nunca en una ruta pública. No muestra nombres, documentos, números de teléfono, importes ni referencias bancarias. El CLI no guarda el resultado en la aplicación ni registra una aprobación ficticia.

La clave `preparation_cycle_key` se deriva de clave propuesta, fecha de Bogotá y hash de planes/personas canónicas. Es estable al repetir/reordenar planes. **No es una reserva persistente ni garantiza un único envío en runtime.** Cambiar la fecha/cohorte cambia la huella y requiere otra revisión; no autoriza un segundo mensaje. La futura inscripción fechada necesitará una clave persistente independiente de cambios de la muestra, con sus límites y concurrencia probados.

## Lo que falta para una estrategia operativa

Este parche no fuerza `membership.expired_window`, `member.inactive`, el plan actual ni eventos `payment_approved` inexistentes para representar «tuvo TOTAL ACCESS». La integración de un disparador fechado y una fuente histórica en el catálogo exige su propio cambio/versionado, simulación y revisión; aquí se conserva el contrato anterior.

Antes de completarla faltan términos auténticos (clases, sedes, cómputo de dos semanas, canje, participación de activos/inactivos y demás condiciones reales), texto legal y consentimientos de esa finalidad, plantilla aprobada por Meta, objetivo/éxito, cupos/presupuesto y aprobación independiente. Ningún borrador ni prueba del motor sustituye esos actos.

La autorización canaria de8dd9ac8d sigue limitada a v1/plantilla v2 y sus tres destinatarios: no habilita esta oferta. El protocolo P9 y la autorización específica LIVE permanecen separados. Este código de preparación no se ha desplegado con el despliegue inactivo de8dd9ac8d.
