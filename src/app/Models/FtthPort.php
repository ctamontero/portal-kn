<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Puerto de una NAP con el cliente conectado (historial: al liberarse queda «released»). */
class FtthPort extends Model
{
    protected $fillable = ['ftth_element_id', 'port', 'active_key', 'nic', 'client_name', 'work_order_id', 'status', 'notes',
        'connected_at', 'connected_by', 'released_at', 'released_by', 'release_reason'];

    protected function casts(): array
    {
        return ['port' => 'integer', 'connected_at' => 'datetime', 'released_at' => 'datetime'];
    }

    public static function key(int $elementId, int $port): string
    {
        return $elementId.'-'.$port;
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', 'active');
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(FtthElement::class, 'ftth_element_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function connector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
