<?php

namespace Tests\Feature;

use App\Domain\Orders\OrderClock;
use App\Models\Employee;
use App\Models\OrderSetting;
use App\Models\WorkOrder;
use App\Models\WorkOrderType;
use App\Models\WorkSchedule;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.32 · SLA desde «En camino», alertas «sin salir» y vencidas (horario laboral) y firma del cliente. */
class OrderSlaAndSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        // lunes a viernes 8:00–17:00
        WorkSchedule::create(['name' => 'Oficina', 'is_default' => true, 'days' => collect(range(1, 5))
            ->mapWithKeys(fn ($d) => [(string) $d => ['start' => '08:00', 'end' => '17:00']])->all()]);
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }

    public function test_sla_starts_when_the_technician_is_en_route_and_pauses_while_postponed(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');   // lunes
        [$techUser, $tech] = $this->technician();
        $office = $this->userWithRoles('secretaria');
        $order = WorkOrder::factory()->create(['due_at' => null]);

        $this->actingAs($office)->put(route('orders.assign', $order), ['employee_id' => $tech->id])->assertSessionHasNoErrors();
        $this->assertNull($order->fresh()->due_at, 'Asignada: el plazo todavía no corre.');
        $this->actingAs($office)->get(route('orders.show', $order))->assertSee('Empieza a contar al marcar «En camino»');

        Carbon::setTestNow('2026-12-14 11:00:00');
        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'en_route'])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame('2026-12-14 11:00', $order->en_route_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-15 11:00', $order->due_at->format('Y-m-d H:i'), 'Soporte: 24 h desde «En camino».');

        $this->actingAs($techUser)->put(route('orders.postpone', $order), ['until' => '2026-12-15', 'reason' => 'Cliente pidió mañana'])->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-14 14:00:00');
        $this->actingAs($techUser)->put(route('orders.resume', $order))->assertSessionHasNoErrors();
        $this->assertSame('2026-12-15 14:00', $order->fresh()->due_at->format('Y-m-d H:i'), 'Las 3 h pospuesta no cuentan.');

        // reasignar reinicia el plazo
        [, $other] = $this->technician();
        $this->actingAs($office)->put(route('orders.assign', $order), ['employee_id' => $other->id])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$order->fresh()->due_at, $order->fresh()->en_route_at]);

        // vencida: bandera roja
        $late = WorkOrder::factory()->create(['status' => 'en_route', 'assigned_employee_id' => $tech->id, 'due_at' => now()->subMinute()]);
        $this->actingAs($office)->get(route('orders.index', ['estado' => 'vencidas']))->assertSee($late->code)->assertSee('🚩');
    }

    public function test_unstarted_alert_counts_only_working_hours_and_reminds_every_few_minutes(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');   // lunes
        [, $tech] = $this->technician();
        $office = $this->userWithRoles('secretaria');
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id, 'assigned_at' => now(), 'due_at' => null]);
        $evening = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id,
            'assigned_at' => '2026-12-14 16:00:00', 'due_at' => null]);

        Carbon::setTestNow('2026-12-14 14:30:00');   // 5,5 h laborables
        $this->assertFalse((new OrderClock)->isUnstarted($order->fresh()));
        Carbon::setTestNow('2026-12-14 15:05:00');   // 6 h
        $this->assertTrue((new OrderClock)->isUnstarted($order->fresh()));

        // la de las 4 p. m.: a las 10 a. m. del martes lleva 1 h + 2 h laborables
        Carbon::setTestNow('2026-12-15 10:00:00');
        $clock = new OrderClock;
        $this->assertSame(180, $clock->minutesBetween(Carbon::parse('2026-12-14 16:00:00'), now(), $tech));
        $this->assertFalse($clock->isUnstarted($evening->fresh()));

        $this->actingAs($office)->getJson(route('orders.alerts'))->assertOk()->assertJsonPath('working', true)->assertJsonPath('interval', 5)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.code', $order->code)->assertJsonPath('items.0.kind', 'unstarted');
        $this->actingAs($office)->get(route('orders.index', ['estado' => 'sin-salir']))->assertSee($order->code)->assertDontSee($evening->code)->assertSee('⏰ Sin salir');
        $this->actingAs($office)->get(route('dashboard'))->assertSee('order-alerts.js');

        // recordatorio al técnico: cada 5 minutos, solo en horario laboral
        $this->artisan('portalkn:order-alerts')->assertSuccessful();
        $this->assertNotNull($sent = $order->fresh()->alert_sent_at);
        Carbon::setTestNow('2026-12-15 10:03:00');
        $this->artisan('portalkn:order-alerts');
        $this->assertTrue($order->fresh()->alert_sent_at->equalTo($sent), 'No se repite antes de 5 minutos.');
        Carbon::setTestNow('2026-12-15 10:05:00');
        $this->artisan('portalkn:order-alerts');
        $this->assertTrue($order->fresh()->alert_sent_at->gt($sent));

        Carbon::setTestNow('2026-12-15 19:30:00');   // fuera de horario: no se avisa
        $sent = $order->fresh()->alert_sent_at;
        $this->artisan('portalkn:order-alerts');
        $this->assertTrue($order->fresh()->alert_sent_at->equalTo($sent));
        $this->actingAs($office)->getJson(route('orders.alerts'))->assertJsonPath('working', false);

        // marcar «En camino» quita la alerta; la app también la ve
        $this->assertFalse((new OrderClock)->isUnstarted($order->forceFill(['status' => 'en_route'])));
    }

    public function test_settings_page_controls_hours_reminders_and_signature_by_type(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('admin.settings.orders'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.settings'))->assertSee('Órdenes y SLA');
        $this->get(route('admin.settings.orders'))->assertOk()->assertSee('Firma obligatoria')->assertSee('Soporte técnico');
        $install = WorkOrderType::where('slug', 'instalacion')->firstOrFail();
        $support = WorkOrderType::where('slug', 'soporte')->firstOrFail();
        $this->put(route('admin.settings.orders.update'), ['unstarted_hours' => 4, 'reminder_minutes' => 10, 'business_hours_only' => '0',
            'types' => [$install->id => ['requires_signature' => '1']]])->assertRedirect(route('admin.settings.orders'));
        $this->assertSame([4, 10, false], [OrderSetting::current()->unstarted_hours, OrderSetting::current()->reminder_minutes, OrderSetting::current()->business_hours_only]);
        $this->assertSame([true, false], [$install->fresh()->requires_signature, $support->fresh()->requires_signature]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'orders.settings']);

        // sin firma obligatoria: el técnico pasa de evidencias solo con fotos
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id]);
        Storage::fake('local');
        $this->actingAs($techUser)->post(route('orders.evidence', $order), ['files' => [UploadedFile::fake()->createWithContent('a.jpg', base64_decode(self::JPEG))]]);
        $this->actingAs($techUser)->put(route('orders.evidence.confirm', $order))->assertSessionHasNoErrors();
    }

    public function test_client_absent_needs_office_approval_and_the_service_receipt_has_the_signature(): void
    {
        Storage::fake('local');
        [$techUser, $tech] = $this->technician();
        $office = $this->userWithRoles('secretaria');
        $absent = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id]);
        $this->actingAs($techUser)->get(route('orders.show', $absent))->assertSee('Firma del cliente')->assertSee('Cliente no presente');
        $this->actingAs($techUser)->put(route('orders.client-absent', $absent), ['reason' => 'corto'])->assertSessionHasErrors('reason');
        $this->actingAs($techUser)->put(route('orders.client-absent', $absent), ['reason' => 'No había nadie en la casa'])->assertSessionHasNoErrors();
        $this->assertSame('absent', $absent->fresh()->signatureState());
        $this->actingAs($techUser)->put(route('orders.approve-no-signature', $absent))->assertForbidden();
        $this->actingAs($office)->get(route('orders.show', $absent))->assertSee('Sin firma · por aprobar')->assertSee('Aprobar sin firma');
        $this->actingAs($office)->put(route('orders.approve-no-signature', $absent))->assertSessionHasNoErrors();
        $this->assertSame('approved', $absent->fresh()->signatureState());
        $this->assertDatabaseHas('work_order_events', ['work_order_id' => $absent->id, 'type' => 'no_signature_approved']);

        // con firma: imagen y constancia en PDF
        $signed = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'resolution' => 'Cambio de conector']);
        $this->actingAs($techUser)->post(route('orders.signature', $signed), ['signer_name' => 'Rosa Díaz', 'signature_data' => 'data:image/gif;base64,R0lGOD'])
            ->assertSessionHasErrors('signature_data');
        $this->actingAs($techUser)->post(route('orders.signature', $signed), ['signer_name' => 'Rosa Díaz', 'signature_data' => 'data:image/jpeg;base64,'.self::JPEG])
            ->assertSessionHasNoErrors();
        $signed->refresh();
        Storage::disk('local')->assertExists($signed->signature_path);
        $this->actingAs($techUser)->put(route('orders.client-absent', $signed), ['reason' => 'No había nadie en la casa'])->assertSessionHasErrors('access');
        $this->actingAs($office)->get(route('orders.signature.show', $signed))->assertOk();
        $pdf = $this->actingAs($office)->get(route('orders.receipt', $signed))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAs($techUser)->get(route('orders.receipt', $signed))->assertForbidden();
    }
}
