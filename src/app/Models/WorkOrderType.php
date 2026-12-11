<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkOrderType extends Model
{
    protected $fillable = ['slug', 'name', 'domisp_type', 'domisp_closable', 'sla_minutes', 'is_active', 'requires_signature'];

    protected function casts(): array
    {
        return ['domisp_closable' => 'boolean', 'is_active' => 'boolean', 'sla_minutes' => 'integer', 'requires_signature' => 'boolean'];
    }

    public function slaLabel(): string
    {
        $h = intdiv($this->sla_minutes, 60);

        return $h >= 24 && $h % 24 === 0 ? ($h / 24).' día(s)' : $h.' h';
    }
}
