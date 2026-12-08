# Asistencia laboral, biometría y dispositivos autorizados — diseño

Rama `feat/employee-attendance` (backend sobre `89db408`, CRM sobre `7ee4835`, app sobre
`3a4b4d3`). Contrato de API: [CONTRATO.md](CONTRATO.md).

## 1. Qué había (auditoría del 2026-10-10)

| Pieza | Estado encontrado |
|---|---|
| Identidad | `identities` (documento normalizado) agrupa socio y entrenador. Recepción solo existía como cuenta del CRM (`admins`), sin documento ni identidad. |
| Roles | `trainer_roles`: `trainer_floor`, `trainer_functional` (en producción los 11 funcionales son también de planta). |
| Biometría de entrenadores | MobileFaceNet 192-D calculado en el teléfono; el servidor compara 1:1 (`trainer_face_references`, 4 filas, JSON en claro). Sin prueba de vida. El enrolamiento SOBRESCRIBÍA. |
| Inicio/fin de clase | `face_verified: true` enviado por la app; la app solo comprobaba que la cámara devolvió un archivo. |
| Acceso por documento | `dev-login` sin segundo factor (`TRAINER_OTP_DEV_BYPASS=true`): 134 de 158 logins. |
| Login facial | Público; aceptaba un vector casi nulo (sin control de norma) → **apagado en producción el 2026-10-11** (`TRAINER_FACE_LOGIN_ENABLED=false`). |
| Dispositivos | `device_id` aleatorio declarado por la app; sin registro ni prueba criptográfica. |
| Tiempo real | Outbox tipado `class_events` + stream del CRM `proto=2` con cursor/resync. PHP-FPM con 24 workers; cada stream ocupa uno ~25 s. |
| `attendances` / `employee_accesses` | Puerta de socios y pase gratuito al torniquete: **no** son jornada laboral y no se tocan. *(2026-12-08: `employee_accesses` gana `identity_id`, el vínculo explícito entre la puerta y la persona del personal; ver §10c. Sigue sin ser jornada.)* |

## 2. Arquitectura

Respeta los patrones del proyecto (servicios en `app/Services/<Dominio>`, soporte puro en
`app/Support/<Dominio>`, excepciones con código estable, controladores finos, mapa
central de autorización). Sin frameworks nuevos ni dependencias nuevas.

```
Dominio (sin HTTP)        app/Support/Workforce/{FaceVector, Positions, DeviceSignature, KeyAttestation, Secrets}
Aplicación                app/Services/Workforce/{EmployeeDirectory, FaceReferenceService, AuthorizationCodeService,
                                                  DeviceRegistry, KioskTokens, WorkdayService, ClassIdentityVerifier,
                                                  BiometricRetention, WorkforceEvents}
Infraestructura           migraciones 2026_10_11_7000xx, modelos, middleware device.signed, observer de retención,
                          comando workforce:maintenance, outbox class_events (subject/audience)
Presentación (API)        Api/Kiosk/* (tablet), Api/Admin/{WorkforceSupervision, WorkforceStaff, BiometricAdmin, DeviceAdmin},
                          ampliaciones de TrainerAuth/TrainerClass/TrainerAdmin/ClassSupervision/ClassEnrollment(stream)
```

**Invariante principal:** registro de clase ≠ jornada laboral. Tablas, estados y
eventos separados; un entrenador de planta que dicta clase registra las dos cosas por
caminos distintos y terminar la clase no toca la jornada (probado).

## 3. Modelo de datos (migraciones aditivas)

| Migración | Qué hace |
|---|---|
| `700001_create_staff_profiles_table` | Perfil laboral por identidad (recepción, administración, mantenimiento). |
| `700002_make_face_references_belong_to_identities` | `identity_id` único, `template` cifrado (APP_KEY), estado, consentimiento, dispositivo, quién autorizó, revocación. Rellena las filas existentes y vacía el JSON en claro. Reversible (se niega si hay plantillas de no-entrenadores). |
| `700003_create_authorized_devices_tables` | Dispositivos, códigos de vinculación (HMAC), desafíos (nonce único), intentos de seguridad. |
| `700004_create_workforce_codes_and_tokens_tables` | Códigos de administrador (enrolamiento/respaldo) y tokens de kiosko (HMAC). |
| `700005_create_workdays_tables` | Jornadas + historial inmutable. Índice único PARCIAL `workdays_one_open_per_identity` (misma sintaxis en PostgreSQL y SQLite). `operation_id` único. |
| `700006_add_device_and_identity_method_to_class_sessions` | Dispositivo verificado/declarado y método de identidad en inicio/fin de clase. Históricos en NULL. |
| `700007_add_subject_and_audience_to_class_events` | El outbox lleva hechos de personal con el permiso necesario para recibirlos. |
| `700008_add_expires_at_to_trainer_device_sessions` | Caducidad de las sesiones del portal abiertas en una tablet compartida (kiosko). NULL en las existentes. |

