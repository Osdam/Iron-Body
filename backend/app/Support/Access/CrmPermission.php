<?php

namespace App\Support\Access;

use App\Models\Admin;
use App\Support\Moderation\ModerationPermission;

/**
 * Permisos OPERATIVOS del CRM y su mapeo a los roles del panel.
 *
 * Hermano de {@see ModerationPermission}, con el mismo
 * diseño y la misma regla de oro: el front puede ocultar un botón, pero quien
 * decide es el backend. Aquel cubre la moderación de comunidad; éste cubre las
 * operaciones de mostrador e inventario. No se duplican permisos entre ambos.
 *
 * El CRM NO tiene tabla de permisos: los deriva del `role` del admin
 * (`Admin::ROLES`), igual que `AccessControlService` en el front Angular. Este
 * mapa es el espejo servidor de esa política.
 *
 * Por qué existe: las rutas `/api/admin/caja/*` y `/api/admin/products/*` solo
 * exigían credencial administrativa. `caja.sell` e `inventory.edit` se
 * comprobaban únicamente en el navegador, así que una llamada directa a la API
 * con la sesión de cualquier admin —por ejemplo, Recepción, que no tiene
 * permisos de inventario— podía cambiar precios, costos y existencias. El
 * comentario de `routes/api.php` ya lo admitía: «Luego se restringirá a ciertos
 * usuarios».
 *
 * Mínimo privilegio, por rol:
 *  - Recepción:     vende en mostrador y CONSULTA inventario. No edita el
 *                   catálogo ni mueve existencias, ni cancela ventas.
 *  - Administrativo: sin operaciones de caja ni de inventario (espejo del front,
 *                   que tampoco le da perfil operativo).
 *  - Administrador / Super Admin: operación completa.
 *
 * El token compartido de automatizaciones (`config('admin.api_token')`) NO
 * resuelve a un Admin: {@see forAdmin()} lo trata como `null` y solo obtiene
 * LECTURA, nunca cobro ni escritura de existencias. Misma política que
 * ModerationPermission.
 */
final class CrmPermission
{
    /**
     * Rol de entrenador dentro del CRM. No está en Admin::ROLES porque no
     * existía como cuenta administrativa; se define aquí para poder darle
     * defaults, y el catálogo `admin_roles` lo materializa.
     */
    public const ROLE_ENTRENADOR = 'Entrenador';

    private const STRATEGY_VIEW_PERMISSION = 'ultron.view';

    private const STRATEGY_EDIT_PERMISSION = 'ultron.strategies_edit';

    // ── Caja / punto de venta ───────────────────────────────────────────────
    //
    // LEGADO. Se conservan como ALIAS de la caja de productos: existen rutas,
    // roles persistidos en `role_permissions` y clientes que aún los nombran.
    // Conceder `cash.products.*` concede también su alias, y viceversa, así que
    // nada de lo que ya funcionaba deja de funcionar. Ver ALIASES.
    public const CAJA_VIEW = 'caja.view';

    public const CAJA_SELL = 'caja.sell';

    public const CAJA_MANAGE = 'caja.manage';

    // ── Caja de PRODUCTOS (cafetería / mostrador) ───────────────────────────
    public const CASH_PRODUCTS_VIEW = 'cash.products.view';

    public const CASH_PRODUCTS_OPERATE = 'cash.products.operate';

    public const CASH_PRODUCTS_MANAGE = 'cash.products.manage';

    // ── Caja del GIMNASIO (membresías / planes) ─────────────────────────────
    public const CASH_GYM_VIEW = 'cash.gym.view';

    public const CASH_GYM_OPERATE = 'cash.gym.operate';

    public const CASH_GYM_MANAGE = 'cash.gym.manage';

    // ── Miembros ────────────────────────────────────────────────────────────
    //
    // Dar entrada gratuita a un empleado no es editar una ficha: es decidir
    // quién entra sin pagar. Va aparte, como `members.adjust`.
    public const MEMBERS_EMPLOYEE = 'members.employee';

