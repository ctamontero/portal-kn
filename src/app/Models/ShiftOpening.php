<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.22 · Apertura del turno del día: ponches halados del ponchador y pase de lista de la secretaría. */
class ShiftOpening extends Model
{
    protected $fillable = ['shift_date', 'opened_by', 'opened_at', 'roll_taken_at', 'roll_by', 'clock_pulled_at', 'clock_result'];

    protected function casts(): array
    {
        return ['shift_date' => 'date', 'opened_at' => 'datetime', 'roll_taken_at' => 'datetime', 'clock_pulled_at' => 'datetime',
            'confirmed_at' => 'datetime', 'reopened_at' => 'datetime', 'petty_cash_open' => 'decimal:2', 'general_cash_open' => 'decimal:2'];
    }

    /** 2.30 · Se puede llenar: recién abierto y sin confirmar, o reabierto por un superusuario. */
    public function isEditable(): bool
    {
        return $this->confirmed_at === null || $this->reopened_at !== null;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null && $this->reopened_at === null;
    }

    /** 2.30 · Solo un superusuario, y solo turnos del mes en curso. */
    public function canReopen(?User $user): bool
    {
        return $user !== null && $user->isSuperuser() && $this->isConfirmed()
            && $this->shift_date->greaterThanOrEqualTo(today()->startOfMonth()) && $this->shift_date->lessThanOrEqualTo(today());
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(ShiftAttendance::class);
    }
}
