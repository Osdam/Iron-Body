# Enmienda 22 (24-11-2026, por decisión expresa del propietario): la importación del …5483 en ElevenLabs con el Auth Token principal

**Qué modifica.** El contrato H8 tal como está en `main` (`ULTRON_STUDIO_H8_CONTRACT.md`, enmienda 20, condición de
E20-1 «importación de ElevenLabs con una API key SK…, nunca el Auth Token (A-1)») y el runbook de la primera llamada de
`main` (`ops/RUNBOOK_PRIMERA_LLAMADA.md`, 538 líneas: pasos 4, 5a a 5c, 7 y R2, los avisos de la sección B y el texto de
A3). En `main`, la última enmienda del contrato es la 21 (planes a cuatro ojos); por eso esta es la 22. Solo vale con la
A0 fechada el 24-11-2026 o después que la cita (`AUT-VOZ-0`).

**Por qué.** ElevenLabs no importó el caller ID con una clave restringida: Twilio respondió HTTP 401 «no requested
permission». Para importar con clave, ElevenLabs exige además el Auth Token de la cuenta («required for API Key imports to
validate inbound webhook signatures»). El 24-11 el propietario importó el …5483 con el Account SID y el Auth Token
principal y asumió el riesgo. La revisión de security del 24-11 dio **apto con condiciones**: son las de esta enmienda.
Hechos, comprobaciones y salidas: `ops/evidencia-h9/2026-11-23/21-primera-llamada-pasos-y-autorizaciones.md`.

| Id | Qué cambia | Regla nueva |
|---|---|---|
| E22-1 | La credencial de la importación. Sustituye la condición A-1 de E20-1, el paso 5c y su «PARAR» | La importación vigente es la del 24-11 (`phnum_7001m8…`), hecha con el Account SID y el Auth Token principal: un solo número, solo saliente, sin agente (comprobado desde el servidor). Es una excepción con salida (E22-6), no la regla |
| E22-2 | La clave de Laravel (paso 4) | Restringida y con solo cuatro permisos: `voice/calls/list`, `voice/calls/update`, `voice/outgoing-caller-ids/list` y `phone-numbers/active-numbers/list`. **Sin** `iam/accounts/read`, porque la ficha de la cuenta devuelve el `auth_token`. Tampoco lleva `calls/read`, uso, mensajería, Verify ni `calls/create`. Se carga solo con `fase 2 secreto --terminal`, nunca con un fichero, y `TWILIO_VOICE_SIGNING_TOKEN` queda vacío |
| E22-3 | La clave E (paso 5a) | Revocada. En la cuenta principal no queda ninguna clave de voz aparte de la de E22-2. En ElevenLabs se borran los dos secretos huérfanos del intento fallido: la segunda copia del Auth Token y el secreto de la clave E |
| E22-4 | Antes del paso 6 | Auditoría de las consolas. En Twilio, los eventos de la cuenta de los últimos 30 días, lo que guarda la versión base: claves, token secundario, subcuentas, permisos por país y Verify. En ElevenLabs, los miembros con verificación en dos pasos, sus claves API y las llamadas del número. Se miran los 30 días porque la importación antigua ya existía el 03-11: la llamada manual de ese día salió por ella. Lo que no se explique, se para |
| E22-5 | La comprobación de Twilio (paso 7) | `bash /root/h8-twilio-check.sh --dias=17`. Además del «APTA · cuenta principal», cada llamada de la ventana con el número se explica una por una: no hay ninguna fila propia, así que toda llamada con el …5483 es ajena. La confirmación escrita del propietario dice cómo se importó (E22-1), no que se hizo con la clave E |
| E22-6 | La rotación del token maestro (R2) | Rotarlo deja al número importado sin poder llamar hasta reimportarlo, y reimportar entrega a ElevenLabs el token nuevo: la frase «la voz no usa ese token» de R2 ya no es cierta. R2 se hace al pasar la voz a una subcuenta, que E20-1 ya admite y no requiere desarrollo, después del 27-11-2026. Antes, solo ante un incidente |
| E22-7 | Detección | El monitor de voz queda encendido desde el paso 8. Una persona nombrada en A0 atiende los incidentes `unknown_provider_call`: colgar desde la consola de Twilio, `salientes off`, borrar la importación y valorar R2 |
| E22-8 | Antes de A1 | Comprobar en el editor de herramientas de ElevenLabs, sin guardar nada, si el secreto de Twilio aparece entre los seleccionables. Si aparece, cualquiera con permiso para editar agentes o herramientas podría enviarlo a una URL propia; el propietario decide antes de A1 |
| E22-9 | A3 | Cláusula del origen: «…importado en ElevenLabs como solo saliente y sin agente (`phnum_…` vigente ese día) con el Account SID y el Auth Token principal (riesgo aceptado en A0)…» |

