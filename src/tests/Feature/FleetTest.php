<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use App\Models\Employee;
use App\Models\FleetDocument;
use App\Models\FuelLoad;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/** 2.9 · Flotilla: vehículos, asignación, combustible, inspección, mantenimiento, documentos, aprobación y API del SICF. */
class FleetTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
        Carbon::setTestNow('2026-11-23 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $role): User
    {
        $e = Employee::factory()->create();
        $u = $this->userWithRoles($role);
        $u->forceFill(['employee_id' => $e->id])->save();

        return $u->fresh();
    }

    private function photo(string $name = 'recibo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::JPEG));
    }

    private function vehicleFor(User $manager, ?User $driver = null, int $km = 10000): Vehicle
    {
        $this->actingAs($manager)->post(route('fleet.store'), ['kind' => 'moto', 'plate' => 'k 012345', 'brand' => 'Honda', 'model' => 'XR150',
            'year' => 2023, 'fuel_type' => 'gasolina', 'odometer_km' => $km, 'status' => 'active'])->assertSessionHasNoErrors();
        $v = Vehicle::latest('id')->firstOrFail();
        if ($driver) {
            $this->actingAs($manager)->put(route('fleet.assign', $v), ['employee_id' => $driver->employee_id])->assertSessionHasNoErrors();
        }

        return $v->fresh();
    }

    private function inspectionItems(string $value = 'ok'): array
    {
        return array_fill_keys(array_keys(VehicleInspection::ITEMS), $value);
    }

    public function test_vehicles_assignment_and_permissions(): void
    {
        $manager = $this->staff('gerente');
        $tech = $this->staff('tecnico');
        $v = $this->vehicleFor($manager, $tech);
        $this->assertSame('V-001', $v->code);
        $this->assertSame('K012345', $v->plate);
        $this->assertSame($tech->employee_id, $v->assigned_employee_id);
        $this->assertSame(1, $v->assignments()->count());

        $other = $this->staff('tecnico');
        $this->actingAs($manager)->put(route('fleet.assign', $v), ['employee_id' => $other->employee_id])->assertSessionHasNoErrors();
        $this->assertNotNull($v->assignments()->where('employee_id', $tech->employee_id)->value('to_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.vehicle_assigned']);

        $this->actingAs($this->staff('secretaria'))->get(route('fleet.show', $v))->assertOk()->assertSee('K012345');
        $this->actingAs($this->staff('secretaria'))->get(route('fleet.create'))->assertForbidden();
        $this->actingAs($tech)->get(route('fleet.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('fleet.index'))->assertOk()->assertSee('V-001');
    }

    public function test_driver_registers_fuel_with_receipt_and_sane_odometer(): void
    {
        $manager = $this->staff('gerente');
        $tech = $this->staff('tecnico');
        $v = $this->vehicleFor($manager, $tech);
        $base = ['gallons' => '1.5', 'amount' => '450', 'payment' => 'efectivo'];

        $this->actingAs($tech)->post(route('account.vehicle.fuel'), $base + ['odometer_km' => 10120])->assertSessionHasErrors('odometer_km'); // sin recibo
        $this->actingAs($tech)->post(route('account.vehicle.fuel'), $base + ['odometer_km' => 9000, 'receipt' => $this->photo()])->assertSessionHasErrors('odometer_km');
        $this->actingAs($tech)->post(route('account.vehicle.fuel'), $base + ['odometer_km' => 19000, 'receipt' => $this->photo()])->assertSessionHasErrors('odometer_km');
        $this->actingAs($tech)->post(route('account.vehicle.fuel'), $base + ['odometer_km' => 10120, 'receipt' => $this->photo()])->assertSessionHasNoErrors();
        $load = FuelLoad::firstOrFail();
        $this->assertSame('pending', $load->status);
        $this->assertSame(10120, $v->fresh()->odometer_km);
        Storage::disk('local')->assertExists($load->receipt_path);
        $this->actingAs($tech)->get(route('fleet.file', ['combustible', $load->id]))->assertOk();
        $this->actingAs($this->staff('tecnico'))->get(route('fleet.file', ['combustible', $load->id]))->assertForbidden();

        // segunda carga: rendimiento km/galón
        Carbon::setTestNow('2026-11-24 08:00:00');
        $h = ['Authorization' => 'Bearer '.$this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->json('token'), 'Accept' => 'application/json'];
        $this->withHeaders($h)->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10270, 'gallons' => '1.5', 'amount' => '450', 'receipt' => $this->photo()])->assertCreated();
        $this->withHeaders($h)->getJson('/api/mobile/v1/vehicle')->assertOk()->assertJsonPath('data.plate', 'K012345')->assertJsonPath('data.fuel.0.km_per_gallon', fn ($v) => (float) $v === 100.0);

        $this->actingAs($this->staff('tecnico'))->post(route('account.vehicle.fuel'), $base + ['odometer_km' => 1, 'receipt' => $this->photo()])
            ->assertSessionHasErrors('odometer_km'); // sin vehículo asignado
        $this->actingAs($tech)->get(route('account.vehicle'))->assertOk()->assertSee('K012345');
    }

    public function test_daily_inspection_requires_every_item_and_notes_on_failure(): void
    {
        $manager = $this->staff('gerente');
        $tech = $this->staff('tecnico');
        $v = $this->vehicleFor($manager, $tech);
        $items = $this->inspectionItems();

        $this->actingAs($tech)->post(route('account.vehicle.inspect'), ['odometer_km' => 10000, 'items' => array_slice($items, 0, 3)])->assertSessionHasErrors('items');
        $items['frenos'] = 'falla';
        $this->actingAs($tech)->post(route('account.vehicle.inspect'), ['odometer_km' => 10000, 'items' => $items])->assertSessionHasErrors('items');
        $this->actingAs($tech)->post(route('account.vehicle.inspect'), ['odometer_km' => 10010, 'items' => $items, 'notes' => 'El freno trasero suena',
            'photos' => [$this->photo('freno.jpg')]])->assertSessionHasNoErrors();
        $i = VehicleInspection::firstOrFail();
        $this->assertTrue($i->has_issues);
        $this->assertSame(['frenos'], $i->failures());
        $this->assertTrue($v->fresh()->inspectedToday());
        $this->actingAs($manager)->get(route('fleet.show', $v))->assertOk()->assertSee('El freno trasero suena');
        $this->actingAs($manager)->get(route('fleet.file', ['inspeccion', $i->id, 0]))->assertOk();

        $this->expectException(LogicException::class);
        $i->delete();
    }

    public function test_maintenance_plans_documents_and_alerts(): void
    {
        $manager = $this->staff('gerente');
        $tech = $this->staff('tecnico');
        $v = $this->vehicleFor($manager, $tech, 12800);
        $this->actingAs($manager)->post(route('fleet.plans.store', $v), ['name' => 'Cambio de aceite', 'every_km' => 3000, 'last_km' => 10000, 'last_date' => '2026-10-01'])
            ->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('fleet.plans.store', $v), ['name' => 'Sin intervalo'])->assertSessionHasErrors('every_km');
        $plan = MaintenancePlan::firstOrFail();
        $this->assertSame('soon', $plan->state(12800));
        $this->assertSame('overdue', $plan->state(13000));

        $this->actingAs($manager)->post(route('fleet.documents.store'), ['vehicle_id' => $v->id, 'type' => 'seguro', 'number' => 'POL-77', 'expires_at' => '2026-12-03'])
            ->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('fleet.documents.store'), ['employee_id' => $tech->employee_id, 'type' => 'licencia', 'number' => 'LIC-1', 'expires_at' => '2026-11-01'])
            ->assertSessionHasNoErrors();
        $this->assertSame('soon', FleetDocument::where('type', 'seguro')->first()->state());
        $this->assertSame('expired', FleetDocument::where('type', 'licencia')->first()->state());
        $this->actingAs($manager)->get(route('fleet.index'))->assertOk()->assertSee('Cambio de aceite')->assertSee('Por vencer')->assertSee('Sin inspección hoy');

        // al registrar el cambio de aceite, el plan se reinicia
        $this->actingAs($manager)->post(route('fleet.maintenance', $v), ['kind' => 'preventivo', 'maintenance_plan_id' => $plan->id, 'description' => 'Aceite 20W50 y filtro',
            'workshop' => 'Taller Andrés', 'performed_at' => '2026-11-23', 'odometer_km' => 12900, 'amount' => '1850', 'payment' => 'efectivo'])->assertSessionHasNoErrors();
        $this->assertSame('ok', $plan->fresh()->state(12900));
        $this->assertSame(15900, $plan->fresh()->nextKm());
    }

    public function test_expenses_need_approval_by_someone_else_and_go_to_sicf(): void
    {
        config(['portalkn.integration_clients' => ['sicf-rd' => self::SECRET]]);
        $manager = $this->staff('gerente');
        $boss = $this->staff('gerente');
        $clerk = $this->staff('encargado');
        $tech = $this->staff('tecnico');
        $v = $this->vehicleFor($manager, $tech);

        $this->actingAs($clerk)->post(route('fleet.maintenance', $v), ['kind' => 'reparacion', 'description' => 'Cambio de cadena', 'performed_at' => '2026-11-22',
            'amount' => '2500', 'payment' => 'caja_chica'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('fleet.maintenance', $v), ['kind' => 'reparacion', 'description' => 'Goma nueva', 'performed_at' => '2026-11-22',
            'amount' => '1200', 'payment' => 'efectivo'])->assertSessionHasNoErrors();
        [$chain, $tire] = MaintenanceRecord::orderBy('id')->get()->all();

        // 2.23 · el/la encargado/a aprueba combustible, pero el mantenimiento sigue siendo de la gerencia
        $this->actingAs($clerk)->put(route('fleet.expenses.review', ['mantenimiento', $chain->id]), ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertSame('pending', $chain->fresh()->status);
        $this->actingAs($manager)->put(route('fleet.expenses.review', ['mantenimiento', $tire->id]), ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->actingAs($manager)->put(route('fleet.expenses.review', ['mantenimiento', $chain->id]), ['decision' => 'reject'])->assertSessionHasErrors('decision');
        $this->actingAs($manager)->put(route('fleet.expenses.review', ['mantenimiento', $chain->id]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($boss)->put(route('fleet.expenses.review', ['mantenimiento', $tire->id]), ['decision' => 'reject', 'note' => 'Falta la factura'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $chain->fresh()->status);
        $this->assertSame('rejected', $tire->fresh()->status);
        $this->actingAs($manager)->get(route('fleet.expenses', ['estado' => 'approved']))->assertOk()->assertSee('Cambio de cadena');

        // el SICF ve solo lo aprobado y aún no contabilizado
        $this->getJson('/api/v1/fleet-expenses')->assertStatus(401);
        $this->signed('GET', '/api/v1/fleet-expenses')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.key', 'mantenimiento-'.$chain->id)->assertJsonPath('data.0.amount', '2500.00')->assertJsonPath('data.0.payment', 'caja_chica');
        $this->signed('PUT', '/api/v1/fleet-expenses/mantenimiento/'.$chain->id.'/sicf', ['reference' => 'AS-2026-0457'])->assertOk();
        $this->signed('PUT', '/api/v1/fleet-expenses/mantenimiento/'.$chain->id.'/sicf', ['reference' => 'OTRO-1'])->assertStatus(409);
        $this->signed('PUT', '/api/v1/fleet-expenses/mantenimiento/'.$tire->id.'/sicf', ['reference' => 'AS-1'])->assertNotFound();
        $this->signed('GET', '/api/v1/fleet-expenses')->assertOk()->assertJsonPath('count', 0);
        $this->assertSame('AS-2026-0457', $chain->fresh()->sicf_reference);
    }

    public function test_secretary_supervisor_and_manager_approve_fuel_but_not_their_own_nor_maintenance(): void
    {
        $manager = $this->staff('gerente');
        $sec = $this->staff('secretaria');
        $enc = $this->staff('encargado');
        $tech = $this->staff('tecnico');
        $v = $this->vehicleFor($manager, $tech);
        $base = ['gallons' => '2.5', 'amount' => '750', 'payment' => 'efectivo'];
        foreach ([10120, 10240, 10360] as $km) {
            $this->actingAs($tech)->post(route('account.vehicle.fuel'), $base + ['odometer_km' => $km, 'receipt' => $this->photo()])->assertSessionHasNoErrors();
        }
        [$a, $b, $c] = \App\Models\FuelLoad::orderBy('id')->get()->all();
        $this->actingAs($manager)->post(route('fleet.maintenance', $v), ['kind' => 'reparacion', 'description' => 'Frenos', 'performed_at' => now()->toDateString(),
            'amount' => '900', 'payment' => 'efectivo'])->assertSessionHasNoErrors();
        $m = MaintenanceRecord::latest('id')->firstOrFail();

        // la secretaría ve el contador y los botones de combustible, no los de mantenimiento
        $this->actingAs($sec)->get(route('fleet.expenses'))->assertOk()->assertSee(route('fleet.expenses.review', ['combustible', $a->id]))
            ->assertDontSee(route('fleet.expenses.review', ['mantenimiento', $m->id]));
        $this->put(route('fleet.expenses.review', ['combustible', $a->id]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->put(route('fleet.expenses.receipt', $b), ['ncf' => 'B0100000123'])->assertSessionHasNoErrors();
        $this->put(route('fleet.expenses.review', ['combustible', $b->id]), ['decision' => 'reject', 'note' => 'Recibo ilegible'])->assertSessionHasNoErrors();
        $this->put(route('fleet.expenses.review', ['mantenimiento', $m->id]), ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->actingAs($enc)->put(route('fleet.expenses.review', ['combustible', $c->id]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', 'rejected', 'approved', 'pending'], [$a->fresh()->status, $b->fresh()->status, $c->fresh()->status, $m->fresh()->status]);
        $this->assertSame($sec->id, $a->fresh()->reviewed_by);

        // el técnico no aprueba
        $this->actingAs($tech)->put(route('fleet.expenses.review', ['combustible', $c->id]), ['decision' => 'approve'])->assertForbidden();
    }

    private function signed(string $method, string $uri, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $headers = RequestSigner::headers('sicf-rd', self::SECRET, $method, $uri, $raw);

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json']), $raw);
    }
}
