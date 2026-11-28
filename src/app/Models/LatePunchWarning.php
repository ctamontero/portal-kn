<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.22 · Aviso de ponche tarde (bandera roja): hora y ubicación del ponche; se muestra hasta que el técnico lo lee. */
class LatePunchWarning extends Model
{
    public const MESSAGE = 'USTED HA PONCHADO TARDE, SI ESTE COMPORTAMIENTO CONTINUA PODRIA SER AMONESTADO';

    protected $fillable = ['employee_id', 'user_id', 'attendance_mark_id', 'shift_date', 'punched_at', 'source', 'late', 'late_minutes',
        'after_roll', 'roll_at', 'roll_status', 'latitude', 'longitude', 'distance_m', 'place', 'acknowledged_at'];

    protected function casts(): array
    {
        return ['shift_date' => 'date', 'punched_at' => 'datetime', 'roll_at' => 'datetime', 'acknowledged_at' => 'datetime',
            'late' => 'boolean', 'after_roll' => 'boolean', 'latitude' => 'float', 'longitude' => 'float'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function mark(): BelongsTo
    {
        return $this->belongsTo(AttendanceMark::class, 'attendance_mark_id');
    }

    public function scopePendingFor(Builder $q, User $user): Builder
    {
        return $q->where('user_id', $user->id)->whereNull('acknowledged_at')->where('shift_date', '>=', today()->subDays(7));
    }

    /** Por qué se marcó: tarde, después del pase de lista, o ambas. */
    public function reasonText(): string
    {
        $parts = [];
        if ($this->late) {
            $parts[] = $this->late_minutes.' min después de su hora de entrada';
        }
        if ($this->after_roll && $this->roll_at) {
            $parts[] = 'después del pase de lista ('.$this->roll_at->format('h:i A').($this->roll_status === 'absent' ? ', marcado ausente' : '').')';
        }

        return implode(' y ', $parts);
    }

    public function mapsUrl(): ?string
    {
        return $this->latitude !== null ? 'https://www.google.com/maps/search/?api=1&query='.$this->latitude.','.$this->longitude : null;
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'title' => 'Ponche tarde', 'message' => self::MESSAGE, 'date' => $this->shift_date->toDateString(),
            'punched_at' => $this->punched_at->toIso8601String(), 'time' => $this->punched_at->format('h:i A'), 'reason' => $this->reasonText(),
            'place' => $this->place, 'latitude' => $this->latitude, 'longitude' => $this->longitude];
    }
}
