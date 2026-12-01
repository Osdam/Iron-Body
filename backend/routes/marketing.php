<?php

use App\Http\Controllers\Api\Admin\IronGuardController;
use App\Http\Controllers\Api\Admin\MarketingAgentActionController;
use App\Http\Controllers\Api\Admin\MarketingAgentController;
use App\Http\Controllers\Api\Admin\MarketingAnalyticsController;
use App\Http\Controllers\Api\Admin\MarketingAppointmentController;
use App\Http\Controllers\Api\Admin\MarketingAttachmentController;
use App\Http\Controllers\Api\Admin\MarketingController;
use App\Http\Controllers\Api\Admin\MarketingInboxController;
use App\Http\Controllers\Api\Admin\MarketingPaymentClaimController;
use App\Http\Controllers\Api\Admin\MetaDashboardController;
use App\Http\Controllers\Api\Admin\SupervisionController;
use App\Http\Controllers\Api\Admin\UltronOperationsController;
use App\Http\Controllers\Api\Admin\WhatsappIntegrationController;
use App\Http\Controllers\Api\Internal\InternalMarketingController;
use App\Http\Controllers\Api\Internal\InternalMarketingKnowledgeController;
use App\Http\Controllers\Api\Internal\UltronController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas del Agente Comercial IA (módulo Mercadeo) — Fase 0/1
|--------------------------------------------------------------------------
| Archivo SEPARADO para no seguir inflando routes/api.php. Se monta con el
| grupo `api` (prefijo /api + middleware del grupo, incluido ProtectAdminPaths)
| desde bootstrap/app.php. NO cambia rutas existentes ni los webhooks públicos.
|
| - internal/marketing/*  → lo dispara n8n/el agente, firmado HMAC
|   (automation.internal). Seguro con META_ENABLED=false.
| - admin/marketing/*      → CRM Angular. Protegido por ProtectAdminPaths global
|   (igual que el resto de /api/admin/*).
*/

// ── Agente comercial — endpoints internos (n8n / agente), firmados HMAC ───────
/*
 * Cubo PROPIO, no el anónimo por IP.
 *
 * `throttle:120,1` construye su clave con el dominio y la IP, así que esta
 * puerta compartía cubo con la de automatización —todo n8n sale de la misma
 * IP—. Una avalancha de notificaciones vació el cubo y el asesor se encontró
 * un 429 al pedir su contexto: tres mensajes de WhatsApp sin respuesta.
 * {@see \App\Providers\AppServiceProvider::limitadoresInternos()}.
 */
