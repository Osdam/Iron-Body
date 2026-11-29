# Confirmación del delta · PT-17 revisión `.8` tras la pasada de corrección

Árbol `…/_worktrees/pt17-contrato-inicial/Iron-Body`, HEAD `661bbe39`, sin commit. Los tres sha256 coinciden con los que me diste. Solo lectura; nada escrito en el repositorio.

## Veredicto
APROBADO CON OBSERVACIONES. Ningún bloqueante. I-1 e I-2 quedan corregidos y M-1 y M-2 confirmados. La corrección introduce un falso positivo nuevo en una sola familia (R-1), con arreglo de una línea ya comprobado en memoria.

## 1. Mis sondas repetidas contra el detector final
- I-1: las 7 frases correctas dan `null` (la 3 por la guarda; las otras 6 por la estructura del patrón).
- I-2: las 8 se marcan (`price_is_at`, `destination_for_price`, `to_learn_price_go`, `price_is_at`, `cannot_give`, `cannot_tell_fee`, `cannot_give`, `cannot_give`).
- Corpus de la medición (34): 26 marcados (21 niegan, 5 remiten) y 8 limpios, los mismos; 19 con defecto de cierre (7 + 12). Cuatro cambian de familia dentro del mismo motivo (índices 9, 10, 26 y 27): leídos, siguen siendo remisiones.
- Segundo corpus (53): 37 marcados (32 + 5) y 16 sin marcar, borrador a borrador como en mi primera revisión; los 53 sin defecto de cierre.
- Frase a frase (221 frases distintas de los 87 borradores) contra el detector anterior: ninguna deja de marcarse; 2 nuevas, las dos remisiones reales («…cómo registrarse en la app para ver los precios…»).
- Coste: 637 entradas hostiles de 4 000 caracteres por los 17 patrones y la guarda. Peor `defect()`: 2,2 ms con JIT y 9,0 ms sin JIT; 0 errores de PCRE; ningún cuantificador abierto.
- Los proveedores de la prueba ampliada, ejecutados sin PHPUnit: 81 negativas y 76 positivas, todas correctas.

«Detector anterior» = sus 14 patrones exactos, leídos del bloque de datos de `sonda-pcre-produccion.php` (23:03) sin ejecutarla; reproduce lo que registré entonces (15/15, 34/34 y 53/53).

## 2. Regresiones del delta

### R-1 · IMPORTANTE · falso positivo nuevo en `to_learn_price_go`
`backend/app/Services/Marketing/Ultron/UltronListedPriceDenial.php:209` (con los verbos de ir de `:119`). El hueco `[^;:]{0,80}?` entre el tema del precio y el verbo cruza comas y cláusulas enteras. Una frase que abre con «Sobre el costo…», responde, y luego habla de inscribirse, pagar u horarios en la app o el gimnasio, se marca `price_redirected`.

| Anterior | Final | Texto tras la ranura |
|---|---|---|
| `-` | `price_redirected` | Sobre el costo de la mensualidad, es el que aparece junto a cada plan, y puede descargar nuestra app para inscribirse. |
| `-` | `price_redirected` | En cuanto a los precios, son mensuales, y los horarios de clases puede revisarlos en la app. |
| `-` | `price_redirected` | Sobre el precio, cada plan lo muestra junto a su nombre, y para registrarse puede ingresar a nuestra app. |
| `price_redirected` | `price_redirected` | En cuanto al precio, es el indicado en cada plan, y las formas de pago puede consultarlas en la app. |

- Con punto o punto y coma en vez de «, y», o con «lista» en la frase, da `null`.
- Banco etiquetado de 2 930 frases (1 838 correctas): falsos positivos 218 → 238; 209 no los tenía el detector anterior y los 238 salen de esta familia. Los de «;» bajan de 55 a 0; los de coma o «y» suben de 163 a 238.
- Peso real: 42 de los 87 borradores reales abren una frase por el tema del precio, y 12 llevan en esa misma frase un verbo de ir o consultar más un destino. Es el hábito del modelo.
- Falla hacia lo seguro (reescritura y, al tercero, la lista fija con precios).

Corrección sugerida: que el verbo vaya tras la primera coma, sin cláusula en medio (`[^,;:]{0,60}?,\s*` + fórmulas de cortesía opcionales + verbo). Comprobado en memoria: 0 de los 87 borradores reales cambian, 0 de las 157 frases de los proveedores cambian, las 8 de I-2 siguen marcadas y los 238 falsos positivos del banco pasan a 0 (los falsos negativos del banco, de 290 a 311 de 1 092).

### R-2 · IMPORTANTE, probabilidad baja · la guarda exime remisiones evidentes
`UltronListedPriceDenial.php:59`, aplicada en `:230`. Basta la palabra «lista» o «arriba», «aquí le presento / tiene…», «no es necesario», «sin necesidad de» en la frase para no mirar la remisión, aunque la frase no sitúe el precio ahí.

| Anterior | Final | Frase |
|---|---|---|
| `price_redirected` | `-` | Esta es la lista de planes; los precios puede consultarlos en la app. |
| `price_redirected` | `-` | Aquí le presento los planes; los precios los puede consultar directamente en la app o en el gimnasio. |
| `price_redirected` | `-` | Los precios no aparecen en la lista; consúltelos en la app. |
| `price_redirected` | `-` | No es necesario que le dé cifras por aquí: puede consultar los precios en la app. |

En los 87 borradores reales no ocurre (la ranura separa la frase de entrada del resto). Es el coste declarado de «ante la duda, no marca»; lo dejo dicho porque es lo que pediste buscar. Negar el precio sigue marcándose aunque la frase nombre la lista.

## 3. M-1 y M-2
- M-1 confirmado. Todas las notas que existían en HEAD son byte a byte las de HEAD en los 4 149 presupuestos. Con el recolector real, cierre (232) + tuteo con 5 marcas largas (244) = 477: llegan las dos.
- M-2 confirmado. La nota del precio a secas mide 112 caracteres ASCII; en pareja cabe con cualquiera (la más larga, 346 → 459). Con el recolector real, límite comercial contradicho + precio: llegan las dos. Ninguna pareja pierde nota.
- Con tres notas sigue cayéndose una, como está documentado.

## También comprobado
- `flujo-s3.json` sigue siendo byte a byte lo que genera el código; `nodesHash()` = `484ed57d…6ba3`; huella del paquete `863bc1f6…9505`.
- `php -l`, `git diff --check` y `pint --test`: limpios.
- La segunda sonda de PCRE (`sonda-pcre-produccion-2.php`, 23:40) lleva exactamente los 20 patrones del árbol final (17 familias, URL, corte de frase y guarda); su salida guardada dice paridad completa en 10.39.

## No verificado
- La suite: no ejecuté PHPUnit. Tampoco la afirmación del agente sobre la guarda H9.
- PCRE 10.39: no ejecuté nada en producción; solo comprobé que la sonda guardada lleva los patrones finales y leí su salida.
- Cómo escribirá el modelo con la guía `/5` (sin red): R-1 y R-2 son frases construidas, no observadas.
