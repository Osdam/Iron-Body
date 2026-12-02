<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\Ultron\ConversationMemory;
use App\Services\Marketing\Ultron\ReferenceResolver as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * IM-OC-1 (b) · PEDIR EMPEZAR CON OTRA FORMA (02-12-2026, turno 3 de la canaria #991).
 *
 * `ReferenceResolver::pideEmpezarConOtraForma()` reconoce las formas de pedir inscribirse o empezar que la regla estricta
 * (`COMO_EMPIEZO`) no tiene, con y sin tildes, signos, mayúsculas, espacios o letras alargadas; y no confunde con eso las
 * preguntas de precios, horarios, pagos o planes, las negaciones, «iniciar sesión» ni otros verbos. Lo lee solo el
 * respaldo de inscripción del commit: `resolve()` (la referencia que leen la estrategia y la inteligencia del cliente)
 * no cambia, y la última prueba lo fija.
 */
class ReferenceResolverPideEmpezarTest extends TestCase
{
    private const PLANES = [['id' => 4, 'name' => 'Plan Mensual'], ['id' => 8, 'name' => 'Élite'], ['id' => 2, 'name' => 'Plan Semana']];

    /** @return array<string,array{0:string}> */
    public static function pidenEmpezar(): array
    {
        return self::casos([
            '¿Cómo puedo inscribirme?', 'como puedo inscribirme', '¿¿CÓMO PUEDO INSCRIBIRME??', 'Cómo puedo, inscribirme',
            '¿Cómo puedo empezar?', 'COMO PUEDO EMPEZAR', 'Quiero registrarme.', 'quiero registrarme!!!', 'QUIERO REGISTRARME',
            'Quiero comenzar a entrenar.', 'Quiero   comenzar   a entrenar', 'Quiero inscribirmeee',
            '¿Cómo puedo inscribirme si es mi primera vez en Iron Body?', 'Hola, ¿cómo puedo empezar a entrenar con ustedes?',
            'Me gustaría inscribirme', 'Quisiera empezar el lunes', '¿Cómo podría inscribirme?', 'Necesito inscribirme',
            'quiero ya empezar', 'Buenas tardes, quiero afiliarme', '¿Cómo puedo inscribir a mi hijo?', '¿Cómo me puedo registrar?',
            'Me quiero inscribir', '¿Me puedo inscribir hoy?',
            // La negación cuenta justo antes de la forma: aquí no niega el pedir empezar.
            'No tengo experiencia, ¿cómo puedo empezar?',
        ]);
    }

    /** @return array<string,array{0:string}> */
    public static function noPidenEmpezar(): array
    {
        return self::casos([
            // precios
            '¿Cuánto cuesta inscribirme?', 'Quiero inscribirme, ¿cuánto vale?', 'Quiero empezar, ¿cuál es el valor?',
            '¿Tiene costo la inscripción?', 'Quiero inscribirme, ¿qué precio tiene?',
            // horarios
            '¿A qué hora puedo empezar a entrenar?', 'Quiero empezar, ¿qué horario tienen?', 'Quiero empezar, ¿hasta qué hora abren?',
            // pagos
            '¿Cómo puedo pagar?', 'Quiero pagar la mensualidad', '¿Cómo puedo registrar mi pago?', '¿Puedo pagar con Nequi?',
            // planes
            'Quiero empezar, ¿qué plan me recomienda?', 'Quiero inscribirme en el Plan Mensual', '¿Cuál plan me recomienda para empezar?',
            'Quiero inscribirme en uno de sus planes',
            // negaciones
            'No quiero inscribirme', 'Ya no quiero empezar', 'Todavía no quiero registrarme', 'Por ahora no quiero empezar',
            'No me quiero inscribir',
            // otros verbos, otras preguntas, nada
            'Quiero cancelar mi inscripción', '¿Cómo puedo iniciar sesión en la app?', '¿Qué rutina me recomiendan para empezar?',
            'Quiero hablar con un asesor', 'Quiero inscribirme, pásame con un asesor', '¿Cómo me inscribo?', 'Hola', '¿?', '',
        ]);
    }

    #[DataProvider('pidenEmpezar')]
    public function test_pide_empezar_con_otra_forma(string $texto): void
    {
        $this->assertTrue((new R)->pideEmpezarConOtraForma($texto), $texto);
    }

    #[DataProvider('noPidenEmpezar')]
    public function test_no_pide_empezar(string $texto): void
    {
        $this->assertFalse((new R)->pideEmpezarConOtraForma($texto), $texto);
    }

    /** «¿Cómo me inscribo?» es de la regla estricta (`HOW_TO_START`), no de esta: arriba, en las que no. */
    public function test_la_referencia_no_cambia_estas_formas_siguen_sin_ser_how_to_start(): void
    {
        $esperado = [
            '¿Cómo puedo inscribirme?' => R::NONE,
            '¿Cómo puedo inscribirme si es mi primera vez en Iron Body?' => R::NONE,
            'Quiero registrarme.' => R::NONE,
            'Quiero comenzar a entrenar.' => R::NONE,
            '¿Cómo me inscribo?' => R::HOW_TO_START,
            '¿Cómo hago para iniciar?' => R::HOW_TO_START,
            '¿Cuáles son los pasos para inscribirme?' => R::HOW_TO_START,
            '¿Cuánto cuesta inscribirme?' => R::PRICE_OF_PENDING,
        ];
        $visto = [];
        foreach ($esperado as $texto => $tipo) {
            $visto[$texto] = (new R)->resolve($texto, ConversationMemory::fromArray(null), self::PLANES)['type'];
        }
        $this->assertSame($esperado, $visto);
    }

    /**
     * @param  list<string>  $textos
     * @return array<string,array{0:string}>
     */
    private static function casos(array $textos): array
    {
        $out = [];
        foreach ($textos as $t) {
            $out[$t === '' ? '(vacío)' : $t] = [$t];
        }

        return $out;
    }
}
