<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.11 · Solicitud que llega desde el sitio público (servicio nuevo, contacto o soporte). */
class SiteRequest extends Model
{
    public const KINDS = ['service' => 'Servicio nuevo', 'contact' => 'Contacto', 'support' => 'Soporte'];

    public const STATUSES = ['new' => 'Nueva', 'contacted' => 'Contactado', 'converted' => 'Instalación agendada', 'discarded' => 'Descartada'];

    public const COVERAGE = ['available' => 'Hay servicio', 'coverage' => 'Zona de cobertura', 'nearby' => 'Red cercana', 'outside' => 'Sin red cerca'];

    protected $fillable = ['code', 'kind', 'name', 'phone', 'email', 'address', 'plan', 'message', 'latitude', 'longitude', 'coverage',
        'status', 'notes', 'handled_by', 'handled_at', 'ip'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'handled_at' => 'datetime'];
    }

    public static function nextCode(): string
    {
        $n = (int) self::query()->max('id') + 1;

        return 'WEB-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function badge(): string
    {
        return ['new' => 'warn', 'contacted' => 'ok', 'converted' => 'ok', 'discarded' => 'off'][$this->status] ?? 'off';
    }
}
