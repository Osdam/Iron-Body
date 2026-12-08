<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ClassController;
use App\Http\Controllers\Api\RoutineController;
use App\Http\Controllers\Api\TrainerController;
use App\Http\Controllers\Api\GymEquipmentController;
use App\Http\Controllers\Api\AppStoreController;
use App\Http\Controllers\Api\Admin\InventoryController;
use App\Http\Controllers\Api\Admin\ProductController;
use App\Http\Controllers\Api\Admin\CajaController;
use App\Http\Controllers\Api\Admin\ReceivableController;
use App\Http\Controllers\Api\Admin\CashShiftController;
use App\Http\Controllers\Api\Admin\RolePermissionController;
use App\Http\Controllers\Api\Admin\EarningsController;
use App\Http\Controllers\Api\Admin\BillingQuoteController;
use App\Http\Controllers\Api\Admin\BillingTaxController;
use App\Http\Controllers\Api\Admin\ElectronicInvoiceController;
use App\Http\Controllers\Api\Admin\FiscalProfileController;
use App\Http\Controllers\Api\Admin\ReportsOverviewController;
use App\Http\Controllers\Api\Admin\IronCrmAiController;
use App\Http\Controllers\Api\ExerciseController;
use App\Http\Controllers\Api\AppClassController;
use App\Http\Controllers\Api\AppExerciseController;
use App\Http\Controllers\Api\AppPaymentController;
use App\Http\Controllers\Api\WompiPaymentController;
use App\Http\Controllers\Api\WompiWebhookController;
use App\Http\Controllers\Api\AppRoutineController;
use App\Http\Controllers\Api\AppWorkoutSessionController;
use App\Http\Controllers\Api\Admin\MemberIdentityReviewController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\MemberRegistrationController;
use App\Http\Controllers\Api\MemberContractController;
use App\Http\Controllers\Api\Admin\ContractAdminController;
use App\Http\Controllers\Api\MemberRoutineController;
use App\Http\Controllers\Api\MemberTrainerController;
use App\Http\Controllers\Api\AppNutritionController;
use App\Http\Controllers\Api\MembershipPlanController;
use App\Http\Controllers\Api\IronAiController;
use App\Http\Controllers\Api\IronAiConversationController;
use App\Http\Controllers\Api\IronAiMediaController;
use App\Http\Controllers\Api\IronAiRealtimeController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\TurnstileController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\StoriesController;
use App\Http\Controllers\Api\FirebaseAuthController;
use App\Http\Controllers\Api\WeeklyStreakController;
use App\Http\Controllers\Api\Admin\WeeklyStreakAdminController;
use App\Http\Controllers\Api\ProgressController;
use App\Http\Controllers\Api\PhysicalEvaluationController;
use App\Http\Controllers\Api\Admin\PhysicalEvaluationAdminController;
use App\Http\Controllers\Api\NutritionController;
use App\Http\Controllers\Api\Admin\NutritionAdminController;
use App\Http\Controllers\Api\IronAiContextController;
use App\Http\Controllers\Api\AppNotificationController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\NotificationPreferenceController;
use App\Http\Controllers\Crm\NotificationController as AdminNotificationController;
use App\Models\Member;
use Illuminate\Http\Request;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Models\MyClass;

Route::bind('member', function (string $value): Member {
    // El parámetro {member} acepta id numérico o member_uuid (UUID). En
    // PostgreSQL la columna `member_uuid` es de tipo UUID y no acepta enteros:
    // hay que ramificar por formato antes de consultar para no provocar
    // SQLSTATE[22P02].
    if (\Illuminate\Support\Str::isUuid($value)) {
        return Member::where('member_uuid', $value)->firstOrFail();
    }
    if (ctype_digit($value)) {
        return Member::where('id', (int) $value)->firstOrFail();
    }
    abort(404);
});

Route::get('/health', function () {
    return response()->json([
        'message' => 'Backend Laravel conectado',
        'status' => 'ok',
        'timestamp' => now()->toIso8601String(),
    ]);
});

// Login del panel/CRM (email + contraseña). `login` es público (ProtectAdminPaths
// lo excluye del blindaje global); `me` y `logout` exigen sesión admin.
Route::prefix('admin/auth')->group(function (): void {
    Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:8,1');

    Route::middleware('auth.admin')->group(function (): void {
        Route::get('me', [AdminAuthController::class, 'me']);
        Route::post('logout', [AdminAuthController::class, 'logout']);
    });
});

/*
 * Dashboard del CRM: los contadores que CADA administrador tiene derecho a ver.
 *
 * Antes devolvía las cinco cifras a quien tuviera `reports.view`, y como es la
 * pantalla de inicio, recepción recibía un 403 nada más entrar y se quedaba sin
 * portada. Darle `reports.view` habría sido peor: ese permiso abre además los
 * informes y el detalle de ingresos.
 *
 * Así que se acota la RESPUESTA en vez de la puerta. Cada cifra se devuelve solo
 * si quien pregunta ya puede ver ese dominio —los cuatro contadores no dicen
 * nada que recepción no obtenga listando socios, planes, pagos o clases—, y
 * `revenue`, que es la facturación histórica del negocio, sigue exigiendo
 * `reports.view`. Un campo ausente no es un cero: el CRM no pinta esa tarjeta.
 */
Route::middleware('auth.admin')->get('/dashboard', function (Request $request) {
    $admin = \App\Support\Access\AdminActor::from($request);
    $puede = fn (string $permiso): bool => $admin !== null
        && \App\Support\Access\CrmPermission::allows($admin, $permiso);

    /*
     * INGRESO TOTAL, con la definición de «Ingresos totales» de Analítica
     * (ReportsOverviewController::paymentKpis), que es la de CashReceipts:
     * cobros que entraron y no son el asiento de devengo de un plan a plazos,
     * más los abonos aplicados, menos lo devuelto.
     *
     * Ojo con el vocabulario, que ya costó una corrección: esto sumaba solo el
     * literal 'paid' y Analítica PAID_STATUSES. Y después seguía sumando
     * `payments` a secas: el contrato de un plan a plazos contaba entero el día
     * de la venta y sus abonos nunca. Eran dos «ingreso total» distintos para
     * el mismo negocio; DashboardRevenueTest comprueba que ahora son uno.
     */
    $ingresoTotal = static function (): float {
        $recibos = app(\App\Services\Caja\CashReceipts::class);
        // Pagados y devueltos: los dos ENTRARON. Lo devuelto se resta abajo,
        // con su propia fila de `cash_refunds`, igual que en Analítica.
        $entraron = [...\App\Http\Controllers\Api\PaymentController::PAID_STATUSES, 'refunded', 'reembolsado', 'reembolsada'];

        $cobros = (float) $recibos->cashPayments()
            ->whereRaw('LOWER(payments.status) IN ('.implode(', ', array_fill(0, count($entraron), '?')).')', $entraron)
            ->sum('payments.amount');
        // Las dos cajas, como Analítica: la portada resume el negocio entero.
        $abonos = (float) $recibos->appliedInstallments()->sum('receivable_payments.amount');
        $devuelto = (float) \App\Models\CashRefund::query()->where('refundable_type', Payment::class)->sum('amount');

        return round($cobros + $abonos - $devuelto, 2);
    };

    $cifras = [
        'users' => $puede('members.view') ? User::count() : null,
        'active_plans' => $puede('plans.view') ? Plan::where('active', true)->count() : null,
        'payments' => $puede('payments.view') ? Payment::count() : null,
        'revenue' => $puede('reports.view') ? $ingresoTotal() : null,
        'classes' => $puede('classes.view') ? MyClass::where('status', 'active')->count() : null,
    ];

    // Se filtra por `!== null` y no por vacío: un contador en cero es un dato
    // legítimo y debe llegar, mientras que ausente significa "no te compete".
    return response()->json(array_filter($cifras, static fn ($v) => $v !== null));
});

// Gestión de usuarios del CRM (PII de miembros): blindado para administración.
Route::middleware('auth.admin')->group(function (): void {
    // Vale de corta vida para abrir los streams SSE. Se pide con la cabecera
    // Authorization, así que el token de sesión nunca viaja por la URL.
    Route::get('admin/stream-ticket', [\App\Http\Controllers\Api\Admin\StreamTicketController::class, 'issue']);

    Route::get('users', [UserController::class, 'index']);
    Route::post('users', [UserController::class, 'store']);
    Route::get('users/{user}', [UserController::class, 'show']);
    // CONGELAR la membresía: para el reloj y guarda los días que quedan. Exige
    // su propio permiso (`members.freeze`), no el de editar la ficha: mueve la
    // vigencia que el socio ya pagó.
    Route::post('users/{user}/freeze', [\App\Http\Controllers\Api\Admin\MembershipFreezeController::class, 'freeze'])
        ->whereNumber('user');
    Route::post('users/{user}/resume', [\App\Http\Controllers\Api\Admin\MembershipFreezeController::class, 'resume'])
        ->whereNumber('user');
    // TRANSFERIR la membresía a otra persona: la titular cede lo que le queda
    // del periodo de un cobro, sin cobro nuevo. Permiso propio
    // (`members.transfer_membership`), también para la vista previa; el
    // historial de la ficha, con `members.view`. Ver
    // docs/ops/TRANSFERENCIA-DE-MEMBRESIAS.md.
    Route::get('users/{user}/membership-transfer/preview', [\App\Http\Controllers\Api\Admin\MembershipTransferController::class, 'preview'])
        ->whereNumber('user');
    Route::post('users/{user}/membership-transfer', [\App\Http\Controllers\Api\Admin\MembershipTransferController::class, 'store'])
        ->whereNumber('user');
    Route::get('users/{user}/membership-transfers', [\App\Http\Controllers\Api\Admin\MembershipTransferController::class, 'index'])
        ->whereNumber('user');
    Route::post('membership-transfers/{transfer}/revert', [\App\Http\Controllers\Api\Admin\MembershipTransferController::class, 'revert'])
        ->whereNumber('transfer');
    // ACCESO del socio: si puede entrar ahora y cuántas entradas le quedan en un
    // plan por consumo. Es la misma respuesta que usa el terminal de recepción,
    // para que el mostrador y la puerta no puedan decir cosas distintas.
    Route::get('users/{user}/access', [\App\Http\Controllers\Api\Admin\MembershipAdjustmentController::class, 'show'])
        ->whereNumber('user');
    // SUMAR días o entradas a mano: dinero del gimnasio, permiso aparte.
    Route::post('users/{user}/adjustments', [\App\Http\Controllers\Api\Admin\MembershipAdjustmentController::class, 'store'])
        ->whereNumber('user');
    // ACCESO DE EMPLEADO: entrar a entrenar porque trabaja aquí, sin plan y sin
    // cobro. Es una puerta distinta de la membresía y se apaga el día que la
    // persona se va, así que también es un permiso distinto.
    Route::get('users/{user}/employee-access', [\App\Http\Controllers\Api\Admin\EmployeeAccessController::class, 'show'])
        ->whereNumber('user');
    Route::put('users/{user}/employee-access', [\App\Http\Controllers\Api\Admin\EmployeeAccessController::class, 'store'])
        ->whereNumber('user');
    Route::delete('users/{user}/employee-access', [\App\Http\Controllers\Api\Admin\EmployeeAccessController::class, 'destroy'])
        ->whereNumber('user');
    // Registrarla como empleada: perfil en Personal y puerta vinculada, de una
    // vez (contrato §7.6.4). Una puerta nueva solo nace aquí.
    Route::post('users/{user}/employee-registration', [\App\Http\Controllers\Api\Admin\EmployeeAccessController::class, 'register'])
        ->whereNumber('user');
    // Cambios confirmados de membresías y planes para el CRM abierto.
    Route::get('admin/memberships/stream', [\App\Http\Controllers\Api\Admin\MembershipRealtimeController::class, 'stream']);
    // MEJORAR DE PLAN a mitad de periodo: cobro y vigencia los calcula el servidor.
    Route::get('users/{user}/plan-upgrade', [\App\Http\Controllers\Api\Admin\PlanUpgradeController::class, 'preview'])
        ->whereNumber('user');
    Route::post('users/{user}/plan-upgrade', [\App\Http\Controllers\Api\Admin\PlanUpgradeController::class, 'store'])
        ->whereNumber('user');
    Route::get('users/{user}/plan-features', [UserController::class, 'planFeatures']);
    Route::patch('users/{user}', [UserController::class, 'update']);
    Route::put('users/{user}', [UserController::class, 'update']);
    Route::delete('users/{user}', [UserController::class, 'destroy']);
});

// ── Acceso al portal profesional (entrenadores) — OTP por SMS ─────────────────
// Capa nueva que REUSA el motor OTP/Twilio. Tras el feature flag
// `trainer_auth_enabled` (404 si está apagado). `access` responde de forma
// uniforme para no filtrar qué documentos corresponden a entrenadores.
Route::middleware('trainer.feature:trainer_auth_enabled')->prefix('trainer/auth')->group(function (): void {
    Route::post('access', [\App\Http\Controllers\Api\TrainerAuthController::class, 'access'])->middleware('throttle:6,1');
    Route::post('verify', [\App\Http\Controllers\Api\TrainerAuthController::class, 'verify'])->middleware('throttle:10,1');
    Route::post('resend', [\App\Http\Controllers\Api\TrainerAuthController::class, 'resend'])->middleware('throttle:6,1');
    // Acceso de PRUEBAS sin OTP (gated por TRAINER_OTP_DEV_BYPASS; 404 si off).
    Route::post('dev-login', [\App\Http\Controllers\Api\TrainerAuthController::class, 'devLogin'])->middleware('throttle:10,1');

    // Login facial en tablet (pre-sesión; gated por TRAINER_FACE_LOGIN_ENABLED).
    Route::get('face/roster', [\App\Http\Controllers\Api\TrainerAuthController::class, 'faceRoster'])->middleware('throttle:30,1');
    Route::post('face/login', [\App\Http\Controllers\Api\TrainerAuthController::class, 'faceLogin'])->middleware('throttle:20,1');

    // Requieren sesión profesional vigente.
    Route::middleware('auth.trainer')->group(function (): void {
        Route::get('me',                [\App\Http\Controllers\Api\TrainerAuthController::class, 'me']);
        Route::get('bootstrap',         [\App\Http\Controllers\Api\TrainerAuthController::class, 'bootstrap']);
        Route::post('biometric-unlock', [\App\Http\Controllers\Api\TrainerAuthController::class, 'biometricUnlock'])->middleware('throttle:20,1');
        // Enrolamiento del rostro del entrenador (calculado on-device).
        Route::post('face/enroll',      [\App\Http\Controllers\Api\TrainerAuthController::class, 'enrollFace'])->middleware('throttle:10,1');
        // Canal SSE del portal: empuja cambios de los clientes del entrenador.
        Route::get('realtime',          [\App\Http\Controllers\Api\Trainer\TrainerRealtimeController::class, 'stream']);
        // Cierre de sesión EN EL SERVIDOR (tablet compartida).
        Route::post('logout',           [\App\Http\Controllers\Api\TrainerAuthController::class, 'logout']);
    });
});

// ── Kiosko de personal: jornada laboral, enrolamiento y dispositivos ──────────
// Contrato: docs/asistencia-laboral/CONTRATO.md. Sin sesión de persona: la
// persona se verifica en cada operación (rostro o código de un administrador)
// y el DISPOSITIVO firma cada petición con su clave no exportable
// (`device.signed`). Vincular un dispositivo exige el código que genera un
// administrador en el CRM; pedir un desafío solo identifica al dispositivo.
Route::prefix('kiosk')->middleware('throttle:kiosk')->group(function (): void {
    Route::post('device/register', [\App\Http\Controllers\Api\Kiosk\KioskDeviceController::class, 'register'])->middleware('throttle:kiosk-register');
    Route::post('device/challenge', [\App\Http\Controllers\Api\Kiosk\KioskDeviceController::class, 'challenge']);

    Route::middleware('device.signed')->group(function (): void {
        Route::get('device/status', [\App\Http\Controllers\Api\Kiosk\KioskDeviceController::class, 'status']);
        Route::post('employees/identify', [\App\Http\Controllers\Api\Kiosk\KioskEmployeeController::class, 'identify'])->middleware('throttle:kiosk-identify');
        Route::get('employees/roster', [\App\Http\Controllers\Api\Kiosk\KioskEmployeeController::class, 'roster']);
        Route::post('verify', [\App\Http\Controllers\Api\Kiosk\KioskVerificationController::class, 'verify']);
        Route::post('verify-code', [\App\Http\Controllers\Api\Kiosk\KioskVerificationController::class, 'verifyCode']);
        Route::post('workday/clock-in', [\App\Http\Controllers\Api\Kiosk\KioskWorkdayController::class, 'clockIn']);
        Route::post('workday/clock-out', [\App\Http\Controllers\Api\Kiosk\KioskWorkdayController::class, 'clockOut']);
        Route::post('enrollment/start', [\App\Http\Controllers\Api\Kiosk\KioskEnrollmentController::class, 'start']);
        Route::post('enrollment/complete', [\App\Http\Controllers\Api\Kiosk\KioskEnrollmentController::class, 'complete']);
        // PIN personal: segundo factor cuando el rostro no basta (contrato §10.2).
        Route::post('pin/setup', [\App\Http\Controllers\Api\Kiosk\KioskPinController::class, 'setup']);
    });
});

// Espacios disponibles para el miembro autenticado (cuentas dobles). No revela
// nada al miembro normal (ver MemberWorkspaceController).
Route::middleware('auth.member')->get('member/workspaces', [\App\Http\Controllers\Api\MemberWorkspaceController::class, 'index']);

