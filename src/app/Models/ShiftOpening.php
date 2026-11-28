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
        return ['shift_date' => 'date', 'opened_at' => 'datetime', 'roll_taken_at' => 'datetime', 'clock_pulled_at' => 'datetime'];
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
