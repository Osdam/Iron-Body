# Centro de Operaciones de ULTRON STUDIO · revisión final de entrega, integración y despliegue

**Fecha:** 01-12-2026.

**Estado (01-12, 20:41 UTC):** **DESPLEGADO Y VERIFICADO: PASO 1, PASO 2, CRM y simulacro de freno AU-5, todo en verde. ACEPTACIÓN TÉCNICA EMITIDA**; queda la aceptación formal del propietario.

**Simulacro AU-5 (solo lectura, `oc-simulacro-freno.sh`):** freno #4 echado desde la pantalla Operación a las 20:32:14 → mensaje del propietario en la #991 a las 20:33:01 → 0 eventos hacia n8n, 0 llamadas a `ai/decide|check|commit`, 0 salientes (solo la fila de sistema `inbound_skipped`) → petición de soltarlo (cuenta A) 20:37:27 → aprobada por OTRA persona (cuenta B) 20:39:41 (CHECK `uoa_four_eyes` presente y validado) → 0 frenos, modo efectivo `canary`, #991 en la plaza 1 y ADMITIDA; historial `brake.engaged 1 · brake.release_requested 1 · brake.released 1`. Desde las 20:25: 0 `production.ERROR`, 0 5xx, 0 429, 0 trabajos fallidos, 14/14 workers. General inactivo, asignación automática apagada, capacidad 1, una sola plaza, `CALLS true · SENDS false` como antes.

| Paso | Autorización | Hora (UTC) | Resultado | Vuelta atrás |
|---|---|---|---|---|
| PASO 1 `9b011038` | AU-3 | 17:32–17:33 | «SIN DESVÍOS»; aceptado en lo técnico por el propietario (18:35) | `deploy-cierre-lote.sh eafe5ab1 9b011038 /root/oc-paso1/lista.txt --vuelta-atras=/var/backups/ironbody/cierre-lote-20261201-173229`, siempre DESPUÉS de la del PASO 2 |
| PASO 2 `290d5007` | AU-4 | `main` subido 19:31; E.1 19:32:23–19:32:54 | «CORRECCIÓN DESPLEGADA SIN DESVÍOS»; `oc-posterior` en verde; vigilancia a los 5 y a los 15 min en verde (0 errores, 0 5xx, 14/14 workers) | `( cd /var/www/api && umask 022 && git checkout -q --detach 9b01103 ) && cd /var/www/api/backend && sudo -u www-data php artisan queue:restart` |
| CRM `0e8b18f` | AU-9 | 19:33:13–19:33:30 | «CRM PUBLICADO Y VERIFICADO» (`main-YPBZX2FW.js`); las 5 rutas GET de Operación dan 401 sin sesión; 29 peticiones de la página sin 5xx | reponer `index.html` y `version.json` de `/var/backups/ironbody/crm-pre-0e8b18f-20261201-193313` |

Simulacro: `kit-despliegue/oc-simulacro-freno.sh echado|suelto "<hora UTC del freno>"` (solo lectura; probado en vacío a las 19:49).

| Repositorio | Rama | `main` antes | `main` ahora |
|---|---|---|---|
| Backend | `integracion/centro-operaciones` | `0e197c1f` | **`290d5007`** = PASO 2 (subido el 01-12 a las 19:31 UTC) |
| CRM | `integracion/centro-operaciones` | `744dfc2` | **`0e8b18f`** (fusión de `4bcd6e1e`) |

**La cadena del backend:**
- fusión `b5d6e771`;
- enmienda A4-20/L9-136 `7ffbca47`, con su literal;
- **PASO 1 `9b011038`**;
- **PASO 2 `290d5007`**, subido a `main` justo antes de su despliegue (AU-4), como exige el kit.

Su código es idéntico al probado (`d0f1a12f` / `52b314b2`); solo cambian los dos contratos de documentación.

**Guardas en `main`:** 20 ficheros (aislamiento, solo lectura, secretos, puerta de diff del H9…), **177 en verde**. La puerta del H9 pasa.

