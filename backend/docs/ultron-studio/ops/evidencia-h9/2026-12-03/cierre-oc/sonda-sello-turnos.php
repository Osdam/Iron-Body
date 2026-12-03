<?php

// SOLO LECTURA (03-12-2026, cierre del Centro de Operaciones). El sello del Studio de cada turno de ULTRON desde una hora
// UTC: lo escribe el motor en `marketing_ai_actions.metadata.studio` (estado, versión) y `metadata.studio_prompts`
// (lo ofrecido/observado de los prompts y el paquete), NO en la fila del mensaje. Imprime por acción: id, hora,
// conversación, tipo, el sello recortado y si casa con 5c6acd6c / 863bc1f6. Sin textos, teléfonos ni nombres.
// Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps "cd /var/www/api/backend && sudo -u www-data env DESDE='2026-12-03 15:42:25' php" < sonda-sello-turnos.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$desde = getenv('DESDE') ?: '2026-12-03 15:42:25';
if (preg_match('/^2026-12-0[3-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$/D', $desde) !== 1) {
    echo "DESDE inválido\n";
    exit(2);
}
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · turnos desde {$desde} UTC\n";
$cols = array_values(array_intersect(['id', 'created_at', 'conversation_id', 'action_type', 'type', 'status', 'metadata'], Schema::getColumnListing('marketing_ai_actions')));
$filas = DB::table('marketing_ai_actions')->where('created_at', '>=', $desde)->orderBy('id')->limit(60)->get($cols);
echo '[1] acciones: '.$filas->count()."\n";
$casan = 0;
$conSello = 0;
foreach ($filas as $f) {
    $m = json_decode((string) ($f->metadata ?? 'null'), true) ?: [];
    $s = $m['studio'] ?? null;
    $p = $m['studio_prompts'] ?? null;
    $txt = json_encode(['studio' => $s, 'studio_prompts' => $p], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tieneSello = is_array($s);
    $conSello += $tieneSello ? 1 : 0;
    $version = str_contains($txt, '5c6acd6c');
    $paquete = str_contains($txt, '863bc1f6');
    $casan += ($version && $paquete) ? 1 : 0;
    echo '    #'.$f->id.' · '.substr((string) $f->created_at, 11, 8).' · conv '.($f->conversation_id ?? '-').' · '.($f->action_type ?? $f->type ?? '-')
        .' · sello '.($tieneSello ? 'sí' : 'NO').' · 5c6acd6c '.($version ? 'sí' : 'no').' · 863bc1f6 '.($paquete ? 'sí' : 'no')
        .' · '.mb_substr((string) preg_replace('/\d{7,}/', '…', $txt), 0, 220)."\n";
}
echo '[2] con sello: '.$conSello.' de '.$filas->count().' · con versión 5c6acd6c y paquete 863bc1f6: '.$casan."\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
