# Primera llamada saliente de Sofía · pasos concretos y autorizaciones A0–A3

**Fecha:** 23-11-2026. **Autor:** lead. Es un resumen operativo de la guía vigente,
`ops/RUNBOOK_PRIMERA_LLAMADA.md` tal como entró en `main` con la unidad 6 (`1a64ed08`, 538 líneas; enmienda 20 y PT-04).
Si algo de aquí no cuadra con la guía, manda la guía. **Nada de esto se ha ejecutado.** Hoy no se hace ninguna llamada.

**Corrección del lead (23-11):** en el seguimiento de la unidad 6 escribí que hacía falta crear una subcuenta «Voz» y
verificar un número que no fuera el de WhatsApp. Eso era de la versión anterior de la guía (la de la rama de
documentación, 430 líneas). La vigente recoge la decisión del propietario del 22-11 (matriz §9): **el origen es el número
empresarial …5483, en la cuenta principal de Twilio, sin subcuenta y sin comprar números.**

## Quién hace cada cosa

| Sigla | Quién |
|---|---|
| **P** | El propietario: consolas de Twilio y de ElevenLabs, y el CRM |
| **L** | El lead, en el servidor |
| **B** | Una segunda persona real con cuenta propia en el CRM. No puede ser P ni la cuenta técnica |

Ningún secreto ni teléfono completo pasa por el chat. Las claves las escribe P, nunca L.

## Dónde estamos

| Requisito | Estado |
|---|---|
| El código de la voz y de la telefonía (el «paso −1» de la guía) | **Hecho el 23-11**: es la unidad 6, desplegada y verificada |
| Llamadas | Cerradas en el código; salientes y entrantes apagadas; cupo 0 y presupuesto 0 |
| Twilio Voice | Sin configurar: ni clave de voz, ni cuenta, ni origen, ni número importado |
| ElevenLabs | Encendido; 2 perfiles de voz aprobados; ninguna publicación de la voz |
| Mandos de la voz en el servidor | Los del 11-11. Los actualizados se instalan con A0 |

## El orden, de principio a fin

| # | Quién | Qué | Autorización |
|---|---|---|---|
| 1 | P | Twilio (cuenta principal): mirar el saldo. Recomendado no seguir con menos de US$ 10: es el mismo saldo que paga los SMS de inicio de sesión. **No** crear subcuenta | — |
| 2 | P | Twilio → Phone Numbers → Verified Caller IDs: confirmar que el **…5483** sigue «verified». No se vuelve a verificar, ni se compra, porta o traslada | — |
| 3 | P | Twilio → Voice → Settings → Geo permissions: llamadas salientes de voz **solo a Colombia**. Anotar la lista de antes. Los permisos de mensajería no se tocan | — |
| 4 | P | Twilio → API keys & tokens → Create API key: **clave L**, tipo Restricted, nombre `ironbody-voz-laravel`, solo voz (llamadas: listar, leer y actualizar; números y caller IDs: listar; uso: leer). Nada de mensajería, de Verify ni de crear llamadas. Twilio enseña el secreto una sola vez: dejar la ventana abierta hasta el paso 8 | — |
| 5 | P | Twilio → Create API key: **clave E**, Restricted, nombre `ironbody-voz-elevenlabs`, con lo que exija la importación de un caller ID (por confirmar en la consola). Nunca mensajería. Solo se escribe en el formulario de ElevenLabs | — |
| 6 | P (L mira antes el estado) | ElevenLabs → Phone numbers: comprobar que la importación **antigua** del …5483 no tiene agente y **borrarla** (se hizo con la credencial maestra de la cuenta) | — |
| 7 | P | ElevenLabs → Import from Twilio: el **…5483**, etiqueta «Iron Body · voz (solo saliente)», con la **clave E** (nunca el Auth Token) y **sin asignar agente**. Tiene que quedar como «Outbound Only». Anotar el identificador `phnum_…` nuevo (no es secreto). Si ElevenLabs no deja importar con una API key: **parar** | — |
| 8 | L, y P para la clave | Instalar los mandos actualizados. P pega la clave L **en su propia terminal**, sin eco (`ssh -t ironbody-vps 'bash /root/h8-voice-scope.sh fase 2 secreto --terminal'`; no funciona desde la herramienta de un agente). L carga lo que no es secreto, declara la identidad compartida citando A0 y pone el …5483 como origen. B reconoce la configuración en el CRM | **A0** |
| 9 | L | `h8-twilio-check.sh`: tiene que dar «APTA · cuenta principal». Encender el monitor y esperar la pasada horaria: «ADMITIDA por el servidor» | A0 |
| 10 | L | El commit de una sola línea que abre las llamadas en el código, su despliegue y las pruebas de la apertura. **No hace ninguna llamada** | **A1** (`AUT-VOZ-1`) |
| 11 | L | Encender las salientes solo en canario: 1 llamada al día y US$ 2,00 de presupuesto. B reconoce la configuración | **A2** (`AUT-VOZ-2`) |
| 12 | B | Veredicto «aprobado» del laboratorio hablado sobre la misma compilación que se va a publicar. B no puede ser quien abrió la sesión ni quien creó la versión. Lee lo que Sofía dirá de los planes. **Consume API del laboratorio hablado** | — |
| 13 | Quien no creó la versión ni el perfil, ni escribió o puso a la venta ningún plan | Publicar la voz en canario, de 7:00 a 19:00. Antes de la primera publicación: comprobar en la auditoría que quien publica no cambió nombres ni beneficios de los planes | — |
| 14 | P y B | CRM → Integraciones → Canarios, canal voz: P registra su teléfono **…6026** con su consentimiento; B lo autoriza y lo activa. Tiene que haber **un solo** canario de voz activo | — |
| 15 | Una persona con la llave de llamar | La llamada, desde el CRM, al canario. Justo antes: día y hora legales, saldo, identidad admitida hace menos de 2 h, recepción avisada, y nadie edita planes desde el veredicto hasta colgar | **A3** (`AUT-VOZ-3`) |
| 16 | L | Apagar las salientes al terminar. Comprobar que la conciliación **ve** la llamada y su coste | — |

