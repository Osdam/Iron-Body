# Informe de backend · PT-15: las dos condiciones previas a ampliar WhatsApp más allá del canario

**22-11-2026 · rama `cierre/planes-condiciones` (desde `feat/ultron-studio-h9` `f00330dd`; su código de producto es el de producción, `f1fe6cac`) · SIN desplegar, sin push.** Enmienda A4-6 del contrato del H5. **[C]** comprobado ejecutando · **[L]** leído.

**Quién hizo qué.** La condición 1 la implementó el agente de backend (`be-cond`), que se quedó bloqueado al confirmarla por una aprobación de permisos; el lead la verificó y la confirmó (`084dd977`). La condición 2, la enmienda y este informe son del lead.

## Condición 1 · La lista de planes no tapa otra pregunta (C-1 del revisor; H4-11)
- **Dónde:** `app/Services/Marketing/Ultron/CommercialTurnPolicy.php` (`PIDE_PANORAMA`, la nueva `COLA_DEL_PANORAMA` con `CORTESIA_DEL_PANORAMA` y `PRECIO_A_SECAS`, y `OTRO_TEMA_DEL_PANORAMA`). Único fichero de producto de esta condición.
- **Qué cambia:** cada petición de la lista vale solo si acaba ahí (detrás, hasta el final de la frase, solo una cola cerrada); la red de otros temas gana la salud, la llamada, el crédito, la inscripción y los temas de los casos del revisor. Ante la duda, no se ofrece la lista y el turno lo contesta el modelo.
- **Rojo y verde [C]:** `CommercialTurnPolicyPanoramaTest` y `UltronA4RegistroYPanoramaTest` con el cambio, `OK (304 tests, 2036 assertions)`; con el fichero de producto de antes, `Tests: 304, Failures: 51`.
- **Pruebas nuevas:** `test_c1_una_caracteristica_de_los_planes_no_es_panorama`, `test_c1_la_lista_mas_otro_tema_no_es_panorama`, `test_c1_lo_que_sigue_siendo_panorama`, `test_c1_la_frase_larga_con_no_se_cual_me_sirve_no_cambia`, `test_c1_lo_que_no_pide_la_lista_recibe_el_borrador`, `test_c1_las_frases_de_las_pruebas_reales_siguen_recibiendo_la_lista` y `test_c1_legacy_no_cambia_byte_a_byte` (con la instantánea `tests/fixtures/ultron-a4/legacy-c1.json`, tomada con el código anterior).
- **Rendimiento [C, del agente]:** las expresiones nuevas, 3 ms o menos con 6 000 caracteres y sin errores de PCRE. Usan `\p{L}` y `\p{N}`, que el PCRE de producción (10.39) admite [L]; **comprobarlo en el servidor tras desplegar** (regla del proyecto para toda expresión nueva).

## Condición 2 · Un cupo propio para la comprobación del borrador (R-2 de seguridad; H4-13)
- **Dónde:** `routes/marketing.php` (`ai/check` sale del grupo `throttle:internal-marketing-ai` a un grupo propio con `throttle:internal-marketing-ai-check`, con el mismo secreto y el mismo prefijo), `app/Providers/AppServiceProvider.php` (`limitadoresInternos()`: el limitador nuevo) y `config/automation.php` (`rate_limits.marketing_ai_check`, variable `MARKETING_AI_CHECK_RATE_LIMIT_PER_MINUTE`, 60 por defecto). `.env.example` no se toca: las otras dos variables de estos limitadores tampoco están ahí.
- **`route:list` [C]:** `ai/check` → `api`, `automation.internal`, `throttle:internal-marketing-ai-check`; `ai/decide` y `ai/commit` → `throttle:internal-marketing-ai`, como antes. Misma URI, mismo método y mismo controlador.
- **Rojo y verde [C]:** `LimitadoresInternosTest` gana tres pruebas (`test_r2_*`). Con el cambio, `OK (6 tests, 14 assertions)`; con las rutas, el proveedor y la configuración de antes, `Tests: 6, Failures: 2` (las comprobaciones dejan a `decide` con 429, y al revés).
- **La prueba negativa que pedía seguridad:** pasado el tope con `ai/check`, `ai/check` da 429 y `decide` y `commit` responden lo mismo que sin inundar; y agotar el cubo del asesor no cambia lo que responde `ai/check`.

