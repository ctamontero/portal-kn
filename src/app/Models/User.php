<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

/**
 * Usuario del Portal KN. Los usuarios son independientes de los del SICF-RD
 * (decisión Fase 0). Desde la Fase 2 se enlaza con su ficha (employee_id),
 * que a su vez lleva el enlace con el SICF.
 */
class User extends Authenticatable
{
    use HasFactory, Notifiable;

    public const SUPERUSER_ROLE = 'superusuario';

    protected $fillable = [
        'username', 'name', 'display_name', 'email', 'password',
        'is_active', 'must_change_password', 'password_changed_at',
        'last_login_at', 'password_login_at', 'legacy_user_id', 'sicf_employee_id', 'employee_id',
    ];

    // can_self_approve no es asignable en masa: solo lo da el comando portalkn:self-approve.

    protected $hidden = ['password', 'remember_token'];

    /** Permisos efectivos memorizados por instancia (se invalidan con flushPermissionCache). */
    private ?Collection $effectivePermissionCache = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'password_login_at' => 'datetime',
            'logout_notice_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'can_self_approve' => 'boolean',
            'deleted_at' => 'datetime',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withPivot(['granted_by', 'granted_at']);
    }

    /** 2.49 · rostro registrado para el acceso facial */
    public function faceProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(FaceProfile::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function permissionOverrides(): HasMany
    {
        return $this->hasMany(UserPermissionOverride::class);
    }

    public function label(): string
    {
        return $this->display_name ?: ($this->name ?: (string) $this->username);
    }

    public function hasRole(string $slug): bool
    {
        return $this->roles->contains('slug', $slug);
    }

    /** 2.14 · Eliminado por el superusuario (se conserva solo por su historial). */
    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /** 2.38 · Usuario «admin» por defecto (administración de la red FTTH): solo un superusuario cambia sus permisos y su cuenta. */
    public const DEFAULT_ADMIN = 'admin';

    public function isDefaultAdmin(): bool
    {
        return mb_strtolower((string) $this->username) === self::DEFAULT_ADMIN;
    }

    public function isSuperuser(): bool
    {
        return $this->hasRole(self::SUPERUSER_ROLE);
    }

    /**
     * 2.13 · Puede entrar a la app «Kamsys Técnicos»: el superusuario, o cualquier usuario activo con su ficha de
     * empleado enlazada (autoservicio: vacaciones, volantes, biblioteca, vehículo). Las órdenes y el rastreo
     * de ubicación siguen siendo solo para quien tiene orders.own (técnico de campo).
     */
    public function canUseApp(): bool
    {
        return $this->is_active && ($this->isSuperuser() || $this->employee_id);
    }

    public function isFieldTechnician(): bool
    {
        return $this->hasPermission('orders.own') && (bool) $this->employee_id;
    }

    /** 2.13 · Puede aprobar gastos que él mismo registró: solo un superusuario activo con el privilegio reservado. */
    public function canSelfApprove(): bool
    {
        return $this->is_active && $this->can_self_approve && $this->isSuperuser();
    }

    /**
     * Permisos efectivos = permisos de sus roles + excepciones "allow" − excepciones "deny".
     * Un "deny" individual siempre gana.
     */
    public function effectivePermissions(): Collection
    {
        if ($this->effectivePermissionCache !== null) {
            return $this->effectivePermissionCache;
        }
        if (! $this->is_active) {
            return $this->effectivePermissionCache = collect();
        }
        $this->loadMissing(['roles.permissions', 'permissionOverrides.permission']);

        $fromRoles = $this->roles->flatMap(fn (Role $role) => $role->permissions->pluck('slug'));
        $allow = $this->permissionOverrides->where('effect', 'allow')->map(fn ($o) => $o->permission->slug);
        $deny = $this->permissionOverrides->where('effect', 'deny')->map(fn ($o) => $o->permission->slug);

        return $this->effectivePermissionCache = $fromRoles->merge($allow)->unique()->diff($deny)->values();
    }

    public function hasPermission(string $slug): bool
    {
        return $this->effectivePermissions()->contains($slug);
    }

    public function flushPermissionCache(): void
    {
        $this->effectivePermissionCache = null;
        $this->unsetRelation('roles');
        $this->unsetRelation('permissionOverrides');
    }
}
