# Unidad 7 · VEREDICTO DEFINITIVO: APTO · 01-12-2026, 00:55 UTC (30-11, 19:55 en Bogotá)

Autor: lead. Sustituye a los veredictos anteriores. Corrección de una línea de B-U1 autorizada por el propietario, aplicada sin agentes y sin abrir otra ronda. **Nada está confirmado, integrado ni desplegado: no hay ningún commit en la rama y `main` y producción siguen en `aac0871a`.** La revisión única final (`revision/REVISION_UNICA_FINAL_U7.md`) dejó un solo bloqueante, B-U1, con su arreglo medido. Este veredicto se apoya en que el código corregido reproduce exactamente esa medición.

## Veredicto

| Alcance | Veredicto | Condición |
|---|---|---|
| **Integración en `main`** (commits 1 a 4) | **APTO** | Su autorización de commit, integración y subida |
| **Despliegue, paso 1** (13 rutas: memoria, continuidad, regla de agradecer, limitador) | **APTO** | Su autorización; vía E.1, en ventana; vuelta atrás con la orden encadenada del kit |
| **Despliegue, paso 2** (cupo propio de `ai/check`) | **APTO**, después del paso 1 | Su autorización y las ocho condiciones de seguridad (freno de voz echado y comprobado justo antes, sin solaparse con la llamada de Sofía; vuelta atrás siempre paso 2 antes que paso 1) |
| **Activación general** | **NO APTO**, fuera de la unidad 7 | El motor solo entrega la versión del Studio a una conversación; límites del escritor síncrono iguales a producción; el tercer turno de PT-17 con el modelo real, sin medir |

## Las cinco condiciones de la autorización, con su registro

1. **Los 27 casos recuperan el plan correcto.**
   - **Prueba de regresión nueva**, `test_b_u1_la_oferta_de_otro_plan_mueve_el_foco_a_ese_plan`: escenarios Z1 a Z3 × 9 respuestas × 2 escritores, en el fichero existente de continuidad. Sin la línea, **54 fallos** (`b-u1/salidas/01-ROJA-sin-correccion.txt`); con ella, **OK, 54 pruebas** (`02-VERDE-con-correccion.txt`).
   - **Sonda comparativa de la revisión** (misma semilla 20261130, 300 contextos): de la candidata anterior a la corregida cambian exactamente **27 decisiones de plan por escritor**, las de Z1 a Z3. Las 27 son iguales a producción (`04-comparacion-por-plan.txt`).
2. **Las otras 8 397 decisiones no cambian.** Con la misma definición de «decisión de plan» que la revisión, **8 397 de 8 397 idénticas por escritor**.
   - Además, el código corregido es **idéntico, registro a registro y en sus huellas, al prototipo que midió la revisión**: 0 diferencias en 8 424 decisiones por escritor (`03-comparacion-F2.txt`).
   - En 9 registros por escritor (los ordinales «El primero», «El segundo», «El último» en Z1 a Z3) no se elige plan ni antes ni ahora. Solo cambia el interés inferido, de Mensual a Élite, que es lo que da producción. Es la misma causa y forma parte de lo que midió la revisión.
3. **B-1, B-2 y los tres turnos de PT-17 conservan sus resultados.**
   - **B-2:** `CommercialTurnPolicy.php` no se tocó (`ee9800b4`); su prueba, en verde.
   - **B-1:** fuera de Z1 a Z3, todas las decisiones son idénticas a las de la candidata revisada, y sus propiedades están en verde dentro de la prueba de continuidad.
   - **PT-17:** frente a la candidata revisada, en los tres turnos y los dos escritores, solo cambia el identificador que genera el arnés en cada ejecución. Frente a producción, exactamente las mismas diferencias que midió la revisión (`05-pt17-F-A-frente-a-F2.txt`).
4. **Ningún otro comportamiento cambia y no se relaja ninguna prueba.**
   - El fichero corregido es el prototipo de la revisión byte a byte (`e10a6efb`), y difiere de la candidata solo en la línea 351: `if ($planId !== null)`.
   - Solo se añadió la prueba de regresión.
5. **Sin agentes ni ronda nueva.** Todo lo hizo el lead.

## Batería y comprobaciones

- **Batería completa de la candidata** (`integracion/ronda-6/`): **22 597 pruebas, 786 001 aserciones, 0 errores.**
  - Los 2 fallos son las dos puertas de diff, que en una rama sin confirmar siempre saltan y nombran solo ficheros de la unidad.
  - Las huellas de producto no cambiaron durante la batería.
