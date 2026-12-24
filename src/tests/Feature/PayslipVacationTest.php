<?php

namespace Tests\Feature;

use App\Domain\SelfService\PayslipDocument;
use App\Models\Employee;
use App\Models\IntegrationSetting;
use App\Models\PayslipMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2.42 · Volante de pago de vacaciones: sale del SICF desde que se aprueba la quincena en que se paga. */
class PayslipVacationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::SECRET]);
        $head = ['id' => 901, 'kind' => 'VACACIONES', 'period' => 'Pago de vacaciones (14 días) · 2.ª quincena de diciembre 2026',
            'paid_with' => '2.ª quincena de diciembre 2026', 'period_start' => '2026-12-16', 'period_end' => '2026-12-31', 'pay_date' => '2026-12-30',
            'gross' => '45674.78', 'deductions' => '6717.20', 'net' => '38957.58', 'currency' => 'DOP'];
        Http::fake(function ($request) use ($head) {
            $url = $request->url();
            if (str_contains($url, '/employees')) {
                return Http::response(['success' => true, 'data' => []]);
            }
            if (str_contains($url, '/payslips/vacations')) {
                return Http::response(['success' => true, 'data' => [['id' => 901, 'employee_id' => 57, 'approved_at' => '2026-12-24T10:00:00-04:00'],
                    ['id' => 902, 'employee_id' => 999, 'approved_at' => '2026-12-24T10:00:00-04:00']]]);
            }
            if (preg_match('#/payslips/(\d+)#', $url, $id)) {
                if (! str_contains($url, 'part=vacaciones')) {
                    return Http::response(['success' => false, 'message' => 'Volante no encontrado.'], 404);   // la quincena aún no está contabilizada
                }

                return Http::response(['success' => true, 'data' => $head + [
                    'earnings' => [['concept' => 'Salario (15 días)', 'amount' => '21000.00'], ['concept' => 'Pago de vacaciones (días)', 'amount' => '24674.78']],
                    'deductions_detail' => [['concept' => 'SFS · Seguro familiar de salud', 'amount' => '1388.51'], ['concept' => 'AFP · Seguro de pensiones', 'amount' => '1310.87'],
                        ['concept' => 'ISR · Impuesto sobre la renta', 'amount' => '4017.82']],
                    'notes' => 'Pago de vacaciones incluido en la nómina de la 2.ª quincena de diciembre 2026: los descuentos y el neto son los de esa quincena (el neto es lo depositado).',
                    'vacation' => ['amount' => '24674.78', 'paid_with' => '2.ª quincena de diciembre 2026', 'items' => [['days' => '14.00', 'daily_salary' => '1762.48',
                        'amount' => '24674.78', 'enjoy_from' => '2027-01-05', 'enjoy_to' => '2027-01-22', 'service_year' => ['number' => 1, 'from' => '2025-10-01', 'to' => '2026-09-30']]]],
                ]]);
            }

            return Http::response(['success' => true, 'data' => [$head]]);
        });
        Event::listen(MessageSending::class, function (MessageSending $e) {
            $this->sent[] = $e->message;

            return false;
        });
    }

    public function test_vacation_payslip_in_self_service_office_pdf_mail_and_app(): void
    {
        $ana = Employee::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez', 'code' => 'KN-7', 'sicf_employee_id' => 57, 'status' => 'active', 'email' => 'ana@kamsys.test']);
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $ana->id])->save();

        // el empleado lo ve en «Mis volantes», con su enlace propio
        $this->actingAs($user)->get(route('account.payslips'))->assertOk()->assertSee('Pago de vacaciones (14 días)')
            ->assertSee(route('account.payslip', ['payslip' => 901, 'parte' => 'vacaciones']), false);
        $this->get(route('account.payslip', ['payslip' => 901, 'parte' => 'vacaciones']))->assertOk()
            ->assertSee('Volante de pago de vacaciones')->assertSee('Año trabajado')->assertSee('1.º · 01/10/2025 al 30/09/2026')
            ->assertSee('14 días × RD$ 1,762.48 (salario diario)')->assertSee('del 05/01/2027 al 22/01/2027')->assertSee('RD$ 24,674.78')
            ->assertSee('Neto depositado')->assertSee('38,957.58')->assertSee('<svg', false);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'payslips/901?employee_id=57&part=vacaciones'));

        // la oficina: ficha, impresión, PDF y envío (con el correo configurado)
        $s = IntegrationSetting::for('mail');
        $s->fill(['is_enabled' => true, 'config' => ['host' => 'smtp.kamsys.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'nomina@kamsys.do',
            'from_address' => 'nomina@kamsys.do', 'from_name' => 'Soluciones Liven']]);
        $s->secret = 'clave-smtp';
        $s->save();
        $this->actingAs($this->userWithRoles('superusuario'));
        $this->get(route('people.payslips.employee', $ana))->assertOk()->assertSee('Pago de vacaciones (14 días)')
            ->assertSee(route('people.payslips.show', ['employee' => $ana, 'payslip' => 901, 'parte' => 'vacaciones']), false)
            ->assertSee(route('people.payslips.send', [$ana, 'vacaciones', 901]), false);
        $this->get(route('people.payslips.show', ['employee' => $ana, 'payslip' => 901, 'parte' => 'vacaciones']))->assertOk()
            ->assertSee('Comprobante de pago de vacaciones')->assertSee('Detalle de la quincena en que se pagó')->assertSee('Pagado con')
            ->assertDontSee('01/12/2026 al');
        $pdf = $this->get(route('people.payslips.pdf', ['employee' => $ana, 'payslip' => 901, 'parte' => 'vacaciones']))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringContainsString('vacaciones', $this->get(route('people.payslips.pdf', ['employee' => $ana, 'payslip' => 901, 'parte' => 'vacaciones']))->headers->get('Content-Disposition'));

        $text = PayslipDocument::qrText($ana, ['id' => 901, 'kind' => 'VACACIONES', 'period' => 'Pago de vacaciones (14 días) · 2.ª quincena de diciembre 2026',
            'net' => '38957.58', 'vacation' => ['amount' => '24674.78']]);
        $this->assertStringContainsString('Comprobante de pago de vacaciones electrónico', $text);
        $this->assertStringContainsString('Vacaciones: RD$ 24,674.78', $text);
        $this->assertStringContainsString('901-VAC', $text);

        // por correo
        $this->post(route('people.payslips.send', [$ana, 'vacaciones', 901]))->assertSessionHasNoErrors();
        $row = PayslipMail::latest('id')->firstOrFail();
        $this->assertSame(['vacaciones', 'sent'], [$row->source, $row->status]);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Comprobante de pago de vacaciones', (string) $this->sent[0]->getSubject());

        // la app (todavía sin ?parte): si la quincena no está publicada, entrega el de vacaciones
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $user->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->assertCreated()->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->withHeaders($h)->getJson('/api/mobile/v1/payslips')->assertOk()->assertJsonPath('data.0.kind', 'VACACIONES')->assertJsonPath('data.0.part', 'vacaciones');
        $this->withHeaders($h)->getJson('/api/mobile/v1/payslips/901')->assertOk()->assertJsonPath('data.kind', 'VACACIONES')
            ->assertJsonPath('data.vacation.amount', '24674.78');
    }

    public function test_vacation_payslip_is_emailed_once_as_soon_as_it_is_approved(): void
    {
        $ana = Employee::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez', 'sicf_employee_id' => 57, 'status' => 'active', 'email' => 'ana@kamsys.test']);
        // sin correo configurado no hace nada
        $this->artisan('portalkn:payslip-vacaciones')->assertSuccessful();
        $s = IntegrationSetting::for('mail');
        $s->fill(['is_enabled' => true, 'config' => ['host' => 'smtp.kamsys.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'nomina@kamsys.do',
            'from_address' => 'nomina@kamsys.do', 'from_name' => 'Soluciones Liven']]);
        $s->secret = 'clave-smtp';
        $s->save();

        $this->artisan('portalkn:payslip-vacaciones')->assertSuccessful()->expectsOutputToContain('Volantes de vacaciones en cola: 1');
        $row = PayslipMail::where('employee_id', $ana->id)->firstOrFail();
        $this->assertSame(['vacaciones', 901, 'sent'], [$row->source, (int) $row->payslip_ref, $row->status]);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Comprobante de pago de vacaciones', (string) $this->sent[0]->getSubject());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'payslips/vacations?since='));

        // una sola vez
        $this->artisan('portalkn:payslip-vacaciones')->assertSuccessful()->expectsOutputToContain('Volantes de vacaciones en cola: 0');
        $this->assertCount(1, $this->sent);
        $this->assertSame(1, PayslipMail::count());
    }
}
