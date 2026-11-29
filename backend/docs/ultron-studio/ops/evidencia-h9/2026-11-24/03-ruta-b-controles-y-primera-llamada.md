# Sofía Voice · ruta (b), controles antes de A1 y la primera llamada · 24-11-2026

**Autor:** lead. **Base:** el runbook de la primera llamada de `main` (pasos 9 a 14 y sección E) y la Enmienda 22.
**Nada de esto abre llamadas.** Marcas: [C] comprobado ejecutando · [L] leído.

## La decisión del propietario (24-11, literal)

> «2. Autorizo preparar la ruta (b) para avanzar con A1 de Sofía Voice sin desplegar la unidad 7, pero no autorizo
> todavía abrir llamadas ni ejecutar A1. 3. Antes de A1 debemos completar E22-8 y demostrar que no se comprometen los
> controles de seguridad. 4. La unidad 7 permanece sin desplegar hasta que se satisfagan sus condiciones o se apruebe
> formalmente un procedimiento alternativo seguro.»

## 1. Los controles de seguridad, intactos (24-11, 14:22 UTC) [C]

Comprobación de solo lectura (`controles-pre-a1.sh`), sin llamadas a nadie salvo las lecturas GET de Twilio, con la
clave restringida, y de ElevenLabs, con la del servidor.

| Control | Resultado |
|---|---|
| Constante de llamadas | **cerrada** (`callsEnabledInCode=false`) |
| Salientes y entrantes | **no** y **no**: cupos 0, presupuesto 0, Twilio Voice apagado |
| Freno de voz | **suelto** (`brakeOpen=false`) |
| Número e identidad | `number.check=verified` · identidad compartida declarada y **ADMITIDA** · número observado `outbound_only`, sin agente, que casa con `TWILIO_VOICE_FROM` |
| Webhook y proveedor | `webhookHealth=ok` · `providerVerification=valid` |
| Twilio (`h8-twilio-check.sh --dias=17`) | **APTA · cuenta principal** · la clave NO lee mensajes (401) ni la ficha de la cuenta (401) · 0 llamadas en 17 días |
| Conciliación | `carrier=listed`, 0 desconocidas, no echaría el freno |
| Monitores | monitor de voz encendido (5 tareas) · monitor del H7 encendido, con la expectativa de la fase 2 confirmada (`twilio_voice: disabled`) |
| Inicio de sesión (OTP) | la credencial de Twilio del OTP verifica (`twilio: connected_otp_only, estado ok`). Desde las 05:25 UTC no hubo envíos que contar (0 bien, 0 fallidos) |
| ElevenLabs | 1 número (…5483, solo saliente, sin agente) · 3 secretos: el del número y los dos nuestros |
| Plataforma | 14 workers en RUNNING · 0 `production.ERROR` desde las 05:25 UTC |

**E22-8 sigue pendiente; es del propietario.** El procedimiento: Developers → Environment Variables → Add variable →
Secret → mirar la lista de secretos existentes → cerrar sin guardar.

## 2. La ruta (b): qué implica abrir la constante sin la unidad 7 [L]

- **Producción está en `origin/main`** (`1a64ed08`; diferencia: 0 ficheros). La unidad 7 está en una rama local sin
  subir (`despliegue/u7-pt15`), así que no estorba al modo 4a. Ese modo exige que entre lo desplegado y `origin/main`
  solo haya documentación y el commit de la apertura.
- **Mientras la constante esté abierta:**
  - **se niegan** `deploy-cierre-lote.sh` (el de las unidades), `deploy-h9-backend-cierre.sh` y `deploy-m1-backend.sh`;
  - solo `hotfix-backend.sh` (E.1) puede llevar arreglos, y únicamente de `app/`, pruebas y documentación: nada de
    migraciones, rutas ni configuración;
  - **una corrección urgente que toque configuración o rutas obliga a cerrar antes las llamadas.**
- **La unidad 7 lleva configuración (`config/automation.php`) y rutas (`routes/marketing.php`): no cabe en E.1.** El
  procedimiento alternativo seguro, para aprobarlo formalmente cuando se cumplan sus condiciones:
  1. **E.2**: `salientes off` y cerrar la constante (checkout del respaldo si producción sigue en la apertura, o el
     cierre hacia delante); en el repo, las cuatro reversiones en un solo push.
  2. **E.3**, si hace falta: producción a la punta cerrada.
  3. **La unidad 7** con `deploy-cierre-lote.sh`, como estaba preparada (29 previas, su vuelta atrás).
  4. **E.4**: reabrir, con una autorización nueva, la medición repetida, un respaldo nuevo, un commit `voice(calls-open)`
     nuevo, la 4a y las pruebas.

  Todo ensayado en local por devops y el lead. La otra vía, que el desplegador de lotes admita «constante abierta en
  producción y en `origin/main`, sin tocar `VoiceCallPolicy.php`», es desarrollo y revisión nuevos (E.5).
