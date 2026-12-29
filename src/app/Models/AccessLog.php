<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessLog extends Model
{
    public const UPDATED_AT = null;

    public const LOGIN = 'login';
    public const LOGOUT = 'logout';
    public const FAILED = 'failed';
    public const LOCKED = 'locked';
    public const INACTIVE = 'inactive';
    public const FACE_LOGIN = 'face_login';      // 2.49
    public const FACE_FAILED = 'face_failed';

    protected $fillable = ['user_id', 'event', 'identifier', 'ip_address', 'user_agent'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
