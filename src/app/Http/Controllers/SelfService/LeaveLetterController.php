<?php

namespace App\Http\Controllers\SelfService;

use App\Domain\SelfService\LeaveLetters;
use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 2.16 · Descarga de las cartas de vacaciones en PDF. */
class LeaveLetterController extends Controller
{
    /** El empleado: sus propias cartas. */
    public function own(Request $request, LeaveLetters $letters, LeaveRequest $leave, string $kind): Response
    {
        abort_unless($leave->employee_id && $leave->employee_id === $request->user()->employee_id, 404);

        return $this->send($letters, $leave, $kind);
    }

    /** La oficina (leave.approve): cualquier solicitud. */
    public function office(LeaveLetters $letters, LeaveRequest $leave, string $kind): Response
    {
        return $this->send($letters, $leave, $kind);
    }

    private function send(LeaveLetters $letters, LeaveRequest $leave, string $kind): Response
    {
        abort_unless($leave->type === 'vacaciones', 404);
        $kind = $kind === 'solicitud' ? 'solicitud' : $leave->letterKind();
        abort_if($kind === null, 404);
        $doc = $letters->make($leave, $kind);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$doc['name'].'"',
            'Cache-Control' => 'private, no-store']);
    }
}
