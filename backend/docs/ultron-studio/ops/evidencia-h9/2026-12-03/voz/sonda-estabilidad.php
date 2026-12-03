<?php

// SOLO LECTURA (03-12-2026). ¿Siguen estables ULTRON General y WhatsApp? Se pasa ANTES y DESPUÉS de cada mando de voz
// que reinicia las colas (queue:restart). Últimos 15 min (y cola actual):
//  [G] General: modo, freno, contadores de operación, presupuesto consumido, salientes de ULTRON y su estado;
//  [W] WhatsApp: eventos de Meta recibidos por estado (pendiente/procesado/fallido) y el más viejo sin procesar; mensajes
//      salientes por estado; ecos de la app;
//  [Q] colas: trabajos pendientes por cola y su antigüedad; fallidos; ERROR/CRITICAL del log.
// Sin textos, teléfonos ni nombres. Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-estabilidad.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingAgentSetting;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Services\Marketing\Ultron\Operations\OperationsMetrics;
use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Support\Facades\DB;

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
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
    }
};
$desde = now()->subMinutes(15);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC (ventana: últimos 15 min)\n";

$bloque('G', function () use ($desde, $j): void {
    $a = MarketingAgentSetting::query()->firstOrFail();
    $s = app(UltronScope::class);
    $ia = MarketingMessage::query()->where('created_at', '>=', $desde)->where('direction', 'outbound')->where('sender_type', 'ai');
    echo '[G] modo '.$s->effectiveMode().' · General '.$j($s->generalActive($a)).' · freno '.$j($s->brakeEngaged()).' · pausado '.$j((bool) $a->paused)
        .' · contadores '.$j(app(OperationsMetrics::class)->counters($desde)).' · admitidos 1 h '.$s->admittedTurnsSince(now()->subHour()).'/'.$a->general_budget_turns_per_hour
        .' · salientes de ULTRON '.(clone $ia)->count().' '.$j((clone $ia)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all())."\n";
});

$bloque('W', function () use ($desde, $j): void {
    $ev = MetaWebhookEvent::query()->where('created_at', '>=', $desde);
    $sinProcesar = MetaWebhookEvent::query()->whereIn('status', ['pending', 'processing'])->min('created_at');
    $out = MarketingMessage::query()->where('created_at', '>=', $desde)->where('direction', 'outbound');
    echo '[W] eventos de Meta '.(clone $ev)->count().' por estado '.$j((clone $ev)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all())
        .' · fallidos/muertos totales en 15 min '.(clone $ev)->whereIn('status', ['failed', 'dead'])->count()
        .' · el más viejo sin procesar '.($sinProcesar ? max(0, now()->diffInSeconds($sinProcesar, true)).' s' : 'ninguno')
        .' · entrantes '.MarketingMessage::query()->where('created_at', '>=', $desde)->where('direction', 'inbound')->count()
        .' · salientes por remitente/estado '.$j((clone $out)->selectRaw("sender_type || '/' || coalesce(status, '-') as k, count(*) as n")->groupBy('k')->pluck('n', 'k')->all())."\n";
});

$bloque('Q', function () use ($desde, $j): void {
    $pend = DB::table('jobs')->selectRaw('queue, count(*) as n, min(available_at) as v')->groupBy('queue')->get()
        ->mapWithKeys(fn ($r) => [$r->queue => $r->n.' ('.max(0, time() - (int) $r->v).' s)'])->all();
    $t = $desde->copy()->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    $err = 0;
    foreach (glob(storage_path('logs/*.log')) ?: [] as $f) {
        foreach (new SplFileObject($f) as $l) {
            if (preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', (string) $l, $m) && ($m[1].' '.$m[2]) >= $t) {
                $err++;
            }
        }
    }
    echo '[Q] colas pendientes '.$j($pend).' · fallidos en 15 min '.$j(DB::table('failed_jobs')->where('failed_at', '>=', $desde)->selectRaw('queue, count(*) as n')->groupBy('queue')->pluck('n', 'queue')->all())
        .' · ERROR/CRITICAL en 15 min '.$err."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
