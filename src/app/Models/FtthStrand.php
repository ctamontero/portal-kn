<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.25 · Hilo de un cable (número, tubo y color TIA-598) y a dónde va. */
class FtthStrand extends Model
{
    public const STATUSES = ['free' => 'Libre', 'used' => 'En uso', 'reserved' => 'Reservado', 'damaged' => 'Dañado'];

    protected $fillable = ['cable_id', 'number', 'tube', 'status', 'destination', 'notes', 'updated_by'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'tube' => 'integer'];
    }

    public function cable(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'cable_id');
    }

    /** Posición del hilo dentro de su tubo (1..12). */
    public function position(): int
    {
        $per = FtthElement::fibersPerTube((int) ($this->cable?->fiber_count ?? 12));

        return (($this->number - 1) % $per) + 1;
    }

    public function colorName(): string
    {
        return FtthElement::fiberColor($this->position())[0];
    }

    public function colorHex(): string
    {
        return FtthElement::fiberColor($this->position())[1];
    }

    public function tubeColorName(): string
    {
        return FtthElement::fiberColor($this->tube)[0];
    }

    public function tubeColorHex(): string
    {
        return FtthElement::fiberColor($this->tube)[1];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
