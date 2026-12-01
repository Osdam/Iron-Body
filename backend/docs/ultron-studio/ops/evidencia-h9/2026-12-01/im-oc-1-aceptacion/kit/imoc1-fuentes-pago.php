<?php

// SOLO LECTURA. IM-OC-1 · ¿qué dicen las fuentes comerciales autorizadas sobre DÓNDE y CÓMO se paga? Los ítems ACTIVOS
// de la base de conocimiento (marketing_knowledge_items, activeNow) que hablan de pago, con su categoría, procedencia y
// revisión; los hechos de negocio que GymFactsProvider::businessInfo() entrega al modelo; y la evidencia comercial que
// anotó el turno. Textos del negocio, sin datos de personas ni secretos. Transacción READ ONLY explícita.
// Uso: cd /var/www/api/backend && sudo -u www-data env ACCIONES='9289' php < imoc1-fuentes-pago.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingKnowledgeItem;
use App\Services\Marketing\Ultron\GymFactsProvider;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$re = '/pag|recepci|efectivo|caja|presencial|nequi|pse|daviplata|tarjeta|transferencia|app|aplicaci|inscrib|empezar|iniciar/iu';
$items = MarketingKnowledgeItem::query()->activeNow()->orderBy('category')->orderBy('priority')->get();
echo '[1] ítems activos de la base de conocimiento: '.$items->count()."; los que hablan de pago o de cómo empezar:\n";
foreach ($items as $i) {
    $texto = (string) $i->title.' '.(string) $i->content;
    if (preg_match($re, $texto) !== 1) {
        continue;
    }
    echo sprintf("    #%d · %s · origen %s · revisión %s · prioridad %s · actualizado %s\n        título: %s\n        contenido: %s\n",
        $i->id, $i->category, $i->origin ?? '-', $i->review_status ?? '-', $i->priority ?? '-', $i->updated_at ?? '-',
        mb_substr((string) $i->title, 0, 160), mb_substr(preg_replace('/\s+/u', ' ', (string) $i->content), 0, 600));
}

echo "\n[2] GymFactsProvider::businessInfo() (lo que se entrega al modelo como hechos del negocio):\n";
foreach (app(GymFactsProvider::class)->businessInfo() as $cat => $lineas) {
    foreach ((array) $lineas as $l) {
        echo "    $cat · ".mb_substr(preg_replace('/\s+/u', ' ', (string) $l), 0, 400)."\n";
    }
}

$ids = array_values(array_filter(array_map('intval', explode(',', (string) getenv('ACCIONES')))));
foreach (DB::table('marketing_ai_actions')->whereIn('id', $ids)->orderBy('id')->get() as $f) {
    $m = json_decode((string) $f->metadata, true) ?: [];
    echo "\n[3] acción #{$f->id} · {$f->created_at} UTC\n";
    foreach (['knowledge_version', 'commercial_evidence', 'strategy_goal', 'next_best_action', 'plans_mentioned', 'price_enriched', 'needs_staff_review'] as $k) {
        if (array_key_exists($k, $m)) { echo "  $k = ".mb_substr($j($m[$k]), 0, 900)."\n"; }
    }
}
DB::rollBack();
echo "FIN (solo lectura)\n";
