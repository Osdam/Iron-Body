<?php
// SOLO LECTURA. Entrantes después de la pausa (17:44:19 UTC): id, hora y conversación (sin texto).
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
foreach (App\Models\MarketingMessage::query()->where('created_at', '>=', '2026-12-03 17:44:19')->where('direction', 'inbound')->orderBy('id')->get(['id', 'conversation_id', 'created_at']) as $m) {
    echo '#'.$m->id.' · '.$m->created_at?->format('H:i:s').' UTC · conversación #'.$m->conversation_id."\n";
}
DB::rollBack();
