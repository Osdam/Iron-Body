<?php
/*
 * SONDA DE SOLO LECTURA (02-12-2026, architect): la lista previa del modo General
 * (GeneralReadiness::evaluate) evaluada en producción, más el contexto que la explica.
 *
 * - Transacción READ ONLY explícita (en Laravel 12 el SET de sesión no protege: ante un 25006 reconecta y repite).
 *   Dentro de una transacción Laravel NO reintenta (Connection::handleQueryException con transactions >= 1).
 * - Aborta sin evaluar si la caché de base de datos usa OTRA conexión (borraría entradas caducadas fuera de la
 *   transacción).
 * - Nada de secretos ni teléfonos: estados, ids internos, recuentos. Termina con rollBack.
 * Uso: ssh -o BatchMode=yes ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < diag-readiness.php
 */

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Models\Incident;
use App\Models\MarketingAgentSetting;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingMessage;
use App\Models\RolePermission;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationApproval;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\Ultron\Operations\GeneralReadiness;
use App\Services\Marketing\Ultron\Operations\OperationsGuard;
use App\Services\Marketing\Ultron\Prompts\UltronPromptOffer;
use App\Services\Marketing\Ultron\UltronPublishedConfig;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\UltronOperations\StudioReadingsBridge;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$out = static function (string $linea): void {
    fwrite(STDOUT, $linea.PHP_EOL);
};
$j = static fn ($v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
// Cada sección en su punto de guardado: si una falla, se deshace solo ella y la transacción de fuera sigue viva.
$seccion = static function (string $nombre, Closure $fn) use ($out): void {
    DB::beginTransaction();
    try {
        $fn();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();
        $out('SECCION_FALLIDA '.$nombre.' '.get_class($e));
    }
};

$porDefecto = DB::getDefaultConnection();
$conexionCache = config('cache.stores.database.connection') ?: $porDefecto;
$out('cache_store='.config('cache.default').' cache_conn_es_la_de_por_defecto='.($conexionCache === $porDefecto ? 'si' : 'no'));
if (config('cache.default') === 'database' && $conexionCache !== $porDefecto) {
    $out('ABORTO: la cache de base de datos usa otra conexion; evaluate() podria borrar entradas caducadas fuera de la transaccion.');
    exit(3);
}

DB::statement('SET default_transaction_read_only = on');
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');

try {
    $ro = DB::selectOne('show transaction_read_only');
    $valorRo = (string) ($ro->transaction_read_only ?? '?');
    $out('transaction_read_only='.$valorRo);
    if ($valorRo !== 'on') {
        $out('ABORTO: la transaccion no es de solo lectura.');
        DB::rollBack();
        exit(2);
    }
    $out('ahora_utc='.now()->utc()->toIso8601String().' app_tz='.config('app.timezone'));

    // 1) LA LISTA PREVIA
    $seccion('readiness', function () use ($out) {
        $r = app(GeneralReadiness::class)->evaluate();
        foreach ($r['items'] as $i) {
            $out(sprintf('ITEM %-30s %-8s | %s | %s', $i['key'], $i['status'], $i['label'], $i['detail']));
        }
        $out('READY='.($r['ready'] ? 'true' : 'false').' hash8='.substr((string) $r['hash'], 0, 8));
    });

    // 2) Techo, llaves del motor y modo efectivo
    $seccion('llaves', function () use ($out) {
        $out('ceiling_marketing.ultron.enabled='.(config('marketing.ultron.enabled') ? 'true' : 'false')
            .' studio_prompts_key='.UltronPromptOffer::key()
            .' studio_config_scope='.UltronPublishedConfig::scope()
            .' effective_mode='.app(UltronScope::class)->effectiveMode());
    });

    // 3) Ajustes de operación (fila única)
    $seccion('ajustes', function () use ($out, $j) {
        $a = MarketingAgentSetting::query()->find(MarketingAgentSwitch::ROW_ID);
        if ($a === null) {
            $out('AJUSTES no hay fila');

            return;
        }
        $campos = ['paused', 'paused_at', 'resumed_at', 'scope', 'general_activated_at', 'operations_version', 'canary_capacity',
            'canary_auto_assign', 'canary_auto_max_per_hour', 'canary_auto_recent_hours', 'canary_idle_minutes',
            'canary_long_occupancy_minutes', 'human_cooldown_minutes', 'general_recency_minutes',
            'general_budget_turns_per_hour', 'general_budget_turns_per_day', 'general_descent_thresholds'];
        $fila = [];
        foreach ($campos as $c) {
            $v = $a->getAttribute($c);
            $fila[$c] = $v instanceof DateTimeInterface ? $v->format(DATE_ATOM) : $v;
        }
        $decl = is_array($a->general_declarations) ? $a->general_declarations : [];
        $fila['general_declarations'] = array_map(fn ($d) => is_array($d) && isset($d['declared_at']) ? 'declared_at='.$d['declared_at'] : 'sin declarar', $decl);
        $out('AJUSTES '.$j($fila));
    });

    // 4) Plazas, aprobaciones, versiones del Studio
    $seccion('plazas', function () use ($out, $j) {
        $plazas = UltronCanarySlot::query()->active()->orderBy('id')->get();
        $out('PLAZAS_ACTIVAS='.$plazas->count().' '.$j($plazas->map(fn ($p) => [
            'id' => (int) $p->id, 'conversation_id' => (int) $p->conversation_id, 'origin' => $p->origin,
            'suspended' => $p->suspended_at !== null,
        ])->all()));
    });
    $seccion('aprobaciones', function () use ($out, $j) {
        $filas = UltronOperationApproval::query()->selectRaw('kind, status, count(*) as n')->groupBy('kind', 'status')->get();
        $out('APROBACIONES '.$j($filas->map(fn ($f) => $f->kind.'/'.$f->status.'='.(int) $f->n)->all()));
    });
    $seccion('studio', function () use ($out, $j) {
        $out('STUDIO_VERSIONS '.$j(app(StudioReadingsBridge::class)->versions()));
    });

    // 5) Vigía y guarda (marcas de la caché) y medidas de la última hora contra los umbrales
    $seccion('marcas', function () use ($out) {
        $out('vigia_ultima_pasada='.((string) Cache::get(GeneralReadiness::WATCHDOG_LAST_RUN_KEY)).' guarda_ultima_pasada='.((string) Cache::get(GeneralReadiness::GUARD_LAST_RUN_KEY)));
    });
    $seccion('medidas_guarda', function () use ($out, $j) {
        $out('MEDIDAS_ULTIMA_HORA '.$j(app(OperationsGuard::class)->measures()));
    });

    // 6) Incidentes altos o críticos abiertos (sin título: puede llevar nombres)
    $seccion('incidentes', function () use ($out, $j) {
        $inc = Incident::query()
            ->whereIn('status', [Incident::STATUS_OPEN, Incident::STATUS_ACKNOWLEDGED])
            ->whereIn('severity', [Incident::SEVERITY_HIGH, Incident::SEVERITY_CRITICAL])
            ->orderBy('id')->get(['id', 'kind', 'severity', 'status', 'created_at']);
        $out('INCIDENTES_ALTOS_ABIERTOS='.$inc->count().' '.$j($inc->map(fn ($i) => [(int) $i->id, $i->kind, $i->severity, $i->status, optional($i->created_at)->toIso8601String()])->all()));
    });

    // 7) Volumen real (para dimensionar presupuesto): entrantes de personas y eventos de turno
    $seccion('volumen', function () use ($out, $j) {
        $in = MarketingMessage::DIRECTION_INBOUND;
        $lead = MarketingMessage::SENDER_LEAD;
        $v = [];
        foreach (['24h' => now()->subDay(), '7d' => now()->subDays(7)] as $k => $desde) {
            $v['entrantes_'.$k] = MarketingMessage::query()->where('direction', $in)->where('sender_type', $lead)->where('created_at', '>=', $desde)->count();
            $v['conversaciones_con_entrante_'.$k] = (int) MarketingMessage::query()->where('direction', $in)->where('sender_type', $lead)->where('created_at', '>=', $desde)->distinct()->count('conversation_id');
            $v['eventos_turno_'.$k] = MarketingAutomationEvent::query()->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)->where('created_at', '>=', $desde)->count();
        }
        $pico = DB::selectOne("select date_trunc('hour', created_at) as h, count(*) as n from marketing_messages where direction = ? and sender_type = ? and created_at >= ? group by 1 order by 2 desc limit 1", [$in, $lead, now()->subDays(7)]);
        $v['pico_entrantes_por_hora_7d'] = $pico === null ? null : ['hora' => (string) $pico->h, 'n' => (int) $pico->n];
        $picoDia = DB::selectOne("select date_trunc('day', created_at) as d, count(*) as n from marketing_messages where direction = ? and sender_type = ? and created_at >= ? group by 1 order by 2 desc limit 1", [$in, $lead, now()->subDays(7)]);
        $v['pico_entrantes_por_dia_7d'] = $picoDia === null ? null : ['dia' => (string) $picoDia->d, 'n' => (int) $picoDia->n];
        $out('VOLUMEN '.$j($v));
    });

    // 8) Atención humana entre las conversaciones de WhatsApp con entrante en 7 días (lo que el General excluiría)
    $seccion('atencion_humana', function () use ($out, $j) {
        $fila = DB::table('marketing_conversations as c')
            ->where('c.channel', 'whatsapp')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('marketing_messages as m')
                ->whereColumn('m.conversation_id', 'c.id')
                ->where('m.direction', MarketingMessage::DIRECTION_INBOUND)
                ->where('m.sender_type', MarketingMessage::SENDER_LEAD)
                ->where('m.created_at', '>=', now()->subDays(7)))
            ->selectRaw('count(*) as total,
                sum(case when c.human_takeover then 1 else 0 end) as relevo,
                sum(case when c.assigned_to_admin_id is not null then 1 else 0 end) as asignada,
                sum(case when c.staff_review_pending then 1 else 0 end) as revision,
                sum(case when c.human_takeover or c.assigned_to_admin_id is not null or c.staff_review_pending then 1 else 0 end) as alguna_humana,
                sum(case when not c.ai_enabled then 1 else 0 end) as ia_apagada,
                sum(case when c.status = ? then 1 else 0 end) as cerradas', ['closed'])
            ->first();
        $out('ATENCION_HUMANA_7D '.$j(array_map(fn ($x) => (int) $x, (array) $fila)));
    });

    // 9) Titulares de las llaves (recuento, sin nombres). Réplica de RolePermissionPolicy::effectiveFor SIN su caché
    //    (Cache::remember escribiría): defectos del código + filas de role_permissions leídas aquí.
    $seccion('llaves_titulares', function () use ($out, $j) {
        $overrides = [];
        foreach (RolePermission::query()->get(['role', 'permission', 'granted']) as $row) {
            $overrides[$row->role][$row->permission] = (bool) $row->granted;
        }
        $efectivos = function (string $rol) use ($overrides): array {
            $e = [];
            foreach (CrmPermission::defaultsFor($rol) as $p) {
                $e[CrmPermission::canonical($p)] = true;
            }
            foreach ($overrides[$rol] ?? [] as $raw => $g) {
                $p = CrmPermission::canonical($raw);
                if ($g) {
                    $e[$p] = true;
                } else {
                    unset($e[$p]);
                }
            }

            return $e;
        };
        $llaves = ['ultron.operations_view', 'ultron.operations_manage', 'ultron.brake_engage', 'ultron.brake_release', 'ultron.mode_general', 'marketing.agent.manage'];
        $cuenta = array_fill_keys($llaves, 0);
        $roles = [];
        foreach (Admin::query()->where('status', 'active')->get(['id', 'role']) as $adm) {
            $e = $efectivos((string) $adm->role);
            foreach ($llaves as $k) {
                if (isset($e[CrmPermission::canonical($k)])) {
                    $cuenta[$k]++;
                    if ($k === 'ultron.mode_general') {
                        $roles[(string) $adm->role] = ($roles[(string) $adm->role] ?? 0) + 1;
                    }
                }
            }
        }
        $out('TITULARES_LLAVES '.$j($cuenta).' roles_con_mode_general='.$j($roles));
    });
} catch (Throwable $e) {
    $out('EXCEPCION '.get_class($e));
} finally {
    DB::rollBack();
    $out('FIN rollBack hecho');
}