- **Paso 1 por separado:** 1 991 pruebas propias en verde. En las guardas, el único rojo esperado es la puerta de diff del H9 (`b-u1/salidas/paso1-tanda-*.txt`).
- **Servidor, solo lectura:** las expresiones de B-1 y B-2 compilan y deciden igual en el PCRE 10.39 de producción (`b1/` y `b2/salida-sonda-pcre-servidor.txt`). La línea de B-U1 no añade ninguna.
- **Kit del paso 2:** acepta exactamente estas 13 rutas del paso 1; su guion es el revisado (`7a2fc9e3…`).

## Lista definitiva de ficheros (19 rutas, sin commit, en `_worktrees/u7-integracion`)

| Huella | Paso · commit | Ruta |
|---|---|---|
| `e10a6efb` | 1 · commit 1 | `backend/app/Services/Marketing/Ultron/ConversationMemory.php` |
| `b81ee6df` | 1 · commit 1 | `backend/app/Services/Marketing/Ultron/ConversationMemoryService.php` |
| `d22930e2` | 1 · commit 1 | `backend/app/Services/Marketing/Ultron/UltronCommercialDeliveryReceipt.php` |
| `72c343d4` | 1 · commit 1 | `backend/app/Services/Marketing/Ultron/UltronCommitService.php` |
| `c62a7ddb` | 1 · commit 1 | `backend/tests/Feature/Marketing/UltronCheckCommitParityTest.php` |
| `ff46d264` | 1 · commit 1 | `backend/tests/Feature/Marketing/UltronCommercialAtomicCommitTest.php` |
| `6d54f705` | 1 · commit 1 | `backend/tests/Feature/Marketing/UltronCommercialDeliveryReceiptTest.php` |
| `da7fb35c` | 1 · commit 1 | `backend/tests/Feature/Marketing/UltronContinuidadTrasVariosPlanesTest.php` (nuevo) |
| `08f5cf69` | 1 · commit 1 | `backend/tests/Feature/Marketing/UltronRecorridoWhatsappSimuladoTest.php` (nuevo) |
| `ee9800b4` | 1 · commit 2 | `backend/app/Services/Marketing/Ultron/CommercialTurnPolicy.php` |
| `9961b751` | 1 · commit 2 | `backend/tests/Unit/Marketing/Ultron/CommercialTurnPolicyC1C9Test.php` (nuevo) |
| `4f0adab5` | 1 · commit 2 | `backend/tests/fixtures/ultron-a4/panorama-c9-pt17.json` (nuevo) |
| `fc7829c6` | 1 · commit 3 | `backend/app/Providers/AppServiceProvider.php` |
| `9e2bdc40` | 2 · commit 4 | `backend/config/automation.php` |
| `62e6e278` | 2 · commit 4 | `backend/routes/marketing.php` |
| `b3854594` | 2 · commit 4 | `backend/tests/Feature/Marketing/LimitadoresInternosTest.php` |
| `efba9218` | 2 · commit 4 | `backend/tests/Feature/Marketing/InternalSecretAuthoritySurfaceTest.php` |
| `da787769` | 2 · commit 4 | `backend/docs/ultron-studio/ops/deploy-cierre-lote.sh` (sha256 `7a2fc9e3…`) |
| `749feaff` | 2 · commit 4 | `backend/docs/ultron-studio/ops/cierre-lotes/pt-15/sin-filas.txt` (nuevo) |

Al confirmar se añaden, en cada commit, sus documentos:
- las enmiendas A4-16, A4-17 y A4-18 (borradores con las vinculaciones calculadas en `commits/`), con sus filas del H9 y sus sellos;
- la documentación histórica de la unidad (11 ficheros);
- en el commit 4, `runbook.parche`, `declaraciones-pt-15.parche` y `fuera-de-docs.txt` rehecho.

El kit del paso 2 (`despliegue-final/kit-unidad-7-dos-pasos-final.parche`) va en la rama de documentación. Los mensajes de commit están en `commits/`.

## Lo que falta, y es del propietario

1. Su orden de commit, integración en `main` y subida (rama nueva `cierre/u7-sobre-c9` desde `aac0871a`; commits 1 a 3, integración 1).
2. Su autorización del despliegue del paso 1. Después, la verificación y los tres mensajes de PT-17 en la conversación de prueba.
3. Su orden para el commit 4 y la integración 2, y su autorización del paso 2 con las ocho condiciones.
4. Su aceptación de la unidad 7.

## Avance

Global 74,5 % · Apartado 4: 90,0 %, sin cambios: nada se ha integrado ni desplegado. Con los dos pasos desplegados y verificados, el apartado 4 subiría a 90,8 % (Global 74,7 %); con su aceptación de la unidad, como máximo a 92,0 % (Global 74,9 %).
