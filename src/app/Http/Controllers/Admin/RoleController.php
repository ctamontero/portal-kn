<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RoleController extends Controller
{
    public function index(): View
    {
        return view('admin.roles.index', [
            'roles' => Role::withCount(['users', 'permissions'])->orderBy('name')->get(),
            'permissionTotal' => Permission::count(),
        ]);
    }

    public function edit(Role $role): View
    {
        return view('admin.roles.edit', [
            'role' => $role->load('permissions'),
            'permissions' => Permission::orderBy('module')->orderBy('slug')->get()->groupBy('module'),
        ]);
    }

    public function update(Request $request, Role $role, AccessControlService $access): RedirectResponse
    {
        $data = $request->validate([
            'permissions' => ['array'],
            'permissions.*' => ['string', 'exists:permissions,slug'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        try {
            $access->syncRolePermissions($request->user(), $role, $data['permissions'] ?? [], $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['access' => $e->getMessage()]);
        }

        return redirect()->route('admin.roles.edit', $role)->with('status', 'Permisos del rol actualizados.');
    }
}
