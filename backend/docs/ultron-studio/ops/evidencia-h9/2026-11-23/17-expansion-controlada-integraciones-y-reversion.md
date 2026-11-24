# Preparación de la expansión controlada, estado de las integraciones y procedimientos de reversión

**Fecha:** 23-11-2026, 21:50 UTC (4:50 p. m. en Bogotá). **Autor:** lead. **Alcance:** planificación y lecturas de solo
lectura. No se ha ampliado ningún cliente, no se ha publicado ninguna versión del Studio, no se ha activado ninguna
estrategia comercial y no se ha hecho ninguna llamada.

Marcas: **[C]** comprobado ejecutando · **[L]** leído · **[S]** suposición.

## A. La expansión controlada (unidad 7 y lo que la rodea)

### A.1 Qué es la unidad 7 (PT-15)

`cierre/planes-condiciones` `a994b050`, más la prueba de PT-12 (`14a99e69`). Frente a la unidad 6 son 11 ficheros, 9
fuera de `docs/`:

- `routes/marketing.php`, `config/automation.php` y `AppServiceProvider`: la comprobación de borradores (`ai/check`)
  pasa a su propio cupo (60 por minuto) y deja de gastar el del asesor (120 por minuto).
- `CommercialTurnPolicy` (C-1, Enmienda A4-6): una petición de la lista de planes vale solo si la frase acaba ahí.
  «¿Qué planes tienen sauna?» o «¿Los precios incluyen IVA?» preguntan una característica y las contesta el modelo.
- Cinco pruebas y una fixture.

Estado [C]: fusión de prueba sobre la unidad 6, con un único choque, el previsto, en un documento
(`ULTRON_STUDIO_H5_CONTRACT.md`); ningún fichero de producto coincide con los que tocaron los compiladores 6 y 7. Su
rama de despliegue se arma cuando la unidad 6 esté desplegada (su primer padre tiene que ser lo que sirva producción).

### A.2 Condiciones previas a ampliar el asesor o las estrategias comerciales

| # | Condición | Estado el 23-11 | De quién depende |
|---|---|---|---|
| 1 | **La congestión de la cola de avisos (PENDIENTE OBLIGATORIO, orden del propietario).** Tres oleadas diarias de unos 4 100 avisos a socios (18:30, 19:00 y 20:00 UTC) ocupan unos 16 minutos la cola por la que arranca el turno del asesor | Medido [C] (evidencia 13, [4]). Sin resolver. Hoy no afecta: el asesor solo atiende la conversación canaria | Decisión del propietario sobre cómo resolverlo; después, backend y devops. No es parte de las unidades 4 a 7 |
| 2 | PT-17: el turno de planes supera sus umbrales en el laboratorio | Compilador 7 desplegado; medición pendiente (unos US$ 0,81; hoy quedan US$ 0,40 del tope diario) | Autorización del propietario para medir; después, su lectura de 5 muestras |
| 3 | Versión 4 publicada en canario y quinta prueba real, tres turnos | Aprobada y sin publicar | Propietario (publica quien no la creó) |
| 4 | Unidad 7 desplegada | Sin preparar como commit; fusión de prueba hecha | Autorización del propietario |
| 5 | Texto legal de las autorizaciones de contacto, por finalidad | No existe: registrar y confirmar responden 409 | Propietario y su asesoría |
| 6 | Llaves de autorizaciones y quejas repartidas a cuentas con nombre (nunca al rol Entrenador) | Solo las tiene Super Admin (4 cuentas activas) | Propietario |
| 7 | Plantillas de WhatsApp aprobadas por Meta para cualquier mensaje que inicie el negocio | En el Studio hay 0 plantillas: no hay nada enviado a Meta | Propietario (redacción y envío a Meta) y la aprobación de Meta |
| 8 | Periodo de observación en modo sombra antes de cualquier envío real (≥ 7 días, P9-11) | La automatización corre en modo sombra con 0 trabajos y 0 estrategias publicadas: el periodo no ha empezado | Propietario decide cuándo empieza y con qué estrategia |
| 9 | Envíos y llamadas abiertos en el código | Cerrados por constante (`SENDS_ENABLED_IN_CODE` y `CALLS_ENABLED_IN_CODE` en `false`) | Autorización específica del propietario para cada apertura |

**Un efecto de la unidad 7 que hay que tener presente [L].** Con C-1, una pregunta que mezcla la lista con otro tema
(«¿Qué planes tienen y abren los domingos?», el escenario combinado E-006 de la medición) deja de recibir la lista
del servidor y la contesta el modelo por el camino normal. Por eso la medición de PT-17 se hace **antes** de desplegar
la unidad 7, y después de desplegarla hay que volver a medir el turno de planes antes de ampliar nada.

### A.3 Controles que ya protegen una ampliación [C]

