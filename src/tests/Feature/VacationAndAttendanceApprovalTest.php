<?php

namespace Tests\Feature;

use App\Domain\SelfService\LeaveService;
use App\Models\AttendanceMark;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.15 · Vacaciones por año trabajado; asistencia registrada por la secretaría y aprobada por otra persona. */
class VacationAndAttendanceApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $role, array $employee = []): User
    {
        $e = Employee::factory()->create($employee + ['hire_date' => '2025-01-01']);
        $user = $this->userWithRoles($role);
        $user->forceFill(['employee_id' => $e->id])->save();

        return $user->fresh();
    }

    public function test_vacations_belong_to_the_completed_year_of_service(): void
    {
        // el caso de la captura: ingreso 01/10/2025, vacaciones desde el 22/12/2026
        Carbon::setTestNow('2026-11-25 17:49:00');
        $wendy = $this->staff('secretaria', ['hire_date' => '2025-10-01']);
        $b = app(LeaveService::class)->balance($wendy->employee, Carbon::parse('2026-12-22'));
        $this->assertSame('2025-10-01', $b['earned_from']);
        $this->assertSame('2026-09-30', $b['earned_to']);
        $this->assertSame('2026-10-01', $b['period_start']);
        $this->assertSame('2027-09-30', $b['period_end']);
        $this->assertSame(14, $b['entitled']);
        $this->assertStringContainsString('1.º año trabajado (del 01/10/2025 al 30/09/2026)', $b['message']);

        $this->actingAs($wendy)->post(route('account.leave.store'), ['type' => 'vacaciones', 'start_date' => '2026-12-22', 'reason' => 'Solicitud de vacaciones.'])
            ->assertSessionHasNoErrors();
        $leave = LeaveRequest::firstOrFail();
        $this->assertSame('2025-10-01', $leave->earned_from->toDateString());
        $this->assertSame('2026-09-30', $leave->earned_to->toDateString());

        $manager = $this->staff('gerente');
        $this->actingAs($manager)->get(route('people.leave.index'))->assertOk()
            ->assertSee('Corresponden al año trabajado del 01/10/2025 al 30/09/2026')->assertDontSee('Año de servicio del 01/10/2026');

        // sin el primer año cumplido no hay vacaciones
        $nuevo = Employee::factory()->create(['hire_date' => '2026-03-01']);
        $this->assertFalse(app(LeaveService::class)->balance($nuevo)['eligible']);
        $this->assertStringContainsString('01/03/2027', app(LeaveService::class)->balance($nuevo)['message']);
        // 5 años cumplidos: 18 días
        $this->assertSame(18, app(LeaveService::class)->balance(Employee::factory()->create(['hire_date' => '2021-11-01']))['entitled']);
        $this->assertSame(14, app(LeaveService::class)->balance(Employee::factory()->create(['hire_date' => '2022-12-01']))['entitled']);
    }

    public function test_secretary_registers_attendance_and_a_manager_approves(): void
    {
        Carbon::setTestNow('2026-11-25 17:00:00');
        $secretary = $this->staff('secretaria');
        $tech = $this->staff('tecnico');
        $other = $this->staff('tecnico');
        $manager = $this->staff('encargado');

        $this->actingAs($secretary)->get(route('attendance.register'))->assertOk()->assertSee('por aprobar')->assertDontSee($secretary->employee->fullName());
        $this->post(route('attendance.register.store'), ['date' => '2026-11-25', 'reason' => 'Registro de asistencia por la oficina',
            'rows' => [$tech->employee_id => ['in' => '08:05', 'out' => '17:00'], $other->employee_id => ['in' => '25:00', 'out' => ''],
                $secretary->employee_id => ['in' => '08:00']]])->assertSessionHasErrors('rows');
        $this->assertSame(2, AttendanceMark::where('approval', 'pending')->count());
        $this->assertSame(0, AttendanceMark::valid()->count());   // no cuenta todavía
        $this->get(route('attendance.pending'))->assertForbidden();

        // aún no aparece en la asistencia del día
        $day = app(\App\Domain\Attendance\AttendanceService::class)->days($tech->employee, today(), today())->first();
        $this->assertNull($day['in']);

        $first = AttendanceMark::where('type', 'in')->firstOrFail();
        $this->actingAs($manager)->get(route('attendance.pending'))->assertOk()->assertSee($tech->employee->fullName());
        $this->put(route('attendance.review', $first), ['decision' => 'reject'])->assertSessionHasErrors('note');
        $this->put(route('attendance.review', $first), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $first->fresh()->approval);
        $this->assertSame($manager->id, $first->fresh()->reviewed_by);
        $this->post(route('attendance.approve-all'), ['ids' => AttendanceMark::pluck('id')->all()])->assertSessionHas('status', fn ($m) => str_contains($m, '1 marcaje(s) aprobado(s)'));
        $this->assertSame(2, AttendanceMark::valid()->count());
        $day = app(\App\Domain\Attendance\AttendanceService::class)->days($tech->employee, today(), today())->first();
        $this->assertSame('08:05', $day['in']->format('H:i'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.mark_registered']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.mark_approved']);

        // un marcaje de la secretaría sobre el gerente: él no se aprueba a sí mismo
        $this->actingAs($secretary)->post(route('attendance.manual', $manager->employee), ['marked_at' => '2026-11-25 08:00', 'type' => 'in', 'reason' => 'Olvidó marcar'])
            ->assertSessionHasNoErrors();
        $own = AttendanceMark::where('employee_id', $manager->employee_id)->firstOrFail();
        $this->actingAs($manager)->put(route('attendance.review', $own), ['decision' => 'approve'])->assertSessionHasErrors('note');
        $this->actingAs($this->userWithRoles('superusuario'))->put(route('attendance.review', $own), ['decision' => 'reject', 'note' => 'No vino'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $own->fresh()->approval);
        $this->assertSame(0, AttendanceMark::valid()->where('employee_id', $manager->employee_id)->count());
    }
}
