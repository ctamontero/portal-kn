<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.46 · Nota de seguimiento del perfil de estilo de trabajo (solo se agregan, no se editan). */
class WorkProfileNote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['work_profile_id', 'observed_style', 'body', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
