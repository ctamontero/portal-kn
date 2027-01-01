<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Face\FaceAuth;
use App\Domain\Identity\Face\FaceException;
use App\Http\Controllers\Controller;
use App\Models\AccessLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** 2.49 · Entrar al portal con el rostro (cámara de la PC o del teléfono; requiere https). */
class FaceLoginController extends Controller
{
    public function __construct(private readonly FaceAuth $face)
    {
    }

    public function show(): View
    {
        return view('auth.face');
    }

    public function challenge(Request $request): JsonResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:190']]);
        $user = $this->find($data['username']);
        if ($why = $this->face->blocker($user)) {
            return response()->json(['message' => $why], 422);
        }

        return response()->json($this->face->challenge($user));
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:190'],
            'challenge' => ['required', 'string', 'size:40'],
            'frames' => ['required', 'array', 'min:1', 'max:3'], // 2.54 · modo rápido: 1 foto; con poses: 3
            'frames.*' => ['required', 'file', 'image', 'max:4096'],
        ]);
        $identifier = Str::lower(preg_replace('/\s+/u', '', $data['username']));
        $user = $this->find($identifier);
        if (! $user) {
            return response()->json(['message' => 'Este usuario no tiene el acceso facial activado. Entre con su contraseña.'], 422);
        }
        try {
            $this->face->verify($user, $data['challenge'], $request->file('frames'));
        } catch (FaceException $e) {
            if ($e->counts) {
                $this->log(AccessLog::FACE_FAILED, $user, $identifier.' (rostro) '.json_encode($e->detail), $request);
            }

            return response()->json(['message' => $e->getMessage(), 'locked' => (bool) $user->faceProfile?->fresh()?->isLocked()], 422);
        }
        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $this->log(AccessLog::FACE_LOGIN, $user, $identifier.' (rostro)', $request);

        return response()->json(['ok' => true, 'redirect' => redirect()->intended(route('dashboard'))->getTargetUrl()]);
    }

    private function find(string $username): ?User
    {
        $id = Str::lower(preg_replace('/\s+/u', '', $username));

        return User::where(str_contains($id, '@') ? 'email' : 'username', $id)->first();
    }

    private function log(string $event, User $user, string $identifier, Request $request): void
    {
        AccessLog::create(['user_id' => $user->id, 'event' => $event, 'identifier' => mb_substr($identifier, 0, 190),
            'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255)]);
    }
}
