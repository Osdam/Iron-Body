<?php

// SOLO LECTURA (03-12: adaptada a 5c6acd6c + cuatro ojos por cuenta). ¿Se puede promover hoy la versión 5c6acd6c (CANARY, c9.8) a PUBLISHED para «el resto»? Calcula con el
// MISMO código que la promoción (StudioPublications::promoteGated) cada puerta: la llave del motor, el estado y la
// integridad (promoteStateRefusal), la evidencia del canario con su deriva (evidenceFor, por reflexión: solo lee), el freno
// y la ventana (promoteEvidenceRefusal), y quién la creó (los cuatro ojos: la promueve otra persona). Dentro de una
// transacción READ ONLY explícita (en Laravel 12 el SET de la sesión no protege). Sin secretos ni datos de personas
// (de quien creó la versión, solo su id).
// Uso: cd /var/www/api/backend && sudo -u www-data php < diag-promocion.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\UltronStudio\StudioEngineReadings;
use App\Services\UltronStudio\StudioPublications;
use App\Services\UltronStudio\StudioPublishing;
use App\Services\UltronStudio\StudioVersions;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    echo '[1] llaves: marketing.ultron.studio_config='.$j(config('marketing.ultron.studio_config')).' · marketing.ultron.studio_prompts='.$j(config('marketing.ultron.studio_prompts'))
        .' · StudioPublishing::engineScope()='.StudioPublishing::engineScope().' · publishing_enabled='.$j(config('ultron_studio.publishing_enabled'))."\n";
    $versiones = app(StudioVersions::class);
    // 03-12: la versión a promover hoy es 5c6acd6c (c9.8 republicada tras el simulacro AU-5).
    $v = $versiones->findByUuid('5c6acd6c-d51e-43b2-b7f8-0e4e0dca9e0c');
    $a = $v->getAttributes();
    echo '[2] versión '.substr((string) $v->uuid, 0, 8).' · estado '.$v->statusEnum()->value.' · integridad '.$j(StudioVersions::integrityOk($v))
        .' · creada por admin #'.($a['created_by'] ?? $a['created_by_admin_id'] ?? $a['author_id'] ?? '?').' · cambio de estado '.($a['status_changed_at'] ?? '-')."\n";
    $estado = StudioPublications::promoteStateRefusal(StudioPublishing::engineScope(), $v->statusEnum(), StudioVersions::integrityOk($v));
    echo '[3] puerta de estado (llave del motor, CANARY, integridad): '.($estado === null ? 'PASA' : 'RECHAZA · '.$estado->errorCode.' · '.mb_substr($estado->getMessage(), 0, 200))."\n";
    $pub = app(StudioPublications::class);
    $m = new ReflectionMethod($pub, 'evidenceFor');
    $m->setAccessible(true);
    $ev = $m->invoke($pub, $v);
    $eva = $ev['evaluation'];
    echo '[4] evidencia del canario: horas '.$j($eva['hours'] ?? null).' · pasa '.$j($eva['passes'] ?? null).' · falla en '.$j($eva['failing'] ?? null)
        .' · huella '.substr((string) ($eva['evidenceHash'] ?? ''), 0, 16)."…\n";
    $deriva = $ev['dto']['drift'] ?? ($ev['measures']['drift'] ?? null);
    echo '    deriva (declarado frente al motor): '.mb_substr($j($deriva), 0, 900)."\n";
    $lecturas = app(StudioEngineReadings::class)->only([], ['governance.brake']);
    $b = new ReflectionMethod(StudioPublications::class, 'brakeState');
    $b->setAccessible(true);
    $freno = $b->invoke(null, $lecturas['extras']['governance.brake'] ?? null);
    $ventana = StudioPublishing::window();
    $abierta = StudioPublishing::windowOpenFor($ventana, now());
    echo '[5] freno del Studio: '.$freno.' · ventana '.$j($ventana).' · abierta ahora '.$j($abierta)."\n";
    $ev2 = StudioPublications::promoteEvidenceRefusal($eva, $ev['dto'], (string) ($eva['evidenceHash'] ?? ''), $freno, $abierta, is_array($ventana) ? ($ventana['label'] ?? null) : null);
    echo '[6] puerta de evidencia, freno y ventana: '.($ev2 === null ? 'PASA' : 'RECHAZA · '.$ev2->errorCode.' · '.mb_substr($ev2->getMessage(), 0, 200))."\n";
    // 03-12: los cuatro ojos de promover (assertFourEyes) para cada cuenta activa con ultron.publish: no la creadora y no
    // autora de frases de reglas copiadas en la versión (StudioRulePhraseAuthors::of). Solo ids y roles.
    $co = new ReflectionMethod(StudioPublications::class, 'contentOf');
    $co->setAccessible(true);
    $contenido = $co->invoke(null, $v);
    $creadora = (int) $v->created_by_admin_id;
    echo '[7] cuatro ojos (creada por #'.$creadora."), cuentas activas con ultron.publish:\n";
    foreach (\App\Models\Admin::query()->where('status', 'active')->orderBy('id')->get() as $ad) {
        if (! \App\Support\Access\CrmPermission::allows($ad, 'ultron.publish')) {
            continue;
        }
        $autoria = \App\Services\UltronStudio\StudioRulePhraseAuthors::of($contenido, (int) $ad->id);
        echo '    #'.$ad->id.' ('.$ad->role.'): '.((int) $ad->id === $creadora ? 'NO puede (creó la versión)'
            : (($autoria === null || $autoria === []) ? 'puede promover' : 'NO puede (autora de frases copiadas)'))."\n";
    }
} catch (Throwable $e) {
    echo 'ERROR de la sonda: '.get_class($e).' · '.mb_substr($e->getMessage(), 0, 300).' · '.basename($e->getFile()).':'.$e->getLine()."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
