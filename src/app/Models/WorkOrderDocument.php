<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.52 · Contrato (instalaciones) u hoja de servicio técnico (soporte) de una orden, con los datos que se llenaron y la firma. */
class WorkOrderDocument extends Model
{
    public const KINDS = ['contract' => 'Contrato de servicio', 'support' => 'Hoja de servicio técnico'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'company' => 'array', 'signed_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
