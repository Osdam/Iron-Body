# Evidencias del 23-11-2026 · índice

**Cierre operativo de ULTRON STUDIO FULL.** Al terminar el día, producción sirve la API `1a64ed08` (unidades 1 a 6) y el
CRM `744dfc2`. La unidad 7 está corregida, revisada y lista, **sin desplegar** (rama local `despliegue/u7-pt15`,
`beb29b7a`): espera la aceptación del compilador 7 y la autorización del propietario. Ninguna llamada, ningún envío
comercial. Avance: global 71,1 % · apartado 4, 87,0 % (`ops/herramientas-lead/avance.py`).

Cada fichero de despliegue empieza por la autorización literal del propietario ([0]), sigue con las conclusiones y
termina con las salidas guardadas. Las marcas: [C] comprobado ejecutando · [L] leído · [S] suposición.

## Por unidad

| Unidad | En producción desde (UTC) | Evidencia del despliegue | Apoyo |
| --- | --- | --- | --- |
| 1 · Puertas internas (PT-19) | 23-11, 01:49 | `03-despliegue-de-la-unidad-1-pt19.txt` | `02-pt14-y-pt19-lecturas-de-produccion.txt` |
| 2 · Laboratorio frente al motor | 23-11, 02:40 | `04-despliegue-de-la-unidad-2.txt` | `05-linea-base-del-laboratorio.txt` |
| 3 · Compilador 5 (PT-17) | 23-11, 05:17 | `06-despliegue-de-la-unidad-3-pt17.txt` | `07-version-4-creada-y-enviada-a-revision.txt`, `08-medicion-de-la-version-4-compilador-5.txt` |
| 3 · Compilador 6 | 23-11, 17:37 | `09-despliegue-del-compilador-6.txt` | `09-bateria-completa-compilador-6.txt`, `09-revision-independiente-compilador-6.md`, `10-medicion-de-aceptacion-compilador-6.txt` |
| 3 · Compilador 7 | 23-11, 20:10 | `11-despliegue-del-compilador-7.txt` | `10-bateria-completa-compilador-7.txt`, `10-revision-independiente-compilador-7.md` |
| 4 · Autorizaciones y quejas | 23-11, 21:23 | `14-despliegue-de-la-unidad-4.txt` | `12-unidad-4-preparada.txt`, `13-comprobacion-de-reinicios-y-wellness-run.txt` |
| 5 · Cobro manual (PT-16) | 23-11, 22:00 | `18-despliegue-de-la-unidad-5.txt` | `15-unidad-5-preparada.txt` |
| 6 · La voz (lote 3 + PT-14) | 23-11, 22:37 | `20-despliegue-de-la-unidad-6.txt` | `16-unidad-6-preparada.txt` |
| 7 · Condiciones previas a ampliar (PT-15) | — sin desplegar | — | `19-unidad-7-preparacion-tecnica-y-su-bloqueante.txt`, `22-unidad-7-correccion-minima-propuesta.md`, `23-revision-independiente-unidad-7.md`, `24-unidad-7-corregida-y-lista-para-desplegar.txt` |

En hora de Bogotá, las unidades 1 y 2 se desplegaron la noche del 22-11 (8:49 y 9:40 p. m.).

## Transversales

| Fichero | Qué es |
| --- | --- |
| `01-ensayo-de-la-cadena-de-despliegues.txt` | Las siete unidades ensayadas en cadena, con ida y vuelta, antes de desplegar ninguna |
| `13-comprobacion-de-reinicios-y-wellness-run.txt` | Los dos cortes bruscos del servidor (19:17–19:19 UTC) y el 504 de la pasada de bienestar: causas, mensajes y conclusión |
| `17-expansion-controlada-integraciones-y-reversion.md` | El plan de la ampliación por etapas, el estado de cada integración y las órdenes de vuelta atrás |
| `21-primera-llamada-pasos-y-autorizaciones.md` | La primera llamada de Sofía: pasos de consola, A0 a A3 y el avance del propietario |
| `25-inventario-de-pantallas-del-crm.md` | Las pantallas y los procesos del CRM publicado, base del plan de pruebas y de la demostración |

## Kits para el 24 y después

| Carpeta | Para qué | Exige |
| --- | --- | --- |
| `ops/comprobacion-produccion/medicion-pt17/` | La medición de aceptación del compilador 7 (`medir-pt17.sh`) y sus evaluadores | La autorización del propietario de ese día; respeta el tope diario de US$ 2,00 |
| `ops/comprobacion-produccion/unidad-7/` | Previas, línea base, despliegue, comprobaciones posteriores y vigilancia de la unidad 7 (`LEEME.md`) | La aceptación de PT-17 y la autorización del propietario |

## Lo que hay que saber al leerlas

- **La guía vigente de la primera llamada es la de `main`** (`ops/RUNBOOK_PRIMERA_LLAMADA.md`, 538 líneas, con la enmienda
  20 y PT-04). La copia de esta rama de documentación es anterior: el origen de las llamadas es el …5483 en la cuenta
  principal de Twilio, sin subcuenta.
- **La congestión de la cola es una condición de la ampliación que no se cumple**: tres oleadas de avisos al día ocupan
  la cola del asesor unos 17 minutos (detalle en la 24, [8]).
- Las capturas de pantalla de otras carpetas no se versionan a propósito.
