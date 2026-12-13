<?php

namespace Tests\Feature;

use App\Domain\SelfService\PayslipDocument;
use App\Integration\Mail\MailSettings;
use App\Models\Employee;
use App\Models\IntegrationSetting;
use App\Models\PayslipMail;
use App\Support\Qr\QrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2.39 · Regalía sin rango de fechas, comprobante electrónico con QR (sin firmas), servidor de correo y envío individual y masivo. */
class PayslipMailAndQrTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    /** @var list<\Symfony\Component\Mime\Email> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::SECRET]);
        $slip = fn (int $id, int $emp) => ['id' => $id, 'period' => 'Regalía pascual 2026', 'kind' => 'REGALIA', 'period_start' => '2026-12-01',
            'period_end' => '2026-12-13', 'pay_date' => '2026-12-18', 'gross' => 21500, 'deductions' => 0, 'net' => $emp === 57 ? 21500 : 18000];
        Http::fake(function ($request) use ($slip) {
            $url = $request->url();
            if (str_contains($url, '/employees')) {
                return Http::response(['success' => true, 'data' => []]);
            }
            preg_match('/employee_id=(\d+)/', $url, $m);
            $emp = (int) ($m[1] ?? 0);
            if (preg_match('#/payslips/(\d+)#', $url, $id)) {
                return Http::response(['success' => true, 'data' => $slip((int) $id[1], $emp)
                    + ['earnings' => [['concept' => 'Regalía pascual (salario de Navidad)', 'amount' => 21500]], 'deductions_detail' => []]]);
            }

            return Http::response(['success' => true, 'data' => [$slip($emp * 10, $emp)]]);
        });
        // Los correos no salen: se capturan al momento de enviarse
        Event::listen(MessageSending::class, function (MessageSending $e) {
            $this->sent[] = $e->message;

            return false;
        });
    }

    private function enableMail(): void
    {
        $s = IntegrationSetting::for('mail');
        $s->fill(['is_enabled' => true, 'config' => ['host' => 'smtp.kamsys.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'nomina@kamsys.do',
            'from_address' => 'nomina@kamsys.do', 'from_name' => 'Soluciones Liven']]);
        $s->secret = 'clave-smtp';
        $s->save();
    }

    public function test_qr_encoder_builds_valid_symbols(): void
    {
        foreach ([1 => 'KN', 10 => str_repeat('Regalía ', 22), 20 => str_repeat('x', 640)] as $version => $text) {
            $m = QrCode::matrix($text);
            $this->assertCount(17 + 4 * $version, $m);
            // patrones de posición en las tres esquinas
            foreach ([[0, 0], [count($m) - 7, 0], [0, count($m) - 7]] as [$x, $y]) {
                $this->assertTrue($m[$y][$x] && $m[$y + 6][$x + 6] && $m[$y + 3][$x + 3] && ! $m[$y + 1][$x + 1]);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        QrCode::matrix(str_repeat('x', 700));
    }

    public function test_christmas_bonus_shows_only_its_concept_and_the_slip_is_electronic(): void
    {
        $this->assertSame('Regalía pascual 2026', PayslipDocument::concept(['period' => 'Regalía pascual 2026', 'kind' => 'REGALIA', 'period_start' => '2026-12-01', 'period_end' => '2026-12-13']));
        $this->assertSame('Regalía pascual 2026', PayslipDocument::concept(['period' => 'Regalía pascual 2026', 'period_start' => '2026-12-01', 'period_end' => '2026-12-13']));
        $this->assertSame('1ra quincena noviembre 2026 (01/11/2026 al 15/11/2026)', PayslipDocument::concept(['period' => '1ra quincena noviembre 2026', 'kind' => 'QUINCENA',
            'period_start' => '2026-11-01', 'period_end' => '2026-11-15']));

        $ana = Employee::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez', 'code' => 'KN-7', 'sicf_employee_id' => 57, 'status' => 'active']);
        $this->actingAs($this->userWithRoles('superusuario'));
        $this->get(route('people.payslips.show', [$ana, 570]))->assertOk()->assertSee('Regalía pascual 2026')
            ->assertDontSee('01/12/2026 al 13/12/2026')->assertDontSee('Firma autorizada')->assertDontSee('Recibido conforme')
            ->assertSee('Comprobante electrónico')->assertSee('<svg', false)
            ->assertDontSee('No requiere firma')->assertDontSee('impreso el')->assertSee('Fecha de impresión: '.now()->format('d/m/Y'));
        $this->get(route('people.payslips.index'))->assertOk()->assertSee('Regalía pascual 2026')->assertDontSee('01/12/2026 – 13/12/2026');

        $text = PayslipDocument::qrText($ana, ['id' => 570, 'period' => 'Regalía pascual 2026', 'kind' => 'REGALIA', 'net' => 21500, 'pay_date' => '2026-12-18']);
        $this->assertStringContainsString('Empleado: Ana Pérez', $text);
        $this->assertStringContainsString('Código: KN-7', $text);
        $this->assertStringContainsString('Concepto: Regalía pascual 2026', $text);
        $this->assertStringContainsString('Monto pagado: RD$ 21,500.00', $text);

        $pdf = $this->get(route('people.payslips.pdf', [$ana, 570]))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringContainsString('Comprobante electr', $pdf);
    }

    public function test_mail_server_is_configured_in_settings_and_password_is_never_shown(): void
    {
        $this->actingAs($this->userWithRoles('superusuario'));
        $this->get(route('admin.settings'))->assertOk()->assertSee('Correo electrónico');
        $this->get(route('integrations.mail'))->assertOk()->assertSee('Sin configurar');

        $this->put(route('integrations.mail.update'), ['enabled' => 1, 'host' => '', 'port' => 587, 'encryption' => 'tls'])->assertSessionHasErrors('host');
        $this->put(route('integrations.mail.update'), ['enabled' => 1, 'host' => 'smtp.kamsys.test', 'port' => 465, 'encryption' => 'ssl',
            'username' => 'nomina@kamsys.do', 'password' => 'S3creta-SMTP', 'from_address' => 'nomina@kamsys.do', 'from_name' => 'Nómina Kamsys'])->assertSessionHasNoErrors();
        $s = IntegrationSetting::for('mail');
        $this->assertSame('S3creta-SMTP', $s->secret);
        $this->assertStringNotContainsString('S3creta-SMTP', (string) DB::table('integration_settings')->where('key', 'mail')->value('secret'));
        $this->get(route('integrations.mail'))->assertOk()->assertSee('Activo')->assertDontSee('S3creta-SMTP');

        // la configuración guardada manda sobre el .env
        $this->assertTrue(MailSettings::apply());
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.kamsys.test', config('mail.mailers.smtp.host'));
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame('nomina@kamsys.do', config('mail.from.address'));

        // sin escribir la contraseña, se conserva
        $this->put(route('integrations.mail.update'), ['enabled' => 1, 'host' => 'smtp.kamsys.test', 'port' => 587, 'encryption' => 'tls',
            'from_address' => 'nomina@kamsys.do'])->assertSessionHasNoErrors();
        $this->assertSame('S3creta-SMTP', IntegrationSetting::for('mail')->secret);

        $this->post(route('integrations.mail.test'), ['to' => 'yo@kamsys.do'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->sent);
        $this->assertSame('yo@kamsys.do', $this->sent[0]->getTo()[0]->getAddress());
        $this->assertDatabaseHas('audit_logs', ['action' => 'integrations.mail_updated']);

        // solo con el permiso de integraciones
        $this->actingAs($this->userWithRoles('tecnico'))->get(route('integrations.mail'))->assertForbidden();
    }

    public function test_payslips_are_sent_individually_and_in_bulk_with_the_pdf_attached(): void
    {
        $ana = Employee::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez', 'email' => 'ana@kamsys.do', 'sicf_employee_id' => 57, 'status' => 'active']);
        $luis = Employee::factory()->create(['first_name' => 'Luis', 'last_name' => 'Gómez', 'email' => 'luis@kamsys.do', 'sicf_employee_id' => 58, 'status' => 'active']);
        $sin = Employee::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Sin', 'email' => null, 'sicf_employee_id' => 59, 'status' => 'active']);
        $this->actingAs($this->userWithRoles('superusuario'));

        // sin servidor configurado no se envía
        $this->post(route('people.payslips.send', [$ana, 'sicf', 570]))->assertSessionHasErrors('correo');
        $this->post(route('people.payslips.send-batch'), ['periodo' => 'sicf|Regalía pascual 2026'])->assertSessionHasErrors('correo');
        $this->assertCount(0, $this->sent);

        $this->enableMail();
        $this->get(route('people.payslips.employee', $ana))->assertOk()->assertSee('✉ Enviar');

        // individual
        $this->post(route('people.payslips.send', [$ana, 'sicf', 570]))->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertCount(1, $this->sent);
        $mail = $this->sent[0];
        $this->assertSame('ana@kamsys.do', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('Regalía pascual 2026', $mail->getSubject());
        $this->assertStringNotContainsString('13/12/2026', $mail->getSubject());
        $this->assertCount(1, $mail->getAttachments());
        $this->assertStringStartsWith('%PDF', $mail->getAttachments()[0]->getBody());
        $this->assertDatabaseHas('payslip_mails', ['employee_id' => $ana->id, 'status' => 'sent', 'concept' => 'Regalía pascual 2026']);
        $this->post(route('people.payslips.send', [$sin, 'sicf', 590]))->assertSessionHasErrors('correo');

        // masivo: a todos los que tienen ese comprobante; el que no tiene correo queda anotado
        $this->sent = [];
        $this->post(route('people.payslips.send-batch'), ['periodo' => 'sicf|Regalía pascual 2026'])->assertRedirect()->assertSessionHas('status');
        $this->assertEqualsCanonicalizing(['ana@kamsys.do', 'luis@kamsys.do'], array_map(fn ($m) => $m->getTo()[0]->getAddress(), $this->sent));
        $batch = PayslipMail::whereNotNull('batch')->get();
        $this->assertSame(2, $batch->where('status', 'sent')->count());
        $this->assertSame(1, $batch->where('status', 'skipped')->count());
        $this->get(route('people.payslips.index'))->assertOk()->assertSee('Envíos por correo')->assertSee('2 / 3')->assertSee('1 sin enviar');

        // nunca sale dos veces: lo ya enviado no se vuelve a mandar
        $this->artisan('portalkn:payslip-mail')->assertSuccessful();
        $this->assertCount(2, $this->sent);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payroll.payslips_email_batch']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payroll.payslip_emailed']);

        // sin el permiso de comprobantes, no se envía nada
        $this->actingAs($this->userWithRoles('secretaria'))->post(route('people.payslips.send', [$ana, 'sicf', 570]))->assertForbidden();
    }
}
