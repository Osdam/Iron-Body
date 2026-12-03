<?php
// SOLO LECTURA (03-12-2026). El canario de voz (ultron_studio_canary_numbers): estado, 4 últimos dígitos, consentimiento
// atestiguado, quién lo registró/autorizó/activó (ids y roles) y cuándo; llamadas a ese número en 7 días y hoy (frecuencia).
// Sin números completos ni nombres. Transacción READ ONLY explícita.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\UltronStudio\StudioCanaryNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    $cols = Schema::getColumnListing('ultron_studio_canary_numbers');
    echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · columnas: ".implode(',', array_filter($cols, fn ($c) => ! str_contains($c, 'encrypted')))."\n";
    foreach (StudioCanaryNumber::query()->orderBy('id')->get() as $c) {
        $a = array_filter($c->getAttributes(), fn ($v, $k) => ! preg_match('/(encrypted|hash|name|note|evidence|text)/i', (string) $k), ARRAY_FILTER_USE_BOTH);
        $tel = preg_replace('/\D/', '', (string) $c->phone_encrypted);
        echo '[1] canario #'.$c->id.' · …'.substr($tel, -4).' · '.mb_substr(json_encode($a, JSON_UNESCAPED_UNICODE), 0, 600)."\n";
        if (Schema::hasColumn('voice_calls', 'to_hash') || Schema::hasColumn('voice_calls', 'canary_number_id')) {
            $col = Schema::hasColumn('voice_calls', 'canary_number_id') ? 'canary_number_id' : null;
            if ($col) {
                echo '    llamadas a este canario: 7 días '.DB::table('voice_calls')->where($col, $c->id)->where('created_at', '>=', now()->subDays(7))->count()
                    .' · total '.DB::table('voice_calls')->where($col, $c->id)->count().' · última '.(DB::table('voice_calls')->where($col, $c->id)->max('created_at') ?? '-')."\n";
            }
        }
    }
    echo '[2] canarios vivos (pending/authorized/active): '.StudioCanaryNumber::query()->whereIn('status', StudioCanaryNumber::LIVE)->count()
        .' · activos: '.StudioCanaryNumber::query()->where('status', StudioCanaryNumber::STATUS_ACTIVE)->count()."\n";
    echo '[3] voice_calls: columnas '.implode(',', array_filter(Schema::getColumnListing('voice_calls'), fn ($c) => ! preg_match('/(encrypted|phone|to_|from_)/', $c)))."\n";
    echo '    salientes en 7 días: '.DB::table('voice_calls')->where('created_at', '>=', now()->subDays(7))->count().' · total histórico: '.DB::table('voice_calls')->count()."\n";
} catch (Throwable $e) {
    echo 'FALLO: '.get_class($e).' · '.mb_substr($e->getMessage(), 0, 200)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
