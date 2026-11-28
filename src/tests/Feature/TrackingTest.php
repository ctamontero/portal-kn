<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLocation;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\DomispFake;
use Tests\TestCase;

class TrackingTest extends TestCase
{
    use DomispFake, RefreshDatabase;

    private const GPS = ['gps_lat' => '18.4521003', 'gps_lng' => '-69.6312007', 'gps_acc' => '12'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }

    public function test_address_map_and_service_data_appear_only_after_en_route(): void
    {
        $this->configureDomisp();
        $this->fakeDomisp();
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id,
            'client_name' => 'Ana Reyes', 'nic' => 'KN-0042', 'client_phone' => '809-555-0142', 'address' => 'Calle Duarte 10',
            'latitude' => 18.44, 'longitude' => -69.61, 'title' => 'Sin internet', 'description' => 'LOS en rojo']);

        $this->actingAs($techUser)->get(route('orders.show', [$order, 'consultar' => 1]))->assertOk()
            ->assertSee('Ana Reyes')->assertSee('KN-0042')->assertSee('Sin internet')->assertSee('LOS en rojo')
            ->assertDontSee('Calle Duarte 10')->assertDontSee('809-555-0142')->assertDontSee('Cómo llegar')
            ->assertDontSee('Ver en Google Maps')->assertDontSee('Ver datos técnicos del servicio')->assertDontSee('50 Mbps');
        Http::assertNothingSent();
        $this->actingAs($techUser)->get(route('orders.mine'))->assertDontSee('Calle Duarte 10');

        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'en_route'])->assertSessionHasNoErrors();
        $this->actingAs($techUser)->get(route('orders.show', $order))->assertOk()
            ->assertSee('Calle Duarte 10')->assertSee('Cómo llegar')->assertSee('Ver en Google Maps')->assertSee('Ver datos técnicos del servicio');
        $this->actingAs($techUser)->get(route('orders.show', [$order, 'consultar' => 1]))->assertSee('50 Mbps');

        // Pospuesta antes de salir: sigue oculta
        $other = WorkOrder::factory()->create(['status' => 'postponed', 'status_before_postpone' => 'assigned', 'assigned_employee_id' => $tech->id, 'address' => 'Calle Oculta 5']);
        $this->actingAs($techUser)->get(route('orders.show', $other))->assertDontSee('Calle Oculta 5');
        // La oficina siempre la ve
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('orders.show', $other))->assertSee('Calle Oculta 5');
    }

    public function test_each_step_saves_gps_visible_only_to_the_office(): void
    {
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id]);

        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'en_route'] + self::GPS)->assertSessionHasNoErrors();
        $event = WorkOrderEvent::where('work_order_id', $order->id)->where('to_status', 'en_route')->firstOrFail();
        $this->assertSame(18.4521003, $event->details['gps']['lat']);
        $this->assertSame(12, $event->details['gps']['acc']);
        $this->assertDatabaseHas('employee_locations', ['employee_id' => $tech->id, 'source' => 'step', 'work_order_id' => $order->id, 'step' => 'en_route']);

        $this->actingAs($techUser)->get(route('orders.show', $order))->assertOk()->assertDontSee('18.4521003')->assertDontSee('📍 ubicación');
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('orders.show', $order))->assertSee('📍 ubicación')->assertSee('18.4521003');
        $this->actingAs($this->userWithRoles('asistente'))->get(route('orders.show', $order))->assertOk()->assertDontSee('📍 ubicación');

        // Sin GPS (permiso negado en el teléfono) el paso se registra igual
        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'in_progress', 'gps_lat' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $order->fresh()->status);
        $this->assertSame(1, EmployeeLocation::count());
    }

    public function test_periodic_location_respects_schedule_and_interval(): void
    {
        [$techUser, $tech] = $this->technician();
        $tz = config('portalkn.timezone');

        Carbon::setTestNow(Carbon::parse('2026-11-23 10:00', $tz)); // lunes
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertOk()->assertJson(['saved' => false]); // muy pronto
        Carbon::setTestNow(Carbon::parse('2026-11-23 10:05', $tz));
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertJson(['saved' => true]);

        Carbon::setTestNow(Carbon::parse('2026-11-22 10:00', $tz)); // domingo
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertJson(['saved' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-28 19:59', $tz)); // sábado, último minuto
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertJson(['saved' => true]);
        Carbon::setTestNow(Carbon::parse('2026-11-28 20:00', $tz));
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertJson(['saved' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-24 07:59', $tz));
        $this->actingAs($techUser)->postJson(route('location.store'), self::GPS)->assertJson(['saved' => false]);

        $this->assertSame(3, EmployeeLocation::where('employee_id', $tech->id)->where('source', 'periodic')->count());
        $this->actingAs($techUser)->postJson(route('location.store'), ['gps_lat' => 120, 'gps_lng' => 0])->assertStatus(422);
        $this->actingAs($this->userWithRoles('secretaria'))->postJson(route('location.store'), self::GPS)->assertForbidden();
    }

    public function test_periodic_location_is_shown_in_the_profile_only_to_the_office(): void
    {
        [$techUser, $tech] = $this->technician();
        EmployeeLocation::create(['employee_id' => $tech->id, 'source' => 'periodic', 'latitude' => 18.45, 'longitude' => -69.61, 'accuracy' => 8, 'recorded_at' => now()]);

        $this->actingAs($this->userWithRoles('gerente'))->get(route('people.employees.show', $tech))->assertOk()
            ->assertSee('Ubicación periódica del técnico')->assertSee('18.45%2C-69.61', false);
        $this->actingAs($this->userWithRoles('encargado'))->get(route('people.employees.show', $tech))->assertSee('Ubicación periódica del técnico');

        $ceo = $this->userWithRoles('superusuario');
        $limited = $this->userWithRoles('gerente');
        app(\App\Domain\Identity\AccessControlService::class)->setOverride($ceo, $limited, 'locations.view', 'deny', 'Sin acceso a ubicaciones');
        $this->actingAs($limited->fresh())->get(route('people.employees.show', $tech))->assertOk()->assertDontSee('Ubicación periódica del técnico');

        $this->actingAs($techUser)->get(route('my-profile'))->assertOk()->assertDontSee('Ubicación periódica');
    }

    public function test_tracking_runs_only_for_field_technicians(): void
    {
        [$techUser] = $this->technician();
        $this->actingAs($techUser)->get(route('orders.mine'))->assertSee('tracking-config', false)->assertDontSee('registra la ubicación');

        $office = $this->userWithRoles('gerente');
        $office->forceFill(['employee_id' => Employee::factory()->create()->id])->save();
        $this->actingAs($office->fresh())->get(route('dashboard'))->assertDontSee('tracking-config', false);
    }

    public function test_tailscale_https_links(): void
    {
        $this->get('http://sicf-stg.tail1234.ts.net/login')->assertOk()
            ->assertSee('https://sicf-stg.tail1234.ts.net', false)->assertDontSee('http://sicf-stg.tail1234.ts.net', false);
    }
}
