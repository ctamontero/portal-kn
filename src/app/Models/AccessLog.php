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

    protected $fillable = ['user_id', 'event', 'identifier', 'ip_address', 'user_agent'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
