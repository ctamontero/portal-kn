<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLocation;
use App\Models\FtthElement;
use App\Models\FtthNapCheck;
use App\Models\FtthPort;
use App\Models\OrderSetting;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.35 · Actualizar la caja NAP al cerrar la orden y ubicación de los superusuarios solo para superusuarios. */
class NapCheckAndLocationPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        OrderSetting::current()->update(['survey_enabled' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $role, string $first): User
    {
        $e = Employee::factory()->create(['first_name' => $first, 'last_name' => 'Prueba', 'hire_date' => '2025-01-01']);
        $u = $this->userWithRoles($role);
        $u->forceFill(['employee_id' => $e->id])->save();

        return $u->fresh();
    }

    private function nap(): FtthElement
    {
        return FtthElement::create(['type' => 'nap', 'code' => 'NAP-012', 'name' => 'Calle Duarte', 'geometry_type' => 'Point', 'geometry' => [-69.64, 18.45], 'status' => 'active',
            'latitude' => 18.4500, 'longitude' => -69.6400, 'total_ports' => 4, 'reserved_ports' => 0]);
    }

    public function test_technician_confirms_nap_ports_when_closing_the_order(): void
    {
        $tech = $this->staff('tecnico', 'Juan');
        $nap = $this->nap();
        $order = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->employee_id, 'nic' => 'NIC100',
            'latitude' => 18.4501, 'longitude' => -69.6401, 'started_at' => now(), 'evidence_confirmed_at' => now(), 'resolution_saved_at' => now(),
            'resolution' => 'Cambio de conector']);
        // puerto 1: cliente NIC100 (esta orden); puerto 2: otro cliente
        FtthPort::create(['ftth_element_id' => $nap->id, 'port' => 1, 'active_key' => FtthPort::key($nap->id, 1), 'status' => 'active', 'nic' => 'NIC100', 'client_name' => 'Ana', 'work_order_id' => $order->id]);
        $other = FtthPort::create(['ftth_element_id' => $nap->id, 'port' => 2, 'active_key' => FtthPort::key($nap->id, 2), 'status' => 'active', 'nic' => 'NIC200', 'client_name' => 'Luis']);

        $this->actingAs($tech)->get(route('orders.show', $order))->assertOk()->assertSee('Actualizar caja NAP')->assertSee('NAP-012')->assertSee('Portal: NIC200 · Luis');

        // el técnico ve: 1 ocupado, 2 libre (¡el portal dice Luis!), 3 ocupado sin registrar, 4 dañado
        $this->post(route('orders.nap-check', $order), ['nap_id' => $nap->id, 'ports' => [1 => 'occupied', 2 => 'free', 3 => 'occupied']])
            ->assertSessionHasErrors('nap');   // falta el 4
        $this->post(route('orders.nap-check', $order), ['nap_id' => $nap->id, 'ports' => [1 => 'occupied', 2 => 'free', 3 => 'occupied', 4 => 'damaged']])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, '1 diferencia'));
        $check = FtthNapCheck::firstOrFail();
        $this->assertSame([1, 2, 1], [$check->free_count, $check->occupied_count, $check->damaged_count]);
        $this->assertSame(2, $check->discrepancies[0]['port']);
        $this->assertSame('active', $other->fresh()->status, 'Un cliente registrado nunca se suelta solo.');
        $this->assertSame(FtthNapCheck::UNREGISTERED, FtthPort::active()->where('ftth_element_id', $nap->id)->where('port', 3)->value('client_name'));
        $this->assertSame(FtthNapCheck::DAMAGED, FtthPort::active()->where('ftth_element_id', $nap->id)->where('port', 4)->value('client_name'));
        $this->assertNotNull($nap->fresh()->checked_at);
        $this->assertSame(0, $nap->fresh()->freePorts());

        // una segunda revisión: el 3 sí estaba libre → se suelta la marca
        $this->post(route('orders.nap-check', $order), ['nap_id' => $nap->id, 'ports' => [1 => 'occupied', 2 => 'occupied', 3 => 'free', 4 => 'damaged']])->assertSessionHasNoErrors();
        $this->assertNull(FtthPort::active()->where('ftth_element_id', $nap->id)->where('port', 3)->first());

        // la oficina revisa la diferencia: libera el puerto de Luis y la marca resuelta
        $office = $this->userWithRoles('superusuario');
        $this->actingAs($office)->get(route('ftth.nap-checks'))->assertOk()->assertSee('NIC200')->assertSee('Liberar');
        $this->put(route('ftth.ports.release', $other), ['reason' => 'Revisión de caja'])->assertSessionHasNoErrors();
        $this->assertSame('released', $other->fresh()->status);
        $this->put(route('ftth.nap-checks.resolve', $check))->assertSessionHasNoErrors();
        $this->assertNotNull($check->fresh()->resolved_at);
        $this->actingAs($tech)->get(route('ftth.nap-checks'))->assertForbidden();

        // obligatoria: sin revisión no se completa
        $order2 = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->employee_id, 'latitude' => 18.4501, 'longitude' => -69.6401,
            'started_at' => now(), 'evidence_confirmed_at' => now(), 'resolution_saved_at' => now(), 'resolution' => 'Revisión de señal']);
        $this->actingAs($office)->put(route('admin.settings.orders.update'), ['unstarted_hours' => 6, 'reminder_minutes' => 5, 'business_hours_only' => '1',
            'survey_enabled' => '0', 'survey_close_hours' => 24, 'nap_check_mode' => 'required', 'nap_check_fields' => ['ports', 'notes']])->assertSessionHasNoErrors();
        $this->assertSame(['ports', 'notes'], OrderSetting::current()->napFields());
        $this->actingAs($tech)->put(route('orders.complete', $order2))->assertSessionHasErrors('access');
        $t = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->json('token');
        $this->withHeaders(['Authorization' => 'Bearer '.$t])->getJson("/api/mobile/v1/orders/{$order2->id}/nap-check")->assertOk()
            ->assertJsonPath('data.required', true)->assertJsonPath('data.nap.code', 'NAP-012')->assertJsonCount(4, 'data.nap.ports');
        $this->withHeaders(['Authorization' => 'Bearer '.$t])->postJson("/api/mobile/v1/orders/{$order2->id}/nap-check", ['nap_id' => $nap->id,
            'ports' => ['1' => 'occupied', '2' => 'free', '3' => 'free', '4' => 'damaged'], 'notes' => 'Tapa floja'])->assertOk();
        $this->flushHeaders();
        $this->actingAs($tech)->put(route('orders.complete', $order2))->assertSessionHasNoErrors();
        $this->assertSame('completed', $order2->fresh()->status);
    }

    public function test_superuser_location_is_only_visible_to_other_superusers(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $boss = $this->staff('superusuario', 'Jefe');
        $tech = $this->staff('tecnico', 'Juan');
        $sec = $this->userWithRoles('secretaria');
        $other = $this->userWithRoles('superusuario');
        foreach ([$boss, $tech] as $u) {
            EmployeeLocation::create(['employee_id' => $u->employee_id, 'user_id' => $u->id, 'source' => 'periodic', 'latitude' => 18.45, 'longitude' => -69.64,
                'accuracy' => 10, 'recorded_at' => now()->subMinute()]);
        }

        $names = fn ($user) => collect($this->actingAs($user)->getJson(route('orders.board.data'))->assertOk()->json('technicians'))->pluck('name')->all();
        $this->assertSame(['Juan Prueba'], $names($sec));
        $this->assertEqualsCanonicalizing(['Jefe Prueba', 'Juan Prueba'], $names($other));
        $this->actingAs($sec)->get(route('people.employees.route', $boss->employee_id))->assertForbidden();
        $this->actingAs($sec)->get(route('people.employees.route', $tech->employee_id))->assertOk();
        $this->actingAs($other)->get(route('people.employees.route', $boss->employee_id))->assertOk();
    }
}
