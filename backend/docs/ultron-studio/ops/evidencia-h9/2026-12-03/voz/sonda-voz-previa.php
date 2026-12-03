<?php

// SOLO LECTURA (03-12-2026). Comprobaciones previas de Sofía Voice para AUT-VOZ-3 (A-7 y A-9 del protocolo, más perfil,
// consentimiento y frecuencia). Reutiliza la sonda del 02-12 (`general-20261202/voz-9/sonda-voz.php`) y añade:
//  [P] publicaciones de voz, agente y perfil publicados (sin contenido ni destinos);
//  [C] canarios de voz (contactos): estado y 4 últimos dígitos; consentimiento del destino; llamadas a él en 7 días;
//  [N] planes cambiados desde el veredicto del 24-11 (16:12:52 UTC).
// Sin números completos, ids de proveedor, contenidos ni secretos. Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-voz-previa.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Voice\VoiceContact;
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
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 180)."\n";
    }
};
// Columnas que nunca se imprimen.
$prohibida = static fn (string $c): bool => (bool) preg_match('/(encrypted|phone|token|secret|key|content|evidence|destination|transcript|prompt|payload|email|name_hash|ip_)/i', $c)
    && ! in_array($c, ['agent_id', 'voice_profile_id', 'studio_version_id', 'contact_id', 'publication_id'], true);
$filas = static function (string $tabla, ?callable $donde = null, int $max = 8) use ($prohibida, $j): void {
    $cols = array_values(array_filter(Schema::getColumnListing($tabla), fn ($c) => ! $prohibida($c)));
    $q = DB::table($tabla);
    if ($donde) {
        $donde($q);
    }
    $rs = $q->orderByDesc('id')->limit($max)->get($cols);
    echo "  $tabla (".DB::table($tabla)->count().' filas; columnas impresas: '.implode(',', $cols).")\n";
    foreach ($rs as $r) {
        echo '    '.mb_substr($j((array) $r), 0, 420)."\n";
    }
};
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · Bogotá '.now()->setTimezone('America/Bogota')->format('l Y-m-d H:i')."\n";

$bloque('P', function () use ($filas): void {
    echo "[P] PUBLICACIÓN, AGENTE Y PERFIL DE VOZ\n";
    $filas('ultron_studio_voice_publications', null, 4);
    $filas('ultron_studio_voice_agents', null, 4);
    $filas('ultron_studio_voice_profiles', null, 4);
});

$bloque('C', function () use ($j): void {
    echo "[C] CANARIOS DE VOZ Y CONSENTIMIENTO\n";
    $cols = Schema::getColumnListing('voice_contacts');
    foreach (VoiceContact::query()->orderBy('id')->get() as $c) {
        $tel = (string) ($c->phone ?? $c->phone_e164 ?? $c->phone_encrypted ?? '');
        $visible = array_filter($c->getAttributes(), fn ($v, $k) => ! preg_match('/(encrypted|phone|hash|name|note)/i', (string) $k), ARRAY_FILTER_USE_BOTH);
        echo '  contacto #'.$c->id.' · …'.substr(preg_replace('/\D/', '', $tel), -4).' · '.mb_substr($j($visible), 0, 360)."\n";
        $consent = DB::table('voice_consents')->where('contact_id', $c->id)->orderByDesc('id')->get();
        foreach ($consent as $k) {
            $vk = array_filter((array) $k, fn ($v, $kk) => ! preg_match('/(encrypted|phone|text|evidence|note|hash)/i', (string) $kk), ARRAY_FILTER_USE_BOTH);
            echo '    consentimiento '.mb_substr($j($vk), 0, 300)."\n";
        }
        if (in_array('contact_id', Schema::getColumnListing('voice_calls'), true)) {
            $siete = DB::table('voice_calls')->where('contact_id', $c->id)->where('created_at', '>=', now()->subDays(7))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
            echo '    llamadas a este contacto en 7 días: '.$j($siete).' · última '.(DB::table('voice_calls')->where('contact_id', $c->id)->max('created_at') ?? '-')."\n";
        }
    }
    echo '  columnas de voice_contacts: '.implode(',', array_values(array_filter($cols, fn ($c) => ! preg_match('/(encrypted)/i', $c))))."\n";
});

$bloque('N', function () use ($j): void {
    echo "[N] PLANES CAMBIADOS DESDE EL VEREDICTO DEL 24-11 16:12:52 UTC\n";
    $t = Schema::hasTable('plans') ? 'plans' : null;
    if ($t === null) {
        echo "  no hay tabla plans\n";

        return;
    }
    $cambiados = DB::table($t)->where('updated_at', '>', '2026-11-24 16:12:52')->orderBy('updated_at')->get(['id', 'updated_at']);
    echo '  planes con updated_at posterior: '.$cambiados->count().' · '.$j($cambiados->map(fn ($p) => '#'.$p->id.' '.substr((string) $p->updated_at, 0, 16))->all())."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
