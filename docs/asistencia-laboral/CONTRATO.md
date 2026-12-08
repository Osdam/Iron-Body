# Asistencia laboral, biometría y dispositivos — contrato de API y eventos

Versión del contrato: **v1** (rama `feat/employee-attendance`, 2026-10-10). Ampliado sin
romper nada el 2026-10-15 (rama `feat/workforce-unified`): ficha de una persona, comprobación
previa del alta y vínculo verificado con la ficha de socio (§7.2). Ampliado el 2026-12-08
(rama `feat/empleados-unificados`): registro unificado de empleados entre Miembros y Personal
(§7.6). Cambia dos comportamientos de hoy, los dos anunciados aquí: `PUT users/{user}/employee-access`
ya no crea filas (409 `employee_registration_required`) y `POST admin/workforce/staff` con el
documento de un entrenador responde 409 `trainer_profile_exists`.
Fuente de verdad: el backend. CRM y Flutter construyen contra este documento.
Si una implementación necesita apartarse, se cambia AQUÍ primero.

Todas las rutas cuelgan de `/api`. Fechas y horas en ISO 8601 **UTC**
(`2026-10-10T13:02:11+00:00`); el día del gimnasio (`business_date`,
`session_date`) es `YYYY-MM-DD` en `America/Bogota`. Los clientes presentan en
Bogotá; nunca envían la hora oficial.

## 0. Formato de error

```json
{ "ok": false, "code": "<código estable>", "message": "<texto en español para la persona>" }
```

Puede llevar campos extra documentados por endpoint (p. ej. `workday`).
Validación: el 422 estándar de Laravel `{ "message": "...", "errors": { "campo": ["..."] } }`.
Los clientes deciden por `code`, nunca por `message`.

## 1. Firma de dispositivo

Las rutas marcadas **[firmada]** exigen tres cabeceras:

| Cabecera | Valor |
|---|---|
| `X-Device-Id` | id del dispositivo devuelto al registrarlo (uuid) |
| `X-Device-Nonce` | nonce de `POST kiosk/device/challenge` (un solo uso, 120 s) |
| `X-Device-Signature` | base64 estándar (con relleno) de la firma **ECDSA P-256 / SHA-256 en DER** |

Cadena canónica firmada (UTF-8, separada por `\n`, sin salto final):

```
IB-DEVICE-SIG-V1
<MÉTODO HTTP en mayúsculas>
<ruta sin "/api/" inicial ni query; p. ej. kiosk/workday/clock-in>
<X-Device-Id>
<X-Device-Nonce>
<sha256 hex en minúsculas de los bytes EXACTOS del cuerpo; cuerpo vacío = e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855>
```

Ejemplo (cuerpo exacto `{"operation_id":"7d3c2b1a-0000-4000-8000-000000000001","verification_token":"vt_example"}`):

```
IB-DEVICE-SIG-V1
POST
kiosk/workday/clock-in
5f0e6a52-3c1e-4c5b-9a41-6a1e2a9b0c11
mJ0q3V9c2xH1tq8m5bYQ4n6ZkqLrJ1aT0c7Wf2s9XyE
281a3cc9d92af8819a9bd5dcd2cd00931655693ade8e03607c32d302f9b141ae
```

El nonce queda consumido aunque la firma falle. Un reintento pide nonce nuevo.

Errores de firma:

| HTTP | `code` | Cuándo |
|---|---|---|
| 401 | `device_signature_required` | faltan cabeceras en una ruta que las exige |
| 401 | `device_unknown` | `X-Device-Id` no registrado |
| 403 | `device_revoked` | dispositivo revocado desde el CRM |
| 401 | `device_challenge_invalid` | nonce inexistente, caducado, usado o de otro dispositivo |
| 401 | `device_signature_invalid` | la firma no verifica con la clave registrada |

Todos quedan en el registro de seguridad de dispositivos (CRM → Dispositivos → Intentos),
agrupados: como mucho uno por tipo, dispositivo e IP por minuto. Las rutas firmadas no
admiten query string (401 `device_signature_invalid`).

### 1.1 `POST kiosk/device/challenge` (sin firma)

```json
{ "device_id": "5f0e6a52-…" }
```
→ 200 `{ "ok": true, "nonce": "<43 chars base64url>", "expires_at": "…", "ttl": 120 }`.
Errores: `device_unknown` (401), `device_revoked` (403). Límite 60/min por dispositivo.

### 1.2 `POST kiosk/device/register` (sin firma; prueba de posesión dentro)

```json
{
  "pairing_code": "K7QX-4M2P",
  "public_key": "<base64 DER SubjectPublicKeyInfo, EC P-256>",
  "key_algorithm": "ES256",
  "proof": "<base64 DER ECDSA sobre 'IB-DEVICE-REGISTER-V1\n<código normalizado>\n<sha256 hex del DER de public_key>'>",
  "key_storage": "strongbox | tee | secure_enclave | software | unknown",
  "attestation": { "platform": "android", "certificate_chain": ["<base64 DER hoja>", "...", "<raíz>"] },
  "device": { "platform": "android|ios", "manufacturer": "samsung", "model": "SM-X200",
              "os_version": "14", "app_version": "2.1.0+16" }
}
```

- Código normalizado: mayúsculas, sin guiones ni espacios (`K7QX4M2P`).
- Android: la clave se genera con `setAttestationChallenge(<código normalizado en UTF-8>)`
  y se envía la cadena de certificados. iOS: `attestation: null`, `key_storage: secure_enclave`.
- `key_storage` es lo DECLARADO; lo verificado sale de la atestación.

→ 201
```json
{ "ok": true, "device": { "id": "<uuid>", "name": "Tablet Recepción 01", "location": "Sede principal",
  "status": "active", "registered_at": "…", "attestation": { "status": "verified|unverified|not_provided",
  "security_level": "strongbox|tee|software|null" } } }
```
Errores 422: `pairing_code_invalid` (uniforme: no existe, caducó o ya se usó), `public_key_invalid`,
`proof_invalid`; 409 `public_key_already_registered`. Límite 10/min por IP (cupo propio).
Reintento idempotente: el MISMO código con la MISMA clave, si ese registro ya se completó
(se perdió la respuesta), devuelve 200 con el mismo dispositivo.

### 1.3 `GET kiosk/device/status` [firmada]

→ `{ "ok": true, "device": { "id", "name", "location", "status", "last_seen_at" } }`.

## 2. Identificación en el kiosko

Una «referencia de empleado» (`ref`) es opaca, dura 10 min y solo vale en el
dispositivo que la pidió. Nunca viaja un id interno.

### 2.1 `POST kiosk/employees/identify` [firmada]

```json
{ "document": "1075234567" }
```
→ 200
```json
{ "ok": true, "employee": {
  "ref": "<opaca>",
  "display_name": "Ana M.",
  "positions": [ { "key": "receptionist", "label": "Recepción" } ],
  "capabilities": { "workday": true, "classes": false },
  "biometric": { "status": "active | not_enrolled | revoked | renewal_pending" } } }
```
- `display_name`: nombre + inicial del apellido (pantalla compartida).
- Antes de verificar NO se revela el estado de la jornada.
- 404 `employee_not_found` (uniforme: no existe, inactivo o sin cargo). Límite 20/min por dispositivo.

### 2.2 `GET kiosk/employees/roster` [firmada]

→ `{ "ok": true, "data": [ { "ref", "display_name", "positions", "capabilities", "biometric": { "status" } } ] }`
Solo empleados activos con alguna capacidad.

## 3. Verificación de identidad

### 3.1 `POST kiosk/verify` [firmada] — rostro comparado en el servidor

```json
{ "employee_ref": "…", "purpose": "workday | trainer_session", "embedding": [ 192 números ] }
```
- `embedding`: salida de MobileFaceNet, 192 valores finitos de **norma L2 ≈ 1**
  (se rechaza fuera de [0.9, 1.1]).

→ 200
```json
{ "ok": true,
  "verification": { "token": "<opaco>", "expires_at": "…", "method": "face" },
  "employee": { "display_name": "Ana Martínez", "positions": [ … ], "capabilities": { … } },
  "workday": { "state": "none | open", "current": <Workday|null>, "last": <Workday|null>,
               "pending_incident": <Workday|null> },
  "allowed_actions": [ "clock_in" ] }
```
`pending_incident`: una jornada que quedó abierta más de 16 h (salida olvidada). La
persona puede entrar de nuevo; al hacerlo esa jornada pasa a incidencia.
`allowed_actions` vacío = la persona se verificó pero su cargo no registra jornada.

Con `purpose: trainer_session` (camino «Entrenadores») la respuesta añade:
`"trainer_session": { "token": "<bearer del portal>", "trainer": <TrainerProfessionalResource> }`
y no incluye `verification`. 403 `not_a_trainer` si la persona no tiene perfil de entrenador activo;
403 `trainer_face_login_disabled` si el acceso facial al portal está apagado
(`TRAINER_FACE_LOGIN_ENABLED=false`; la jornada no depende de ese interruptor).
Esa sesión es de TABLET COMPARTIDA: caduca a las 12 h o tras 15 min sin uso (401
`session_expired`), no convierte la tablet en dispositivo de confianza y debe cerrarse con
`POST trainer/auth/logout` al terminar.

Errores: 422 `face_no_match` (uniforme), 409 `biometric_not_enrolled` (con `biometric.status`),
422 `embedding_invalid`, 429 `face_attempts_exceeded` (5 fallos en 15 min por persona;
bloqueo 15 min), 401 `employee_ref_invalid`, 404 `employee_not_found` (desactivada entre
identificar y verificar).

Cada vía cuenta sus fallos por separado: kiosko (por persona; solo lo alcanza una tablet
vinculada), inicio/fin de clase (por persona; exige la sesión del entrenador) y login
facial público `trainer/auth/face/login` (por persona, sin mirar la IP: rotar direcciones
no da intentos de más). Fallar en el login público, que no exige nada, bloquea como mucho
ese login de esa persona un rato (sigue entrando con su documento); nunca el rostro en la
tablet.