Aparte, con **su propia autorización** (no la cubre ninguna de A0–A3): **rotar el Auth Token maestro de Twilio**, porque
estuvo en ElevenLabs con la importación antigua y es el del inicio de sesión. Va antes del paso 8 o después de la
llamada, nunca entre el 10 y el 15.

## Los textos de las autorizaciones (literales de la guía)

Cada una se da por escrito **antes** del paso que la usa, con firma y fecha. Una A0 anterior al 22-11 no vale.

**A0 · pasos 8 y 9.** «Autorizo instalar en `/root` los mandos actualizados de la voz (`h8-voice-scope.sh`,
`h8-twilio-check.sh`, `el-verificar.sh` y `h7-monitor-scope.sh`, huellas del paso 0 de este runbook). Autorizo también
cargar en producción las piezas de Twilio de la voz con `h8-voice-scope.sh fase 2`: la key restringida de la cuenta
principal (tecleada en la terminal, sin eco), la cuenta, el número empresarial …5483 como origen de las salientes
(identificador de llamada verificado, solo saliente, sin agente), el `phnum_…` de su importación nueva y la declaración
de que el número es solo saliente, y declarar la identidad compartida con WhatsApp (`numero-compartido on`). Esto incluye
apagar y volver a encender el monitor de voz alrededor de esa carga. Firma y fecha: ____»

**A1 · paso 10 · `AUT-VOZ-1`.** «Autorizo abrir en el código las llamadas de voz: un commit cuyo asunto empieza por
`voice(calls-open):` y que cambia una sola línea, `public const CALLS_ENABLED_IN_CODE = false;` → `true;` en
`app/Services/Voice/VoiceCallPolicy.php`. Autorizo su despliegue con `deploy-h8-backend-fase1.sh --fase=4a
--autorizacion=AUT-VOZ-1`. Autorizo, después de ese despliegue, el commit de pruebas que acompaña la apertura (C-4 del
informe de devops), sin relajar ninguna guarda. Abrir la constante no hace ninguna llamada: las banderas, el cupo, el
presupuesto, la publicación y el canario siguen cerrando. Firma y fecha: ____»

**A2 · paso 11 · `AUT-VOZ-2`.** «Autorizo `bash /root/h8-voice-scope.sh salientes on --cupo=1 --presupuesto=2.00`: solo
alcance canario, como mucho 1 llamada al día y US$ 2,00 de presupuesto diario. La puerta reserva por llamada 0,9605 US$ a
un móvil colombiano y 1,1220 US$ a cualquier otro destino. La vuelta atrás es `salientes off`. Firma y fecha: ____»

**A3 · paso 15 · `AUT-VOZ-3`.** Autoriza **una** llamada de prueba, con estas condiciones (se rellenan los huecos al
darla):
- **Origen:** el …5483, identificador verificado en la cuenta principal, importado en ElevenLabs solo saliente y sin
  agente, con la identidad compartida admitida por el servidor. Twilio no garantiza en Colombia que el teléfono vea ese
  número.
- **Destino:** el teléfono del propietario registrado como canario de voz (…6026), activado por otra persona. Ningún otro.
- **Agente:** el publicado en canario, con su versión, su perfil «Sofia Medellin» y el veredicto «aprobado» de quien lo dio.
- **Cuándo:** fecha y franja. Horario legal: lunes a viernes de 7:00 a 19:00 y sábados de 8:00 a 15:00; nunca domingos
  ni festivos (los próximos: 08-12, 25-12 y 01-01-2027).
- **Si no contesta, ese día ya no se repite** (una llamada al día y dos en siete días por número).
- **Duración máxima:** 300 s, 30 s de timbre; si contesta un buzón, cuelga. Sin grabación.
- **Cupo:** 1 llamada al día. **Presupuesto del día:** US$ 2,00. **Coste real esperado:** unos US$ 0,12 por minuto.
- **Cómo se corta:** cuelga el propietario; o «Colgar» en el CRM; o la orden de corte en el servidor; y después se
  apagan las salientes.

## Lo que hay que tener en cuenta antes de empezar

- **La unidad 7 va antes de A1.** El guion de despliegue por lotes se niega con las llamadas abiertas en el código. Los
  pasos 1 a 9 no abren nada y se pueden hacer antes.
- **El paso 12 consume API del laboratorio hablado** (tope de US$ 1,00 por sesión y US$ 3,00 al día). No se hace hoy.
- **Lo que el propietario asume con el …5483 como origen** (guía, avisos): quien devuelva la llamada llama a la línea del
  gimnasio y lo atiende recepción, no Sofía; recepción tiene que saberlo antes. Twilio no garantiza que el destino vea
  ese número. Con la cuenta principal, una llamada de prueba hecha desde la consola de Twilio o de ElevenLabs echa el
  freno de la voz en la siguiente conciliación.
- **Qué NO hacer en las consolas:** comprar, portar o trasladar el …5483; crear una subcuenta; tocar Messaging, los
  remitentes de WhatsApp o Verify; usar el Account SID + Auth Token para la voz; en ElevenLabs, asignar un agente al
  número, importarlo con entrantes, probar o duplicar el agente publicado, o tocar el webhook de la post-llamada.
- **Con una sola persona como canario**, las tres llamadas de evidencia no caben en una semana: la tercera va al octavo
  día de la primera.
