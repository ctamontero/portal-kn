<?php

namespace App\Models;

use App\Models\Recruitment\Test;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.47 · Perfil de puesto: el modelo de una posición (la definición completa va en «definition»). */
class JobPosition extends Model
{
    protected $fillable = ['code', 'name', 'area', 'level', 'reports_to_id', 'version', 'definition', 'is_active', 'sort', 'updated_by'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'is_active' => 'boolean'];
    }

    public function reportsTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reports_to_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(self::class, 'reports_to_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'job_position_id');
    }

    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'job_position_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Estilo esperado {D,I,S,C} en porcentajes, o null si el perfil no lo define. */
    public function idealStyle(): ?array
    {
        $i = $this->definition['style']['ideal'] ?? null;

        return is_array($i) ? $i : null;
    }
}
