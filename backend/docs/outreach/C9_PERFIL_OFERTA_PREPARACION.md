# C9: perfil separado para la oferta TOTAL ACCESS

Estado: implementación **local, inactiva y no desplegada**. No aprueba textos, ofertas, destinatarios ni mensajes. No modifica C9 `c9-wa-comercial/2026-12-10.2`, su hash, las autorizaciones históricas, estrategia v1 o T0.

## Alcance y valores por defecto

`OUTREACH_CONSENT_PROFILES_ENABLED=false`; texto y versión del perfil `total_access_offer` ausentes, registro de estrategias vacío. Se conserva el texto comercial vigente. El código no contiene el borrador jurídico como texto activo ni crea consentimientos.

La finalidad comercial C9 .2 es estrecha: vencimiento/renovación, no otras campañas. El nuevo permiso tiene perfil independiente y utiliza las columnas inmutables `legal_version`, `legal_hash`, evidencia y resolución existentes. Su versión debe empezar por `c9-wa-total-access/`; copiar el texto .2 en el perfil nuevo se rechaza. No se cambian tablas ni datos históricos.

## Registro y confirmación desde el CRM/API

El endpoint existente `GET /api/admin/commercial-automation/consents?personType=member&personId=...` conserva su respuesta anterior con la bandera OFF. Cuando se habilite legítimamente añadirá:

- `data.legalProfiles.total_access_offer.purpose`: `commercial`.
- `legal`: `{version,text,hash}` propios o `null` si no están configurados.
- `confirmedForCurrentPhone`: confirmación del perfil para el número de hoy; no representa elegibilidad de envío.
- `doesNotEstablishSendingEligibility: true`.
- `pending`: solicitudes de ese perfil, con `legalProfile`, `ownRequest` y `superseded` además del DTO existente.

El selector del CRM no debe aparecer si falta ese perfil, y no permite registrar si `legal` es null. Nunca toma el texto .2 como sustituto. Los pendientes de oferta quedan separados de `purposes.commercial.pending`; su historial identifica el perfil.

`POST .../consents` usa los campos actuales y añade `legalProfile: "total_access_offer"`; `purpose` continúa siendo `commercial`. `legalVersion` y `legalHash` deben ser los de ese perfil, junto con la evidencia auténtica y el mismo identificador idempotente por operación. No registrar la oferta con el selector comercial de vencimiento.

La confirmación sigue en `POST .../consents/{uuid}/confirm`, con `clientRequestId` y otra cuenta. El servidor infiere el perfil de la versión inmutable de la solicitud; no acepta un perfil alternativo en metadata para elevar permisos. El texto debe seguir siendo el mismo, el número actual debe coincidir y no puede haber una baja posterior a la solicitud. Un 409 `consent_legal_text_changed` de oferta incluye `legalProfile` explícito y el texto propio; el CRM debe cerrar/releer ante un error sin ese marcador y no sustituirlo por C9 .2.

Rechazar y retirar continúan disponibles sin texto legal ni bandera ON. La baja mantiene finalidad comercial global; no se convierte en una retirada estrecha que deje enviar la otra campaña.

## Vinculación confiable de estrategias y ejecución

El registro servidor `outreach_consents.profiles.total_access_offer.strategies` exige una entrada aprobada por **UUID de estrategia, UUID de versión y hash de contenido exactos**, con `profile=total_access_offer`. Está vacío hasta que existan identificadores auténticos y aprobación. No se identifica por título, objetivo, teléfono, contenido del mensaje ni metadata del cliente. Este registro es configuración privada del servidor y debe formar parte del paquete de aprobación de esa versión y de su despliegue; no se acepta como JSON o metadata enviados por el cliente. No cambia los bytes ni el hash de la estrategia histórica.

La estrategia de vencimiento existente tiene UUID/version/hash fijos en `OfferConsentAuthorization`; ninguna entrada del registro puede reasignarla al perfil de oferta. Cuando el sistema gestiona alcances, una estrategia desconocida deniega. Un perfil de oferta OFF tampoco autoriza trabajos previamente vinculados.

La presencia persistente en el libro de una aceptación del aviso estrecho (versión .2 **o** su hash conocido), o de una versión del perfil oferta, conserva su alcance aunque se quite o cambie el texto global, se apague el perfil o se vacíe el registro. No vuelve a ser un `granted` genérico. Otros contratos históricos ajenos, sin esos alcances ni perfiles activos, conservan su conducta anterior.

`OfferConsentAuthorization` sólo consulta datos. Los mismos controles se aplican en `LadderInputBuilder` (planificación y despacho), `WhatsappTemplateChannel`, `WhatsappC9Authorization` y `WhatsappRetrySafety` (outbox/primer intento/reintentos). El permiso debe estar confirmado para el perfil/version/hash y número actuales. Se reevalúan identidad y claves de la misma persona; una coincidencia telefónica no crea identidad.

El lector de C9 excluye las concesiones de oferta del booleano comercial legado incluso con el perfil OFF. Las bajas de cualquier perfil se incluyen en cada lectura; la regla del número compartido también se evalúa por perfil, y reconsentir el otro perfil no levanta una baja para éste. Se conserva la posición de la petición original para no revivir una solicitud anterior a una retirada.

No se omiten horarios, mayoría de edad, bajas, Meta, plantilla, aprobación, presupuesto, idempotencia, frenos o Gate. El permiso canario 8dd está limitado a v1 y **no autoriza esta nueva campaña con General pausado**. Un nuevo texto/perfil tampoco cambia esa restricción. Los replays históricos siguen leyendo sus entradas congeladas; el evaluador puro no cambia.

## Aprobaciones y despliegue futuros

Antes de activar este perfil hacen falta condiciones completas de la oferta, revisión/aprobación del nuevo aviso y complemento, configuración oficial con textos exactos, vinculación de la estrategia auténtica aprobada, interfaz revisada y despliegue E.1 expresamente autorizado. Sólo después se pueden registrar aceptaciones reales y confirmaciones independientes. No convertir las aprobaciones empresariales en consentimientos individuales.

Los borradores de oferta/C9, revisión Meta y condiciones pendientes están en `_checkpoints/campanas-general-total-access-20261211/meta/`. Las pruebas de este parche usan identidades, textos, versiones y proveedores sintéticos y no son aprobaciones ni observaciones de producción. La revisión y QA finales documentan sus resultados por separado.
