<?php

namespace App\Support\Access;

/**
 * Catálogo de permisos del CRM: qué existe, cómo se llama en castellano y a
 * qué dominio pertenece.
 *
 * ÚNICA fuente de verdad del vocabulario. El CRM ya no traduce claves por su
 * cuenta —lo hacía porque el servidor no las nombraba— y no puede inventarse
 * un permiso que aquí no esté: la matriz se pinta con lo que devuelve este
 * catálogo.
 *
 * Regla de admisión: una llave entra solo si {@see AuthorizationMap} la exige
 * en alguna ruta real. Un permiso que no protege ningún endpoint es un
 * interruptor desconectado, y de esos había 44 en la pantalla anterior.
 */
final class PermissionCatalog
{
    /**
     * Dominios en el orden en que se muestran. El orden no es alfabético a
     * propósito: primero lo que se usa a diario en el mostrador, después la
     * gestión, y al final lo que solo toca la dirección.
     *
     * @var array<string, array{label: string, icon: string, hint: string}>
     */
    private const DOMAINS = [
        'members' => ['label' => 'Miembros', 'icon' => 'group', 'hint' => 'Fichas de socios, membresías y contratos'],
        // «Caja de Gimnasio» es como el negocio llama hoy a esta pantalla. Solo
        // cambia la etiqueta: la clave `payments`, las rutas y el `module` de
        // audit_logs ('Pagos') se quedan como estaban.
        'payments' => ['label' => 'Caja de Gimnasio', 'icon' => 'payments', 'hint' => 'Cobros de membresías y suscripciones'],
        'exports' => ['label' => 'Exportaciones', 'icon' => 'file_export', 'hint' => 'Descargar datos a Excel o CSV. Cada descarga queda auditada'],
        'cash.products' => ['label' => 'Caja de Cafetería', 'icon' => 'storefront', 'hint' => 'Mostrador, venta de productos y turnos de la cafetería'],
        // Distinto de «Caja de Gimnasio» (los cobros): esto son los TURNOS de
        // esa caja —abrir, cerrar, arquear—. Dos dominios con el mismo nombre
        // en la matriz no se podrían distinguir.
        'cash.gym' => ['label' => 'Turnos de la Caja de Gimnasio', 'icon' => 'fitness_center', 'hint' => 'Abrir, cerrar y arquear el turno de caja de membresías'],
        'receivables' => ['label' => 'Cuentas por cobrar', 'icon' => 'request_quote', 'hint' => 'Saldos pendientes, créditos y abonos'],
        'commissions' => ['label' => 'Comisiones', 'icon' => 'handshake', 'hint' => 'El piso que pagan los entrenadores por cada cliente personalizado'],
        'receipts' => ['label' => 'Recibos de caja', 'icon' => 'receipt', 'hint' => 'La tirilla impresa de cada cobro de mostrador'],
        'plans' => ['label' => 'Planes', 'icon' => 'card_membership', 'hint' => 'Catálogo de planes y sus funciones'],
        'inventory' => ['label' => 'Inventario', 'icon' => 'inventory_2', 'hint' => 'Productos y existencias'],
        'classes' => ['label' => 'Clases y asistencia', 'icon' => 'calendar_month', 'hint' => 'Horarios, reservas, ingreso y torniquete'],
        'routines' => ['label' => 'Rutinas y ejercicios', 'icon' => 'exercise', 'hint' => 'Rutinas asignadas y catálogo de ejercicios'],
        'trainers' => ['label' => 'Entrenadores', 'icon' => 'sports', 'hint' => 'Fichas, asignaciones y tareas de entrenadores'],
        'valuations' => ['label' => 'Agenda de valoraciones', 'icon' => 'event_available', 'hint' => 'Citas de valoración física con los entrenadores: agenda, disponibilidad y avisos'],
        'workforce' => ['label' => 'Personal y jornadas', 'icon' => 'badge', 'hint' => 'Entrada y salida del personal, incidencias y códigos de respaldo'],
        'biometrics' => ['label' => 'Biometría', 'icon' => 'face', 'hint' => 'Estado del rostro registrado, autorizar un registro y revocarlo. Dato sensible'],
        'devices' => ['label' => 'Dispositivos autorizados', 'icon' => 'tablet_android', 'hint' => 'Tablets que pueden registrar jornadas y clases: vincular y revocar'],
        'support' => ['label' => 'Soporte', 'icon' => 'support_agent', 'hint' => 'Reportes de acceso y seguridad de socios'],
        'equipment' => ['label' => 'Equipos', 'icon' => 'fitness_center', 'hint' => 'Maquinaria del gimnasio'],
        'billing' => ['label' => 'Facturación electrónica', 'icon' => 'receipt_long', 'hint' => 'Comprobantes DIAN y tarifas fiscales'],
        'marketing' => ['label' => 'Mercadeo', 'icon' => 'campaign', 'hint' => 'Bandeja, campañas, citas y agente comercial'],
        'ultron' => ['label' => 'ULTRON Studio', 'icon' => 'account_tree', 'hint' => 'Borradores, versiones, reglas, aprobaciones y publicaciones del agente comercial. El motor solo anota la versión publicada: no cambia lo que dice ni hace'],
        // Hito 8 (D8-22): la voz por teléfono, gobernada por Laravel.
        'telephony' => ['label' => 'Voz y telefonía', 'icon' => 'call', 'hint' => 'Registro de llamadas de voz sin datos personales, la puerta de salientes, el corte y los contactos con consentimiento de voz'],
        'commercial_automation' => ['label' => 'Automatización comercial', 'icon' => 'campaign', 'hint' => 'Campañas configurables de ULTRON Studio (Hito 9): panel, inscripciones y trabajos, frenos y PARADA GLOBAL, bandeja asistida e historial por seudónimo. Nace apagada y nunca contacta a nadie sin sus banderas'],
        'content' => ['label' => 'Contenido de la app', 'icon' => 'smartphone', 'hint' => 'Eventos, anuncios, rachas y notificaciones push'],
        'moderation' => ['label' => 'Moderación', 'icon' => 'gavel', 'hint' => 'Historias, lives y sanciones de comunidad'],
        'nutrition' => ['label' => 'Nutrición', 'icon' => 'nutrition', 'hint' => 'Catálogo de alimentos'],
        'reports' => ['label' => 'Informes', 'icon' => 'analytics', 'hint' => 'Panel de inicio y estadísticas'],
        'earnings' => ['label' => 'Ganancias', 'icon' => 'trending_up', 'hint' => 'Ingresos del negocio'],
        'ai' => ['label' => 'Asistente IA', 'icon' => 'smart_toy', 'hint' => 'Asistente del CRM'],
        'security' => ['label' => 'Seguridad', 'icon' => 'security', 'hint' => 'Incidentes y estado de la plataforma'],
        'integrations' => ['label' => 'Integraciones', 'icon' => 'hub', 'hint' => 'WhatsApp Business y canales externos'],
        'audit' => ['label' => 'Auditoría', 'icon' => 'history', 'hint' => 'Registro de quién hizo qué'],
        'users' => ['label' => 'Usuarios administrativos', 'icon' => 'manage_accounts', 'hint' => 'Cuentas que entran al CRM'],
        'roles' => ['label' => 'Roles y permisos', 'icon' => 'admin_panel_settings', 'hint' => 'Quién puede hacer qué'],
    ];