- **Coste de la ruta (b):** una semana de demostración con la constante abierta y los desplegadores normales bloqueados.
  A cambio, Sofía puede hacer su primera llamada antes del viernes.

## 3. Lo que falta hasta la primera llamada, en el orden del runbook

| # | Paso | Quién | Requisito | Estado |
|---|---|---|---|---|
| 1 | **E22-8**: el secreto de Twilio en el selector de ElevenLabs | P | Sin guardar | **Pendiente** |
| 2 | Medición de la apertura sobre `1a64ed08` (precondición del paso 9) | L | Local, árbol desechable | **En curso** |
| 3 | **A1** (`AUT-VOZ-1`): firma | P | Texto en §4 | Pendiente |
| 4 | Paso 9 | L | Respaldo `BK` (< 2 h antes), commit de una línea, **push a `main`** con la orden, `deploy-h8-backend-fase1.sh --fase=4a --autorizacion=AUT-VOZ-1`, primero `--solo-comprobar`; con «COMPLETADO», los parches T, T2 y T3, las baterías y **otro push**. Fuera de las oleadas (18:25–20:22 UTC): la 4a hace `queue:restart` | Tras A1 |
| 5 | **A2** (`AUT-VOZ-2`) y paso 10 | P firma; L ejecuta | `salientes on --cupo=1 --presupuesto=2.00`, la expectativa «llamadas» del H7 y la instalación de `smoke-run-h8.sh` (falta en `/root`; huella del repo `c738f96b`). Texto en §4 | Tras A1 |
| 6 | Aprobar el perfil de voz rev. 3 | Quien no lo creó (lo creó la cuenta técnica 32) | Es la revisión que trae `consultar_planes` y `consultar_horarios`; la 1 y la 2 solo `no_volver_a_llamar` | Pendiente |
| 7 | Paso 11: sesión del laboratorio hablado y su veredicto | P la abre y **B** da el veredicto «aprobado». B no puede ser quien la abrió ni quien creó la versión | La MISMA compilación que se publica (versión elegida y perfil rev. 3). En la sesión se piden los planes. L lee el registro de `consultar_planes` y `plans_withheld`; ningún texto de plan puede llevar una instrucción. Coste ≤ US$ 1,00 (tope de 3,00 al día) | Las 4 sesiones del 11-11 no valen: otra compilación y sin veredicto |
| 8 | Paso 12: publicar la voz en canario | Quien no creó ni la versión ni el perfil, ni escribió o puso a la venta un plan | De 07:00 a 19:00 de Bogotá. Antes, L comprueba en `audit_logs` que quien publica no cambió nombres ni beneficios de los planes (los 13 activos no tienen autor registrado). Después, `estado` (`cadena=canary:ok`) y el smoke 4a | Tras 5, 6 y 7 |
| 9 | Paso 13: el canario de voz …6026 | P lo registra con su consentimiento; B lo autoriza y lo activa | Exactamente UN canario de voz activo. Hoy el registro de canarios está vacío | Pendiente |
| 10 | **E22-11**: la suspensión del 06-11, aclarada con Twilio | P | Aviso en el correo o caso de soporte | Pendiente |
| 11 | **A3** (`AUT-VOZ-3`) y paso 14: la llamada | Una persona con `telephony.call_place` | Horario legal (lunes a viernes de 07:00 a 19:00; sábados de 08:00 a 15:00; ni domingos ni festivos). Justo antes: observación del número de menos de 2 h, freno suelto, constante abierta, `cadena=canary:ok`, worker de voz en RUNNING, un solo canario, nadie editando planes desde el paso 7, y recepción sabe que las devoluciones suenan en su línea | Tras todo lo anterior |

**Decisión que falta: la versión del Studio que compila la voz.** La voz acepta versiones APPROVED, CANARY o PUBLISHED.
La 4 queda fuera por la decisión del propietario. Quedan dos:

| Versión | Estado | Creada por | Cuatro ojos |
|---|---|---|---|
| `39cfae9f` «Prueba de aceptación 3 · profesional 200» | CANARY (la del texto) | La cuenta técnica (32) | Cualquier persona real puede publicarla |
| `ad1f1562` «ULTRON Studio - Canario V1 - Pruebas» | APPROVED | La cuenta 27 | No la puede publicar la cuenta 27 |

