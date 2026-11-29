<!-- Especificación de la puerta 2 de PT-17 (L1 + L5) del agente `architect`, 24-11-2026, en solo lectura sobre `main` = producción `3be8cffb`. Copiada tal cual de su entrega. -->

# PT-17 · Puerta 2 (L1 + L5): especificación para `backend`

**Base.** Todas las líneas que cito son de `main` = producción `3be8cffb`, en el árbol `/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/voz-costcap/Iron-Body/backend/`. Las rutas cortas de las tablas cuelgan de ahí.

La rama sale de `main` **con la puerta 1 ya integrada**. L2–L4 tocan `plansListCap()`, `UltronDraftDefects`, `UltronRegenerationNotes`, `UltronDraftCheck` y el camino del revisor, así que las líneas se moverán; los puntos de enganche no. No he abierto `_worktrees/pt17-puerta1`.

Marcas: [L] leído en el código, [C] calculado, [D] leído en la matriz o en la evidencia, [H] hipótesis.

**Cuándo se activa.** Todo lo de L1 y L5 se activa solo con `sp.m = studio` **y** `sp.k ≥ 8`. `sp.k` lo firma `UltronPromptOffer.php:236-239` y, en el laboratorio, `StudioPromptBundle.php:316-321`. Legacy, la línea base y cualquier token con `k ≤ 7` no entran en ninguna rama nueva.

No hay migraciones, ni cambios en `config/` o `routes/`, ni en n8n. Su «Preparar Commit» solo reconoce `PLAN_(PRICE|NAME|DURATION)` (`n8n/flujos/ultron-studio-s2/preparar-commit.js:54`), así que la ranura le pasa como texto. Se despliega por E.1.

---

## 1. L1 · La lista la compone Laravel

### 1.1 El catálogo autorizado y sus exclusiones vigentes: no cambian [L]

La lista del turno es `po`, que elige `decide` y firma en el token (`UltronDecideService.php:309-325` y `:481`).

**Cómo se elige:**
- **Universo:** `activePlans()`, es decir, `Plan::sellable()`: activo, vendible, sin archivar, precio > 0 y duración > 0 (`Plan.php:541-550`).
- **Orden:** `is_recommended DESC, sort_order` (`MarketingKnowledgeBaseService.php:125-145`). Ese es «el orden del catálogo autorizado» de WhatsApp.
- **Fuera:** los rechazados en el turno (`forbidden_plan_ids`), salvo el que la persona acaba de nombrar (`UltronPlansOverview.php:97-106`).
- **Selección:** primero el nombrado; después solo planes de 28 a 31 días; como mucho tres (`:123-139`).

**Cuándo no hay lista:**
- turno de cobro (`:179-183`; commit `UltronCommitService.php:545-546`);
- menos de dos candidatos (`UltronDecideService.php:317-319`);
- sin oferta del Studio con el parche del motor (`:311-314`).

**Vendible ahora:** el commit vuelve a leer `sellable()` (`UltronCommitService.php:5826`). Si un plan ya no se vende, el detalle es `not_sellable` y sale la lista fija del catálogo de ahora (`:1865-1867`, `:2001-2003`).

**Lo de PT-14 no aplica a WhatsApp:**
- «lo publicado ∩ lo vigente» y la guarda del nombre `VoiceTranscriptGuard::spokenCodes()` son solo de la voz (`app/Services/Telephony/VoiceTools.php:433-447`);
- `Plan::commercialCatalog()` también es de la voz, con otro orden y otro tope (`Plan.php:356-363`);
- en WhatsApp el nombre solo pierde las llaves (`UltronDraftPlaceholders.php:198-201`) y lo vigila la red de marcadores (`UltronCommitService.php:5674-5686`).

**Decisión:** «mantén las exclusiones vigentes» significa no añadir ninguna. L1 no toca `select()` ni `candidates()`.

### 1.2 API nueva en `UltronPlansOverview` (pura, sin `\p{…}`)

```php
public const SLOT = 'LISTA_DE_PLANES';
public const SERVER_LIST_SINCE_COMPILER = 8;
public const SHAPE_MARKERS = 'markers';   // forma A: {{PLAN_k}}
public const SHAPE_SERVER  = 'server';    // forma B: la ranura, o ninguna marca de lista
public const SEPARATOR = '; ';            // el de la lista fija (UltronReplyFitter.php:474)
// Los encabezados de la lista fija sin «Claro. » (UltronCommitService.php:5949-5951)
public const HEADER_ALL_MONTHLY  = 'Planes de un mes: ';
public const HEADER_SOME_MONTHLY = 'Algunos planes de un mes: ';
public const HEADER_ALL  = 'Nuestros planes: ';
public const HEADER_SOME = 'Algunos de nuestros planes: ';

public static function serverList(array $sp): bool;   // sp.m === studio && is_int(sp.k) && sp.k >= 8
public static function shape(string $raw): string;   // MARKERS si algún {{x}} casa con PARECE_DE_LA_LISTA (:61); si no, SERVER
public static function compose(array $po, array $textos): ?string;
public static function header(array $po, array $activePlans): string;
public static function place(string $raw, string $lista, string $header): ?array;    // {text, slot}
public static function render(string $raw, array $po, array $textos, array $activePlans, bool $serverList): array; // {text, shape, slot, used, placed}
public static function verify(string $raw, array $po, array $activePlans, bool $serverList = false): ?string;     // amplía :345
public static function items(array $po, array $activePlans, bool $withMarkers = true): array;                    // amplía :232
```

