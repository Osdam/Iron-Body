# Incidente #9 (freno de voz) — tratamiento, 02-12-2026 (security, solo lectura)

Evidencia: `sonda-voz.php` → `sonda-voz-salida.txt` (01:40 UTC, READ ONLY, rollBack); `logs-voz-salida.txt`. Código de
producción = worktree (sha256 idénticos de VoiceBrake, InboundGate, OutboundGate, VoiceReconciler, GeneralReadiness,
IronGuardController; API `4be78386`).

## Producción (cifras y banderas)
- `CALLS_ENABLED_IN_CODE=true`; `voice.twilio.enabled=false`; `voice.outbound.enabled=false`;
  `voice.twilio.daily_call_cap=0`; `voice.limits.daily_budget_usd="0"` (0 µUSD); `voice.inbound.enabled=false`;
  `voice.inbound.daily_cap=0`; `voice.number.inbound_capable=false`; `shared_with_messaging=true`; `voice.monitor.enabled=true`;
  `outreach.voice.enabled=false` (cupo 0, presupuesto 0); laboratorio `enabled=true`, `driver=elevenlabs`,
  `daily_budget_usd="3.00"`, `session_budget_usd="1.00"`, 5 sesiones/persona/día, 300 s; proveedor `ELEVENLABS_VERIFIED`.
- Freno: UNA apertura (id1 `bfd40a04`, `cost_cap:2026-11-24`, 18:10:06, sistema), sin soltar; evidencia 960 500 µUSD frente a 0.
- `voice_calls`: UNA llamada en toda la historia (saliente, 24-11 17:32:32, `hung_up`, reserva 960 500, coste real null). 0 no
  finales, 0 desde el freno, comprometido de hoy 0. Cola `voice`: 0 pendientes, 0 fallidos.
- Laboratorio: 11-11 4 sesiones (0,288 US$), 24-11 1 (0,221 US$); hoy 0.
- Registros de voz desde el 25-11: 0 iniciaciones entrantes, 0 salientes pedidas o denegadas, 0 sucesos del freno; conciliación
  activa (DONE 01:30 y 01:40), número `outbound_only` 24 veces al día, ningún otro resultado.
- Causa del #9 (deducción): la puerta solo admite una saliente si `fits()` (presupuesto > 0), así que a las 17:32 había
  presupuesto; se devolvió a 0 ese mismo día y la conciliación vio 0,96 US$ comprometidos > 0 → freno. El freno hizo su trabajo.

## Código clave
- `GeneralReadiness.php:114-120` cuenta `open` y `acknowledged`.
- `VoiceBrake.php:244-293` `release()`: persona con `ultron.voice_publish` (L249), nota 1–300 sin teléfonos (L252-255), una vez
  por apertura (L270-272); NO toca el incidente. `incident()` L339-354: huella `voice|voice_brake|<motivo>`.
- `IncidentRecorder.php:29-52,123-148`: la misma huella reabre el incidente (reinicia ocurrencias y evidencia).
- `IronGuardController.php:172-211` `updateStatus`: cambio administrativo sin comprobar la condición.
- `VoiceReconciler.php:811-823` `costCap()`: solo abre si comprometido de HOY > 0 y > presupuesto; clave por día.
- `VoiceCostGuard.php:113-116` `fits()`: con presupuesto 0, nunca.
- Salientes: `OutboundGate.php:134-157` y `OutboundPolicy.php:128-170` (`twilio_voice_disabled`, `outbound_disabled`,
  `daily_cap_zero`, `budget_exhausted`, `voice_braked`); el job repite banderas y freno antes de marcar
  (`PlaceOutboundVoiceCall.php:233-250`); la vía de estrategia, igual (`OutboundGate.php:461-477`).
- Entrantes: `InboundGate.php:110-125` (`number_outbound_only` primero), `InboundPolicy.php:69-90`; Laravel no devuelve TwiML:
  contesta ElevenLabs y una denegada cuesta ~1 min («línea no disponible», reserva de 60 s, `InboundGate.php:136-141`).
- Laboratorio: ninguna referencia al freno en `StudioVoiceLab*` (grep vacío); su tope es `voice.lab.*` (`config/voice.php:226-235`).
- Soltar: `POST /api/admin/ultron-studio/voice/brakes/{uuid}/release` (`routes/ultron-studio.php:214`,
  `StudioVoiceEvidence.php:338-359`), auditoría `voice_brake.released`. No hay orden para volver a echarlo a mano: solo lo
  echan los disparadores (`VoiceReconciler`, `VoicePostCall`, `VoiceWebhookHealth`, `VoiceHangup`, `TwilioUsageAlert`,
  `InboundGate`, el job). En el CRM local no encontré pantalla que llame a `voice/brakes`.
