<?php

namespace App\Models\Recruitment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.45 · Una prueba del banco (p. ej. «Evaluación integral para Técnico Instalador»). */
class Test extends Model
{
    protected $table = 'recruitment_tests';

    protected $fillable = ['code', 'job_position_id', 'name', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** 2.47 · puesto para el que se aplica esta prueba */
    public function position(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\JobPosition::class, 'job_position_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(TestVersion::class, 'test_id');
    }

    public function current(): ?TestVersion
    {
        return $this->versions()->where('status', 'published')->orderByDesc('published_at')->orderByDesc('id')->first();
    }
}