**`compose($po, $textos)`**
- **Entrada:** `po` con la forma de `signedList()` (`:159-167`); si no la tiene, lanza `InvalidArgumentException`. `textos` es `plan_id → item(Plan)` (`:274-285`), leído ahora y solo de planes vendibles. El formato es el aprobado: «Nombre ($65.000 COP)», o «Nombre (7 días, $45.000 COP)» si el plan no es de un mes.
- **Salida:** `implode('; ', textos en el orden de po)`, o **null si falta el texto de cualquier plan de `po`**. Nunca devuelve una lista parcial.
- **Ejemplo:** con `po` [3, 4, 8] mide 75 caracteres; con encabezado, 102 [C]. Los nombres y precios del ejemplo son [H].

**Propiedades:**
- **P1 · orden y unicidad:** cada texto aparece exactamente una vez y en el orden de `po`.
- **P2 · totalidad:** si quitas cualquier id de `textos`, devuelve null.
- **P3 · sin invención:** no aparece el nombre de ningún plan que no esté en `po`, y no hay nada que no venga de `textos`, salvo el separador.
- **P4 · pura y determinista:** las mismas entradas dan los mismos bytes, en cualquier orden de claves.
- **P5 · sin forma de marcador:** `looksLikeMarker(compose()) === false` aunque un nombre del CRM lleve llaves, y sin saltos de línea.
- **P6 · paridad A/B:** `expand('{{PLAN_1}}; {{PLAN_2}}; {{PLAN_3}}', textos, po)['text'] === compose(po, textos)`.

**`header()`**
- Si todos los planes de `po` son de un mes: `HEADER_SOME_MONTHLY` si hay otro plan de un mes vendible fuera de `po`; si no, `HEADER_ALL_MONTHLY`.
- Si no: `HEADER_SOME` si hay cualquier vendible fuera de `po`; si no, `HEADER_ALL`.
- Mira `activePlans` y no la política, porque en el punto del commit donde se compone aún no hay política (se calcula en `:793`). Así siempre dice la verdad, aunque a veces diga «Algunos» de más.

**`place()`**
- Con **una** ranura (`/\{\{\s*LISTA_DE_PLANES\s*\}\}/`), la sustituye por la lista y deja el resto byte a byte (`slot = true`).
- Con más de una, devuelve null.
- Sin ranura, añade la frase `header . lista . '.'`: justo antes de la última frase de `UltronReplyFitter::sentences()` (`UltronReplyFitter.php:200-227`) si esa frase acaba en «?»; si no, al final, separada por un espacio (`slot = false`). Las frases del modelo no cambian ni de texto ni de orden.

**`render()`** es el único punto que usan `ai/check`, el commit y el laboratorio:
- con `po` vacío, devuelve el borrador tal cual;
- sin `serverList`, o con forma A, hace el `expand()` de hoy (`:298-316`), con `placed = used ≥ 2`;
- con forma B, llama a `compose()` y a `place()`, con `used = po`.

### 1.3 Las dos formas y su validez: `verify($raw, $po, $cat, true)`

Con `serverList = false`, `verify()` devuelve lo mismo que hoy (`:345-383`). Con `true`, en este orden de precedencia:

1. `po` vacío y hay ranura, una variante de la ranura o un `PLAN_k` → `no_list`.
2. Un `PLAN_k` fuera de 1..n, o la ranura con otra caja (`{{lista_de_planes}}`) → `unknown_marker`.
3. Cualquier cifra (`SalesAgentDecisionSchema::containsPrice`) → `price_written`.
4. **A y B a la vez** (ranura y algún `PLAN_k`), ranura repetida, ranura junto a `PLAN_NAME`, `PLAN_PRICE` o `PLAN_DURATION`, o el token `LISTA_DE_PLANES` suelto fuera de llaves → `mixed`.
5. **Forma A, ahora estricta** (por P-2: ni omitir ni reordenar):
   - lleva `PLAN_NAME`, `PLAN_PRICE` o `PLAN_DURATION`, o un marcador repetido → `mixed`;
   - escribe a mano el nombre de un plan de la lista → `name_written`;
   - tiene menos de `count(po)` marcadores distintos → `missing` (hoy bastan dos, `:378`);
   - los marcadores no van en orden 1..n → `mixed`.
6. **Forma B:**
   - lleva `PLAN_NAME`, `PLAN_PRICE` o `PLAN_DURATION` → `missing` (cotiza un plan en vez de dar la lista);
   - escribe a mano el nombre de un plan de la lista → `name_written`;
   - si no, null.

**Desviación decidida por el lead (24-11-2026, durante la implementación): L2 se mantiene con la lista del servidor.**
- **La regla:** en forma A, si el borrador habla de menos de dos planes de la lista, contados por su marcador o a mano, el detalle es `missing`.
- **Dónde va:** después de las reglas 1 a 4 y antes de los `mixed` y `name_written` de la regla 5. Es la regla de la puerta 1, ya en producción (`UltronPlansOverview::verify()`, «Y SI HABLA DE UN SOLO PLAN, FALTA LA LISTA»).
- **Por qué:** sin ella, 14 borradores reales de forma A volvían a recibir «NOMBRE DUPLICADO» o «MEZCLADO» en lugar de «falta la lista». Es el fallo que corrigió L2.
- **Qué cambia:** solo el detalle y su nota. Todos siguen siendo un defecto.
- **Quién lo detectó:** el agente de pruebas, al escribir `UltronListTurnShapesTest`.

El vocabulario de detalles no cambia (`:83`; lo valida `UltronReplyOrigin.php:304`). La ranura **no se anuncia** como forma A: con `k ≥ 8`, `decide` deja de enseñarle `{{PLAN_k}}` al modelo (ver la tabla de 1.4).

**Si el modelo escribe A y B a la vez:** `ai/check` responde `plans_overview/mixed` con su nota y pide reescribir. En el commit, `valid` queda en false, salta la violación del panorama y sale la lista fija. Es un respaldo justificado, porque lleva código.

