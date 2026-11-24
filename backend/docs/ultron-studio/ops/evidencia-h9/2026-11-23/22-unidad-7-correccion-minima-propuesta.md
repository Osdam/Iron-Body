# Unidad 7 (PT-15) · corrección mínima PROPUESTA de su contradicción con el compilador 7

**Fecha:** 23-11-2026, 22:45 UTC. **Autor:** lead. **Estado (actualizado a las 00:50 UTC del 24-11):** el propietario ordenó
implementarla esa misma noche. Está IMPLEMENTADA en la rama local `despliegue/u7-pt15` (commits `7c273c69` y `7b7e5cbb`),
con revisión independiente, y SIN DESPLEGAR. Lo que sigue es la propuesta tal como se presentó; lo que cambió al
implementarla está en `24-unidad-7-corregida-y-lista-para-desplegar.txt`: se añadió la apertura con «¿» y el salto de línea
como fin de frase, y la frase «hace con lista + otra pregunta lo mismo que producción hoy» (§6) vale solo para las formas
probadas: con una coma sin «¿», con «o», con «pero» o con un emoji de separador la unidad 7 no da la lista y producción sí.

**Orden del propietario (23-11-2026, literal):** «Prepara también la corrección mínima propuesta para la contradicción de
la unidad 7: queremos que ULTRON pueda presentar todos los planes y responder otra pregunta en el mismo mensaje. No
implementes ni despliegues esa corrección todavía.»

Marcas: **[C]** comprobado ejecutando · **[L]** leído · **[S]** suposición.

## 1. La contradicción, en una frase

La regla C-1 de la unidad 7 (escrita el 22-11) quita la lista de planes del servidor en cuanto el mensaje trae otra
pregunta. Los compiladores 6 y 7 (aprobados y desplegados el 23-11) hacen lo contrario: el servidor da la lista y el
asesor contesta también lo otro. El propietario ha decidido que manda lo segundo.

## 2. Qué hace cada versión, mensaje a mensaje [C]

Ensayo fuera del repositorio (`u7-ensayo-propuesta.php`, sobre copias temporales; ninguna rama se toca): para cada
mensaje, si el servidor ofrece la lista en las cuatro intenciones del panorama. **PROD** = producción hoy (`1a64ed08`);
**U7** = la unidad 7 tal como está (`c4459afb`); **PROP** = la unidad 7 con esta corrección.

| Mensaje | PROD | U7 | PROP |
|---|---|---|---|
| ¿Qué planes tienen y abren los domingos? | sí | no | **sí** |
| ¿Qué planes tienen? ¿Abren los domingos? | sí | no | **sí** |
| ¿Qué planes tienen y abren los festivos? | sí | no | **sí** |
| ¿Qué planes tienen? ¿Abren los festivos? | sí | no | **sí** |
| Hola, ¿qué planes tienen y puedo llevar un acompañante? | sí | no | **sí** |
| ¿Qué planes tienen y qué incluye cada uno? | sí | no | **sí** |
| ¿Cuáles son los planes y hay sede en el norte? | sí | no | **sí** |
| ¿Qué planes tienen y desde qué edad se puede entrar? | sí | no | **sí** |
| ¿Qué planes tienen? ¿Es seguro entrenar ahí? | sí | no | **sí** |
| ¿Qué planes tienen y cuánto cuesta la mensualidad? | sí | sí | sí |
| ¿Qué planes tienen? · Hola, precios por favor · Precios? · Info planes · Cuales son las tarifas | sí | sí | sí |
| ¿Qué planes tienen sauna? | sí | no | no |
| ¿Los planes tienen permanencia? | sí | no | no |
| ¿Los precios incluyen IVA? | sí | no | no |
| ¿Qué planes tienen? Tengo asma | sí | no | no |
| ¿Qué planes tienen y cuánto vale la inscripción? | sí | no | no |
| Gracias por los precios | sí | no | no |
| ¿Qué planes tienen? Me operaron de la rodilla · …¿me pueden llamar? · …¿puedo pagar con Nequi? · …¿puedo hablar con un asesor? · …¿puedo ir a conocer el gimnasio mañana? · …¿hay clases de zumba? | no | no | no |
| ¿Qué planes tienen y cuál es el horario? · …¿dónde quedan? · …¿a qué hora abren? | no | no | no |
| No me interesan los planes · ¿Qué planes tienen y cuál me recomienda? | no | no | no |

- De 32 mensajes, la propuesta difiere de producción en **6**, y son justo los que C-1 quiso corregir a propósito: una
  característica dentro de la misma pregunta (3), un tema de salud, la inscripción y dar las gracias.
- El recuento de `UltronPromptCompiler7Test::test_n10` (4 intenciones × 6 textos): PROD 24 de 24 · U7 **20** de 24 ·
  PROP **24 de 24**.

## 3. La corrección: tres retoques en un solo fichero

