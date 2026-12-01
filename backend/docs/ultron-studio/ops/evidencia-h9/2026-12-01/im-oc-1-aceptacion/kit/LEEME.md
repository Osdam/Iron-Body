# IM-OC-1 · kit de despliegue por E.1 y su vuelta atrás

**Qué despliega:** el `main` integrado con IM-OC-1 y su enmienda A4-22 (**N**), sobre lo que sirve hoy producción, `290d5007` (**P**). Por la vía E.1 (`hotfix-backend.sh` `cc00d2df…`), solo código. Cambian **2 ficheros de producto**:
- `app/Services/Marketing/Ultron/CriticContract.php`;
- `app/Services/Marketing/Ultron/UltronCommitService.php`.

Además, la prueba nueva y documentación. No hay migraciones, rutas, configuración ni arranque. **No toca** el Centro de Operaciones, n8n, Sofía Voice ni c9.8.

**Estado:** preparado y comprobado en solo lectura. **NO autorizado todavía.** Exige dos cosas del propietario:
- la autorización expresa de desplegar (`AUTORIZADO_IMOC1=si`);
- su aceptación escrita del riesgo residual (`IMOC1_RIESGO_ACEPTADO=si`).

## Ficheros

| Fichero | Qué hace | Escribe en producción |
|---|---|---|
| `imoc1-desplegar.sh` | El lanzador. Con `IMOC1_SOLO_COMPROBAR=si`, hace todas las comprobaciones previas y se para. | Sí, salvo con `IMOC1_SOLO_COMPROBAR=si` |
| `imoc1-vuelta-atras.sh` | De N a P, encadenada a su comprobación (HEAD = N y árbol limpio); después verifica. | Sí, con `AUTORIZADO_IMOC1_VUELTA_ATRAS=si` |
| `imoc1-vigilancia.sh` | Vigilancia a los ~5 y a los 15 minutos: errores, 5xx, colas, workers, tráfico y el Centro de Operaciones. | No |
| `imoc1-turnos.php` | Los turnos reales de la #991 desde una hora dada: entrante, saliente, revisor, `critic_override`, comprobación del servidor, regeneración, longitud y trato. | No (transacción READ ONLY explícita) |
| `oc-posterior.php`, `oc-previa-entorno.php` | Copias de las sondas del Centro de Operaciones: el estado aceptado y la voz. | No |
| `lista.txt` | La lista permitida de E.1, que es el `git diff --name-only P..N` completo. El lanzador comprueba que coincide. | — |

Salidas en `_checkpoints/im-oc-1-20261201/despliegue-tmp/`, una carpeta duradera, no `/tmp`.

## Antes de pedir la autorización

```bash
K=/Users/alejodev/Documents/Dev/IRON_BODY/_checkpoints/im-oc-1-20261201/kit-despliegue
IMOC1_SOLO_COMPROBAR=si IMOC1_N=<N> IMOC1_DESDE="<hora UTC desde la que se exigen 0 errores>" bash $K/imoc1-desplegar.sh
```

Tiene que salir «SOLO COMPROBAR: TODO EN VERDE». Si la hora está fuera de ventana, esa línea saldrá en rojo, pero el resto debe salir en verde.

## Despliegue (solo con las dos autorizaciones del propietario)

**Ventana:** el arranque y sus 3 minutos de plazo deben caer de :02 a :22 o de :32 a :52 UTC, y además fuera de:
- las oleadas de 18:25–18:52, 18:55–19:22 y 19:55–20:22;
- las pasadas de bienestar de 11:55–12:05, 15:55–16:05, 19:55–20:05 y 23:55–00:05.

Desde ~2 minutos antes y hasta que termine, **nadie escribe a la #991**.

```bash
AUTORIZADO_IMOC1=si IMOC1_RIESGO_ACEPTADO=si IMOC1_N=<N> IMOC1_DESDE="<hora UTC>" bash $K/imoc1-desplegar.sh
bash $K/imoc1-vigilancia.sh "<hora UTC del despliegue>"    # a los ~5 minutos
bash $K/imoc1-vigilancia.sh "<hora UTC del despliegue>"    # a los 15 minutos
```

**Códigos del lanzador:**
- **0:** sin desvíos, y `oc-posterior` en verde.
- **1:** no se lanzó, o abortó sin tocar nada.
- **3:** con desvíos; decide el lead.
- **5:** no terminó o el estado es inesperado.
- **6:** sin desvíos, pero alguna comprobación de después está en rojo.

## La prueba real (solo en la #991, con la vigilancia en verde)

El propietario envía, de uno en uno y esperando cada respuesta:
1. «¿Qué incluye el Plan Mensual?», una pregunta ya respondida en la conversación;
2. «¿Cómo hago para empezar?».

Después:

```bash
ssh ironbody-vps "cd /var/www/api/backend && sudo -u www-data env DESDE='<hora UTC del primer mensaje menos 1 minuto>' php" < $K/imoc1-turnos.php
```

**Qué se espera:**
- **Turno 1:** el modelo responde con el contenido del plan (de usted, dentro del tope), no la ficha. Si el revisor lo rechazó solo por estilo, la fila trae `critic_override {reason: style_only}` y `risk_flags` con `critic_style_override`.
- **Turno 2:** el borrador del modelo, si cabe en el tope y el servidor lo da por bueno. Si no, el proceso documentado: «El pago lo hace usted mismo desde la app Iron Body Workout: crea su cuenta con su documento y ahí paga con Nequi, PSE, tarjeta o Daviplata. ¿Quiere que le pase la app para descargarla?». **Nunca la ficha.**
- **A1–A8:**
  - versión `d11d7485` aplicada, paquete `863bc1f6` ofrecido = observado, flujo S3;
  - contadores en 0;
  - tope de 200 y trato de usted;
  - el resto como en la unidad 7;
  - A8 lo valora el propietario.

## Vuelta atrás (solo con autorización expresa)

```bash
AUTORIZADO_IMOC1_VUELTA_ATRAS=si IMOC1_N=<N> bash $K/imoc1-vuelta-atras.sh
```

Si producción no sirve N o el árbol tiene cambios, no toca nada. Después verifica: P servido, los dos ficheros iguales a los de P, la caché de rutas igual, 14 de 14 workers y `oc-posterior` en verde. Las filas que escribió el código nuevo (`critic_override`, `critic_style_override`) se quedan como historia: no hay nada que deshacer en la base.

## Riesgos que se aceptan al desplegar (enmienda A4-22)

1. **Riesgo residual:** si el revisor de n8n etiqueta solo como estilo un borrador con un dato inventado que el servidor no comprueba, como horarios, instalaciones o promociones, ese borrador sale. Hoy saldría la ficha.
2. **Diferencia del laboratorio:** `StudioLabEngineCheck::predict()` sigue prediciendo el respaldo ante un rechazo solo de estilo. Esto no rompe las pruebas de paridad, pero el laboratorio del Studio mostraría la ficha donde producción envía el borrador.
3. **M7:** el informe de origen del canario no cuenta las anulaciones por separado, aunque cada fila las registra.
4. **O-U7-1:** los planes 2 y 4 salen sin «Incluye…» hasta que se corrija su JSON de beneficios.