    /**
     * Ceder la membresía de un socio a otra persona: le quita la vigencia a
     * uno y se la da a otro sin que entre dinero. No es `plans.transfer`
     * («Trasladar socios» de un plan a otro). Ver
     * docs/ops/TRANSFERENCIA-DE-MEMBRESIAS.md §3.
     */
    public const MEMBERS_TRANSFER_MEMBERSHIP = 'members.transfer_membership';

    /** Archivar un plan (retirarlo de la venta sin borrar su historia) y reactivarlo. */
    public const PLANS_ARCHIVE = 'plans.archive';

    /**
     * PT-14: cambiar el NOMBRE o los BENEFICIOS de un plan que se ofrece fuera
     * y ponerlo a la venta. Se comprueba en el controlador
     * ({@see PlanCommercialText}): viaja en el mismo PUT que el precio.
     */
    public const PLANS_COMMERCIAL_TEXT = 'plans.commercial_text';

    // ── Pagos ───────────────────────────────────────────────────────────────
    //
    // Cobrar es una cosa y fechar el cobro hacia atrás es otra: lo primero lo
    // hace el mostrador todo el día, lo segundo mueve una vigencia al pasado.
    public const PAYMENTS_BACKDATE = 'payments.backdate';

    /**
     * Corregir el MEDIO o el IMPORTE de un cobro ya registrado. Anular es
     * `payments.cancel`; esto es otra cosa: el cobro sigue en pie, pero cambia
     * a qué medio del arqueo pertenece su dinero, o cuánto fue.
     */
    public const PAYMENTS_CORRECT = 'payments.correct';

    /** Devolverle a un socio el dinero de un cobro: sale dinero de la caja. */
    public const PAYMENTS_REFUND = 'payments.refund';

    /** Devolver (total o parcialmente) una venta de cafetería. */
    public const CASH_PRODUCTS_REFUND = 'cash.products.refund';

    /**
     * Llaves que mueven dinero hacia FUERA de la caja o reescriben cómo entró.
     * Llegan nuevas y NO se reparten por defecto a ningún rol fuera de Super
     * Admin: el propietario las activa por rol desde Configuración → Roles,
     * donde queda quién las dio. Ver docs/ops/CORRECCIONES-ADMINISTRATIVAS.md §3.
     */
    public const SUPER_ADMIN_ONLY_BY_DEFAULT = [
        self::PAYMENTS_CORRECT,
        self::PAYMENTS_REFUND,
        self::CASH_PRODUCTS_REFUND,
    ];

    // ── Comisiones (piso de entrenadores) ───────────────────────────────────
    public const COMMISSIONS_VIEW = 'commissions.view';

    public const COMMISSIONS_CHARGE = 'commissions.charge';

    public const COMMISSIONS_CANCEL = 'commissions.cancel';

    public const COMMISSIONS_MANAGE = 'commissions.manage';

    // ── Recibos térmicos de caja ────────────────────────────────────────────
    //
    // Toda operación de mostrador entrega su tirilla. Omitirla es una
    // EXCEPCIÓN —la impresora se quedó sin papel, el cliente no la quiso— y la
    // decide quien tenga esta llave, no quien está cobrando. Sin ella el intento
    // de omitir queda registrado como denegado. Ver ReceiptPrints.
    public const RECEIPTS_PRINT_OPTIONAL = 'receipts.print_optional';

    // ── Administración de roles ─────────────────────────────────────────────
    public const ROLES_MANAGE = 'roles.manage';

    // ── Voz y telefonía (ULTRON STUDIO, Hito 8, D8-22) ──────────────────────
    //
    // Las del Studio de voz (`ultron.voice_*`) y las de la telefonía
    // (`telephony.*`). `ultron.approve` (existente) aprueba también el perfil
    // de voz y el veredicto del laboratorio hablado ajenos. Reparto por defecto
    // [P-18]: Super Admin todas; Administrador solo editar el perfil de voz y
    // ver el registro de llamadas; publicar, el laboratorio hablado (gasta),
    // llamar y los contactos, solo Super Admin.

    /** Editar el perfil de voz, enviarlo a revisión y previsualizar la compilación. */
    public const ULTRON_VOICE_MANAGE = 'ultron.voice_manage';

    /** Publicar, promover, revertir y apagar la voz; soltar el freno. Solo Super Admin por defecto. */
    public const ULTRON_VOICE_PUBLISH = 'ultron.voice_publish';

