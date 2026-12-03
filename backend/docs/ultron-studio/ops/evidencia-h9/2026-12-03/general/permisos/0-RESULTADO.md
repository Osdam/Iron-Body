# Permisos para aprobar General: verificación

Fecha: 03-12-2026, de 14:59 a 15:00 UTC, en solo lectura.

## Resultado: TODAVÍA NO está listo con las condiciones acordadas

El servidor ya aceptaría la aprobación de #26: tiene las llaves, #27 conserva `mode_general` y la lista está en 11/11. Faltan, sin embargo, dos condiciones de los cuatro ojos que fijó el propietario.

| Comprobación | Resultado | |
|---|---|---|
| #26 tiene `ultron.operations_view` y `ultron.mode_general` | Concedidas por #27 hoy a las 14:49 y 14:54 UTC. Efectivas en #26. | OK |
| Se retiran `users.manage`, `roles.manage` y `security.manage` | **SIGUEN CONCEDIDAS.** Las filas son de antes: `users.manage` por #2 el 23-09; las otras dos por #27 el 19-11. La auditoría de hoy no registra ningún cambio sobre ellas. #26 las tiene efectivas. | **FALTA** |
| Se retiran las 17 llaves de ULTRON | Retiradas: no queda ninguna fila (auditoría de 14:44 a 14:45 UTC por #27) | OK |
| Se conservan `ultron.view`, `ultron.publish` y `ultron.rollback` | Sí. `publish` y `rollback` se quitaron y se volvieron a conceder a las 14:45 | OK |
| `ultron.brake_release` sí y `ultron.brake_engage` no | `brake_release` concedida a las 14:50; `brake_engage` sin fila | OK |
| #27 conserva `ultron.mode_general` | Sí: Super Admin activa | OK |
| Requisitos de General | **11/11**, `READY=true` | OK |
| Modo operativo | Canarios; `general_activated_at` es null; no hay aprobaciones pendientes | OK |
| Contraseña de #26 cambiada por ella | **NO CONSTA.** No hay ningún cambio hoy, ni por Usuarios ni por `admin:password`. El último es del 02-12 a las 13:04:03 UTC, **hecho por #27 con una contraseña personalizada**, 2,5 minutos antes de que #26 revirtiera y publicara. | **FALTA** |

**Otras llaves tocadas hoy, sin cambio neto.** `telephony.*` (3) y `commercial_automation.*` (6) se quitaron entre las 14:45:18 y las 14:45:37 y se volvieron a conceder entre las 14:50 y las 14:55. Quedan como estaban.

**Cuentas activas con rol Administrativo:** solo la #26.

**Titulares de `ultron.mode_general`:** #2, #26, #27, #31 y #39.

## Lo que falta, en este orden

1. **La administradora cambia su propia contraseña.** Lo hace en persona y con su sesión de #26: Usuarios → su cuenta → «Restablecer contraseña». Así solo ella la conoce. Esto exige `users.manage`, que todavía tiene, y cierra sus otras sesiones.
2. **#27 quita del rol Administrativo** `users.manage`, `roles.manage` y `security.manage`.
3. **Verificación en solo lectura:**
   - el evento de contraseña de #26 lo hizo #26;
   - las tres llaves ya no están;
   - siguen `operations_view`, `mode_general` y `brake_release`;
   - la lista sigue en 11/11.
4. **Activación:** #27 pide General y la administradora lo aprueba con #26.

## Ficheros

| Fichero | Contenido |
|---|---|
| `1-permisos.txt` | Permisos del rol y de las cuentas |
| `2-lista-previa.txt` | Requisitos de General |
| `3-clave-y-cambios-del-rol.txt` | Cambios de contraseña y de permisos del rol |

## Segunda verificación (03-12, 15:09 UTC) — `4-pendientes-26.txt`, `5-lista-previa.txt`

| Comprobación | Resultado | |
|---|---|---|
| Contraseña de #26 cambiada desde su cuenta | Registrada a las 15:07:28 UTC por #26 (Administrativo), modo personalizado. Cerró 1 sesión: la de #26 iniciada a las 14:39:58 desde **otro navegador y otra red**. | OK (formal) |
| ¿Desde dónde se cambió? | Desde una sesión de #26 iniciada a las 15:06:59 con el **mismo navegador y la misma red** que usó #27 todo el día (#27 cerró sesión a las 15:05:59). A las 15:07:47 se entró con la clave nueva y se salió 3 s después. El propietario escribe: «entré con las nuevas credenciales». | **A CONFIRMAR** |
| Se retiraron `users.manage`, `roles.manage` y `security.manage` | **SIGUEN CONCEDIDAS.** No hay ningún cambio en Roles/permiso desde las 15:00 UTC. Lo probable es que se desmarcaran casillas que no llevan la etiqueta «servidor», que solo ocultan controles en ese navegador. | **FALTA** |
| Permisos para General | #26 tiene `operations_view`, `mode_general`, `view`, `publish`, `rollback` y `brake_release`. #27 conserva `mode_general`. Solo #26 tiene rol Administrativo. | OK |
| Requisitos | 11/11, `READY=true`. Modo Canarios, General inactivo, 0 aprobaciones pendientes. | OK |

## Constancia: el cambio de contraseña de #26 fue una gestión delegada

El 03-12 a las 15:07:28 UTC (10:07 Bogotá), el cambio de contraseña de #26 lo **ejecutó el propietario** con la sesión de #26. Lo hizo con autorización expresa de la administradora, que estaba ocupada.

- **NO** es un cambio realizado personalmente por ella.
- **NO** es una contraseña que solo ella conozca.

En consecuencia, mientras siga esta contraseña, #26 no sirve como segunda persona independiente para aprobar General frente a #27.

> Literal del propietario: «Aclaro quién cambió la contraseña: lo hice yo con autorización expresa de la administradora, porque estaba ocupada. Regístralo como una gestión delegada ejecutada por mí; no como un cambio realizado personalmente por ella ni como una contraseña que solo ella conoce.»

## Tercera verificación (03-12, 15:24 UTC): `6-tres-llaves-y-aprobadores.txt` y `7-lista-previa.txt`

| Comprobación | Resultado | |
|---|---|---|
| `users.manage`, `roles.manage` y `security.manage` fuera de Administrativo | Sin fila: NO concedidas. Las retiró #27 entre las 15:18:19 y las 15:18:44 UTC. `users.view` se quitó y se volvió a poner, sin cambio neto. | OK |
| #26 conserva lo necesario para General | `operations_view`, `mode_general`, `view`, `publish`, `rollback` y `brake_release`. No tiene ninguna de las tres llaves. | OK |
| #27 (quien pide) | Super Admin activa, con `mode_general` | OK |
| #31 puede aprobar una petición de #27 | Sí. Super Admin activa, `mode_general` y `operations_view`. Último acceso: 26-11 a las 17:09 UTC. Sin sesión abierta. | OK |
| #39 puede aprobar una petición de #27 | Sí. Super Admin activa, `mode_general` y `operations_view`. Último acceso: 01-12 a las 20:39 UTC. Sin sesión abierta. | OK |
| Requisitos | 11/11, `READY=true`. Modo Canarios, General inactivo, 0 aprobaciones pendientes. | OK |

**Ninguna aprobación de General está hecha.**
