<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bitácora de importaciones KML/KMZ. */
class FtthImport extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['file_name', 'ftth_layer_id', 'created_count', 'updated_count', 'skipped_count', 'summary', 'user_id'];

    protected function casts(): array
    {
        return ['summary' => 'array'];
    }

    public function layer(): BelongsTo
    {
        return $this->belongsTo(FtthLayer::class, 'ftth_layer_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
