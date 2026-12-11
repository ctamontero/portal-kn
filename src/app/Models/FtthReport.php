<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.38 · Reporte FTTH del técnico (desde la factibilidad en la app): una NAP existente o una nueva, para que el administrador la revise. */
class FtthReport extends Model
{
    public const KINDS = ['update' => 'Actualizar NAP', 'new' => 'NAP nueva'];

    public const STATUSES = ['pending' => 'Por revisar', 'approved' => 'Aprobado', 'rejected' => 'Rechazado'];

    public const DAMAGE = [
        'no_lid' => 'Sin tapa o tapa rota', 'wet' => 'Humedad', 'connector' => 'Conector o adaptador dañado',
        'loose' => 'Caja caída o floja', 'pole' => 'Poste dañado', 'other' => 'Otro',
    ];

    public const POWER_LEVELS = ['alta' => 'Alta', 'buena' => 'Buena', 'limite' => 'En el límite', 'baja' => 'Baja'];

    protected $fillable = ['client_uuid', 'kind', 'ftth_element_id', 'user_id', 'employee_id', 'nap_name', 'latitude', 'longitude', 'gps_accuracy_m',
        'total_ports', 'free_ports', 'ports', 'splitter', 'damage', 'damage_notes', 'power_dbm', 'power_level', 'feed_hint', 'notes', 'photo_path',
        'status', 'reviewed_by', 'reviewed_at', 'review_note', 'result_element_id'];

    protected function casts(): array
    {
        return ['ports' => 'array', 'damage' => 'array', 'latitude' => 'float', 'longitude' => 'float', 'power_dbm' => 'float', 'reviewed_at' => 'datetime'];
    }

    /** Potencia medida → alta (más de −8 dBm), buena (−8 a −25), límite (−25 a −27) o baja (menos de −27). */
    public static function powerLevel(?float $dbm): ?string
    {
        return match (true) {
            $dbm === null => null,
            $dbm > -8 => 'alta',
            $dbm >= -25 => 'buena',
            $dbm >= -27 => 'limite',
            default => 'baja',
        };
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'ftth_element_id');
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'result_element_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isDamaged(): bool
    {
        return ! empty($this->damage);
    }

    public function damageLabel(): string
    {
        return collect($this->damage ?? [])->map(fn ($d) => self::DAMAGE[$d] ?? $d)->implode(', ');
    }

    public function reporterName(): string
    {
        return $this->employee?->fullName() ?? $this->user?->name ?? '—';
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'kind_label' => self::KINDS[$this->kind] ?? $this->kind,
            'nap' => $this->nap_name ?: $this->element?->label(), 'status' => $this->status, 'status_label' => self::STATUSES[$this->status] ?? $this->status,
            'review_note' => $this->review_note, 'created_at' => $this->created_at?->format('d/m/Y h:i A'),
        ];
    }
}
