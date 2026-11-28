<?php

namespace Tests\Feature;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Attendance\ZktecoClock;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\LatePunchWarning;
use App\Models\ShiftAttendance;
use App\Models\ShiftOpening;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.22 · Abrir turno: ponchador, pase de lista y aviso de ponche tarde con bandera roja. */
class ShiftOpeningTest extends TestCase
{
    use RefreshDatabase;

    private const IN = ['gps_lat' => '18.4503000', 'gps_lng' => '-69.6400000', 'gps_acc' => '15'];   // ~33 m de la oficina

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        AttendanceSetting::current()->update(['latitude' => 18.45, 'longitude' => -69.64, 'radius_m' => 100, 'max_accuracy_m' => 100, 'tolerance_minutes' => 10]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function fakeClock(array $rows): void
    {
        $this->app->instance(ZktecoClock::class, new class($rows) extends ZktecoClock
        {
            public function __construct(private array $rows)
            {
            }

            public function attendance(string $ip, int $port = 4370, string $protocol = 'udp', ?int $commKey = null): array
            {
                return $this->rows;
            }
        });
    }

    public function test_secretary_opens_the_shift_pulls_the_clock_takes_roll_and_late_technicians_get_the_red_flag(): void
    {
        Carbon::setTestNow('2026-11-23 07:50:00');   // lunes, entrada 8:00 con 10 min de tolerancia
        $sec = $this->staff('secretaria', ['first_name' => 'Sara', 'last_name' => 'Secretaria']);
        $enc = $this->staff('encargado');
        $ana = $this->staff('tecnico', ['first_name' => 'Ana', 'last_name' => 'Puntual', 'attendance_code' => '101']);
        $beto = $this->staff('tecnico', ['first_name' => 'Beto', 'last_name' => 'Tarde', 'attendance_code' => '102']);
        $caro = $this->staff('tecnico', ['first_name' => 'Caro', 'last_name' => 'Ausente', 'attendance_code' => '103']);
        $dani = $this->staff('tecnico', ['first_name' => 'Dani', 'last_name' => 'Lista', 'attendance_code' => '104']);
        $oficina = Employee::factory()->create(['hire_date' => '2025-01-01', 'first_name' => 'Olga', 'attendance_code' => '105']);   // sin usuario

        // solo quien tiene shift.open; el menú lo muestra
        $this->actingAs($ana)->get(route('cash.shift'))->assertForbidden();
        $this->actingAs($sec)->get(route('dashboard'))->assertSee('Abrir turno');
        $this->get(route('cash.shift'))->assertOk()->assertSee('El turno de hoy no se ha abierto')->assertSee('suba el archivo exportado');
        $this->post(route('cash.shift.open'))->assertRedirect(route('cash.shift'));
        $shift = ShiftOpening::firstOrFail();
        $this->assertSame($sec->id, $shift->opened_by);
        $this->post(route('cash.shift.open'));
        $this->assertSame(1, ShiftOpening::count());

        // sin IP del ponchador no se puede halar; la configura quien administra la asistencia (no la secretaría)
        $this->post(route('cash.shift.pull'))->assertSessionHasErrors('clock');
        $this->put(route('attendance.clock.update'), ['clock_ip' => '192.168.25.201', 'clock_port' => 4370, 'clock_protocol' => 'udp'])->assertForbidden();
        $this->actingAs($enc)->put(route('attendance.clock.update'), ['clock_ip' => 'no-es-ip', 'clock_port' => 4370, 'clock_protocol' => 'udp'])->assertSessionHasErrors('clock_ip');
        $this->put(route('attendance.clock.update'), ['clock_ip' => '192.168.25.201', 'clock_port' => 4370, 'clock_protocol' => 'udp'])->assertSessionHasNoErrors();

        // 8:30 · hala el ponchador: Ana a tiempo, Beto tarde, un código desconocido y una marca vieja
        Carbon::setTestNow('2026-11-23 08:30:00');
        $this->fakeClock([['101', '2026-11-23 07:55:10'], ['102', '2026-11-23 08:25:00'], ['999', '2026-11-23 08:01:00'], ['101', '2026-09-01 08:00:00']]);
        $this->actingAs($sec)->get(route('cash.shift'))->assertSee('Halar ponches del ponchador')->assertSee('192.168.25.201');
        $this->post(route('cash.shift.pull'))->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($m) => str_contains($m, '2 marca(s) nueva(s)') && str_contains($m, '999'));
        $this->assertSame(2, AttendanceMark::where('source', 'reloj')->count());
        $this->assertNotNull($shift->fresh()->clock_pulled_at);
        $this->assertNull(LatePunchWarning::where('employee_id', $ana->employee_id)->first());
        $wb = LatePunchWarning::where('employee_id', $beto->employee_id)->firstOrFail();
        $this->assertTrue($wb->late);
        $this->assertSame(25, $wb->late_minutes);
        $this->assertFalse($wb->after_roll);
        $this->assertSame('Ponchador de la oficina', $wb->place);
        $this->assertSame(18.45, $wb->latitude);
        $this->post(route('cash.shift.pull'))->assertSessionHas('status', fn ($m) => str_contains($m, '0 marca(s) nueva(s)'));
        $this->assertSame(1, LatePunchWarning::count());

        // archivo del ponchador desde la misma pantalla (Olga no tiene usuario: no hay aviso)
        $this->post(route('cash.shift.import'), ['file' => UploadedFile::fake()->createWithContent('attlog.dat', "105\t2026-11-23 08:20:00\n")])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, AttendanceMark::where('employee_id', $oficina->id)->count());
        $this->post(route('cash.shift.import'), ['file' => UploadedFile::fake()->createWithContent('marcas.php', "105\t2026-11-23 08:51:00\n")])->assertSessionHasErrors('file');

