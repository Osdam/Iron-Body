<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Services\Observability\ChannelLog;
use App\Support\Access\AdminActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Lo que el Centro de Operaciones de ULTRON no permite, dicho para el CRM (contrato §6: `{message, code, details?}`
 * con 403, 404, 409 y 422). Mismo patrón que {@see \App\Exceptions\UltronStudioException}: un código ESTABLE que el
 * CRM usa para decidir, el estado HTTP y, si hace falta, `details`. Se lanza dentro de la transacción cuando hay que
 * deshacer: al salir no queda nada escrito.
 *
 * Los mensajes no llevan internals (consultas, rutas, clases): solo lo que la persona necesita para seguir.
 */
class OperationsException extends RuntimeException
{
    /** Las negativas (403) de una PERSONA que dejan rastro en el log (`person_required` no tiene persona a quien atribuirla). */
    public const LOGGED_DENIALS = ['forbidden', 'four_eyes_required', 'not_requester'];

    /** @param  array<string, mixed>|null  $details */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status = 409,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Un rechazo del dominio es una respuesta prevista, no un fallo del servidor: no va al log de errores. Las
     * NEGATIVAS de permiso sí son una señal de seguridad (alguien intentó lo que su llave o los cuatro ojos no le
     * dejan): dejan un aviso con la persona, el código y la acción (el método de la ruta). Nunca el motivo ni la nota
     * que escribió, ni nada de la petición.
     *
     * Laravel lo llama al convertir la excepción en respuesta, con la petición inyectada; si devuelve algo distinto
     * de false, no la registra además como error.
     */
    public function report(Request $request): bool
    {
        if ($this->status === 403 && in_array($this->errorCode, self::LOGGED_DENIALS, true)) {
            ChannelLog::warning('ultron.operations.denied', [
                'admin_id' => AdminActor::id($request),
                'code' => $this->errorCode,
                'action' => $request->route()?->getActionMethod(),
                'required_permission' => $this->details['required_permission'] ?? null,
            ]);
        }

        return $this->status < 500;
    }

    public function render(): JsonResponse
    {
        $cuerpo = ['ok' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->details !== null) {
            $cuerpo['details'] = $this->details;
        }

        return response()->json($cuerpo, $this->status);
    }

    public static function personRequired(): self
    {
        return new self('El Centro de Operaciones lo usa una persona: entra con tu cuenta del CRM.', 'person_required', 403);
    }

    public static function forbidden(string $permission): self
    {
        return new self('No tienes permiso para esta acción.', 'forbidden', 403, ['required_permission' => $permission]);
    }

    public static function notFound(string $what = 'El recurso'): self
    {
        return new self("{$what} no existe.", 'not_found', 404);
    }

    /** @param  array<string, mixed>  $errors */
    public static function validation(array $errors, string $message = 'Revisa los datos enviados.'): self
    {
        return new self($message, 'validation_failed', 422, ['errors' => $errors]);
    }

    /** @param  array<string, mixed>|null  $details */
    public static function conflict(string $code, string $message, ?array $details = null): self
    {
        return new self($message, $code, 409, $details);
    }
}
