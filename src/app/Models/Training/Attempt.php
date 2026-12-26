<?php

namespace App\Models\Training;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.48 · Intento de un quiz (de una lección o el final). Guarda el orden entregado para calificar en el servidor. */
class Attempt extends Model
{
    protected $table = 'training_attempts';

    protected $fillable = ['enrollment_id', 'scope', 'questions', 'answers', 'score', 'passed', 'critical_fail', 'submitted_at'];

    protected function casts(): array
    {
        return ['questions' => 'array', 'answers' => 'array', 'passed' => 'boolean', 'critical_fail' => 'boolean', 'submitted_at' => 'datetime'];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }
}
