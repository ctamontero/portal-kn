<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.25 · Despliegue (proyecto) de la red: agrupa lo que se montó en una zona para documentarlo completo. */
class FtthProject extends Model
{
    public const STATUSES = ['planned' => 'Proyectado', 'building' => 'En construcción', 'done' => 'Terminado'];

    protected $fillable = ['code', 'name', 'zone', 'status', 'started_on', 'finished_on', 'notes', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['started_on' => 'date', 'finished_on' => 'date'];
    }

    public function elements(): HasMany
    {
        return $this->hasMany(FtthElement::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return $this->code ? $this->code.' · '.$this->name : $this->name;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
