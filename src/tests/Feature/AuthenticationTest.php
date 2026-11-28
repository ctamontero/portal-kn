<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSee('Iniciar sesión');
    }

    public function test_login_by_username_and_by_email(): void
    {
        $user = $this->userWithRoles('secretaria');

        $this->post(route('login.attempt'), ['username' => strtoupper($user->username), 'password' => self::PASSWORD])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('access_logs', ['user_id' => $user->id, 'event' => AccessLog::LOGIN]);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post(route('login.attempt'), ['username' => $user->email, 'password' => self::PASSWORD])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_password_is_rejected_and_logged(): void
    {
        $user = $this->userWithRoles('secretaria');
        $this->from(route('login'))->post(route('login.attempt'), ['username' => $user->username, 'password' => 'mala'])
            ->assertRedirect(route('login'))->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertDatabaseHas('access_logs', ['user_id' => $user->id, 'event' => AccessLog::FAILED]);
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $user = User::factory()->inactive()->create();
        $this->post(route('login.attempt'), ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertDatabaseHas('access_logs', ['user_id' => $user->id, 'event' => AccessLog::INACTIVE]);
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        $user = $this->userWithRoles('secretaria');
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.attempt'), ['username' => $user->username, 'password' => 'mala']);
        }
        $this->post(route('login.attempt'), ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertDatabaseHas('access_logs', ['event' => AccessLog::LOCKED]);
    }

    public function test_legacy_argon2_hash_is_accepted_and_rehashed(): void
    {
        if (! defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('PHP sin soporte Argon2id.');
        }
        $legacyHash = password_hash('Legado-2025', PASSWORD_ARGON2ID);
        $id = DB::table('users')->insertGetId([
            'username' => 'legado', 'name' => 'Usuario Legado', 'password' => $legacyHash,
            'is_active' => true, 'must_change_password' => false, 'legacy_user_id' => 99,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('role_user')->insert(['user_id' => $id, 'role_id' => DB::table('roles')->where('slug', 'tecnico')->value('id'), 'granted_at' => now()]);

        $this->post(route('login.attempt'), ['username' => 'legado', 'password' => 'Legado-2025'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();

        $stored = DB::table('users')->where('id', $id)->value('password');
        $this->assertNotSame($legacyHash, $stored, 'El hash legado debe convertirse al algoritmo actual.');
        $this->assertTrue(Hash::check('Legado-2025', $stored));
    }

    public function test_forced_password_change_blocks_portal_until_changed(): void
    {
        $user = User::factory()->mustChangePassword()->create();
        $user->roles()->attach(DB::table('roles')->where('slug', 'secretaria')->value('id'), ['granted_at' => now()]);

        $this->actingAs($user)->get('/')->assertRedirect(route('password.change'));
        $this->actingAs($user)->get(route('password.change'))->assertOk()->assertSee('Debe cambiar su contraseña');

        $this->actingAs($user)->put(route('password.update'), [
            'current_password' => self::PASSWORD, 'password' => 'corta', 'password_confirmation' => 'corta',
        ])->assertSessionHasErrors('password');

        $this->actingAs($user)->put(route('password.update'), [
            'current_password' => self::PASSWORD, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026',
        ])->assertRedirect(route('dashboard'));

        $fresh = $user->fresh();
        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(Hash::check('NuevaClave2026', $fresh->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'profile.password_changed', 'entity_id' => $user->id]);
        $this->actingAs($fresh)->get('/')->assertOk();
    }

    public function test_user_deactivated_mid_session_is_logged_out(): void
    {
        $user = $this->userWithRoles('secretaria');
        $this->actingAs($user)->get('/')->assertOk();
        $user->forceFill(['is_active' => false])->save();
        $this->actingAs($user->fresh())->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_user_without_dashboard_permission_gets_403(): void
    {
        $user = User::factory()->create(); // sin roles
        $this->actingAs($user)->get('/')->assertForbidden();
    }
}