Route::middleware(['automation.internal', 'throttle:internal-marketing-ai'])
    ->prefix('internal/marketing')
    ->group(function (): void {
        // Genera un link de pago Wompi para enviar por WhatsApp/Meta. El monto es
        // autoritativo del backend; generar el link NO activa membresía.
        Route::post('payment-links', [InternalMarketingController::class, 'paymentLinks']);

        // Flujo completo: genera el link y lo envía por WhatsApp (dry_run si META
        // está deshabilitado/sin credenciales). Nunca activa membresía.
        // (send-message vive en routes/api.php; aquí solo lo nuevo de Fase 1.5.)
        Route::post('payment-links/send', [InternalMarketingController::class, 'paymentLinksSend']);

        // Readiness de Meta/WhatsApp (sin secretos) para n8n/operación (Fase 1.6).
        Route::get('meta/doctor', [InternalMarketingController::class, 'metaDoctor']);

        // Cerebro comercial IA (Fase 2): clasifica intención y decide acciones.
        // auto_execute solo dispara acciones seguras (link en dry_run si Meta off).
        Route::post('ai/analyze-message', [InternalMarketingController::class, 'analyzeMessage']);

        // Readiness del cerebro IA (driver/OpenAI/responder efectivo) sin secretos.
        Route::get('ai/doctor', [InternalMarketingController::class, 'aiDoctor']);

        /*
         * ULTRON — las tres únicas puertas del asesor orquestado desde n8n.
         *
         * `decide` lee y no escribe; `check` SOLO lee: le dice a n8n si el
         * servidor aceptaría un borrador antes de enviarlo al revisor
         * («regenerar antes de sustituir», ola 4; ni cerrojo, ni escrituras, ni
         * red, y el commit no lee su resultado); `commit` es el único camino por
         * el que una propuesta de n8n puede llegar a ejecutarse y a salir por
         * WhatsApp.
         * ULTRON no cobra por su cuenta: pide la herramienta por `commit` y el
         * permiso lo decide Laravel (`SalesPaymentReadinessService`), que exige
         * Wompi productivo Y la bandera del negocio.
         *
         * OJO: el WORKFLOW de ULTRON solo usa estas tres puertas, pero el SECRETO
         * no distingue puertas. Quien tenga `automation.internal_secret` puede
         * llamar también a `payment-links` y a `payment-links/send` de aquí
         * arriba, que son anteriores (Fase 1.5). Durante un tiempo eso significó
         * acuñar un cobro real con la bandera del negocio apagada, porque esos
         * dos no la consultaban.
         *
         * Ya no: el permiso se exige en el EMBUDO
         * ({@see \App\Services\Marketing\WompiPaymentLinkService::generateForLead()}),
         * por el que pasan todos los caminos que pueden acuñar, así que apagar
         * `MARKETING_ULTRON_PAYMENT_LINKS_ENABLED` detiene el dinero POR
         * COMPLETO, no solo la herramienta de ULTRON. Lo fijan
         * {@see \Tests\Feature\Marketing\PaymentLinkHardGateTest} y
         * {@see \Tests\Feature\Marketing\InternalSecretAuthoritySurfaceTest}.
         */
        Route::post('ai/decide', [UltronController::class, 'decide']);
        // `ai/check` va en su propio grupo, justo debajo de este: el mismo secreto y el mismo prefijo, otro cubo (R-2).
        Route::post('ai/commit', [UltronController::class, 'commit']);
        // Por donde el workflow avisa de una averia. Alimenta IRON GUARD.
        Route::post('ai/ultron/incidents', [UltronController::class, 'incident']);

        // Base de conocimiento comercial (Fase 3.5). Solo interno (HMAC).
        Route::get('knowledge/doctor', [InternalMarketingKnowledgeController::class, 'doctor']);
        Route::get('knowledge', [InternalMarketingKnowledgeController::class, 'index']);
        Route::post('knowledge', [InternalMarketingKnowledgeController::class, 'upsert']);
    });

/*
 * LA COMPROBACIÓN DEL BORRADOR, EN SU PROPIO CUBO (R-2 de seguridad; Enmienda
 * A4-6 del contrato H5). La misma puerta que el grupo de arriba (el secreto
 * interno) y el mismo prefijo; lo único que cambia es el limitador. Un turno
 * del Studio hace hasta dos comprobaciones y, en el cubo del asesor, dejaban
 * sin cupo al `commit` del mismo turno. Un 429 aquí no deja a nadie sin
 * respuesta: n8n trata todo lo que no sea un 200 bien formado como «no
 * reescribir». {@see \App\Providers\AppServiceProvider::limitadoresInternos()}.
 */
Route::middleware(['automation.internal', 'throttle:internal-marketing-ai-check'])
    ->prefix('internal/marketing')
    ->group(function (): void {
        Route::post('ai/check', [UltronController::class, 'check']);
    });

// ── Agente comercial — endpoint admin (CRM): generar link desde el panel ──────
// Protegido por ProtectAdminPaths (blindaje global de /api/admin/*). No envía el
// mensaje automáticamente: solo devuelve el link para que un humano lo comparta.
Route::post('admin/marketing/leads/{lead}/payment-link', [MarketingController::class, 'paymentLink'])
    ->where('lead', '[0-9]+');

