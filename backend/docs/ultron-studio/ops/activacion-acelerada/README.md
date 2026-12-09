# Primer canario de vencimientos · paquete preparado

**Estado: BORRADOR, APROBACIÓN PENDIENTE.** Estos archivos no registran personas, consentimientos, estrategias ni plantillas en producción. No contienen contactos, UUID productivos ni autorizaciones simuladas. Tampoco abren el envío. La [enmienda P9-11-A](../../plans/cierre/P9-11_ACEPTACION_ACELERADA_20261209.md) conserva por separado 24 horas de sombra real y al menos otras 24 horas después de la primera confirmación real de envío.

## Contenido para revisar

| Archivo | Uso y estado |
|---|---|
| `plantilla-studio-borrador.json` | Plantilla B existente, comercial/marketing, `es_CO`, cuerpo exacto de 209 caracteres y ejemplos ficticios. UUID y aprobación pendientes. |
| `plantilla-meta-payload.json` | Carga reconstruida y validada por los métodos reales de Studio y la guarda de Meta. **No se ha enviado.** |
| `estrategia-borrador.json` | Vencimiento entre cero y tres días, membresía activa, un paso WhatsApp, un contacto máximo, sin seguimiento; tres contactos/inscripciones por día, cooldown de 30 días. Referencia de plantilla y referencia a una versión aprobada existente pendientes: el archivo no es publicable. |
| `configuracion-propuesta.json` | Cupo 3/día, presupuesto US$0.10/día, tarifas propuestas verificadas, horario y controles que deben conservarse. No aplicado. |
| `consentimiento-borrador.json` | Nueva propuesta de texto comercial/WhatsApp para recordatorio y renovación. Reutiliza la URL y el responsable publicados en la política actual, con procedencia y fecha; la revisión humana/jurídica sigue pendiente. No se registra ni sustituye un consentimiento existente, ni se vincula una cuenta por coincidencia de nombre. |
| `manifiesto-borrador.json` | Huellas, aprobaciones pendientes, cero horas acreditadas y lista de destinatarios vacía. No es un acta de aceptación. |
| `snapshot-solo-lectura.php` | Sonda opcional de configuración, publicaciones y contadores sin datos de contactos. Produce una observación puntual; no certifica 24 horas continuas. |

La plantilla exacta para aprobar es:

> Hola, {{1}}. Le recordamos que su membresía en {{2}} vence el {{3}}. Si desea renovarla o tiene alguna pregunta, responda este mensaje y con gusto le ayudamos.
>
> Si no desea recibir más mensajes, responda BAJA.

Nombre Meta `membresia_por_vencer_v1`; variables `first_name`, `gym_name`, `membership_end_date_text`; ejemplos **ficticios** `Laura`, `Iron Body`, `15 de diciembre de 2026`. La fecha de ejemplo no se atribuye a ninguna persona real. El contenido se reutiliza de [la propuesta B existente](../../plans/informes-cierre/plantillas-propuestas.md).

## Importes y horario propuestos

Tres personas adultas distintas, elegibles y con consentimiento confirmado; un mensaje por persona, sin seguimientos. Precio base de Colombia: marketing US$0.0125 y utilidad US$0.0008 por mensaje, sin usar utilidad para esta renovación comercial. Tres mensajes marketing suman **US$0.0375**; el techo interno propuesto es **US$0.10**, sin incluir posibles costes adicionales de proveedor o impuestos. Se debe confirmar la facturación efectiva antes de activar.

Fuente: [tarifario oficial de Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing), archivo USD vigente desde 01-10-2026, consultado el 09-12-2026 a las 22:00:57 UTC, SHA256 `3e996b56a86d9e7f70a9cfded896c8f39a19cb0e88683ed06b28f191856c9260`. La procedencia y el archivo descargado se conservan en el checkpoint de activación (`meta-rate-card-provenance.json` y `meta-rate-card-usd.xlsx`).

