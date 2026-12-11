# Contrato operativo del permiso canario temporal · 12-12-2026

Preparación local inactiva. Este documento no acredita aprobación, observación, saldo ni estado actual de Meta. No ordena ejecutar los comandos siguientes en producción.

## Alcance cerrado del código

Fuente: `ProductionCanaryScope`, `CanaryAuthorization`, `OutreachCanaryAuthorizationCommand` y migración `2026_12_11_210001`.

| Dato | Valor inmutable |
|---|---|
| Ejercicio único | `wa-expiry-v1-20261212` |
| Estrategia | v1, parte `CANARY`, UUID `84b66c79-7111-488e-bb4f-b332b041dd4c` |
| Hash v1 | `b6270ed50ce2c8232f37dc62710ac9b1d1a6d88d2ab37beca92e07fa61bf955d` |
| Plantilla v2 | UUID `105ba413-5cb8-4a20-8239-73ee4dd53631` |
| Hash v2 | `31f40ce7d70cc63ba2b321d793421f16620771dfe02e4f417a0c5c699b04ab6d` |
| Destinatarios | Miembros `913`, `5846`, `6431`; registros canarios WhatsApp `2`, `3`, `4` |
| Meta | WABA `1381789767207733`; Phone Number ID `1223144674217717` |
| C9 | `c9-wa-comercial/2026-12-10.2`, hash `353d28f15d8a034f74a26c5fc143436e72bfcf130ad78038f9db4bcde54b9ab8` |
| Techo del ejercicio | Tres mensajes en total; uno por persona; USD `0.04` base como máximo |
| Precio fijado | USD `0.0125` = `12500` micros por mensaje; tres reservan `37500` micros |
| Ventana exterior | 12-12-2026 desde `18:00:15Z` / 13:00:15 Bogotá, hasta **antes** de `19:00:00Z` / 14:00 Bogotá |

La caducidad elegida debe ser posterior a la preparación y al inicio exterior, y como máximo `19:00:00Z`. No amplía el horario de la estrategia ni el horario propio: manda la intersección de todos ellos. El plazo no se renueva por cambio de día, reintento, reaprobación o reinicio. Si la aceptación no cabe en esta ventana, el código deniega; otra fecha requiere una decisión y un cambio revisado del perfil.

El permiso exige General todavía pausado, ámbito `general`, y las mismas versiones y fechas de su estado que quedaron fijadas al preparar. Conserva frenos globales/de canal/de estrategia y latch de emergencia, identidad, mayoría de edad, C9 confirmado para el mismo número, bajas, control humano, quejas, calendario, frecuencia, elegibilidad y cupos existentes. La plantilla tiene que conservar aprobación interna y la última comprobación válida `APPROVED` de Meta. Una queja o baja de cualquiera detiene el ejercicio entero de forma terminal.

Los vínculos, destinatarios y teléfonos se fijan desde las relaciones verificadas existentes; no se aceptan teléfonos, IDs alternativos ni overrides de alcance por CLI o variables de entorno. La preparación y aprobación no registran consentimientos ni crean conversaciones ficticias.

## Estado inactivo y persistencia

`OUTREACH_CANARY_AUTHORIZATION_ENABLED=false` es el valor por defecto. La migración crea cuatro tablas vacías, sin permisos otorgados ni aprobaciones. `OutreachSendGate` permanece cerrado. El comando no abre Gate, cambia modos, reanuda General ni envía mensajes.

La autorización tiene estados `prepared → approved → revoked`; revocada no se reactiva. La aprobación exige otra cuenta y otra persona verificada. Preparar requiere `ultron.canary_manage`; aprobar, `ultron.canary_authorize`; revocar, `commercial_automation.stop`. Para este gobierno se prevé #26 como preparadora y #27 como aprobador, sujeto a comprobar sus permisos y vínculos auténticos al ejecutar.

Claims únicos ligan autorización, destinatario, job y mensaje **antes** de HTTP, y fijan el payload canónico. El contador acumulado no se libera ni se reinicia. Un 429 explícito puede reintentar el mismo claim; una respuesta ambigua consume la reserva, detiene todo el ejercicio y no se reenvía a ciegas. Un receipt aceptado persistido se recupera sin un segundo HTTP. El fence PostgreSQL serializa estos tres envíos; una parada publica primero la revocación y espera después el HTTP ya iniciado antes de confirmar la parada. No puede retirar lo que Meta ya aceptó.

## Evidencia auténtica y comandos futuros

Los JSON siguientes son **formularios pendientes e inválidos**, no aprobaciones. Cada `null` debe sustituirse únicamente por una referencia o fecha auténtica y contrastable. No se cambia `false` a `true` hasta completar todas las verificaciones. Las referencias son cadenas de 10 a 300 bytes, sin caracteres de control; no incluir tokens, documentos personales ni secretos.

Preparación:

```json
{
  "reference": null
}
```

Aprobación independiente:

```json
{
  "approval_reference": null,
  "independent_review_reference": null,
  "shadow_acceptance_reference": null,
  "meta_checked_reference": null,
  "funding_reference": null,
  "restrictions_reference": null,
  "protocol_acceptance_reference": null,
  "prerequisites_confirmed": false,
  "shadow_completed_at_utc": null,
  "approved_at_utc": null
}
```

