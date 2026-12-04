<?php

namespace App\Http\Controllers\Mobile;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * 2.25 · Desde la app se abren páginas del portal (registrar en la red, documentación) sin volver a escribir la contraseña:
 * la app pide un enlace firmado que vale 2 minutos y una sola vez, y abre con él una sesión web del mismo usuario.
 */
class MobileWebLoginController extends Controller
{
    /** Destino → [ruta, permiso]. */
    public const PAGES = ['ftth.register' => ['ftth.register', ['ftth.manage', 'ftth.register']], 'ftth.docs' => ['ftth.dashboard', ['ftth.view']]];

    private static function allowed(User $user, array $page): bool
    {
        foreach ($page[1] as $perm) {
            if ($user->hasPermission($perm)) {
                return true;
            }
        }

        return false;
    }

    public function link(Request $request, AuditLogger $audit): JsonResponse
    {
        $to = (string) $request->input('to', 'ftth.register');
        $page = self::PAGES[$to] ?? null;
        $user = $request->user();
        if (! $page || ! self::allowed($user, $page)) {
            return response()->json(['message' => 'No tiene acceso a esa parte del portal.'], 403);
        }
        $nonce = Str::random(40);
        Cache::put('web-login:'.$nonce, $user->id, now()->addMinutes(2));
        $audit->record('mobile.web_link', $user, $user, null, ['to' => $to]);

        return response()->json(['url' => URL::temporarySignedRoute('mobile.web-login', now()->addMinutes(2), ['n' => $nonce, 'to' => $to])]);
    }

    public function enter(Request $request): RedirectResponse
    {
        $page = self::PAGES[(string) $request->query('to')] ?? null;
        $id = Cache::pull('web-login:'.$request->query('n'));
        $user = $id ? User::find($id) : null;
        abort_unless($page && $user && $user->is_active && ! $user->must_change_password && self::allowed($user, $page), 403,
            'El enlace venció o ya se usó: vuelva a abrirlo desde la app.');
        if (Auth::id() !== $user->id) {
            Auth::login($user);
            $request->session()->regenerate();
        }
        $request->session()->put('kamsys_app', true);

        return redirect()->route($page[0]);
    }
}