    /**
     * Etiqueta de cada acción. Corta a propósito: en la matriz se lee bajo el
     * nombre del dominio, y «Ver» dice lo mismo que «Ver miembros» con la mitad
     * de ruido.
     *
     * @var array<string, string>
     */
    private const ACTIONS = [
        'view' => 'Ver',
        'create' => 'Crear',
        'edit' => 'Editar',
        'archive' => 'Archivar',
        'delete' => 'Archivar',
        'cancel' => 'Anular',
        'operate' => 'Operar',
        'manage' => 'Administrar',
        'use' => 'Usar',
        'export' => 'Exportar',
        'freeze' => 'Congelar',
        'adjust' => 'Ajustar',
        'employee' => 'Acceso de empleado',
        'backdate' => 'Fechar hacia atrás',
        'charge' => 'Cobrar',
        'cancel' => 'Anular',
        'enroll' => 'Inscribir',
        // Sin esto la matriz pintaba la llave en crudo —«stock», en
        // minúscula— entre botones que sí tienen nombre. Un permiso que se
        // lee distinto al resto parece a medio hacer, y quien reparte
        // permisos duda de si hace algo.
        'stock' => 'Ver existencias',
        'cost' => 'Ver costo de compra',
        'transfer' => 'Trasladar socios',
        'correct' => 'Corregir',
        'refund' => 'Devolver',
    ];

    /**
     * Permisos que se MUESTRAN bajo otro dominio que el de su clave.
     *
     * `members.export` pertenece por clave a Miembros —protege datos de socios—,
     * pero en la matriz se buscaba como lo que es para quien reparte permisos:
     * un módulo propio, «Exportaciones». Metido al final de Miembros y de Pagos
     * no lo encontraba nadie.
     *
     * Solo cambia DÓNDE se pinta. La clave, lo que exige la ruta y lo que ya
     * está concedido o revocado no se tocan: renombrar un permiso desplegado
     * obligaría a migrar lo guardado en role_permissions.
     *
     * @var array<string, string>
     */
    private const DISPLAY_DOMAIN = [
        'members.export' => 'exports',
        'payments.export' => 'exports',
        'marketing.agent.manage' => 'marketing',
    ];