## Verificación final del lead [C]
- Las 62 clases de prueba que nombran `ai/check`, la puerta del secreto interno, las rutas internas o los mapas de rutas: `OK (1547 tests, 13385 assertions)`.
- `tests/Unit/Marketing/Ultron` entero: `OK (1320 tests, 38883 assertions)`.
- Paquete de guardas (aislamiento, solo lectura, guardas estáticas y exposición de secretos): `Tests: 149, Assertions: 186322, Failures: 1`. El único fallo es la puerta de diff, con exactamente los tres ficheros vigilados que esta rama cambia (`CommercialTurnPolicy.php`, `config/automation.php`, `routes/marketing.php`); pasa sola cuando el cambio esté en `origin/main`. `AppServiceProvider.php` no está bajo la puerta.
- Lo que hace n8n con un 429 de la comprobación [L, `n8n/flujos/ultron-studio-s2/flujo-s2.json`]: `Comprobar Borrador 1` y `2` llevan `neverError: true` y `onError: continueRegularOutput`, y `Leer Comprobación` devuelve «no reescribir» si `statusCode !== 200`. El flujo no se toca.
- La batería completa la lanza el lead sobre la punta de la rama.

## Lo que NO se ha verificado
- Nada con un modelo real ni en producción. El PCRE del servidor, tras desplegar.
- **Al desplegar:** producción cachea las rutas y la configuración; hay que rehacer las dos cachés y comprobar con `route:list` que `ai/check` lleva `throttle:internal-marketing-ai-check`. Con la caché de rutas vieja, `ai/check` seguiría en el cubo común (el comportamiento de hoy, sin daño).
- Que 60 comprobaciones por minuto sea el tope adecuado al ampliar: hoy sobra (una conversación); recalcularlo con el volumen real antes de ampliar (lo pedía R-2).

## Para el revisor
1. La tabla de frases: que ninguna de las que hoy reciben la lista en las pruebas reales la pierda, y que los casos del revisor ya no la reciban. Buscar un caso legítimo que ahora se quede sin lista.
2. Que Legacy no cambia (la instantánea y su prueba) y que el cambio de rutas no altera nada más de `route:list`.
3. Que ninguna aserción existente se aflojó; las expectativas que cambian lo hacen por C-1.

## Resultado de las revisiones (22-11-2026, una pasada cada una)
- **Revisión final independiente: APROBADO CON CONDICIONES, 0 bloqueantes, 9 no bloqueantes** (`informe-reviewer-pt15.md`). Comprobó con la función real que las cuatro frases de las pruebas reales siguen recibiendo la lista y que los casos de C-1 ya no; que la instantánea de Legacy es la salida del código anterior; que ninguna aserción existente se aflojó (el diff de pruebas solo añade), y que de las 1 046 rutas solo cambia el limitador de `ai/check`.
- **Seguridad: 0 bloqueantes, 3 no bloqueantes** (`informe-security-pt15.md`). Las expresiones nuevas crecen de forma lineal (1,2 ms a 4 096 caracteres con JIT; 3,3 ms sin él); los errores de PCRE solo aparecen seis veces por encima del tope de WhatsApp y la puerta principal falla hacia «no es la lista»; las 27 expresiones compilan en PCRE 10.39 (compilado para la prueba) y dan lo mismo que en 10.47 sobre 221 frases. Un `ai/check` cuesta 6 lecturas, 0 escrituras y 0 llamadas externas; con la comprobación en 429 no sale nada que el `commit` no vuelva a comprobar.
- **Las dos condiciones del revisor, cumplidas en los documentos:** la comprobación del middleware de `ai/check` al desplegar es obligatoria (A46-4) y los huecos que quedan en la regla de la lista están escritos en A46-7.
- **Lo que se corrigió después de las revisiones** (solo pruebas y documentos; el producto no cambia): `test_r2_la_comprobacion_tiene_su_propio_tope` usa ahora un tope distinto del del asesor (N-5: antes pasaba también con el código anterior; ahora cae con él y con un limitador que leyera la clave del asesor); el comentario de `InternalSecretAuthoritySurfaceTest` que decía «el mismo limitador»; A46-3, que afirmaba por error que la frase larga informal recibía la lista (N-4).
- **No bloqueantes que NO se hacen en este cierre** (documentados en `MATRIZ_CIERRE_V2.md` §11.2): N-1, N-2 y N-3 (huecos de la regla léxica, arriba en A46-7); N-6 (seis clases de prueba suben solo el tope del asesor; hoy sobra margen: 28 comprobaciones como mucho frente a 60); N-7 (el guion de lotes no ve el middleware); N-8 y N-9; NB-1 (vetos secundarios ante un error de PCRE inalcanzable); NB-2 y NB-3 (el cubo nuevo también se puede gastar sin secreto y el 401 enseña su contador: los resuelve PT-19).
- **Hallazgo fuera del diff, anterior y ya en producción (P-1):** el limitador de las puertas internas corre antes que la comprobación del secreto. Reproducido por el lead sobre `f1fe6cac` y comprobado en producción en solo lectura (nginx no restringe `/api/internal/`; una petición sin credenciales desde fuera recibe 401 y descuenta del cubo). No es de PT-15: queda como PT-19, propuesto al propietario.

