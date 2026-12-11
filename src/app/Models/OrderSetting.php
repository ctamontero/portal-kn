<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 2.32 · Configuración de órdenes y SLA (una sola fila): alerta «sin salir», recordatorios y horario laboral. */
class OrderSetting extends Model
{
    protected $fillable = ['unstarted_hours', 'reminder_minutes', 'business_hours_only'];

    protected function casts(): array
    {
        return ['unstarted_hours' => 'integer', 'reminder_minutes' => 'integer', 'business_hours_only' => 'boolean'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create([]);
    }
}
