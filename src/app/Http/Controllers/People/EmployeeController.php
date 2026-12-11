<?php

namespace App\Http\Controllers\People;

use App\Domain\Identity\AccessControlException;
use App\Domain\People\EmployeeService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $employees)
    {
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('estado', 'active');
        $personal = $request->user()->hasPermission('employees.view_personal');
        $digits = Employee::normalizeDocument($q);

        $list = Employee::with('user')
            ->when($status !== 'todos', fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q, $personal, $digits) {
                $w->where('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")->orWhere('position_title', 'like', "%{$q}%")
                    ->orWhere('department', 'like', "%{$q}%");
                if ($personal && $digits) {
                    $w->orWhere('document_number', 'like', "%{$digits}%");
                }
            }))
            ->orderBy('first_name')->orderBy('last_name')->paginate(25)->withQueryString();

        return view('people.employees.index', [
            'employees' => $list, 'q' => $q, 'status' => $status, 'personal' => $personal,
            'counts' => Employee::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function create(): View
    {
        return view('people.employees.create', ['employee' => new Employee(['document_type' => 'cedula']), 'options' => $this->options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        try {
            $employee = $this->employees->create($request->user(), $data);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['access' => $e->getMessage()]);
        }

        // 2.32 · se enlaza con el SICF en el momento para tomar su código de empleado
        $r = app(\App\Domain\People\SicfEmployeeLinker::class)->linkNow($employee);
        $employee->refresh();

        return redirect()->route('people.employees.show', $employee)->with($r['linked'] ? 'status' : 'warning', $r['linked']
            ? "Empleado registrado con el código {$employee->code} del SICF."
            : "Empleado registrado con el código provisional {$employee->code}: tomará el código del SICF al enlazarse. {$r['message']}");
    }

    public function show(Request $request, Employee $employee): View
    {
        $employee->load('user.roles');
        $canLink = $request->user()->hasPermission('employees.manage') && $request->user()->hasPermission('users.manage');

        return view('people.employees.show', [
            'employee' => $employee,
            'options' => $this->options(),
            'personal' => $request->user()->hasPermission('employees.view_personal'),
            'linkableUsers' => $canLink
                ? User::whereNull('employee_id')->orWhere('employee_id', $employee->id)->orderBy('username')->get(['id', 'username', 'name'])
                : collect(),
            'canLink' => $canLink,
            'locations' => \App\Domain\Tracking\LocationTracker::canSee($request->user(), $employee)   // 2.35 · la de un superusuario, solo otro superusuario
                ? \App\Models\EmployeeLocation::with('order')->where('employee_id', $employee->id)
                    ->where('recorded_at', '>=', now()->subDays(7))->orderByDesc('recorded_at')->limit(150)->get()
                : null,
        ]);
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $data = $this->validated($request, $employee);

        return $this->attempt(fn () => $this->employees->update($request->user(), $employee, $data), $employee, 'Ficha actualizada.');
    }

    /** 2.11 · Enlazar ya con el SICF por la cédula (además del enlace automático diario). */
    public function linkSicf(\App\Domain\People\SicfEmployeeLinker $linker): RedirectResponse
    {
        $r = $linker->linkAll();

        return back()->with($r['status'] === 'ok' ? 'status' : 'warning', $r['message']);
    }

    /** 2.28.2 · Enlazar ya esta ficha, diciendo por qué no se pudo si es el caso. */
    public function linkSicfOne(Employee $employee, \App\Domain\People\SicfEmployeeLinker $linker): RedirectResponse
    {
        $r = $linker->linkNow($employee);

        return back()->with($r['linked'] ? 'status' : 'warning', $r['message']);
    }

    /** 2.33 · Borrar el PIN de ponche olvidado. */
    public function clearPin(Request $request, Employee $employee, \App\Domain\Attendance\AttendanceService $attendance): RedirectResponse
    {
        $attendance->clearPin($request->user(), $employee);

        return back()->with('status', 'PIN borrado. El empleado debe crear uno nuevo en su app.');
    }

    public function status(Request $request, Employee $employee): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Employee::STATUSES))],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'termination_date' => ['nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->employees->changeStatus($request->user(), $employee, $data['status'], $data['reason'], $data['termination_date'] ?? null),
            $employee, 'Estado actualizado.');
    }

    public function linkUser(Request $request, Employee $employee): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['nullable', 'integer', 'exists:users,id']]);
        $user = isset($data['user_id']) ? User::find($data['user_id']) : null;

        return $this->attempt(fn () => $this->employees->linkUser($request->user(), $employee, $user), $employee,
            $user ? "Usuario {$user->username} enlazado." : 'Usuario desenlazado.');
    }

    /* ---------------------------------------------------------------- */

    private function validated(Request $request, ?Employee $employee): array
    {
        $personal = $request->user()->hasPermission('employees.view_personal');
        if ($personal && $request->has('document_number')) {
            $request->merge(['document_number' => Employee::normalizeDocument($request->input('document_number'))]);
        }
        $rules = [
            'code' => ['nullable', 'string', 'max:30', Rule::unique('employees', 'code')->ignore($employee?->id)],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'position_title' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:120'],
            'hire_date' => ['nullable', 'date'],
        ];
        if ($personal) {
            $rules += [
                'document_type' => ['required', Rule::in(array_keys(Employee::DOCUMENT_TYPES))],
                'document_number' => ['nullable', 'string', 'max:30', Rule::unique('employees', 'document_number')->ignore($employee?->id),
                    Rule::when($request->input('document_type') === 'cedula', ['regex:/^\d{11}$/'])],
                'phone' => ['nullable', 'string', 'max:30'],
                'email' => ['nullable', 'email', 'max:190'],
                'address' => ['nullable', 'string', 'max:500'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ];
        }

        return $request->validate($rules, [
            'document_number.regex' => 'La cédula debe tener 11 dígitos.',
            'document_number.unique' => 'Ya existe un empleado con ese documento.',
        ]);
    }

    private function options(): array
    {
        return [
            'departments' => Employee::whereNotNull('department')->distinct()->orderBy('department')->pluck('department'),
            'positions' => Employee::whereNotNull('position_title')->distinct()->orderBy('position_title')->pluck('position_title'),
        ];
    }

    private function attempt(callable $action, Employee $employee, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['access' => $e->getMessage()]);
        }

        return redirect()->route('people.employees.show', $employee)->with('status', $message);
    }
}
