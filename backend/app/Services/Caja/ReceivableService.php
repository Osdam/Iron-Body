<?php

namespace App\Services\Caja;

use App\Enums\CashShiftType;
use App\Enums\DebtorType;
use App\Exceptions\CorrectionException;
use App\Exceptions\ReceivableException;
use App\Http\Controllers\Api\PaymentController;
use App\Models\Admin;
use App\Models\CashShift;
use App\Models\Payment;
use App\Models\ProductSale;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Services\Audit\FinancialAudit;
use App\Services\Billing\Money;
use App\Services\Payments\PaymentSplits;
use App\Support\Caja\PaymentMethodKind;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Único sitio donde nace y se abona una cuenta por cobrar.
 *
 * Los invariantes viven AQUÍ, no en el controlador ni en el navegador: si el
 * saldo se comprobara en Angular, bastaría con llamar a la API para dejar una
 * cuenta en negativo.
 *
 *   TOTAL = PAGADO + SALDO, siempre.
 *   El saldo nunca baja de cero.
 *   Un abono no crea venta, ni membresía, ni mueve inventario.
 *
 * CONCURRENCIA. `settle()` bloquea la fila de la cuenta con `lockForUpdate`
 * antes de leer el saldo. Sin eso, dos cajeros con la misma pantalla abierta
 * pueden leer «saldo 50.000» a la vez y abonar 50.000 cada uno: las dos
 * comprobaciones pasan y la cuenta acaba en -50.000. Con el bloqueo, el segundo
 * espera, vuelve a leer y recibe el sobrepago con el saldo ya actualizado.
 *
 * IDEMPOTENCIA. `client_request_id` es único en la base de datos. Un doble clic
 * reenvía el mismo identificador y el segundo intento choca contra el índice;
 * la colisión se atrapa y se devuelve el abono que ya existía. Deshabilitar el
 * botón en el navegador no protege de un reintento de red ni de dos pestañas.
 */
class ReceivableService
{
    public function __construct(private readonly CashShiftService $shifts) {}

    /**
     * Crea una obligación.
     *
     * No mueve dinero ni inventario: eso lo hace quien la origina (una venta a
     * crédito descuenta sus existencias; un plan activa su membresía). Aquí
     * solo queda constancia de lo que se debe.
     */
    /**
     * Abre una cuenta por cobrar.
     *
     * `$debtorType` + `$debtorId` son la identidad financiera: sobreviven a que
     * la persona cambie de nombre y permiten responder «¿quién originó esta
     * deuda?» meses después sin depender de un texto.
     *
     * AQUÍ, Y SOLO AQUÍ, se mantiene la invariante: cuando el deudor es socio,
     * `member_id` es su id; cuando no lo es, queda vacío. `member_id` sigue
     * existiendo porque de ella cuelgan el índice, la relación y el filtrado del
     * entrenador a sus socios; que las dos digan lo mismo se decide en un único
     * sitio para que no puedan discrepar.
     */
    public function create(
        DebtorType $debtorType,
        int $debtorId,
        CashShiftType $type,
        string $concept,
        Money $total,
        ?Admin $actor = null,
        ?Model $source = null,
        ?string $notes = null,
        ?CarbonInterface $dueAt = null,
        /**
         * ¿Vencida, le retira al socio los beneficios de la app?
         *
         * `true` por defecto, que es lo de siempre: una membresía impagada
         * retiene el acceso. Se pasa `false` para una deuda que se reclama
         * pero no castiga —el piso de un entrenador asumido por el cliente—,
         * porque perder las rutinas por una comisión ajena sorprende a quien
         * la sufre.
         */
        bool $blocksBenefits = true,
    ): Receivable {
        if (! $total->isPositive()) {
            throw ReceivableException::invalidTotal();
        }

        if (app(DebtorDirectory::class)->resolve($debtorType, $debtorId) === null) {
            throw ReceivableException::unknownDebtor($debtorType);
        }

        $receivable = new Receivable([
            'debtor_type' => $debtorType->value,
            'debtor_id' => $debtorId,
            'member_id' => $debtorType === DebtorType::MEMBER ? $debtorId : null,
            'type' => $type->value,
            'concept' => trim($concept),
            'total_amount' => $total->toDatabase(),
            'status' => Receivable::STATUS_PENDING,
            // Sin fecha no hay vencimiento y por tanto no hay bloqueo: quien
            // no pacta plazo no crea un moroso por descuido.
            'due_at' => $dueAt?->toDateString(),
            'blocks_benefits' => $blocksBenefits,
            'created_by' => $actor?->id,
            'created_by_name' => $actor?->name,
            'notes' => $notes,
        ]);

        if ($source instanceof Model) {
            $receivable->source()->associate($source);
        }

        // La deuda y su traza se guardan JUNTAS. La auditoría se escribe dentro
        // de la transacción por la misma razón que en ventas y cobros: si la
        // traza no se puede escribir, la deuda no se abre.
        return DB::transaction(function () use ($receivable, $actor) {
            $receivable->save();

            $this->audit()->receivableOpened($receivable, $actor, request());

            return $receivable;
        });
    }

