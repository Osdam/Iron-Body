# Dictamen técnico único: integración y despliegue de la revisión `.7` (28-11-2026, Bogotá)

Autor: lead. Lo pidió el propietario en «CLAUDE CODE — DECISIÓN DE CONTINUIDAD Y LIBERACIÓN CONTROLADA DE ULTRON STUDIO»: un único dictamen tras los informes de los agentes `reviewer` y `devops`, antes de cualquier merge, despliegue o publicación. **No se ha ejecutado ninguno de los tres.**

Fuentes: la revisión independiente de riesgo en producción (`reviewer`, solo lectura, una ronda), el guion de despliegue (`devops`, solo lectura) y las comprobaciones del lead en producción (solo lectura) del 29-11 entre las 00:23 y las 01:10 UTC.

## 0. Una corrección de alcance

**El asesor ULTRON solo atiende a la conversación canaria.** `ultron:prompt-trace --json` da `canaryConfigured: true` y `key: canary`; sus últimos turnos son del 22-11. Los clientes reales no pasan por el asesor ni por el flujo de n8n. «Legacy» es el modo con que el asesor responde a la canaria (`compiler_changed`), no «lo que reciben los clientes».

Consecuencia: cambiar el flujo S3 solo afecta a la canaria. Lo que afecta a todo el WhatsApp del CRM son los ficheros compartidos que la `.7` modifica: `WhatsappOutboxService`, `ProcessMetaWebhookEvent`, `MarketingMessageDispatcher`, `SendUltronEventToN8n` y el comando `RetryWhatsappOutbox`.

## 1. Bloqueantes reales

**De código: ninguno.** Veredicto del revisor: GO CON CONDICIONES. Leyó el diff real (`dcd0f16a..d3d4c7fe`, 40 ficheros de `app/` y `n8n/`), ejecutó el flujo S3 antiguo y el nuevo con un mismo turno Legacy (22 salidas de nodo, 0 distintas) y `OutboxDeliveryTest` (15 pruebas).

**Tres riesgos de producción, que cambian el comportamiento ante fallos de TODO el WhatsApp:**

| Id | Qué pasa con la `.7` | Antes (producción hoy) | Corrección mínima |
|---|---|---|---|
| I1 | Un fallo de red hacia Meta (timeout, DNS) deja el saliente `dead` con `delivery_outcome_unknown`, sin reintento, en cualquier mensaje: respuesta, envío manual o aviso de pago. `marketing:retry-outbox` no lo toca. `WhatsappOutboxService.php:276-285` | Se reprogramaba hasta 4 intentos | Aplicar el tratamiento nuevo solo al camino diferido del asesor (`metadata.outbox_deferred`); el resto, como hoy |
| I2 | Si un worker muere a mitad de un entrante, el mensaje tarda de 10 a 15 minutos en recuperarse: el cerrojo dura 300 s y el reintento llega a los 120 s. `ProcessMetaWebhookEvent.php:71`; margen cero en `SendUltronEventToN8n.php:56` | Se reprocesaba a los 120 s | `expireAfter` por debajo del `retry_after` de cada cola |
| I3 | `recoverReceipts()` corre antes del bucle de reintentos y sin protección (`RetryWhatsappOutbox.php:40`). Nada del outbox nuevo se ha ejecutado en PostgreSQL con caché y cola `database`: si su consulta fallara, cada minuto se abortaría el reintento de todo el tráfico | No existía ese paso | Que su fallo no impida el bucle, sin ocultarlo; y ejecutar las consultas en PostgreSQL antes de desplegar |

I1 es una decisión de negocio (menos duplicados a cambio de más pérdidas) que la enmienda A4-11 no describe para el tráfico que no es del asesor. La corrección mínima conserva lo que hoy hace producción.

**De proceso:** la aceptación de PT-17 no bloquea desplegar; bloquea publicar.

## 2. H9 y Meta

- **Meta: PASA** sobre el commit real `d3d4c7fe` (11 pruebas, 252 aserciones), sin tocar la guarda.
- **H9: FAIL**, como debe, hasta la integración real en `main`. La enmienda PT17-COHERENCIA-H9-1 está registrada con la aprobación expresa del propietario (A4-12 del H5, L9-127 del H9; commit `3fba11cc`). Tras el merge se ejecutan las guardas originales; no se presume el PASS.
- Las correcciones de I1 a I3 tocan ficheros atados por huella a las enmiendas (dos de los tres compartidos de WhatsApp y uno protegido por H9). Exigen una autorización documental nueva, sobre sus bytes exactos.

## 3. Seguridad de integrar en `main`

**Es segura.** Datos exactos con el candidato de hoy:

- Candidato: `3fba11ccc2e15763766f0fd1f38db584390f8d8f` (rama `fix/pt17-limite-generacion`, en el remoto).
- `main` remoto: `4b7be9dd1780226a0febdc229dbe8f760cc25482`. Su árbol es el de `dcd0f16a` (`12c6cb7c…`), el padre del paquete: el merge no tiene conflictos.
- Árbol que tendría `main`: `d3c16d78d4d108f700ad512cae36a2324ce778f2`.
- Diff: 125 rutas (75 añadidas, 50 modificadas, 0 borradas): `app` 38, `tests` 53, `docs` 32, `n8n` 2. Sin migraciones, rutas, configuración ni dependencias.
- **Automatizaciones:** el repositorio no tiene `.github/workflows`. En el servidor no hay tareas programadas ni receptores que reaccionen a GitHub, y su último `fetch` es del 25-11 a las 04:53 UTC: los cuatro pushes de hoy no lo movieron. Un push a `main` no despliega. `gh` no tiene sesión, así que no se pudo leer la configuración administrativa de GitHub (webhooks, aplicaciones); una notificación a terceros no se puede descartar, pero no puede cambiar este servidor.
- Procedimiento: `merge --no-ff` en el clon de integración, push a `main` sin fuerza y guardas originales (H9, Meta, aislamiento del motor).

