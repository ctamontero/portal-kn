<?php

namespace App\Http\Controllers\Recruitment;

use App\Domain\Recruitment\Assessments;
use App\Http\Controllers\Controller;
use App\Models\Recruitment\Assessment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 2.45 · La página del candidato dentro del portal (para aplicarla en la oficina o por la red interna). Sin iniciar sesión: el enlace
 * único es la llave. Nunca muestra puntajes ni la clave. La página pública de internet usa el mismo flujo.
 */
class TakeController extends Controller
{
    public function __construct(private readonly Assessments $assessments)
    {
    }

    private function find(string $token): Assessment
    {
        $a = Assessment::with(['version.test', 'candidate'])->where('token', $token)->first();
        abort_unless($a && $a->status !== 'cancelled', 404);
        abort_if(in_array($a->relay_state, ['pending', 'pushed'], true) && ! $a->isFinished(), 404);   // se responde en la página pública
        $this->assessments->expireIfOverdue($a);

        return $a;
    }

    public function show(string $token): View
    {
        $a = $this->find($token);

        return view('recruitment.take', ['a' => $a, 'data' => $a->status === 'started' ? Assessments::forCandidate($a) : null,
            'title' => $a->version->definition['title'] ?? $a->version->test->name]);
    }

    public function start(Request $request, string $token): JsonResponse
    {
        $a = $this->find($token);
        if ($a->isFinished()) {
            return response()->json(['finished' => true]);
        }
        $a = $this->assessments->start($a, 'local', ['ip' => $request->ip(), 'agent' => mb_substr((string) $request->userAgent(), 0, 200)]);
        $a->load(['version.test', 'candidate']);

        return response()->json(['data' => Assessments::forCandidate($a), 'seconds_left' => $a->secondsLeft()]);
    }

    public function answer(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'integer'], 'option' => ['nullable', 'integer', 'min:0', 'max:20']]);
        $a = $this->find($token);
        try {
            $this->assessments->answer($a, $data['id'], $data['option'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'finished' => $a->fresh()->isFinished()], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'seconds_left' => $a->secondsLeft()]);
    }

    public function event(Request $request, string $token): JsonResponse
    {
        $this->assessments->event($this->find($token), (string) $request->input('type'));

        return response()->json(['ok' => true]);
    }

    public function submit(string $token): JsonResponse
    {
        $a = $this->find($token);
        if ($a->status === 'started') {
            $this->assessments->submit($a);
        }

        return response()->json(['finished' => true]);
    }
}
