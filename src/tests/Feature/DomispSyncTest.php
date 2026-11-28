<?php

namespace Tests\Feature;

use App\Domain\Orders\DomispSync;
use App\Models\DomispSyncRun;
use App\Models\Employee;
use App\Models\IntegrationSetting;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\DomispFake;
use Tests\TestCase;

class DomispSyncTest extends TestCase
{
    use DomispFake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
    }

    private function ticket(array $overrides = []): array
    {
        return $overrides + [
            'id' => 501, 'nic' => 'kn-0042', 'client_name' => 'Ana Reyes', 'phone' => '809-555-0142',
            'address' => 'Calle Duarte 10, Andrés', 'coordinates' => '18.4410,-69.6105', 'zone_name' => 'Andrés',
            'plan_name' => 'FTTH 50', 'title' => 'Sin internet', 'description' => 'LOS en rojo', 'status' => 'pending',
            'created_at' => now()->subHours(2)->toDateTimeString(),
        ];
    }

    public function test_imports_new_tickets_and_skips_closed_ones(): void
    {
        $this->configureDomisp();
        $this->domispData['repair'] = [$this->ticket(), $this->ticket(['id' => 502, 'status' => 'Cerrada'])];
        $this->domispData['installation'] = [];
        $this->fakeDomisp();

        $run = app(DomispSync::class)->run('manual');
        $this->assertSame(1, $run->imported);
        $this->assertSame(0, $run->errors);

        $o = WorkOrder::where('domisp_order_id', 501)->firstOrFail();
        $this->assertSame('OT-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $o->code);
        $this->assertSame('KN-0042', $o->nic);
        $this->assertSame('pending', $o->status);
        $this->assertEqualsWithDelta(18.441, $o->latitude, 0.0001);
        $this->assertEqualsWithDelta(-69.6105, $o->longitude, 0.0001);
        $this->assertTrue($o->due_at->equalTo($o->opened_at->copy()->addMinutes(1440)), 'Plazo de soporte: 24 h desde que se abrió en DomISP.');
        $this->assertNull(WorkOrder::where('domisp_order_id', 502)->first());
        $this->assertDatabaseHas('work_order_events', ['work_order_id' => $o->id, 'type' => 'imported']);
        Http::assertSent(fn ($r) => $r->hasHeader('X-API-Key', 'clave-domisp-de-prueba') && str_contains($r->url(), 'type=repair'));
    }

    public function test_ticket_assigned_in_domisp_to_a_linked_technician_is_assigned(): void
    {
        $this->configureDomisp();
        $tech = Employee::factory()->create(['domisp_staff_id' => 31]);
        $this->domispData['repair'] = [$this->ticket(['assigned_staff_id' => 31])];
        $this->domispData['installation'] = [];
        $this->fakeDomisp();

        app(DomispSync::class)->run();
        $o = WorkOrder::firstOrFail();
        $this->assertSame('assigned', $o->status);
        $this->assertSame($tech->id, $o->assigned_employee_id);
    }

    public function test_second_run_updates_and_completes_orders_closed_in_domisp(): void
    {
        $this->configureDomisp();
        $this->domispData['installation'] = [];
        $this->domispData['repair'] = [$this->ticket()];
        $this->fakeDomisp();
        app(DomispSync::class)->run();
        $o = WorkOrder::firstOrFail();
        $due = $o->due_at;

        $this->domispData['repair'] = [$this->ticket(['status' => 'in_process', 'address' => 'Calle Duarte 12, Andrés', 'created_at' => now()->toDateTimeString()])];
        $run = app(DomispSync::class)->run();
        $this->assertSame(0, $run->imported);
        $this->assertSame(1, $run->updated);
        $o->refresh();
        $this->assertSame('Calle Duarte 12, Andrés', $o->address);
        $this->assertTrue($o->due_at->equalTo($due), 'El plazo no cambia al actualizar.');

        $this->domispData['repair'] = [$this->ticket(['status' => 'closed'])];
        $run = app(DomispSync::class)->run();
        $this->assertSame(1, $run->closed_remotely);
        $o->refresh();
        $this->assertSame('completed', $o->status);
        $this->assertSame('closed', $o->remote_close_state);
        $this->assertSame(1, WorkOrder::count());
    }

    public function test_errors_from_one_type_do_not_stop_the_other(): void
    {
        $this->configureDomisp();
        $this->domispData['repair'] = [$this->ticket()];
        $this->domispData['installation'] = null; // DomISP no reconoce el tipo
        $this->fakeDomisp();

        $run = app(DomispSync::class)->run();
        $this->assertSame(1, $run->imported);
        $this->assertSame(1, $run->errors);
        $this->assertStringContainsString('Tipo no soportado', $run->message);
    }

    public function test_disabled_integration_does_nothing(): void
    {
        $this->configureDomisp(enabled: false);
        $this->fakeDomisp();
        $run = app(DomispSync::class)->run();
        $this->assertStringContainsString('no está configurado', $run->message);
        Http::assertNothingSent();
    }

    public function test_settings_store_the_key_encrypted_and_are_restricted(): void
    {
        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->get(route('integrations.domisp'))->assertForbidden();

        $ceo = $this->userWithRoles('superusuario');
        $this->actingAs($ceo)->put(route('integrations.domisp.update'), [
            'enabled' => 1, 'base_url' => 'https://domisp.test/api.php', 'api_key' => 'clave-domisp-de-prueba',
            'timeout' => 15, 'import_limit' => 50, 'close_remote' => 1,
            'types' => \App\Models\WorkOrderType::all()->mapWithKeys(fn ($t) => [$t->id => ['sla_hours' => 12, 'is_active' => 1, 'domisp_type' => $t->slug === 'soporte' ? 'repair' : '']])->all(),
        ])->assertSessionHasNoErrors();

        $raw = DB::table('integration_settings')->where('key', 'domisp')->value('secret');
        $this->assertStringNotContainsString('clave-domisp-de-prueba', $raw, 'La clave no se guarda en texto plano.');
        $this->assertSame('clave-domisp-de-prueba', IntegrationSetting::for('domisp')->secret);
        $this->assertSame(720, \App\Models\WorkOrderType::where('slug', 'soporte')->value('sla_minutes'));
        $this->assertNull(\App\Models\WorkOrderType::where('slug', 'instalacion')->value('domisp_type'));
        $log = DB::table('audit_logs')->where('action', 'integrations.domisp_updated')->value('after');
        $this->assertStringNotContainsString('clave-domisp-de-prueba', $log, 'La auditoría tampoco guarda la clave.');

        // Guardar sin clave conserva la anterior
        $this->actingAs($ceo)->put(route('integrations.domisp.update'), ['enabled' => 1, 'base_url' => 'https://domisp.test/api.php', 'timeout' => 15, 'import_limit' => 50])
            ->assertSessionHasNoErrors();
        $this->assertSame('clave-domisp-de-prueba', IntegrationSetting::for('domisp')->secret);

        $this->actingAs($ceo)->put(route('integrations.domisp.update'), ['enabled' => 1, 'base_url' => 'http://inseguro.test', 'timeout' => 15, 'import_limit' => 50])
            ->assertSessionHasErrors('base_url');
    }

    public function test_connection_test_and_staff_mapping(): void
    {
        $this->configureDomisp();
        $this->domispData['staff'] = [['id' => 31, 'name' => 'Juan Técnico', 'role' => 'técnico'], ['id' => 32, 'name' => 'Pedro', 'role' => null]];
        $this->domispData['installation'] = [];
        $this->fakeDomisp();
        $ceo = $this->userWithRoles('superusuario');
        $a = Employee::factory()->create();
        $b = Employee::factory()->create();

        $this->actingAs($ceo)->post(route('integrations.domisp.test'))->assertSessionHas('status');
        $this->actingAs($ceo)->get(route('integrations.domisp', ['personal' => 1]))->assertOk()->assertSee('Juan Técnico');

        $this->actingAs($ceo)->put(route('integrations.domisp.staff'), ['map' => [
            $a->id => ['staff_id' => 31, 'staff_name' => 'Juan Técnico'], $b->id => ['staff_id' => 31, 'staff_name' => 'Juan Técnico'],
        ]])->assertSessionHasErrors('map');

        $this->actingAs($ceo)->put(route('integrations.domisp.staff'), ['map' => [
            $a->id => ['staff_id' => 31, 'staff_name' => 'Juan Técnico'], $b->id => ['staff_id' => 32, 'staff_name' => 'Pedro'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(31, $a->fresh()->domisp_staff_id);

        // Intercambio de enlaces sin chocar con el índice único
        $this->actingAs($ceo)->put(route('integrations.domisp.staff'), ['map' => [
            $a->id => ['staff_id' => 32, 'staff_name' => 'Pedro'], $b->id => ['staff_id' => 31, 'staff_name' => 'Juan Técnico'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(32, $a->fresh()->domisp_staff_id);
        $this->assertSame(31, $b->fresh()->domisp_staff_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'integrations.domisp_staff_mapped']);
    }

    public function test_manual_sync_button(): void
    {
        $this->configureDomisp();
        $this->domispData['repair'] = [$this->ticket()];
        $this->domispData['installation'] = [];
        $this->fakeDomisp();
        $this->actingAs($this->userWithRoles('secretaria'))->post(route('orders.sync'))->assertSessionHas('status');
        $this->assertSame(1, WorkOrder::count());
        $this->assertSame('manual', DomispSyncRun::latest('id')->value('trigger'));
        $this->actingAs($this->userWithRoles('tecnico'))->post(route('orders.sync'))->assertForbidden();
    }
}
