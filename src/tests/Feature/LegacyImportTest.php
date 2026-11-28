<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\LegacyFixture;
use Tests\TestCase;

class LegacyImportTest extends TestCase
{
    use LegacyFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->createLegacyFixture();
    }

    protected function tearDown(): void
    {
        $this->dropLegacyFixture();
        parent::tearDown();
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('portalkn:import-legacy-users', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseMissing('users', ['legacy_user_id' => 1]);
    }

    public function test_import_maps_users_roles_and_keeps_passwords(): void
    {
        $this->artisan('portalkn:import-legacy-users')->assertSuccessful();

        $maria = User::where('legacy_user_id', 1)->firstOrFail();
        $this->assertSame('maria.perez', $maria->username);
        $this->assertSame('María Pérez de los Santos', $maria->name);
        $this->assertSame('maria@example.com', $maria->email);
        $this->assertTrue($maria->is_active);
        $this->assertEquals(['superusuario'], $maria->roles->pluck('slug')->all(), 'El rol individual no se copia.');
        $this->assertTrue(Hash::check('Secreta-2025', $maria->password));

        $juan = User::where('legacy_user_id', 2)->firstOrFail();
        $this->assertFalse($juan->is_active, 'Un usuario bloqueado en el portal viejo entra inactivo.');
        $this->assertTrue($juan->must_change_password);
        $this->assertTrue($juan->hasRole('tecnico'));

        $this->assertSame(2, DB::table('audit_logs')->where('action', 'users.imported_from_legacy')->count());

        // Idempotente
        $this->artisan('portalkn:import-legacy-users')->assertSuccessful();
        $this->assertSame(2, User::whereNotNull('legacy_user_id')->count());
    }
}
