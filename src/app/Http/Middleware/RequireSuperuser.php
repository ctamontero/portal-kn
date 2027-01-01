<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 2.53 · Solo superusuarios (p. ej. el Dashboard de Documentación de la Red). */
class RequireSuperuser
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isSuperuser(), 403, 'Esta sección es solo para superusuarios.');

        return $next($request);
    }
}
