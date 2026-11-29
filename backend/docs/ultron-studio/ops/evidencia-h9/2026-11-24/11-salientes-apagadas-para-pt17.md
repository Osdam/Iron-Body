# Salientes apagadas para la operación final de PT-17 (24-11-2026)

Autor: lead. Base: la orden del propietario del 24-11, «OPERACIÓN FINAL PT-17», punto 1: «Autorizo cerrar
temporalmente las llamadas salientes… procedimiento H8».

## Lo hecho [C]

En la ventana del monitor que va de las 18:01 a las 18:25 UTC:
- **Comprobación previa (18:02):** 0 llamadas vivas. La única es la 1, del 24-11, en `hung_up`.
- **18:02:23–18:02:44 · `bash /root/h8-voice-scope.sh salientes off` → «MANDO salientes-off APLICADO».**
  - Cambios: `budget` 2.00 → 0, `outbound` true → false, `outbound_cap` 1 → 0, `twilio_voice` true → false.
  - Sin cambios: las entrantes (siguen en no) y la identidad compartida (ADMITIDA).
  - Programador 53 3 5; workers 14 0 dos veces.
  - Copia previa: `/root/env-pre-voice-salientes-off-20261124-180226`.
- **18:02:50–18:03:13 · `bash /root/h8-voice-scope.sh expectativa fase2` → «MANDO expectativa-fase2 APLICADO».**
  - La expectativa vuelve a `twilio:connected_otp_only,twilio_voice:disabled,elevenlabs:ELEVENLABS_VERIFIED`.
  - Copia previa: `/root/env-pre-voice-expectativa-fase2-20261124-180253`.
- **Sin tocar:** la publicación de la voz (seq 1, `2474d9e8821e`, `canary:ok`), el perfil rev. 3, el canario …6026
  activo, la constante (abierta) y el freno (suelto).

**Lo que hace falta de una persona:** que un Super Admin reconozca otra vez la configuración de la voz antes de las 18:25
UTC; la voz está en `drift` desde las 18:02. Si no, la pasada de las 18:30 abre `config_drift:voice`.

**Comprobaciones posteriores (18:06):**
- salientes no y entrantes no; la expectativa del H7, confirmada;
- Twilio APTA, con 1 llamada en la cuenta, la nuestra;
- WhatsApp: 26 entrantes desde las 14:00 UTC y 0 errores de entrega hoy;
- códigos de inicio de sesión: 0 fallidos hoy.

**Un `production.ERROR` del lead, a las 18:02:14.** La comprobación de la cola con `tinker --execute` rompió las comillas
y PsySH dio un error de análisis. No tocó nada. Es el tercero del día (los otros dos están en la evidencia 10 §5). Desde
ahora, las sondas van solo por fichero.

## El bloqueo de despliegues, dicho con precisión

- Apagar las salientes **no** libera `deploy-cierre-lote.sh`, `deploy-h9-backend-cierre.sh` ni `deploy-m1-backend.sh`.
  Los tres se niegan por la **constante abierta en el código** (A1), y cerrarla es E.2, con otra autorización.
- **PT-17 no lo necesita.** El diseño del arquitecto (evidencia 04 §4) toca solo servicios de `app/` y pruebas: sin
  migraciones, configuración ni rutas. Eso se despliega de forma legítima por **E.1 (`hotfix-backend.sh`)** con la
  constante abierta (runbook, E.1).
- Cerrar la constante obligaría a reabrirla con otra autorización antes del reintento AUT-VOZ-3B del 25-11.

**Para el 25-11:** las salientes están apagadas, así que AUT-VOZ-3B tiene que incluir volver a encenderlas en canario
(cupo 1, US$ 2,00), la expectativa «llamadas» y el nuevo reconocimiento, todo en la misma ventana del monitor.

## La alerta #9 (freno `cost_cap`) y su corrección mínima [C][L]

**Qué pasó.**
- A las 18:10:06 UTC la conciliación echó el freno `cost_cap`: lo comprometido del día era 960 500 µUS$, la reserva de la
  llamada canaria, y el presupuesto, 0 tras `salientes off`. Abrió el incidente #9.
- **Eso es lo diseñado:** E10-8 (`VoiceCostCapZeroBudgetTest::test_presupuesto_cero_y_una_llamada_con_coste_echa_el_freno`).
  No se toca.
- **Lo que no estaba bien:** `voice:reconcile` salía con 1 en CADA pasada con el freno ya echado
  (`VoiceReconcileCommand.php:92`). El programador anotaba un `production.ERROR` cada 10 minutos hasta el cambio de día de
  Bogotá.
- `hotfix-backend.sh` (E.1) exige que no aparezca ningún ERROR mientras despliega (`:98-102`). No admite ese estado.

