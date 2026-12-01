<?php

// SOLO LECTURA. O-U7-1 · lo que ULTRON lee AHORA de los planes vendibles en su captura del catálogo comercial
// (UltronCommercialCatalog::capture + planFacts, lo mismo que entra en el contexto de cada turno): para #2 y #4, si los
// beneficios están disponibles y completos, cuáles son comunicables, los que quedan en cuarentena y lo no resuelto; un resumen
// de los demás planes vendibles; y el veredicto INFORMATIVO del catálogo de la voz (StudioVoicePublications::state, sin red
// ni freno). Transacción READ ONLY explícita; sin datos de personas ni secretos.
// Uso: cd /var/www/api/backend && sudo -u www-data php < o-u7-1-contexto.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronPlanCommercialFacts;
use App\Services\UltronStudio\StudioVoicePublications;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$snap = app(UltronCommercialCatalog::class)->capture();
echo '[1] captura del catálogo de ULTRON: '.count($snap['plans']).' planes vendibles · huella '.substr((string) $snap['hash'], 0, 16)."…\n";
foreach ($snap['plans'] as $p) {
    $f = UltronCommercialCatalog::planFacts($p);
    $c = UltronPlanCommercialFacts::fromPlan($p);
    if (in_array((int) $p['id'], [2, 4], true)) {
        echo "  == plan #{$p['id']} · {$p['name']}\n";
        echo '     benefits_available '.$j($f['benefits_available']).' · benefits_complete '.$j($f['benefits_complete'])
            .' · comunicables '.count($f['benefits']).' · en cuarentena '.count((array) ($c['quarantined_benefits'] ?? []))."\n";
        echo '     comunicables: '.$j($f['benefits'])."\n";
        if (! empty($c['quarantined_benefits'])) {
            echo '     en cuarentena: '.mb_substr($j($c['quarantined_benefits']), 0, 600)."\n";
        }
        echo '     no resuelto: '.mb_substr($j(array_map(static fn ($u) => $u['reason'] ?? '?', (array) ($c['unresolved'] ?? []))), 0, 300)."\n";
    } else {
        echo sprintf("     #%d %s · disponibles %s · completos %s · comunicables %d\n", $p['id'], $p['name'], $j($f['benefits_available']),
            $j($f['benefits_complete']), count($f['benefits']));
    }
}

echo "\n[2] catálogo de la voz (informativo: sin red y sin echar el freno)\n";
$estado = StudioVoicePublications::state();
foreach (['canary', 'rest'] as $parte) {
    $cat = $estado[$parte]['catalog'] ?? null;
    if ($cat === null) {
        echo "    $parte: sin agente\n";

        continue;
    }
    echo "    $parte: huella publicada ".($cat['shortHash'] ?? '-').' · '.($cat['plans'] ?? '-').' planes · veredicto '.($cat['drift']['outcome'] ?? '-')
        .' · cambios '.mb_substr($j($cat['drift']['changes'] ?? []), 0, 500)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
