# IM-OC-1 (b) · inscripción: kit de despliegue por E.1 y su vuelta atrás (02-12-2026)

**Qué despliega:** el `main` con la corrección y su enmienda A4-27 (**N**), sobre lo que sirve hoy producción, `fb653e44` (**P**). Va por la vía E.1 (`hotfix-backend.sh` `cc00d2df…`) y es solo código.

**Ficheros de producto que cambian (2):**
- `app/Services/Marketing/Ultron/ReferenceResolver.php`
- `app/Services/Marketing/Ultron/UltronCommitService.php`

El resto del diff son dos pruebas nuevas y documentación. No hay migraciones, rutas, configuración, arranque ni cachés.

**No toca:**
- c9.8: versión `5c6acd6c` en canario y paquete `863bc1f6`;
- prompts, reglas del Studio ni el tope de 200;
- frenos, plazas, modo, General ni campañas;
- n8n, Meta ni Sofía.

**Autorización:**
- Mensaje del propietario del 02-12-2026, ≈14:45 UTC (literal en `../literal-autorizacion.txt`).
- Su selección «Las dos partes (Recomendado)», ≈15:12 UTC.

## Ficheros

| Fichero | Qué hace | Escribe en producción |
|---|---|---|
| `imoc1b-desplegar.sh` | El lanzador. Con `IMOC1B_SOLO_COMPROBAR=si`, hace todas las comprobaciones previas y se para. | Sí, salvo con `IMOC1B_SOLO_COMPROBAR=si` |
| `imoc1b-vuelta-atras.sh` | Lleva de N a P, encadenada a su comprobación (HEAD = N y árbol limpio). Con `IMOC1B_VUELTA_SOLO_COMPROBAR=si`, solo la valida. | Sí, con `AUTORIZADO_IMOC1B_VUELTA_ATRAS=si` |
| `oc-posterior.php` | El estado del Centro de Operaciones. | No |
| `oc-previa-entorno.php` | La voz: llamadas vivas, cola `voice` y freno. | No |
| `latido.php` | Los carriles `agent` y `commercial`: turnos de ULTRON en cola y fallidos. | No |
| `esperados-app.txt`, `modificados-app.txt`, `nuevos-app.txt` | Los ficheros de producto: los dos cambian y ninguno es nuevo. | — |
| `lista.txt` | La lista permitida de E.1, que es el `git diff --name-only P..N` completo. El lanzador comprueba que coincide. | — |

**Cambio en `oc-posterior.php` frente a la copia del 01-12:**
- La copia del 01-12 esperaba nulos los presupuestos, los umbrales y las declaraciones del General.
- Desde el 02-12 a las 04:50 UTC están guardados por orden del propietario (30/h, 200/día, umbrales y tres declaraciones), con el General inactivo.
- Esta copia comprueba ese estado: activación y aprobación nulas, 30/200, y umbrales y declaraciones presentes.
- Deja la huella de los umbrales y las declaraciones. El lanzador exige que esa huella sea la misma antes y después.

## Ventana

El arranque y sus 3 minutos de plazo deben caer de :02 a :22 o de :32 a :52 UTC. Además, fuera de:
- las oleadas de 18:25–18:52, 18:55–19:22 y 19:55–20:22;
- las pasadas de bienestar de 11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05.

Desde unos 2 minutos antes y hasta que termine, **nadie escribe a la #991**.

## Orden

```bash
K=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/im-oc-1b-20261202/kit-despliegue
IMOC1B_SOLO_COMPROBAR=si IMOC1B_N=<N> IMOC1B_DESDE="2026-12-02 13:07:36" bash $K/imoc1b-desplegar.sh   # todo en verde
IMOC1B_VUELTA_SOLO_COMPROBAR=si IMOC1B_N=<N> bash $K/imoc1b-vuelta-atras.sh                            # «la vuelta atrás todavía no aplica»
AUTORIZADO_IMOC1B=si IMOC1B_N=<N> IMOC1B_DESDE="2026-12-02 13:07:36" bash $K/imoc1b-desplegar.sh       # el despliegue
```

**Después:**
- Repetir `oc-posterior` y la validación de la vuelta atrás, que entonces debe decir «APLICA».
- A los 5 y a los 15 minutos, comprobar errores, 5xx, workers y colas con `estado-antes-despues.sh` de `ee847434`.
- Pasar en solo lectura las sondas del canario (`../../general-20261202/studio/sonda-publicada.php`), de campañas (`../sonda-campanas.php`) y del webhook de Meta (`../../general-20261202/g1/sonda-suscripcion-ecos-2.php`), y los metadatos de n8n.

**Códigos del lanzador:**
- **0:** sin desvíos y todo en verde.
- **1:** no se lanzó, o abortó sin tocar nada.
- **3:** con desvíos.
- **5:** no terminó.
- **6:** sin desvíos, pero alguna comprobación de después en rojo.

## Vuelta atrás (preautorizada en el procedimiento E.1 ante una desviación crítica)

```bash
AUTORIZADO_IMOC1B_VUELTA_ATRAS=si IMOC1B_N=<N> bash $K/imoc1b-vuelta-atras.sh
```

Hace `git checkout --detach fb653e44` con umask 022 y `queue:restart`. Después verifica:
- P servido;
- los dos ficheros iguales a los de P;
- la caché de rutas sin cambios;
- 14 de 14 workers;
- `oc-posterior` en verde.

Las filas que escribió el código nuevo (respaldos con el proceso escrito) se quedan como historia. No hay nada que deshacer en la base.
