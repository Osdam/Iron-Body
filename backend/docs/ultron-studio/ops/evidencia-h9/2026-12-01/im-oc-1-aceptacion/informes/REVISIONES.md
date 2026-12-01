# IM-OC-1 · revisiones independientes (resumen del lead)

El agente `reviewer` revisó la corrección dos veces, en solo lectura y sin ejecutar PHPUnit. Las suites las ejecutó el lead o el implementador, y se citan en `integracion/` y `antes-despues/`. Criterio de parada fijado de antemano: después de la primera ronda, **una sola** verificación cerrada; solo se abre otra ronda si aparece otro bloqueante.

## Ronda 1 (`290d5007..75cedcab`, 20:25 UTC) · NO APTO

- **B1, bloqueante.** El respaldo de un plan concreto leía los beneficios con `Plan::benefitsArray()`, que ante un JSON inválido lo trocea por comas. En producción, los planes 2 y 4 tienen el JSON roto (O-U7-1), y una sonda del 01-12 leía, para el plan 4, `["[\"Acceso ilimitado al gimnasio\"", …]`. El cliente habría recibido «Incluye [\"…» con comillas y corchetes.
- **I2.** Una pregunta general con un plan en foco recibía el precio de ese plan.
- **I3.** «Buenas tardes» o «muchas gracias» repetidos desactivaban el filtro de novedad.
- **Menores:**
  - **M5:** la regla de «cómo empezar» no tenía límites de palabra.
  - **M6:** la prueba del caso 2 admitía dos salidas.
  - **M7:** el informe del canario no cuenta las anulaciones.
- **Notas:**
  - el turno de lista del PT-17 queda excluido en todas sus formas;
  - los vetos del camino normal se mantienen;
  - Legacy no cambia;
  - los registros no llevan datos personales.

**Corregido en `e33996b8`:**
- B1: lector estricto del c9; si la lectura no es válida, no sale «Incluye».
- I2: el entrante tiene que nombrar exactamente un plan.
- I3: hace falta una pregunta, y se excluyen las cortesías.
- M5: se usa `HOW_TO_START`.
- M6: la prueba admite una sola salida.

M7 no se hizo, porque obligaba a tocar una prueba existente.

## Verificación de cierre (`75cedcab..e33996b8`, 21:05 UTC) · APTO CON OBSERVACIONES

B1, I2, I3, M5 y M6 quedan cerrados, sin regresiones. Observaciones:
- **O1:** con I2, un plan rechazado podía citarse en el respaldo.
- **O2:** «¿Cómo hago para cancelar?» recibía el texto de pago.
- **O3:** había un docblock fuera de sitio, y la prueba `test_4e` no comprobaba el plan en foco.
- **Proceso:** la enmienda pasa a ser A4-22/L9-138; la puerta del H9 está en rojo en la rama; hay que declarar la diferencia del laboratorio.

**Corregido en `38ac140d`:** O1, O2 y O3. El lead lo verificó: los controles 4g y 4h fallan sobre `e33996b8` y pasan sobre `38ac140d`. Fin de las rondas.
