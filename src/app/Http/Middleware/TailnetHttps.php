<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acceso por Tailscale (https://<servidor>.<tailnet>.ts.net/portal): Tailscale termina el HTTPS y
 * entrega la petición al Nginx local por HTTP. Se marca la petición como segura para que todos
 * los enlaces y redirecciones salgan en https (si no, el navegador saldría del túnel), y para que
 * el teléfono permita usar el GPS (los navegadores solo lo permiten en páginas https).
 *
 * 2.27 · Si «sudo portalkn https» dejó la publicación funcionando (PORTALKN_FORCE_HTTPS), quien abre una página por http
 * pasa a la misma página en https. Nunca se redirige la API ni la app Kamsys Agents (usan su propia dirección), ni un
 * envío de formulario (se perdería), ni el enlace firmado de la app (la firma incluye la dirección).
 */
class TailnetHttps
{
    private const TAILSCALE = '100.64.0.0/10';

    public function handle(Request $request, Closure $next): Response
    {
        if (str_ends_with(strtolower($request->getHost()), '.ts.net')) {
            if (! $request->isSecure()) {
                $request->server->set('HTTPS', 'on');
                $request->server->set('SERVER_PORT', 443);
            }

            return $next($request);
        }

        if ($to = $this->secureTarget($request)) {
            return redirect()->away($to, 302);
        }

        return $next($request);
    }

    private function secureTarget(Request $request): ?string
    {
        $mode = (string) config('portalkn.force_https', 'no');
        $base = (string) config('portalkn.secure_url', '');
        if (! in_array($mode, ['tailscale', 'todos'], true) || $base === '' || ! str_starts_with($base, 'https://') || $request->isSecure()) {
            return null;
        }
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return null;
        }
        $path = ltrim($request->path(), '/');
        if ($request->is('api/*', 'api', 'm/*', 'up', 'salud', 'health') || $request->expectsJson() || $request->ajax()) {
            return null;
        }
        if (str_contains((string) $request->userAgent(), 'KamsysAgents') || str_contains((string) $request->userAgent(), 'okhttp') || $request->cookies->has('kn_app')) {
            return null;
        }
        if ($mode === 'tailscale' && ! IpUtils::checkIp((string) $request->ip(), self::TAILSCALE)) {
            return null;
        }
        $query = $request->getQueryString();

        return rtrim($base, '/').($path === '' ? '' : '/'.$path).($query ? '?'.$query : '');
    }
}
