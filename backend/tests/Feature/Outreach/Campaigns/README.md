# Permiso de envío TOTAL ACCESS: procedimiento independiente

Este módulo no aprueba el contenido comercial, no enciende un canal y no gira `OutreachSendGate`. Nace sin registros y con `OUTREACH_TOTAL_ACCESS_SEND_AUTHORIZATIONS_ENABLED=false`. El permiso temporal de vencimientos de `8dd9ac8d` no autoriza esta campaña.

El despliegue preparatorio E.1 mantiene OFF las cinco banderas: perfiles C9, preparación de campañas, ofertas aprobadas, campañas fechadas y autorizaciones de envío. No se ejecutan prepare/approve/bind ni se crean registros de prueba en producción para verificar la instalación.

## Prerrequisitos auténticos

1. Propuesta de Yuri completa y aprobación empresarial/independiente: dos semanas de **clases** gratis, clases incluidas, inicio del beneficio, canje, condiciones y estado de membresía admitido. La fecha de envío general es el 14-12-2026; no se infiere de ella cuándo se disfrutan las clases.
2. Fuente R-02 creada/aprobada por `outreach:approved-offer`, plantilla oficial creada y aprobada en Studio, enviada a Meta tras autorización humana y reflejada como APPROVED. La excepción solo cubre ese contenido/hash y sus bindings, sin cambiar R-02 globalmente.
3. Borrador fechado construido desde la fuente real; guardar, simular, congelar y aprobar la versión; asociarla mediante `outreach:approved-offer --strategy-version`; publicar en SOMBRA por el procedimiento de Studio. Conservar UUID/hash de oferta, versión y plantilla. No inventar UUIDs futuros.
4. Aviso promocional C9 aprobado y configurado por el procedimiento oficial. Los tres canarios necesitan consentimiento auténtico vigente para ese aviso, identidad adulta, titularidad/número verificados, destino auditado y autorización de prueba independiente. C9 .2 de vencimientos no se amplía a esta promoción.
5. Tres canarios propios activos en el registro oficial, sin aumentar automáticamente el máximo global de tres. Si está ocupado por vencimientos, decidir/autorizar la rotación por separado; conservar todos los historiales y observaciones.
6. Aceptación P9 propia de la versión; Meta/número/restricciones/fondos/precios comprobados de nuevo; destinatarios, horario, cupos, presupuesto y caducidad expresamente aprobados. Ninguna revisión automática sustituye esas aprobaciones.

## Preparar y aprobar el permiso

La orden oficial es `php artisan outreach:campaign-send-authorization`. `status` es consulta; las otras acciones necesitan `--by` con una cuenta activa y persona real verificada. No usar SQL manual ni suplantar al actor.

`prepare` recibe `--offer-id`, `--part=canary|general`, `--members` (IDs canónicos privados), `--daily-cap`, `--budget-micros`, `--expires-at` UTC, `--request` UUID idempotente y `--evidence` con una ruta absoluta privada. El JSON incluye una `reference` auténtica. El permiso conserva oferta/términos/contenido, estrategia/versión, plantilla, destinatarios, teléfono seudonimizado, UUID del consentimiento vigente y estado exacto de General. No almacena teléfonos en el scope.

El preparador necesita `ultron.strategies_edit`. El aprobador necesita `ultron.strategies_publish` y `ultron.canary_authorize`, y debe ser otra cuenta **y otra persona**. `approve --uuid=… --by=… --evidence=/ruta/privada.json` requiere bandera específica activa y evidencia auténtica; no modifica Gate, modo ni canales.

Campos de la evidencia de aprobación:

```text
approval_reference
independent_review_reference
meta_checked_reference
funding_reference
budget_reference
live_authorization_reference
prerequisites_confirmed = true
protocol_acceptance:
  route = ordinary | formally_approved_exception
  strategy_version_uuid
  strategy_content_hash
  document_sha256
  reference
  owner_approval_reference
  independent_approval_reference
  test_evidence_reference
  approved_at_utc
  shadow_completed_at_utc
```

Las referencias deben existir realmente; no basta copiar etiquetas del ejemplo. Fechas UTC RFC3339 estrictas, nunca futuras. La ruta `ordinary` exige 86.400 segundos desde la primera decisión SHADOW de esa versión hasta la finalización acreditada. La versión también debe tener **un trabajo propio simulado válido por cada uno de sus tres canarios**: job `mode=shadow`, `channel=simulated`, `status=simulated`, versión/hash exactos y outcome determinista `not_attempted`/`simulated`, anterior al cierre acreditado.

Se exige una evaluación reciente (última hora). Los candidatos ya inscritos en una estrategia de un contacto no generan nuevas decisiones: se admite también un `outreach_runs` real de esa estrategia/disparador, `kind=sweep`, `mode=shadow`, `status=completed`, sin error, iniciado/finalizado dentro de la ventana. Esto no fabrica decisiones, reinscribe personas ni convierte el mero paso del tiempo en evidencia positiva.

