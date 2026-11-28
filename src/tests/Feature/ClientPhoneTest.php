<?php

namespace Tests\Feature;

use App\Domain\Orders\WorkOrderService;
use App\Models\Employee;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\DomispFake;
use Tests\TestCase;

/** 2.11 · Teléfono del cliente: se completa al marcar «En camino» (ticket, servicio o ficha en DomISP) y se muestra al técnico. */
class ClientPhoneTest extends TestCase
{
    use DomispFake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
    }

    public function test_finds_phone_in_any_field_preferring_cellphones(): void
    {
        $this->assertSame('829-555-0101', WorkOrderService::findPhone(['client' => ['telefono_casa' => '809-555-0100', 'celular' => '829-555-0101']]));
        $this->assertSame('8095550100', WorkOrderService::findPhone(['data' => [['contact' => ['phone' => 8095550100]]]]));
        $this->assertNull(WorkOrderService::findPhone(['phone' => '123', 'name' => 'Ana']));
        $this->assertNull(WorkOrderService::findPhone(null));
    }

    public function test_en_route_fills_and_shows_the_phone(): void
    {
        $this->configureDomisp();
        Http::fake(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return match ($q['resource'] ?? '') {
                'services' => Http::response(['status' => 'success', 'data' => ['plan' => '50 Mbps', 'client' => ['cellphone' => '849-555-0177']]]),
                default => Http::response(['status' => 'error', 'message' => 'no'], 404),
            };
        });
        $employee = Employee::factory()->create();
        $tech = $this->userWithRoles('tecnico');
        $tech->forceFill(['employee_id' => $employee->id])->save();
        $order = WorkOrder::factory()->create(['assigned_employee_id' => $employee->id, 'status' => 'assigned', 'client_phone' => null, 'nic' => 'KN-0042']);

        $this->actingAs($tech->fresh())->get(route('orders.show', $order))->assertOk()->assertDontSee('849-555-0177');
        Http::assertNothingSent();
        app(WorkOrderService::class)->advance($tech->fresh(), $order, 'en_route');
        $this->assertSame('849-555-0177', $order->fresh()->client_phone);
        $this->actingAs($tech->fresh())->get(route('orders.show', $order))->assertOk()->assertSee('849-555-0177');

        // Si el ticket ya lo traía en otro campo, no se consulta DomISP
        $other = WorkOrder::factory()->create(['assigned_employee_id' => $employee->id, 'status' => 'assigned', 'client_phone' => null,
            'remote_payload' => ['id' => 9, 'movil_cliente' => '809-555-0123']]);
        app(WorkOrderService::class)->advance($tech->fresh(), $other, 'en_route');
        $this->assertSame('809-555-0123', $other->fresh()->client_phone);
    }
}
