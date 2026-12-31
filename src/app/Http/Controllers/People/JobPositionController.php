<?php

namespace App\Http\Controllers\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\People\JobPositions;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Recruitment\Test;
use App\Models\WorkProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.47 · Perfiles de puesto: lista, ficha imprimible, carga desde archivo, y enlace con empleados y pruebas de selección. */
class JobPositionController extends Controller
{
    public function index(): View
    {
        $positions = JobPosition::with('reportsTo')->withCount(['employees', 'tests'])->orderBy('sort')->orderBy('name')->get();

        return view('people.positions.index', ['positions' => $positions]);
    }

    public function show(Request $request, JobPosition $position): View
    {
        return $this->render($request, $position, true);
    }

    /** «Mi puesto»: cada persona ve el perfil de su propio puesto, sin la lista de empleados. */
    public function mine(Request $request): View
    {
        $position = $request->user()->employee?->jobPosition;
        abort_unless($position, 404);

        return $this->render($request, $position, false);
    }

    private function render(Request $request, JobPosition $position, bool $full): View
    {
        $position->load(['reportsTo', 'reports', 'tests']);
        $me = $request->user();
        $employees = collect();
        if ($full && $me->hasPermission('employees.view')) {
            $employees = $position->employees()->where('status', '!=', 'terminated')->orderBy('first_name')->get();
            if ($me->hasPermission('employees.work_profile')) {
                $latest = WorkProfile::whereIn('employee_id', $employees->pluck('id'))->orderByDesc('id')->get()->unique('employee_id')->keyBy('employee_id');
                $employees->each(function ($e) use ($latest, $position) {
                    $p = $latest[$e->id] ?? null;
                    $e->setAttribute('kn_profile', $p);
                    $e->setAttribute('kn_fit', $p ? JobPositions::fit($position->idealStyle(), $p->scores) : null);
                });
            }
        }

        $rec = $full ? ($position->definition['recruitment'] ?? null) : null;   // «Mi puesto» no muestra el reclutamiento

        return view('people.positions.show', ['position' => $position, 'p' => $position->definition, 'employees' => $employees, 'full' => $full,
            'rec' => $rec, 'internal' => $me->hasPermission('positions.manage') || $me->hasPermission('recruitment.manage'),
            'pending' => JobPositions::placeholders($rec)]);
    }

    /** 2.50 · Anuncio de la vacante, listo para imprimir o copiar (solo lo publicable, nunca las notas internas). */
    public function ad(JobPosition $position): View
    {
        $rec = $position->definition['recruitment'] ?? null;
        abort_unless($rec, 404);

        return view('people.positions.ad', ['position' => $position, 'rec' => $rec, 'pending' => JobPositions::placeholders($rec)]);
    }

    public function loadRecruitment(Request $request, JobPosition $position, JobPositions $positions): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $d = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        if (! is_array($d) || (isset($d['format']) && $d['format'] !== 'kn-job-recruitment')) {
            return back()->withErrors(['recruitment' => 'El archivo no es un perfil de reclutamiento («kn-job-recruitment»).']);
        }
        if (isset($d['position']) && strtoupper((string) $d['position']) !== $position->code && ! $request->boolean('other_code')) {
            return back()->withErrors(['recruitment' => "El archivo es para el puesto {$d['position']} y este es {$position->code}. Márquelo si de todos modos quiere cargarlo aquí."]);
        }
        try {
            $positions->setRecruitment($request->user(), $position, $d);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['recruitment' => $e->getMessage()]);
        }
        $pending = JobPositions::placeholders($position->fresh()->definition['recruitment']);

        return back()->with('status', 'Perfil de reclutamiento cargado.'.($pending ? ' Falta completar antes de publicar: '.implode(', ', $pending).'.' : ''));
    }

    public function removeRecruitment(Request $request, JobPosition $position, JobPositions $positions): RedirectResponse
    {
        $positions->setRecruitment($request->user(), $position, null);

        return back()->with('status', 'Se quitó el perfil de reclutamiento del puesto.');
    }

    /** El perfil cargado, para corregirlo y volver a cargarlo. */
    public function downloadRecruitment(JobPosition $position)
    {
        $rec = $position->definition['recruitment'] ?? null;
        abort_unless($rec, 404);

        return response()->streamDownload(fn () => print (json_encode(['format' => 'kn-job-recruitment', 'position' => $position->code, 'recruitment' => $rec],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 'reclutamiento-'.strtolower($position->code).'.json', ['Content-Type' => 'application/json']);
    }

    public function import(Request $request, JobPositions $positions): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $d = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        // 2.50 · un perfil de reclutamiento también se puede cargar aquí: va al puesto que indica «position»
        if (is_array($d) && ($d['format'] ?? null) === 'kn-job-recruitment') {
            $code = strtoupper(trim((string) ($d['position'] ?? '')));
            $position = $code !== '' ? JobPosition::where('code', $code)->first() : null;
            if (! $position) {
                return back()->withErrors(['file' => $code === ''
                    ? 'Es un perfil de reclutamiento sin código de puesto: ábralo desde el puesto (Perfiles de puesto → puesto → Perfil de reclutamiento).'
                    : "Es un perfil de reclutamiento para el puesto $code, que no existe. Cárguelo desde el puesto que corresponda."]);
            }
            try {
                $positions->setRecruitment($request->user(), $position, $d);
            } catch (\InvalidArgumentException $e) {
                return back()->withErrors(['file' => $e->getMessage()]);
            }
            $pending = JobPositions::placeholders($position->fresh()->definition['recruitment']);

            return redirect()->route('people.positions.show', $position)->withFragment('reclutamiento')
                ->with('status', "Perfil de reclutamiento cargado en {$position->name}.".($pending ? ' Falta completar antes de publicar: '.implode(', ', $pending).'.' : ''));
        }
        try {
            $r = $positions->import($request->user(), is_array($d) ? $d : []);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return back()->with('status', "Perfiles cargados: {$r['created']} nuevos y {$r['updated']} actualizados; {$r['tests']} pruebas de selección enlazadas.");
    }

    public function toggle(Request $request, JobPosition $position, AuditLogger $audit): RedirectResponse
    {
        $position->update(['is_active' => ! $position->is_active]);
        $audit->record('positions.toggled', $request->user(), $position, null, ['active' => $position->is_active]);

        return back()->with('status', $position->is_active ? 'Perfil activo.' : 'Perfil desactivado: ya no se ofrece al asignar puestos.');
    }

    public function assign(Request $request, Employee $employee, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['job_position_id' => ['nullable', 'integer', 'exists:job_positions,id']]);
        $before = $employee->job_position_id;
        $position = isset($data['job_position_id']) ? JobPosition::find($data['job_position_id']) : null;
        $employee->update(['job_position_id' => $position?->id] + ($position && blank($employee->position_title) ? ['position_title' => $position->name] : []));
        $audit->record('people.position_assigned', $request->user(), $employee, ['job_position_id' => $before], ['job_position_id' => $position?->id, 'code' => $position?->code]);

        return back()->with('status', $position ? 'Puesto asignado: '.$position->name.'.' : 'Se quitó el perfil de puesto.');
    }

    public function linkTest(Request $request, Test $test, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['job_position_id' => ['nullable', 'integer', 'exists:job_positions,id']]);
        $test->update(['job_position_id' => $data['job_position_id'] ?? null]);
        $audit->record('recruitment.test_position', $request->user(), $test, null, ['job_position_id' => $test->job_position_id]);

        return back()->with('status', 'Puesto de la prueba actualizado.');
    }
}
