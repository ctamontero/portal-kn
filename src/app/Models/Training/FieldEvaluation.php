<?php

namespace App\Models\Training;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.48 · Evaluación práctica en campo, llenada por el evaluador con la plantilla del curso. Al cerrarla no cambia. */
class FieldEvaluation extends Model
{
    protected $table = 'training_field_evaluations';

    public const RATINGS = ['cumple' => 'Cumple', 'apoyo' => 'Cumple con apoyo', 'no' => 'No cumple', 'na' => 'No aplica'];

    public const DECISIONS = ['apto' => 'Apto', 'observaciones' => 'Apto con observaciones', 'no_apto' => 'No apto todavía'];

    protected $fillable = ['employee_id', 'course_id', 'template', 'results', 'notes', 'place', 'order_ref', 'score', 'decision', 'status', 'evaluator_id', 'held_on', 'finalized_at'];

    protected function casts(): array
    {
        return ['template' => 'array', 'results' => 'array', 'held_on' => 'date', 'finalized_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }
}