Respaldo y entrenadores: el código de propósito `class` sirve UNA vez, para entrar al
portal (`trainer_session`) o para iniciar/finalizar una clase (`fallback_code`).

### 3.2 `POST kiosk/verify-code` [firmada] — respaldo con código de administrador

```json
{ "employee_ref": "…", "purpose": "workday | trainer_session", "code": "48213907" }
```
Misma respuesta que 3.1 con `"method": "admin_code"`. El código lo genera un
administrador en el CRM para ESA persona y ESE propósito; un solo uso; 30 min.
Errores: 422 `authorization_code_invalid` (uniforme), 429 `authorization_code_attempts_exceeded`.

`verification.token`: un solo uso, 120 s, ligado a persona + dispositivo + propósito.

## 4. Jornada laboral

### 4.1 `POST kiosk/workday/clock-in` [firmada]

```json
{ "verification_token": "…", "operation_id": "<uuid v4 generado por la app al tocar el botón>" }
```
→ 201 `{ "ok": true, "result": "clocked_in", "workday": <Workday>, "flagged_previous": <Workday|null> }`
→ 200 `{ "ok": true, "result": "replayed", "workday": <Workday> }` (mismo `operation_id` ya aplicado)

Errores: 409 `workday_already_open` (+ `workday`), 401 `verification_invalid`,
403 `workday_not_applicable`, 409 `idempotency_conflict` (el `operation_id` ya se usó
para otra persona u otra acción).

Regla de salida olvidada: si la jornada abierta tiene más de 16 h, pasa a
incidencia `missing_clock_out` (sin hora de salida inventada) y se abre la nueva;
viene en `flagged_previous`.

### 4.2 `POST kiosk/workday/clock-out` [firmada]

Mismo cuerpo. → 200 `{ "ok": true, "result": "clocked_out" | "replayed", "workday": <Workday> }`.
Errores: 409 `no_open_workday` (+ `last`), 401 `verification_invalid`, 409 `idempotency_conflict`.
Si la jornada abierta tiene más de 16 h, NO se cierra (sería una jornada de un día y
medio): pasa a incidencia y responde 409 `no_open_workday` con `last` = esa jornada
(`status: incident`). La corrige un administrador.

### 4.3 Objeto `Workday`

`clock_out.source`: `employee` o `admin_correction` (corregida en el CRM); en ese caso
`clock_out.method` es `admin`. Los dispositivos de una jornada siempre firmaron (las
rutas del kiosko lo exigen): `device.verified` es `true`. `incident`
incluye además `resolved_by` y `note` cuando se resolvió.

```json
{ "id": "<uuid>", "status": "open | closed | incident",
  "business_date": "2026-10-10",
  "clock_in_at": "…", "clock_out_at": "…|null", "duration_seconds": 30120,
  "position": { "key": "receptionist", "label": "Recepción" },
  "clock_in":  { "method": "face | enrollment | admin_code", "device": { "id": "<uuid>", "name": "Tablet Recepción 01" } },
  "clock_out": { "method": "…", "device": { … } } ,
  "incident": { "reason": "missing_clock_out", "label": "Salida no registrada",
                "flagged_at": "…", "resolved_at": null, "resolution": null } }
```
`clock_out` e `incident` pueden ser `null`. `duration_seconds` solo con salida real o corregida.
`incident.reason`: `missing_clock_out` (salida olvidada) o `profile_deactivated` (la persona se
desactivó con la jornada abierta). Mostrar siempre `label`; motivos nuevos no rompen al cliente.

## 5. Enrolamiento facial (autorizado por un administrador)

### 5.1 `POST kiosk/enrollment/start` [firmada]

```json
{ "employee_ref": "…", "authorization_code": "48213907" }
```
→ 200
```json
{ "ok": true, "enrollment": { "token": "<opaco>", "expires_at": "…" },
  "consent": { "version": "2026-10-v1", "title": "…", "text": "…" } }
```
Errores: 422 `authorization_code_invalid` (uniforme), 429 `authorization_code_attempts_exceeded`.

### 5.2 `POST kiosk/enrollment/complete` [firmada]

```json
{ "enrollment_token": "…", "consent_version": "2026-10-v1", "consent_accepted": true,
  "embeddings": [ [192], [192], [192] ], "operation_id": "<uuid>" }
```
- Tres capturas de la MISMA sesión de cámara; deben ser coherentes entre sí.
- El servidor compara 1:N contra las demás personas: un rostro ya vinculado a otra
  identidad se rechaza (409 `face_already_linked`, con traza aunque se rechace).
- Dos primeros registros de la misma persona a la vez: uno gana y el otro recibe 409
  `face_already_enrolled` (nunca un 500).
- `operation_id` es opcional y no se usa: el reintento de un enrolamiento completado lo
  reconoce el propio `enrollment_token` (mismo dispositivo, sin caducar).

→ 201
```json
{ "ok": true, "biometric": { "status": "active", "enrolled_at": "…" },
  "verification": { "token": "…", "expires_at": "…", "method": "enrollment" },
  "workday": { "state": "none | open", "current": …, "last": … },
  "allowed_actions": [ "clock_in" ] }
```
La app, si la persona llegó para registrar ENTRADA, llama a `clock-in` con ese
token sin volver al inicio.

Errores: 422 `consent_required`, 422 `embeddings_inconsistent`, 409 `face_already_linked`,
401 `enrollment_invalid`, 422 `embedding_invalid`.

## 6. Portal del entrenador (rutas existentes, ampliadas)

### 6.1 `POST trainer/classes/{class}/start` y `/end` (bearer de entrenador)

Cuerpo nuevo (compatible con la app publicada):
```json
{ "session_date": "2026-10-10", "embedding": [192], "fallback_code": "…", "face_verified": true }
```
- `embedding` → rostro comparado en el servidor contra la plantilla de la persona.
- `fallback_code` → código de respaldo (propósito `class`) generado en el CRM.
- Solo `face_verified: true` (app publicada) → se acepta mientras
  `WORKFORCE_LEGACY_FACE_CLAIM=true`, y queda como `legacy_claim`.
- Cabeceras de firma: opcionales. Si vienen, se verifican y un fallo es error.
  Sin ellas: modo `monitor` (se registra el dispositivo DECLARADO de la sesión) o
  `enforce` (403 `device_not_authorized`), según `WORKFORCE_DEVICE_POLICY_CLASSES`.

Errores nuevos: 422 `face_no_match`, 409 `biometric_not_enrolled`, 422 `authorization_code_invalid`,
403 `device_not_authorized` y los de la sección 1.

`session` en la respuesta añade:
`start_identity_method`, `end_identity_method` (`face | admin_code | legacy_claim`).

### 6.2 `POST trainer/auth/logout` (bearer de entrenador)

Revoca la sesión actual. → `{ "ok": true }`.

### 6.3 `POST trainer/auth/face/enroll` (existente)

Ya no sobrescribe: con plantilla activa → 409 `face_already_enrolled`. Por defecto
(`WORKFORCE_LEGACY_SELF_ENROLLMENT=deny`) tampoco registra un primer rostro → 409
`enrollment_requires_authorization`: el registro se hace en el kiosko con el código de un
administrador (§5). Con `first_only` se permitiría el primer registro desde el portal
(desaconsejado mientras el acceso por documento no tenga segundo factor).

## 7. CRM (sesión de administrador)

Permisos: `workforce.view`, `workforce.manage`, `biometrics.view`,
`biometrics.manage`, `devices.view`, `devices.manage`. Ninguno lo recibe el
token compartido de automatizaciones. Por defecto: Super Admin y Administrador.

### 7.1 Jornadas — `workforce.view` salvo indicación

`GET admin/workforce/workdays?from=YYYY-MM-DD&to=YYYY-MM-DD&identity=<uuid>&position=<key>&status=open|closed|incident&device=<uuid>&method=face|enrollment|admin_code&page=1&per_page=25`
(rango por `business_date`, máx. 93 días; por defecto últimos 7 días de Bogotá)
→
```json
{ "ok": true, "data": [ <WorkdayRow> ], "meta": { "page": 1, "per_page": 25, "total": 140, "last_page": 6 },
  "events_cursor": 1234 }
```
`WorkdayRow` = `Workday` + `"employee": { "identity_id": "<uuid>", "full_name": "Ana Martínez" } | null`
(`null` si la identidad ya no existe). `method` del filtro admite también `admin`.
`events_cursor` se lee ANTES de consultar los datos.

`GET admin/workforce/workdays/summary?from=&to=`
→ `{ "ok": true, "data": { "eligible_employees": 12, "employees_with_records": 9, "currently_in": 4,
     "finished": 31, "incidents_open": 1, "punctuality": null } }`
(`punctuality` es `null` hasta que existan horarios laborales aprobados.)

`GET admin/workforce/workdays/{id}` → `{ "ok": true, "data": <WorkdayRow> + "events": [ <WorkdayEvent> ] }`
`WorkdayEvent`: `{ "id", "type": "clock_in|clock_out|incident_flagged|incident_resolved",
"at", "method", "device": { "id", "name", "verified": true }, "actor": { "type": "employee|admin|system", "name" },
"note": null, "technical": { "ip_masked", "app_version", "device_platform" } }`
(`technical` solo si además tiene `devices.view`; dentro, `face_distance` solo si además tiene `biometrics.view`).

`POST admin/workforce/workdays/{id}/resolve` — `workforce.manage`
```json
{ "action": "set_clock_out | dismiss", "clock_out_at": "<ISO 8601 CON desfase, p. ej. 2026-10-11T17:00:00-05:00; solo con set_clock_out>", "note": "motivo (5-500)" }
```
→ `{ "ok": true, "data": <WorkdayRow> }`. Errores: 409 `workday_not_incident`, 422 `clock_out_invalid`.

### 7.2 Personal — `workforce.view` / `workforce.manage`

