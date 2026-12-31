<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Marcaje de asistencia. Nunca se borra ni se cambia: solo se anula (con motivo y quién).
 * type: in (entrada), out (salida), punch (del reloj: el primero del día es la entrada y el último la salida).
 */
class AttendanceMark extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['in' => 'Entrada', 'out' => 'Salida', 'punch' => 'Marca del reloj'];

    public const SOURCES = ['app' => 'App', 'web' => 'Portal', 'reloj' => 'Reloj', 'manual' => 'Manual', 'turno' => 'Pase de lista', 'auto' => 'Salida automática'];

    protected $fillable = ['employee_id', 'user_id', 'type', 'marked_at', 'source', 'latitude', 'longitude', 'accuracy_m',
        'distance_m', 'ip', 'photo_path', 'note', 'import_id', 'voided_at', 'voided_by', 'void_reason', 'approval', 'reviewed_by', 'reviewed_at', 'review_note',
        'partner_employee_id'];

    protected function casts(): array
    {
        return ['marked_at' => 'datetime', 'voided_at' => 'datetime', 'reviewed_at' => 'datetime', 'created_at' => 'datetime', 'latitude' => 'float', 'longitude' => 'float'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function scopeValid(Builder $q): Builder
    {
        // 2.15 · lo registrado por la secretaría cuenta solo después de aprobado
        return $q->whereNull('voided_at')->where(fn ($w) => $w->whereNull('approval')->orWhere('approval', 'approved'));
    }

    public function scopePendingApproval(Builder $q): Builder
    {
        return $q->whereNull('voided_at')->where('approval', 'pending');
    }

    public function reviewer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approvalLabel(): ?string
    {
        return ['pending' => 'Por aprobar', 'approved' => 'Aprobado', 'rejected' => 'Rechazado'][$this->approval] ?? null;
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? $this->source;
    }

    public function mapsUrl(): ?string
    {
        return $this->latitude !== null ? 'https://www.google.com/maps/search/?api=1&query='.$this->latitude.','.$this->longitude : null;
    }

    protected static function booted(): void
    {
        static::updating(function (AttendanceMark $m) {
            // 2.15 · además de anular, un marcaje por aprobar se aprueba o rechaza una sola vez
            $allowed = ['voided_at', 'voided_by', 'void_reason'];
            if ($m->getOriginal('approval') === 'pending') {
                $allowed = array_merge($allowed, ['approval', 'reviewed_by', 'reviewed_at', 'review_note']);
            }
            if (array_diff(array_keys($m->getDirty()), $allowed) || $m->getOriginal('voided_at')) {
                throw new LogicException('Un marcaje no se modifica: solo se anula una vez, con motivo.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los marcajes no se borran.'));
    }

    /** 2.33 · Ponchado desde el teléfono de un compañero (con el PIN): quien prestó el teléfono. */
    public function partner(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Employee::class, 'partner_employee_id');
    }
}
