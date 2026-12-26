<?php

namespace App\Models\Training;

use App\Models\JobPosition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.48 · Curso de inducción (general o de un puesto), cargado desde un paquete. */
class Course extends Model
{
    protected $table = 'training_courses';

    protected $fillable = ['code', 'version', 'title', 'kind', 'job_position_id', 'definition', 'media_dir', 'is_active', 'sort', 'imported_by'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'is_active' => 'boolean'];
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(JobPosition::class, 'job_position_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class, 'course_id');
    }

    /** @return list<array> lecciones en orden, con el módulo al que pertenecen */
    public function lessons(): array
    {
        $out = [];
        foreach ($this->definition['modules'] ?? [] as $m) {
            foreach ($m['lessons'] ?? [] as $l) {
                $out[] = $l + ['module' => $m['title'] ?? ''];
            }
        }

        return $out;
    }

    public function lesson(string $id): ?array
    {
        foreach ($this->lessons() as $l) {
            if ($l['id'] === $id) {
                return $l;
            }
        }

        return null;
    }

    public function hasFinal(): bool
    {
        return ! empty($this->definition['final_exam']['questions']);
    }
}