La fecha de aprobación no puede ser futura ni anterior a la terminación de sombra; ambas requieren UTC RFC3339 explícito (`Z` o `+00:00`). El servidor registra además su hora real. Las referencias deben permitir localizar el contenido, los tres destinatarios, la aprobación empresarial específica, la revisión independiente, la aceptación protocolaria y las comprobaciones actuales. La confirmación genérica de un diseño no sustituye estos actos.

Guardar evidencia fuera del repositorio y del directorio público, en rutas absolutas canónicas, ficheros regulares sin enlaces simbólicos, de hasta 16 KiB; usar permisos `0600`. El comando rechaza permisos para «otros» y JSON que no sean objetos.

```sh
# Solo lectura: consulta bandera, esquema y DTO sin datos de contacto.
php artisan outreach:canary-authorization status

# Futuro, solo tras autorización: sustituir todos los marcadores.
php artisan outreach:canary-authorization prepare \
  --by=26 \
  --request='<UUID-IDEMPOTENTE-AUTENTICO>' \
  --expires-at='<CADUCIDAD-UTC-RFC3339-VALIDA>' \
  --evidence='/ruta/privada/preparacion-real.json'

php artisan outreach:canary-authorization approve \
  --by=27 \
  --uuid='<UUID-DEVUELTO-POR-PREPARE>' \
  --evidence='/ruta/privada/aprobacion-independiente-real.json'

php artisan outreach:canary-authorization revoke \
  --by='<CUENTA-AUTENTICA-CON-PERMISO-DE-PARADA>' \
  --uuid='<UUID-DEVUELTO-POR-PREPARE>' \
  --reason=operator_stop
```

`prepare` puede dejar el registro en `prepared` con la bandera OFF; no concede ejecución. `approve` exige bandera ON y las verificaciones, pero tampoco abre Gate. La misma solicitud y evidencia de preparación devuelve el mismo registro; reutilizar el ejercicio con datos distintos falla. La misma aprobación no resetea reservas. Salidas: `0` éxito; `2` denegación concreta; `1` operación no verificable, que exige detenerse e investigar.

## Checklist previo a cualquier apertura separada

- Aceptación de sombra y revisión del cambio identificadas, con commits, horas y evidencias reales; ninguna incidencia crítica pendiente.
- Los tres socios siguen siendo adultos, elegibles y distintos, con identidad/titularidad verificadas, C9 vigente y autorización específica para el canario; no basta el consentimiento histórico de un lead.
- Consulta actual de WABA y número, calidad/capacidad y restricciones en Meta; comprobación humana del incidente del 08-12-2026. `LIMITED` o el nombre no demuestran por sí solos un bloqueo ni acreditan permiso para enviar: hay que identificar cualquier restricción aplicable.
- Plantilla v2 exacta aún aprobada, mismo nombre, idioma, categoría, contenido y componentes. Registrar la comprobación por el mecanismo oficial para que el bridge la vea.
- WhatsApp Manager / facturación: método de pago o fondos válidos, ningún vencido o suspensión aplicable, capacidad efectiva para tres mensajes; guardar evidencia actual sin credenciales.
- Tarifa comercial Colombia vigente y costes adicionales comprobados; el perfil solo admite `12500` micros de precio base. Si el coste o el presupuesto no cuadran, detenerse y revisar; no ampliar límites automáticamente.
- General continúa pausado, emergencia operativa, responsables de bandeja/parada disponibles; ausencia de duplicados, ambiguos o bajas pendientes; reversión ensayada.
- Aprobación humana específica del contenido, lista de tres, máximo uno por persona/tres total, USD `0.04` base, caducidad y riesgo residual; aprobación independiente acreditada.

Solo después se puede presentar el paquete de apertura separado: commit específico `outreach(sends-open):`, revisión, autorización expresa y despliegue E.1 compatible; configuración LIVE exclusivamente del alcance aprobado, bandera y registro aprobado, conservando General pausado y todos los frenos. Este documento no ejecuta ni autoriza esa secuencia. La observación real posterior permanece al menos 24 horas desde la primera confirmación auténtica registrada según P9-11-A, sin promoción automática.

## Protocolo y reversión

Referencia contractual: [P9-11-A, §§3 y 7](../ultron-studio/plans/cierre/P9-11_ACEPTACION_ACELERADA_20261209.md). La evaluación específica está en el expediente de trabajo `_checkpoints/campanas-canario-temporal-20261211/EVALUACION_P9-11-A.md` del workspace IRON_BODY.

Ese memo considera material este cambio de autoridad LIVE y exige observación posterior del candidato, además de simulación y revisión. La sombra corregida `11/12 13:00:15 → 12/12 13:00:15` Bogotá no acepta automáticamente esta nueva autoridad. Se preserva el T0 original `10/12/2026 10:40:06` Bogotá. No se ha concedido una excepción ni se garantiza LIVE el día 12; una alternativa requeriría enmienda/evaluación formal y autorización específica.

Ante fallo, baja, queja, ambigüedad, coste o restricción: parada oficial y revocación, conservar Gate cerrado/cerrarlo mediante el procedimiento aprobado, poner bandera OFF y mantener General pausado. La parada conserva evidencia y no puede deshacer un mensaje ya aceptado. Para revertir código, seguir E.1 con workers y configuración compatibles; no permitir que un worker antiguo entregue pendientes durante el cambio. Mantener tablas, claims, contadores, receipts y auditoría; no borrar filas, liberar reservas ni recrear el ejercicio. `down()` se niega a eliminar tablas pobladas. Reencender una bandera no resucita un permiso revocado.
