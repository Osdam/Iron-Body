# Unidad 7 · plan de integración y de despliegue · PREPARADO, SIN EJECUTAR · 30-11-2026, 02:20 UTC (revisado a las 02:55)

Autor: lead. Nada de este documento se ha ejecutado: ningún commit, ninguna subida, ningún despliegue. Cada paso marcado **[AUTORIZACIÓN]** necesita la orden expresa del propietario en la conversación en que se ejecute.

## 1. La candidata

Árbol aislado `~/Documents/Dev/IRON_BODY/_worktrees/u7-integracion`, rama `ensayo/u7-integracion` = `aac0871a` (= `origin/main` = lo que sirve producción), con los cambios sin confirmar. 19 rutas (huellas definitivas: B-1 de raíz y B-2 invertida, 30-11, 23:10 UTC; y la línea de B-U1, 01-12, 00:23 UTC):

| Huella (blob) | Cambio | Ruta | Pieza |
|---|---|---|---|
| `72c343d4` | — | `backend/app/Services/Marketing/Ultron/UltronCommitService.php` | Memoria tras el respaldo; diario con los planes nombrados |
| `d22930e2` | — | `backend/app/Services/Marketing/Ultron/UltronCommercialDeliveryReceipt.php` | Memoria tras el respaldo; marca de varios planes |
| `e10a6efb` | — | `backend/app/Services/Marketing/Ultron/ConversationMemory.php` | Continuidad: ningún plan sin intención inequívoca; la oferta de otro plan mueve el foco (B-U1) |
| `b81ee6df` | — | `backend/app/Services/Marketing/Ultron/ConversationMemoryService.php` | Continuidad: en contexto de varios planes la pregunta final nunca fija plan (B-1) |
| `ff46d264` | — | `backend/tests/Feature/Marketing/UltronCommercialAtomicCommitTest.php` | Pruebas |
| `6d54f705` | — | `backend/tests/Feature/Marketing/UltronCommercialDeliveryReceiptTest.php` | Pruebas |
| `c62a7ddb` | +6 −4 | `backend/tests/Feature/Marketing/UltronCheckCommitParityTest.php` (de `main`) | Caso E1 |
| `da7fb35c` | nuevo | `backend/tests/Feature/Marketing/UltronContinuidadTrasVariosPlanesTest.php` | Regresiones de continuidad, propiedades P1–P3 (B-1) y los 27 casos de B-U1 |
| `08f5cf69` | nuevo | `backend/tests/Feature/Marketing/UltronRecorridoWhatsappSimuladoTest.php` | Recorrido de WhatsApp (PT-12) |
| `ee9800b4` | +117 −1 | `backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php` | Regla de planes invertida: solo la cortesía pura quita la lista (B-2) |
| `9961b751` | nuevo | `backend/tests/Unit/Marketing/Ultron/CommercialTurnPolicyC1C9Test.php` | Prueba de la regla con propiedades (1 055) |
| `4f0adab5cb0b` | nuevo | `backend/tests/fixtures/ultron-a4/panorama-c9-pt17.json` | Instantánea de la regla |
| `fc7829c6f2b9` | +8 −0 | `backend/app/Providers/AppServiceProvider.php` | Cupo de `ai/check` (limitador) |
| `9e2bdc409b52` | +7 −0 | `backend/config/automation.php` | Cupo de `ai/check` (clave) |
| `62e6e278e5cb` | +16 −1 | `backend/routes/marketing.php` | Cupo de `ai/check` (ruta) |
| `b3854594a4c6` | +74 −0 | `backend/tests/Feature/Marketing/LimitadoresInternosTest.php` | Pruebas del cupo |
| `efba9218b172` | +3 −2 | `backend/tests/Feature/Marketing/InternalSecretAuthoritySurfaceTest.php` | Pruebas del cupo |
| `da787769fe7c` | +29 −8 | `backend/docs/ultron-studio/ops/deploy-cierre-lote.sh` | Guion de despliegue (sha256 `7a2fc9e3…45b0`) |
| `749feaff0f6d` | nuevo, 5 líneas | `backend/docs/ultron-studio/ops/cierre-lotes/pt-15/sin-filas.txt` | Declaración «ninguna llamada viva» |

