<?php

namespace App\Domain\Training;

use App\Domain\Audit\AuditLogger;
use App\Models\Employee;
use App\Models\Training\Attempt;
use App\Models\Training\Course;
use App\Models\Training\Enrollment;
use App\Models\User;

/**
 * 2.48 · Avance y automarcador. El nivel (0 a 100) suma lo visto de las lecciones (20 %), el mejor resultado de cada quiz de
 * lección (50 %) y el mejor del examen final (30 %); sin examen final, las lecciones pesan 30 % y los quiz 70 %. El curso se
 * aprueba con todas las lecciones vistas, cada quiz en la nota mínima o más, el examen final aprobado y sin fallar una pregunta crítica.
 */
class Progress
{
    public const DEFAULT_LEVELS = [['min' => 90, 'label' => 'Dominio'], ['min' => 75, 'label' => 'Avanzado'], ['min' => 60, 'label' => 'Intermedio'],
        ['min' => 40, 'label' => 'Básico'], ['min' => 0, 'label' => 'Inicial']];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function assign(User $by, Employee $employee, Course $course): Enrollment
    {
        $e = Enrollment::firstOrCreate(['employee_id' => $employee->id, 'course_id' => $course->id], ['assigned_by' => $by->id, 'status' => 'asignado', 'progress' => ['lessons' => []]]);
        if ($e->wasRecentlyCreated) {
            $this->recompute($e);
            $this->audit->record('training.assigned', $by, $employee, null, ['course' => $course->code, 'version' => $course->version]);
        }

        return $e;
    }

    /** Inducción general activa más los cursos activos del puesto del empleado. @return list<Enrollment> */
    public function assignForPosition(User $by, Employee $employee): array
    {
        $q = Course::where('is_active', true)->where(fn ($w) => $w->where('kind', 'general')
            ->when($employee->job_position_id, fn ($x) => $x->orWhere('job_position_id', $employee->job_position_id)));

        return $q->orderBy('sort')->get()->map(fn ($c) => $this->assign($by, $employee, $c))->all();
    }

    public function viewed(Enrollment $e, string $lessonId): void
    {
        if (! $e->course->lesson($lessonId)) {
            return;
        }
        $p = $e->progress ?? [];
        if (empty($p['lessons'][$lessonId]['viewed_at'])) {
            $p['lessons'][$lessonId]['viewed_at'] = now()->toIso8601String();
            $e->progress = $p;
            $e->started_at ??= now();
            $this->recompute($e);
        }
    }

    public function start(Enrollment $e, string $scope): Attempt
    {
        $c = $e->course;
        if ($scope === 'final') {
            $pool = $c->definition['final_exam']['questions'] ?? [];
            shuffle($pool);
            $pool = array_slice($pool, 0, (int) ($c->definition['final_exam']['count'] ?? count($pool)));
        } else {
            $pool = $c->lesson($scope)['quiz'] ?? [];
            shuffle($pool);
        }
        abort_if(! $pool, 404);
        $qs = array_map(function ($q) {
            $order = array_keys($q['options']);
            shuffle($order);

            return ['id' => $q['id'], 'order' => $order];
        }, $pool);

        return Attempt::create(['enrollment_id' => $e->id, 'scope' => $scope, 'questions' => $qs]);
    }

    /** Preguntas del intento tal como se muestran (sin la clave). */
    public static function present(Attempt $a): array
    {
        $bank = self::bank($a);

        return array_map(fn ($q) => ['id' => $q['id'], 'text' => $bank[$q['id']]['text'], 'critical' => $bank[$q['id']]['critical'],
            'options' => array_map(fn ($i) => $bank[$q['id']]['options'][$i], $q['order'])], $a->questions);
    }

