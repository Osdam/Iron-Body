<?php

namespace App\Exceptions;

use App\Models\ReceivablePayment;
use RuntimeException;

/**
 * El mismo pago del piso llegó dos veces.
 *
 * No es un error de nadie: es el doble clic, el reintento de red o la pestaña
 * duplicada. Se lanza DENTRO de la transacción del cobro, y para eso existe: al
 * salir de ella deshace la deuda y el mes que esta segunda petición había
 * creado, y deja en pie los de la primera. Sin ella, el índice único de
 * `client_request_id` evitaría el abono repetido pero no la deuda repetida, que
 * es la mitad cara del problema (igual que {@see PlanReplayException}).
 *
 * Lleva dentro el abono original y, ya resuelta fuera de la transacción, el
 * cobro original tal y como está ahora: quien la captura tiene que responder lo
 * mismo que respondió la primera vez, no un error.
 */
class CommissionChargeReplayException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $charge  El cobro original
     *                                             (TrainerCommissions::chargeArray()). Null
     *                                             solo mientras viaja desde dentro de la
     *                                             transacción hasta quien la resuelve.
     */
    public function __construct(
        public readonly ReceivablePayment $original,
        public readonly ?array $charge = null,
    ) {
        parent::__construct('El pago de ese mes ya se había registrado.');
    }
}