## 4. Reglas de negocio

1. Una persona = una identidad. Cargos = roles de entrenador activos ∪ cargos de su perfil de personal activo.
2. Registra jornada quien tiene un cargo con `workday: true` (planta, recepción, administración, mantenimiento). El entrenador SOLO funcional no.
3. El documento identifica; nunca verifica. Verificación = rostro comparado en el servidor o código de un administrador.
4. Una jornada abierta por persona (índice parcial). Entrada repetida → 409 con la abierta. Salida sin abierta → 409.
5. Hora oficial = servidor. `business_date` = día de Bogotá de la entrada (las jornadas cruzan la medianoche).
6. `operation_id` hace idempotentes los reintentos; reutilizarlo para otra persona/acción → 409.
7. Salida olvidada (>16 h, configurable): pasa a incidencia «salida no registrada» sin inventar hora; la persona puede entrar de nuevo; un administrador la corrige con motivo (hora de salida o descarte). Una salida sobre una jornada de >16 h no la cierra: la marca. El planificador marca cada hora.
8. Desactivar a quien tiene la jornada abierta (y ya no conserva un cargo con jornada) la deja como incidencia «desactivado con la jornada abierta», también sin hora inventada; se resuelve igual.
9. Cerrar la pantalla o la sesión nunca cierra una jornada.
10. Plantilla facial: nunca se sobrescribe una activa; cambiarla exige código de administrador. 1:N contra las demás personas al registrar. Tres capturas coherentes. Consentimiento versionado.
11. Revocar BORRA la plantilla y conserva la traza. Desactivar a alguien que ya no conserva ningún perfil activo revoca y borra (decisión 2026-10-10).
12. Respaldo si el rostro falla: código de un solo uso generado en el CRM para esa persona y esa operación (decisión 2026-10-10).

## 5. Flujos

**Jornada (kiosko compartido):** pantalla neutral → identificar (documento o lista) →
verificar (rostro o código) → la app muestra el estado y la ÚNICA acción permitida →
entrada/salida con `operation_id` → confirmación → vuelve sola a neutral. Nada de la
persona persiste en la tablet; la verificación dura 120 s y sirve una vez.

**Sin rostro registrado:** el administrador genera un código en el CRM (Personal y
biometría) → la persona lo dicta en la tablet → consentimiento → 3 capturas → el
servidor enrola y devuelve una verificación → la app registra la entrada en el mismo
flujo.

**Clases:** igual que hoy, pero iniciar/finalizar mandan `embedding` (comparado en el
servidor) o `fallback_code`, y la firma del dispositivo. La app publicada sigue
funcionando (`legacy_claim`) mientras dure la transición.

## 6. Seguridad del dispositivo

- Clave EC P-256 no exportable (Android Keystore con StrongBox si existe; Secure Enclave en iOS).
- Vinculación: código de un administrador (15 min, un uso) + prueba de posesión firmada. En Android, cadena de atestación verificada contra las raíces de Google fijadas por huella; el desafío es el código de vinculación.
- Cada operación: nonce del servidor (120 s, un uso, se quema aunque la firma falle) firmado junto con método, ruta y hash del cuerpo.
- Revocar desde el CRM corta al instante (también los nonces ya emitidos).
- Intentos desconocidos, revocados, de firma inválida o desafío reutilizado quedan registrados y visibles en el CRM.
- Declarado ≠ verificado: el CRM distingue «Tablet Recepción 01» (firmado) de «Android · no verificado» (sesión de la app anterior) y de «No registrado» (histórico).
- Sin Play Integrity: exige credenciales de Google Cloud y el canal de distribución; queda como mejora (ver riesgos).

**Límite honesto:** un dispositivo vinculado y robado firma igual. Por eso la defensa es
combinada: dispositivo autorizado + identidad de la persona (rostro/código) + rol +
hora del servidor + auditoría + revocación inmediata.

## 7. Permisos (CRM)

