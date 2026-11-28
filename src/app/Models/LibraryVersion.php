<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['library_document_id', 'version', 'file_path', 'file_name', 'mime', 'size', 'sha256', 'notes', 'uploaded_by'];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
