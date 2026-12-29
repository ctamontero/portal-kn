<?php

namespace App\Http\Controllers\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\Face\FaceAuth;
use App\Domain\Identity\Face\FaceException;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\FaceProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 2.49 · Registro del rostro del empleado (en su ficha), con consentimiento firmado. */
class FaceProfileController extends Controller
{
    public function __construct(private readonly FaceAuth $face, private readonly AuditLogger $audit)
    {
    }

    public function enroll(Request $request, Employee $employee): RedirectResponse
    {
        $data = $request->validate([
            'photos' => ['required', 'array', 'min:3', 'max:6'],
            'photos.*' => ['required', 'file', 'image', 'max:6144'],
            'consent' => ['nullable', 'boolean'],
        ]);
        $user = $employee->user;
        abort_unless($user, 422, 'La ficha no tiene usuario del portal enlazado.');
        try {
            $this->face->enroll($user, $request->file('photos'), $request->user(), (bool) ($data['consent'] ?? false));
        } catch (FaceException $e) {
            return back()->withErrors(['face' => $e->getMessage()]);
        }
        $this->audit->record('face.enrolled', $request->user(), $user, null, ['employee' => $employee->id]);

        return back()->with('status', 'Rostro registrado. '.$user->username.' ya puede entrar con su cara en la app y en el portal (https), mientras haya entrado con su contraseña en los últimos '.config('portalkn.face.password_days').' días.');
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:activar,desactivar,desbloquear']]);
        $p = $this->profile($employee);
        match ($data['action']) {
            'activar' => $p->forceFill(['enabled' => true])->save(),
            'desactivar' => $p->forceFill(['enabled' => false])->save(),
            'desbloquear' => $p->forceFill(['locked_at' => null, 'failures' => 0])->save(),
        };
        $this->audit->record('face.'.$data['action'], $request->user(), $p->user, null, ['employee' => $employee->id]);

        return back()->with('status', 'Acceso facial: '.$data['action'].' listo.');
    }

    public function destroy(Request $request, Employee $employee): RedirectResponse
    {
        $p = $this->profile($employee);
        $this->face->remove($p);
        $this->audit->record('face.removed', $request->user(), $employee->user, null, ['employee' => $employee->id]);

        return back()->with('status', 'Se borró el rostro registrado y sus fotos.');
    }

    public function photo(Employee $employee, int $n): StreamedResponse
    {
        $path = $this->profile($employee)->photos[$n] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    public function consent(Employee $employee): View
    {
        return view('people.employees.face-consent', ['employee' => $employee]);
    }

    private function profile(Employee $employee): FaceProfile
    {
        $p = $employee->user?->faceProfile;
        abort_unless($p, 404);

        return $p;
    }
}
