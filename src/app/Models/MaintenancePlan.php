<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** Mantenimiento programado por kilometraje y/o por tiempo (cambio de aceite, gomas, frenos…). */
class MaintenancePlan extends Model
{
    public const DUE_SOON_KM = 300;

    public const DUE_SOON_DAYS = 15;

    protected $fillable = ['vehicle_id', 'name', 'tasks', 'every_km', 'every_days', 'last_km', 'last_date', 'active', 'alerted_state', 'alerted_at'];

    protected function casts(): array
    {
        return ['last_date' => 'date', 'active' => 'boolean', 'every_km' => 'integer', 'every_days' => 'integer', 'last_km' => 'integer', 'alerted_at' => 'datetime'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function nextKm(): ?int
    {
        return $this->every_km ? (int) ($this->last_km ?? 0) + $this->every_km : null;
    }

    public function nextDate(): ?Carbon
    {
        return $this->every_days && $this->last_date ? $this->last_date->copy()->addDays($this->every_days) : null;
    }

    /** overdue | soon | ok */
    public function state(?int $odometer = null): string
    {
        $odometer ??= $this->vehicle?->odometer_km ?? 0;
        $km = $this->nextKm();
        $date = $this->nextDate();
        if (($km !== null && $odometer >= $km) || ($date && $date->lte(today()))) {
            return 'overdue';
        }
        if (($km !== null && $odometer >= $km - self::DUE_SOON_KM) || ($date && $date->lte(today()->addDays(self::DUE_SOON_DAYS)))) {
            return 'soon';
        }

        return 'ok';
    }

    public function dueText(): string
    {
        return collect([$this->nextKm() ? number_format($this->nextKm()).' km' : null, $this->nextDate()?->format('d/m/Y')])->filter()->implode(' o ') ?: '—';
    }
}