`GET admin/workforce/positions` → `{ "ok": true, "data": [ { "key", "label", "source": "trainer|staff", "workday": true } ] }`

`GET admin/workforce/staff?search=&position=&status=active|inactive` →
```json
{ "ok": true, "data": [ { "identity_id": "<uuid>", "full_name": "Ana Martínez", "document_masked": "•••• 4567",
  "positions": [ { "key", "label", "source" } ], "status": "active|inactive",
  "trainer_id": 7, "staff_profile": true,
  "capabilities": { "workday": true, "classes": false },
  "biometric": { "status": "active", "enrolled_at": "…", "updated_at": "…" },
  "workday": { "open": true, "since": "…" },
  "phone": "+57…" } ] }
```
`phone` solo llega a quien tiene `workforce.manage` (para editar); `staff_profile: false`
= la persona solo es entrenador y no se edita aquí.
Desde el 2026-12-08 la fila añade `"employee_access_linked": true|false`: si la identidad tiene
un acceso de empleado VINCULADO (§7.6). El listado lo resuelve con UNA consulta, no una por fila.

`POST admin/workforce/staff` — `workforce.manage`
`{ "full_name": "…", "document": "…", "phone": "…|null", "positions": ["receptionist"], "identity_id": "<uuid>|null" }`
→ 201 fila. 409 `staff_profile_exists`. Solo cargos `source: staff`.
`identity_id` es opcional y es la confirmación de la comprobación previa (`staff/lookup`):
si viene, el documento TIENE que pertenecer a esa identidad; sin identidad o con otra →
409 `identity_mismatch` y no se crea nada. Si no viene (o viene `null`), comportamiento
de siempre: se enlaza con la identidad del documento si existe y si no se crea.
El alta NUNCA toca la ficha de socio (`members.identity_id`, plan, pagos, acceso gratuito).
**Enmienda 2026-12-08 (§7.6.5):** el alta acepta dos bloques nuevos, `member` y
`employee_access`, y con ellos da también el acceso de empleado en Miembros (creando la ficha
de socio, sin plan, si no existe). Sin `employee_access` es el alta de siempre, DEPRECADA. Con
o sin bloques, el documento de una identidad con perfil de entrenador (en cualquier estado)
responde 409 `trainer_profile_exists`: el cargo de personal ya no «se suma» a un entrenador.

`POST admin/workforce/staff/lookup` — `workforce.manage`, 30/min por administrador.
POST y no GET para que el documento no quede en la URL ni en los logs de acceso.
`{ "document": "…" }` →
```json
{ "ok": true, "data": { "identity_id": "<uuid>|null", "full_name": "…|null",
  "staff_profile": { "status": "active|inactive" } | null,
  "trainer": { "status": "active", "positions": [ { "key", "label" } ] } | null,
  "member": null | { "match": true, "linked": false, "full_name": "Yuri …" } } }
```
Solo lee: NO crea identidades. `full_name` es el del perfil laboral (o de entrenador).
`identity_id` de una identidad SIN perfil de personal ni de entrenador (solo de un socio)
solo llega a quien tiene además `members.view`; sin él la respuesta es la de una persona
nueva (todo `null`) y el alta sin `identity_id` enlaza por documento como siempre.
`member` exige además `members.view` (sin él, `null`) y es `null` si ningún socio tiene
ese documento; `linked` = la ficha de socio ya cuelga de esta misma identidad.
**Enmienda 2026-12-08:** `member` sale del resolvedor de fichas (§7.6.1), que encuentra también
usuarios sin ficha de la app y documentos con formato, y añade tres campos:
```json
"member": { "match": true, "linked": false, "full_name": "Angie Celis", "user_id": 584,
            "employee_access": "none|unlinked|linked|commission",
            "document_conflict": null | "document_mismatch" | "document_duplicate" }
```
`user_id` es la ficha que el alta con `employee_access` tiene que confirmar (`member.user_id`).
`employee_access` describe la fila de acceso de esa ficha (`linked` = ya vinculada a una
identidad). Con `document_duplicate` el resolvedor no elige: `full_name` y `user_id` van en
`null`, `linked` en `false`, `employee_access` en `"none"`, y el alta con bloque responde 409
`member_document_duplicate`. `document_conflict` nunca trae `document_missing`: sin documento
no hay ficha que resolver.

`GET admin/workforce/staff/{identity_id}` — `workforce.view`. La ficha de una persona:
la misma fila de `GET staff` más estos bloques:
```json
{ "ok": true, "data": { <fila>,
  "staff": { "status": "active|inactive", "created_at": "…", "created_by_name": "…|null", "deactivated_at": "…|null" } | null,
  "trainer": { "id": 7, "status": "active", "positions": [ { "key", "label" } ] } | null,
  "workday_state": { "state": "none|open", "current": <Workday>|null, "last": <Workday>|null, "pending_incident": <Workday>|null },
  "member": null | {
    "link": "linked|unlinked|conflict|none",
    "link_blocked_reason": null | "link_disabled" | "trainer_profile" | "registration_incomplete" | "no_phone" | "phone_recently_changed" | "linked_elsewhere" | "identity_has_member",
    "member_id": 7699, "user_id": 7702, "full_name": "…", "phone_masked": "•••• 1234",
    "can_verify": true,
    "membership": { "plan": "…", "end_date": "YYYY-MM-DD" } | null,
    "story_live": false | null,
    "employee_access": null | { "position", "source": "manual|commission", "linked", "active", "current", "open_now",
      "starts_on", "ends_on", "note", "rules", "granted_by_name", "revoked_at", "revoked_by_name" } } } }
```
- Identidad sin perfil de personal NI de entrenador (en cualquier estado) → 404
  `employee_not_found`: la ficha no sirve para recorrer identidades de socios.
- `staff` y `trainer` salen en cualquier estado (la fila dice si la persona está activa).
- `member` exige además `members.view` (sin él, `null`).
  · `linked`: la ficha de socio cuelga de esta identidad.
  · Con el vínculo APAGADO (`WORKFORCE_MEMBER_LINK_ENABLED`, por defecto `false`, ver más
    abajo) un socio `unlinked` sale con `link_blocked_reason: "link_disabled"` y
    `can_verify: false`; lo demás de la ficha no cambia.
  · `unlinked`: hay un socio con el MISMO documento sin identidad. Coincidir por documento
    NO es prueba de titularidad: solo se vincula con el código SMS de (d). `can_verify`
    es `false` si hay motivo de bloqueo: `trainer_profile` (esta fase excluye a quien
    tiene perfil de entrenador), `registration_incomplete` (la ficha de socio no está activa:
    un registro que se puede reanudar lo reescribe, teléfono incluido, la app pública),
    `no_phone` (la ficha de socio no tiene teléfono PROPIO, `members.phone`; el del usuario
    del CRM no cuenta porque lo puede reescribir el registro público),
    `phone_recently_changed` (el teléfono de la ficha de socio cambió hace menos de 7 días:
    desde la ficha del CRM —también si el usuario ya tenía ese número—, desde soporte, desde la
    app, por recuperación, por el registro o por una importación; un número recién puesto
    puede ser de quien lo puso y no prueba titularidad).
    Sin verificación posible (o con el envío caído, 503) el CRM se queda en «coincide por
    documento, sin verificar» y enlaza a Miembros con `user_id`; nunca vincula.
  · `conflict` + `linked_elsewhere`: el socio del documento ya cuelga de OTRA identidad.
  · `none`: ningún socio con ese documento.
  · `identity_has_member` no sale en la ficha (si la identidad ya tiene ficha de socio,
    `link` es `linked`); se reserva para el 409 del vínculo.
- `membership`, `story_live` (`members.is_staff`, solo lectura: se gestiona en Miembros) y
  `employee_access` solo con `link: "linked"`; si no, `null`. `employee_access` son
  exactamente los campos de `access.employee` de `GET users/{user}/employee-access`, que desde
  el 2026-12-08 ya traen `source` y `linked` (§7.6.2).
  Se administra con las rutas de siempre (`members.employee`) usando `user_id`.
- ~~Desactivar el perfil laboral NO retira el acceso gratuito.~~ **Enmienda 2026-12-08:**
  desactivar el perfil laboral NO retira un acceso gratuito SIN vincular (los heredados, con
  `identity_id` vacío): siguen exactamente como hasta ahora. El acceso VINCULADO a la identidad
  (`employee_accesses.identity_id`, §7.6) sí se retira con la baja y vuelve con la reactivación.
  Ver la decisión revertida en DISENO §10c.
- **Bloque nuevo de primer nivel (2026-12-08), con `members.view`** (sin él, `null`). No
  depende del vínculo OTP: es el acceso VINCULADO a esta identidad o, si no lo hay, el acceso
  heredado de la ficha de socio que resuelve su documento (§7.6.1; con `document_duplicate`,
  ninguno). `member.employee_access` sigue igual, por compatibilidad.
  ```json
  "employee_access": null | { "user_id": 584, "member_name": "Angie Celis", "source": "manual", "linked": true,
    "position": "Recepción", "active": true, "current": true, "open_now": false, "starts_on": "2026-12-01",
    "ends_on": "2027-12-31", "note": null, "rules": { … }, "granted_by_name": "administradora",
    "revoked_at": null, "revoked_by_name": null }
  ```
  Son los campos de `access.employee` (§7.6.2) más `user_id` y `member_name`.

