<?php

namespace App\Http\Controllers\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\Recruitment\Profile;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\WorkProfile;
use App\Models\WorkProfileNote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** 2.46 · Ficha del empleado → perfil de estilo de trabajo: verificación (p. ej. a los 90 días) y notas de seguimiento. */
class WorkProfileController extends Controller
{
    public function verify(Request $request, Employee $employee, WorkProfile $profile, AuditLogger $audit): RedirectResponse
    {
        abort_unless($profile->employee_id === $employee->id, 404);
        $data = $request->validate(['verification' => ['required', 'in:confirmed,adjusted'], 'verified_style' => ['nullable', 'in:'.implode(',', Profile::STYLES)],
            'verification_notes' => ['required', 'string', 'max:3000']], ['verification_notes.required' => 'Anote en qué se basa la verificación.']);
        if ($data['verification'] === 'adjusted' && empty($data['verified_style'])) {
            return back()->withErrors(['verified_style' => 'Indique el estilo que se observa en el trabajo.']);
        }
        $profile->update(['verification' => $data['verification'], 'verified_style' => $data['verification'] === 'confirmed' ? $profile->primary_style : $data['verified_style'],
            'verification_notes' => $data['verification_notes'], 'verified_by' => $request->user()->id, 'verified_at' => now()]);
        $audit->record('people.work_profile_verified', $request->user(), $employee, null, ['profile' => $profile->id, 'result' => $data['verification'], 'style' => $profile->verified_style]);

        return back()->with('status', 'Perfil verificado.');
    }

    public function note(Request $request, Employee $employee, WorkProfile $profile, AuditLogger $audit): RedirectResponse
    {
        abort_unless($profile->employee_id === $employee->id, 404);
        $data = $request->validate(['body' => ['required', 'string', 'max:3000'], 'observed_style' => ['nullable', 'in:'.implode(',', Profile::STYLES)]]);
        WorkProfileNote::create(['work_profile_id' => $profile->id, 'body' => trim($data['body']), 'observed_style' => $data['observed_style'] ?? null,
            'user_id' => $request->user()->id, 'created_at' => now()]);
        $audit->record('people.work_profile_note', $request->user(), $employee, null, ['profile' => $profile->id]);

        return back()->with('status', 'Seguimiento anotado.');
    }
}