// ── Conexión de WhatsApp Business (Embedded Signup de Meta) ───────────────────
// Configuración → Integraciones → WhatsApp Business. Vive en este fichero y no
// en api.php porque es el mismo canal que todo lo de abajo: el WABA, el número y
// el token que usa el Inbox salen justo de aquí, y tenerlos en dos ficheros
// distintos garantiza que un día se cambie uno y se olvide el otro.
//
// Protegido por el blindaje global de /api/admin/* (ProtectAdminPaths), que deja
// el Admin resuelto en `auth_admin`; encima, el controlador exige sesión REAL y
// rol pleno para conectar o desconectar.
//
// Throttle bajo y separado: son acciones humanas de una vez al año, no tráfico.
// Un bucle contra `callback` sería un bucle contra el canje de códigos de Meta.
Route::middleware('throttle:30,1')
    ->prefix('admin/integrations/whatsapp')
    ->group(function (): void {
        Route::get('/', [WhatsappIntegrationController::class, 'status']);
        Route::post('start', [WhatsappIntegrationController::class, 'start']);
        Route::post('callback', [WhatsappIntegrationController::class, 'callback']);
        Route::post('disconnect', [WhatsappIntegrationController::class, 'disconnect']);
        Route::post('refresh', [WhatsappIntegrationController::class, 'refresh']);
    });

// ── Inbox CRM de WhatsApp (Fase 2A) ───────────────────────────────────────────
// Bandeja para operar WhatsApp Cloud API desde el CRM. Protegido por el blindaje
// global de /api/admin/* (ProtectAdminPaths reutiliza EnsureAdminAuth::challenge,
// que deja el admin en `auth_admin`). Throttle adicional al grupo `api`.
Route::middleware('throttle:120,1')
    ->prefix('admin/marketing/inbox')
    ->where(['id' => '[0-9]+'])
    ->group(function (): void {
        Route::get('conversations', [MarketingInboxController::class, 'index']);
        Route::get('metrics', [MarketingInboxController::class, 'metrics']);
        Route::get('capabilities', [MarketingInboxController::class, 'capabilities']);
        // Catalogo de etiquetas para autocompletar y filtrar en el inbox.
        Route::get('tags', [MarketingInboxController::class, 'tagCatalog']);
        Route::get('conversations/{id}', [MarketingInboxController::class, 'show']);
        // Panel derecho del Inbox V2: contexto agregado y de SOLO LECTURA.
        Route::get('conversations/{id}/context', [MarketingInboxController::class, 'context']);
        // Historial paginado por cursor (hacia atras).
        Route::get('conversations/{id}/messages', [MarketingInboxController::class, 'messages']);

        // Envío manual (throttle más estricto para frenar spam de salida).
        Route::post('conversations/{id}/messages', [MarketingInboxController::class, 'sendMessage'])
            ->middleware('throttle:30,1');

        Route::post('conversations/{id}/takeover', [MarketingInboxController::class, 'takeover']);
        Route::post('conversations/{id}/release', [MarketingInboxController::class, 'release']);
        // Cierra la petición de humano y devuelve el lead al agente, haya habido
        // takeover o no. Es la salida que faltaba para un lead escalado y nunca
        // atendido, que si no seguía autorizando la derivación para siempre.
        Route::post('conversations/{id}/release-to-ai', [MarketingInboxController::class, 'releaseToAi']);
        Route::post('conversations/{id}/assign', [MarketingInboxController::class, 'assign']);
        Route::post('conversations/{id}/notes', [MarketingInboxController::class, 'addNote']);
        Route::post('conversations/{id}/tags', [MarketingInboxController::class, 'tags']);
        Route::patch('conversations/{id}/status', [MarketingInboxController::class, 'status']);
        Route::post('conversations/{id}/staff-review/resolve', [MarketingInboxController::class, 'resolveStaffReview']);

        // Cierre de la revisión 'payment_claim_candidate': un pago aprobado del
        // link de WhatsApp que se quedó sin socio y que alguien del equipo
        // enlaza (o descarta) a mano. Viven DENTRO de este grupo, y no en un
        // prefijo propio, porque son exactamente la misma decisión que
        // staff-review/resolve y deben exigir la misma sesión, el mismo
        // blindaje de /api/admin/* y la misma capacidad del Inbox.
        Route::post('payment-claims/{transaction}/accept', [MarketingPaymentClaimController::class, 'accept'])
            ->whereNumber('transaction');
        Route::post('payment-claims/{transaction}/reject', [MarketingPaymentClaimController::class, 'reject'])
            ->whereNumber('transaction');

        // Citas de la conversación (panel "Citas del lead" del Inbox).
        Route::get('conversations/{id}/appointments', [MarketingAppointmentController::class, 'forConversation']);

        // Acciones del agente para la conversación (panel "Acciones sugeridas").
        Route::get('conversations/{id}/agent-actions', [MarketingAgentActionController::class, 'forConversation']);
        Route::post('conversations/{id}/agent-actions/recommend', [MarketingAgentActionController::class, 'recommendForConversation']);

        // Paso 1 de los adjuntos: pedir una URL firmada de vida corta. Exige
        // sesión de administrador y permiso de Inbox como cualquier otra acción.
        Route::get('attachments/{id}/link', [MarketingAttachmentController::class, 'link']);

        // Subida de un archivo para adjuntar a una respuesta. Throttle propio y
        // más estrecho que el del grupo: cada petición mueve megabytes y escribe
        // en disco, así que no puede compartir cupo con las lecturas del inbox.
        Route::post('attachments', [MarketingInboxController::class, 'uploadAttachment'])
            ->middleware('throttle:40,1');
    });

