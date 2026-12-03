# ULTRON STUDIO · Acta de cierre definitivo

03-12-2026 · Autor: lead (Claude) · **BORRADOR para la firma del propietario.** Horas en UTC; Bogotá = UTC − 5.

Este documento separa tres cosas:

- lo **verificado en producción**;
- lo que queda para la **aceptación comercial**;
- los **pendientes de mantenimiento**, que no son condiciones de la entrega salvo que se diga.

El lead no ha hecho ningún cambio funcional ni ninguna prueba invasiva. Todas sus comprobaciones fueron de solo lectura.

## 1. Resultado de la verificación posterior y de la supervisión (15:42–15:57)

**Veredicto a T+15 (15:57:48 UTC): GENERAL ACTIVO Y ESTABLE, técnicamente verificado.**

**Lo que se vio en la ventana:**

- 5 cortes: T+5, T+6,6, T+10 y T+15.
- Durante toda la ventana: 0 errores, 0 trabajos fallidos, 0 frenos y 0 desvíos.
- Lista previa en 11/11 en todos los cortes.
- API 200 y workers 14/14.

**Lo que todavía no se ha visto:** **ninguna respuesta comercial de ULTRON en General.** Hasta T+15:

- entró **un solo** mensaje nuevo: el #9758 de la conversación #921, a las 15:55:54;
- el servidor lo **excluyó correctamente** por `staff_review_pending`, la conversación con revisión pendiente del personal;
- hubo 0 turnos admitidos y 0 salientes de ULTRON.

Las cifras de T+6,6 son dos cortes tomados a las 15:49, por un fallo del bucle de espera del lead; se repitieron a T+10 y T+15 con la espera corregida.