- **Las entrantes siguen sin resolver** y apagadas (apartado F de la guía): es una decisión aparte.

## Hallazgos del lead, sin resolver [C, solo lectura, 23-11 22:45 UTC]

- En el servidor no existe `/root/smoke-run-h8.sh`, que la guía usa justo después de publicar (sí hay una carpeta
  `smoke-p-h8`; en el repositorio el guion es `c738f96b…`). A0 nombra cuatro mandos y no ese: antes de publicar hay que
  decidir si se instala, y con qué autorización, o si esa comprobación se hace de otro modo.
- Los cuatro mandos instalados son los del 11-11 (`d8a18960…`, `e06a9e71…`, `7cc6100f…`, `c70537b7…`); los del commit
  desplegado son `15135fba…`, `db842269…`, `cd7a5a7a…` y `be6c3c47…`. Los instala el paso 8, con A0.
- El desplegador de la apertura (`deploy-h8-backend-fase1.sh`, `e5a58eec…`) y el mando de rotar el token
  (`h8-otp-token-rotate.sh`, `53e7baf4…`) instalados **coinciden** con los del repositorio.

## Avance de los pasos de consola

| Paso | Estado | Lo que confirmó el propietario |
| --- | --- | --- |
| 1 · Saldo | Hecho (23-11, por la noche) | Cuenta principal, activa. Saldo US$ 15,55, por encima del mínimo recomendado de US$ 10 |
| 2 · Verified Caller IDs | Hecho (23-11, por la noche) | Aparecen el número empresarial …5483 y el número de prueba …6026 |
| 3 · Permisos de voz por país | Hecho sin cambios (24-11, 02:30 UTC) | Colombia de bajo riesgo encendido, alto riesgo apagado y el resto de países apagados; el …6026, «Calling is enabled to this number». Saldo US$ 15,44 |
| 5 · ElevenLabs, solo mirar | Hecho (24-11) | El …5483 importado como «ULTRON Voice - Iron Body Neiva», sin agente; en el selector, una credencial guardada `AC…` (la maestra) |
| 5a · Clave restringida para ElevenLabs | Creada en la cuenta principal; sin usar | — |
| 5c · Importar con esa clave | **Detenido**: ElevenLabs pide además el Auth Token de la cuenta (abajo) | No importó nada |
| 4 · Clave del servidor | Pendiente de la decisión de abajo | — |

Comprobado por el lead en el código (23-11): el inicio de sesión envía el código **solo por SMS** (`TwilioVerifyService`,
canal `sms`), así que los permisos de voz por país no lo afectan. Los de mensajería no se tocan en ningún paso.

## La importación en ElevenLabs exige el Auth Token de la cuenta (24-11, 03:00 UTC)

**Qué pasó.** El propietario creó la clave restringida para ElevenLabs en la cuenta principal y, al importar el …5483
con ella, el formulario de ElevenLabs pidió además el Auth Token de la cuenta de Twilio. No importó nada.

**Comprobado [L] en la documentación oficial:**
- ElevenLabs, API de importación: `account_auth_token`, «Twilio Account Auth Token, required for API Key imports to
  validate inbound webhook signatures». Con un SID `AC…`, el propio `token` es el Auth Token.
- Twilio firma sus webhooks, por defecto, con el Auth Token de la cuenta. Una clave API no sirve para validarlos.
- Twilio, subcuentas: «You can't use a subaccount's credentials to access resources in your main Twilio account or any
  other subaccounts» y «Main account API Keys are only available to access main account resources».

**Conclusión.** En la cuenta principal, cualquier importación nativa entrega el Auth Token maestro. Es el mismo token del
inicio de sesión (Verify) y el que firma los avisos de gasto que acepta `TwilioUsageTriggerController`. La clave
restringida no lo limita. La comprobación de la cuenta principal (`h8-twilio-check.sh`, E20-1) lo prohíbe expresamente:
«NUNCA con el Account SID + Auth Token». **El camino de la enmienda 20 queda detenido en el paso 5.**

**Comprobado [C] en solo lectura:** n8n no tiene credenciales de Twilio; WhatsApp, Wompi, Factus y Firebase no usan
Twilio. ElevenLabs ya guarda hoy la credencial maestra de la importación antigua (el SID `AC…` del selector).

**Alternativas, para la decisión del propietario:**
- Subcuenta «Voz», sin compras. Recomendada: es el diseño original (D8-4 y D8-5), que el código y los controles ya admiten.
- Llamadas reales aplazadas: Sofía se enseña en el laboratorio hablado.
- Importar por la API sin el Auth Token: no está documentado. Descartada.
- «Register call»: exige desarrollo nuevo. Después del 27.

En cualquier caso: borrar la clave de la cuenta principal, que nadie usa, y rotar después el Auth Token maestro (R2), con
su propia autorización.

## El propietario sigue con la cuenta principal; la importación da 401 (24-11, madrugada)

**Decisión del propietario [L]:** completar la importación en la cuenta principal con la clave restringida y el Auth
Token principal («Dame una corrección mínima, demostrable y segura para completar la importación con la cuenta
principal»). Cambia una condición de E20-1 («NUNCA con el Account SID + Auth Token»): ElevenLabs tendrá el token maestro.
Desde entonces, rotarlo (R2) obliga a ponerlo de nuevo en ElevenLabs. Va escrito en A0.

**Qué pasó:** con los 10 permisos de la tabla y los SMS entrantes apagados, Twilio respondió HTTP 401, código 8011,
«no requested permission». Ni importación ni llamadas.

**Comprobado [L]:** es el fallo de una clave restringida a la que le falta un permiso: el error 70051 de Twilio dice
«the key may be missing a permission to access the resource», y otro proyecto midió exactamente 401 con «no requested
permission». El código 8011 no figura en la documentación pública de Twilio. ElevenLabs no publica qué endpoints llama
al importar. Lo documentado (buscar el número como comprado y como caller ID, y la cuenta) lo cubren los 10 permisos:
la llamada que falla es otra.

