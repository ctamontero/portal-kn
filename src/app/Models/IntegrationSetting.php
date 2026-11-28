<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Configuración de una integración externa. `secret` se cifra con la APP_KEY. */
class IntegrationSetting extends Model
{
    protected $fillable = ['key', 'is_enabled', 'config', 'secret', 'updated_by'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'config' => 'array', 'secret' => 'encrypted'];
    }

    public static function for(string $key): self
    {
        return static::firstOrNew(['key' => $key], ['is_enabled' => false, 'config' => []]);
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return ($this->config ?? [])[$name] ?? $default;
    }

    /** «••••1234» para mostrar que hay clave guardada sin revelarla. */
    public function maskedSecret(): ?string
    {
        $secret = (string) $this->secret;

        return $secret === '' ? null : '••••'.substr($secret, -4);
    }
}
