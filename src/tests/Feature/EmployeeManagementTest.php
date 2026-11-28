<?php

namespace Tests\Feature;

use App\Domain\Identity\AccessControlException;
use App\Domain\People\EmployeeService;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    private function valid(array $overrides = []): array
    {
        return $overrides + [
            'first_name' => 'PEDRO', 'last_name' => 'MARTÍNEZ DE LA CRUZ', 'position_title' => 'TECNICO',
            'department' => 'OPERATIVA', 'hire_date' => '2026-11-01', 'code' => '',
            'document_type' => 'cedula', 'document_number' => '001-7654321-0',
            'phone' => '809-555-0101', 'email' => 'PEDRO@example.com', 'address' => 'Andrés', 'notes' => '',
        ];
    }

    public function test_permissions_on_pages(): void
    {
        $employee = Employee::factory()->create();
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('people.employees.index'))->assertForbidden();

        $encargado = $this->userWithRoles('encargado');
        $this->actingAs($encargado)->get(route('people.employees.index'))->assertOk()->assertDontSee('Cédula');
        $this->actingAs($encargado)->get(route('people.employees.show', $employee))->assertOk()->assertDontSee($employee->formattedDocument());
        $this->actingAs($encargado)->get(route('people.employees.create'))->assertForbidden();

        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->get(route('people.employees.index'))->assertOk()->assertSee($employee->formattedDocument());
        $this->actingAs($gerente)->get(route('people.employees.create'))->assertOk();
        $this->actingAs($gerente)->get(route('people.employees.index', ['estado' => 'todos', 'q' => $employee->document_number]))
            ->assertOk()->assertSee($employee->fullName());
    }

    public function test_create_normalizes_and_audits(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->post(route('people.employees.store'), $this->valid())->assertSessionHasNoErrors();

        $e = Employee::firstOrFail();
        $this->assertSame('Pedro', $e->first_name);
        $this->assertSame('Martínez de la Cruz', $e->last_name);
        $this->assertSame('Tecnico', $e->position_title);
        $this->assertSame('00176543210', $e->document_number);
        $this->assertSame('001-7654321-0', $e->formattedDocument());
        $this->assertSame('pedro@example.com', $e->email);
        $this->assertSame('KN-'.str_pad((string) $e->id, 4, '0', STR_PAD_LEFT), $e->code);
        $this->assertSame('active', $e->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employees.created', 'entity_id' => $e->id, 'actor_id' => $gerente->id]);
    }

    public function test_cedula_must_have_11_digits_and_be_unique(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->post(route('people.employees.store'), $this->valid(['document_number' => '123-45']))
            ->assertSessionHasErrors('document_number');

        Employee::factory()->create(['document_number' => '00176543210']);
        $this->actingAs($gerente)->post(route('people.employees.store'), $this->valid())
            ->assertSessionHasErrors('document_number');

        $this->actingAs($gerente)->post(route('people.employees.store'), $this->valid(['document_type' => 'pasaporte', 'document_number' => 'RD12345']))
            ->assertSessionHasNoErrors();
    }

    public function test_update_records_only_changed_fields(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $e = Employee::factory()->create(['first_name' => 'Luis', 'last_name' => 'Peña', 'position_title' => 'Técnico']);
        $data = $e->only(['first_name', 'last_name', 'department', 'code', 'document_type', 'phone', 'email', 'address'])
            + ['position_title' => 'Supervisor', 'document_number' => $e->document_number, 'hire_date' => '2025-01-15'];

        $this->actingAs($gerente)->put(route('people.employees.update', $e), $data)->assertSessionHasNoErrors();
        $this->assertSame('Supervisor', $e->fresh()->position_title);

        $log = DB::table('audit_logs')->where('action', 'employees.updated')->latest('id')->first();
        $this->assertEquals(['position_title' => 'Técnico'], json_decode($log->before, true));
        $this->assertEquals(['position_title' => 'Supervisor'], json_decode($log->after, true));
    }

    public function test_manager_without_personal_permission_cannot_change_personal_data(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $gerente = $this->userWithRoles('gerente');
        app(\App\Domain\Identity\AccessControlService::class)
            ->setOverride($ceo, $gerente, 'employees.view_personal', 'deny', 'Solo ficha operativa');
        $gerente = $gerente->fresh();

        $e = Employee::factory()->create(['document_number' => '00111111111']);
        $this->actingAs($gerente)->put(route('people.employees.update', $e), [
            'first_name' => $e->first_name, 'last_name' => $e->last_name, 'document_number' => '00222222222', 'phone' => '000',
        ])->assertSessionHasNoErrors();

        $this->assertSame('00111111111', $e->fresh()->document_number);
        $this->assertSame('809-555-0100', $e->fresh()->phone);
    }

    public function test_terminating_an_employee_deactivates_their_user(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $tech = $this->userWithRoles('tecnico');
        $e = Employee::factory()->create();
        $tech->forceFill(['employee_id' => $e->id])->save();
        DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $tech->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($gerente)->put(route('people.employees.status', $e), ['status' => 'terminated', 'reason' => 'Renuncia voluntaria', 'termination_date' => '2026-11-30'])
            ->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('terminated', $e->status);
        $this->assertSame('2026-11-30', $e->termination_date->toDateString());
        $this->assertFalse($tech->fresh()->is_active);
        $this->assertDatabaseMissing('sessions', ['user_id' => $tech->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employees.status_changed', 'reason' => 'Renuncia voluntaria']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.deactivated', 'entity_id' => $tech->id]);
    }

    public function test_status_rules_protect_self_and_superusers(): void
    {
        $service = app(EmployeeService::class);
        $gerente = $this->userWithRoles('gerente');
        $own = Employee::factory()->create();
        $gerente->forceFill(['employee_id' => $own->id])->save();
        try {
            $service->changeStatus($gerente->fresh(), $own, 'terminated', 'Prueba propia');
            $this->fail('No debe poder desvincularse a sí mismo.');
        } catch (AccessControlException) {
            $this->assertSame('active', $own->fresh()->status);
        }

        $ceo = $this->userWithRoles('superusuario');
        $ceoFile = Employee::factory()->create();
        $ceo->forceFill(['employee_id' => $ceoFile->id])->save();
        try {
            $service->changeStatus($gerente->fresh(), $ceoFile, 'inactive', 'Intento');
            $this->fail('Un gerente no toca la ficha del superusuario.');
        } catch (AccessControlException) {
            $this->assertTrue($ceo->fresh()->is_active);
        }

        // Un superusuario sí puede desvincular a otro, y se le desactiva el usuario
        $other = $this->userWithRoles('superusuario');
        $other->forceFill(['is_active' => false])->save();
        $second = $this->userWithRoles('superusuario');
        $service->changeStatus($second, $ceoFile, 'terminated', 'Salida de la empresa');
        $this->assertFalse($ceo->fresh()->is_active);

        // Un gerente no puede desvincular a un superusuario
        $this->expectException(AccessControlException::class);
        $secondFile = Employee::factory()->create();
        $second->forceFill(['employee_id' => $secondFile->id])->save();
        $third = $this->userWithRoles('gerente');
        $service->changeStatus($third, $secondFile, 'terminated', 'No permitido');
    }

    public function test_link_user_rules(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $tech = $this->userWithRoles('tecnico');
        $a = Employee::factory()->create();
        $b = Employee::factory()->create();

        $this->actingAs($ceo)->put(route('people.employees.user', $a), ['user_id' => $tech->id])->assertSessionHasNoErrors();
        $this->assertSame($a->id, $tech->fresh()->employee_id);

        $this->actingAs($ceo)->put(route('people.employees.user', $b), ['user_id' => $tech->id])->assertSessionHasErrors('access');
        $this->assertSame($a->id, $tech->fresh()->employee_id);

        $this->actingAs($ceo)->put(route('people.employees.user', $a), ['user_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($tech->fresh()->employee_id);

        $encargado = $this->userWithRoles('encargado');
        $this->actingAs($encargado)->put(route('people.employees.user', $a), ['user_id' => $tech->id])->assertForbidden();
    }

    public function test_pages_render_and_my_profile(): void
    {
        $ceo = $this->userWithRoles('superusuario');
        $e = Employee::factory()->create();
        $ceo->forceFill(['employee_id' => $e->id])->save();
        $this->actingAs($ceo->fresh());
        $this->get('/')->assertOk()->assertSee('Empleados activos');
        $this->get(route('people.employees.index', ['estado' => 'todos']))->assertOk()->assertSee($e->fullName());
        $this->get(route('people.employees.show', $e))->assertOk()->assertSee('Usuario del portal')->assertSee('SICF-RD');
        $this->get(route('people.employees.create'))->assertOk();
        $this->get(route('my-profile'))->assertOk()->assertSee($e->fullName())->assertSee($e->formattedDocument());

        $loose = $this->userWithRoles('tecnico');
        $this->actingAs($loose)->get(route('my-profile'))->assertOk()->assertSee('aún no está enlazado');
    }

    public function test_update_adds_only_new_permissions_to_existing_roles(): void
    {
        // La empresa quitó users.view al encargado; y simulamos una versión anterior sin employees.view.
        $encargado = \App\Models\Role::where('slug', 'encargado')->first();
        $usersView = \App\Models\Permission::where('slug', 'users.view')->first();
        $employeesView = \App\Models\Permission::where('slug', 'employees.view')->first();
        $encargado->permissions()->detach($usersView->id);
        DB::table('permission_role')->where('permission_id', $employeesView->id)->delete();
        $employeesView->delete();

        $this->seedAccess();

        $slugs = $encargado->permissions()->pluck('slug')->all();
        $this->assertContains('employees.view', $slugs, 'El permiso nuevo se agrega al rol que le corresponde.');
        $this->assertNotContains('users.view', $slugs, 'Lo que la empresa quitó no se devuelve.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'roles.permissions_added_by_update', 'entity_id' => $encargado->id]);
    }
}