    /** Abrir sesiones del laboratorio hablado (gasta). Solo Super Admin por defecto. */
    public const ULTRON_VOICE_LAB_RUN = 'ultron.voice_lab_run';

    /** El registro de llamadas sin datos personales, las métricas y los costes. */
    public const TELEPHONY_VIEW = 'telephony.view';

    /** Pedir una saliente autorizada y colgar una llamada. Solo Super Admin por defecto. */
    public const TELEPHONY_CALL_PLACE = 'telephony.call_place';

    /** Contactos, consentimientos, exclusiones y consultas al RNE. Solo Super Admin por defecto. */
    public const TELEPHONY_CONTACTS_MANAGE = 'telephony.contacts_manage';

    // ── Centro de Operaciones de ULTRON (contrato 01-12-2026, §5.4) ─────────
    //
    // Modo, plazas canarias, freno y modo General. Por defecto, SOLO Super
    // Admin (el propietario); el Administrador no las recibe y se reparten a
    // mano desde Roles. El token compartido no recibe ninguna (dominio
    // `ultron`, SHARED_TOKEN_EXCLUDED_DOMAINS).

    /** Ver la página «Operación» del Studio: modo, plazas, salud, aprobaciones e historial. */
    public const ULTRON_OPERATIONS_VIEW = 'ultron.operations_view';

    /** Plazas, capacidad, admisión automática y los modos Canarios y Desactivado. */
    public const ULTRON_OPERATIONS_MANAGE = 'ultron.operations_manage';

    /** Echar el freno de ULTRON: inmediato. */
    public const ULTRON_BRAKE_ENGAGE = 'ultron.brake_engage';

    /** Pedir o aprobar soltar el freno, siempre con dos personas distintas. */
    public const ULTRON_BRAKE_RELEASE = 'ultron.brake_release';

    /** Pedir o aprobar el modo General, siempre con dos personas distintas; sus declaraciones. */
    public const ULTRON_MODE_GENERAL = 'ultron.mode_general';

    /** Las cinco llaves del Centro de Operaciones, que no llegan por defecto al Administrador. */
    public const ULTRON_OPERATIONS_KEYS = [
        self::ULTRON_OPERATIONS_VIEW,
        self::ULTRON_OPERATIONS_MANAGE,
        self::ULTRON_BRAKE_ENGAGE,
        self::ULTRON_BRAKE_RELEASE,
        self::ULTRON_MODE_GENERAL,
    ];

    /**
     * Equivalencias legado ↔ nuevo. Conceder cualquiera de los dos lados
     * concede el otro: es lo que permite renombrar el vocabulario sin una
     * migración de datos que reescriba `role_permissions`.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        self::CAJA_VIEW => self::CASH_PRODUCTS_VIEW,
        self::CAJA_SELL => self::CASH_PRODUCTS_OPERATE,
        self::CAJA_MANAGE => self::CASH_PRODUCTS_MANAGE,
    ];

    // ── Facturación electrónica (Factus / DIAN) ─────────────────────────────
    public const BILLING_VIEW = 'billing.view';

    public const BILLING_MANAGE = 'billing.manage';

    // ── Inventario ──────────────────────────────────────────────────────────
    public const INVENTORY_VIEW = 'inventory.view';

    /**
     * Ver el COSTO DE COMPRA de la mercancía.
     *
     * Aparte de `inventory.view`, por el mismo motivo que las existencias: una
     * cosa es entrar al módulo y otra saber con cuánto se queda el gimnasio en
     * cada venta. Quien no lo tenga sigue viendo el precio de venta y el stock
     * —con eso se trabaja—, pero no el costo, ni el valor del inventario a
     * costo, ni el importe de los movimientos, ni la utilidad de cafetería, que
     * es venta menos costo y lo despejaría con una resta.
     *
     * Ver App\Support\Access\InventoryCosts, que es quien lo aplica.
     */
    public const INVENTORY_COST = 'inventory.cost';

    public const INVENTORY_CREATE = 'inventory.create';

    public const INVENTORY_EDIT = 'inventory.edit';

    public const INVENTORY_DELETE = 'inventory.delete';

