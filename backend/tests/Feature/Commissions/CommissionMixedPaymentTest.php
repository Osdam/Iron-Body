<?php

namespace Tests\Feature\Commissions;

use App\Enums\CashShiftType;
use App\Exceptions\CashShiftException;
use App\Http\Controllers\Api\Admin\EarningsController;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\EmployeeAccess;
use App\Models\Member;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\ReceivablePaymentSplit;
use App\Models\Trainer;
use App\Models\TrainerCommissionAgreement;
use App\Models\TrainerCommissionCharge;
use App\Models\User;
use App\Services\Billing\Money;
use App\Services\Caja\CashShiftReport;
use App\Services\Caja\CashShiftService;
use App\Services\Caja\CashShiftTotalsService;
use App\Services\Caja\ReceivableService;
use App\Services\Commissions\TrainerCommissionAccess;
use App\Services\Reports\MoneyLedger;
use App\Services\Reports\ReportRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * EL PISO SE PUEDE PAGAR EN MIXTO: «te doy 30.000 en efectivo y 20.000 por Nequi».
 *
 * Contrato: `POST /api/admin/commissions/agreements/{id}/charge` con `method:
 * 'mixed'`, `splits` y `client_request_id` (plan del 2026-12-09, decisiones P1,
 * P2, P3, P4, E1 y E2; ver docs/ops/VENCIMIENTOS-PERSONALIZADOS.md).
 *
 * LO QUE ESTAS PRUEBAS FIJAN
 *   · un cobro mixto deja UN abono `mixed` con sus partes, cada una con su medio
 *     ORIGINAL, y el arqueo, el cierre y el informe de dinero ponen cada peso en
 *     su medio: un abono `mixed` sin partes caería entero en «Otros» y el cajón
 *     pediría ese efectivo donde no está;
 *   · lo que no cuadra o no es un medio de caja se rechaza ANTES de escribir;
 *   · el cobro es TODO O NADA. Antes el abono iba fuera de la transacción del
 *     cobro: si fallaba, o si la caja se cerraba entre la comprobación y el
 *     abono, quedaba una deuda abierta a nombre de quien acababa de pagar;
 *   · la clave hace el reintento seguro. La huella es acuerdo + mes + importe
 *     en centavos: con la misma, 200 y el cobro ORIGINAL (aunque el reparto, el
 *     medio o las notas cambien); con otra, o con la clave de otra operación,
 *     422 `client_request_id_conflict` sin contar nada del recurso ajeno;
 *   · el pago de un solo medio y «Abrir deuda» siguen como estaban;
 *   · un fallo de la base no le devuelve SQL al cliente (E2).
 *
 * El reloj se congela a media mañana en Neiva: el mismo día en UTC y en Bogotá,
 * para que ni el mes del cobro ni el rango del informe dependan de la hora a la
 * que corra la suite.
 */
class CommissionMixedPaymentTest extends TestCase
{
    use RefreshDatabase;

    /** El mes que se cobra en todas las pruebas (el del reloj congelado). */
    private const MES = '2026-12';

    /** CorrectionException::requestIdConflict(). */
    private const CONFLICTO = 'client_request_id_conflict';

    /** Una clave fija para los proveedores de datos (estáticos, sin aplicación). */
    private const CLAVE_FIJA = '5f0c2a8e-9d3b-4c71-8a42-0b6e1d7f3a91';

    /**
     * Lo que pinta cada abono de un cobro desde ANTES del pago mixto. El pago
     * de un solo medio tiene que seguir trayendo exactamente esto, y además
     * `splits`.
     */
    private const CAMPOS_DEL_ABONO = [
        'id', 'receivable_payment_id', 'reference', 'receipt_number', 'amount',
        'method', 'method_label', 'at', 'cash_shift_id', 'by', 'reversed',
    ];

