<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.25 · Foto de un elemento de la red (montaje, etiqueta, bandeja de empalmes…). */
class FtthPhoto extends Model
{
    protected $fillable = ['ftth_element_id', 'path', 'caption', 'latitude', 'longitude', 'user_id'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'ftth_element_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
