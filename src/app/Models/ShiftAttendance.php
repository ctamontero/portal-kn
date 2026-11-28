<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.22 · Pase de lista: presente (con su hora de entrada) o ausente. */
class ShiftAttendance extends Model
{
    protected $table = 'shift_attendance';

    protected $fillable = ['shift_opening_id', 'employee_id', 'status', 'entry_at', 'attendance_mark_id', 'recorded_by', 'recorded_at'];

    protected function casts(): array
    {
        return ['entry_at' => 'datetime', 'recorded_at' => 'datetime'];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ShiftOpening::class, 'shift_opening_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function isPresent(): bool
    {
        return $this->status === 'present';
    }
}