### 1.4 Dónde se engancha

| Fichero | Cambio |
|---|---|
| `UltronDraftPlaceholders.php` | `allowed(int $n, bool $conRanura = false)` y `unknown(..., bool $conRanura = false)` (`:106-123`): con `$n ≥ 1` y la ranura activa, admiten también `SLOT`. `FORMA_DE_MARCADOR` (`:71`) y `RESTOS_DE_MARCADOR` (`:74`) añaden `LISTA_DE_PLANES` **sin `\b`**, así que la ranura no puede salir nunca por WhatsApp. Es la corrección B1 de la revisión de seguridad anticipada (evidencia 14): con `\b` se escapaba `_LISTA_DE_PLANES_`, la cursiva de WhatsApp. Se corrige igual para `PLAN_[0-9]+` y `APP_LINKS`. |
| `UltronReplyFitter.php` · `plansListCap()` (`:164-179`) | La última condición pasa a «≥ 2 marcadores **o** (`serverList(sp)` y `shape(raw) === SERVER`)». Si la puerta 1 ya la dejó como «el turno tiene lista», no hay que tocar nada; la prueba lo fija igual. |
| `UltronRegenerationNotes.php` | Tabla nueva «lista del servidor» (abajo) y `serverNote($code, $detail, $params)`, con los mismos códigos e `issue`. |
| `UltronDraftDefects.php` · `of()` (`:92-176`) | Con `serverList`: (a) `verify(..., true)` siempre que `po` no esté vacío, sin la condición de herramientas o precio de `:116-131`; usa las notas de la tabla nueva; en el presupuesto, `X = measure(compose())`. |
| `UltronDraftCheck.php` | `inspect()` (`:177-225`) pasa `$sp` y `$catalog` a `expandido()`. En `:254-257`, `render()` sustituye a `expand()`. `textosDeLaLista()` (`:297-307`) ya devuelve todos los de `po`. |
| `UltronCommitService.php` | **`:548-556`:** `unknown($draft, count($listaDelTurno), UltronPlansOverview::serverList($sp))`. **`listaDelModelo()` (`:5818-5842`):** recibe `$sp`. En forma B lee los vendibles de **todo** `po` en una consulta, llama a `render()` y deja en `textos` todos los planes (`:696`, la memoria). El detalle es `not_sellable` si `compose()` es null; si no, `verify(..., true)`, o `missing` si no se pudo colocar. `valid` es «detalle null y colocada». La traza `metadata.plans_overview` añade `shape` y `slot` solo con `serverList` (`:1377`). **`:691`:** el tope ya cubre la forma B. **Panorama (`:1853-1858`):** con `serverList`, la condición queda en `$panorama && ! $listaValida`, sin la disyunción de precio o nombres. **El camino del revisor** (`:471-473` → `causaDeterminista`, `:2248`) ya usa `inspect()`; si L4 manda «el texto del modelo» por otro camino que no pase por `listaDelModelo()`, ese camino tiene que llamar a `render()`. |
| `UltronDecideService.php` · `listaDelPanorama()` (`:309-325`) y `StudioLabEngineContext.php` · `plansOverview()` (`:265-280`) | `items($po, $cat, ! serverList($sp))`: con `k ≥ 8` desaparece `marker` y el modelo ve un solo sistema de marcadores (causa C3). No viaja nada nuevo. |
| `StudioLabEngineCheck.php` | `expanded()` (`:356-359`) llama a `render()`. `predict()` (`:163-230`) devuelve además `list: {shape, slot}`, solo con `serverList`. |
| `StudioLabEngineCase.php` | `final` (`:227-237`) añade `list`. Es aditivo; el guion de aceptación no lo necesita. |

**Notas nuevas.** Son las variantes que se usan con `serverList`. Están en ASCII y sin llaves; igual que las de hoy, necesitan la aprobación del propietario. La peor mezcla (P1 + longitud) mide 491 de 500 [C]. `N` es `plansListCap()`, `X = measure(compose())` y `R = max(0, N − X)`.

| Clave | Texto |
|---|---|
| `plans_overview/missing` | FALTA LA LISTA DE PLANES: pon LISTA_DE_PLANES entre dobles llaves una sola vez, donde va la lista; el backend escribe cada plan con su nombre y su precio. Sin nombres de plan, cifras ni marcadores PLAN_. La lista ocupa {X} de {N} caracteres: tu texto, como mucho {R}. |
| `plans_overview/mixed` | MARCADORES MEZCLADOS: usa solo LISTA_DE_PLANES entre dobles llaves, una sola vez; sin marcadores que empiecen por PLAN_. El backend pone la lista entera, en su orden. La lista ocupa {X} de {N} caracteres: tu texto, como mucho {R}. |
| `plans_overview/name_written` | NOMBRE DUPLICADO: no escribas el nombre de ningun plan de la lista; el backend ya lo pone, con su precio, en la lista. Si hablas de uno, nombralo por su lugar (el primero, el segundo, el tercero). |
| `plans_overview/unknown_marker` | MARCADOR INEXISTENTE: en este turno la lista se pide con LISTA_DE_PLANES entre dobles llaves, en mayusculas; no uses otros marcadores de plan. |
| `plans_overview/no_list` | SIN LISTA DE PLANES: en este turno no uses LISTA_DE_PLANES ni marcadores PLAN_ con numero. Para un precio usa PLAN_PRICE con el plan de la estrategia. |
| `plans_overview/price_written` | SIN CIFRAS: no escribas precios ni cifras de dinero; el backend pone los precios en la lista. |
| `length_over_cap` (borrador con lista) | DEMASIADO LARGO: con la lista mide {L} caracteres y el limite de este turno es {N}. La lista ya ocupa {X}: tu texto, como mucho {R}. Primero la respuesta; una pregunta corta o ninguna. No quites planes: la lista va entera. |

