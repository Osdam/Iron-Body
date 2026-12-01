# Unidad 7 · PASO 2 desplegado en producción · informe · 01-12-2026 (30-11, noche en Bogotá)

Autor: lead, sin agentes. Autorización del propietario (extracto literal): «autorizo el despliegue controlado del PASO 2 de Unidad 7 en producción desde main eafe5ab1, utilizando el kit final ee847434. Autorizo expresamente la sustitución de /root/deploy-cierre-lote.sh por el guion revisado con huella 7a2fc9e3…, únicamente después de verificar su integridad, respaldo y correspondencia con el procedimiento aprobado. […] Si falla una condición crítica, detente sin desplegar. Mantén preparada la reversión del paso 2. No reviertas el paso 1 sin una autorización adicional.»

## Resultado

**«LOTE DESPLEGADO SIN DESVÍOS», código 0.** Producción sirve **`eafe5ab1`** (N2) desde las 04:04 UTC, después de N1 = `fb7d5a8d`.

`POST api/internal/marketing/ai/check` tiene ya su **propio cupo: 60 por minuto** (`throttle:internal-marketing-ai-check`). Se comprobó por nginx y FPM: 422 con tope 60. El asesor conserva el suyo de 120, y no hay ningún error.

## Cronología (UTC)

| Hora | Paso | Resultado (fichero en esta carpeta) |
|---|---|---|
| 03:47 | Confirmación sobre el código integrado | Guardas más pruebas propias del paso 2: **191 de 191**, en el árbol de `main` (`22f34d08`), el mismo de la batería de la ronda 8 (`0-confirmacion-…`) |
| 04:02:03 | Previas del kit | **TODAS EN VERDE** (`1-previas.txt`): <ul><li>composición `N1..N2` exacta;</li><li>el PCRE del servidor compila los ficheros del paso 2;</li><li>producción sirve N1, con el limitador ya servido y 0 menciones en la caché de rutas;</li><li>0 errores, 0 5xx y 0 429 desde el paso 1;</li><li>clave y variable ausentes;</li><li>freno echado y 0 llamadas vivas.</li></ul> |
| 04:02:26 | Fase antes | `ai/check` **422, tope 120**. Puertas de n8n en sus topes. API, CRM y web responden; pagos y Legacy/Studio en su estado (`2-fase-antes.txt`) |
| 04:03:10 | Justo antes (NB-6) | **EN VERDE** (`3-justo-antes.txt`): <ul><li>freno ECHADO, 0 llamadas vivas, cola `voice` vacía;</li><li>#991 en silencio desde las 02:57:23 y sin turnos en curso;</li><li>ningún despliegue ni tmux;</li><li>producción en N1 y `main` en N2;</li><li>previas de hacía 50 s.</li></ul> |
| 04:03:29 | Lanzador | <ul><li>NB-1 y 6 ficheros iguales en local y en el servidor.</li><li>**Guion sustituido tras comprobar la huella** `7a2fc9e3…`, en N2 y en el servidor; el anterior, en `/root/deploy-cierre-lote.sh.anterior-db4bc1f5`.</li><li>**`--solo-comprobar` = 0** (04:03:55).</li></ul> |
| 04:03:59 | Despliegue en tmux | Lo que hizo el guion: <ol><li>respaldo en `/var/backups/ironbody/cierre-lote-20261201-040403`;</li><li>HEAD `eafe5ab1` (`--ff-only`, umask 022), con www-data leyendo los 12 ficheros;</li><li>`config:cache` y `route:cache` como www-data (600);</li><li>14 de 14 workers con pid nuevo;</li><li>`route:list` 1 052 → 1 052 y `schedule:list` 53 → 53, sin diferencias;</li><li>`marketing_ai_check` 60 y 0 `production.ERROR`.</li></ol> Código 0 (`4-desplegar.txt`). |
| 04:04:52 | Sonda NB-3 | `ai/check` → **422, tope 60**. `auth:coverage --unmapped` vacío |
| 04:05:16 | Fase después | <ul><li>Clave 60, ruta con su limitador y sonda 422/60.</li><li>Puertas internas de n8n: `ai/doctor` 120, `notify-member` 600, `context` 120.</li><li>**Base de datos, pagos, HTTP y Legacy/Studio, iguales antes y después.**</li><li>La tabla de mensajes no cambia (15 de 15), como se esperaba.</li></ul> (`5-fase-despues.txt`) |
| 04:05:52 | Verificación de producción | Ver abajo (`6-verificacion-produccion.txt`) |
| 04:19 | Vigilancia a los 15 minutos | `7-vigilancia.txt` |

