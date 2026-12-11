# Pruebas del permiso canario temporal

Son fichas, teléfonos, permisos, aprobaciones y respuestas de Meta **sintéticos**, sin acceso a producción. La constante `OutreachSendGate` sigue cerrada. Los dobles privados se inyectan por DI; no existe un override público de alcance.

SQLite (gobierno, cuatro ojos, payload, C9, cohortes, frenos y reintentos):

```sh
APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Outreach/Canary/CanaryAuthorizationGovernanceTest.php tests/Feature/Outreach/Canary/CanaryAuthorizationDeliveryTest.php tests/Feature/Outreach/Canary/CanaryAuthorizationCommandTest.php tests/Unit/Outreach/Core/LiveCanaryAuthorizationPolicyTest.php
```

PostgreSQL local en `127.0.0.1:55432`, rol `ironbody` con permiso para crear bases QA:

```sh
bash tests/Feature/Outreach/Canary/Support/run-postgres.sh
```

El script crea tres bases **nuevas** `subs_bea_qa_canary_*`, ejecuta la guardia de origen/caché/conexión antes de migrar y conserva las bases como evidencia. No carga `.env` ni usa credenciales reales. Los dos procesos de las carreras deben solaparse: una barrera PostgreSQL retiene ambos antes de reservar.

Se comprueban reserva única por trabajo y persona, mensajes competidores, límite acumulado 3 / USD 0,0375, intención de parada confirmada antes de esperar al HTTP ya iniciado, ACK posterior al HTTP, recuperación del recibo sin repetir HTTP y bloqueo de toda salida posterior. Los transportes son callbacks falsos; `Http::preventStrayRequests()` permanece activo.

Las carreras prueban las rutas del dominio utilizadas por el CRM: `OperationsState::engageBrake` y `changeMode(MODE_OFF)`, incluyendo sus transacciones. Las pruebas de esquema verifican CHECK, FK compuesta, auditoría inmutable, permisos de `iron_app` y reversión que preserva filas. El rol QA se crea dentro de la transacción de la prueba y se revierte.

La prueba adicional del orden de locks inyecta deliberadamente dos fallos en el banco sintético: H9 clasificado `failed_to_start` pese a una aceptación persistida, y `metadata.kind=reply` manipulado en el mensaje aceptado. Sin esos fallos N1 corta el segundo contacto antes del lock. Incluso en ese caso adversarial, la reconciliación del recibo y otro trabajo del mismo target terminan sin deadlock, conservando una sola plaza y cero HTTP adicionales. No se cambian límites ni controles del código.

Para repetir únicamente las carreras afectadas: `bash tests/Feature/Outreach/Canary/Support/run-postgres.sh brake off`.
