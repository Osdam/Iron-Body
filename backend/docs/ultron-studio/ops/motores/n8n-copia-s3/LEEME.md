# Flujo S3 · comprobaciones dentro de n8n antes de publicar

> **EJECUTADO el 29-11-2026 (17:05 a 17:26 UTC) por el lead**, con la autorización del propietario «autorizo el arreglo y su cadena, deja n8n como está», después de que el primer turno real de un flujo S3 muriera en n8n (16:49 UTC, nodo «Critic aprueba?», `ExpressionExtensionError: invalid syntax`). Lo que sigue es el procedimiento tal como se ejecutó; sirve para repetirlo antes de publicar cualquier S3 nuevo.

## Por qué existe

El comparador (`generar-flujo-s3.php --verify`) y la paridad offline (`recorrer-s3-lab.cjs`) ejecutan el flujo como JavaScript corriente, fuera de n8n. n8n no es JavaScript corriente en la condición de un IF, que es una **expresión**:

- n8n cierra el código de una expresión en el **primer** `}}`;
- su entorno de expresiones rechaza el acceso a prototipos (`Cannot access "prototype" due to security concerns`) y reescribe las llamadas cuyo nombre coincide con una de sus extensiones (`.first()`, `.keys()`, `.max()`…).

Ningún S3 se había ejecutado dentro de n8n antes del 29-11-2026: el primero que se publicó (25-11) llevaba el defecto y nadie lo vio hasta el primer mensaje. **Un S3 nuevo no se publica sin estos tres pasos.** Ninguno llama a OpenAI ni a Laravel, ninguno toca el flujo publicado.

Los pasos 1 y 2 usan el Node y las librerías del contenedor de n8n (`n8n-workflow`), en solo lectura: no ejecutan ningún flujo ni escriben en su base.

## Paso 1 · Todas las expresiones, por el analizador del propio n8n

```bash
cat n8n/flujos/ultron-studio-s3/flujo-s3.json | ssh <servidor> "docker exec -i n8n-n8n-1 node -e '$(sed "s/'/'\\\\''/g" comprobar-expresiones.cjs)'"
```

Tiene que dar `con error de sintaxis: 0`. Sobre el artefacto anterior (`33ad2cad…`) da un error, en «Critic aprueba?».

## Paso 2 · La condición de «Critic aprueba?», por el motor de expresiones de n8n

`probar-expresion.cjs` arma los casos (turno normal, turno de lista con y sin rescate, contrato roto) y calcula con Node puro lo que la condición tiene que dar. El **primer** par es la referencia: un artefacto cuya condición todavía lleva dentro el lector del contrato (de él salen las constantes y el perfil de cada caso).

```bash
git show e2831734:n8n/flujos/ultron-studio-s3/flujo-s3.json > anterior.json
node probar-expresion.cjs <raíz del repositorio> referencia=anterior.json corregida=n8n/flujos/ultron-studio-s3/flujo-s3.json > carga.json
cat carga.json | ssh <servidor> "docker exec -i n8n-n8n-1 node -e '$(sed "s/'/'\\\\''/g" evaluar-expresion.cjs)'"
```

La referencia falla entera dentro de n8n (es el defecto); la corregida tiene que dar `✓` en todos los casos alcanzables. Los dos de contrato roto son inalcanzables para la condición: el turno se detiene antes, en el primer «Preparar Responses».

## Paso 3 · Ensayo dentro de n8n, sin llamadas externas

1. **Los casos**, con respuestas reales de `/decide` del servidor de pruebas (catálogo de tres planes, canaria publicada con el compilador vigente) y respuestas sintéticas del modelo y de las comprobaciones. Lo esperado es el recorrido local del artefacto:

   ```bash
   cp backend/docs/ultron-studio/ops/motores/n8n-copia-s3/volcado-casos-reales.php.txt backend/tests/Feature/Marketing/EnsayoS3N8nRealDumpTest.php
   (cd backend && ENSAYO_S3_DIR=<carpeta> <lanzador de pruebas> tests/Feature/Marketing/EnsayoS3N8nRealDumpTest.php)
   rm backend/tests/Feature/Marketing/EnsayoS3N8nRealDumpTest.php
   ```

   Si el lanzador no pasa el entorno, el volcado cae en `ensayo-s3-real` dentro del directorio temporal del sistema. La plantilla no forma parte de la suite: se borra siempre.