Ventana propia: lunes a viernes `[10:00,17:00)`, sábado `[10:00,14:00)`, Bogotá. El calendario existente excluye domingos y festivos. La ventana de la estrategia se intersecta con el horario propio; no amplía el sábado. La primera promoción conserva **3/día y US$0.10**; cualquier aumento, por ejemplo a diez al día, necesita otra propuesta y aprobación. No existe incremento automático.

## Condiciones obligatorias antes de ejecutar

1. Dos personas reales verificadas, permisos y revisión independiente, contenido aprobado, destinatarios específicos y prueba de consentimiento por finalidad y canal.
2. Activar, mediante el procedimiento aprobado, `OUTREACH_CONSENT_REQUIRE_CONFIRMED_WHATSAPP_COMMERCIAL=true`: la concesión histórica de un lead no sustituye el consentimiento C9 confirmado para ese mismo teléfono. Las negativas y revocaciones prevalecen. Esta exigencia es del H9 comercial; no cambia General ni servicio.
3. Ensayos satisfactorios de revocación de consentimiento después de un 429 y antes del reintento, parada/freno, cancelación y cambio de contexto. No se activa hasta corregir y comprobar también la salida del outbox; una revisión inicial correcta no basta si un reintento posterior puede ignorarla.
4. Estado real y actual de Meta sin restricción impeditiva; plantilla enviada solamente tras aprobación humana, y luego aprobada por Meta con categoría, idioma, cuerpo y correspondencia exactos. `LIMITED` no es por sí solo un bloqueo absoluto ni una autorización: puede aceptarse si las restricciones documentadas y el cupo efectivo permiten el alcance aprobado. El incidente del 08-12-2026 requiere revisión humana; no se declara suspendido ni resuelto sin evidencia.
5. Sombra real de 24 horas de la versión identificada, matriz intensiva, revisión de seguridad y autorización específica de canario con los cupos, coste y horario anteriores.
6. Apertura separada y auditada de la puerta H9, configuración final y despliegue E.1 con respaldo y reversión. El asistido no se usa para hacer contactos previos ni se abre voz. Después, canario real y al menos 24 horas de observación desde la confirmación real recibida del proveedor antes de considerar una promoción independiente.

La autorización empresarial para preparar el paquete no acredita consentimiento del destinatario ni una aprobación de Meta. No se reutilizan destinatarios del incidente del 08-12-2026 sin autorización verificable confirmada. No se inventan vencimientos o identidades para que un canario califique. Los huecos del borrador se resuelven con datos y aprobaciones reales; no se rellenan con UUID de ejemplo.

## Pruebas offline y huellas

Desde `backend/`, ejecutar únicamente:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php vendor/bin/phpunit tests/Feature/Outreach/AcceleratedAcceptancePackageTest.php
```

El test usa los validadores, calendario, tarifas en micros y gobierno existentes, junto con identidades sintéticas en SQLite efímero y `Http::preventStrayRequests()`. Las aprobaciones que realiza son exclusivamente del fixture de prueba y no se trasladan al manifiesto. Esta selección no sustituye las carreras PostgreSQL ni la observación real exigidas por la enmienda.

Las huellas `sha256CanonicalJson` usan el JSON canónico del H9; las `sha256File` protegen los bytes de los archivos. La huella canónica de la carga Meta conserva la de la propuesta B original (`f089526d…`). `metaRequestSha256` es, por separado, la huella de los bytes producidos por `TemplateRequestGuard::payload`, cuyo orden de claves puede diferir del JSON canónico. Ninguna de esas huellas significa que exista una solicitud enviada a Meta. La estrategia completa solo tendrá una huella publicable después de resolver las referencias reales y revalidar todo el contenido.

La sonda de lectura se ejecuta desde el backend desplegado, sin copiar secretos ni crear sesiones:

```sh
ssh ironbody-vps 'cd /var/www/api/backend && runuser -u www-data -- php' < backend/docs/ultron-studio/ops/activacion-acelerada/snapshot-solo-lectura.php
```

Su transacción es PostgreSQL `REPEATABLE READ READ ONLY`; no activa nada, no envía mensajes ni aprueba versiones. Conservar cada salida y su hora real. No confundir la antigüedad de una bandera, un contador o una publicación con observación continua de una versión preparada.
