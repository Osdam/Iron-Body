# PT-17 · puerta 2 · revisión de seguridad anticipada de la ranura `{{LISTA_DE_PLANES}}` (24-11-2026)

**Quién y cómo:**
- La hizo el agente `security`, en solo lectura, sobre el código de L1 EN CURSO (`_worktrees/pt17-puerta2-c8`) y la especificación (evidencia 12).
- Solo ejecutó una sonda de expresiones regulares fuera del repositorio; ninguna prueba del repositorio.
- La pidió el propietario («una revisión de seguridad anticipada, únicamente de lectura»).
- La revisión final y la batería se hacen con todo integrado.

**Veredicto del revisor:**
- La ranura escrita con llaves está bien cerrada en todas sus variantes:
  - minúsculas: 422;
  - espacios o saltos dentro de las llaves: se sustituye bien;
  - ancho cero o espacio duro: queda `{{` y la red lo para;
  - repetida o junto a `PLAN_k`: `mixed`, que da lista fija o el último recurso.
- Fuera de su turno (Legacy, `k ≤ 7`, cobro o sin lista): 422 y rendición.
- n8n no tiene ningún camino a WhatsApp sin el commit de Laravel.
- Las trazas no exponen nada nuevo.

## Hallazgos y qué se decidió (lead)

| Id | Hallazgo | Decisión |
|---|---|---|
| B1 | **`_LISTA_DE_PLANES_` (la cursiva de WhatsApp) llega al cliente.** `\bLISTA_DE_PLANES\b` no casa pegado a `_`, letra o cifra, porque `_` es carácter de palabra. Pasa en un turno con `po` en el que el commit no ve panorama | **Se corrige en L1:** sin `\b` en las dos constantes de la red, con pruebas («en cursiva» y «pegada a una cifra») |
| B1′ | **El mismo hueco con `PLAN_[0-9]+` y `APP_LINKS`** (`_PLAN_1_` no salta). Ya estaba en producción antes de L1 | **Se corrige con B1.** Lo exige la comprobación del propietario antes del despliegue: «Nunca lleguen marcadores sin resolver al cliente». Solo endurece la red: lo que antes salía con el token pasa a respaldo |
| I1 | **Con `k ≥ 8` y panorama sin `po`, la lista fija podía salir parcial.** La regla nueva se aplicaba sin lista firmada y el respaldo de precios, sin tope de lista, puede quitar planes | **Se corrige en L1:** la regla de `k ≥ 8` solo con lista firmada. Sin ella, el comportamiento es el de antes |
| M1 | `{{{LISTA_DE_PLANES}}}` salía con llaves sueltas alrededor de la lista | **Se corrige:** una llave pegada a la ranura da `mixed` |
| M2 | `compose()` aceptaba separadores de línea Unicode y controles bidi en el nombre del plan del CRM, y la traza decía `not_sellable` | **Se corrige en `compose()`**, con un código propio en la traza y un aviso con `plan_id` sin texto. La lista fija ya existente queda fuera de L1: hace falta permiso de edición de planes y no es una fuga de marcadores |
| M3 | Un comentario de `UltronDraftDefects` y §1.5 de la especificación prometen «la lista entera o la fija» también donde el commit no ve panorama | **Se corrige el texto** |
| M4 | `predict()` del laboratorio no simula el 422 de marcador desconocido ni la red de fugas con `k ≤ 7` | **No se toca.** No llega al cliente y no afecta a la medición de la v5 (`k = 8`, turno de lista, donde decide `verify()`) |

**Anotado, fuera de alcance:**
- «65 lucas» no lo detecta `PRICE_PATTERN` (anterior a L1).
- `name_written` solo mira los planes de `po`: un plan de fuera de la lista, sin cifra, depende del revisor (riesgo §6, ya declarado).

**Resultado:** las correcciones las aplica el agente `backend` antes de las baterías finales, cada una con una prueba que cae sin el cambio. Lo verifican la revisión final y la batería.
