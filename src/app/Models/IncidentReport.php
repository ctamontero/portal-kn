<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reporte de incidente (2.6). Quién lo ve depende del tipo:
 * averías y generales → incidents.view; accidentes y situaciones personales → incidents.view_sensitive.
 * Quien lo reporta siempre ve el suyo.
 */
class IncidentReport extends Model
{
    public const TYPES = [
        'averia' => 'Avería',
        'accidente' => 'Accidente',
        'personal' => 'Situación personal',
        'general' => 'Reporte general',
    ];

    /** Tipos que solo ven gerencia y superusuarios. */
    public const SENSITIVE = ['accidente', 'personal'];

    public const STATUSES = [
        'open' => 'Abierto',
        'in_review' => 'En revisión',
        'closed' => 'Cerrado',
    ];

    protected $fillable = ['user_id', 'employee_id', 'type', 'title', 'description', 'occurred_at',
        'latitude', 'longitude', 'gps_accuracy', 'status', 'closed_by', 'closed_at'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'closed_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(IncidentFile::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(IncidentEvent::class)->orderBy('id');
    }

    public function code(): string
    {
        return 'INC-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function badge(): string
    {
        return match ($this->status) {
            'closed' => 'off',
            'in_review' => 'warn',
            default => $this->type === 'accidente' ? 'bad' : '',
        };
    }

    public function isSensitive(): bool
    {
        return in_array($this->type, self::SENSITIVE, true);
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /** Tipos que un usuario puede atender (además de los suyos). */
    public static function typesFor(User $user): array
    {
        $types = [];
        if ($user->hasPermission('incidents.view')) {
            $types = array_merge($types, array_diff(array_keys(self::TYPES), self::SENSITIVE));
        }
        if ($user->hasPermission('incidents.view_sensitive')) {
            $types = array_merge($types, self::SENSITIVE);
        }

        return array_values(array_unique($types));
    }

    public function canBeSeenBy(User $user): bool
    {
        return $this->user_id === $user->id || in_array($this->type, self::typesFor($user), true);
    }

    public function canBeManagedBy(User $user): bool
    {
        return in_array($this->type, self::typesFor($user), true);
    }

    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        return $q->whereIn('type', self::typesFor($user) ?: ['__ninguno__']);
    }

    public function mapsUrl(): ?string
    {
        return $this->latitude !== null && $this->longitude !== null
            ? 'https://www.google.com/maps/search/?api=1&query='.$this->latitude.','.$this->longitude : null;
    }
}