    /**
     * Registra un abono y devuelve la fila resultante.
     *
     * El turno lo resuelve el SERVIDOR a partir del tipo de la cuenta: un
     * crédito de cafetería se cobra en la caja de productos y un plan en la del
     * gimnasio. Si el cliente pudiera elegirlo, podría mandar el dinero a la
     * caja equivocada —o a ninguna— y el arqueo del día dejaría de cuadrar.
     *
     * UN ABONO PUEDE VENIR REPARTIDO. «Te doy 50.000 en efectivo y 30.000 por
     * Nequi» es una frase normal en el mostrador. Con `$splits`, el medio del
     * abono queda en `mixed` y cada parte se guarda en
     * `receivable_payment_splits`: el arqueo y los reportes preguntan por
     * {@see ReceivablePayment::amountsByMethod()} y atribuyen cada peso a su
     * medio. Sin el desglose, `mixed` se normalizaría a «Otros» y el efectivo
     * del cajón saldría descuadrado por el importe entero.
     *
     * @param  string|null  $clientRequestId  Identificador de la petición. Si se
     *                                        repite, se devuelve el abono ya
     *                                        registrado en vez de crear otro.
     * @param  list<array{method: string, amount: mixed, reference?: string|null}>|null  $splits  Las partes, si el cobro se repartió; tienen que sumar `$amount`.
     */
    public function settle(
        Receivable $receivable,
        Money $amount,
        string $method,
        ?Admin $actor = null,
        ?string $clientRequestId = null,
        ?string $reference = null,
        ?string $notes = null,
        ?array $splits = null,
    ): ReceivablePayment {
        if (! $amount->isPositive()) {
            throw ReceivableException::invalidAmount();
        }

        // Antes de abrir la transacción: si esta petición ya se atendió, se
        // devuelve lo mismo que la primera vez. Es el camino rápido del doble
        // clic; el índice único de abajo es el que de verdad lo garantiza.
        if ($clientRequestId !== null && $yaHecho = $this->findByRequestId($clientRequestId)) {
            return $yaHecho;
        }

        // El turno se exige FUERA de la transacción de saldo: si no hay caja
        // abierta no hay nada que registrar, y conviene fallar antes de tomar
        // ningún bloqueo.
        $shift = $this->shifts->requireOpen($receivable->type);

        try {
            return DB::transaction(function () use (
                $receivable, $amount, $method, $actor, $clientRequestId, $reference, $notes, $shift, $splits
            ) {
                // El turno se relee aquí con bloqueo compartido (turno → deuda):
                // si alguien lo cerró entre la comprobación de fuera y ahora, el
                // abono no queda apuntado a un cierre que no lo cuenta.
                $shift = $this->shifts->lockOpen($receivable->type);

                // El saldo se lee CON LA FILA BLOQUEADA. Leerlo antes sería leer
                // un saldo que otro cajero puede estar cambiando ahora mismo.
                $fresca = Receivable::whereKey($receivable->id)->lockForUpdate()->firstOrFail();

                if ($fresca->isCancelled()) {
                    throw ReceivableException::cancelled();
                }

                $saldoAntes = $fresca->balance();

                if ($saldoAntes->isZero()) {
                    throw ReceivableException::alreadySettled();
                }

                // Sobrepago: se rechaza, no se convierte en saldo a favor. Un
                // saldo a favor es otro producto financiero y nadie lo ha
                // pedido; inventarlo aquí crearía dinero que no existe.
                if ($amount->greaterThan($saldoAntes)) {
                    throw ReceivableException::overpayment($saldoAntes);
                }

                $saldoDespues = $saldoAntes->minus($amount);

                // Con desglose, el medio es `mixed` SIN normalizar: no es un
                // medio de pago, es la marca de que hay partes. Normalizarlo lo
                // convertiría en «Otros» y el arqueo buscaría ese dinero donde
                // no está.
                $esMixto = $splits !== null && $splits !== [];

                $abono = ReceivablePayment::create([
                    'receivable_id' => $fresca->id,
                    'amount' => $amount->toDatabase(),
                    'method' => $esMixto
                        ? PaymentSplits::MIXED
                        : PaymentMethodKind::normalize($method)->value,
                    'cash_shift_id' => $shift->id,
                    'balance_before' => $saldoAntes->toDatabase(),
                    'balance_after' => $saldoDespues->toDatabase(),
                    'client_request_id' => $clientRequestId,
                    'status' => ReceivablePayment::STATUS_APPLIED,
                    'created_by' => $actor?->id,
                    'created_by_name' => $actor?->name,
                    'reference' => $reference,
                    'notes' => $notes,
                ]);

                if ($esMixto) {
                    // Dentro de la transacción: un abono mixto sin sus partes
                    // sería dinero que el arqueo no sabe dónde poner.
                    app(PaymentSplits::class)->assertMatchesTotal($splits, $amount->toFloat());
                    foreach ($splits as $parte) {
                        $abono->splits()->create([
                            'method' => $parte['method'],
                            'amount' => round((float) $parte['amount'], 2),
                            'reference' => $parte['reference'] ?? null,
                        ]);
                    }
                }

                // El estado es una CONSECUENCIA del saldo, no una decisión: se
                // recalcula en la misma transacción para que no exista un
                // instante en que la cuenta esté saldada y siga diciendo que no.
                $fresca->refresh();
                $fresca->update(['status' => $fresca->statusForBalance()]);

                $this->audit()->receivablePaid($abono, $fresca, $actor, request());

                return $abono;
            });
        } catch (QueryException $e) {
            // Choque contra el índice único de `client_request_id`: el doble
            // clic llegó tan seguido que la primera petición aún no había
            // terminado cuando entró la segunda. No es un error: el abono
            // existe, y eso es exactamente lo que había que conseguir.
            if ($clientRequestId !== null && $yaHecho = $this->findByRequestId($clientRequestId)) {
                return $yaHecho;
            }

            throw $e;
        }
    }