**Cómo se sabe cuál [L]:** Twilio guarda los errores de las peticiones a su API como alertas, con `request_url` y
`request_method`, durante 30 días. Se ven en la consola, en Monitor → Debugger (en la consola antigua, Monitor → Logs →
Errors → Error logs). La entrada de la hora de la importación dice qué URL y qué método se negaron. Tabla oficial de
permisos por endpoint, para traducirla: `ops/comprobacion-produccion/voz/permisos-twilio-claves-restringidas.txt`.

**Corrección mínima:** añadir solo el permiso de esa URL, si es de lectura de voz, números o cuenta. Si es de
mensajería, de cambios en números o en claves, o de un recurso sin permiso restringido, no se añade nada y se decide
aparte. Cada permiso que se añada lleva detrás un error registrado.

## ElevenLabs recibió el Auth Token principal de Twilio (24-11-2026) · riesgo aceptado y su gestión

**Hechos.**
- [L] El propietario importó el …5483 en ElevenLabs con el **Account SID y el Primary Auth Token de la cuenta principal**
  de Twilio. Con la clave restringida, la importación seguía dando 401/8011.
- [C] Comprobado desde el servidor el 24-11 a las 04:00 UTC, solo lectura (`GET /v1/convai/phone-numbers` con la clave
  de ElevenLabs que ya tiene el servidor): hay **un solo** número importado. Termina en 5483, etiqueta «Agente Comercial
  Ultron», proveedor Twilio, `supports_inbound=false`, `supports_outbound=true` y sin agente. La importación antigua ya
  no está. ElevenLabs no informa con qué credencial se importó.
- [C] Nuestro servidor no ve la credencial de la importación: de ElevenLabs solo lee `assigned_agent` y
  `supports_inbound` (`ElevenLabsAgentDeployer.php:390-396`). Esta importación **no echa ningún freno por sí sola**.
- Ninguna llamada. Producción sin cambios: ninguna pieza de Twilio Voice cargada y `ELEVENLABS_AGENT_PHONE_NUMBER_ID`
  vacío.

**Qué contradice.** La condición de E20-1 («NUNCA con el Account SID + Auth Token»), el paso 5c del runbook («nunca el
Auth Token»), su aviso «Si ElevenLabs no deja importar un caller ID con una API key, PARAR», la confirmación escrita del
paso 7 (que la importación se hizo con la key E) y el texto de A3 («con una API key restringida»). El propietario lo
decide a sabiendas: en la conversación anterior se le expuso el riesgo y la alternativa de la subcuenta. Lo registran A0
y A3 (texto nuevo abajo).

**Qué riesgo es.** Es la credencial maestra de la cuenta en la que también viven los SMS del inicio de sesión
(Verify) y el saldo que los paga. Quien la tenga puede:
- enviar verificaciones, cambiar o borrar el servicio de Verify;
- firmar avisos de gasto que nuestro servidor aceptaría;
- abrir países o comprar números;
- crear claves que sobreviven a una rotación;
- llamar como «Iron Body».

ElevenLabs ya la tenía desde la importación antigua (~09-11); lo nuevo es que ahora la voz **depende** de ella. Rotarla
(R2) corta las llamadas de Sofía hasta volver a importar el número, y volver a importarlo le entrega el token nuevo.

**Cómo se gestiona** (propuesta del lead; la revisión de security la completa):
- **Ya, en las consolas y sin desarrollo:**
  1. Borrar en Twilio la clave restringida `ironbody-voz-elevenlabs`: no la usa nadie y puede crear llamadas.
  2. ElevenLabs: verificación en dos pasos para cada miembro del espacio de trabajo, y solo los miembros necesarios.
     Cualquiera de ellos puede llamar con el número importado.
  3. Twilio: una alerta de saldo o de gasto. El runbook ya la recomienda (C-6) y ahora es la primera señal de un abuso
     que dejaría sin saldo los SMS del inicio de sesión.
  4. Ninguna llamada de prueba desde las consolas de Twilio o de ElevenLabs.
- **Detección que ya existe, pero solo con las piezas cargadas y el monitor encendido (paso 8):** la conciliación corre
  cada 10 minutos (la del número, cada hora) y echa el freno `unknown_provider_call`, con un incidente, ante cualquier
  llamada de la cuenta que no haya pedido Laravel. Detecta después: no cuelga la llamada ajena ni cuenta su coste. Hoy,
  sin las piezas, no detecta nada.
  Los permisos de voz por país siguen solo en Colombia de bajo riesgo (comprobado el 24-11), pero la credencial maestra
  podría cambiarlos.
- **Revisión semanal a mano en Twilio:** permisos por país, lista de claves y servicio de Verify.
- **Salida, después del 27-11, con su decisión y su autorización:** pasar la voz a una subcuenta (sin desarrollo: el
  código y los mandos ya la admiten), volver a importar el …5483 con las credenciales de la subcuenta y, después, R2
  (rotar el token maestro con el procedimiento del token secundario, coordinado con el OTP). Solo entonces ElevenLabs
  deja de tener el token maestro.
- **Ante un incidente** (freno `unknown_provider_call`, gasto inesperado, una clave que nadie creó, permisos por país
  cambiados, fallos del inicio de sesión), en este orden:
  1. `salientes off` y `voice:hangup --all --confirm`;
  2. R2 inmediato, con su autorización: corta también a ElevenLabs;
  3. borrar la importación;
  4. revisar en Twilio claves, permisos, números y gasto.

