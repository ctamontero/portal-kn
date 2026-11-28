<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Horario semanal: días 1 (lunes) a 7 (domingo) con hora de entrada y salida. Un día sin horario es libre. */
class WorkSchedule extends Model
{
    public const DAY_NAMES = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    protected $fillable = ['name', 'days', 'is_default'];

    protected function casts(): array
    {
        return ['days' => 'array', 'is_default' => 'boolean'];
    }

    public static function default(): ?self
    {
        return self::query()->where('is_default', true)->first() ?? self::query()->orderBy('id')->first();
    }

    /** @return array{start: Carbon, end: Carbon}|null */
    public function shiftOn(Carbon $date): ?array
    {
        $d = $this->days[(string) $date->dayOfWeekIso] ?? null;
        if (! is_array($d) || empty($d['start']) || empty($d['end'])) {
            return null;
        }

        return ['start' => $date->copy()->setTimeFromTimeString($d['start']), 'end' => $date->copy()->setTimeFromTimeString($d['end'])];
    }

    public function summary(): string
    {
        return collect(self::DAY_NAMES)->map(fn ($n, $k) => isset($this->days[(string) $k]['start'])
            ? mb_substr($n, 0, 3).' '.$this->days[(string) $k]['start'].'–'.$this->days[(string) $k]['end'] : null)->filter()->implode(' · ') ?: 'Sin días laborables';
    }
}