Los tres ficheros del cupo son, por huella, los de `a994b050` (revisados el 23-11). Fuera de la candidata, preparado y sin aplicar: el veto de salud (`regla-final/regla-mas-salud.parche`) y los cambios del kit (`despliegue/kit-unidad-7.parche`).

## 2. Commits preparados (ninguno ejecutado)

Rama de trabajo nueva desde `aac0871a` (propuesta: `cierre/u7-sobre-c9`). Cuatro commits y dos integraciones en `main`, para que el despliegue pueda ir en dos pasos:

| N.º | Asunto | Rutas | Mensaje |
|---|---|---|---|
| 1 | `fix(ultron): la memoria registra la lista fija de respaldo y ningún plan se elige sin intención inequívoca` | Las nueve primeras de la tabla | `commits/1-memoria-y-si.mensaje.txt` |
| 2 | `fix(ultron): agradecer la lista de planes no la pide otra vez (condición 1 de PT-15 bajo el compilador 9)` | Las tres de la regla | `commits/2-regla-agradecer.mensaje.txt` |
| 3 | `feat(ultron): PT-15, condición 2 (1 de 2): el limitador propio de ai/check queda registrado` | `AppServiceProvider.php` | `commits/3-limitador-registrado.mensaje.txt` |
| 4 | `feat(ultron): PT-15, condición 2 (2 de 2): ai/check con su propio cupo; el guion de lotes admite las llamadas abiertas` | `config/automation.php`, `routes/marketing.php`, las dos pruebas del cupo, el guion y `sin-filas.txt` | `commits/4-cupo-y-guion.mensaje.txt` |

La composición del paso 1 (commits 1 a 3; trece rutas fuera de `docs/`) ya se probó sola en un árbol aparte (`_worktrees/u7-paso-1`), como pidió la revisión (N-4): con la composición definitiva, lo propio 1 937 pruebas en verde; guardas, 172 con un único rojo esperado, la puerta de diff del H9 con los cinco ficheros de la zona protegida. La tabla del apartado 1 tiene las huellas definitivas, con la corrección final (B-2r y R-1/R-2): el paso 1 solo pasa 1 937 pruebas propias y las guardas con el único rojo esperado (`integracion/ronda-4/`). Las dos pruebas del cupo no van en el paso 1: exigen la ruta y el limitador a la vez.

**La documentación de la unidad que todavía no está en `main`** (11 ficheros de `beb29b7a`) entra con su commit, como historia:

- Con el commit 1: las seis evidencias del recorrido de PT-12 del 22-11 (`ops/evidencia-h9/2026-11-22/e2e-final/01` a `06`) y `plans/informes-cierre/informe-tester-e2e-final.md`. Describen el recorrido original con el flujo S2; el informe de esta noche (`pt12/INFORME_PT12.md`) explica su reescritura.
- Con el commit 2: `plans/informes-cierre/informe-reviewer-u7-a48.md` y, en el contrato H5, la sección A4-8 de la unidad, marcada «no integrada: sustituida por A4-17».
- Con el commit 4: `plans/informes-motores/informe-backend-pt15-condiciones.md`, la sección A4-6 de PT-15 del contrato H5 y `ops/cierre-lotes/pt-15/fuera-de-docs.txt` rehecho contra el diff real.

Cada commit que toca la zona protegida lleva su enmienda documental en el mismo commit, con el patrón de A4-15 (sección en el contrato H5, fila en el H9, registro autorizado con el literal del propietario y sello):

- Commit 1 → A4-16 y L9-132: `UltronCommitService.php`, `UltronCommercialDeliveryReceipt.php`, `ConversationMemory.php` y `ConversationMemoryService.php`.
- Commit 2 → A4-17 y L9-133: `CommercialTurnPolicy.php` (y la huella documentada del fichero, que queda desfasada).
- Commit 4 → A4-18 y L9-134: `config/automation.php` y `routes/marketing.php` (las dos que ya anunciaban A46-6 y A48-9).

El guion que registra una enmienda existe (`registrar-enmienda-a415.py`, del 29-11); se adapta con las rutas y el literal de la autorización de integración, que todavía no existe.

Orden de ejecución, cuando se autorice **[AUTORIZACIÓN: commit, integración y subida]**:

