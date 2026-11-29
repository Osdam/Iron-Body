# PT-17 · la v5, aprobada (H3), y la validación del presupuesto antes de pedir H4 (24-11-2026)

Autor: lead. Todo en solo lectura:
- `sonda-borrador-y-versiones.php`, en una transacción de solo lectura que se deshace;
- `presupuesto-v5.sql`, con `default_transaction_read_only=on`;
- y un `grep` de cuatro claves de la configuración en caché, sin ninguna otra.

## H3 · la aprobación, comprobada en el backend [C]
- **La v5:** `11b50c57` «Prueba de aceptación 5 · profesional 200», **APPROVED**, contenido `24b29173`, creada por la cuenta 32.
- **La revisión:** `approved`, **cuenta 38 (QA ULTRON - Revisor)**, el **24-11-2026 a las 23:20:49 UTC** (18:20 en Bogotá). Coincide con lo que dijo el propietario («6:20 p. m.»).
- **Cuatro ojos:** quien aprueba (38) no es quien creó la versión (32).

## El presupuesto del laboratorio [C]
- **Límites en producción** (configuración en caché, bloque del laboratorio):
  - `daily_budget_usd` = 2;
  - `run_budget_usd` = 0,50;
  - `max_runs_per_day` = 20;
  - `max_cases_per_run` = 12.
- **Días de presupuesto:** 23-11, 11 ejecuciones y US$ 1,6005; **24-11, 5 ejecuciones y US$ 0,7837** (la medición del compilador 7, de 13:52 a 13:59 UTC, todas `completed`).
- **Cuenta técnica (32):** 0 lanzamientos en la última hora.

**Lo que costó la medición del compilador 7**, la referencia para proyectar la del 8:

| | Por ejecución de 6 casos | La de 1 caso | Total de las 5 |
|---|---|---|---|
| Estimación máxima aceptada | US$ 0,402 | US$ 0,067 | US$ 1,675 |
| Coste real | de US$ 0,172 a 0,194 | US$ 0,037 | **US$ 0,784** |

El paquete del compilador 8 pesa un 0,55 % más (123 254 B frente a 122 578 B).

## Las dos opciones
| | Hoy (24-11 de Bogotá) | Mañana (25-11, desde las 00:00 de Bogotá) |
|---|---|---|
| Disponible | US$ 1,2163 de 2,00 | US$ 2,00 |
| Ejecuciones que quedan | 15 de 20 | 20 de 20 |
| Con costes como los del 7 | Cabe: unos US$ 0,78; el día acaba en unos US$ 1,57 y quedan unos 0,43 para la simulación (unos 0,08) | Cabe, con mucho margen |
| En el peor caso (cada ejecución al máximo estimado) | **NO cabe:** la 4.ª ejecución se rechazaría (0,7837 + 4 × 0,402 = 2,39) y la medición quedaría incompleta | **Cabe:** 1,675 y luego la simulación |
| Cuándo corta | Si las ejecuciones del 8 cuestan más de un 45 % que las del 7 | Nunca, dentro de las estimaciones del servidor |

**Recomendación del lead: mañana.** Por P-3 A, la medición es única: si no cumple, se para y no se vuelve a medir. Una medición cortada por presupuesto sería una medición perdida. Mañana cabe incluso en el peor caso.

**El kit:**
- se detiene sin gastar si el laboratorio no compila el paquete esperado (compilador 8, `8200e50e…3caa`) o si la versión no es la v5 con contenido `24b29173`;
- no aprueba, no da veredictos y no publica.