// ── Analitica comercial de pautas (D.2.4) ─────────────────────────────────────
// SOLO LECTURA y detras del blindaje global de /api/admin/*. Endpoints
// pequeños a proposito: uno gigante obligaria a calcularlo todo aunque la
// pantalla enseñe solo el resumen, y cuando fuera lento nadie sabria que parte
// lo es. Exigen permiso de METRICAS, no el de atender: ver la facturacion por
// campaña y contestar conversaciones son cosas distintas.
Route::middleware('throttle:60,1')
    ->prefix('admin/marketing/analytics')
    ->group(function (): void {
        Route::get('summary', [MarketingAnalyticsController::class, 'summary']);
        Route::get('funnel', [MarketingAnalyticsController::class, 'funnel']);
        Route::get('quality', [MarketingAnalyticsController::class, 'quality']);
        Route::get('insights', [MarketingAnalyticsController::class, 'insights']);
        Route::get('campaigns/{campaign}', [MarketingAnalyticsController::class, 'campaign'])
            ->where('campaign', '.*');
        Route::get('breakdown/{dimension}', [MarketingAnalyticsController::class, 'breakdown']);
    });

// ── Panel «Mercadeo digital (Meta)»: gasto real, atribución y conversiones ───
// Mismo blindaje y mismo permiso que admin/marketing/overview, que no se toca:
// el grupo `api` (ProtectAdminPaths + EnforceAdminAuthorization) y
// `marketing.view` vía AuthorizationMap. Las lecturas recalculan el periodo
// entero y llevan el mismo límite que la analítica (60/min por IP), con cubo
// PROPIO: sin prefijo, todos los `throttle:N,1` comparten un solo contador por
// IP. Pedir una sincronización escribe (`marketing.manage`) y su límite va en
// el controlador, por administrador y después de autenticar: un throttle de
// ruta corre antes de la sesión y lo gastarían las peticiones anónimas.
Route::prefix('admin/marketing/meta-dashboard')
    ->group(function (): void {
        Route::middleware('throttle:60,1,meta-dashboard')->group(function (): void {
            Route::get('/', [MetaDashboardController::class, 'show']);
            Route::get('campaigns', [MetaDashboardController::class, 'campaigns']);
            Route::get('leads', [MetaDashboardController::class, 'leads']);
        });
        Route::post('sync', [MetaDashboardController::class, 'sync']);
    });

// ── Centro de supervision del agente (Fase E) ─────────────────────────────────
// SOLO LECTURA salvo la decision sobre una aprobacion. Los permisos NO son uno
// solo: ver la pantalla lo puede cualquiera con acceso al inbox -es desde donde
// se trabaja-, pero autorizar un reembolso exige vision completa. Devolver
// dinero no es una tarea de atencion al cliente.
Route::middleware('throttle:120,1')
    ->prefix('admin/marketing/supervision')
    ->where(['id' => '[0-9]+'])
    ->group(function (): void {
        Route::get('state', [SupervisionController::class, 'state']);
        Route::get('capabilities', [SupervisionController::class, 'capabilities']);
        Route::get('activity', [SupervisionController::class, 'activity']);
        Route::get('decisions', [SupervisionController::class, 'decisions']);
        Route::get('opportunities', [SupervisionController::class, 'opportunities']);
        Route::get('revenue', [SupervisionController::class, 'revenue']);
        Route::get('approvals', [SupervisionController::class, 'approvals']);

        // La unica escritura de la fase, y la mas delicada. Throttle propio:
        // pulsar aprobar en bucle no puede convertirse en una via para forzar
        // una carrera.
        Route::post('approvals/{id}/decide', [SupervisionController::class, 'decide'])
            ->middleware('throttle:30,1');

        // E.8 y E.9: dos bandejas distintas a proposito. Los incidentes son
        // averias tecnicas y exigen vision completa; las alertas comerciales son
        // personas esperando y las ve cualquiera que atienda.
        Route::get('incidents', [SupervisionController::class, 'incidents']);
        Route::get('alerts', [SupervisionController::class, 'alerts']);
        Route::post('alerts/{id}/decide', [SupervisionController::class, 'decideAlert'])
            ->middleware('throttle:30,1');
    });

