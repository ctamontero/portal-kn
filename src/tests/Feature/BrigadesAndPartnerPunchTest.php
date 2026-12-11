<?php

namespace Tests\Feature;

use App\Domain\Attendance\PerformanceService;
use App\Domain\Orders\WorkOrderService;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\Brigade;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderType;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.33 · Brigadas del día (órdenes para los dos técnicos) y ponche del compañero con PIN y foto. */
class BrigadesAndPartnerPunchTest extends TestCase
{
    use RefreshDatabase;

    private const IN = ['gps_lat' => '18.4503000', 'gps_lng' => '-69.6400000', 'gps_acc' => '15'];

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tech(string $first): User
    {
        $e = Employee::factory()->create(['first_name' => $first, 'last_name' => 'Técnico', 'hire_date' => '2025-01-01']);
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id])->save();

        return $u->fresh();
    }

    private function token(User $user): string
    {
        return $this->postJson('/api/mobile/v1/login', ['username' => $user->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15'])
            ->assertCreated()->json('token');
    }

    public function test_brigade_orders_are_seen_worked_and_credited_to_both_technicians(): void
    {
        Carbon::setTestNow('2026-12-14 08:00:00');
        $sec = $this->userWithRoles('secretaria');
        $juan = $this->tech('Juan');
        $pedro = $this->tech('Pedro');
        $luis = $this->tech('Luis');
        $jid = $juan->employee_id;
        $pid = $pedro->employee_id;

        $this->actingAs($sec)->get(route('orders.brigades'))->assertOk()->assertSee('Brigada 1')->assertSee('Juan Técnico');
        $this->put(route('orders.brigades.save'), ['fecha' => '2026-12-14', 'brigades' => [
            ['leader' => $jid, 'members' => [$pid]], ['leader' => $luis->employee_id, 'members' => [$pid]],
        ]])->assertSessionHasErrors('brigades');   // Pedro en dos brigadas
        $this->put(route('orders.brigades.save'), ['fecha' => '2026-12-13', 'brigades' => [['leader' => $jid, 'members' => [$pid]]]])
            ->assertSessionHasErrors('brigades');   // día pasado
        $this->put(route('orders.brigades.save'), ['fecha' => '2026-12-14', 'brigades' => [['leader' => $jid, 'members' => [$pid, '']], ['leader' => '', 'members' => ['', '']]]])
            ->assertSessionHasNoErrors();
        $brigade = Brigade::firstOrFail();
        // 2.34.1 · brigada de un solo técnico (sin compañero)
        $this->put(route('orders.brigades.save'), ['fecha' => '2026-12-14', 'brigades' => [['leader' => $jid, 'members' => [$pid, '']], ['leader' => $luis->employee_id, 'members' => ['', '']]]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Brigada 2 · Luis Técnico', Brigade::where('name', 'Brigada 2')->firstOrFail()->load('leader', 'members')->label());
        $solo1 = WorkOrder::factory()->create();
        $this->put(route('orders.assign', $solo1), ['assignee' => 'b:'.Brigade::where('name', 'Brigada 2')->value('id')])->assertSessionHasNoErrors();
        $this->assertSame([$luis->employee_id, 0], [$solo1->fresh()->assigned_employee_id, $solo1->fresh()->members()->count()]);
        $this->assertSame('Brigada 1 · Juan Técnico + Pedro Técnico', $brigade->load('leader', 'members')->label());

        // asignar a la brigada: Juan principal, Pedro compañero
        $order = WorkOrder::factory()->create();
        $this->get(route('orders.show', $order))->assertSee('Brigadas de hoy')->assertSee('b:'.$brigade->id, false);
        $this->put(route('orders.assign', $order), ['assignee' => 'b:'.$brigade->id])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame([$jid, $brigade->id, [$pid]], [$order->assigned_employee_id, $order->brigade_id, $order->members()->pluck('employees.id')->all()]);
        $this->get(route('orders.index'))->assertSee('+ Pedro Técnico');

        // Pedro la ve y la trabaja; Luis no
        $this->actingAs($pedro)->get(route('orders.mine'))->assertSee($order->code);
        $this->actingAs($pedro)->put(route('orders.advance', $order), ['to' => 'en_route'])->assertSessionHasNoErrors();
        $this->actingAs($luis)->get(route('orders.show', $order))->assertForbidden();
        $t = $this->token($pedro);
        $this->withHeaders(['Authorization' => 'Bearer '.$t])->getJson('/api/mobile/v1/orders')->assertOk()
            ->assertJsonPath('data.0.code', $order->code)->assertJsonPath('data.0.crew', 'Juan Técnico + Pedro Técnico')->assertJsonPath('data.0.is_helper', true);
        $this->withHeaders(['Authorization' => 'Bearer '.$t])->getJson("/api/mobile/v1/orders/{$order->id}")->assertOk();

        $this->flushHeaders();
        // al completarse cuenta para los dos
        $order->forceFill(['status' => 'completed', 'completed_at' => now(), 'started_at' => now()])->save();
        $perf = app(PerformanceService::class);
        $this->assertSame(1, $perf->forEmployee($pedro->employee, now())['orders_completed']);
        $this->assertSame(1, $perf->forEmployee($juan->employee, now())['orders_completed']);

        // técnico solo: sin compañeros
        $solo = WorkOrder::factory()->create();
        $this->actingAs($sec)->put(route('orders.assign', $solo), ['assignee' => 'e:'.$pid])->assertSessionHasNoErrors();
        $this->assertSame(0, $solo->fresh()->members()->count());

        // ticket de DomISP asignado a Juan: entra con su compañero de brigada
        $imported = app(WorkOrderService::class)->createFromRemote(WorkOrderType::where('slug', 'soporte')->first(),
            ['domisp_order_id' => 9911, 'client_name' => 'Cliente DomISP', 'title' => 'Sin señal'], $juan->employee);
        $this->assertSame([$pid], $imported->members()->pluck('employees.id')->all());

        // al día siguiente: copiar las de ayer
        Carbon::setTestNow('2026-12-15 07:30:00');
        $this->actingAs($sec)->post(route('orders.brigades.copy'), ['fecha' => '2026-12-15'])->assertSessionHasNoErrors();
        $this->assertSame(2, Brigade::whereDate('work_date', '2026-12-15')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'brigades.saved']);
    }

    public function test_partner_punches_on_a_coworkers_phone_with_pin_and_photo(): void
    {
        Carbon::setTestNow('2026-12-14 07:55:00');
        AttendanceSetting::current()->update(['latitude' => 18.45, 'longitude' => -69.64, 'radius_m' => 300, 'max_accuracy_m' => 100, 'tolerance_minutes' => 10]);
        $ana = $this->tech('Ana');
        $pedro = $this->tech('Pedro');
        $ha = ['Authorization' => 'Bearer '.$this->token($ana), 'Accept' => 'application/json'];
        $hp = ['Authorization' => 'Bearer '.$this->token($pedro), 'Accept' => 'application/json'];

        // Ana crea su PIN
        $this->withHeaders($ha)->getJson('/api/mobile/v1/attendance')->assertOk()->assertJsonPath('has_pin', false);
        $this->withHeaders($ha)->putJson('/api/mobile/v1/attendance/pin', ['password' => 'mala', 'pin' => '4826', 'pin_confirmation' => '4826'])->assertStatus(422);
        $this->withHeaders($ha)->putJson('/api/mobile/v1/attendance/pin', ['password' => self::PASSWORD, 'pin' => '1234', 'pin_confirmation' => '1234'])->assertStatus(422);
        $this->withHeaders($ha)->putJson('/api/mobile/v1/attendance/pin', ['password' => self::PASSWORD, 'pin' => '4826', 'pin_confirmation' => '4826'])->assertOk();
        $this->assertTrue($ana->employee->fresh()->hasPunchPin());
        $this->assertStringNotContainsString('4826', (string) $ana->employee->fresh()->punch_pin);

        // en el teléfono de Pedro
        $this->withHeaders($hp)->getJson('/api/mobile/v1/attendance/partners')->assertOk()
            ->assertJsonFragment(['id' => $ana->employee_id, 'name' => 'Ana Técnico', 'has_pin' => true])->assertJsonMissing(['id' => $pedro->employee_id]);
        $photo = fn () => UploadedFile::fake()->createWithContent('cara.jpg', base64_decode(self::JPEG));
        $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $ana->employee_id, 'pin' => '4826'] + self::IN)
            ->assertStatus(422);   // falta la foto
        $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $ana->employee_id, 'pin' => '0001', 'photo' => $photo()] + self::IN)
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, '4 intento(s)'));
        $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $ana->employee_id, 'pin' => '4826', 'photo' => $photo(),
            'gps_lat' => '18.4600000', 'gps_lng' => '-69.6400000', 'gps_acc' => '15'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'de la oficina'));
        $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $ana->employee_id, 'pin' => '4826', 'photo' => $photo()] + self::IN)
            ->assertCreated()->assertJsonPath('message', fn ($m) => str_contains($m, 'Ana Técnico: entrada registrada a las 07:55 AM'));
        $m = AttendanceMark::where('employee_id', $ana->employee_id)->firstOrFail();
        $this->assertSame(['in', $pedro->id, $pedro->employee_id], [$m->type, $m->user_id, $m->partner_employee_id]);
        Storage::disk('local')->assertExists($m->photo_path);
        $this->assertStringContainsString('Con el teléfono de Pedro Técnico', $m->note);
        $this->assertSame(0, AttendanceMark::where('employee_id', $pedro->employee_id)->count(), 'El ponche de Pedro no se toca.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.partner_mark']);
        // no se poncha a sí mismo por esta vía
        $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $pedro->employee_id, 'pin' => '4826', 'photo' => $photo()] + self::IN)->assertStatus(422);

        // 5 PIN malos: bloqueo de 15 minutos
        Carbon::setTestNow('2026-12-14 12:00:00');
        foreach (range(1, 5) as $i) {
            $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $ana->employee_id, 'pin' => '9'.$i.'00', 'photo' => $photo()] + self::IN)->assertStatus(422);
        }
        $this->withHeaders($hp)->post('/api/mobile/v1/attendance/partner', ['employee_id' => $ana->employee_id, 'pin' => '4826', 'photo' => $photo()] + self::IN)
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'bloqueado'));

        // la oficina borra el PIN olvidado
        $this->flushHeaders();
        $admin = $this->userWithRoles('gerente');
        $this->actingAs($admin)->get(route('people.employees.show', $ana->employee_id))->assertSee('PIN de ponche')->assertSee('Configurado');
        $this->delete(route('people.employees.pin.clear', $ana->employee_id))->assertSessionHasNoErrors();
        $this->assertFalse($ana->employee->fresh()->hasPunchPin());
    }
}
