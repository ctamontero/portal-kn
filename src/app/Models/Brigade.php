<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** 2.33 · Brigada de un día: un jefe (técnico principal ante DomISP) y uno o más compañeros. */
class Brigade extends Model
{
    protected $fillable = ['work_date', 'name', 'leader_employee_id', 'created_by'];

    protected function casts(): array
    {
        return ['work_date' => 'date'];
    }

    public function leader(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'leader_employee_id');
    }

    /** Todos los integrantes (jefe incluido). */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'brigade_members')->withPivot('work_date');
    }

    /** Integrantes sin el jefe. */
    public function partners()
    {
        return $this->members->reject(fn ($e) => $e->id === $this->leader_employee_id)->values();
    }

    public function label(): string
    {
        return $this->name.' · '.collect([$this->leader?->fullName()])->concat($this->partners()->map->fullName())->filter()->implode(' + ');
    }
}
