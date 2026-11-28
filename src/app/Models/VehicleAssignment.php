<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Historial de asignación de un vehículo a un empleado. */
class VehicleAssignment extends Model
{
    public $timestamps = false;

    protected $fillable = ['vehicle_id', 'employee_id', 'user_id', 'from_at', 'to_at', 'odometer_start', 'odometer_end', 'note'];

    protected function casts(): array
    {
        return ['from_at' => 'datetime', 'to_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
