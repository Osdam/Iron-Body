# Destinos WhatsApp verificados — preparación local H9

Estado: código local sujeto a revisión y aprobación antes de desplegar o habilitar. Base: commit 40dbd1d7. No se modifican la estrategia v1, su cadena ni T0. No se abren envíos.

## Alcance

La corrección permite reconocer un contacto comercial WhatsApp auténtico, existente y vinculado explícitamente a su socio, aunque todavía no tenga un hilo. Se conserva un registro H9 auditable separado de C9. El lector no crea conversaciones, mensajes, consentimientos, socios ni contactos.

El perfil nace cerrado: `OUTREACH_WHATSAPP_VERIFIED_DESTINATIONS_ENABLED=false`. Solo funciona también con C9 comercial estricta habilitada. La constante OutreachSendGate continúa false y no existe un setter, bandera adicional ni endpoint para abrirla.

No incluye alta automática de leads ni cambios al enrutamiento de Meta, General o Sofía Voice. Un destino sin `meta_user_id` WhatsApp auténtico previamente conocido queda bloqueado. No se infiere ese identificador del teléfono. Los socios sin contacto auténtico conocido requieren una integración posterior y siguen bloqueados.

## Registro explícito

La migración aditiva crea `outreach_whatsapp_destinations` vacía, con unicidad de socio, lead, phone_ref y client_request_id. No modifica filas existentes. No se publica API ni pantalla nueva en esta preparación.

`OutreachWhatsappDestinations::verify(Request, array)` exige:

- Cuenta activa autenticada con consents_confirm y ultron.person_bindings_manage, vinculada a una persona verificada.
- IDs concretos de socio y lead, vínculo member_id ya confirmado/auditado, persona adulta activa con fecha válida.
- Número actual coincidente entre socio, lead y phone_ref previsto; identificador WhatsApp auténtico conocido y coincidente.
- Tres afirmaciones humanas explícitas: identidad, titularidad del número y autenticidad del identificador de proveedor.
- UUID idempotente, referencia de autorización y evidencia de comprobación real, sin documentos/teléfonos/correos en el texto.
- Ausencia de ambigüedad con otras personas/contactos. No deduce vínculos por coincidencia de teléfono.
- Transacción y bloqueo de las filas de socio y lead. El registro y AuditTrail se confirman juntos o se revierten juntos.

Registrar el destino no concede C9. Revocarlo conserva la fila y registra la auditoría. Un destino revocado, desvinculado, con número/canal/identificador cambiado no se sustituye silenciosamente por otro lead o hilo del sujeto. Un único selector decide identidad, destinatario, phone_ref y destino C9.

## Primer envío y reintentos

Solo H9 comercial bajo el nuevo perfil acepta C9 confirmada vigente para el destino actual como autoridad suficiente cuando el permiso legado esté ausente, pending o unknown reconocido. No escribe granted legado. Denegación, datos ilegibles, no contactar y bajas propias o de contactos hermanos siguen bloqueando.

Antes de crear un hilo y antes del primer outbox se revalidan puerta, modo, trabajo real, versión/cadena, canario, plantilla interna y aprobación Meta/hash, edad conocida adulta, C9/número, contexto, horario, frenos, presupuesto y frecuencia N1. N1 excluye únicamente la reserva del trabajo y el ID de su propio mensaje si ya fue registrado; los demás contactos siguen contando.

El primer hilo y el saliente se insertan juntos bajo bloqueo del lead. La red se llama después de confirmar esa transacción. No se inventa last_inbound_at ni un mensaje entrante ni first_response_at; el hilo nuevo queda con ai_enabled=false. MetaLeadService::ensureConversation coordina el mismo bloqueo únicamente para un destino H9 explícito bajo el perfil habilitado; los demás casos mantienen su ruta.

El mensaje conserva correlación, idempotencia por trabajo y outbox existentes. Cada reintento revalida C9 y las guardas vigentes. Un ID Meta ya aceptado no se vuelve a entregar. Los dobles de puerta usados en pruebas son dependencias privadas del proceso de prueba y nunca configuran producción.

## Evidencia

- 32 pruebas nuevas focalizadas / 215 aserciones verdes: 19 de entrega y 13 adversariales. Selección afectada completa: 134 casos / 3891 aserciones, cero fallos y dos omisiones de esquema exclusivas de PostgreSQL; las 11 pruebas estrictas de reintentos se ejecutan con DI y transporte falso, sin abrir la constante.
- PostgreSQL local real: cuatro casos del registro (tres carreras de dos procesos y reversión atómica de auditoría) y dos carreras adicionales de `MetaLeadService::ensureConversation` con commit y rollback, todos PASS, sin HTTP. Se observaron bloqueos reales entre procesos. Esto prueba dos llamadas reales al servicio compartido, no un E2E H9 contra webhook en PostgreSQL. El flujo H9 positivo se acredita por separado en SQLite con Graph falso.
- Evidencia: `_checkpoints/campanas-preparacion-canal-20261210/destinos-afectados-junit.xml`, `INFORME_REGISTRY_PG_LOCAL.md` y resultados `registry-pg-local-20261210T171231Z.Oe9v5F/resultado.json` y `registry-pg-local-20261210T171437Z.u5aFxQ/resultado.json`.
- Entrega positiva real de la aplicación contra Graph falso; puerta de código original false.
- Rechazos con puerta cerrada y sombra sin crear filas; negativas, C9 ausente/revocada, cambio de número/canal/identificador, ambigüedad, edad desconocida, canario, Meta, horario, frenos, presupuesto y frecuencia.
- Fallo de inserción del mensaje revierte también el hilo. Retirada C9 al registrar el saliente impide el primer contacto de red y conserva el intento cancelado auditable.
- Reintento 429, aceptación, repetición idempotente, revocación posterior y aislamiento de escrituras.

No se atribuyen estas pruebas sintéticas al periodo histórico de sombra, a consentimientos reales ni a canarios reales. El T0 histórico se conserva. La ampliación del adaptador se acepta y observa de forma explícita cuando se apruebe su futura habilitación.

## Reversión y pendientes

Primero deshabilitar el perfil y los envíos conforme al procedimiento operativo. Revertir código/configuración conserva el registro y auditoría. La migración down rechaza una tabla poblada: no se borra historia para deshacer código.

Antes de cualquier despliegue futuro: aprobación de esta corrección, revisión independiente y resultados PostgreSQL, respaldo y permisos de la nueva tabla comprobados con el rol real de aplicación, migración aditiva antes del código, bandera cerrada, control de invariantes v1/T0/General/Sofía y verificación posterior de cero envíos.

Habilitar contactos reales requiere por separado la correspondencia humana de cada par, C9 real verificable y confirmada, autorización independiente del canario, plantilla y Meta vigentes, observación válida y autorización de envío. Este commit no satisface ni inventa esas autorizaciones.