Recomendación del lead: la `39cfae9f`, la misma que rige el canario del texto.

**Las personas:** P (el propietario) y **B, una segunda persona real con cuenta propia en el CRM**, que no sea P ni la
cuenta técnica. B da el veredicto del laboratorio y autoriza y activa el canario; puede también aprobar el perfil
rev. 3. Hay cuatro cuentas Super Admin activas (2, 27, 31 y 39), una Administrativo (26) y las de QA (37 y 38).

## 4. Los textos de las autorizaciones, al día

> **A1 · AUT-VOZ-1 · __-11-2026.**
>
> Autorizo abrir en el código las llamadas de voz por la ruta (b), sin la unidad 7:
> - un commit cuyo asunto empieza por `voice(calls-open):`, con un solo padre (el commit que sirve producción) y que
>   cambia una sola línea, `public const CALLS_ENABLED_IN_CODE = false;` → `true;` en `app/Services/Voice/VoiceCallPolicy.php`;
> - y su push a `main`.
>
> Autorizo el respaldo previo y su despliegue con `deploy-h8-backend-fase1.sh --fase=4a --autorizacion=AUT-VOZ-1`,
> primero con `--solo-comprobar`. Autorizo, solo con «COMPLETADO», el commit de las pruebas que acompañan la apertura
> (los parches T, T2 y T3, solo `backend/tests/`) y su push a `main`, sin relajar ninguna guarda.
>
> Sé que, mientras la constante esté abierta:
> - los desplegadores de unidades y de olas se niegan, y solo `hotfix-backend.sh` puede llevar arreglos de `app/`,
>   pruebas y documentación;
> - la unidad 7 necesitará después un procedimiento aprobado aparte.
>
> Abrir la constante no hace ninguna llamada: las banderas, el cupo, el presupuesto, la publicación y el canario siguen
> cerrando. Firma y fecha: ____»

> **A2 · AUT-VOZ-2 · __-11-2026.**
>
> Autorizo `bash /root/h8-voice-scope.sh salientes on --cupo=1 --presupuesto=2.00`: solo alcance canario, como mucho
> 1 llamada al día y US$ 2,00 de presupuesto diario. La puerta reserva por llamada lo que imprima `estado`; hoy:
> - 0,6105 US$ a un móvil sin transferencia;
> - 1,1220 US$ a un fijo con transferencia.
>
> Autorizo también la expectativa «llamadas» del monitor del H7 y la instalación en `/root` del smoke del H8
> (`smoke-run-h8.sh`, con la huella del repositorio). La vuelta atrás es `salientes off`. Firma y fecha: ____»

La A2 del runbook decía 0,9605 US$ a un móvil. El mando dice hoy 0,6105 sin transferencia. Vale la cifra que imprima
el mando el día de A2.

> **A3 · AUT-VOZ-3.** Es el texto del runbook (sección A), con dos cambios:
> - la cláusula del origen de E22-9: «…importado en ElevenLabs como solo saliente y sin agente (`phnum_…` vigente ese
>   día) con el Account SID y el Auth Token principal (riesgo aceptado en A0)…»;
> - la reserva previa con las cifras de `estado` de ese día.
>
> Se completa el día de la llamada: la versión, el perfil y el veredicto del laboratorio, la fecha y la franja legal.

## 5. Lo que este documento no hace

No abre llamadas, no firma nada por nadie, no publica la voz y no despliega la unidad 7. La medición de la apertura
corre en un árbol desechable, fuera de las ramas, y no se sube.

## 6. Actualización del 24-11 (tarde): E22-8, la versión de la voz, la medición de la apertura y el texto final de A1

**Decisiones del propietario [L]:**
- E22-8 dio «APARECE», comprobado sin guardar.
- No autoriza en esta etapa ni la subcuenta, ni rotar el Auth Token principal, ni rehacer la integración.
- Quiere evaluar la aceptación TEMPORAL del riesgo, sin darlo por mitigado solo con los controles existentes.
- Propone la versión `39cfae9f` para la voz, si es compatible con las herramientas y no depende de PT-17.
- PT-17 y la unidad 7 quedan fuera de esta ruta. No hay mediciones ni compiladores nuevos sin autorización.

**La versión `39cfae9f` con el perfil rev. 3 [C]**, compilada en el servidor como lo hace la publicación (función pura,
sin red ni escrituras):
- Para el laboratorio, **COMPILA**: huella de la especificación `2474d9e8…`; herramientas `consultar_horarios`,
  `consultar_planes` y `no_volver_a_llamar`; de sistema, `end_call`; 300 s.