**Batería completa sobre `main` = `9b011038`** (16:20–16:34 UTC): **0 fallos**.

| Tanda | Pruebas |
|---|---|
| Unit | 10 043 |
| Marketing | 3 859 |
| UltronStudio | 1 860, la puerta del H9 incluida |
| Resto de Feature | 6 965 (8 avisos de PHPUnit que ya existían) |
| PostgreSQL | 114: plazas 2, outbox y alcance 56, commit 2, Operaciones 54 |

---

## Veredicto: **APTO PARA INTEGRAR**

La integración va en dos commits desplegables: el PASO 1 lleva todo salvo A.2, y el PASO 2 lleva A.2. El CRM va aparte.

Condiciones:
1. Su autorización literal para integrar (AU-2), que se registra en la enmienda A4-20/L9-136.
2. El kit de despliegue revisado por una persona o un agente independiente antes de cada paso.
3. Cada despliegue lleva su propia autorización: AU-3, AU-4, AU-5 y AU-9.

---

## 1. Los 17 criterios y sus evidencias

Se mantienen los 17, con las pruebas del informe final (`INFORME_FINAL_CENTRO_OPERACIONES.md` §2). Además, en esta revisión:

| Comprobación | Resultado |
|---|---|
| Batería completa del **PASO 1** (`d0f1a12f`) | Unit 10 043 · Marketing 3 859 · Studio 1 860 · resto 6 965, en verde salvo el rojo esperado del H9 |
| PostgreSQL del PASO 1 | Plazas 2 · outbox y alcance 56 · commit 2 · Operaciones 54, todo en verde |
| Batería completa del **PASO 2** (`52b314b2`, árbol idéntico al final) | Unit 10 043 · Marketing 3 890 · Studio 1 860 · resto 6 965, en verde salvo el rojo esperado del H9 |
| PostgreSQL del PASO 2 | Plazas 2 · outbox y alcance 87 · commit 2 · Operaciones 54, todo en verde |
| Verificación cruzada CRM ↔ backend con respuestas reales (datos sintéticos) | 7/7 |
| Ensayo de migraciones en PostgreSQL | Subir, bajar y subir; #991 → plaza 1 fijada; sin variable, nadie |

## 2. Fallos de las baterías: solo los conocidos

**Backend.** El único rojo es la puerta de diff del H9 (`OutreachIsolationTest`). Compara con `origin/main`, así que pasa sola cuando cada paso está en `main`.

**Fallo encontrado y corregido al preparar el PASO 1.** `UltronCommercialCommitPostgresConcurrencyTest`, en su versión de A.1, se pisaba la plaza a sí misma con dos clientes y daba un 403. Es un fallo de la prueba, no del producto, y su corrección (de A.2) no depende de A.2. El PASO 1 lleva la versión corregida: 2 de 2 en verde.

**CRM.** 4 813 en verde. Los 16 rojos (5 ficheros de moderación, tiempo real financiero y paginación de cobros) fallan igual en el CRM de producción `744dfc2`. Está comprobado.

**Sin regresiones nuevas.**

## 3. Las cinco observaciones menores: ningún bloqueo real

| Observación | Clasificación | Por qué |
|---|---|---|
| La pausa del emisor mide con `created_at` | No bloquea | Es la semántica de siempre. Solo importa con la cola atascada durante una pausa. Producción: 14 procesos en marcha y pausa apagada |
| Sin la fila de ajustes no hay ERROR | No bloquea | La fila 1 existe en producción. La denegación es correcta: falla cerrado |
| La tarjeta de «soltar el freno» de una cuenta desactivada | No bloquea | Aprobarla ya está impedido en el servidor. La guarda la caduca en ≤ 5 min |
| 8 pruebas del vigía con la variable muerta | No bloquea | Limpieza de pruebas, sin efecto en el comportamiento |
| Idioma de los mensajes del servidor | **Resuelta** | Producción tiene `app.locale = es` |

## 4. Integración segura, preparada y sin ejecutar