| Permiso | Para |
|---|---|
| `workforce.view` | Pestaña Empleados, Personal (lectura), indicadores, stream. |
| `workforce.manage` | Alta/edición de personal, resolver incidencias, códigos de respaldo. |
| `biometrics.view` | Estado e historial biométrico. |
| `biometrics.manage` | Autorizar enrolamiento, revocar (también «Borrar rostro» de la ficha del entrenador). |
| `devices.view` | Dispositivos, intentos, datos técnicos de cada movimiento. |
| `devices.manage` | Vincular, renombrar, revocar dispositivos. |

Por defecto solo Super Admin y Administrador. Ninguno lo recibe el token compartido de
automatizaciones. Registrar la propia jornada no es un permiso del CRM: lo decide el cargo.

## 8. Tiempo real

Mismo stream del CRM (`admin/classes/stream?proto=2`), mismo outbox. Nuevos hechos
`workday.updated`, `staff.updated`, `biometric.updated`, `device.updated` con `subject`
(uuid) y sin datos personales; cada conexión recibe solo los de sus permisos y los
filtrados avanzan el cursor sin emitirse. Se escriben en la transacción del cambio: lo
que se revierte no se anuncia.

## 9. Configuración (`config/workforce.php`)

| Variable | Defecto | Uso |
|---|---|---|
| `WORKFORCE_DEVICE_POLICY_CLASSES` | `monitor` | `enforce` exige firma para iniciar/finalizar clase. |
| `WORKFORCE_LEGACY_FACE_CLAIM` | `true` | `false` deja de aceptar `face_verified: true` sin prueba. |
| `WORKFORCE_LEGACY_SELF_ENROLLMENT` | `deny` | `first_only` reabre el autoenrolamiento del portal para quien no tiene plantilla (no recomendado: sin código de administrador). |
| `WORKFORCE_WORKDAY_STALE_HOURS` | `16` | Umbral de salida olvidada. |
| `WORKFORCE_FACE_ENROLLMENT_CONSISTENCY` | `0.9` | Distancia máxima entre capturas del enrolamiento. |

## 10. Despliegue seguro (requiere autorización; nada de esto se ha ejecutado)

Orden: backend → CRM → app. Cada paso es compatible con el anterior.

1. **Backend**: copia de la base; `git pull` del commit;
   `PGOPTIONS='-c lock_timeout=5s' php artisan migrate --force` (aditivas; la 700002 cifra
   las 4 plantillas existentes con la APP_KEY actual). Los ADD COLUMN de `class_sessions` y
   `class_events` toman un lock exclusivo breve: con el límite, si hay una consulta larga
   delante, esa migración se deshace (en PostgreSQL cada una va en su transacción) y se
   reintenta, en vez de encolar detrás todo el tráfico de clases. `PGOPTIONS` llega a la
   conexión de Laravel (comprobado en local: `show lock_timeout` → 5s);
   `config:cache` como `www-data` + `chmod 600`; `queue:restart` como `www-data`;
   comprobar 12 workers RUNNING dos veces. Sin variables nuevas obligatorias.
2. Verificación en producción (solo lectura + un fixture QA borrado al final): rutas
   `kiosk/*` responden 401 sin firma; `admin/workforce/*` 403 con Recepción; stream de
   clases sigue emitiendo; `class-sessions` trae `start_device`.
3. **CRM**: `npm run deploy` en `/var/www/app-source` (no borra chunks).
4. **App**: publicar la versión nueva; vincular cada tablet desde el CRM.
4b. **Enrolar al personal ANTES de usar la app nueva en clases.** Hoy ningún entrenador
   tiene plantilla que verifique (las 4 heredadas quedan «pendiente de renovación», los
   otros 7 no tienen). Con la app nueva, iniciar o finalizar una clase manda el rostro;
   sin plantilla activa el servidor responde `biometric_not_enrolled` y la app pide un
   código de administrador en CADA inicio y fin. Para cada entrenador: CRM → Personal y
   biometría → «Autorizar enrolamiento» → en la tablet, Acceso para empleados →
   Entrenadores (o Jornada laboral si ficha jornada) → código → consentimiento → 3
   capturas. Comprobar en el CRM que pasa a «Activa». Mientras tanto, la app publicada
   (2.0.x) sigue funcionando como `legacy_claim`.
