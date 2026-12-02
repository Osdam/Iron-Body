# Preparación del modo General · acta de ejecución (02-12-2026 UTC)

Autor: lead. Registra lo ejecutado el 02-12-2026 (UTC; Bogotá = UTC − 5) con las órdenes expresas del propietario de esa
conversación (≈00:15, 01:22 y 02:14 UTC; literales completos en los registros autorizados de A4-25 y A4-26). Nada de lo
aquí registrado activa el General ni amplía canarios. Evidencias anonimizadas en
[`preparacion-general/`](preparacion-general/), con sus sumas en `SHA256SUMS`.

## 1. Desplegado y verificado en producción

| Qué | Cómo | Verificación |
|---|---|---|
| Carril `agent` para el turno de ULTRON y envíos bloqueados sin `superseded` (A4-25, main `2c3eeaaa`) | E.1, 01:50 UTC, 15 ficheros, sin desvíos | Errores 3326 → 3326; workers 14 → 14; caché de rutas igual; Centro de Operaciones en verde; vigilancia a los 2 y 15 min: 0 errores, 0 5xx, 0 429, 0 fallidos |
| G-1 (ecos de la app WhatsApp Business en coexistencia), el freno de voz por coste aparte en la lista previa y `human_replied` en las métricas (A4-26, main `7c8fc263`) | E.1, 03:32 UTC, 15 ficheros, sin desvíos | Errores 3326 → 3326; workers 14 → 14; caché de rutas igual; Centro de Operaciones en verde; vuelta atrás validada en solo lectura; la lista previa ya deja aparte el #9 y lo dice |

Entre los dos, otra sesión desplegó `d12c81e5` (baja laboral y transferencia de entrenadores; fusión de `main`, sin
tocar ULTRON) y el CRM `e7dec27`.

**Revisión independiente (A4-26):** primer pase del freno de voz NO APTO (el motor nombraba la voz: protección 5; una
carrera entre dos consultas; el texto; pruebas; Pint) → corregido con el puente `VoiceBrakeReadingsBridge`, fuera del
motor → APTO. G-1 y `human_replied`: APTO sin bloqueantes.

## 2. Configuración de producción ejecutada

