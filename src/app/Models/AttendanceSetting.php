<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\IpUtils;

/** Configuración de asistencia (una sola fila): oficina, radio, redes de la oficina y tolerancia. */
class AttendanceSetting extends Model
{
    protected $fillable = ['office_name', 'latitude', 'longitude', 'radius_m', 'max_accuracy_m', 'office_networks', 'tolerance_minutes', 'clock_ip', 'clock_port', 'clock_protocol', 'clock_comm_key', 'updated_by',
        'shift_require_all', 'shift_require_cash', 'shift_petty_default', 'shift_general_default'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'radius_m' => 'integer', 'max_accuracy_m' => 'integer', 'tolerance_minutes' => 'integer', 'clock_port' => 'integer', 'clock_comm_key' => 'integer',
            'shift_require_all' => 'boolean', 'shift_require_cash' => 'boolean', 'shift_petty_default' => 'decimal:2', 'shift_general_default' => 'decimal:2'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create([]);
    }

    /** 2.22 · Ponchador en la red (ZKTeco) configurado. */
    public function hasClock(): bool
    {
        return filter_var((string) $this->clock_ip, FILTER_VALIDATE_IP) !== false;
    }

    public function hasLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /** @return array<int, string> */
    public function networks(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $this->office_networks) ?: [])));
    }

    public function isOfficeIp(?string $ip): bool
    {
        $nets = $this->networks();

        return $ip && $nets && IpUtils::checkIp($ip, $nets);
    }

    /** Distancia en metros (Haversine) desde la oficina. */
    public function distanceTo(float $lat, float $lng): int
    {
        $r = 6371000;
        $dLat = deg2rad($lat - $this->latitude);
        $dLng = deg2rad($lng - $this->longitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($this->latitude)) * cos(deg2rad($lat)) * sin($dLng / 2) ** 2;

        return (int) round(2 * $r * asin(min(1, sqrt($a))));
    }
}
