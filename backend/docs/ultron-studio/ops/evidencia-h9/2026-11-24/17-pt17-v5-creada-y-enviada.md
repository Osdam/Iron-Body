# PT-17 · la v5, creada y enviada a revisión (pasos H1 y H2, 24-11-2026)

Autor: lead, con la sesión de la cuenta técnica (32). Procedimiento de §3.6 de la especificación (evidencia 12): «Después prepara la versión 5 para la aprobación humana y medición final de PT-17» (propietario, 24-11).

## Antes: el borrador da la v4 [C]
`comprobacion-produccion/sonda-borrador-y-versiones.php`, en una transacción de solo lectura que se deshace. Después, 0 `production.ERROR`.
- **El borrador de la cuenta 32** (revisión 6, guardado el 11-11): contenido `24b29173`, IGUAL al de la canaria v3 y al de la v4. Con el compilador de hoy da el paquete `8200e50e`, la huella que espera el kit de medición.
- **Las versiones:**
  - v1 `ad1f1562` APPROVED;
  - v2 `4017639c` ROLLED_BACK;
  - `2e243853` ROLLED_BACK;
  - v3 `39cfae9f` CANARY;
  - v4 `640421de` APPROVED, sin publicar.

## H1 · creada (23:15 UTC) [C]
`sesion-tecnica.sh abrir` y `prueba-a.cjs crear`:
- **Datos:** «Prueba de aceptación 5 · profesional 200», **uuid `11b50c57-132f-492a-9e05-897544871049`**, DRAFT, contenido **`24b29173`**.
- **El borrador no se tocó:** se mantuvo la revisión 6, ya «profesional · 200».
- **Validación:** HTTP 200, `publishable: true`, con los avisos opcionales de siempre (E14 y E16).

## H2 · enviada a revisión (23:15 UTC) [C]
- **Envío:** `prueba-a.cjs enviar`, estado **REVIEW_REQUIRED**.
- **Sesión técnica cerrada:** la cuenta 32 queda en reposo, la sesión ya no vale (403) y la copia local se borró a las 23:15:39 UTC.

## Lo que sigue (personas, una intervención cada vez)
1. **H3:** aprobarla, la cuenta 27 o la 38 (no la 32, que la creó).
2. **H4:** el propietario autoriza por escrito el gasto de la medición. El kit, unos US$ 0,78; con la simulación, unos US$ 0,86 en el día; tope de US$ 2,00.
3. **H5 y H6:** el lead mide con el kit (`AUTORIZADO_PT17=si PT17_VERSION=11b50c57-132f-492a-9e05-897544871049`) y aplica `aceptacion-pt17.py`. Si no cumple, se para; no se vuelve a medir.
4. **H7 a H11:** simulación, veredicto, reversión de la v3, publicación de la v5 (cuenta 27, de 07:00 a 19:00 de Bogotá) y la quinta prueba real.
