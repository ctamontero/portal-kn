<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 2.55 · Teléfono de la flota (Kamsys MDM). Lo reporta Kamsys Agents desde el propio teléfono (el MDM le pasa su ID corto
 * y su secreto de emergencia). Con el secreto el portal calcula los mismos códigos que acepta el teléfono sin conexión.
 */
class FleetPhone extends Model
{
    /** acción del MDM → lo que hace el código en el teléfono (7 toques al logo → Emergencia) */
    public const ACTIONS = [
        'kiosco' => 'Salir del kiosco y desbloquear por 30 minutos',
        'liberar' => 'Liberar el teléfono (quitar la gestión y poder desinstalar la app)',
    ];

    protected $fillable = ['short_id', 'fleet_label', 'emergency_secret', 'reported_by', 'model', 'last_seen_at'];

    protected $hidden = ['emergency_secret'];

    protected function casts(): array
    {
        return ['emergency_secret' => 'encrypted', 'last_seen_at' => 'datetime'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /** Mismo cálculo que EmergencyCode.kt del MDM: HMAC-SHA256(secreto, "acción:hora") → 8 dígitos. Cambia cada hora. */
    public static function code(string $secret, string $action, int $window): string
    {
        $hex = hash_hmac('sha256', $action.':'.$window, $secret);

        return str_pad((string) (hexdec(substr($hex, 0, 8)) % 100000000), 8, '0', STR_PAD_LEFT);
    }

    /** Códigos de la hora actual. El teléfono acepta también los de la hora anterior y la siguiente. */
    public function codes(?int $now = null): array
    {
        $now ??= time();
        $w = intdiv($now, 3600);
        $out = [];
        foreach (self::ACTIONS as $action => $label) {
            $out[$action] = ['label' => $label, 'code' => self::code((string) $this->emergency_secret, $action, $w)];
        }

        return $out;
    }

    /** Hasta cuándo el teléfono acepta el código de esta hora (fin de la hora siguiente). */
    public static function validUntil(?int $now = null): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::createFromTimestamp((intdiv($now ?? time(), 3600) + 2) * 3600)->setTimezone(config('app.timezone'));
    }

    /** Empleado que usa la flota ahora (según la última sesión en Kamsys Agents). */
    public function currentEmployee(): ?Employee
    {
        return $this->fleet_label ? Employee::where('fleet_label', $this->fleet_label)->first() : null;
    }
}
