<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Seguro, marbete, matrícula (del vehículo) o licencia de conducir (del empleado), con vencimiento. */
class FleetDocument extends Model
{
    public const TYPES = ['seguro' => 'Seguro', 'marbete' => 'Marbete', 'matricula' => 'Matrícula', 'licencia' => 'Licencia de conducir', 'otro' => 'Otro'];

    public const SOON_DAYS = 30;

    protected $fillable = ['vehicle_id', 'employee_id', 'type', 'number', 'issued_at', 'expires_at', 'file_path', 'notes', 'user_id'];

    protected function casts(): array
    {
        return ['issued_at' => 'date', 'expires_at' => 'date'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    /** expired | soon | ok | none */
    public function state(): string
    {
        return match (true) {
            ! $this->expires_at => 'none',
            $this->expires_at->lt(today()) => 'expired',
            $this->expires_at->lte(today()->addDays(self::SOON_DAYS)) => 'soon',
            default => 'ok',
        };
    }
}
