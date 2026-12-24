<?php

namespace App\Models\Recruitment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.45 · Una prueba del banco (p. ej. «Evaluación integral para Técnico Instalador»). */
class Test extends Model
{
    protected $table = 'recruitment_tests';

    protected $fillable = ['code', 'name', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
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