**Bandera `workforce.member_link_enabled` (env `WORKFORCE_MEMBER_LINK_ENABLED`), por defecto
`false` y APAGADA en producción.** Apagada, (d) y (e) responden 409 `member_link_disabled` sin
crear reto, sin SMS y sin escribir nada. Motivo (H1, revisión final 2026-10-15): el código del
vínculo lo dicta el socio a quien lo atiende; si sirviera en el login de la app, el CRM
abriría la sesión del socio. En el código ya no sirve —`members/login/verify` y el tique
facial (`face-reference`, `face-verify`, re-enrolamiento) solo admiten retos de propósito
`login`, y uno de otro propósito responde como inexistente—, pero en producción el OTP de
socios va por **Twilio Verify**, que valida TELÉFONO + código y no el reto: el mismo código
serviría para un reto de login abierto aparte para ese número mientras esté pendiente.
Precondiciones para encenderla en producción — las dos CUMPLIDAS en el código (2026-10-16, rama
`feat/member-link-secure-channel`); encenderla sigue siendo decisión del propietario, tras la
comprobación en producción de DISENO §10b:
1. **Código ligado al reto (cumplida).** El código de `identity_link` nunca pasa por Twilio
   Verify, ni como reserva: el backend lo genera, guarda su hash en el reto, lo envía por SMS
   normal (con `OTP_DRIVER=twilio`, API de Messages desde `TWILIO_FROM`, destino en E.164) y lo
   comprueba localmente contra ESE reto, de ESE socio y de ESE propósito. Un código de Verify
   (login) no vincula y el del vínculo no abre la app (ni por `challenge_id` ni por teléfono).
   Se respetan cupos, techo de gasto, candado, vigencia, un solo uso, bloqueo al quinto intento;
   un reto sustituido por otro más nuevo ya no vale (410 `otp_expired`). Login y acciones
   sensibles no cambian. Texto del SMS: «Iron Body: código NNNNNN para vincular tu ficha de socio
   con tu perfil de personal. Dalo solo en persona en el mostrador del gimnasio. Vence en 5 min.»
   Sin SMS normal configurado (p. ej. sin `TWILIO_FROM`), (d) responde 503 `otp_unavailable`
   sin crear reto, sin gastar cupo y sin tocar Verify, y la ficha se queda «sin verificar».
2. **Hueco M2 (cerrado).** Todo cambio REAL de `members.phone` (el mismo número con otro formato
   no cuenta; el alta de una ficha tampoco) deja el evento `phone_field_changed` en los eventos
   de seguridad del socio, sin el número: `metadata: { "field": "phone", "via": "<MÉTODO>
   <plantilla de la ruta>" | "console" }`. Lo deja un observer del modelo (registro, app,
   recuperación, soporte, importaciones, comandos) y, a mano, el PATCH de la ficha del CRM (que
   escribe la ficha de socio sin pasar por el modelo). La cuarentena lo lee junto a las dos
   fuentes anteriores (traza del PATCH y `phone_changed`), que cubren los cambios previos.

`POST admin/workforce/staff/{identity_id}/member-link` — `workforce.manage` + `members.edit`,
10/min por administrador (compartido con la confirmación, sea cual sea la sesión) y 30 al día
por administrador. Envía un código por SMS al teléfono PROPIO de la ficha de socio
(`members.phone`; nunca al del usuario del CRM, al del perfil laboral ni a uno de la petición).
Si el reto creado no fuera a ese número, se bloquea y responde 409 `member_link_destination_mismatch`.
`{ "member_id": 7699 }` →
201 `{ "ok": true, "challenge_id": "<uuid>", "destination": "•••• 1234", "expires_in": 300, "reused": false }`
(`dev_code` solo con el driver `dev` fuera de producción; el código viaja por SMS normal,
nunca por Twilio Verify (precondición 1); `reused: true` = sigue vivo el
código anterior y no se manda otro SMS; `expires_in` = segundos que le quedan;
`delivery_warning` (texto) solo si el proveedor no confirmó el envío, como en el login).
200 `{ "ok": true, "result": "already_linked", "data": <ficha> }` si ya estaba vinculada.

`POST admin/workforce/staff/{identity_id}/member-link/confirm` — mismos permisos y cupo.
`{ "member_id": 7699, "challenge_id": "<uuid>", "code": "123456" }` →
200 `{ "ok": true, "result": "linked|already_linked", "data": <ficha> }`.
El código se comprueba FUERA de la transacción (un intento fallido cuenta aunque no se
vincule); después, con la identidad y el socio bloqueados, se repiten todas las
comprobaciones de (d) antes de escribir `members.identity_id`. Nada más cambia:
ni `is_staff`, ni el usuario, ni pagos, ni acceso gratuito. Queda traza (al pedir y al
vincular) sin el código y con `destination_masked` y `destination_hash` (huella de la
política de OTP) del número al que fue. Un código mal tecleado aquí lo teclea quien atiende:
cuenta en el reto (bloquea al quinto) pero NO suma riesgo a la cuenta del socio.

Errores de (d) y (e):

| HTTP | `code` | Cuándo |
|---|---|---|
| 403 | `forbidden` (+ `required_permission: "members.edit"`) | sin `members.edit` |
| 409 | `member_link_disabled` | la bandera está apagada (por defecto); no se crea reto ni se envía nada |
| 404 | `employee_not_found` | la identidad no tiene perfil de personal ni de entrenador |
| 404 | `member_not_found` | el socio no existe o no tiene el documento de esta persona (misma respuesta) |
| 409 | `member_link_trainer_unsupported` | la identidad tiene perfil de entrenador |
| 409 | `member_linked_elsewhere` | el socio ya cuelga de otra identidad |
| 409 | `identity_has_member` | otra ficha de socio ya cuelga de esta identidad |
| 409 | `member_phone_recently_changed` | el teléfono del socio cambió hace menos de 7 días (en d antes de enviar; en e antes de comprobar el código y otra vez con las filas bloqueadas) |
| 409 | `member_registration_incomplete` | la ficha de socio no está activa (registro reanudable) (en d; en e antes de comprobar el código y con las filas bloqueadas) |
| 422 | `member_without_phone` | la ficha de socio no tiene teléfono propio (`members.phone`), aunque el usuario del CRM tenga uno (en d; en e antes de comprobar el código y con las filas bloqueadas) |
| 409 | `member_link_destination_mismatch` | el código no fue (o ya no es) al teléfono propio actual de la ficha de socio; no se vincula y hay que pedir otro |
| 429 | `otp_rate_limited` (+ `retry_after`) | cupo de envíos del socio o del número (solo en d) |
| 503 | `otp_unavailable` (+ `retry_after`) | envío apagado o techo de gasto (solo en d); también, SIN `retry_after`, si el SMS normal del vínculo no está configurado (no se cae a Verify) |
| 404 | `otp_not_found` | el reto no existe, es de otro socio o de otro propósito (p. ej. login) (solo en e) |
| 409 | `otp_used` | el código ya se usó (solo en e) |
| 410 | `otp_expired` | el código caducó (solo en e) |
| 422 | `otp_invalid` (+ `remaining`) | código incorrecto (solo en e) |
| 423 | `otp_blocked` | demasiados intentos: hay que pedir otro (solo en e) |
| 429 | `too_many_requests` (+ `retry_after`, segundos) | cupo de la ruta por administrador (lookup 30/min; vínculo 10/min; inicio del vínculo 30/día) |

`PATCH admin/workforce/staff/{identity_id}` — `workforce.manage`
`{ "full_name?", "phone?", "positions?", "status?": "active|inactive" }` → fila.
Desactivar a alguien que ya no conserva ningún perfil activo revoca y BORRA su plantilla.
**Enmienda 2026-12-08 (§7.6.6), solo con acceso VINCULADO:** `inactive` lo apaga si la
identidad no conserva otro perfil activo; `active` lo vuelve a encender y exige además
`members.employee` (sin él, 403 `forbidden` con `required_permission: "members.employee"` y no
cambia nada); `positions` reescribe su cargo con las etiquetas del catálogo.

`POST admin/workforce/staff/{identity_id}/fallback-code` — `workforce.manage`
`{ "purpose": "workday | class", "reason": "…" }` → `{ "ok": true, "code": "48213907", "expires_at": "…", "purpose": "workday" }`
(el código se muestra UNA vez). El propósito `class` exige ADEMÁS `trainers.manage`
(abre el portal del entrenador): sin él, 403 `forbidden` con `required_permission: "trainers.manage"`.

### 7.3 Biometría — `biometrics.view` / `biometrics.manage`

`GET admin/biometrics/identities/{identity_id}` →
```json
{ "ok": true, "data": { "status": "not_enrolled|active|renewal_pending|revoked",
  "enrolled_at": "…", "updated_at": "…", "enrolled_via": "kiosk|trainer_portal_legacy",
  "enrolled_device": { "id", "name" } , "consent_version": "2026-10-v1", "last_verified_at": "…",
  "revoked": { "at", "by", "reason" }, "pending_codes": [ { "purpose", "expires_at", "created_by" } ],
  "history": [ { "event", "label", "at", "actor", "detail" } ] } }
```
Nunca incluye la plantilla.

`renewal_pending` = hay que registrar el rostro de nuevo, por uno de dos motivos:
- la plantilla se registró antes del kiosko (sin consentimiento ni autorización: las 4 de
  producción, decisión 2026-10-11): NO verifica hasta el registro nuevo;
- un administrador autorizó un registro nuevo: la tablet ofrece «Registrar mi rostro», pero
  la plantilla válida SIGUE verificando (kiosko, clases y login facial) hasta que la nueva
  la sustituya o se revoque (decisión 2026-10-19).
Verifica toda plantilla con consentimiento no revocada. Para dejar de aceptar un rostro al
instante, se revoca; un código de enrolamiento no lo invalida.

`POST admin/biometrics/identities/{identity_id}/enrollment-code` — `biometrics.manage`
`{ "reason": "…" }` → `{ "ok": true, "code": "…", "expires_at": "…" }`. Con plantilla activa
el estado pasa a `renewal_pending` hasta que se use o caduque, sin dejar de verificar.

`POST admin/biometrics/identities/{identity_id}/revoke` — `biometrics.manage`
`{ "reason": "motivo (5-500)" }` → `{ "ok": true, "data": { "status": "revoked", "revoked_at": "…" } }`
(solo eso: para el perfil completo, volver a pedir `GET …/identities/{id}`). 409
`biometric_not_active` si no hay biometría activa.
Revocar BORRA la plantilla y conserva la traza.

