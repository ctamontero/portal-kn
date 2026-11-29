<?php

namespace Tests\Feature;

use App\Models\DailyClosing;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 2.14 · Archivos para el SICF (quincenas pagadas y cierres del portal anterior) y cierres viejos para consulta. */
class LegacyHistoryExportTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['users', 'employees', 'payroll_periods', 'payroll_runs', 'payroll_entries', 'portal_daily_closings'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $default = config('database.default');
        config(['database.connections.legacy' => array_merge(config("database.connections.{$default}"), ['prefix' => 'lx_'])]);
        DB::purge('legacy');
        $this->drop();
        $s = Schema::connection('legacy');
        $s->create('users', fn (Blueprint $t) => $t->id());
        $s->create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('first_name');
            $t->string('last_name');
            $t->string('document_number')->nullable();
        });
        $s->create('payroll_periods', function (Blueprint $t) {
            $t->id();
            $t->string('period_code');
            $t->string('pay_frequency');
            $t->string('period_type')->default('regular');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->date('payment_date')->nullable();
        });
        $s->create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('period_id');
            $t->string('status');
            $t->timestamp('paid_at')->nullable();
        });
        $s->create('payroll_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('payroll_run_id');
            $t->unsignedBigInteger('employee_id');
            foreach (['days_worked', 'ordinary_salary', 'gross_income', 'employee_sfs', 'employee_afp', 'employee_isr', 'other_deductions',
                'employer_sfs', 'employer_afp', 'employer_srl', 'employer_infotep', 'net_pay'] as $c) {
                $t->decimal($c, 14, 2)->default(0);
            }
        });
        $s->create('portal_daily_closings', function (Blueprint $t) {
            $t->id();
            $t->date('report_date');
            foreach (['tickets_opened', 'tickets_closed', 'tickets_pending', 'tickets_total'] as $c) {
                $t->unsignedInteger($c)->default(0);
            }
            foreach (['transfer_income', 'cash_income', 'gross_income', 'office_expenses', 'petty_cash_expenses', 'total_expenses', 'balance'] as $c) {
                $t->decimal($c, 14, 2)->default(0);
            }
            $t->text('notes')->nullable();
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by');
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
        });
        $db = DB::connection('legacy');
        $db->table('users')->insert(['id' => 1]);
        $db->table('employees')->insert([['id' => 1, 'first_name' => 'Juan', 'last_name' => 'Gómez', 'document_number' => '40212345678'],
            ['id' => 2, 'first_name' => 'Ana', 'last_name' => 'Pérez', 'document_number' => '00112345678']]);
        $db->table('payroll_periods')->insert([
            ['id' => 1, 'period_code' => 'QUI-20260916-20260930', 'pay_frequency' => 'biweekly', 'period_type' => 'regular', 'starts_on' => '2026-09-16', 'ends_on' => '2026-09-30', 'payment_date' => '2026-09-30'],
            ['id' => 2, 'period_code' => 'QUI-20261001-20261015', 'pay_frequency' => 'biweekly', 'period_type' => 'regular', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-15', 'payment_date' => '2026-10-15'],
            ['id' => 3, 'period_code' => 'QUI-20261016-20261031', 'pay_frequency' => 'biweekly', 'period_type' => 'regular', 'starts_on' => '2026-10-16', 'ends_on' => '2026-10-31', 'payment_date' => '2026-10-30'],
            ['id' => 4, 'period_code' => 'MEN-20261101-20261130', 'pay_frequency' => 'monthly', 'period_type' => 'regular', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'payment_date' => '2026-11-30'],
        ]);
        $db->table('payroll_runs')->insert([['id' => 10, 'period_id' => 1, 'status' => 'paid'], ['id' => 11, 'period_id' => 2, 'status' => 'paid'],
            ['id' => 12, 'period_id' => 3, 'status' => 'approved'], ['id' => 13, 'period_id' => 4, 'status' => 'paid'],
            ['id' => 14, 'period_id' => 2, 'status' => 'calculated'], ['id' => 15, 'period_id' => 3, 'status' => 'approved']]);
        $db->table('payroll_entries')->insert([
            ['payroll_run_id' => 11, 'employee_id' => 1, 'days_worked' => 15, 'ordinary_salary' => 12500, 'gross_income' => 13000, 'employee_sfs' => 395.20,
                'employee_afp' => 373.10, 'employee_isr' => 0, 'other_deductions' => 500, 'employer_sfs' => 0, 'employer_afp' => 0, 'employer_srl' => 0, 'employer_infotep' => 0, 'net_pay' => 11731.70],
            ['payroll_run_id' => 11, 'employee_id' => 2, 'days_worked' => 10, 'ordinary_salary' => 9000, 'gross_income' => 6000, 'employee_sfs' => 182.40,
                'employee_afp' => 172.20, 'employee_isr' => 0, 'other_deductions' => 0, 'employer_sfs' => 0, 'employer_afp' => 0, 'employer_srl' => 0, 'employer_infotep' => 0, 'net_pay' => 5645.40],
            // 2.17 · quincena «aprobada» (no marcada pagada) con dos corridas: va solo la más reciente (15)
            ['payroll_run_id' => 12, 'employee_id' => 1, 'days_worked' => 15, 'ordinary_salary' => 12500, 'gross_income' => 12500, 'employee_sfs' => 380,
                'employee_afp' => 358.75, 'employee_isr' => 0, 'other_deductions' => 0, 'employer_sfs' => 0, 'employer_afp' => 0, 'employer_srl' => 0, 'employer_infotep' => 0, 'net_pay' => 11761.25],
            ['payroll_run_id' => 15, 'employee_id' => 1, 'days_worked' => 15, 'ordinary_salary' => 12500, 'gross_income' => 12500, 'employee_sfs' => 380,
                'employee_afp' => 358.75, 'employee_isr' => 0, 'other_deductions' => 0, 'employer_sfs' => 0, 'employer_afp' => 0, 'employer_srl' => 0, 'employer_infotep' => 0, 'net_pay' => 11761.25],
        ]);
        $db->table('portal_daily_closings')->insert([
            ['report_date' => '2026-10-01', 'cash_income' => 1000, 'transfer_income' => 500, 'gross_income' => 1500, 'balance' => 1500, 'notes' => "Línea 1\nLínea 2", 'status' => 'closed',
                'created_by' => 1, 'updated_by' => 1, 'closed_by' => 1, 'closed_at' => '2026-10-01 18:00:00'],
            ['report_date' => '2026-11-30', 'cash_income' => 200, 'transfer_income' => 0, 'gross_income' => 200, 'balance' => 200, 'notes' => null, 'status' => 'draft',
                'created_by' => 1, 'updated_by' => 1, 'closed_by' => null, 'closed_at' => null],
        ]);
    }

    protected function tearDown(): void
    {
        $this->drop();
        parent::tearDown();
    }

    private function drop(): void
    {
        foreach (self::TABLES as $t) {
            Schema::connection('legacy')->dropIfExists($t);
        }
    }

    public function test_payroll_and_closings_files_use_the_sicf_columns(): void
    {
        $this->actingAs($this->userWithRoles('gerente'))->get(route('migration.export', ['nomina', 'desde' => '2026-10-01']))->assertForbidden();
        $admin = $this->userWithRoles('superusuario');
        $file = $this->actingAs($admin)->get(route('migration.export', ['nomina', 'desde' => '2026-10-01']))->assertOk()->streamedContent();
        $lines = array_values(array_filter(explode("\n", $file)));
        $this->assertCount(4, $lines);   // encabezado + 2 empleados de la 1.ª de octubre + 1 de la 2.ª (aprobada; una sola corrida)
        $this->assertStringStartsWith('Mes (AAAA-MM)', $lines[0]);
        // ordenadas por cédula: Ana (001…) antes que Juan (402…)
        // claves con prefijo: PHP convierte a entero una clave numérica como 40212345678
        $rows = [];
        $order = [];
        foreach (array_slice($lines, 1) as $l) {
            $f = explode("\t", $l);
            $order[] = $f[3];
            $rows['c'.$f[3]] ??= $f;
        }
        $this->assertSame(['00112345678', '40212345678', '40212345678'], $order);
        $this->assertStringEndsWith("\tPORTAL-15", $lines[3]);
        $this->assertSame(['2026-10', '1', '15/10/2026', '40212345678', '15.00', '12500.00', '500.00', '13000.00', '395.20', '373.10', '0.00', '500.00',
            '11731.70', '0.00', '0.00', '0.00', '0.00', 'PORTAL-11'], $rows['c40212345678']);
        // salario mayor que el bruto (faltó días): base = bruto, otros ingresos = 0; neto cuadra
        $ana = $rows['c00112345678'];
        $this->assertSame(['6000.00', '0.00', '6000.00'], [$ana[5], $ana[6], $ana[7]]);
        $this->assertSame('0.00', $ana[11]);
        $this->assertSame(18, count($ana));
        $this->assertDatabaseHas('audit_logs', ['action' => 'legacy.exported']);
        $this->assertStringContainsString('MEN-20261101', implode(' ', session('export_notes')));
        $this->assertStringContainsString('«calculated»', implode(' ', session('export_notes')));
        $this->get(route('migration.index'))->assertOk()->assertSee('se exporta');

        $cl = array_values(array_filter(explode("\n", $this->get(route('migration.export', ['cierres', 'desde' => '2026-10-01']))->streamedContent())));
        $this->assertCount(3, $cl);
        $this->assertSame(['01/10/2026', '0', '0', '500.00', '1000.00', '1500.00', '0.00', '0.00', '0.00', '1500.00', 'Línea 1 Línea 2', 'Cerrado'], explode("\t", $cl[1]));
    }

    public function test_employee_sees_own_payslips_from_the_old_portal(): void
    {
        $e = \App\Models\Employee::factory()->create(['first_name' => 'Juan', 'last_name' => 'Gómez', 'document_number' => '402-1234567-8']);
        $juan = $this->userWithRoles('tecnico');
        $juan->forceFill(['employee_id' => $e->id])->save();
        $page = $this->actingAs($juan)->get(route('account.payslips'))->assertOk()->assertSee('Volantes del portal anterior');
        $page->assertSee('QUI-20261001-20261015')->assertSee('QUI-20261016-20261031')->assertSee('11,731.70')->assertDontSee('QUI-20260916');
        $entry = DB::connection('legacy')->table('payroll_entries')->where('payroll_run_id', 11)->where('employee_id', 1)->value('id');
        $pdf = $this->get(route('account.payslip.legacy', $entry))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        // la de Ana no es suya
        $ana = DB::connection('legacy')->table('payroll_entries')->where('employee_id', 2)->value('id');
        $this->get(route('account.payslip.legacy', $ana))->assertNotFound();
        // run 12 (repetida) no aparece: solo la 15 de ese período
        $this->assertCount(2, app(\App\Domain\SelfService\LegacyPayslips::class)->list($e));
    }

    public function test_app_shows_the_old_portal_payslips_with_their_pdf(): void
    {
        $e = \App\Models\Employee::factory()->create(['first_name' => 'Juan', 'last_name' => 'Gómez', 'document_number' => '402-1234567-8']);
        $juan = $this->userWithRoles('tecnico');
        $juan->forceFill(['employee_id' => $e->id])->save();
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $juan->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->assertCreated()->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $res = $this->withHeaders($h)->getJson('/api/mobile/v1/payslips')->assertOk()->assertJsonCount(2, 'legacy')
            ->assertJsonPath('legacy.0.period', 'QUI-20261016-20261031');
        $entry = DB::connection('legacy')->table('payroll_entries')->where('payroll_run_id', 11)->where('employee_id', 1)->value('id');
        $this->assertContains(route('mobile.payslip.legacy', $entry), array_column($res->json('legacy'), 'pdf_url'));
        $pdf = $this->withHeaders($h)->get('/api/mobile/v1/payslips/legacy/'.$entry.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $ana = DB::connection('legacy')->table('payroll_entries')->where('employee_id', 2)->value('id');
        $this->withHeaders($h)->get('/api/mobile/v1/payslips/legacy/'.$ana.'/pdf')->assertNotFound();
    }

    public function test_old_closings_are_imported_for_reports_but_not_offered_to_sicf(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $this->actingAs($admin)->post(route('migration.run'), ['module' => 'closings'])->assertSessionHas('status');
        $this->assertSame(2, DailyClosing::count());
        $closed = DailyClosing::where('report_date', '2026-10-01')->firstOrFail();
        $this->assertTrue($closed->isClosed());
        $this->assertSame('PORTAL-ANTERIOR', $closed->sicf_reference);
        $this->assertSame($admin->id, $closed->closed_by);
        $this->actingAs($admin)->post(route('migration.run'), ['module' => 'closings']);
        $this->assertSame(2, DailyClosing::count());

        config(['portalkn.integration_clients' => ['sicf-rd' => 'clave-de-prueba-de-al-menos-32-caracteres-0123456789']]);
        $headers = \App\Integration\Sicf\RequestSigner::headers('sicf-rd', 'clave-de-prueba-de-al-menos-32-caracteres-0123456789', 'GET', '/api/v1/daily-closings', '');
        $this->call('GET', '/api/v1/daily-closings', [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']))
            ->assertOk()->assertJsonPath('count', 0);
    }
}
