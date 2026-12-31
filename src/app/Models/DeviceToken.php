<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Sesión de la app Android de un técnico. El token en claro nunca se guarda. */
class DeviceToken extends Model
{
    protected $fillable = ['user_id', 'name', 'token_hash', 'app_version', 'fcm_token', 'last_used_at', 'last_ip', 'revoked_at', 'revoked_by', 'revoke_reason', 'fleet_label'];

    protected $hidden = ['token_hash', 'fcm_token'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    /** @return array{0: self, 1: string} el registro y el token en claro (se muestra una sola vez a la app) */
    public static function issue(User $user, string $name, ?string $appVersion): array
    {
        $plain = 'kn_'.Str::random(48);
        $device = static::create([
            'user_id' => $user->id, 'name' => mb_substr($name, 0, 120), 'token_hash' => hash('sha256', $plain),
            'app_version' => $appVersion ? mb_substr($appVersion, 0, 30) : null, 'last_used_at' => now(),
        ]);

        return [$device, $plain];
    }

    public static function findActive(string $plain): ?self
    {
        return static::with('user')->where('token_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
    }
}
