<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Capa del mapa FTTH (normalmente, un archivo o carpeta de Google Earth). */
class FtthLayer extends Model
{
    protected $fillable = ['name', 'color', 'visible', 'notes'];

    protected function casts(): array
    {
        return ['visible' => 'boolean'];
    }

    public function elements(): HasMany
    {
        return $this->hasMany(FtthElement::class);
    }
}
