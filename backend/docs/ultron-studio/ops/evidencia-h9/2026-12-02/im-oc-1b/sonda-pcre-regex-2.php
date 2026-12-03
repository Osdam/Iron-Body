<?php
// SOLO LECTURA, sin Laravel: las expresiones FINALES de IM-OC-1 (b) (commit 7e28dd17), copiadas por reflexión de las clases; ¿compilan y responden igual en el PCRE de producción?
// Uso: ssh ironbody-vps php < sonda-pcre-regex-2.php   (y en local: php sonda-pcre-regex-2.php)
$re = array (
  'PIDE_EMPEZAR' => '/\\b((como (puedo|podria|podemos|se puede|le hago para|es para)|quiero|quisiera|queremos|quisieramos|me gustaria|nos gustaria|deseo|deseamos|necesito|necesitamos|me interesa|nos interesa)( (ya|poder|volver a|saber como|saber como puedo|saber como podria))? (empezar|comenzar|iniciar(?! sesion)|arrancar|inscribirme|inscribirse|inscribirnos|inscribir a|registrarme|registrarse|registrarnos|afiliarme|afiliarse|afiliarnos|matricularme|matricularse|matricularnos|unirme|unirse|unirnos|anotarme|anotarse|anotarnos|ser socio|ser socia|ser miembro|hacerme socio|hacerme socia|hacerme miembro)|(como )?(me|nos) (puedo|podria|podemos|quiero|quisiera|queremos) (inscribir|registrar|afiliar|matricular|unir|anotar)|como (me|nos) (inscribimos|registro|registramos|afilio|afiliamos|matriculo|matriculamos|anotamos)|donde (me|nos) (inscribo|inscribimos|registro|registramos|afilio|afiliamos|matriculo|matriculamos|anoto|anotamos)|(puedo|podemos|se puede) (inscribirme|inscribirse|inscribirnos|registrarme|registrarse|registrarnos|afiliarme|afiliarse|afiliarnos|matricularme|matricularse|matricularnos)|que [a-z ]{0,30}?para (inscribirme|inscribirse|inscribirnos|registrarme|registrarse|registrarnos|afiliarme|afiliarse|afiliarnos|matricularme|matricularse|matricularnos)|(cual es|como es) el proceso (de|para) (inscripcion|inscribirse|inscribirme|registro|registrarse|afiliacion|afiliarse|matricula|matricularse)|(quiero|quisiera|me gustaria|necesito|deseo|como (puedo|podria)) hacer (la|mi) (inscripcion|matricula|afiliacion)|para (inscribirme|inscribirse|inscribirnos|registrarme|registrarse|registrarnos|afiliarme|afiliarse|afiliarnos|matricularme|matricularse|matricularnos) (que|como) (hago|debo hacer|tengo que hacer|hay que hacer)|(informacion|info) (para|de como|sobre como) (inscribirme|inscribirse|inscribirnos|registrarme|registrarse|registrarnos|afiliarme|afiliarse|afiliarnos|matricularme|matricularse|matricularnos))\\b/u',
  'OTRA_PREGUNTA' => '/\\b(cuanto|cuesta|cuestan|precio|precios|valor|costo|costos|tarifa|tarifas|mensualidad|cuota|cuotas|financiar|financiacion|credito|promocion|promociones|descuento|descuentos|horario|horarios|a que hora|que hora|hasta que hora|que dia|que dias|abren|cierran|festivo|festivos|domingo|domingos|sabado|sabados|atienden|a las [0-9]+|am|pm|(que|cual|cuales) (plan|planes)|planes (tienen|hay|manejan|ofrecen)|recomienda|recomiendan|recomiendas|recomendar|recomendacion|diferencia|que incluye)\\b/u',
  'OTRO_TRAMITE' => '/\\b(cancel[a-z]*|anul[a-z]*|dar de baja|darme de baja|retir[a-z]*|congel[a-z]*|suspend[a-z]*|reclam[a-z]*|quej[a-z]*|devol[a-z]*|devuelv[a-z]*|reembols[a-z]*|me atendieron|lesion[a-z]*|dolor|cirugia|operacion|embaraz[a-z]*|sesion|contrasena|codigo|error|no me deja|no me llega|ya me inscribi|ya me registre|me inscribi|me registre|me afilie|me matricule|fecha de inicio|cambiar (la|mi) fecha|cambiar (de|el|mi) plan|cambio de plan|clase|clases|grupo|grupos|whatsapp|canal|comunidad|reto|retos|evento|eventos|torneo|taller|charla|competencia|asesor|asesora|asesores|humano|una persona|alguien del equipo|comuniqueme|comunica|comunicarme|paseme|pasame con|hablar con|me llame|me llamen)\\b/u',
  'INTENCION_DE_EMPEZAR' => '/\\b(empez|empiez|empec|comenz|comienz|comenc|inici|inscrib|inscripc|registrarme|registrarse|registrarnos|me registro\\b|afili|matricul|unirme|unirse|me uno|arranc|anotarme|me anoto|ser socio|ser socia|ser miembro|hacerme socio|hacerme socia|hacerme miembro)/u',
);
$textos = array (
  0 => 'como puedo inscribirme si es mi primera vez en iron body',
  1 => 'quiero registrarme',
  2 => 'quiero comenzar a entrenar',
  3 => 'como me puedo registrar',
  4 => 'como puedo iniciar sesion en la app',
  5 => 'quiero empezar que horario tienen',
  6 => 'como hago para registrar mi pago',
  7 => 'que necesito para inscribirme',
  8 => 'quiero iniciar un reclamo',
  9 => 'como me inscribo a la clase de spinning',
  10 => 'quiero arrancar a las 6 am',
  11 => 'ya me inscribi como hago para entrar',
);
echo "PHP ", PHP_VERSION, " · PCRE ", PCRE_VERSION, "\n";
$firma = [];
foreach ($re as $nombre => $patron) {
    $fila = [];
    foreach ($textos as $t) { $x = @preg_match($patron, $t); $fila[] = $x === false ? "E" : (string) $x; }
    echo str_pad($nombre, 22), " error ", preg_last_error(), " (", preg_last_error_msg(), ") · ", implode("", $fila), "\n";
    $firma[] = $nombre.":".implode("", $fila);
}
echo "FIRMA ", md5(implode("|", $firma)), "\n";