        // pase de lista a las 8:30: Ana (con ponche), Beto, Dani presentes; Caro ausente; su propia fila no
        $this->post(route('cash.shift.roll'), ['rows' => [
            $ana->employee_id => ['status' => 'present', 'time' => '07:55'],
            $beto->employee_id => ['status' => 'present', 'time' => '08:25'],
            $dani->employee_id => ['status' => 'present', 'time' => '08:00'],
            $caro->employee_id => ['status' => 'absent'],
            $sec->employee_id => ['status' => 'present', 'time' => '07:45'],
            $oficina->id => ['status' => ''],
        ]])->assertSessionHasErrors('roll')->assertSessionHas('status', fn ($m) => str_contains($m, '3 presente(s), 1 ausente(s)') && str_contains($m, 'por aprobar'));
        $this->assertSame(4, ShiftAttendance::count());
        $this->assertNotNull($shift->fresh()->roll_taken_at);
        $this->assertSame(AttendanceMark::where('employee_id', $ana->employee_id)->value('id'), ShiftAttendance::where('employee_id', $ana->employee_id)->value('attendance_mark_id'));
        $this->assertSame(1, AttendanceMark::where('employee_id', $ana->employee_id)->count());   // su ponche es la entrada
        $dm = AttendanceMark::where('employee_id', $dani->employee_id)->firstOrFail();
        $this->assertSame(['turno', 'in', 'pending', '08:00'], [$dm->source, $dm->type, $dm->approval, $dm->marked_at->format('H:i')]);
        // lo ya registrado no se vuelve a registrar
        $this->post(route('cash.shift.roll'), ['rows' => [$caro->employee_id => ['status' => 'present', 'time' => '08:30']]])->assertSessionHasErrors('roll');
        $this->assertSame('absent', ShiftAttendance::where('employee_id', $caro->employee_id)->value('status'));

