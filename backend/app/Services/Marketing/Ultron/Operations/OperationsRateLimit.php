<?php

namespace App\Services\Marketing\Ultron\Operations;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Los limitadores CON NOMBRE del Centro de Operaciones, por CREDENCIAL (la huella del bearer), no por IP: la clave
 * por IP comparte cubo con toda la oficina, login incluido (mismo criterio que `marketing-agent-*`). Se registran
 * desde el propio controlador ({@see register()}, idempotente), como `studio-stream`: así valen también con las rutas
 * en caché y no hace falta tocar AppServiceProvider.
 */
final class OperationsRateLimit
{
    public const READ = 'ultron-operations-read';

    public const WRITE = 'ultron-operations-write';

    /** La búsqueda de candidatas: devuelve personas (nombre de pila y 4 cifras), así que va con su propio tope. */
    public const SEARCH = 'ultron-operations-search';

    public static function register(): void
    {
        if (RateLimiter::limiter(self::READ) === null) {
            RateLimiter::for(self::READ, fn (Request $request) => Limit::perMinute(120)->by('ultron-ops-read:'.self::credential($request)));
        }
        if (RateLimiter::limiter(self::SEARCH) === null) {
            RateLimiter::for(self::SEARCH, fn (Request $request) => Limit::perMinute(30)
                ->by('ultron-ops-search:'.self::credential($request))
                ->response(fn ($request, array $headers) => response()->json([
                    'ok' => false,
                    'code' => 'too_many_searches',
                    'message' => 'Demasiadas búsquedas seguidas en Operación. Espera un momento.',
                ], 429, $headers)));
        }
        if (RateLimiter::limiter(self::WRITE) === null) {
            RateLimiter::for(self::WRITE, fn (Request $request) => Limit::perMinute(30)
                ->by('ultron-ops-write:'.self::credential($request))
                ->response(fn ($request, array $headers) => response()->json([
                    'ok' => false,
                    'code' => 'too_many_operations_changes',
                    'message' => 'Demasiados cambios seguidos en Operación. Espera un momento.',
                ], 429, $headers)));
        }
    }

    private static function credential(Request $request): string
    {
        $token = $request->bearerToken();

        return $token ? 'admin:'.hash('sha256', $token) : 'ip:'.$request->ip();
    }
}
