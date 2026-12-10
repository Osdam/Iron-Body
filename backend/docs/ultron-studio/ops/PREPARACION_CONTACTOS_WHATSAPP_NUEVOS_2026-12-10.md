# Alta y vínculo WhatsApp con C9 — candidato local, 2026-12-10

Base: 9922001. Preparación para revisión, sin autorización implícita de despliegue ni envíos. No cambia v1, su publicación, T0 ni OutreachSendGate.

## Dos banderas distintas

- OUTREACH_WHATSAPP_CONTACT_PREPARATION_ENABLED=false: habilita únicamente el alta/vínculo explícito y el reconocimiento de respuestas auténticas de esos contactos. Su activación aprobada es necesaria antes de registrar contactos nuevos, incluso en sombra.
- OUTREACH_WHATSAPP_VERIFIED_DESTINATIONS_ENABLED=false: controla si el adaptador de elegibilidad H9 admite un destino pendiente de conversación con la prueba nueva. Permanece separado de la preparación y exige el perfil C9 estricto.
- OutreachSendGate permanece false. Preparación y reconocimiento no abren ninguna puerta de envío.

El reconocimiento de identidad conserva una referencia histórica al consentimiento que existía al preparar. Una BAJA o retirada posterior no borra esa identidad ni genera otro contacto; gana como negativa para todo envío futuro. Ningún alta, vínculo, ACK ni webhook concede o confirma C9.

## API del CRM

GET /api/admin/commercial-automation/whatsapp-destinations/preparation?memberId=N

memberId significa members.id. La API C9 anterior conserva personId=users.id; su DTO añade person.canonicalMemberId, nullable y resuelto por el servidor. El cliente nuevo usa exclusivamente ese campo para abrir la preparación, sin adivinar correspondencias y sin fallback a person.id. Un servidor antiguo sin campo conserva C9 pero no ofrece esta preparación.

La respuesta GET contiene can.prepare, member (ID canónico, etiqueta, teléfono enmascarado y phoneRef), consent (estado y confirmed), destination, existingContacts, canCreate y blockers. can.prepare expresa capacidad del actor; los bloqueantes y el permiso C9 real determinan si se puede completar. Un entrenador solo puede consultar a socios dentro de TrainerMemberScope. El token compartido no accede.

POST a la misma ruta:

- memberId, mode=create|reuse, leadId exclusivamente para reuse.
- phoneRef actual recibido de GET y clientRequestId UUID estable por intento.
- authorizationReference, evidence de comprobación real sin datos de contacto.
- identityAttested=true y numberOwnershipAttested=true.

No admite wa_id, meta_user_id, consentimiento legado ni identidades del proveedor proporcionadas por el navegador. La respuesta es 201 al crear la preparación y 200 al repetir exactamente la misma: prepared y replayed en el nivel superior.

La escritura exige cuenta activa, persona vinculada y verificada, consents_confirm y person_bindings_manage existentes, además de poder ver socios y Marketing. No se conceden nuevas llaves a #26.

## Requisitos de registro

El servidor verifica C9 directamente en el libro canónico: grant confirmado para la finalidad comercial, número actual y ausencia de retiradas o negativas propias o por número. No exige C9.effective, que depende de la identidad WhatsApp todavía ausente. Sin texto comercial configurado aprobado no permite escribir. El candidato no configura ni aprueba el texto .2.

La persona debe ser adulta activa con fecha válida y número comprobado. El teléfono compartido con otra persona, las correspondencias ambiguas, las negativas y un contacto ya perteneciente a otra ficha bloquean. Un contacto existente se elige por ID explícito; la coincidencia telefónica solo presenta candidatos, nunca vincula automáticamente.

El modo create solo opera si no hay un contacto WhatsApp existente que deba revisarse. Crea un contacto comercial auténtico con source=outreach_verified, member_id explícito, meta_user_id=NULL y consentimiento legado unknown. first_message_at y last_message_at quedan NULL. No crea mensajes ni conversaciones ni pagos.

El modo reuse conserva fechas, mensajes, número y consentimiento legado del contacto. Solo añade member_id si estaba vacío; no reasigna una asociación existente, tampoco silenciosamente entre fichas del mismo grupo canónico.

## Transacción, prueba y concurrencia

La preparación serializa por phoneRef en PostgreSQL y bloquea socio y contacto antes de insertar el destino. Almacena preparation_mode=member_first_contact, consent_uuid del grant real histórico y preparation_request_hash. El hash vincula el intento al actor y a su contenido. UUID repetido con otro contenido produce 409; el índice único revierte la operación perdedora sin dejar otro lead.

El alta/vínculo, destino y AuditTrail se confirman juntos. Un fallo de auditoría revierte los tres. La nueva migración añade columnas nullable sin modificar datos existentes y rechaza borrar una prueba poblada en down.

Se vuelve a leer C9 antes de registrar la auditoría para detectar retiradas ya visibles. Esto no promete serialización con una retirada que confirme después de esa última lectura: la retirada se conserva y las guardas completas de envío vuelven a evaluar C9. Un contacto preparado nunca equivale a un permiso de envío.

El selector mantiene el criterio numérico legado para filas anteriores. Un pendiente nuevo exige la prueba histórica comercial correcta, hash y actor. Un identificador opaco solo se reconoce mediante el libro cifrado de observaciones auténticas del proveedor; no se normaliza como teléfono. Una aceptación Meta con identidad pendiente o no verificable suspende la elegibilidad, incluso si ya existe otro identificador conocido, hasta conciliarla. Se conserva el mensaje aceptado y su ID: reparar nunca repite el POST. Esta cuarentena de elegibilidad no bloquea la recepción de BAJAs auténticas de identidades conocidas.

## Verificación y límites

Evidencia local en _checkpoints/campanas-contactos-nuevos-20261210: API/compatibilidad C9, destinos, transporte falso, webhooks firmados sintéticos y carreras PostgreSQL con dos procesos. Los datos de prueba y las pruebas de consentimiento de fixtures no se atribuyen a personas reales.

El primer contacto se envía al número confirmado usando una plantilla oficial cuando se aprueben los envíos. El identificador del proveedor se guarda únicamente desde un ACK o evento firmado real, mediante el componente de identidad observado; no se inventa a partir del teléfono. Sin correspondencia inequívoca se conserva el evento para revisión.

El comportamiento legado de mensajes ajenos a destinos H9 identificables conserva su alcance; no se atribuye un remitente opaco desconocido a un socio por heurística.

## Reversión segura

Antes de uso real: revisar código, resultados, migraciones y privilegios del rol de aplicación, respaldo, compatibilidad y aprobaciones correspondientes. Las tres autorizaciones —preparar contactos, admitirlos en elegibilidad y enviar— son decisiones separadas.

Después de registrar contactos pendientes con meta_user_id=NULL no se debe restaurar una versión antigua sin el reconocimiento/cuarentena H9: podría volver a crear un lead duplicado ante la primera respuesta. El retroceso seguro cierra envíos/elegibilidad/preparación y conserva la lectura de identidad o cuarentena de registros existentes. La restauración completa del código anterior requiere demostrar ausencia de contactos pendientes o una compatibilidad revisada. Nunca borrar el registro, la prueba C9, los aliases ni la auditoría para facilitar la reversión.
