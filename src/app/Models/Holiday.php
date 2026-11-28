<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Feriado o día no laborable de la empresa (lo registra la oficina). */
class Holiday extends Model
{
    protected $fillable = ['date', 'name', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