**Riesgos que asume el propietario, además de los de E20-1.** Quien tenga ese token puede:
- dejar sin inicio de sesión la app y el CRM: vaciar el saldo, borrar el servicio de Verify o promocionar un token secundario;
- ver los teléfonos de los socios en los registros de Twilio;
- crear claves o subcuentas que sobreviven a una rotación;
- abrir países caros.

ElevenLabs lo guarda como secreto de su espacio de trabajo, del mismo tipo que los secretos que usan nuestras
herramientas.

**Lo que no cambia.** Laravel no usa ese token para la voz. Las llamadas siguen cerradas en el código hasta A1. El
nivel 3 de la vuelta atrás sigue sin ser «suspender la cuenta», porque tumbaría el OTP.

## Añadido del 24-11-2026: una condición más y el estado de todas

| Id | Qué | Regla |
|---|---|---|
| E22-10 | Lo creado o cambiado en la cuenta desde el 09-11 | Antes de A0 se explica cada evento del registro de auditoría de Twilio (Monitor → Insights → Audit → Audit Events Log) que no venga de la consola del propietario, con su tipo de actor (`user`, `account` o `twilio-admin`), su origen y su IP. En particular: `copilot-application.created` (casi seguro, un Messaging Service; nada nuestro usa Messaging Services) y `account.updated` (qué campo cambió). Un recurso creado por la API con la credencial maestra que no usen ni Verify ni el inicio de sesión se borra, con la autorización del propietario |

| Condición | Estado | Cómo consta |
|---|---|---|
| E22-2 · clave de Laravel con cuatro permisos | **Hecho** (24-11, ~05:30 UTC): `ironbody-voz-laravel` con los cuatro permisos, tecleada por el propietario en su terminal. El paso 7 confirma que no puede leer mensajes ni la ficha de la cuenta (401) | Propietario y [C] paso 7 |
| E22-3 · clave E y secretos huérfanos | **Hecho.** La lista de API Keys de Twilio está vacía. En ElevenLabs quedan tres secretos: el del número, el de las herramientas y el de los agentes | Propietario y [C] lectura del servidor del 24-11, 04:40 UTC |
| E22-4 · auditoría de las consolas | Hecho en parte: verificación en dos pasos en Twilio (SMS a la línea …6026) y en ElevenLabs; un administrador y ninguna invitación; una clave API («Ultron Studio»); ninguna cuenta de servicio; Verify «IRONBODY» con canal SMS y Fraud Guard en «protegido»; sin token secundario ni subcuentas; ninguna llamada del 09 al 23-11. **Falta E22-10** | Propietario, 24-11 |
| Avisos de gasto | **Hecho.** Cinco avisos: los cuatro del 13-09 y uno nuevo de 1 USD al día en llamadas, por correo | Propietario, 24-11 |
| E22-5 · paso 7 con `--dias=17` | **Hecho**: «APTA · cuenta principal», con 0 llamadas en la cuenta desde el 07-11 y ninguna que explicar | [C] 24-11, 05:39 UTC |
| E22-7 · responsable de los incidentes | **El propietario**: alertas de seguridad, de gasto y de llamadas | Su mensaje del 24-11 |
| E22-8 · el secreto de Twilio en las herramientas | Pendiente, antes de A1. Pesa menos: un solo administrador con verificación en dos pasos y una sola clave API, la del servidor, que ya tiene el token | — |
| E22-10 · eventos sin explicar | **Cerrado en cuanto a quién.** Los tres eventos ajenos al propietario los hizo Twilio (abajo); ninguno tiene el actor `account`, el de una petición por la API con la credencial de la cuenta. Queda abierta la causa de la suspensión: E22-11 | Propietario, 24-11, en la consola; [C] lectura de la base del 24-11 |
| E22-11 · la suspensión del 06-11 | **Declarada por el responsable el 24-11: falta de saldo, y la cuenta reactivada tras recargarla.** Encaja con lo que documenta Twilio y con la pauta del 06-11, pero no hay documento de Twilio. **CERRADA por la excepción EX-E22-11**, firmada por el propietario el 24-11-2026 junto con la AUT-VOZ-3, sin prueba documental de Twilio: ver «Añadido del 24-11-2026 (4)» y la evidencia `ops/evidencia-h9/2026-11-24/09-…` | Propietario, 24-11 |