5. Cuando todas las tablets estén vinculadas y con la app nueva:
   `WORKFORCE_DEVICE_POLICY_CLASSES=enforce`, `WORKFORCE_LEGACY_FACE_CLAIM=false`,
   `WORKFORCE_LEGACY_SELF_ENROLLMENT=deny`, `TRAINER_OTP_DEV_BYPASS=false`
   (cada uno con autorización y comprobación).
6. `TRAINER_FACE_LOGIN_ENABLED` puede volver a `true` tras el paso 1 (el control de norma
   ya está desplegado), o dejarse apagado: la app nueva usa `kiosk/verify`.

## 10b. Ficha laboral unificada (2026-10-15, rama `feat/workforce-unified`)

Sin migraciones, sin permisos nuevos y sin tocar el kiosko ni la APK. Contrato: §7.2.

- **Ficha de una persona** (`GET admin/workforce/staff/{identity}`, `StaffRecord`): la fila del
  listado + perfil de personal y de entrenador en cualquier estado + estado de jornada + (con
  `members.view`) su ficha de socio. Membresía pagada, acceso gratuito y cargo laboral son tres
  cosas distintas y se dan separadas; el cargo no da permisos en el CRM. Una identidad sin perfil
  de personal ni de entrenador responde 404 `employee_not_found`, igual que una inexistente.
- **Comprobación previa del alta** (`POST staff/lookup`): solo lee, no crea identidades. El alta
  acepta `identity_id` para confirmar a quién se vio; si el documento ya no es de esa identidad,
  409 `identity_mismatch` sin crear nada. Sin `identity_id`, el alta de siempre (enlace por
  documento). El alta NUNCA escribe `members.identity_id`: una socia sin identidad (caso Yuri)
  recibe una identidad nueva y su ficha de socio queda intacta.
- **Vínculo con la ficha de socio** (`MemberOwnershipLink`): coincidir por documento no prueba
  titularidad. El único vínculo es con el código OTP enviado al teléfono REGISTRADO del socio
  (`OtpService::resolvePhone`, nunca el del perfil laboral ni uno de la petición), propósito
  `identity_link`. El código se comprueba FUERA de la transacción (un intento fallido cuenta);
  después, con identidad y socio bloqueados (`FOR UPDATE`, siempre en ese orden), se repiten
  documento, sin entrenador, `identity_id` vacío o el mismo y ninguna otra ficha colgando de la
  identidad (`members.identity_id` solo tiene índice: la comprobación con bloqueo es la
  garantía), y se escribe con `attachMember(..., ownershipVerified: true)`. Solo cambia
  `members.identity_id`: ni `is_staff`, ni el usuario, ni pagos, ni acceso gratuito, ni
  comisiones. Exige `workforce.manage` + `members.edit`.
- **Revisión de seguridad (2026-10-15):** un teléfono cambiado hace menos de 7 días no
  verifica (`phone_recently_changed` / 409 `member_phone_recently_changed`): quien tiene
  `members.edit` podría poner el suyo y recibir el código. Fuentes: la traza del PATCH de la
  ficha (`audit_logs`, «Miembros»/«cliente»/id del usuario, campo `phone`) y el evento
  `phone_changed` del socio (app, recuperación, soporte). Se comprueba al pedir, antes de
  gastar el código y otra vez con las filas bloqueadas. Las trazas guardan el destino
  enmascarado y su huella. Cupos por ADMINISTRADOR (no por sesión) y 30 inicios al día. Los
  códigos fallidos de `identity_link` no suman riesgo al socio. La comprobación previa no
  nombra identidades que solo son de un socio a quien no tiene `members.view`.
- **Solo el teléfono propio y solo registro terminado (2026-10-15):** `POST members/register`
  (token compilado en la APK pública) sobre el documento de un socio ACTIVO responde 409 pero
  reescribe `users.phone` sin traza; `resolvePhone` usa `members.phone ?: users.phone`. Ese
  fallo del registro es previo y queda FUERA de este cambio. Defensa en el vínculo: solo vale
  `members.phone` (vacío → `no_phone` / 422), el reto creado debe ir a ese número (si no, se
  bloquea: 409 `member_link_destination_mismatch`), al confirmar el código tuvo que ir al
  teléfono que la ficha tiene AHORA, y la ficha de socio tiene que estar activa
  (`registration_incomplete` / 409 `member_registration_incomplete`), en la ficha, al pedir,
  antes de comprobar el código y bajo bloqueo.
