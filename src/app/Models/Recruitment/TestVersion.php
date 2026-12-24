<?php

namespace App\Models\Recruitment;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** 2.45 · Versión de una prueba. Publicada = congelada (no se edita ni se borra). */
class TestVersion extends Model
{
    public const STATUSES = ['draft' => 'Borrador', 'published' => 'Publicada', 'retired' => 'Retirada'];

    protected $table = 'recruitment_test_versions';

    protected $fillable = ['test_id', 'version', 'status', 'definition', 'sha256', 'notes', 'created_by', 'published_at', 'published_by'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'published_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (TestVersion $v) {
            if ($v->getOriginal('status') !== 'draft' && $v->isDirty('definition')) {
                throw new LogicException('Una versión publicada no se modifica: cree una versión nueva.');
            }
        });
        static::deleting(function (TestVersion $v) {
            if ($v->status !== 'draft') {
                throw new LogicException('Solo se borran los borradores.');
            }
        });
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class, 'test_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class, 'test_version_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function label(): string
    {
        return ($this->test?->name ?? 'Prueba').' · v'.$this->version;
    }

    public static function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }
}
