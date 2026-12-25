<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Ficha operativa del empleado (Fase 2). Sin salario, banco ni TSS:
 * eso es del SICF-RD, enlazado por cédula y sicf_employee_id.
 */
class Employee extends Model
{
    use HasFactory;

    public const STATUSES = [
        'active' => 'Activo',
        'suspended' => 'Suspendido',
        'inactive' => 'Inactivo',
        'terminated' => 'Desvinculado',
    ];

    public const DOCUMENT_TYPES = [
        'cedula' => 'Cédula',
        'pasaporte' => 'Pasaporte',
        'otro' => 'Otro',
    ];

    /** Campos que solo ve quien tiene employees.view_personal. */
    public const PERSONAL_FIELDS = ['document_type', 'document_number', 'phone', 'email', 'address', 'notes'];

    protected $fillable = [
        'code', 'first_name', 'last_name', 'document_type', 'document_number', 'phone', 'email',
        'address', 'position_title', 'job_position_id', 'department', 'hire_date', 'status', 'termination_date', 'notes',
        'legacy_employee_id', 'sicf_employee_id', 'sicf_linked_at', 'work_schedule_id', 'attendance_code',
    ];

    /** 2.33 · el PIN de ponche (cifrado) nunca sale en respuestas */
    protected $hidden = ['punch_pin'];

    protected function casts(): array
    {
        return [
            'punch_pin_locked_until' => 'datetime',
            'fleet_at' => 'datetime',
            'hire_date' => 'date',
            'termination_date' => 'date',
            'sicf_linked_at' => 'datetime',
            'punches' => 'boolean',
            'shift_visible' => 'boolean',
        ];
    }

    /** 2.37 · Flota que usa hoy en Kamsys Agents (etiqueta del teléfono en Kamsys MDM), o null. */
    public function fleetToday(): ?string
    {
        return $this->fleet_label && $this->fleet_at?->isToday() ? $this->fleet_label : null;
    }

    /**
     * 2.37 · Número para escribirle por WhatsApp: el de la flota que está usando ahora en Kamsys Agents (si la etiqueta del
     * teléfono trae el número), y si no, el teléfono de su ficha. Formato internacional (1809…), o null.
     */
    public function whatsappNumber(): ?string
    {
        return \App\Integration\WhatsApp\WhatsAppClient::normalize($this->fleetToday())
            ?? \App\Integration\WhatsApp\WhatsAppClient::normalize($this->phone);
    }

    /** Enlace wa.me para escribirle (con texto opcional), o null si no hay número. */
    public function whatsappLink(string $text = ''): ?string
    {
        $n = $this->whatsappNumber();

        return $n ? 'https://wa.me/'.$n.($text !== '' ? '?text='.rawurlencode($text) : '') : null;
    }

    public function hasPunchPin(): bool
    {
        return $this->punch_pin !== null;
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** 00112345678 → 001-1234567-8 */
    public function formattedDocument(): ?string
    {
        $doc = (string) $this->document_number;
        if ($this->document_type === 'cedula' && preg_match('/^\d{11}$/', $doc)) {
            return substr($doc, 0, 3).'-'.substr($doc, 3, 7).'-'.substr($doc, 10, 1);
        }

        return $doc !== '' ? $doc : null;
    }

    /** Solo letras y dígitos; la cédula se guarda sin guiones. */
    public static function normalizeDocument(?string $value): ?string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return $clean === '' ? null : $clean;
    }

    /** 2.7 · Horario de trabajo (si no tiene, se usa el horario por omisión). */
    public function workSchedule(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class);
    }

    public function schedule(): ?WorkSchedule
    {
        return $this->workSchedule ?? WorkSchedule::default();
    }

    public function attendanceMarks(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AttendanceMark::class);
    }

    /** 2.46 · Perfiles de estilo de trabajo (de la selección y de seguimientos). */
    /** 2.47 · perfil de puesto (modelo de la posición) */
    public function jobPosition(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(JobPosition::class);
    }

    public function workProfiles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(WorkProfile::class)->orderByDesc('id');
    }
}