    /**
     * Etiqueta por clave, cuando la de la acción no basta. Dentro del grupo
     * «Exportaciones» las dos serían «Exportar»; lo que las distingue es QUÉ.
     *
     * @var array<string, string>
     */
    private const LABELS = [
        'members.export' => 'Miembros',
        'payments.export' => 'Caja de Gimnasio',
        'marketing.agent.manage' => 'Pausar o reactivar el agente IA',
        'receipts.print_optional' => 'Permitir omitir la impresión de recibos',
        'payments.correct' => 'Corregir medio o importe',
        'payments.refund' => 'Devolver dinero',
        'cash.products.refund' => 'Devolver ventas',
        'members.transfer_membership' => 'Transferir membresías',
        'plans.archive' => 'Archivar y reactivar planes',
        'plans.commercial_text' => 'Nombre y beneficios',
        'valuations.view' => 'Ver la agenda',
        'valuations.view_all' => 'Ver las citas de todos los entrenadores',
        'valuations.create' => 'Agendar',
        'valuations.update' => 'Reprogramar y editar',
        'valuations.cancel' => 'Cancelar citas',
        'valuations.complete' => 'Confirmar, iniciar, completar y marcar ausencia',
        'valuations.manage_availability' => 'Gestionar la disponibilidad',
        'valuations.manage_settings' => 'Configurar la agenda',
        'ultron.view' => 'Ver ULTRON Studio',
        'ultron.edit_draft' => 'Editar el borrador y crear versiones',
        'ultron.manage_rules' => 'Administrar reglas del Studio',
        'ultron.lab_manage' => 'Administrar escenarios del laboratorio',
        'ultron.lab_run' => 'Lanzar ejecuciones del laboratorio (consume presupuesto)',
        'ultron.approve' => 'Aprobar o rechazar versiones de otra persona',
        'ultron.publish' => 'Publicar versiones',
        'ultron.rollback' => 'Revertir versiones',
        // Hito 6 (contrato H6 §I7.1): etiquetas literales del contrato.
        'ultron.campaigns_manage' => 'Asociar campañas de Meta',
        'ultron.canary_manage' => 'Administrar números canarios',
        'ultron.canary_authorize' => 'Autorizar números canarios de otra persona',
        'ultron.integrations_manage' => 'Configuración autorizada y comprobación de Twilio',
        // Hito 8 (D8-22): voz y telefonía.
        'ultron.voice_manage' => 'Editar el perfil de voz',
        'ultron.voice_publish' => 'Publicar la voz y soltar su freno',
        'ultron.voice_lab_run' => 'Abrir el laboratorio hablado (consume presupuesto)',
        'telephony.view' => 'Ver el registro de llamadas',
        'telephony.call_place' => 'Pedir llamadas salientes y colgar',
        'telephony.contacts_manage' => 'Administrar contactos de voz y su consentimiento',
        'ultron.strategies_edit' => 'Editar estrategias y plantillas comerciales (borradores, versiones y simulaciones)',
        'ultron.strategies_publish' => 'Publicar, promover y reanudar estrategias comerciales',
        'ultron.strategies_rollback' => 'Pausar y revertir estrategias comerciales',
        'ultron.person_bindings_manage' => 'Administrar vínculos de personas con estrategias',
        // Plantillas de WhatsApp de Meta desde el CRM (L9-96, PLANTILLAS_META_PLAN §5.10).
        'ultron.meta_templates_submit' => 'Enviar plantillas de WhatsApp a Meta y comprobar su estado',
        // Centro de Operaciones de ULTRON (contrato 01-12-2026, §5.4).
        'ultron.operations_view' => 'Ver la operación de ULTRON (modo, plazas canarias, salud e historial)',
        'ultron.operations_manage' => 'Administrar plazas canarias, capacidad y los modos Canarios y Desactivado',
        'ultron.brake_engage' => 'Echar el freno de ULTRON',
        'ultron.brake_release' => 'Pedir o aprobar soltar el freno de ULTRON (cuatro ojos)',
        'ultron.mode_general' => 'Pedir o aprobar el modo General de ULTRON (cuatro ojos)',
        'commercial_automation.view' => 'Ver la automatización comercial (panel, inscripciones, trabajos y frenos)',
        'commercial_automation.simulate_real' => 'Simular estrategias sobre una muestra real de personas',
        'commercial_automation.timeline_view' => 'Ver el historial de contactos de una persona (por seudónimo)',
        'commercial_automation.assisted_work' => 'Atender la bandeja asistida (reclamar y registrar resultados)',
        'commercial_automation.stop' => 'Echar frenos y la PARADA GLOBAL de la automatización comercial',
        'commercial_automation.release' => 'Soltar frenos de la automatización comercial',
        // C9 (Enmienda C9 del H9): las autorizaciones de contacto por WhatsApp, a cuatro ojos.
        'commercial_automation.consents_record' => 'Registrar y retirar autorizaciones de contacto por WhatsApp',
        'commercial_automation.consents_confirm' => 'Confirmar o rechazar autorizaciones de contacto por WhatsApp',
        // Q1-8 (Enmienda Q1-8 del H9): la queja presencial o por teléfono.
        'commercial_automation.complaints_record' => 'Registrar una queja presencial o por teléfono',
        'commercial_automation.complaints_dismiss' => 'Descartar una queja que marcó la IA (suelta su freno)',
    ];

