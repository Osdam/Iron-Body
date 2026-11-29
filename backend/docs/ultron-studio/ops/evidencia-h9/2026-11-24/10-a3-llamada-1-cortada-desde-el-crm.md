# A3, llamada 1: marcada, contestada por algo mudo y cortada desde el CRM (24-11-2026)

Autor: lead.

Toda la investigación fue de solo lectura:
- la vigía de `voice_calls`, cada 5 s;
- `voice_call_events`, la base y los registros de voice, Laravel y nginx;
- Twilio, con el mismo GET `Calls.json` de la conciliación y la clave restringida L;
- ElevenLabs, con un GET de la conversación.

Marcas: [C] comprobado; [L] código desplegado (`dad258f5`); [H] hipótesis.

## 1. La secuencia [C]

| UTC | Qué | Fuente |
|---|---|---|
| 17:32:31–32 | La cuenta 27 pide la saliente al canario …6026: `POST /api/admin/voice/calls` → 202, desde un navegador de Mac (IP 186.82.x.x). Reserva de 960 500 µUS$; publicación seq 1; spec `2474d9e8821e` | nginx; evento 1 `outbound_requested` (admin 27); `voice.outbound.requested` |
| 17:32:33 | ElevenLabs acepta (HTTP 200, `started`) y la fila pasa a `dialing` | evento 2 `outbound_started`; `voice.outbound.result` |
| 17:32:33–17:33:00 | **Suena en la red unos 27 s** | Twilio: `start_time` 17:33:00 |
| **17:33:00** | **Twilio la da por CONTESTADA** (`completed`, `outbound-api`, de …5483 a …6026) | Twilio `Calls.json` |
| 17:33:00 en adelante | Sofía dice su apertura en el segundo 0: «Hola, te habla el asistente virtual de Iron Body Workout, un sistema de inteligencia artif…». **El otro lado no dice nada: 0 turnos** | ElevenLabs: 1 turno, `agent` |
| **17:33:24–25** | **«Cortar la llamada» en el CRM**: OPTIONS a las 17:33:24 y `POST /api/admin/voice/calls/<uuid>/hangup` → 200 a las 17:33:25, desde **el mismo navegador y la misma IP** que la pidió. Evento 3 `hangup_requested`, actor **admin 27**; Twilio responde 200, `carrierStatus: completed` | nginx; `voice_call_events` |
| 17:33:24 | Twilio cierra la llamada: **24 s** de duración contestada | Twilio |
| 17:33:29–30 | Post-llamada de ElevenLabs: `done`, 25 s, «Call ended by remote party», sello verificado, 0 violaciones; guarda `clean` | eventos 4 y 5; API de ElevenLabs |
| 17:35:09 y 17:36:01 | Dos peticiones más de la cuenta 27, **denegadas** por `frequency_exceeded` y `daily_cap_reached`, como debe ser | `voice.outbound.denied` |
| 17:40:06 | La conciliación la ve: `known 1`, `unknown 0`, `canary ok` | `voice.reconcile` |

## 2. Quién cortó [C][L]

**Una persona con la sesión de la cuenta 27, con el botón «Cortar la llamada» del CRM**, 52 s después de pedirla y 24 s
después de que la contestaran.

- **Lo que firma cada camino** (`VoiceHangup.php:98` y `:186`): los cortes automáticos firman `actor_type: system`; son el
  plazo del job, la conciliación, el freno y `voice:hangup`, que pasa `null`. Solo el controlador del CRM
  (`VoiceCallController.php:98`) pasa la cuenta de la sesión.
- **El rastro de nginx:** la petición del corte va justo después de su preflight y sale del mismo navegador que pidió la
  llamada.
- **Lo que no actuó:** ningún freno (`voice_brakes` sin filas hoy) ni ninguna línea `voice.outbound.dial_deadline`.
- **Ningún proceso del lead:** la vigía solo hizo SELECT.

## 3. Si llegó a Twilio y si se marcó [C]

**Sí a las dos.** Twilio creó la llamada (`CA74e11c…`), la hizo sonar unos 27 s, la contestaron a las 17:33:00 y duró
24 s. Por eso Sofía habló. Lo que contestó no dijo nada.

## 4. Por qué no sonó el teléfono [H]

