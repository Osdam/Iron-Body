<?php

// SOLO LECTURA (03-12-2026). Los cuatro ojos de PROMOVER 5c6acd6c (StudioPublications::assertFourEyes) para cada cuenta
// activa con ultron.publish: no puede la creadora, ni quien sea autora de frases de reglas copiadas en la versión
// (StudioRulePhraseAuthors::of). Va sola, en su propia transacción READ ONLY: en diag-promocion-5c6acd6c.php una lectura
// anterior dejó la transacción abortada (25P02) antes de este bloque. Solo ids y roles.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < diag-cuatro-ojos-5c6acd6c.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Services\UltronStudio\StudioPublications;
use App\Services\UltronStudio\StudioRulePhraseAuthors;
use App\Services\UltronStudio\StudioVersions;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    $v = app(StudioVersions::class)->findByUuid('5c6acd6c-d51e-43b2-b7f8-0e4e0dca9e0c');
    $co = new ReflectionMethod(StudioPublications::class, 'contentOf');
    $co->setAccessible(true);
    $contenido = $co->invoke(null, $v);
    $creadora = (int) $v->created_by_admin_id;
    $copiadas = new ReflectionMethod(StudioRulePhraseAuthors::class, 'copiedRevisions');
    $copiadas->setAccessible(true);
    echo '[1] 5c6acd6c creada por #'.$creadora.' · revisiones de frases copiadas en su contenido: '.count((array) $copiadas->invoke(null, $contenido))."\n";
    echo "[2] cuentas activas con ultron.publish:\n";
    foreach (Admin::query()->where('status', 'active')->orderBy('id')->get() as $ad) {
        if (! CrmPermission::allows($ad, 'ultron.publish')) {
            continue;
        }
        $autoria = StudioRulePhraseAuthors::of($contenido, (int) $ad->id);
        echo '    #'.$ad->id.' ('.$ad->role.'): '.((int) $ad->id === $creadora ? 'NO puede (creó la versión)'
            : (($autoria === null || $autoria === []) ? 'puede promover' : 'NO puede (autora de frases copiadas)'))."\n";
    }
} catch (Throwable $e) {
    echo 'ERROR de la sonda: '.get_class($e).' · '.mb_substr($e->getMessage(), 0, 300).' · '.basename($e->getFile()).':'.$e->getLine()."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
