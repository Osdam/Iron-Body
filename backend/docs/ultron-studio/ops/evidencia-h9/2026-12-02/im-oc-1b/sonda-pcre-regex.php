<?php

// SOLO LECTURA, sin Laravel: ¿compilan y responden igual en el PCRE de producción (10.39) las expresiones de IM-OC-1 (b)
// del 02-12-2026? Copia literal de las del commit 69b329ed. No toca la base, ni ficheros, ni el log de Laravel.
// Uso: ssh ironbody-vps 'php' < sonda-pcre-regex.php      (y en local: php sonda-pcre-regex.php)

$re = [
    'PIDE_EMPEZAR' => '/\b((como (puedo|podria|podemos|se puede|le hago para|es para)|quiero|quisiera|queremos|quisieramos|me gustaria|nos gustaria|deseo|deseamos|necesito|necesitamos|me interesa|nos interesa)( (ya|poder|volver a))? (empezar|comenzar|iniciar(?! sesion)|arrancar|inscribirme|inscribirse|inscribirnos|inscribir a|registrarme|registrarse|registrarnos|afiliarme|afiliarse|afiliarnos|matricularme|matricularse|matricularnos|unirme|unirse|unirnos|anotarme|anotarse|anotarnos)|(como )?(me|nos) (puedo|podria|podemos|quiero|quisiera|queremos) (inscribir|registrar|afiliar|matricular|unir|anotar))\b/u',
    'OTRA_PREGUNTA' => '/\b(cuanto|cuesta|cuestan|precio|precios|valor|costo|costos|tarifa|tarifas|horario|horarios|a que hora|que hora|hasta que hora|que dias|abren|cierran|plan|planes|recomienda|recomiendan|recomiendas)\b/u',
    'INTENCION_DE_EMPEZAR' => '/\b(empez|empiez|empec|comenz|comienz|comenc|inici|inscrib|inscripc|registrarme|registrarse|registrarnos|me registr|afili|matricul|unirme|unirse|me uno|arranc|anotarme|me anoto)/u',
];
$textos = [
    'como puedo inscribirme si es mi primera vez en iron body', 'quiero registrarme', 'quiero comenzar a entrenar',
    'como me puedo registrar', 'como puedo iniciar sesion en la app', 'quiero empezar que horario tienen', 'como hago para registrar mi pago',
];
echo 'PHP ', PHP_VERSION, ' · PCRE ', PCRE_VERSION, "\n";
$firma = [];
foreach ($re as $nombre => $patron) {
    $fila = [];
    foreach ($textos as $t) {
        $r = @preg_match($patron, $t);
        $fila[] = $r === false ? 'E' : (string) $r;
    }
    $error = preg_last_error();
    echo str_pad($nombre, 22), ' error ', $error, ' (', preg_last_error_msg(), ') · ', implode('', $fila), "\n";
    $firma[] = $nombre.':'.implode('', $fila);
}
echo 'FIRMA ', md5(implode('|', $firma)), "\n";
