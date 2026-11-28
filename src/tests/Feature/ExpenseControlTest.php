<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\FuelLoad;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2.13 · Eliminar gastos erróneos (solo superusuario, con motivo y auditoría), autoaprobación reservada
 * a un solo superusuario, y entrada a la app para cualquier usuario con ficha enlazada.
 */
class ExpenseControlTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
        Carbon::setTestNow('2026-11-25 08:00:00');
        config(['portalkn.integration_clients' => ['sicf-rd' => self::SECRET]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string ...$roles): User
    {
        $u = $this->userWithRoles(...$roles);
        $u->forceFill(['employee_id' => Employee::factory()->create()->id])->save();

        return $u->fresh();
    }

    private function vehicle(int $km = 10000): Vehicle
    {
        return Vehicle::create(['code' => 'V-001', 'kind' => 'moto', 'plate' => 'K012345', 'brand' => 'Honda', 'odometer_km' => $km, 'status' => 'active']);
    }

    private function fuel(Vehicle $v, User $by, int $km, array $extra = []): FuelLoad
    {
        $load = FuelLoad::create($extra + ['vehicle_id' => $v->id, 'user_id' => $by->id, 'loaded_at' => now(), 'odometer_km' => $km, 'gallons' => 3,
            'amount' => 900, 'payment' => 'efectivo', 'status' => 'pending']);
        $v->forceFill(['odometer_km' => max($v->odometer_km, $km)])->save();

        return $load;
    }

    public function test_only_superuser_deletes_with_reason_and_it_is_audited(): void
    {
        $super = $this->staff('superusuario');
        $manager = $this->staff('gerente');
        $v = $this->vehicle();
        $ok = $this->fuel($v, $manager, 10100);
        $wrong = $this->fuel($v, $manager, 19000);   // kilometraje mal digitado
        $this->assertSame(19000, $v->fresh()->odometer_km);

        $this->actingAs($manager)->delete(route('fleet.expenses.destroy', ['combustible', $wrong->id]), ['reason' => 'Recibo duplicado por error'])
            ->assertSessionHasErrors('reason');
        $this->actingAs($super)->delete(route('fleet.expenses.destroy', ['combustible', $wrong->id]), ['reason' => 'corto'])->assertSessionHasErrors('reason');
        $this->assertNotSoftDeleted($wrong);

        $this->actingAs($super)->delete(route('fleet.expenses.destroy', ['combustible', $wrong->id]), ['reason' => 'Kilometraje y monto equivocados'])
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted($wrong);
        $row = FuelLoad::withTrashed()->find($wrong->id);
        $this->assertSame($super->id, $row->deleted_by);
        $this->assertSame('Kilometraje y monto equivocados', $row->delete_reason);
        $this->assertSame(10100, $v->fresh()->odometer_km);   // vuelve al mayor vigente
        $log = AuditLog::where('action', 'fleet.expense_deleted')->firstOrFail();
        $this->assertSame($super->id, $log->actor_id);
        $this->assertSame('Kilometraje y monto equivocados', $log->reason);
        $this->assertSame(19000, (int) $log->before['odometer_km']);

        // listas: el gerente no ve «Eliminados»; el superusuario sí
        $this->actingAs($manager)->get(route('fleet.expenses', ['estado' => 'deleted']))->assertOk()->assertDontSee('Kilometraje y monto equivocados');
        $this->actingAs($super)->get(route('fleet.expenses', ['estado' => 'deleted']))->assertOk()->assertSee('Kilometraje y monto equivocados');
        $this->actingAs($super)->get(route('fleet.expenses'))->assertOk()->assertSee('Eliminar gasto');
        $this->assertSame(1, FuelLoad::count());
        $this->assertTrue($ok->fresh()->exists);
    }

    public function test_sicf_stops_seeing_deleted_and_booked_ones_need_confirmation(): void
    {
        $super = $this->staff('superusuario');
        $clerk = $this->staff('encargado');
        $v = $this->vehicle();
        $booked = MaintenanceRecord::create(['vehicle_id' => $v->id, 'user_id' => $clerk->id, 'kind' => 'reparacion', 'description' => 'Goma', 'performed_at' => '2026-11-20',
            'amount' => 1200, 'payment' => 'efectivo', 'status' => 'approved', 'sicf_reference' => 'AS-2026-0001']);
        $free = MaintenanceRecord::create(['vehicle_id' => $v->id, 'user_id' => $clerk->id, 'kind' => 'reparacion', 'description' => 'Cadena', 'performed_at' => '2026-11-21',
            'amount' => 2500, 'payment' => 'efectivo', 'status' => 'approved']);
        $this->signed('GET', '/api/v1/fleet-expenses')->assertOk()->assertJsonPath('count', 1);

        $this->actingAs($super)->delete(route('fleet.expenses.destroy', ['mantenimiento', $free->id]), ['reason' => 'Factura de otro vehículo'])->assertSessionHasNoErrors();
        $this->signed('GET', '/api/v1/fleet-expenses')->assertOk()->assertJsonPath('count', 0);
        $this->signed('PUT', '/api/v1/fleet-expenses/mantenimiento/'.$free->id.'/sicf', ['reference' => 'AS-9'])->assertNotFound();

        $this->actingAs($super)->delete(route('fleet.expenses.destroy', ['mantenimiento', $booked->id]), ['reason' => 'Gasto registrado dos veces'])
            ->assertSessionHasErrors('reason');
        $this->assertNotSoftDeleted($booked);
        $this->actingAs($super)->delete(route('fleet.expenses.destroy', ['mantenimiento', $booked->id]), ['reason' => 'Gasto registrado dos veces', 'confirm_sicf' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted($booked);
    }

    public function test_self_approval_is_reserved_to_one_superuser(): void
    {
        $owner = $this->staff('superusuario');
        $other = $this->staff('superusuario');
        $v = $this->vehicle();
        $a = $this->fuel($v, $owner, 10100);
        $b = $this->fuel($v, $other, 10200);

        // sin el privilegio, ni el superusuario aprueba lo suyo
        $this->actingAs($owner)->put(route('fleet.expenses.review', ['combustible', $a->id]), ['decision' => 'approve'])->assertSessionHasErrors('decision');

        $this->artisan('portalkn:self-approve', ['username' => $other->username])->assertSuccessful();
        $this->artisan('portalkn:self-approve', ['username' => $owner->username, '--if-none' => true])->assertSuccessful();
        $this->assertFalse($owner->fresh()->can_self_approve);   // ya lo tenía otro: --if-none no cambia
        $this->artisan('portalkn:self-approve', ['username' => $owner->username])->assertSuccessful();
        $this->assertTrue($owner->fresh()->can_self_approve);
        $this->assertFalse($other->fresh()->can_self_approve);   // exclusivo
        $this->assertSame(1, User::where('can_self_approve', true)->count());

        $this->actingAs($owner->fresh())->put(route('fleet.expenses.review', ['combustible', $a->id]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $a->fresh()->status);
        $this->assertTrue((bool) data_get(AuditLog::where('action', 'fleet.expense_approved')->latest('id')->first()->after, 'self_approved'));
        $this->actingAs($other->fresh())->put(route('fleet.expenses.review', ['combustible', $b->id]), ['decision' => 'approve'])->assertSessionHasErrors('decision');

        // solo superusuarios; y no se puede asignar en masa desde un formulario
        $manager = $this->staff('gerente');
        $this->artisan('portalkn:self-approve', ['username' => $manager->username])->assertFailed();
        $manager->fill(['can_self_approve' => true])->save();
        $this->assertFalse($manager->fresh()->can_self_approve);
        $this->artisan('portalkn:self-approve', ['--off' => true])->assertSuccessful();
        $this->assertSame(0, User::where('can_self_approve', true)->count());
    }

    public function test_any_user_with_linked_employee_can_use_the_app_self_service(): void
    {
        $office = $this->staff('secretaria');
        $res = $this->postJson('/api/mobile/v1/login', ['username' => $office->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])
            ->assertCreated()->assertJsonPath('field', false)->assertJsonPath('config.locations.days', []);
        $auth = ['Authorization' => 'Bearer '.$res->json('token')];
        $this->withHeaders($auth)->getJson('/api/mobile/v1/me')->assertOk()->assertJsonPath('field', false);
        $this->withHeaders($auth)->getJson('/api/mobile/v1/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->withHeaders($auth)->postJson('/api/mobile/v1/locations', ['points' => [['lat' => 18.43, 'lng' => -69.63, 'recorded_at' => now()->toIso8601String()]]])
            ->assertOk()->assertJsonPath('saved', 0);

        $unlinked = $this->userWithRoles('secretaria');
        $this->postJson('/api/mobile/v1/login', ['username' => $unlinked->username, 'password' => self::PASSWORD, 'device_name' => 'x'])
            ->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'ficha de empleado'));

        $tech = $this->staff('tecnico');
        $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'x'])
            ->assertCreated()->assertJsonPath('field', true);
    }

    private function signed(string $method, string $uri, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $headers = RequestSigner::headers('sicf-rd', self::SECRET, $method, $uri, $raw);

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json']), $raw);
    }
}