| Qué | Cuándo (UTC) | Evidencia |
|---|---|---|
| Clave del laboratorio (`ULTRON_STUDIO_LAB_OPENAI_API_KEY`) rotada: la nueva la dejó el propietario en un fichero del servidor; el guion la instaló sin imprimirla (copia previa, caché, worker del laboratorio) | 01:39 | OpenAI → 200 con la nueva; configuración efectiva con la nueva: sí; 14/14 workers. La antigua (`sk-proj-…IYIA`, proyecto `proj_BEfg6MDtiTUheXULdw7jeiNp`) la revocó el propietario en OpenAI y a las 04:01 UTC responde **401**; la nueva (`…5mUA`) sigue en **200**; la copia previa que guardaba la antigua se borró con `shred` y en `/root` no queda ninguna copia de claves. **O-U7-3 técnicamente cerrada**; falta la declaración «Clave de OpenAI rotada» del propietario en el CRM |
| Llave del motor `MARKETING_ULTRON_STUDIO_CONFIG` de `canary` a `all` (`h5-engine-scope.sh all canary`), requisito para promover | 01:53 | 14 workers, 0 BACKOFF; status 401; publication-check 0; el Centro de Operaciones sigue igual (solo la #991) |
| IRON GUARD #4, #8 y #10 resueltos con evidencia (guion fail-closed: estado, ocurrencias y última vez exactos y la condición comprobada en vivo) | 02:28 | Actor `lead:orden-del-propietario-2026-12-02` (el CRM no tiene pantalla para resolver y el propietario no tiene cuenta del CRM con su correo); siguen resueltos tras las pasadas siguientes del vigía y del monitor |

## 3. Evaluaciones y comprobaciones (solo lectura)

- **Frases prohibidas:** 84 patrones con fuente (guardas, prompts c9.8 del redactor y del revisor, reglas R-01 a R-12)
  contra 313 mensajes reales de la IA y 41 borradores: 54 infracciones, todas entre el 29-06 y el 07-10; desde el 08-10,
  ninguna; 0 precios fuera del catálogo.
- **Límites:** simulación con 30 días reales: presupuesto 30/h y 200/día suficiente; umbrales 1/5/3/3/5 (bloqueos sin
  `superseded` ni `human_replied`). La guarda y el vigía pasan cada 5 minutos; medidas de la última hora, todas en 0.
- **Meta:** `smb_message_echoes` NO está suscrito en la app `…9342`, que recibe los eventos de la cuenta `…7733`; de
  3 450 eventos guardados, 0 ecos. Lo suscribe el cliente; G-1 no se da por validado hasta comprobar un eco real.
- **Voz (#9):** freno `bfd40a04` echado por coste el 24-11; voz apagada en todas sus vías (Twilio, salientes y entrantes
  desactivados; topes 0; presupuesto 0; número sin entrantes). Sigue echado y el #9 sigue abierto; la lista previa lo
  deja aparte mientras su propia apertura siga echada.
- **Promoción de `d11d7485`:** imposible (la evidencia del canario cuenta el freno del simulacro AU-5 desde que entró en
  canario). Camino: versión nueva desde el borrador del administrador #32 (rev. 6), con la misma huella `24b29173` y el
  mismo paquete `863bc1f6`; 24 h de canario limpio; promover.

## 4. Lista previa del General en producción (03:33 UTC)

| Verde (6) | Pendiente (5) |
|---|---|
| Freno suelto · Sin huérfanos · Beneficios del catálogo · Incidentes graves (con el #9 aparte) · Reglas humanas · Código de operaciones | Versión publicada (24 h de canario) · Presupuesto y umbrales (CRM) · Declaraciones de seguridad (clave revocada + IRON GUARD) · Frases evaluadas (CRM) |

## 4 bis. Studio: la versión nueva (02-12-2026, 04:24–04:47 UTC)

- **Por qué no la cuenta #32:** el borrador idéntico a `d11d7485` era el de «Studio smoke (temporal)» (#32), una cuenta
  técnica de las pruebas automáticas, desactivada y sin permisos; «Crear versión» usa siempre el borrador de quien tiene
  la sesión y el CRM no carga versiones en el borrador.
- **Copia del contenido, por orden del propietario** («Procede a respaldar el borrador de #27 y preparar la copia exacta
  de d11d7485, verificando huella y paquete»): el lead respaldó el borrador de Desarrolladores (#27, revisión 3) en
  `/root` (600) y lo guardó con la definición, la configuración y la disposición de `d11d7485` por el mismo camino que el
  CRM (`StudioDrafts::save`, revisión 4; agente de usuario «lead (servidor) por orden del propietario»). Comprobado de
  forma independiente: el borrador daría la huella `24b29173` y el paquete `863bc1f6`; el borrador de #32, intacto.
- **Separación de funciones:** Desarrolladores (#27) creó la versión **`5c6acd6c`** «c9.8 · republicada tras el
  simulacro AU-5» (validada y enviada a revisión; huella `24b29173`, paquete `863bc1f6`, íntegra) y lanzó el laboratorio
  **`87148fdd`** sobre la versión (real, 11 escenarios C-01–C-10 y C-12, 0,025 US$); QA ULTRON Revisor (#38) la
  **aprobó** y registró el veredicto **«aprobada»**. Frente a la ejecución `0dfb2e5e` que aprobó `d11d7485`: 10 de 11
  escenarios iguales; C-05 pasa de «aprobado» a «revisar» sin comprobaciones en rojo (el juez duda de R-09 con el mismo
  contenido).
- **Estado a las 04:47 UTC:** `APPROVED`, puerta del laboratorio en verde; publicar exige la ventana (07:00–19:00 Bogotá)
  y revertir antes `d11d7485`, que ocupa el canario.
- **Incidencia del lead:** a las 04:29:54 UTC una sonda de solo lectura del lead consultó una columna inexistente
  (`version_id` en `ultron_studio_lab_runs`) y dejó **1 ERROR** en `laravel.log`, sin efecto en la plataforma; la sonda
  se corrigió (columna `target_version_id` y lecturas dentro de try/catch).

## 5. Pendiente

- **Hecho después (04:00–04:47 UTC):** clave antigua revocada (401) y copia borrada; presupuesto 30/200 y umbrales
  1/5/3/3/5 guardados; las tres declaraciones registradas (lista previa 10/11); versión `5c6acd6c` creada, aprobada y con el
  laboratorio aprobado (§4 bis).
- **Propietario:** desde las 07:00 Bogotá, revertir `d11d7485` y publicar `5c6acd6c` (una persona con permiso de publicar
  distinta de #27); 24 h de canario limpio con al menos 3 preguntas nuevas a la #991; promover a partir de las 24 h.
- **Cliente (Meta):** suscribir `smb_message_echoes`; después, un eco real comprobado.
- **Activación:** con la lista previa en verde, aprobación de dos personas (runbook §3).
