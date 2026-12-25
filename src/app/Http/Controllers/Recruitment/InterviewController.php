<?php

namespace App\Http\Controllers\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Domain\Recruitment\Interviews;
use App\Domain\Recruitment\Profile;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Interview;
use App\Models\WorkProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.46 · Entrevista después de la evaluación y vínculo del candidato con su ficha de empleado. */
class InterviewController extends Controller
{
    public function __construct(private readonly Interviews $interviews)
    {
    }

    public function edit(Assessment $assessment): View
    {
        abort_unless($assessment->isFinished(), 404);
        $assessment->load(['candidate.employee', 'version.test']);
        $interview = Interview::firstOrNew(['assessment_id' => $assessment->id]);
        $guide = Interviews::guide($assessment);
        $d = $assessment->version->definition;
        $preview = Profile::compute($d, $assessment->result['style'] ?? null,
            array_filter(array_map(fn ($n) => $guide['style_indicators'][$n]['style'] ?? null, $interview->observed ?? [])));

        return view('recruitment.interview', [
            'a' => $assessment, 'i' => $interview, 'guide' => $guide, 'probes' => Interviews::probes($assessment), 'preview' => $preview, 'd' => $d,
            'suggested' => Interviews::suggested($assessment, $interview->score, $interview->ratings ?? [], $guide),
            'employees' => Employee::orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'code']),
        ]);
    }

    public function save(Request $request, Assessment $assessment): RedirectResponse
    {
        abort_unless($assessment->isFinished(), 404);
        $data = $request->validate([
            'held_at' => ['nullable', 'date'],
            'interviewers' => ['nullable', 'string', 'max:300'],
            'ratings' => ['array'], 'ratings.*' => ['nullable', 'integer', 'between:1,5'],
            'notes' => ['array'], 'notes.*' => ['nullable', 'string', 'max:3000'],
            'observed' => ['array'], 'observed.*' => ['integer', 'min:0'],
            'decision' => ['nullable', 'in:'.implode(',', array_keys(Interview::DECISIONS))],
            'decision_notes' => ['nullable', 'string', 'max:3000'],
            'references_checked' => ['nullable', 'boolean'],
        ]);
        $final = $request->input('accion') === 'cerrar';
        try {
            $this->interviews->save($request->user(), $assessment->load(['version', 'candidate']), $data, $final);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withInput()->withErrors(['entrevista' => $e->getMessage()]);
        }

        return $final
            ? redirect()->route('recruitment.show', $assessment)->with('status', 'Entrevista cerrada y perfil de estilo guardado.')
            : back()->with('status', 'Entrevista guardada (borrador).');
    }

    /** Al contratarlo: el candidato queda enlazado con su ficha, y su evaluación, entrevista y perfil pasan a ella. */
    public function link(Request $request, Assessment $assessment, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer', 'exists:employees,id']]);
        $candidate = $assessment->candidate;
        $candidate->update(['employee_id' => $data['employee_id']]);
        WorkProfile::where('candidate_id', $candidate->id)->update(['employee_id' => $data['employee_id']]);
        // 2.47 · si la ficha aún no tiene perfil de puesto, toma el de la prueba con que se seleccionó
        $positionId = $assessment->version->test->job_position_id;
        if ($positionId) {
            Employee::whereKey($data['employee_id'])->whereNull('job_position_id')->update(['job_position_id' => $positionId]);
        }
        $audit->record('recruitment.candidate_linked', $request->user(), $candidate, null, ['employee' => (int) $data['employee_id']]);

        return back()->with('status', 'Candidato enlazado con la ficha del empleado.');
    }
}
