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
    public const PAGES = [
        'ftth.register' => ['ftth.register', ['superuser']],      // app 1.11 · 2.53: solo superusuarios
        'ftth.docs' => ['ftth.dashboard', ['superuser']],         // app 1.11
        'ftth.dashboard' => ['ftth.dashboard', ['superuser']],
        'ftth.map' => ['ftth.map', ['ftth.view']],
        'ftth.surveys' => ['ftth.surveys.index', ['ftth.view', 'ftth.survey']],
        'ftth.mapeo' => ['ftth.surveys.mapeo', ['ftth.survey']],
    ];

    private static function allowed(User $user, array $page): bool
    {
        foreach ($page[1] as $perm) {
            if ($perm === 'superuser' ? $user->isSuperuser() : $user->hasPermission($perm)) {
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
        // 2.31 · el Mapa FTTH puede abrir en un punto con las NAP cercanas (botón «Ubicación» del lanzador Kamsys MDM)
        $extra = [];
        if ($to === 'ftth.map' && $request->filled(['lat', 'lng'])) {
            $p = $request->validate(['lat' => ['numeric', 'between:-90,90'], 'lng' => ['numeric', 'between:-180,180'], 'radio' => ['nullable', 'integer', 'between:50,1000']]);
            $extra = ['cerca' => round((float) $p['lat'], 6).','.round((float) $p['lng'], 6), 'radio' => (int) ($p['radio'] ?? 300)];
        }
        $nonce = Str::random(40);
        Cache::put('web-login:'.$nonce, $user->id, now()->addMinutes(2));
        $audit->record('mobile.web_link', $user, $user, null, ['to' => $to] + $extra);

        return response()->json(['url' => URL::temporarySignedRoute('mobile.web-login', now()->addMinutes(2), ['n' => $nonce, 'to' => $to] + $extra)]);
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

        // 2.28 · marca del teléfono: el portal no lo desvía a https (la sesión de la app vive en la dirección que ella usa)
        $params = $page[0] === 'ftth.map' && $request->query('cerca') ? ['cerca' => (string) $request->query('cerca'), 'radio' => $request->integer('radio') ?: 300] : [];

        return redirect()->route($page[0], $params)->withCookie(cookie('kn_app', '1', 60 * 24 * 365, null, null, false, true));
    }
}
