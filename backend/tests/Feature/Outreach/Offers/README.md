# Excepción R-02 de TOTAL ACCESS

La excepción permanece **INACTIVA**, sin registros reales ni semillas. Su fuente fija es `total-access-clases-2-semanas-20261214`, tipo `TOTAL_ACCESS_2_WEEK_FREE_CLASSES`, duración exactamente dos semanas. No convierte esto en catorce clases ni decide la fecha de inicio, canje, clases incluidas, vigencia del beneficio o condiciones pendientes de Yuri.

## Autoridad y fronteras

`ApprovedOfferAuthorization` conserva términos, texto canónico y hashes, vigencia, autores y personas verificadas, evidencia y eventos append-only en `outreach_approved_offers` / `outreach_approved_offer_events`. Requiere cuatro ojos por cuenta **y persona**. Cada revisión es inmutable y debe revocar la anterior antes de aprobar otra. La vinculación a plantilla y versión de estrategia auténticas ocurre una sola vez. Un UUID de Meta nunca se inventa.

La autorización cubre exclusivamente el texto exacto WhatsApp `marketing` de finalidad `commercial`, variable `first_name`. El detector global puro R-02 permanece igual; no se exceptúan R-01, R-03 o R-06, otros descuentos, voz, asistido, ULTRON General ni Sofía. La autoridad se consulta al crear/aprobar la plantilla, validar/congelar/aprobar/publicar/reanudar la estrategia, componer, despachar y antes de cada HTTP o reintento. Un binding persistente conserva esa obligación aunque se quite la bandera, se revoque la fuente o se alteren texto/metadata. Revocación publica la decisión terminal antes de esperar el fence común; el ACK espera el HTTP que ya estaba en curso. No se mantienen transacciones durante la red.

Esto **no** concede LIVE, cupos, presupuesto, consentimiento ni excepciones de pausa. `CampaignSendAuthorization`, C9 promocional, identidad, bajas, horario, P9 y Gate son controles separados. OFF no consulta tablas desde `status`; la ausencia del esquema no habilita nada.

## Procedimiento oficial posterior a aprobación y despliegue

No ejecutar sobre producción sin las aprobaciones pendientes y autorización específica. Los nombres siguientes son marcadores, no IDs existentes.

1. Yuri confirma las condiciones completas reales: clases, inicio, canje, condiciones adicionales y estado de membresía de la audiencia. Responsable aprueba el texto comercial exacto. Guardar referencias auténticas, sin inventar firmas/fechas.
2. Preparador con persona verificada y `ultron.strategies_edit` crea JSON privado absoluto (modo `0600`) con `source_reference`, `content_reference`, `not_before_utc`, `expires_at_utc`, `terms` y `content` del formato normal de plantilla. `terms` contiene `offer_type`, `duration:{quantity:2,unit:weeks}`, `classes_included`, `benefit_start_rule`, `redemption_instructions`, `additional_conditions` y `campaign`.
3. `campaign`: `scheduled_bogota_date:2026-12-14`, `historical_plan_ids:[15,22]`, `audience_membership_status:all|active|inactive` **según la decisión auténtica**, `snapshot_as_of_utc` auténtico no futuro y `canary_not_before_utc` nulo mientras no exista aprobación explícita. El servidor calcula cohorte y huella; no acepta una lista elegida por el cliente.
4. `php artisan outreach:approved-offer prepare --by=ID_PREPARADOR --request=UUID_NUEVO --evidence=/ruta/absoluta/propuesta.json`. Guardar el ID/UUID real retornado. Repetir la misma petición es idempotente; cambiar el contenido bajo la misma llave se rechaza.
5. Otra persona verificada con `ultron.approve` aprueba la fuente: `... approve --by=ID_REVISOR --uuid=UUID_REAL --evidence=/ruta/absoluta/aprobacion.json`. Este JSON incluye referencias reales `owner_reference`, `commercial_text_reference`, `independent_review_reference`, `conditions_reference` y `conditions_and_text_approved:true`. No aprobar si falta texto o condiciones. Fuente futura no se usa antes de su vigencia.
6. Tras autorización de preparación, habilitar las banderas de fuente y campaña. Esto no abre Gate. Crear la plantilla desde el CRM con **exactamente** el contenido aprobado; la creación oficial la vincula automáticamente. Otra persona aprueba la plantilla, luego utiliza el flujo existente de envío a Meta; esperar y sincronizar su aprobación real.
7. Preparar y guardar el borrador con `campaign.scheduled_paid_plan_cohort`, `offer_id` auténtico, una secuencia WhatsApp y `maxTouches:1`. Validar y congelar. Antes de publicar: `... bind-strategy --by=ID_PREPARADOR --uuid=UUID_FUENTE --strategy-version=UUID_VERSION_REAL`. Se exige plantilla exacta y contenido íntegro. No existe opción `--version` porque Symfony la reserva.
8. Aprobación/simulación/publicación siguen el flujo existente e independiente. Crear el perfil C9 de oferta sólo con aprobación jurídica y empresarial auténtica; C9 .2 de vencimientos no autoriza la promoción. Registrar consentimientos individuales y canarios reales desde las pantallas existentes. La fuente ligada determina el perfil promocional; no se usa una etiqueta del cliente para escogerlo.
9. LIVE y promoción general requieren permiso separado, evidencia y aprobación. Este procedimiento no los activa. Para revocar la fuente: `... revoke --by=ID_CON_PERMISO_STOP --uuid=UUID_REAL --reason='Motivo auténtico de 10 a 300 caracteres'`.

## Migración / reversión

Migración aditiva `2026_12_11_220001`, sin tocar pagos/membresías ni C9 histórico. PostgreSQL protege fuente/auditoría, cuatro ojos, vigencia, una aprobación activa y bindings de una sola vez; `iron_app` no puede editar alcance ni borrar/truncar. El orden incluye después `230001` del permiso de envío, por su FK. La reversión funcional apaga banderas y mantiene tablas/auditoría; `down` rechaza destruir datos usados. No eliminar tablas en una reversión de aplicación.

## Pruebas

Pruebas normales: `php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Outreach/Offers`. Usar APP_KEY sintética QA si el worktree no tiene .env. PostgreSQL real: `tests/Feature/Outreach/Offers/Support/run-postgres.sh`; crea bancos nuevos `subs_bea_qa_r02_*` en `127.0.0.1:55432`, ejecuta guardia antes de migrar, preserva bancos y no obtiene transporte de proveedor. Prueba inmutabilidad/privilegios/rollback y procesos simultáneos de preparación/aprobación/revocación. El fake HTTP sólo mantiene una barrera local para demostrar el orden intención→fence→ACK, con cero mensajes/jobs/HTTP reales.