`DELETE admin/trainers/{trainer}/face` (existente) equivale a revocar. Acepta cuerpo
opcional `{ "reason": "…" }`; sin él, el motivo es «Eliminado desde la ficha del
entrenador». Desde esta versión exige `biometrics.manage` (antes `trainers.manage`).
Respuesta compatible: `{ "ok": true, "face_enrolled": false, "message": "…", "biometric": { "status": "revoked" } }`.

### 7.4 Dispositivos — `devices.view` / `devices.manage`

`GET admin/devices` → `{ "ok": true, "data": [ <Device> ] }`
```json
{ "id": "<uuid>", "name": "Tablet Recepción 01", "location": "Sede principal", "status": "active|revoked",
  "platform": "android", "manufacturer": "samsung", "model": "SM-X200", "os_version": "14", "app_version": "2.1.0+16",
  "key": { "algorithm": "ES256", "fingerprint": "a1b2c3d4e5f60718", "storage_declared": "strongbox",
           "attestation": { "status": "verified", "security_level": "strongbox" } },
  "registered_at": "…", "registered_by": "Laura (Administrador)", "last_seen_at": "…",
  "revoked": { "at", "by", "reason" } }
```
`POST admin/devices/pairing-codes` — `devices.manage` `{ "name": "…", "location": "…|null" }`
→ `{ "ok": true, "code": "K7QX-4M2P", "expires_at": "…" }` (15 min, un solo uso).
`PATCH admin/devices/{id}` — `devices.manage` `{ "name?", "location?" }`.
`POST admin/devices/{id}/revoke` — `devices.manage` `{ "reason": "…" }`.
`GET admin/devices/security-events?page=1&per_page=25` — `devices.view` →
`{ "ok": true, "data": [ { "id", "at", "event", "label", "device": { "id", "name" }|null,
"claimed_device_id": "…|null", "operation": "kiosk/workday/clock-in", "ip_masked": "190.85.•.•" } ], "meta": {…} }`.

### 7.5 Supervisión de clases (existente, ampliada) — `classes.view`

`GET admin/class-sessions` conserva todos sus campos y añade:
```json
"start_device": { "id": "<uuid>|null", "name": "Tablet Recepción 01", "verified": true } | null,
"end_device":   { … } | null,
"start_identity_method": "face | admin_code | legacy_claim | null",
"end_identity_method":   "…",
```
y en la raíz `"events_cursor": <int>`.
- Dispositivo verificado: `verified: true`, `id` presente.
- Solo declarado por la sesión de la app anterior: `id: null`, `verified: false`, `name` = lo declarado.
- Histórico sin dato: `null` → el CRM muestra «No registrado».

### 7.6 Empleados unificados: Miembros ⇄ Personal (2026-12-08)

Un empleado real se registra UNA vez y aparece en todo lo que le corresponde, entre por
Miembros («Acceso de empleado») o por Personal («Agregar personal»). Motivo: el caso Angie
(2026-12-08), una puerta de Miembros sin perfil en Personal, invisible para el kiosco y para
Supervisión. Diseño y decisiones: DISENO §10c.

#### 7.6.0 Datos e invariantes

`employee_accesses.identity_id BIGINT NULL`, `UNIQUE`, FK → `identities(id)` `ON DELETE RESTRICT`.
Significa «este es el acceso laboral de esta persona». Las filas de antes quedan con `NULL`
(«heredadas») y no se migran.

- **I1.** Como mucho un acceso por identidad y uno por usuario (los dos índices únicos).
- **I2.** Una fila `source = "commission"` nunca lleva `identity_id`: nunca se vincula ni se revoca
  desde aquí.
- **I3.** Identidad con perfil de personal: `staff.status = active` ⇔ `access.active = true`
  (el interruptor, no las fechas). Solo entrenador: el acceso es opcional y se revoca cuando la
  identidad se queda sin ningún perfil laboral activo.
- **I4.** Nada de esto escribe `members.identity_id`, el plan, `membership_*`, pagos ni `admins`.
- **I5.** En una fila vinculada, `position` = las etiquetas del catálogo (§9) unidas por « · »:
  las de su perfil de personal o, sin él, las de sus roles de entrenador, en el orden del
  catálogo (máx. 60). La escribe el servidor: el `position` del cliente se ignora.
- **Legado.** Una fila sin `identity_id` se edita y se revoca exactamente como hasta ahora y
  ningún proceso automático la toca. Se vincula solo con «Registrar como empleado».
- **`ends_on` es la vigencia de la puerta, no la baja laboral.** Ni la baja ni la reactivación
  lo reescriben; un acceso vinculado vencido con el perfil activo es un estado válido.
- **Borrar la ficha de socio** (`DELETE users/{user}`) borra en cascada su acceso, vinculado o
  no, y NO da de baja a la persona en Personal (como hasta ahora).

#### 7.6.1 Documento y resolvedor de fichas

Una «ficha» es un `users` más su `members` (si lo tiene). Se compara siempre NORMALIZADO
(solo alfanumérico, en mayúsculas: `1.075.000.777` = `1075000777`), y nunca se elige uno de los
dos documentos ni se corrige solo.

- `document_missing`: la ficha no tiene documento normalizable.
- `document_mismatch`: `users.document` ≠ `members.document_number` (o solo uno de los dos
  existe), o su acceso ya está vinculado a una identidad con otro documento (le cambiaron el
  documento después de registrarla).
- `document_duplicate`: el documento lleva a más de una ficha (exacto, sin distinguir
  mayúsculas, o con puntos, espacios o guiones), o a una ficha de la app sin usuario. Con más
  de un candidato no se elige ninguno.

#### 7.6.2 `access.employee` (aditivo, sin consultas nuevas)

El bloque de `MembershipAccess` (`GET api/users`, `GET users/{user}/employee-access`,
`GET users/{user}/access`, terminal) añade dos campos de la fila ya cargada:
```json
"employee": { "position": "Recepción", "source": "manual|commission", "linked": true, "active": true,
              "current": true, "open_now": true, "starts_on": "…|null", "ends_on": "…|null", "note": null,
              "rules": { … }, "granted_by_name": "…", "revoked_at": null, "revoked_by_name": null }
```
`linked` = la fila tiene `identity_id`. La puerta decide igual que antes: estos campos no
cambian quién entra.

#### 7.6.3 `GET users/{user}/employee-access` — `members.view`; bloque nuevo `workforce`

`workforce` es `null` sin `workforce.view`. `PUT`, `DELETE` y el registro devuelven la misma
forma. Ejemplo (Angie después de desplegar, antes de registrarla):
```json
{ "member": { "id": 584, "name": "Angie Celis", "plan": "INGRESO EMPLEADOS" },
  "access": { …, "employee": { "position": "Asesor", "source": "manual", "linked": false, "active": true, … } },
  "weekdays": [ … ],
  "workforce": {
    "situation": "none",
    "access_link": "unlinked",
    "identity_id": null, "full_name": null, "positions": [],
    "staff": null,
    "trainer": null,
    "blocked_reason": null,
    "next_action": "register",
    "can_register": true, "missing_permissions": [],
    "catalog": [ { "key": "receptionist", "label": "Recepción" }, { "key": "administrative", "label": "Administrativo" },
                 { "key": "maintenance", "label": "Aseo y mantenimiento" } ] } }
```
- La identidad es la del acceso si ya está vinculado; si no, la del documento de la ficha.
- `situation`, con esta precedencia: `trainer_active` > `staff_active` > `trainer_inactive` >
  `staff_inactive` > `none` (sin identidad, o identidad sin perfiles laborales).
- `access_link`: `none` (sin fila) | `unlinked` (fila heredada o de comisiones) | `linked`.
- `identity_id`, `full_name` (del perfil de personal o del de entrenador) y `positions`
  (`[ { "key", "label" } ]`: los de su perfil de personal y sus roles de entrenador, en orden de
  catálogo; `[]` si no hay ninguno; la misma forma que el kiosco, aclaración A3).
- `staff`: `{ "status": "active|inactive" }` | `null`. `trainer`: `{ "id", "status" }` | `null`
  (el activo si lo hay; si no, el primero).
- `blocked_reason`, el primero que aplique: `document_missing` | `document_mismatch` |
  `document_duplicate` | `employee_access_commission` | `identity_access_elsewhere` (la
  identidad ya tiene su acceso vinculado en OTRA ficha) | `trainer_inactive` | `null`.
- `next_action`: `register` (`none`) · `link` (`staff_active` sin acceso vinculado y encendido)
  · `reactivate` (`staff_inactive`) · `trainer_access` (`trainer_active` sin acceso vinculado y
  encendido) · `none` (ya vinculado y encendido, o bloqueado).
- `can_register` = `blocked_reason` es `null`, `next_action` ≠ `none` y quien pregunta tiene
  `workforce.manage` y `members.employee`. `missing_permissions` dice cuáles de esos dos le faltan.
- `catalog`: los cargos de personal (§9) para el formulario de registro.

#### 7.6.4 `POST users/{user}/employee-registration` — NUEVO

Mapa: `members.employee`. El controlador exige además `workforce.manage` y `members.view`, en
ese orden (403 `forbidden` + `required_permission`, antes de leer nada). `members.view` porque la
respuesta trae la ficha del socio (nombre, plan, puerta), la misma del GET, también con
`already_registered`, que no escribe (decisión 8 del lead, 2026-12-08; revisión de API MENOR-1).
```json
{ "positions": ["receptionist"],
  "identity_id": "<uuid>|null",
  "employee_access": { "starts_on": "YYYY-MM-DD|null", "ends_on": "…|null", "access_days": [1,3]|null,
                       "access_windows": [ { "from": "14:00", "to": "17:00", "label": null } ]|null,
                       "note": "…|null" } | null }
```
- `positions`: mismas reglas que `POST staff` (solo cargos de personal, sin repetir). Obligatorio
  solo si hay que crear el perfil (`next_action = register`; si falta, 422 `errors.positions`).
  Si el perfil ya existe se conservan sus cargos (se editan en Personal) y, con entrenador, se
  ignoran: un entrenador nunca recibe perfil de personal.
