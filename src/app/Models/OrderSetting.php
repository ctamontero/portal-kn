<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 2.32 · Configuración de órdenes y SLA (una sola fila): alerta «sin salir», recordatorios y horario laboral. */
class OrderSetting extends Model
{
    protected $fillable = ['unstarted_hours', 'reminder_minutes', 'business_hours_only', 'survey_enabled', 'survey_close_hours', 'nap_check_mode', 'nap_check_fields'];

    protected function casts(): array
    {
        return ['unstarted_hours' => 'integer', 'reminder_minutes' => 'integer', 'business_hours_only' => 'boolean', 'survey_enabled' => 'boolean', 'survey_close_hours' => 'integer', 'nap_check_fields' => 'array'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create([]);
    }

    /** 2.35 · Qué puede actualizar el técnico de la caja NAP (por omisión, solo los puertos). */
    public function napFields(): array
    {
        return array_values(array_intersect(array_keys(FtthNapCheck::FIELDS), $this->nap_check_fields ?? ['ports'])) ?: ['ports'];
    }
}