// ── Valoraciones profesionales — portal del entrenador ────────────────────────
// Autorización compuesta: feature flag + auth.trainer + permiso por acción +
// asignación/propiedad (en el controlador). Una valoración enviada es inmutable.
Route::middleware(['trainer.feature:professional_assessments_enabled', 'auth.trainer'])->prefix('trainer')->group(function (): void {
    $pa = \App\Http\Controllers\Api\Trainer\ProfessionalAssessmentController::class;
    // Miembros asignados al entrenador (home profesional).
    Route::get('members', [\App\Http\Controllers\Api\Trainer\TrainerMembersController::class, 'index'])
        ->middleware('trainer.can:members.view_assigned');
    // Detalle del miembro autorizado (perfil + última valoración).
    Route::get('members/{member}', [\App\Http\Controllers\Api\Trainer\TrainerMembersController::class, 'show'])
        ->whereNumber('member')->middleware('trainer.can:members.view_assigned');
    Route::get('members/{member}/assessments',  [$pa, 'index'])->middleware('trainer.can:assessments.view');
    Route::post('members/{member}/assessments', [$pa, 'store'])->middleware('trainer.can:assessments.create');
    Route::get('assessments/{assessment}',          [$pa, 'show'])->middleware('trainer.can:assessments.view');
    Route::put('assessments/{assessment}',          [$pa, 'update'])->middleware('trainer.can:assessments.update_draft');
    Route::post('assessments/{assessment}/submit',  [$pa, 'submit'])->middleware('trainer.can:assessments.submit');
    Route::post('assessments/{assessment}/amend',   [$pa, 'amend'])->middleware('trainer.can:assessments.amend');
});

// ── Valoraciones profesionales — vista de SOLO LECTURA del miembro ────────────
Route::middleware(['trainer.feature:professional_assessments_enabled', 'auth.member', 'membership.benefits'])->group(function (): void {
    $ma = \App\Http\Controllers\Api\MemberAssessmentController::class;
    Route::get('member/assessments',                 [$ma, 'index']);
    Route::get('member/assessments/{uuid}',          [$ma, 'show']);
    Route::post('member/assessments/{uuid}/ack',     [$ma, 'acknowledge']);
});

// ── Guías nutricionales — portal del entrenador ───────────────────────────────
// Bandera PROPIA (`trainer_nutrition_guides_enabled`), no la de valoraciones:
// son funcionalidades hermanas pero independientes. Misma composición de
// autorización que las valoraciones: flag + auth.trainer + permiso por acción +
// asignación/propiedad en el controlador. Una guía publicada es inmutable.
Route::middleware(['trainer.feature:trainer_nutrition_guides_enabled', 'auth.trainer'])->prefix('trainer')->group(function (): void {
    $ng = \App\Http\Controllers\Api\Trainer\NutritionGuideController::class;
    Route::get('members/{member}/nutrition-guides',         [$ng, 'index'])->middleware('trainer.can:nutrition_guides.view');
    // Qué se copiaría de la última valoración, ANTES de copiarlo.
    Route::get('members/{member}/nutrition-guides/prefill', [$ng, 'prefill'])->middleware('trainer.can:nutrition_guides.create');
    Route::post('members/{member}/nutrition-guides',        [$ng, 'store'])->middleware('trainer.can:nutrition_guides.create');
    Route::get('nutrition-guides/{guide}',                  [$ng, 'show'])->middleware('trainer.can:nutrition_guides.view');
    Route::put('nutrition-guides/{guide}',                  [$ng, 'update'])->middleware('trainer.can:nutrition_guides.update_draft');
    Route::post('nutrition-guides/{guide}/publish',         [$ng, 'publish'])->middleware('trainer.can:nutrition_guides.publish');
    Route::post('nutrition-guides/{guide}/amend',           [$ng, 'amend'])->middleware('trainer.can:nutrition_guides.amend');
    Route::post('nutrition-guides/{guide}/void',            [$ng, 'void'])->middleware('trainer.can:nutrition_guides.amend');

    // ── Plan integral: una evaluación, dos borradores ────────────────────────
    // Generar cuesta dinero por uso, así que tiene su propia llave. Publicar la
    // rutina reutiliza `routines.assign`, que es lo que significa: ponérsela al
    // socio. El miembro llega por la RUTA y se comprueba contra sus
    // asignaciones activas; un member_id en el cuerpo no se mira.
    Route::post('members/{member}/integral-plan/generate', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'generate'])
        ->whereNumber('member')->middleware('trainer.can:plans.generate');
    Route::post('routines/{routine}/publish', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'publishRoutine'])
        ->whereNumber('routine')->middleware('trainer.can:routines.assign');
    Route::get('members/{member}/routines', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'memberRoutines'])
        ->whereNumber('member')->middleware('trainer.can:routines.assign');
    // Retirar es lo contrario de publicar, no de crear: el mismo permiso.
    Route::post('routines/{routine}/retire', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'retireRoutine'])
        ->whereNumber('routine')->middleware('trainer.can:routines.assign');
    // Regenerar una propuesta de recuperación con lo que el entrenador confirmó
    // con el socio: publica por `routines.assign` y genera, así que las dos llaves.
    Route::post('routines/{routine}/recovery/regenerate', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'regenerateRecovery'])
        ->whereNumber('routine')->middleware(['trainer.can:routines.assign', 'trainer.can:plans.generate']);

    // Revisar y corregir el borrador antes de entregarlo. El catálogo es el
    // MISMO que ve Iron IA: un segundo catálogo dejaría al entrenador eligiendo
    // ejercicios que el generador nunca propondría, y al revés.
    Route::get('routines/{routine}', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'showRoutine'])
        ->whereNumber('routine')->middleware('trainer.can:routines.assign');
    Route::put('routines/{routine}/exercises', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'updateRoutineExercises'])
        ->whereNumber('routine')->middleware('trainer.can:routines.assign');
    // «Organizar automáticamente»: vista previa del reparto por días, sin escribir.
    Route::post('routines/{routine}/organize', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'organizeRoutine'])
        ->whereNumber('routine')->middleware('trainer.can:routines.assign');
    Route::get('exercises', [\App\Http\Controllers\Api\Trainer\IntegralPlanController::class, 'exercises'])
        ->middleware('trainer.can:routines.assign');
});

// ── Guías nutricionales — vista de SOLO LECTURA del socio ─────────────────────
Route::middleware(['trainer.feature:trainer_nutrition_guides_enabled', 'auth.member', 'membership.benefits'])->group(function (): void {
    $mg = \App\Http\Controllers\Api\MemberNutritionGuideController::class;
    Route::get('member/nutrition-guide',                 [$mg, 'current']);
    Route::get('member/nutrition-guides',                [$mg, 'index']);
    Route::get('member/nutrition-guides/{uuid}',         [$mg, 'show']);
    Route::post('member/nutrition-guides/{uuid}/ack',    [$mg, 'acknowledge']);
});

// ── Clases y asistencia — entrenador funcional ────────────────────────────────
// Feature flag + auth.trainer + permiso por acción + propiedad de la clase
// (en el controlador). Un entrenador solo gestiona SUS clases.
Route::middleware(['trainer.feature:trainer_classes_enabled', 'auth.trainer'])->prefix('trainer')->group(function (): void {
    $tc = \App\Http\Controllers\Api\Trainer\TrainerClassController::class;
    Route::get('classes',                      [$tc, 'index'])->middleware('trainer.can:classes.view');
    Route::get('classes/{class}',              [$tc, 'show'])->middleware('trainer.can:classes.view');
    Route::post('classes/{class}/attendance',  [$tc, 'markAttendance'])->middleware('trainer.can:attendance.create');
    Route::put('classes/{class}/attendance',   [$tc, 'correctAttendance'])->middleware('trainer.can:attendance.update');
    // Inicio / fin REAL de la clase (con rostro). Mismo permiso de asistencia.
    Route::post('classes/{class}/start',       [$tc, 'startSession'])->middleware('trainer.can:attendance.create');
    Route::post('classes/{class}/end',         [$tc, 'endSession'])->middleware('trainer.can:attendance.create');
});

// ── Login de miembros existentes (OTP por SMS) — PÚBLICO ──────────────────────
// El login NO debe quedar detrás de `member.registration.token`: bloquearlo con
// ese secreto dejaba caer todo el ingreso de la app (503 en producción si el
// token no está configurado). La seguridad la dan el OTP/retos + el throttle por
// IP (fuerza bruta / coste de SMS) + el límite por reto (otp.max_attempts).
// Throttle por IP: acota fuerza bruta de OTP y spam/coste de SMS.
Route::post('members/login', [AuthController::class, 'login'])
    ->middleware('throttle:6,1');
Route::post('members/login/verify', [AuthController::class, 'verifyOtp'])
    ->middleware('throttle:10,1');
Route::post('members/login/resend', [AuthController::class, 'resendOtp'])
    ->middleware('throttle:4,1');
// Tercer factor: reconocimiento facial del titular (match on-device).
Route::post('members/login/face-reference', [AuthController::class, 'faceReference']);
Route::post('members/login/face-verify', [AuthController::class, 'faceVerify']);
// Re-enrolamiento biométrico cross-platform (gated por OTP + token de un solo uso).
Route::post('members/login/face-reenroll/request', [AuthController::class, 'faceReenrollRequest'])
    ->middleware('throttle:6,1');
Route::post('members/login/face-reenroll/confirm', [AuthController::class, 'faceReenrollConfirm'])
    ->middleware('throttle:10,1');
Route::post('members/login/face-reenroll/complete', [AuthController::class, 'faceReenrollComplete'])
    ->middleware('throttle:6,1');
Route::post('members/biometric-unlock', [AuthController::class, 'biometricUnlock']);
// Login adaptativo (Bloque 3b): canje del ticket de desbloqueo local.
Route::post('members/login/trusted-unlock', [AuthController::class, 'trustedUnlock'])
    ->middleware('throttle:10,1');

// ── Registro / alta administrativa de miembros — gated por token de registro ──
// Estos SÍ requieren el secreto `member.registration.token`. OJO: ese secreto va
// compilado dentro de la APK pública y se extrae, así que este grupo es, a
// efectos de seguridad, PÚBLICO. Quién puede tocar qué ficha lo decide
// MemberRegistrationController: nunca una ficha activa, suspendida o eliminada,
// y por {member} solo un alta en curso que acaba de pasar por register.
//
// `members/incomplete` ya NO está aquí: es el listado del CRM (nombre, correo,
// documento y teléfono de cada alta a medias) y vive en la ruta espejo con
// auth.admin de más abajo. La app nunca lo llamó.
//
// Cupos por red, en cubos propios (ver limitadoresDelRegistroPublico() en
// AppServiceProvider): register, los pasos por {member} y el DELETE.
Route::middleware('member.registration.token')->group(function () {
    Route::post('members/register', [MemberRegistrationController::class, 'register'])
        ->middleware('throttle:member-register');
    Route::middleware('throttle:member-register-steps')->group(function () {
        Route::post('members/{member}/identity', [MemberRegistrationController::class, 'identity']);
        Route::post('members/{member}/legal-consent', [MemberRegistrationController::class, 'legalConsent']);
        Route::post('members/{member}/signature', [MemberRegistrationController::class, 'signature']);
        Route::post('members/{member}/biometric', [MemberRegistrationController::class, 'biometric']);
        // Biometría OPCIONAL: el usuario puede omitirla al crear cuenta (Apple).
        Route::post('members/{member}/biometric-skip', [MemberRegistrationController::class, 'skipBiometric']);
    });
    // Ya no borra nada (la APK nunca la llamó): siempre 409. El borrado de
    // verdad es del CRM (admin/members/{member}).
    Route::delete('members/{member}', [MemberRegistrationController::class, 'discardRegistration'])
        ->middleware('throttle:member-register-discard');
});

// ── Registros incompletos — CRM (sesión admin) ────────────────────────────────
// El CRM manda el token de SESIÓN ADMIN, no el secreto de registro: contra
// `members/incomplete` recibía 401 y el interceptor cerraba la sesión ("tu sesión
// expiró") justo al abrir Miembros. Estas rutas espejo se validan con auth.admin.
Route::middleware('auth.admin')->group(function (): void {
    Route::get('admin/members/incomplete', [MemberRegistrationController::class, 'incomplete']);
    Route::delete('admin/members/{member}', [MemberRegistrationController::class, 'destroy']);
    // Revisión manual de identidad: el estado "Revisión manual" solo tiene
    // sentido si alguien puede MIRAR las capturas. Se sirven desde el disco
    // privado y solo con sesión admin.
    Route::get('admin/members/{member}/identity', [MemberIdentityReviewController::class, 'show']);
    Route::get('admin/members/{member}/identity/{side}', [MemberIdentityReviewController::class, 'image']);
});

// Plantilla de consentimiento (PÚBLICA, solo config estática: textos de
// checkboxes + URLs). La usa la creación de cuenta para mostrar el contrato
// real ANTES de que exista el miembro. No expone datos personales.
Route::get('contracts/consent-template', [MemberContractController::class, 'consentTemplate']);

// Páginas legales públicas servidas por el backend (HTML). La app las muestra
// en un visor interno (WebView), nunca abre un dominio externo muerto.
Route::get('legal/privacy', [\App\Http\Controllers\Api\LegalController::class, 'privacy']);
Route::get('legal/terms',   [\App\Http\Controllers\Api\LegalController::class, 'terms']);
// Misma página que /account-deletion.html: un solo origen para las dos rutas,
// para que no puedan divergir como pasó con la política de privacidad.
Route::get('legal/account-deletion', [\App\Http\Controllers\Api\LegalController::class, 'accountDeletion']);

// ── PASARELA: WOMPI (única pasarela activa) ───────────────────────────────────
// Pasarelas anteriores y el Nequi-directo (push) se RETIRARON como rutas
// activas: hoy TODO el flujo de pagos es Wompi. Los registros históricos en
// `payments` siguen siendo legibles desde el historial del miembro
// (GET /api/app/payments). Wompi vive en el grupo `payments/wompi/*` (más abajo)
// y el webhook público `POST /api/webhooks/wompi`.

// ── WOMPI (pasarela ACTIVA) — IN-APP, autenticado como miembro ─────────────────
// El sujeto se toma del miembro autenticado (no del body). El monto es
// autoritativo del backend. Tarjeta: la app envía SOLO el token (PCI). La
// membresía se activa por webhook/reconciliación, nunca desde la app.
Route::middleware('auth.member')->prefix('payments/wompi')->group(function (): void {
    Route::get('config',            [WompiPaymentController::class, 'config'])->middleware('throttle:30,1');
    Route::get('acceptance',        [WompiPaymentController::class, 'acceptance'])->middleware('throttle:30,1');
    Route::get('pse/institutions',  [WompiPaymentController::class, 'pseInstitutions'])->middleware('throttle:30,1');

    Route::post('card',      [WompiPaymentController::class, 'payCard'])->middleware('throttle:10,1');
    Route::post('pse',       [WompiPaymentController::class, 'payPse'])->middleware('throttle:10,1');
    Route::post('nequi',     [WompiPaymentController::class, 'payNequi'])->middleware('throttle:10,1');

    Route::post('daviplata/start', [WompiPaymentController::class, 'daviplataStart'])->middleware('throttle:10,1');
    Route::post('daviplata/{reference}/send-otp',     [WompiPaymentController::class, 'daviplataSendOtp'])
        ->where('reference', '[A-Za-z0-9_\-]+')->middleware('throttle:6,1');
    Route::post('daviplata/{reference}/validate-otp', [WompiPaymentController::class, 'daviplataValidateOtp'])
        ->where('reference', '[A-Za-z0-9_\-]+')->middleware('throttle:10,1');
    Route::post('daviplata/{reference}/resend-otp',   [WompiPaymentController::class, 'daviplataResendOtp'])
        ->where('reference', '[A-Za-z0-9_\-]+')->middleware('throttle:4,1');

    Route::get('history', [WompiPaymentController::class, 'history'])->middleware('throttle:30,1');
    // Estado real (refresca contra Wompi si sigue en vuelo). Path propio para no
    // colisionar con el legado público payments/{reference}/status.
    Route::get('{reference}/status', [WompiPaymentController::class, 'status'])
        ->where('reference', '[A-Za-z0-9_\-]+')->middleware('throttle:60,1');
});

// ── Pago automático de membresías (suscripciones recurrentes Wompi) — MIEMBRO ──
// Todo detrás de WOMPI_RECURRING_ENABLED (apagado por defecto): con el flag off,
// `authorize` informa recurring_enabled=false y crear responde 503 controlado. El
// sujeto se toma del miembro autenticado; el monto/duración son del backend.
Route::middleware('auth.member')->prefix('memberships/subscriptions')->group(function (): void {
    $ctrl = \App\Http\Controllers\Api\MembershipSubscriptionController::class;
    Route::post('authorize',   [$ctrl, 'authorize'])->middleware('throttle:20,1');
    Route::post('/',           [$ctrl, 'store'])->middleware('throttle:6,1');
    Route::get('current',      [$ctrl, 'current'])->middleware('throttle:30,1');
    Route::post('{id}/cancel', [$ctrl, 'cancel'])->where('id', '[0-9]+')->middleware('throttle:10,1');
    Route::post('{id}/payment-source', [$ctrl, 'replacePaymentSource'])
        ->where('id', '[0-9]+')->middleware('throttle:6,1');
});

// ── Pago automático de membresías — ADMIN (auth.admin) ────────────────────────
// Solo lectura + acciones idempotentes (retry manual, cancelación auditada).
Route::middleware('auth.admin')->prefix('admin/subscriptions')->group(function (): void {
    $ctrl = \App\Http\Controllers\Api\Admin\AdminSubscriptionController::class;
    Route::get('/',            [$ctrl, 'index']);
    Route::get('{id}',         [$ctrl, 'show'])->where('id', '[0-9]+');
    Route::post('{id}/retry',  [$ctrl, 'retry'])->where('id', '[0-9]+');
    Route::post('{id}/cancel', [$ctrl, 'cancel'])->where('id', '[0-9]+');
});

