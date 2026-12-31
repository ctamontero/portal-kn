<?php

namespace Tests\Feature;

use App\Domain\Attendance\AutoCheckout;
use App\Models\AttendanceMark;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.51 · Salida automática de los técnicos (L–V 6:10 p. m., sábado 1:10 p. m.) con aviso y cierre de sesión. */
class AutoCheckoutTest extends TestCase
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

    private function tech(): User
    {
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => Employee::factory()->create()->id])->save();

        return $u->fresh();
    }

    private function mark(User $u, string $type, string $at, string $source = 'app'): void
    {
        AttendanceMark::create(['employee_id' => $u->employee_id, 'user_id' => $u->id, 'type' => $type, 'marked_at' => $at, 'source' => $source]);
    }

    public function test_cutoffs_by_day(): void
    {
        $this->assertSame('2026-12-28 18:10', AutoCheckout::cutoff(Carbon::parse('2026-12-28 09:00'))->format('Y-m-d H:i'));   // lunes
        $this->assertSame('2026-12-26 13:10', AutoCheckout::cutoff(Carbon::parse('2026-12-26 09:00'))->format('Y-m-d H:i'));   // sábado
        $this->assertNull(AutoCheckout::cutoff(Carbon::parse('2026-12-27 09:00')));   // domingo
        config(['portalkn.attendance.auto_checkout.enabled' => false]);
        $this->assertNull(AutoCheckout::cutoff(Carbon::parse('2026-12-28 09:00')));
    }

    public function test_closes_open_technicians_once_with_notice_and_logs_out_portal_and_app(): void
    {
        Carbon::setTestNow('2026-12-28 09:00:00');   // lunes
        $open = $this->tech();
        $closed = $this->tech();
        $absent = $this->tech();
        $clock = $this->tech();
        $office = $this->userWithRoles('secretaria');
        $office->forceFill(['employee_id' => Employee::factory()->create()->id])->save();
        $this->mark($open, 'in', '2026-12-28 08:55');
        $this->mark($closed, 'in', '2026-12-28 08:50');
        $this->mark($closed, 'out', '2026-12-28 17:30');
        $this->mark($clock, 'punch', '2026-12-28 08:58', 'reloj');
        $this->mark($office->fresh(), 'in', '2026-12-28 08:30', 'web');

        // Sesiones abiertas: portal y app
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $open->username, 'password' => self::PASSWORD, 'device_name' => 'Flota 3'])->assertCreated()->json('token');
        $this->post(route('login.attempt'), ['username' => $open->username, 'password' => self::PASSWORD])->assertRedirect();
        $this->get(route('my-profile'))->assertOk();

        $auto = app(AutoCheckout::class);
        Carbon::setTestNow('2026-12-28 18:09:00');
        $this->assertSame(0, $auto->run());
        Carbon::setTestNow('2026-12-28 18:10:00');
        $this->assertSame(2, $auto->run());   // el que entró por la app y el del reloj (una sola marca)
        $this->assertSame(0, $auto->run());   // una sola vez

        $m = AttendanceMark::where('employee_id', $open->employee_id)->where('source', 'auto')->firstOrFail();
        $this->assertSame(['out', '2026-12-28 18:10'], [$m->type, $m->marked_at->format('Y-m-d H:i')]);
        $this->assertTrue(AttendanceMark::where('employee_id', $clock->employee_id)->where('source', 'auto')->exists());
        foreach ([$closed, $absent, $office] as $u) {
            $this->assertFalse(AttendanceMark::where('employee_id', $u->employee_id)->where('source', 'auto')->exists());
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.auto_checkout']);
        $this->assertSame('Salida automática', $m->sourceLabel());

        // App: el teléfono queda fuera con el aviso
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->getJson('/api/mobile/v1/me')
            ->assertStatus(401)->assertJsonPath('code', 'auto_checkout')->assertJsonPath('message', AutoCheckout::MESSAGE);
        $this->assertSame('auto_checkout', DeviceToken::where('user_id', $open->id)->value('revoke_reason'));

        // Portal: al próximo clic se cierra la sesión y se muestra el aviso (en cada petición real el usuario se lee de nuevo)
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->get(route('my-profile'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertSee('Su salida ha sido registrada en el ponchador');
        $this->assertGuest();

        // Vuelve a entrar (sigue en una asignación): puede trabajar y marcar entrada de nuevo; no se le cierra otra vez hoy
        $this->post(route('login.attempt'), ['username' => $open->username, 'password' => self::PASSWORD])->assertRedirect();
        $this->get(route('my-profile'))->assertOk();
        $token2 = $this->postJson('/api/mobile/v1/login', ['username' => $open->username, 'password' => self::PASSWORD, 'device_name' => 'Flota 3'])->assertCreated()->json('token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token2, 'Accept' => 'application/json'])->getJson('/api/mobile/v1/me')->assertOk();
        $this->flushHeaders();
        $this->mark($open, 'in', '2026-12-28 18:20');
        Carbon::setTestNow('2026-12-28 18:30:00');
        $this->assertSame(0, $auto->run());
    }

    public function test_saturday_at_1_10_pm(): void
    {
        Carbon::setTestNow('2026-12-26 08:00:00');   // sábado
        $t = $this->tech();
        $this->mark($t, 'in', '2026-12-26 08:05');
        Carbon::setTestNow('2026-12-26 13:09:00');
        $this->assertSame(0, app(AutoCheckout::class)->run());
        Carbon::setTestNow('2026-12-26 13:10:00');
        $this->artisan('portalkn:auto-checkout')->assertSuccessful();
        $this->assertSame('13:10', AttendanceMark::where('employee_id', $t->employee_id)->where('source', 'auto')->firstOrFail()->marked_at->format('H:i'));
    }
}