- **El vínculo nace APAGADO (H1, revisión final 2026-10-15).** `members/login/verify` buscaba
  el reto solo por uuid: con el `challenge_id` del vínculo y el código que dicta el socio, el
  CRM obtenía la sesión de la app del socio. Además, el tique facial (`validFaceTicket`)
  aceptaba cualquier reto verificado, y `face-verify` con `matched: true` (lo declara el
  cliente) emitía la sesión: tras un vínculo confirmado bastaba el `challenge_id`. Corregido:
  los dos solo admiten retos `login` y uno de otro propósito responde como inexistente. Pero
  en producción el OTP de socios es Twilio Verify, que valida teléfono + código y no el reto,
  así que el código del vínculo serviría para un login abierto aparte para ese número. Por eso
  la bandera `WORKFORCE_MEMBER_LINK_ENABLED` está en `false` por defecto: la ficha da
  `link_disabled` y los dos endpoints 409 `member_link_disabled` sin tocar nada.
  **Precondiciones para encenderla en producción:** (a) que el código de `identity_link` NO
  viaje por Twilio Verify, sino por un canal ligado al reto (código propio con SMS normal, o un
  servicio de Verify separado); (b) cerrar el hueco M2: si `users.phone` ya tenía el número
  nuevo, el PATCH de usuarios cambia `members.phone` sin que `phone` aparezca en la traza y la
  cuarentena no lo ve; hay que registrar el cambio de `members.phone` antes de encender.
  Las dos quedaron cumplidas el 2026-10-16 (siguiente punto). La bandera sigue en `false`.
  Pendiente aparte: `members/login/resend` también busca el reto solo por uuid (reenvía el
  código de un reto de otra acción y reinicia sus intentos, con el tope de 3 reenvíos); no se
  filtró porque la app podría usar esa ruta para retos de acciones. Desde el 2026-10-16, si
  reenvía un reto del vínculo lo hace por el mismo canal ligado (nunca por Verify).
- **Precondiciones cumplidas (2026-10-16, rama `feat/member-link-secure-channel`, sin
  migraciones).**
  (a) *Código ligado al reto.* `OtpService` trata `identity_link` como propósito de código
  propio: se genera aquí, se guarda su hash en el reto, sale por SMS normal
  (`SmsSenderFactory::forChallengeBoundCode()`: con `OTP_DRIVER=twilio`, la API de Messages
  desde `TWILIO_FROM`, destino normalizado a E.164) y se comprueba con `Hash::check` contra el
  reto buscado por uuid + socio + propósito. Nunca toca Verify, ni como reserva: sin SMS normal
  configurado el inicio responde 503 `otp_unavailable` antes de crear el reto o gastar cupo, y el
  reenvío no envía nada ni cuenta gasto. Ese emisor NO exige `OTP_ALLOW_LEGACY_SMS_SENDER`: lo
  habilita encender el vínculo, y solo para este código; el login y el acceso profesional siguen
  necesitando la bandera heredada (con Verify activo no la usan). Un reto sustituido por otro
  más nuevo del mismo propósito ya no vale aunque su hora no haya pasado (410). El SMS dice para
  qué es y que se da solo en persona en el mostrador del gimnasio (no «no lo compartas»).
  (b) *Hueco M2.* `MemberPhoneTrail` es el punto único: cada cambio real de `members.phone` (otro
  número de destino; mismo número en otro formato no cuenta) escribe `phone_field_changed` en
  `member_security_events`, sin el número ni una huella suya, con `via` = método + plantilla de
  la ruta o `console`. Lo llama `MemberPhoneObserver` en `updating` —el rastro se escribe ANTES
  del cambio y, si no se puede escribir, el teléfono no cambia— y, a mano, `UserController::update`,
  único camino que escribe la columna con el constructor de consultas (sin eventos). El alta de
  una ficha no cuenta. `phoneRecentlyChanged` lo lee junto a la traza del PATCH y `phone_changed`
  (que siguen cubriendo los cambios anteriores al despliegue; la traza del PATCH también marca un
  cambio solo de formato de `users.phone`: falso positivo del lado seguro).
  Pruebas: `MemberLinkBoundChannelTest` (Verify activo, Twilio fingido con estado en la frontera
  HTTP) y `MemberPhoneTrailTest` (cada camino por su puerta real).
