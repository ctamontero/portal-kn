<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ajustes del mapa FTTH (una sola fila): centro, zoom y radios de factibilidad. */
class FtthSetting extends Model
{
    protected $fillable = ['center_lat', 'center_lng', 'zoom', 'default_service_radius_m', 'nearby_radius_m', 'updated_by'];

    protected function casts(): array
    {
        return ['center_lat' => 'float', 'center_lng' => 'float', 'zoom' => 'integer',
            'default_service_radius_m' => 'integer', 'nearby_radius_m' => 'integer', 'dossier' => 'array'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create([]);
    }
}
