<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacyFixture;
use Tests\TestCase;

class EmployeeImportTest extends TestCase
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
        $this->artisan('portalkn:import-legacy-employees', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Employee::count());
    }

    public function test_imports_files_and_links_users(): void
    {
        $this->artisan('portalkn:import-legacy-users')->assertSuccessful();
        $this->artisan('portalkn:import-legacy-employees')->assertSuccessful();

        $this->assertSame(3, Employee::count());
        $maria = Employee::where('legacy_employee_id', 1)->firstOrFail();
        $this->assertSame('GER-001', $maria->code);
        $this->assertSame('María', $maria->first_name);
        $this->assertSame('Pérez de los Santos', $maria->last_name);
        $this->assertSame('00112345678', $maria->document_number);
        $this->assertSame('Gerente / Administrador', $maria->position_title);
        $this->assertSame('maria@example.com', $maria->email);
        $this->assertSame($maria->id, User::where('username', 'maria.perez')->value('employee_id'));

        $juan = Employee::where('legacy_employee_id', 2)->firstOrFail();
        $this->assertSame('inactive', $juan->status);
        $this->assertSame('2023-10-10', $juan->hire_date->toDateString());
        $this->assertSame($juan->id, User::where('username', 'juan')->value('employee_id'));

        $this->assertNull(Employee::where('legacy_employee_id', 3)->value('document_number'));
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'employees.imported_from_legacy')->count());

        // Idempotente
        $this->artisan('portalkn:import-legacy-employees')->assertSuccessful();
        $this->assertSame(3, Employee::count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'employees.user_linked')->count());
    }

    public function test_employees_can_be_imported_before_users(): void
    {
        $this->artisan('portalkn:import-legacy-employees')->assertSuccessful();
        $this->artisan('portalkn:import-legacy-users')->assertSuccessful();
        $this->artisan('portalkn:import-legacy-employees')->assertSuccessful();
        $this->assertSame(3, Employee::count());
        $this->assertNotNull(User::where('username', 'juan')->value('employee_id'));
    }
}
