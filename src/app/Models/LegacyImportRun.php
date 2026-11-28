<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyImportRun extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['module', 'dry_run', 'stats', 'user_id'];

    protected function casts(): array
    {
        return ['stats' => 'array', 'dry_run' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