| # | Comprobación | Resultado | Estado |
|---|---|---|---|
| 1 | Modo General activo | `scope general`, modo efectivo `general`, activado a las 15:42:25 | ✅ |
| 2 | Versión `5c6acd6c` y paquete `863bc1f6` | PUBLISHED, íntegra, cabeza seq 10 «promote» con firma válida, sello `applied`. «El resto» y la canaria reciben Studio `5c6acd6c`/`863bc1f6`, comprobado en 5 conversaciones sin plaza. Ver la nota sobre la deriva. | ✅ |
| 3 | Lista previa | 11/11 hasta T+15 (15:57:49). **10/11 desde las 16:00:17**: el monitor del H7 abrió el incidente **#11 `publication_drift` (alto)** por la deriva `governance.canaryOnly`, que es propia del General. Ver el apartado 1 bis. | ⚠️ |
| 4 | Identidad y autorización de quienes pidieron y aprobaron | **Operación delegada**: ver el detalle debajo de la tabla | ⚠️ A REGULARIZAR |
| 5 | Salud | API `/up` y `/api/health`: 200. Workers 14/14 RUNNING. Colas vacías. 0 trabajos fallidos. 0 ERROR/CRITICAL desde la activación. Carga 0,3; disco al 16 %. | ✅ |
| 6 | Respuestas comerciales reales | **Ninguna observada.** Entró 1 mensaje (15:55:54, #921) y se excluyó con razón (`staff_review_pending`). 0 turnos admitidos y 0 respuestas de ULTRON. | ⚠️ SIN DATOS |
| 7 | G-1 (atención humana) | 0 salientes de ULTRON en conversaciones con atención humana. Regla activa (cortesía de 1 440 min). Ver el apartado 3. | ✅ (sin casos nuevos) |
| 8 | Presupuesto y bajada automática | 30/h y 200/día, con 0/30 y 0/200 consumidos. Umbrales 1/5/3/3/5. Medidas de la guarda en 0. Vigía y guarda pasando cada 5 min. | ✅ |
| 9 | Frenos de ULTRON | Ver el detalle debajo de la tabla | ✅ |
| 10 | Sofía Voice | Freno de la voz echado. 0 llamadas desde la activación y 0 en las últimas 24 h. | ✅ |

**Detalle del punto 4 (identidad y autorización).**

- Lo que registró el servidor:
  - Pidió #27 (Super Admin) a las 15:31:48 y aprobó #39 (Super Admin) a las 15:42:25.
  - Son cuentas distintas y las dos tienen las llaves.
  - El servidor exigió los cuatro ojos y la lista en verde.
- **Constancia, por aclaración del propietario (03-12):** la aprobación desde #39 fue una **operación delegada que hizo el propietario**, con autorización expresa de Óscar, titular de #39.
  - **No fue una aprobación presencial e independiente.**
  - Coincide con los datos: las dos sesiones, desde el mismo navegador y la misma red; #27 cerró a las 15:40:01 y #39 entró a las 15:41:02.
  - Por decisión del propietario, el General **no se revierte**. El asunto queda **pendiente de regularizar** (M-0).

**1 bis · Incidente #11 `publication_drift` (hallazgo posterior a T+15).**

- **Qué pasó:**
  - La pasada del monitor del H7 de las 16:00:17 salió con código 1 («El Studio NO cuadra: publication»); integraciones y prompts, en OK.
  - Abrió el #11, alto y abierto.
  - En seco, lo único que no cuadra es `publication`: es la deriva `governance.canaryOnly`, que el General provoca por diseño.
- **Lo que no cambia:**
  - El General sigue activo y sirviendo; la guarda solo baja por umbrales.
  - La voz no se ve afectada.
- **Consecuencias:**
  - La lista previa queda en 10/11, así que reanudar o volver a pedir el General exigirá resolverlo.
  - Con el General activo, cada pasada (:00 y :30) volverá a abrirlo y dejará un ERROR del programador.
- **Diagnóstico:** el runbook solo preveía que esa deriva bloquea publicar y promover; el monitor no reconoce el General. No es crítico para el servicio.
- **Lo que no se ha hecho:** cambiar nada ni revertir. Queda como M-13 para una corrección autorizada.

**Error propio del lead:** a las 16:10:39 una consulta en línea con un nombre de tabla equivocado dejó un `production.ERROR` en el log. No tuvo efecto funcional. Se repitió como sonda en fichero.

**Detalle del punto 9 (frenos).**

- Freno de ULTRON suelto: 0 echados desde la activación y 0 abiertos.
- Pueden echarlo #2, #27, #31 y #39.
- Pueden soltarlo, a cuatro ojos, #2, #26, #27, #31 y #39.
- No se ejercitó: no se permitía ninguna prueba invasiva.

**Nota sobre la deriva.** En General, el Studio declara `governance.canaryOnly = true` y el motor lee `false`. Es la deriva **documentada** (runbook §1, prueba E2E):

- no cambia lo que se sirve;
- impide publicar o promover mientras el General esté activo;
- para cambiar de versión hay que bajar antes a Canarios.

## 2. Cronología

| Cuándo | Qué | Quién |
|---|---|---|
| 02-12 13:06:45 / 13:07:36 | Revertir `d11d7485` y publicar `5c6acd6c` en canario | #26 |
| 02-12 13:15–13:17 | 3 turnos reales en la canaria #991: sellados `applied` | Propietario |
| 02-12 16:34 | IM-OC-1B desplegado (API `22f655d5`), aceptado técnicamente | Lead (E.1) |
| 03-12 13:57 | Verificación previa: **APTA PARA PROMOVER**. 24 h, 3/3 turnos, 0 frenos, acta 0, firma ok | Lead (solo lectura) |
| 03-12 14:12:03 | Promoción de `5c6acd6c`, entrada 10 de la cadena | Cuenta #26 |
| 03-12 ≈14:25 | G-1 cerrado por validación funcional del propietario (ver el apartado 3) | Propietario |
| 03-12 14:44–14:55 | Rol Administrativo: retiradas 17 llaves de ULTRON; concedidas `operations_view`, `mode_general` y `brake_release` | #27 |
| 03-12 15:07:28 | Contraseña de #26: **gestión delegada ejecutada por el propietario** con autorización expresa de la administradora. No es un cambio personal de ella ni una contraseña que solo ella conozca. | Propietario, en la sesión de #26 |
| 03-12 15:18 | Retiradas `users.manage`, `roles.manage` y `security.manage` del rol Administrativo | #27 |
| 03-12 15:31:48 | Petición de activar el General | #27 |
| 03-12 15:42:25 | Aprobación y **General activo** | #39 |
| 03-12 15:42–15:57 | Supervisión de 15 min en solo lectura | Lead |

## 3. G-1: atención humana desde la app WhatsApp Business

**Cerrado el 03-12 por validación funcional del propietario.** Su literal y la evidencia están en `g1/0-G1-CERRADO.md`.

**Evidencia técnica:**

- Hay 113 ecos guardados como atención humana, en 47 conversaciones.
- No hay ningún mensaje de ULTRON después de que el personal contestara.
- La regla de General excluye los 8 entrantes reales que se evaluaron: 7 por `staff_review_pending` y 1 por `recent_human_intervention`.

**Límites que quedan registrados:**

- No hubo prueba en la #991.
- El camino del turno en vuelo (`human_replied`) no se ejercitó en producción.

## 4. Aceptación comercial: qué se entrega

- **ULTRON STUDIO en producción, con el modo General ACTIVO** desde el 03-12 a las 15:42 UTC. Atiende todas las conversaciones elegibles con la versión c9.8 (`5c6acd6c`, paquete `863bc1f6`).
- **Centro de Operaciones**, con estas funciones:
  - modos Canarios, General y apagado;
  - plazas;
  - pausa;
  - freno inmediato, y su liberación a cuatro ojos;
  - bajada automática por umbrales;
  - presupuesto 30/h y 200/día;
  - reglas de atención humana, incluidos los ecos de la app;
  - lista previa de 11 puntos;
  - historial.
- **Manual de operación** (`general-20261202/RUNBOOK_MODO_GENERAL.md`).
- **Fuera de la entrega:**
  - Sofía Voice, parada a propósito con su freno echado;
  - las frases prohibidas propias del negocio, que aún no están configuradas.

**Condiciones para firmar la aceptación comercial,** a decidir por el propietario:

- **C-1. Independencia de la aprobación.** El propietario aclaró que fue una **operación delegada**, hecha por él con autorización expresa de Óscar. Queda registrada así y pendiente de regularizar (M-0). El General no se revierte, por decisión del propietario.
- **C-2. Primeras respuestas reales.** En la ventana no entró ningún mensaje. Hay que revisar una primera muestra de respuestas de ULTRON en General:
  - runbook §4: una por hora en horario de atención durante 48 h;
  - el acta diaria con `ultron:canary-report` y los contadores.

## 5. Pendientes de mantenimiento

Separados de la aceptación comercial: no la bloquean salvo C-1 y C-2.

| # | Pendiente | Tipo | Quién decide |
|---|---|---|---|
| M-0 | **Regularizar los cuatro ojos del General.** La aprobación desde #39 fue delegada (la hizo el propietario con autorización de Óscar). El titular la ratifica por escrito, o se repite con una segunda persona presente cuando se baje y se vuelva a pedir. | Gobierno | Propietario y Óscar |
| M-13 | **El monitor del H7 no reconoce el General.** Abre `publication_drift` (#11, alto) en cada pasada por la deriva `governance.canaryOnly`, deja un ERROR cada 30 min y pone la lista previa en 10/11. Arreglo de código con autorización, o reconocimiento manual del #11 | Operación / código | Propietario |
| M-1 | Contraseña de #26 conocida por el propietario (gestión delegada): que la administradora fije una propia antes de volver a usar #26 en unos cuatro ojos | Seguridad / gobierno | Propietario y administradora |
| M-2 | Desactivar la cuenta #2: Super Admin, sin uso desde el 30-09, con todas las llaves | Seguridad | Propietario (autorización pendiente) |
| M-3 | `TRAINER_OTP_DEV_BYPASS` y las 13 sesiones viejas de entrenadores. Diagnóstico entregado el 02-12, en `seguridad-general-20261202/13-diagnostico-trainer-otp-dev-bypass.md` | Seguridad (fuera de ULTRON) | Propietario |
| M-4 | `APP_REVIEW_DEMO_ENABLED=true`: OTP fijo de la cuenta demo de socios | Seguridad (fuera de ULTRON) | Propietario |
| M-5 | G-1 en vivo: que el camino `human_replied` y las exclusiones queden vistas en General con tráfico real | Observación | Lead (solo lectura) |
| M-6 | Falso positivo de cancelación de IM-OC-1B, registrado como riesgo residual (A427-8) y sin corregir | Motor | Propietario |
| M-7 | Pregunta repetida → el crítico la rechaza → sale la ficha del gimnasio. Comportamiento conocido; el arreglo de fondo (motor/prompts) va con autorización aparte | Motor | Propietario |
| M-8 | Sofía Voice: incidente #9 abierto y freno echado. Reactivarla es otra decisión | Voz | Propietario |
| M-9 | Actas y evidencias del 02-12 y del 03-12 sin commit en la rama `feat/ultron-studio-h9` | Documentación | Propietario (orden de commit) |
| M-10 | Limpieza de los árboles temporales (`_worktrees/im-oc-1b*`, `login-seguridad`…) | Mantenimiento | Propietario (autorización) |
| M-11 | Capacitación audiovisual: capítulos 2 a 8 | Formación | Propietario |
| M-12 | Copias de la clave antigua del laboratorio (revocada, HTTP 401) en los transcripts locales: sin riesgo | Higiene | — |

**Nota operativa.** Con el General activo no se puede publicar ni promover en el Studio. Para cambiar de versión:

1. bajar a Canarios;
2. publicar en canario;
3. reunir 24 h de evidencia;
4. promover;
5. volver a pedir el General a cuatro ojos.

## 6. Evidencias (en `_checkpoints/general-20261203/`)

| Carpeta | Contenido |
|---|---|
| `previa-promocion/` | Verificación previa: `0-RESULTADO.md` y las sondas 1–6 |
| `post-promocion/` | Resultado de la promoción y borrador de feedback de la clave: `0-RESULTADO.md` |
| `g1/` | Cierre de G-1 y 4 sondas |
| `permisos/` | Permisos de #26/#27/#31/#39, contraseña delegada y las tres llaves retiradas |
| `supervision/` | T0 a T+15, oferta del resto, sesiones de quienes pidieron y aprobaron, lista previa, salud |
| `../general-20261202/` | Preparación del General, entrega comercial, runbook y rotación de la clave |

## 7. Firma

- [x] C-1 aclarada: **operación delegada**, hecha por el propietario con autorización de Óscar. Pendiente de regularizar (M-0).
- [ ] Incidente #11 / M-13: decisión sobre el monitor del H7 con el General activo.
- [ ] C-2 cumplida: **primera muestra de respuestas reales** revisada.
- [ ] Aceptación comercial firmada por el propietario.
