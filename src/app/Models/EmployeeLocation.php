<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ubicación GPS de un técnico: periódica (cada 5 min en horario laboral) o al marcar un paso. */
class EmployeeLocation extends Model
{
    public $timestamps = false;

    protected $fillable = ['employee_id', 'user_id', 'source', 'work_order_id', 'step', 'latitude', 'longitude', 'accuracy', 'recorded_at'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'accuracy' => 'integer', 'recorded_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function mapsUrl(): string
    {
        return 'https://www.google.com/maps/search/?api=1&query='.$this->latitude.'%2C'.$this->longitude;
    }
}
