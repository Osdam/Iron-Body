# Unidad 7 (PT-15 con la Enmienda A4-8) · kit de despliegue

**Fecha:** 23-11-2026 (comprobado el 24-11 a las 02:00 UTC). **Autor:** lead. **Estado:** listo y **sin ejecutar** el despliegue.
Ficha completa (qué trae, pruebas, revisión, plan y reversión): `ops/evidencia-h9/2026-11-23/24-unidad-7-corregida-y-lista-para-desplegar.txt`.

**No se despliega sin dos condiciones:** la aceptación de PT-17 (la medición del compilador 7 en el laboratorio) y la
autorización del propietario para esta unidad. `u7-desplegar.sh` exige las dos: `PT17_ACEPTADA=si` y `AUTORIZADO_U7=si`.

## Qué se despliega

Rama local `despliegue/u7-pt15` (punta `beb29b7a`), sobre lo que sirve producción (`1a64ed08`). Solo backend, sin
migraciones: 4 ficheros de producto (`AppServiceProvider.php`, `CommercialTurnPolicy.php`, `config/automation.php`,
`routes/marketing.php`) y 6 de pruebas. Una clave de configuración (`automation.rate_limits.marketing_ai_check=60`) y la
misma lista de rutas (1052).

## Los ficheros

| Fichero | Qué hace | Escribe en producción |
| --- | --- | --- |
| `u7-previas.sh` | Las 29 comprobaciones previas (el commit, los ficheros declarados, las expresiones en el PCRE del servidor, el servidor, lo que exige el paso 0 del guion) | No |
| `u7-fase.sh antes` | Línea base: base de datos y huellas, el cubo de `ai/check`, la tabla de 15 mensajes, pagos y Factus, HTTP desde fuera, Legacy, n8n y el estado general | No |
| `u7-desplegar.sh` | Sube la lista y las declaraciones, compara sus huellas, `--solo-comprobar` y, solo si da 0, el despliegue dentro de tmux | **Sí** (con las dos condiciones) |
| `u7-fase.sh despues` | Lo mismo que «antes», más `auth:coverage --unmapped` y las comparaciones | No |
| `u7-vigilancia.sh` | La lectura de los 15 minutos (tráfico, 429 del asesor, 4xx uno por uno, la tabla de mensajes) | No |
| `u7-previa.php`, `u7-posterior.php`, `bd-estado.sql`, `pagos.php`, `http.sh`, `sonda-regex.php`, `u7-vigilancia-servidor.sh` | Las sondas que usan los de arriba | No |

## El orden, el día del despliegue

Desde el Mac, en la raíz `Iron-Body/`, con una carpeta temporal fuera del repositorio (la misma en todos los pasos):

```bash
export U7_TMP=<carpeta temporal>             # p. ej. la del scratchpad de la sesión
export U7_REPO=<clon con la rama despliegue/u7-pt15>   # por defecto, _worktrees/lote-2/Iron-Body
K=backend/docs/ultron-studio/ops/comprobacion-produccion/unidad-7
bash $K/u7-previas.sh                         # 29 en verde; si sale un rojo, se estudia y NO se sigue
bash $K/u7-fase.sh antes                      # la línea base
git -C "$U7_REPO" push origin despliegue/u7-pt15:main     # en su propia orden, sin forzar
PT17_ACEPTADA=si AUTORIZADO_U7=si bash $K/u7-desplegar.sh
bash $K/u7-fase.sh despues "<hora del despliegue, UTC>"
bash $K/u7-vigilancia.sh "<hora del despliegue, UTC>"    # a los 15 minutos
```

Fuera de las franjas de los avisos programados (18:25–18:52, 18:55–19:22 y 19:55–20:22 UTC) y de las pasadas de
bienestar (11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05 UTC): `u7-previas.sh` lo comprueba.

## Lo que tiene que cambiar, y nada más

- `automation.rate_limits.marketing_ai_check`: de ausente a `60`.
- `POST api/internal/marketing/ai/check`: de `throttle:internal-marketing-ai` a `throttle:internal-marketing-ai-check`.
- La tabla de 15 mensajes de `u7-posterior.php`: de «coincide con antes en 15 de 15» a «coincide con después en 15 de 15»
  (la lista de planes ya no sale ante una característica, «¿Qué planes tienen sauna?», y sigue saliendo con otra pregunta).
- Todo lo demás (base de datos, precios, permisos, rutas, pagos, Factus, Legacy, n8n), igual.

## Vuelta atrás

`bash /root/deploy-cierre-lote.sh 1a64ed08 <punta> /root/cierre-pt-15/lista.txt --vuelta-atras=<respaldo que imprima el guion>`,
dentro de tmux. Repone cachés y código. No hay datos que deshacer.

## Orden con la voz

Esta unidad va **antes** de abrir las llamadas en el código (A1): `deploy-cierre-lote.sh` se niega con las llamadas abiertas.
