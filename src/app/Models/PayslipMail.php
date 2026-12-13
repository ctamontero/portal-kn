<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.39 · Un comprobante de pago enviado (o por enviar) por correo a un empleado. */
class PayslipMail extends Model
{
    public const STATUSES = ['pending' => 'En cola', 'sending' => 'Enviando', 'sent' => 'Enviado', 'failed' => 'Falló', 'skipped' => 'No enviado'];

    protected $fillable = ['batch', 'employee_id', 'source', 'payslip_ref', 'period', 'concept', 'net', 'email', 'status', 'error', 'attempts', 'requested_by', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'net' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
