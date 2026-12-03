<?php

// SOLO LECTURA (03-12-2026). Vigilancia de 60 min tras AUT-VOZ-3C (C-5, pedida por EX-E22-11): que los códigos de inicio de
// sesión siguen saliendo (retos de socios y de entrenadores en los últimos 30 min, verificados, y errores de Twilio en el
// log), el coste de la llamada #2 (reserva, Twilio tarifado, ElevenLabs) y los frenos de voz. Sin teléfonos ni nombres.
// Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-vigilancia.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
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
$desde = now()->subMinutes(30);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC (ventana: últimos 30 min)\n";

$bloque('O', function () use ($desde): void {
    $m = DB::table('member_auth_challenges')->where('created_at', '>=', $desde);
    $t = DB::table('trainer_auth_challenges')->where('created_at', '>=', $desde);
    echo '[O] códigos de socios: retos '.(clone $m)->count().' · verificados '.(clone $m)->whereNotNull('consumed_at')->count()
        .' · de entrenadores: retos '.(clone $t)->count().' · verificados '.(clone $t)->whereNotNull('consumed_at')->count()
        .' · último reto de socio '.substr((string) DB::table('member_auth_challenges')->max('created_at'), 11, 8).' · último verificado '.substr((string) DB::table('member_auth_challenges')->max('consumed_at'), 11, 8)."\n";
    $err = 0;
    foreach (glob(storage_path('logs/*.log')) ?: [] as $f) {
        foreach (new SplFileObject($f) as $l) {
            $l = (string) $l;
            if (preg_match('/^\[(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d)/', $l, $x) && ($x[1].' '.$x[2]) >= $desde->format('Y-m-d H:i:s') && preg_match('/twilio|verify|otp|sms/i', $l) && preg_match('/\.(ERROR|CRITICAL|WARNING):/', $l)) {
                $err++;
            }
        }
    }
    echo '    ERROR/WARNING de Twilio/Verify/OTP/SMS en el log: '.$err."\n";
});

$bloque('C', function (): void {
    $c = DB::table('voice_calls')->where('id', 2)->first(['status', 'reserved_micros', 'provider_cost_micros', 'carrier_cost_micros', 'duration_seconds', 'budget_day']);
    echo '[C] llamada #2: '.json_encode($c)."\n";
    echo '    llamadas totales hoy: '.DB::table('voice_calls')->where('created_at', '>=', '2026-12-03 00:00:00')->count().' · vivas: '.DB::table('voice_calls')->whereIn('status', ['requested', 'dialing', 'active', 'ambiguous'])->count()."\n";
});

$bloque('F', function (): void {
    $f = DB::table('voice_brakes')->orderBy('id')->get();
    foreach ($f as $b) {
        $a = (array) $b;
        echo '[F] freno #'.$a['id'].' · '.($a['reason'] ?? '-').' · '.($a['open_key'] ?? $a['key'] ?? '-').' · '.substr((string) ($a['created_at'] ?? ''), 0, 16)."\n";
    }
    echo '    VoiceBrake::isOpen = '.json_encode(App\Services\Telephony\VoiceBrake::isOpen())."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