    /**
     * Catálogo completo. Sale de {@see PermissionCatalog}, que a su vez lo
     * deriva de las rutas reales: no hay forma de que aparezca aquí un permiso
     * que no proteja nada.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(array_unique(array_merge(
            PermissionCatalog::all(),
            // El vocabulario anterior sigue aceptándose como alias.
            [self::CAJA_VIEW, self::CAJA_SELL, self::CAJA_MANAGE],
        )));
    }

    /**
     * Permisos de SOLO LECTURA. Es lo máximo que obtiene una credencial sin
     * identidad de persona (el token compartido de automatizaciones).
     *
     * @return list<string>
     */
    public static function readOnly(): array
    {
        // TODA lectura, ninguna escritura. Es lo máximo que puede obtener una
        // credencial sin persona detrás: puede consultar para automatizar, pero
        // nunca cobrar, mover existencias ni sancionar, porque un descuadre sin
        // responsable no se puede investigar.
        //
        // Salvo los dominios de PERSONAS QUE TRABAJAN AQUÍ: jornadas, datos
        // biométricos y dispositivos. Una automatización no necesita saber a
        // qué hora entró alguien ni el estado de su rostro, y un dato sensible
        // (Ley 1581) no se reparte por defecto a una credencial sin persona.
        return array_values(array_filter(
            PermissionCatalog::all(),
            fn (string $p) => str_ends_with($p, '.view')
                && ! in_array(explode('.', $p)[0], self::SHARED_TOKEN_EXCLUDED_DOMAINS, true),
        ));
    }

    /** Dominios que nunca obtiene el token compartido (ver readOnly()). */
    public const PERSONNEL_DOMAINS = ['workforce', 'biometrics', 'devices'];

    /**
     * Todo lo que el token compartido NO lee. Además del personal, la agenda de
     * valoraciones: cita a un socio con su entrenador para una valoración
     * física, y eso no se reparte a una credencial sin persona detrás.
     * Y ULTRON STUDIO (`ultron`): borradores, versiones y aprobaciones los
     * firma una persona, y el diseño del agente no se le enseña a una
     * automatización (los controladores exigen además una persona).
     * Y la TELEFONÍA (`telephony`, Hito 8, D8-22): el token compartido no
     * llama ni lee el registro de llamadas (una estrategia publicada a cuatro
     * ojos llama solo por su canal y la puerta, Enmienda 17, L9-81).
     * Se compara el PRIMER segmento de la clave: `valuations.view_all` y
     * cualquier `valuations.algo.view` futuro quedan fuera igual.
     */
    public const SHARED_TOKEN_EXCLUDED_DOMAINS = [...self::PERSONNEL_DOMAINS, 'valuations', 'ultron', 'telephony', 'commercial_automation'];