    /**
     * Aclaración para las acciones cuyo alcance no es obvio por el nombre.
     *
     * @var array<string, string>
     */
    private const HELP = [
        'cash.products.operate' => 'Abrir y cerrar el turno de productos, y registrar ventas.',
        'cash.products.manage' => 'Cerrar turnos de otra persona y registrar el arqueo físico. Cancelar pedidos, anular ventas y corregir su medio de pago, también de turnos ya cerrados.',
        'cash.gym.operate' => 'Abrir y cerrar el turno del gimnasio, y cobrar membresías en mostrador.',
        'cash.gym.manage' => 'Cerrar turnos de otra persona y registrar el arqueo físico. Necesario además para corregir cobros o abonos de un turno ya cerrado.',
        'receivables.view' => 'Consultar quién debe, cuánto y sus abonos.',
        'receivables.create' => 'Registrar una deuda nueva: un consumo a crédito o un saldo acordado.',
        'receivables.operate' => 'Registrar el dinero que alguien abona sobre su saldo y pactar una fecha de pago nueva.',
        'receivables.manage' => 'Anular un abono mal registrado, anular o reabrir una deuda entera y dejarla sin fecha de pago. Nada se borra: todo queda con motivo y autor.',
        'members.archive' => 'Retirar la ficha de un socio. No borra su historial.',
        'members.adjust' => 'Sumarle o quitarle días y entradas a una membresía a mano: por un día que no pudo venir, una entrada que el lector contó dos veces o un error al venderle el plan. Cada ajuste queda con autor y motivo.',
        'inventory.cost' => 'Ver lo que CUESTA la mercancía: el precio de compra de cada producto, el valor del inventario a costo, el importe de las entradas y salidas de existencias y la utilidad de cafetería (venta menos costo). Sin esto se sigue viendo el precio de venta y el stock —con eso se atiende y se vende—, pero no con cuánto se queda el gimnasio en cada venta. El servidor no lo manda: no es que se oculte en la pantalla.',
        'inventory.stock' => 'Ver CUÁNTAS unidades quedan de cada producto. Sin esto, el mostrador sigue pudiendo vender y sigue viendo cuáles están agotados —no podría trabajar si no—, pero no ve la cifra en el punto de venta. El módulo de Inventario se sigue gobernando con «Ver».',
        'members.employee' => 'Dar y retirar el acceso de empleado: entrar a entrenar porque trabaja aquí, sin comprar un plan y sin que entre dinero en caja. Se le pueden poner días y franjas horarias, igual que a las horas valle de un plan, y se apaga el día que la persona deja de trabajar en el gimnasio. Convive con una membresía pagada: un entrenador puede ser empleado y además socio.',
        'members.transfer_membership' => 'Ceder lo que le queda de membresía a un socio a otra persona, con la autorización de los dos: la titular pierde el acceso hoy y el beneficiario recibe el mismo plan hasta la misma fecha. No crea cobro ni factura, y los pagos siguen siendo de quien pagó. Solo se cede el periodo de un único cobro pagado y al día (no congelada, sin deuda, sin plan por entradas ni mejora). Queda auditado en las fichas de los dos y se puede revertir mientras nada haya cambiado y el beneficiario no haya entrado. No llega por defecto a ningún rol.',
        'members.freeze' => 'Pausar la membresía de un socio y devolverle después los días que le quedaban. Mientras está congelada no puede entrar, y queda registrado quién la pausó y por qué.',
        'payments.cancel' => 'Anular un cobro que no debió existir (error, duplicado, dinero que nunca entró) y reconfirmar uno pendiente. Exige motivo y devuelve los días de membresía que dio. No devuelve dinero: para eso está «Devolver dinero». Un cobro de pasarela no se anula.',
        'payments.correct' => 'Corregir el medio de pago o el importe de un cobro ya registrado (se marcó efectivo y fue transferencia). Exige motivo y queda con el antes y el después. Si el turno ya cerró, hace falta además administrar la caja del gimnasio. No llega por defecto a ningún rol.',
        'payments.refund' => 'Devolverle a un socio el dinero de un cobro: sale de la caja del gimnasio ABIERTA, el cobro queda devuelto y se le quitan los días. Una devolución por pasarela se hace en su panel y aquí se registra con su referencia. No llega por defecto a ningún rol.',
        'cash.products.refund' => 'Devolver una venta de cafetería entera o algunas de sus líneas: el dinero sale del turno de cafetería abierto y, si se elige, el producto vuelve al inventario. Nunca más de lo vendido. No llega por defecto a ningún rol.',
        'commissions.view' => 'Ver el panel del mes y el histórico de los pisos: quién pagó, quién debe y a quién no se le ha registrado todavía.',
        'commissions.charge' => 'Registrar que alguien pagó el piso del mes, o abrirle la deuda. El dinero entra en la caja del gimnasio, así que hace falta tenerla abierta para cobrar en el acto.',
        'commissions.cancel' => 'Anular un mes ya cobrado: el abono se revierte y deja la deuda anulada con motivo y autor. Si el turno en que entró el dinero sigue abierto, sale de su arqueo; si ya cerró, el cierre firmado no cambia (la anulación aparece en su informe como corrección posterior) y hace falta además administrar la caja del gimnasio. Nada se borra. Si ese mes era el que le tenía la puerta abierta al entrenador, deja de tenerla.',
        'commissions.manage' => 'Pactar con qué entrenador y por qué cliente se cobra piso, cuánto cuesta y quién lo asume. Es decidir un precio, no cobrarlo.',
        'payments.backdate' => 'Registrar un cobro con fecha de inicio ANTERIOR a hoy, para el socio que pagó hace días y se está registrando ahora. El dinero no se mueve: el cobro sigue entrando en la caja de hoy. Lo que retrocede es la vigencia, y con ella el vencimiento, así que puede dejar al socio vencido en el mismo momento del registro. Programar un inicio futuro no necesita este permiso.',
        'classes.enroll' => 'Inscribir socios en una clase y quitarlos, desde el mostrador. Aplica las mismas reglas que la app: plan con clases, cuenta al día y cupo. No permite crear ni editar horarios. Para buscar al socio hace falta también «Ver» en Miembros.',
        'classes.manage' => 'Crear, editar y eliminar clases y horarios. Incluye inscribir socios.',
        'members.export' => 'Descargar socios con su membresía en Excel o CSV, incluidos documento y teléfono si se eligen. Queda auditado.',
        'payments.export' => 'Descargar cobros con su desglose por medio de pago en Excel o CSV. Queda auditado.',
        'earnings.view' => 'Ver cuánto factura el negocio.',
        'audit.view' => 'Consultar el registro de acciones. Nadie puede escribirlo ni borrarlo.',
        'roles.manage' => 'Crear roles y repartir permisos. Es el permiso más alto del CRM.',
        'users.manage' => 'Crear cuentas del CRM y asignarles rol.',
        'integrations.manage' => 'Conectar y desconectar WhatsApp Business.',
        'moderation.manage' => 'Sancionar, retirar contenido y resolver apelaciones.',
        'marketing.agent.manage' => 'Pausar o reactivar las respuestas automáticas del agente IA para TODAS las conversaciones de WhatsApp. En pausa los mensajes se siguen recibiendo y guardando para atenderlos a mano. Queda auditado.',
        'receipts.print_optional' => 'Cerrar un cobro de mostrador SIN imprimir su recibo: la impresora no responde, se quedó sin papel o el cliente no lo quiere. Sin este permiso, el CRM exige imprimir y el intento de omitirlo queda registrado como denegado. Cada omisión queda con autor, hora y motivo, y el recibo se puede imprimir después desde el informe del turno.',
        'valuations.view' => 'Abrir el calendario de citas. Una cuenta vinculada a un entrenador, sin «Ver las citas de todos», ve solo las suyas; sin vínculo ni ese permiso, no ve ninguna.',
        'valuations.view_all' => 'Ver las citas de valoración de todos los entrenadores, con sus notas administrativas.',
        'valuations.create' => 'Agendar valoraciones y buscar al socio. Quien solo ve lo suyo, solo agenda con su propio entrenador.',
        'valuations.update' => 'Mover una cita de hora o de entrenador, cambiar su tipo y editar sus notas. Cada cambio queda en el historial.',
        'valuations.cancel' => 'Cancelar una cita con motivo. Avisa al socio si el canal de la app está activo.',
        'valuations.complete' => 'Confirmar la cita, iniciarla, completarla o marcar que el socio no asistió. Pensado para el entrenador con la cita delante.',
        'valuations.manage_availability' => 'Definir las franjas semanales de cada entrenador y sus bloqueos (descansos, ausencias, días libres). Un bloqueo no cancela las citas que ya existen.',
        'valuations.manage_settings' => 'Duración, intervalos, márgenes, avisos y canales de la agenda, y agendar una cita en el pasado con motivo. No llega por defecto al Administrador.',
        'plans.archive' => 'Retirar un plan de la venta sin borrarlo (no se vende por ninguna vía ni recibe traslados; quien ya lo tiene conserva su membresía, sus cobros y sus facturas) y volver a ponerlo a la venta tras validarlo. Queda auditado con su motivo. No llega por defecto a ningún rol.',
        'plans.commercial_text' => 'Cambiar el nombre o los beneficios de un plan que se ofrece fuera (ULTRON, Sofía, enlaces de pago y la app) y ponerlo a la venta. Quien los escribe no puede publicar después la voz que los recoge. No llega por defecto a ningún rol.',
        'plans.transfer' => 'Cambiar de plan a un grupo de socios sin cobrar nada: conserva sus fechas, sus pagos y sus entradas usadas. Exige una simulación previa, queda auditado por lote y por socio, y se puede revertir mientras el socio no haya cambiado después.',
        'ultron.view' => 'Abrir el tablero del agente comercial: el catálogo, las versiones, las reglas, las publicaciones y la auditoría del Studio. Verlo no cambia lo que ULTRON dice ni hace. Con la llave de prompts del servidor apagada, el motor solo anota en cada turno la versión publicada; con ella encendida, la versión publicada en canario gobierna el tono, los emojis, la longitud y el objetivo de los mensajes de la conversación canaria.',
        'ultron.edit_draft' => 'Guardar el propio borrador del tablero y crear versiones a partir de él, y enviarlas a revisión. Cada guardado queda en la auditoría.',
        'ultron.manage_rules' => 'Proponer reglas comerciales nuevas, editarlas y archivarlas. Nacen en borrador y el motor no las aplica como reglas; con la llave de prompts del servidor encendida, las frases que prohíbe una regla viva entran en los prompts de la conversación canaria cuando la versión que la copia se publica en canario. Las reglas del código no se tocan desde aquí.',
        'ultron.lab_manage' => 'Crear, editar y archivar los escenarios sintéticos del laboratorio de IA. Los del catálogo son de solo lectura; nada se borra y cada cambio queda en el libro del laboratorio. Los escenarios se envían a un proveedor externo: nunca llevan datos de personas reales.',
        'ultron.lab_run' => 'Lanzar y cancelar ejecuciones del laboratorio de IA: un modelo externo interpreta una versión sobre escenarios sintéticos y cada ejecución gasta presupuesto del proveedor. Es una simulación del Studio, no ULTRON. No llega por defecto al Administrador: se concede a mano.',
        'ultron.approve' => 'Aprobar o rechazar versiones enviadas a revisión, reconociendo sus avisos, y emitir el veredicto del laboratorio sobre ejecuciones de versiones ajenas. Nadie aprueba lo que creó: la versión tiene que ser de otra persona.',
        'ultron.publish' => 'Publicar registra esta versión como la configuración oficial de ULTRON y el motor la anota en cada turno. Con la llave de prompts del servidor encendida, además cambia lo que ULTRON dice en la conversación canaria (tono, emojis, longitud y objetivo comercial); con ella apagada, no cambia lo que dice ni hace. Publicar (siempre en canario) y promover a todas exigen las llaves del servidor, y nadie publica lo que creó. No llega por defecto al Administrador.',
        'ultron.rollback' => 'Revertir la versión en canario o la publicada, o volver a Legacy (que la cadena no declare ninguna). Con la llave de prompts del servidor encendida, la conversación canaria vuelve a los prompts anteriores (o a los de siempre); con ella apagada, no cambia lo que ULTRON dice ni hace. No depende de las llaves que permiten publicar. No llega por defecto al Administrador.',
        // Hito 6 (contrato H6 §I7.1): ayudas literales del contrato.
        'ultron.campaigns_manage' => 'Asociar campañas de Meta a la línea base o a una versión del Studio, y desactivar esas asociaciones. Solo queda registrado en el Studio: no cambia nada en Meta ni en lo que ULTRON dice o hace.',
        'ultron.canary_manage' => 'Registrar números de prueba con el consentimiento de su titular, activarlos cuando otra persona los autorizó, desactivarlos y revocarlos. Son datos personales: se guardan como huella, y cifrados solo si son de voz. Nadie activa un número que registró. El motor no los lee en este hito: ULTRON sigue atendiendo solo la conversación canaria configurada en el servidor.',
        'ultron.canary_authorize' => 'Autorizar números canarios registrados por otra persona (cuatro ojos): nadie autoriza lo que registró. No llega por defecto al Administrador.',
        'ultron.integrations_manage' => 'Reconocer como autorizada la configuración vigente de Meta Ads, Twilio y voz, sin ver ni editar secretos (solo huellas), y lanzar la comprobación de solo lectura de Twilio. No llega por defecto al Administrador.',
        // Hito 8 (D8-22).
        'ultron.voice_manage' => 'Editar el perfil de voz del agente (voz, saludos, destinos de transferencia, herramientas y privacidad), enviarlo a revisión y previsualizar su compilación sin red. Nadie aprueba el perfil que creó.',
        'ultron.voice_publish' => 'Publicar la voz en canario, promoverla, revertirla y apagarla, y soltar el freno de voz con una nota. Cada publicación crea un agente nuevo e inmutable. No llega por defecto al Administrador.',
        'ultron.voice_lab_run' => 'Abrir sesiones del laboratorio hablado: hablar con un agente de laboratorio desde el navegador, sin teléfono. Gasta presupuesto del proveedor de voz. No llega por defecto al Administrador.',
        'telephony.view' => 'Ver el registro de llamadas de voz (sin números: solo los 4 últimos dígitos), su sello, sus eventos, las métricas y los costes del día.',
        'telephony.call_place' => 'Pedir una llamada saliente a un destino autorizado (la política de Laravel decide) y colgar una llamada en curso. No llega por defecto al Administrador.',
        'telephony.contacts_manage' => 'Registrar contactos de voz, cargar y confirmar su consentimiento (cuatro ojos: lo confirma otra persona), revocarlo, excluir números y anotar consultas al Registro de Números Excluidos. Son datos personales. No llega por defecto al Administrador.',
        'ultron.strategies_edit' => 'Crear y editar estrategias comerciales y sus plantillas de mensaje: borrador, validación, versiones y simulaciones sintéticas. Nada de esto contacta a nadie; cada cambio queda en la auditoría del Studio.',
        'ultron.strategies_publish' => 'Publicar una versión aprobada de estrategia en canario, promoverla y reanudarla. Exige la bandera de publicación y la ventana horaria; publicar y promover, además, los cuatro ojos: nadie publica ni promueve una versión que creó, tampoco con otra cuenta suya. Si la estrategia hace llamadas automáticas (un paso de voz), exige también el permiso «Pedir llamadas salientes y colgar».',
        'ultron.strategies_rollback' => 'Pausar una estrategia publicada o revertirla a la versión anterior. Es la dirección segura: nunca enciende nada.',
        'ultron.person_bindings_manage' => 'Registrar, verificar y revocar los vínculos entre personas y estrategias. Llevan datos personales: solo Super Admin por defecto.',
        'ultron.meta_templates_submit' => 'Enviar a Meta plantillas de WhatsApp aprobadas por otra persona y comprobar su estado. Crea plantillas en la cuenta de WhatsApp del gimnasio; Meta las revisa. Lo que Meta responda queda registrado a tu nombre para las campañas automáticas. No llega por defecto al Administrador.',
        'commercial_automation.view' => 'Abrir el panel de la automatización comercial: banderas, frenos, métricas, pasadas, inscripciones con sus trazas y trabajos, sin teléfonos ni nombres.',
        'commercial_automation.simulate_real' => 'Simular una estrategia sobre una muestra real de personas (solo lectura, seudónimos): a quién tocaría y por qué, sin contactar a nadie. Solo Super Admin por defecto.',
        'commercial_automation.timeline_view' => 'Ver el historial de contactos automáticos de una persona por su seudónimo. Cada consulta queda en el registro de la aplicación.',
        'commercial_automation.assisted_work' => 'Trabajar la bandeja asistida: reclamar una tarea, atenderla por el canal que indique y registrar su resultado. Quien reclama es quien registra.',
        'commercial_automation.stop' => 'Echar un freno de estrategia, de canal o la PARADA GLOBAL con un motivo. Para en menos de un minuto y nunca enciende nada.',
        'commercial_automation.release' => 'Soltar un freno con una nota (cuatro ojos: no lo suelta quien lo echó). Solo Super Admin por defecto.',
        // Centro de Operaciones de ULTRON (contrato 01-12-2026, §5.4).
        'ultron.operations_view' => 'Abrir la página «Operación» del Studio: el modo efectivo, el freno, las plazas canarias, la salud, las aprobaciones pendientes y el historial. Ver no cambia nada. No llega por defecto al Administrador.',
        'ultron.operations_manage' => 'Asignar, liberar, fijar, suspender, reanudar y derivar a una persona las plazas canarias; la capacidad, la admisión automática y los demás ajustes; y pasar entre Desactivado y Canarios. Cada acción exige motivo y queda en el historial. No llega por defecto al Administrador.',
        'ultron.brake_engage' => 'Echar el freno de ULTRON con un motivo: para todo al instante y nunca enciende nada. No llega por defecto al Administrador.',
        'ultron.brake_release' => 'Pedir que se suelte el freno, o aprobar la petición de OTRA persona con una nota. Se niega si el vigía ve turnos mudos. No llega por defecto al Administrador.',
        'ultron.mode_general' => 'Pedir el modo General (todas las conversaciones elegibles), o aprobar la petición de OTRA persona, con la lista previa en verde; registrar sus declaraciones y reanudarlo tras una pausa. No llega por defecto al Administrador.',
        'commercial_automation.consents_record' => 'Registrar que un socio o prospecto autorizó que le escriban por WhatsApp para una finalidad (comercial, cobranza o servicio), con la evidencia y el texto legal que aceptó, y retirar esa autorización cuando la persona lo pida. No vale hasta que otra persona la confirme. Son datos personales: también hace falta poder ver a la persona. No llega por defecto al Administrador.',
        'commercial_automation.consents_confirm' => 'Confirmar o rechazar una autorización de contacto que registró OTRA cuenta (cuatro ojos: nadie confirma la suya), y retirarla. Al confirmarla, la automatización comercial puede escribir a esa persona por WhatsApp para esa finalidad. No llega por defecto al Administrador.',
        'commercial_automation.complaints_record' => 'Registrar que un socio o prospecto se quejó en recepción, por teléfono o por otro medio, con el medio y una categoría (sin texto). Para el contacto automático comercial y de cobranza a esa persona durante la ventana de quejas (30 días); el servicio no cambia. Una al día por persona; no se descarta: caduca sola. Es un dato personal: también hace falta poder ver a la persona. No llega por defecto al Administrador.',
        'commercial_automation.complaints_dismiss' => 'Al resolver en el Inbox una revisión marcada como queja, decidir que «No era una queja»: las quejas que la IA marcó en esa conversación desde la revisión anterior dejan de parar el contacto automático, y la automatización comercial y de cobranza puede volver a escribirle. Suelta un freno: queda registrado quién lo decidió. Una queja registrada por el personal no se descarta. Confirmar la queja o resolver sin categoría no la necesitan. No llega por defecto al Administrador.',
    ];

