# PT-17 · medición de aceptación de la v5 con el compilador 8: NO SUPERA LOS UMBRALES (24-11-2026)

Autor: lead.

**Autorizaciones del propietario:** AUT-PT17-HOY (literal en la conversación del 24-11):
- el tope del laboratorio sube temporalmente a US$ 2,70 solo ese día;
- el gasto de la medición;
- la simulación, **solo si supera los umbrales**.

No permite publicar la v5, revertir la v3, repetir la medición si falla ni tocar otros topes.

## 1. El tope temporal [C]
- **Subida** a las **23:33:34 UTC** (18:33 de Bogotá): `.env` de producción, línea 560, `ULTRON_STUDIO_LAB_DAILY_BUDGET_USD` de 2 a 2.70.
  - antes, una copia del `.env` en `/root`;
  - solo cambió esa línea (2 líneas distintas, 0 variables más);
  - el `.env` conservó www-data:www-data 600;
  - `config:cache` como www-data, con la caché en 600;
  - valor efectivo: 2.70. Los demás topes, sin cambios: 0,50 por ejecución, 20 al día y 12 casos por ejecución.
- **Seguridad antes de lanzar:** producción `e750dd2c`, compilador 8, monitor 4/4 OK, 0 errores, 14 workers; voz: salientes no, freno #9 echado.
- **Restablecido** a las **23:42:14 UTC** (18:42 de Bogotá), en cuanto la medición no superó los umbrales (no hay simulación):
  - el `.env` quedó IDÉNTICO byte a byte a la copia de antes del cambio (0 diferencias);
  - `config:cache` como www-data, con la caché en 600;
  - valor efectivo: 2; los demás, igual que antes;
  - la copia temporal, ya idéntica, se borró;
  - 14 workers RUNNING.
- **El tope estuvo en 2,70 unos 9 minutos.** El gasto del día terminó en **US$ 1,4885, por debajo del tope original de US$ 2,00.**

## 2. La medición [C]
**Primer intento (23:34:10 UTC): parado en la comprobación previa, sin lanzar nada y sin gasto.**
- La comprobación previa confirmó que el peor caso cabía: US$ 1,6778 frente a 1,9163 disponibles.
- Después, la estimación informativa de la simulación con los 17 escenarios activos dio 422 («no más de 12») y el lanzador se detuvo. Fue un error del lead en la comprobación previa.
- En el servidor: 0 ejecuciones del compilador 8 y lo comprometido sin cambios (783 695).
- Se corrigió la comprobación (la simulación pasa a ser solo informativa) y se relanzó con las mismas llaves, sin usar. **No es una repetición de la medición: no había empezado.**

**La medición (de 23:35:16 a 23:41:23 UTC; de 18:35 a 18:41 de Bogotá):**
- `medir-pt17.sh` sobre la v5 `11b50c57`, con la sesión de la cuenta técnica (cerrada al final; 403).
- 5 de 5 ejecuciones `completed`: `68380359`, `8fa77656`, `017686e6`, `177cc12d` y `d96052c8`.
- En todas: compilador 8, paquete `8200e50e`, `motor-S2-c8-2026-11-22.1` y `gpt-4.1-mini`.
- Máximo estimado por ejecución de 6 casos: US$ 0,4027; la de 1 caso, 0,0671.
- **Gasto real: US$ 0,7048**, el de los 25 casos. El día: 1 488 529 micros, 10 de 20 ejecuciones.

## 3. Aceptación [C]
`aceptacion-pt17.py`, con los umbrales sin cambios, contra la versión, la huella y el compilador 8:
- **Validez:** 25 casos en 5 ejecuciones (de 18:35:22 a 18:41:00 en Bogotá), todos sobre la v5, el paquete `8200e50e`, el compilador 8 y `gpt-4.1-mini`. 20 del turno de planes (E-001 a E-005, 4 de cada uno) y 5 de la combinada (E-006).

| Criterio | Umbral | Resultado |
|---|---|---|
| Escritas por el modelo con la lista válida | ≥ 17 de 20 | **12 de 20 (60 %): NO** |
| Válidas al primer borrador | ≥ 12 de 20 | **0 de 20: NO** |
| `price_written` | 0 | 0 |
| `unknown_marker` | 0 | 0 |
| Fallo grave del revisor sobre una lista válida | 0 | 0 |
| Longitud final de las del modelo | ≤ 320 | máx. 251 (12 de 12) |
| Recortadas | 0 | 0 |
| Respaldos injustificados | 0 | 0 |

**Dónde se pierde, con los datos de la medición:**
- **Respaldos:** 8, todos justificados (5 `plans_overview` y 3 `critic_failed` con defectos de lista).
- **Primer borrador:** mediana de 357 caracteres y máximo de 524. Defectos: `length_over_cap` 16, `plans_overview/missing` 13 (sin ranura) y `name_written` 7.
- **Forma de la lista** (`aceptacion-detalle.py`):
  - forma B CON ranura → modelo: 11;
  - forma B sin ranura → modelo: 1 (dentro del límite de §6, que es 3);
  - forma B sin ranura → respaldo: 8. El último borrador escribía los nombres a mano («el Plan Valera, Plan Mensual y Plan Élite») en lugar de la ranura.
- **Borradores usados:** 12 casos con 2 borradores y 8 con 3.
- **Combinada:** 3 de 5 escritas por el modelo.

**Comparación con el compilador 7** (misma medición, 24-11 a las 13:52 UTC, v4): 9 de 20 escritas por el modelo y 0 al primer borrador. Con el 8: 12 de 20 y 0 al primer borrador.

## 4. Decisión (reglas del propietario)
- **P-3 A:** «si no cumple, se para; no se vuelve a medir».
- **AUT-PT17-HOY:** la simulación solo si supera los umbrales.

Por tanto:
- **No se lanza la simulación.**
- **No se repite la medición.**
- **No se publica la v5:** queda APPROVED y sin publicar.
- **La v3 sigue en canario:** la canaria de WhatsApp continúa por Legacy, sin cambios para los clientes.

**PT-17 queda NO ACEPTADO con esta medición.** Lo que siga es decisión del propietario.