- `identity_id`: la confirmación de la situación que se vio (`workforce.identity_id`; `null` =
  «se vio sin identidad»). Si viene y la identidad ya no es esa → 409 `identity_mismatch`. Si no
  viene, no se confirma. Aclaración A4: `identity_id: null` cuando el documento YA tiene identidad
  (otra alta ganó entre la lectura y el envío) → 409 `identity_mismatch`, sin escribir nada.
  `POST admin/workforce/staff` con `identity_id: null` conserva su comportamiento (§7.2).
- `employee_access`: ausente, `null` o `{}` → si la ficha ya tiene fila se conservan sus campos
  de puerta; si no, se crea sin restricciones. Con campos, se aplican SOLO los que llegan (mismas
  reglas y normalización que el `PUT`); los demás se conservan.
- Todo rechazo (403, 422, 409) sale sin escribir nada, tampoco una identidad.

Respuestas (la forma del GET más `ok`, `result` e `identity_id`):
```json
{ "ok": true, "result": "created|linked|reactivated|already_registered", "identity_id": "<uuid>",
  "member": { … }, "access": { … }, "weekdays": [ … ], "workforce": { … } }
```
| HTTP | `result` | Cuándo |
|---|---|---|
| 201 | `created` | persona nueva en Personal: se crea su perfil de personal (y su identidad si no existía) |
| 200 | `linked` | ya está activa en Personal o es entrenador activo: se crea su acceso o se vincula el heredado (conserva su id) |
| 200 | `reactivated` | estaba de baja en Personal: se reactiva su perfil y su acceso |
| 200 | `already_registered` | ya vinculada y encendida: no cambia nada, ni la puerta |

Efectos: identidad (la de siempre, `ensureIdentity`, con el teléfono `members.phone ?: users.phone`
solo si se crea); perfil de personal creado (nombre `users.name`, mismo teléfono) o reactivado,
nunca si hay entrenador; acceso creado o vinculado con `active = true`, `revoked_*` vacíos,
`position` según I5, `source = "manual"` y, si se crea, `granted_by` = quien registra. Trazas:
Personal «Dio de alta a una persona del personal» / «Reactivó a una persona del personal» y
Miembros «Registró como empleado (Recepción)». Evento `staff.updated` (`created` | `updated`).
Nunca toca el usuario, la ficha de socio, el plan ni los pagos.

| `result` | Traza en Personal | Traza en Miembros | `staff.updated` |
|---|---|---|---|
| `created` | «Dio de alta a una persona del personal» (`metadata.positions`) | «Registró como empleado (…)» | `created` |
| `reactivated` | «Reactivó a una persona del personal» (con `changes`) | «Registró como empleado (…)» | `updated` |
| `linked` | — | «Registró como empleado (…)» | `updated` (cambia `employee_access_linked` de su fila) |
| `already_registered` | — | — | — |

**`metadata` de las trazas NUEVAS de Miembros** (`entity: "acceso de empleado"`: registro desde
Miembros o desde Personal, vínculo, reactivación, cambio de cargo desde Personal, baja laboral y
retirada o devolución automática de la puerta): los campos de la puerta (`position`, `active`,
`starts_on`, `ends_on`, `days`, `windows`) y `note_set` (booleano: si la puerta tiene nota).
**Nunca el texto de la nota**: la traza es permanente y la nota puede ser sensible (revisión de
seguridad M-4, regla de `AuditTrail::changesOf`). La traza del PUT y del DELETE de siempre
(`EmployeeAccessController::audit`, también en una puerta vinculada) NO cambia: sigue llevando
`note` como en `5bd0dee2`.

#### 7.6.5 `POST admin/workforce/staff` con los bloques nuevos

```json
{ "full_name": "…", "document": "…", "phone": "…|null", "positions": ["receptionist"], "identity_id": "<uuid>|null",
  "member": { "user_id": 584 | null, "birth_date": "YYYY-MM-DD|null", "email": "…|null" },
  "employee_access": { "starts_on": null, "ends_on": null, "access_days": null, "access_windows": null, "note": null } }
```
- **Sin `employee_access`** (o `null`): el alta de §7.2, DEPRECADA. El CRM nuevo siempre manda
  los dos bloques.
- **Con `employee_access`** (también `{}`):
  - exige además `members.employee` y `members.view` (403 + `required_permission`);
  - `member.user_id` tiene que ser la ficha que resuelve el documento (§7.6.1), `null` si no hay
    ninguna; si no → 409 `member_mismatch` (sin bloque `member`, cuenta como `null`);
  - **sin ficha**: exige además `members.create`, `phone` (obligatorio, máx. 20; 422
    `errors.phone`) y `member.birth_date` (fecha válida, no futura, con la edad mínima de
    registro; 422 `errors["member.birth_date"]`); `member.email` opcional y único (422
    `errors["member.email"]`, aclaración A6: formato, unicidad comprobada antes de escribir y
    choque en carrera; `POST api/users` sigue con `errors.email`); un menor de edad → 422
    `member_minor_unsupported`. La ficha se crea como en
    `POST api/users` (usuario + ficha de la app, sin plan, `status` activo, correo generado si no
    hay), con su traza «Dio de alta a …» y el aviso «Miembro creado»;
  - **con ficha**: su acceso heredado se vincula y conserva su puerta (el CRM manda
    `employee_access: {}`); si no tiene, se crea con los campos del bloque.
- Con o sin bloques, el documento de una identidad con perfil de entrenador (en cualquier
  estado) → 409 `trainer_profile_exists`, y el de una que ya tiene perfil de personal → 409
  `staff_profile_exists`, antes de escribir nada.
- 201:
  ```json
  { "ok": true, "data": <fila>,
    "registration": { "result": "created", "user_id": 584, "member_created": false, "access": "linked" } | null }
  ```
  `data` no cambia. `registration` es `null` en el alta deprecada. `result` es `created`
  porque este endpoint siempre crea el perfil laboral (`linked` queda en el enum por simetría
  con §7.6.4); `member_created` dice si se creó la ficha de socio; `access` es siempre `linked`.
- Trazas: las de §7.2 más Miembros «Registró como empleado (…)».

#### 7.6.6 Cambios en las rutas que ya existían

**`PUT users/{user}/employee-access`** (`members.employee`). Valida como antes (los 422 no
cambian) y después:
1. Sin fila → **409 `employee_registration_required`**, sin escribir nada. Ya no crea filas: una
   fila nueva solo nace al registrar al empleado. Responde siempre 200.
2. Fila NO vinculada → exactamente como hasta ahora.
3. Fila vinculada: `position` se ignora (I5); `active` ausente = se conserva (antes volvía a
   `true`); `active: false` con perfil de personal activo → **409 `employee_offboarding_required`**;
   `active: true` con perfil de personal inactivo → **409 `employee_registration_required`**;
   entrenador sin perfil de personal → apagarla es libre (es solo la puerta); encenderla pide al
   entrenador ACTIVO: de baja → **409 `trainer_inactive`**, sin escribir nada (decisión 7 del lead,
   2026-12-08).
   Precisiones (2026-12-08, implementación):
   - Heredada o vinculada se decide con la fila BLOQUEADA (`FOR UPDATE`, dentro de la
     transacción) y se escribe sobre ella: si un registro la vinculó después de la primera
     lectura, el PUT la trata como vinculada (el cargo no se escribe, el interruptor sigue al
     perfil). Revisión de API: carrera PUT/DELETE.
   - El interruptor sigue al perfil de PERSONAL: con perfil de personal inactivo, `active: true`
     es 409 aunque conserve un perfil de entrenador activo (para ese caso está «Registrar»:
     `next_action = trainer_access`).
   - «Entrenador sin perfil de personal» = tiene perfil de entrenador. **Decisión 7** (sustituye
     a «en cualquier estado»): `active: true` exige que alguno de sus perfiles de entrenador esté
     ACTIVO; si todos están de baja → 409 `trainer_inactive` («Tiene ficha de entrenador
     inactiva…», el mismo código del registro), sin escribir. Apagarla sigue libre. D4 se
     mantiene: reactivar al entrenador no enciende la puerta; después se enciende a mano. Sin
     perfil de personal NI de entrenador no hay perfil al que seguir: `active: true` → 409
     `employee_registration_required`.
   - Los campos de puerta (`starts_on`, `ends_on`, `access_days`, `access_windows`, `note`) se
     reemplazan como en una fila heredada: lo que no llega queda vacío (el CRM manda siempre
     todos). Son los del `PUT` de siempre; el registro (§7.6.4), en cambio, aplica solo los que
     llegan.
   - Apagarla firma `revoked_at`/`revoked_by_name` (quien lo hizo); si ya estaba apagada, la
     firma no se reescribe. Encenderla las vacía. Traza: la misma de la fila heredada.

**`DELETE users/{user}/employee-access`** (`members.employee`). Responde la forma del GET más
`ok` y `result`.
- Fila no vinculada, o vinculada sin perfil de personal activo → como hasta ahora: apaga la
  puerta y la firma, no toca al entrenador. `result: "revoked"`. Como en el PUT, la rama se
  decide con la fila BLOQUEADA: si un registro la vinculó entre medias y su perfil de personal
  está activo, es la baja laboral de abajo (403/409), no un apagado.
