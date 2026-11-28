<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.14 · Cierre diario de caja: ingresos (efectivo y transferencias), gastos (oficina y caja chica) y órdenes del día. */
class DailyClosing extends Model
{
    public const MONEY = ['transfer_income', 'cash_income', 'gross_income', 'office_expenses', 'petty_cash_expenses', 'fuel_expenses', 'total_expenses', 'balance'];

    /** 2.18 · Hasta esta hora del mismo día, quien cerró el turno puede reabrirlo. */
    public const SELF_REOPEN_UNTIL_HOUR = 19;

    public const TICKETS = ['tickets_opened', 'tickets_closed', 'tickets_pending', 'tickets_total'];

    protected $fillable = ['report_date', 'tickets_opened', 'tickets_closed', 'tickets_pending', 'tickets_total', 'transfer_income', 'cash_income',
        'gross_income', 'office_expenses', 'office_expenses_note', 'petty_cash_expenses', 'petty_cash_note', 'fuel_expenses', 'fuel_detail', 'total_expenses', 'balance', 'notes', 'incidents_detail', 'pending_detail', 'approved_by', 'approved_at', 'approval_note',
        'returned_by', 'returned_at', 'return_reason', 'return_response', 'responded_at', 'return_seen_at', 'status', 'version', 'created_by', 'updated_by',
        'closed_by', 'closed_at', 'reopened_by', 'reopened_at', 'sicf_reference', 'sicf_version', 'sicf_synced_at', 'legacy_id'];

    protected function casts(): array
    {
        return ['report_date' => 'date', 'closed_at' => 'datetime', 'reopened_at' => 'datetime', 'sicf_synced_at' => 'datetime', 'version' => 'integer',
            'sicf_version' => 'integer', 'fuel_detail' => 'array', 'incidents_detail' => 'array', 'pending_detail' => 'array', 'approved_at' => 'datetime',
            'returned_at' => 'datetime', 'responded_at' => 'datetime', 'return_seen_at' => 'datetime'] + array_fill_keys(self::MONEY, 'decimal:2') + array_fill_keys(self::TICKETS, 'integer');
    }

    /** Cerrado = terminado por quien hizo el cuadre; aprobado también está cerrado (2.19). */
    public function isClosed(): bool
    {
        return in_array($this->status, ['closed', 'approved', 'returned'], true);
    }

    /** 2.20 · Devuelto por quien revisa: el que hizo el cuadre solo comenta y lo reenvía (no cambia montos). */
    public function isReturned(): bool
    {
        return $this->status === 'returned';
    }

    public function canBeReturnedBy(User $user): bool
    {
        return $this->canBeApprovedBy($user);
    }

    public function canBeResentBy(User $user): bool
    {
        return $this->isReturned() && (int) $this->closed_by === (int) $user->id;
    }

    /** 2.20.1 · Tickets pendientes: los fijados al cerrar; si el cierre es anterior a 2.20, los de ahora. */
    public function pendingList(): array
    {
        $rows = $this->pending_detail;
        if ($rows === null || ($rows && ! isset($rows[0]['ticket']))) {
            $rows = \App\Domain\Cash\DailyClosingService::pending($this->report_date)['pending_detail'];
        }

        return $rows;
    }

    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /** 2.19 · Aprueba un gerente, encargado o superusuario; nunca quien hizo el cuadre, salvo un superusuario (queda anotado). */
    public function canBeApprovedBy(User $user): bool
    {
        return $this->status === 'closed' && $user->hasPermission('closing.approve')
            && ((int) $this->closed_by !== (int) $user->id || $user->isSuperuser());
    }

    /** Nombre completo de una persona del cierre: el de su ficha de empleado, si la tiene. */
    public static function fullName(?User $user): ?string
    {
        return $user ? ($user->employee?->fullName() ?: $user->label()) : null;
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** El SICF tiene la última versión cerrada. */
    public function inSicf(): bool
    {
        return $this->isClosed() && $this->sicf_version !== null && $this->sicf_version >= $this->version;
    }

    /**
     * 2.18 · Puede reabrir: un superusuario siempre; quien lo cerró, el mismo día antes de las 7:00 p. m.
     */
    public function canBeReopenedBy(User $user): bool
    {
        if (! $this->isClosed()) {
            return false;
        }
        if ($user->isSuperuser()) {
            return true;
        }
        if ($this->isApproved() || $this->isReturned()) {
            return false;   // aprobado o devuelto: solo un superusuario lo reabre
        }

        return $user->hasPermission('closing.manage') && (int) $this->closed_by === (int) $user->id
            && $this->report_date->isSameDay(today()) && now()->hour < self::SELF_REOPEN_UNTIL_HOUR;
    }

    /**
     * 2.18 · Novedades y observaciones completas: primero los incidentes reportados por los técnicos, luego una línea,
     * un espacio, y los comentarios de quien hizo el cierre.
     */
    public function fullNotes(): string
    {
        $lines = [];
        foreach ($this->incidents_detail ?? [] as $i) {
            $lines[] = '• '.$i['time'].' · '.$i['type'].' · '.$i['by'].': '.$i['title'].($i['text'] !== '' ? ' — '.$i['text'] : '').' ('.$i['status'].')';
        }
        $notes = trim((string) $this->notes);
        if ($lines === []) {
            return $notes;
        }

        return rtrim("Incidentes reportados por los técnicos:\n".implode("\n", $lines)."\n────────────────────\n\n".$notes);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DailyClosingEvent::class)->orderByDesc('id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
