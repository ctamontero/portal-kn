<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uso en rutas: ->middleware('permission:users.view')
 * Varios parámetros se exigen todos; «a|b» exige al menos uno de los dos.
 */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        foreach ($permissions as $permission) {
            $anyOf = explode('|', $permission);
            if (! $user || ! collect($anyOf)->contains(fn ($p) => $user->hasPermission($p))) {
                abort(403, 'No tiene permiso para esta sección.');
            }
        }

        return $next($request);
    }
}