// ── Nutrición premium: búsqueda de alimentos / barcode / OCR / tracking ───────
// Módulo NUEVO (tablas nutrition_foods/entries/...) independiente del nutricional
// previo (app/nutrition/*). Flutter NUNCA llama a proveedores externos; todo pasa
// por el backend, que cachea y calcula los macros finales. Rate-limit por método.
Route::middleware(['auth.member', 'membership.benefits'])->prefix('nutrition')->group(function (): void {
    $food = \App\Http\Controllers\Api\Nutrition\NutritionFoodController::class;
    $entry = \App\Http\Controllers\Api\Nutrition\NutritionEntryController::class;
    $summary = \App\Http\Controllers\Api\Nutrition\NutritionSummaryController::class;
    $ocr = \App\Http\Controllers\Api\Nutrition\NutritionOcrController::class;

    Route::get('foods/search', [$food, 'search'])->middleware('throttle:30,1');
    Route::get('foods/barcode/{barcode}', [$food, 'barcode'])
        ->where('barcode', '[0-9]+')->middleware('throttle:20,1');
    Route::get('favorites', [$food, 'favorites']);
    Route::get('recent', [$food, 'recent']);
    Route::post('foods', [$food, 'store'])->middleware('throttle:30,1');
    Route::get('foods/{uuid}', [$food, 'show']);
    Route::put('foods/{uuid}', [$food, 'update']);
    Route::delete('foods/{uuid}', [$food, 'destroy']);
    Route::post('foods/{uuid}/favorite', [$food, 'favorite']);
    Route::delete('foods/{uuid}/favorite', [$food, 'unfavorite']);
    Route::post('foods/{uuid}/report', [$food, 'report'])->middleware('throttle:20,1');

    Route::post('entries', [$entry, 'store'])->middleware('throttle:60,1');
    Route::get('entries', [$entry, 'index']);
    Route::delete('entries/{uuid}', [$entry, 'destroy']);

    Route::get('summary', [$summary, 'show']);
    Route::get('history', [$summary, 'history']);
    Route::get('stats', [$summary, 'stats']); // constancia/adherencia premium

    Route::post('ocr/scan', [$ocr, 'scan'])->middleware('throttle:10,1');
    Route::get('ocr/{uuid}', [$ocr, 'show']);
    Route::post('ocr/{uuid}/confirm-food', [$ocr, 'confirmFood']);

    // IA de Nutrición (asistencia OpenAI; key solo backend). Rate-limit estricto.
    $ai = \App\Http\Controllers\Api\Nutrition\NutritionAiController::class;
    Route::post('ai/label-image', [$ai, 'labelImage'])->middleware('throttle:15,1');
    Route::post('ai/parse-text',  [$ai, 'parseText'])->middleware('throttle:20,1');
    Route::post('ai/estimate',    [$ai, 'estimate'])->middleware('throttle:20,1');
    Route::get('ai/insights',     [$ai, 'insights'])->middleware('throttle:30,1');

    // Meta nutricional personalizada (BMR/TDEE/macros). Backend = autoridad.
    $goal = \App\Http\Controllers\Api\Nutrition\NutritionGoalController::class;
    Route::get('goal',              [$goal, 'show']);
    Route::post('goal/calculate',   [$goal, 'calculate'])->middleware('throttle:30,1');
    Route::post('goal',             [$goal, 'store'])->middleware('throttle:20,1');
    Route::post('goal/recalculate', [$goal, 'recalculate'])->middleware('throttle:20,1');
});

// ── IRON IA — asistente con OpenAI (Flutter → Laravel → OpenAI) ──────────────
// SEGURIDAD: todas estas rutas exigen `auth.member` (Bearer session_token/
// access_hash del miembro). La identidad SIEMPRE se resuelve desde el token
// autenticado — nunca desde member_id/document/email del body — para impedir
// suplantación (un usuario no puede leer la memoria/conversaciones/cuota de
// otro). La memoria por usuario sigue funcionando porque el member_id sale del
// token, no de un campo elegido por el cliente. La API key de OpenAI vive solo
// en el backend. El único endpoint IA público es `iron-ai/equipment-catalog`
// (catálogo de equipos, sin datos personales), definido más abajo.
Route::middleware('auth.member')->group(function (): void {
    Route::get('iron-ai/access', [IronAiController::class, 'access']);
    Route::get('iron-ai/quota', [IronAiController::class, 'quota']);
    Route::post('iron-ai/chat', [IronAiController::class, 'chat'])
        ->middleware('membership.benefits');
    Route::get('iron-ai/recommendations', [IronAiController::class, 'recommendations'])
        ->middleware('membership.benefits');

    // ── IRON IA multimodal — voz (transcripción) e imagen (visión) ───────────
    // Multipart. Consumen cuota IA (kind=audio|image) y dependen del plan: si la
    // función está bloqueada o se agotó la cuota, NO se llama a OpenAI.
    Route::post('iron-ai/audio-chat', [IronAiMediaController::class, 'audioChat'])
        ->middleware('membership.benefits');
    Route::post('iron-ai/image-chat', [IronAiMediaController::class, 'imageChat'])
        ->middleware('membership.benefits');

    // ── IRON IA — conversación de voz EN VIVO (OpenAI Realtime / WebRTC) ──────
    // session: acuña token efímero (gated por plan; consume cuota realtime).
    // transcript: persiste turnos (no llama a OpenAI ni consume cuota de chat).
    Route::post('iron-ai/realtime/session', [IronAiRealtimeController::class, 'session'])
        ->middleware('membership.benefits');
    Route::post('iron-ai/realtime/transcript', [IronAiRealtimeController::class, 'transcript']);

    // ── IRON IA — centro de conversaciones (CRUD; no consume OpenAI/cuota) ────
    Route::get('iron-ai/conversations', [IronAiConversationController::class, 'index']);
    Route::post('iron-ai/conversations', [IronAiConversationController::class, 'store']);
    Route::get('iron-ai/conversations/{uuid}/messages', [IronAiConversationController::class, 'messages']);
    Route::post('iron-ai/conversations/{uuid}/archive', [IronAiConversationController::class, 'archive']);
    Route::post('iron-ai/conversations/{uuid}/clear', [IronAiConversationController::class, 'clear']);
    Route::delete('iron-ai/conversations/{uuid}', [IronAiConversationController::class, 'destroy']);
});

// ── Asistencias — registro facial/manual (CRM web) ───────────────────────────
// El reconocimiento facial corre 100% en el navegador del CRM con face-api.js.
// El backend solo persiste, sirve el catálogo de rostros y la imagen.
// Asistencias + catálogo de rostros (CRM web): datos biométricos → solo admin.
Route::middleware('auth.admin')->group(function (): void {
    Route::get('attendances', [AttendanceController::class, 'index']);
    Route::post('attendances', [AttendanceController::class, 'store']);
    Route::get('attendances/stream', [AttendanceController::class, 'stream']); // SSE tiempo real
    Route::get('attendances/face-references', [AttendanceController::class, 'faceReferences']);
    Route::get('attendances/face-image/{userId}', [AttendanceController::class, 'faceImage'])
        ->where('userId', '[0-9]+');
    // Enrolamiento facial desde el CRM (punto físico): miembros sin rostro y alta.
    Route::get('attendances/face-enrollment/pending', [AttendanceController::class, 'faceEnrollmentPending']);
    Route::post('attendances/face-enrollment/{member}', [AttendanceController::class, 'enrollFace'])
        ->where('member', '[0-9]+');
    // Eliminar (des-enrolar) el rostro de un miembro desde el punto físico.
    Route::delete('attendances/face-enrollment/{member}', [AttendanceController::class, 'deleteFace'])
        ->where('member', '[0-9]+');
});

// ── Torniquete — relé HTTP (ESP32, Sonoff, Shelly, ZKTeco, Hikvision, etc.)
// Control del acceso físico: solo administración (el CRM/operador lo dispara).
Route::middleware('auth.admin')->group(function (): void {
    Route::get('turnstile', [TurnstileController::class, 'show']);
    Route::put('turnstile', [TurnstileController::class, 'update']);
    Route::post('turnstile/trigger', [TurnstileController::class, 'trigger']);
    // Disparo directo de un webhook HTTP (Sonoff / ESP32 / Shelly).
    Route::post('turnstile/webhook/fire', [TurnstileController::class, 'fireWebhook']);
});

// ── Webhook público de Meta (Instagram / Facebook / WhatsApp) ──────────────────
// Sin auth de sesión (lo llama Meta): GET verifica con verify_token; POST valida
// la firma X-Hub-Signature-256 y procesa en cola. Requiere dominio HTTPS público
// (no ngrok) en producción. Ver WebhookMetaController.
Route::get('webhooks/meta',  [\App\Http\Controllers\Api\WebhookMetaController::class, 'verify']);
Route::post('webhooks/meta', [\App\Http\Controllers\Api\WebhookMetaController::class, 'receive']);

