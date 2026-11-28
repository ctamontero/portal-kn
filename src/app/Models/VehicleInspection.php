<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Inspección antes de salir: lista de chequeo con fotos. No se modifica. */
class VehicleInspection extends Model
{
    public const UPDATED_AT = null;

    public const ITEMS = [
        'luces' => 'Luces y direccionales', 'frenos' => 'Frenos', 'gomas' => 'Gomas (presión y desgaste)', 'aceite' => 'Nivel de aceite',
        'refrigerante' => 'Agua / refrigerante', 'espejos' => 'Espejos', 'bocina' => 'Bocina', 'documentos' => 'Documentos en el vehículo',
        'seguridad' => 'Casco / cinturón', 'herramientas' => 'Escalera y herramientas', 'limpieza' => 'Limpieza',
    ];

    protected $fillable = ['vehicle_id', 'employee_id', 'user_id', 'inspected_at', 'odometer_km', 'items', 'has_issues', 'notes', 'photos'];

    protected function casts(): array
    {
        return ['inspected_at' => 'datetime', 'items' => 'array', 'photos' => 'array', 'has_issues' => 'boolean', 'created_at' => 'datetime'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function failures(): array
    {
        return array_keys(array_filter((array) $this->items, fn ($v) => $v === 'falla'));
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Una inspección no se modifica.'));
        static::deleting(fn () => throw new LogicException('Una inspección no se borra.'));
    }
}
