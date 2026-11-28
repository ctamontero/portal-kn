<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acceso por Tailscale (https://<servidor>.<tailnet>.ts.net/portal): Tailscale termina el HTTPS y
 * entrega la petición al Nginx local por HTTP. Se marca la petición como segura para que todos
 * los enlaces y redirecciones salgan en https (si no, el navegador saldría del túnel), y para que
 * el teléfono permita usar el GPS (los navegadores solo lo permiten en páginas https).
 */
class TailnetHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (str_ends_with(strtolower($request->getHost()), '.ts.net') && ! $request->isSecure()) {
            $request->server->set('HTTPS', 'on');
            $request->server->set('SERVER_PORT', 443);
        }

        return $next($request);
    }
}