1. Commits 1 a 3 en la rama; integración 1 en `main` (merge sin avance rápido); batería completa sobre ese commit; guardas (la puerta de diff del H9 queda roja hasta subir, con cinco ficheros: `CommercialTurnPolicy`, `ConversationMemory`, `ConversationMemoryService`, `UltronCommercialDeliveryReceipt` y `UltronCommitService`); subida de la rama y de `main`, cada una en su orden.
2. Despliegue del paso 1 (apartado 3).
3. Commit 4 en la rama; integración 2 en `main`; batería y guardas; subida.
4. Despliegue del paso 2 (apartado 4).

## 3. Despliegue, paso 1: solo aplicación, por la vía E.1 **[AUTORIZACIÓN]**

Lleva: la memoria tras el respaldo, la protección del «Sí», la regla de agradecer y el limitador registrado (todavía sin ruta que lo use). No toca rutas, configuración, migraciones ni dependencias. Es la misma vía de los dos despliegues del 29-11.

Antes:

- Producción en `aac0871a` y limpia; `origin/main` en el commit de la integración 1; batería y guardas en verde sobre ese commit.
- La expresión nueva de la regla, comprobada contra el PCRE del servidor (sonda de solo lectura).
- Ventana: fuera de las oleadas de avisos (18:25–18:52, 18:55–19:22 y 19:55–20:22 UTC) y de las pasadas de bienestar (11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05 UTC); lanzar entre :02 y :25 o entre :32 y :55.
- Sin errores repetidos pendientes en producción; la línea de prueba en silencio.

Orden: `hotfix-backend.sh aac0871 <integración 1, 7 cifras> <TODAS las rutas de aac0871a..N1, una a una>`. El guion exige en su lista cada fichero del diff, también los de `docs/` (enmiendas, sellos y la documentación histórica de la unidad): no basta con las trece de producto y pruebas (`hotfix-backend.sh:76-79`).

Después: `verificacion-tras-e1.sh`; 14 workers; 0 errores nuevos; el motor sigue ofreciendo `d11d7485` a la conversación canaria y Legacy al resto.

Vuelta atrás del paso 1: **siempre después de la del paso 2**, y con la orden encadenada del kit final (LEEME, «Vuelta atrás»), que solo actúa si producción está en N1 y la caché de rutas no nombra el limitador nuevo; si no, se niega sin tocar nada (NB-8 y N-3). Ojo: cuando se niega sale con código 0 y solo un mensaje (NB-9). Si `opcache.revalidate_freq` del servidor pasa de unos 30 s, esperar ese tiempo antes de lanzarla (NB-10). La que imprime `hotfix-backend.sh` (`git checkout --detach aac0871` y `queue:restart`) no comprueba nada: no usarla suelta. Hecha con el paso 2 desplegado, toda petición a `ai/check` da 500 hasta rehacer la caché de rutas.
```bash
if [ "$(git -C /var/www/api rev-parse --short=8 HEAD)" = "<N1, 8 cifras>" ] \
   && [ "$(grep -c internal-marketing-ai-check /var/www/api/backend/bootstrap/cache/routes-v7.php)" = 0 ]; then
  ( cd /var/www/api && umask 022 && git checkout -q --detach aac0871 ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart
else
  echo "NO SE VUELVE EL PASO 1: HEAD no es N1 o la caché de rutas nombra internal-marketing-ai-check → antes, la vuelta del paso 2"
fi
```

Verificación funcional, después **[AUTORIZACIÓN: gasto del laboratorio]**: diez casos en el laboratorio («Gracias por los precios» y «Gracias por las tarifas», cinco veces cada uno; unos 0,18 USD) para comprobar que, ya sin lista, el modelo contesta al agradecimiento con cortesía. Y, si el propietario quiere, un mensaje real suyo de agradecimiento tras pedir los planes.

## 4. Despliegue, paso 2: rutas y configuración, con el guion adaptado **[AUTORIZACIÓN]**

