<?php

namespace App\Domain\Training;

use App\Domain\Audit\AuditLogger;
use App\Models\Employee;
use App\Models\Training\Course;
use App\Models\Training\FieldEvaluation;
use App\Models\User;

/**
 * 2.48 · Evaluación práctica en campo. Cada criterio se califica Cumple (1), Cumple con apoyo (0.5), No cumple (0) o No aplica.
 * Puntaje = suma / criterios que aplican. Apto: puntaje ≥ mínimo y ningún criterio crítico en «No cumple»; con observaciones:
 * entre el umbral de observaciones y el mínimo sin críticos fallidos; si no, No apto todavía.
 */
class FieldEvaluations
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function create(User $by, Employee $employee, Course $course): FieldEvaluation
    {
        abort_unless($course->definition['field_evaluation'] ?? null, 404);

        return FieldEvaluation::create(['employee_id' => $employee->id, 'course_id' => $course->id, 'template' => $course->definition['field_evaluation'],
            'results' => [], 'status' => 'draft', 'evaluator_id' => $by->id, 'held_on' => now()->toDateString()]);
    }

    /** @return array{score: ?int, decision: ?string, missing: int, critical: list<string>} */
    public static function grade(array $template, array $results): array
    {
        $sum = 0;
        $n = 0;
        $missing = 0;
        $critical = [];
        foreach ($template['sections'] as $s) {
            foreach ($s['items'] as $it) {
                $r = $results[$it['id']]['rating'] ?? null;
                if (! isset(FieldEvaluation::RATINGS[$r ?? ''])) {
                    $missing++;

                    continue;
                }
                if ($r === 'na') {
                    continue;
                }
                $n++;
                $sum += ['cumple' => 1, 'apoyo' => 0.5, 'no' => 0][$r];
                if ($r === 'no' && $it['critical']) {
                    $critical[] = $it['text'];
                }
            }
        }
        $score = $n ? (int) round(100 * $sum / $n) : null;
        $decision = null;
        if ($score !== null) {
            $decision = ! $critical && $score >= ($template['pass'] ?? 80) ? 'apto'
                : (! $critical && $score >= ($template['observations'] ?? 60) ? 'observaciones' : 'no_apto');
        }

        return ['score' => $score, 'decision' => $decision, 'missing' => $missing, 'critical' => $critical];
    }

    public function save(User $by, FieldEvaluation $ev, array $data, bool $finalize): FieldEvaluation
    {
        if ($ev->isFinal()) {
            throw new \InvalidArgumentException('La evaluación ya está cerrada y no cambia.');
        }
        $results = [];
        foreach ($ev->template['sections'] as $s) {
            foreach ($s['items'] as $it) {
                $r = $data['rating'][$it['id']] ?? null;
                $results[$it['id']] = ['rating' => isset(FieldEvaluation::RATINGS[$r ?? '']) ? $r : null, 'note' => trim((string) ($data['note'][$it['id']] ?? ''))];
            }
        }
        $g = self::grade($ev->template, $results);
        if ($finalize && $g['missing'] > 0) {
            throw new \InvalidArgumentException("Faltan {$g['missing']} criterios por calificar para cerrar la evaluación.");
        }
        if ($finalize && $g['score'] === null) {
            throw new \InvalidArgumentException('Al menos un criterio debe aplicar para cerrar la evaluación.');
        }
        $ev->fill(['results' => $results, 'notes' => trim((string) ($data['notes'] ?? '')) ?: null, 'place' => trim((string) ($data['place'] ?? '')) ?: null,
            'order_ref' => trim((string) ($data['order_ref'] ?? '')) ?: null, 'held_on' => $data['held_on'] ?? $ev->held_on,
            'score' => $g['score'], 'decision' => $g['decision'], 'evaluator_id' => $by->id]);
        if ($finalize) {
            $ev->status = 'final';
            $ev->finalized_at = now();
        }
        $ev->save();
        if ($finalize) {
            $this->audit->record('training.field_evaluation_closed', $by, $ev->employee, null, ['evaluation' => $ev->id, 'score' => $g['score'], 'decision' => $g['decision']]);
        }

        return $ev;
    }
}
