<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 2.24 · Imagen de una guía del KB (paso, diagrama). */
class LibraryAsset extends Model
{
    public const UPDATED_AT = null;

    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/svg+xml'];

    protected $fillable = ['library_document_id', 'path', 'name', 'mime', 'size'];
}