    /**
     * Lo enciende SOLO {@see reverseReclassificationCompensation()} y solo
     * mientras dura su llamada: deja que reverse() anule el abono de una
     * reclasificación en vigor.
     */
    private bool $compensandoReclasificacion = false;

    /**
     * Paso 1 de la compensación documentada de una reclasificación
     * (docs/ops/RECLASIFICACION-DE-COBROS.md §10): anula también el abono que
     * sustituye al cobro reclasificado. Solo lo llama
     * TrainerCommissions::cancelCharge() cuando la compensación se declara; el
     * paso 2 (reconfirmar el cobro) va justo después. Es reverse() —mismos
     * cerrojos, misma transacción— con la guarda de la reclasificación abierta.
     */
    public function reverseReclassificationCompensation(ReceivablePayment $payment, string $reason, ?Admin $actor = null): ReceivablePayment
    {
        $this->compensandoReclasificacion = true;
        try {
            return $this->reverse($payment, $reason, $actor);
        } finally {
            $this->compensandoReclasificacion = false;
        }
    }

    /**
     * Anula un abono sin borrarlo.
     *
     * El dinero entró y eso no se deshace borrando una fila: se deja constancia
     * de las dos cosas, el abono y su reversa. La cuenta vuelve al estado que
     * le corresponda por su nuevo saldo.
     *
     * El abono de una reclasificación EN VIGOR no se anula por aquí (ver
     * {@see reverseReclassificationCompensation()}).
     */
    public function reverse(ReceivablePayment $payment, string $reason, ?Admin $actor = null): ReceivablePayment
    {
        $compensaReclasificacion = $this->compensandoReclasificacion;
        $motivo = trim($reason);
        if ($motivo === '') {
            throw ReceivableException::reversalReasonRequired();
        }

        return DB::transaction(function () use ($payment, $motivo, $actor, $compensaReclasificacion) {
            // Bajo bloqueo, igual que al abonar: dos supervisores anulando a la
            // vez leerían el mismo estado y lo revertirían dos veces. El
            // segundo espera, relee y se encuentra con que ya está hecho.
            //
            // ORDEN: deuda → abono, el mismo que abonar, anular la deuda o
            // anular el cobro de origen (docs/ops/CORRECCIONES-ADMINISTRATIVAS.md
            // §2). Antes se tomaba el abono primero, y una anulación de la
            // deuda en paralelo podía esperar en sentido contrario.
            $this->lockShiftOfPayment($payment);
            $cuentaId = ReceivablePayment::whereKey($payment->id)->value('receivable_id') ?? $payment->receivable_id;
            $cuenta = Receivable::whereKey($cuentaId)->lockForUpdate()->firstOrFail();
            $fresco = ReceivablePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $fresco->isApplied()) {
                throw ReceivableException::alreadyReversed();
            }

            // EL ABONO DE UNA RECLASIFICACIÓN NO SE ANULA POR DESCUIDO, venga de
            // Cuentas por cobrar o de anular el mes del piso: su dinero es el de
            // un cobro que está anulado. Solo el paso 1 de la compensación
            // documentada lo declara (docs/ops/RECLASIFICACION-DE-COBROS.md §10).
            $reclasificacion = \App\Models\PaymentReclassification::query()
                ->where('receivable_payment_id', $fresco->id)
                ->with('payment:id,status')
                ->first();
            if ($reclasificacion !== null && ! $compensaReclasificacion
                && in_array(strtolower((string) $reclasificacion->payment?->status), ['cancelled', 'canceled'], true)) {
                throw ReceivableException::reclassifiedPayment((int) $reclasificacion->payment_id);
            }

            // Si el turno del abono ya cerró, anularlo es corregir un arqueo
            // firmado: exige además administrar esa caja (contrato §2, igual que
            // corregir su medio). El cierre no cambia; el informe lo enseña como
            // corrección posterior al cierre.
            $turno = $fresco->cash_shift_id ? CashShift::find($fresco->cash_shift_id) : null;
            app(CorrectionGuards::class)->assertShiftAllows($turno, $actor);

            $fresco->update([
                'status' => ReceivablePayment::STATUS_REVERSED,
                'reversed_at' => now(),
                'reversed_by' => $actor?->id,
                'reversal_reason' => $motivo,
            ]);

            $cuenta->refresh();
            $cuenta->update(['status' => $cuenta->statusForBalance()]);

            $this->audit()->receivableReversed($fresco, $cuenta, $motivo, $actor, request());

            // LA MEMBRESÍA NO SE TOCA, ni siquiera al anular el primer pago que
            // la activó. Anular un abono corrige un ERROR DE CAJA —se tecleó
            // 50.000 donde eran 5.000—, no dice que el socio deba dejar de
            // entrenar. Quitarle el acceso sin avisar, por una corrección
            // contable, es un efecto que nadie pidió y que además ocurriría en
            // silencio. Si de verdad hay que darlo de baja, eso es una decisión
            // aparte y tiene su propia pantalla.
            return $fresco;
        }, 3);
    }

    /**
     * Corrige el MEDIO de un abono ya cobrado: se tecleó «efectivo» y fue una
     * transferencia.
     *
     * No cambia el importe, ni el saldo, ni el estado de la deuda: solo a qué
     * medio del arqueo pertenece ese dinero. Si el turno del abono ya cerró, su
     * cierre firmado no se reescribe —el informe lo enseña como corrección
     * posterior al cierre— y por eso exige además administrar esa caja.
     *
     * Idempotente: pedir el medio que ya tiene devuelve `already = true`.
     *
     * @return array{payment: ReceivablePayment, already: bool}
     */
    public function changePaymentMethod(ReceivablePayment $payment, string $method, string $reason, ?Admin $actor = null): array
    {
        $motivo = trim($reason);
        if ($motivo === '') {
            throw ReceivableException::reversalReasonRequired();
        }

        return DB::transaction(function () use ($payment, $method, $motivo, $actor) {
            $this->lockShiftOfPayment($payment);
            $cuentaId = ReceivablePayment::whereKey($payment->id)->value('receivable_id') ?? $payment->receivable_id;
            $cuenta = Receivable::whereKey($cuentaId)->lockForUpdate()->firstOrFail();
            $fresco = ReceivablePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $fresco->isApplied()) {
                throw CorrectionException::receivablePaymentNotApplied();
            }

            // UN ABONO REPARTIDO NO SE CORRIGE CAMBIANDO SU MEDIO. El arqueo y los
            // informes deciden por la EXISTENCIA de partes, no por `method`
            // (ReceivablePayment::amountsByMethod()): cambiarlo dejaba las partes
            // como estaban y la corrección no corregía nada. Se pregunta por las
            // partes y no por `mixed` porque un abono ya «corregido» así antes de
            // esta guarda conserva sus partes con otro medio.
            if ($fresco->splits()->exists()) {
                throw CorrectionException::receivablePaymentHasSplits();
            }

            $nuevo = PaymentMethodKind::normalize($method)->value;
            $antes = (string) $fresco->method;
            if (PaymentMethodKind::normalize($antes)->value === $nuevo) {
                return ['payment' => $fresco, 'already' => true];
            }

            $turno = $fresco->cash_shift_id ? CashShift::find($fresco->cash_shift_id) : null;
            app(CorrectionGuards::class)->assertShiftAllows($turno, $actor);

            $fresco->update(['method' => $nuevo]);

            $this->audit()->receivablePaymentMethodChanged($fresco, $cuenta, $antes, $motivo, $actor, request(), [
                'shift_closed' => $turno !== null && ! $turno->isOpen(),
            ]);

            return ['payment' => $fresco, 'already' => false];
        }, 3);
    }

    /**
     * Anula una obligación: deja de ser exigible.
     *
     * ANULAR NO ES REVERSAR DINERO. Los abonos que ya entraron siguen entrando:
     * el dinero se recibió de verdad, está en un arqueo firmado y borrarlo
     * descuadraría un cierre que alguien ya contó. Lo que deja de exigirse es el
     * SALDO. Si además hay que devolver dinero, eso es el flujo de reverso, y es
     * una decisión aparte que alguien tiene que tomar explícitamente.
     *
     * Tampoco es devolver el producto —el inventario tiene su propio flujo— ni
     * cancelar la membresía —anular una deuda no dice que el socio nunca entrenó—.
     *
     * Una obligación PAGADA no se anula: ya es historia financiera cerrada. Para
     * corregirla hay que revertir sus abonos primero; si entonces vuelve a quedar
     * abierta, se podrá anular.
     *
     * Idempotente: anular dos veces devuelve la misma cuenta sin volver a
     * auditar ni volver a avisar.
     */
    public function cancel(Receivable $receivable, string $reason, ?Admin $actor = null): Receivable
    {
        $motivo = trim($reason);
        if ($motivo === '') {
            throw ReceivableException::cancellationReasonRequired();
        }

        return DB::transaction(function () use ($receivable, $motivo, $actor) {
            $fresca = Receivable::whereKey($receivable->id)->lockForUpdate()->firstOrFail();

            // Doble clic: ya está anulada y no se vuelve a hacer nada.
            if ($fresca->isCancelled()) {
                return $fresca;
            }

            // El bloqueo es lo que hace segura la carrera con un abono: si el
            // cobro entró primero y saldó la cuenta, aquí ya la vemos pagada y
            // se rechaza en vez de anular una deuda que acaban de pagar.
            if ($fresca->balance()->isZero()) {
                throw ReceivableException::alreadyPaid();
            }

            $estadoPrevio = $fresca->status;

            $fresca->update([
                'status' => Receivable::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $actor?->id,
                'cancellation_reason' => $motivo,
            ]);

            $this->audit()->receivableCancelled($fresca, $estadoPrevio, $motivo, $actor, request());

            return $fresca;
        });
    }

    /**
     * Devuelve una obligación anulada a la vida.
     *
     * Existe porque anular es una decisión humana y las decisiones humanas se
     * toman mal a veces. El estado NO se elige: se recalcula desde el saldo con
     * `statusForBalance()`, igual que después de cada abono, así que una cuenta
     * con la mitad pagada vuelve a `partially_paid` y no a `pending`.
     *
     * CUIDADO: si su plazo ya pasó, reabrir vuelve a retener al socio en el
     * acto. Quien lo haga tiene que saberlo antes, y por eso el CRM lo avisa.
     */
    public function reopen(Receivable $receivable, string $reason, ?Admin $actor = null): Receivable
    {
        $motivo = trim($reason);
        if ($motivo === '') {
            throw ReceivableException::reopenReasonRequired();
        }

        return DB::transaction(function () use ($receivable, $motivo, $actor) {
            $fresca = Receivable::whereKey($receivable->id)->lockForUpdate()->firstOrFail();

            if (! $fresca->isCancelled()) {
                return $fresca;
            }

            // La deuda de un plan a plazos y su cobro cuentan la misma venta. Con
            // el cobro anulado el socio ya no tiene el plan: primero se
            // reconfirma el cobro, después se reabre la deuda.
            //
            // El cobro se lee SIN bloquearlo: anularlo bloquea socio → pago →
            // deuda, y bloquearlo aquí, después de la deuda, invertiría el
            // orden. Leído tras tomar la deuda, ve ya confirmada cualquier
            // anulación que la tuviera bloqueada.
            if ($fresca->source_type === (new Payment)->getMorphClass()) {
                $cobro = Payment::find($fresca->source_id);
                if ($cobro && ! in_array(strtolower((string) $cobro->status), PaymentController::PAID_STATUSES, true)) {
                    throw ReceivableException::saleCancelled($cobro->id);
                }
            }
            // Lo mismo con una venta fiada de cafetería que se anuló: reabrir su
            // deuda haría cobrar un producto que la venta ya no reconoce.
            if ($fresca->source_type === ProductSale::class) {
                $venta = ProductSale::find($fresca->source_id);
                if ($venta && in_array($venta->status, ['cancelled', ProductSale::STATUS_REFUNDED], true)) {
                    throw ReceivableException::creditSaleCancelled($venta->code);
                }
            }

            // El estado se saca de `cancelled` ANTES de recalcularlo: mientras
            // siga ahí, `statusForBalance()` mira `isCancelled()` y devuelve
            // `cancelled` otra vez, así que la cuenta no se movería de sitio.
            // `pending` es solo el punto de partida —lo que quede lo decide el
            // saldo en la línea siguiente, no esta asignación—.
            $fresca->forceFill([
                'status' => Receivable::STATUS_PENDING,
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancellation_reason' => null,
            ]);
            $fresca->status = $fresca->statusForBalance();
            $fresca->save();

            $this->audit()->receivableReopened($fresca, $motivo, $actor, request());

            return $fresca;
        });
    }

    /**
     * Cambia —o quita— la fecha límite de una obligación viva.
     *
     * Sirve para lo que de verdad pasa en el mostrador: se acuerda un plazo
     * nuevo con alguien que no pudo pagar. Si la deuda estaba vencida, mover la
     * fecha al futuro levanta la retención en la siguiente lectura, sin esperar
     * a ningún proceso, porque la mora se deriva del saldo y de esta fecha.
     *
     * Quitar la fecha (`null`) NO perdona nada: la deuda sigue existiendo y
     * sigue teniendo saldo. Solo deja de tener vencimiento, que es lo que hace
     * falta mientras un caso está en revisión o se negocia un acuerdo especial.
     *
     * Una cuenta anulada o pagada no admite plazo: no hay nada que vencer.
     */
    public function changeDueDate(
        Receivable $receivable,
        ?CarbonInterface $dueAt,
        string $reason,
        ?Admin $actor = null,
    ): Receivable {
        $motivo = trim($reason);
        if ($motivo === '') {
            throw ReceivableException::dueDateReasonRequired();
        }

        return DB::transaction(function () use ($receivable, $dueAt, $motivo, $actor) {
            $fresca = Receivable::whereKey($receivable->id)->lockForUpdate()->firstOrFail();

            if ($fresca->isCancelled()) {
                throw ReceivableException::cancelled();
            }

            if ($fresca->balance()->isZero()) {
                throw ReceivableException::alreadyPaid();
            }

            $anterior = optional($fresca->due_at)->toDateString();
            $nueva = $dueAt?->toDateString();

            if ($anterior === $nueva) {
                return $fresca;
            }

            $fresca->update(['due_at' => $nueva]);

            $this->audit()->receivableDueDateChanged($fresca, $anterior, $nueva, $motivo, $actor, request());

            return $fresca;
        });
    }

    /**
     * La auditoría financiera, resuelta al vuelo.
     *
     * No entra por el constructor porque este servicio se instancia desde sitios
     * que no tienen petición HTTP —comandos, jobs, tests— y allí `write()` no
     * escribe nada igualmente: sin actor identificado no hay traza que firmar.
     */
    private function audit(): FinancialAudit
    {
        return app(FinancialAudit::class);
    }

    /**
     * Bloqueo COMPARTIDO del turno en que entró el abono, ANTES de la deuda:
     * un cierre en paralelo espera a la corrección y congela totales que ya la
     * incluyen (o ya cerró, y la corrección es posterior al cierre).
     */
    private function lockShiftOfPayment(ReceivablePayment $payment): void
    {
        $turnoId = ReceivablePayment::whereKey($payment->id)->value('cash_shift_id');
        if ($turnoId) {
            CashShift::whereKey($turnoId)->sharedLock()->first();
        }
    }

    private function findByRequestId(string $clientRequestId): ?ReceivablePayment
    {
        return ReceivablePayment::where('client_request_id', $clientRequestId)->first();
    }
}
