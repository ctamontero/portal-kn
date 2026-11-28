<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 2.11 · Contenido editable del sitio público (una sola fila). */
class SiteSetting extends Model
{
    public const DEFAULTS = [
        'company' => 'Kamsys Network',
        'legal_name' => 'Soluciones Liven, S.R.L.',
        'tagline' => 'Internet por fibra óptica en Andrés, Boca Chica y alrededores.',
        'intro' => 'Conexión estable, soporte local y técnicos que llegan rápido. Consulte si hay cobertura en su casa y solicite su servicio en minutos.',
        'phone' => '',
        'whatsapp' => '',
        'email' => '',
        'address' => 'Andrés, Boca Chica, República Dominicana',
        'hours' => 'Lunes a sábado, 8:00 a. m. a 6:00 p. m.',
        'plans' => [
            ['name' => 'Hogar 30', 'speed' => '30 Mbps', 'price' => '', 'features' => 'Fibra hasta su casa · Router Wi-Fi incluido'],
            ['name' => 'Hogar 60', 'speed' => '60 Mbps', 'price' => '', 'features' => 'Ideal para streaming y teletrabajo'],
            ['name' => 'Hogar 100', 'speed' => '100 Mbps', 'price' => '', 'features' => 'Para familias y varios equipos a la vez'],
        ],
        'services' => 'Internet por fibra (FTTH) · Radioenlace · Cámaras de seguridad (CCTV)',
        'coverage_text' => 'Indique su ubicación para saber si llegamos a su casa.',
    ];

    protected $fillable = ['enabled', 'content', 'updated_by'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'content' => 'array'];
    }

    public static function current(): self
    {
        $s = self::query()->orderBy('id')->first() ?? new self(['enabled' => false, 'content' => []]);
        $s->content = array_replace(self::DEFAULTS, $s->content ?? []);

        return $s;
    }
}