- **Ninguno de los dos `main` se ha movido:** backend `origin/main` = `0e197c1f` y CRM `origin/main` = `744dfc2`. Producción sirve el backend `eafe5ab1`, el mismo código que `main`.
- **Backend:**
  - fusión `784bd638` (= `feat/ultron-operaciones` `ed3d0fc2`);
  - **PASO 1** `d0f1a12f` = todo salvo `WhatsappOutboxService` y `MarketingMessageDispatcher`, que quedan como en `main`;
  - **PASO 2** `52b314b2` = esos dos ficheros (A.2 y R4) con sus pruebas.
  - Al autorizar, se reconstruye la cadena con la enmienda A4-20 entre la fusión y el PASO 1 (borrador en `kit-despliegue/ENMIENDA_A4-20_BORRADOR.md`). Los árboles de código son los mismos que ya se probaron.
- **CRM:** `feat/ultron-operaciones` `4bcd6e1e` sobre `744dfc2`. Fusión limpia.
- **Datos personales:** las pruebas y los ejemplos nuevos ya no llevan ningún nombre ni teléfono con aspecto real (backend `ed3d0fc2` y CRM `4bcd6e1e`).
  - Las capturas y la verificación cruzada se rehicieron con datos sintéticos.
  - Fuera del alcance de este trabajo, `main` ya contenía ese teléfono en comentarios y en pruebas. El CRM también: en la vista previa del Inbox, con un número de documento. Conviene limpiarlo aparte.

## 5. Despliegues separados y reversibles

**Cambio obligado frente al plan maestro.** El plan preveía A.1 sin migraciones, porque entonces `UltronScope` leía la variable. La implementación aprobada lee el alcance solo de la base. Sin las migraciones, ULTRON se detendría incluso para la #991, aunque de forma segura. Por eso las migraciones van en el PASO 1 junto con A.1 y B. A.2 sigue aparte, como pide el plan.

| Paso | Commit | Vía | Qué cambia | Vuelta atrás |
|---|---|---|---|---|
| 1 | PASO 1 | `deploy-cierre-lote.sh` con las 5 migraciones (rol dueño, migración primero), las rutas, el programador, `--llamadas=abiertas` y `--sin-filas` | Esquema nuevo, plaza 1 = #991, `UltronScope` en las rutas de ULTRON, API de Operaciones, vigía por plaza y 2 tareas cada 5 min | `--vuelta-atras` del guion (código y cachés). Las tablas se quedan, sin uso. **En producción no se bajan migraciones**: no hay vía preparada y bajarlas borraría la auditoría; el ensayo de bajada fue solo local |
| 2 | PASO 2 | E.1 (`hotfix-backend.sh`), solo código, en otra ventana | El outbox y el despachador revalidan los salientes `ai` justo antes de la red | E.1 al PASO 1. **Siempre antes que la del PASO 1** |
| 3 | CRM | Build sellado y `deploy-crm.sh` (rsync sin `--delete`) | Página Operación y cabecera de Mercadeo | El paquete anterior |

**Kit:** `kit-despliegue/` (LEEME, declaraciones, sondas y lanzadores con huellas, `--solo-comprobar`, ventanas y tmux).
- **Preparado y validado en local.** Las declaraciones pasan las funciones de validación del propio guion revisado (`7a2fc9e3…`).
- **Diferencia exacta frente a lo servido:** 20 rutas nuevas (de 1 052 a 1 072) y 2 tareas cada 5 min. `auth:coverage --unmapped` sale vacío.
- **Sonda posterior:** en verde en el caso bueno y en rojo en 4 casos malos.
- **Lanzadores:** probados con un `ssh` simulado; cada guarda corta con 0 llamadas.
- **Revisión independiente:** «APTO CON CAMBIOS». Se aplicaron los 8 cambios y el lead revisó su diferencia, como pedía la propia revisión:
  - el kit, fijado a los commits oficiales;
  - documentado el caso «sale 5» de las migraciones 3–5: PARAR y no relanzar;
  - ventana exigida para el arranque y todo su plazo (el PASO 1 solo arranca de :02 a :05 o de :32 a :35);
  - la voz y la canaria del fichero de entorno, releídas justo antes de lanzar;
  - pausa y frenos validados;
  - la carpeta de trabajo, fuera de `/tmp`;
  - las huellas de A.2 fijadas en el PASO 2;
  - abortar, no sustituir, si el guion del servidor no es el revisado;
  - las erratas.

  `validar` 39/39 en verde.

