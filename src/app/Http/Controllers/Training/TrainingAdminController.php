<?php

namespace App\Http\Controllers\Training;

use App\Domain\Audit\AuditLogger;
use App\Domain\Training\Courses;
use App\Domain\Training\Progress;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Training\Course;
use App\Models\Training\Enrollment;
use App\Models\Training\FieldEvaluation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.48 · Gestión de la inducción: cargar cursos, asignarlos y seguir el avance y las evaluaciones en campo. */
class TrainingAdminController extends Controller
{
    public function index(Request $request): View
    {
        $courses = Course::with('position')->withCount('enrollments')->orderByDesc('is_active')->orderBy('sort')->orderBy('code')->orderByDesc('id')->get();
        $q = Enrollment::with(['course', 'employee'])->latest('updated_at');
        if ($s = $request->query('estado')) {
            $q->where('status', $s);
        }
        if ($cid = $request->query('curso')) {
            $q->where('course_id', (int) $cid);
        }

        return view('training.admin', ['courses' => $courses, 'enrollments' => $q->limit(300)->get(),
            'employees' => Employee::where('status', '!=', 'terminated')->orderBy('first_name')->get(['id', 'code', 'first_name', 'last_name', 'job_position_id']),
            'evaluations' => FieldEvaluation::with(['employee', 'course', 'evaluator'])->latest('id')->limit(50)->get(),
            'canManage' => $request->user()->hasPermission('training.manage')]);
    }

    public function import(Request $request, Courses $courses): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:409600']]);
        try {
            $c = $courses->import($request->user(), $request->file('file')->getRealPath());
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return back()->with('status', "Curso cargado: {$c->title} (versión {$c->version}, ".count($c->lessons()).' lecciones).');
    }

    public function toggle(Request $request, Course $course, AuditLogger $audit): RedirectResponse
    {
        $course->update(['is_active' => ! $course->is_active]);
        $audit->record('training.course_toggled', $request->user(), $course, null, ['active' => $course->is_active]);

        return back()->with('status', $course->is_active ? 'Curso activo.' : 'Curso desactivado: no se asigna a nadie nuevo; quien lo tiene lo termina.');
    }

    public function assign(Request $request, Progress $progress): RedirectResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer', 'exists:employees,id'], 'course_id' => ['nullable', 'integer', 'exists:training_courses,id']]);
        $emp = Employee::findOrFail($data['employee_id']);
        if (! empty($data['course_id'])) {
            $c = Course::findOrFail($data['course_id']);
            abort_unless($c->is_active, 422, 'El curso está desactivado.');
            $progress->assign($request->user(), $emp, $c);
            $n = 1;
        } else {
            $n = count($progress->assignForPosition($request->user(), $emp));
        }

        return back()->with('status', $n ? "Inducción asignada a {$emp->fullName()} ($n ".($n === 1 ? 'curso' : 'cursos').').' : 'No hay cursos activos para su puesto.');
    }
}
