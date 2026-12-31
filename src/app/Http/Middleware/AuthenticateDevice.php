<?php

namespace App\Http\Middleware;

use App\Models\DeviceToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de la app: «Authorization: Bearer kn_…». El usuario debe seguir activo y poder usar la app
 * (2.13: superusuario o ficha enlazada; antes exigía orders.own).
 * Revocar el teléfono en el portal o desactivar al usuario corta el acceso al instante.
 */
class AuthenticateDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        $plain = (string) $request->bearerToken();
        $device = $plain !== '' ? DeviceToken::findActive($plain) : null;
        $user = $device?->user;
        if (! $device || ! $user || ! $user->canUseApp()) {
            // 2.51 · teléfono cerrado por la salida automática: se le muestra el aviso
            $revoked = ! $device && $plain !== '' ? DeviceToken::with('user')->where('token_hash', hash('sha256', $plain))->where('revoke_reason', 'auto_checkout')->first() : null;
            if ($revoked) {
                return response()->json(['message' => $revoked->user?->logout_notice ?: \App\Domain\Attendance\AutoCheckout::MESSAGE, 'code' => 'auto_checkout'], 401);
            }

            return response()->json(['message' => 'Sesión no válida. Inicie sesión de nuevo.'], 401);
        }
        if ($device->last_used_at === null || $device->last_used_at->lt(now()->subMinute()) || $device->last_ip !== $request->ip()) {
            $device->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
        }
        Auth::setUser($user);
        $request->attributes->set('device', $device);
        // 2.36 · flota en uso (etiqueta del teléfono en Kamsys MDM)
        if ($request->hasHeader('X-KN-Fleet')) {
            app(\App\Domain\Tracking\FleetTracker::class)->fromRequest($user, $device, $request->header('X-KN-Fleet'));
        }
        // 2.23 · con contraseña temporal solo se permite cambiarla (y ver el perfil o cerrar sesión)
        if ($user->must_change_password && ! $request->routeIs('mobile.password', 'mobile.me', 'mobile.logout', 'mobile.push-token')) {
            return response()->json(['message' => 'Debe cambiar su contraseña temporal antes de continuar (Mi cuenta → Cambiar contraseña).',
                'code' => 'password_change_required'], 403);
        }

        return $next($request);
    }
}
