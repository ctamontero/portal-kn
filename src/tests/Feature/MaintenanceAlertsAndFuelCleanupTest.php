<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\FuelLoad;
use App\Models\MaintenancePlan;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** 2.20 · Trabajos del plan de mantenimiento, alertas a gerencia y eliminación documentada de cargas rechazadas. */
class MaintenanceAlertsAndFuelCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Carbon::setTestNow('2026-12-02 07:35:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vehicle(int $km = 10000): Vehicle
    {
        return Vehicle::create(['code' => 'KAMSYS-F11', 'kind' => 'carro', 'plate' => 'L111111', 'brand' => 'Toyota', 'odometer_km' => $km, 'status' => 'active']);
    }

    public function test_plan_keeps_the_work_to_do_and_alerts_managers_once_per_state(): void
    {
        $v = $this->vehicle(10000);
        $manager = $this->userWithRoles('gerente');
        $this->actingAs($manager)->post(route('fleet.plans.store', $v), ['name' => 'Cambio de aceite', 'tasks' => "Aceite 15W-40 y filtro\nRevisar frenos",
            'every_km' => 3000, 'last_km' => 7200, 'last_date' => '2026-11-01'])->assertSessionHasNoErrors();
        $plan = MaintenancePlan::firstOrFail();
        $this->assertSame("Aceite 15W-40 y filtro\nRevisar frenos", $plan->tasks);
        $this->get(route('fleet.show', $v))->assertSee('Trabajos:')->assertSee('Revisar frenos');

        $gerEmp = Employee::factory()->create(['first_name' => 'Iván', 'last_name' => 'Montero', 'phone' => '8095551234']);
        $manager->forceFill(['employee_id' => $gerEmp->id, 'email' => 'gerencia@kamsys.do'])->save();
        $super = $this->userWithRoles('superusuario');
        $super->forceFill(['email' => 'direccion@kamsys.do'])->save();
        $this->userWithRoles('secretaria')->forceFill(['email' => 'secretaria@kamsys.do'])->save();

        // 10,000 km de 10,200: «pronto» → aviso por correo (push y WhatsApp sin configurar no fallan)
        Mail::fake();
        $this->artisan('portalkn:fleet-alerts')->assertSuccessful();
        $plan->refresh();
        $this->assertSame('soon', $plan->alerted_state);
        $this->assertNotNull($plan->alerted_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.maintenance_alert']);
        [$title, $body] = \App\Domain\Fleet\MaintenanceAlerts::message($plan, 'soon');
        $this->assertSame('Mantenimiento próximo: KAMSYS-F11 (L111111)', $title);
        $this->assertStringContainsString('Trabajos a realizar: Aceite 15W-40', $body);
        $ids = \App\Domain\Fleet\MaintenanceAlerts::recipients()->pluck('id')->all();
        $this->assertContains($manager->id, $ids);
        $this->assertContains($super->id, $ids);
        $this->assertCount(0, array_intersect($ids, \App\Models\User::whereHas('roles', fn ($q) => $q->where('slug', 'secretaria'))->pluck('id')->all()));

        // el mismo estado no se repite; al vencerse sí, y vencido se repite a la semana
        $this->assertSame(0, app(\App\Domain\Fleet\MaintenanceAlerts::class)->run()['plans']);
        $v->update(['odometer_km' => 10250]);
        $this->assertSame(1, app(\App\Domain\Fleet\MaintenanceAlerts::class)->run()['plans']);
        $this->assertSame('overdue', $plan->fresh()->alerted_state);
        $this->assertSame(0, app(\App\Domain\Fleet\MaintenanceAlerts::class)->run()['plans']);
        Carbon::setTestNow('2026-12-09 07:35:00');
        $this->assertSame(1, app(\App\Domain\Fleet\MaintenanceAlerts::class)->run()['plans']);

        // editar el plan (nuevo kilometraje) reinicia los avisos; pausado no avisa
        $this->put(route('fleet.plans.update', [$v, $plan]), ['name' => 'Cambio de aceite', 'tasks' => 'Aceite y filtro', 'every_km' => 3000, 'last_km' => 10250,
            'last_date' => '2026-12-09', 'active' => 0])->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertNull($plan->alerted_state);
        $this->assertFalse($plan->active);
        $this->assertSame('Aceite y filtro', $plan->tasks);
        $this->assertSame(0, app(\App\Domain\Fleet\MaintenanceAlerts::class)->run()['plans']);
    }

    public function test_superuser_deletes_a_rejected_fuel_load_with_its_reason_from_the_vehicle(): void
    {
        $v = $this->vehicle();
        $emp = Employee::factory()->create();
        $tech = $this->userWithRoles('tecnico');
        $load = FuelLoad::create(['vehicle_id' => $v->id, 'user_id' => $tech->id, 'employee_id' => $emp->id, 'loaded_at' => '2026-12-01 08:00:00',
            'odometer_km' => 9900, 'gallons' => 4, 'amount' => 1200, 'station' => 'Shell', 'payment' => 'efectivo', 'status' => 'rejected', 'review_note' => 'Recibo ilegible']);
        $manager = $this->userWithRoles('gerente');
        $this->actingAs($manager)->get(route('fleet.show', $v))->assertSee('Rechazo: Recibo ilegible')->assertDontSee('Eliminar carga');
        $this->delete(route('fleet.expenses.destroy', ['combustible', $load->id]), ['reason' => 'Carga duplicada del día'])->assertSessionHasErrors('reason');

        $super = $this->userWithRoles('superusuario');
        $this->actingAs($super)->get(route('fleet.show', $v))->assertSee('Eliminar carga');
        $this->delete(route('fleet.expenses.destroy', ['combustible', $load->id]), ['reason' => 'corto'])->assertSessionHasErrors('reason');
        $this->delete(route('fleet.expenses.destroy', ['combustible', $load->id]), ['reason' => 'Carga duplicada; la buena es la del mismo día a las 8:05'])->assertSessionHasNoErrors();
        $this->assertSoftDeleted('fuel_loads', ['id' => $load->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.expense_deleted', 'reason' => 'Carga duplicada; la buena es la del mismo día a las 8:05']);
        $this->get(route('fleet.show', $v))->assertSee('Cargas eliminadas (1)')->assertSee('Carga duplicada; la buena');
    }

    public function test_site_requests_menu_is_hidden_but_the_page_still_works(): void
    {
        $office = $this->userWithRoles('gerente');
        $this->actingAs($office)->get(route('cash.closing'))->assertDontSee('Solicitudes del sitio');
        $this->get(route('site.requests.index'))->assertOk();
        config(['portalkn.site_requests_menu' => true]);
        $this->get(route('cash.closing'))->assertSee('Solicitudes del sitio');
    }
}