**Recomendación:** integrar una sola vez, con las tres correcciones dentro.

## 4. Seguridad del despliegue de Laravel y S3

**Laravel, por E.1 (`hotfix-backend.sh`):** admite el paquete, ningún veto suyo lo impide. Reinicia los 14 workers; no toca la base. Vuelta atrás: `git checkout --detach 4b7be9d` y `queue:restart`. No pausa ni drena: se ejecuta con las colas quietas.

**Compatibilidad:** con Laravel nuevo y el S3 ya publicado, los turnos Legacy no cambian. El orden seguro es Laravel primero.

**S3 no hace falta para medir.** El laboratorio de producción ejecuta el motor en PHP, sin n8n. El cambio de S3 se puede dejar para cuando la medición pase, justo antes de publicar una versión del compilador 9. Hasta entonces no se aplica ninguna versión c9, ni a la canaria.

**El cambio de S3, cuando toque:**
- importar dos copias inactivas con la CLI de n8n: el flujo nuevo (`037595ac…`) y un gemelo del publicado hoy (`92c36932…`), que es el destino de la vuelta atrás;
- pausa de menos de 10 minutos de los consumidores `commercial` y `lab`;
- **una persona** despublica el S3 actual y publica el nuevo en la interfaz de n8n: ni la API ni el MCP sirven;
- **trampa:** un «Publish» normal sobre el S3 actual (`PT17C9S3cebafe46`) publicaría su borrador autoguardado `aa037a79`. Por eso el gemelo;
- después: un solo dueño del webhook, versión activa esperada, MCP en falso, y un turno de humo del canario.

**Línea base de producción (29-11, 01:06 UTC):** API `4b7be9dd` limpia; n8n 2.26.7; S3 activo en `0943da02` con el borrador `aa037a79`; un dueño del webhook; 0 ejecuciones en vuelo; colas vacías; `failed_jobs` 2 (los de siempre); `publication-check` en `ok`; 0 errores del 26 al 28; 14 workers; copia del 25-11 íntegra; 165 GB libres.

**Comprobaciones tras desplegar:**
1. `marketing:retry-outbox --dry-run` termina en 0 (ejercita en PostgreSQL las consultas nuevas);
2. 14 workers en RUNNING, 401 sin token y 0 `production.ERROR` nuevos;
3. monitor del H7 en seco, 4 de 4, y `publication-check` en `ok`;
4. `cache_locks` sin filas viejas, y `failed_jobs` sin `MaxAttemptsExceededException`;
5. un envío manual desde el CRM llega.

**Ventana:** evitar las oleadas de avisos (18:30, 19:00 y 20:00 UTC) y las horas 12, 16, 20 y 00 UTC; empezar justo después de :00 o :30.

## 5. Preparación de PT-17

- Autorizada por el propietario: `gpt-4.1-mini`, hasta US$ 2,00, sobre una versión nueva aprobada por la cuenta 38, que corresponda a la `.7` y sin publicar nada a clientes.
- Kit listo y comprobado sin red: `medir-pt17-c9.sh`, `medir-pt17-c9.cjs` y `aceptacion-c9.py`. Se detiene sin gastar si la versión no está APPROVED, si el laboratorio no sirve `motor-S3-c9-2026-11-25.7` con el compilador 9 y `gpt-4.1-mini`, si algún tope cambió o si el peor caso de los 9 lotes pasa de US$ 2,00.
- Orden: desplegar Laravel `.7`; crear la versión con la cuenta técnica (32); la aprueba la cuenta 38; medir; evaluar con los dos guiones; revisión humana de los 25 textos.
- Umbrales, sin cambios: 17 de 20 finales válidas del modelo, 12 de 20 primeros borradores, 0 recortes, 0 errores graves, 0 respaldos injustificados.

## 6. Lo que el lead puede hacer ya

Terminar las tres correcciones en local (sin commit), con sus pruebas y la ejecución en PostgreSQL; preparar la propuesta documental con sus huellas; preparar AUT-VOZ-3B.

## 7. Lo que exige la aprobación final del propietario

1. Las tres correcciones y su autorización documental, o aceptar I1 e I2 tal como están.
2. El merge a `main` del commit exacto resultante.
3. El despliegue de Laravel por E.1.
4. Más adelante: el cambio de S3 (con una persona en n8n), la aprobación de la versión, la publicación y la ventana de la llamada de Sofía.

## GO / NO-GO

| Acción | Dictamen |
|---|---|
| Integrar `3fba11cc` en `main` tal cual | Segura. Recomendado esperar a las tres correcciones e integrar una vez |
| Desplegar Laravel `.7` tal cual | **NO-GO** hasta resolver o aceptar I1 a I3 |
| Desplegar Laravel `.7` con las tres correcciones | **GO**, con las comprobaciones de arriba |
| Cambiar S3 ahora | **NO-GO**: no hace falta hasta que la medición pase |
| Publicar una versión | **NO-GO**: PT-17 sigue sin aceptar |
