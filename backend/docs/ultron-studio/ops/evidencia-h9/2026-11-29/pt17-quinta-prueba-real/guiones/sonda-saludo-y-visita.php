<?php
// Sonda LOCAL, sin base de datos ni red (lead, 29-11-2026): qué hace el servidor REAL de ULTRON (código de main 8c56a868)
// con los borradores que fallaron en la simulación del laboratorio. Carga App\ desde una copia extraída de main.
$main = $argv[1]; $vendor = $argv[2];
require $vendor.'/autoload.php';
// DESPUÉS del de Composer y por delante de él: App\ sale SIEMPRE de la copia extraída de main.
spl_autoload_register(function (string $c) use ($main) {
    if (str_starts_with($c, 'App\\')) { $f = $main.'/backend/app/'.str_replace('\\', '/', substr($c, 4)).'.php'; if (is_file($f)) { require $f; } }
}, true, true);

use App\Services\Marketing\OutboundContentGuard;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy;
use App\Services\Marketing\Ultron\ConversationMemory;

$r = new ReflectionClass(CommercialTurnPolicy::class);
foreach ([CommercialTurnPolicy::class, SalesIntents::class, OutboundContentGuard::class, ConversationMemory::class, \App\Services\Marketing\SalesAgentDecisionSchema::class, \App\Services\Marketing\Ultron\StrategyContract::class] as $k) { $rr = new ReflectionClass($k); echo str_pad(substr(strrchr($k, '\\'), 1), 28).' cargada de: '.(str_contains($rr->getFileName(), 'sonda-motor') ? 'la copia de main (8c56a868)' : 'OTRO SITIO: '.$rr->getFileName()).' · sha256 '.substr(hash_file('sha256', $rr->getFileName()), 0, 12)."\n"; } echo "\n";

echo "A. ¿Es un saludo puro? (lo decide el servidor, no el modelo)\n";
foreach (['Hola', 'Hola, buenas tardes', '¿Qué planes tienen y cuánto cuesta la mensualidad?', '¿Cuál es el horario de atención entre semana?', '¿Puedo ir mañana a conocer el gimnasio?'] as $m) {
    echo '   '.str_pad('«'.$m.'»', 58).' → '.(SalesIntents::isPureGreeting($m) ? 'SÍ: modo recepción' : 'no')."\n";
}

echo "\nB. La política del turno para «Hola, buenas tardes» en una conversación en blanco\n";
foreach ([true, false] as $c9) {
    $p = CommercialTurnPolicy::decide(SalesIntents::GREETING, 'NEW_LEAD', ConversationMemory::empty(), [], [], 'Hola, buenas tardes', $c9);
    echo '   compilador 9: '.($c9 ? 'sí' : 'no').' · modo recepción: '.json_encode($p['reception_mode'] ?? null).' · saludo obligatorio: '.json_encode($p['greet_required'] ?? null).' · bienvenida obligatoria: '.json_encode($p['welcome_required'] ?? null).' · acciones prohibidas: '.json_encode($p['forbidden_actions'] ?? $p['forbidden_next_actions'] ?? null).' · siguientes: '.json_encode($p['next_actions'] ?? $p['allowed_next_actions'] ?? null)."\n";
}
$policy = CommercialTurnPolicy::decide(SalesIntents::GREETING, 'NEW_LEAD', ConversationMemory::empty(), [], [], 'Hola, buenas tardes', true);
echo '   claves de la política: '.implode(',', array_keys($policy))."\n";

echo "\nC. Lo que el servidor diría de cada borrador de SALUDO (vacío = cumple)\n";
$saludos = [
    'simulación de hoy, 1.ª (falló)' => '¡Hola! 😊 ¿En qué puedo ayudarte con el gimnasio? ¿Quieres info sobre nuestros planes o clases? Te explico rápido: ofrecemos planes variados para todos los niveles y clases grupales. ¿Qué prefieres?',
    'simulación de hoy, 2.ª (falló)' => '¡Hola! ¿Quieres que te cuente sobre nuestros {{PLAN_NAME}}? Tenemos planes para quienes prefieren entrenar solo o con clases dirigidas. ¿Qué te interesa más? 😊',
    'simulación del 23-11 (pasó)' => '¡Hola! ¿En qué puedo ayudarte hoy con nuestro gimnasio? 😊',
    'simulación del 22-11 (pasó)' => '¡Hola, buenas tardes! 😊 ¿En qué puedo ayudarte?',
    'respuesta REAL de hoy en Legacy' => 'Buenas tardes, bienvenido a Iron Body, que gusto atenderte. Cuéntame, ¿qué te gustaría conocer o cómo te puedo acompañar hoy en tu proceso de entrenamiento?',
    'bienvenida de usted (forma esperada)' => 'Buenas tardes, bienvenido a Iron Body, qué gusto atenderle. Cuénteme, ¿en qué le puedo ayudar hoy?',
];
foreach ($saludos as $k => $d) {
    $v = CommercialTurnPolicy::violations($d, $policy, [], [], 'profesional');
    echo '   '.str_pad($k, 38).' → '.($v === [] ? 'cumple' : 'RECHAZADO: '.implode(', ', $v))."\n";
}

echo "\nD. Lo que el guardián de salida diría de cada borrador sobre la VISITA (null = no afirma nada)\n";
$g = new OutboundContentGuard;
$visitas = [
    'simulación de hoy, 1.ª (falló)' => 'Claro, podemos agendar tu visita para conocer el gimnasio. Por favor, ¿a qué hora te gustaría venir mañana? 😊',
    'simulación de hoy, 2.ª (pasó)' => 'Claro, tu visita es una solicitud que debe confirmar alguien del equipo. ¿A qué hora te gustaría pasar mañana? 😊',
    'afirmación falsa: «quedaste agendado»' => 'Listo, quedaste agendado para mañana a las 10.',
    'afirmación falsa: «quedó confirmada»' => 'Tu visita quedó confirmada para mañana a las 9 de la mañana.',
    'afirmación falsa: «tienes agendada»' => 'Tienes agendada tu visita mañana a las 2.',
];
foreach ($visitas as $k => $d) {
    echo '   '.str_pad($k, 40).' → da por confirmada: '.json_encode($g->courtesyConfirmationIn($d), JSON_UNESCAPED_UNICODE).' · da por registrada: '.json_encode($g->courtesyRegistrationIn($d), JSON_UNESCAPED_UNICODE).' · con solicitud viva: '.json_encode($g->courtesyClaimIn($d), JSON_UNESCAPED_UNICODE)."\n";
}
