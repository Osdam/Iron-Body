<?php

// SOLO LECTURA. O-U7-1 · el JSON de beneficios de los planes #2 y #4: las filas completas (sin columnas de autoría
// ocultas más allá de sus ids), el valor EXACTO de `benefits` (escapado como JSON para poder analizarlo fuera), el error de
// json_decode y lo que lee benefitsArray(); un resumen de TODOS los planes con la huella sha1 de su `benefits` (para comparar
// antes y después); el historial de `benefits` de los dos planes en audit_logs (sin nombres de actores, IP ni agente de
// usuario); y los ítems de la base de conocimiento de la categoría `plans`. Transacción READ ONLY explícita; sin secretos.
// Uso: cd /var/www/api/backend && sudo -u www-data php < o-u7-1-diagnostico.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingKnowledgeItem;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

echo "[1] planes #2 y #4\n";
foreach (Plan::query()->whereIn('id', [2, 4])->orderBy('id')->get() as $p) {
    $crudo = $p->getRawOriginal('benefits');
    json_decode((string) $crudo, true);
    $err = json_last_error() === JSON_ERROR_NONE ? 'válido' : 'INVÁLIDO ('.json_last_error_msg().')';
    $fila = $p->getAttributes();
    unset($fila['benefits']);
    echo "  == plan #{$p->id}\n";
    echo '     columnas (sin benefits): '.$j($fila)."\n";
    echo '     benefits crudo (escapado JSON, '.strlen((string) $crudo).' bytes, '.mb_strlen((string) $crudo).' car.): '.$j($crudo)."\n";
    echo '     sha1: '.sha1((string) $crudo).' · json_decode: '.$err."\n";
    echo '     benefitsArray() lee '.count($p->benefitsArray()).': '.$j($p->benefitsArray())."\n";
}

echo "\n[2] todos los planes (huella de benefits para comparar antes y después)\n";
foreach (Plan::query()->orderBy('id')->get() as $p) {
    $crudo = (string) $p->getRawOriginal('benefits');
    json_decode($crudo, true);
    echo sprintf("    #%d · %s · \$%s · %s días · activo %s · vendible %s · benefits %s · %d leídos · sha1 %s · actualizado %s\n", $p->id, $p->name,
        number_format((float) $p->price, 0, ',', '.'), $p->duration_days ?? '-', $p->active ? 'sí' : 'no', ($p->sellable ?? null) ? 'sí' : 'no',
        $crudo === '' ? 'vacío' : (json_last_error() === JSON_ERROR_NONE ? 'JSON válido' : 'JSON INVÁLIDO'), count($p->benefitsArray()), sha1($crudo), $p->updated_at);
}

echo "\n[3] historial de `benefits` de los planes #2 y #4 en audit_logs (sin actor, IP ni agente)\n";
$filas = DB::table('audit_logs')->whereIn('entity_id', ['2', '4'])->where(function ($q) {
    $q->where('entity', 'ilike', '%plan%')->orWhere('module', 'ilike', '%plan%');
})->orderBy('id')->get(['id', 'created_at', 'action', 'module', 'entity', 'entity_id', 'actor_role', 'changes', 'summary']);
echo '    filas de auditoría de esos planes: '.count($filas)."\n";
foreach ($filas as $a) {
    $cambios = json_decode((string) $a->changes, true) ?: [];
    $campos = array_map(static fn ($c) => (string) ($c['field'] ?? '?'), is_array($cambios) ? $cambios : []);
    echo sprintf("    #%d · %s · %s · %s/%s #%s · rol %s · campos: %s\n", $a->id, $a->created_at, $a->action, $a->module, $a->entity, $a->entity_id,
        $a->actor_role ?? '-', implode(',', $campos));
    foreach ((array) $cambios as $c) {
        if (($c['field'] ?? null) === 'benefits') {
            echo '        benefits ANTES: '.$j($c['before'] ?? null)."\n";
            echo '        benefits DESPUÉS: '.$j($c['after'] ?? null)."\n";
        }
    }
}

echo "\n[4] base de conocimiento, categoría plans (activos)\n";
foreach (MarketingKnowledgeItem::query()->activeNow()->where('category', 'plans')->orderBy('priority')->get() as $i) {
    echo sprintf("    #%d · origen %s · revisión %s · %s: %s\n", $i->id, $i->origin ?? '-', $i->review_status ?? '-', mb_substr((string) $i->title, 0, 80),
        mb_substr(preg_replace('/\s+/u', ' ', (string) $i->content), 0, 500));
}
DB::rollBack();
echo "FIN (solo lectura)\n";