// ── Webhook público de WOMPI (S2S) ────────────────────────────────────────────
// Sin auth de sesión: la autenticidad se valida por el CHECKSUM del evento. La
// activación de membresía ocurre AQUÍ (idempotente), nunca desde la app. URL a
// registrar en el dashboard Wompi (config('wompi.webhook_url')).
Route::post('webhooks/wompi', [WompiWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');
// Aviso de gasto de Twilio (Usage Trigger). Público porque lo llama Twilio; la
// autenticidad se valida por la firma X-Twilio-Signature y el aviso se
// deduplica por IdempotencyToken. Sólo registra: quien frena el gasto es el
// techo propio de OtpCostGuard, no esto.
Route::post('webhooks/twilio/usage-trigger', [\App\Http\Controllers\Api\TwilioUsageTriggerController::class, 'handle'])
    ->middleware('throttle:60,1');
// Apertura directa del torniquete (hardware) — solo administración.
Route::middleware('auth.admin')->group(function (): void {
    // ZKTeco Eco — apertura directa (SDK standalone, TCP 4370).
    Route::post('turnstile/zkteco/open', [TurnstileController::class, 'openZkteco']);
    // Serial COM (replica NetGymValidator → USB-CH340 → RS485 → placa SATT).
    Route::post('turnstile/serial/open', [TurnstileController::class, 'openSerial']);
});


// ── CENTRO DE INFORMES ───────────────────────────────────────────────────────
// Un endpoint por sección, y cada uno resuelve SUS agregados: abrir la pestaña
// de Miembros no debe pagar el coste de calcular el rendimiento del equipo. El
// periodo y los filtros viajan igual en todos (ver ReportsController).
Route::middleware('auth.admin')->prefix('admin/reports')->group(function (): void {
    $reportes = 'App\\Http\\Controllers\\Api\\Admin\\Reports\\';

    Route::get('summary', $reportes.'SummaryController');
    // Opciones de los desplegables: tablas pequeñas, sin agregados.
    Route::get('options', $reportes.'OptionsController');

    Route::get('money', [$reportes.'MoneyController', 'index']);
    Route::get('money/transactions', [$reportes.'MoneyController', 'transactions']);

    Route::get('memberships', [$reportes.'MembershipsController', 'index']);
    Route::get('memberships/expiring', [$reportes.'MembershipsController', 'expiring']);
    Route::get('memberships/expired', [$reportes.'MembershipsController', 'expired']);

    Route::get('members', [$reportes.'MembersController', 'index']);
    Route::get('members/lapsed', [$reportes.'MembersController', 'lapsed']);
    Route::get('members/search', [$reportes.'MembersController', 'search']);

    Route::get('sales', [$reportes.'SalesController', 'index']);
    Route::get('sales/rows', [$reportes.'SalesController', 'rows']);

    Route::get('staff', [$reportes.'StaffController', 'index']);
    Route::get('staff/profile', [$reportes.'StaffController', 'profile']);
    Route::get('staff/timeline', [$reportes.'StaffController', 'timeline']);

    // La actividad del sistema exige `audit.view`, que es otro permiso: ver
    // cuánto entró y ver quién anuló un cobro no son la misma autorización.
    Route::get('activity', $reportes.'ActivityController');

    // Descargas. Una ruta por informe y con la clave FIJA, igual que el módulo
    // de exportación: con un comodín {dataset} el permiso dependería del valor
    // y AuthorizationMap no podría resolverlo antes de entrar al controlador.
    Route::get('exports', [$reportes.'ExportController', 'index']);
    foreach (['transactions', 'sales', 'expiring', 'expired', 'staff', 'activity'] as $informe) {
        Route::get('exports/'.$informe, [$reportes.'ExportController', 'download'])
            ->defaults('dataset', $informe)
            ->middleware('throttle:30,1');
    }
});

// Configuración de planes y su CRUD de escritura: solo administración. Las
// rutas estáticas (plans/features, ai-capabilities) se registran ANTES del
// apiResource para que no las capture el comodín {plan}.
Route::middleware('auth.admin')->group(function (): void {
    // Agregados del CRM. Evitan que los módulos descarguen tablas completas
    // página por página (Planes, Pagos y Analítica lo hacían al abrirse).
    Route::get('admin/plans/stats', [PlanController::class, 'crmStats']);
    Route::get('admin/payments/stats', [PaymentController::class, 'crmStats']);
    Route::get('admin/payments/latest-per-member', [PaymentController::class, 'latestPerMember']);
    Route::get('admin/reports/overview', ReportsOverviewController::class);
    // Quién pagó por la app y quién en el gimnasio, y quién del equipo cobró.
    Route::get('admin/reports/payment-channels', \App\Http\Controllers\Api\Admin\ReportsPaymentChannelsController::class);
    // Historia de pagos del socio para su perfil: periodos, canal, caja y
    // quién cobró cada uno.
    Route::get('admin/users/{user}/payment-history', \App\Http\Controllers\Api\Admin\MemberPaymentHistoryController::class)
        ->whereNumber('user');

    // Módulo de exportación. Una ruta por conjunto, con la clave fija, para que
    // AuthorizationMap les asigne su permiso por ruta: con un comodín
    // {dataset} el permiso dependería del valor y el mapa no podría resolverlo.
    // El throttle es barandilla: una exportación recorre la tabla entera.
    Route::get('admin/exports', [\App\Http\Controllers\Api\Admin\ExportController::class, 'index']);
    Route::get('admin/exports/members', [\App\Http\Controllers\Api\Admin\ExportController::class, 'download'])
        ->defaults('dataset', 'members')->middleware('throttle:20,1');
    Route::get('admin/exports/payments', [\App\Http\Controllers\Api\Admin\ExportController::class, 'download'])
        ->defaults('dataset', 'payments')->middleware('throttle:20,1');

    Route::get('plans/features', [PlanController::class, 'allFeatures']);
    Route::put('plans/{plan}/features', [PlanController::class, 'updateFeatures']);
    // IRON IA — capacidades detalladas por plan (CRM ↔ membership_ai_capabilities).
    Route::get('plans/{plan}/ai-capabilities', [PlanController::class, 'aiCapabilities']);
    Route::put('plans/{plan}/ai-capabilities', [PlanController::class, 'updateAiCapabilities']);
    // Archivar en vez de borrar un plan con historia, y volver a venderlo.
    // `plans.archive` (AuthorizationMap: llave propia, solo Super Admin por defecto).
    Route::post('plans/{plan}/archive', [PlanController::class, 'archive'])->whereNumber('plan');
    Route::post('plans/{plan}/reactivate', [PlanController::class, 'reactivate'])->whereNumber('plan');
    Route::apiResource('plans', PlanController::class)->only(['store','update','destroy']);
});
// TRASLADAR SOCIOS ENTRE PLANES: cambiar el plan de un grupo sin cobrar nada,
// conservando fechas, pagos y entradas usadas. Simular, ejecutar con la huella
// de la simulación, y revertir como un lote nuevo. Las siete rutas exigen
// `plans.transfer` (AuthorizationMap::OVERRIDES), incluidas las de lectura.
// Las estáticas van antes de {batch}.
Route::middleware('auth.admin')->prefix('admin/plan-transfers')->group(function (): void {
    // Cupos por persona (AppServiceProvider::limitadoresDelTrasladoDePlanes),
    // no el anónimo por IP que comparten el login y la app.
    $traslados = \App\Http\Controllers\Api\Admin\PlanTransferController::class;
    Route::get('candidates', [$traslados, 'candidates'])->middleware('throttle:plan-transfer-read');
    Route::post('dry-run', [$traslados, 'dryRun'])->middleware('throttle:plan-transfer-read');
    Route::get('/', [$traslados, 'index'])->middleware('throttle:plan-transfer-read');
    Route::post('/', [$traslados, 'store'])->middleware('throttle:plan-transfer-write');
    Route::get('{batch}', [$traslados, 'show'])->whereNumber('batch')->middleware('throttle:plan-transfer-read');
    Route::post('{batch}/revert/dry-run', [$traslados, 'revertDryRun'])->whereNumber('batch')->middleware('throttle:plan-transfer-read');
    Route::post('{batch}/revert', [$traslados, 'revert'])->whereNumber('batch')->middleware('throttle:plan-transfer-write');
});

// AGENDA DE VALORACIONES (Entrenadores › Calendario de citas). Contrato:
// CONTRATO_AGENDA_VALORACIONES.md §4. Cada ruta exige su permiso en
// AuthorizationMap::OVERRIDES (el controlador NO está en CONTROLLERS: lo que no
// esté clasificado se deniega). El alcance «solo mis citas» y la persona los
// exigen los controladores. Sin route-model binding: el uuid es texto (ver
// ValuationController). Las estáticas van antes de {uuid}. Cupo propio por
// credencial (AppServiceProvider::limitadorDeValoraciones), como la Agenda
// comercial.
Route::middleware('throttle:valuations')->prefix('admin/valuations')->group(function (): void {
    $citas = \App\Http\Controllers\Api\Admin\ValuationController::class;
    $disponibilidad = \App\Http\Controllers\Api\Admin\ValuationAvailabilityController::class;
    $ajustes = \App\Http\Controllers\Api\Admin\ValuationSettingsController::class;

    Route::get('capabilities', [$citas, 'capabilities']);
    Route::get('slots', [$citas, 'slots']);
    Route::get('trainers', [$citas, 'trainers']);
    Route::get('members/search', [$citas, 'searchMembers']);
    Route::get('members/by-user/{userId}', [$citas, 'memberByUser'])->whereNumber('userId');

    // Seguimiento del socio (CONTRATO_CICLO_VALORACIONES.md §3). Id numérico y
    // sin route-model binding, como `by-user`: el alcance lo decide
    // ValuationFollowUpController (fuera de él, 404), no TrainerMemberScope.
    $seguimiento = \App\Http\Controllers\Api\Admin\ValuationFollowUpController::class;
    Route::get('members/{memberId}/follow-up', [$seguimiento, 'show'])->whereNumber('memberId');
    Route::put('members/{memberId}/follow-up', [$seguimiento, 'update'])->whereNumber('memberId');
    // Bandeja de valoraciones recibidas (docs/agenda-valoraciones/CONTRATO_BANDEJA_SEGUIMIENTO.md).
    Route::get('follow-ups/recent', [$seguimiento, 'recent']);
    Route::post('follow-ups/{assessmentUuid}/reviewed', [$seguimiento, 'markReviewed'])->whereUuid('assessmentUuid');

    // Solicitudes de valoración desde la app (CONTRATO_SOLICITUDES_VALORACION.md
    // §3). Estáticas: van antes de las rutas `{uuid}` de las citas.
    $solicitudes = \App\Http\Controllers\Api\Admin\ValuationRequestController::class;
    Route::get('requests', [$solicitudes, 'index']);
    Route::get('requests/{requestUuid}', [$solicitudes, 'show'])->whereUuid('requestUuid');
    Route::post('requests/{requestUuid}/schedule', [$solicitudes, 'schedule'])->whereUuid('requestUuid');
    Route::post('requests/{requestUuid}/attend', [$solicitudes, 'attend'])->whereUuid('requestUuid');
    Route::post('requests/{requestUuid}/reject', [$solicitudes, 'reject'])->whereUuid('requestUuid');

    Route::get('settings', [$ajustes, 'show']);
    Route::put('settings', [$ajustes, 'update']);

    Route::get('trainers/{trainerId}/availability', [$disponibilidad, 'show'])->whereNumber('trainerId');
    Route::put('trainers/{trainerId}/availability', [$disponibilidad, 'replace'])->whereNumber('trainerId');
    Route::get('trainers/{trainerId}/blocks', [$disponibilidad, 'blocks'])->whereNumber('trainerId');
    Route::post('trainers/{trainerId}/blocks', [$disponibilidad, 'storeBlock'])->whereNumber('trainerId');
    Route::delete('trainers/{trainerId}/blocks/{blockId}', [$disponibilidad, 'destroyBlock'])->whereNumber(['trainerId', 'blockId']);

    Route::get('/', [$citas, 'index']);
    Route::post('/', [$citas, 'store']);
    Route::get('{uuid}', [$citas, 'show'])->whereUuid('uuid');
    Route::patch('{uuid}', [$citas, 'update'])->whereUuid('uuid');
    Route::post('{uuid}/reschedule', [$citas, 'reschedule'])->whereUuid('uuid');
    Route::post('{uuid}/cancel', [$citas, 'cancel'])->whereUuid('uuid');
    Route::post('{uuid}/confirm', [$citas, 'confirm'])->whereUuid('uuid');
    Route::post('{uuid}/start', [$citas, 'start'])->whereUuid('uuid');
    Route::post('{uuid}/complete', [$citas, 'complete'])->whereUuid('uuid');
    Route::post('{uuid}/no-show', [$citas, 'noShow'])->whereUuid('uuid');
});
// Lectura de planes/precios: PÚBLICA (la app muestra planes en registro/landing).
Route::apiResource('plans', PlanController::class)->only(['index','show']);
// ── Política de versión de la app (PÚBLICA) ───────────────────────────────────
// Sin `auth`: la app tiene que poder preguntar si puede funcionar antes de que
// nadie inicie sesión, y una versión retirada quizá ya no sepa autenticarse.
// El cliente solo aporta plataforma y build; el veredicto lo da el servidor.
Route::get('app/version-policy', [\App\Http\Controllers\Api\AppVersionPolicyController::class, 'show'])
    ->middleware('throttle:60,1');

Route::get('membership-plans', [MembershipPlanController::class, 'index']);
Route::get('membership-plans/{plan}', [MembershipPlanController::class, 'show']);
Route::apiResource('payments', PaymentController::class)->only(['index','show','store','update']);
// Correcciones administrativas de un cobro (docs/ops/CORRECCIONES-ADMINISTRATIVAS.md):
// vista previa sin efectos, historial, corregir medio/importe y devolver dinero.
// El permiso lo fija AuthorizationMap; `admin.can` lo repite en la ruta.
Route::get('payments/{payment}/correction-preview', [PaymentController::class, 'correctionPreview'])
    ->whereNumber('payment')->middleware('admin.can:payments.view');
Route::get('payments/{payment}/history', [PaymentController::class, 'history'])
    ->whereNumber('payment')->middleware('admin.can:payments.view');
Route::post('payments/{payment}/method', [PaymentController::class, 'correctMethod'])
    ->whereNumber('payment')->middleware('admin.can:payments.correct');
Route::post('payments/{payment}/refund', [PaymentController::class, 'refund'])
    ->whereNumber('payment')->middleware('admin.can:payments.refund');
// Escritura del catálogo de clases + listado de reservas: solo administración.
Route::middleware('auth.admin')->group(function (): void {
    Route::apiResource('classes', ClassController::class)
        ->only(['store','update','destroy'])
        ->parameters(['classes' => 'myClass']);
    Route::get('classes/{myClass}/reservations', [ClassController::class, 'reservations']);
});
// Lectura del horario de clases: PÚBLICA (la app consulta el catálogo).
Route::apiResource('classes', ClassController::class)
    ->only(['index','show'])
    ->parameters(['classes' => 'myClass']);

// ── Catálogo de ejercicios (público para la app; CRUD sin auth para el CRM) ──
Route::get('app/exercises', [AppExerciseController::class, 'index']);
Route::get('exercises/catalog', [AppExerciseController::class, 'index']);

// ── Rutinas por miembro (CRM) ────────────────────────────────────────────────
// Gestión de las rutinas de un miembro desde el CRM (la app usa app/routines/*):
// solo administración. Datos de un miembro concreto → blindado.
Route::middleware('auth.admin')->group(function (): void {
    Route::get('members/{member}/routines',                [MemberRoutineController::class, 'index']);
    Route::post('members/{member}/routines',               [MemberRoutineController::class, 'store']);
    Route::put('members/{member}/routines/{routine}',      [MemberRoutineController::class, 'update']);
    Route::patch('members/{member}/routines/{routine}',    [MemberRoutineController::class, 'update']);
    Route::delete('members/{member}/routines/{routine}',   [MemberRoutineController::class, 'destroy']);
});

// ── App: clases y entrenadores para miembros (autenticación por access_hash) ──
Route::middleware('auth.member')->group(function (): void {
    // ── Contratos / consentimiento informado / firma electrónica ──────────────
    // El miembro solo ve/firma/descarga SUS contratos. PDFs en disco privado.
    Route::get('member/contracts/status',              [MemberContractController::class, 'status']);
    Route::get('member/contracts',                     [MemberContractController::class, 'index']);
    Route::post('member/contracts/draft',              [MemberContractController::class, 'draft']);
    Route::get('member/contracts/{contract}/preview',  [MemberContractController::class, 'preview']);
    Route::post('member/contracts/{contract}/sign',    [MemberContractController::class, 'sign'])
        ->middleware('throttle:10,1');
    Route::get('member/contracts/{contract}/download', [MemberContractController::class, 'download'])
        ->middleware('throttle:30,1');

    // ── Estado de cuenta: fuente de verdad del gate de acceso (ActivationGate).
    // El Home solo es accesible con membresía activa O pago aprobado/verificado.
    Route::get('member/account/status', [\App\Http\Controllers\Api\MemberAccountController::class, 'status']);

    // ── Snapshot consolidado del estado del miembro (fuente de verdad para el
    // estado vivo de la app: membresía/días/pago/entreno/racha/seguridad).
    Route::get('member/app-state', [\App\Http\Controllers\Api\MemberAppStateController::class, 'show']);

    // ── Soporte: el miembro reporta un error / lo que pasó (→ bandeja del CRM) ──
    Route::post('member/support', [\App\Http\Controllers\Api\MemberSupportController::class, 'store'])
        ->middleware('throttle:8,1');

    // ── Canal real-time PRIVADO del miembro (SSE): empuja señales de cambio
    // (membresía/pago/perfil/staff/story/seguridad) para refrescar sin polling.
    Route::get('member/realtime', [\App\Http\Controllers\Api\MemberRealtimeController::class, 'stream']);

    // ── Membresía: renovación / cancelación (Bloque 3) ────────────────────────
    // cancel-request = vista previa; cancel-confirm = ejecuta (acción reversible:
    // conserva acceso hasta fin de periodo). reactivate la deshace.
    Route::get('member/membership/status', [\App\Http\Controllers\Api\MembershipController::class, 'status']);
    Route::middleware('throttle:20,1')->group(function (): void {
        Route::post('member/membership/cancel-request', [\App\Http\Controllers\Api\MembershipController::class, 'cancelRequest']);
        Route::post('member/membership/cancel-confirm', [\App\Http\Controllers\Api\MembershipController::class, 'cancelConfirm']);
        Route::post('member/membership/reactivate',     [\App\Http\Controllers\Api\MembershipController::class, 'reactivate']);
    });

    // ── Publicidad + Eventos del gimnasio (Bloque 4) ──────────────────────────
    Route::get('member/ads/active',     [\App\Http\Controllers\Api\AppAdController::class, 'active']);
    Route::post('member/ads/{ad}/seen', [\App\Http\Controllers\Api\AppAdController::class, 'seen']);
    Route::get('member/events',         [\App\Http\Controllers\Api\AppEventController::class, 'index']);
    Route::get('member/events/{event}', [\App\Http\Controllers\Api\AppEventController::class, 'show']);

    // ── Story Live / transmisiones en vivo (Bloque 5) ─────────────────────────
    // 'active' antes de {live}; {live} solo numérico (route-model binding).
    Route::get('member/live/active',            [\App\Http\Controllers\Api\LiveController::class, 'active'])
        ->middleware('membership.benefits');
    Route::post('member/live/create',           [\App\Http\Controllers\Api\LiveController::class, 'create'])
        ->middleware('membership.benefits');
    Route::get('member/live/{live}',            [\App\Http\Controllers\Api\LiveController::class, 'show'])->whereNumber('live')
        ->middleware('membership.benefits');
    Route::post('member/live/{live}/start',     [\App\Http\Controllers\Api\LiveController::class, 'start'])->whereNumber('live')
        ->middleware('membership.benefits');
    Route::post('member/live/{live}/end',       [\App\Http\Controllers\Api\LiveController::class, 'end'])->whereNumber('live')
        ->middleware('membership.benefits');
    Route::post('member/live/{live}/join-token',[\App\Http\Controllers\Api\LiveController::class, 'joinToken'])->whereNumber('live')
        ->middleware('membership.benefits');

    // ── Perfil editable + foto (subida a Firebase por el cliente, aquí se
    // guarda la URL/ruta tras validar ownership).
    Route::get('member/profile', [\App\Http\Controllers\Api\MemberProfileController::class, 'show']);
    Route::patch('member/profile', [\App\Http\Controllers\Api\MemberProfileController::class, 'update']);
    Route::post('member/profile/photo', [\App\Http\Controllers\Api\MemberProfileController::class, 'updatePhoto'])
        ->middleware('throttle:20,1');

    // ── Contexto saneado del miembro para el coach IRON IA (datos reales).
    Route::get('member/ai/context', [\App\Http\Controllers\Api\MemberAiContextController::class, 'show']);

    // ── Eliminación de cuenta/datos iniciada desde la app (App Store 5.1.1(v)).
    Route::get('member/account/deletion-status', [\App\Http\Controllers\Api\MemberAccountController::class, 'deletionStatus']);
    Route::post('member/account/delete-request', [\App\Http\Controllers\Api\MemberAccountController::class, 'deleteRequest'])
        ->middleware('throttle:10,1');
    Route::post('member/account/delete-confirm', [\App\Http\Controllers\Api\MemberAccountController::class, 'deleteConfirm'])
        ->middleware('throttle:6,1');

    // ── Perfil → Registro facial: el PRIMER rostro, con la sesión del socio
    // (equipo vinculado con OTP) y su autorización biométrica. No reabre
    // members/{id}/biometric, que solo lleva el token de la APK.
    Route::get('member/face-enrollment', [\App\Http\Controllers\Api\MemberFaceEnrollmentController::class, 'show']);
    Route::post('member/face-enrollment', [\App\Http\Controllers\Api\MemberFaceEnrollmentController::class, 'store'])
        ->middleware('throttle:10,1');

    // ── Seguridad: sesiones / dispositivos del miembro ────────────────────────
    Route::get('members/devices', [AuthController::class, 'devices']);
    Route::post('members/devices/{uuid}/revoke', [AuthController::class, 'revokeDevice']);
    // Cerrar todas las demás sesiones (conserva la actual). Dos alias.
    Route::post('member/devices/revoke-others', [AuthController::class, 'revokeOthers']);
    Route::post('member/sessions/logout-others', [AuthController::class, 'revokeOthers']);
    Route::post('members/logout', [AuthController::class, 'logout']);

    // Acciones sensibles de dispositivo con 2FA (Fase 6 / Fase 8): request dispara
    // el OTP, confirm lo valida antes de ejecutar. Throttle defensivo.
    Route::middleware('throttle:12,1')->group(function (): void {
        Route::post('members/devices/{uuid}/revoke-request',  [AuthController::class, 'revokeDeviceRequest']);
        Route::post('members/devices/{uuid}/revoke-confirm',  [AuthController::class, 'revokeDeviceConfirm']);
        Route::post('member/devices/revoke-others-request',   [AuthController::class, 'revokeOthersRequest']);
        Route::post('member/devices/revoke-others-confirm',   [AuthController::class, 'revokeOthersConfirm']);
        Route::post('members/logout/unbind-request',          [AuthController::class, 'logoutUnbindRequest']);
        Route::post('members/logout/unbind-confirm',          [AuthController::class, 'logoutUnbindConfirm']);
    });
    // Cambio de número de teléfono con 2FA (Fase 5): OTP al número NUEVO.
    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('member/security/phone-change/request',         [\App\Http\Controllers\Api\MemberAccountController::class, 'phoneChangeRequest']);
        Route::post('member/security/phone-change/verify',          [\App\Http\Controllers\Api\MemberAccountController::class, 'phoneChangeVerify']);
        Route::post('member/security/phone-change/support-request', [\App\Http\Controllers\Api\MemberAccountController::class, 'phoneChangeSupportRequest']);
    });

    // Push nativo (FCM): registrar/baja del token del dispositivo.
    Route::post('members/push-token', [AuthController::class, 'registerPushToken']);
    Route::post('members/push-token/remove', [AuthController::class, 'removePushToken']);

    Route::get('app/classes', [AppClassController::class, 'index']);
    // "Organizar mi semana": planificación y reserva semanal en lote. DEBEN ir
    // antes de las rutas con {myClass} para que "weekly" no se enlace como clase.
    // Las escrituras llevan `throttle:class-writes` (por socio): cada una avisa a
    // todas las apps conectadas (ver AppServiceProvider::limitadorDeClases).
    Route::get('app/classes/weekly', [AppClassController::class, 'weeklyPlan']);
    Route::post('app/classes/weekly/reserve', [AppClassController::class, 'reserveWeek'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    Route::post('app/classes/{myClass}/reserve', [AppClassController::class, 'reserve'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    Route::delete('app/classes/{myClass}/reserve', [AppClassController::class, 'cancel'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    Route::post('app/classes/{myClass}/check-in', [AppClassController::class, 'checkIn'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    // Rutas alias en /classes para compatibilidad con la app móvil
    Route::post('classes/{myClass}/reserve', [ClassController::class, 'reserve'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    Route::post('classes/{myClass}/cancel',  [ClassController::class, 'cancel'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    Route::post('classes/{myClass}/check-in', [ClassController::class, 'checkIn'])
        ->middleware(['throttle:class-writes', 'membership.benefits']);
    // Entrenador asignado al miembro autenticado (antes de trainers/{trainer}).
    Route::get('trainers/mine', [MemberTrainerController::class, 'mine']);
    // Calificación de entrenadores
    Route::post('trainers/{trainer}/rate', [TrainerController::class, 'rate']);
    // Rutinas para miembros
    // "Entrenamiento de hoy" del Home (rutina asignada del día, sin mock).
    Route::get('member/training/today',           [AppRoutineController::class, 'today'])
        ->middleware('membership.benefits');
    Route::get('app/routines/assigned',           [AppRoutineController::class, 'assigned'])
        ->middleware('membership.benefits');
    Route::get('app/routines/custom',             [AppRoutineController::class, 'custom'])
        ->middleware('membership.benefits');
    // Catálogo de plantillas pre-hechas que el miembro explora y adopta.
    Route::get('app/routines/templates',          [AppRoutineController::class, 'templates'])
        ->middleware('membership.benefits');
    Route::post('app/routines/templates/{routine}/adopt', [AppRoutineController::class, 'adopt'])
        ->middleware('membership.benefits');
    Route::post('app/routines',                   [AppRoutineController::class, 'store'])
        ->middleware('membership.benefits');
    Route::post('app/routines/{routine}/complete',[AppRoutineController::class, 'complete'])
        ->middleware('membership.benefits');
    // Sesión de entrenamiento REALMENTE ejecutada (duración, series, cargas).
    // Idempotente por `client_session_id`: un reintento devuelve la sesión ya
    // registrada en vez de duplicarla. Sustituye a /complete para la app.
    Route::post('app/workout-sessions',            [AppWorkoutSessionController::class, 'store'])
        ->middleware('membership.benefits');
    Route::get('app/workout-sessions/{clientSessionId}', [AppWorkoutSessionController::class, 'show'])
        ->middleware('membership.benefits');
    // Ocultar/restaurar una rutina semi-personalizada SOLO para este miembro
    // (no borra la rutina global). Ver MemberHiddenRoutine.
    Route::post('app/routines/{routine}/hide',    [AppRoutineController::class, 'hide'])
        ->middleware('membership.benefits');
    Route::post('app/routines/{routine}/unhide',  [AppRoutineController::class, 'unhide'])
        ->middleware('membership.benefits');
    // Resumen nutricional diario (sincroniza desde la app → push al cumplir meta)
    Route::post('app/nutrition/day',              [AppNutritionController::class, 'store'])
        ->middleware('membership.benefits');
    Route::delete('app/routines/{routine}',       [AppRoutineController::class, 'destroy'])
        ->middleware('membership.benefits');
    Route::post('app/routines/{routine}/delete',  [AppRoutineController::class, 'destroy'])
        ->middleware('membership.benefits');
    // ── Tienda (app) — lee el catálogo `products` (visible_in_app) del CRM ────
    // El checkout crea un pedido en product_sales (channel=app) que gestiona la
    // Caja del CRM. Ver AppStoreController y docs/STORE_CAJA_MODULE.md.
    Route::get('app/store/products',                 [AppStoreController::class, 'products']);
    Route::get('app/store/orders',                   [AppStoreController::class, 'orders']);
    Route::post('app/store/orders',                  [AppStoreController::class, 'createOrder']);
    Route::get('app/store/orders/{uuid}',            [AppStoreController::class, 'showOrder']);
    Route::post('app/store/orders/{uuid}/receipt',   [AppStoreController::class, 'attachReceipt']);

    // Historial de pagos del miembro autenticado (lee `payments` — la misma
    // tabla del CRM, una sola fuente de verdad).
    Route::get('app/payments', [AppPaymentController::class, 'index']);
    // Detalle de un pago del miembro (SOLO lectura sobre `payments`). El estado
    // en vuelo de Wompi se consulta por GET /api/payments/wompi/{reference}/status.
    // 404 tanto si la referencia no existe como si no pertenece al miembro.
    Route::get('app/payments/{reference}', [AppPaymentController::class, 'show'])
        ->where('reference', '[A-Za-z0-9_\-]+');

    // ── Stories tipo Instagram/WhatsApp (autenticadas como member) ────────────
    // ── Firebase Auth integration ─────────────────────────────────────────
    // Custom token firmado con el service-account.json. La app lo usa para
    // signInWithCustomToken y habilitar uploads seguros a Firebase Storage.
    Route::post('app/firebase/custom-token', [FirebaseAuthController::class, 'customToken']);

    Route::get('app/stories',              [StoriesController::class, 'indexAsMember'])
        ->middleware('membership.benefits');
    Route::post('app/stories',             [StoriesController::class, 'storeAsMember'])
        ->middleware('membership.benefits');
    // Story cuyo media ya se subió a Firebase Storage (metadata-only).
    Route::post('app/stories/firebase',    [StoriesController::class, 'storeAsMemberFirebase'])
        ->middleware('membership.benefits');
    Route::post('app/stories/{id}/view',   [StoriesController::class, 'recordView'])
        ->middleware('membership.benefits');
    Route::get('app/stories/{id}/viewers', [StoriesController::class, 'listViewers'])
        ->middleware('membership.benefits');
    Route::post('app/stories/{id}/react',     [StoriesController::class, 'react'])
        ->middleware('membership.benefits');
    Route::delete('app/stories/{id}/react',   [StoriesController::class, 'unreact'])
        ->middleware('membership.benefits');
    Route::get('app/stories/{id}/reactions',  [StoriesController::class, 'listReactions'])
        ->middleware('membership.benefits');
    Route::delete('app/stories/{id}',      [StoriesController::class, 'destroyAsMember'])
        ->middleware('membership.benefits');

    // ── Moderación de comunidad (UGC): reportes, bloqueos, sanciones ─────────
    // El actor SIEMPRE sale del bearer (`auth_member`); ningún endpoint acepta
    // un id de usuario en el body. Los throttles son la segunda barrera: el
    // límite real se cuenta contra la base de datos en el servicio.
    $ugc = \App\Http\Controllers\Api\Moderation\MemberModerationController::class;
    Route::get('app/moderation/report-reasons', [$ugc, 'reportReasons']);
    Route::post('app/stories/{id}/report',      [$ugc, 'reportStory'])
        ->middleware('throttle:20,60');
    // Denunciar a una PERSONA. Separado de reportar una publicación: a alguien
    // sin estados activos no había forma de reportarlo, y Google Play exige
    // ambos mecanismos para apps con contenido generado por usuarios.
    Route::post('app/members/{memberId}/report',  [$ugc, 'reportMember'])
        ->middleware('throttle:20,60');
    Route::post('app/members/{memberId}/block',   [$ugc, 'block'])
        ->middleware('throttle:40,60');
    Route::delete('app/members/{memberId}/block', [$ugc, 'unblock'])
        ->middleware('throttle:40,60');
    Route::get('app/moderation/blocked-members', [$ugc, 'blockedMembers']);
    Route::get('app/moderation/status',          [$ugc, 'status']);
    Route::get('app/moderation/actions',         [$ugc, 'actions']);
    Route::post('app/moderation/actions/{action}/appeal', [$ugc, 'appeal'])
        ->middleware('throttle:10,60');
    Route::get('app/moderation/guidelines',       [$ugc, 'guidelines']);
    // Aceptar es idempotente, pero el throttle evita que un cliente en bucle
    // machaque la tabla de consentimientos y su auditoría.
    Route::post('app/moderation/guidelines/accept', [$ugc, 'acceptGuidelines'])
        ->middleware('throttle:20,60');

    // ── Racha semanal "Esta semana" ────────────────────────────────────────
    Route::post('app/weekly-streak/touch', [WeeklyStreakController::class, 'touch'])
        ->middleware('membership.benefits');
    Route::get('app/weekly-streak',        [WeeklyStreakController::class, 'show'])
        ->middleware('membership.benefits');

    // ── Nutrición ───────────────────────────────────────────────────────────
    Route::get('app/nutrition/today',  [NutritionController::class, 'today'])
        ->middleware('membership.benefits');
    Route::get('app/nutrition/day',    [NutritionController::class, 'day'])
        ->middleware('membership.benefits');
    Route::get('app/nutrition/goals',  [NutritionController::class, 'getGoals'])
        ->middleware('membership.benefits');
    Route::post('app/nutrition/goals', [NutritionController::class, 'saveGoals'])
        ->middleware('membership.benefits');
    Route::get('app/nutrition/history',[NutritionController::class, 'history'])
        ->middleware('membership.benefits');
    Route::get('app/nutrition/foods',  [NutritionController::class, 'foods'])
        ->middleware('membership.benefits');
    Route::post('app/nutrition/foods', [NutritionController::class, 'createFood'])
        ->middleware('membership.benefits');
    Route::post('app/nutrition/meals/{mealType}/items', [NutritionController::class, 'addItem'])
        ->middleware('membership.benefits');
    Route::delete('app/nutrition/meals/items/{id}',     [NutritionController::class, 'deleteItem'])
        ->where('id', '[0-9]+')
        ->middleware('membership.benefits');
    // IRON IA coach nutricional (OpenAI desde Laravel).
    Route::post('app/nutrition/ai/recommendation', [NutritionController::class, 'aiRecommendation'])
        ->middleware('membership.benefits');
    Route::get('app/nutrition/ai/last',            [NutritionController::class, 'aiLast'])
        ->middleware('membership.benefits');

    // IRON IA — contexto seguro del usuario (debug/uso interno).
    Route::get('app/iron-ai/context-summary', [IronAiContextController::class, 'summary'])
        ->middleware('membership.benefits');
    // IRON IA Coach contextual (plan del día, OpenAI desde Laravel).
    Route::post('app/iron-ai/coach', [IronAiContextController::class, 'coach'])
        ->middleware('membership.benefits');

    // ── Centro de notificaciones del coach (app_notifications) ────────────────
    Route::get('app/notifications',                 [AppNotificationController::class, 'index']);
    Route::get('app/notifications/unread-count',     [AppNotificationController::class, 'unreadCount']);
    Route::post('app/notifications/read-all',        [AppNotificationController::class, 'readAll']);
    Route::post('app/notifications/{id}/read',       [AppNotificationController::class, 'markRead'])
        ->where('id', '[0-9]+');

    // ── Solicitar valoración (CONTRATO_SOLICITUDES_VALORACION.md §2) ─────────
    // El socio sale del bearer; nunca se acepta member_id por parámetro.
    Route::get('app/valuation-requests/current', [\App\Http\Controllers\Api\AppValuationRequestController::class, 'current']);
    Route::post('app/valuation-requests',        [\App\Http\Controllers\Api\AppValuationRequestController::class, 'store'])
        ->middleware('throttle:6,1');

    // ── Preferencias de notificación ──────────────────────────────────────────
    // El socio sale del bearer; no se acepta member_id por parámetro.
    Route::get('app/notification-preferences',  [NotificationPreferenceController::class, 'show']);
    Route::put('app/notification-preferences',  [NotificationPreferenceController::class, 'update'])
        ->middleware('throttle:30,1');

    // ── Tokens FCM del dispositivo ────────────────────────────────────────────
    Route::post('app/device-tokens',                    [DeviceTokenController::class, 'store']);
    Route::post('app/device-tokens/deactivate-current', [DeviceTokenController::class, 'deactivateCurrent']);
    Route::delete('app/device-tokens/{id}',             [DeviceTokenController::class, 'destroy'])
        ->where('id', '[0-9]+');

    // ── Progreso ────────────────────────────────────────────────────────────
    Route::get('app/progress/summary',     [ProgressController::class, 'summary'])
        ->middleware('membership.benefits');
    // Historial de volumen semanal navegable (?week_start=YYYY-MM-DD).
    Route::get('app/progress/weekly',      [ProgressController::class, 'weekly'])
        ->middleware('membership.benefits');

    // ── Evaluación física (rutas estáticas ANTES de {id}) ───────────────────
    Route::get('app/physical-evaluations/latest', [PhysicalEvaluationController::class, 'latest'])
        ->middleware('membership.benefits');
    Route::get('app/physical-evaluations',        [PhysicalEvaluationController::class, 'index'])
        ->middleware('membership.benefits');
    Route::post('app/physical-evaluations',       [PhysicalEvaluationController::class, 'store'])
        ->middleware('membership.benefits');
    Route::get('app/physical-evaluations/{id}',   [PhysicalEvaluationController::class, 'show'])
        ->where('id', '[0-9]+')
        ->middleware('membership.benefits');
});

// ── Contratos firmados (CRM admin — patrón del resto del CRM) ──────────────
// PDFs servidos por streaming privado; cada descarga queda auditada.
Route::get('admin/members/{member}/contracts',     [ContractAdminController::class, 'forMember']);
Route::get('admin/users/{user}/contracts',          [ContractAdminController::class, 'forUser'])->whereNumber('user');
Route::get('admin/contracts/{contract}',           [ContractAdminController::class, 'show']);
Route::get('admin/contracts/{contract}/download',  [ContractAdminController::class, 'download']);
Route::post('admin/contracts/{contract}/void',     [ContractAdminController::class, 'void']);

// ── Seguridad: reporte de acceso/robo PÚBLICO desde el login (sin sesión) ──
// Rate-limit por IP; no revela si la cuenta existe (Fase 9).
Route::post('security/support-report', [\App\Http\Controllers\Api\SecuritySupportController::class, 'submit'])
    ->middleware('throttle:6,1');

// ── Recuperación SEGURA de número desde el login ("Ya no tengo este número") ──
// Sin sesión: el backend decide si el dispositivo es confiable (vínculo previo)
// y exige biometría local (app) + OTP al número NUEVO antes de actualizar.
Route::middleware('throttle:10,1')->group(function (): void {
    Route::post('member/phone-recovery/can-self-recover', [\App\Http\Controllers\Api\MemberPhoneRecoveryController::class, 'canSelfRecover']);
    Route::post('member/phone-recovery/start',            [\App\Http\Controllers\Api\MemberPhoneRecoveryController::class, 'start']);
    Route::post('member/phone-recovery/request',          [\App\Http\Controllers\Api\MemberPhoneRecoveryController::class, 'request']);
    Route::post('member/phone-recovery/verify',           [\App\Http\Controllers\Api\MemberPhoneRecoveryController::class, 'verify']);
});

// ── Auditoría general del CRM (append-only — patrón del resto del CRM) ─────
// Bitácora persistente que reemplaza el localStorage del navegador. El actor lo
// reporta el CRM (su sesión es de cliente) y solo sirve como traza, nunca para
// autorizar. `index` filtra por días/usuario/módulo/acción/búsqueda.
Route::get('admin/audit-logs',  [\App\Http\Controllers\Api\Admin\AuditLogController::class, 'index']);
Route::post('admin/audit-logs', [\App\Http\Controllers\Api\Admin\AuditLogController::class, 'store']);

// ── IRON — copiloto administrativo del CRM (OpenAI, SOLO LECTURA) ──────────────
// Blindado por auth.admin (sesión admin real / secreto n8n) + ProtectAdminPaths
// global. `chat` con throttle propio para acotar costo/abuso. La API key de
// OpenAI vive SOLO en backend; el frontend jamás llama a OpenAI directo.
Route::middleware('auth.admin')->prefix('admin/iron-ai')->group(function (): void {
    Route::post('chat', [IronCrmAiController::class, 'chat'])->middleware('throttle:30,1');
    Route::post('upload', [IronCrmAiController::class, 'upload'])->middleware('throttle:20,1');
    Route::get('history', [IronCrmAiController::class, 'history']);
    Route::delete('history', [IronCrmAiController::class, 'clearHistory']);
});

// ── Supervisión de horarios de clases (CRM admin) ─────────────────────────
// Horario programado vs inicio/fin real (con rostro) por sesión de clase.
Route::get('admin/class-sessions', [\App\Http\Controllers\Api\Admin\ClassSupervisionController::class, 'index']);

// ── Supervisión de empleados: jornadas, personal, biometría, dispositivos ─────
// Permisos por controlador en AuthorizationMap (workforce / biometrics / devices).
Route::get('admin/workforce/workdays', [\App\Http\Controllers\Api\Admin\WorkforceSupervisionController::class, 'index']);
Route::get('admin/workforce/workdays/summary', [\App\Http\Controllers\Api\Admin\WorkforceSupervisionController::class, 'summary']);
Route::get('admin/workforce/workdays/{workday}', [\App\Http\Controllers\Api\Admin\WorkforceSupervisionController::class, 'show'])->whereUuid('workday');
Route::post('admin/workforce/workdays/{workday}/resolve', [\App\Http\Controllers\Api\Admin\WorkforceSupervisionController::class, 'resolve'])->whereUuid('workday');
Route::get('admin/workforce/positions', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'positions']);
Route::get('admin/workforce/staff', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'index']);
Route::post('admin/workforce/staff', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'store']);
// Ficha unificada: comprobación previa del alta (POST: el documento no va en la
// URL), la ficha de una persona y el vínculo verificado con su ficha de socio.
// `lookup` va ANTES de las rutas con {identity}.
Route::post('admin/workforce/staff/lookup', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'lookup'])->middleware('throttle:workforce-lookup');
Route::get('admin/workforce/staff/{identity}', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'show'])->whereUuid('identity');
Route::post('admin/workforce/staff/{identity}/member-link', [\App\Http\Controllers\Api\Admin\WorkforceMemberLinkController::class, 'start'])->whereUuid('identity')->middleware(['throttle:workforce-member-link', 'throttle:workforce-member-link-day']);
Route::post('admin/workforce/staff/{identity}/member-link/confirm', [\App\Http\Controllers\Api\Admin\WorkforceMemberLinkController::class, 'confirm'])->whereUuid('identity')->middleware('throttle:workforce-member-link');
Route::patch('admin/workforce/staff/{identity}', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'update'])->whereUuid('identity');
Route::post('admin/workforce/staff/{identity}/fallback-code', [\App\Http\Controllers\Api\Admin\WorkforceStaffController::class, 'fallbackCode'])->whereUuid('identity');
Route::get('admin/biometrics/identities/{identity}', [\App\Http\Controllers\Api\Admin\BiometricAdminController::class, 'show'])->whereUuid('identity');
Route::post('admin/biometrics/identities/{identity}/enrollment-code', [\App\Http\Controllers\Api\Admin\BiometricAdminController::class, 'enrollmentCode'])->whereUuid('identity');
Route::post('admin/biometrics/identities/{identity}/revoke', [\App\Http\Controllers\Api\Admin\BiometricAdminController::class, 'revoke'])->whereUuid('identity');
Route::post('admin/biometrics/identities/{identity}/pin-code', [\App\Http\Controllers\Api\Admin\BiometricAdminController::class, 'pinCode'])->whereUuid('identity');
Route::post('admin/biometrics/identities/{identity}/pin/revoke', [\App\Http\Controllers\Api\Admin\BiometricAdminController::class, 'revokePin'])->whereUuid('identity');
Route::post('admin/biometrics/identities/{identity}/lookalike-exception', [\App\Http\Controllers\Api\Admin\BiometricAdminController::class, 'lookalikeException'])->whereUuid('identity');
Route::get('admin/devices', [\App\Http\Controllers\Api\Admin\DeviceAdminController::class, 'index']);
Route::post('admin/devices/pairing-codes', [\App\Http\Controllers\Api\Admin\DeviceAdminController::class, 'pairingCode']);
Route::get('admin/devices/security-events', [\App\Http\Controllers\Api\Admin\DeviceAdminController::class, 'securityEvents']);
Route::patch('admin/devices/{device}', [\App\Http\Controllers\Api\Admin\DeviceAdminController::class, 'update'])->whereUuid('device');
Route::post('admin/devices/{device}/revoke', [\App\Http\Controllers\Api\Admin\DeviceAdminController::class, 'revoke'])->whereUuid('device');

// ── Inscripción a clases desde el mostrador (CRM admin) ───────────────────
// El CRM es otro consumidor del MISMO dominio de reservas que la app
// (ClassBookingService): mismas reglas, mismo bloqueo, mismo cupo. Ver quién
// está inscrito exige `classes.view`; inscribir o quitar, `classes.enroll` o
// `classes.manage` (AuthorizationMap).
Route::get('admin/classes/stream', [\App\Http\Controllers\Api\Admin\ClassEnrollmentController::class, 'stream']); // SSE tiempo real
Route::get('admin/classes/{myClass}/enrollments', [\App\Http\Controllers\Api\Admin\ClassEnrollmentController::class, 'index']);
Route::post('admin/classes/{myClass}/enrollments', [\App\Http\Controllers\Api\Admin\ClassEnrollmentController::class, 'store']);
Route::delete('admin/classes/{myClass}/enrollments/{member}', [\App\Http\Controllers\Api\Admin\ClassEnrollmentController::class, 'destroy']);

// ── Seguridad: bandeja de reportes (CRM admin — patrón del resto del CRM) ──
Route::get('admin/security/reports',                       [\App\Http\Controllers\Api\SecuritySupportController::class, 'adminIndex']);
Route::get('admin/security/reports/{report}',              [\App\Http\Controllers\Api\SecuritySupportController::class, 'adminShow']);
Route::patch('admin/security/reports/{report}',            [\App\Http\Controllers\Api\SecuritySupportController::class, 'adminUpdate']);
Route::post('admin/security/reports/{report}/revoke-devices', [\App\Http\Controllers\Api\SecuritySupportController::class, 'adminRevokeDevices']);

// ── Seguridad: bloqueos/suspensiones (CRM admin) ───────────────────────────
Route::get('admin/security/locks',              [\App\Http\Controllers\Api\MemberRiskController::class, 'index']);
Route::post('admin/members/{member}/suspend',   [\App\Http\Controllers\Api\MemberRiskController::class, 'suspend']);
Route::post('admin/members/{member}/unlock',    [\App\Http\Controllers\Api\MemberRiskController::class, 'unlock']);

// ── Membresías: estado / cancelación / reactivación (CRM admin) ─────────────
// Patrón del CRM (sin auth a nivel de ruta). NUNCA borra datos del miembro.
Route::get('admin/memberships/{member}',             [\App\Http\Controllers\Api\Admin\MembershipController::class, 'show']);
Route::post('admin/memberships/{member}/cancel',     [\App\Http\Controllers\Api\Admin\MembershipController::class, 'cancel']);
Route::post('admin/memberships/{member}/reactivate', [\App\Http\Controllers\Api\Admin\MembershipController::class, 'reactivate']);

// ── Publicidad: campañas del Home (CRM admin) — Bloque 4 ────────────────────
// Patrón del CRM (sin auth a nivel de ruta). Para subir imagen por multipart en
// update, usar POST con _method=PATCH (method spoofing de Laravel).
Route::get('admin/ads',                 [\App\Http\Controllers\Api\Admin\AdController::class, 'index']);
Route::post('admin/ads',                [\App\Http\Controllers\Api\Admin\AdController::class, 'store']);
Route::match(['patch', 'post'], 'admin/ads/{ad}', [\App\Http\Controllers\Api\Admin\AdController::class, 'update']);
Route::delete('admin/ads/{ad}',         [\App\Http\Controllers\Api\Admin\AdController::class, 'destroy']);
Route::post('admin/ads/{ad}/activate',  [\App\Http\Controllers\Api\Admin\AdController::class, 'activate']);
Route::post('admin/ads/{ad}/deactivate',[\App\Http\Controllers\Api\Admin\AdController::class, 'deactivate']);

// ── Eventos del gimnasio (CRM admin) — Bloque 4 ─────────────────────────────
Route::get('admin/events',                  [\App\Http\Controllers\Api\Admin\EventController::class, 'index']);
Route::post('admin/events',                 [\App\Http\Controllers\Api\Admin\EventController::class, 'store']);
Route::match(['patch', 'post'], 'admin/events/{event}', [\App\Http\Controllers\Api\Admin\EventController::class, 'update']);
Route::delete('admin/events/{event}',       [\App\Http\Controllers\Api\Admin\EventController::class, 'destroy']);
Route::post('admin/events/{event}/activate',  [\App\Http\Controllers\Api\Admin\EventController::class, 'activate']);
Route::post('admin/events/{event}/deactivate',[\App\Http\Controllers\Api\Admin\EventController::class, 'deactivate']);
Route::post('admin/events/{event}/notify',    [\App\Http\Controllers\Api\Admin\EventController::class, 'notify']);

// ── Catálogo manual de ejercicios (CRM) — reemplaza el sync de proveedores ──
Route::get('admin/exercises',                  [\App\Http\Controllers\Api\Admin\ExerciseController::class, 'index']);
Route::get('admin/exercises/stream',           [\App\Http\Controllers\Api\Admin\ExerciseController::class, 'stream']); // SSE tiempo real
Route::post('admin/exercises/upload',          [\App\Http\Controllers\Api\Admin\ExerciseController::class, 'upload']);
Route::post('admin/exercises',                 [\App\Http\Controllers\Api\Admin\ExerciseController::class, 'store']);
Route::match(['put', 'patch'], 'admin/exercises/{exercise}', [\App\Http\Controllers\Api\Admin\ExerciseController::class, 'update']);
Route::delete('admin/exercises/{exercise}',    [\App\Http\Controllers\Api\Admin\ExerciseController::class, 'destroy']);

// ── Soporte (CRM): bandeja de reportes que envían los miembros desde la app ──
Route::get('admin/support/unread-count',       [\App\Http\Controllers\Api\Admin\SupportController::class, 'unreadCount']);
// Búsqueda para vincular miembro (antes del {ticket} para no ser capturada por él).
Route::get('admin/support/member-lookup',      [\App\Http\Controllers\Api\Admin\SupportController::class, 'memberLookup']);
Route::get('admin/support',                    [\App\Http\Controllers\Api\Admin\SupportController::class, 'index']);
Route::get('admin/support/{ticket}',           [\App\Http\Controllers\Api\Admin\SupportController::class, 'show']);
Route::patch('admin/support/{ticket}',         [\App\Http\Controllers\Api\Admin\SupportController::class, 'update']);
// Acciones rápidas de resolución (tickets de acceso/seguridad).
Route::get('admin/support/{ticket}/context',        [\App\Http\Controllers\Api\Admin\SupportController::class, 'context']);
Route::post('admin/support/{ticket}/link-member',   [\App\Http\Controllers\Api\Admin\SupportController::class, 'linkMember']);
Route::post('admin/support/{ticket}/phone',         [\App\Http\Controllers\Api\Admin\SupportController::class, 'changePhone']);
Route::post('admin/support/{ticket}/revoke-devices', [\App\Http\Controllers\Api\Admin\SupportController::class, 'revokeDevices']);
Route::post('admin/support/{ticket}/reset-trust',   [\App\Http\Controllers\Api\Admin\SupportController::class, 'resetTrust']);
// Libera el equipo que bloquea al miembro por pertenecer a OTRA cuenta (lo que
// `reset-trust` no puede hacer: aquella solo borra vínculos del propio miembro).
Route::post('admin/support/{ticket}/release-device', [\App\Http\Controllers\Api\Admin\SupportController::class, 'releaseDevice']);

// ── Story Live (CRM admin): historial + finalizar — Bloque 5 ────────────────
Route::get('admin/lives',             [\App\Http\Controllers\Api\Admin\LiveController::class, 'index']);
Route::post('admin/lives/{live}/end', [\App\Http\Controllers\Api\Admin\LiveController::class, 'end']);

// ── Acceso de staff a Story Live (CRM admin) — otorgar/quitar is_staff ───────
// Solo el CRM puede marcar a un miembro como staff (puede crear/transmitir lives).
Route::get('admin/members/{member}',               [\App\Http\Controllers\Api\Admin\MemberStaffController::class, 'show']);
Route::patch('admin/members/{member}/staff-access',[\App\Http\Controllers\Api\Admin\MemberStaffController::class, 'updateStaffAccess']);

// ── Notificaciones push (CRM admin) ────────────────────────────────────────
// Prefijo `admin/push` y NO `admin/notifications`: ese espacio ya lo ocupa la
// bandeja de avisos del propio administrador, y compartirlo dejaría dos
// superficies distintas peleándose por las mismas rutas.
// Bajo /api/admin/* → blindado por ProtectAdminPaths. El envío masivo está
// deliberadamente incómodo: crear una campaña NUNCA envía, y con audiencia
// grande hay que repetir el número exacto de destinatarios para confirmarla.
Route::prefix('admin/push')->group(function (): void {
    $notif = \App\Http\Controllers\Api\Admin\NotificationAdminController::class;

    Route::get('templates',              [$notif, 'templates']);
    Route::put('templates/{template}',   [$notif, 'updateTemplate']);

    Route::get('campaigns',                    [$notif, 'campaigns']);
    Route::post('campaigns',                   [$notif, 'createCampaign']);
    Route::put('campaigns/{campaign}',         [$notif, 'updateCampaign']);
    Route::get('campaigns/{campaign}/estimate', [$notif, 'estimateCampaign']);
    Route::post('campaigns/{campaign}/send',   [$notif, 'sendCampaign'])->middleware('throttle:10,60');
    Route::post('campaigns/{campaign}/cancel', [$notif, 'cancelCampaign']);

    Route::get('metrics', [$notif, 'metrics']);
});

// ── Moderación de comunidad (CRM admin) ────────────────────────────────────
// Bajo /api/admin/* → ya blindado por ProtectAdminPaths. Encima, CADA acción
// exige su permiso concreto (App\Support\Moderation\ModerationPermission):
// tener token de admin no basta para suspender a nadie.
Route::prefix('admin/moderation')->group(function (): void {
    $mod = \App\Http\Controllers\Api\Admin\ModerationController::class;

    // Canal SSE del módulo (tiempo real sin F5). `EventSource` no puede enviar
    // el header Authorization, por eso EnsureAdminAuth acepta `?token=` en las
    // rutas `*/stream` — este endpoint entra en ese patrón.
    Route::get('stream', [\App\Http\Controllers\Api\Admin\ModerationRealtimeController::class, 'stream']);

    Route::get('dashboard', [$mod, 'dashboard']);

    Route::get('reports',                       [$mod, 'index']);
    Route::get('reports/{report}',              [$mod, 'show']);
    Route::get('reports/{report}/evidence',     [$mod, 'evidence']);
    Route::post('reports/{report}/assign',      [$mod, 'assign']);
    Route::post('reports/{report}/transition',  [$mod, 'transition']);
    Route::post('reports/{report}/decision',    [$mod, 'decision']);

    Route::get('members/{memberId}/suspensions',  [$mod, 'memberSuspensions']);
    Route::post('members/{memberId}/suspensions', [$mod, 'createSuspension']);
    Route::post('suspensions/{suspension}/revoke', [$mod, 'revokeSuspension']);
    Route::post('actions/{action}/revoke',      [$mod, 'revokeAction']);

    Route::get('appeals',                       [$mod, 'appeals']);
    Route::get('appeals/{appeal}',              [$mod, 'showAppeal']);
    Route::post('appeals/{appeal}/resolve',     [$mod, 'resolveAppeal']);
});

// ── Stories CRM admin (sin auth — patrón del resto del CRM) ────────────────
Route::get('admin/stories',         [StoriesController::class, 'indexAsAdmin']);
Route::post('admin/stories',        [StoriesController::class, 'storeAsAdmin']);
Route::delete('admin/stories/{id}', [StoriesController::class, 'destroyAsAdmin']);
// Rutinas (catálogo del CRM; la app usa app/routines/*) + escritura de
// entrenadores y sus reseñas: solo administración.
Route::middleware('auth.admin')->group(function (): void {
    Route::apiResource('routines', RoutineController::class)->only(['index','show','store','update','destroy']);
    Route::patch('routines/{routine}/assign', [RoutineController::class, 'assign']);
    Route::post('trainers/{trainer}/reviews', [TrainerController::class, 'review']);
    Route::apiResource('trainers', TrainerController::class)->only(['store','update','destroy']);
});
// Lectura de entrenadores: PÚBLICA (la app muestra el directorio/perfil).
Route::apiResource('trainers', TrainerController::class)->only(['index','show']);

// ── Equipos del gimnasio ──────────────────────────────────────────────────────
// Inventario de máquinas físicas. Dos audiencias bien separadas:
//
//  • CRM admin (CRUD):       /api/admin/equipment*  → patrón /admin/* del CRM.
//  • IRON IA (solo lectura): GET /api/iron-ai/equipment-catalog
//
// 👉 PARA LA INTEGRACIÓN DE IA: consume SOLO el endpoint de catálogo. Devuelve
//    { generated_at, total, names[], by_category{}, items[] } (forma estable).
//    Úsalo como restricción dura para no recomendar ejercicios con máquinas
//    inexistentes. Ver App\Services\GymEquipmentContextService->promptConstraint().
Route::get('admin/equipment/stats', [GymEquipmentController::class, 'stats']);
Route::apiResource('admin/equipment', GymEquipmentController::class)
    ->parameters(['equipment' => 'equipment'])
    ->only(['index', 'show', 'store', 'update', 'destroy']);

Route::get('iron-ai/equipment-catalog', [GymEquipmentController::class, 'aiCatalog']);

// ── Inventario de productos (CRM) ─────────────────────────────────────────────
// Fuente única que también alimenta la Tienda de la app (visible_in_app).
//
// Inventario administra EXISTENCIAS; no vende. El cobro vive en /admin/caja/*
// y la venta de planes en /api/payments. Ver docs/STORE_CAJA_MODULE.md.
//
// AUTORIZACIÓN: `admin.can:<permiso>` por ruta (App\Http\Middleware\EnsureAdminPermission).
// ProtectAdminPaths solo comprueba QUIÉN eres; esto comprueba QUÉ puedes hacer.
// Lectura y escritura van separadas: Recepción consulta existencias pero no
// edita el catálogo ni mueve stock.
Route::get('admin/products/stats', [ProductController::class, 'stats'])
    ->middleware('admin.can:inventory.view');

// Movimientos de existencias (trazados, con autor y motivo).
Route::get('admin/inventory/movements',         [InventoryController::class, 'movements'])
    ->middleware('admin.can:inventory.view');
Route::get('admin/inventory/movement-options',  [InventoryController::class, 'movementOptions'])
    ->middleware('admin.can:inventory.view');
Route::get('admin/products/{product}/movements', [InventoryController::class, 'productMovements'])
    ->whereNumber('product')->middleware('admin.can:inventory.view');

// Mover existencias es ESCRITURA de inventario, no una venta.
Route::post('admin/products/{product}/entry',    [InventoryController::class, 'entry'])
    ->whereNumber('product')->middleware('admin.can:inventory.edit');
Route::post('admin/products/{product}/exit',     [InventoryController::class, 'exit'])
    ->whereNumber('product')->middleware('admin.can:inventory.edit');
// Ajuste heredado (delta suelto). Conservado por compatibilidad; ahora traza.
Route::post('admin/products/{product}/stock', [ProductController::class, 'adjustStock'])
    ->middleware('admin.can:inventory.edit');

// Catálogo: cada verbo exige su permiso. `sale_price` es lo que Caja cobra, así
// que editar el catálogo es una operación con dinero detrás.
Route::get('admin/products',              [ProductController::class, 'index'])
    ->middleware('admin.can:inventory.view');
Route::get('admin/products/{product}',    [ProductController::class, 'show'])
    ->whereNumber('product')->middleware('admin.can:inventory.view');
Route::post('admin/products',             [ProductController::class, 'store'])
    ->middleware('admin.can:inventory.create');
Route::match(['put', 'patch'], 'admin/products/{product}', [ProductController::class, 'update'])
    ->whereNumber('product')->middleware('admin.can:inventory.edit');
// Imagen del producto para la tienda de la app.
Route::post('admin/products/{product}/image', [ProductController::class, 'uploadImage'])
    ->whereNumber('product')->middleware('admin.can:inventory.edit');
Route::delete('admin/products/{product}/image', [ProductController::class, 'deleteImage'])
    ->whereNumber('product')->middleware('admin.can:inventory.edit');
// Publicar/retirar de la tienda. Ruta propia: cambia UNA columna y nada más.
Route::patch('admin/products/{product}/visibility', [ProductController::class, 'setVisibility'])
    ->whereNumber('product')->middleware('admin.can:inventory.edit');
Route::get('admin/products/{product}/usage', [ProductController::class, 'usage'])
    ->whereNumber('product')->middleware('admin.can:inventory.view');
Route::delete('admin/products/{product}', [ProductController::class, 'destroy'])
    ->whereNumber('product')->middleware('admin.can:inventory.delete');

// ── Caja / Punto de venta (CRM) ───────────────────────────────────────────────
// POS en mostrador + gestión de pedidos que llegan de la app. Restringido por
// permiso (ver más abajo); el «luego se restringirá» de la nota original ya está
// hecho. Ver docs/STORE_CAJA_MODULE.md.
// Reporte de ganancias del CRM (gimnasio + cafetería). Bajo /api/admin/* → blindado.
Route::get('admin/earnings',                     [EarningsController::class, 'index']);
Route::get('admin/earnings/stream',              [EarningsController::class, 'stream']); // SSE tiempo real

// AUTORIZACIÓN por permiso: consultar (caja.view), cobrar (caja.sell) y
// anular (caja.manage) son tres capacidades distintas. Anular una venta ya
// registrada es la única que revierte un hecho económico, así que exige el
// permiso de gestión y no el de venta.
// ── Política de permisos por rol (Configuración → Roles) ──────────────────────
// La autorización la resuelve el propio controlador y no `admin.can:`: quien
// reparte permisos podría concederse el permiso que le abriría esta pantalla.
// La puerta es el rol de Super Admin, que no se puede otorgar desde aquí.
Route::get('admin/roles/permissions', [RolePermissionController::class, 'index']);
Route::put('admin/roles/permissions', [RolePermissionController::class, 'update']);

// ── Turnos de caja ────────────────────────────────────────────────────────
// Consultar el turno es parte de ver Caja; abrirlo y cerrarlo es operar, así
// que exige `caja.sell`. Cerrar el turno de OTRA persona exige además
// `caja.manage`, y eso lo comprueba el controlador porque depende de quién lo
// abrió, no de la ruta.
// Dos cajas independientes (products | gym) sobre el mismo controlador. El
// permiso FINO depende del `type` pedido y de si se marca la operación doble,
// así que lo comprueba el controlador/orquestador caja por caja; el middleware
// solo garantiza que quien llama puede ver ALGUNA caja.
// Estado del turno EN CURSO de la caja pedida. Sin puerta fija: `current()`
// exige el `view` del tipo solicitado, así que quien solo ve el gimnasio
// consulta el gimnasio y choca con productos.
Route::get('admin/caja/shift',        [CashShiftController::class, 'current']);
// Historial de turnos. SIN puerta previa por permiso fijo: `index()` calcula
// qué cajas puede ver el actor y devuelve 403 si no puede ver ninguna. Exigir
// aquí `cash.products.view` bloqueaba a quien solo tuviera `cash.gym.view`
// antes de que nadie mirase de qué caja se trata.
Route::get('admin/caja/shifts',       [CashShiftController::class, 'index']);
// Abrir y cerrar. El permiso es el de OPERAR la caja concreta, y se comprueba
// una vez por cada caja tocada dentro del orquestador: con `also=true`, quien
// solo puede con productos abre productos y recibe `forbidden` en gimnasio.
Route::post('admin/caja/shift/open',  [CashShiftController::class, 'open']);
Route::post('admin/caja/shift/close', [CashShiftController::class, 'close']);
// Informe de un turno concreto y su versión en PDF. Tampoco llevan permiso
// fijo: esta ruta no sabe si el {shift} es de productos o de gimnasio hasta
// cargarlo, así que quien autoriza es `denegarSiNoPuedeVer()` contra el tipo
// REAL del turno. Sin ese filtro bastaría cambiar el id en la URL para leer el
// cierre de la otra caja.
Route::get('admin/caja/shifts/{shift}',     [CashShiftController::class, 'show']);
Route::get('admin/caja/shifts/{shift}/pdf', [CashShiftController::class, 'pdf']);
// Arqueo físico: acción excepcional de supervisión sobre un turno ya cerrado.
// Exige el permiso de SUPERVISIÓN de la caja del turno, no el de verla.
Route::post('admin/caja/shifts/{shift}/difference', [CashShiftController::class, 'difference']);

// ── Recibos térmicos de caja ──────────────────────────────────────────────
// La tirilla de 58 mm de cada cobro de mostrador. El servidor entrega los datos
// REALES, numera por caja y registra cada impresión; el navegador solo imprime.
// Ninguna de estas rutas toca dinero. La puerta del mapa es «algún permiso de
// caja»; la caja CONCRETA del recibo y la exigencia de persona las comprueba
// ReceiptController (ver AuthorizationMap::RECEIPT_CASH_PERMISSIONS).
// `{receipt}` y `{attempt}` son UUID y se resuelven en el controlador, no por
// enlace implícito: así quien no tiene permiso de caja choca con la puerta antes
// de saber si el recibo existe.
Route::post('admin/receipts',                              [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'store'])->middleware('throttle:120,1');
// Antes que `{receipt}`: si no, «pending» se tomaría por el uuid de un recibo.
Route::get('admin/receipts/pending',                       [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'pending'])->middleware('throttle:120,1');
Route::get('admin/receipts/{receipt}',                     [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'show'])->middleware('throttle:120,1');
Route::post('admin/receipts/{receipt}/prints',             [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'startPrint'])->middleware('throttle:120,1');
Route::patch('admin/receipts/{receipt}/prints/{attempt}',  [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'finishPrint'])->middleware('throttle:120,1');
Route::post('admin/receipts/{receipt}/skip',               [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'skip'])->middleware('throttle:120,1');
// Estado de impresión de cada operación de un turno. Misma regla que el informe:
// la caja del TURNO decide el permiso.
Route::get('admin/caja/shifts/{shift}/receipts',           [\App\Http\Controllers\Api\Admin\ReceiptController::class, 'shift'])->middleware('throttle:120,1');
// Equipos de caja con el servicio local de impresión (ESC/POS). La puerta es la
// misma de los recibos; registrar, cambiar y emitir tickets de prueba o de
// configuración exige además supervisar una caja (lo comprueba el controlador).
// `{station}` es el station_key (uuid) y se resuelve en el controlador.
Route::get('admin/receipt-stations',                       [\App\Http\Controllers\Api\Admin\ReceiptStationController::class, 'index'])->middleware('throttle:120,1');
Route::post('admin/receipt-stations',                      [\App\Http\Controllers\Api\Admin\ReceiptStationController::class, 'store'])->middleware('throttle:120,1');
Route::patch('admin/receipt-stations/{station}',           [\App\Http\Controllers\Api\Admin\ReceiptStationController::class, 'update'])->middleware('throttle:120,1');
Route::post('admin/receipt-stations/{station}/tickets',    [\App\Http\Controllers\Api\Admin\ReceiptStationController::class, 'issueTicket'])->middleware('throttle:120,1');
Route::get('admin/receipt-stations/{station}/events',      [\App\Http\Controllers\Api\Admin\ReceiptStationController::class, 'events'])->middleware('throttle:120,1');

// ── Servicio local de impresión de recibos (Windows) ──────────────────────
// SIN SESIÓN: lo único que autoriza es el ticket de un solo uso que emitió una
// persona con sesión (ver ReceiptAgentController). No es /api/admin: no pasa
// por ProtectAdminPaths ni por el mapa de autorización, y el grupo `api` no
// lleva CSRF. Cupo propio por red (`receipt-agent`, 60/min).
Route::prefix('receipt-agent')->middleware('throttle:receipt-agent')->group(function (): void {
    Route::post('redeem', [\App\Http\Controllers\Api\ReceiptAgentController::class, 'redeem']);
    Route::post('report', [\App\Http\Controllers\Api\ReceiptAgentController::class, 'report']);
});

// ── Usuarios administrativos del CRM ─────────────────────────────────────────
// Quién puede entrar y con qué rol. El permiso fino y los invariantes de Super
// Admin los comprueba el controlador; el mapa central pone la puerta.
Route::get('admin/users',                       [\App\Http\Controllers\Api\Admin\AdminUserController::class, 'index']);
// Confirmación en tiempo real de los cambios de contraseña: la traza de
// auditoría es el flujo de eventos. Exige users.manage (ver AuthorizationMap).
Route::get('admin/users/stream',                [\App\Http\Controllers\Api\Admin\AdminUserRealtimeController::class, 'stream']);
Route::post('admin/users',                      [\App\Http\Controllers\Api\Admin\AdminUserController::class, 'store']);
Route::patch('admin/users/{admin}',             [\App\Http\Controllers\Api\Admin\AdminUserController::class, 'update']);
Route::post('admin/users/{admin}/status',       [\App\Http\Controllers\Api\Admin\AdminUserController::class, 'setStatus']);
Route::post('admin/users/{admin}/reset-password', [\App\Http\Controllers\Api\Admin\AdminUserController::class, 'resetPassword']);

// ── Roles del CRM (catálogo) ──────────────────────────────────────────────────
// Quien administra roles puede concederse permisos: es el privilegio más alto
// del CRM y no se deriva de ningún otro.
Route::get('admin/roles',                      [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'index'])
    ->middleware('admin.can:roles.manage');
Route::get('admin/roles/assignable',           [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'assignable'])
    ->middleware('admin.can:roles.manage');
Route::post('admin/roles',                     [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'store'])
    ->middleware('admin.can:roles.manage');
Route::patch('admin/roles/{role}',             [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'update'])
    ->middleware('admin.can:roles.manage');
Route::post('admin/roles/{role}/archive',      [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'archive'])
    ->middleware('admin.can:roles.manage');
Route::post('admin/roles/{role}/restore',      [\App\Http\Controllers\Api\Admin\AdminRoleController::class, 'restore'])
    ->middleware('admin.can:roles.manage');

Route::get('admin/caja/stats',                  [CajaController::class, 'stats'])
    ->middleware('admin.can:caja.view');
Route::get('admin/caja/sales',                  [CajaController::class, 'index'])
    ->middleware('admin.can:caja.view');
Route::get('admin/caja/sales/{sale}',           [CajaController::class, 'show'])
    ->middleware('admin.can:caja.view');
Route::post('admin/caja/sales',                 [CajaController::class, 'store'])
    ->middleware('admin.can:caja.sell');
Route::post('admin/caja/sales/{sale}/pay',      [CajaController::class, 'pay'])
    ->middleware('admin.can:caja.sell');
Route::post('admin/caja/sales/{sale}/deliver',  [CajaController::class, 'deliver'])
    ->middleware('admin.can:caja.sell');
Route::post('admin/caja/sales/{sale}/cancel',   [CajaController::class, 'cancel'])
    ->middleware('admin.can:caja.manage');
// Correcciones de una venta (docs/ops/CORRECCIONES-ADMINISTRATIVAS.md): vista
// previa sin efectos, devolver (dinero que sale del turno abierto) y corregir el
// medio de pago (supervisión, como anular).
Route::get('admin/caja/sales/{sale}/correction-preview', [CajaController::class, 'correctionPreview'])
    ->middleware('admin.can:caja.view');
// Historial de la venta (audit_logs). `caja.view` y una persona (el controlador).
Route::get('admin/caja/sales/{sale}/history', [CajaController::class, 'history'])
    ->middleware('admin.can:caja.view');
Route::post('admin/caja/sales/{sale}/refund',   [CajaController::class, 'refund'])
    ->middleware('admin.can:cash.products.refund');
Route::post('admin/caja/sales/{sale}/method',   [CajaController::class, 'correctMethod'])
    ->middleware('admin.can:caja.manage');

// ── Cuentas por cobrar: créditos y abonos ────────────────────────────────────
// Quien consulta saldos no es necesariamente quien cobra, y quien cobra no
// tiene por qué poder crear deuda nueva. Tres llaves, no una.
Route::get('admin/receivables',                        [ReceivableController::class, 'index'])
    ->middleware('admin.can:receivables.view');
// ANTES del comodín: si fuera después, «debtors» se leería como el id de una
// cuenta y la búsqueda devolvería un 404.
Route::get('admin/receivables/debtors',                [ReceivableController::class, 'debtors'])
    ->middleware('admin.can:receivables.view');
// Estado de cuenta del socio: sus deudas de productos y de membresías con un
// único total. También ANTES del comodín, por lo mismo que «debtors».

// ── LA DEUDA POR PERSONA ─────────────────────────────────────────────────────
// Va ANTES de `receivables/{receivable}`: si no, «people» se leería como el id
// de una cuenta y la ruta respondería 404 sin explicar por qué.
Route::get('admin/receivables/people',                  [ReceivableController::class, 'people'])
    ->middleware('admin.can:receivables.view');
Route::get('admin/receivables/people/{type}/{id}',      [ReceivableController::class, 'person'])
    ->whereNumber('id')->middleware('admin.can:receivables.view');
Route::get('admin/receivables/people/{type}/{id}/preview', [ReceivableController::class, 'settlePreview'])
    ->whereNumber('id')->middleware('admin.can:receivables.view');
// Cobrar de una vez es la misma acción que un abono, así que exige el mismo
// permiso: quien puede cobrar una deuda puede cobrar las cinco.
Route::post('admin/receivables/people/{type}/{id}/settle', [ReceivableController::class, 'settleAll'])
    ->whereNumber('id')->middleware('admin.can:receivables.operate');
Route::get('admin/receivables/account/{member}',       [ReceivableController::class, 'account'])
    ->whereNumber('member')->middleware('admin.can:receivables.view');
Route::get('admin/receivables/{receivable}',           [ReceivableController::class, 'show'])
    ->middleware('admin.can:receivables.view');
Route::post('admin/receivables',                       [ReceivableController::class, 'store'])
    ->middleware('admin.can:receivables.create');
Route::post('admin/receivables/plan',                  [ReceivableController::class, 'storePlan'])
    ->middleware('admin.can:receivables.create');
Route::post('admin/receivables/{receivable}/payments', [ReceivableController::class, 'pay'])
    ->middleware('admin.can:receivables.operate');
// Anular es SUPERVISIÓN, no mostrador: quien se equivoca al cobrar no debería
// poder deshacerlo sin que lo vea nadie más.
Route::post('admin/receivables/payments/{payment}/reverse', [ReceivableController::class, 'reversePayment'])
    ->middleware('admin.can:receivables.manage');
// Corregir el medio de un abono aplicado: supervisión, igual que anularlo.
Route::post('admin/receivables/payments/{payment}/method', [ReceivableController::class, 'correctPaymentMethod'])
    ->middleware('admin.can:receivables.manage');
Route::get('admin/receivables/{receivable}/history', [ReceivableController::class, 'history'])
    ->whereNumber('receivable')->middleware('admin.can:receivables.view');

// Correcciones administrativas sobre la deuda. Tres llaves distintas porque son
// tres decisiones de distinto peso: pactar un plazo nuevo lo hace quien atiende;
// decidir que una deuda deja de cobrarse, o dejarla sin fecha —que es levantar
// la retención sin que se note—, no.
Route::post('admin/receivables/{receivable}/cancel',   [ReceivableController::class, 'cancel'])
    ->whereNumber('receivable')->middleware('admin.can:receivables.manage');
Route::post('admin/receivables/{receivable}/reopen',   [ReceivableController::class, 'reopen'])
    ->whereNumber('receivable')->middleware('admin.can:receivables.manage');
Route::patch('admin/receivables/{receivable}/due-date', [ReceivableController::class, 'changeDueDate'])
    ->whereNumber('receivable')->middleware('admin.can:receivables.operate');
Route::delete('admin/receivables/{receivable}/due-date', [ReceivableController::class, 'removeDueDate'])
    ->whereNumber('receivable')->middleware('admin.can:receivables.manage');

// ── Comisiones: el piso de los entrenadores ──────────────────────────────────
//
// Lo que el gimnasio cobra por cada cliente personalizado. Antes se registraba
// como un PLAN —«Comisión de personalizados»— y un plan define la membresía de
// quien lo tiene: había socios cuya vigencia la fijaba una comisión. Esto es su
// sitio propio.
//
// El dinero NO estrena libro: cada mes cobrado abre una cuenta por cobrar de la
// caja del GIMNASIO, con sus abonos y su anulación, y por eso aparece en Pagos
// y en los informes del gimnasio sin tocarlos.
Route::get('admin/commissions/board',       [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'board']);
// SEGUIMIENTO DE VENCIMIENTOS: hasta cuándo tiene pagado cada acuerdo y qué
// hay que reclamar. Solo lee; mismo permiso que el panel (`commissions.view`).
// Ver docs/ops/VENCIMIENTOS-PERSONALIZADOS.md.
Route::get('admin/commissions/follow-up',   [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'followUp']);
Route::get('admin/commissions/members',     [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'members']);
Route::get('admin/commissions/people',      [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'people']);
Route::get('admin/commissions/agreements',  [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'index']);
Route::post('admin/commissions/agreements', [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'store']);
Route::get('admin/commissions/agreements/{agreement}/history', [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'history'])
    ->whereNumber('agreement');
// COBRAR es mostrador; PACTAR el valor no. Dos permisos distintos, y por eso
// esta ruta se nombra aparte en AuthorizationMap.
Route::post('admin/commissions/agreements/{agreement}/charge', [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'charge'])
    ->whereNumber('agreement');
// ANULAR un mes cobrado: revierte el dinero y anula la deuda. Quien se
// equivoca al cobrar no debería poder deshacerlo sin que lo vea nadie, así que
// es una llave distinta de la de cobrar.
Route::post('admin/commissions/charges/{charge}/cancel', [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'cancelCharge'])
    ->whereNumber('charge');
// CORRER LAS FECHAS de un mes ya cobrado, sin mover dinero: se pagó pero no
// se entrenó una semana. Va con `commissions.manage` porque alarga los días
// que el entrenador puede entrar por el mismo dinero.
Route::patch('admin/commissions/charges/{charge}/coverage', [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'moveCoverage'])
    ->whereNumber('charge');
Route::put('admin/commissions/agreements/{agreement}',    [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'update'])
    ->whereNumber('agreement');
Route::delete('admin/commissions/agreements/{agreement}', [\App\Http\Controllers\Api\Admin\TrainerCommissionController::class, 'destroy'])
    ->whereNumber('agreement');

// ── Facturación electrónica (Factus) — API administrativa (Fase 2) ────────────
// Bajo /api/admin/* → blindado por ProtectAdminPaths (sesión admin o token).
// Las rutas LITERALES (stats/config/manual-emit) van ANTES del wildcard
// {invoice} para que no las capture; el wildcard exige id numérico.
Route::get('admin/electronic-invoices',               [ElectronicInvoiceController::class, 'index']);
Route::get('admin/electronic-invoices/stats',         [ElectronicInvoiceController::class, 'stats']);
Route::get('admin/electronic-invoices/config',        [ElectronicInvoiceController::class, 'config']);
// AUTORIZACIÓN: emitir, reemitir, sincronizar o anular un comprobante son
// actos FISCALES ante la DIAN a nombre del cliente. Antes solo exigían
// credencial administrativa: con la sesión de Recepción —que no tiene
// billing.manage— se podía emitir una factura real de cualquier venta, y
// además no poder anularla después (creditNote sí comprobaba rol).
Route::post('admin/electronic-invoices/manual-emit',  [ElectronicInvoiceController::class, 'manualEmit'])
    ->middleware('admin.can:billing.manage');
// Emitir manual MULTICONCEPTO: varias operaciones cobradas de un cliente en
// una sola factura. Vista previa (no escribe) y emisión (exige la huella de esa
// vista previa) son rutas distintas; las dos, solo con billing.manage.
// Las dos lecturas existen solo para emitir: exponen documento, perfil fiscal
// y cobros del socio, así que piden lo mismo que emitir (y una persona, en el
// controlador), no el `billing.view` que tiene el token de automatizaciones.
Route::get('admin/electronic-invoices/bundles/customers', [\App\Http\Controllers\Api\Admin\ManualInvoiceBundleController::class, 'customers'])
    ->middleware('admin.can:billing.manage');
Route::get('admin/electronic-invoices/bundles/members/{member}/candidates', [\App\Http\Controllers\Api\Admin\ManualInvoiceBundleController::class, 'candidates'])
    ->whereNumber('member')->middleware('admin.can:billing.manage');
Route::post('admin/electronic-invoices/bundles/preview', [\App\Http\Controllers\Api\Admin\ManualInvoiceBundleController::class, 'preview'])
    ->middleware('admin.can:billing.manage');
Route::post('admin/electronic-invoices/bundles', [\App\Http\Controllers\Api\Admin\ManualInvoiceBundleController::class, 'store'])
    ->middleware('admin.can:billing.manage');
Route::get('admin/electronic-invoices/{invoice}',             [ElectronicInvoiceController::class, 'show'])->whereNumber('invoice');
Route::post('admin/electronic-invoices/{invoice}/retry',      [ElectronicInvoiceController::class, 'retry'])->whereNumber('invoice')
    ->middleware('admin.can:billing.manage');
Route::post('admin/electronic-invoices/{invoice}/sync',       [ElectronicInvoiceController::class, 'sync'])->whereNumber('invoice')
    ->middleware('admin.can:billing.manage');
Route::get('admin/electronic-invoices/{invoice}/pdf',         [ElectronicInvoiceController::class, 'pdf'])->whereNumber('invoice');
Route::get('admin/electronic-invoices/{invoice}/xml',         [ElectronicInvoiceController::class, 'xml'])->whereNumber('invoice');
Route::post('admin/electronic-invoices/{invoice}/credit-note',[ElectronicInvoiceController::class, 'creditNote'])->whereNumber('invoice')
    ->middleware('admin.can:billing.manage');

// Perfiles fiscales por usuario/miembro (datos DIAN; no bloquean pagos).
Route::get('admin/users/{user}/fiscal-profile',    [FiscalProfileController::class, 'showForUser'])->whereNumber('user');
Route::put('admin/users/{user}/fiscal-profile',    [FiscalProfileController::class, 'updateForUser'])->whereNumber('user');
Route::get('admin/members/{member}/fiscal-profile', [FiscalProfileController::class, 'showForMember'])->whereNumber('member');
Route::put('admin/members/{member}/fiscal-profile', [FiscalProfileController::class, 'updateForMember'])->whereNumber('member');

// ── Configuración fiscal de planes/productos (Fase 9) ─────────────────────────
Route::get('admin/billing/tax-rates',                 [BillingTaxController::class, 'index']);
Route::get('admin/billing/fiscal-assignments',        [BillingTaxController::class, 'assignments']);
// AUTORIZACIÓN: la tarifa de IVA y el modo de precio deciden LO QUE CAJA COBRA
// y lo que se declara. `bulk-tax` alcanza al catálogo entero de una llamada.
// Sin permiso, cualquier admin con sesión podía cambiarlos por API directa.
Route::put('admin/billing/plans/{plan}/tax-rate',     [BillingTaxController::class, 'assignPlan'])
    ->whereNumber('plan')->middleware('admin.can:billing.manage');
Route::put('admin/billing/products/{product}/tax-rate', [BillingTaxController::class, 'assignProduct'])
    ->whereNumber('product')->middleware('admin.can:billing.manage');
Route::post('admin/billing/products/bulk-tax',        [BillingTaxController::class, 'bulkProducts'])
    ->middleware('admin.can:billing.manage');
Route::put('admin/billing/plans/{plan}/pricing-mode', [BillingTaxController::class, 'updatePlanPricing'])
    ->whereNumber('plan')->middleware('admin.can:billing.manage');
Route::put('admin/billing/products/{product}/pricing-mode', [BillingTaxController::class, 'updateProductPricing'])
    ->whereNumber('product')->middleware('admin.can:billing.manage');

// Cotización oficial (base / IVA / total). El frontend la MUESTRA, no la calcula.
Route::post('admin/billing/quote', BillingQuoteController::class);
// ── Ejercicios — referencias visuales (GIF) vía WorkoutX ────────────────────
// Rutas específicas ANTES de {id} para que no las capture el comodín.
Route::get('exercises/search', [ExerciseController::class, 'search']);
Route::get('exercises/debug-fitgif', [ExerciseController::class, 'debugFitgif']);
Route::get('exercises/by-muscle/{muscle}', [ExerciseController::class, 'byMuscle']);
Route::get('exercises/gif/{filename}', [ExerciseController::class, 'gif']);
Route::get('exercises/fitgif/gif/{id}', [ExerciseController::class, 'fitgifGif']);
Route::get('exercises/fitgif/video/{file}', [ExerciseController::class, 'fitgifVideo'])
    ->where('file', '[A-Za-z0-9_\-]+\.mp4');
// Mantenimiento: repobla GIFs desde proveedores externos (coste/latencia). Solo
// admin y con throttle; antes estaba público y era abusable (BACK-009).
Route::post('exercises/sync', [ExerciseController::class, 'sync'])
    ->middleware(['auth.admin', 'throttle:3,1']);
Route::get('exercises', [ExerciseController::class, 'index']);
Route::get('exercises/{id}', [ExerciseController::class, 'show']);

// ── Notificaciones — APP Flutter (audience=member) ────────────────────────────
// Identidad SOLO por Bearer (session_token o access_hash) vía auth.member; nunca
// por ?document= (evita IDOR: leer/borrar notificaciones de otro miembro).
// Rutas estáticas ANTES de las que llevan {uuid} para evitar colisiones.
Route::middleware('auth.member')->group(function (): void {
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('notifications/stream', [NotificationController::class, 'stream']); // SSE tiempo real
    Route::get('notifications/popup-pending', [NotificationController::class, 'popupPending']);
    Route::post('notifications/read-all',    [NotificationController::class, 'readAll']);
    Route::get('notifications',              [NotificationController::class, 'index']);
    Route::post('notifications/{uuid}/popup-shown', [NotificationController::class, 'popupShown']);
    Route::post('notifications/{uuid}/read', [NotificationController::class, 'markRead']);
    Route::delete('notifications/{uuid}',    [NotificationController::class, 'destroy']);
});

// ── Notificaciones — CRM Angular (audience=admin) ─────────────────────────────
Route::prefix('admin/notifications')->group(function (): void {
    Route::get('unread-count',   [AdminNotificationController::class, 'unreadCount']);
    Route::get('stream',         [AdminNotificationController::class, 'stream']); // SSE tiempo real

    Route::post('read-all',      [AdminNotificationController::class, 'readAll']);
    Route::get('/',              [AdminNotificationController::class, 'index']);
    Route::post('/',             [AdminNotificationController::class, 'store']);
    Route::post('{uuid}/read',   [AdminNotificationController::class, 'markRead']);
});

// ── Módulo "Esta semana" — configuración y beneficios (CRM admin) ──────────────
Route::prefix('admin/weekly-streak')->group(function (): void {
    Route::get('members',                  [WeeklyStreakAdminController::class, 'members']);
    Route::get('configs',                  [WeeklyStreakAdminController::class, 'index']);
    Route::post('configs',                 [WeeklyStreakAdminController::class, 'storeConfig']);
    Route::match(['put', 'patch'], 'configs/{config}', [WeeklyStreakAdminController::class, 'updateConfig']);
    Route::delete('configs/{config}',      [WeeklyStreakAdminController::class, 'destroyConfig']);

    Route::post('rewards',                 [WeeklyStreakAdminController::class, 'storeReward']);
    Route::match(['put', 'patch'], 'rewards/{reward}', [WeeklyStreakAdminController::class, 'updateReward']);
    Route::delete('rewards/{reward}',      [WeeklyStreakAdminController::class, 'destroyReward']);

    Route::post('upload',                  [WeeklyStreakAdminController::class, 'uploadImage']);
});

// ── Nutrición: moderación comunitaria (CRM admin — patrón del resto del CRM) ──
Route::get('admin/nutrition/foods/pending',          [\App\Http\Controllers\Api\Nutrition\NutritionFoodAdminController::class, 'pending']);
Route::get('admin/nutrition/foods/{uuid}',           [\App\Http\Controllers\Api\Nutrition\NutritionFoodAdminController::class, 'show']);
Route::post('admin/nutrition/foods/{uuid}/verify',   [\App\Http\Controllers\Api\Nutrition\NutritionFoodAdminController::class, 'verify']);
Route::post('admin/nutrition/foods/{uuid}/reject',   [\App\Http\Controllers\Api\Nutrition\NutritionFoodAdminController::class, 'reject']);
Route::post('admin/nutrition/foods/{uuid}/merge',    [\App\Http\Controllers\Api\Nutrition\NutritionFoodAdminController::class, 'merge']);
Route::post('admin/nutrition/foods/{uuid}/ai-review', [\App\Http\Controllers\Api\Nutrition\NutritionFoodAdminController::class, 'aiReview']);

// ── Nutrición (CRM admin) ─────────────────────────────────────────────────────
Route::get('admin/members/{member}/nutrition',                 [NutritionAdminController::class, 'show']);
Route::post('admin/members/{member}/nutrition/goals',          [NutritionAdminController::class, 'saveGoals']);
Route::get('admin/members/{member}/nutrition/recommendations', [NutritionAdminController::class, 'recommendations']);

// ── Evaluaciones físicas (CRM admin) ──────────────────────────────────────────
Route::get('admin/physical-evaluations/members', [PhysicalEvaluationAdminController::class, 'members']);
Route::get('admin/members/{member}/physical-evaluations',  [PhysicalEvaluationAdminController::class, 'index']);
Route::post('admin/members/{member}/physical-evaluations', [PhysicalEvaluationAdminController::class, 'store']);
Route::match(['put', 'patch'], 'admin/physical-evaluations/{evaluation}', [PhysicalEvaluationAdminController::class, 'update']);
Route::delete('admin/physical-evaluations/{evaluation}',   [PhysicalEvaluationAdminController::class, 'destroy']);

// ── Entrenador ↔ miembro (CRM admin) ──────────────────────────────────────────
// Liberar el vínculo dispositivo↔cuenta (anti-uso-compartido) desde el CRM.
Route::post('admin/devices/{deviceId}/release', [AuthController::class, 'releaseDeviceBinding']);

Route::post('admin/members/{member}/assign-trainer',   [MemberTrainerController::class, 'assign']);
Route::post('admin/members/{member}/unassign-trainer', [MemberTrainerController::class, 'unassign']);
Route::get('admin/members/{member}/trainer',           [MemberTrainerController::class, 'showAdmin']);

Route::get('/reports/stats', function () {
    // 8 agregaciones pesadas que se piden cada vez que el CRM abre el dashboard.
    // Cachear 60s reduce esto a 1 hit DB por minuto sin perder utilidad.
    return response()->json(\Illuminate\Support\Facades\Cache::remember('reports.stats', 60, function () {
        $driver = \DB::connection()->getDriverName();
        // Expresión de "año-mes" según motor: SQLite, PostgreSQL y MySQL la
        // implementan distinto. Sin esto, Postgres devolvía 500.
        $monthExpr = match ($driver) {
            'sqlite' => "strftime('%Y-%m', paid_at)",
            'pgsql'  => "TO_CHAR(paid_at, 'YYYY-MM')",
            default  => "DATE_FORMAT(paid_at, '%Y-%m')",
        };

        return [
            'total_revenue'     => (float) Payment::where('status', 'paid')->sum('amount'),
            'pending_payments'  => Payment::where('status', 'pending')->count(),
            'active_members'    => User::where('status', 'active')->count(),
            'total_members'     => User::count(),
            'active_plans'      => Plan::where('active', true)->count(),
            'active_classes'    => MyClass::where('status', 'active')->count(),
            'revenue_by_month'  => Payment::where('status', 'paid')
                ->selectRaw("$monthExpr as month, SUM(amount) as total")
                ->groupBy('month')
                ->orderBy('month')
                ->get(),
            'payments_by_status'=> Payment::selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->get(),
        ];
    }));
})->middleware('auth.admin'); // Ingresos/métricas del CRM: solo administración.

// ── Automatización interna (disparada por n8n, firmada HMAC) ───────────────────
// n8n solo coordina: NO accede a PostgreSQL ni construye contexto. Laravel
// genera el resumen y emite iron_ai.weekly_summary_ready.
// throttle: defensa extra al HMAC (limita el abuso si el secreto se filtra).
Route::middleware(['automation.internal', 'throttle:internal-automation'])->prefix('internal/automation')->group(function (): void {
    Route::post('weekly-summary', [\App\Http\Controllers\Api\Internal\WeeklySummaryController::class, 'generate']);
    Route::post('notify-member',  [\App\Http\Controllers\Api\Internal\NotifyMemberController::class, 'notify']);
    // Coach humano: crea/enriquece la tarea del entrenador asignado.
    Route::post('notify-trainer', [\App\Http\Controllers\Api\Internal\NotifyTrainerController::class, 'notify']);

    // Tanda de bienestar. n8n dice CUÁNDO; el qué, a quién y si procede lo
    // sigue decidiendo Laravel. La idempotencia diaria hace que disparar esto
    // y el cron a la vez no le dé a nadie dos avisos.
    Route::post('wellness-run', [\App\Http\Controllers\Api\Internal\WellnessRunController::class, 'run']);
});

// ── Asesor comercial IA (F3) — disparado por n8n, firmado HMAC ────────────────
// Seguro con META_ENABLED=false (no envía mensajes vivos). Opera marketing_*.
Route::middleware(['automation.internal', 'throttle:120,1'])->prefix('internal/marketing')->group(function (): void {
    Route::post('ai-action',      [\App\Http\Controllers\Api\Internal\InternalMarketingController::class, 'aiAction']);
    Route::post('send-message',   [\App\Http\Controllers\Api\Internal\InternalMarketingController::class, 'sendMessage']);
    Route::post('human-takeover', [\App\Http\Controllers\Api\Internal\InternalMarketingController::class, 'humanTakeover']);
    Route::post('followups',      [\App\Http\Controllers\Api\Internal\InternalMarketingController::class, 'followups']);
    Route::get('context/{lead}',  [\App\Http\Controllers\Api\Internal\InternalMarketingController::class, 'context'])->where('lead', '[0-9]+');
});

// ── Coach humano — tareas del entrenador (CRM admin) ──────────────────────────
// Patrón del resto del CRM: rutas /admin/* sin auth propia (protegidas por la
// capa de red/front del CRM). Los entrenadores aún no tienen login en backend,
// por eso el consumo principal es el CRM/admin. Ver TrainerTaskController.
Route::get('admin/trainers/{trainer}/tasks',              [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'index']);
Route::get('admin/trainers/{trainer}/tasks/unread-count', [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'unreadCount']);
// Entrega de tareas tras transferir socios o dar de baja: vista previa y ejecución.
Route::get('admin/trainers/{trainer}/tasks/handover',     [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'handoverPreview']);
Route::post('admin/trainers/{trainer}/tasks/handover',    [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'handover']);
Route::post('admin/trainer-tasks/{id}/seen',     [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'seen'])->where('id', '[0-9]+');
Route::post('admin/trainer-tasks/{id}/complete', [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'complete'])->where('id', '[0-9]+');
Route::post('admin/trainer-tasks/{id}/dismiss',  [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'dismiss'])->where('id', '[0-9]+');
Route::get('admin/members/{member}/coach-timeline', [\App\Http\Controllers\Api\Admin\TrainerTaskController::class, 'memberTimeline']);

// ── Portal profesional — administración de entrenadores (CRM admin) ───────────
// Patrón /admin/* del CRM (sin auth de ruta; el acceso se controla en el CRM).
// Aditivo al CRUD de TrainerController: roles, sede, enlace de identidad,
// activación/desactivación y auditoría del perfil profesional.
Route::get('admin/trainers/{trainer}/professional',        [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'show']);
Route::put('admin/trainers/{trainer}/professional',        [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'updateProfessional']);
Route::post('admin/trainers/{trainer}/identity/link',      [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'linkIdentity']);
Route::post('admin/trainers/{trainer}/activate',           [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'activate']);
Route::post('admin/trainers/{trainer}/deactivate',         [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'deactivate']);
// Baja laboral: qué arrastra la baja y transferencia de socios a otro entrenador.
Route::get('admin/trainers/{trainer}/offboarding',         [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'offboarding']);
Route::get('admin/trainers/{trainer}/transfer/preview',    [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'transferPreview']);
Route::post('admin/trainers/{trainer}/transfer',           [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'transfer']);
Route::get('admin/trainers/{trainer}/transfers',           [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'transfers']);
Route::get('admin/trainers/{trainer}/devices',             [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'devices']);
Route::post('admin/trainers/{trainer}/devices/{uuid}/revoke', [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'revokeDevice']);
Route::post('admin/trainers/{trainer}/sessions/revoke-all', [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'revokeAllSessions']);
Route::delete('admin/trainers/{trainer}/face',              [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'deleteFace']);
Route::get('admin/trainers/{trainer}/audit',               [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'audit']);
// Miembros asignados al entrenador (CRM Angular) — reutiliza member_trainer_assignments.
Route::get('admin/trainers/{trainer}/members/search',       [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'searchMembers']);
Route::get('admin/trainers/{trainer}/members',             [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'members']);
Route::post('admin/trainers/{trainer}/members',            [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'assignMembers']);
Route::delete('admin/trainers/{trainer}/members/{member}', [\App\Http\Controllers\Api\Admin\TrainerAdminController::class, 'unassignMember']);

// ── Mercadeo digital (Meta) — datos reales de las tablas marketing_* (CRM admin) ─
// Patrón /admin/* del CRM. Sirven datos reales; si no hay registros → vacío/0/null.
Route::get('admin/marketing/overview',                       [\App\Http\Controllers\Api\Admin\MarketingController::class, 'overview']);
Route::get('admin/marketing/campaigns',                      [\App\Http\Controllers\Api\Admin\MarketingController::class, 'campaigns']);
Route::get('admin/marketing/leads',                          [\App\Http\Controllers\Api\Admin\MarketingController::class, 'leads']);
Route::get('admin/marketing/conversations',                  [\App\Http\Controllers\Api\Admin\MarketingController::class, 'conversations']);
Route::get('admin/marketing/conversations/{id}/messages',    [\App\Http\Controllers\Api\Admin\MarketingController::class, 'conversationMessages'])->where('id', '[0-9]+');
Route::get('admin/marketing/followups',                      [\App\Http\Controllers\Api\Admin\MarketingController::class, 'followups']);
Route::get('admin/marketing/ai-actions',                     [\App\Http\Controllers\Api\Admin\MarketingController::class, 'aiActions']);
Route::get('admin/marketing/attribution',                    [\App\Http\Controllers\Api\Admin\MarketingController::class, 'attribution']);
