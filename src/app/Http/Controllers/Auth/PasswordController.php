<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class PasswordController extends Controller
{
    public function edit(Request $request): View
    {
        return view('auth.change-password', ['forced' => $request->user()->must_change_password]);
    }

    public function update(Request $request, AccessControlService $access): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(10)->mixedCase()->numbers()],
        ]);
        try {
            $access->changeOwnPassword($request->user(), $data['current_password'], $data['password']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['current_password' => $e->getMessage()]);
        }
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('status', 'Contraseña actualizada.');
    }
}