**Decisiones tomadas sobre el kit:**
- **La migración 5** (crea la plaza 1) se declara por la tabla en la que escribe. Que la plaza exista y sea la #991 lo exige la sonda posterior: si no, el lanzador sale con código 6.
- **Las sondas leen dentro de una transacción `READ ONLY` explícita.** En Laravel 12, «SET default_transaction_read_only» solo no protege: reintenta en una sesión que escribe.
- **El CRM va después de aceptar el PASO 1,** porque sin sus rutas la página no funciona.

**Ventanas:**
- fuera de las oleadas de avisos: 18:25–18:52, 18:55–19:22 y 19:55–20:22 UTC;
- fuera de las pasadas de bienestar: 11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05 UTC;
- de :02 a :25 o de :32 a :55, por el monitor del H7;
- la canaria en silencio durante cada paso.

## 6. La #991 queda como única canaria; General y asignación automática, apagados

**Producción hoy, en solo lectura:**
- `canary_conversation_id = 991`, **también en el fichero de entorno**, que es el que lee la migración (corre con la caché de configuración vaciada);
- freno de voz **echado**, 0 llamadas vivas y 0 trabajos de voz: no hay que tocar Sofía para desplegar;
- la #991 existe y está abierta, sin relevo, sin asignar y sin revisión;
- ninguna persona ha escrito nunca en ella, así que la cortesía no la frenará;
- pausa `false` y 0 frenos;
- las tablas nuevas no existen.

**Tras el PASO 1** (ensayado):
- plaza 1 = #991, fijada, origen `migrated`, y ninguna otra;
- `scope=canary`, `canary_auto_assign=false`;
- General inactivo, con presupuestos y umbrales nulos;
- la lista previa del General en rojo: O-U7-1, versión publicada, presupuestos, umbrales y declaraciones.

Lo comprueba la sonda posterior del kit.

**Mantener la variable en 991 hasta aceptar los tres pasos.** Y **no cambiar la canaria entre el PASO 1 y el PASO 2**: hasta el PASO 2, el despachador antiguo aún compara con esa variable.

## 7. Pausa, freno y mensajes legítimos de otros servicios

- **Pausa (Desactivar):**
  - la misma semántica de siempre (`holdsOutbound`);
  - «Desactivar» sigue en Mercadeo;
  - reactivar con General da 409.
- **Freno:**
  - efectivo en las 7 rutas y falla cerrado ante un error de la base;
  - con el PASO 2, también en los reintentos del enlace de cobro de ULTRON;
  - el simulacro AU-5 se hace después del PASO 2.
- **Otros servicios:**
  - solo se revalidan los salientes `ai` cuyo tipo no está exento;
  - exentos: `onboarding` (aviso de pago aprobado), `claim_notice` (reclamo de pago), `outreach_template`, `payment_link` de otro origen y `payment_pending`;
  - los de personas y sistema no cambian;
  - `notify-member` y `wellness-run` (n8n) son notificaciones de la app, no WhatsApp;
  - en n8n solo ULTRON usa `send-message`.
- **Clientes reales:**
  - en los últimos 30 días, las 31 respuestas `ai` fueron todas a conversaciones del contacto de prueba: la #991 y las canarias anteriores #273, #882, #931, #978, #980 y #981, todas cerradas;
  - **ningún cliente real recibe hoy respuestas de la IA**: el PASO 2 no les cambia nada.

## 8. Anonimización

- **Pruebas y ejemplos nuevos:** con datos sintéticos.
- **Capturas** (`capturas/datos-reales/`, 12): rehechas con datos sintéticos.
- **Contrato y documentos del frente:** sin nombres ni teléfonos.
- **Sondas de producción:** solo imprimen recuentos, estados, ids de conversación y antigüedades; nunca nombres, teléfonos ni valores secretos.