    /**
     * Permisos por defecto de cada rol del sistema.
     *
     * Estos valores son la BASE; `role_permissions` los ajusta encima desde la
     * pantalla de Roles. Cambiar aquí solo mueve el punto de partida.
     *
     * @return array<string, list<string>>
     */
    public static function byRole(): array
    {
        $todo = PermissionCatalog::all();

        /*
         * ADMINISTRADOR. En este primer despliegue conserva el acceso amplio
         * que ya tenía de hecho —hasta ahora podía llamar cualquier endpoint
         * administrativo— menos las llaves que son autoridad sobre el propio
         * sistema y la de omitir recibos. Endurecerlo más de golpe habría convertido un
         * despliegue de seguridad en una interrupción de servicio; se afina
         * después, con uso real medido.
         */
        $administrador = array_values(array_diff($todo, [
            'roles.manage',        // repartir permisos es de Super Admin
            'users.manage',        // crear cuentas del CRM, también
            'integrations.manage', // conectar/desconectar canales externos
            'audit.view',          // el registro de quién hizo qué
            // Omitir la tirilla de un cobro. Llega nuevo y NO se reparte por
            // defecto a nadie fuera de Super Admin: dejar a un cliente sin su
            // recibo es la excepción, y quien la necesite la recibe a mano desde
            // Configuración → Roles, donde queda quién se la dio.
            self::RECEIPTS_PRINT_OPTIONAL,
            // Configurar la agenda de valoraciones (avisos al socio, canales,
            // agendar en el pasado). Llega nuevo y se reparte a mano.
            'valuations.manage_settings',
            // Publicar y revertir versiones de ULTRON Studio: quien aprueba no
            // es quien publica. Llegan nuevas y se reparten a mano (hoy, además,
            // el servidor las rechaza siempre: el motor no lee versiones).
            'ultron.publish',
            'ultron.rollback',
            // Lanzar ejecuciones del laboratorio de IA: gastan presupuesto de un
            // proveedor externo. Solo Super Admin por defecto; se concede a mano
            // desde Roles (contrato H4, decisión 2). Escenarios y veredicto, sí.
            'ultron.lab_run',
            // Hito 6 (contrato H6, decisión 4): autorizar números canarios de
            // otra persona (los cuatro ojos del registro) y la configuración
            // autorizada con la sonda de solo lectura de Twilio. Llegan nuevas y
            // se reparten a mano; asociar campañas y administrar números, sí.
            'ultron.canary_authorize',
            'ultron.integrations_manage',
            // Hito 8 (D8-22, P-18): publicar la voz y soltar su freno, el
            // laboratorio hablado (gasta), pedir y colgar llamadas y los
            // contactos con datos personales: solo Super Admin por defecto.
            self::ULTRON_VOICE_PUBLISH,
            self::ULTRON_VOICE_LAB_RUN,
            self::TELEPHONY_CALL_PLACE,
            self::TELEPHONY_CONTACTS_MANAGE,
            // Hito 9 (D9-13): publicar estrategias comerciales, los vínculos de
            // personas (datos personales), la simulación sobre muestra real y
            // soltar frenos: solo Super Admin por defecto; se reparten a mano.
            // Pausar, revertir, echar frenos y la PARADA GLOBAL sí llegan: son
            // la dirección segura.
            'ultron.strategies_publish',
            'ultron.person_bindings_manage',
            'commercial_automation.simulate_real',
            'commercial_automation.release',
            // C9 (Enmienda C9 del H9): las autorizaciones de contacto por WhatsApp llevan
            // datos personales y habilitan mensajes: solo Super Admin por defecto, como
            // los contactos de voz; se reparten a mano (cuatro ojos: hacen falta dos cuentas).
            'commercial_automation.consents_record',
            'commercial_automation.consents_confirm',
            // Q1-8 (Enmienda Q1-8 del H9): registrar una queja presencial o por teléfono es un dato
            // personal («esta persona se quejó») y calla el contacto automático 30 días: solo Super
            // Admin por defecto, como las llaves vecinas; se reparte a mano a quien atiende en recepción.
            'commercial_automation.complaints_record',
            // Q1-8 (B1 de la revisión de API): descartar una queja de la IA SUELTA su freno (vuelven los
            // mensajes comerciales y de cobranza): solo Super Admin por defecto, como `release`.
            'commercial_automation.complaints_dismiss',
            // Plantillas de WhatsApp de Meta desde el CRM (L9-96, PLANTILLAS_META_PLAN
            // §5.10): enviar crea plantillas reales en la cuenta de WhatsApp del gimnasio
            // (irreversible) y da fe de lo que Meta responde. Solo Super Admin por defecto.
            'ultron.meta_templates_submit',
            // Corregir medio o importe de un cobro y devolver dinero (de un
            // cobro o de una venta): dinero que sale de la caja o que cambia de
            // medio en un arqueo. Llegan nuevas y se reparten a mano.
            ...self::SUPER_ADMIN_ONLY_BY_DEFAULT,
            // Transferir membresías: mueve una vigencia pagada de una persona
            // a otra. Solo Super Admin por defecto; el propietario la asigna
            // por rol desde Configuración → Usuarios y roles.
            self::MEMBERS_TRANSFER_MEMBERSHIP,
            // Archivar y reactivar planes: retira o devuelve un plan a la venta.
            // Solo Super Admin por defecto; el propietario decide a quién darla.
            self::PLANS_ARCHIVE,
            // PT-14: el nombre y los beneficios de un plan que se ofrece fuera, y
            // ponerlo a la venta. Solo Super Admin por defecto; el propietario la
            // asigna en Usuarios y roles.
            self::PLANS_COMMERCIAL_TEXT,
            // Centro de Operaciones de ULTRON (contrato 01-12-2026, §5.4): decide
            // a quién atiende ULTRON, su freno y el modo General. Solo Super Admin
            // (el propietario) por defecto; se reparten a mano desde Roles.
            ...self::ULTRON_OPERATIONS_KEYS,
        ]));

        /*
         * RECEPCIÓN. El mostrador: atiende, cobra y consulta. Puede abrir y
         * cerrar las dos cajas porque es quien está delante cuando alguien paga
         * —un batido o una mensualidad—, pero no supervisa turnos ajenos ni
         * registra arqueos físicos.
         *
         * Fuera queda todo lo que no necesita para atender: ganancias,
         * auditoría, roles, usuarios, integraciones, facturación electrónica,
         * moderación y seguridad de plataforma. Y fuera queda `payments.backdate`:
         * cobra y programa inicios futuros, pero fechar una membresía en el
         * pasado —que puede dejar al socio vencido al registrarlo— se concede a
         * mano desde la pantalla de Roles.
         */
        $recepcion = [
            'members.view', 'members.create',
            'plans.view',
            'payments.view', 'payments.create',
            'cash.products.view', 'cash.products.operate',
            'cash.gym.view', 'cash.gym.operate',
            'inventory.view',
            // Cuentas por cobrar: el mostrador es quien fía y quien cobra el
            // saldo cuando la persona vuelve. Es exactamente su trabajo.
            'receivables.view', 'receivables.create', 'receivables.operate',
            // El piso de los entrenadores: lo cobra quien está en el mostrador
            // cuando el entrenador se acerca. Pactar cuánto cuesta, no.
            'commissions.view', 'commissions.charge',
            // Recepción gestiona inscripciones a clases desde el mostrador:
            // las ve y las hace, con las mismas reglas que la app. Crear y
            // editar horarios no (eso es `classes.manage`).
            'classes.view', 'classes.enroll',
            'support.view',
            // Agenda de valoraciones: el mostrador agenda, mueve y cancela citas
            // de todos los entrenadores. No las cierra (eso es del entrenador),
            // ni configura la agenda ni la disponibilidad.
            'valuations.view', 'valuations.view_all', 'valuations.create',
            'valuations.update', 'valuations.cancel',
            // SIN moderación, ni siquiera lectura. ModerationPermission se la
            // concedía, pero el rol base de recepción es atención y cobro; si
            // alguna recepcionista debe revisar comunidad, se le concede
            // explícitamente desde la pantalla de Roles.
            // Alias del vocabulario anterior, para no romper nada que aún lo
            // nombre. Equivale a cash.products.*, no concede nada nuevo.
            self::CAJA_VIEW, self::CAJA_SELL,
        ];

        /*
         * ENTRENADOR. Según lo que hace hoy en el CRM: rutinas, ejercicios,
         * clases y la ficha de los socios que atiende. No cobra, no toca caja
         * y no administra nada.
         */
        $entrenador = [
            'members.view',
            'routines.view', 'routines.manage',
            'classes.view', 'classes.manage',
            'trainers.view',
            // Su agenda de valoraciones: SOLO la suya (`view` sin `view_all`,
            // acotado por `admins.trainer_id`), y lo que hace con la cita
            // delante: confirmar, iniciar, completar o marcar ausencia.
            'valuations.view', 'valuations.complete',
        ];

        /*
         * ADMINISTRATIVO. Sin perfil operativo: su alcance es la moderación de
         * comunidad. ModerationPermission le concede revisar y asignar, así que
         * la puerta exterior tiene que dejarle pasar a esas rutas; qué puede
         * hacer una vez dentro lo sigue decidiendo aquel mapa, que es más
         * estricto. Sin esto, activar el enforcement le habría quitado en
         * silencio el único trabajo que tiene en el CRM.
         */
        $administrativo = [
            'moderation.view',
            'moderation.manage',
            // Consulta de la agenda de valoraciones de todos, sin operarla.
            'valuations.view', 'valuations.view_all',
        ];

        return [
            Admin::ROLE_SUPER_ADMIN => self::all(),
            Admin::ROLE_ADMINISTRADOR => $administrador,
            Admin::ROLE_ADMINISTRATIVO => $administrativo,
            Admin::ROLE_RECEPCION => $recepcion,
            self::ROLE_ENTRENADOR => $entrenador,
        ];
    }

