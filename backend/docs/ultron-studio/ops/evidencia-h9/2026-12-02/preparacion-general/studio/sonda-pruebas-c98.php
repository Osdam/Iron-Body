<?php

// SOLO LECTURA. Las tres primeras pruebas reales con 5c6acd6c en la canaria (#991), desde la publicación (13:07:36 UTC):
// [1] por turno: entrante, saliente, intención, origen del texto (modelo o respaldo y cuál), el revisor, la comprobación del
//     servidor, la regeneración, el sello de la versión y el paquete ofrecido y observado; y para la pregunta 4, la regla
//     de IM-OC-1 (b): el tipo del resolutor (HOW_TO_START) y la «intención de empezar» sobre el texto (evaluadas hoy);
// [2] el horario oficial (base de conocimiento, categoría `schedule`: texto y ventanas);
// [3] la evidencia del canario de 5c6acd6c con el MISMO cálculo que la promoción (evidenceFor, por reflexión: solo lee);
// [4] el carril: líneas de SendUltronEventToN8n de hoy en los registros de cada worker;
// [5] ERROR de hoy en laravel.log y trabajos fallidos desde la publicación.
// Transacción READ ONLY explícita y un punto de guardado por bloque. Textos: solo los de la conversación de prueba del
// propietario. Sin secretos. Adaptada de im-oc-1-20261201/kit-despliegue/imoc1-turnos.php.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-pruebas-c98.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingConversation;
use App\Models\UltronStudio\StudioVersion;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\GymFactsProvider;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronReplyFitter;
use App\Services\UltronStudio\StudioPublications;
use Illuminate\Support\Facades\DB;

const DESDE = '2026-12-02 13:07:36';
const INTENCION_DE_EMPEZAR = '/\b(empez|empiez|empec|comenz|comienz|comenc|inici|inscrib|inscripc|afili|matricul|unirme|unirse|me uno|arranc|anotarme|me anoto)/u';

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$paso = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT bloque');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT bloque');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT bloque');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 200)."\n";
    }
};
$id = (int) DB::table('ultron_canary_slots')->whereNull('released_at')->where('slot_no', 1)->value('conversation_id');
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · plaza 1 = #'.$id.' · desde '.DESDE." UTC\n";

$paso('1', function () use ($id, $j): void {
    foreach (DB::table('marketing_messages')->where('conversation_id', $id)->where('created_at', '>=', DESDE)->orderBy('id')->get() as $msg) {
        $meta = json_decode((string) $msg->metadata, true) ?: [];
        echo sprintf("    msg #%d · %s · %s · %s · estado %s · tipo %s · origen %s · %d car.\n", $msg->id, $msg->created_at, $msg->direction, $msg->sender_type,
            $msg->status, $meta['kind'] ?? '-', $meta['origin'] ?? '-', mb_strlen((string) $msg->body));
    }
    foreach (DB::table('marketing_automation_events')->where('conversation_id', $id)->where('created_at', '>=', DESDE)->orderBy('id')->get() as $e) {
        echo sprintf("    evento #%d · %s · %s · estado %s · intentos %s · mensaje %s\n", $e->id, $e->created_at, $e->event_type, $e->status, $e->attempts ?? '-', $e->message_id ?? '-');
    }
    $conv = MarketingConversation::query()->findOrFail($id);
    $mem = app(ConversationMemoryService::class);
    $filas = DB::table('marketing_ai_actions')->where('conversation_id', $id)->where('created_at', '>=', DESDE)->orderBy('id')->get();
    echo '[1] acciones de ULTRON desde la publicación: '.count($filas)."\n";
    foreach ($filas as $f) {
        $m = json_decode((string) $f->metadata, true) ?: [];
        $ent = DB::table('marketing_messages')->where('id', $m['message_id'] ?? 0)->first();
        $sal = DB::table('marketing_messages')->where('id', $m['outbound']['message_id'] ?? 0)->first();
        $ts = $sal ? (string) $sal->body : '';
        echo "\n======== acción #{$f->id} · {$f->action_type} · {$f->created_at} UTC · estado {$f->status} ========\n";
        echo 'ENTRANTE: '.($ent ? (string) $ent->body : '-')."\n";
        echo 'SALIENTE ('.mb_strlen($ts).' car.; medida '.UltronReplyFitter::measure($ts).'): '.$ts."\n";
        foreach (['intent', 'origin', 'source', 'fallback_mode', 'fallback_reason', 'policy_violations', 'tools_requested', 'risk_flags', 'critic_override',
            'discarded_draft_check', 'register', 'length', 'blocked_reason', 'superseded'] as $k) {
            if (array_key_exists($k, $m)) {
                echo "  $k = ".mb_substr($j($m[$k]), 0, 500)."\n";
            }
        }
        if (isset($m['regeneration'])) {
            $r = (array) $m['regeneration'];
            echo '  regeneration = '.mb_substr($j(array_intersect_key($r, array_flip(['drafts', 'checks', 'critics', 'rewrites', 'consistent', 'check_errors']))), 0, 700)."\n";
        }
        echo '  studio = '.$j(array_intersect_key((array) ($m['studio'] ?? []), array_flip(['state', 'seq', 'part', 'version', 'reason', 'mode'])))."\n";
        $sp = (array) ($m['studio_prompts'] ?? []);
        $of = (array) ($sp['offered'] ?? []);
        $ob = (array) ($sp['observed'] ?? []);
        echo '  studio_prompts: state='.($sp['state'] ?? '-').' · ofrecida '.($of['mode'] ?? '-').' '.substr((string) ($of['version'] ?? ''), 0, 8).' '.substr((string) ($of['bundleHash'] ?? ''), 0, 8)
            .' · observada '.($ob['mode'] ?? '-').' '.substr((string) ($ob['bundleHash'] ?? ''), 0, 8).' flujo '.($ob['flowRev'] ?? '-')."\n";
        if (isset($m['critic'])) {
            $c = (array) $m['critic'];
            echo '  CRITIC: verdict='.($c['verdict'] ?? '?').' · score='.$j($c['score'] ?? null).' · attempt='.$j($c['attempt'] ?? null).' · hard_fail='.$j($c['hard_fail'] ?? null).' · issues='.mb_substr($j($c['issues'] ?? null), 0, 500)."\n";
        }
        if (! empty($m['discarded_draft'])) {
            echo '  borrador descartado ('.mb_strlen((string) $m['discarded_draft']).'): '.mb_substr((string) $m['discarded_draft'], 0, 500)."\n";
        }
        if ($ent) {
            $res = app(ReferenceResolver::class)->resolve((string) $ent->body, $mem->load($conv), $mem->sellablePlansForMemory());
            $empezar = preg_match(INTENCION_DE_EMPEZAR, SalesAgentDecisionSchema::normalize((string) $ent->body)) === 1;
            echo '  IM-OC-1 (b), evaluada hoy: resolutor '.$j($res['type'] ?? null).' (HOW_TO_START='.ReferenceResolver::HOW_TO_START.') · intención de empezar '.$j($empezar)
                .' → ¿cómo empezar? '.$j((($res['type'] ?? null) === ReferenceResolver::HOW_TO_START) && $empezar)."\n";
        }
        echo '  claves de metadata: '.implode(',', array_keys($m))."\n";
    }
});

