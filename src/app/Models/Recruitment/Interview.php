<?php

namespace App\Models\Recruitment;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.46 · Entrevista estructurada de un candidato, después de su evaluación. */
class Interview extends Model
{
    public const DECISIONS = ['recomendado' => 'Recomendado', 'reservas' => 'Recomendado con reservas', 'no' => 'No recomendado'];

    protected $table = 'recruitment_interviews';

    protected $fillable = ['assessment_id', 'status', 'held_at', 'interviewers', 'ratings', 'notes', 'observed', 'score', 'decision', 'decision_notes',
        'references_checked', 'created_by', 'finalized_by', 'finalized_at'];

    protected function casts(): array
    {
        return ['ratings' => 'array', 'notes' => 'array', 'observed' => 'array', 'held_at' => 'datetime', 'finalized_at' => 'datetime',
            'references_checked' => 'boolean', 'score' => 'float'];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }
}
