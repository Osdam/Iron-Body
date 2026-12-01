<?php
// Unidad 7, paso 2 (NB-3 de la revisión de seguridad del 30-11): UNA petición CON el secreto a POST
// internal/marketing/ai/check, por el mismo camino que n8n (nombre público, TLS, nginx, FPM), con el cuerpo «{}». Es el
// mecanismo de ../sonda-puertas-internas-autorizadas.php (que no se toca: su contrato es «los tres grupos, con su tope de
// siempre», y el tope de ai/check cambia de 120 a 60 con este paso), para la única ruta que el paso 2 cambia.
// Se ejecuta EN EL SERVIDOR como www-data, con el tope esperado como argumento (120 antes del paso 2 y tras su vuelta
// atrás; 60 después):   ssh ironbody-vps "sudo -u www-data php -- 60" < u7-sonda-ai-check.php
// Sin efectos: la puerta (VerifyInternalAutomationSignature) solo compara el secreto; el limitador anota 1 intento en el
// almacén del cupo (1 de 60 por minuto, como cualquier sonda de las puertas internas); la PRIMERA línea del controlador
// (UltronController::check, $request->validate) rechaza el cuerpo vacío con 422 antes de nada: sus reglas no leen tablas
// (ni `exists` ni `unique`) y lo que el contenedor construye antes (UltronDraftCheck y sus dependencias) solo guarda
// referencias. No hay token de decide, ni lectura de la conversación, ni escritura. Un 500 aquí (el limitador que la
// ruta nombra no está registrado en lo que sirve el FPM) falla CERRADO: la petición no llega al controlador.
// El secreto se lee de la caché de configuración DENTRO de este proceso y solo viaja en la cabecera Authorization: nunca
// se imprime ni pasa por la línea de órdenes. De la respuesta: el código y los dos números de X-RateLimit-*. Ningún cuerpo.
// Código de salida: 0 si da 422 con el tope esperado · 1 si no · 2 sin secreto, sin curl o sin el tope como argumento.
declare(strict_types=1);

const API = 'https://api.ironbodyneiva.cloud/api/internal/';
const CACHE_CONFIG = '/var/www/api/backend/bootstrap/cache/config.php';

$tope = (string) ($argv[1] ?? '');
if (preg_match('/^[1-9][0-9]{0,3}$/', $tope) !== 1) {
    fwrite(STDERR, "falta el tope esperado (120 antes, 60 después): sudo -u www-data php -- 60 < u7-sonda-ai-check.php\n");
    exit(2);
}
$cfg = require CACHE_CONFIG;
$secreto = (string) ($cfg['automation']['internal_secret'] ?? '');
if ($secreto === '' || !function_exists('curl_init')) {
    fwrite(STDERR, "sin secreto en la caché de configuración o sin la extensión curl\n");
    exit(2);
}

$cab = [];
$ch = curl_init(API . 'marketing/ai/check');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_POSTFIELDS => '{}',
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $secreto],
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HEADERFUNCTION => static function ($ch, string $linea) use (&$cab): int {
        $p = strpos($linea, ':');
        if ($p !== false) {
            $cab[strtolower(trim(substr($linea, 0, $p)))] = trim(substr($linea, $p + 1));
        }

        return strlen($linea);
    },
]);
curl_exec($ch);
$codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$limite = $cab['x-ratelimit-limit'] ?? 'sin cabecera';
$ok = $codigo === 422 && $limite === $tope;
printf("  %s UTC · CON el secreto · POST marketing/ai/check, cuerpo «{}» → %d (esperado 422) · tope %s (esperado %s) · quedan %s%s\n",
    gmdate('H:i:s'), $codigo, $limite, $tope, $cab['x-ratelimit-remaining'] ?? 'sin cabecera', $ok ? '' : '  ← REVISAR');
echo $ok
    ? "  RESULTADO: ai/check pasa la puerta y su limitador (tope {$tope}) y la validación lo rechaza sin efectos\n"
    : "  RESULTADO: REVISAR (" . ($codigo >= 500 ? 'un 5xx: el FPM no sirve la ruta con un limitador registrado' : ($codigo === 429 ? 'un 429: el cupo de ai/check está agotado ahora' : 'código o tope inesperados')) . ")\n";
exit($ok ? 0 : 1);
