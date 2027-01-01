<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Orden de trabajo de campo (Fase 3). */
class WorkOrder extends Model
{
    use HasFactory;

    public const STATUSES = [
        'pending' => 'Pendiente',
        'assigned' => 'Asignada',
        'en_route' => 'En camino',
        'in_progress' => 'En trabajo',
        'postponed' => 'Pospuesta',
        'completed' => 'Completada',
        'cancelled' => 'Cancelada',
    ];

    public const OPEN = ['pending', 'assigned', 'en_route', 'in_progress', 'postponed'];

    /** Avance de campo: un solo paso posible desde cada estado (sin saltos). */
    public const FIELD_FLOW = [
        'assigned' => ['en_route'],
        'en_route' => ['in_progress'],
        'in_progress' => [],
    ];

    /** Pasos que ve el técnico, en orden. */
    public const STEPS = [
        'en_route' => 'Marcar «En camino»',
        'in_progress' => 'Marcar «En trabajo»',
        'evidence' => 'Subir evidencias',
        'resolution' => 'Qué se hizo',
        'complete' => 'Completar orden',
    ];

    protected $fillable = [
        'code', 'work_order_type_id', 'source', 'domisp_order_id', 'domisp_status', 'nic', 'client_name', 'client_phone',
        'address', 'zone', 'plan_name', 'latitude', 'longitude', 'location_reference', 'title', 'description', 'status',
        'priority', 'assigned_employee_id', 'assigned_at', 'opened_at', 'due_at', 'started_at', 'completed_at', 'resolution',
        'postponed_until', 'postpone_reason', 'status_before_postpone', 'evidence_confirmed_at', 'resolution_saved_at',
        'step_at', 'remote_close_state', 'remote_close_error', 'remote_synced_at',
        'remote_payload', 'created_by',
        // 2.32
        'en_route_at', 'postponed_at', 'signature_path', 'signer_name', 'signed_at', 'client_absent_reason',
        'no_signature_approved_at', 'no_signature_approved_by', 'alert_sent_at',
        'brigade_id',   // 2.33
        'survey_status', 'survey_attempts',   // 2.34
        'closed_at', 'closed_by',   // 2.36
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime', 'opened_at' => 'datetime', 'due_at' => 'datetime', 'started_at' => 'datetime',
            'completed_at' => 'datetime', 'remote_synced_at' => 'datetime', 'postponed_until' => 'date',
            'evidence_confirmed_at' => 'datetime', 'resolution_saved_at' => 'datetime', 'step_at' => 'datetime',
            'remote_payload' => 'array', 'latitude' => 'float', 'longitude' => 'float',
            'en_route_at' => 'datetime', 'postponed_at' => 'datetime', 'signed_at' => 'datetime',
            'no_signature_approved_at' => 'datetime', 'alert_sent_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    /** 2.52 · Contrato (instalación) u hoja de servicio técnico (soporte). */
    public function document(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(WorkOrderDocument::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(WorkOrderType::class, 'work_order_type_id');
    }

    /** 2.10 · Puerto de NAP donde quedó conectado el cliente de esta orden. */
    public function ftthPort(): HasOne
    {
        return $this->hasOne(FtthPort::class)->where('status', 'active');
    }

    public function isInstallation(): bool
    {
        return $this->type?->slug === 'instalacion';
    }

    /** 2.33 · Compañeros de la brigada que van con el técnico principal (también ven y trabajan la orden). */
    public function members(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'work_order_members');
    }

    /** 2.34 · Encuesta de satisfacción del cliente. */
    public function survey(): HasOne
    {
        return $this->hasOne(OrderSurvey::class);
    }

    public function brigade(): BelongsTo
    {
        return $this->belongsTo(Brigade::class);
    }

    /** ¿Trabaja esta orden ese empleado (principal o compañero)? */
    public function hasWorker(?int $employeeId): bool
    {
        if (! $employeeId) {
            return false;
        }

        return $this->assigned_employee_id === $employeeId
            || ($this->relationLoaded('members') ? $this->members->contains('id', $employeeId) : $this->members()->whereKey($employeeId)->exists());
    }

    /** Órdenes de un empleado: como técnico principal o como compañero de brigada. */
    public function scopeForEmployee($query, ?int $employeeId)
    {
        $id = $employeeId ?: 0;

        return $query->where(fn ($q) => $q->where('assigned_employee_id', $id)
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('work_order_members')
                ->whereColumn('work_order_members.work_order_id', 'work_orders.id')->where('work_order_members.employee_id', $id)));
    }