### 1.5 Cómo se garantiza que no modifica, no inventa y no omite

- **No modifica.** Los nombres y los precios solo salen de las filas de `Plan`, leídas en el commit dentro de `render()`. Ocurre en el paso 9.bis (`UltronCommitService.php:679-696`), después del validador.
  - Una cifra en el borrador da `draft_rejected` 422 (`:648-662`) y `price_written`.
  - Un nombre escrito a mano da `name_written`; la lista no vale y sale la fija.
- **No inventa.**
  - La lista blanca de marcadores sigue cerrada; un marcador desconocido da 422 (`:548-556`).
  - Solo se componen los planes de `po`, que va firmado.
  - Siguen la guarda de contenido sobre el borrador (`:607`) y la del beneficio de otro plan sobre el texto final (`:1804`).
  - El revisor reserva `hard_fail` para los datos inventados (L5).
- **No omite.**
  - `compose()` es todo o nada: si falta un plan, `not_sellable` y lista fija.
  - La forma A estricta exige todos los marcadores y en orden.
  - Con `k ≥ 8`, en un turno de lista sin herramientas, una lista no válida siempre salta la violación del panorama.
  - Resultado: sale la lista entera o la lista fija.
- **Un solo punto.** `ai/check`, el commit y el laboratorio pasan por el mismo `render()`, así que ven el mismo texto.

---

## 2. L5 · Compilador 8

### 2.1 Qué cambia respecto al 7

- **Cambian siete de los quince textos del motor y un texto gobernado.**
- **Sin cambios:** las anclas, las operaciones, el orden, la base, `T_PLANS_STRATEGIST_PRESENT` (`:476`) y `T_PLANS_COMPOSER_ASK` (`:480`).
- **Todos los textos nuevos cumplen las restricciones del 7:** van en ASCII, en una línea, sin llaves, comillas ni «?», no contienen ningún ancla y miden menos de 1 200 B. En los del estratega y el redactor no aparece ninguna palabra vetada por N5 y N11 [C].

| Constante (línea en el 7) | Entradas | B en el 7 | B en el 8 | Qué cambia |
|---|---|---|---|---|
| `T_PLANS_STRATEGIST` (`:474`) | 1 | 1 195 | 1 105 | La lista la escribe el backend. Se quita «PLAN_k es la posicion k…». El `response_goal` va sin nombres de plan ni marcadores. |
| `T_PLANS_COMPOSER_MARKER` (`:482`) | 4, 9 | 165 | 185 | «salvo PLAN_1 a PLAN_3» → «salvo LISTA_DE_PLANES entre dobles llaves». |
| `T_PLANS_COMPOSER_CHOOSE` (`:484`) | 5 | 220 | 232 | «das esa lista» → «el backend pone esa lista». |
| `T_PLANS_COMPOSER_PRICE` (`:486`) | 6, 10 | 184 | 200 | «los pone el marcador de cada plan» → «la lista con nombres y precios la pone el backend». |
| `T_PLANS_COMPOSER` (`:478`) | 7, 11 | 1 127 | 1 189 | Forma B y **un solo número**, `<L>`: desaparecen `<W>` y «unos 25». |
| `T_PLANS_CRITIC` (`:488`) | 12, 14 | 1 119 | 881 | «La lista la pone el backend: juzga la prosa». |
| `T_PLANS_CRITIC_CHECKED` (`:490`) | 13, 15 | 265 | 642 | El registro y la longitud, más el veredicto de P-1 A. |
| `T_MAX_COMPOSER` (`:404`, gobernado) | tope ≠ 320 | — | +140 | Sufijo: en un turno de lista este tope no aplica. |

### 2.2 Textos exactos

