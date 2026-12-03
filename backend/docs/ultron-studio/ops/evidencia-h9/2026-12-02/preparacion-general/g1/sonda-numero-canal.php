<?php
// SOLO LECTURA. ¿El phone_number_id del eco (…7717) es el del canal conectado? Solo los 4 últimos dígitos.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\WhatsappBusinessIntegration;
use Illuminate\Support\Facades\DB;
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$cola = static fn ($v) => $v === null || $v === '' ? '-' : '…'.substr((string) $v, -4);
try {
    foreach (WhatsappBusinessIntegration::query()->orderBy('id')->get() as $i) {
        $a = $i->getAttributes();
        echo 'integración #'.$i->id.' · estado '.($a['status'] ?? '-').' · waba '.$cola($a['waba_id'] ?? null).' · phone_number_id '.$cola($a['phone_number_id'] ?? null).' · número '.$cola($a['display_phone_number'] ?? null)."\n";
    }
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