## Verificación de producción (salud, registros, colas, integraciones)

| Área | Resultado |
|---|---|
| Código | `eafe5ab1`, árbol `22f34d08`, limpio; motor `.8`; compilador 9; 0 ficheros que www-data no lea |
| Workers | 14 RUNNING, reiniciados con el despliegue |
| Monitor del H7, en seco | Publicación, integraciones (meta_ads y twilio `never_authorized`, voz `authorized`, como antes), colas (7 carriles) y prompts: **OK** |
| Colas | Vacías. `failed_jobs` 4 en total, 0 desde el despliegue. 0 tareas programadas fallidas |
| WhatsApp | `retry-outbox --dry-run` 0, sin pendientes; 0 salientes muertos; 0 webhooks atascados; 0 cerrojos caducados |
| Registros | 0 `production.ERROR`; canal sin errores ni avisos |
| HTTP | `/up` 200; nginx desde el despliegue: 2xx = 60 y 4xx = 18. Los 4xx son todos de nuestras sondas, con su código esperado, salvo uno: el 400 periódico de un cliente de línea de órdenes contra el servidor MCP de n8n. Ese 400 aparece cada 18 minutos desde las 00:19 UTC: es ajeno a la API y anterior al despliegue |
| n8n | S3 `PT17C9S3C1e01463` activo en `7bef452f` y dueño del webhook; sin cambios |
| Voz | Sin cambios: freno echado, salientes no, cupos 0/0/0, alcance canary |
| Activación | La canaria, en el Studio (`d11d7485`); los clientes reales, en Legacy (`out_of_scope`) |

## Las ocho condiciones, al lanzar

1. **Autorización expresa** con la sustitución del guion: la suya.
2. **`reviewer`** sobre el guion y el kit: hecho.
3. **N2 real con su batería en verde**, y además la confirmación de las 03:47 UTC con 191 de 191.
4. **Previas en verde**, de hacía 50 s.
5. **Freno echado**, 0 llamadas vivas y cola `voice` vacía, comprobados justo antes. Sin llamada de Sofía.
6. **#991 en silencio.**
7. **`--solo-comprobar` = 0** en el servidor, en tmux y en ventana: minuto 03.
8. **Vuelta atrás preparada.**

## Vuelta atrás preparada (NO ejecutada)

Paso 2, en el servidor, como root, en `tmux new -s u7p2-vuelta`:
`bash /root/deploy-cierre-lote.sh fb7d5a8d eafe5ab1 /root/cierre-pt-15/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-20261201-040403`.
Resultado esperado: «VUELTA ATRÁS HECHA», código 0, y `ai/check` otra vez con 422 y tope 120.

El paso 1 **no** se vuelve sin otra autorización suya, y en ese caso solo con la orden encadenada.

## Lo que no se tocó

n8n, Sofía Voice, la configuración de llamadas, el fichero de entorno, nginx y FPM. ULTRON sigue atendiendo solo la conversación de prueba.

## Pendiente

- La vigilancia de las 04:19 UTC.
- **El mensaje real suyo en #991**: A1–A8 y `ai/check` trabajando con su cupo propio.
- Después, su decisión sobre la aceptación de la unidad 7, que este informe no declara.
