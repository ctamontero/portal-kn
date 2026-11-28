<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_pages_require_permissions(): void
    {
        $secretaria = $this->userWithRoles('secretaria');
        $this->actingAs($secretaria)->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($secretaria)->get(route('admin.roles.index'))->assertForbidden();
        $this->actingAs($secretaria)->get(route('admin.audit.index'))->assertForbidden();

        $encargado = $this->userWithRoles('encargado');
        $this->actingAs($encargado)->get(route('admin.users.index'))->assertOk();
        $this->actingAs($encargado)->get(route('admin.users.create'))->assertForbidden();
    }

    public function test_admin_pages_render_for_superuser(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $other = $this->userWithRoles('tecnico');
        $this->actingAs($ceo);
        $this->get('/')->assertOk()->assertSee('Usuarios activos');
        $this->get(route('admin.users.index'))->assertOk()->assertSee($other->username);
        $this->get(route('admin.users.create'))->assertOk();
        $this->get(route('admin.users.edit', $other))->assertOk()->assertSee('Permisos efectivos');
        $this->get(route('admin.roles.index'))->assertOk()->assertSee('Gerente');
        $this->get(route('admin.roles.edit', \App\Models\Role::where('slug', 'gerente')->first()))->assertOk();
        $this->get(route('admin.audit.index'))->assertOk();
        $this->get(route('admin.audit.access'))->assertOk();
        $this->get(route('password.change'))->assertOk();
    }

    public function test_create_user_shows_temporary_password_once(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $response = $this->actingAs($gerente)->post(route('admin.users.store'), [
            'username' => 'Nuevo.Tecnico', 'name' => 'Nuevo Técnico', 'email' => '', 'roles' => ['tecnico'],
        ]);
        $user = User::where('username', 'nuevo.tecnico')->firstOrFail();
        $response->assertRedirect(route('admin.users.edit', $user))->assertSessionHas('temporary_password');

        $temporary = session('temporary_password');
        $this->assertTrue(Hash::check($temporary, $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->hasRole('tecnico'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.created', 'entity_id' => $user->id, 'actor_id' => $gerente->id]);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('audit_logs')->where('after', 'like', '%'.$temporary.'%')->count(),
            'La contraseña temporal nunca debe quedar en la auditoría.');
    }

    public function test_gerente_cannot_create_superuser_through_form(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->post(route('admin.users.store'), [
            'username' => 'intruso', 'name' => 'Intruso', 'roles' => ['superusuario'],
        ])->assertSessionHasErrors('roles');
        $this->assertDatabaseMissing('users', ['username' => 'intruso']);
    }

    public function test_update_status_reset_and_override_flows(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $user = $this->userWithRoles('tecnico');
        $this->actingAs($ceo);

        $this->put(route('admin.users.update', $user), ['name' => 'Nombre Corregido', 'email' => 'tec@example.com'])
            ->assertRedirect(route('admin.users.edit', $user));
        $this->assertSame('Nombre Corregido', $user->fresh()->name);

        $this->put(route('admin.users.password', $user), ['reason' => 'Olvidó la contraseña'])->assertSessionHas('temporary_password');
        $this->assertTrue($user->fresh()->must_change_password);

        $this->put(route('admin.users.override', $user), ['permission' => 'audit.view', 'effect' => 'allow', 'reason' => 'Revisión puntual'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->hasPermission('audit.view'));

        $this->put(route('admin.users.roles', $user), ['roles' => ['encargado']])->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->hasRole('encargado'));

        $this->put(route('admin.users.status', $user), ['active' => 0, 'reason' => 'Fin de contrato'])->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.deactivated', 'reason' => 'Fin de contrato']);
    }

    public function test_reason_is_required_for_sensitive_actions(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $user = $this->userWithRoles('tecnico');
        $this->actingAs($ceo)->put(route('admin.users.status', $user), ['active' => 0])->assertSessionHasErrors('reason');
        $this->assertTrue($user->fresh()->is_active);
    }
}