- **Cómo encenderlo (decisión del propietario; nada de esto se ha ejecutado).**
  1. Desplegar este backend (sin migraciones). Con la bandera apagada no cambia nada visible.
  2. En el `.env` de producción, `TWILIO_FROM` = número o remitente de Twilio habilitado para SMS
     a Colombia. NO tocar `OTP_ALLOW_LEGACY_SMS_SENDER` (sigue en `false`) ni Verify. Después,
     `config:cache` como `www-data`. Comprobación sin secretos:
     `php artisan tinker --execute="var_dump(App\Services\Sms\SmsSenderFactory::forChallengeBoundCode()->isConfigured());"` → `true`.
  3. Comprobar en producción, ANTES de dejarlo encendido, con una persona del personal que sea
     socia y esté en el mostrador con su teléfono: encender (`WORKFORCE_MEMBER_LINK_ENABLED=true`
     + `config:cache`), pedir el código desde su ficha laboral y verificar que (i) el SMS llega a
     SU teléfono, desde el remitente esperado y con el texto del vínculo; (ii) en la consola de
     Twilio el mensaje figura en Messaging (no en Verify) como entregado; (iii) el log trae
     `otp.event` `otp.provider_called` con `purpose=identity_link`, `provider=sms_twilio` y
     `decision=sent` (no `provider=twilio_verify`); (iv) el código vincula; (v) ese mismo código
     NO abre la app del socio. Si el SMS no llega (permisos geográficos de Messaging, remitente no
     admitido en Colombia), volver a apagar la bandera y revisar el remitente en Twilio.
  4. Reversión: `WORKFORCE_MEMBER_LINK_ENABLED=false` + `config:cache`. Los vínculos ya hechos
     quedan (son verificados); `TWILIO_FROM` puede quedarse: sin la bandera nadie lo usa.
  Coste: el texto lleva «ó», así que va en UCS-2 y ocupa 3 segmentos (Messaging cobra por
  segmento); el techo de gasto lo estima como 1 SMS. Con una verificación por persona del
  personal el importe es despreciable.
- **Decisiones del 2026-10-15:** quien tiene perfil de entrenador queda fuera de esta fase (409
  `member_link_trainer_unsupported`: comisiones y perfil fiscal ya leen su identidad). Sin OTP
  posible (sin teléfono, techo de gasto, entrenador) la ficha se queda en «coincide por documento,
  sin verificar» y enlaza a Miembros; nunca vincula. Desactivar el perfil laboral NO retira el
  acceso gratuito. *(Revertida el 2026-12-08 SOLO para los accesos vinculados a la identidad;
  los heredados siguen así. Ver §10c.)*
- **Riesgos que siguen abiertos:** mientras el CRM viejo siga en uso, su alta enlaza
  por documento sin comprobación visible; `TRAINER_OTP_DEV_BYPASS=true` en producción.

## 10c. Empleados unificados (2026-12-08, rama `feat/empleados-unificados`)

Contrato: CONTRATO §7.6 (y enmiendas de §7.2). Plan completo: `_worktrees/empleados-unificados/PLAN.md`.

**El fallo.** El caso Angie (2026-12-08): en Miembros se le dio «Acceso de empleado» (cargo
«Asesor») y nada la puso en Personal. El kiosco y Supervisión solo leen `staff_profiles` y
`trainers` con identidad, así que la tablet respondía `employee_not_found`. Las dos pantallas
registraban a la misma persona por caminos que no se conocían: una puerta sin perfil laboral,
o un perfil laboral sin puerta.

**La regla.** Un empleado real se registra UNA vez, entre por la pantalla que entre, y aparece
en todo lo que le corresponde: sin duplicar personas, sin membresías pagadas, sin tocar planes
ni accesos existentes, con las validaciones laborales y biométricas de siempre.

- **Vínculo explícito** `employee_accesses.identity_id` (nullable, único, FK restrictiva, sin
  backfill). Las 8 filas de producción quedan «heredadas» (`NULL`) y se comportan igual que hoy;
  se vinculan solo con «Registrar como empleado».
- **Un único servicio**, `EmployeeRegistration`, para las dos entradas: Miembros
  (`POST users/{user}/employee-registration`) y Personal (`POST admin/workforce/staff` con los
  bloques `member` y `employee_access`). `MemberRecordResolver` encuentra la ficha de socio de
  un documento sin elegir nunca entre dos; `MemberAccountCreator` es la creación de fichas de
  `UserController::store`, extraída tal cual.
- **Una fila de acceso nueva solo nace al registrar**: `PUT` sobre una ficha sin acceso → 409.
  Es justo el camino que creó el caso Angie.
