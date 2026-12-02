# Simulación de los límites del modo General: tráfico real de 30 días (02-12-2026)

performance-specialist. Todo se hizo en solo lectura: transacción `READ ONLY`, `rollBack` y salida solo con recuentos. Producción está en `4be78386`.
Ventana simulada: 2026-11-02 00:35 → 2026-12-02 00:35 UTC, con un día previo de calentamiento.
Ficheros:
- `sim-limites.php` y su salida `sim-limites.salida.txt` (ejecutada a las 00:37 UTC, código de salida 0, stderr vacío).
- `sonda-salientes.php` y su salida `sonda-salientes.salida.txt`.

## 1. Tráfico que el General habría admitido (2 680 entrantes de prospectos, 314 conversaciones)

| Escenario | Turnos/30 d | Conv. | Hora (p50 / p95 activas · máx.) | Máx. en 60 min deslizantes (con la canaria) | Día UTC (p50 / p95 / máx.) | Presupuesto 30/h | 200/día |
|---|---|---|---|---|---|---|---|
| ALTO: sin revisión, asignación ni relevo | 2 040 | 282 | 4 / 18 · 35 | 43 | 64 / 104 / 121 | 15 denegados en 3 h | 0 |
| CENTRAL: revisión reconstruida (aproximada) | 936 | 211 | 3 / 11 · 28 | 36 | 24 / 59 / 67 | 6 en 1 h | 0 |
| BAJO: estado actual congelado | 627 | 143 | 2 / 8 · 22 | 31 | 19 / 40 / 43 | 1 en 1 h | 0 |

La tabla día a día está en las líneas `DIA` de la salida.

Sensibilidad (escenario ALTO): con 20/h se habrían denegado 108 turnos en 22 h; con 40/h, 3 turnos en 1 h; con 150/día, ninguno; con 100/día, 130 turnos en 10 días.

Exclusiones en 30 días:
- 558 medios sin texto: van a revisión, no a ULTRON.
- 35 reacciones.
- 47 turnos de la canaria.
- Revisión pendiente: 1 104 entrantes en el escenario CENTRAL y 1 413 en el BAJO.
- Cortesía humana, relevo y asignación: **0**.

## 2. Umbrales: fondo real más el General simulado (pasada cada 5 min, se baja si el valor supera el umbral)

Las tasas de la canaria se calculan sobre 39 turnos en 30 días:
- generación fallida: 2, el 5,1 % (el 11,1 % sobre los 18 turnos de los últimos 7 días);
- turnos mudos aproximados: 2;
- errores de entrega: 0 de 37 salientes;
- bloqueos: 0;
- relevos: 0.

Latencia del evento al commit: p50 12 s, p90 16 s.

| Umbral | Qué lo dispara en la simulación | Resultado |
|---|---|---|
| mudos 1 | Historial real: 2 mudos el mismo día, que ya superan el umbral en 11 pasadas. Con el General: 6 a 53 horas esperadas por encima. | Bajada prácticamente segura |
| bloqueados 5 | Las ráfagas reales de los prospectos producen 199 a 535 `superseded` en el commit. | 67 a 209 pasadas en 7 a 21 días: bajada en la 1.ª semana |
| entrega 3 | 0 errores reales. | No dispara |
| generación 3 | Con el 5 %, P(bajada en 30 d) = 17–54 %; con el 11 %, 86–100 %. | Depende de la tasa de fallo |
| relevos 5 | 0 `human_takeover` en 30 días. | No dispara |

Con todos los umbrales juntos, P(al menos una bajada en 30 días) = 1 en todas las variantes. La bajada abre un incidente alto que impide volver a pedir el General.

## 3. Hallazgos estructurales: hechos comprobados en código y datos

1. **La atención humana no se ve desde el CRM.**
   - En 30 días hay **0 salientes `human`**: el último es del 07-08 y en todo el historial solo hay 7.
   - Solo 7 de las 314 conversaciones tienen algún saliente, y todos son de la IA.
   - Las revisiones tienen **0 resoluciones en todo el historial**; hay 163 de 314 pendientes.
   - Consecuencia: la cortesía de 1 440 min, el relevo y la asignación nunca se activarían. La revisión funciona como una exclusión perpetua para cualquiera que haya mandado una foto o un audio.
   - Hipótesis: el personal contesta desde la app o desde otro número. Hay que verificarlo.
2. `blockedSends` suma los bloqueos `superseded`, que son el comportamiento correcto del commit cuando llega un mensaje más nuevo. En General, eso confunde el ritmo normal de escritura con una avería.
3. `humanHandoffs` cuenta `action_type = human_takeover`, que solo crean el relevo manual y el endpoint interno. Las derivaciones de ULTRON (`staff_review`) no cuentan.
4. Un mismo evento `failed` cuenta a la vez como error de generación y como turno mudo.

## 4. Recomendación

- **Presupuesto: mantener 30/h y 200/día.** El límite por hora solo corta 1 a 3 horas en 30 días y el diario no se alcanza nunca (máximo de 67 a 121). Con 150/día tampoco se habría cortado nada, si se quiere un techo más estrecho.
- **Mudos 1, entrega 3, generación 3 y relevos 5: mantener.** Los datos no justifican aflojarlos. Lo que los dispara es la tasa de fallo de la canaria, que es lo que hay que corregir y volver a medir con 100 turnos o más en 2–3 plazas antes de activar.
- **Bloqueados 5: no aplicarlo con la métrica actual.** Propuesta para `backend`: excluir `superseded` de `blockedSends`, con su prueba, y mantener 5. Subir a 15 sin ese cambio taparía bloqueos reales; solo con decisión expresa del propietario.
- **Bloqueante anterior a cualquier cifra:** el punto 3.1. Sin señal humana en el CRM, el General competiría con el personal. Corresponde a `architect`, `backend` y al propietario.

## 5. Limitaciones

- La base de la canaria es pequeña: 39 turnos de pruebas del propietario, no de prospectos. Los 2 fallos están agrupados, y Poisson supone que los fallos son independientes.
- El estado de revisión es aproximado: no hay historial de marcas ni de resoluciones.
- El modelo de `superseded` no está validado, porque la canaria tiene 0 casos reales. Incluye relevos que ocurren en el decide, así que es una cota alta.
- Los mudos se aproximan sin las excusas del vigía (freno, alcance, pausa), así que también son una cota alta.
- No se modelan las oleadas de la cola `commercial`. Los días van en UTC.
