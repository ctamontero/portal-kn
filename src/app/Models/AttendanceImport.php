<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Archivo importado del reloj biométrico (resumen; las marcas quedan en attendance_marks). */
class AttendanceImport extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'file_name', 'sha256', 'lines', 'imported', 'duplicates', 'unknown_codes', 'invalid'];

    protected function casts(): array
    {
        return ['unknown_codes' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