- **Entrenadores**: nunca reciben perfil de personal. «Agregar personal» con el documento de un
  entrenador → 409 `trainer_profile_exists` (antes «el cargo de personal se suma»). Su acceso es
  opcional: se vincula, no crea Personal.
- **Coherencia en las bajas**: un observer NUEVO (`WorkforceAccessObserver` →
  `EmployeeAccessSync`), registrado después de `WorkforceProfileObserver`, mueve el acceso
  VINCULADO `manual` cuando cambia Personal o Entrenadores. No toca filas heredadas ni de
  comisiones, no escribe al crear (lista blanca de `PaymentReclassifier`) y no comparte código con
  la retención biométrica, que no cambia.
- **Baja desde Miembros** (`DELETE …/employee-access` sobre un acceso vinculado con perfil de
  personal activo) = baja laboral: `workforce.manage` y una confirmación que exige el SERVIDOR,
  con las consecuencias reales calculadas sin escribir, igual que la baja de entrenadores.
- **Transacción y bloqueos.** `ensureIdentity` va FUERA de la transacción (el abort de
  PostgreSQL, §10b). Dentro, en TODOS los caminos: identidad → entrenadores → perfil de personal
  → ficha de socio → acceso. El `PATCH` de Personal bloquea perfil → acceso (por el observer);
  la baja de entrenador, entrenador → acceso; el `PUT`, solo el acceso. Ningún camino invierte el
  orden. Los choques de unicidad se traducen a 409/422 fuera de la transacción y no dejan nada a
  medias. Permisos, validación y conflictos de documento se comprueban antes de escribir nada,
  también antes de crear la identidad.

**Decisión revertida (solo para accesos VINCULADOS).** La del 2026-10-15, «Desactivar el perfil
laboral NO retira el acceso gratuito» (§10b; CONTRATO §7.2). Motivo: la petición del usuario de
mantener coherentes el registro y la baja. Si registrar desde Miembros da de alta en Personal,
dar de baja en Personal tiene que retirar esa puerta; si no, el registro único volvería a dejar
una puerta sin perfil laboral, que es el fallo que se corrige. Ahora, para una identidad con
perfil de personal, `staff.status = active` ⇔ `access.active = true` (el interruptor; las fechas
siguen siendo de la puerta). La desactivación revoca solo si la identidad no conserva otro
perfil activo (el mismo criterio que la retención biométrica); reactivar el perfil devuelve la
puerta y exige además `members.employee`, porque `workforce.manage` no regala entrada gratuita.
Los accesos heredados NO cambian: siguen con el aviso de hoy y la baja no los toca.

**Qué no cambia.** La puerta decide igual (`MembershipAccess` solo añade `source` y `linked`, sin
consultas nuevas). `TrainerCommissionAccess` (diff nulo): las filas `commission` nunca se vinculan
ni se revocan. OTP, PIN, rostro, sesiones de empleados, `KioskTokens`, `MemberOwnershipLink`,
`members.identity_id`, plan, pagos y `admins`: intactos. La app no cambia (el roster sale del
servidor). Borrar la ficha de socio sigue borrando en cascada su acceso sin dar de baja en
Personal (riesgo R6, documentado). Miembros no se refresca en vivo por cambios hechos en Personal
(como hoy); Personal recibe `staff.updated`.

**Despliegue y reversión** (para después; nada de esto se ha ejecutado): PLAN §10. Una migración
aditiva (`2026_12_08_100001`), con `--pretend` y `lock_timeout=5s` como en §10. Revertir el backend
deja la columna: es nullable y el código anterior la ignora. Puntos de no retorno: el primer
registro crea una identidad (no se borran; se deshace desactivando el perfil) y la primera baja
laboral borra la biometría, igual que hoy.

## 11. Reversión

- CRM: volver a publicar el commit anterior (`deploy.mjs`, chunks conservados).
- Backend sin datos nuevos: `migrate:rollback --step=8` (probado en SQLite: el esquema
  vuelve idéntico y la plantilla heredada vuelve en claro) + commit anterior.
- Backend con datos ya creados: la 700002 se niega a bajar si hay plantillas de personas
  sin perfil de entrenador (revocarlas antes); las tablas nuevas se pierden al bajar
  (jornadas registradas): exportarlas antes.
- Interruptores sin desplegar: las políticas de §9 vuelven a sus valores de transición.
