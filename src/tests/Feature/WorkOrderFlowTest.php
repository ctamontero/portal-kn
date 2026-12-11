<?php

namespace Tests\Feature;

use App\Domain\Identity\AccessControlException;
use App\Domain\Orders\WorkOrderService;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvent;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DomispFake;
use Tests\TestCase;

class WorkOrderFlowTest extends TestCase
{
    use DomispFake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        // 2.34 · aquí se prueba el cierre en DomISP al completar; con la encuesta activa espera a la secretaría (SurveyAndBoardTest)
        \App\Models\OrderSetting::current()->update(['survey_enabled' => false]);
    }

    /** Técnico con usuario y ficha enlazados. */
    private function technician(?int $staffId = null): array
    {
        $employee = Employee::factory()->create(['domisp_staff_id' => $staffId]);
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }

    /** Orden en el último paso (evidencias confirmadas y «qué se hizo» guardado). */
    private function readyToComplete(Employee $tech, array $overrides = []): WorkOrder
    {
        return WorkOrder::factory()->create($overrides + [
            'status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'started_at' => now(),
            'evidence_confirmed_at' => now(), 'resolution_saved_at' => now(), 'resolution' => 'Se reemplazó el conector.',
        ]);
    }

    public function test_office_assigns_and_technician_works_the_order(): void
    {
        $this->configureDomisp();
        $this->fakeDomisp();
        $office = $this->userWithRoles('secretaria');
        [$techUser, $tech] = $this->technician(staffId: 77);
        $order = WorkOrder::factory()->create();

        $this->actingAs($office)->put(route('orders.assign', $order), ['employee_id' => $tech->id])->assertSessionHasNoErrors();
        $this->assertSame('assigned', $order->fresh()->status);

        Storage::fake('local');
        $this->actingAs($techUser)->get(route('orders.mine'))->assertOk()->assertSee($order->code)->assertSee('Marcar «En camino»');
        $this->actingAs($techUser)->get(route('orders.show', $order))->assertOk()->assertSee('Paso 1')->assertDontSee('Paso 2');

        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'en_route'])->assertSessionHasNoErrors();
        $this->actingAs($techUser)->get(route('orders.show', $order))->assertSee('Paso 2')->assertDontSee('Paso 1 ·');
        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'in_progress'])->assertSessionHasNoErrors();
        $this->assertNotNull($order->fresh()->started_at);
        $this->assertSame('evidence', $order->fresh()->fieldStep());

        $this->actingAs($techUser)->post(route('orders.evidence', $order), ['files' => [
            UploadedFile::fake()->createWithContent('a.jpg', self::tinyJpeg()),
            UploadedFile::fake()->createWithContent('b.jpg', self::tinyJpeg()),
        ]])->assertSessionHasNoErrors();
        $this->assertSame(2, $order->evidence()->count());
        // 2.32 · sin la firma del cliente no se pasa de «Evidencias»
        $this->actingAs($techUser)->put(route('orders.evidence.confirm', $order))->assertSessionHasErrors('access');
        $this->actingAs($techUser)->post(route('orders.signature', $order), ['signer_name' => 'maría pérez',
            'signature_data' => 'data:image/jpeg;base64,'.base64_encode(self::tinyJpeg())])->assertSessionHasNoErrors();
        $this->assertSame(['signed', 'María Pérez'], [$order->fresh()->signatureState(), $order->fresh()->signer_name]);
        $this->actingAs($techUser)->put(route('orders.evidence.confirm', $order))->assertSessionHasNoErrors();
        $this->actingAs($techUser)->put(route('orders.resolution', $order), ['resolution' => 'Se cambió el conector de la ONU.'])->assertSessionHasNoErrors();
        $this->assertSame('complete', $order->fresh()->fieldStep());

        // 2.38.1 · al completar, el técnico vuelve a su lista y la orden queda solo de consulta
        $this->actingAs($techUser)->put(route('orders.complete', $order))->assertSessionHasNoErrors()->assertRedirect(route('orders.mine'));
        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame('Se cambió el conector de la ONU.', $order->resolution);
        $this->actingAs($techUser)->get(route('orders.show', $order))->assertOk()->assertDontSee('action="'.route('orders.complete', $order).'"', false)->assertDontSee('Subir fotos');
        $this->actingAs($techUser)->put(route('orders.resolution', $order), ['resolution' => 'Cambio posterior'])->assertSessionHasErrors('access');
        // 2.36 · el ticket se cierra en DomISP cuando la oficina cierra la orden
        $this->assertSame('survey', $order->remote_close_state);
        $this->actingAs($office)->post(route('orders.close', $order))->assertSessionHasNoErrors();
        $this->assertSame('closed', $order->fresh()->remote_close_state, 'El ticket se cerró en DomISP.');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'resource=close_order')
            && $r['order_id'] === $order->domisp_order_id && $r['staff_id'] === 77 && str_contains($r['observations'], 'conector'));
        $types = WorkOrderEvent::where('work_order_id', $order->id)->pluck('type')->all();
        $this->assertContains('assigned', $types);
        $this->assertContains('remote_closed', $types);
    }

    public function test_technician_cannot_see_or_touch_other_orders(): void
    {
        [$techUser] = $this->technician();
        [, $other] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $other->id]);

        $this->actingAs($techUser)->get(route('orders.show', $order))->assertForbidden();
        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'en_route'])->assertSessionHasErrors('access');
        $this->actingAs($techUser)->get(route('orders.index'))->assertForbidden();
        $this->actingAs($techUser)->put(route('orders.assign', $order), ['employee_id' => $other->id])->assertForbidden();
        $this->assertSame('assigned', $order->fresh()->status);
    }

    public function test_steps_must_follow_the_flow(): void
    {
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id]);
        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'en_route'])->assertSessionHasErrors('access');

        $pending = WorkOrder::factory()->create();
        $this->expectException(AccessControlException::class);
        app(WorkOrderService::class)->complete($this->userWithRoles('superusuario'), $pending, 'No asignada todavía');
    }

    public function test_missing_staff_link_leaves_remote_close_pending_and_sync_retries(): void
    {
        $this->configureDomisp();
        $this->domispData['installation'] = [];
        $this->fakeDomisp();
        [$techUser, $tech] = $this->technician(); // sin usuario de DomISP
        $order = $this->readyToComplete($tech);

        $this->actingAs($techUser)->put(route('orders.complete', $order))->assertSessionHasNoErrors();
        $this->actingAs($this->userWithRoles('secretaria'))->post(route('orders.close', $order))->assertSessionHas('warning');
        $this->assertSame('mapping_required', $order->fresh()->remote_close_state);
        $this->assertSame('completed', $order->fresh()->status, 'En el portal queda completada igual.');

        $tech->forceFill(['domisp_staff_id' => 15])->save();
        $this->artisan('portalkn:domisp-sync')->assertSuccessful();
        $this->assertSame('closed', $order->fresh()->remote_close_state);
    }

    public function test_remote_failure_is_recorded(): void
    {
        $this->configureDomisp();
        $this->domispData['close_ok'] = false;
        $this->fakeDomisp();
        [$techUser, $tech] = $this->technician(staffId: 9);
        $order = $this->readyToComplete($tech);

        $this->actingAs($techUser)->put(route('orders.complete', $order))->assertSessionHasNoErrors();
        $this->actingAs($this->userWithRoles('secretaria'))->post(route('orders.close', $order))->assertSessionHas('warning');
        $this->assertSame('failed', $order->fresh()->remote_close_state);
        $this->assertStringContainsString('Orden no encontrada', $order->fresh()->remote_close_error);
    }

    public function test_installations_are_not_closed_in_domisp(): void
    {
        $this->configureDomisp();
        $this->fakeDomisp();
        [$techUser, $tech] = $this->technician(staffId: 3);
        $type = \App\Models\WorkOrderType::where('slug', 'instalacion')->value('id');
        $order = $this->readyToComplete($tech, ['work_order_type_id' => $type]);

        $this->actingAs($techUser)->put(route('orders.complete', $order))->assertSessionHasNoErrors();
        $this->assertNull($order->fresh()->remote_close_state);
        Http::assertNothingSent();
    }

    public function test_postpone_keeps_progress_and_technician_resumes(): void
    {
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'evidence_confirmed_at' => now()]);
        $this->assertSame('resolution', $order->fieldStep());

        $this->actingAs($techUser)->put(route('orders.postpone', $order), ['until' => now()->addDay()->toDateString(), 'reason' => 'Cliente no estaba'])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame('postponed', $order->status);
        $this->assertFalse($order->isOverdue(), 'Una orden pospuesta no cuenta como vencida.');
        $this->assertSame(4, $order->stepNumber(), 'Conserva el paso donde quedó.');
        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'in_progress'])->assertSessionHasErrors('access');

        $this->actingAs($techUser)->put(route('orders.resume', $order))->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame('in_progress', $order->status);
        $this->assertSame('resolution', $order->fieldStep(), 'Vuelve al mismo paso.');
    }

    public function test_technician_cannot_add_notes_but_office_can(): void
    {
        $office = $this->userWithRoles('encargado');
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id]);

        $this->actingAs($techUser)->post(route('orders.note', $order), ['text' => 'Nota del técnico'])->assertForbidden();
        $this->actingAs($techUser)->get(route('orders.show', $order))->assertOk()->assertSee('Historia')->assertDontSee('Agregar una nota');
        $this->actingAs($office)->post(route('orders.note', $order), ['text' => 'Llamé al cliente'])->assertSessionHasNoErrors();
        $this->actingAs($office)->put(route('orders.cancel', $order), ['reason' => 'Duplicada con otra orden'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);

        $comments = WorkOrderEvent::where('work_order_id', $order->id)->pluck('comment')->all();
        $this->assertContains('Llamé al cliente', $comments);
        $this->assertNotContains('Nota del técnico', $comments);
    }

    public function test_technician_cannot_skip_steps(): void
    {
        Storage::fake('local');
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id]);
        $photo = fn () => ['files' => [UploadedFile::fake()->createWithContent('a.jpg', self::tinyJpeg())]];

        $this->actingAs($techUser)->put(route('orders.advance', $order), ['to' => 'in_progress'])->assertSessionHasErrors('access');
        $this->actingAs($techUser)->post(route('orders.evidence', $order), $photo())->assertSessionHasErrors('access');
        $this->actingAs($techUser)->put(route('orders.complete', $order))->assertSessionHasErrors('access');

        $order->forceFill(['status' => 'in_progress'])->save();
        $this->actingAs($techUser)->put(route('orders.evidence.confirm', $order))->assertSessionHasErrors('access'); // sin fotos
        $this->actingAs($techUser)->put(route('orders.resolution', $order), ['resolution' => 'Saltando pasos'])->assertSessionHasErrors('access');
        $this->actingAs($techUser)->post(route('orders.evidence', $order), $photo())->assertSessionHasNoErrors();
        $this->actingAs($techUser)->put(route('orders.complete', $order))->assertSessionHasErrors('access');
        $this->actingAs($techUser)->put(route('orders.evidence.confirm', $order))->assertSessionHasErrors('access'); // sin firma
        $this->actingAs($techUser)->put(route('orders.client-absent', $order), ['reason' => 'Trabajo en el poste, cliente fuera'])->assertSessionHasNoErrors();
        $this->actingAs($techUser)->put(route('orders.evidence.confirm', $order))->assertSessionHasNoErrors();
        $this->actingAs($techUser)->post(route('orders.evidence', $order), $photo())->assertSessionHasErrors('access'); // ya pasó el paso
        $this->assertSame('resolution', $order->fresh()->fieldStep());
    }

    public function test_technician_sees_technical_data_but_no_billing(): void
    {
        $this->configureDomisp();
        $this->fakeDomisp();
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'en_route', 'assigned_employee_id' => $tech->id, 'address' => 'Calle Duarte 10',
            'zone' => 'Andrés', 'nic' => 'KN-777', 'domisp_order_id' => 4242, 'code' => 'OT-TEST01']);

        $this->actingAs($techUser)->get(route('orders.show', [$order, 'consultar' => 1]))->assertOk()
            ->assertSee('50 Mbps')->assertDontSee('1500')->assertDontSee('Deuda')
            ->assertSee('google.com/maps/dir/?api=1&amp;destination=Calle%20Duarte%2010%2C%20Andr%C3%A9s', false)
            ->assertSee('data-reminder="5"', false);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'resource=debt'));
        $this->assertSame(['plan' => 'x', 'onu' => ['serial' => 'ZTE1']],
            \App\Http\Controllers\Orders\WorkOrderController::technicalOnly(['plan' => 'x', 'balance' => 5, 'monthly_price' => 900, 'onu' => ['serial' => 'ZTE1', 'cost' => 3]]));
    }

    public function test_evidence_is_private_and_only_for_who_can_see_the_order(): void
    {
        Storage::fake('local');
        [$techUser, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id]);

        $this->actingAs($techUser)->post(route('orders.evidence', $order), [
            'files' => [UploadedFile::fake()->createWithContent('onu.jpg', self::tinyJpeg())], 'caption' => 'ONU instalada',
        ])->assertSessionHasNoErrors();
        $evidence = $order->evidence()->firstOrFail();
        Storage::disk('local')->assertExists($evidence->path);
        $this->assertStringStartsWith('work-orders/'.$order->id.'/', $evidence->path);

        $this->actingAs($techUser)->get(route('orders.evidence.show', [$order, $evidence]))->assertOk();
        [$stranger] = $this->technician();
        $this->actingAs($stranger)->get(route('orders.evidence.show', [$order, $evidence]))->assertForbidden();

        $this->actingAs($techUser)->post(route('orders.evidence', $order), ['files' => [UploadedFile::fake()->create('virus.exe', 10)]])
            ->assertSessionHasErrors('files.0');
        $this->actingAs($techUser)->post(route('orders.evidence', $order), ['files' => [UploadedFile::fake()->create('acta.pdf', 10, 'application/pdf')]])
            ->assertSessionHasErrors('files.0');
    }

    /** JPEG real de 1×1 píxel (no hace falta la extensión GD). */
    private static function tinyJpeg(): string
    {
        return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
    }

    public function test_history_is_append_only(): void
    {
        $order = WorkOrder::factory()->create();
        $event = WorkOrderEvent::create(['work_order_id' => $order->id, 'type' => 'note', 'comment' => 'x']);
        $this->expectException(\LogicException::class);
        $event->update(['comment' => 'cambiado']);
    }

    public function test_overdue_orders_are_flagged(): void
    {
        WorkOrder::factory()->create(['due_at' => now()->subHour()]);
        WorkOrder::factory()->create(['due_at' => now()->addHour()]);
        WorkOrder::factory()->create(['due_at' => now()->subHour(), 'status' => 'completed']);
        $this->assertSame(1, WorkOrder::overdue()->count());

        $this->actingAs($this->userWithRoles('gerente'))->get(route('orders.index', ['estado' => 'vencidas']))->assertOk()->assertSee('vencida');
    }

    public function test_in_execution_filter(): void
    {
        [, $tech] = $this->technician();
        $running = [
            WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id, 'code' => 'OT-EJE001']),
            WorkOrder::factory()->create(['status' => 'en_route', 'assigned_employee_id' => $tech->id, 'code' => 'OT-EJE002']),
            WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'code' => 'OT-EJE003', 'due_at' => now()->subHour()]),
        ];
        WorkOrder::factory()->create(['status' => 'pending', 'code' => 'OT-NOA001']);
        WorkOrder::factory()->create(['status' => 'postponed', 'assigned_employee_id' => $tech->id, 'code' => 'OT-NOA002']);
        WorkOrder::factory()->create(['status' => 'completed', 'assigned_employee_id' => $tech->id, 'code' => 'OT-NOA003']);
        WorkOrder::factory()->create(['status' => 'cancelled', 'assigned_employee_id' => $tech->id, 'code' => 'OT-NOA004']);

        $this->assertEqualsCanonicalizing(collect($running)->pluck('id')->all(), WorkOrder::inExecution()->pluck('id')->all());
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('orders.index', ['estado' => 'ejecucion']))->assertOk()
            ->assertSee('En ejecución')->assertSee('OT-EJE001')->assertSee('OT-EJE003')
            ->assertDontSee('OT-NOA001')->assertDontSee('OT-NOA002')->assertDontSee('OT-NOA003')->assertDontSee('OT-NOA004');
    }

    public function test_pages_render(): void
    {
        $this->configureDomisp();
        $this->fakeDomisp();
        $ceo = $this->userWithRoles('superusuario');
        [, $tech] = $this->technician();
        $order = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $tech->id, 'latitude' => 18.45, 'longitude' => -69.61]);
        $this->actingAs($ceo);
        $this->get('/')->assertOk()->assertSee('Órdenes abiertas');
        $this->get(route('orders.index'))->assertOk()->assertSee($order->code);
        $this->get(route('orders.show', $order))->assertOk()->assertSee('Historia')->assertSee('google.com/maps');
        $this->get(route('orders.show', [$order, 'consultar' => 1]))->assertOk()->assertSee('50 Mbps')->assertSee('1500');
        $this->get(route('integrations.domisp'))->assertOk()->assertSee('••••ueba');
        $this->assertTrue(User::find($ceo->id)->hasPermission('integrations.manage'));
    }
}