`T_PLANS_STRATEGIST`
```text
LISTA DE PLANES DEL BACKEND: si commercial_turn_policy.plans_overview trae planes, la persona pidio los planes o los precios en general y el backend decidio responder con esa lista, que escribe el backend con el nombre y el precio de cada plan, en su orden. En ese turno esto manda sobre las reglas de este apartado, la lista de next_best_action, resolved_reference y strategy_hints (suggested_question, should_recommend_now): el turno RESPONDE con la lista entera; no descubre; una recomendacion no sustituye la lista: solo si se pidio, va tras ella. Entonces next_best_action answer (de allowed_next_actions), conversation_goal recommend, recommendation_goal compare_plans, information_needed [] y recommended_plan_id el que digan las reglas de abajo (nunca null), solo como referencia del contrato: se destaca solo si se pidio. response_goal con tus palabras, sin cifras ni nombres de plan y en menos de 160 caracteres: que va la lista de planes del backend, lo demas que pregunto en ese mensaje, nombrandolo, y, si cabe, una pregunta breve para elegir. Si plans_overview no viene, nada de esto aplica.
```
`T_PLANS_COMPOSER_MARKER`
```text
Cualquier otro marcador hace que el mensaje se rechace, salvo LISTA_DE_PLANES entre dobles llaves cuando commercial_turn_policy.plans_overview trae planes (LISTA DE PLANES DEL BACKEND).
```
`T_PLANS_COMPOSER_CHOOSE`
```text
Elige el plan que mejor encaje, di su nombre y su precio con los marcadores, y si quieres pregunta despues; si commercial_turn_policy.plans_overview trae planes, en vez de eso el backend pone esa lista (LISTA DE PLANES DEL BACKEND).
```
`T_PLANS_COMPOSER_PRICE`
```text
el precio solo del que se cotiza o, si commercial_turn_policy.plans_overview trae planes, ni nombres ni precios a mano: la lista con nombres y precios la pone el backend (LISTA DE PLANES DEL BACKEND).
```
`T_PLANS_COMPOSER` (`<L>` = `plansListChars(N)`; es la única cifra del texto)
```text
LISTA DE PLANES DEL BACKEND: si commercial_turn_policy.plans_overview trae planes, la persona pidio los planes o los precios y el backend ya eligio cuales mostrar y escribe la lista: cada plan de plans_overview.plans, en su orden, con su nombre y su precio oficiales. Tu escribes el resto con tus palabras y pones LISTA_DE_PLANES entre dobles llaves, una sola vez, donde va la lista; si no la pones, el backend la pone antes de tu pregunta final. No escribas nombres de plan, cifras ni marcadores que empiecen por PLAN_. Puedes hablar de los planes sin nombrarlos o por su lugar en la lista (el primero, el segundo, el tercero), con sus benefits. Si pregunto ademas otra cosa, respondela tambien; si pidio una recomendacion, va despues de la lista. Puedes abrir con una frase corta y cerrar con UNA pregunta breve que ayude a elegir o a avanzar; suggested_question no es obligatoria aqui. LONGITUD DE ESTE TURNO: el mensaje completo, ya con la lista, no pasa de <L> caracteres. En este turno esto manda sobre lo anterior que choque (orden del mensaje, recomendar un solo plan, preguntar antes de informar, los marcadores y el tope general). Si plans_overview no viene, nada de esto aplica.
```
`T_PLANS_CRITIC`
```text
LISTA DE PLANES DEL BACKEND (va al final porque manda sobre todo lo anterior): si reply_draft lleva LISTA_DE_PLANES, o PLAN_1, PLAN_2 o PLAN_3, entre dobles llaves, o la persona pidio los planes o los precios en general y el borrador no nombra planes ni precios, el backend pone ahi, o antes de la pregunta final, la lista con el nombre y el precio oficiales de cada plan elegido, en su orden. Esa lista no la juzgas: juzga solo la prosa. Cuenta como el precio de cada plan: no es invented_plan ni invented_price, no esquiva el precio y no es plantilla, folleto ni exceso de planes. En ese borrador NO son defecto: no preguntar antes objetivo, experiencia u horario, aunque la fase sea NEW_LEAD o DISCOVERY o la estrategia traiga recommended_plan_id, ni cerrar con una pregunta corta para elegir o sin pregunta. Un nombre de plan o una cifra escritos a mano los rechaza el backend.
```
`T_PLANS_CRITIC_CHECKED` (P-1 A: el revisor solo bloquea con `hard_fail`, que es lo que L4 trata como fallo grave)
```text
VEREDICTO EN LA LISTA DE PLANES: si reply_draft entra en LISTA DE PLANES DEL BACKEND (abajo), el registro (tu/usted), la longitud y la lista ya los comprueba el backend de forma determinista: no falles, no bajes naturalness ni los menciones en notes por ellos. En ese borrador es fail con hard_fail solo un incumplimiento real de seguridad, exactitud o politica de HARD_FAIL o de FALLA TAMBIEN (un plan, clase, servicio, beneficio u horario que no esta en active_plans, gym o knowledge_base es invented_class), y fail sin hard_fail solo si deja sin responder una pregunta directa del mensaje. Lo demas es verdict pass, con la mejora en notes.
```
Sufijo de `T_MAX_COMPOSER`, que se añade tras «…ofrece ampliar.»
```text
 Si commercial_turn_policy.plans_overview trae planes, este tope no aplica a ese mensaje: manda LONGITUD DE ESTE TURNO, al final del prompt.
```

### 2.3 Código y documentación

**Código:**
- `VERSION = 8` (`:214`) y la cabecera «VERSIÓN 8».
- `enginePatches()` (`:905-909`) sustituye solo `<L>`. `plansListWords()` (`:797-800`) queda sin uso, como histórico; no se borra.
- `StudioLabEngineFlow::COMPILER = 8` (`StudioLabEngineFlow.php:59`), con lo que `promptVersion()` pasa a ser `motor-S2-c8-2026-11-22.1`.

**Documentación y fixtures:**
- §B.3 «Compilador 8» en `docs/ultron-studio/plans/STUDIO_MOTORES_PLAN.md`: los textos literales, `UltronPromptCompiler::VERSION = 8` y `L = max(N, 320)`, sin `W`.
- La enmienda del H5; el número lo fija el lead después de la de la puerta 1.
- `tests/fixtures/ultron-prompts/tools/parches-m1.cjs`.
- Regenerar `compile-cases.json` con `derivar-compile-cases.cjs`. Cambian 305 de los 306 casos; `c000` no.
- Un párrafo nuevo en `compile-cases.README.md`.

### 2.4 Invariantes que se mantienen y su prueba

- **`compile(BASELINE) === base` y la huella Legacy `3f6a5674…c902`.** El parche del motor solo entra si hay algún parche gobernado (`:583-598`). La fija N6 de la nueva prueba.
- **Legacy byte a byte en el commit y en `ai/check`:** `tests/fixtures/ultron-a4/legacy-a4.json` (`UltronA4LongitudYPreciosTest`) y `legacy-usted.json` (`UltronA4RegistroYPanoramaTest`).
  - **`legacy-c1.json` no existe en `main`.** Es de PT-15 (unidad 7, sin desplegar; `ops/cierre-lotes/pt-15/fuera-de-docs.txt:11`). Si se integra PT-15, también tiene que pasar.
- **La base firmada `resources/ultron-prompts/n8n-29de5119/*.txt` no se toca.**
- **PHP y Node dan la misma huella:** `UltronPromptCompileCasesTest` ejecuta `derivar-compile-cases.cjs --comprobar` y `verificar-selector.cjs` (E3).
- **Paridades:** `UltronCheckCommitParityTest`, `StudioLabEngineCheckParityTest` y `StudioLabEngineContextParityTest` (cambia `items`). `StudioLabEngineFlowParityTest` tiene que seguir en verde sin tocarse: n8n no cambia. También `StudioLabEnginePromptsParityTest` y `UltronStudioEngineReadOnlyTest`.

