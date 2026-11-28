<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderEvidence extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'work_order_evidence';

    protected $fillable = ['work_order_id', 'user_id', 'path', 'original_name', 'mime', 'size', 'caption'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
