<?php

// SOLO LECTURA (03-12-2026, General activo). Dos comprobaciones de la verificación posterior:
//  [1] ¿Qué recibe «el resto»? La oferta de prompts (UltronPromptOffer::forConversation, la MISMA que usa decide; nunca
//      lanza) para la canaria #991 y para varias conversaciones SIN plaza con actividad reciente: modo, motivo, versión y
//      paquete. La deriva de governance.canaryOnly en General está documentada; aquí se mira si afecta a lo servido.
//  [2] Línea de tiempo de las sesiones de #27 y #39 entre las 15:00 y ahora (inicio, último uso, cierre y motivo) y si
//      comparten navegador o red con la sesión de #27 que pidió el General (solo «igual/distinto»).
// Transacción READ ONLY explícita; SAVEPOINT por bloque. Sin textos, nombres, IPs ni agentes.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-oferta-resto-y-sesiones.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingMessage;
use App\Services\Marketing\Ultron\Prompts\UltronPromptOffer;
use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$bloque = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT b');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 180)."\n";
    }
};
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('1', function (): void {
    $scope = app(UltronScope::class);
    $recientes = MarketingMessage::query()->where('direction', 'inbound')->where('created_at', '>=', now()->subDays(2))->where('conversation_id', '<>', 991)
        ->orderByDesc('id')->limit(200)->pluck('conversation_id')->unique()->take(5)->values();
    foreach ($recientes->prepend(991) as $c) {
        $o = app(UltronPromptOffer::class)->forConversation((int) $c);
        $r = $o['response'] ?? [];
        echo '[1] #'.$c.' · pertenencia '.json_encode($scope->membership((int) $c)).' · oferta modo '.json_encode($r['mode'] ?? null).' · motivo '.json_encode($r['reason'] ?? null)
            .' · versión '.substr((string) ($r['version'] ?? ''), 0, 8).' · paquete '.substr((string) ($r['bundle_hash'] ?? ''), 0, 8)."\n";
    }
});

$bloque('2', function (): void {
    $ses = DB::table('admin_sessions')->whereIn('admin_id', [27, 39])->where(fn ($q) => $q->where('created_at', '>=', '2026-12-03 15:00:00')->orWhere('revoked_at', '>=', '2026-12-03 15:00:00')
        ->orWhere(fn ($w) => $w->whereNull('revoked_at')->where('last_seen_at', '>=', '2026-12-03 15:00:00')))->orderBy('created_at')
        ->get(['admin_id', 'user_agent', 'ip_address', 'created_at', 'last_seen_at', 'revoked_at', 'revoked_reason']);
    $ref = $ses->first(fn ($s) => (int) $s->admin_id === 27 && $s->created_at <= '2026-12-03 15:31:48' && ($s->revoked_at === null || $s->revoked_at >= '2026-12-03 15:31:48'));
    $red = fn ($ip) => implode('.', array_slice(explode('.', (string) $ip), 0, 3));
    echo "[2] sesiones de #27 y #39 desde las 15:00 UTC (comparadas con la de #27 que pidió el General a las 15:31:48):\n";
    foreach ($ses as $s) {
        $cmp = $ref === null ? '-' : ((md5((string) $s->user_agent) === md5((string) $ref->user_agent) ? 'mismo navegador' : 'otro navegador').' · '.($red($s->ip_address) === $red($ref->ip_address) ? 'misma red' : 'otra red'));
        echo '    #'.$s->admin_id.' · inicio '.substr((string) $s->created_at, 11, 8).' · último uso '.substr((string) $s->last_seen_at, 11, 8)
            .' · cierre '.($s->revoked_at ? substr((string) $s->revoked_at, 11, 8).' ('.$s->revoked_reason.')' : 'VIVA').' · '.$cmp
            .($ref !== null && $s->created_at === $ref->created_at && (int) $s->admin_id === 27 ? ' ← la que pidió' : '')."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