**Texto de A0 propuesto (fechado el 24-11, referencia `AUT-VOZ-0`):** el del runbook (E20) más este párrafo: «Dejo
constancia de que el 24-11-2026 el …5483 se importó en ElevenLabs con el Account SID y el Auth Token principal de la
cuenta principal de Twilio, y no con una clave restringida, porque ElevenLabs no la aceptó. Acepto ese riesgo y su plan
de gestión (evidencia 21), con revisión el lunes 30-11-2026. Esta autorización no abre llamadas ni enciende salientes.»

**Cláusula de origen de A3:** «…importado en ElevenLabs como solo saliente y sin agente (`phnum_…`) con el Account SID y
el Auth Token principal (riesgo aceptado en A0)…».

**Revisión de security (24-11, 04:05–04:24 UTC; agente `security`, solo lectura): APTO CON CONDICIONES.** El lead
comprobó sus afirmaciones principales antes de aceptarlas:
- [C] La ficha de la cuenta devuelve el `auth_token`. Nuestro propio cliente lo quita (`TwilioReadOnlyClient.php:172-173`),
  así que la clave de Laravel no lleva `iam/accounts/read`. Sin ese permiso, `h8-twilio-check.sh` da AVISO y no FALLO
  (`:216`), y el veredicto sale de la comparación local con el OTP (`:218-219`, `:268`).
- [C] `h8-twilio-check.sh` mira 7 días por defecto (`:49`). Una llamada ajena hecha desde el …5483 cuenta «con el
  número» y no impide el «APTA» (`:160-161`, `:276`).
- [C] `h8-otp-token-rotate.sh:559` avisa de que, al promocionar el token nuevo, el número importado deja de poder llamar.
- [C] ElevenLabs ya guardaba la credencial maestra como secreto del espacio de trabajo
  (`ULTRON_STUDIO_PROVEEDORES_ESTADO_REAL.md:13`).

Las condiciones y el bloqueante (una A0 nueva y una enmienda) están en la **Enmienda 22**
(`backend/docs/ultron-studio/ENMIENDA_22_VOZ_IMPORTACION_CON_AUTH_TOKEN.md`).

**Secretos del espacio de trabajo de ElevenLabs (24-11, 04:21 UTC; solo lectura, `GET /v1/convai/secrets`, sin valores):**
cinco, todos del tipo `stored`.

| Secreto | Qué es | Lo usan |
|---|---|---|
| `twilio_token_account_AC936142bc…` | El Auth Token principal de la importación vigente | El número importado |
| `twilio_account_auth_token_SK…668e` | **Una segunda copia del Auth Token principal**, del intento fallido con la clave E | Nadie |
| `twilio_token_account_SK…668e` | El secreto de la clave E, del intento fallido. Puede crear llamadas mientras la clave exista en Twilio | Nadie |
| `ironbody-voz-herramientas` | Nuestro secreto de herramientas | 8 herramientas |
| `ironbody-voz-iniciacion` | Nuestro secreto de iniciación | 4 agentes |

Los dos huérfanos se borran (E22-3). Que el de Twilio sea del mismo tipo que el que usan nuestras herramientas es lo que
hace necesaria la comprobación E22-8.

**Texto de A0 para firmar (sustituye al propuesto arriba):**

> «A0 · AUT-VOZ-0 · __-11-2026.
>
> Autorizo instalar en `/root` los mandos actualizados de la voz (`h8-voice-scope.sh`, `h8-twilio-check.sh`,
> `el-verificar.sh` y `h7-monitor-scope.sh`, con las huellas del paso 0 del runbook). Autorizo también cargar en
> producción, con `h8-voice-scope.sh fase 2` y según la Enmienda 22, las piezas de Twilio de la voz:
> - la clave restringida de Laravel de la cuenta principal, que tecleo yo en mi terminal y sin eco, con solo cuatro
>   permisos (`voice/calls` list y update, `voice/outgoing-caller-ids` list y `phone-numbers/active-numbers` list) y sin
>   token de firma;
> - la cuenta y el número empresarial …5483 como origen de las salientes (identificador verificado, solo saliente, sin
>   agente);
> - el `phnum_…` de la importación del 24-11 y la declaración de que es solo saliente;
> - la identidad compartida con WhatsApp (`numero-compartido on`).
>
> Incluye apagar y encender el monitor de voz alrededor de la carga, y dejarlo encendido después. Sus incidentes los
> atiende ____.
>
> Dejo constancia de que el 24-11-2026 importé el …5483 en ElevenLabs con el Account SID y el Auth Token principal de la
> cuenta principal de Twilio, que es también el del inicio de sesión, porque ElevenLabs no aceptó la clave restringida.
> ElevenLabs guarda ese token como secreto de su espacio de trabajo, como ya lo hacía desde la importación de ~09-11.
> Esto sustituye la condición de E20-1 sobre la credencial de la importación. Asumo los riesgos de la Enmienda 22:
> caída del inicio de sesión, saldo compartido, teléfonos de los socios en los registros de Twilio, claves o subcuentas
> creadas con ese token y llamadas con la marca. La clave `ironbody-voz-elevenlabs` está borrada y los dos secretos
> huérfanos de ElevenLabs también. La rotación del token maestro se hará al pasar la voz a una subcuenta, después del
> 27-11-2026, salvo incidente.
>
> Esta autorización no abre llamadas ni enciende salientes. Firma y fecha: ____»

**Orden hasta el paso 8:**
1. El propietario borra la clave E.
2. Borra en ElevenLabs los dos secretos huérfanos.
3. Hace la auditoría de E22-4.
4. Firma A0.
5. El lead hace el paso 0 y las lecturas R1–R6.
6. El propietario crea la clave de Laravel y la pega en su terminal.
7. El lead hace los pasos 6.2 a 6.5, el 7 con `--dias=17` y el 8.

