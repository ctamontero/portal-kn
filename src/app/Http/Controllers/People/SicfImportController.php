<?php

namespace App\Http\Controllers\People;

use App\Domain\Identity\AccessControlException;
use App\Domain\People\SicfEmployeeImporter;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.56 · Importar empleados del SICF y crear sus usuarios. */
class SicfImportController extends Controller
{
    public function __construct(private readonly SicfEmployeeImporter $importer)
    {
    }

    public function index(Request $request): View
    {
        $dir = $this->importer->directory();
        $show = $request->query('ver', 'nuevos');
        $rows = collect($dir['rows']);
        $counts = ['nuevos' => $rows->whereIn('state', ['new', 'same_document'])->count(), 'todos' => $rows->count()];
        if ($show !== 'todos') {
            $rows = $rows->whereIn('state', ['new', 'same_document']);
        }
        $roles = Role::orderBy('name')->get(['slug', 'name'])
            ->reject(fn ($r) => $r->slug === User::SUPERUSER_ROLE && ! $request->user()->isSuperuser());

        return view('people.employees.sicf-import', ['dir' => $dir, 'rows' => $rows->values(), 'show' => $show, 'counts' => $counts,
            'roles' => $roles, 'canUsers' => $request->user()->hasPermission('users.manage'),
            'result' => session('sicf_import')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'pick' => ['required', 'array', 'min:1', 'max:200'], 'pick.*' => ['integer'],
            'user' => ['array'], 'username' => ['array'], 'username.*' => ['nullable', 'string', 'max:60'],
            'roles' => ['array'], 'roles.*' => ['nullable', 'string', 'max:60'],
        ], ['pick.required' => 'Marque al menos un empleado.']);
        $choices = [];
        foreach ($data['pick'] as $id) {
            $choices[(int) $id] = [
                'user' => (bool) ($data['user'][$id] ?? false),
                'username' => $data['username'][$id] ?? null,
                'roles' => array_filter([$data['roles'][$id] ?? null]),
            ];
        }
        try {
            $result = $this->importer->import($request->user(), $choices);
        } catch (AccessControlException $e) {
            return back()->withErrors(['sicf' => $e->getMessage()]);
        }

        // las contraseñas temporales se muestran una sola vez (sesión flash), nunca en la auditoría
        return redirect()->route('people.employees.sicf-import')->with('sicf_import', $result)
            ->with('status', "Fichas nuevas: {$result['employees']}. Enlazadas con una existente: {$result['linked']}. Usuarios creados: ".count($result['users']).'.');
    }
}
