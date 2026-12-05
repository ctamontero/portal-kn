<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2.29 · Personal → Empleados → Comprobantes de pago de todos los empleados (superusuarios y gerencia con el permiso). */
class EmployeePayslipTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::SECRET]);
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/employees')) {
                return Http::response(['success' => true, 'data' => []]);
            }
            preg_match('/employee_id=(\d+)/', $url, $m);
            $emp = (int) ($m[1] ?? 0);
            $net = $emp === 57 ? 13799.5 : 21000;
            if (preg_match('#/payslips/(\d+)#', $url, $id)) {
                return Http::response(['success' => true, 'data' => ['id' => (int) $id[1], 'period' => '1ra quincena noviembre 2026', 'period_start' => '2026-11-01',
                    'period_end' => '2026-11-15', 'pay_date' => '2026-11-15', 'gross' => $net + 1200.5, 'deductions' => 1200.5, 'net' => $net,
                    'earnings' => [['concept' => 'Salario', 'amount' => $net + 1200.5]], 'deductions_detail' => [['concept' => 'SFS', 'amount' => 1200.5]]]]);
            }

            return Http::response(['success' => true, 'data' => [['id' => $emp * 10, 'period' => '1ra quincena noviembre 2026', 'period_start' => '2026-11-01',
                'period_end' => '2026-11-15', 'pay_date' => '2026-11-15', 'gross' => $net + 1200.5, 'deductions' => 1200.5, 'net' => $net]]]);
        });
    }

    public function test_only_superusers_and_managers_with_the_permission_see_and_print_everyones_payslips(): void
    {
        $ana = Employee::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez', 'sicf_employee_id' => 57, 'status' => 'active']);
        $luis = Employee::factory()->create(['first_name' => 'Luis', 'last_name' => 'Gómez', 'sicf_employee_id' => 58, 'status' => 'active']);
        $sin = Employee::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Sin', 'sicf_employee_id' => null, 'document_number' => null, 'status' => 'active']);

        // la gerencia sin el permiso asignado: no lo ve
        $boss = $this->userWithRoles('gerente');
        $this->actingAs($boss)->get(route('people.payslips.index'))->assertForbidden();
        $this->get(route('people.employees.index'))->assertOk()->assertDontSee('Comprobantes de pago');
        $this->actingAs($this->userWithRoles('encargado'))->get(route('people.payslips.employee', $ana))->assertForbidden();

        // se le asigna el permiso al rol Gerente
        Role::where('slug', 'gerente')->firstOrFail()->permissions()->attach(\App\Models\Permission::where('slug', 'payroll.payslips')->value('id'));
        $boss = $boss->fresh();
        $this->actingAs($boss)->get(route('people.employees.index'))->assertOk()->assertSee('Comprobantes de pago');
        $this->get(route('people.employees.show', $ana))->assertOk()->assertSee(route('people.payslips.employee', $ana), false);
        $this->get(route('people.payslips.index'))->assertOk()->assertSee('Ana Pérez')->assertSee('Luis Gómez')->assertSee('Zoe Sin')
            ->assertSee('Sin enlazar con la nómina')->assertSee('1ra quincena noviembre 2026')->assertSee('2 empleado(s)');
        $this->get(route('people.payslips.employee', $ana))->assertOk()->assertSee('13,799.50')->assertSee(route('people.payslips.show', [$ana, 570]), false);
        $this->get(route('people.payslips.show', [$ana, 570]))->assertOk()->assertSee('Comprobante de pago')->assertSee('Ana Pérez')->assertSee('13,799.50')->assertSee('Imprimir');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'payslips/570?employee_id=57'));

        // todos los del período, uno por página
        $this->get(route('people.payslips.batch', ['periodo' => 'sicf|1ra quincena noviembre 2026']))->assertOk()
            ->assertSee('Ana Pérez')->assertSee('Luis Gómez')->assertDontSee('Zoe Sin')->assertSee('2 comprobante(s)')->assertSee('34,799.50')->assertSee('Imprimir todos');
        $this->get(route('people.payslips.batch', ['periodo' => 'otro|x']))->assertNotFound();

        // queda en la auditoría
        $this->assertTrue(AuditLog::where('action', 'payroll.payslip_viewed')->exists());
        $this->assertTrue(AuditLog::where('action', 'payroll.payslips_printed')->exists());

        // el superusuario lo tiene siempre
        $this->actingAs($this->userWithRoles('superusuario'))->get(route('people.payslips.index'))->assertOk();
    }
}