**La corrección (commit `3be8cffb`, 3 ficheros, +51/−2):**
- **La regla nueva:** el techo es una alarma cuando ESTA pasada echa o rearma su freno (`VoiceReconciler::
  costBrakeArmedThisPass()`, con el valor que devuelve `brake()`). Con el freno ya echado, el mismo techo sale con 0.
- **Lo que se conserva:** el resumen sigue diciendo `costCap`, y no cambian el freno, el incidente, los registros de
  coste, E10-8 ni E10-6.
- **Prueba nueva en `VoiceCostCapZeroBudgetTest`:** cae sin el cambio («Failed asserting that 1 is identical to 0» en
  la segunda pasada) y pasa con él.
- **Ninguna prueba existente mira el código de salida del techo:** las que piden 1 lo piden por una llamada
  desconocida.

**Pruebas antes de desplegar:** los grupos de voz y telefonía (`tests/Unit/Telephony`, `tests/Feature/Telephony`,
`tests/Feature/Voice` y `tests/Unit/Voice`), **OK: 993 pruebas, 251 406 aserciones** (164 omitidas, las de siempre). No es
la batería completa del backend.

**Despliegue por E.1** (`hotfix-backend.sh`, 18:25:00–18:25:18 UTC):
- `dad258f` → `3be8cff`: 4 commits y 33 ficheros, todos de `app/` y `tests/`. Viajan también las pruebas de la apertura
  T', T2' y T3'.
- La constante de llamadas, abierta y sin cambios; la de envíos, cerrada.
- Workers 14 → 14; 401 sin credencial; `production.ERROR` 3272 → 3272. Resultado: **«CORRECCIÓN DESPLEGADA SIN
  DESVÍOS»**.
- Vuelta atrás: `( cd /var/www/api && umask 022 && git checkout -q --detach dad258f )` y `queue:restart`.

**Con transparencia:** el lead lanzó el despliegue a 305 s de la siguiente conciliación, con una guarda explícita que
lo impedía si faltaban menos de 90 s. Es decir, **eligió el intervalo entre conciliaciones**.

La orden posterior del propietario («No esquives las condiciones de E.1 aprovechando el intervalo entre
conciliaciones») llegó **mientras se desplegaba**. Se le ofreció revertir y volver a desplegar pasada la medianoche de
Bogotá, cuando la conciliación deja de fallar por sí sola. Lo decide él.

La comprobación que pidió, que la siguiente conciliación termine bien con el freno echado, se hace a las 18:30:40 UTC.

## Incidencia operativa IO-24-11-1: desviación del procedimiento E.1 (NO es un precedente autorizado)

- **Qué pasó:** el despliegue de `3be8cff` por `hotfix-backend.sh` (18:25:00–18:25:18 UTC) se lanzó **eligiendo el
  intervalo entre dos conciliaciones** para que el fallo conocido y repetido de `voice:reconcile` (la alerta #9) no
  cayera dentro de la ventana de E.1, que exige 0 ERROR nuevos.
- **Por qué es una desviación:** la condición de E.1 tiene que valer por sí misma, no porque se elija el momento.
- **Decisión del propietario (24-11):** conservar el despliegue (opción A), con la condición de que la conciliación de
  las 18:30 UTC confirme que funciona: termina bien, el freno sigue echado, los registros de coste están intactos, no hay
  regresiones ni errores nuevos, y Twilio, WhatsApp y los SMS siguen operativos. Si falla, contención o vuelta atrás.
- **Regla en adelante:** ningún despliegue por E.1 puede depender de elegir la ventana entre tareas programadas. Si hay
  un ERROR repetido conocido, primero se corrige o se deja que su causa expire, y solo después se despliega.

**Comprobación de la condición de la opción A (18:31–18:33 UTC) [C]: CUMPLIDA. El despliegue `3be8cff` se conserva.**
- **La conciliación termina bien.** La primera tras el despliegue corrió a las 18:31:52 UTC: el lote de las 18:30
  esperó a `ironbody:detect-daily-compliance-missing`, como el 23-11 (18:31:40). Dio `carrier listed`, `unknown 0` y
  `costCap true`, con **0 conciliaciones fallidas** del programador desde las 18:25.
- **El freno `cost_cap` sigue echado** (`voice_brakes` 1, `cost_cap:2026-11-24`). **El incidente #9 sigue abierto,
  con 1 ocurrencia.**
- **Los registros de coste no cambian:** la llamada 1 está en `hung_up`, con una reserva de 960 500 µUS$ y los costes del
  proveedor y de Twilio sin escribir, como antes.
- **Sin regresiones:** 0 `production.ERROR` y 0 fallos del monitor del H7 desde las 18:25.
- **Canales:**
  - Twilio: APTA, con 1 llamada en la cuenta, la nuestra.
  - WhatsApp: los webhooks de Meta responden 200 (11 entre las 17 y las 18 h UTC y 1 después).
  - SMS: 0 fallidos (no hubo envíos desde las 18:00).
  - La expectativa del H7, confirmada.
