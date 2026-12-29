<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 2.49 · Rostro registrado de un usuario para el acceso facial. Las huellas van cifradas; las fotos, en almacenamiento privado. */
class FaceProfile extends Model
{
    protected $fillable = ['user_id', 'embeddings', 'photos', 'samples', 'consent_signed_at', 'consent_recorded_by', 'enrolled_by',
        'enabled', 'failures', 'locked_at', 'last_used_at'];

    protected $hidden = ['embeddings'];

    protected function casts(): array
    {
        return [
            'embeddings' => 'encrypted:array',
            'photos' => 'array',
            'consent_signed_at' => 'datetime',
            'locked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'enabled' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function enroller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enrolled_by');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}
