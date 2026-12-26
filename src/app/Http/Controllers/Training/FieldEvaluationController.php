<?php

namespace App\Http\Controllers\Training;

use App\Domain\Training\FieldEvaluations;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Training\Course;
use App\Models\Training\FieldEvaluation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.48 · Plantilla y llenado de la evaluación práctica en campo; al cerrarla queda en la ficha del empleado. */
class FieldEvaluationController extends Controller
{
    public function create(Request $request, FieldEvaluations $svc): RedirectResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer', 'exists:employees,id'], 'course_id' => ['required', 'integer', 'exists:training_courses,id']]);
        $c = Course::findOrFail($data['course_id']);
        if (! ($c->definition['field_evaluation'] ?? null)) {
            return back()->withErrors(['course_id' => 'Ese curso no trae plantilla de evaluación en campo.']);
        }

        return redirect()->route('training.field.edit', $svc->create($request->user(), Employee::findOrFail($data['employee_id']), $c));
    }

    public function edit(FieldEvaluation $evaluation): View
    {
        return view('training.field', ['ev' => $evaluation->load('employee', 'course', 'evaluator'), 'blank' => false,
            'g' => FieldEvaluations::grade($evaluation->template, $evaluation->results ?? [])]);
    }

    public function save(Request $request, FieldEvaluation $evaluation, FieldEvaluations $svc): RedirectResponse
    {
        $request->validate(['held_on' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:5000'], 'place' => ['nullable', 'string', 'max:190'], 'order_ref' => ['nullable', 'string', 'max:60']]);
        try {
            $svc->save($request->user(), $evaluation, $request->all(), $request->input('accion') === 'cerrar');
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['evaluacion' => $e->getMessage()]);
        }

        return back()->with('status', $evaluation->fresh()->isFinal() ? 'Evaluación cerrada y guardada en la ficha del empleado.' : 'Borrador guardado.');
    }

    /** Plantilla en blanco para imprimir y llenar a mano en el sitio. */
    public function blank(Course $course): View
    {
        abort_unless($course->definition['field_evaluation'] ?? null, 404);
        $ev = new FieldEvaluation(['template' => $course->definition['field_evaluation'], 'results' => []]);
        $ev->setRelation('course', $course);

        return view('training.field', ['ev' => $ev, 'blank' => true, 'g' => null]);
    }
}
