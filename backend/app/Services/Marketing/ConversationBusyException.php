<?php

namespace App\Services\Marketing;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * La conversación tiene un turno en curso: otro proceso (la ingesta, un commit de ULTRON, la liberación de una plaza)
 * tiene el cerrojo `marketing:conversation:{id}` y el relevo no lo consiguió a tiempo
 * ({@see MarketingManualTakeoverService::takeover()}).
 *
 * Es pasajero y no se ha hecho nada: la respuesta es un 409 con un código ESTABLE y la forma de error del Inbox
 * (`ok`, `code`, `message`), nunca un 500. El mensaje no lleva internals. Un rechazo previsto no va al registro de
 * errores; deja su propia línea de aviso quien lo lanza.
 */
class ConversationBusyException extends RuntimeException
{
    public const CODE = 'conversation_busy';

    public const MESSAGE = 'La conversación tiene un turno en curso; inténtalo de nuevo en unos segundos.';

    public function __construct(public readonly int $conversationId, ?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }

    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(['ok' => false, 'code' => self::CODE, 'message' => $this->getMessage()], 409);
    }
}
