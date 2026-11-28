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
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime', 'opened_at' => 'datetime', 'due_at' => 'datetime', 'started_at' => 'datetime',
            'completed_at' => 'datetime', 'remote_synced_at' => 'datetime', 'postponed_until' => 'date',
            'evidence_confirmed_at' => 'datetime', 'resolution_saved_at' => 'datetime', 'step_at' => 'datetime',
            'remote_payload' => 'array', 'latitude' => 'float', 'longitude' => 'float',
        ];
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