    /**
     * Permisos efectivos de un admin.
     *
     * Falla CERRADO en los dos bordes: un admin inactivo o de rol desconocido no
     * obtiene nada, y una credencial sin persona detrás obtiene solo lectura.
     *
     * Sobre el mapa del código se aplica la política PERSISTIDA
     * ({@see RolePermissionPolicy}), que es lo que edita Configuración → Roles.
     * Con la tabla vacía el resultado es idéntico al de antes: la persistencia
     * añade excepciones, no reemplaza la política base.
     *
     * @return list<string>
     */
    public static function forAdmin(?Admin $admin): array
    {
        if (! $admin instanceof Admin) {
            // Token compartido de automatizaciones: nunca cobra ni mueve stock.
            return self::readOnly();
        }

        if (! $admin->isActive()) {
            return [];
        }

        $policy = app(RolePermissionPolicy::class);
        $permissions = $policy->effectiveFor($admin->role);

        // Delegación acotada al editor de Campañas: conserva el rol y todas
        // sus otras facultades. No concede VIEW, aprobar, publicar ni enviar;
        // tampoco sortea una revocación explícita del rol.
        if (in_array(self::STRATEGY_VIEW_PERMISSION, $permissions, true)
            && ! in_array(self::STRATEGY_EDIT_PERMISSION, $permissions, true)
            && self::isIndividuallyListed($admin, 'iron_crm.strategy_editor_admin_uuids')
            && ! $policy->explicitlyDenies($admin->role, self::STRATEGY_EDIT_PERMISSION)) {
            $permissions[] = self::STRATEGY_EDIT_PERMISSION;
        }

        // Preparación de contactos/canarios, separada de confirmar o autorizar.
        // La lista vacía conserva exactamente las facultades anteriores.
        if (in_array(self::STRATEGY_VIEW_PERMISSION, $permissions, true)
            && self::isIndividuallyListed($admin, 'iron_crm.outreach_preparer_admin_uuids')) {
            foreach (['commercial_automation.consents_record', 'ultron.canary_manage'] as $permission) {
                if (! in_array($permission, $permissions, true) && ! $policy->explicitlyDenies($admin->role, $permission)) {
                    $permissions[] = $permission;
                }
            }
        }

        return $permissions;
    }

