<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ajustes del mapa FTTH (una sola fila): centro, zoom y radios de factibilidad. */
class FtthSetting extends Model
{
    protected $fillable = ['center_lat', 'center_lng', 'zoom', 'default_service_radius_m', 'nearby_radius_m', 'feeders', 'updated_by'];

    protected function casts(): array
    {
        return ['center_lat' => 'float', 'center_lng' => 'float', 'zoom' => 'integer',
            'default_service_radius_m' => 'integer', 'nearby_radius_m' => 'integer', 'dossier' => 'array', 'feeders' => 'array'];
    }

    /** 2.40 · Troncales (feeder) configuradas: [no => ['no' => 1, 'name' => 'F1', 'strands' => 12]]. */
    public function feederList(): array
    {
        $out = [];

        foreach ((array) $this->feeders as $f) {
            if (isset($f['no'])) {
                $out[(int) $f['no']] = ['no' => (int) $f['no'], 'name' => (string) ($f['name'] ?? 'F'.$f['no']), 'strands' => (int) ($f['strands'] ?? 12)];
            }
        }
        ksort($out);

        return $out;
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create([]);
    }
}
