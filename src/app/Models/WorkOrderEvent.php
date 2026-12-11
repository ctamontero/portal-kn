<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historia de la orden: solo inserción, igual que la auditoría. */
class WorkOrderEvent extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = [
        'imported' => 'Importada de DomISP',
        'created' => 'Creada',
        'assigned' => 'Asignada',
        'status_changed' => 'Cambio de estado',
        'note' => 'Nota',
        'step' => 'Paso completado',
        'evidence_added' => 'Evidencia',
        'remote_updated' => 'Actualizada en DomISP',
        'remote_closed' => 'Cerrada en DomISP',
        'remote_close_failed' => 'Cierre en DomISP pendiente',
        'ftth_connected' => 'Conectado a la NAP',
        'ftth_released' => 'Puerto de NAP liberado',
        'signed' => 'Firma del cliente',
        'client_absent' => 'Cliente no presente',
        'no_signature_approved' => 'Aprobada sin firma',
        'survey' => 'Encuesta de satisfacción',
        'nap_checked' => 'Caja NAP actualizada',
        'closed' => 'Cerrada por la oficina',
    ];

    protected $fillable = ['work_order_id', 'user_id', 'type', 'from_status', 'to_status', 'comment', 'details'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->type] ?? $this->type;
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La historia de la orden no se puede modificar.'));
        static::deleting(fn () => throw new LogicException('La historia de la orden no se puede borrar.'));
    }
}
