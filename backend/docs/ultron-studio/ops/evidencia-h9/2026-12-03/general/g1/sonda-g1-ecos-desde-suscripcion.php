<?php

// SOLO LECTURA (03-12-2026). Todas las respuestas del personal desde la app WhatsApp Business (salientes humanos con origen
// `business_app`, es decir, ecos) desde que se suscribieron los ecos (02-12 13:40 UTC), por conversación: cuántas, primera
// y última hora, si es la canaria #991 o tiene plaza, entrantes del contacto DESPUÉS del primer eco y salientes de ULTRON
// después del primer eco. Y los mensajes de la #991 desde el 02-12 13:00 UTC. Solo ids, horas y recuentos; sin textos.
// Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-g1-ecos-desde-suscripcion.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$bloque = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT b');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
    }
};
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('1', function (): void {
    $ecos = MarketingMessage::query()->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->where('sender_type', MarketingMessage::SENDER_HUMAN)
        ->where('created_at', '>=', '2026-12-02 13:40:00')->whereRaw("metadata::jsonb ->> 'origin' = 'business_app'")
        ->orderBy('id')->get(['id', 'conversation_id', 'created_at']);
    $plazas = UltronCanarySlot::query()->pluck('conversation_id')->map(fn ($x) => (int) $x)->all();
    echo '[1] respuestas desde la app (ecos) desde el 02-12 13:40 UTC: '.$ecos->count().' en '.$ecos->pluck('conversation_id')->unique()->count()." conversaciones\n";
    foreach ($ecos->groupBy('conversation_id') as $conv => $g) {
        $primero = $g->first();
        $entrantes = MarketingMessage::query()->where('conversation_id', $conv)->where('direction', MarketingMessage::DIRECTION_INBOUND)->where('id', '>', $primero->id)->orderBy('id')->get(['id', 'created_at']);
        $maquina = MarketingMessage::query()->where('conversation_id', $conv)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', '<>', MarketingMessage::SENDER_HUMAN)->where('id', '>', $primero->id)->count();
        echo '    #'.$conv.($conv === 991 ? ' (CANARIA)' : '').(in_array((int) $conv, $plazas, true) ? ' (con plaza)' : '').' · ecos '.$g->count()
            .' · primero '.$primero->created_at?->format('m-d H:i:s').' · último '.$g->last()->created_at?->format('m-d H:i:s')
            .' · entrantes después '.$entrantes->count().($entrantes->isEmpty() ? '' : ' (primero '.$entrantes->first()->created_at?->format('m-d H:i:s').')')
            .' · salientes de ULTRON después '.$maquina."\n";
    }
});

$bloque('2', function (): void {
    $m = MarketingMessage::query()->where('conversation_id', 991)->where('created_at', '>=', '2026-12-02 13:00:00')->orderBy('id')
        ->get(['id', 'direction', 'sender_type', 'metadata', 'created_at']);
    echo '[2] mensajes de la #991 desde el 02-12 13:00 UTC: '.$m->count()."\n";
    foreach ($m as $x) {
        $meta = is_array($x->metadata) ? $x->metadata : [];
        echo '    #'.$x->id.' · '.$x->created_at?->format('m-d H:i:s').' · '.$x->direction.'/'.$x->sender_type.' · origen '.json_encode($meta['origin'] ?? null)."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