## Añadido del 24-11-2026 (2): los eventos de Twilio y la condición E22-11

**Hechos confirmados:**
- **06-11-2026:** la cuenta pasó de `active` a `suspended` a las 15:35:44 y volvió a `active` a las 15:40:49, 5 min 5 s
  después. Los dos cambios tienen actor «Twilio Administrator» y origen `twilio`, según lo leyó el propietario. Hoy la
  cuenta está activa.
  - [C] En nuestra base, ese día no falló ningún envío de código de inicio de sesión. Se miraron las dos lecturas de la
    hora (UTC, y Bogotá, que es 20:35 UTC). El único envío cercano salió bien, entre las 20:30 y las 20:35 UTC.
  - En todo noviembre solo falló un envío, el 04-11.
- **11-11-2026:** en Verify se activó «AU-Fraud Monitoring», con actor «Twilio Administrator» y origen `twilio`. Desde
  entonces no ha fallado ningún envío.
- **23-11-2026:** `copilot-application.created` para «Default Messaging Service for Conversations», con actor
  desconocido, origen `twilio` y la descripción «Messaging service has been modified in messaging-service-configuration».
  El servicio existe y tiene 0 remitentes. No hay ninguna compra de números.

**Causas todavía desconocidas:**
- **Por qué Twilio suspendió la cuenta esos cinco minutos.** Puede ser una revisión automática de fraude, un control de
  facturación o de verificación, o una revisión de cumplimiento [H]. Fue tres días después de la llamada manual del
  03-11, la primera llamada de voz de la cuenta, hecha desde ElevenLabs. La coincidencia no prueba nada.
- **Qué hizo que Twilio creara el servicio de mensajería por defecto el 23-11.** Twilio documenta que crea servicios de
  mensajería por defecto por su cuenta [L]; el nombre exacto «for Conversations» no aparece en su documentación. Puede
  ser un efecto de la navegación por la consola o de la importación de esa noche [H]. Sin remitentes no puede enviar
  nada: se deja como está y se vigila.
- **Qué es exactamente «AU-Fraud Monitoring».** Es un ajuste protector de Twilio; no se conoce el nombre completo.

| Id | Qué | Regla |
|---|---|---|
| E22-11 | La suspensión del 06-11 | **Antes de A3, la primera llamada,** el propietario busca en el correo de la cuenta un aviso de Twilio de ese día. Si no explica la causa, abre un caso con el soporte de Twilio y pregunta tres cosas: el motivo, si hay alguna revisión abierta en la cuenta y si son aceptables las salientes de voz a móviles colombianos con un caller ID verificado a través de ElevenLabs. Si la causa fue un control de fraude de voz, la primera llamada se replantea. Una suspensión tumba también los SMS del inicio de sesión. No bloquea A0: A0 no genera tráfico de voz en Twilio, solo lecturas con la clave de Laravel, y suma la detección del monitor |

