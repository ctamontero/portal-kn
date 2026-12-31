<?php

namespace Tests\Feature;

use App\Domain\Attendance\PerformanceService;
use App\Domain\Tracking\LocationTracker;
use App\Models\Employee;
use App\Models\EmployeeLocation;
use App\Models\OrderSurvey;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\DomispFake;
use Tests\TestCase;

/** 2.34 · Encuesta de satisfacción al cerrar la orden (resultado en DomISP y en las métricas) y tablero en vivo. */
class SurveyAndBoardTest extends TestCase
{
    use DomispFake, RefreshDatabase;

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

    private function tech(string $first, ?int $staffId = null): User
    {
        $e = Employee::factory()->create(['first_name' => $first, 'last_name' => 'Técnico', 'hire_date' => '2025-01-01', 'domisp_staff_id' => $staffId]);
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id])->save();

        return $u->fresh();
    }

    private function ready(User $tech, array $extra = []): WorkOrder
    {
        return WorkOrder::factory()->create($extra + ['status' => 'in_progress', 'assigned_employee_id' => $tech->employee_id, 'started_at' => now(),
            'evidence_confirmed_at' => now(), 'resolution_saved_at' => now(), 'resolution' => 'Se cambió el conector.', 'client_phone' => '809-555-0101']);
    }

    public function test_survey_closes_the_ticket_in_domisp_with_the_result_and_feeds_the_metrics(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $this->configureDomisp();
        $this->fakeDomisp();
        $sec = $this->userWithRoles('secretaria');
        $juan = $this->tech('Juan', 77);
        $pedro = $this->tech('Pedro');
        $order = $this->ready($juan);
        $order->members()->attach($pedro->employee_id);

        $this->actingAs($juan)->put(route('orders.complete', $order))->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(['completed', 'survey', 'pending'], [$order->status, $order->remote_close_state, $order->survey_status]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'resource=close_order'));

        $this->actingAs($sec)->get(route('orders.index', ['estado' => 'por-cerrar']))->assertSee($order->code)->assertSee('Por encuestar');
        $this->get(route('orders.index', ['desde' => '2026-12-14', 'hasta' => '2026-12-14', 'fecha_por' => 'completada', 'estado' => 'todas']))->assertSee($order->code);
        $this->get(route('orders.index', ['desde' => '2026-12-01', 'hasta' => '2026-12-10', 'fecha_por' => 'completada', 'estado' => 'todas']))->assertDontSee($order->code);
        $this->actingAs($juan)->get(route('orders.mine'))->assertSee($order->code)->assertDontSee('Por encuestar');   // para el técnico: completada
        $this->actingAs($sec);
        $this->get(route('orders.show', $order))->assertSee('Encuesta de satisfacción')->assertSee('¿El técnico llegó en el tiempo acordado?')
            ->assertSee('siendo 1 pésimo y 5 excelente')->assertSee('809-555-0101');
        $this->post(route('orders.survey', $order), ['on_time' => '1', 'treatment' => '5'])->assertSessionHasErrors();
        // 2.36 · cerrar antes de la encuesta: no
        $this->post(route('orders.close', $order))->assertSessionHasErrors('close');
        $this->post(route('orders.survey', $order), ['on_time' => '1', 'treatment' => '5', 'cleanliness' => '4', 'explained' => '1', 'working' => '0',
            'comment' => 'Muy amable', 'action' => 'save_close'])->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, '4 de 5') && str_contains($m, 'DomISP'));
        $order->refresh();
        $this->assertNotNull($order->closed_at);
        $this->assertSame($sec->id, $order->closed_by);
        $this->assertSame(['done', 'closed'], [$order->survey_status, $order->remote_close_state]);
        $this->assertSame(4.0, $order->survey->score);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'resource=close_order') && $r['staff_id'] === 77
            && str_contains($r['observations'], 'Se cambió el conector.') && str_contains($r['observations'], 'Encuesta de satisfacción: 4/5')
            && str_contains($r['observations'], 'Trato: 5/5') && str_contains($r['observations'], 'Servicio funcionando: No') && str_contains($r['observations'], 'Muy amable'));
        $this->assertDatabaseHas('work_order_events', ['work_order_id' => $order->id, 'type' => 'survey']);
        $this->get(route('orders.show', $order))->assertSee('4 de 5')->assertDontSee('Guardar encuesta y cerrar')->assertDontSee('🔒 Cerrar orden');
        $this->post(route('orders.survey', $order), ['action' => 'refused'])->assertSessionHasErrors('survey');   // ya hecha

        // métricas: para el jefe y para su compañero de brigada
        $perf = app(PerformanceService::class);
        $this->assertSame([4.0, 1], [$perf->forEmployee($pedro->employee, now())['satisfaction'], $perf->forEmployee($pedro->employee, now())['surveys']]);
        $item = collect($perf->selfItems($juan->employee, now()))->firstWhere('key', 'satisfaction');
        $this->assertSame(80.0, $item['value']);
        $gte = $this->userWithRoles('gerente');
        $this->actingAs($gte)->get(route('performance'))->assertOk()->assertSee('Satisfacción (1–5)')->assertSee('80 %')->assertSee('1 encuesta')
            ->assertSee(route('performance.surveys', [$pedro->employee, 'mes' => now()->format('Y-m')]), false);
        // 2.50 · el detalle de las encuestas del técnico
        $this->actingAs($gte)->get(route('performance.surveys', [$pedro->employee, 'mes' => now()->format('Y-m')]))->assertOk()
            ->assertSee('Encuestas de satisfacción')->assertSee($order->code)->assertSee('Muy amable')->assertSee('80 %')->assertSee('Trato');
        $this->actingAs($juan)->get(route('performance.surveys', $pedro->employee))->assertForbidden();
        $this->actingAs($juan)->post(route('orders.survey', $order), ['action' => 'refused'])->assertForbidden();
        $this->actingAs($juan)->post(route('orders.close', $order))->assertForbidden();
    }

    public function test_no_answer_twice_refused_or_expired_closes_without_survey(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $this->configureDomisp();
        $this->fakeDomisp();
        $sec = $this->userWithRoles('secretaria');
        $juan = $this->tech('Juan', 77);
        [$a, $b, $c] = [$this->ready($juan), $this->ready($juan), $this->ready($juan)];
        foreach ([$a, $b, $c] as $o) {
            $this->actingAs($juan)->put(route('orders.complete', $o))->assertSessionHasNoErrors();
        }

        $this->actingAs($sec)->post(route('orders.survey', $a), ['action' => 'no_answer'])->assertSessionHasNoErrors();
        $this->assertSame(['pending', 1, 'survey'], [$a->fresh()->survey_status, $a->fresh()->survey_attempts, $a->fresh()->remote_close_state]);
        $this->get(route('orders.show', $a))->assertSee('Intento 2 de 2');
        $this->post(route('orders.survey', $a), ['action' => 'no_answer'])->assertSessionHasNoErrors();
        $this->assertSame(['no_answer', 'survey'], [$a->fresh()->survey_status, $a->fresh()->remote_close_state]);
        $this->get(route('orders.show', $a))->assertSee('🔒 Cerrar orden');
        $this->post(route('orders.close', $a))->assertSessionHasNoErrors();
        $this->assertSame('closed', $a->fresh()->remote_close_state);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'resource=close_order') && $r['order_id'] === $a->domisp_order_id
            && str_contains($r['observations'], 'el cliente no contestó'));

        $this->post(route('orders.survey', $b), ['action' => 'refused'])->assertSessionHasNoErrors();
        $this->post(route('orders.close', $b))->assertSessionHasNoErrors();
        $this->assertSame(['refused', 'closed'], [$b->fresh()->survey_status, $b->fresh()->remote_close_state]);

        Carbon::setTestNow('2026-12-15 10:30:00');   // pasaron 24 h
        $this->artisan('portalkn:order-alerts')->expectsOutputToContain('Encuestas vencidas: 1')->assertSuccessful();
        $this->assertSame(['skipped', 'survey'], [$c->fresh()->survey_status, $c->fresh()->remote_close_state]);
        $this->actingAs($this->userWithRoles('encargado'))->post(route('orders.close', $c))->assertSessionHasNoErrors();   // el encargado también cierra
        $this->assertSame('closed', $c->fresh()->remote_close_state);
        $this->actingAs($this->userWithRoles('gerente'))->post(route('orders.close', $c))->assertForbidden();
        $this->assertNull(OrderSurvey::where('work_order_id', $c->id)->first());
    }

    public function test_live_board_shows_orders_and_technician_positions(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');   // lunes
        $sec = $this->userWithRoles('secretaria');
        $juan = $this->tech('Juan');
        $moving = WorkOrder::factory()->create(['status' => 'en_route', 'assigned_employee_id' => $juan->employee_id, 'latitude' => 18.46, 'longitude' => -69.62,
            'en_route_at' => now()->subMinutes(20), 'due_at' => now()->addHours(23), 'step_at' => now()->subMinutes(20)]);
        $late = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $juan->employee_id, 'due_at' => now()->subMinute()]);
        WorkOrder::factory()->create(['status' => 'pending']);
        EmployeeLocation::create(['employee_id' => $juan->employee_id, 'user_id' => $juan->id, 'source' => 'periodic',
            'latitude' => 18.455, 'longitude' => -69.63, 'accuracy' => 12, 'recorded_at' => now()->subMinutes(2)]);

        // 2.37 · Juan usa hoy la flota 809-555-0112 (Kamsys Agents): el WhatsApp va a ese número
        $juan->employee->forceFill(['phone' => '809-555-9999', 'fleet_label' => 'Flota 809-555-0112', 'fleet_at' => now()->subHour()])->save();
        $this->assertSame('18095550112', $juan->employee->fresh()->whatsappNumber());
        $this->actingAs($sec)->get(route('orders.board'))->assertOk()->assertSee('Tablero en vivo')->assertSee('order-board.js')
            ->assertSee('Por antigüedad')->assertSee('Por número de orden');
        $this->get(route('orders.show', $moving))->assertSee('https://wa.me/18095550112', false);
        $d = $this->getJson(route('orders.board.data'))->assertOk()
            ->assertJsonPath('counts.execution', 2)->assertJsonPath('counts.overdue', 1)->assertJsonPath('counts.en_route', 1)
            ->assertJsonPath('orders.0.code', $late->code)->assertJsonPath('technicians.0.name', 'Juan Técnico')->assertJsonPath('technicians.0.ago', 2)
            ->json();
        $this->assertContains($d['technicians'][0]['order_id'], [$moving->id, $late->id]);
        $row = collect($d['orders'])->firstWhere('id', $moving->id);
        $this->assertStringStartsWith('https://wa.me/18095550112?text=', $row['whatsapp'][0]['link']);
        $this->assertSame('Flota 809-555-0112', $row['whatsapp'][0]['fleet']);
        $this->assertStringContainsString('18.46', $row['maps_url']);
        $this->assertNotNull($row['opened_ts']);
        // sin flota hoy: el teléfono de su ficha
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->assertSame('18095559999', $juan->employee->fresh()->whatsappNumber());
        Carbon::setTestNow('2026-12-14 10:00:00');
        $this->actingAs($juan)->get(route('orders.board'))->assertForbidden();

        // con una orden en camino, la app manda la ubicación cada minuto
        $tracker = app(LocationTracker::class);
        $this->assertTrue($tracker->periodic($juan, ['lat' => 18.456, 'lng' => -69.63, 'acc' => 10], now()));
        $this->assertTrue($tracker->periodic($juan, ['lat' => 18.457, 'lng' => -69.63, 'acc' => 10], now()->addMinute()));
    }
}
