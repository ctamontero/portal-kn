<?php

namespace App\Models;

use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Candidate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.46 · Perfil de estilo de trabajo de una persona (de la selección o de un seguimiento), con su verificación. */
class WorkProfile extends Model
{
    public const VERIFICATION = ['pending' => 'Por verificar', 'confirmed' => 'Confirmado', 'adjusted' => 'Ajustado'];

    protected $fillable = ['employee_id', 'candidate_id', 'assessment_id', 'source', 'model', 'scores', 'primary_style', 'secondary_style', 'label', 'detail',
        'recorded_by', 'verification', 'verified_style', 'verification_notes', 'verified_by', 'verified_at'];

    protected function casts(): array
    {
        return ['scores' => 'array', 'detail' => 'array', 'verified_at' => 'datetime'];
    }

    /**
     * 2.47.1 · MySQL reordena las claves de las columnas JSON (C, D, I, S). Se devuelven siempre en el orden del modelo DISC.
     */
    public function getScoresAttribute($value): ?array
    {
        $v = is_array($value) ? $value : json_decode((string) $value, true);
        if (! is_array($v)) {
            return null;
        }
        $out = [];
        foreach (\App\Domain\Recruitment\Profile::STYLES as $k) {
            if (array_key_exists($k, $v)) {
                $out[$k] = $v[$k];
            }
        }

        return $out + $v;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(WorkProfileNote::class)->orderByDesc('id');
    }
}
