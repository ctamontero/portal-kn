<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.25 · Empalme dentro de una caja, mufa, ODF o NAP: hilo de entrada → hilo de salida, con su pérdida. */
class FtthSplice extends Model
{
    public const KINDS = ['fusion' => 'Fusión', 'mecanico' => 'Mecánico', 'conector' => 'Conector / pigtail', 'splitter' => 'Splitter'];

    protected $fillable = ['ftth_element_id', 'kind', 'in_cable_id', 'in_strand', 'out_cable_id', 'out_strand', 'tray', 'loss_db', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['in_strand' => 'integer', 'out_strand' => 'integer', 'tray' => 'integer', 'loss_db' => 'float'];
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'ftth_element_id');
    }

    public function inCable(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'in_cable_id');
    }

    public function outCable(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'out_cable_id');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
