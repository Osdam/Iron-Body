# La publicación de la voz en canario, el canario …6026 y el smoke 4a (24-11-2026)

Autor: lead. Base: runbook de la primera llamada (pasos 11 a 14), Enmiendas 20 y 22, y la evidencia 07.

Marcas:
- [C]: leído en producción, en solo lectura, salvo el smoke, que escribe y deshace lo que se describe en §3.
- [L]: leído en el código desplegado (`dad258f5`).
- [P]: lo que dice el propietario.

## 1. Lo hecho en el CRM [C]

| Paso | Quién | Cuándo (UTC) | Resultado |
|---|---|---|---|
| Veredicto del laboratorio (sesión `d2294e47`) | Cuenta 38 («QA ULTRON - Revisor») | 16:12:52 | `approved`. La sesión la abrió la 27 y la versión la escribió la 32: cumple los cuatro ojos. El informe de quien probó quedó guardado |
| Publicación de la voz en canario | Cuenta **27** (Super Admin) | 16:17:50 | Publicación 1, seq 1, `publish`, `canary`. Agente 6 (`publication`) con la huella **`2474d9e8821e…`**, la misma del laboratorio (P-19). `lab_gate`: `required`, `approved`, sesión `d2294e47` |
| Canario de voz …6026 (país 57, consentimiento sí) | Lo registró la 27; lo autorizó y lo activó la 38 | Activado a las 16:26 | `active`. Es **el único canario de voz activo** |

## 2. Comprobaciones posteriores a la publicación [C]

Se hicieron entre las 16:30 y las 16:35 UTC.

- **Mando y telefonía:**
  - constante abierta;
  - salientes sí, en canario, cupo 1/día, 2,00 US$/día y Twilio Voice sí; entrantes no;
  - identidad compartida ADMITIDA;
  - doctor: `cadena=canary:ok,rest:none`, freno suelto, `cupos=1/0/2000000`; el número verified y COMPARTIDO; el
    proveedor ELEVENLABS_VERIFIED;
  - programador 53 3 5; 14 workers, `ironbody-voice` en RUNNING; cola voice: 0.
- **Conciliación:**
  - las pasadas programadas de las 16:00, 16:10, 16:20 y 16:30 dan `carrier: listed`, 0 desconocidas y `drift.canary`
    `ok` desde las 16:20; `reconcile.number`: `outbound_only`, observado = esperado = `unassigned`;
  - una pasada en seco mía a las 16:30:40 dio `unreachable`, segundos después de la programada; repetida a las
    16:30:57, `listed`. Fue momentáneo.
- **Monitor del H7 en seco:** `publication`, `integrations` (voice `authorized`), `queues` y `prompts`, las cuatro OK. Las
  pasadas de las 16:00 y las 16:30 salieron sin fallos.
- **Errores:** 1 `production.ERROR` desde las 15:30:07, a las **16:08:13**, de **mi propia sonda** de solo lectura. Su
  primera versión falló al leer «$nombre»: PHP tomó «»» como parte del nombre de la variable. No tocó nada.
- **Incidentes abiertos:** solo el #8 (`integrations_drift`, evidencia 06 §2).
- **E22-8:** igual. El secreto `twilio_token_account_AC936142bc…` lo usa solo el número (`phone_numbers=1`; tools 0,
  agents 0). El agente publicado no lo usa.
- **Twilio** (`h8-twilio-check.sh`, con la clave restringida):
  - **APTA · cuenta principal**; la clave no puede leer mensajes (401); 0 llamadas en la cuenta;
  - su AVISO de que la importación debe estar hecha «con una API key SK… restringida» es anterior a la Enmienda 22.
    El número se importó con el Account SID y el Auth Token principal (E22-1), y por eso la cláusula del origen de A3
    cambia (E22-9).
- **Planes:** 0 cambios desde el veredicto (16:12:52). Sin deriva del catálogo, y se cumple B-2 «nadie edita planes
  hasta colgar», de momento.
- **Llamadas:** 0 filas en `voice_calls`.

## 3. Smoke del H8, fase 4a [C]

Se instaló por el método de `RUNBOOK_M1.md:221-223`:
- 4 ficheros de `origin/main` `b0105991` en `/root/smoke-p-h8` (600 root), con la huella COMPLETA comprobada a los dos
  lados: `smoke-run-h8.sh` `c738f96b39ed8b71…`, `smoke-h8.py` `a75c9ab67c723336…`, `smoke-h6.py` `29f67d84…` (la de
  `RUNBOOK_H9.md:84`) y `presupuestos-h8.json` `2e495a75…`;
- se ejecutó `SMOKE_WORKDIR=/root/smoke-p-h8 SMOKE_PHASE=4a`, en tmux, de las 16:31:33 a las 16:33:11;
- al terminar, el smoke borra sus copias.

**Resultado: código 1 · 48 OK · 1 FALLO · 5 OMITIDO.**

- **Omitidos (5), por diseño de la fase 4a:** publicar, promover, abrir, cerrar y juzgar una sesión del laboratorio. El
  smoke no escribe.
