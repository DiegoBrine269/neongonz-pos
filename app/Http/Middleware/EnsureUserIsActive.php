<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deja pasar solo a usuarios autorizados (`users.is_active`, se cambia a mano
 * en la BD). Va después de `auth:sanctum`: si un usuario se desactiva con la
 * sesión abierta, su siguiente petición recibe 403 con `code: inactive_user`
 * y el frontend cierra la sesión.
 */
class EnsureUserIsActive
{
    public const MESSAGE = 'Tu cuenta aún no está autorizada. Pide al administrador que la active.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_active) {
            return response()->json(['message' => self::MESSAGE, 'code' => 'inactive_user'], 403);
        }

        return $next($request);
    }
}
