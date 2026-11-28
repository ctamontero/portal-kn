<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** 2.14 · El superusuario cambia todo de una cuenta (nombre de usuario incluido), pone contraseña y elimina usuarios. */
class UserAccountAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_superuser_edits_username_employee_and_password(): void
    {
        $super = $this->userWithRoles('superusuario');
        $user = $this->userWithRoles('secretaria');
        $employee = Employee::factory()->create();
        User::factory()->create(['username' => 'ocupado']);

        $manager = $this->userWithRoles('gerente');
        $this->actingAs($manager)->put(route('admin.users.account', $user), ['username' => 'rina', 'name' => 'Rina'])->assertSessionHasErrors('access');
        $this->actingAs($manager)->get(route('admin.users.edit', $user))->assertOk()->assertDontSee('Cuenta completa (superusuario)');

        $this->actingAs($super)->get(route('admin.users.edit', $user))->assertOk()->assertSee('Cuenta completa (superusuario)')->assertSee('se borrará de la base');
        $this->put(route('admin.users.account', $user), ['username' => 'ocupado', 'name' => 'Rina'])->assertSessionHasErrors('access');
        $this->put(route('admin.users.account', $user), ['username' => 'Rina.M', 'name' => 'Rina Martínez', 'email' => 'RINA@kamsys.do',
            'employee_id' => $employee->id, 'must_change_password' => '1'])->assertSessionHasNoErrors();
        $user->refresh();
        $this->assertSame('rina.m', $user->username);
        $this->assertSame('rina@kamsys.do', $user->email);
        $this->assertSame($employee->id, $user->employee_id);
        $this->assertTrue($user->must_change_password);
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.account_updated', 'actor_id' => $super->id]);

        $this->put(route('admin.users.set-password', $user), ['password' => 'corta', 'password_confirmation' => 'corta', 'reason' => 'Pidió una nueva'])
            ->assertSessionHasErrors('password');
        $this->put(route('admin.users.set-password', $user), ['password' => 'Nueva-Clave-2026', 'password_confirmation' => 'Nueva-Clave-2026', 'reason' => 'Pidió una nueva'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Nueva-Clave-2026', $user->fresh()->password));
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertDatabaseMissing('audit_logs', ['after' => json_encode(['password' => 'Nueva-Clave-2026'])]);
    }

    public function test_delete_erases_without_history_and_retires_with_history(): void
    {
        $super = $this->userWithRoles('superusuario');
        $clean = $this->userWithRoles('secretaria');
        $used = $this->userWithRoles('gerente');
        $used->forceFill(['employee_id' => Employee::factory()->create()->id, 'email' => 'usado@kamsys.do'])->save();
        app(\App\Domain\Audit\AuditLogger::class)->record('orders.note', $used, null);   // tiene historial

        $this->actingAs($super)->delete(route('admin.users.destroy', $clean), ['reason' => 'Creado por error', 'confirm' => 'otro'])->assertSessionHasErrors('confirm');
        $this->delete(route('admin.users.destroy', $clean), ['reason' => 'Creado por error', 'confirm' => $clean->username])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('users', ['id' => $clean->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.deleted', 'reason' => 'Creado por error']);

        $name = $used->username;
        $this->delete(route('admin.users.destroy', $used), ['reason' => 'Ya no trabaja aquí', 'confirm' => $name])->assertSessionHasNoErrors();
        $used->refresh();
        $this->assertTrue($used->isDeleted());
        $this->assertFalse($used->is_active);
        $this->assertSame($name, $used->deleted_username);
        $this->assertNotSame($name, $used->username);
        $this->assertNull($used->employee_id);
        $this->assertNull($used->email);
        $this->assertSame(0, $used->roles()->count());
        $this->assertSame($used->id, \App\Models\AuditLog::where('action', 'orders.note')->value('actor_id'));   // su historial sigue

        // el nombre queda libre, no aparece en la lista y no se puede volver a tocar
        $this->assertNotNull(User::factory()->create(['username' => $name]));
        $this->get(route('admin.users.index'))->assertOk()->assertDontSee('era «'.$name.'»');
        $this->get(route('admin.users.index', ['eliminados' => 1]))->assertOk()->assertSee('era «'.$name.'»');
        $this->put(route('admin.users.status', $used), ['active' => 1, 'reason' => 'Volvió'])->assertSessionHasErrors('access');

        // nadie se elimina a sí mismo, y un gerente no elimina
        $this->delete(route('admin.users.destroy', $super), ['reason' => 'Prueba de borrado', 'confirm' => $super->username])->assertSessionHasErrors('access');
        $other = $this->userWithRoles('secretaria');
        $this->actingAs($this->userWithRoles('gerente'))->delete(route('admin.users.destroy', $other), ['reason' => 'Prueba de borrado', 'confirm' => $other->username])
            ->assertSessionHasErrors('access');
    }
}