- El asesor solo atiende a quien esté en su alcance: hoy, una conversación canaria; el resto recibe «fuera de alcance».
- Freno del asesor, suelto, y vigía de turnos cada 5 minutos (0 incidentes hoy).
- Una queja frena 30 días el contacto comercial y de cobranza (comprobado con el código desplegado).
- Autorizaciones de contacto bloqueadas sin texto legal.
- Límites por minuto en las puertas internas: 120 para el asesor y 600 para los avisos.
- Presupuesto del laboratorio: US$ 2 al día, US$ 0,50 por ejecución.
- Cuatro ojos: nadie aprueba, da el veredicto ni publica una versión que creó.

## B. Estado de las integraciones (23-11-2026, lecturas de solo lectura)

| Integración | Estado | Evidencia de hoy | Pendiente |
|---|---|---|---|
| WhatsApp (Meta) | Funciona | 120 entregas de Meta, las 120 respondidas con 200 y procesadas; ninguna perdida en los cortes del servidor | Plantillas para mensajes iniciados por el negocio: 0. El CRM casi no registra respuestas del personal |
| n8n | Funciona | Puertas internas con sus códigos; unos 12 300 avisos al día enviados (0 sin enviar hoy) | La tarea de bienestar agota el minuto en su primera llamada y responde al reintento |
| Asesor de WhatsApp (ULTRON) | Solo en canario | Compilador 7; la canaria recibe el asesor anterior hasta publicar una versión nueva | Medición de PT-17, publicar la versión 4, quinta prueba real |
| Twilio (códigos de acceso) | Conectado | El monitor lo da por «conectado, solo OTP» | El saldo solo lo ve el propietario en su consola |
| Twilio Voice | Sin configurar | Sin subcuenta, número, clave de voz ni número importado | Pasos del propietario del runbook de la primera llamada |
| ElevenLabs (Sofía) | Encendido y verificado | Clave y tres secretos presentes; 4 agentes; 2 perfiles aprobados; laboratorio hablado encendido | Recomendado rotar la clave; ninguna publicación de voz |
| Wompi (pagos en línea) | Sin cambios | 13 rutas registradas; el pago se aplica en la misma petición del aviso de Wompi; 18 cobros registrados hoy por todos los medios | — |
| Factus (factura electrónica) | Sin cambios; **sin verificar a fondo** | El proceso de facturación está activo; 22 rutas; en la tabla hay 1 646 facturas en estado «pending» y 54 validadas | No se investigó por qué hay 1 646 pendientes: queda para el propietario como dato, no como diagnóstico |
| Firebase (avisos a la app) | Funciona | Unos 290 avisos de bienestar enviados por pasada; algún aviso a un dispositivo ya sin registro | — |
| OpenAI (motor y laboratorio) | Funciona | Modelo `gpt-4.1-mini`; hoy US$ 1,6005 de 2 | — |
| Servidor (Hostinger) | Estable desde las 19:19 UTC | Dos cortes bruscos hoy, de origen externo (evidencia 13) | Solo el panel del proveedor dice la causa |
| Copias de la base | Funcionan | Copia diaria (hoy 08:16 UTC, 51,5 MB, legible) y prueba de restauración semanal (hoy 09:30 UTC) | — |

## C. Procedimientos de reversión vigentes

Cada despliegue dejó su respaldo. La vuelta atrás se hace dentro de `tmux`, como root, y **en orden inverso al de
despliegue**: el guion exige que producción sirva el commit que se va a deshacer.

| Orden para deshacer | Despliegue | Orden exacta |
|---|---|---|
| 1.º | Unidad 4 (`3caa1ba9`, 21:23 UTC) | `bash /root/deploy-cierre-lote.sh f4a868eb 3caa1ba9 /root/cierre-lote-4/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-20261123-212226` |
| 2.º | Compilador 7 (`f4a868eb`, 20:10 UTC) | `bash /root/deploy-cierre-lote.sh 5f4a44a4 f4a868eb /root/cierre-pt-17c/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-20261123-200927` |
| 3.º | Compilador 6 (`5f4a44a4`, 17:38 UTC) | `bash /root/deploy-cierre-lote.sh cabc4138 5f4a44a4 /root/cierre-pt-17b/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-20261123-173719` |
| 4.º | Unidad 3 (`cabc4138`, 05:17 UTC) | la de su evidencia (`06-despliegue-de-la-unidad-3-pt17.txt`), con el respaldo `cierre-lote-20261123-051710` |

Qué deshace y qué no la vuelta atrás de la unidad 4: repone el código y las cachés de `f4a868eb`; la tabla
`outreach_consents` se borra solo si está vacía (hoy lo está) y, si tuviera filas, se conserva y el código anterior la
ignora. No hay más datos que deshacer.

Las unidades 5 y 6 están preparadas en ramas locales sin subir (`despliegue/u5-pt16` `1a45a9a2` y `despliegue/u6-voz`
`1a64ed08`): descartarlas no toca producción.
