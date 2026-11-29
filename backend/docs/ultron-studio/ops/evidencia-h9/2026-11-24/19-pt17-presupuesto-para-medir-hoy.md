# PT-17 · ¿se puede medir HOY con la garantía de terminar? Cálculo del tope mínimo (24-11-2026)

**Contexto.** El propietario decide intentar cerrar PT-17 hoy, en lugar del 25-11 de su AUT-PT17-MEDICIÓN: «Si el límite actual de US$2,00 diarios no garantiza completar las cinco ejecuciones, indícame el incremento mínimo excepcional necesario y solicítame su autorización expresa antes de modificar cualquier tope».

Todo lo de aquí se leyó en solo lectura:
- `presupuesto-hoy.sql`, con `default_transaction_read_only=on`;
- el código de `main` (`e750dd2c`);
- el `.env` y la caché de configuración del servidor, solo el nombre y el número de la variable.

## La regla del servidor [C, código]
`StudioLabRuns` (al crear la ejecución, `:270-279`, y en la estimación, `:915-931`) admite una ejecución solo si:
- **`maxMicros` ≤ tope diario − gastado − reservado** del día de Bogotá (`committed()`, `:515-539`);
- **`maxMicros` ≤ tope por ejecución** (US$ 0,50);
- **ejecuciones del día < 20.**

El kit lanza las ejecuciones de una en una y espera a que termine cada una, así que lo reservado es 0 en cada admisión. El peor caso que admite el servidor es que cada ejecución cueste su máximo estimado.

## Los datos [C]
- **Tope diario:** US$ 2 (`.env` de producción, línea 560; caché de configuración de www-data, 600, del 24-11 a las 18:02 UTC). Tope por ejecución: US$ 0,50. Máximo de ejecuciones: 20 al día.
- **Comprometido el 24-11:** gastado 783 695 micros, reservado 0, 5 ejecuciones. **Disponible: US$ 1,2163.**
- **Máximos de la medición del compilador 7:** 402 122 micros por ejecución de 6 casos y 66 968 la de 1 caso. El paquete del 8 pesa un 0,55 % más.
- **Máximo de la simulación del Studio** (11 escenarios, H7): 199 953 micros (ejecuciones 9 a 11).

## El cálculo
| Lo que debe caber, en el peor caso | US$ |
|---|---|
| Lo ya comprometido hoy | 0,7837 |
| + la medición: 4 × 0,4021 + 0,0670 | 1,6755 (con un 1,5 % de margen por el paquete del 8: 1,7006) |
| **= tope mínimo para la medición sola** | **2,4592**; con el margen, **2,4843** |
| + la simulación (H7), su máximo | 0,1999 |
| **= tope mínimo para la medición y la simulación** | **2,6591**; con el margen, **2,6842** |

**Con US$ 2,00, la 4.ª ejecución se rechazaría en el peor caso** (0,7837 + 3 × 0,4021 + 0,4021 = 2,39). La medición podría quedar incompleta y, por P-3 A, no se repite. **No se lanza con el tope actual.**

## Lo que se propone al propietario
**Tope temporal de US$ 2,70 solo para el 24-11 de Bogotá** (+US$ 0,70). Cubre la medición y la simulación incluso en el peor caso, y deja el veredicto de QA para esta noche.

- **Mínimo para la medición sola:** US$ 2,50 (+US$ 0,50). Con él, la simulación cabría con los costes reales esperados, pero no está garantizada en el peor caso.
- **Gasto real esperado:** unos US$ 0,86 (medición y simulación). El día acabaría en unos US$ 1,65.
- **Cómo se cambiaría** (solo con la autorización expresa):
  1. copia del `.env`;
  2. la línea 560 a 2.70;
  3. `config:cache` como www-data;
  4. comprobar el valor efectivo, los workers y el disponible (`estimate`) antes de lanzar.
- **Vuelta a US$ 2,00:** en cuanto termine la simulación, y como muy tarde antes de las 23:59 de Bogotá, para que el 25-11 vuelva a tener 2,00.

**La publicación de la v5 no puede ser hoy.** La ventana de publicar (de 07:00 a 19:00 de Bogotá, un control de seguridad) se cierra antes de que acaben la medición y la simulación. H9 y H10 quedan para el 25-11, desde las 07:00.