## A0 cumplida (24-11-2026, 06:02 UTC)

A0 (`AUT-VOZ-0`, firmada por el propietario el 24-11) quedó ejecutada sin desvíos. El servidor admite la identidad
compartida («ADMITIDA por el servidor»): `number.check=verified` y `sharedWithMessaging` con declarada y admitida.
Salientes y entrantes siguen apagadas, la constante de llamadas sigue cerrada, el monitor de voz está encendido, hay
0 llamadas en la cuenta y 0 incidentes nuevos. Evidencia: `ops/evidencia-h9/2026-11-24/01-a0-voz-piezas-cargadas-e-identidad-admitida.txt`.

Pendiente antes de A1: la unidad 7 desplegada, que exige PT-17 y su autorización; E22-8; y la autorización `AUT-VOZ-1`.
Antes de A3: E22-11.

## Añadido del 24-11-2026 (3): E22-11, la explicación del propietario

*(Desde la última línea de estado, A1 y A2 están cumplidas por la ruta (b), sin la unidad 7: evidencias
`ops/evidencia-h9/2026-11-24/05-…` y `06-…`.)*

**Lo que dice el propietario [P], 24-11:**
- La cuenta principal de Twilio está ACTIVA y tiene saldo disponible.
- La suspensión del 06-11 se debió a falta de saldo.

**Lo que dicen nuestros registros:**
- [P] Lo que leyó el propietario en la consola: los dos cambios de estado los hizo el sistema de Twilio («Twilio
  Administrator», origen `twilio`, ninguno con el actor `account`). Se suspendió a las 15:35:44 y se reactivó solo 5 min
  5 s después.
- [C] El 06-11 no falló ningún envío de código de inicio de sesión, y ninguno cayó dentro de la ventana, se lea la hora
  en UTC o en Bogotá.
- [C] `laravel.log` conserva 2 882 líneas del 06-11, y ninguna nombra a Twilio.
- [C] Las 7 entradas de noviembre en el punto de aviso de uso de Twilio son peticiones con la firma inválida, entre
  ellas las comprobaciones de nuestros despliegues (la del 24-11 a las 15:15:46 es el paso 9 de la 4a). Twilio no ha
  enviado ningún aviso de uso.
- [C] Nuestro sistema no guarda el saldo de Twilio en ningún sitio.
- Desde el 06-11 la cuenta no ha vuelto a suspenderse.

**Veredicto del lead:** la explicación es **compatible** con todo lo registrado y nada la contradice. La pauta encaja con
una suspensión automática que Twilio levanta en cuanto entra saldo: la aplica y la quita su propio sistema y dura 5
minutos [H]. Pero **nuestros datos no pueden acreditar la causa**, porque no registran el saldo.

**Lo que la acredita** es un registro de Twilio, que es una lectura y no una configuración:
- en Billing, un pago o una recarga del 06-11 hacia las 15:40;
- o el correo de Twilio de ese día.

Con cualquiera de los dos, E22-11 queda **cerrada**. Hasta entonces es condición antes de A3, y no bloquea los pasos del
CRM ni el laboratorio.

**Riesgo operativo que deja la explicación:** si el saldo se agota otra vez, Twilio suspende la cuenta entera, y con ella
caen los SMS del inicio de sesión y la voz. Las cinco alertas de consumo del 24-11 avisan del gasto, no del saldo. La
recarga automática, o un aviso de saldo bajo en Billing, es decisión del propietario.

## Añadido del 24-11-2026 (4): E22-11, la declaración del responsable y la excepción

