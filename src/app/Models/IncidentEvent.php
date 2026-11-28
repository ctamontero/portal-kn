<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historia del reporte: solo inserción. */
class IncidentEvent extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = [
        'created' => 'Reportado',
        'comment' => 'Comentario',
        'files_added' => 'Archivos agregados',
        'status_changed' => 'Cambio de estado',
    ];

    protected $fillable = ['incident_report_id', 'user_id', 'type', 'from_status', 'to_status', 'comment', 'details'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->type] ?? $this->type;
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La historia del reporte no se puede modificar.'));
        static::deleting(fn () => throw new LogicException('La historia del reporte no se puede borrar.'));
    }
}
