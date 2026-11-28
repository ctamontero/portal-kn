<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserController extends Controller
{
    public function __construct(private readonly AccessControlService $access)
    {
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $deleted = $request->boolean('eliminados') && $request->user()->isSuperuser();
        $users = User::with('roles')->when($deleted, fn ($w) => $w->whereNotNull('deleted_at'), fn ($w) => $w->whereNull('deleted_at'))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('username', 'like', "%{$q}%")
                ->orWhere('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->orderByDesc('is_active')->orderBy('name')->paginate(25)->withQueryString();

        return view('admin.users.index', compact('users', 'q', 'deleted'));
    }

    public function create(): View
    {
        return view('admin.users.create', ['roles' => Role::orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9._-]+$/i', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:190'],
            'display_name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')],
            'roles' => ['array'],
            'roles.*' => ['string', 'exists:roles,slug'],
        ]);
        try {
            [$user, $temporary] = $this->access->createUser($request->user(), $data, $data['roles'] ?? []);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['roles' => $e->getMessage()]);
        }

        return redirect()->route('admin.users.edit', $user)
            ->with('temporary_password', $temporary)
            ->with('status', 'Usuario creado. Entréguele la contraseña temporal; se le pedirá cambiarla al entrar.');
    }

    public function edit(User $user): View
    {
        $user->load(['roles', 'permissionOverrides.permission']);

        return view('admin.users.edit', [
            'user' => $user,
            'roles' => Role::with('permissions')->orderBy('name')->get(),
            'permissions' => Permission::orderBy('module')->orderBy('slug')->get()->groupBy('module'),
            'effective' => $user->effectivePermissions(),
            // 2.14 · para el superusuario: fichas libres (o la suya) y si eliminarlo lo borra o lo retira
            'employees' => auth()->user()->isSuperuser() ? \App\Models\Employee::orderBy('first_name')->orderBy('last_name')->get()
                ->filter(fn ($e) => ! $e->user || $e->user->is($user)) : collect(),
            'history' => auth()->user()->isSuperuser() && ! $user->isDeleted() ? $this->access->historyCount($user) : null,
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'display_name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        return $this->attempt(fn () => $this->access->updateProfile($request->user(), $user, $data), $user, 'Datos actualizados.');
    }

    /** 2.14 · Superusuario: todos los datos de la cuenta, incluido el nombre de usuario y la ficha enlazada. */
    public function account(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/i'],
            'name' => ['required', 'string', 'max:190'],
            'display_name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'must_change_password' => ['nullable', 'boolean'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
        ], [], ['username' => 'nombre de usuario']);

        return $this->attempt(fn () => $this->access->updateAccount($request->user(), $user, $data), $user, 'Cuenta actualizada.');
    }

    /** 2.14 · Superusuario: poner una contraseña concreta. */
    public function setPassword(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::min(10)->mixedCase()->numbers()],
            'must_change_password' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [], ['password' => 'contraseña', 'reason' => 'motivo']);

        return $this->attempt(fn () => $this->access->setPassword($request->user(), $user, $data['password'], $request->boolean('must_change_password'), $data['reason']),
            $user, 'Contraseña establecida.');
    }

    /** 2.14 · Superusuario: eliminar (se borra si no tiene historial; si lo tiene, queda retirado). */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500'], 'confirm' => ['required', Rule::in([$user->username])]],
            ['confirm.in' => 'Escriba exactamente el nombre de usuario para confirmar.'], ['reason' => 'motivo', 'confirm' => 'confirmación']);
        try {
            $result = $this->access->deleteUser($request->user(), $user, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['access' => $e->getMessage()]);
        }

        return redirect()->route('admin.users.index')->with('status', $result === 'deleted'
            ? "Usuario {$data['confirm']} borrado (no tenía historial)."
            : "Usuario {$data['confirm']} eliminado: ya no tiene acceso y su nombre de usuario quedó libre; su historial se conserva.");
    }

    public function roles(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['roles' => ['array'], 'roles.*' => ['string', 'exists:roles,slug']]);

        return $this->attempt(fn () => $this->access->syncRoles($request->user(), $user, $data['roles'] ?? []), $user, 'Roles actualizados.');
    }

    public function override(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'permission' => ['required', 'string', 'exists:permissions,slug'],
            'effect' => ['nullable', Rule::in(['allow', 'deny'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return $this->attempt(fn () => $this->access->setOverride($request->user(), $user, $data['permission'], $data['effect'] ?? null, $data['reason']), $user, 'Excepción actualizada.');
    }

    public function status(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->attempt(fn () => $this->access->setActive($request->user(), $user, (bool) $data['active'], $data['reason']), $user, $data['active'] ? 'Usuario activado.' : 'Usuario desactivado.');
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $temporary = $this->access->resetPassword($request->user(), $user, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['access' => $e->getMessage()]);
        }

        return redirect()->route('admin.users.edit', $user)->with('temporary_password', $temporary)->with('status', 'Contraseña restablecida.');
    }

    private function attempt(callable $action, User $user, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['access' => $e->getMessage()]);
        }

        return redirect()->route('admin.users.edit', $user)->with('status', $message);
    }
}