        // 8:40 · Caro poncha en la app: tarde y después del pase de lista → bandera roja con hora y ubicación
        Carbon::setTestNow('2026-11-23 08:40:00');
        $h = ['Authorization' => 'Bearer '.$this->token($caro), 'Accept' => 'application/json'];
        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::IN)->assertCreated()->assertJsonPath('type', 'in')
            ->assertJsonPath('message', fn ($m) => str_contains($m, LatePunchWarning::MESSAGE))
            ->assertJsonPath('warning.reason', fn ($r) => str_contains($r, 'pase de lista') && str_contains($r, 'ausente'));
        $wc = LatePunchWarning::where('employee_id', $caro->employee_id)->firstOrFail();
        $this->assertSame([true, 40, true, 'absent'], [$wc->late, $wc->late_minutes, $wc->after_roll, $wc->roll_status]);
        $this->assertSame(18.4503, $wc->latitude);
        $this->assertStringContainsString('App · GPS a', $wc->place);
        $this->withHeaders($h)->getJson('/api/mobile/v1/late-punches')->assertJsonPath('count', 1)->assertJsonPath('data.0.time', '08:40 AM');
        $this->withHeaders($h)->getJson('/api/mobile/v1/attendance')->assertJsonPath('late_warnings.0.id', $wc->id);

        // Dani (con entrada del pase de lista por aprobar) poncha en la app: sigue siendo su entrada, y también queda marcada
        Carbon::setTestNow('2026-11-23 08:41:00');
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token($dani), 'Accept' => 'application/json'])
            ->post('/api/mobile/v1/attendance', self::IN)->assertCreated()->assertJsonPath('type', 'in');
        $this->assertTrue(LatePunchWarning::where('employee_id', $dani->employee_id)->firstOrFail()->after_roll);
        // un segundo ponche del día no genera otro aviso
        Carbon::setTestNow('2026-11-23 17:05:00');
        $this->withHeaders($h)->post('/api/mobile/v1/attendance', self::IN)->assertCreated()->assertJsonPath('type', 'out')->assertJsonPath('warning', null);
        $this->assertSame(3, LatePunchWarning::count());

        // en el portal le sale la ventana con bandera roja en cualquier pantalla hasta que la lea
        $this->actingAs($caro)->get(route('account.attendance'))->assertSee('id="kn-late"', false)->assertSee(LatePunchWarning::MESSAGE)->assertSee('🚩')->assertSee('ponchó a las 08:40 AM');
        $this->get(route('dashboard'))->assertSee('id="kn-late"', false);
        $this->actingAs($ana)->put(route('account.late-punch.ack', $wc))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee('id="kn-late"', false);
        $this->actingAs($caro)->put(route('account.late-punch.ack', $wc))->assertRedirect();
        $this->get(route('dashboard'))->assertDontSee('id="kn-late"', false);
        $this->assertNotNull($wc->fresh()->acknowledged_at);
        $this->withHeaders($h)->getJson('/api/mobile/v1/late-punches')->assertJsonPath('count', 0);
        // en la app también se marca como leído
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token($beto), 'Accept' => 'application/json'])
            ->postJson('/api/mobile/v1/late-punches/'.$wb->id.'/ack')->assertOk();
        $this->assertNotNull($wb->fresh()->acknowledged_at);

        // la secretaría ve ponches, ubicación y banderas
        $this->actingAs($sec)->get(route('cash.shift'))->assertSee('Ponchador de la oficina')->assertSee('🚩')->assertSee('Leído')->assertSee('Sin leer')
            ->assertSee('Ausente')->assertSee('Su asistencia la registra otra persona');
        $this->get(route('cash.shift', ['fecha' => '2026-11-22']))->assertSee('Ese día no se abrió turno');
        foreach (['shift.opened', 'shift.roll', 'attendance.late_punch', 'attendance.clock_updated'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action]);
        }

        // los reportes: Ana presente, Beto tarde
        $svc = app(AttendanceService::class);
        $this->assertSame('presente', $svc->days(Employee::find($ana->employee_id), today(), today())->first()['status']);
        $this->assertSame('tarde', $svc->days(Employee::find($beto->employee_id), today(), today())->first()['status']);
    }

    public function test_clock_protocol_helpers_match_the_zkteco_format(): void
    {
        // valores de referencia calculados con la librería pyzk
        $this->assertSame(64535, ZktecoClock::checksum(pack('vvvv', 1000, 0, 0, 65534)));
        $this->assertSame(59461, ZktecoClock::checksum(pack('vvvv', 1503, 0, 1234, 7).pack('CvVV', 1, 13, 0, 0)));
        $this->assertSame('6de1327d', bin2hex(ZktecoClock::commKey(12345, 1234)));
        $this->assertSame('2026-11-28 08:25:07', ZktecoClock::decodeTime(ZktecoClock::encodeTime(2026, 11, 28, 8, 25, 7)));

        $t = ZktecoClock::encodeTime(2026, 11, 23, 7, 55, 0);
        $r40 = pack('v', 1).str_pad('101', 24, "\0").pack('C', 1).pack('V', $t).pack('C', 0).str_repeat("\0", 8);
        $this->assertSame([['101', '2026-11-23 07:55:00']], ZktecoClock::parseAttendance(pack('V', 40).$r40, 1));
        $r16 = pack('V', 7).pack('V', $t).pack('CC', 1, 0)."\0\0".pack('V', 0);
        $this->assertSame([['7', '2026-11-23 07:55:00'], ['7', '2026-11-23 07:55:00']], ZktecoClock::parseAttendance(pack('V', 32).$r16.$r16, 2));
        $r8 = pack('v', 12).pack('C', 1).pack('V', $t).pack('C', 0);
        $this->assertSame([['12', '2026-11-23 07:55:00']], ZktecoClock::parseAttendance(pack('V', 8).$r8, 1));
        $this->assertSame([], ZktecoClock::parseAttendance('', 0));
    }
}