2. **La copia de ensayo**: el artefacto con sus once nodos HTTP salientes sustituidos por Code de datos fijos. Los 42 nodos restantes quedan byte a byte (35 son Code e IF, la lógica que se quiere ver correr). No lleva nodos HTTP ni credenciales, salvo la del webhook, que se fija: **no puede llamar a nada**.

   ```bash
   python3 -I construir-copia-ensayo.py n8n/flujos/ultron-studio-s3/flujo-s3.json <carpeta> <carpeta>/ultron-s3-ensayo-import.json
   ```

3. **Importarla inactiva** (fotografía el flujo publicado antes y después y aborta si algo se mueve; `VIVO` y `VIVO_ACTIVA` del guion son los del día):

   ```bash
   scp <carpeta>/ultron-s3-ensayo-import.json <servidor>:/root/n8n-s3-r8/   # root, 600
   ssh <servidor> 'bash -s -- ensayo <id> ultron-s3-ensayo-import.json <sha256> "<nombre>"' < importar-copia.sh
   ```

4. **Lanzar cada caso** con `test_workflow` del MCP de n8n: `workflowId` de la copia, `triggerNodeName: "Entrada ULTRON"` y, como `pinData`, el contenido de `entrada-cN.json` (unos 300 bytes: el webhook fijado; su campo `ensayo` elige el caso). `prepare_test_pin_data` tiene que decir que solo «Entrada ULTRON» necesita datos.

5. **Leer y comparar** cada ejecución con lo esperado (recorrido nodo a nodo y el commit que arma «Preparar Commit»):

   ```bash
   ENSAYO_S3_DIR=<carpeta> bash leer-ensayo.sh <caso> <id de ejecución>
   ```

6. **Archivar** la copia de ensayo (`archive_workflow`) y, con el artefacto ya confirmado, importar la publicable con el mismo guion (`publicable`: 11 nodos HTTP, 12 credenciales, fuera del MCP, con su flujo de errores).

## Resultado del 29-11-2026 (artefacto `e0146356…`, n8n 2.26.7, n8n-workflow 2.26.2)

- Paso 1: 24 expresiones, 0 con error (el artefacto anterior: 1, «Critic aprueba?»).
- Paso 2: 12 casos alcanzables, 12 iguales a la referencia.
- Paso 3: copia `PT17C9S3ENe01463`, nueve ejecuciones en modo manual, todas `success`, todas con el recorrido y el commit esperados (la única diferencia es `prompts.execution_id`). Cero peticiones a `/api/internal/marketing/ai/*` durante el ensayo, cero errores nuevos, el gestor de errores no se ejecutó y el flujo publicado quedó intacto.

| Caso | Ejecución | Nodos | Intento del commit |
|---|---|---|---|
| Legacy · «Hola» · el revisor pasa | 1166160 | 21 | 1 |
| Legacy · «Hola» · el revisor falla y se reescribe | 1166161 | 30 | 2 |
| Studio · saludo · pasa a la primera | 1166162 | 24 | 1 |
| Studio · horario · el revisor falla y se reescribe | 1166163 | 36 | 2 |
| Studio · planes · lista válida desde el primer borrador | 1166164 | 24 | 1 |
| Studio · planes · rechazo editorial que la puerta rescata | 1166165 | 24 | 1 |
| Studio · planes · fallo real del revisor | 1166166 | 36 | 2 |
| Studio · planes · el servidor pide reescribir dos veces (tercer borrador) | 1166167 | 35 | 3 |
| Studio · planes · servidor de comprobación caído | 1166168 | 36 | 2 |

## Lo que NO cubre

- **Los parámetros de los nodos HTTP** (cuerpos, direcciones, credenciales): en el ensayo esos nodos no existen. Ya corrieron en producción: «Pedir Contexto al CRM» y tres «Responses API» el 29-11-2026; las comprobaciones y el commit, sin cambios desde S2, el 22-11-2026.
- **Los caminos de fallo del commit y de rendición** («Clasificar Fallo del Commit», «Rendirse?», «Preparar Rendicion», «Rendicion Minima»), que el volcado no provoca.
- **Lo que escriba el modelo de verdad**: las respuestas son sintéticas.
- **Otra versión de n8n**: las reglas de las expresiones son de n8n; tras una actualización se repiten los tres pasos.
