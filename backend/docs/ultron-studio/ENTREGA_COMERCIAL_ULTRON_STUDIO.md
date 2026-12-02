# ULTRON STUDIO · Entrega comercial

Versión definitiva · 02-12-2026 · para el cliente.

## 1. Qué se entrega

ULTRON STUDIO en producción, con su **Centro de Operaciones** y el **modo General desarrollado, desplegado y probado**.
El General se activa desde el propio Centro de Operaciones, **sin otro desarrollo**, cuando se cumplen sus condiciones
(apartado 3) y lo aprueban **dos personas distintas** con la llave del General.

**Lo que no se afirma:** en la entrega el modo General **no está activo**. ULTRON atiende en modo Canarios (una
conversación de validación) hasta que el cliente cumpla las condiciones y decida activarlo.

## 2. Qué está en producción y verificado

| Pieza | Estado |
|---|---|
| ULTRON con la versión c9.8 del Studio | En canario, prueba real superada y aceptada |
| Centro de Operaciones (Canarios / General / apagado, plazas, pausa, freno inmediato y su liberación a cuatro ojos, bajada automática a Canarios por umbrales, presupuesto de turnos, reglas de atención humana, lista previa de 11 puntos y registro) | Desplegado y aceptado |
| Turnos de ULTRON por un carril de cola propio (4 workers), separado de los avisos masivos | Desplegado y vigilado |
| Medida de envíos bloqueados que no confunde un mensaje sustituido por otro más reciente con un bloqueo | Desplegado y vigilado |
| Detección de las respuestas que el equipo da desde la app WhatsApp Business (coexistencia): ULTRON no contesta a la vez que una persona | Desplegado; se valida con el primer eco real (apartado 3) |
| Lista previa del General: el freno de la voz (Sofía, parada a propósito) no bloquea el agente de texto, y lo dice | Desplegado |
| Prueba de punta a punta del General (activar a cuatro ojos, atender, presupuesto, reglas de admisión, bajar a Canarios, freno) | 9/9 en las dos bases de datos |
| Manual de operación (activar, operar, pausar, bajar, frenar, ampliar canarios, vuelta atrás) | Entregado |
| Clave del laboratorio de IA | La nueva, instalada y verificada; falta revocar la antigua |
| Incidentes históricos de IRON GUARD | Revisados; los resueltos, con evidencia |
| Evaluación de frases prohibidas sobre los mensajes reales | Hecha (313 mensajes y 41 borradores) |

## 3. Condiciones para activar el General

| Condición | Quién | Cuándo |
|---|---|---|
| Versión publicada para todas las conversaciones: la c9.8 completa 24 h de canario limpio y se promueve | Dos personas del cliente en el Studio | Desde el 03-12, 07:00 (Bogotá) |
| Presupuesto (30 turnos/hora, 200/día) y umbrales de bajada (1/5/3/3/5), simulados con 30 días reales | Una persona con la llave, en el Centro de Operaciones | Al entregar |
| Declaraciones de seguridad: clave del proveedor rotada (tras revocar la antigua), IRON GUARD revisado, frases evaluadas | Una persona con la llave | Al entregar |
| Que ULTRON vea al equipo que contesta desde la app WhatsApp Business: suscribir el campo `smb_message_echoes` en la app de Meta del cliente y comprobar un eco real | El administrador de Meta del cliente; la comprobación, el equipo técnico | Cuando el cliente tenga acceso |
| Lista previa en verde y aprobación de dos personas | Dos personas con la llave | Al decidir activarlo |

## 4. Puesta en marcha recomendada

1. Ampliar a 2–3 conversaciones canarias supervisadas durante 24–48 h, para medir con al menos 100 turnos reales.
2. Activar el General con el presupuesto inicial y revisar a mano una muestra de respuestas durante las primeras 48 h.
3. Ante cualquier anomalía: bajar a Canarios (un clic) o echar el freno (inmediato).

## 5. Fuera de esta entrega

- **Sofía (voz):** parada a propósito; su freno sigue echado y sus llamadas, desactivadas. Reactivarla es una decisión
  aparte.
- **Frases prohibidas propias del negocio:** hoy no hay ninguna configurada en el Studio; se pueden añadir y siguen el
  ciclo de publicación (laboratorio, canario, promoción).