**Antes de compartir cualquier fichero:**
- los ids de conversación (como #991) no identifican a nadie fuera del CRM;
- aun así, si se comparte fuera del equipo, se pueden sustituir por «la conversación de prueba».

---

## Riesgos pendientes

1. **Solo hay cuatro ojos si hay dos personas.** Las 4 cuentas Super Admin activas reciben las 5 llaves. Si dos de ellas son la misma persona, el cuatro ojos no es real. Hay que designar a la segunda persona.
2. **El PASO 1 cambia el vigía.** Un turno mudo en la #991 suspende su plaza en vez de echar el freno global. Se reanuda desde Operación cuando el CRM esté desplegado (PASO 3), o por la API.
3. **Entre el PASO 1 y el PASO 3 no hay pantalla.** La operación de plazas solo está por la API.
4. **Cambiar de conversación de prueba** después del PASO 2 se hace asignando plaza desde Operación, no con la variable.
5. **Una respuesta manual con «pausar IA»** responde 409 `conversation_busy` si hay un turno en curso más de 15 s. Con `auto_analyze` apagado en producción, la exposición es mínima.
6. **Para el General:** O-U7-1, los valores de presupuesto y umbrales, G5 y la segunda persona. Están fuera de esta integración.

## Procedimiento exacto de autorización (en este orden)

Cada autorización cubre solo su paso. Ninguna activa a clientes, ni el General, ni la asignación automática.

1. **AU-2, integración:**
   > «Autorizo integrar el Centro de Operaciones en main: backend en dos commits (PASO 1 sin A.2 y PASO 2 con A.2) con la enmienda A4-20/L9-136, y el CRM; subida sin forzar. Sin desplegar.»
   - Yo reconstruyo la cadena con la enmienda y compruebo que el código es el probado.
   - Repito la puerta del H9 y la batería sobre el PASO 1 ya en `origin/main`.
   - Subo `main` del backend hasta el PASO 1, y el CRM.
2. **AU-3, despliegue del PASO 1:**
   > «Autorizo el despliegue controlado del PASO 1 del Centro de Operaciones (A.1 y B juntos, sin A.2) desde main ⟨N1⟩ con el kit ⟨hash⟩: guion de lotes con las 5 migraciones declaradas (rol dueño), rutas y programador declarados, incluida la subida de la lista y las declaraciones a /root/oc-paso1 y, solo si su huella difiere, la sustitución de /root/deploy-cierre-lote.sh por la versión revisada 7a2fc9e3; la #991 como única plaza; General y asignación automática apagados; el freno de voz sigue echado.»
   - Previas, `--solo-comprobar`, despliegue en ventana y sonda posterior.
   - Vigilancia de 15 min.
   - **Su mensaje real en la #991 con A1–A8.**
3. **AU-4, despliegue del PASO 2** (otra ventana, después de aceptar el PASO 1):
   > «Autorizo el despliegue controlado del PASO 2 (A.2) desde main ⟨N2⟩ por E.1 con el kit ⟨hash⟩.»
   - Antes, subo `main` hasta el PASO 2.
   - Después, su mensaje real con A1–A8.
4. **AU-5, simulacro de freno:**
   > «Autorizo el simulacro de freno: echarlo, mi mensaje a la #991, comprobar 0 eventos, 0 decide y 0 salientes, y soltarlo a cuatro ojos con ⟨segunda cuenta⟩.»
5. **AU-9, CRM** (después de aceptar el PASO 1):
   > «Autorizo desplegar el CRM con la página Operación desde main ⟨hash de la fusión de 4bcd6e1⟩: build sellado y deploy-crm.sh.»
6. **Después, aparte y cuando usted decida:**
   - cada ampliación de plazas (AU-10);
   - la asignación automática (AU-11);
   - O-U7-1 (AU-12);
   - y, por último, el General (AU-13 y AU-15).