La ruta excepcional **no está aprobada por estar implementada**. Exige además `risk_acceptance_reference`, `boundary_evidence_reference`, `friday_close_observed_at_utc` y `saturday_open_observed_at_utc`: observaciones reales del viernes 11 entre 17:00–18:00 y sábado 12 entre 10:00–11:00 Bogotá. Deben corresponder al horario finalmente aprobado y disponer de decisiones/sweeps auténticos en cada frontera. Si el horario es otro, se rechaza y se reevalúa formalmente. No reinicia el T0 de vencimientos ni acorta las 24 horas reales del canario.

La primera decisión SHADOW de la propia versión debe ser anterior al viernes 11 a las 17:00 Bogotá. Empezar después del cierre y declarar otra hora posterior dentro de 17:00–18:00 no acredita el cruce. `P9CampaignAcceptanceTest.php` prueba 19 h 15 min de observación auténtica sintética, ausencia de cada frontera y comienzo tardío, sin insertar o retrofechar evidencias.

GENERAL exige también tres aceptaciones Meta auténticas de su propio canario y evidencia de esa versión con al menos 24 horas reales, sin bajas, N1 posterior o ambigüedad abierta. Preparar su permiso después de completar esa observación y comprobar de nuevo los requisitos; no dejar una preparación anticipada pendiente junto a un canario que vaya a caducar. No hereda observaciones ni personas de la otra campaña. La ruta ordinaria iniciada después del viernes a las 15:00 ya no permite GENERAL el lunes 14; la fuente actual tampoco permite enviarla el martes 15 sin una nueva decisión de fecha/alcance.

La aprobación independiente de GENERAL, tras las comprobaciones, retira en la misma transacción únicamente el permiso canario de esa oferta con motivo `campaign_canary_phase_completed` y registra el sucesor. Conserva los tres recibos, claims, contadores y consentimientos. Este cierre auditado de fase evita que la caducidad del permiso viejo retire después el nuevo. Una emergencia, baja o cambio de identidad sigue revocando toda la campaña.

La referencia de Studio conserva `canaryOnly=true` y R-12 global intactos. La aprobación GENERAL debe incluir además `campaign_general_scope_approved=true` y una `canary_only_reference_exception_reference` auténtica que autorice únicamente esta oferta/versión/destinatarios. El marcador derivado del servidor solo permite superar esa declaración heredada en LIVE, WhatsApp, parte `rest`, disparador fechado y permiso vigente. Los demás controles N3 y las campañas/General ajenos permanecen bloqueados. No basta aprobar R-02 o instalar el código.

## Dinero, duplicados y frenos

Precio base fijado: 12.500 millonésimas USD por mensaje. Tres canarios consumen como máximo 37.500, con techo aprobado de 40.000. El precio debe verificarse antes de autorizar; impuestos/cargos externos no se presentan como incluidos. GENERAL requiere su propio cupo/presupuesto aprobado, dentro del techo técnico, sin aumentar automáticamente las tres unidades diarias actuales.

Los claims persistentes son únicos por campaña/persona y campaña/teléfono **entre fases y autorizaciones**; cambiar de día, UUID o permiso no repone el contacto. Cada mensaje/job tiene un solo claim. El presupuesto acumulado no se libera por respuestas rechazadas o ambiguas. Un 429 conserva el mismo claim para reintento seguro; una respuesta ambigua bloquea nuevos envíos y revoca la autoridad, sin repetir el HTTP. El recibo aceptado es durable y se concilia sin un segundo envío, incluso tras revocación o un crash.

Planificación, despacho, outbox y reintentos vuelven a validar fuente, bindings, permiso, identidad, C9 exacto, bajas, canarios, horario, cupos, presupuesto y frenos. General sigue pausado. El freno global, `UltronAbortLatch`, pausa/revocación explícita, cambio del estado de General o cambio de consentimiento mantienen prioridad.

## Revocación y reversión

`revoke --uuid=… --by=… --reason='motivo auténtico'` exige `commercial_automation.stop`. Publica primero la intención de revocación en una transacción corta y espera después al fence: cuando confirma, ningún HTTP nuevo puede empezar bajo el permiso retirado. No depende de que la bandera siga ON; los frenos globales revocan también con esquema auxiliar parcial.

La migración `230001` es aditiva, con restricciones de dinero/cuatro ojos, scope/targets inmutables, claims terminales y eventos sin borrado. `iron_app` recibe solo SELECT/INSERT y las columnas UPDATE operativas. `down()` se niega si existe auditoría. Tras uso real, conservar tablas y código que interprete la obligación; usar OFF/revocación oficial, nunca borrar claims, reabrir slots o restaurar un dump sobre operaciones posteriores.

## QA aislado

`php vendor/bin/phpunit tests/Feature/Outreach/Campaigns/CampaignSendAuthorizationTest.php` cubre autoridad, flujo positivo completo, C9/baja/regrant, caducidad, revocación, ambigüedad y 429 con datos y proveedor sintéticos.

`tests/Feature/Outreach/Campaigns/Support/run-postgres.sh` exige worktree sin `.env`/config cache, crea bancos nuevos `subs_bea_qa_campaign_send_*` en PostgreSQL local 127.0.0.1:55432, ejecuta guardia de destino/código y valida CHECK/FK/permisos/inmutabilidad junto con procesos concurrentes. Conserva sus bancos/evidencia; no se conecta a producción y no usa números reales.
