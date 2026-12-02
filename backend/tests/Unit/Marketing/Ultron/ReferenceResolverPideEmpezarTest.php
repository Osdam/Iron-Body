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
            '¿Cómo me registro?', '¿Cómo me afilio?', '¿Cómo me matriculo?', '¿Qué necesito para inscribirme?',
            '¿Qué requisitos piden para inscribirse?', '¿Qué debo llevar para inscribirme?', '¿Cuál es el proceso de inscripción?',
            '¿Qué pasos debo seguir para inscribirme?', '¿Dónde me inscribo?', '¿Puedo inscribirme hoy?', 'Quisiera saber cómo inscribirme',
            'Quiero hacer la inscripción', 'Hola buenas, para inscribirme qué hago?', 'Necesito información para inscribirme',
            'Quiero ser socio', 'Quiero inscribirme en uno de sus planes', 'Buenas, ¿cómo es para inscribirse?',
            // La negación cuenta justo antes de la forma: aquí no niega el pedir empezar.
            'No tengo experiencia, ¿cómo puedo empezar?',
        ]);
    }

    /** @return array<string,array{0:string}> */
    public static function otraCosa(): array
    {
        return self::casos([
            // también las que la regla estricta (`HOW_TO_START`) toma por empezar
            '¿Cómo hago para cancelar mi inscripción?', '¿Cómo hago para iniciar sesión en la app?', '¿Cómo hago para empezar? ¿Qué horario tienen?',
            'Ya me inscribí, ¿cómo hago para entrar?', '¿Cómo me inscribo a la clase de spinning?', '¿Cómo hago para cambiar la fecha de inicio de mi plan?',
            '¿Qué tengo que hacer? Me registré y la app no me deja pagar', '¿Cómo hago para poner una queja? Me inscribí y no me han activado',
            'Quiero inscribirme, ¿cuál es la mensualidad?', 'Quiero inscribirme, ¿tienen descuento para estudiantes?', 'Quiero empezar, ¿atienden los festivos?',
            'Quiero inscribirme, que me llame un asesor', 'Quiero inscribirme pero primero quiero hablar con una persona',
        ]);
    }

    /** @return array<string,array{0:string}> */
    public static function soloEmpezar(): array
    {
        return self::casos([
            '¿Cómo me inscribo?', '¿Cómo hago para empezar?', '¿Cuáles son los pasos para inscribirme?', '¿Cómo me inscribo al Plan Mensual?',
            '¿Cómo puedo inscribirme si es mi primera vez en Iron Body?', 'Quiero inscribirme en uno de sus planes', 'Quiero empezar mañana',
        ]);
    }

    #[DataProvider('otraCosa')]
    public function test_pregunta_por_otra_cosa(string $texto): void
    {
        $this->assertTrue((new R)->preguntaPorOtraCosa($texto), $texto);
    }

    #[DataProvider('soloEmpezar')]
    public function test_no_pregunta_por_otra_cosa(string $texto): void
    {
        $this->assertFalse((new R)->preguntaPorOtraCosa($texto), $texto);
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
            // planes (un plan nombrado lo aparta el commit, con el catálogo: ver ImOc1InscripcionRespaldoTest)
            'Quiero empezar, ¿qué plan me recomienda?', '¿Cuál plan me recomienda para empezar?',
            // negaciones
            'No quiero inscribirme', 'Ya no quiero empezar', 'Todavía no quiero registrarme', 'Por ahora no quiero empezar',
            'No me quiero inscribir',
            // otros verbos, otros trámites, la app, una lesión, una clase, una persona, nada
            'Quiero cancelar mi inscripción', '¿Cómo puedo cancelar mi inscripción?', 'Quiero iniciar el proceso de cancelación',
            'Quiero iniciar un reclamo', 'Necesito iniciar el trámite de devolución', '¿Cómo puedo iniciar sesión en la app?', 'Quiero iniciar mi sesión',
            'Me quiero registrar en la app pero no me llega el código', 'Quiero empezar a entrenar pero tengo una lesión en la rodilla',
            'Quiero inscribirme pero la vez pasada me atendieron muy mal', '¿Cómo puedo inscribirme a la clase de spinning?',
            'Quiero unirme al grupo de WhatsApp', 'Quiero inscribirme al reto de 30 días', '¿Cómo puedo empezar a pagar en cuotas?',
            'Quiero inscribirme, ¿hay promoción?', 'Quiero empezar, ¿cuál es la mensualidad?', 'Quiero arrancar a las 6 am',
            '¿Qué rutina me recomiendan para empezar?', 'Quiero hablar con un asesor', 'Quiero inscribirme, pásame con un asesor',
            'Quiero inscribirme, ¿me comunica con un asesor?', '¿Cómo me inscribo?', 'Hola', '¿?', '',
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