    /**
     * Todas las llaves, en el orden de los dominios.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_map(fn (array $p) => $p['key'], self::rows());
    }

    /**
     * Catálogo completo para el CRM: cada permiso con su dominio, su acción y
     * su explicación, ya ordenado y agrupable sin trabajo por parte del cliente.
     *
     * @return list<array{key: string, domain: string, domain_label: string, domain_icon: string, domain_hint: string, action: string, label: string, help: string|null}>
     */
    public static function rows(): array
    {
        $reales = AuthorizationMap::referencedPermissions();
        $porDominio = [];

        foreach ($reales as $clave) {
            [$dominio, $accion] = self::split($clave);
            $dominio = self::DISPLAY_DOMAIN[$clave] ?? $dominio;
            $porDominio[$dominio][] = ['key' => $clave, 'action' => $accion];
        }

        $filas = [];
        foreach (self::DOMAINS as $dominio => $meta) {
            foreach (self::sortActions($porDominio[$dominio] ?? []) as $p) {
                $filas[] = [
                    'key' => $p['key'],
                    'domain' => $dominio,
                    'domain_label' => $meta['label'],
                    'domain_icon' => $meta['icon'],
                    'domain_hint' => $meta['hint'],
                    'action' => $p['action'],
                    'label' => self::LABELS[$p['key']] ?? self::ACTIONS[$p['action']] ?? $p['action'],
                    'help' => self::HELP[$p['key']] ?? null,
                ];
            }
            unset($porDominio[$dominio]);
        }

        // Un dominio nuevo en AuthorizationMap sin entrada en DOMAINS no se
        // pierde: aparece al final con su clave por nombre, y se ve enseguida
        // que falta describirlo.
        foreach ($porDominio as $dominio => $permisos) {
            foreach (self::sortActions($permisos) as $p) {
                $filas[] = [
                    'key' => $p['key'],
                    'domain' => $dominio,
                    'domain_label' => $dominio,
                    'domain_icon' => 'help',
                    'domain_hint' => 'Dominio sin describir en PermissionCatalog',
                    'action' => $p['action'],
                    'label' => self::LABELS[$p['key']] ?? self::ACTIONS[$p['action']] ?? $p['action'],
                    'help' => null,
                ];
            }
        }

        return $filas;
    }

