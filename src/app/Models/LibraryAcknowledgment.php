<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Constancia «Leí y acepto» de un usuario para una versión de un documento. */
class LibraryAcknowledgment extends Model
{
    public $timestamps = false;

    protected $fillable = ['library_document_id', 'version', 'user_id', 'channel', 'ip', 'acknowledged_at'];

    protected function casts(): array
    {
        return ['acknowledged_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