$paso('2', function () use ($j): void {
    $g = app(GymFactsProvider::class);
    echo "\n[2] horario oficial (GymFactsProvider): ".$j($g->openingHours())."\n";
    echo '    ventanas (metadata.windows): '.$j($g->openingWindows())."\n";
    foreach (DB::table('marketing_knowledge_items')->where('category', 'schedule')->orderBy('id')->get() as $k) {
        echo '    ítem #'.$k->id.' · activo '.$j($k->is_active ?? $k->active ?? null).' · vigencia '.($k->valid_from ?? '-').' → '.($k->valid_until ?? '-').' · actualizado '.($k->updated_at ?? '-').' · «'.mb_substr((string) $k->title, 0, 80).'»: '.mb_substr((string) $k->content, 0, 300)."\n";
    }
});

$paso('3', function () use ($j): void {
    $v = StudioVersion::query()->where('uuid', 'like', '5c6acd6c%')->firstOrFail();
    $pub = app(StudioPublications::class);
    $m = new ReflectionMethod($pub, 'evidenceFor');
    $m->setAccessible(true);
    $ev = $m->invoke($pub, $v);
    $eva = $ev['evaluation'];
    echo "\n[3] evidencia de 5c6acd6c: horas ".$j($eva['hours'] ?? null).' · pasa '.$j($eva['passes'] ?? null).' · falla en '.$j($eva['failing'] ?? null)."\n";
    echo '    medidas: '.mb_substr($j($ev['dto'] ?? null), 0, 1600)."\n";
});

$paso('4', function (): void {
    $hoy = now()->format('Y-m-d');
    echo "\n[4] carril (registros de los workers, hoy):\n";
    foreach (glob(storage_path('logs/worker-*.log')) ?: [] as $f) {
        $lineas = [];
        foreach (new SplFileObject($f) as $l) {
            if (str_contains((string) $l, 'SendUltronEventToN8n') && str_contains((string) $l, $hoy)) {
                $lineas[] = trim((string) $l);
            }
        }
        echo '    '.basename($f).': '.count($lineas)." líneas de SendUltronEventToN8n hoy\n";
        foreach (array_slice($lineas, -8) as $l) {
            echo '      '.mb_substr(preg_replace('/\s{2,}/', ' ', $l), 0, 160)."\n";
        }
    }
});

$paso('5', function () use ($j): void {
    $hoy = now()->format('Y-m-d');
    $horas = [];
    foreach (new SplFileObject(storage_path('logs/laravel.log')) as $l) {
        if (preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)[^\]]*\] \w+\.ERROR:/', (string) $l, $m) && $m[1] === $hoy) {
            $horas[] = $m[2];
        }
    }
    echo "\n[5] ERROR de hoy en laravel.log: ".count($horas).' · los 3 últimos a las '.implode(', ', array_slice($horas, -3))." (hora del log)\n";
    $fallidos = DB::table('failed_jobs')->where('failed_at', '>=', DESDE)->selectRaw('queue, count(*) as n')->groupBy('queue')->get();
    echo '    trabajos fallidos desde la publicación: '.$j($fallidos->toArray())."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