- Para publicar responde «El perfil de voz no está aprobado», como se esperaba.
- La especificación no lleva el propósito ni el estado del perfil, así que tras la aprobación la huella de publicación
  es la misma. Basta con que nadie cambie la versión ni el perfil.
- El compilador de voz (`ultron-voice-compiler/1`) no usa el compilador de prompts del texto: **no depende de PT-17**.

**La medición de la apertura sobre `1a64ed08` [C]**, en un árbol desechable ya borrado:
1. Constante cerrada: 614 pruebas en verde.
2. Solo la línea abierta: **69 casos, 35 métodos y 21 ficheros**, los mismos que el 11-11 y el 22-11.
3. En el grupo amplio, 7 025 pruebas y las mismas 69 caídas: ninguna prueba nueva depende de la constante.
4. **Los tres parches de la apertura YA NO APLICAN**:
   - `tests/Feature/Telephony/Support/VoiceFixtures.php` cambió en `main` con PT-14 (`748f17ab` y `90653164`).
   - Además, el parche T fija la reserva de un móvil en 960 500 µUS$, y hoy el mando imprime 0,6105 US$ para un móvil
     sin transferencia.
   - El runbook dice «No resolver a mano: rehacer las pruebas sobre la punta real». **Bloquea A1:** sin esas pruebas,
     `main` quedaría en rojo tras la apertura.
   - Rehacerlas toca solo `backend/tests/`, en una rama local y con revisión independiente. Necesita la autorización
     del propietario.

**E22-8 · evaluación del riesgo residual (lead):**
- **Qué es.** El Auth Token principal, el del inicio de sesión, es un secreto «stored» de ElevenLabs que se puede elegir
  desde Environment Variables. ElevenLabs inyecta los secretos en las cabeceras de las herramientas, y una herramienta
  llama a la URL que se le configure. Quien pueda editar variables o herramientas en ese espacio de trabajo puede
  sacar el token.
- **Quién puede hoy:**
  - el único administrador, el propietario, con 2FA;
  - la única clave API, «Ultron Studio», que vive solo en el entorno del servidor, donde ese token ya está en claro: no
    añade exposición;
  - y el proveedor.
- **Impacto si sale:** el control de la cuenta principal de Twilio. Eso es el inicio de sesión (Verify), el saldo
  compartido, los registros con teléfonos de socios, claves o subcuentas nuevas y los permisos por país.
- **Probabilidad:** baja mientras siga habiendo un administrador con 2FA y una sola clave. Sube con cada miembro o
  clave nueva.

| Control existente | Qué cubre | Qué no cubre |
|---|---|---|
| Un solo administrador con 2FA | Que se apoderen de la consola de ElevenLabs | La clave API y un fallo del proveedor |
| Una sola clave API, en el servidor | No amplía la exposición | Una fuga de esa clave fuera del servidor |
| Monitor de voz y conciliación | Llamadas que no pidió Laravel (en 10 minutos como mucho) | La salida del token, el SMS y Verify, cambios de configuración |
| Permisos por país (voz: solo Colombia) | Fraude internacional por llamadas | Quien tenga el token los cambia |
| Cinco avisos de gasto (uno diario de llamadas, por correo) | El gasto anómalo, después | Se pueden borrar con el token |
| El canario (1 llamada al día, US$ 2) | Solo nuestras llamadas | Nada de lo que haga otro |
| Registro de auditoría de Twilio (30 días) | Cambios de claves, token, subcuentas y permisos, si alguien lo revisa | No avisa por sí solo |

- **Conclusión:** **ningún control existente impide la salida del token ni la detecta**; solo detectan algunas de sus
  consecuencias, después. El riesgo **no está mitigado**. Se puede aceptar de forma temporal.
- **Control detective que se añade sin código:** una lectura de solo lectura del uso de ese secreto en ElevenLabs
  (`used_by` de `twilio_token_account_AC…`, hoy solo el número).
  - Si aparece en herramientas, agentes u otros, es una señal de alarma.
  - Se hace antes de A1, antes de la llamada y cada día de la semana del canario, con la revisión semanal del registro
    de auditoría de Twilio.
  - [H] Que una variable de entorno que lo use aparezca en `used_by` no está comprobado.
- **Fin de la aceptación:** la revisión del 30-11-2026, la fecha que ya fijó A0, o antes ante cualquier señal.

