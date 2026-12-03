# G-1 · atención humana desde la app WhatsApp Business (coexistencia): CERRADO

**Cierre:** 03-12-2026, ≈14:25 UTC (09:25 Bogotá), **por decisión y validación funcional del propietario**. La comprobación funcional la hizo él. Ni el lead ni ningún agente repitió la prueba.

> Literal del propietario: «Confirmo que ya realicé la prueba G-1 y funciona: después de la intervención humana, ULTRON se abstuvo de responder. Registra G-1 como cerrado con mi validación funcional, deja constancia en el checkpoint y conserva la evidencia técnica disponible. La comprobación funcional la realicé yo.»

## Evidencia técnica disponible

Leída en solo lectura el 03-12 entre las 14:27 y las 14:31 UTC. Las sondas y sus salidas están en esta carpeta.

### 1. Los ecos llegan y se guardan como atención humana

- **`3-ecos-desde-suscripcion.txt`.** Desde la suscripción de `smb_message_echoes` (02-12, 13:40 UTC) hay **113 respuestas del personal desde la app**, en 47 conversaciones. Todas están guardadas como salientes `human` con origen `business_app`.
- **`2-evidencia-contacto-eco.txt`.** El de hoy es el #9744 de la conversación #200, a las 13:45:32 UTC.

### 2. ULTRON no habló después del personal

En las 47 conversaciones hay **0 salientes de ULTRON después del primer eco**. En 10 de ellas el contacto volvió a escribir después de la respuesta humana. Esto concuerda con lo que observó el propietario.

### 3. La regla de General, evaluada sobre esos casos reales

Fichero: `4-general-sobre-ecos-reales.txt`. En los 8 casos con un entrante posterior que se pudieron evaluar, `UltronScope::generalExclusion()` excluye el turno:

- 7 por `staff_review_pending`, una regla humana que va antes en el orden de comprobación;
- 1 (la #775) por **`recent_human_intervention`**, que es la cortesía de 1 440 min que alimenta el eco.

En los 8 casos la cortesía está activa ahora mismo (`recentHumanIntervention = true`).

## Límites de la evidencia

Constan para que el cierre sea informado.

- **No hay una prueba en la canaria #991.** Desde el 02-12 a las 13:00 UTC, la #991 solo tiene los 3 turnos del canario de ayer, de 13:15 a 13:17 (`3-ecos-desde-suscripcion.txt [2]`). No hay ningún eco ni ningún mensaje hoy (`1-evidencia-g1-991.txt`).
  - Por eso la #991 **no** está en cortesía de 24 h: ULTRON sigue disponible en ella.
- **Las conversaciones donde el personal contestó no estaban en el alcance de ULTRON.** El modo es Canarios y la única plaza es la #991, así que en ellas ULTRON no habría contestado en ningún caso (`not_in_scope`). La abstención observada no distingue, por sí sola, la regla G-1 del alcance. Lo que sí la demuestra es el punto 3: con el General activo, esos turnos se habrían excluido.
- **El camino del turno en vuelo (`human_replied`) no se ejercitó en producción.** Es el caso en que el personal contesta mientras ULTRON está preparando su respuesta. Lo cubren las pruebas automáticas (A4-26 y el E2E del General).

**Cómo completarla sin repetir la prueba:** durante la supervisión de 15 minutos del General, comprobar que las conversaciones con respuesta del personal quedan excluidas con un motivo de atención humana.

## Ficheros

| Fichero | Contenido |
|---|---|
| `sonda-g1-991.php` → `1-evidencia-g1-991.txt` | La #991 en la ventana de hoy |
| `sonda-g1-contacto-eco.php` → `2-evidencia-contacto-eco.txt` | El eco de hoy (#200) |
| `sonda-g1-ecos-desde-suscripcion.php` → `3-ecos-desde-suscripcion.txt` | Todos los ecos desde la suscripción, y la #991 desde ayer |
| `sonda-g1-general-sobre-ecos-reales.php` → `4-general-sobre-ecos-reales.txt` | La regla de General sobre ecos reales |

**Antecedentes, en `../../general-20261202/g1/`:**

- 02-12 a las 13:44 UTC: suscripción y primer eco.
- A4-26: G-1 desplegado en `7c8fc263`.
