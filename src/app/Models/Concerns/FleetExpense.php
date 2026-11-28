<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Gasto de flotilla con aprobación (combustible o mantenimiento) que luego toma el SICF. */
trait FleetExpense
{
    // 2.13 · los gastos erróneos no se borran: quedan eliminados (deleted_at, deleted_by, delete_reason) y auditados.
    use SoftDeletes;

    public const EXPENSE_STATUSES = ['pending' => 'Por aprobar', 'approved' => 'Aprobado', 'rejected' => 'Rechazado'];

    public const PAYMENTS = ['efectivo' => 'Efectivo', 'caja_chica' => 'Caja chica', 'transferencia' => 'Transferencia', 'credito' => 'A crédito'];

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function statusLabel(): string
    {
        return self::EXPENSE_STATUSES[$this->status] ?? $this->status;
    }

    public function paymentLabel(): string
    {
        return self::PAYMENTS[$this->payment] ?? $this->payment;
    }

    public function badge(): string
    {
        return ['approved' => 'ok', 'rejected' => 'bad'][$this->status] ?? 'warn';
    }
}
