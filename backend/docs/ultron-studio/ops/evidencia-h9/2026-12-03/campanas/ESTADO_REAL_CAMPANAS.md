# Campañas automáticas (Hito 9) · estado real y camino mínimo

03-12-2026, 18:40 UTC. Todo en solo lectura: no se desarrolló, configuró ni envió nada.

**Corrige la versión de las 18:20 en un punto.** Las plantillas de Meta **NO** usan el conector de pruebas. En producción el driver efectivo es el real (`graph`): el `fake` configurado se ignora fuera de las pruebas (`WhatsappTemplateClientFactory::effectiveDriver`).

## Evidencias

| Fichero | Qué contiene |
|---|---|
| `1-estado-campanas.txt` | Constante, banderas y datos |
| `1b-estado-campanas.txt` | El mismo estado que pinta el panel del CRM |
| `2-meta-plantillas.txt` | Driver efectivo `graph`, WABA presente y ningún problema de configuración (comprobado sin llamar a Meta) |
| `3b-camino-minimo.txt` | Canarios, llaves por cuenta, personas, precios, textos legales, plantillas y autorizaciones |

**Pruebas sobre el código de producción (22f655d5):** `tests/Feature/Outreach/{W9,Run,Guards,B9Cierre}`, 364 pruebas y 21 590 aserciones en verde, 15 omitidas por diseño.

## Terminado y desplegado (no se reconstruye)

- **Motor:** sombra, programador, monitor y frenos.
- **Gobierno de estrategias:** simulación, cuatro ojos y publicación en canario y promoción.
- **Plantillas del Studio** y su envío a Meta.
- **Los tres canales en producción:** asistido, WhatsApp por plantilla y voz (el servidor los da por desplegados, `live: true`). El RUNBOOK_H9 §5 está desactualizado en esto: dice que W9 y V9 no estaban desplegados.
- **Cliente real de Meta:** WABA y token configurados.
- **Pantallas del CRM:** panel, estrategias, plantillas, bandeja asistida y autorizaciones de contacto (`ca-consents`).
- **Mandos:** `h9-outreach-scope.sh` y `ultron-studio:template-meta-check`.

**Probado en real: nunca.** 0 envíos, 0 plantillas en Meta, 0 estrategias. El primer uso real será el canario, que está diseñado para eso.

## Lo que impide hoy activar

**Los tres bloqueos del panel:**

1. **Sombra.** No hay ninguna estrategia publicada.
   - 0 vínculos de personas.
   - #27 y #26 no tienen registro de persona (identidad): hay 3 perfiles laborales y ninguno con su nombre.
   - 0 plantillas.
2. **Asistido.** Faltan 7 días de sombra sin hallazgos (P9-11, compromiso contractual: el código no lo impone) y la decisión P9-12.
3. **WhatsApp.**
   - Ninguna plantilla aprobada por Meta, ni su correspondencia registrada.
   - Falta el commit `outreach(sends-open)`.
   - Falta el modo en vivo. Solo lo enciende `asistido on`, y `canal whatsapp on` lo exige.

**Bloqueos que el panel no enseña:**

- **0 canarios de WhatsApp.** Solo hay 1 canario de voz.
  - Una estrategia en canario solo alcanza canarios activos de su canal, así que hoy no llegaría a nadie y nunca reuniría la evidencia para promover.
  - Como máximo puede haber 3 canarios activos (`integrations.canary.max_active`).
- **0 autorizaciones de contacto, y hoy no se puede registrar ninguna.**
  - No hay texto legal para ninguna finalidad, así que el registro responde 409 `consent_legal_text_missing`.
  - Todo contacto por WhatsApp, también el de los canarios, exige una autorización confirmada para su finalidad (`PolicyLadder`: `no_consent_for_purpose_channel`).
- **#26 no puede hacer de segunda persona.** No tiene `ultron.strategies_edit`, `strategies_publish`, `strategies_rollback`, `person_bindings_manage`, `meta_templates_submit`, `consents_record` ni `consents_confirm`. Otras 3 cuentas activas, además de #27, sí las tienen.
- **Precios de WhatsApp a 0.** El presupuesto en US$ no limita nada; solo limita el cupo de mensajes.

## Qué falta, por tipo

| Tipo | Qué |
|---|---|
| **Desarrollo** | Nada para WhatsApp. El commit `sends-open` es la apertura prevista por diseño: la constante y las dos guardas que hoy fijan `false` (`OutreachStopAndGateTest:63-66` y `OutreachStaticGuardsTest:125-130`). La voz depende de Sofía (H8) y queda fuera del camino mínimo. La **carga masiva de autorizaciones no existe**: hoy se registran una a una en el CRM y otra persona las confirma. Una carga masiva sería desarrollo nuevo y no se propone. |
| **Autorización del propietario** | El arranque de vínculos. Las llaves de #26 o la designación de otra segunda persona. El visto bueno legal y los textos. El registro de los canarios de WhatsApp. El commit `sends-open`, su revisión de seguridad y su despliegue. Encender el asistido y WhatsApp. P9-11 y P9-12. |
| **Configuración y datos** | Las identidades de las dos personas. La plantilla y la estrategia en el CRM. La aprobación de Meta y su correspondencia. Los textos legales (`OUTREACH_CONSENT_LEGAL_*`). Los precios por mensaje de Colombia. Las autorizaciones de los canarios y, después, las de los socios. |

## Camino mínimo

### Día 0

1. **Personas.**
   - Localizar o dar de alta el registro de persona del propietario y de la administradora (Personal, por documento).
   - La administradora fija **su propia** contraseña en #26.
   - El propietario decide si #26 recibe las llaves que le faltan o qué otra persona hace de segunda.
   - El lead ejecuta el arranque por consola con la autorización escrita.
2. **Plantilla.**
   - Una persona la crea, otra la aprueba y se envía a Meta.
   - Cuando Meta la aprueba, se registra la correspondencia: `ultron-studio:template-meta-check`, primero en seco.
3. **Estrategia** (vencimientos). Se crea, se simula, la aprueba otra persona y se publica en canario. **Empiezan los 7 días de sombra.**

### Días 1 a 7, en paralelo con la sombra

4. Visto bueno legal (P9-22) y texto legal de la finalidad. Lo configura el lead con orden expresa.
5. Hasta 3 canarios de WhatsApp. Tienen que ser personas que existan como socios o prospectos y que cumplan la condición de la estrategia. Sus autorizaciones se registran y se confirman.
6. Commit `sends-open` y revisión de seguridad, listos para desplegar.
7. Decisiones:
   - P9-12: quién atiende la bandeja y con qué cupo;
   - cupo y presupuesto de WhatsApp;
   - precios por mensaje.

### Día 7 o después, con la sombra sin hallazgos

8. Desplegar `sends-open` (E.1). Después:
   - `asistido on --cupo=N`, que pone el modo en vivo;
   - `canal whatsapp on --cupo --presupuesto --precio-marketing --precio-utilidad`.
9. Canario de al menos 24 h. Para promover hacen falta:
   - al menos 3 contactos en vivo (configurable hasta 1);
   - 0 negativas;
   - 0 trabajos ambiguos;
   - opt-out ≤ 5 %.
10. **Promover.** Lo hace una persona distinta de la autora. A partir de ahí la estrategia alcanza a toda la audiencia **con autorización confirmada**. El alcance real crece a medida que recepción registra autorizaciones.

**Mínimo realista:** unos 8–9 días desde el arranque, más lo que tarden Meta (normalmente menos de 48 h) y la asesoría legal.
