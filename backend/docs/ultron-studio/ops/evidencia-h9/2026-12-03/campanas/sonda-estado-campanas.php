<?php

// SOLO LECTURA (03-12-2026). Estado REAL de «Campañas automáticas» (H9) en producción, sin desarrollar ni enviar nada:
//  [K] la constante del código (OutreachSendGate::SENDS_ENABLED_IN_CODE) y las banderas efectivas (outreach, gobierno de
//      estrategias, plantillas de Meta, eventos comerciales, textos legales de autorizaciones: solo si existen);
//  [S] el MISMO estado que pinta el Panel del CRM (OutreachReadModels::status, con la cuenta #27), recortado;
//  [D] los datos: estrategias, versiones, publicaciones, plantillas, vínculos de personas (ids de cuenta, estado; sin
//      documentos), autorizaciones de contacto, inscripciones/trabajos/decisiones por modo, frenos y últimas pasadas.
// Sin datos personales. Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-estado-campanas.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Services\Outreach\Run\OutreachAccess;
use App\Services\Outreach\Run\OutreachReadModels;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Core\RelativeTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$bloque = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT b');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 200)."\n";
    }
};
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('K', function () use ($j): void {
    echo '[K] OutreachSendGate::SENDS_ENABLED_IN_CODE = '.$j(OutreachSendGate::SENDS_ENABLED_IN_CODE)."\n";
    $o = (array) config('outreach');
    $plano = [];
    $aplanar = function ($a, $p = '') use (&$aplanar, &$plano) {
        foreach ((array) $a as $k => $v) {
            $c = $p === '' ? (string) $k : $p.'.'.$k;
            if (is_array($v) && $v !== [] && ! array_is_list($v)) {
                $aplanar($v, $c);
            } elseif (! preg_match('/(key|secret|token|text|phone|prompt|model)/i', $c)) {
                $plano[$c] = $v;
            }
        }
    };
    $aplanar($o, 'outreach');
    foreach ($plano as $k => $v) {
        if (preg_match('/(enabled|mode|cap|budget|reserve|hours|scheduler|monitor)/i', $k)) {
            echo '    '.str_pad($k, 52).' '.$j($v)."\n";
        }
    }
    $us = (array) config('ultron_studio');
    foreach (['strategies', 'meta_templates'] as $g) {
        foreach ((array) ($us[$g] ?? []) as $k => $v) {
            if (! is_array($v) && ! preg_match('/(key|secret|token|text)/i', (string) $k)) {
                echo '    ultron_studio.'.$g.'.'.str_pad((string) $k, 30).' '.$j($v)."\n";
            }
        }
    }
    echo '    commercial.events_enabled                         '.$j(config('commercial.events_enabled'))."\n";
    $legal = (array) config('outreach_consents');
    $hay = [];
    array_walk_recursive($legal, function ($v, $k) use (&$hay) {
        if (preg_match('/(text|version)/i', (string) $k)) {
            $hay[(string) $k] = ($hay[(string) $k] ?? 0) + (is_string($v) && trim($v) !== '' ? 1 : 0);
        }
    });
    echo '    outreach_consents: textos/versiones legales configurados '.$j($hay)."\n";
});

$bloque('S', function () use ($j): void {
    $s = app(OutreachReadModels::class)->status(new OutreachAccess(Admin::query()->findOrFail(27)), RelativeTime::utc(now()));
    foreach (['config', 'sources', 'brakes', 'globalStop', 'chain', 'publications', 'persons', 'templates', 'meta', 'channels', 'runs', 'mode', 'active'] as $k) {
        if (array_key_exists($k, $s)) {
            echo '[S] '.str_pad($k, 13).' '.mb_substr($j($s[$k]), 0, 700)."\n";
        }
    }
    echo '[S] claves del estado: '.implode(',', array_keys($s))."\n";
});

$bloque('D', function () use ($j): void {
    $cuenta = static function (string $t, string $col = 'status') use ($j): string {
        if (! Schema::hasTable($t)) {
            return 'sin tabla';
        }
        $n = DB::table($t)->count();
        if (Schema::hasColumn($t, $col)) {
            return $n.' '.$j(DB::table($t)->selectRaw("coalesce($col::text, '-') as s, count(*) as n")->groupBy('s')->pluck('n', 's')->all());
        }

        return (string) $n;
    };
    foreach (['ultron_studio_strategies', 'ultron_studio_strategy_versions', 'ultron_studio_strategy_publications', 'ultron_studio_message_templates',
        'ultron_studio_person_bindings', 'outreach_consents', 'outreach_enrollments', 'outreach_jobs', 'outreach_decisions', 'outreach_outcomes', 'outreach_brakes', 'outreach_runs'] as $t) {
        echo '[D] '.str_pad($t, 38).' '.$cuenta($t)."\n";
    }
    if (Schema::hasTable('ultron_studio_person_bindings')) {
        $cols = array_values(array_intersect(['admin_id', 'status', 'origin', 'verified_at', 'created_at', 'revoked_at'], Schema::getColumnListing('ultron_studio_person_bindings')));
        echo '[D] vínculos: '.$j(DB::table('ultron_studio_person_bindings')->orderBy('id')->get($cols)->map(fn ($r) => (array) $r)->all())."\n";
    }
    foreach (['outreach_enrollments', 'outreach_jobs', 'outreach_decisions'] as $t) {
        if (Schema::hasTable($t) && Schema::hasColumn($t, 'mode')) {
            echo '[D] '.$t.' por modo: '.$j(DB::table($t)->selectRaw('mode, count(*) as n, max(created_at) as ultimo')->groupBy('mode')->get()->map(fn ($r) => (array) $r)->all())."\n";
        }
    }
    if (Schema::hasTable('outreach_runs')) {
        $c = array_values(array_intersect(['kind', 'status', 'started_at', 'finished_at', 'mode'], Schema::getColumnListing('outreach_runs')));
        echo '[D] últimas pasadas: '.$j(DB::table('outreach_runs')->orderByDesc('id')->limit(5)->get($c)->map(fn ($r) => (array) $r)->all())."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