    private Admin $admin;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'America/Bogota'));

        $this->admin = Admin::create([
            'name' => 'Dueño Iron Body',
            'email' => 'mixto-piso-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'role' => Admin::ROLE_SUPER_ADMIN,
            'status' => 'active',
        ]);
        $this->h = $this->actingAsAdmin($this->admin);
    }

    // ── Montaje ─────────────────────────────────────────────────────────────

    private function trainer(string $nombre = 'Carlos Entrenador'): Trainer
    {
        return Trainer::create([
            'full_name' => $nombre,
            'document' => (string) random_int(10_000_000, 99_999_999),
            'email' => Str::slug($nombre).'-'.uniqid().'@ironbody.test',
            'status' => 'active',
        ]);
    }

    private function member(string $nombre = 'Ana Ruiz'): Member
    {
        $user = User::create([
            'name' => $nombre,
            'email' => Str::slug($nombre).'-'.uniqid().'@ironbody.test',
            'password' => bcrypt('secret-password'),
            'status' => 'active',
        ]);

        return Member::create([
            'full_name' => $nombre,
            'email' => $user->email,
            'document_number' => (string) random_int(10_000_000, 99_999_999),
            'status' => Member::STATUS_ACTIVE,
            'user_id' => $user->id,
        ]);
    }

    private function abrirCaja(): CashShift
    {
        return app(CashShiftService::class)->open($this->admin, CashShiftType::GYM);
    }

    /** @return array{0: TrainerCommissionAgreement, 1: Trainer, 2: Member} */
    private function acuerdo(float $valor = 50000, string $payer = 'trainer', string $entrenador = 'Carlos Entrenador'): array
    {
        $quien = $this->trainer($entrenador);
        $cliente = $this->member();

        $id = $this->postJson('/api/admin/commissions/agreements', [
            'trainer_id' => $quien->id,
            'member_id' => $cliente->id,
            'amount' => $valor,
            'payer' => $payer,
        ], $this->h)->assertStatus(201)->json('id');

        return [TrainerCommissionAgreement::findOrFail($id), $quien, $cliente];
    }

    private function cobrar(TrainerCommissionAgreement $a, array $cuerpo = [], ?array $h = null): TestResponse
    {
        return $this->postJson(
            "/api/admin/commissions/agreements/{$a->id}/charge",
            array_merge(['period' => self::MES], $cuerpo),
            $h ?? $this->h,
        );
    }

    /** «30.000 en efectivo y 20.000 por Nequi», con su clave, como lo manda el CRM. */
    private function mixto(array $cambios = []): array
    {
        return array_merge([
            'method' => 'mixed',
            'splits' => [
                ['method' => 'cash', 'amount' => 30000],
                ['method' => 'nequi', 'amount' => 20000, 'reference' => 'NQ-4471'],
            ],
            'client_request_id' => (string) Str::uuid(),
        ], $cambios);
    }

    /** El mismo cuerpo, para los proveedores de datos (sin aplicación, clave fija). */
    private static function cuerpoMixto(array $cambios = [], array $sin = []): array
    {
        $cuerpo = array_merge([
            'method' => 'mixed',
            'splits' => [
                ['method' => 'cash', 'amount' => 30000],
                ['method' => 'nequi', 'amount' => 20000, 'reference' => 'NQ-4471'],
            ],
            'client_request_id' => self::CLAVE_FIJA,
        ], $cambios);

        return array_diff_key($cuerpo, array_flip($sin));
    }

    /** @return array{cobros: int, deudas: int, abonos: int, partes: int} */
    private function filasDeDinero(): array
    {
        return [
            'cobros' => TrainerCommissionCharge::count(),
            'deudas' => Receivable::count(),
            'abonos' => ReceivablePayment::count(),
            'partes' => ReceivablePaymentSplit::count(),
        ];
    }

    /** Todo lo que una réplica NO puede escribir: dinero y auditoría. */
    private function escrituras(): array
    {
        return $this->filasDeDinero() + ['auditoria' => AuditLog::count()];
    }

    private function assertNadaEscrito(string $porque = 'no queda nada a medias'): void
    {
        $this->assertSame(['cobros' => 0, 'deudas' => 0, 'abonos' => 0, 'partes' => 0], $this->filasDeDinero(), $porque);
    }

    private function assertReplica(TestResponse $r, int $cobroId): void
    {
        $r->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent_replay', true)
            ->assertJsonPath('charge.id', $cobroId);
    }

    /**
     * 422 de conflicto y NADA del cobro que ya usó esa clave: ni sus ids, ni
     * su importe, ni a quién se le cobró.
     *
     * @param  list<string>  $ajenos  textos del recurso ajeno que no pueden aparecer
     */
    private function assertConflictoSinDatosAjenos(TestResponse $r, array $ajenos = []): void
    {
        $r->assertStatus(422)->assertJsonPath('ok', false)->assertJsonPath('code', self::CONFLICTO);

        $campos = array_keys((array) $r->json());
        sort($campos);
        $this->assertSame(['code', 'message', 'ok'], $campos, 'un conflicto no trae el cobro ajeno');

        foreach ($ajenos as $ajeno) {
            $this->assertStringNotContainsString($ajeno, (string) $r->getContent());
        }
    }

    // ── 1 · El caso central ─────────────────────────────────────────────────

    public function test_un_cobro_mixto_deja_un_abono_mixto_con_sus_dos_partes(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);

        $r = $this->cobrar($acuerdo, $this->mixto())
            ->assertStatus(201)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('charge.state', 'paid');
        $this->assertNotTrue($r->json('idempotent_replay'), 'un cobro nuevo no es una réplica');
        $this->assertEquals(0, $r->json('charge.balance'));

        // UN abono por el total, marcado `mixed` (sin normalizar: no es un
        // medio, es la marca de que hay partes), y cada parte con su medio
        // ORIGINAL —«nequi», no «transfer»— y su referencia.
        $abono = ReceivablePayment::sole();
        $this->assertSame('mixed', $abono->method);
        $this->assertEqualsWithDelta(50000, (float) $abono->amount, 0.001);

        $partes = $abono->splits()->orderBy('id')->get();
        $this->assertSame(['cash', 'nequi'], $partes->pluck('method')->all());
        $this->assertEqualsWithDelta(30000, (float) $partes[0]->amount, 0.001);
        $this->assertEqualsWithDelta(20000, (float) $partes[1]->amount, 0.001);
        $this->assertNull($partes[0]->reference);
        $this->assertSame('NQ-4471', $partes[1]->reference);

        // Y la respuesta lo dice como lo dice el resto del CRM: «Mixto» y el
        // desglose de la base, no uno recalculado.
        $this->assertCount(1, $r->json('charge.payments'));
        $pago = $r->json('charge.payments.0');
        $this->assertSame('mixed', $pago['method']);
        $this->assertSame('Mixto', $pago['method_label'], 'no «mixed» ni «Otros»');
        $this->assertEquals($partes->map->toPublicArray()->all(), $pago['splits']);
    }

    public function test_el_historico_y_el_panel_ensenan_el_desglose(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->cobrar($acuerdo, $this->mixto())->assertStatus(201);

        $historico = $this->getJson("/api/admin/commissions/agreements/{$acuerdo->id}/history", $this->h)
            ->assertOk()->json('charges.0.payments.0');
        $this->assertSame('Mixto', $historico['method_label']);
        $this->assertSame(['cash', 'nequi'], array_column($historico['splits'], 'method'));

        $panel = $this->getJson('/api/admin/commissions/board?period='.self::MES, $this->h)
            ->assertOk()->json('rows.0.charge.payments.0');
        $this->assertSame('Mixto', $panel['method_label']);
        $this->assertSame([30000.0, 20000.0], array_map('floatval', array_column($panel['splits'], 'amount')));
    }

    // ── 2 y 3 · Dónde se ve el dinero ───────────────────────────────────────

    public function test_el_arqueo_pone_cada_parte_en_su_medio_y_el_cierre_cuadra(): void
    {
        $turno = $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->cobrar($acuerdo, $this->mixto())->assertStatus(201);

        $t = $turno->fresh()->computeTotals();
        $this->assertSame('30000.00', $t['cash_total'], 'al cajón entran 30.000, no 50.000 ni cero');
        $this->assertSame('20000.00', $t['transfer_total'], 'Nequi es transferencia');
        $this->assertSame('0.00', $t['other_total'], 'un abono mixto no es «Otros»');
        $this->assertSame(1, $t['operations_count'], 'repartido en dos medios sigue siendo UNA operación');

        // El detalle del turno lo lista y cuadra con el total.
        $informe = app(CashShiftReport::class)->for($turno->fresh());
        $linea = collect($informe['transactions'])->firstWhere('source_type', 'receivable_payment');
        $this->assertNotNull($linea, 'el abono del piso tiene que salir en el detalle');
        $this->assertEqualsWithDelta(50000, (float) $linea['total'], 0.001);
        $this->assertStringContainsString('Piso de entrenador', (string) $linea['plan']);
        $this->assertEqualsWithDelta(50000, (float) $informe['consistency']['detail_total'], 0.001);

        // Y el cierre congela las dos partes, cada una en su medio.
        $cerrado = app(CashShiftService::class)->close($this->admin, CashShiftType::GYM);
        $this->assertSame('30000.00', (string) $cerrado->cash_sales_total);
        $this->assertSame('20000.00', (string) $cerrado->transfer_total);
        $this->assertTrue(app(CashShiftReport::class)->for($cerrado)['consistency']['matches']);
    }

    public function test_el_informe_de_dinero_reparte_el_piso_mixto(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->cobrar($acuerdo, $this->mixto())->assertStatus(201);

        $porMedio = collect((new MoneyLedger(ReportRange::fromRequest([]), []))->byMethod())->keyBy('key');

        $this->assertEqualsWithDelta(30000, $porMedio['cash']['amount'], 0.01);
        $this->assertEqualsWithDelta(20000, $porMedio['transfer']['amount'], 0.01);
        $this->assertEqualsWithDelta(0, $porMedio['other']['amount'], 0.01);
    }

    // ── 5 · Lo que se rechaza sin escribir nada ─────────────────────────────

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function cobrosMixtosMalFormados(): array
    {
        $parte = fn (string $medio, float|int $importe, ?string $ref = null) => array_filter(
            ['method' => $medio, 'amount' => $importe, 'reference' => $ref],
            fn ($v) => $v !== null,
        );

        return [
            'la suma se descuadra en un centavo' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000), $parte('nequi', 19999.99)]]), 'splits'],
            'una sola parte' => [self::cuerpoMixto(['splits' => [$parte('cash', 50000)]]), 'splits'],
            'siete partes' => [self::cuerpoMixto(['splits' => [...array_fill(0, 6, $parte('cash', 7000)), $parte('transfer', 8000)]]), 'splits'],
            'una parte en cero' => [self::cuerpoMixto(['splits' => [$parte('cash', 50000), $parte('nequi', 0)]]), 'splits.1.amount'],
            'una parte negativa' => [self::cuerpoMixto(['splits' => [$parte('cash', 60000), $parte('nequi', -10000)]]), 'splits.1.amount'],
            'una parte que es a su vez mixta' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000), $parte('mixed', 20000)]]), 'splits.1.method'],
            'una parte por wompi' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000), $parte('wompi', 20000)]]), 'splits.1.method'],
            'una parte receivable' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000), $parte('receivable', 20000)]]), 'splits.1.method'],
            'una parte con un medio que la caja no cuenta' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000), $parte('fiado', 20000)]]), 'splits.1.method'],
            'una referencia de 121 caracteres' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000), $parte('nequi', 20000, str_repeat('x', 121))]]), 'splits.1.reference'],
            'desglose con el medio cash' => [self::cuerpoMixto(['method' => 'cash']), 'method'],
            'desglose sin medio' => [self::cuerpoMixto([], ['method']), 'method'],
            'mixed sin desglose' => [self::cuerpoMixto([], ['splits']), 'method'],
            'mixed con el desglose vacío' => [self::cuerpoMixto(['splits' => []]), 'method'],
            'una clave que no es un uuid' => [self::cuerpoMixto(['client_request_id' => 'cobro-piso-123']), 'client_request_id'],
            // E1: suman bien en centavos (3.000.000 + 2.000.000) pero no caben
            // en numeric(12,2) sin redondear distinto de lo que se validó.
            'E1 partes con tres decimales' => [self::cuerpoMixto(['splits' => [$parte('cash', 30000.004), $parte('nequi', 19999.996)]]), 'splits.0.amount'],
            'E1 importe con tres decimales' => [self::cuerpoMixto(['amount' => 50000.004]), 'amount'],
        ];
    }

    #[DataProvider('cobrosMixtosMalFormados')]
    public function test_un_cobro_mixto_mal_formado_se_rechaza_sin_escribir_nada(array $cuerpo, string $campo): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);

        $this->cobrar($acuerdo, $cuerpo)->assertStatus(422)->assertJsonValidationErrors($campo);

        $this->assertNadaEscrito();
    }

    public function test_repartir_exige_el_medio_mixto_y_lo_dice(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();

        // Un abono en efectivo con un desglose que nadie mira serían dos
        // verdades sobre el mismo dinero.
        $this->cobrar($acuerdo, $this->mixto(['method' => 'cash']))
            ->assertStatus(422)
            ->assertJsonPath('errors.method.0', 'Para repartir el cobro entre varios medios, el método tiene que ser «mixto».');
    }

    public function test_un_desglose_descuadrado_dice_cuanto_suma_y_cuanto_es_el_cobro(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);

        $r = $this->cobrar($acuerdo, $this->mixto(['splits' => [
            ['method' => 'cash', 'amount' => 30000],
            ['method' => 'nequi', 'amount' => 19999.99],
        ]]))->assertStatus(422);

        $this->assertStringContainsString('El desglose suma 49.999,99 y el cobro es de 50.000,00', (string) $r->json('errors.splits.0'));
    }

    public function test_seis_partes_una_de_un_centavo_y_una_referencia_de_120_caracteres_se_admiten(): void
    {
        // Los bordes de la regla, del lado que entra: el máximo de partes, la
        // parte mínima y la referencia más larga, con eñes y un emoji.
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);
        $referencia = str_repeat('ñ', 119).'🚀';

        $this->cobrar($acuerdo, $this->mixto(['splits' => [
            ['method' => 'cash', 'amount' => 10000],
            ['method' => 'nequi', 'amount' => 10000, 'reference' => $referencia],
            ['method' => 'daviplata', 'amount' => 10000],
            ['method' => 'card', 'amount' => 10000],
            ['method' => 'transfer', 'amount' => 9999.99],
            ['method' => 'pse', 'amount' => 0.01],
        ]]))->assertStatus(201);

        $partes = ReceivablePaymentSplit::query()->orderBy('id')->get();
        $this->assertCount(6, $partes);
        $this->assertSame($referencia, $partes[1]->reference, 'la referencia se guarda tal cual');
        $this->assertEqualsWithDelta(0.01, (float) $partes[5]->amount, 0.0001);
        $this->assertEqualsWithDelta(50000, (float) $partes->sum(fn ($p) => (float) $p->amount), 0.001);
    }

    // ── 6 · Un mes cobrado por otro valor ───────────────────────────────────

    public function test_con_el_importe_corregido_el_desglose_cuadra_con_ese_importe(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);

        $r = $this->cobrar($acuerdo, $this->mixto([
            'amount' => 40000,
            'splits' => [['method' => 'cash', 'amount' => 25000], ['method' => 'card', 'amount' => 15000]],
        ]))->assertStatus(201);

        $this->assertEquals(40000, $r->json('charge.amount'));
        $abono = ReceivablePayment::sole();
        $this->assertSame('mixed', $abono->method);
        $this->assertEqualsWithDelta(40000, (float) $abono->amount, 0.001);
        $this->assertEqualsWithDelta(40000, (float) $abono->splits()->sum('amount'), 0.001, 'las partes suman lo cobrado este mes');
        $this->assertSame('50000.00', $acuerdo->refresh()->amount, 'el trato no cambia');
    }

    public function test_con_el_importe_corregido_un_desglose_por_el_valor_del_trato_se_rechaza(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);

        // El desglose cuadra con los 50.000 del trato, no con los 40.000 de
        // este mes: es el error de reutilizar el valor equivocado.
        $this->cobrar($acuerdo, $this->mixto(['amount' => 40000]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('splits');

        $this->assertNadaEscrito();
    }

    // ── 7 · La misma clave otra vez: el cobro original ──────────────────────

    public function test_la_misma_clave_dos_veces_cobra_una_sola_vez(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $id = $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->json('charge.id');
        $antes = $this->escrituras();

        $r = $this->cobrar($acuerdo, $cuerpo);

        $this->assertReplica($r, $id);
        $r->assertJsonPath('charge.state', 'paid');
        $this->assertCount(2, $r->json('charge.payments.0.splits'));
        $this->assertSame($antes, $this->escrituras(), 'la réplica no escribe dinero ni deja auditoría');
    }

    public function test_la_replica_contesta_aunque_la_caja_ya_se_haya_cerrado(): void
    {
        // El reintento llega tarde: el cajero ya cerró. El pago ENTRÓ y eso es
        // lo que hay que contestar, no «abre la caja».
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $id = $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->json('charge.id');
        app(CashShiftService::class)->close($this->admin, CashShiftType::GYM);
        $antes = $this->escrituras();

        $this->assertReplica($this->cobrar($acuerdo, $cuerpo), $id);
        $this->assertSame($antes, $this->escrituras());
    }

    public function test_la_replica_contesta_aunque_el_trato_haya_terminado(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $id = $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->json('charge.id');
        $this->deleteJson("/api/admin/commissions/agreements/{$acuerdo->id}", [], $this->h)->assertOk();
        $antes = $this->escrituras();

        $this->assertReplica($this->cobrar($acuerdo, $cuerpo), $id);
        $this->assertSame($antes, $this->escrituras());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> */
    public static function variacionesFueraDeLaHuella(): array
    {
        return [
            'otro reparto' => [['splits' => [['method' => 'cash', 'amount' => 10000], ['method' => 'card', 'amount' => 40000]]], []],
            'un solo medio' => [['method' => 'cash'], ['splits']],
            'otra referencia' => [['splits' => [['method' => 'cash', 'amount' => 30000], ['method' => 'nequi', 'amount' => 20000, 'reference' => 'NQ-9999']]], []],
            'otras notas' => [['notes' => 'Lo trajo el entrenador en persona'], []],
            'otro tramo' => [['cycle_days' => 15], []],
        ];
    }

    /**
     * El medio, las partes, la referencia, las notas y el tramo no entran en
     * la huella: con la misma clave se devuelve el ORIGINAL y no se cobra dos
     * veces. Igual que en Pagos y Cafetería.
     */
    #[DataProvider('variacionesFueraDeLaHuella')]
    public function test_la_misma_clave_con_otro_detalle_devuelve_el_original(array $cambios, array $sin): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $original = $this->mixto();
        $id = $this->cobrar($acuerdo, $original)->assertStatus(201)->json('charge.id');
        $antes = $this->escrituras();

        $r = $this->cobrar($acuerdo, array_diff_key(array_merge($original, $cambios), array_flip($sin)));

        $this->assertReplica($r, $id);
        $this->assertSame(['cash', 'nequi'], array_column((array) $r->json('charge.payments.0.splits'), 'method'),
            'devuelve lo que se cobró la primera vez, no lo que trae esta petición');
        $this->assertSame($antes, $this->escrituras());
    }

    // ── 8 y 9 · La misma clave para otra cosa: conflicto ────────────────────

    public function test_la_misma_clave_en_otro_mes_es_un_conflicto_sin_datos_ajenos(): void
    {
        $this->abrirCaja();
        [$acuerdo, $entrenador] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $id = $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->json('charge.id');
        $antes = $this->escrituras();

        $r = $this->cobrar($acuerdo, ['period' => '2026-11'] + $cuerpo);

        $this->assertConflictoSinDatosAjenos($r, [$entrenador->full_name, 'Piso de entrenador']);
        $this->assertSame($antes, $this->escrituras(), 'noviembre no se cobra con la clave de diciembre');
        $this->assertNotNull(TrainerCommissionCharge::find($id));
    }

    public function test_la_misma_clave_por_otro_importe_es_un_conflicto(): void
    {
        $this->abrirCaja();
        [$acuerdo, $entrenador] = $this->acuerdo(50000);
        $cuerpo = $this->mixto();
        $this->cobrar($acuerdo, $cuerpo)->assertStatus(201);
        $antes = $this->escrituras();

        // Coherente en sí misma (el desglose cuadra con 40.000): lo que choca
        // es la clave, y eso se dice antes que «ese mes ya está cobrado».
        $r = $this->cobrar($acuerdo, $this->mixto([
            'client_request_id' => $cuerpo['client_request_id'],
            'amount' => 40000,
            'splits' => [['method' => 'cash', 'amount' => 20000], ['method' => 'nequi', 'amount' => 20000]],
        ]));

        $this->assertConflictoSinDatosAjenos($r, [$entrenador->full_name]);
        $this->assertSame($antes, $this->escrituras());
    }

    public function test_la_misma_clave_en_otro_acuerdo_es_un_conflicto_y_no_le_cobra_nada(): void
    {
        $this->abrirCaja();
        [$primero, $entrenador] = $this->acuerdo(50000, entrenador: 'Carlos Entrenador');
        [$segundo] = $this->acuerdo(50000, entrenador: 'Marta Entrenadora');
        $cuerpo = $this->mixto();
        $this->cobrar($primero, $cuerpo)->assertStatus(201);
        $antes = $this->escrituras();

        $r = $this->cobrar($segundo, $cuerpo);

        $this->assertConflictoSinDatosAjenos($r, [$entrenador->full_name]);
        $this->assertSame(0, TrainerCommissionCharge::where('agreement_id', $segundo->id)->count());
        $this->assertSame($antes, $this->escrituras());
    }

    public function test_una_clave_usada_en_cuentas_por_cobrar_es_un_conflicto(): void
    {
        // La clave es de un abono que no es de ningún piso (mismo importe, a
        // propósito): no hay cobro con el que comparar la huella, así que no
        // es una réplica, es otra operación.
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo(50000);
        $socio = $this->member('Pedro Fiado');
        $deuda = $this->postJson('/api/admin/receivables', [
            'member_id' => $socio->id, 'type' => 'gym', 'concept' => 'Saldo de un plan', 'total_amount' => 80000,
        ], $this->h)->assertStatus(201)->json('data.id');
        $clave = (string) Str::uuid();
        $this->postJson("/api/admin/receivables/{$deuda}/payments", [
            'amount' => 50000, 'method' => 'cash', 'client_request_id' => $clave,
        ], $this->h)->assertStatus(201);
        $antes = $this->escrituras();

        $r = $this->cobrar($acuerdo, $this->mixto(['client_request_id' => $clave]));

        $this->assertConflictoSinDatosAjenos($r, ['Pedro Fiado', 'Saldo de un plan']);
        $this->assertSame(0, TrainerCommissionCharge::count());
        $this->assertSame($antes, $this->escrituras());
    }

    // ── Errores de dominio en el camino mixto: 422 y nada escrito ───────────

    public function test_sin_caja_abierta_el_cobro_mixto_no_escribe_nada(): void
    {
        [$acuerdo] = $this->acuerdo();

        $r = $this->cobrar($acuerdo, $this->mixto())->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertStringContainsString('caja del gimnasio', (string) $r->json('message'));
        $this->assertNadaEscrito();
    }

    public function test_otra_clave_para_un_mes_ya_cobrado_sigue_siendo_422(): void
    {
        // Dos pestañas, dos claves: la regla de un cobro por mes sigue mandando.
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->cobrar($acuerdo, $this->mixto())->assertStatus(201);

        $this->cobrar($acuerdo, $this->mixto())
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'Ese mes ya está cobrado para este acuerdo. Si hay que corregirlo, anúlalo primero.');

        $this->assertSame(['cobros' => 1, 'deudas' => 1, 'abonos' => 1, 'partes' => 2], $this->filasDeDinero());
    }

    // ── 10 y 11 · Todo o nada ───────────────────────────────────────────────

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function cobrosConMedio(): array
    {
        return [
            'mixto con clave' => [self::cuerpoMixto()],
            'un solo medio con clave' => [['method' => 'cash', 'client_request_id' => self::CLAVE_FIJA]],
            'un solo medio sin clave' => [['method' => 'cash']],
        ];
    }

    /**
     * Un ReceivableService que registra el abono y LUEGO falla (patrón de
     * TrainerCommissionTest::test_anular_un_mes_con_dos_abonos_es_todo_o_nada).
     * La firma variádica acepta lo que el cobro le pase, con nombre o sin él.
     */
    private function receivablesQueFallanTrasElAbono(): ReceivableService
    {
        return new class(app(CashShiftService::class)) extends ReceivableService
        {
            public function settle(Receivable $receivable, Money $amount, string $method, mixed ...$resto): ReceivablePayment
            {
                parent::settle($receivable, $amount, $method, ...$resto);

                throw new RuntimeException('Fallo provocado después de registrar el abono.');
            }
        };
    }

    #[DataProvider('cobrosConMedio')]
    public function test_un_fallo_a_mitad_no_deja_nada_y_el_mes_sigue_libre(array $cuerpo): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->app->instance(ReceivableService::class, $this->receivablesQueFallanTrasElAbono());

        $r = $this->cobrar($acuerdo, $cuerpo);

        $this->assertFalse($r->isSuccessful(), 'el fallo se dice; no se da por cobrado');
        $this->assertNadaEscrito('o entra el dinero y queda saldado, o no pasa nada');
        $fila = $this->getJson('/api/admin/commissions/board?period='.self::MES, $this->h)->assertOk()->json('rows.0');
        $this->assertSame('pending', $fila['state'], 'el mes sigue libre');
        $this->assertNull($fila['charge']);
    }

    public function test_tras_un_fallo_a_mitad_el_reintento_con_la_misma_clave_cobra_una_vez(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $this->app->instance(ReceivableService::class, $this->receivablesQueFallanTrasElAbono());
        $this->assertFalse($this->cobrar($acuerdo, $cuerpo)->isSuccessful());

        $this->app->forgetInstance(ReceivableService::class);
        $this->cobrar($acuerdo, $cuerpo)->assertStatus(201);

        $this->assertSame(['cobros' => 1, 'deudas' => 1, 'abonos' => 1, 'partes' => 2], $this->filasDeDinero());
    }

    /**
     * La caja se cierra ENTRE la comprobación de fuera (requireOpen) y el
     * bloqueo (lockOpen). Antes la deuda y el cobro ya estaban confirmados
     * cuando el abono descubría que no había caja: quedaba una deuda abierta a
     * nombre de quien tenía el dinero en la mano.
     */
    #[DataProvider('cobrosConMedio')]
    public function test_si_la_caja_se_cierra_antes_del_bloqueo_no_queda_deuda_abierta(array $cuerpo): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->app->instance(CashShiftService::class, new class(app(CashShiftTotalsService::class)) extends CashShiftService
        {
            public function lockOpen(CashShiftType $type): CashShift
            {
                throw CashShiftException::noOpenShift();
            }
        });

        $r = $this->cobrar($acuerdo, $cuerpo)->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertStringContainsString('caja del gimnasio', (string) $r->json('message'));
        $this->assertNadaEscrito('ni deuda abierta ni cobro del mes');
    }

    // ── 12 · Anular ─────────────────────────────────────────────────────────

    public function test_anular_un_piso_mixto_lo_saca_entero_del_arqueo(): void
    {
        $turno = $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $id = $this->cobrar($acuerdo, $this->mixto())->assertStatus(201)->json('charge.id');

        $this->postJson("/api/admin/commissions/charges/{$id}/cancel", ['reason' => 'Se cobró al entrenador equivocado'], $this->h)
            ->assertOk()->assertJsonPath('charge.state', 'cancelled');

        // Por los dos medios, no por uno.
        $t = $turno->fresh()->computeTotals();
        $this->assertSame('0.00', $t['cash_total']);
        $this->assertSame('0.00', $t['transfer_total']);
        $this->assertSame('0.00', $t['other_total']);

        // Nada se borra: el abono queda anulado y conserva sus partes.
        $abono = ReceivablePayment::sole();
        $this->assertFalse($abono->isApplied());
        $this->assertSame(2, $abono->splits()->count());
    }

    public function test_anulado_un_piso_mixto_el_mes_se_vuelve_a_cobrar(): void
    {
        $turno = $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $id = $this->cobrar($acuerdo, $this->mixto())->assertStatus(201)->json('charge.id');
        $this->postJson("/api/admin/commissions/charges/{$id}/cancel", ['reason' => 'Importe equivocado'], $this->h)->assertOk();

        // Con otra clave: la anterior es la de aquel cobro.
        $this->cobrar($acuerdo, $this->mixto())->assertStatus(201)->assertJsonPath('charge.state', 'paid');

        $this->assertSame(2, TrainerCommissionCharge::count(), 'el anulado se conserva');
        $t = $turno->fresh()->computeTotals();
        $this->assertSame('30000.00', $t['cash_total']);
        $this->assertSame('20000.00', $t['transfer_total']);
    }

    public function test_la_replica_de_un_cobro_anulado_devuelve_su_estado_actual_sin_cobrar(): void
    {
        $turno = $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $id = $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->json('charge.id');
        $this->postJson("/api/admin/commissions/charges/{$id}/cancel", ['reason' => 'Importe equivocado'], $this->h)->assertOk();
        $antes = $this->escrituras();

        $r = $this->cobrar($acuerdo, $cuerpo);

        $this->assertReplica($r, $id);
        $r->assertJsonPath('charge.state', 'cancelled')->assertJsonPath('charge.payments.0.reversed', true);
        $this->assertSame($antes, $this->escrituras());
        $this->assertSame('0.00', $turno->fresh()->computeTotals()['cash_total']);
        $this->assertSame('0.00', $turno->fresh()->computeTotals()['transfer_total']);
    }

    // ── 13 · El pago de un solo medio y «Abrir deuda» no cambian ────────────

    public function test_el_pago_de_un_solo_medio_conserva_su_forma_y_trae_splits_vacio(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();

        $pago = $this->cobrar($acuerdo, ['method' => 'cash'])->assertStatus(201)->json('charge.payments.0');

        $campos = array_keys($pago);
        sort($campos);
        $esperados = [...self::CAMPOS_DEL_ABONO, 'splits'];
        sort($esperados);
        $this->assertSame($esperados, $campos, 'los mismos campos que antes, más `splits`');
        $this->assertSame('cash', $pago['method']);
        $this->assertSame('Efectivo', $pago['method_label']);
        $this->assertSame([], $pago['splits']);
        $this->assertSame('cash', ReceivablePayment::sole()->method);
        $this->assertSame(0, ReceivablePaymentSplit::count());
    }

    public function test_el_pago_de_un_solo_medio_sin_clave_repetido_sigue_siendo_422(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->cobrar($acuerdo, ['method' => 'cash'])->assertStatus(201);

        $this->cobrar($acuerdo, ['method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ese mes ya está cobrado para este acuerdo. Si hay que corregirlo, anúlalo primero.');

        $this->assertSame(['cobros' => 1, 'deudas' => 1, 'abonos' => 1, 'partes' => 0], $this->filasDeDinero());
    }

    public function test_el_pago_de_un_solo_medio_con_clave_repetido_es_una_replica(): void
    {
        // P1: el pago único va por el mismo camino que el mixto. Con clave, el
        // reintento del CRM recibe 200 en vez de 422.
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = ['method' => 'transfer', 'client_request_id' => (string) Str::uuid()];
        $id = $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->json('charge.id');
        $antes = $this->escrituras();

        $this->assertReplica($this->cobrar($acuerdo, $cuerpo), $id);
        $this->assertSame($antes, $this->escrituras());
    }

    public function test_abrir_deuda_ignora_la_clave(): void
    {
        // Sin medio la clave no cuenta: lo que protege «Abrir deuda» es la regla
        // de un cobro por mes, y una deuda sin abono no tiene fila de dinero en
        // la que guardar la clave.
        [$acuerdo] = $this->acuerdo();
        $cuerpo = ['client_request_id' => (string) Str::uuid(), 'due_at' => '2026-12-20'];

        $this->cobrar($acuerdo, $cuerpo)->assertStatus(201)->assertJsonPath('charge.state', 'open');
        $this->cobrar($acuerdo, $cuerpo)->assertStatus(422);

        $this->assertSame(['cobros' => 1, 'deudas' => 1, 'abonos' => 0, 'partes' => 0], $this->filasDeDinero());
    }

    public function test_el_pago_de_un_solo_medio_conserva_sus_reglas_de_importe(): void
    {
        // E1 es solo del camino mixto: un solo medio admite lo que admitía.
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();

        $this->cobrar($acuerdo, ['method' => 'cash', 'amount' => 25000.005])->assertStatus(201);
    }

    // ── 14 · Los cobros que ya existen ──────────────────────────────────────

    /**
     * Un mes escrito como lo escribía el código anterior: la deuda y el cobro,
     * y el abono DESPUÉS, sin clave ni partes. Así están los nueve de producción.
     */
    private function cobroHistorico(TrainerCommissionAgreement $a, string $mes, ?string $medio): TrainerCommissionCharge
    {
        $periodo = CarbonImmutable::parse($mes.'-01');
        $total = Money::fromAmount((float) $a->amount);
        $servicio = app(ReceivableService::class);

        $deuda = $servicio->create(
            debtorType: $a->debtorType(),
            debtorId: $a->debtorId(),
            type: CashShiftType::GYM,
            concept: 'Piso de entrenador · histórico · '.$mes,
            total: $total,
            actor: $this->admin,
        );
        $cobro = TrainerCommissionCharge::create([
            'agreement_id' => $a->id,
            'period' => $periodo->toDateString(),
            'covers_from' => $periodo->toDateString(),
            'covers_to' => $periodo->addDays(29)->toDateString(),
            'cycle_days' => 30,
            'amount' => $total->toDatabase(),
            'payer' => $a->payer,
            'debtor_type' => $a->debtorType()->value,
            'debtor_id' => $a->debtorId(),
            'receivable_id' => $deuda->id,
            'created_by' => $this->admin->id,
            'created_by_name' => $this->admin->name,
        ]);

        if ($medio !== null) {
            $servicio->settle($deuda, $total, $medio, $this->admin);
        }

        return $cobro;
    }

    public function test_los_cobros_historicos_de_un_solo_medio_se_pintan_igual(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->cobroHistorico($acuerdo, '2026-09', 'cash');
        $this->cobroHistorico($acuerdo, '2026-10', 'transfer');
        $anulado = $this->cobroHistorico($acuerdo, '2026-11', 'cash');
        $this->postJson("/api/admin/commissions/charges/{$anulado->id}/cancel", ['reason' => 'Se cobró dos veces'], $this->h)->assertOk();

        $meses = collect($this->getJson("/api/admin/commissions/agreements/{$acuerdo->id}/history", $this->h)
            ->assertOk()->json('charges'))->keyBy(fn ($c) => substr($c['period'], 0, 7));

        $esperados = [...self::CAMPOS_DEL_ABONO, 'splits'];
        sort($esperados);
        foreach (['2026-09' => ['cash', 'Efectivo', false, 'paid'], '2026-10' => ['transfer', 'Transferencia', false, 'paid'],
            '2026-11' => ['cash', 'Efectivo', true, 'cancelled']] as $mes => [$medio, $etiqueta, $anuladoAbono, $estado]) {
            $this->assertSame($estado, $meses[$mes]['state'], $mes);
            $this->assertCount(1, $meses[$mes]['payments'], $mes);
            $pago = $meses[$mes]['payments'][0];
            $campos = array_keys($pago);
            sort($campos);
            $this->assertSame($esperados, $campos, $mes);
            $this->assertSame($medio, $pago['method'], $mes);
            $this->assertSame($etiqueta, $pago['method_label'], $mes);
            $this->assertSame($anuladoAbono, $pago['reversed'], $mes);
            $this->assertEquals(50000, $pago['amount'], $mes);
            $this->assertSame([], $pago['splits'], $mes);
        }
    }

    // ── 15 · Quién puede ────────────────────────────────────────────────────

    public function test_sin_permiso_de_cobrar_no_se_cobra_en_mixto(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();

        $this->cobrar($acuerdo, $this->mixto(), $this->adminWithPermissions(['commissions.view']))->assertStatus(403);

        $this->assertNadaEscrito();
    }

    public function test_ver_y_cobrar_bastan_para_cobrar_en_mixto(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();

        $this->cobrar($acuerdo, $this->mixto(), $this->adminWithPermissions(['commissions.view', 'commissions.charge']))
            ->assertStatus(201);
    }

    // ── 19 · El canal en tiempo real ────────────────────────────────────────

    public function test_la_firma_del_canal_cambia_con_el_cobro_y_no_con_la_replica(): void
    {
        // Las pantallas abiertas se enteran del cobro; la réplica no escribe
        // nada, así que no hay nada de qué enterarse.
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $antes = EarningsController::financialSignature();

        $this->cobrar($acuerdo, $cuerpo)->assertStatus(201);
        $trasElCobro = EarningsController::financialSignature();
        $this->assertNotSame($antes, $trasElCobro, 'un cobro mixto tiene que mover la firma');

        $this->cobrar($acuerdo, $cuerpo)->assertStatus(200)->assertJsonPath('idempotent_replay', true);
        $this->assertSame($trasElCobro, EarningsController::financialSignature(), 'una réplica no mueve la firma');
    }

    // ── 20 · Un fallo de la base (E2) ───────────────────────────────────────
    //
    // Errores de base REALES —QueryException, con el SQL y los valores en su
    // mensaje— provocados con disparadores de SQLite, la base de la suite.
    // Viven dentro de la transacción de la prueba y se van con ella.

    /** Falla el INSERT del abono: pasa igual en el camino mixto y en el de un solo medio. */
    private function fallaElAbono(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'el disparador es de SQLite, la base de la suite');

        DB::statement(<<<'SQL'
            CREATE TRIGGER qa_falla_el_abono BEFORE INSERT ON receivable_payments
            BEGIN
                SELECT RAISE(ABORT, 'fallo provocado al guardar el abono');
            END
            SQL);
    }

    /** Falla la SEGUNDA parte: el abono y la primera parte ya están escritos. */
    private function fallaLaSegundaParte(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'el disparador es de SQLite, la base de la suite');

        DB::statement(<<<'SQL'
            CREATE TRIGGER qa_falla_la_segunda_parte BEFORE INSERT ON receivable_payment_splits
            WHEN (SELECT COUNT(*) FROM receivable_payment_splits WHERE receivable_payment_id = NEW.receivable_payment_id) >= 1
            BEGIN
                SELECT RAISE(ABORT, 'fallo provocado en la segunda parte');
            END
            SQL);
    }

    public function test_un_fallo_de_base_de_datos_no_devuelve_sql(): void
    {
        // Antes: `catch (RuntimeException)` atrapaba la QueryException —hereda
        // de PDOException— y la pintaba en un 422 con su SQL y sus valores.
        config(['app.debug' => false]); // como en producción
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->fallaElAbono();

        $r = $this->cobrar($acuerdo, $this->mixto());

        foreach (['SQLSTATE', 'SQL:', 'insert into', 'receivable_payments', 'fallo provocado', 'Connection:'] as $rastro) {
            $this->assertStringNotContainsStringIgnoringCase($rastro, (string) $r->getContent(), "la respuesta no puede llevar «{$rastro}»");
        }
        // 5xx: no es un error de quien cobra, y ante un 5xx el CRM conserva la
        // clave para reintentar sin riesgo.
        $this->assertGreaterThanOrEqual(500, $r->status());
        $this->assertLessThan(600, $r->status());
    }

    public function test_un_fallo_de_base_de_datos_en_la_segunda_parte_no_deja_nada(): void
    {
        config(['app.debug' => false]);
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $this->fallaLaSegundaParte();

        $r = $this->cobrar($acuerdo, $this->mixto());

        $this->assertFalse($r->isSuccessful());
        $this->assertNadaEscrito('ni un abono mixto con una sola parte, ni la deuda, ni el cobro');
    }

    public function test_un_fallo_de_base_de_datos_queda_en_el_log(): void
    {
        config(['app.debug' => false]);
        $log = (string) tempnam(sys_get_temp_dir(), 'qa-e2-');
        config([
            'logging.channels.qa_e2' => ['driver' => 'single', 'path' => $log, 'level' => 'debug'],
            'logging.default' => 'qa_e2',
        ]);

        try {
            $this->abrirCaja();
            [$acuerdo] = $this->acuerdo();
            $this->fallaElAbono();

            $this->cobrar($acuerdo, $this->mixto());

            $this->assertStringContainsString('fallo provocado al guardar el abono', (string) file_get_contents($log),
                'lo que no se le dice al cliente tiene que quedar para quien lo investigue');
        } finally {
            @unlink($log);
        }
    }

    public function test_tras_un_fallo_de_base_de_datos_el_reintento_con_la_misma_clave_cobra_una_vez(): void
    {
        config(['app.debug' => false]);
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        $this->fallaLaSegundaParte();
        $this->assertGreaterThanOrEqual(500, $this->cobrar($acuerdo, $cuerpo)->status());

        DB::statement('DROP TRIGGER qa_falla_la_segunda_parte');
        $this->cobrar($acuerdo, $cuerpo)->assertStatus(201);

        $this->assertSame(['cobros' => 1, 'deudas' => 1, 'abonos' => 1, 'partes' => 2], $this->filasDeDinero());
    }

    public function test_un_fallo_despues_de_confirmar_la_transaccion_se_reintenta_sin_duplicar(): void
    {
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        // RefreshDatabase mantiene su propia transacción. Solo se falla una
        // vez terminada la transacción del cobro, nunca dentro de settle().
        $this->app->instance(TrainerCommissionAccess::class, new class(DB::transactionLevel()) extends TrainerCommissionAccess
        {
            public function __construct(private int $nivelExterior) {}

            public function sync(Trainer $trainer): ?EmployeeAccess
            {
                if (DB::transactionLevel() === $this->nivelExterior) {
                    throw new PDOException('SQLSTATE: fallo provocado después del commit');
                }

                return parent::sync($trainer);
            }
        });

        $this->cobrar($acuerdo, $cuerpo)->assertStatus(500)
            ->assertJsonPath('code', 'charge_not_saved')
            ->assertJsonPath('message', 'No se pudo confirmar el cobro. Vuelve a intentarlo: si ya quedó registrado, no se cobrará dos veces.');
        $id = TrainerCommissionCharge::sole()->id;
        $antes = $this->escrituras();

        // El servicio que falla sigue instalado: la réplica tampoco llama a sync().
        $this->assertReplica($this->cobrar($acuerdo, $cuerpo), $id);
        $this->assertSame($antes, $this->escrituras());
        $this->assertSame(['cobros' => 1, 'deudas' => 1, 'abonos' => 1, 'partes' => 2], $this->filasDeDinero());
    }

    public function test_un_fallo_de_base_de_datos_al_abrir_deuda_no_devuelve_sql_ni_deja_filas(): void
    {
        config(['app.debug' => true]);
        [$acuerdo] = $this->acuerdo();
        DB::statement(<<<'SQL'
            CREATE TRIGGER qa_falla_la_deuda BEFORE INSERT ON receivables
            BEGIN
                SELECT RAISE(ABORT, 'fallo provocado al abrir deuda');
            END
            SQL);

        $r = $this->cobrar($acuerdo)->assertStatus(500)->assertJsonPath('code', 'charge_not_saved');

        $this->assertStringNotContainsString('SQLSTATE', (string) $r->getContent());
        $this->assertStringNotContainsString('fallo provocado', (string) $r->getContent());
        $this->assertNadaEscrito();
    }

    public function test_un_fallo_en_la_auditoria_administrativa_no_expone_sql_ni_duplica_el_dinero(): void
    {
        config(['app.debug' => true]);
        $this->abrirCaja();
        [$acuerdo] = $this->acuerdo();
        $cuerpo = $this->mixto();
        // La auditoría financiera del abono sí se guarda dentro del cobro;
        // se provoca un fallo solo en la traza administrativa posterior.
        DB::statement(<<<'SQL'
            CREATE TRIGGER qa_falla_la_traza BEFORE INSERT ON audit_logs
            WHEN NEW.entity = 'piso de entrenador'
            BEGIN
                SELECT RAISE(ABORT, 'fallo provocado en la traza administrativa');
            END
            SQL);

        $r = $this->cobrar($acuerdo, $cuerpo)->assertStatus(500)->assertJsonPath('code', 'charge_not_saved');

        $this->assertStringNotContainsString('SQLSTATE', (string) $r->getContent());
        $this->assertStringNotContainsString('fallo provocado', (string) $r->getContent());
        $id = TrainerCommissionCharge::sole()->id;
        $this->assertSame(1, AuditLog::where('entity', 'abono')->where('action', 'create')->count());
        $antes = $this->escrituras();
        $this->assertReplica($this->cobrar($acuerdo, $cuerpo), $id);
        $this->assertSame($antes, $this->escrituras());
    }
}
