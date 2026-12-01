<?php

// SOLO LECTURA. ¿Qué salientes de WhatsApp con remitente `ai` salen hoy, de qué tipo y a qué conversaciones (la canaria
// frente al resto)? Decide si la revalidación del PASO 2 (A.2) cambiaría algo a clientes reales: solo gobierna los `ai`
// cuyo tipo NO está exento (exentos: onboarding, claim_notice, outreach_template, payment_link, payment_pending).
// Sin datos de personas: solo recuentos por tipo, estado y si la conversación es la canaria. Sesión en solo lectura.
// Uso: cd /var/www/api/backend && sudo -u www-data php < oc-salientes-ai.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

// Solo lectura DE VERDAD: dentro de una transacción READ ONLY explícita. «SET default_transaction_read_only» solo no
// basta en Laravel 12: un 25006 lo toma por conexión perdida y repite la orden en una sesión nueva que sí escribe.
DB::statement('SET default_transaction_read_only = on');
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$canaria = (int) config('marketing.ultron.canary_conversation_id');
$exentos = ['onboarding', 'claim_notice', 'outreach_template', 'payment_link', 'payment_pending'];
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · canaria '.$canaria."\n";

foreach ([7, 30] as $dias) {
    $filas = DB::table('marketing_messages')
        ->where('direction', 'outbound')->where('sender_type', 'ai')
        ->where('created_at', '>=', now()->subDays($dias))
        ->selectRaw("CASE WHEN conversation_id = ? THEN 'canaria' ELSE 'resto' END AS destino", [$canaria])
        ->selectRaw("COALESCE(metadata->>'kind', '(sin tipo)') AS tipo")
        ->selectRaw('status')
        ->selectRaw('count(*) AS n')
        ->selectRaw('count(DISTINCT conversation_id) AS conversaciones')
        ->groupBy('destino', 'tipo', 'status')
        ->orderBy('destino')->orderByDesc('n')
        ->get();
    echo "[$dias días] salientes ai: ".$filas->sum('n')."\n";
    foreach ($filas as $f) {
        $gobernado = in_array($f->tipo, $exentos, true) ? 'exento' : 'LO GOBERNARÍA A.2';
        echo "    {$f->destino} · tipo {$f->tipo} · estado {$f->status} · {$f->n} mensajes en {$f->conversaciones} conversaciones · {$gobernado}\n";
    }
}

DB::rollBack();