- **Sin ningún cambio en producción:**
  - recuento exacto de las 34 tablas igual antes y después: ninguna escritura, agente, instantánea ni evento de llamada;
  - incidentes «1 1, los mismos»; cola voice 0;
  - en el canal voice, solo los rechazos esperados de las rutas públicas; 0 ERROR durante el smoke;
  - 0 respuestas 429 y 0 5xx;
  - cuerpos sin datos prohibidos, y «no-store, private» en las 131 respuestas;
  - presupuestos de rendimiento: 11 de 11 OK.
- **La cuenta 32** (la del smoke) se activó solo durante el smoke y volvió a reposo: inactiva, sesiones borradas y token
  rechazado (403).
- **El FALLO** es el de la línea 19, «el número de voz, el id importado y la subcuenta de Twilio puestos, y el número no
  es de WhatsApp». `smoke-h8.py:436-437` exige `collidesWithMessaging is not True`. El smoke es del 11-11, anterior a la
  **Enmienda 20**, en la que el propietario decidió que el origen sea el número visible de WhatsApp (…5483) con la
  identidad compartida.
  - Producción está exactamente como manda E20: `collidesWithMessaging: true`, `check: verified` y `sharedWithMessaging`
    con `declared: true` y `admitted: true`. La guarda que de verdad decide es `VoiceNumberGuard::sharedIdentity()`.
  - Ningún documento preveía este FALLO. El runbook exige «el smoke 4a sin FALLO» (paso 12).
  - **No se cambia la expectativa del smoke.** Lo decide el propietario: aceptarlo como explicado por E20, o enmendar
    `smoke-h8.py` para que acepte la colisión solo si la identidad está declarada y admitida (commit con revisión y su
    autorización).

## 4. La regla de cuatro ojos de la publicación [C][L]

**Publicó la cuenta 27.** Mi aviso de que la 27 no debía publicar llegó después de la publicación. Al afinarlo:
- **El control previo del runbook** (paso 11, PT-14: «que quien va a publicar no cambió el nombre ni los beneficios de
  esos planes») **lo cumple**. Los textos comerciales son solo `name` y `benefits` (`Plan::COMMERCIAL_TEXT_FIELDS`), y
  la 27 no cambió ninguno de los planes del catálogo. Sus cambios fueron:
  - `active`, `features` (un campo distinto de `benefits`), `access_classes`, `benefit_only` y las capacidades de IRON
    IA;
  - y guardados sin diferencias.
- **La frase general** «Publica alguien que NO haya escrito **ni puesto a la venta** ninguno de esos planes» **no la
  cumple** con «Evolution» (id 11). La 27 lo reactivó el 16-10 (`active` no → sí), antes de PT-14. El servidor solo
  registra la autoría desde PT-14 (`commercial_text_by` y `commercial_sale_by`), así que no lo impidió.
- Lo decide el propietario: aceptar la excepción, o republicar con una cuenta que cumpla (2, 31 o 39).

## 5. B-2: los planes que leyó quien dio el veredicto

El veredicto (16:12:52) es anterior a mi lectura de los planes (evidencia 07 §3). Esa lectura [C] dice:
- 11 planes con su precio de la base;
- «PROMO X4» retenido por la guarda del nombre;
- 70 beneficios omitidos;
- ningún texto con instrucciones.

El runbook encarga esa lectura a B. Falta que la cuenta 38 confirme que la leyó.

## 6. E22-11

**Nuestros datos no pueden acreditar la causa** (Enmienda 22, «Añadido del 24-11-2026 (3)»). Sirve **uno** de estos
documentos de Twilio:
1. **El correo de Twilio del 06-11-2026** a la dirección de la cuenta sobre la suspensión o el saldo: suspensión por
   saldo, saldo bajo o insuficiente, o el recibo de un pago o una recarga. Tiene que tener fecha y hora.
2. **El registro del pago o de la recarga del 06-11-2026** en la consola de Twilio (Billing, historial de pagos), a la
   hora de la reactivación (15:40:49 en la zona horaria de la consola) o justo antes.
3. Si no hay ninguno de los dos, **la respuesta escrita del soporte de Twilio** a las tres preguntas de E22-11.

Basta con que el propietario diga qué documento es, con su fecha, hora y tipo, y sin datos de la tarjeta.

## 7. Estado de los requisitos de A3

**Cumplidos [C]:**
- la publicación en canario con la huella del laboratorio aprobado;
- el canario …6026, único y con los cuatro ojos;
- las salientes en canario, con cupo 1 y 2,00 US$;
- la identidad ADMITIDA; el freno suelto; 0 desconocidas;
- los monitores en verde; E22-8 sin señal; Twilio APTA; 0 cambios de planes; 0 llamadas.

**Pendientes:**
1. E22-11: uno de los documentos de §6.
2. La decisión sobre el FALLO del smoke (§3).
3. La decisión sobre la publicación por la 27 (§4).
4. La confirmación de la 38 (B-2, §5).
5. El aviso a recepción de que una devolución de la llamada suena en la línea del gimnasio (E20, apartado F).

**Justo antes de llamar** (paso 14), con su lectura:
- día y hora legales;
- el saldo de Twilio (el propietario);
- `number.check=verified` con menos de 2 h;
- E22-8;
- planes sin cambios y un solo canario.
