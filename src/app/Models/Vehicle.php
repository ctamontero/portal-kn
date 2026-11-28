<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Vehículo o motor de la empresa (2.9). */
class Vehicle extends Model
{
    public const KINDS = ['moto' => 'Motor', 'carro' => 'Carro', 'camioneta' => 'Camioneta', 'camion' => 'Camión', 'otro' => 'Otro'];

    public const FUELS = ['gasolina' => 'Gasolina', 'gasoil' => 'Gasoil', 'glp' => 'GLP', 'electrico' => 'Eléctrico'];

    public const STATUSES = ['active' => 'En uso', 'workshop' => 'En taller', 'inactive' => 'Fuera de servicio'];

    protected $fillable = ['code', 'kind', 'plate', 'brand', 'model', 'year', 'color', 'vin', 'fuel_type', 'odometer_km', 'status',
        'assigned_employee_id', 'assigned_at', 'notes', 'legacy_id'];

    protected function casts(): array
    {
        return ['assigned_at' => 'datetime', 'odometer_km' => 'integer', 'year' => 'integer'];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(VehicleAssignment::class)->orderByDesc('from_at');
    }

    public function fuelLoads(): HasMany
    {
        return $this->hasMany(FuelLoad::class)->orderByDesc('loaded_at');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(MaintenancePlan::class)->orderBy('name');
    }

    public function maintenance(): HasMany
    {
        return $this->hasMany(MaintenanceRecord::class)->orderByDesc('performed_at');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FleetDocument::class)->orderBy('expires_at');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(VehicleInspection::class)->orderByDesc('inspected_at');
    }

    public function label(): string
    {
        return trim($this->code.' · '.$this->plate.' · '.$this->brand.' '.$this->model);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function inspectedToday(): bool
    {
        return $this->inspections()->where('inspected_at', '>=', today())->exists();
    }

    public static function nextCode(): string
    {
        $n = (int) self::query()->selectRaw("MAX(CAST(SUBSTRING(code, 3) AS UNSIGNED)) m")->where('code', 'like', 'V-%')->value('m');

        return 'V-'.str_pad((string) ($n + 1), 3, '0', STR_PAD_LEFT);
    }
}