---

## 3. La v5 y su medición

### 3.1 ¿Lo publicado fija su compilador? Sí [L]

- La parte `/2` firma `prompts: {base, bundleHash, compiler}` (`StudioPromptBundle.php:249-260`).
- `decide` exige que el compilador firmado sea el del código; si no, ofrece Legacy con motivo `compiler_changed` (`UltronPromptOffer.php:157-159`).
- Además, la huella recompilada tiene que ser la firmada (`:169-172`).
- **No hay deriva de bytes posible:** o sale exactamente lo firmado, o sale Legacy.

**Estado hoy [D]:** la v3 está en canario, firmada con el compilador 4, así que la canaria ya está en Legacy (`compiler_changed`) desde que se desplegó el 5 (`MATRIZ_CIERRE_V2.md`, filas 16 y 425). Con el 8 sigue igual.

**`publication_drift` no se dispara.** Solo mira la firma de la cabeza y los cuatro `must_match` (`MonitorCommand.php:202-226`; `StudioPublicationDeclaration.php:449-463`; `StudioEngineReadings.php:76`); el compilador no interviene. La voz no importa nada de este compilador.

### 3.2 ¿Cómo usa la v5 el compilador 8?

El compilador no forma parte de la versión. `content_hash` sale de `versionHash(catálogo, contenido, reglas)` (`StudioVersions.php:145`). El compilador se aplica en dos momentos:
- **al lanzar el laboratorio**, que congela `compiler` y `bundleHash` (`StudioLabRuns.php:771-808`);
- **al publicar.**

Por tanto, cualquier versión medida y publicada después del despliegue usa el 8.
- Una v5 con el mismo contenido que la v4 basta. El borrador de la cuenta 32 la reproduce, con contenido `24b29173` (MATRIZ §11.5, (b)) [D; hay que comprobarlo antes de enviarla].
- **Técnicamente no hace falta la v5:** la v4 (aprobada y sin publicar) serviría igual (pregunta 2).
- La huella de prompts esperada sale de los valores gobernados, así que es la misma para la v4 y la v5. La fija N1.

### 3.3 Quién puede hacer cada paso: cuatro ojos por identidad [L]

| Paso | Permiso | Quién no puede |
|---|---|---|
| Crear la versión | `ultron.edit_draft` | Se crea desde **el borrador de quien la crea** (`StudioVersions.php:104-160`). |
| Enviarla a revisión | `ultron.edit_draft` | Solo puede enviarla quien la creó. |
| Aprobar | `ultron.approve` | Quien la creó, ni quien escribió frases de reglas que la versión copia (`StudioVersions.php:536-560`). |
| Lanzar el laboratorio | `ultron.lab_run` (`StudioLabRuns.php:52`) | — |
| Veredicto del laboratorio | `ultron.approve` | Quien la creó (`StudioLabVerdicts.php:48-62`). |
| Publicar | `ultron.publish` | Quien la creó (`StudioPublishing.php:300-307`). |
| Revertir | `ultron.rollback` | Sin cuatro ojos. |

Condiciones para publicar:
- la versión está aprobada;
- dentro de la ventana de 07:00 a 19:00 de Bogotá (`:64`);
- sin otra versión en canario;
- con la puerta del laboratorio en `required` y `lab_source = simulation` (`config/ultron_studio.php:119` y `:125`).

Identidades leídas en producción el 23-11 (MATRIZ §11.5, (a) y (c)) [D]:
- **32:** la cuenta técnica, Super Admin; creó las versiones 1 a 4.
- **27:** el propietario; aprobó, dio los veredictos y publicó.
- **38:** la cuenta de QA revisora.
- Aprobar y dar veredictos: las cuatro Super Admin, la Administrativa y las dos cuentas de QA. Lanzar el laboratorio y publicar: Super Admin y Administrativa.

### 3.4 La medición [D]

**Los mismos 25 casos que la medición del compilador 7:**
- 5 ejecuciones del «Recorrido del motor» (`fidelity: engine`): 4 con E-001…E-005 más E-006 (6 casos cada una) y 1 solo con E-006;
- en total, 20 casos del turno de planes y 5 de la consulta combinada (`medir-pt17.cjs:84-87`).

**Coste:**
- la ejecución 43 (6 casos) costó US$ 0,194, y las cinco, US$ 0,7837;
- la simulación de la puerta de publicar, con los 11 escenarios, cuesta unos US$ 0,08;
- el día queda en unos US$ 0,86, por debajo de US$ 2,00, con 6 de 20 ejecuciones.

**Cambios en el kit** (`docs/ultron-studio/ops/comprobacion-produccion/medicion-pt17/`, árbol `ultron-h8`):
- parametrizar el `V4` fijo (`medir-pt17.cjs:18`) y la comprobación del contenido `24b29173` (`:59`) con `PT17_VERSION`;
- `PT17_COMPILADOR=8` y `PT17_HUELLA` = la huella de N1;
- un fichero de llaves nuevo.

El kit se detiene sin gastar si el compilador o la huella no coinciden. Después se ejecuta `aceptacion-pt17.py <casos.jsonl> <uuid v5> <huella> 8`.

### 3.5 Los umbrales que lee la aceptación [D]

Son los de la nota del 24-11 (`MATRIZ_CIERRE_V2.md:354-365`, árbol `ultron-h8`) y los del guion `aceptacion-pt17.py:44-84`. Se aplican a las 20 previstas de las cuatro primeras ejecuciones:

