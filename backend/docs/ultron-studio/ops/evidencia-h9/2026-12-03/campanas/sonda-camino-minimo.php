<?php

// SOLO LECTURA (03-12-2026). Campañas automáticas: las piezas del camino mínimo que faltaba comprobar. Sin datos personales.
//  [C] números canarios del Studio por canal y estado (sin teléfonos ni huellas) y las banderas escalares de integraciones;
//  [P] cuántas cuentas ACTIVAS tienen cada llave de campañas (estrategias, plantillas, vínculos, autorizaciones, asistido), y si #27 y #26;
//  [I] si las cuentas #27 y #26 tienen un perfil laboral con el MISMO nombre completo (solo cuántos y el uuid de la identidad);
//  [W] precios de WhatsApp (números), textos legales por finalidad (sí/no), plantillas, envíos a Meta y correspondencias.
// Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-camino-minimo.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Services\Outreach\Run\OutreachConsentConfig;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

$bloque('C', function () use ($j): void {
    echo '[C] canarios por canal y estado: '.$j(DB::table('ultron_studio_canary_numbers')->selectRaw('channel, status, count(*) as n')->groupBy('channel', 'status')->get()->map(fn ($r) => (array) $r)->all())."\n";
    $plano = [];
    $aplanar = function ($a, $p) use (&$aplanar, &$plano): void {
        foreach ((array) $a as $k => $v) {
            $c = $p.'.'.$k;
            if (is_array($v) && ! array_is_list($v)) {
                $aplanar($v, $c);
            } elseif ((is_bool($v) || is_int($v)) && ! preg_match('/(key|secret|token|pepper|salt|phone|hash)/i', $c)) {
                $plano[$c] = $v;
            }
        }
    };
    $aplanar((array) config('ultron_studio.integrations'), 'ultron_studio.integrations');
    $aplanar((array) config('ultron_studio.canary_numbers'), 'ultron_studio.canary_numbers');
    echo '[C] banderas de integraciones y canarios: '.$j($plano)."\n";
});

$bloque('P', function () use ($j): void {
    $llaves = [];
    foreach ([App\Services\Outreach\Run\OutreachAccess::class, App\Services\UltronStudio\StudioStrategyConfig::class, App\Services\UltronStudio\StudioAccess::class] as $clase) {
        foreach ((new ReflectionClass($clase))->getConstants() as $v) {
            if (is_string($v) && preg_match('/^(ultron|commercial_automation)\.[a-z_]+$/', $v) === 1 && preg_match('/(strateg|template|binding|consent|assisted|simulate|commercial_automation)/', $v) === 1) {
                $llaves[$v] = true;
            }
        }
    }
    ksort($llaves);
    $activas = Admin::query()->get()->filter(fn (Admin $a) => $a->isActive());
    echo '[P] cuentas activas: '.$activas->count()."\n";
    foreach (array_keys($llaves) as $k) {
        $con = $activas->filter(fn (Admin $a) => CrmPermission::allows($a, $k))->map(fn (Admin $a) => (int) $a->id)->values()->all();
        echo '[P] '.str_pad($k, 44).' cuentas: '.str_pad((string) count($con), 3).' #27 '.$j(in_array(27, $con, true)).' · #26 '.$j(in_array(26, $con, true))."\n";
    }
});

$bloque('I', function () use ($j): void {
    $norm = static fn (?string $s): string => trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii((string) $s))));
    $perfiles = DB::table('staff_profiles as s')->join('identities as i', 'i.id', '=', 's.identity_id')->get(['s.full_name', 's.status', 'i.uuid']);
    echo '[I] perfiles laborales: '.$perfiles->count()."\n";
    foreach ([27, 26] as $id) {
        $a = Admin::query()->find($id);
        $n = $norm($a?->name);
        $m = $perfiles->filter(fn ($p) => $n !== '' && $norm($p->full_name) === $n);
        echo "[I] #$id: perfiles con el mismo nombre completo: ".$m->count().' '.$j($m->map(fn ($p) => ['identity' => (string) $p->uuid, 'status' => (string) $p->status])->values()->all())."\n";
    }
    if (Schema::hasTable('ultron_studio_person_bindings')) {
        echo '[I] vínculos de personas: '.DB::table('ultron_studio_person_bindings')->count()."\n";
    }
});

$bloque('W', function () use ($j): void {
    $precios = [];
    $o = (array) config('outreach');
    array_walk_recursive($o, function ($v, $k) use (&$precios): void {
        if (is_string($k) && str_starts_with($k, 'price_')) {
            $precios[$k] = $v;
        }
    });
    echo '[W] precios de WhatsApp (US$): '.$j($precios)."\n";
    foreach (['commercial', 'collections', 'service'] as $p) {
        echo '[W] texto legal '.str_pad($p, 12).' configurado: '.$j(OutreachConsentConfig::legalText($p) !== null)."\n";
    }
    foreach (['ultron_studio_message_templates', 'ultron_studio_meta_template_submissions', 'ultron_studio_template_meta_checks', 'outreach_consents'] as $t) {
        echo '[W] '.str_pad($t, 40).' '.(Schema::hasTable($t) ? DB::table($t)->count() : 'sin tabla')."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