    /** @param array<string,int|string> $answers id de pregunta → posición mostrada */
    public function submit(Attempt $a, array $answers): Attempt
    {
        abort_if($a->submitted_at !== null, 409, 'Este intento ya se entregó.');
        $bank = self::bank($a);
        $ok = 0;
        $critical = false;
        $detail = [];
        foreach ($a->questions as $q) {
            $shown = $answers[$q['id']] ?? null;
            $picked = is_numeric($shown) && isset($q['order'][(int) $shown]) ? $q['order'][(int) $shown] : null;
            $right = $picked !== null && $picked === $bank[$q['id']]['answer'];
            $ok += $right ? 1 : 0;
            if (! $right && $bank[$q['id']]['critical']) {
                $critical = true;
            }
            $detail[$q['id']] = ['picked' => $picked, 'right' => $right];
        }
        $score = (int) round(100 * $ok / max(1, count($a->questions)));
        $e = $a->enrollment;
        $pass = $e->course->definition['pass_mark'] ?? 80;
        $a->update(['answers' => $detail, 'score' => $score, 'passed' => $score >= $pass && ! $critical, 'critical_fail' => $critical, 'submitted_at' => now()]);

        $p = $e->progress ?? [];
        $key = $a->scope === 'final' ? 'final' : null;
        $slot = $key ? ($p['final'] ?? []) : ($p['lessons'][$a->scope] ?? []);
        $slot['attempts'] = (int) ($slot['attempts'] ?? 0) + 1;
        if ($score > (int) ($slot['best'] ?? -1) || (($slot['best'] ?? null) === $score && ! $critical)) {
            $slot['best'] = $score;
            $slot['critical_fail'] = $critical;
        }
        $slot['passed'] = ($slot['passed'] ?? false) || $a->passed;
        if ($key) {
            $p['final'] = $slot;
        } else {
            $p['lessons'][$a->scope] = $slot;
        }
        $e->progress = $p;
        $e->started_at ??= now();
        $this->recompute($e);

        return $a->fresh();
    }

    public function recompute(Enrollment $e): void
    {
        $c = $e->course;
        $lessons = $c->lessons();
        $p = $e->progress ?? [];
        $n = max(1, count($lessons));
        $viewed = 0;
        $quizSum = 0;
        $quizN = 0;
        $allQuizPassed = true;
        foreach ($lessons as $l) {
            $s = $p['lessons'][$l['id']] ?? [];
            $viewed += empty($s['viewed_at']) ? 0 : 1;
            if (! empty($l['quiz'])) {
                $quizN++;
                $quizSum += (int) ($s['best'] ?? 0);
                $allQuizPassed = $allQuizPassed && ! empty($s['passed']);
            }
        }
        $viewPct = 100 * $viewed / $n;
        $quizPct = $quizN ? $quizSum / $quizN : $viewPct;
        if ($c->hasFinal()) {
            $finalPct = (int) ($p['final']['best'] ?? 0);
            $score = 0.2 * $viewPct + 0.5 * $quizPct + 0.3 * $finalPct;
            $finalOk = ! empty($p['final']['passed']);
        } else {
            $score = 0.3 * $viewPct + 0.7 * $quizPct;
            $finalOk = true;
        }
        $score = (int) round($score);
        $done = $viewed === count($lessons) && $allQuizPassed && $finalOk;
        $e->score = $score;
        $e->level = self::level($c, $score);
        $e->status = $done ? 'aprobado' : ($viewed > 0 || $quizSum > 0 || ! empty($p['final']) ? 'en_curso' : 'asignado');
        $e->completed_at = $done ? ($e->completed_at ?? now()) : null;
        $e->save();
    }

    public static function level(Course $c, int $score): string
    {
        foreach ($c->definition['levels'] ?? self::DEFAULT_LEVELS as $l) {
            if ($score >= $l['min']) {
                return $l['label'];
            }
        }

        return 'Inicial';
    }

    /** Siguiente lección sin terminar (para el botón «Continuar»). */
    public static function next(Enrollment $e): ?array
    {
        foreach ($e->course->lessons() as $l) {
            $s = $e->progress['lessons'][$l['id']] ?? [];
            if (empty($s['viewed_at']) || (! empty($l['quiz']) && empty($s['passed']))) {
                return $l;
            }
        }

        return null;
    }

    private static function bank(Attempt $a): array
    {
        $c = $a->enrollment->course;
        $list = $a->scope === 'final' ? ($c->definition['final_exam']['questions'] ?? []) : ($c->lesson($a->scope)['quiz'] ?? []);

        return collect($list)->keyBy('id')->all();
    }
}