**La declaración [P].** El propietario, responsable de la cuenta (E22-7), escribió el 24-11 (el texto completo se guarda
fuera del repositorio): «confirmo como responsable de la cuenta que la suspensión de Twilio se debió a falta de saldo y
que la cuenta volvió a estar activa después de recargarla». Añadió que la documentación oficial de Twilio confirma que
ese comportamiento es normal en las cuentas prepago, y pidió que, si el runbook exige un comprobante más, se le presente
una excepción formal **sin declarar una prueba documental que no existe**.

**La evidencia técnica, ya registrada** («Añadido (3)»):
- [P] Twilio suspendió la cuenta y la reactivó él mismo («Twilio Administrator», origen `twilio`, ninguno con el actor
  `account`), en 5 min 5 s, de las 15:35:44 a las 15:40:49.
- [C] Ese día no falló ningún envío de código, y ninguno cayó dentro de esa ventana.
- [C] No hay registros de Twilio en nuestro sistema el 06-11.
- [C] Nuestro sistema no guarda el saldo.
- Desde entonces no ha habido otra suspensión.

**Lo que dice Twilio [L].** Esto viene de las páginas oficiales que da el buscador; el artículo completo no se pudo abrir
(responde 403):
- Una cuenta prepago se suspende cuando el saldo llega a cero o queda negativo: «Understanding Account Suspension When
  Twilio Balance Reaches Zero» (`support.twilio.com`, artículo 223183248).
- Tras añadir fondos, la reactivación tarda de 5 a 10 minutos: «How to Manually Add Funds and Refill Your Twilio Project
  Balance» (`help.twilio.com`, artículo 360015760053).
- Una suspensión por fraude o por política se reactiva a través del soporte, no recargando.

La pauta del 06-11 (5 min 5 s, aplicada y levantada por el sistema de Twilio) encaja con la del saldo agotado y recargado.
No encaja con una revisión de fraude, que habría exigido un caso con el soporte [H].

**Lo que E22-11 pedía y NO hay.** No se ha aportado ninguno de los tres documentos de Twilio:
- el correo del 06-11;
- el registro del pago o de la recarga de ese día;
- una respuesta del soporte.

La declaración del responsable **no es una prueba documental**, y aquí no se presenta como tal.

**Estado:** E22-11 **CERRADA por la excepción EX-E22-11**, firmada por el propietario el 24-11-2026 junto con la AUT-VOZ-3.
La firma llegó a las 17:00 UTC; sus términos están en `ops/evidencia-h9/2026-11-24/09-a3-firmas-ex-e22-11-y-aut-voz-3.md`.
El texto firmado:

> «EX-E22-11 · Excepción a la condición E22-11 de la Enmienda 22. Como responsable de la cuenta (E22-7), declaro que la
> suspensión de la cuenta principal de Twilio del 06-11-2026 (de 15:35:44 a 15:40:49) se debió a falta de saldo y que
> la cuenta volvió a estar activa después de recargarla.
>
> No aporto el correo de Twilio de ese día, ni el registro del pago, ni una respuesta del soporte, que es lo que pide
> E22-11. Mi declaración no es una prueba documental.
>
> Cierro E22-11 por excepción, con esta declaración y con la evidencia técnica registrada:
> - el propio sistema de Twilio suspendió y reactivó la cuenta en 5 min 5 s, como documenta Twilio para un saldo agotado
>   y recargado;
> - ese día no falló ningún envío de código de inicio de sesión;
> - la cuenta no ha vuelto a suspenderse.
>
> Acepto el riesgo residual: si la causa no hubiera sido el saldo, la primera llamada podría provocar otra suspensión,
> que tumbaría también los SMS del inicio de sesión. Para limitarlo:
> - confirmo el saldo justo antes de llamar;
> - se hace una sola llamada corta a mi canario …6026;
> - después de colgar se vigilan el estado de la cuenta de Twilio y los envíos de códigos.
>
> Si la cuenta se suspende, se apagan las salientes y abro de inmediato un caso con el soporte de Twilio. Firma y
> fecha: ____»
