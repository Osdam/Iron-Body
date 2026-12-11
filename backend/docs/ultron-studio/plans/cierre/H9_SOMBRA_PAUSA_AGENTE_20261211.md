# Observación de la pausa del agente en SOMBRA · 11-12-2026

Alcance autorizado por el propietario: corregir el bloqueo de la simulación H9 sin reactivar ULTRON General, abrir OutreachSendGate, enviar mensajes, modificar Sofía, v1 o consentimientos. No autoriza envíos reales ni una excepción a P9-11-A.

## Causa e intención que se conserva

D9-7/N2 enumera expresamente `marketing_agent_paused`. `OperationalBrakes` lee el interruptor global `MarketingAgentSwitch`; el despachador y el outbox también lo respetan. Es un freno intencional para contactos reales, no un enlace accidental a una estrategia. La implementación anterior negaba asimismo la creación de trabajos `simulated`, aunque estos no llaman proveedores ni reservan dinero.

La corrección permite observar el camino positivo sin tocar la pausa: la traza sigue conservando `brakes.marketingAgentPaused=true` y anota que un contacto real continuaría bloqueado. **LIVE conserva la negativa N2**, y el despachador/outbox/interruptor global no cambian.

## Extensión compatible de entrada /1

`shadowMarketingPauseObservationV1` es una entrada opcional booleana estricta del núcleo. Ausente o false conserva exactamente la semántica histórica. La emite exclusivamente el servidor H9 para `mode=shadow` activo, canal `whatsapp_template`, Gate cerrado y lectura legible del freno. Una tabla/lectura ausente o ilegible sigue negando; nunca se transforma el fallo cerrado de `OperationalBrakes` en permiso.

Con esa marca true y esas condiciones, solamente `marketing_agent_paused` se registra como aviso. No es una adición incondicional al fixture histórico de `SHADOW_WARNINGS`. Una marca true en LIVE/off, canal asistido o Gate abierto no levanta la negativa. No afecta la voz.

Conservan su precedencia y negativa: maestra/off, frenos propios global/canal/estrategia, `ultron_abort_latch`, supresión, control humano, C9/consentimiento y bajas, identidad, calendario, publicación/plantilla y el resto de N1–N7. Una parada de emergencia H9 continúa deteniendo también la sombra. Ninguna marca de observación abre proveedores ni reserva dinero.

La entrada completa se guarda en la traza. Las decisiones antiguas sin la opción reproducen su deny original; las nuevas reproducen su aviso. No se altera el número global de `ConditionEvaluator`, las filas/hashes antiguos ni la versión congelada. Comprobar replay del servicio en READ ONLY, sin ejecutar el comando que crea una pasada.

## Validación y observación posterior

Pruebas: matriz núcleo de alcance/precedencia/marca ilegible; integración con tres personas sintéticas, pausa General conservada, Gate/canales apagados, tres trabajos shadow/simulated con reserva cero, despacho simulado sin HTTP, idempotencia y replay anterior/nuevo; regresiones de parada y separación shadow/live. Las pruebas PostgreSQL usan únicamente una base QA local aislada.

En producción se conserva la pausa, configuración, T0, v1, consentimientos y auditoría; se deja actuar al programador existente. No se adelantan relojes, se editan inscripciones ni se fuerza un barrido. El flujo normal puede incrementar los toques **shadow** al simular: no consume LIVE. Registrar los tres trabajos y sus resultados `not_attempted/source=simulated`, reservas cero y cero mensajes reales, con las decisiones anteriores intactas y reproducibles.

**P9-11-A §3 exige nueva simulación, revisión y ventana posterior a un cambio material de política.** Esta extensión cambia la evaluación N2 en sombra; la lectura conservadora no concede automáticamente una excepción por llamarla observacional. Mantener el T0 histórico del 10/12/2026 15:40:06 UTC y registrar separadamente `shadow_fix_observation_started_at` con la primera ejecución positiva real de la corrección, commit y evidencia, más24h. No modificar v1 ni retrofechar el inicio.

Aceptar solamente evidencia adicional sin esa ventana necesitaría una aclaración/enmienda formal, justificada y aprobada; no consta concedida por la autorización de implementar. El canario real, cuando se autorice y cumpla los demás requisitos, mantiene otras24h desde su primera confirmación auténtica Meta. Esta corrección no acredita fondos ni elimina restricciones de Meta y no resuelve la pausa intencional para LIVE.