Fichero: `backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php`, sobre la rama de la unidad 7.

| # | Dónde | Hoy en la unidad 7 | Propuesta |
|---|---|---|---|
| A | `COLA_DEL_PANORAMA` (lo único que puede seguir a la petición de la lista) | Tras «y»/«e» solo vale una pregunta de precio | Tras «y»/«e» vale **cualquier otra pregunta u oración** hasta el final de la frase. Sin conjunción, una característica pegada a la petición («¿Qué planes tienen sauna?») sigue sin valer |
| B | `preguntaOtraCosa()` | Otra pregunta en OTRA frase del mensaje quita la lista (`otraPreguntaEnElMensaje()`) | Deja de quitarla. Se retira la función y las constantes que solo ella usa |
| C | `OTRO_TEMA_DEL_PANORAMA` | C-1 añadió como «otro tema» los festivos, un acompañante, una sede, un hijo y la edad | Esos cinco dejan de quitar la lista. **Siguen quitándola** los delicados que añadió C-1: salud (asma, diabetes, presión, corazón, epilepsia), una llamada, crédito o cuotas, inscripción o matrícula |

Lo que la propuesta **no** toca: `decide()`, `violations()`, el commit, los textos del compilador 7, la regla de las
gracias, el filtro de planes, la petición de una persona, la visita, las clases, los medios de pago ni las lesiones.

## 4. Las pruebas

- **Criterio de aceptación:** las seis pruebas del compilador 7 que hoy fallan sobre la unidad 7 pasan **sin tocarlas**
  (`UltronPt17cEstrategiaDeListaFlowTest` ×2, `StudioLabEnginePt17cBorradoresRealesTest` ×3,
  `UltronPromptCompiler7Test::test_n10`), junto con la paridad del laboratorio y las propias de la unidad.
- **Expectativas que cambian, por decisión del propietario** (no para conseguir un verde): en
  `CommercialTurnPolicyPanoramaTest`, los casos de `test_c1_la_lista_mas_otro_tema_no_es_panorama` que son otra pregunta
  corriente (festivos, acompañante, sede, menor de edad, «¿es seguro?», otra pregunta antes o después, y los mismos temas
  sin signo de pregunta) y «¿Qué planes tienen y qué incluye cada uno?» pasan a una prueba nueva que afirma lo contrario:
  **con otra pregunta, la lista se ofrece**. Cada caso movido cita esta decisión. Los casos delicados se quedan donde están.
- **Pruebas nuevas:** los diez mensajes combinados de la tabla; y una de extremo a extremo con un borrador real del
  escenario combinado (lista + domingos) que el commit acepta.
- Hay que revisar si `UltronA4RegistroYPanoramaTest` y el fixture `legacy-c1.json` fijan alguno de los casos movidos [S:
  no lo he comprobado].

## 5. Contrato

Una enmienda nueva al contrato del H5 que sustituya la parte de la enmienda de PT-15 que contradice a la A4-7 (el
compilador 7). De paso resuelve que hoy dos enmiendas llevan el número A4-6: la nueva lleva número propio.

## 6. Riesgo y qué exige antes de desplegar

- Toca `CommercialTurnPolicy`, que decide el turno de planes del Studio (hoy solo la conversación canaria), el texto de
  respaldo del commit y el laboratorio. Es código del asesor: exige desarrollo, sus pruebas, **revisión independiente** y
  la tanda del motor (no la batería completa, salvo que la revisión lo pida).
- La unidad 7 corregida hace con «lista + otra pregunta» lo mismo que producción hoy. El riesgo nuevo que trae la unidad
  es el de C-1: seis tipos de mensaje dejan de recibir la lista y los contesta el modelo.
- Orden: la medición de aceptación del compilador 7 (PT-17) va antes de desplegar la unidad 7, porque el escenario
  combinado es uno de los suyos.
- La unidad 7 se despliega **antes de abrir las llamadas en el código (A1)**: `deploy-cierre-lote.sh` se niega con la
  constante de llamadas abierta.

## 7. Lo que la propuesta deja fuera (y habría que decidir aparte)

- **El horario y la dirección dichos con esas palabras.** «¿Qué planes tienen y cuál es el horario?» y «…¿dónde
  quedan?» no reciben la lista **ya hoy en producción**; «…¿abren los domingos?» sí. Unificarlo sería un cambio de
  comportamiento nuevo, con su medición. No entra en esta corrección.
- **La lista más una recomendación** («¿Qué planes tienen y cuál me recomienda?») sigue sin lista: es la limitación
  pendiente de PT-17, que no se declara resuelta.
- Dos detalles de integración de la unidad, ya anotados: la declaración `pt-15/fuera-de-docs.txt` no incluye la prueba
  de PT-12, y el guion del repositorio que resolvía el choque del contrato exige cada título de enmienda una sola vez.