La pauta dice dos cosas:
- **El teléfono era alcanzable.** La red lo hizo sonar 27 s; si hubiera estado apagado o sin cobertura, el buzón
  contesta en pocos segundos.
- **Al no contestar, saltó el buzón de voz.** Lo que contestó estuvo mudo, sin ningún turno del otro lado. Es lo que
  pasa cuando el buzón ya dio el saludo como audio previo o graba en silencio.

Eso encaja con que el teléfono silenciara una llamada de un número que no está en los contactos. Puede ser «Silenciar
desconocidos» o un modo de concentración o «No molestar» del iPhone, o un filtro de spam del operador. Twilio no
garantiza en Colombia que se vea el …5483.

Lo demuestran dos cosas que solo se ven en el …6026:
- en «Recientes», una llamada perdida o silenciada entre las 12:32 y las 12:33 de Bogotá, con el número que mostró;
- en el buzón de voz, un mensaje de unos 24 s con la voz de Sofía diciendo «Hola, te habla el asistente virtual de Iron
  Body Workout…».

## 5. El estado que deja [C]

- **Cupo del día:** gastado (1/1). **Frecuencia del …6026:** 1 intento en 7 días móviles. Hoy ya no se puede llamar, y
  en los próximos 7 días solo cabe un intento más a ese número (`VOICE_FREQUENCY_PER_WEEK` = 2).
- **Salientes:** siguen encendidas, solo en canario. El cierre que autoriza A3 (`salientes off`, la expectativa a
  «fase2» y el nuevo reconocimiento) **no se ha hecho**: el propietario pidió no modificar producción.
- **Sin freno ni incidentes nuevos.** Solo sigue abierto el #8.
- **Coste:** reserva de 0,9605 US$; Twilio, 24 s contestados (su precio aún no ha llegado); ElevenLabs, `costRaw` 177.
- **Registros:** dos `production.ERROR` son **del lead**, de sondas de solo lectura que fallaron. El de las 16:08:13 fue
  por «$nombre»»; el de las **17:38:58**, porque la sonda buscó la clase `App\Models\VoiceCall` en lugar de
  `App\Models\Voice\VoiceCall`. Ninguno tocó nada.

## 6. El hallazgo del propietario: HIPÓTESIS, no causa demostrada [P]

El 24-11, después de la investigación, el propietario encontró **activado en su iPhone el filtro de llamadas no
deseadas**. Dejará el filtro desactivado en la próxima prueba. Pide que conste **como hipótesis y no como causa
demostrada**.

- **Lo que la apoya [C]:** la red hizo sonar la llamada unos 27 s, se descolgó en silencio (0 turnos del otro lado) y
  el teléfono no sonó. Es la pauta de un número desconocido silenciado o filtrado por el teléfono que acaba en el buzón
  o en un contestador. Que se marcó lo dicen Twilio y ElevenLabs.
- **Lo que falta para demostrarla:** en el …6026, la entrada de «Recientes» de las 12:32–12:33 del 24-11 y, sobre todo,
  un mensaje en el buzón con la voz de Sofía. Si la llamada del 25-11, con el filtro desactivado, suena y la contesta
  una persona, la refuerza, pero tampoco la demuestra.
- **Lo que no cambia:** el corte lo pidió una persona desde el CRM (§2), y la llamada se marcó y la contestaron (§3).

## 7. La frecuencia que queda para el …6026 [C][L]

- La regla (`VoiceFrequency.php:13-23`, `:80`): 1 al día y 2 en 7 días móviles. Cuentan también `hung_up` y
  `no_answer`.
- La configuración de producción (`config('voice.outbound.frequency')`): `{"per_week":2,"week":"rolling"}`.
- **Hoy:** agotado. **El 25-11:** cabe un intento, el segundo de esa ventana.
- **Después:** ninguno al …6026 hasta que la llamada del 24-11 salga de los 7 días, el **01-12-2026 a las 12:32 de
  Bogotá**.
- Por eso **el 25-11 es el último intento posible a ese número antes de la presentación del viernes 27-11**. Si se
  quiere margen, la única vía es un **segundo teléfono canario**: otra persona, con su consentimiento, registrado por P
  y autorizado y activado por B.