E22-8 se cierra antes de A1.

## Comprobaciones manuales del propietario (24-11, madrugada) y lo que falta antes de A0

**Lo que hizo el propietario [L]:**
1. Borró en Twilio la clave restringida sobrante. La lista de API Keys quedó **vacía**.
2. Borró en ElevenLabs los dos secretos SK sin uso.
3. Siguen los tres secretos en uso: el de Twilio del número, el de las herramientas y el de los agentes.
4. Activó la verificación en dos pasos en ElevenLabs.
5. Miembros de ElevenLabs: un administrador y ninguna invitación pendiente.
6. Claves API de ElevenLabs: solo «Ultron Studio», habilitada. Es la del servidor.
7. Cuentas de servicio: ninguna.
8. Twilio, Voice Logs, región US1, del 09 al 23-11: ninguna llamada.

La única llamada visible fuera de ese intervalo es la del 03-11, saliente del …5483 al …6026, completada, de 53 s.

**Lo que comprobó el lead:**
- [C] Solo lectura desde el servidor (24-11, 04:40 UTC): ElevenLabs tiene **tres** secretos (`twilio_token_account_AC936142bc…`, que usa el número; `ironbody-voz-herramientas`, que usan 8 herramientas; `ironbody-voz-iniciacion`, que usan 4 agentes) y un solo número, sin cambios.
- [L] La llamada del 03-11 está explicada: es la de la prueba manual desde la consola de ElevenLabs. Según el informe de entonces, es la única del historial de la cuenta (03-11-2026, 22:48 UTC, 53 s; `ULTRON_STUDIO_AUDITORIA_9_HITOS.md:21`).
- [L] La retención ya no afecta a la comprobación. Esa llamada queda fuera de la ventana de 17 días del paso 7, que empieza el 07-11, y de las 48 h de la conciliación.
- [L] El paso 7 volverá a mirar las llamadas desde el 07-11, ya con la clave de Laravel. Será la comprobación independiente del punto 8.

**Con lo hecho, E22-8 pesa menos.** La exposición por las herramientas de ElevenLabs queda limitada a la cuenta del
propietario, que tiene la verificación en dos pasos, y a la clave del servidor, que ya tiene el token maestro en su
entorno. La comprobación se mantiene antes de A1.

**Lo que falta antes de A0:**
1. **Registro de auditoría de Twilio** (Monitor → Insights → Audit → Audit Events Log; la versión base guarda 30 días)
   desde el 09-11. Cada tipo con lo esperado:

   | Tipo de evento | Lo esperado |
   |---|---|
   | `account-api-keys.created` / `.deleted` | Solo la clave E: creada el 23-11 y borrada el 24-11 |
   | `account-auth-token.*` (también `secondary-created`) | Ninguno |
   | `account.created` (subcuentas) | Ninguno |
   | `voice-geographic-permissions.updated` | Ninguno |
   | `phone-number.*` | Ninguno |
   | `verify-*` (Fraud Guard, permisos por país de Verify) | Ninguno, salvo un cambio que el propietario reconozca |

   Lo que no se explique, se para.
2. **Tres vistazos:**
   - en API keys & auth tokens, que **no** hay Auth Token secundario;
   - que no hay subcuentas;
   - que el servicio de Verify del inicio de sesión sigue ahí.