    /** «Juan Pérez + Pedro Díaz» */
    public function crewLabel(): ?string
    {
        if (! $this->technician) {
            return null;
        }

        return collect([$this->technician->fullName()])->concat($this->members->map->fullName())->implode(' + ');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(WorkOrderEvent::class)->orderByDesc('id');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(WorkOrderEvidence::class)->orderBy('id');
    }

    /** 2.36 · Completada por el técnico y todavía sin cerrar por la oficina. */
    public function awaitsClose(): bool
    {
        return $this->status === 'completed' && $this->closed_at === null;
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** 2.32 · ¿Este tipo de orden pide la firma del cliente? */
    public function needsSignature(): bool
    {
        return (bool) ($this->type?->requires_signature ?? true);
    }

    /**
     * 2.32 · Estado de la firma: signed (firmó), absent (cliente no presente, por aprobar), approved (sin firma, aprobado
     * por la oficina), missing (falta) o not_required (el tipo no la pide).
     */
    public function signatureState(): string
    {
        return match (true) {
            $this->signature_path !== null => 'signed',
            $this->client_absent_reason !== null => $this->no_signature_approved_at ? 'approved' : 'absent',
            ! $this->needsSignature() => 'not_required',
            default => 'missing',
        };
    }

    public function signatureReady(): bool
    {
        return in_array($this->signatureState(), ['signed', 'absent', 'approved', 'not_required'], true);
    }

    /** Sin firma por cliente no presente y todavía sin aprobar por la oficina. */
    public function awaitsNoSignatureApproval(): bool
    {
        return $this->signatureState() === 'absent';
    }

    public function noSignatureApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'no_signature_approved_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** 2.8 · El técnico ve sus órdenes abiertas; las cerradas solo hasta la medianoche del día en que se cerraron. */
    public function visibleToTechnician(): bool
    {
        return $this->isOpen() || ($this->completed_at && $this->completed_at->gte(today()));
    }

    public function scopeTechnicianVisible($query)
    {
        return $query->where(fn ($w) => $w->whereIn('status', self::OPEN)->orWhere('completed_at', '>=', today()));
    }

    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->status !== 'postponed' && $this->due_at && $this->due_at->isPast();
    }

    /**
     * Paso de campo actual: en_route, in_progress, evidence, resolution, complete,
     * o pending (sin técnico), postponed, done.
     */
    public function fieldStep(): string
    {
        return match ($this->status) {
            'pending' => 'pending',
            'assigned' => 'en_route',
            'en_route' => 'in_progress',
            'in_progress' => ! $this->evidence_confirmed_at ? 'evidence' : (! $this->resolution_saved_at ? 'resolution' : 'complete'),
            'postponed' => 'postponed',
            default => 'done',
        };
    }

    /**
     * El técnico ve dirección, teléfono, mapa y datos técnicos solo desde que marca «En camino».
     * Antes ve nombre, NIC y el trabajo.
     */
    public function locationRevealed(): bool
    {
        $status = $this->status === 'postponed' ? $this->status_before_postpone : $this->status;

        return in_array($status, ['en_route', 'in_progress', 'completed'], true);
    }

    /** Número del paso actual (1–5) o null. Una orden pospuesta conserva el paso donde quedó. */
    public function stepNumber(): ?int
    {
        $step = $this->fieldStep();
        if ($step === 'postponed' && $this->status_before_postpone) {
            $step = (clone $this)->forceFill(['status' => $this->status_before_postpone])->fieldStep();
        }
        $i = array_search($step, array_keys(self::STEPS), true);

        return $i === false ? null : $i + 1;
    }

    /** Enlace que abre Google Maps (app en el teléfono): coordenadas si hay; si no, la dirección. */
    public function mapsQuery(): ?string
    {
        if ($this->latitude !== null && $this->longitude !== null) {
            return $this->latitude.','.$this->longitude;
        }
        $text = trim(implode(', ', array_filter([$this->location_reference ?: $this->address, $this->zone])));

        return $text !== '' ? $text : null;
    }

    public function directionsUrl(): ?string
    {
        $q = $this->mapsQuery();

        return $q ? 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($q) : null;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function mapsUrl(): ?string
    {
        $q = $this->mapsQuery();

        return $q ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($q) : null;
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', self::OPEN);
    }

    /** En ejecución: asignada a un técnico y en marcha (asignada, en camino o en trabajo), vencida o no. */
    public function scopeInExecution($query)
    {
        return $query->whereNotNull('assigned_employee_id')->whereIn('status', ['assigned', 'en_route', 'in_progress']);
    }

    public function scopeOverdue($query)
    {
        return $query->whereIn('status', array_diff(self::OPEN, ['postponed']))->whereNotNull('due_at')->where('due_at', '<', now());
    }
}
