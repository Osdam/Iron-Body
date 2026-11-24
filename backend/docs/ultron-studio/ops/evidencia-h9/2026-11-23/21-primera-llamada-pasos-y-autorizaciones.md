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
| 3 · Permisos de voz por país | En curso: primero solo mirar y anotar la lista actual | — |
| 4 y 5 · Claves e importación | Pendientes | — |

Comprobado por el lead en el código (23-11): el inicio de sesión envía el código **solo por SMS** (`TwilioVerifyService`,
canal `sms`), así que los permisos de voz por país no lo afectan. Los de mensajería no se tocan en ningún paso.