3. **Avisos de gasto** (https://console.twilio.com/us1/billing/usage/triggers):
   - Que siguen los cuatro del 13-09 (4 y 8 USD al día; 90 y 140 USD al mes; `docs/ops/TWILIO-CONTROL-DE-COSTE.md` §2.6) y de qué categoría son. Si alguien los borra, también es una señal de abuso. Avisan al registro del servidor, no a una persona.
   - **Recomendado:** uno nuevo para la voz, con aviso por **correo** al propietario: llamadas, por importe, diario, 1 USD. La llamada canaria cuesta como mucho unos 0,61 USD y solo hay una al día, así que pasar de 1 USD al día en llamadas solo puede venir de llamadas que no hizo el servidor. Se quita borrándolo.
4. **Verificación en dos pasos en el usuario de la consola de Twilio** del propietario.
5. **Los huecos de A0:** quién atiende los incidentes del monitor y la fecha.

La recarga automática es decisión del propietario: mantiene vivo el inicio de sesión, pero el daño lo pagaría la
tarjeta. No es condición de A0.

**Antes de A1 (no de A0):**
- E22-8: en ElevenLabs → Tools, crear una herramienta Webhook **sin guardarla**, añadir una cabecera de tipo «Secret»,
  mirar si `twilio_token_account_AC…` está en la lista y cerrar sin guardar. No abrir los agentes publicados.
- La unidad 7 desplegada.

## Segunda ronda de comprobaciones del propietario (24-11) y los eventos de auditoría

**Hecho [L], según el mensaje del propietario del 24-11:**
- El propietario es el responsable de las alertas de seguridad, de gasto y de llamadas.
- Verify: el servicio «IRONBODY» existe, con canal SMS y Fraud Guard en «protegido».
- No hay Auth Token secundario ni subcuentas.
- Hay cinco avisos de gasto: los cuatro del 13-09 y uno nuevo, diario, de 1 USD en llamadas, por correo.
- La verificación en dos pasos de Twilio llega por SMS a la línea …6026.

Lo de la primera ronda sigue igual.

**Eventos del registro de auditoría que el propietario vio: los tipos, aún sin el detalle.** Según la documentación
oficial, cada evento dice quién lo causó: `user` (una persona en la consola), `account` (una petición a la API con la
credencial de la cuenta) o `twilio-admin` (personal de Twilio). Dice también su origen y su IP, y en los `*.updated`
los valores de antes y de después.

| Lo que vio | Tipo de evento | Explicado si… | Si no… |
|---|---|---|---|
| Cambios de permisos de Verify | `verify-geo-permissions-sms.updated`, `verify-geo-permissions-voice.updated`, `verify-fraud-guard*.updated` | El actor es el usuario del propietario desde la consola. [L] Estos ajustes **no tienen API** (memoria del control de coste del OTP: 404 en `verify.twilio.com/v2/GeoPermissions`); estaban pendientes de hacerse a mano | Con actor `account` o desde la API, **no cuadra** con lo documentado. Con `twilio-admin`, un ajuste de Twilio que hay que leer |
| Tokens de usuario de consola | Casi seguro `user-session.*` (sesiones de la consola) y `user.updated` (la verificación en dos pasos de hoy) | Las IP y las horas son las del propietario | Una sesión desde una IP o un país desconocidos: cuenta comprometida. Se para y se cambian contraseña y sesiones |
| `account.updated` | `account.updated` | El campo que cambió (en `event_data`) lo cambió el propietario | Hay que saber qué campo y quién |
| `copilot-application.created` | Con mucha probabilidad, la creación de un **Messaging Service** («Copilot» fue su nombre original) | Lo creó el propietario a sabiendas | Si el actor es `account` desde la API, lo creó alguien con la credencial maestra, ElevenLabs al importar o un tercero. Se mira en Messaging → Services: nombre, fecha, a qué URL manda los mensajes entrantes y si tiene remitentes. Antes de borrarlo, comprobar que el servicio de Verify no lo usa |

**Siguen sin explicar (E22-10): `copilot-application.created` y `account.updated`, hasta ver su actor y su detalle.** Los
otros dos se explican si el actor es el usuario del propietario desde sus IP. Si la consola no enseña el actor (Twilio
avisa de que algunos campos, como `actorSid`, no se ven en ella), la alternativa es leer los eventos desde el servidor
con la API de Monitor. Sería solo lectura, pero con la credencial del inicio de sesión, así que necesita la autorización
expresa del propietario.

**(Sustituido más abajo: «Los eventos de Twilio, ya con su detalle».) Texto de A0 anterior:**

> «A0 · AUT-VOZ-0 · 24-11-2026.
>
> Autorizo instalar en `/root` los mandos actualizados de la voz (`h8-voice-scope.sh`, `h8-twilio-check.sh`,
> `el-verificar.sh` y `h7-monitor-scope.sh`, con las huellas del paso 0 del runbook). Autorizo también cargar en
> producción, con `h8-voice-scope.sh fase 2` y según la Enmienda 22, las piezas de Twilio de la voz:
> - la clave restringida de Laravel de la cuenta principal, que tecleo yo en mi terminal y sin eco, con solo cuatro
>   permisos (`voice/calls` list y update, `voice/outgoing-caller-ids` list y `phone-numbers/active-numbers` list) y sin
>   token de firma;
> - la cuenta y el número empresarial …5483 como origen de las salientes (identificador verificado, solo saliente, sin
>   agente);
> - el `phnum_…` de la importación del 24-11 y la declaración de que es solo saliente;
> - la identidad compartida con WhatsApp (`numero-compartido on`).
>
> Incluye apagar y encender el monitor de voz alrededor de la carga y dejarlo encendido después. Sus incidentes, los
> avisos de gasto y las alertas de seguridad los atiendo yo.
>
> Dejo constancia de que el 24-11-2026 importé el …5483 en ElevenLabs con el Account SID y el Auth Token principal de la
> cuenta principal de Twilio, que es también el del inicio de sesión, porque ElevenLabs no aceptó la clave restringida.
> ElevenLabs guarda ese token como secreto de su espacio de trabajo, como ya lo hacía desde la importación de ~09-11.
> Esto sustituye la condición de E20-1 sobre la credencial de la importación. Asumo los riesgos de la Enmienda 22:
> caída del inicio de sesión, saldo compartido, teléfonos de los socios en los registros de Twilio, claves o subcuentas
> creadas con ese token y llamadas con la marca.
>
> Están hechas las medidas previas de la Enmienda 22:
> - borrados la clave `ironbody-voz-elevenlabs` y los dos secretos sobrantes de ElevenLabs;
> - verificación en dos pasos en Twilio y en ElevenLabs;
> - un solo administrador y una sola clave API en ElevenLabs;
> - el aviso diario de 1 USD en llamadas;
> - el registro de auditoría de la cuenta revisado desde el 09-11, sin eventos sin explicar.
>
> La rotación del token maestro se hará al pasar la voz a una subcuenta, después del 27-11-2026, salvo incidente.
>
> Esta autorización no abre llamadas ni enciende salientes. Firma y fecha: ____»

## Los eventos de Twilio, ya con su detalle (24-11) · A0 final

**Hechos confirmados.** Los leyó el propietario en la consola, salvo donde dice [C], que es una lectura de nuestra base
en solo lectura.

| Fecha | Evento | Actor y origen | Comprobado |
|---|---|---|---|
| 06-11, de 15:35:44 a 15:40:49 | `account.updated`: de `active` a `suspended` y de vuelta a `active` (5 min 5 s) | Twilio Administrator · `twilio` | La cuenta está activa hoy. [C] El 06-11 no falló ningún envío de código; el único cercano, entre las 20:30 y las 20:35 UTC, salió bien. En noviembre solo falló un envío, el 04-11 |
| 11-11 | Verify: se activa «AU-Fraud Monitoring» | Twilio Administrator · `twilio` | [C] Desde entonces no ha fallado ningún envío |
| 23-11 | `copilot-application.created`: «Default Messaging Service for Conversations» | Desconocido · `twilio` | Existe y tiene 0 remitentes. No hubo compra de números |

Ningún evento tiene el actor `account`: en los 30 días que guarda Twilio, ningún **cambio de configuración** se hizo por
la API con la credencial de la cuenta. Ojo: el registro guarda los cambios, no las lecturas. Que alguien hubiera
consultado datos con el token no dejaría rastro aquí.

**Causas desconocidas:**
- El motivo de la suspensión del 06-11. Fue tres días después de la llamada manual del 03-11, la primera de voz de la
  cuenta, hecha desde ElevenLabs; la coincidencia no prueba nada.
- Qué hizo crear el servicio de mensajería por defecto el 23-11. Twilio documenta que crea servicios de mensajería por
  defecto por su cuenta. Sin remitentes no puede enviar nada: se deja como está y se vigila.
- El nombre completo de «AU-Fraud Monitoring». Es un ajuste protector de Twilio.

**Corrección.** ElevenLabs tiene la credencial maestra desde, **al menos, el 03-11-2026**: la llamada manual de ese día
salió por la importación antigua. No es «~09-11», como decían los textos anteriores.

**¿Hace falta el soporte de Twilio antes de A0? No.** A0 no genera tráfico de voz en Twilio, solo lecturas con la clave
de Laravel, y añade la detección del monitor. **Sí hace falta antes de A3**, la primera llamada (E22-11): si la
suspensión vino de un control de fraude de voz, la llamada podría provocar otra, y una suspensión tumba también los SMS
del inicio de sesión. Primero, buscar en el correo de la cuenta el aviso de Twilio del 06-11. Si no lo hay, abrir un
caso con el soporte de Twilio.

**Condiciones de A0 (Enmienda 22): cumplidas o previstas dentro de la sesión.**
- E22-1, la importación documentada.
- E22-3, la clave E y los secretos huérfanos, borrados.
- E22-4, la auditoría de las consolas, de 30 días.
- E22-6, R2 decidida.
- E22-7, el responsable es el propietario.
- E22-10, los eventos explicados en cuanto a quién los hizo.
- E22-2 y E22-5 se cumplen en la sesión del servidor.
- E22-8 se cumple antes de A1, y E22-11 antes de A3.

**Texto FINAL de A0, para la autorización expresa del propietario:**

> «A0 · AUT-VOZ-0 · 24-11-2026.
>
> Autorizo instalar en `/root` los mandos actualizados de la voz (`h8-voice-scope.sh`, `h8-twilio-check.sh`,
> `el-verificar.sh` y `h7-monitor-scope.sh`, con las huellas del paso 0 del runbook). Autorizo también cargar en
> producción, con `h8-voice-scope.sh fase 2` y según la Enmienda 22, las piezas de Twilio de la voz:
> - la clave restringida de Laravel de la cuenta principal, que tecleo yo en mi terminal y sin eco, con solo cuatro
>   permisos (`voice/calls` list y update, `voice/outgoing-caller-ids` list y `phone-numbers/active-numbers` list) y sin
>   token de firma;
> - la cuenta y el número empresarial …5483 como origen de las salientes (identificador verificado, solo saliente, sin
>   agente);
> - el `phnum_…` de la importación del 24-11 y la declaración de que es solo saliente;
> - la identidad compartida con WhatsApp (`numero-compartido on`).
>
> Incluye apagar y encender el monitor de voz alrededor de la carga y dejarlo encendido después. Sus incidentes, los
> avisos de gasto y las alertas de seguridad los atiendo yo.
>
> Dejo constancia de que el 24-11-2026 importé el …5483 en ElevenLabs con el Account SID y el Auth Token principal de la
> cuenta principal de Twilio, que es también el del inicio de sesión, porque ElevenLabs no aceptó la clave restringida.
> ElevenLabs guarda ese token como secreto de su espacio de trabajo, como ya lo hacía desde, al menos, el 03-11-2026.
> Esto sustituye la condición de E20-1 sobre la credencial de la importación. Asumo los riesgos de la Enmienda 22:
> caída del inicio de sesión, saldo compartido, teléfonos de los socios en los registros de Twilio, claves o subcuentas
> creadas con ese token y llamadas con la marca.
>
> Están hechas las medidas previas de la Enmienda 22:
> - borrados la clave `ironbody-voz-elevenlabs` y los dos secretos sobrantes de ElevenLabs;
> - verificación en dos pasos en Twilio y en ElevenLabs;
> - un solo administrador y una sola clave API en ElevenLabs;
> - cinco avisos de gasto, entre ellos el diario de 1 USD en llamadas;
> - revisado el registro de auditoría de los últimos 30 días: los eventos que no hice yo son de Twilio (la suspensión
>   de cinco minutos del 06-11, «AU-Fraud Monitoring» en Verify el 11-11 y el servicio de mensajería por defecto del
>   23-11, sin remitentes), y todas las sesiones de la consola son mías.
>
> Antes de la primera llamada (A3) aclararé con Twilio el motivo de la suspensión del 06-11. La rotación del token
> maestro se hará al pasar la voz a una subcuenta, después del 27-11-2026, salvo incidente.
>
> Esta autorización no abre llamadas ni enciende salientes. Firma y fecha: ____»

La referencia que citará `numero-compartido on --autorizacion=` es `AUT-VOZ-0 24-11-2026`. El mando la acepta: de 6 a
120 caracteres, sin tildes (`h8-voice-scope.sh:971`).

## A0 firmada y ejecutada (24-11)

El propietario firmó A0 el 24-11 a las 05:23 UTC. Se ejecutó entre las 05:25 y las 06:02 UTC y quedó **cumplida sin
desvíos**: la identidad compartida está ADMITIDA por el servidor y no hay llamadas. La literal y todas las salidas están
en `../2026-11-24/01-a0-voz-piezas-cargadas-e-identidad-admitida.txt`.