// ── Paso 2 de los adjuntos: el binario ────────────────────────────────────────
// FUERA de /api/admin/* a propósito: la firma temporal ES la autorización, y así
// el navegador puede pedirla desde un <img> o un <audio> sin cabeceras. La URL
// solo se obtiene con sesión válida (paso 1) y caduca sola en minutos, de modo
// que copiarla fuera del CRM no da acceso duradero a nada.
Route::middleware(['signed', 'throttle:120,1'])
    ->get('marketing/attachments/{id}/download', [MarketingAttachmentController::class, 'download'])
    ->where('id', '[0-9]+')
    ->name('marketing.attachment.download');

// ── Acciones CRM del agente comercial (Fase 4C) ───────────────────────────────
// Human-in-the-loop: recomendar / aprobar / rechazar / ejecutar / cancelar.
// Misma protección global de /api/admin/* + autorización fina por rol/estado.
Route::middleware('throttle:120,1')
    ->prefix('admin/marketing/agent-actions')
    ->where(['id' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/', [MarketingAgentActionController::class, 'index']);
        Route::get('capabilities', [MarketingAgentActionController::class, 'capabilities']);
        Route::post('recommend', [MarketingAgentActionController::class, 'recommend']);
        Route::get('{id}', [MarketingAgentActionController::class, 'show']);
        Route::post('{id}/approve', [MarketingAgentActionController::class, 'approve']);
        Route::post('{id}/reject', [MarketingAgentActionController::class, 'reject']);
        Route::post('{id}/execute', [MarketingAgentActionController::class, 'execute']);
        Route::post('{id}/cancel', [MarketingAgentActionController::class, 'cancel']);
    });

// ── Agenda comercial / citas para leads (Fase 4B) ─────────────────────────────
// Misma protección global de /api/admin/*. Autorización fina por rol/estado +
// ownership en MarketingAppointmentAuthorizationService.
//
// El canal SSE va sin throttle, como los demás canales del CRM: reconecta solo
// cada ~25 s por pestaña. El resto, con un limitador con nombre por credencial
// del admin (AppServiceProvider): el anónimo `throttle:120,1` tiene la IP como
// clave, y las relecturas de la agenda gastaban el cubo que comparte toda la
// oficina, login incluido.
Route::get('admin/marketing/appointments/stream', [MarketingAppointmentController::class, 'stream']);
Route::middleware('throttle:marketing-agenda')
    ->prefix('admin/marketing/appointments')
    ->where(['id' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/', [MarketingAppointmentController::class, 'index']);
        Route::post('/', [MarketingAppointmentController::class, 'store']);
        Route::get('capabilities', [MarketingAppointmentController::class, 'capabilities']);
        Route::get('{id}', [MarketingAppointmentController::class, 'show']);
        Route::patch('{id}', [MarketingAppointmentController::class, 'update']);
        Route::post('{id}/confirm', [MarketingAppointmentController::class, 'confirm']);
        Route::post('{id}/complete', [MarketingAppointmentController::class, 'complete']);
        Route::post('{id}/cancel', [MarketingAppointmentController::class, 'cancel']);
        Route::post('{id}/reschedule', [MarketingAppointmentController::class, 'reschedule']);
    });