**Las acciones de B, una segunda persona con cuenta propia en el CRM (ni P ni la cuenta técnica).** No dependen de A1:
se pueden hacer ya, en horario de 07:00 a 19:00. El desplegador de la 4a admite publicaciones y filas de voz y solo
exige las salientes apagadas.
1. **Aprobar el perfil rev. 3.**
   - CRM → ULTRON Studio → Voz → «Perfil» → la tarjeta «Revisión 3».
   - Revisar el saludo de las salientes, la presentación, la despedida, la voz y la duración, las herramientas, la
     transferencia, el trato, el aviso de IA y la privacidad.
   - Pulsar «Aprobar» y confirmar el diálogo («Apruebas lo que ves…»).
   - Comprobación opcional: en «Previsualizar la compilación», con la versión «Prueba de aceptación 3 · profesional 200»,
     la revisión 3 y «Para: Publicar», tiene que decir «Compila» con la huella `2474d9e8…`.
2. **El veredicto del laboratorio hablado.**
   - P abre la sesión: «Laboratorio hablado» → «Abrir una sesión», con la versión 3 y el perfil rev. 3; permite el
     micrófono, habla 2 o 3 minutos pidiendo los planes y el horario, pulsa «Colgar» y luego «Contar lo que pasó».
     Coste: US$ 1,00 como mucho.
   - Después, B: «Sesiones» → la sesión de P (compilación `2474d9e8…`).
   - B comprueba el aviso de IA, que los planes y beneficios son los del CRM, el horario, que ningún texto de plan lleva
     una instrucción y que colgó bien.
   - B pulsa «Aprobar» («Juzgas la compilación…») y confirma. B no puede ser quien abrió la sesión.
3. **El canario …6026.**
   - P: Integraciones → Canarios → «Registrar un número», en el canal Voz, con el consentimiento.
   - B: sobre ese número, «Autorizar» y luego «Activar». Quien lo registró no ve esos botones.
   - Tiene que quedar exactamente un canario de voz activo.

## 7. Las pruebas de la apertura rehechas y revisadas, y la reserva aclarada (24-11)

**Pruebas [C].**
- Autorizadas por el propietario («solo pruebas, rama local, con revisión»).
- Rama local `prep/voice-calls-open-tests-2411`: T' `0b9811ab`, T2' `4cfc20a1` y T3' `04dc5de1`, sobre la apertura
  simulada `2a26f703`, que no se sube.
- Abierta y con los parches: batería rápida OK (624) y grupo amplio OK (7 035). Cerrada y con los parches caen 79 (no son
  tautológicas).
- **Revisión independiente: APROBADO CON CONDICIONES, sin bloqueantes.**
- Su condición: en el paso 9.4 se usan los commits nuevos y `git range-diff 2a26f703..04dc5de1 HEAD~3..HEAD`, que tiene
  que dar tres «=». No valen los del runbook. Ya lo hace `a1-paso5-pruebas.sh` y lo dice `ops/apertura-llamadas/2411/README.md`.

**La reserva, aclarada [L]** por la revisión, con `VoiceCostGuard.php:94-124` y `OutboundGate.php:133` y `:460`.
- La puerta añade SIEMPRE un tramo de transferencia a fijo:
  - para un móvil colombiano (`+573…`), **0,9605 US$** = 5 × (0,08 + 0,0377 + 0,0044 + 0,07);
  - para cualquier otro destino, **1,1220 US$**.
- No depende de los destinos ni de las herramientas del perfil.
- Los 0,6105 US$ que imprime `estado` («a un móvil sin transferencia») son una combinación que la puerta no usa nunca. Es
  un fallo de presentación (`h8-voice-scope.sh:141` y `:414`), anotado para devops.
- **Corrige lo dicho en §4: la cifra que vale para A2 y A3 es la del runbook, 0,9605 US$ a un móvil.**
- Una llamada que llega a conversar cuenta el mayor de reserva y coste real hasta el cambio de día de Bogotá. Una segunda
  saliente a un móvil el mismo día necesitaría al menos 1,921 US$, pero el cupo es 1.

**Requisitos de A1, comprobados el 24-11 a las 14:54 UTC [C]:**
- producción = `origin/main` = `1a64ed08`, con diferencia de 0 ficheros;
- el desplegador del servidor es `e5a58eec` y producción contiene su PREVIO `a608450`;
- la fase 2 completa e identidad ADMITIDA; ElevenLabs verificado; expectativa del H7 en la fase 2;
- llamadas cerradas, cupos en 0 y worker de voz en RUNNING;
- freno suelto, 0 llamadas desconocidas, Twilio «APTA» y E22-8 sin señal (el secreto de Twilio solo lo usa el número);
- 0 errores.

**Lo que falta es la firma de AUT-VOZ-1.** Los guiones de ejecución están preparados, sin ejecutar
(`scratchpad/cierre/a1/a1-*.sh`).
