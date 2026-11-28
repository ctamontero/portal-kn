<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Phone;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.8 · Órdenes cerradas bloqueadas para el técnico, superusuario en la app, enlaces de teléfono y usuario sin espacios. */
class OrderVisibilityTest extends TestCase
{
    use RefreshDatabase;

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

    private function technician(): User
    {
        $e = Employee::factory()->create();
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id])->save();

        return $u->fresh();
    }

    private function token(User $user): string
    {
        return $this->postJson('/api/mobile/v1/login', ['username' => $user->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15'])
            ->assertCreated()->json('token');
    }

    public function test_closed_order_is_locked_for_the_technician_and_gone_after_midnight(): void
    {
        Carbon::setTestNow('2026-11-23 15:00:00');
        $tech = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->employee_id, 'zone' => 'Andrés',
            'plan_name' => 'Fibra 50', 'address' => 'Calle Duarte 10', 'client_phone' => '809-555-0142', 'client_name' => 'María Pérez']);
        $this->actingAs($tech)->post(route('orders.evidence', $order), ['files' => [UploadedFile::fake()->createWithContent('onu.jpg', base64_decode(self::JPEG))]]);
        $evidence = $order->evidence()->firstOrFail();
        $order->forceFill(['status' => 'completed', 'completed_at' => now(), 'resolution' => 'Se cambió el conector'])->save();

        $this->actingAs($tech)->get(route('orders.mine'))->assertOk()->assertSee($order->code);
        $this->actingAs($tech)->get(route('orders.show', $order))->assertOk()
            ->assertSee('María Pérez')->assertSee($order->nic)->assertSee('Andrés')->assertSee('Fibra 50')
            ->assertSee('Se cambió el conector')->assertSee('bloqueada')
            ->assertDontSee('Calle Duarte 10')->assertDontSee('809-555-0142')
            ->assertDontSee(route('orders.evidence.show', [$order, $evidence]), false);
        $this->actingAs($tech)->get(route('orders.evidence.show', [$order, $evidence]))->assertNotFound();

        $h = ['Authorization' => 'Bearer '.$this->token($tech), 'Accept' => 'application/json'];
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders')->assertOk()->assertJsonPath('data.0.locked', true)
            ->assertJsonPath('data.0.zone', 'Andrés')->assertJsonPath('data.0.location', null);

        // después de la medianoche ya no aparece
        Carbon::setTestNow('2026-11-24 00:05:00');
        $this->actingAs($tech)->get(route('orders.mine'))->assertOk()->assertDontSee($order->code);
        $this->actingAs($tech)->get(route('orders.show', $order))->assertNotFound();
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders/'.$order->id)->assertNotFound();

        // la oficina la sigue viendo completa, con enlaces de llamada y WhatsApp
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('orders.show', $order))->assertOk()
            ->assertSee('Calle Duarte 10')->assertSee('tel:+18095550142', false)->assertSee('https://wa.me/18095550142', false);
    }

    public function test_superuser_sees_and_manages_every_order_from_the_app(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $ceo = $this->userWithRoles('superusuario'); // sin ficha de empleado
        $tech = $this->technician();
        $pending = WorkOrder::factory()->create(['client_phone' => '829 555 0100']);
        $other = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->employee_id]);

        $h = ['Authorization' => 'Bearer '.$this->token($ceo), 'Accept' => 'application/json'];
        $this->withHeaders($h)->getJson('/api/mobile/v1/me')->assertOk()->assertJsonPath('superuser', true);
        $list = $this->withHeaders($h)->getJson('/api/mobile/v1/orders')->assertOk()->assertJsonPath('manage', true)->json('data');
        $this->assertEqualsCanonicalizing([$pending->id, $other->id], array_column($list, 'id'));
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders?scope=unassigned')->assertOk()->assertJsonCount(1, 'data');
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders/'.$pending->id)->assertOk()
            ->assertJsonPath('data.location.phone_whatsapp', 'https://wa.me/18295550100')->assertJsonPath('data.location.phone_tel', 'tel:+18295550100');
        $this->withHeaders($h)->getJson('/api/mobile/v1/technicians')->assertOk()->assertJsonPath('data.0.id', $tech->employee_id);

        $this->withHeaders($h)->postJson('/api/mobile/v1/orders/'.$pending->id.'/manage', ['action' => 'assign', 'employee_id' => $tech->employee_id])
            ->assertOk()->assertJsonPath('data.technician_id', $tech->employee_id);
        $this->withHeaders($h)->postJson('/api/mobile/v1/orders/'.$pending->id.'/manage', ['action' => 'note', 'text' => 'Llamar antes de ir'])->assertOk();
        $this->withHeaders($h)->postJson('/api/mobile/v1/orders/'.$other->id.'/manage', ['action' => 'cancel', 'reason' => 'Cliente canceló'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        // un técnico no gestiona
        $th = ['Authorization' => 'Bearer '.$this->token($tech), 'Accept' => 'application/json'];
        $this->withHeaders($th)->postJson('/api/mobile/v1/orders/'.$pending->id.'/manage', ['action' => 'note', 'text' => 'x y z'])->assertForbidden();
        $this->withHeaders($th)->getJson('/api/mobile/v1/technicians')->assertForbidden();
        $this->withHeaders($th)->getJson('/api/mobile/v1/me')->assertJsonPath('superuser', false);
    }

    public function test_phone_links_and_username_without_spaces(): void
    {
        $this->assertSame('https://wa.me/18095550142', Phone::whatsapp('(809) 555-0142'));
        $this->assertSame('tel:+18495550142', Phone::tel('849.555.0142'));
        $this->assertNull(Phone::whatsapp('123'));

        $user = $this->userWithRoles('secretaria');
        $user->forceFill(['username' => 'juan.carlos'])->save();
        $this->post(route('login'), ['username' => 'Juan. Carlos', 'password' => self::PASSWORD])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->get(route('login'))->assertRedirect();
    }
}