- Fila vinculada con perfil de personal activo = **baja laboral**: exige además
  `workforce.manage` (403 + `required_permission`, antes que nada) y el cuerpo
  `{ "confirm_offboarding": true }`. Sin la confirmación:
  ```json
  { "ok": false, "code": "offboarding_requires_confirmation",
    "message": "Dar de baja a Angie Celis borra su rostro y su PIN y no se puede deshacer. Confírmalo para continuar.",
    "employee": { "full_name": "Angie Celis", "positions": [ { "key": "receptionist", "label": "Recepción" } ] },
    "consequences": [ "Deja de poder registrar su jornada en la tablet.",
      "Se borra su rostro registrado. No se puede recuperar: para volver necesitará un registro nuevo con autorización.",
      "Se anula su PIN de la tablet.",
      "Su jornada abierta queda como incidencia para que un administrador registre la salida.",
      "Se retira su acceso de empleado al gimnasio.",
      "Su membresía pagada, su plan y su cuenta del CRM no cambian." ] }
  ```
  Las consecuencias salen del estado real, leído sin escribir (rostro, PIN y jornada abierta,
  como `TrainerOffboarding`); si conserva un perfil de entrenador activo, rostro, PIN y jornada
  no se pierden y no se anuncian. Con la confirmación: el perfil pasa a `inactive` con
  `deactivated_at` (retención y jornada, como desde Personal), el acceso se apaga y se firma
  aunque conserve un perfil de entrenador (es una acción explícita), trazas en los dos módulos,
  `staff.updated` `deactivated` y `result: "offboarded"`. Trazas: Personal «Dio de baja a una
  persona del personal» (acción `status`, con `changes`, como el `PATCH`) y Miembros «Retiró el
  acceso de empleado por baja laboral». El 409 de confirmación no escribe nada.

**`PATCH admin/workforce/staff/{identity_id}`** y **bajas de entrenadores**
(`admin/trainers/{id}/deactivate` y `PATCH trainers/{id}`), solo sobre el acceso VINCULADO
`manual` de esa identidad:
- personal a `inactive`, entrenador a no activo o borrado → se apaga y se firma
  (`revoked_by_name` = quien lo hizo, o «Baja laboral») si la identidad no conserva ningún perfil
  laboral activo;
- personal a `active` → se enciende (exige `members.employee`, §7.2); reactivar a un entrenador
  NO lo enciende (para él la puerta es opcional);
- cargos de personal → `position` según I5.
- Traza en Miembros: «Retiró el acceso de empleado por baja laboral» / «Reactivó el acceso de
  empleado» / «Cambió el cargo del acceso de empleado».

**Baja de entrenador (`TrainerOffboarding`).** El resumen añade
`"employee_access": { "linked": true, "active": true|false } | null` (no `null` solo si tiene
acceso manual vinculado y la baja lo retiraría: no conserva otro perfil activo) y, si está
encendido, la consecuencia «Se retira su acceso de empleado al gimnasio.».

#### 7.6.7 Errores nuevos (formato §0)

| HTTP | `code` | Cuándo | Texto |
|---|---|---|---|
| 409 | `employee_registration_required` | `PUT` sin fila, o `active: true` con personal inactivo | «Para dar acceso de empleado hay que registrarlo como empleado: así queda también en Personal.» |
| 409 | `employee_offboarding_required` | `PUT` `active: false` con personal activo vinculado | «Es parte del personal: retirarle el acceso es darlo de baja. Usa «Dar de baja laboral».» |
| 409 | `offboarding_requires_confirmation` | `DELETE` sin `confirm_offboarding` (+ `employee`, `consequences`) | «Dar de baja a {nombre} borra su rostro y su PIN y no se puede deshacer. Confírmalo para continuar.» |
| 409 | `trainer_inactive` | el registro encuentra solo perfiles de entrenador inactivos | «Tiene ficha de entrenador inactiva. Reactívala en Entrenadores: no se crea otra ficha.» |
| 409 | `trainer_profile_exists` | alta de Personal con la identidad de un entrenador | «Esta persona es entrenador: su ficha laboral es la de Entrenadores. Su acceso al gimnasio se da en Miembros → Acceso de empleado.» |
| 409 | `member_mismatch` | `member.user_id` ≠ la ficha que resuelve el documento | «La ficha de socio de ese documento no es la que se comprobó. Vuelve a comprobarlo.» |
| 409 | `member_document_mismatch` | `document_mismatch` (§7.6.1) | «Esta ficha tiene un documento distinto en el usuario y en la app. Corrígelo en Miembros → Editar antes de registrarla.» |
| 422 | `member_document_missing` | la ficha no tiene documento normalizable | «Esta ficha no tiene documento. Complétalo en Miembros → Editar.» |
| 409 | `member_document_duplicate` | `document_duplicate` (§7.6.1) | «Ese documento aparece en otra ficha de socio. Revísalo en Miembros antes de registrar.» |
| 409 | `identity_access_elsewhere` (+ `user_id`) | la identidad ya tiene su acceso vinculado en otra ficha | «Esta persona ya tiene el acceso de empleado en otra ficha de socio.» |
| 409 | `employee_access_commission` | la fila de la ficha es de comisiones | «Su acceso lo mantiene el piso de comisiones de entrenador; no se registra aquí.» |
| 422 | `member_minor_unsupported` | ficha nueva de un menor de edad | «Un menor de edad no se registra desde aquí: créalo en Miembros con su acudiente.» |
| 409 | `registration_conflict` | choque de unicidad: otra alta simultánea ganó | «Otra persona acaba de registrar a esta persona. Vuelve a comprobarlo.» |
| 403 | `forbidden` (+ `required_permission`) | falta `workforce.manage`, `members.employee`, `members.view` o `members.create` | Según el permiso, p. ej. «Registrar empleados pide además el permiso de administrar personal.» |

Textos exactos de los 403 `forbidden` nuevos (todos antes de escribir nada):

| Ruta | `required_permission` | `message` |
|---|---|---|
| `POST employee-registration` | `workforce.manage` | «Registrar empleados pide además el permiso de administrar personal.» |
| `POST employee-registration` | `members.view` | «Registrar empleados pide además el permiso de ver socios.» |
| `DELETE employee-access` (baja laboral) | `workforce.manage` | «Dar de baja a una persona del personal pide además el permiso de administrar personal.» |
| `POST staff` con `employee_access` | `members.employee` | «Dar el acceso de empleado pide además el permiso de acceso de empleado de Miembros.» |
| `POST staff` con `employee_access` | `members.view` | «Dar el acceso de empleado pide además el permiso de ver socios.» |
| `POST staff` que crea la ficha | `members.create` | «Crear su ficha de socio pide además el permiso de crear socios.» |
| `PATCH staff` a `active` con acceso vinculado | `members.employee` | «Reactivarla le devuelve su acceso de empleado: pide además el permiso de acceso de empleado de Miembros.» |

422 de la ficha nueva en `POST staff` (formato de validación de Laravel; las claves del bloque
`member` van anidadas, aclaración A6; `phone`, `document`, `full_name` y `positions` siguen en el
nivel superior):
`phone` obligatorio (máx. 20) y `member.birth_date` obligatorio, con los nombres «teléfono» y
«fecha de nacimiento»; fecha no válida o futura → «La fecha de nacimiento no es válida.»; por
debajo de la edad mínima de registro → «El registro no está disponible para menores de N
años.»; correo ya usado → `errors["member.email"]` «Este correo ya está registrado.».

Siguen igual `staff_profile_exists`, `identity_mismatch` y `employee_not_found`. Choques de
unicidad (se traducen FUERA de la transacción y no dejan nada a medias): perfil por identidad →
`staff_profile_exists`; acceso por usuario o por identidad, `users.document`,
`members.document_number` → `registration_conflict`; correo → 422 `errors["member.email"]` (A6).

#### 7.6.8 Permisos

| Acción | Ruta / mapa | Además, en el controlador |
|---|---|---|
| Ver la situación | `GET employee-access` / `members.view` | bloque `workforce` solo con `workforce.view` |
| Editar la puerta | `PUT` / `members.employee` | — |
| Retirar la puerta (heredada o de entrenador) | `DELETE` / `members.employee` | — |
| Baja laboral desde Miembros | `DELETE` + `confirm_offboarding` / `members.employee` | `workforce.manage` |
| Registrar / vincular / reactivar | `POST employee-registration` / `members.employee` | `workforce.manage` + `members.view` (decisión 8) |
| Agregar personal con acceso | `POST staff` / `workforce.manage` | `members.employee` + `members.view` (+ `members.create` si crea la ficha) |
| Reactivar personal con acceso vinculado | `PATCH staff` / `workforce.manage` | `members.employee` |
| Desactivar personal | `PATCH staff` / `workforce.manage` | — (quitar no es regalar) |

Toda comprobación de permisos ocurre antes de escribir: un 403 nunca deja nada a medias. La de
reactivar en `PATCH staff` se decide con el perfil ya bloqueado (`FOR UPDATE`, el primer cerrojo
de su transacción) y antes de escribir; el 403 solo suelta el cerrojo (revisión de API,
IMPORTANTE-1, punto 4).

## 8. Tiempo real (SSE)

Mismo canal y mismo protocolo que hoy: `GET admin/classes/stream?proto=2&after_id=N&ticket=…`.
Ahora lo abre quien tenga cualquiera de `classes.view`, `workforce.view`,
`biometrics.view`, `devices.view`; cada hecho se entrega solo a quien tiene su permiso.

| Evento (`event:` = `type`) | Permiso | `reason` | `subject` |
|---|---|---|---|
| `booking.*`, `class.updated` (existentes) | `classes.view` | `session.started`, `session.ended`, … | — |
| `classes` (huella, existente) | `classes.view` | — | — |
| `workday.updated` | `workforce.view` | `clock_in`, `clock_out`, `incident`, `resolved` | uuid de la jornada |
| `staff.updated` | `workforce.view` | `created`, `updated`, `deactivated` | uuid de la identidad |
| `biometric.updated` | `biometrics.view` | `enrolled`, `revoked`, `code_issued` | uuid de la identidad |
| `device.updated` | `devices.view` | `registered`, `revoked`, `renamed`, `security_event` | uuid del dispositivo |

Carga (sin datos personales; el cliente vuelve a pedir lo que le toca ver):
```json
{ "id": 1301, "type": "workday.updated", "class_id": null, "session_date": "2026-10-10",
  "source": "kiosk", "reason": "clock_in", "subject": "<uuid>", "at": "…" }
```
`ready {cursor, resync}`, deduplicación por `id`, solapamiento y reconexión: idénticos
a los del canal de clases actual. Los eventos salen en la misma transacción que el
cambio (outbox `class_events`): no se anuncia nada que luego se revierta.