// ── El agente IA: activo o en pausa ──────────────────────────────────────────
// Fuente de verdad en la base (MarketingAgentSwitch). Leer y escuchar piden
// marketing.view; cambiarlo, marketing.agent.manage (ver AuthorizationMap).
// Fuera del limitador anónimo `throttle:N,1`, cuya clave es la IP y comparte
// cubo con todo lo que sale de la misma red (el login incluido): limitadores
// con nombre por credencial del admin (AppServiceProvider::limitadorDelAgente).
// El stream va sin throttle, como los demás canales SSE del CRM: reconecta solo
// cada ~25 s y no puede gastar el cubo de nadie.
Route::get('admin/marketing/agent', [MarketingAgentController::class, 'show'])
    ->middleware('throttle:marketing-agent-read');
Route::put('admin/marketing/agent', [MarketingAgentController::class, 'update'])
    ->middleware('throttle:marketing-agent-write');
Route::get('admin/marketing/agent/stream', [MarketingAgentController::class, 'stream']);

// ── ULTRON: el Centro de Operaciones (contrato 01-12-2026, §6) ───────────────
// Modo, plazas canarias, freno, aprobaciones a cuatro ojos, lista previa del
// General e historial. Cada ruta tiene su llave `ultron.*` en AuthorizationMap
// (solo Super Admin por defecto; el token compartido, ninguna) y el controlador
// exige además una PERSONA. Limitadores con nombre por credencial, registrados
// por el propio controlador (UltronOperationsController::middleware()).
Route::prefix('admin/ultron/operations')
    ->group(function (): void {
        Route::get('/', [UltronOperationsController::class, 'show']);
        Route::get('slots', [UltronOperationsController::class, 'slots']);
        Route::get('candidates', [UltronOperationsController::class, 'candidates']);
        Route::post('slots', [UltronOperationsController::class, 'assign']);
        Route::post('slots/{uuid}/release', [UltronOperationsController::class, 'release']);
        Route::post('slots/{uuid}/pin', [UltronOperationsController::class, 'pin']);
        Route::post('slots/{uuid}/unpin', [UltronOperationsController::class, 'unpin']);
        Route::post('slots/{uuid}/suspend', [UltronOperationsController::class, 'suspend']);
        Route::post('slots/{uuid}/resume', [UltronOperationsController::class, 'resume']);
        Route::post('slots/{uuid}/handoff', [UltronOperationsController::class, 'handoff']);
        Route::put('settings', [UltronOperationsController::class, 'updateSettings']);
        Route::post('mode', [UltronOperationsController::class, 'mode']);
        Route::post('brake/engage', [UltronOperationsController::class, 'engageBrake']);
        Route::get('approvals', [UltronOperationsController::class, 'approvals']);
        Route::post('approvals', [UltronOperationsController::class, 'requestApproval']);
        Route::post('approvals/{uuid}/decide', [UltronOperationsController::class, 'decide']);
        Route::post('approvals/{uuid}/cancel', [UltronOperationsController::class, 'cancel']);
        Route::get('general/readiness', [UltronOperationsController::class, 'readiness']);
        Route::post('general/declarations', [UltronOperationsController::class, 'declare']);
        Route::get('events', [UltronOperationsController::class, 'events']);
    });

// ── IRON GUARD — panel de incidentes del canal ────────────────────────────────
// Protegido por el blindaje global de /api/admin/* y, además, restringido a
// administradores plenos dentro del propio controlador: aquí se ven ids
// internos, códigos de error e infraestructura, que no es información para un
// asesor comercial.
Route::middleware('throttle:120,1')
    ->prefix('admin/iron-guard')
    ->where(['id' => '[0-9]+'])
    ->group(function (): void {
        Route::get('overview', [IronGuardController::class, 'overview']);
        Route::get('incidents', [IronGuardController::class, 'index']);
        Route::get('incidents/{id}', [IronGuardController::class, 'show']);
        Route::patch('incidents/{id}/status', [IronGuardController::class, 'updateStatus']);

        // Acciones que tocan el sistema: throttle más estricto.
        Route::post('scan', [IronGuardController::class, 'scan'])->middleware('throttle:10,1');
        Route::post('incidents/{id}/remediate', [IronGuardController::class, 'remediate'])
            ->middleware('throttle:20,1');
    });