Preparado y ensayado el 30-11, en su versión final (`despliegue-final/`: `kit-unidad-7-dos-pasos-final.parche`, sha256 `9207a34f…`, que ya incluye nb4, B-3, N-2 y N-3, va en la rama de documentación; `runbook.parche` regenerado; seguridad final: apto con condiciones, `revision/REVISION_SEGURIDAD_FINAL_U7.md`), el runbook y las declaraciones del lote (`declaraciones-pt-15.parche` y `u7-declaraciones.sh`), que van en el commit 4, y la hoja `PASO_2_LISTA_DE_COMPROBACION.md`. En el banco, partiendo del paso 1: comprobar, desplegar, volver atrás y desplegar otra vez sin ningún error en 455 muestras de `ai/check`. **La vuelta atrás va siempre primero el paso 2 y después el 1:** al revés, toda petición a `ai/check` da 500.

Lleva: `config/automation.php` y `routes/marketing.php` (la comprobación de borradores pasa a su cupo propio de 60 por minuto). Como el limitador ya está registrado desde el paso 1, desaparece la ventana de error que vio el ensayo.

Condiciones (las de la revisión de seguridad del 30-11, actualizadas por la del kit en dos pasos y por la final: `revision/REVISION_SEGURIDAD_KIT_DOS_PASOS.md` y `revision/REVISION_SEGURIDAD_FINAL_U7.md`):

1. Autorización expresa de despliegue, que cubra que el lanzador sustituye `/root/deploy-cierre-lote.sh` en el servidor.
2. Pasada de `reviewer` sobre el guion con la huella `7a2fc9e3…45b0` (hecha) y sobre el kit final (`despliegue-final/kit-unidad-7-dos-pasos-final.parche`: la revisión final única).
3. Los commits reales N1 y N2, cada uno con su batería en verde.
4. `u7-previas.sh` en verde justo antes (menos de 60 minutos), con el kit final aplicado en la rama de documentación (`despliegue-final/kit-unidad-7-dos-pasos-final.parche`, que ya lleva nb4: sin la carpeta temporal fija de root). El kit ya fija la línea exacta de `voice_calls` (NB-1) y sondea `ai/check` tras desplegar (NB-3).
5. Freno de voz echado hasta que el guion termine, **comprobado otra vez justo antes de lanzar** (las previas lo miran hasta 60 minutos antes y nadie lo relee después: NB-6); no solaparlo con la llamada de Sofía.
6. La línea de prueba en silencio.
7. `--solo-comprobar` con código 0 en el servidor antes de lanzar, en tmux y en ventana.
8. La vuelta atrás, siempre el paso 2 antes que el 1.

Si el lanzador sale con 99 (a los 12 minutos, o si no puede leer la salida), el guion puede seguir en tmux: `tmux attach -t u7p2` o leer `salida.log`, y **ninguna vuelta atrás hasta ver su código de salida**: el guion no tiene cerrojo y correría a la vez (NB-7).

Orden (la lanza `u7-desplegar.sh`):
`bash /root/deploy-cierre-lote.sh <integración 1> <integración 2> /root/cierre-pt-15/lista.txt --config=/root/cierre-pt-15/config.txt --rutas=/root/cierre-pt-15/rutas.txt --sin-filas=/root/cierre-pt-15/sin-filas.txt --llamadas=abiertas`

Después: la clave vale 60; `ai/check` lleva `throttle:internal-marketing-ai-check`; una petición vacía a `ai/check` da 422; `auth:coverage --unmapped` vacío; vigilancia a los 15 minutos.

Vuelta atrás: `bash /root/deploy-cierre-lote.sh <integración 1> <integración 2> /root/cierre-pt-15/lista.txt --vuelta-atras=<respaldo que imprime el guion>`.

## 5. Después de los dos pasos

- Documentación en la rama `feat/ultron-studio-h9`: acta, matrices, kit y avance **[AUTORIZACIÓN: commit y subida]**.
- Avance: la parte «condiciones previas» del bloque E del apartado 4 solo se mueve con lo desplegado y verificado.
- Aceptación del propietario.

## 6. Lo que este plan no resuelve

- El veto de salud y las familias que conservan la lista (característica pegada, llamada, crédito, inscripción): decisión del propietario, con la medición de referencia delante.
- Los límites de la versión aceptada que midió el laboratorio (el tope de 320 caracteres, la petición de llamada ignorada, una condición inventada): son de PT-17, cerrado.
- La activación general: el motor solo entrega la versión del Studio a una conversación.