## 9. Cargos

| key | label | origen | jornada |
|---|---|---|---|
| `trainer_floor` | Entrenador de planta | rol de entrenador | sí |
| `trainer_functional` | Entrenador funcional | rol de entrenador | no (solo clases) |
| `receptionist` | Recepción | perfil de personal | sí |
| `administrative` | Administrativo | perfil de personal | sí |
| `maintenance` | Aseo y mantenimiento | perfil de personal | sí |

Una persona = una identidad. Sus cargos son la unión de sus roles de entrenador
activos y los de su perfil de personal activo.

## 10. Rostros que el modelo no separa: ambigüedad, PIN y excepción de enrolamiento

Caso 2026-10-26: dos entrenadores distintos a 0,91 (umbral 1,0). El modelo (MobileFaceNet
en la tablet) no los separa: el rostro solo no puede decidir entre ellos. Decisión del
propietario (2026-10-26): para quien tiene un parecido registrado, SIEMPRE rostro + PIN
personal; para el resto, rostro solo salvo que el intento sea ambiguo. El umbral global
(1,0) no cambia.

### 10.1 Regla del servidor (toda verificación facial)

Aplica en `kiosk/verify` (`workday` y `trainer_session`), en `trainer/classes/{id}/start|end`
con `embedding` y en el login facial público (apagado en producción).

1. Distancia a la plantilla propia ≤ 1,0; si no, 422 `face_no_match` (como siempre).
2. El intento es **ambiguo** si se cumple cualquiera:
   - `pair`: la persona está en un par de parecidos registrado (§10.5). Siempre.
   - `coincidence`: otra plantilla activa de otra persona (con o sin consentimiento: más
     conservador) queda a ≤ 1,0 de la captura: la captura «es» de dos personas.
   - `margin`: (otra plantilla más cercana) − (propia) < 0,20
     (`WORKFORCE_FACE_AMBIGUITY_MARGIN`; calibrado sobre la galería de producción: con
     0,20 ningún intento genuino simulado queda ambiguo, con 0,30 el 1,6 %).
3. Ambiguo → el rostro solo NO autoriza. La MISMA petición debe traer `pin` (6 dígitos)
   de esa persona:
   - sin `pin` → **422 `face_no_match`** (código existente: la app publicada lo entiende y
     en jornada ofrece el código de administrador) con el campo extra
     `"second_factor": { "required": true, "type": "pin", "status": "active | not_set | locked",
     "locked_until": "…" | null }`;
   - `pin` equivocado → 422 `pin_invalid` (sin los intentos que quedan: le dirían a quien
     prueba cuándo parar);
   - 5 fallos en 24 h → 429 `pin_locked` con `"second_factor": { "locked_until": "…" }`. Acertar
     NO borra los fallos (la ventana caduca sola) y los bloqueos escalan: 15 min → 1 h → 4 h →
     24 h; vuelven al primero tras 7 días sin bloqueo. Un administrador lo libera antes
     autorizando un PIN nuevo (§10.2). Cada fallo queda en el historial y avisa al CRM;
   - la persona no tiene PIN → 409 `pin_not_set`;
   - correcto → éxito con método `face_pin`.
4. Si llega `pin` sin hacer falta, se comprueba igual (un PIN equivocado nunca pasa).
5. Un intento ambiguo cuenta como intento de rostro (no limpia el contador); el éxito sí.
6. Traza `biometric.verify_ambiguous` con la distancia propia y el motivo (`pair`,
   `coincidence`, `margin`). Nunca con qué otra plantilla ni a qué distancia.

Método nuevo en todas partes (`verification.method`, `workday_events.method`,
`*_identity_method` de las sesiones de clase, `trainer.login`): `face_pin`.

Respaldo sin rostro: sin cambios. En jornada, `kiosk/verify-code` con el código de
administrador sigue valiendo solo (el administrador tiene a la persona delante). En clases
el código sigue apagado (`WORKFORCE_CLASS_FALLBACK_CODE=false`).

### 10.2 `POST kiosk/pin/setup` [firmada] — crear o cambiar el PIN

```json
{ "employee_ref": "…", "authorization_code": "48213907", "embedding": [192], "pin": "482913" }
```
- `authorization_code`: propósito `pin_setup`, emitido en el CRM (§10.4). Un uso, 30 min.
- Primero se comprueba que hay un código `pin_setup` vivo (sin gastarlo): sin él, el rechazo
  del código, y ni la fortaleza del PIN ni la cara se miran (la fortaleza consulta el
  documento de quien se le parece y delataría el parecido).
- `embedding`: la captura debe estar a ≤ 1,0 de la plantilla validada de la persona y
  ninguna otra plantilla puede estar más cerca (con el código de uno, el otro del par no le
  cambia el PIN). Sin el resto de la regla de ambigüedad: el código del administrador es el
  factor presencial.
- `pin`: exactamente 6 dígitos. 422 `pin_weak` si es un dígito repetido, una serie de paso
  constante (`123456`, `654321`, `135791`…), un patrón (`121212`, `112233`, `111222`,
  `123123`, capicúas como `123321`), un recorrido del teclado (`147258`, `159753`), algo con
  forma de fecha (DDMMAA, MMDDAA, AAMMDD, AAAAMM, MMAAAA), uno de los más comunes, o los
  6 primeros o últimos dígitos del documento de la persona o de quien se le parece.
- El código se consume SOLO cuando PIN y rostro pasan. Reemplaza el PIN anterior y
  pone a cero sus intentos.

→ 201 `{ "ok": true, "pin": { "status": "active", "set_at": "…" } }`
Errores: 422 `pin_weak`, 422 `face_no_match`, 409 `biometric_not_enrolled`, 422
`embedding_invalid`, los de código de §3.2 (`authorization_code_*`), 401 `employee_ref_invalid`.

El PIN se guarda como HMAC (APP_KEY) + bcrypt y nunca sale del servidor.

`POST kiosk/employees/identify` (§2.1) añade `employee.pin: { "status": "not_set | active |
locked | revoked" }` para que la tablet ofrezca «Crear mi PIN».

### 10.3 Clases

`trainer/classes/{id}/start|end` acepta `pin` junto a `embedding`, con la regla de §10.1.

### 10.4 CRM — `biometrics.view` / `biometrics.manage`

`GET admin/biometrics/identities/{id}` añade a `data`:
```json
"pin": { "status": "not_set | active | locked | revoked", "set_at": "…" | null, "locked_until": "…" | null },
"second_factor_always": true,
"lookalikes": [ { "identity": "<uuid>", "name": "…", "since": "…", "exception_expires_at": "…" | null } ]
```
`lookalikes` solo con `biometrics.manage`; con `biometrics.view` llega `[]` (el par existe:
`second_factor_always` lo dice, pero no con quién). Por lo mismo, sin `biometrics.manage` el
historial no incluye `biometric.lookalike_detected` ni `biometric.lookalike_exception_granted`:
se escriben en el mismo segundo en las dos personas y su hora delataría la pareja (y el motivo
de la excepción suele nombrarla).

`GET admin/trainers/{trainer}/audit` (metadata en crudo, permiso `trainers.view`) ya no
incluye los eventos `biometric.*` a quien no tiene `biometrics.view`.

`POST admin/biometrics/identities/{id}/pin-code` — `biometrics.manage`
`{ "reason": "…" }` → 201 `{ "ok": true, "code": "…", "expires_at": "…" }` (propósito `pin_setup`;
aparece en `pending_codes`).

`POST admin/biometrics/identities/{id}/pin/revoke` — `biometrics.manage`
`{ "reason": "motivo (5-500)" }` → 200 `{ "ok": true, "data": { "status": "revoked" } }`; 409
`pin_not_active`.

`POST admin/biometrics/identities/{id}/lookalike-exception` — `biometrics.manage`
```json
{ "other_identity": "<uuid>", "subject_verified_in_person": true,
  "other_verified_in_person": true, "reason": "10-500" }
```
→ 201 `{ "ok": true, "exception": { "expires_at": "…" } }`. Las dos confirmaciones deben ser
exactamente `true` (ni `"yes"` ni `1`; si no, 422). 409 `lookalike_not_registered` si esas dos personas no forman un par; 409
`lookalike_other_not_enrolled` si la otra persona no tiene plantilla validada. Una sola
excepción viva por par: emitir otra anula la anterior.

Historial (`history[].event`): `biometric.verify_ambiguous`, `biometric.pin_set`,
`biometric.pin_failed`, `biometric.pin_locked`, `biometric.pin_revoked`,
`biometric.lookalike_detected`, `biometric.lookalike_exception_granted`.

### 10.5 Pares de parecidos y excepción de enrolamiento

- Un par se registra solo, cuando un enrolamiento se rechaza porque el rostro coincide
  con la plantilla de otra persona (una fila por persona con la que coincide). Los
  rechazos ya diagnosticados se cargan al migrar. Se borra solo cuando ninguna de las dos
  personas tiene perfil laboral activo (`workforce:maintenance`, cada hora).
- Excepción (§10.4): 30 min, un solo uso, solo para el par indicado. En el enrolamiento
  (§5.2) la comprobación 1:N ignora ÚNICAMENTE la plantilla de la otra persona del par, y
  solo si la distancia es ≥ 0,70 (`WORKFORCE_FACE_LOOKALIKE_EXCEPTION_MIN_DISTANCE`: más
  cerca es la misma cara, no un parecido; valor de plantilla a plantilla aún sin medir con
  datos reales). Cualquier otra coincidencia rechaza como siempre.
  Se consume al completar el enrolamiento.
- La excepción NUNCA interviene al verificar (§10.1): después del enrolamiento las dos
  personas quedan en el par y necesitan rostro + PIN siempre.
