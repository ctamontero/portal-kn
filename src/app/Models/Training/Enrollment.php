<?php

namespace App\Models\Training;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.48 · Inscripción de un empleado en un curso, con su avance y el nivel del automarcador. */
class Enrollment extends Model
{
    protected $table = 'training_enrollments';

    public const STATUS = ['asignado' => 'Asignado', 'en_curso' => 'En curso', 'aprobado' => 'Aprobado'];

    protected $fillable = ['employee_id', 'course_id', 'assigned_by', 'status', 'progress', 'score', 'level', 'started_at', 'completed_at'];

    protected function casts(): array
    {
        return ['progress' => 'array', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class, 'enrollment_id');
    }
}
