<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra la sesión de un usuario desactivado y obliga a cambiar la
 * contraseña temporal antes de usar el portal.
 */
class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['username' => 'Su usuario está desactivado.']);
        }
        // 2.51 · salida automática (u otro cierre forzado): la sesión iniciada antes del aviso se cierra y se muestra el mensaje
        if ($user && $user->logout_notice_at && (int) $request->session()->get('kn_login_at', 0) < $user->logout_notice_at->getTimestamp()) {
            $notice = (string) $user->logout_notice;
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) {
                return response()->json(['message' => $notice, 'code' => 'logged_out'], 401);
            }

            return redirect()->route('login')->with('warning', $notice);
        }
        if ($user && $user->must_change_password && ! $request->routeIs('password.change', 'password.update', 'logout')) {
            return redirect()->route('password.change');
        }

        return $next($request);
    }
}
