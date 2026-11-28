<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solicitud de permiso o vacaciones (2.6). La aprueba un encargado, gerente o superusuario. */
class LeaveRequest extends Model
{
    public const TYPES = [
        'vacaciones' => 'Vacaciones',
        'permiso_personal' => 'Permiso personal',
        'licencia_medica' => 'Licencia médica',
        'otro' => 'Otro permiso',
    ];

    public const STATUSES = [
        'pending' => 'Pendiente',
        'approved' => 'Aprobada',
        'rejected' => 'Rechazada',
        'cancelled' => 'Cancelada',
    ];

    protected $fillable = ['employee_id', 'user_id', 'type', 'start_date', 'end_date', 'days', 'reason', 'status',
        'decided_by', 'decided_at', 'decision_note', 'cancelled_at', 'earned_from', 'earned_to', 'requested_start_date', 'requested_end_date', 'requested_days'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'earned_from' => 'date',
            'earned_to' => 'date',
            'requested_start_date' => 'date',
            'requested_end_date' => 'date',
            'days' => 'integer',
            'decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function badge(): string
    {
        return match ($this->status) {
            'approved' => 'ok',
            'rejected' => 'bad',
            'cancelled' => 'off',
            default => 'warn',
        };
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'type' => $this->type, 'type_label' => $this->typeLabel(),
            'start_date' => $this->start_date?->toDateString(), 'end_date' => $this->end_date?->toDateString(),
            'days' => $this->days, 'reason' => $this->reason,
            'status' => $this->status, 'status_label' => $this->statusLabel(),
            'decided_by' => $this->decider?->label(), 'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_note' => $this->decision_note, 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** 2.15 · «Correspondientes al año trabajado del 01/10/2025 al 30/09/2026». */
    public function earnedLabel(): ?string
    {
        return $this->earned_from && $this->earned_to
            ? 'Año trabajado del '.$this->earned_from->format('d/m/Y').' al '.$this->earned_to->format('d/m/Y') : null;
    }

    /**
     * 2.16 · Carta de respuesta: aprobacion (en la fecha de inicio pedida), diferida (aprobada para otra fecha de inicio) o denegacion.
     * null si aún no hay decisión.
     */
    public function letterKind(): ?string
    {
        if ($this->type !== 'vacaciones' || ! in_array($this->status, ['approved', 'rejected'], true)) {
            return null;
        }
        if ($this->status === 'rejected') {
            return 'denegacion';
        }
        // el empleado pide una fecha de inicio: si se aprueba ese mismo día es aprobación (aunque el fin se recalcule por feriados)
        return ($this->requested_start_date ?? $this->start_date)->isSameDay($this->start_date) ? 'aprobacion' : 'diferida';
    }
}