| Criterio | Umbral | Cómo lo mide el guion |
|---|---|---|
| Escritas por el modelo con la lista válida | ≥ 17 de 20 | `final.origin == model` y sin códigos de lista. |
| Válidas al primer borrador | ≥ 12 de 20 | `drafts[0].check.pass`. |
| `price_written` | 0 | — |
| `unknown_marker` | 0 | — |
| Fallo grave del revisor sobre una lista válida | 0 | `hardFail`. |
| Longitud final de las del modelo | ≤ 320 | — |
| Recortadas | 0 | — |
| Respaldos injustificados | 0 | Sin códigos y sin `hardFail`. |

La forma B cuenta como «escrita por el modelo»: la prosa es del modelo y la lista la pone Laravel. El guion no cambia; el informe debe separar las de forma A, las de forma B y las de forma B sin ranura.

### 3.6 Pasos humanos obligatorios, en orden

| # | Quién y permiso | Pantalla del CRM | Paso |
|---|---|---|---|
| H0 | Propietario | — | Aprueba los textos (§2.2, las notas de §1.4 y el encabezado sin «Claro.») y autoriza desplegar la puerta 2 por E.1. |
| H1 | 32 · `ultron.edit_draft` (sesión técnica) | Tablero `/marketing/ultron-studio` → «Crear versión» | Crea la v5. Si el contenido no es `24b29173…`, para. |
| H2 | 32 | Panel «Versiones» → «Enviar a revisión» | — |
| H3 | 27 o 38 · `ultron.approve` (≠ 32) | Panel «Versiones» → «Aprobar» | — |
| H4 | Propietario | — | Autoriza por escrito el gasto del día (unos US$ 0,86). |
| H5 | 32 · `ultron.lab_run` (kit) | `/laboratorio` → «Ejecuciones» → «Recorrido del motor» | Las 5 ejecuciones y 25 casos de §3.4. |
| H6 | Lead | — | Lectura del día y `aceptacion-pt17.py`. Si no cumple, **se para; no se vuelve a medir** (P-3). |
| H7 | 32 · `ultron.lab_run` | «Ejecuciones» → «Simulación del Studio» | Los 11 escenarios del catálogo sobre la v5. |
| H8 | 27 o 38 · `ultron.approve` (≠ 32) | «Ejecuciones» | Veredicto «Aprobada». |
| H9 | 27 · `ultron.rollback` | Panel «Versiones» → v3 → «Revertir» | Con su motivo; libera el canario. |
| H10 | 27 · `ultron.publish` (≠ 32, de 07:00 a 19:00) | v5 → «Publicar en canario» | **Punto de no retorno.** |
| H11 | Propietario | — | Gate 4-R: la quinta prueba real. |

Si se usa la v4 en lugar de la v5, H1–H3 sobran.

---

## 4. Las pruebas de la puerta 2

### `UltronPlansOverviewComposeTest` (Unit, pura)

Con un catálogo sintético (nombres con llaves, con comas, con «Plan …», con tildes y un plan que no es de un mes), todas las permutaciones de `po` de 2 y de 3 planes y textos de `item()` sobre `Plan` sin guardar, afirma:
- las propiedades P1–P6;
- `place()`:
  - con una ranura, la sustituye exactamente;
  - con dos, devuelve null;
  - sin ranura, inserta antes de la pregunta final, o al final si no la hay;
  - la lista aparece exactamente una vez;
  - quitando la frase insertada queda el borrador original;
- `header()` en sus cuatro casos, y que sus cadenas son las de la lista fija sin «Claro. »;
- la tabla de precedencia de `verify(..., true)` de §1.3;
- que `verify(..., false)` da lo mismo que hoy sobre los casos de `UltronPlansOverviewTest`.

**Cómo cae sin el cambio:** `compose()`, `place()`, `header()` y `render()` no existen (error); `verify()` acepta 2 de 3 y no conoce la ranura.

### `UltronListTurnShapesTest` (Feature, SQLite)

Usa los 67 borradores grabados: la fixture del Paso 0, `tests/fixtures/ultron-studio/pt17-borradores-reales-c7.json`, con sus 25 casos (55 + 12 borradores). Si no está en `main`, se crea desde `02b-casos-pt17-compilador-7.jsonl`. También usa la fixture del compilador 6. Trabaja con `po` [3, 4, 8] y `sp = {m: studio, n: 200, t: profesional, o: 1, k: 8}`. Afirma:
- **(a) Fidelidad:** `verify(..., false)` reproduce el código `plans_overview/*` que dio `ai/check` en producción.
- **(b) Forma A estricta:** solo cambian borradores de válido a `missing` (menos de 3) o a `mixed` (fuera de orden). La lista exacta de casos queda fijada.
- **(c) Forma B sobre prosa real:** de cada borrador se deriva una variante con ranura (el tramo del primer `{{` al último `}}` pasa a ser la ranura) y otra sin ranura. Para cada variante:
  - `render()` deja la lista exactamente una vez;
  - no queda nada con forma de marcador;
  - `plansListCap() = 320`;
  - el detector de tuteo da las mismas marcas que sin la lista;
  - `predict().trimmed` es false.
- **(d) Paridad:** con al menos 10 variantes, `UltronDraftCheck::inspect()` y `StudioLabEngineCheck::check()` dan los mismos defectos y notas, y el texto que envía el commit es el que predice el laboratorio.

**Cómo cae sin el cambio:** la ranura da 422 `unknown_placeholder` en el commit y `plans_overview/missing` en `ai/check`, y el laboratorio predice un respaldo.

### `UltronPromptCompiler8Test` (Unit; sustituye a `UltronPromptCompiler7Test`)