    private static function isIndividuallyListed(Admin $admin, string $configKey): bool
    {
        $uuids = config($configKey, []);
        if (! is_array($uuids) || ! array_is_list($uuids) || count($uuids) > 20) {
            return false;
        }

        // Se valida también la config cacheada/inyectada: un valor mal formado
        // nunca se convierte en una lista permisiva por coerción de tipos.
        $valid = [];
        foreach ($uuids as $uuid) {
            if (! is_string($uuid)
                || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $uuid) !== 1) {
                return false;
            }
            $valid[] = strtolower($uuid);
        }

        return is_string($admin->uuid) && in_array(strtolower($admin->uuid), $valid, true);
    }

    /**
     * Permisos por defecto de un rol, tal y como los define el CÓDIGO, sin
     * aplicar la política persistida. Lo usa la propia política como base y la
     * pantalla de Roles para poder mostrar qué se ha cambiado respecto a esto.
     *
     * @return list<string>
     */
    public static function defaultsFor(string $role): array
    {
        return self::byRole()[$role] ?? [];
    }

    /**
     * Nombre CANÓNICO de un permiso: los legados se resuelven a su equivalente
     * nuevo.
     *
     * Es una identidad, no un "o": `caja.sell` y `cash.products.operate` son el
     * MISMO permiso con dos nombres. Tratarlos como dos permisos que se conceden
     * mutuamente haría que revocar uno no sirviera de nada, porque el otro lo
     * devolvería — justo el agujero que esto evita.
     */
    public static function canonical(string $permission): string
    {
        return self::ALIASES[$permission] ?? $permission;
    }

    public static function allows(?Admin $admin, string $permission): bool
    {
        return in_array(
            self::canonical($permission),
            array_map(self::canonical(...), self::forAdmin($admin)),
            true,
        );
    }
}
