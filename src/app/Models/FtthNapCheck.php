<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.35 · Revisión de una caja NAP hecha por el técnico al cerrar una orden. */
class FtthNapCheck extends Model
{
    public const UPDATED_AT = null;

    public const STATES = ['free' => 'Libre', 'occupied' => 'Ocupado', 'damaged' => 'Dañado'];

    public const CONDITIONS = ['good' => 'Buena', 'open' => 'Abierta o sin tapa', 'damaged' => 'Dañada', 'wet' => 'Con humedad'];

    /** Lo que el técnico puede actualizar de la caja (se elige en Configuraciones → Órdenes y SLA). */
    public const FIELDS = ['ports' => 'Puertos disponibles (libre, ocupado o dañado)', 'condition' => 'Estado de la caja', 'notes' => 'Observaciones'];

    /** Puertos marcados por el técnico que no tienen un cliente registrado. */
    public const UNREGISTERED = '(ocupado sin registrar)';

    public const DAMAGED = '(puerto dañado)';

    protected $fillable = ['ftth_element_id', 'work_order_id', 'user_id', 'reported_ports', 'free_count', 'occupied_count', 'damaged_count',
        'condition', 'notes', 'discrepancies', 'resolved_at', 'resolved_by'];

    protected function casts(): array
    {
        return ['reported_ports' => 'array', 'discrepancies' => 'array', 'resolved_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'ftth_element_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pendingReview(): bool
    {
        return ! empty($this->discrepancies) && ! $this->resolved_at;
    }

    public function summary(): string
    {
        return "{$this->free_count} libre(s), {$this->occupied_count} ocupado(s)".($this->damaged_count ? ", {$this->damaged_count} dañado(s)" : '')
            .($this->condition ? ' · caja '.mb_strtolower(self::CONDITIONS[$this->condition] ?? $this->condition) : '');
    }
}
