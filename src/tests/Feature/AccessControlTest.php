<?php

namespace Tests\Feature;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    private AccessControlService $access;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->access = app(AccessControlService::class);
    }

    public function test_superuser_has_every_permission(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        foreach (\Database\Seeders\AccessControlSeeder::PERMISSIONS as $slug => $_) {
            $this->assertTrue($ceo->hasPermission($slug), $slug);
        }
    }

    public function test_effective_permissions_roles_plus_allow_minus_deny(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $user = $this->userWithRoles('encargado'); // dashboard.view + users.view

        $this->access->setOverride($ceo, $user, 'audit.view', 'allow', 'Apoyo en revisión mensual');
        $this->access->setOverride($ceo, $user, 'users.view', 'deny', 'No debe ver usuarios por ahora');

        $effective = $user->fresh()->effectivePermissions();
        $this->assertTrue($effective->contains('audit.view'));
        $this->assertFalse($effective->contains('users.view'), 'Una denegación individual gana sobre el rol.');
        $this->assertTrue($effective->contains('dashboard.view'));

        $this->access->setOverride($ceo, $user, 'users.view', null, 'Se retira la restricción');
        $this->assertTrue($user->fresh()->hasPermission('users.view'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.permission_override', 'entity_id' => $user->id]);
    }

    public function test_inactive_user_has_no_permissions(): void
    {
        $user = $this->userWithRoles('gerente');
        $user->forceFill(['is_active' => false])->save();
        $this->assertTrue($user->fresh()->effectivePermissions()->isEmpty());
    }

    public function test_delegate_cannot_grant_a_role_with_permissions_they_lack(): void
    {
        $gerente = $this->userWithRoles('gerente'); // no tiene roles.manage ni integrations.manage
        $user = $this->userWithRoles('tecnico');

        $this->expectException(AccessControlException::class);
        $this->access->syncRoles($gerente, $user, ['tecnico', 'superusuario']);
    }

    public function test_delegate_can_grant_roles_within_their_permissions(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $user = $this->userWithRoles('tecnico');
        // 2.36 · el encargado ahora cierra órdenes (orders.close) y el gerente no: ese rol lo asigna un superusuario
        $this->access->syncRoles($gerente, $user, ['asistente']);
        $this->assertEqualsCanonicalizing(['asistente'], $user->fresh()->roles->pluck('slug')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.roles_changed', 'actor_id' => $gerente->id]);
    }

    public function test_delegate_cannot_allow_a_permission_they_do_not_have(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $user = $this->userWithRoles('tecnico');
        $this->expectException(AccessControlException::class);
        $this->access->setOverride($gerente, $user, 'roles.manage', 'allow', 'Intento de escalar');
    }

    public function test_only_superuser_can_touch_a_superuser(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $gerente = $this->userWithRoles('gerente');
        try {
            $this->access->resetPassword($gerente, $ceo, 'Prueba de protección');
            $this->fail('Un gerente no debe poder tocar al superusuario.');
        } catch (AccessControlException) {
            $this->assertTrue(true);
        }
        $this->expectException(AccessControlException::class);
        $this->access->setActive($gerente, $ceo, false, 'Prueba de protección');
    }

    public function test_last_active_superuser_cannot_be_removed_or_deactivated(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        try {
            $this->access->syncRoles($ceo, $ceo, ['gerente']);
            $this->fail('No debe quedar sin superusuario.');
        } catch (AccessControlException) {
            $this->assertTrue($ceo->fresh()->isSuperuser());
        }

        $second = $this->userWithRoles('superusuario');
        $this->access->setActive($ceo, $second, false, 'Ya no forma parte de la dirección');
        $this->assertFalse($second->fresh()->is_active);
    }

    public function test_cannot_deactivate_self(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $this->expectException(AccessControlException::class);
        $this->access->setActive($gerente, $gerente, false, 'Prueba');
    }

    public function test_cannot_remove_own_user_administration(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $this->expectException(AccessControlException::class);
        $this->access->setOverride($gerente, $gerente, 'users.manage', 'deny', 'Me lo quito');
    }

    public function test_role_permissions_change_respects_anti_escalation(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $role = Role::where('slug', 'secretaria')->first();

        $this->access->syncRolePermissions($ceo, $role, ['dashboard.view', 'users.view'], 'Secretaría consulta usuarios');
        $this->assertEqualsCanonicalizing(['dashboard.view', 'users.view'], $role->permissions()->pluck('slug')->all());

        // gerente con roles.manage por excepción, pero sin integrations.manage
        $gerente = $this->userWithRoles('gerente');
        $this->access->setOverride($ceo, $gerente, 'roles.manage', 'allow', 'Delegación de roles');
        $gerente = $gerente->fresh();
        try {
            $this->access->syncRolePermissions($gerente, $role, ['dashboard.view', 'integrations.manage'], 'Intento de escalar');
            $this->fail('No puede conceder un permiso que no tiene.');
        } catch (AccessControlException) {
            $this->assertTrue(true);
        }
        $this->access->syncRolePermissions($gerente, $role, ['dashboard.view'], 'Se revierte');
        $this->assertEquals(['dashboard.view'], $role->permissions()->pluck('slug')->all());

        $this->expectException(AccessControlException::class);
        $this->access->syncRolePermissions($ceo, Role::where('slug', 'superusuario')->first(), [], 'No se puede');
    }

    public function test_temporary_password_meets_policy(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $p = $this->access->temporaryPassword();
            $this->assertSame(12, strlen($p));
            $this->assertMatchesRegularExpression('/[A-Z]/', $p);
            $this->assertMatchesRegularExpression('/[a-z]/', $p);
            $this->assertMatchesRegularExpression('/[0-9]/', $p);
        }
    }
}
