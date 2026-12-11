<?php

namespace Tests\Feature;

use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2.11 · Enlace automático de fichas con el SICF por la cédula (para los volantes de pago). */
class SicfLinkTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::SECRET]);
    }

    public function test_links_by_document_and_skips_ambiguous_or_taken(): void
    {
        $ana = Employee::factory()->create(['document_number' => '00112345678']);
        $luis = Employee::factory()->create(['document_number' => '00198765432']);
        $doble = Employee::factory()->create(['document_number' => '40211112222']);
        $ya = Employee::factory()->create(['document_number' => '00155556666', 'sicf_employee_id' => 90]);
        Http::fake(['sicf.test/api/portal/v1/employees*' => Http::response(['success' => true, 'data' => [
            ['id' => 11, 'document_number' => '001-1234567-8'],
            ['id' => 12, 'document_number' => '00198765432'],
            ['id' => 13, 'document_number' => '40211112222'],
            ['id' => 14, 'document_number' => '40211112222'],
            ['id' => 90, 'document_number' => '00155556666'],
        ]])]);

        $this->artisan('portalkn:sicf-link')->expectsOutputToContain('Fichas enlazadas con el SICF: 2')->assertSuccessful();
        $this->assertSame(11, $ana->fresh()->sicf_employee_id);
        $this->assertSame(12, $luis->fresh()->sicf_employee_id);
        $this->assertNull($doble->fresh()->sicf_employee_id, 'Cédula repetida en el SICF: no se adivina');
        $this->assertSame(90, $ya->fresh()->sicf_employee_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employees.sicf_linked']);
        Http::assertSent(fn ($r) => $r->hasHeader('X-KN-Signature') && str_contains($r->url(), 'api/portal/v1/employees'));
    }

    public function test_enlazar_ahora_enlaza_al_instante_o_dice_por_que_no(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $nuevo = Employee::factory()->create(['document_number' => '00115961708', 'status' => 'active']);
        $doble = Employee::factory()->create(['document_number' => '40211112222']);
        $data = [['id' => 13, 'document_number' => '402-1111222-2'], ['id' => 14, 'document_number' => '40211112222']];
        Http::fake(function () use (&$data) {
            return Http::response(['success' => true, 'data' => $data]);
        });

        $this->actingAs($admin)->post(route('people.employees.sicf-link-one', $nuevo))->assertSessionHas('warning', fn ($m) => str_contains($m, 'no tiene ningún empleado con la cédula'));
        $this->post(route('people.employees.sicf-link-one', $doble))->assertSessionHas('warning', fn ($m) => str_contains($m, 'aparece 2 veces'));
        $this->assertNull($nuevo->fresh()->sicf_employee_id);

        $data[] = ['id' => 77, 'document_number' => '001-1596170-8']; // ya creado en el SICF
        $this->post(route('people.employees.sicf-link-one', $nuevo))->assertSessionHas('status', fn ($m) => str_contains($m, 'n.º 77'));
        $this->assertSame(77, $nuevo->fresh()->sicf_employee_id);
    }

    /** 2.32 · El código de empleado es el del SICF: al enlazar (y cada día) toma el código del SICF; al registrar uno nuevo, también. */
    public function test_employee_codes_come_from_the_sicf(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $ana = Employee::factory()->create(['document_number' => '00112345678', 'code' => 'KN-0001']);
        $ya = Employee::factory()->create(['document_number' => '00155556666', 'sicf_employee_id' => 90, 'code' => 'KN-0002']);
        $choca = Employee::factory()->create(['code' => 'EMP-011']);   // tenía el código que el SICF le da a Ana
        Http::fake(['sicf.test/api/portal/v1/employees*' => Http::response(['success' => true, 'data' => [
            ['id' => 11, 'code' => 'emp-011', 'document_number' => '00112345678'],
            ['id' => 90, 'code' => 'EMP-090', 'document_number' => '00155556666'],
            ['id' => 95, 'code' => 'EMP-095', 'document_number' => '00115961708'],
        ]])]);

        $this->artisan('portalkn:sicf-link')->expectsOutputToContain('Códigos actualizados con los del SICF: 2')->assertSuccessful();
        $this->assertSame(['EMP-011', 'EMP-090'], [$ana->fresh()->code, $ya->fresh()->code]);
        $this->assertSame('KN-'.str_pad((string) $choca->id, 4, '0', STR_PAD_LEFT), $choca->fresh()->code);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employees.code_from_sicf']);

        // enlazada: el código no se cambia desde el portal
        $this->actingAs($admin)->get(route('people.employees.show', $ana))->assertOk()->assertSee('Viene del SICF');
        $this->put(route('people.employees.update', $ana), ['first_name' => 'Ana', 'last_name' => 'Pérez', 'code' => 'OTRO', 'document_type' => 'cedula',
            'document_number' => '00112345678'])->assertSessionHasNoErrors();
        $this->assertSame('EMP-011', $ana->fresh()->code);

        // nueva ficha: se enlaza al registrarla y toma el código del SICF
        $this->post(route('people.employees.store'), ['first_name' => 'Rosa', 'last_name' => 'Díaz', 'document_type' => 'cedula',
            'document_number' => '001-1596170-8', 'hire_date' => '2026-12-01', 'code' => 'MANUAL'])
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'EMP-095'));
        $this->assertSame([95, 'EMP-095'], [Employee::where('first_name', 'Rosa')->value('sicf_employee_id'), Employee::where('first_name', 'Rosa')->value('code')]);
    }

    public function test_payslips_link_the_employee_on_first_visit(): void
    {
        $e = Employee::factory()->create(['document_number' => '00112345678']);
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $e->id])->save();
        Http::fake([
            'sicf.test/api/portal/v1/employees*' => Http::response(['success' => true, 'data' => [['id' => 31, 'document_number' => '00112345678']]]),
            'sicf.test/api/portal/v1/payslips*' => Http::response(['success' => true, 'data' => []]),
        ]);

        $this->actingAs($user->fresh())->get(route('account.payslips'))->assertOk()->assertDontSee('aún no está enlazada');
        $this->assertSame(31, $e->fresh()->sicf_employee_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'payslips?employee_id=31'));
    }

    public function test_old_sicf_without_the_endpoint_is_reported_clearly(): void
    {
        Http::fake(['sicf.test/*' => Http::response(['message' => 'Not Found'], 404)]);
        $this->artisan('portalkn:sicf-link')->expectsOutputToContain('feature/api-portal-empleados')->assertSuccessful();
    }

    public function test_office_can_link_now_from_the_employee_list(): void
    {
        $e = Employee::factory()->create(['document_number' => '00112345678']);
        Http::fake(['sicf.test/api/portal/v1/employees*' => Http::response(['success' => true, 'data' => [['id' => 44, 'document_number' => '001-1234567-8']]])]);
        $this->actingAs($this->userWithRoles('tecnico'))->post(route('people.employees.sicf-link'))->assertForbidden();
        $this->actingAs($this->userWithRoles('gerente'))->post(route('people.employees.sicf-link'))->assertSessionHas('status');
        $this->assertSame(44, $e->fresh()->sicf_employee_id);
        Http::assertSent(fn ($r) => $r->url() === 'http://sicf.test/api/portal/v1/employees');
    }
}
