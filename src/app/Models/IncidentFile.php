<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Foto, video o documento de un reporte. No se borra ni se cambia (SHA-256 para su integridad). */
class IncidentFile extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['photo' => 'Foto', 'video' => 'Video', 'document' => 'Documento'];

    protected $fillable = ['incident_report_id', 'user_id', 'kind', 'path', 'original_name', 'mime', 'size', 'sha256'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'size' => 'integer'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(IncidentReport::class, 'incident_report_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function humanSize(): string
    {
        return $this->size >= 1048576 ? number_format($this->size / 1048576, 1).' MB' : max(1, (int) round($this->size / 1024)).' KB';
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los archivos de un reporte no se pueden modificar.'));
        static::deleting(fn () => throw new LogicException('Los archivos de un reporte no se pueden borrar.'));
    }
}
