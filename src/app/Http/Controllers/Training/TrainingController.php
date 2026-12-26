<?php

namespace App\Http\Controllers\Training;

use App\Domain\Training\Courses;
use App\Domain\Training\Progress;
use App\Http\Controllers\Controller;
use App\Models\Training\Attempt;
use App\Models\Training\Course;
use App\Models\Training\Enrollment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** 2.48 · «Mi inducción»: el empleado recorre sus cursos, ve las lecciones, hace los quiz y ve su nivel. */
class TrainingController extends Controller
{
    public function index(Request $request): View
    {
        $emp = $request->user()->employee;
        $enrollments = $emp ? Enrollment::with('course')->where('employee_id', $emp->id)->get()->sortBy(fn ($e) => [$e->course->kind === 'general' ? 0 : 1, $e->course->sort]) : collect();

        return view('training.index', ['enrollments' => $enrollments]);
    }

    public function course(Request $request, Enrollment $enrollment): View
    {
        $own = $this->authorizeView($request, $enrollment);

        return view('training.course', ['e' => $enrollment->load('course', 'employee'), 'c' => $enrollment->course, 'own' => $own, 'next' => Progress::next($enrollment)]);
    }

    public function lesson(Request $request, Enrollment $enrollment, string $lesson): View
    {
        $own = $this->authorizeView($request, $enrollment);
        $l = $enrollment->course->lesson($lesson);
        abort_unless($l, 404);

        return view('training.lesson', ['e' => $enrollment, 'c' => $enrollment->course, 'l' => $l, 'own' => $own, 'preview' => false,
            'state' => $enrollment->progress['lessons'][$lesson] ?? []]);
    }

    /** Vista previa para Recursos humanos, sin inscripción. */
    public function preview(Course $course, ?string $lesson = null): View
    {
        $l = $lesson ? $course->lesson($lesson) : ($course->lessons()[0] ?? null);
        abort_unless($l, 404);

        return view('training.lesson', ['e' => null, 'c' => $course, 'l' => $l, 'own' => false, 'preview' => true, 'state' => []]);
    }

    public function viewed(Request $request, Enrollment $enrollment, string $lesson, Progress $progress): RedirectResponse
    {
        $this->authorizeOwn($request, $enrollment);
        $progress->viewed($enrollment, $lesson);
        $l = $enrollment->course->lesson($lesson);
        if (! empty($l['quiz'])) {
            return $this->startQuiz($request, $enrollment, $lesson, $progress);
        }
        $next = Progress::next($enrollment->fresh());

        return $next ? redirect()->route('training.lesson', [$enrollment, $next['id']])->with('status', 'Lección terminada.')
            : redirect()->route('training.course', $enrollment)->with('status', 'Lección terminada.');
    }

    public function startQuiz(Request $request, Enrollment $enrollment, string $scope, Progress $progress): RedirectResponse
    {
        $this->authorizeOwn($request, $enrollment);
        abort_unless($scope === 'final' ? $enrollment->course->hasFinal() : ! empty($enrollment->course->lesson($scope)['quiz']), 404);
        if ($scope === 'final') {
            $seen = collect($enrollment->course->lessons())->filter(fn ($l) => ! empty($enrollment->progress['lessons'][$l['id']]['viewed_at']))->count();
            if ($seen < count($enrollment->course->lessons())) {
                return redirect()->route('training.course', $enrollment)->withErrors(['final' => 'El examen final se habilita cuando veas todas las lecciones.']);
            }
        }
        $open = $enrollment->attempts()->where('scope', $scope)->whereNull('submitted_at')->latest('id')->first();

        return redirect()->route('training.attempt', $open ?? $progress->start($enrollment, $scope));
    }

    public function attempt(Request $request, Attempt $attempt): View
    {
        $own = $this->authorizeView($request, $attempt->enrollment);
        $c = $attempt->enrollment->course;
        $bank = collect($attempt->scope === 'final' ? $c->definition['final_exam']['questions'] : ($c->lesson($attempt->scope)['quiz'] ?? []))->keyBy('id');

        return view('training.attempt', ['a' => $attempt, 'e' => $attempt->enrollment, 'c' => $c, 'own' => $own, 'questions' => Progress::present($attempt), 'bank' => $bank,
            'lesson' => $attempt->scope === 'final' ? null : $c->lesson($attempt->scope)]);
    }

    public function submit(Request $request, Attempt $attempt, Progress $progress): RedirectResponse
    {
        $this->authorizeOwn($request, $attempt->enrollment);
        $progress->submit($attempt, (array) $request->input('answer', []));

        return redirect()->route('training.attempt', $attempt);
    }

    public function media(Request $request, Course $course, string $path): BinaryFileResponse
    {
        $u = $request->user();
        $allowed = $u->hasPermission('training.manage') || $u->hasPermission('training.evaluate')
            || ($u->employee_id && Enrollment::where('course_id', $course->id)->where('employee_id', $u->employee_id)->exists());
        abort_unless($allowed, 403);
        abort_if(str_contains($path, '..') || ! str_starts_with($path, 'media/'), 404);
        $file = Courses::root().'/'.$course->media_dir.'/'.$path;
        abort_unless(is_file($file), 404);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $mime = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            'svg' => 'image/svg+xml', 'html' => 'text/html; charset=utf-8', 'mp3' => 'audio/mpeg', 'pdf' => 'application/pdf'][$ext] ?? 'application/octet-stream';
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff'];
        if ($ext === 'html') {
            // Las simulaciones corren aisladas: sin acceso a la sesión ni a la red.
            $headers['Content-Security-Policy'] = "sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; media-src data: blob:; font-src data:";
        }
        if ($ext === 'svg') {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox";
        }

        return response()->file($file, $headers);
    }

    private function authorizeOwn(Request $request, Enrollment $e): void
    {
        abort_unless($request->user()->employee_id && $request->user()->employee_id === $e->employee_id, 403);
    }

    private function authorizeView(Request $request, Enrollment $e): bool
    {
        $u = $request->user();
        $own = $u->employee_id && $u->employee_id === $e->employee_id;
        abort_unless($own || $u->hasPermission('training.manage') || $u->hasPermission('training.evaluate'), 403);

        return (bool) $own;
    }
}
