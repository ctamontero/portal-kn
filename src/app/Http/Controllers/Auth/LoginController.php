<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AccessLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    private const MAX_ATTEMPTS = 5;
    private const DECAY_SECONDS = 300;

    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $identifier = Str::lower(preg_replace('/\s+/u', '', $data['username']));
        $key = 'login:'.sha1($identifier.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $this->log(AccessLog::LOCKED, null, $identifier, $request);
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages(['username' => "Demasiados intentos. Espere {$minutes} minuto(s)."]);
        }

        $field = str_contains($identifier, '@') ? 'email' : 'username';
        $user = User::where($field, $identifier)->first();

        if ($user && ! $user->is_active) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $this->log(AccessLog::INACTIVE, $user, $identifier, $request);
            throw ValidationException::withMessages(['username' => 'Usuario o contraseña incorrectos.']);
        }

        if (! Auth::attempt([$field => $identifier, 'password' => $data['password'], 'is_active' => true])) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $this->log(AccessLog::FAILED, $user, $identifier, $request);
            throw ValidationException::withMessages(['username' => 'Usuario o contraseña incorrectos.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $user = Auth::user();
        $user->forceFill(['last_login_at' => now()])->save();
        \App\Domain\Identity\Face\FaceAuth::passwordLogin($user);   // 2.49 · habilita el acceso facial por 30 días
        $this->log(AccessLog::LOGIN, $user, $identifier, $request);

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($user) {
            $this->log(AccessLog::LOGOUT, $user, $user->username, $request);
        }

        return redirect()->route('login');
    }

    private function log(string $event, ?User $user, string $identifier, Request $request): void
    {
        AccessLog::create([
            'user_id' => $user?->id,
            'event' => $event,
            'identifier' => mb_substr($identifier, 0, 190),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);
    }
}