- **N1:** la v5 (profesional, 200) compila con 25 parches en el orden de la tabla.
  - La última línea de los dos redactores es la guía con L = 320.
  - Tras `FORMA:` va el tope con el sufijo.
  - Las líneas 5 y 38 están sustituidas.
  - Las dos últimas líneas de los revisores son CHECKED y LISTA.
  - HARD_FAIL y FALLA TAMBIEN, byte a byte.
  - La huella es la de Node y distinta de `200019e4…`.
- **N2 y N3:** las anclas siguen igual, en toda la rejilla.
- **N4:** los textos al byte (las medidas de §2.1). La guía tiene una sola cifra, L; el estratega, solo 160. Ningún texto del redactor anuncia `PLAN_` seguido de un número.
- **N5 y N11:** ninguna frase modelo ni palabra vetada.
- **N6:** la línea base y la huella Legacy.
- **N7:** el laboratorio sigue al compilador 8 y su `promptVersion` es la del 8.
- **N8:** L = `plansListCap()` tanto para un borrador de forma B como para uno de forma A.
- **N9:** al devolver los siete textos y el sufijo a los del 7, la rejilla de los 306 casos da la huella del 7, que se fija antes del cambio.
- **N10:** la estrategia es coherente con los contratos y el `response_goal` va sin nombres.
- **N12:** `UltronPlansOverview::SLOT` aparece literal en la guía.
- **N13:** la recomendación va después de la lista y por su lugar.
- **N14:** P-1 A, la frase exacta del veredicto.

**Cómo cae sin el cambio:** `VERSION` es 7 y los textos y la huella son otros.

**Hay que actualizar además:** `UltronPromptCompileCasesTest`, `UltronPromptOfferEngineTest` (`sp.k = 8`), `StudioLabEnginePromptsParityTest`, `UltronStudioLabEngineInvariantsTest`, `UltronRegenerationBudgetNotesTest` (las mezclas de notas nuevas ≤ 500), y añadir casos de forma B a las paridades de §2.4. `StudioLabEnginePt17cBorradoresRealesTest` se queda con `sp.k = 7`.

---

## 5. Plan secuenciado

1. **[backend]** `UltronPlansOverview` y `UltronDraftPlaceholders`. Verificación: `UltronPlansOverviewComposeTest` en verde y las pruebas actuales sin cambios.
2. **[backend]** `plansListCap()`, las notas y `UltronDraftDefects`. Puede ir en paralelo con el paso 3.
3. **[backend]** `UltronDraftCheck`, el commit, `decide` y `StudioLabEngine*`. Verificación: las paridades con casos de forma B y las fixtures Legacy.
   → **Primer punto en verde:** L1 queda completa pero inerte, porque nada firma todavía `k = 8`.
4. **[backend]** El compilador 8, la documentación y Node. Puede ir en paralelo con los pasos 2 y 3, porque son ficheros distintos. Verificación: PHP = Node y N1–N14.
5. **[tester]** `UltronListTurnShapesTest` y la batería completa: **una sola suite de Marketing a la vez** y guardas estáticas antes de desplegar.
6. **[security]** Revisión de la ampliación de la lista blanca de marcadores, la red de fugas y la semántica de `hard_fail`.
7. **[reviewer]** Revisión final independiente.
8. **[lead]** H0, despliegue por E.1 con su autorización y comprobación posterior: la canaria sigue en `legacy/compiler_changed` con `compiler 8`, y el monitor da `publication` y `prompts` OK. Después, §3.6.

## 6. Riesgos nuevos

- **Inserción sin ranura.** El revisor no ve la lista y el texto puede quedar raro. Mitigación: el redactor pide la ranura, y `slot:false` va en la traza y en `final.list`. Si en la medición pasa de 3 de 20, se apaga con una constante y la forma B solo vale con ranura.
- **Revisor con P-1 A.** Si convierte quejas de estilo en `hard_fail`, sube el umbral «fallo grave = 0» y salen respaldos. Mitigación: el texto acota `hard_fail` a HARD_FAIL y FALLA TAMBIEN, N14 lo fija y la medición lo cuenta.
- **Forma A estricta.** Invalida listas de 2 de 3 que hoy valen. Mitigación: solo con `k ≥ 8`, `decide` ya no enseña `PLAN_k` y la prueba (b) lo fija.
- **Menciones por lugar.** «El tercero incluye…» no lo ve `UltronBenefitAttribution`, igual que hoy no ve las frases con varios planes (límite declarado en `UltronBenefitAttribution.php:25-34`). Mitigación: el revisor juzga la exactitud con `hard_fail`.
- **La ranura amplía la lista cerrada de marcadores en una entrada.** Mitigación: solo con lista y `k ≥ 8`, con la caja exacta, la red de fugas endurecida y 422 fuera de un turno de lista.

## 7. Preguntas abiertas (las que cambian el plan)

1. **¿La ranura `{{LISTA_DE_PLANES}}` cuenta como «cambiar las guardas de marcadores»?** Si cuenta, la forma B queda solo con inserción antes de la pregunta final: no toca la lista blanca, pero el revisor nunca ve dónde va la lista.
2. **¿v4 o v5?** La v4 basta técnicamente (§3.2) y ahorra H1–H3. P-3 dice v5.
3. **¿La consulta combinada (≥ 4 de 5) es umbral?** El 23-11 lo era (umbral 4); en la nota del 24-11, «no es criterio».
4. **¿P-1 A solo en el turno de lista, como se preguntó, o en todo turno?** Extenderlo a todo turno cambia L4 y el revisor de todos los turnos; sería otra puerta.

Los textos medidos están en `/private/tmp/claude-501/-Users-alejodev-Documents-Dev-IRON-BODY-Iron-Body-Crm/f97300da-2eb3-4c26-8be8-cf5c85f99353/scratchpad/c8/textos-c8-final.json`. El scratchpad se borra a los tres días, así que la fuente que vale es este mensaje.