    /** Dominios presentes, en orden de presentación. @return list<array<string,string>> */
    public static function domains(): array
    {
        $vistos = [];
        foreach (self::rows() as $f) {
            $vistos[$f['domain']] ??= [
                'key' => $f['domain'],
                'label' => $f['domain_label'],
                'icon' => $f['domain_icon'],
                'hint' => $f['domain_hint'],
            ];
        }

        return array_values($vistos);
    }

    /** `cash.products.operate` → ['cash.products', 'operate'] */
    public static function split(string $clave): array
    {
        $pos = strrpos($clave, '.');

        return [substr($clave, 0, $pos), substr($clave, $pos + 1)];
    }

    /**
     * Ver primero, administrar al final. Leer la matriz de menos a más
     * privilegio es lo que permite entender un rol de un vistazo.
     * Las acciones del Hito 9 (estrategias, vínculos y automatización comercial)
     * van detrás de las del Hito 8 dentro de `ultron`, para no mover las
     * anteriores (L9-59); en `commercial_automation`: ver, historial, simular,
     * bandeja, parar y, al final, soltar frenos.
     *
     * @param  list<array{key:string,action:string}>  $permisos
     * @return list<array{key:string,action:string}>
     */
    private static function sortActions(array $permisos): array
    {
        $orden = ['view' => 0, 'view_all' => 0.5, 'stock' => 0.6, 'cost' => 0.7, 'use' => 1, 'create' => 2, 'operate' => 2, 'edit' => 3, 'update' => 3, 'edit_draft' => 3, 'cancel' => 4, 'correct' => 4.2, 'refund' => 4.4, 'complete' => 4.5, 'archive' => 5, 'delete' => 5, 'manage_rules' => 6, 'lab_manage' => 6.4, 'lab_run' => 6.6, 'approve' => 7, 'publish' => 8, 'rollback' => 8.2, 'campaigns_manage' => 8.3, 'canary_manage' => 8.35, 'canary_authorize' => 8.4, 'integrations_manage' => 8.45, 'voice_manage' => 8.5, 'voice_lab_run' => 8.55, 'voice_publish' => 8.6, 'call_place' => 2, 'contacts_manage' => 8.7, 'manage_availability' => 8, 'manage_settings' => 8.5, 'strategies_edit' => 8.62, 'strategies_rollback' => 8.64, 'strategies_publish' => 8.66, 'person_bindings_manage' => 8.68, 'meta_templates_submit' => 8.69, 'operations_view' => 8.71, 'operations_manage' => 8.72, 'brake_engage' => 8.73, 'brake_release' => 8.74, 'mode_general' => 8.75, 'timeline_view' => 0.8, 'simulate_real' => 1.5, 'assisted_work' => 2.5, 'consents_record' => 2.6, 'consents_confirm' => 2.7, 'complaints_record' => 2.65, 'complaints_dismiss' => 2.66, 'stop' => 4.6, 'release' => 8.8, 'manage' => 9];
        usort($permisos, fn ($a, $b) => ($orden[$a['action']] ?? 5) <=> ($orden[$b['action']] ?? 5));

        return $permisos;
    }
}
