<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\RootPurge;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.56 · Superusuario: eliminar un usuario desde la raíz (cuenta + ficha + todo lo suyo), con doble confirmación. */
class UserPurgeController extends Controller
{
    public function __construct(private readonly RootPurge $purge)
    {
    }

    public function show(Request $request, User $user): View
    {
        $withEmployee = $request->boolean('ficha', true) && $user->employee_id;

        return view('admin.users.purge', ['user' => $user, 'withEmployee' => (bool) $withEmployee,
            'employee' => $user->employee_id ? \App\Models\Employee::find($user->employee_id) : null,
            'preview' => $this->purge->preview($user, (bool) $withEmployee)]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'confirm_username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'understood' => ['accepted'],
        ], ['understood.accepted' => 'Marque que entiende que no se puede deshacer.'],
            ['confirm_username' => 'nombre de usuario', 'password' => 'su contraseña', 'reason' => 'motivo']);
        $name = $user->deleted_username ?? $user->username;
        try {
            $r = $this->purge->purge($request->user(), $user, $request->boolean('with_employee') && $user->employee_id,
                $data['confirm_username'], $data['password'], $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['purge' => $e->getMessage()])->withInput($request->except('password'));
        }

        return redirect()->route('admin.users.index')->with('status',
            "«{$name}» eliminado desde la raíz: {$r['deleted']} registro(s) y {$r['files_deleted']} archivo(s) borrados; {$r['kept']} registro(s) de la empresa quedaron sin su nombre.");
    }
}
