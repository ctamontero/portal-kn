<?php

namespace Tests\Feature;

use App\Domain\Attendance\AttendanceService;
use App\Models\AttendanceImport;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

/** 2.7 · Asistencia (solo en la oficina; app, portal, reloj y manual) y KPI de desempeño. */
class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const IN = ['gps_lat' => '18.4503000', 'gps_lng' => '-69.6400000', 'gps_acc' => '15'];   // ~33 m de la oficina

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private const OUT = ['gps_lat' => '18.4600000', 'gps_lng' => '-69.6400000', 'gps_acc' => '15'];  // ~1.1 km

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function office(array $extra = []): void
    {
        AttendanceSetting::current()->update(['latitude' => 18.45, 'longitude' => -69.64, 'radius_m' => 100, 'max_accuracy_m' => 100, 'tolerance_minutes' => 10] + $extra);
    }

    private function staff(string $role, array $employee = []): User
    {
        $e = Employee::factory()->create(['hire_date' => '2025-01-01'] + $employee);
        $user = $this->userWithRoles($role);
        $user->forceFill(['employee_id' => $e->id])->save();

        return $user->fresh();
    }

    private function token(User $user): string
    {
        return $this->postJson('/api/mobile/v1/login', ['username' => $user->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15'])
            ->assertCreated()->json('token');
    }

    public function test_app_marks_only_at_the_office_with_real_gps(): void
    {
        Carbon::setTestNow('2026-11-23 07:58:00'); // lunes
        $tech = $this->staff('tecnico');
        $h = ['Authorization' => 'Bearer '.$this->token($tech), 'Accept' => 'application/json'];

        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::IN)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no está configurada'));
        $this->office();

        $this->withHeaders($h)->post('/api/mobile/v1/attendance', [])->assertStatus(422);
        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::OUT)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'de la oficina'));
        $this->withHeaders($h)->post('/api/mobile/v1/attendance', ['gps_acc' => '350'] + self::IN)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'débil'));
        $this->withHeaders($h)->post('/api/mobile/v1/attendance', ['gps_mock' => '1'] + self::IN)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'simulada'));
        $this->assertSame(0, AttendanceMark::count());

        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::IN + ['photo' => UploadedFile::fake()->createWithContent('yo.jpg', base64_decode(self::JPEG))])->assertCreated()->assertJsonPath('type', 'in');
        $first = AttendanceMark::firstOrFail();
        $this->assertSame('app', $first->source);
        $this->assertLessThan(50, $first->distance_m);
        Storage::disk('local')->assertExists($first->photo_path);

        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::IN)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'menos de un minuto'));
        Carbon::setTestNow('2026-11-23 17:05:00');
        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::IN)->assertCreated()->assertJsonPath('type', 'out');

        $this->withHeaders($h)->getJson('/api/mobile/v1/attendance')->assertOk()->assertJsonPath('next', 'in')
            ->assertJsonCount(2, 'today')->assertJsonPath('month.days.0.status', 'presente');
    }

    public function test_web_marks_from_office_network_or_office_gps(): void
    {
        Carbon::setTestNow('2026-11-23 08:20:00');
        $clerk = $this->staff('secretaria');
        $boss = $this->staff('encargado');
        $this->office();

        $this->actingAs($boss)->post(route('account.attendance.mark'))->assertSessionHasErrors('mark');   // sin GPS ni red de la oficina
        $this->actingAs($clerk)->post(route('account.attendance.mark'), self::OUT)->assertSessionHasErrors('mark');   // GPS bueno, lejos
        $this->actingAs($clerk)->post(route('account.attendance.mark'), self::IN)->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-11-23 12:00:00');
        AttendanceSetting::current()->update(['office_networks' => '10.0.0.0/8, 127.0.0.1/32']);
        $this->actingAs($clerk)->post(route('account.attendance.mark'))->assertSessionHasNoErrors();
        $this->assertSame(['in', 'out'], AttendanceMark::orderBy('id')->pluck('type')->all());
        $this->assertSame('Red de la oficina', AttendanceMark::orderByDesc('id')->value('note'));

        $this->actingAs($clerk)->get(route('account.attendance'))->assertOk()->assertSee('Marcar entrada')->assertSee('Tarde');
    }

    public function test_secretary_marks_even_when_the_gps_does_not_work(): void
    {
        Carbon::setTestNow('2026-11-23 08:05:00');
        $clerk = $this->staff('secretaria');
        $tech = $this->staff('tecnico');
        $this->office();

        $this->actingAs($clerk)->post(route('account.attendance.mark'))->assertSessionHasNoErrors();
        $m = AttendanceMark::where('employee_id', $clerk->employee_id)->firstOrFail();
        $this->assertSame(['in', 'web'], [$m->type, $m->source]);
        $this->assertStringContainsString('Sin GPS', $m->note);
        $this->actingAs($tech)->post(route('account.attendance.mark'))->assertSessionHasErrors('mark');

        // señal débil también; un GPS bueno lejos de la oficina, no
        Carbon::setTestNow('2026-11-23 17:00:00');
        $this->actingAs($clerk)->post(route('account.attendance.mark'), ['gps_lat' => '18.5', 'gps_lng' => '-69.7', 'gps_acc' => '3000'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('±3000 m', AttendanceMark::where('employee_id', $clerk->employee_id)->orderByDesc('id')->value('note'));
        Carbon::setTestNow('2026-11-23 17:10:00');
        $this->actingAs($clerk)->post(route('account.attendance.mark'), self::OUT)->assertSessionHasErrors('mark');

        // en la app también
        Carbon::setTestNow('2026-11-24 07:55:00');
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token($clerk), 'Accept' => 'application/json'])
            ->post('/api/mobile/v1/attendance', [])->assertCreated()->assertJsonPath('type', 'in');
    }

    public function test_days_late_absent_holiday_leave_and_percentages(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $user = $this->staff('tecnico');
        $e = $user->employee;
        $add = fn (string $at, string $type = 'punch') => AttendanceMark::create(['employee_id' => $e->id, 'type' => $type, 'marked_at' => Carbon::parse($at), 'source' => 'reloj']);
        $add('2026-11-16 07:58'); $add('2026-11-16 17:30');   // lunes: a tiempo, 30 min extra
        $add('2026-11-17 08:25'); $add('2026-11-17 17:00');   // martes: tarde 25
        // miércoles 18: ausente
        Holiday::create(['date' => '2026-11-19', 'name' => 'Feriado de prueba']);
        LeaveRequest::create(['employee_id' => $e->id, 'user_id' => $user->id, 'type' => 'permiso_personal', 'start_date' => '2026-11-20',
            'end_date' => '2026-11-20', 'days' => 1, 'reason' => 'Diligencia', 'status' => 'approved']);
        $add('2026-11-21 08:05');                             // sábado: sin salida

        $s = app(AttendanceService::class)->summary($e, Carbon::parse('2026-11-16'), Carbon::parse('2026-11-22'));
        $byDate = $s['days']->keyBy('date');
        $this->assertSame('presente', $byDate['2026-11-16']['status']);
        $this->assertSame(30, $byDate['2026-11-16']['overtime_minutes']);
        $this->assertSame('tarde', $byDate['2026-11-17']['status']);
        $this->assertSame(25, $byDate['2026-11-17']['late_minutes']);
        $this->assertSame('ausente', $byDate['2026-11-18']['status']);
        $this->assertSame('feriado', $byDate['2026-11-19']['status']);
        $this->assertSame('permiso', $byDate['2026-11-20']['status']);
        $this->assertSame('incompleto', $byDate['2026-11-21']['status']);
        $this->assertSame('libre', $byDate['2026-11-22']['status']);
        $this->assertSame(4, $s['scheduled']);
        $this->assertEquals(75.0, $s['attendance_pct']);
        $this->assertEquals(33.3, $s['punctuality_pct']);

        // un marcaje anulado deja de contar
        $mark = AttendanceMark::whereDate('marked_at', '2026-11-17')->orderBy('marked_at')->first();
        app(AttendanceService::class)->void($this->userWithRoles('gerente'), $mark, 'Marcó por error');
        $s = app(AttendanceService::class)->summary($e, Carbon::parse('2026-11-17'), Carbon::parse('2026-11-17'));
        $this->assertSame('incompleto', $s['days']->first()['status']); // queda una sola marca (17:00): sin salida
        $this->expectException(LogicException::class);
        $mark->fresh()->delete();
    }

    public function test_manual_marks_need_permission_reason_and_another_person(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $manager = $this->staff('encargado');
        $tech = $this->staff('tecnico');
        $url = route('attendance.manual', $tech->employee);

        $this->actingAs($this->staff('asistente'))->post($url, ['marked_at' => '2026-11-23 08:00', 'type' => 'in', 'reason' => 'Olvidó marcar'])->assertForbidden();
        $this->actingAs($manager)->post($url, ['marked_at' => '2026-11-23 08:00', 'type' => 'in', 'reason' => 'x'])->assertSessionHasErrors('reason');
        $this->actingAs($manager)->post($url, ['marked_at' => '2026-11-24 08:00', 'type' => 'in', 'reason' => 'Olvidó marcar'])->assertSessionHasErrors('marked_at');
        $this->actingAs($manager)->post($url, ['marked_at' => '2026-11-23 08:00', 'type' => 'in', 'reason' => 'Olvidó marcar'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('attendance.manual', $manager->employee), ['marked_at' => '2026-11-23 08:00', 'type' => 'in', 'reason' => 'Mi propio olvido'])
            ->assertSessionHasErrors('marked_at');
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.manual_mark']);

        $mark = AttendanceMark::firstOrFail();
        $this->actingAs($manager)->put(route('attendance.void', $mark), ['reason' => 'no'])->assertSessionHasErrors('reason');
        $this->actingAs($manager)->put(route('attendance.void', $mark), ['reason' => 'Era de otro día'])->assertSessionHasNoErrors();
        $this->assertNotNull($mark->fresh()->voided_at);

        $this->actingAs($manager)->get(route('attendance.today'))->assertOk()->assertSee($tech->employee->fullName());
        $this->actingAs($manager)->get(route('attendance.month'))->assertOk();
        $this->actingAs($manager)->get(route('attendance.month', ['formato' => 'csv']))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->actingAs($manager)->get(route('attendance.employee', $tech->employee))->assertOk()->assertSee('Anulado');
        $this->actingAs($tech)->get(route('attendance.today'))->assertForbidden();
    }

    public function test_biometric_clock_import(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $manager = $this->staff('gerente');
        $tech = $this->staff('tecnico');
        $this->actingAs($manager)->put(route('attendance.employees.update'), ['employees' => [$tech->employee_id => ['attendance_code' => '7', 'work_schedule_id' => '']]])
            ->assertSessionHasNoErrors();
        $this->assertSame('7', $tech->employee->fresh()->attendance_code);

        $content = "     7\t2026-11-20 08:01:22\t1\t0\t1\t0\n7;20/11/2026;05:05 PM\n99,2026-11-20 08:00\nesto no es una marca\n";
        $this->actingAs($manager)->post(route('attendance.import'), ['file' => UploadedFile::fake()->createWithContent('marcas.txt', $content)])
            ->assertSessionHasNoErrors();
        $import = AttendanceImport::firstOrFail();
        $this->assertSame(2, $import->imported);
        $this->assertSame(1, $import->invalid);
        $this->assertSame(['99' => 1], $import->unknown_codes);
        $this->assertSame(['2026-11-20 08:01:22', '2026-11-20 17:05:00'],
            AttendanceMark::orderBy('marked_at')->get()->map(fn ($m) => $m->marked_at->format('Y-m-d H:i:s'))->all());

        $this->actingAs($manager)->post(route('attendance.import'), ['file' => UploadedFile::fake()->createWithContent('marcas.txt', $content)])
            ->assertSessionHasErrors('file');
        $this->actingAs($manager)->post(route('attendance.import'), ['file' => UploadedFile::fake()->createWithContent('otra.csv', $content."\n")])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, AttendanceImport::latest('id')->first()->duplicates);
        $this->assertSame(2, AttendanceMark::count());
    }

    public function test_settings_validation_and_schedules(): void
    {
        $manager = $this->staff('gerente');
        $this->actingAs($manager)->get(route('attendance.settings'))->assertOk()->assertSee('Falta la ubicación de la oficina');
        $base = ['office_name' => 'Oficina Andrés', 'latitude' => '18.45', 'longitude' => '-69.64', 'radius_m' => '80', 'max_accuracy_m' => '60', 'tolerance_minutes' => '5'];
        $this->actingAs($manager)->put(route('attendance.settings.update'), $base + ['office_networks' => 'no-es-red'])->assertSessionHasErrors('office_networks');
        $this->actingAs($manager)->put(route('attendance.settings.update'), $base + ['office_networks' => '192.168.10.0/24'])->assertSessionHasNoErrors();
        $this->assertTrue(AttendanceSetting::current()->isOfficeIp('192.168.10.25'));
        $this->assertFalse(AttendanceSetting::current()->isOfficeIp('100.101.1.2'));

        $this->actingAs($manager)->post(route('attendance.schedules.store'), ['name' => 'Técnicos', 'days' => [1 => ['start' => '07:30', 'end' => '16:30'], 6 => ['start' => '08:00', 'end' => '07:00']]])
            ->assertSessionHasErrors('days');
        $this->actingAs($manager)->post(route('attendance.schedules.store'), ['name' => 'Técnicos', 'days' => [1 => ['start' => '07:30', 'end' => '16:30']]])
            ->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('attendance.holidays.store'), ['date' => '2026-12-24', 'name' => 'Nochebuena (prueba)'])->assertSessionHasNoErrors();
        $this->actingAs($this->staff('secretaria'))->get(route('attendance.settings'))->assertForbidden();
    }

    public function test_kpis_are_percentages_for_the_technician_and_detail_for_the_office(): void
    {
        Carbon::setTestNow('2026-11-23 18:00:00');
        $this->seed(\Database\Seeders\WorkOrderTypeSeeder::class);
        $tech = $this->staff('tecnico');
        $e = $tech->employee;
        WorkOrder::factory()->create(['status' => 'completed', 'assigned_employee_id' => $e->id, 'assigned_at' => '2026-11-23 08:00',
            'started_at' => '2026-11-23 10:00', 'completed_at' => '2026-11-23 11:00', 'due_at' => '2026-11-23 12:00']);
        WorkOrder::factory()->create(['status' => 'completed', 'assigned_employee_id' => $e->id, 'assigned_at' => '2026-11-23 08:00',
            'started_at' => '2026-11-23 12:00', 'completed_at' => '2026-11-23 15:00', 'due_at' => '2026-11-23 14:00']);

        $k = app(\App\Domain\Attendance\PerformanceService::class)->forEmployee($e, now());
        $this->assertSame(2, $k['orders_completed']);
        $this->assertEquals(50.0, $k['sla_pct']);
        $this->assertEquals(3.0, $k['response_hours']);
        $this->assertEquals(2.0, $k['resolution_hours']);

        $profile = $this->withHeaders(['Authorization' => 'Bearer '.$this->token($tech), 'Accept' => 'application/json'])
            ->getJson('/api/mobile/v1/profile')->assertOk()->assertJsonPath('data.metrics.enabled', true)
            ->assertJsonPath('data.metrics.items.0.key', 'sla')->assertJsonPath('data.metrics.items.0.value', fn ($v) => (float) $v === 50.0);
        $this->assertStringNotContainsString('RD$', $profile->getContent());

        $this->actingAs($tech)->get(route('my-profile'))->assertOk()->assertSee('Órdenes a tiempo (SLA)')->assertSee('50 %');
        $this->actingAs($tech)->get(route('performance'))->assertForbidden();
        $this->actingAs($this->staff('gerente'))->get(route('performance'))->assertOk()->assertSee($e->fullName())->assertSee('50 %');
    }
}
